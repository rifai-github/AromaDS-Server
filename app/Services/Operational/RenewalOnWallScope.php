<?php

namespace App\Services\Operational;

use App\Models\Contract;
use App\Models\UnitOnWall;
use Illuminate\Support\Collection;

/**
 * Klien 6 Des 2026 (#28): SQ Renewal (dan gabung kontrak) hanya menarik ruangan/rental yang
 * unitnya MASIH terpasang (Unit On Wall aktif). Contoh: kontrak lama 5 ruangan, unit hanya
 * terpasang di 3 -> renewal menarik 3 ruangan itu; 2 ruangan lain dianggap sudah tidak ada
 * (tidak bisa di-install / di-remove lagi lewat renewal).
 *
 * Pengecualian Refill Only: rental refill-only memang tidak pernah punya unit di dinding.
 * Kalau aturan literal dipakai, kontrak refill-only tidak akan pernah bisa di-renewal, jadi
 * rental refill-only tetap ikut (ruangannya ikut karena rental itu).
 *
 * Unit dicari per ruangan kontrak dan dibatasi ke rantai kepemilikan kontrak (renewal,
 * gabungan, switching - Contract::unitOwnershipLineageIds()); unit yang terbukti milik
 * kontrak lain / trial SQ lain dibuang. Dulu pencarian per customer dengan OR room/rental/
 * nama, sehingga unit kontrak lain milik customer yang sama ikut terhitung.
 */
class RenewalOnWallScope
{
    public const ACTIVE_UNIT_STATUSES = ['active', 'installed', 'on_wall', 'on wall', 'onwall'];

