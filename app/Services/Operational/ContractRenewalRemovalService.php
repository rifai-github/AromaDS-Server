<?php

namespace App\Services\Operational;

use App\Models\Contract;
use App\Models\ContractRental;
use App\Models\JobAdvice;
use App\Models\JobAdviceRoom;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Models\MasterRental;
use App\Models\MasterRoom;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Raises the Remove (RV) jobs for whatever a renewal dropped.
 *
 * When a contract is renewed the customer often keeps less than before: a room is taken out
 * entirely, or a rental's quantity goes from 2 down to 1. Nothing asked for those units back.
 * ContractRenewal::complete() only stamped a status, so the units stayed on the wall forever
 * and the warehouse never saw them again.
 *
 * Client spec (28 Aug 2026):
 *   - fires once the renewal contract is ACTIVE,
 *   - covers a room removed outright AND a quantity that was reduced,
 *   - takes the unit that has been installed longest, technician may swap on site,
 *   - schedules the RV on the renewal contract's start date - the units are still in use
 *     until the old contract runs out,
 *   - additions are NOT auto-installed: adding a room or quantity keeps going through Job
 *     Advice, which is the flow the team already wants.
 *
 * Klien 6 Des 2026: pemicunya pindah ke APPROVE Job Advice renewal (RenewalContractLifecycleService),
 * bukan lagi saat kontrak aktif. Kalau JA renewal sudah approved sebelum kontrak aktif, RV dibuat
 * saat kontrak aktif. Renewal gabungan menjumlah qty semua kontrak sumber (handleRenewal()).
 *
 * Pak Hengky 15 Des 2026 12.04: pengurangan rental SQ renewal wajib otomatis jadi JA Remove.
 * Unit Catalyst tidak pernah tercatat di Unit On Wall, jadi bila ruangan+rental itu sama sekali
 * tidak punya catatan Unit On Wall, RV tetap dibuat sebanyak qty yang berkurang (tanpa SN;
 * teknisi scan di lokasi). Bila ada catatan tetapi unitnya sudah tidak aktif, tetap tanpa RV.
 *
 * The Job Advice is created against the NEW contract on purpose. The units belong to the old
 * one, and JobScheduleController::resolveRenewalSourceContractForJobAdvice() walks the
 * renewal quotation back to it, so both contracts end up in scope when
 * UnitOnWall::scopeScopedToContracts() decides which units this Remove may touch.
 */
class ContractRenewalRemovalService
{
    private const ACTIVE_UNIT_STATUSES = ['active', 'installed', 'on_wall', 'on wall', 'onwall'];

    public function __construct(private DocumentNumberService $documentNumberService) {}

    /**
     * Entry point. Safe to call more than once: every RV job it creates carries a marker
     * naming the exact room+rental it covers, and an existing marker means the work is done.
     *
     * Returns the number of RV jobs raised.
     */
    public function handleActivatedRenewal(?Contract $newContract, ?Contract $oldContract): int
    {
        return $this->handleRenewal($newContract, $oldContract ? [$oldContract] : []);
    }

