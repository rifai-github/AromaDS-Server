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
 *
 * Pengecualian ruangan tanpa pelacakan Unit On Wall (bug 7 Des 2026, MKS-AG/25-12/0001):
 * kontrak hasil import Catalyst tidak pernah punya baris unit_on_walls (import tidak membuat
 * UoW; per 7 Des prod hanya punya 6 baris UoW untuk 3.275 kontrak aktif). Aturan literal
 * membuang SEMUA rental kontrak itu, sehingga wizard renewal kosong. "Unit sudah tidak
 * terpasang" hanya bisa dibuktikan kalau ruangan itu memang dilacak: begitu unit dipasang /
 * dilepas lewat ADS, ruangannya punya baris UoW (status apa pun - pelepasan hanya mengubah
 * status ke 'removed', barisnya tetap ada). Jadi ruangan yang TIDAK pernah punya baris UoW
 * sama sekali dianggap belum dilacak dan rental kontraknya tetap ditarik apa adanya
 * (reason 'untracked'); ruangan yang dilacak tetap ikut aturan #28.
 */
class RenewalOnWallScope
{
    public const ACTIVE_UNIT_STATUSES = ['active', 'installed', 'on_wall', 'on wall', 'onwall'];

    /**
     * Unit On Wall aktif di ruangan-ruangan kontrak yang sah milik rantai kontrak ini.
     */
    public function activeUnitsForContract(Contract $contract): Collection
    {
        $lineageIds = Contract::unitOwnershipLineageIds($contract->id);
        $quotationNumbers = $this->lineageQuotationNumbers($lineageIds);

        return $this->unitsInContractRooms($contract, true)
            ->reject(fn (UnitOnWall $unit) => $unit->isBoundToOtherContract($lineageIds))
            ->reject(fn (UnitOnWall $unit) => $unit->belongsToOtherQuotationTrial($quotationNumbers))
            ->values();
    }

    /**
     * Semua baris Unit On Wall (status apa pun, kontrak mana pun) di ruangan-ruangan kontrak.
     * Dipakai untuk membedakan ruangan yang dilacak UoW dari ruangan yang tidak pernah
     * dilacak (kontrak import Catalyst).
     */
    public function unitHistoryForContract(Contract $contract): Collection
    {
        return $this->unitsInContractRooms($contract, false);
    }

    /**
     * Hengky 11 Des 2026 (MARS-CA/26-11/0001): pengecualian 'untracked' hanya untuk kontrak
     * (rantai) hasil import Catalyst. Di kontrak ADS, ruangan tanpa baris UoW berarti unitnya
     * memang belum pernah dipasang, jadi tidak ikut ditarik.
     */
    public function hasUntrackedLegacyUnits(Contract $contract): bool
    {
        return \App\Models\JobAdvice::whereIn('contract_id', Contract::unitOwnershipLineageIds($contract->id))
            ->where('job_advice_number', 'like', \App\Models\JobAdvice::MIGRATED_NUMBER_PREFIX.'%')
            ->exists();
    }

    private function unitsInContractRooms(Contract $contract, bool $activeOnly): Collection
    {
        $contract->loadMissing(['contractRooms.room', 'contractRentals.room', 'quotation']);

        $roomIds = $contract->contractRooms->toBase()->pluck('room_id')
            ->merge($contract->contractRentals->toBase()->pluck('room_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        // toBase(): map() pada koleksi Eloquent kosong tetap koleksi Eloquent, dan merge()-nya
        // memanggil getKey() pada tiap item -> crash untuk kontrak tanpa contract_rooms yang
        // rental-nya tanpa ruangan (prod 7 Des: MKS-AG/24-11/0004-1).
        $roomNames = $contract->contractRooms->toBase()->map(fn ($room) => $room->room?->room_name)
            ->merge($contract->contractRentals->toBase()->map(fn ($rental) => $rental->room?->room_name))
            ->map(fn ($name) => $this->normalize($name))
            ->filter()
            ->unique()
            ->values();

        if ($roomIds->isEmpty() && $roomNames->isEmpty()) {
            return collect();
        }

        return UnitOnWall::with(['room', 'rental', 'product'])
            ->when($activeOnly, fn ($query) => $query->whereIn('status', self::ACTIVE_UNIT_STATUSES))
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
            ->get();
    }

    /**
     * Pasangkan baris rental kontrak ke unit di dinding.
     *
     * Setiap baris: ['key', 'room_id', 'room_name', 'rental_id', 'rental_type'].
     * Hasil per key: ['keep' => bool, 'unit' => ?UnitOnWall, 'reason' => 'unit_on_wall'|'refill_only'|'untracked'|'no_unit'].
     *
     * $history (semua baris UoW di ruangan kontrak, lihat unitHistoryForContract()): kalau
     * diberikan, baris tanpa unit di ruangan yang TIDAK pernah punya baris UoW tetap ditarik
     * dengan reason 'untracked'. Tanpa $history semua baris tanpa unit dibuang (aturan literal).
     *
     * Satu unit hanya dipakai satu baris. Urutan: rental + ruangan sama persis, lalu unit di
     * ruangan yang sama yang rental-nya tidak cocok ke rental lain di ruangan itu (mis. rental
     * diganti / data lama tanpa rental_id), terakhir - hanya untuk baris tanpa ruangan - unit
     * dengan rental yang sama di mana saja.
     */
    public function allocate(array $rows, Collection $units, ?Collection $history = null): array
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

        // 4. Ruangan yang tidak pernah dilacak Unit On Wall (kontrak import Catalyst): tidak ada
        //    bukti unitnya sudah dilepas, jadi rental kontrak tetap ditarik.
        if ($history !== null) {
            foreach ($unitRows as $row) {
                if ($result[$row['key']]['keep'] || $this->roomIsTracked($row, $history)) {
                    continue;
                }

                $result[$row['key']] = ['keep' => true, 'unit' => null, 'reason' => 'untracked'];
            }
        }

        return $result;
    }

    /**
     * Ruangan baris ini pernah punya baris Unit On Wall (status apa pun, kontrak mana pun).
     * Baris tanpa ruangan dianggap dilacak kalau ruangan-ruangan kontrak punya baris UoW.
     */
    public function roomIsTracked(array $row, Collection $history): bool
    {
        if (! $this->hasRoom($row)) {
            return $history->isNotEmpty();
        }

        return $history->contains(fn (UnitOnWall $unit) => $this->roomMatches($row, $unit));
    }

    /**
     * Baris rental langsung dari contract_rentals (dipakai Merge kontrak).
     *
     * @return array<int, array{keep: bool, unit: ?UnitOnWall, reason: string}> keyed contract_rental_id
     */
    public function allocateContractRentals(Contract $contract, ?Collection $units = null, ?Collection $history = null): array
    {
        $contract->loadMissing(['contractRentals.masterRental', 'contractRentals.room']);
        $units ??= $this->activeUnitsForContract($contract);
        $history ??= $this->hasUntrackedLegacyUnits($contract) ? $this->unitHistoryForContract($contract) : null;

        $rows = $contract->contractRentals->map(fn ($rental) => [
            'key' => $rental->id,
            'room_id' => $rental->room_id ? (int) $rental->room_id : null,
            'room_name' => $rental->room?->room_name,
            'rental_id' => $rental->master_rental_id ? (int) $rental->master_rental_id : null,
            'rental_type' => $rental->masterRental?->rental_type,
        ])->all();

        return $this->allocate($rows, $units, $history);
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