    /**
     * Unit On Wall aktif di ruangan-ruangan kontrak yang sah milik rantai kontrak ini.
     */
    public function activeUnitsForContract(Contract $contract): Collection
    {
        $contract->loadMissing(['contractRooms.room', 'contractRentals.room', 'quotation']);

        $roomIds = $contract->contractRooms->pluck('room_id')
            ->merge($contract->contractRentals->pluck('room_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $roomNames = $contract->contractRooms->map(fn ($room) => $room->room?->room_name)
            ->merge($contract->contractRentals->map(fn ($rental) => $rental->room?->room_name))
            ->map(fn ($name) => $this->normalize($name))
            ->filter()
            ->unique()
            ->values();

        if ($roomIds->isEmpty() && $roomNames->isEmpty()) {
            return collect();
        }

        $lineageIds = Contract::unitOwnershipLineageIds($contract->id);
        $quotationNumbers = $this->lineageQuotationNumbers($lineageIds);

        return UnitOnWall::with(['room', 'rental', 'product'])
            ->whereIn('status', self::ACTIVE_UNIT_STATUSES)
            ->where(function ($query) use ($roomIds, $roomNames, $contract) {
                $hasCondition = false;

                if ($roomIds->isNotEmpty()) {
                    $query->whereIn('room_id', $roomIds->all());
                    $hasCondition = true;
                }

                if ($roomNames->isNotEmpty() && $contract->customer_id) {
                    $nameCondition = function ($nameQuery) use ($roomNames, $contract) {
                        $nameQuery->whereNull('room_id')
                            ->where('customer_id', $contract->customer_id)
                            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(room_name))'), $roomNames->all());
                    };

                    $hasCondition ? $query->orWhere($nameCondition) : $query->where($nameCondition);
                    $hasCondition = true;
                }

                if (! $hasCondition) {
                    $query->whereRaw('1 = 0');
                }
            })
            ->orderByRaw('install_date IS NULL, install_date ASC')
            ->orderBy('id')
            ->get()
            ->reject(fn (UnitOnWall $unit) => $unit->isBoundToOtherContract($lineageIds))
            ->reject(fn (UnitOnWall $unit) => $unit->belongsToOtherQuotationTrial($quotationNumbers))
            ->values();
    }

    /**
     * Pasangkan baris rental kontrak ke unit di dinding.
     *
     * Setiap baris: ['key', 'room_id', 'room_name', 'rental_id', 'rental_type'].
     * Hasil per key: ['keep' => bool, 'unit' => ?UnitOnWall, 'reason' => 'unit_on_wall'|'refill_only'|'no_unit'].
     *
     * Satu unit hanya dipakai satu baris. Urutan: rental + ruangan sama persis, lalu unit di
     * ruangan yang sama yang rental-nya tidak cocok ke rental lain di ruangan itu (mis. rental
     * diganti / data lama tanpa rental_id), terakhir - hanya untuk baris tanpa ruangan - unit
     * dengan rental yang sama di mana saja.
     */
    public function allocate(array $rows, Collection $units): array
    {
        $result = [];
        $usedUnitIds = [];
        $unitRows = [];

        foreach ($rows as $row) {
            $key = $row['key'];

            if ($this->isRefillOnly($row['rental_type'] ?? null)) {
                $result[$key] = ['keep' => true, 'unit' => null, 'reason' => 'refill_only'];

                continue;
            }

            $result[$key] = ['keep' => false, 'unit' => null, 'reason' => 'no_unit'];
            $unitRows[] = $row;
        }

        $assign = function (array $row, callable $predicate) use (&$result, &$usedUnitIds, $units) {
            if ($result[$row['key']]['unit']) {
                return;
            }

            $unit = $units->first(fn (UnitOnWall $unit) => ! in_array($unit->id, $usedUnitIds, true) && $predicate($unit));

            if ($unit) {
                $usedUnitIds[] = $unit->id;
                $result[$row['key']] = ['keep' => true, 'unit' => $unit, 'reason' => 'unit_on_wall'];
            }
        };

        // 1. Ruangan + rental sama persis.
        foreach ($unitRows as $row) {
            $assign($row, fn (UnitOnWall $unit) => $this->hasRoom($row)
                && $this->roomMatches($row, $unit)
                && $row['rental_id']
                && (int) $unit->rental_id === (int) $row['rental_id']);
        }

        // 2. Unit di ruangan yang sama yang rental-nya bukan milik baris lain di ruangan itu.
        foreach ($unitRows as $row) {
            if (! $this->hasRoom($row)) {
                continue;
            }

            $roomRentalIds = collect($unitRows)
                ->filter(fn ($other) => $this->sameRoom($row, $other))
                ->pluck('rental_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();

            $assign($row, fn (UnitOnWall $unit) => $this->roomMatches($row, $unit)
                && (! $unit->rental_id || ! in_array((int) $unit->rental_id, $roomRentalIds, true)));
        }

        // 3. Baris tanpa ruangan sama sekali (data lama): cocokkan rental saja.
        foreach ($unitRows as $row) {
            if ($this->hasRoom($row) || ! $row['rental_id']) {
                continue;
            }

            $assign($row, fn (UnitOnWall $unit) => (int) $unit->rental_id === (int) $row['rental_id']);
        }

        return $result;
    }

    /**
     * Baris rental langsung dari contract_rentals (dipakai Merge kontrak).
     *
     * @return array<int, array{keep: bool, unit: ?UnitOnWall, reason: string}> keyed contract_rental_id
     */
    public function allocateContractRentals(Contract $contract, ?Collection $units = null): array
    {
        $contract->loadMissing(['contractRentals.masterRental', 'contractRentals.room']);
        $units ??= $this->activeUnitsForContract($contract);

        $rows = $contract->contractRentals->map(fn ($rental) => [
            'key' => $rental->id,
            'room_id' => $rental->room_id ? (int) $rental->room_id : null,
            'room_name' => $rental->room?->room_name,
            'rental_id' => $rental->master_rental_id ? (int) $rental->master_rental_id : null,
            'rental_type' => $rental->masterRental?->rental_type,
        ])->all();

        return $this->allocate($rows, $units);
    }

    public function isRefillOnly(?string $rentalType): bool
    {
        return str_replace(['-', ' '], '_', strtolower(trim((string) $rentalType))) === 'refill_only';
    }

    public function normalize(?string $value): ?string
    {
        $normalized = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $value)));

        return $normalized !== '' ? $normalized : null;
    }

    private function hasRoom(array $row): bool
    {
        return ! empty($row['room_id']) || $this->normalize($row['room_name'] ?? null) !== null;
    }

    private function sameRoom(array $row, array $other): bool
    {
        if (! empty($row['room_id']) && ! empty($other['room_id'])) {
            return (int) $row['room_id'] === (int) $other['room_id'];
        }

        $name = $this->normalize($row['room_name'] ?? null);

        return $name !== null && $name === $this->normalize($other['room_name'] ?? null);
    }

    private function roomMatches(array $row, UnitOnWall $unit): bool
    {
        if (! empty($row['room_id']) && $unit->room_id) {
            return (int) $row['room_id'] === (int) $unit->room_id;
        }

        $rowName = $this->normalize($row['room_name'] ?? null);
        $unitName = $this->normalize($unit->getRawOriginal('room_name') ?: ($unit->room->room_name ?? null));

        return $rowName !== null && $rowName === $unitName;
    }

    private function lineageQuotationNumbers(array $contractIds): array
    {
        if (empty($contractIds) || ! \Illuminate\Support\Facades\Schema::hasTable('quotations')) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('contracts')
            ->join('quotations', 'quotations.id', '=', 'contracts.quotation_id')
            ->whereIn('contracts.id', $contractIds)
            ->pluck('quotations.quotation_number')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