    /**
     * Klien 6 Des 2026 (#25): satu renewal bisa menggabung beberapa kontrak lama. Qty lama
     * dijumlah dari SEMUA kontrak sumber per ruangan+rental lalu dibandingkan dengan renewal;
     * unit dicari di rantai kepemilikan semua sumber. Dipanggil saat JA renewal di-approve
     * (RenewalContractLifecycleService), bukan lagi saat kontrak aktif.
     *
     * @param  iterable<Contract>  $oldContracts
     */
    public function handleRenewal(?Contract $newContract, iterable $oldContracts): int
    {
        $oldContracts = collect($oldContracts)
            ->filter()
            ->reject(fn (Contract $old) => $newContract && (int) $old->id === (int) $newContract->id)
            ->unique('id')
            ->values();

        if (! $newContract || $oldContracts->isEmpty()) {
            return 0;
        }

        $shortfalls = $this->resolveShortfalls($newContract, $oldContracts->all());

        if (empty($shortfalls)) {
            return 0;
        }

        $created = 0;
        $jobAdvices = [];

        foreach ($shortfalls as $shortfall) {
            $oldContract = $oldContracts->firstWhere('id', $shortfall['source_contract_id'] ?? null) ?? $oldContracts->first();

            try {
                $units = $this->unitsToRemove($oldContracts->all(), $shortfall['room_id'], $shortfall['rental_id'], $shortfall['drop']);
                $untracked = $units->isEmpty()
                    && ! $this->unitOnWallTracked($oldContracts->all(), $shortfall['room_id'], $shortfall['rental_id']);

                if ($units->isEmpty() && ! $untracked) {
                    Log::info(sprintf(
                        'Renewal %s: room %d rental %d dropped %d unit(s) but none are on the wall - nothing to remove.',
                        $newContract->contract_number,
                        $shortfall['room_id'],
                        $shortfall['rental_id'],
                        $shortfall['drop']
                    ));

                    continue;
                }

                if ($this->removeJobAlreadyRaised($oldContract, $shortfall)) {
                    continue;
                }

                $jobAdvice = $jobAdvices[$oldContract->id] ??= $this->resolveJobAdvice($newContract, $oldContract);

                if (! $jobAdvice) {
                    return $created;
                }

                if ($this->createRemoveJob($newContract, $oldContract, $jobAdvice, $shortfall, $units, $untracked ? $shortfall['drop'] : $units->count())) {
                    $created++;
                }
            } catch (\Throwable $e) {
                // A renewal must never fail to activate because a follow-up job could not be
                // raised. Log the gap loudly and carry on with the remaining rooms.
                Log::error(sprintf(
                    'Renewal %s: failed to raise Remove job for room %d rental %d: %s',
                    $newContract->contract_number,
                    $shortfall['room_id'],
                    $shortfall['rental_id'],
                    $e->getMessage()
                ));
            }
        }

        if ($created > 0) {
            Log::info("Renewal {$newContract->contract_number}: raised {$created} Remove job(s) for dropped rooms/quantities.");
        }

        return $created;
    }

    /**
     * What the renewal has less of, per room + rental.
     *
     * A room that disappears entirely is just the case where the new quantity is zero, so it
     * needs no branch of its own.
     */
    private function resolveShortfalls(Contract $newContract, Contract|array $oldContracts): array
    {
        $oldContracts = is_array($oldContracts) ? $oldContracts : [$oldContracts];

        // Qty lama dijumlah dari semua kontrak sumber; "pemilik" baris = sumber pertama yang
        // memuat ruangan+rental itu (dipakai untuk marker & nomor kontrak di job RV).
        $old = [];
        $owners = [];
        foreach ($oldContracts as $oldContract) {
            foreach ($this->committedQuantities($oldContract->id) as $key => $qty) {
                $old[$key] = ($old[$key] ?? 0) + $qty;
                $owners[$key] ??= (int) $oldContract->id;
            }
        }

        $new = $this->committedQuantities($newContract->id);
        $old = $this->pairSameUnitSwaps($old, $new);

        $shortfalls = [];

        foreach ($old as $key => $oldQty) {
            $drop = $oldQty - ($new[$key] ?? 0);

            if ($drop <= 0) {
                continue;
            }

            [$roomId, $rentalId] = array_map('intval', explode(':', $key));

            $shortfall = [
                'room_id' => $roomId,
                'rental_id' => $rentalId,
                'drop' => $drop,
            ];

            if (count($oldContracts) > 1) {
                $shortfall['source_contract_id'] = $owners[$key];
            }

            $shortfalls[] = $shortfall;
        }

        return $shortfalls;
    }

    /**
     * Pak Hengky 15 Des 2026: yang ditambah renewal (qty baru - qty lama > 0) per ruangan+rental.
     *
     * @param  iterable<Contract>  $oldContracts
     * @return array<int, array{room_id: int, rental_id: int, quantity: int}>
     */
    public function resolveAdditions(Contract $newContract, iterable $oldContracts): array
    {
        $old = $this->previousQuantities($newContract, $oldContracts);

        $additions = [];
        foreach ($this->committedQuantities($newContract->id) as $key => $newQty) {
            $added = $newQty - ($old[$key] ?? 0);
            if ($added > 0) {
                [$roomId, $rentalId] = array_map('intval', explode(':', $key));
                $additions[] = ['room_id' => $roomId, 'rental_id' => $rentalId, 'quantity' => $added];
            }
        }

        return $additions;
    }

    /**
     * Qty kontrak lama per "roomId:rentalId" (semua sumber dijumlah), sesudah ganti rental
     * dengan unit yang sama dipindah ke rental barunya (pairSameUnitSwaps).
     *
     * @param  iterable<Contract>  $oldContracts
     */
    public function previousQuantities(Contract $newContract, iterable $oldContracts): array
    {
        $old = [];
        foreach ($oldContracts as $oldContract) {
            if ((int) $oldContract->id === (int) $newContract->id) {
                continue;
            }
            foreach ($this->committedQuantities($oldContract->id) as $key => $qty) {
                $old[$key] = ($old[$key] ?? 0) + $qty;
            }
        }

        return $this->pairSameUnitSwaps($old, $this->committedQuantities($newContract->id));
    }

    /**
     * Mas Topan 15 Des 2026 12.28: renewal yang mengganti rental di ruangan yang sama tetapi
     * unitnya sama (produk unit di BOM rental sama) bukan cabut + pasang, cukup lanjut
     * service / Job Check. Qty lama rental A dipindah ke rental B sebanyak yang berpasangan,
     * sehingga tidak muncul sebagai pengurangan (RV) maupun tambahan (IR).
     */
    private function pairSameUnitSwaps(array $old, array $new): array
    {
        $byRoom = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            [$roomId, $rentalId] = array_map('intval', explode(':', $key));
            $byRoom[$roomId][] = $rentalId;
        }

        foreach ($byRoom as $roomId => $rentalIds) {
            foreach ($rentalIds as $fromRental) {
                foreach ($rentalIds as $toRental) {
                    $fromKey = "{$roomId}:{$fromRental}";
                    $toKey = "{$roomId}:{$toRental}";
                    $drop = ($old[$fromKey] ?? 0) - ($new[$fromKey] ?? 0);
                    $add = ($new[$toKey] ?? 0) - ($old[$toKey] ?? 0);

                    if ($fromRental === $toRental || $drop <= 0 || $add <= 0) {
                        continue;
                    }

                    $unit = $this->unitSignature($fromRental);
                    if ($unit === '' || $unit !== $this->unitSignature($toRental)) {
                        continue;
                    }

                    $moved = min($drop, $add);
                    $old[$fromKey] -= $moved;
                    $old[$toKey] = ($old[$toKey] ?? 0) + $moved;
                }
            }
        }

        return $old;
    }

    /** Produk unit (kategori is_unit) di BOM rental, mis. "566" untuk W600. Kosong = tak diketahui. */
    private function unitSignature(int $rentalId): string
    {
        $this->unitSignatureTables ??= \Illuminate\Support\Facades\Schema::hasTable('rental_details')
            && \Illuminate\Support\Facades\Schema::hasTable('product_categories');

        if (! $this->unitSignatureTables) {
            return '';
        }

        return $this->unitSignatures[$rentalId] ??= DB::table('rental_details as d')
            ->leftJoin('master_products as p', 'p.id', '=', 'd.master_product_id')
            ->join('product_categories as c', 'c.id', '=', DB::raw('COALESCE(d.product_category_id, p.product_category_id)'))
            ->where('d.master_rental_id', $rentalId)
            ->whereNull('d.deleted_at')
            ->where('c.is_unit', true)
            ->whereNotNull('d.master_product_id')
            ->orderBy('d.master_product_id')
            ->pluck('d.master_product_id')
            ->unique()
            ->implode(',');
    }

    /** @var array<int, string> */
    private array $unitSignatures = [];

    private ?bool $unitSignatureTables = null;

    /**
     * Units the contract committed to, keyed "roomId:rentalId". Rows without a room cannot be
     * matched to anything on a wall, so they are skipped rather than guessed at.
     */
    public function committedQuantities(int $contractId): array
    {
        $quantities = [];

        ContractRental::where('contract_id', $contractId)
            ->get()
            ->each(function ($rental) use (&$quantities) {
                if (! $rental->room_id || ! $rental->master_rental_id) {
                    return;
                }

                // Unit fisik = qty bayar + Qty Free (rental yang seluruhnya free juga terpasang).
                $key = ((int) $rental->room_id) . ':' . ((int) $rental->master_rental_id);
                $quantities[$key] = ($quantities[$key] ?? 0)
                    + max(0, (int) $rental->quantity)
                    + max(0, (int) ceil((float) ($rental->qty_free ?? 0)));
            });

        return $quantities;
    }

    /**
     * The longest-installed units first: the client's rule for which of several identical
     * units comes off when a quantity is reduced. The technician can still swap on site.
     */
    private function unitsToRemove(Contract|array $oldContracts, int $roomId, int $rentalId, int $limit)
    {
        // Unit menyimpan contract_id kontrak yang MEMASANGnya (887d1643): setelah satu-dua kali
        // renewal, unit di ruangan ini masih ber-contract_id kontrak pertama di rantai. Dulu
        // hanya contract_id = kontrak lama langsung, jadi RV renewal kedua tidak menemukan unit.
        $sourceIds = collect(is_array($oldContracts) ? $oldContracts : [$oldContracts])
            ->map(fn ($contract) => (int) ($contract instanceof Contract ? $contract->id : $contract))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return UnitOnWall::whereIn('contract_id', Contract::unitOwnershipLineageIds($sourceIds))
            ->where('room_id', $roomId)
            ->where('rental_id', $rentalId)
            ->whereIn('status', self::ACTIVE_UNIT_STATUSES)
            ->orderByRaw('install_date IS NULL, install_date ASC')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** Ruangan+rental ini pernah tercatat di Unit On Wall (status apa pun) di rantai kontrak lama. */
    /**
     * Mas Topan 15 Des 2026 13.21 (MARS-CA/26-11/0001): kontrak yang unitnya tercatat di Unit On
     * Wall (ada baris UoW di ruangan mana pun) dianggap "tracked" - ruangan tanpa UoW memang tidak
     * pernah dipasang, jadi tidak perlu RV. Hanya kontrak tanpa UoW sama sekali (unit Catalyst)
     * yang RV-nya dibuat dari selisih qty kontrak.
     */
    private function unitOnWallTracked(array $oldContracts, int $roomId, int $rentalId): bool
    {
        $sourceIds = collect($oldContracts)->map(fn ($contract) => (int) $contract->id)->filter()->unique()->values()->all();

        return UnitOnWall::whereIn('contract_id', Contract::unitOwnershipLineageIds($sourceIds))->exists();
    }

    private function marker(Contract $oldContract, array $shortfall): string
    {
        return sprintf(
            '[renewal-removal:%d:%d:%d]',
            $oldContract->id,
            $shortfall['room_id'],
            $shortfall['rental_id']
        );
    }

    private function removeJobAlreadyRaised(Contract $oldContract, array $shortfall): bool
    {
        return JobSchedule::where('internal_notes', 'like', '%' . $this->marker($oldContract, $shortfall) . '%')->exists();
    }

    /**
     * One Remove Job Advice per renewal, reused across every dropped room.
     */
    private function resolveJobAdvice(Contract $newContract, Contract $oldContract): ?JobAdvice
    {
        $existing = JobAdvice::where('contract_id', $newContract->id)
            ->whereRaw('LOWER(type) = ?', ['remove'])
            ->where('reference_number', $oldContract->contract_number)
            ->first();

        if ($existing) {
            return $existing;
        }

        $number = $this->documentNumberService->generate('job_advice', null, null, $newContract->id);

        return JobAdvice::create([
            'job_advice_number' => $number,
            'type' => 'Remove',
            'contract_id' => $newContract->id,
            'customer_id' => $newContract->customer_id,
            'company_name' => $newContract->customer->name ?? null,
            'reference_number' => $oldContract->contract_number,
            'remark' => "Penarikan unit untuk ruangan/qty yang tidak dilanjutkan pada renewal {$newContract->contract_number} (dari {$oldContract->contract_number}).",
            'status' => 'approved',
            'date_approval' => now(),
            'with_invoicing' => false,
            'with_materials' => false,
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ]);
    }

    private function createRemoveJob(
        Contract $newContract,
        Contract $oldContract,
        JobAdvice $jobAdvice,
        array $shortfall,
        $units,
        int $quantity
    ): bool {
        $room = MasterRoom::find($shortfall['room_id']);
        $rental = MasterRental::find($shortfall['rental_id']);

        if (! $room || ! $rental) {
            Log::warning(sprintf(
                'Renewal %s: cannot raise Remove job, room %d or rental %d not found.',
                $newContract->contract_number,
                $shortfall['room_id'],
                $shortfall['rental_id']
            ));

            return false;
        }

        // The units are still in use until the old contract runs out, so the RV belongs on the
        // day the renewal takes over - not the day somebody happened to activate it.
        $scheduleDate = $newContract->start_date
            ? \Illuminate\Support\Carbon::parse($newContract->start_date)->toDateString()
            : now()->toDateString();

        $contractRoom = $oldContract->contractRooms()->where('room_id', $room->id)->first();

        return DB::transaction(function () use (
            $newContract, $oldContract, $jobAdvice, $shortfall, $units, $quantity, $room, $rental, $scheduleDate, $contractRoom
        ) {
            $jobNumber = $this->documentNumberService->generate(
                'remove',
                null,
                $room->building_id,
                null,
                null,
                null,
                null,
                null,
                $scheduleDate
            );

            $removeJob = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => 'remove',
                'status' => 'new_job',
                'job_advice_id' => $jobAdvice->id,
                'building_id' => $room->building_id,
                'building_name' => $room->building->building_name ?? null,
                'company_name' => $newContract->customer->name ?? null,
                'contract_number' => $oldContract->contract_number,
                'room_id' => $room->id,
                'room_name' => $room->room_name,
                'schedule_date' => $scheduleDate,
                'expected_date' => $scheduleDate,
                // Remove jobs take their units from Unit On Wall, never from Material Assign.
                'material_checked' => true,
                'material_checked_at' => now(),
                'internal_notes' => sprintf(
                    'Auto-created Remove job: renewal %s tidak melanjutkan %d unit "%s" di %s (kontrak lama %s). SN: %s. %s',
                    $newContract->contract_number,
                    $quantity,
                    $rental->rental_name,
                    $room->room_name,
                    $oldContract->contract_number,
                    $units->pluck('serial_number')->filter()->implode(', ') ?: '-',
                    $this->marker($oldContract, $shortfall)
                ),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ]);

            $jaRoom = JobAdviceRoom::create([
                'job_advice_id' => $jobAdvice->id,
                'contract_room_id' => $contractRoom?->id,
                'rental_product_id' => $rental->id,
                'room_name' => $room->room_name,
                'rental_name' => $rental->rental_name,
                'quantity' => $quantity,
                'qty_free' => 0,
                'status' => JobAdviceRoom::STATUS_SCHEDULED,
                // All three pointers name this Remove job. A NULL pointer means "belongs to
                // every job of this JA", which would leak this room into the other rooms'
                // Remove jobs raised by the same renewal.
                'install_job_schedule_id' => $removeJob->id,
                'service_job_schedule_id' => $removeJob->id,
                'remove_job_schedule_id' => $removeJob->id,
                'notes' => "Tidak dilanjutkan pada renewal {$newContract->contract_number}.",
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ]);

            JobScheduleRoom::create([
                'job_schedule_id' => $removeJob->id,
                'job_advice_room_id' => $jaRoom->id,
                'room_name' => $room->room_name,
                'room_id' => $room->id,
                'status' => JobScheduleRoom::STATUS_PENDING,
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ]);

            Log::info("Renewal {$newContract->contract_number}: Remove job {$jobNumber} raised for {$quantity} unit(s) in {$room->room_name}.");

            return true;
        });
    }

    private function actorId(): ?int
    {
        return auth()->id() ?? User::query()->value('id');
    }
}
