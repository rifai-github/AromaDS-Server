<?php

namespace App\Services\Operational;

use App\Models\ContractRental;
use App\Models\JobAdvice;
use App\Models\JobAdviceRoom;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Models\JobScheduleRoomRental;
use App\Models\MasterRental;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Applies the contract-side effects of a Change Rental (Ganti Rental) Job Advice.
 *
 * Alur (aturan tim 3 Des 2026):
 *   1. JA di-post: job Ganti Rental (CU) terbit, dan per rental yang berubah langsung terbit
 *      job Remove (RV) untuk unit lama. Rental yang sama tapi qty-nya berubah (2 → 1) juga
 *      dianggap berubah: RV menarik SEMUA unit lama, CU memasang qty baru.
 *      Saat itu juga dicatat periode service berikutnya yang belum jalan: CU MENGGANTIKAN
 *      periode itu (bukan kunjungan tambahan).
 *   2. Selama CU atau RV belum selesai, semua job lain di ruangan itu di-HOLD
 *      (ChangeRentalHoldService: Material Assign & pengerjaan dikunci).
 *   3. Setelah CU DAN RV selesai: kontrak pindah ke rental/qty baru, rental lama di job service
 *      ruangan itu yang belum jalan di-cancel, dan diganti rental baru. Periode yang digantikan
 *      CU hanya di-cancel. Hold lepas sendiri.
 *
 * Job service berisi banyak ruangan; rental per ruangan ada di job_schedule_room_rentals.
 * Karena itu yang di-cancel/diganti adalah rental-nya di ruangan itu, bukan seluruh job; job
 * baru ikut cancel bila tak ada ruangan/rental yang tersisa.
 *
 * NOTE on job types: a "Change Rental" Job Advice (type `change_rental`) generates a
 * JobSchedule whose type is normalised to `change`, the SAME schedule type a "Change Unit"
 * JA produces. Only the Job Advice type separates them, so every gate here is keyed on the
 * JA type — a Change Unit swaps the physical device while keeping the rental.
 */
class ChangeRentalCompletionService
{
    private const CHANGE_SCHEDULE_TYPES = ['change', 'change_rental', 'change_unit'];

    private const COMPLETED_STATUSES = ['done_job', 'completed', 'selesai'];

    private const SERVICE_SCHEDULE_TYPES = ['service', 'servis', 'service_first', 'service_routine'];

    private const OPEN_SCHEDULE_STATUSES_EXCLUDED = ['done_job', 'completed', 'selesai', 'cancelled', 'undone'];

    /** Job yang sudah jalan di lapangan (atau terkunci) tidak diubah rental-nya. */
    private const STARTED_SCHEDULE_STATUSES = [
        'done_job', 'completed', 'selesai', 'cancelled', 'undone',
        'in_progress', 'barang_diambil', 'teknisi_tiba_dilokasi', 'teknisi_sedang_pengerjaan',
        'teknisi_selesai_pengerjaan', 'meninggalkan_lokasi', 'suspend', 'dpf', 'force_majeure',
    ];

    public const KIND_NONE = 'none';

    public const KIND_QUANTITY = 'quantity';

    public const KIND_RENTAL = 'rental';

    /** Tim 4 Des 2026 (PDF): rental lama diganti seluruhnya oleh satu/lebih rental baru berharga. */
    public const KIND_REPLACE = 'replace';

    private ?bool $pivotAvailable = null;

    private ?bool $groupColumnsAvailable = null;

    public function __construct(private DocumentNumberService $documentNumberService) {}

    /**
     * Is this schedule the field job of a Change Rental Job Advice?
     */
    public static function isChangeRentalJob(?JobSchedule $job, $jobAdvice = null): bool
    {
        if (! $job) {
            return false;
        }

        $type = strtolower(trim(str_replace([' ', '-'], '_', (string) $job->type)));
        if (! in_array($type, self::CHANGE_SCHEDULE_TYPES, true)) {
            return false;
        }

        $jobAdvice = $jobAdvice ?: $job->jobAdvice;
        $jaType = strtolower(trim(str_replace([' ', '-'], '_', (string) ($jobAdvice->type ?? ''))));

        return $jaType === 'change_rental';
    }

    /**
     * Baris kontrak (rental lama) yang diganti oleh baris JA Change Rental ini.
     */
    public function oldContractLineFor(JobAdviceRoom $jaRoom): ?ContractRental
    {
        $jaRoom->loadMissing(['jobAdvice', 'contractRoom']);
        $roomId = $jaRoom->contractRoom?->room_id;
        if (! $jaRoom->jobAdvice?->contract_id || ! $roomId) {
            return null;
        }

        return $this->sourceContractRental($jaRoom->jobAdvice, $jaRoom, (int) $roomId);
    }

    /** Harga rental lama = total baris kontrak (fallback harga satuan x qty). */
    public static function contractLineTotal(?ContractRental $line): float
    {
        if (! $line) {
            return 0.0;
        }

        $total = (float) ($line->total_price ?? 0);

        return round($total > 0 ? $total : (float) ($line->unit_price ?? 0) * (float) ($line->quantity ?? 0), 2);
    }

    /**
     * Rental baru dari satu baris JA Change Rental: baris utama + baris tambahan.
     *
     * @return Collection<int, JobAdviceRoom>
     */
    public function newRentalRows(JobAdviceRoom $jaRoom): Collection
    {
        $rows = collect([$jaRoom]);
        if ($this->groupColumnsAvailable()) {
            $rows = $rows->merge(JobAdviceRoom::with('rentalProduct')->where('change_parent_id', $jaRoom->id)->orderBy('id')->get());
        }

        return $rows->values();
    }

    /** Baris JA ini diisi lewat modal Change Rental baru (berharga / punya rental tambahan). */
    private function isPricedChange(JobAdviceRoom $jaRoom): bool
    {
        return $this->groupColumnsAvailable()
            && ($jaRoom->unit_price !== null || JobAdviceRoom::where('change_parent_id', $jaRoom->id)->exists());
    }

    private function groupColumnsAvailable(): bool
    {
        return $this->groupColumnsAvailable ??= Schema::hasColumn('job_advice_rooms', 'change_parent_id')
            && Schema::hasColumn('job_advice_rooms', 'unit_price');
    }

    /**
     * Tim 30 Nov 2026: Remove job rental lama dibuat BERSAMAAN dengan job Change Rental saat Job
     * Advice di-post, supaya teknisi bisa mencabut rental lama lalu memasang rental baru dalam
     * satu kunjungan. Tim 3 Des 2026: sekaligus mencatat periode service yang digantikan CU.
     *
     * @return list<JobSchedule> Remove job yang dibuat
     */
    public function createRemoveJobsForNewChangeJob(?JobSchedule $changeJob, $jobAdvice = null): array
    {
        if (! $changeJob) {
            return [];
        }

        $jobAdvice = $jobAdvice ?: $changeJob->jobAdvice;
        if (! self::isChangeRentalJob($changeJob, $jobAdvice) || ! $jobAdvice?->contract_id) {
            return [];
        }

        $created = [];
        $changedRoomIds = [];

        foreach ($this->changeJobRooms($changeJob) as [$newJaRoom, $roomId]) {
            $newRental = $newJaRoom->rentalProduct;
            if (! $newRental || ! $roomId || $this->existingRemoveJob($newJaRoom)) {
                continue;
            }

            try {
                $removeJob = DB::transaction(function () use ($changeJob, $jobAdvice, $newJaRoom, $newRental, $roomId) {
                    [$replacedJaRoom, , $contractRental, $oldRental] = $this->resolveReplacedRental($jobAdvice, $newJaRoom, $roomId, (int) $newRental->id);
                    $kind = $this->changeKind($newJaRoom, $newRental, $contractRental, $oldRental);

                    if ($kind === self::KIND_NONE || ! $oldRental) {
                        return null;
                    }

                    return $this->createRemoveJobForReplacedRental(
                        $changeJob,
                        $jobAdvice,
                        $newJaRoom,
                        $replacedJaRoom,
                        $oldRental,
                        $roomId,
                        max(1, (int) ($newJaRoom->quantity ?: 1)),
                        true,
                        in_array($kind, [self::KIND_QUANTITY, self::KIND_REPLACE], true) ? $contractRental : null
                    );
                });
            } catch (\Throwable $e) {
                // Job Change Rental tetap terbit; Remove job masih dibuat saat job itu selesai.
                Log::error("Change Rental job {$changeJob->job_number}: gagal membuat Remove job awal untuk JA room {$newJaRoom->id}: ".$e->getMessage());
                $removeJob = null;
            }

            if ($removeJob) {
                $created[] = $removeJob;
                $changedRoomIds[$roomId] = true;
            }
        }

        foreach (array_keys($changedRoomIds) as $roomId) {
            try {
                $this->recordReplacedServicePeriod($changeJob, $jobAdvice, (int) $roomId);
            } catch (\Throwable $e) {
                Log::error("Change Rental job {$changeJob->job_number}: gagal mencatat periode service yang digantikan untuk room {$roomId}: ".$e->getMessage());
            }
        }

        return $created;
    }

    /**
     * Entry point: safe to call for ANY completed job. It no-ops unless the job is a completed
     * Change Rental job or the Remove job of one, and it is idempotent per changed rental.
     */
    public function handleCompletedJob(?JobSchedule $job, $jobAdvice = null): void
    {
        if (! $job) {
            return;
        }

        if (! in_array(strtolower(trim((string) $job->status)), self::COMPLETED_STATUSES, true)) {
            return;
        }

        $jobAdvice = $jobAdvice ?: $job->jobAdvice;

        if (! self::isChangeRentalJob($job, $jobAdvice)) {
            $this->handleCompletedRemoveJob($job);

            return;
        }

        if (! $jobAdvice->contract_id) {
            Log::warning("Change Rental job {$job->job_number}: JA {$jobAdvice->job_advice_number} has no contract. Skipping rental change.");

            return;
        }

        foreach ($this->changeJobRooms($job, true) as [$newJaRoom, $roomId]) {
            $this->applySafely($job, $jobAdvice, $newJaRoom, $roomId);
        }
    }

    /**
     * Job Remove hasil Ganti Rental selesai: bila job Ganti Rental-nya sudah selesai juga,
     * perubahan kontrak & job service diterapkan sekarang.
     */
    private function handleCompletedRemoveJob(JobSchedule $removeJob): void
    {
        if (! in_array(strtolower(trim((string) $removeJob->type)), ['remove', 'removal'], true)) {
            return;
        }

        if (! preg_match('/\[change-rental-pre:(\d+)\]/', (string) $removeJob->internal_notes, $match)) {
            $this->dropRemovedRoomsFromOpenServices($removeJob);

            return;
        }

        $newJaRoom = JobAdviceRoom::with(['rentalProduct', 'contractRoom', 'jobAdvice'])->find((int) $match[1]);
        $changeAdvice = $newJaRoom?->jobAdvice;
        if (! $newJaRoom || ! $changeAdvice?->contract_id) {
            return;
        }

        $changeJob = $this->changeJobFor($newJaRoom, $changeAdvice);
        if (! $changeJob || ! in_array(strtolower(trim((string) $changeJob->status)), self::COMPLETED_STATUSES, true)) {
            return;
        }

        $roomId = $removeJob->room_id ?: ($newJaRoom->contractRoom?->room_id ?? $newJaRoom->room_id);
        if ($roomId) {
            $this->applySafely($changeJob, $changeAdvice, $newJaRoom, (int) $roomId);
        }
    }

    /**
     * Hengky 11 Des 2026 (MDN-AG/26-07/0011): Job Remove dari JA Remove selesai, tapi job service
     * berikutnya masih memuat ruangan itu. Rental yang di-remove dilepas dari job service yang
     * belum jalan; job yang tak punya ruangan lagi dibatalkan. Kontrak tidak diubah di sini.
     */
    private function dropRemovedRoomsFromOpenServices(JobSchedule $removeJob): void
    {
        $removeAdvice = $removeJob->jobAdvice;
        $contract = $removeAdvice?->contract;
        if (! $contract || strtolower(trim((string) $removeAdvice->type)) !== 'remove') {
            return;
        }

        // JA Remove dari renewal merujuk kontrak lama; job service kontrak baru sudah sesuai renewal.
        if ($removeAdvice->reference_number && $removeAdvice->reference_number !== $contract->contract_number) {
            return;
        }

        // Hanya rental yang seluruh qty-nya di ruangan itu ikut di-remove; remove sebagian unit
        // tetap menyisakan unit yang harus di-service.
        $removedRentalsByRoom = $removeAdvice->rooms()
            ->with('contractRoom')
            ->get()
            ->groupBy(fn (JobAdviceRoom $room) => (int) ($room->contractRoom?->room_id ?? $room->room_id))
            ->map(fn ($rooms, $roomId) => $rooms
                ->groupBy(fn (JobAdviceRoom $room) => (int) $room->rental_product_id)
                ->filter(fn ($rentalRooms, $rentalId) => $rentalId > 0
                    && $rentalRooms->sum(fn (JobAdviceRoom $room) => max(1, (int) $room->quantity))
                        >= (int) ContractRental::where('contract_id', $contract->id)
                            ->where('room_id', $roomId)
                            ->where('master_rental_id', $rentalId)
                            ->sum('quantity'))
                ->keys()
                ->map(fn ($id) => (int) $id)
                ->all());

        $roomIds = JobScheduleRoom::where('job_schedule_id', $removeJob->id)->pluck('room_id')
            ->push($removeJob->room_id)->filter()->map(fn ($id) => (int) $id)->unique();
        $note = 'Di-remove lewat '.($removeJob->job_number ?: $removeAdvice->job_advice_number).'.';
        $touchedJobIds = [];

        foreach ($roomIds as $roomId) {
            $rentalIds = $removedRentalsByRoom->get($roomId, []);
            if ($rentalIds === []) {
                continue;
            }

            foreach ($this->openServiceScheduleRooms($removeAdvice, $roomId, self::STARTED_SCHEDULE_STATUSES) as $scheduleRoom) {
                $links = JobAdviceRoom::whereIn('id', $this->rentalLinkIds($scheduleRoom))->get();
                $removed = $links->filter(fn (JobAdviceRoom $room) => in_array((int) $room->rental_product_id, $rentalIds, true));
                if ($removed->isEmpty()) {
                    continue;
                }

                $this->swapRentalLinks($scheduleRoom, $links, $removed, collect(), $note);
                $touchedJobIds[(int) $scheduleRoom->job_schedule_id] = true;
            }
        }

        foreach (array_keys($touchedJobIds) as $jobId) {
            $this->cancelJobWithoutRooms($jobId, $note);
        }

        if ($touchedJobIds !== []) {
            Log::info("Job Remove {$removeJob->job_number}: ruangan di-remove dilepas dari ".count($touchedJobIds).' job service yang belum jalan.', [
                'remove_job_id' => $removeJob->id,
                'room_ids' => $roomIds->values()->all(),
                'service_job_ids' => array_keys($touchedJobIds),
            ]);
        }
    }

    private function applySafely(JobSchedule $job, JobAdvice $jobAdvice, JobAdviceRoom $newJaRoom, int $roomId): void
    {
        try {
            DB::transaction(fn () => $this->applyForRoom($job, $jobAdvice, $newJaRoom, $roomId));
        } catch (\Throwable $e) {
            // Never let this break the technician's completion flow — the job itself is
            // already done; a failed rental swap is repairable, a rolled back completion is not.
            Log::error("Change Rental job {$job->job_number}: failed to apply rental change for JA room {$newJaRoom->id}: ".$e->getMessage());
        }
    }

    /**
     * JA rooms carried by a Change Rental job, with the physical room each belongs to. A room
     * row can carry several rentals through job_schedule_room_rentals.
     *
     * @return list<array{0: JobAdviceRoom, 1: int}>
     */
    private function changeJobRooms(JobSchedule $changeJob, bool $completedOnly = false): array
    {
        $scheduleRooms = JobScheduleRoom::where('job_schedule_id', $changeJob->id)
            ->when($completedOnly, fn ($query) => $query->where('status', JobScheduleRoom::STATUS_COMPLETED))
            ->get();

        $pivot = $this->pivotAvailable()
            ? JobScheduleRoomRental::whereIn('job_schedule_room_id', $scheduleRooms->pluck('id'))->get()->groupBy('job_schedule_room_id')
            : collect();

        $result = [];
        $seen = [];
        foreach ($scheduleRooms as $scheduleRoom) {
            $jaRoomIds = collect([$scheduleRoom->job_advice_room_id])
                ->merge(($pivot[$scheduleRoom->id] ?? collect())->pluck('job_advice_room_id'))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique();

            foreach ($jaRoomIds as $jaRoomId) {
                if (isset($seen[$jaRoomId])) {
                    continue;
                }
                $seen[$jaRoomId] = true;

                $jaRoom = JobAdviceRoom::with(['rentalProduct', 'contractRoom'])->find($jaRoomId);
                if (! $jaRoom || (int) $jaRoom->job_advice_id !== (int) $changeJob->job_advice_id) {
                    continue;
                }

                // Rental baru tambahan ikut diproses lewat baris JA utamanya.
                if ($jaRoom->change_parent_id) {
                    continue;
                }

                $roomId = $jaRoom->contractRoom?->room_id ?? $jaRoom->room_id ?? $scheduleRoom->room_id;
                if ($roomId) {
                    $result[] = [$jaRoom, (int) $roomId];
                }
            }
        }

        return $result;
    }

    private function changeJobFor(JobAdviceRoom $newJaRoom, JobAdvice $changeAdvice): ?JobSchedule
    {
        $scheduleIds = JobScheduleRoom::where('job_advice_room_id', $newJaRoom->id)->pluck('job_schedule_id');
        if ($this->pivotAvailable()) {
            $scheduleIds = $scheduleIds->merge(
                JobScheduleRoom::whereIn('id', JobScheduleRoomRental::where('job_advice_room_id', $newJaRoom->id)->pluck('job_schedule_room_id'))
                    ->pluck('job_schedule_id')
            );
        }

        return JobSchedule::whereIn('id', $scheduleIds->unique())
            ->where('job_advice_id', $changeAdvice->id)
            ->get()
            ->first(fn ($job) => self::isChangeRentalJob($job, $changeAdvice));
    }

    private function applyForRoom(JobSchedule $job, JobAdvice $jobAdvice, JobAdviceRoom $newJaRoom, int $roomId): void
    {
        $newRental = $newJaRoom->rentalProduct;

        if (! $newRental) {
            Log::warning("Change Rental job {$job->job_number}: JA room {$newJaRoom->id} has no rental_product_id. Skipping.");

            return;
        }

        if ($this->alreadyApplied($newJaRoom)) {
            return;
        }

        [$replacedJaRoom, , $contractRental, $oldRental] = $this->resolveReplacedRental($jobAdvice, $newJaRoom, $roomId, (int) $newRental->id);
        $kind = $this->changeKind($newJaRoom, $newRental, $contractRental, $oldRental);

        if ($kind === self::KIND_NONE) {
            // Rental ini tidak berubah tapi ikut dikerjakan di kunjungan CU (install + service),
            // jadi di periode yang digantikan CU ia tidak perlu dikunjungi lagi.
            $this->replaceOpenServices($job, $jobAdvice, $roomId, $contractRental, $oldRental, [], true);

            return;
        }

        // Tim 3 Des 2026: dengan Remove job yang dibuat saat post, perubahan baru diterapkan
        // setelah job Ganti Rental DAN job Remove-nya selesai; sampai itu ruangan di-HOLD.
        $removeJob = $this->existingRemoveJob($newJaRoom);
        if ($removeJob && $this->isPreCreated($removeJob, $newJaRoom)
            && ! in_array(strtolower(trim((string) $removeJob->status)), self::COMPLETED_STATUSES, true)) {
            Log::info("Change Rental job {$job->job_number}: JA room {$newJaRoom->id} waits for Remove job {$removeJob->job_number} before the contract changes.");

            return;
        }

        $oldRentalId = $oldRental?->id;

        if ($kind === self::KIND_REPLACE) {
            // Tim 4 Des 2026 (PDF): baris kontrak lama diganti seluruhnya oleh rental baru
            // berharga. Baris kontraknya dipakai untuk rental baru pertama, rental tambahan
            // mendapat baris kontrak sendiri.
            $lines = $this->replaceContractLine($jobAdvice, $roomId, $contractRental, $newJaRoom);
        } elseif ($kind === self::KIND_QUANTITY) {
            // Rental sama, hanya qty yang berubah (contoh 2 → 1): semua unit lama ditarik RV,
            // CU memasang qty baru; baris kontraknya cukup ganti qty.
            $quantity = max(0, (float) ($newJaRoom->quantity ?? 0));
            $qtyFree = max(0, (float) ($newJaRoom->qty_free ?? 0));
            $contractRental->update([
                'quantity' => $quantity,
                'qty_free' => $qtyFree,
                'total_price' => (float) ($contractRental->unit_price ?? 0) * $quantity,
                'updated_by' => $this->actorId(),
            ]);
            $lines = [$contractRental->fresh()];
        } else {
            // How much of the line is actually moving. A room can hold several units of the
            // same rental and the customer may swap only some of them (QA 6 Sep 2026).
            $changedQuantity = max(1, (int) ($newJaRoom->quantity ?: 1));
            $lineQuantity = (int) ($contractRental?->quantity ?: $replacedJaRoom?->quantity ?: 0);
            $remainingQuantity = $lineQuantity > $changedQuantity ? $lineQuantity - $changedQuantity : 0;

            $newContractRental = $this->syncContractRental(
                $jobAdvice,
                $roomId,
                $contractRental,
                $newRental,
                $newJaRoom,
                $changedQuantity,
                $remainingQuantity
            );

            $lines = array_values(array_filter([
                $newContractRental,
                $remainingQuantity > 0 ? $contractRental?->fresh() : null,
            ]));
        }

        if ($removeJob) {
            $this->markRemoveJobApplied($removeJob, $newJaRoom);
        } elseif ($oldRental) {
            // JA lama (sebelum 30 Nov) belum punya Remove job: buat sekarang.
            $removeJob = $this->createRemoveJobForReplacedRental(
                $job,
                $jobAdvice,
                $newJaRoom,
                $replacedJaRoom,
                $oldRental,
                $roomId,
                max(1, (int) ($newJaRoom->quantity ?: 1)),
                false,
                in_array($kind, [self::KIND_QUANTITY, self::KIND_REPLACE], true) ? $contractRental : null
            );
        } else {
            Log::warning("Change Rental job {$job->job_number}: could not identify the replaced rental for room {$roomId}. No Remove job created.");
        }

        // Done last: matches the old rental by id captured before the contract moved.
        $this->replaceOpenServices(
            $job,
            $jobAdvice,
            $roomId,
            $contractRental,
            $oldRentalId ? MasterRental::find($oldRentalId) : null,
            $lines
        );

        Log::info(sprintf(
            'Change Rental job %s: room %d %s rental %s to %s%s.',
            $job->job_number,
            $roomId,
            $kind === self::KIND_QUANTITY ? 'changed the quantity of' : ($kind === self::KIND_REPLACE ? 'replaced' : 'moved from'),
            $oldRental?->rental_name ?? '(unknown)',
            $kind === self::KIND_QUANTITY ? (float) $newJaRoom->quantity.' unit(s)' : $newRental->rental_name,
            $removeJob ? ", Remove job {$removeJob->job_number}" : ''
        ));
    }

    /**
     * none: rental & qty sama dengan kontrak (ruangan ikut di JA tapi tak diubah),
     * quantity: rental sama, qty berubah, rental: rental lain.
     */
    private function changeKind(JobAdviceRoom $newJaRoom, MasterRental $newRental, ?ContractRental $contractRental, ?MasterRental $oldRental): string
    {
        if ($contractRental && $this->isPricedChange($newJaRoom)) {
            $rows = $this->newRentalRows($newJaRoom);
            $unchanged = $rows->count() === 1
                && (int) $contractRental->master_rental_id === (int) $newRental->id
                && abs((float) $contractRental->quantity - (float) $newJaRoom->quantity) < 0.0001
                && abs((float) ($contractRental->qty_free ?? 0) - (float) ($newJaRoom->qty_free ?? 0)) < 0.0001
                && ($newJaRoom->unit_price === null || abs((float) $contractRental->unit_price - (float) $newJaRoom->unit_price) < 0.005);

            return $unchanged ? self::KIND_NONE : self::KIND_REPLACE;
        }

        if (! $oldRental || (int) $oldRental->id !== (int) $newRental->id) {
            return self::KIND_RENTAL;
        }

        if (! $contractRental) {
            return self::KIND_NONE;
        }

        $sameQuantity = abs((float) $contractRental->quantity - (float) $newJaRoom->quantity) < 0.0001
            && abs((float) ($contractRental->qty_free ?? 0) - (float) ($newJaRoom->qty_free ?? 0)) < 0.0001;

        return $sameQuantity ? self::KIND_NONE : self::KIND_QUANTITY;
    }

    /**
     * The Remove job carries a marker tying it back to the Change Rental JA room, so a
     * re-completion (undone → done again, offline replay, sibling propagation) never
     * applies the same change twice.
     */
    private function alreadyApplied(JobAdviceRoom $newJaRoom): bool
    {
        $removeJob = $this->existingRemoveJob($newJaRoom);
        if (! $removeJob) {
            return false;
        }

        // Remove job yang dibuat saat post (Tim 30 Nov 2026) belum berarti kontrak sudah pindah;
        // baru dianggap diterapkan setelah ditandai.
        return ! $this->isPreCreated($removeJob, $newJaRoom)
            || str_contains((string) $removeJob->internal_notes, $this->appliedMarker($newJaRoom));
    }

    private function isPreCreated(JobSchedule $removeJob, JobAdviceRoom $newJaRoom): bool
    {
        return str_contains((string) $removeJob->internal_notes, $this->preCreatedMarker($newJaRoom));
    }

    private function existingRemoveJob(JobAdviceRoom $newJaRoom): ?JobSchedule
    {
        return JobSchedule::whereIn(DB::raw('LOWER(type)'), ['remove', 'removal'])
            ->where('internal_notes', 'like', '%'.$this->changeMarker($newJaRoom).'%')
            ->whereNotIn(DB::raw('LOWER(status)'), ['cancelled'])
            ->orderBy('id')
            ->first();
    }

    private function markRemoveJobApplied(JobSchedule $removeJob, JobAdviceRoom $newJaRoom): void
    {
        $marker = $this->appliedMarker($newJaRoom);
        if (str_contains((string) $removeJob->internal_notes, $marker)) {
            return;
        }

        $removeJob->forceFill(['internal_notes' => trim($removeJob->internal_notes.' '.$marker)])->save();
    }

    private function changeMarker(JobAdviceRoom $newJaRoom): string
    {
        return "[change-rental-room:{$newJaRoom->id}]";
    }

    private function preCreatedMarker(JobAdviceRoom $newJaRoom): string
    {
        return "[change-rental-pre:{$newJaRoom->id}]";
    }

    private function appliedMarker(JobAdviceRoom $newJaRoom): string
    {
        return "[change-rental-applied:{$newJaRoom->id}]";
    }

    /**
     * Tim 3 Des 2026: "Ketika CU di-approve, catat bahwa CU ini menggantikan periode SERVICE
     * berikutnya". Periode itu = job service ruangan ini yang paling awal dan belum jalan. Job
     * service pertama (service_first) tidak diganti: dari situlah periode berikutnya dibuat.
     */
    private function recordReplacedServicePeriod(JobSchedule $changeJob, JobAdvice $jobAdvice, int $roomId): void
    {
        $changeJob->refresh();
        if (str_contains((string) $changeJob->internal_notes, $this->replacesMarkerPrefix($roomId))) {
            return;
        }

        $candidates = $this->openServiceScheduleRooms($jobAdvice, $roomId, self::STARTED_SCHEDULE_STATUSES)
            ->map->jobSchedule
            ->filter()
            ->unique('id')
            ->reject(fn ($job) => strtolower((string) $job->type) === 'service_first');

        if ($candidates->isEmpty()) {
            return;
        }

        $dateOf = fn ($job) => ($date = $job->reschedule_date ?? $job->schedule_date)
            ? \Illuminate\Support\Carbon::parse($date)->toDateString()
            : '9999-12-31';

        // Periode lama yang lewat tanggal tapi tak pernah dikerjakan bukan "periode berikutnya":
        // mulai dari bulan job Ganti Rental (fallback: yang paling awal).
        $anchor = \Illuminate\Support\Carbon::parse($changeJob->schedule_date ?? $jobAdvice->expected_date ?? now())->startOfMonth()->toDateString();
        $upcoming = $candidates->filter(fn ($job) => $dateOf($job) >= $anchor);
        if ($upcoming->isNotEmpty()) {
            $candidates = $upcoming;
        }

        $firstDate = $candidates->map($dateOf)->sort()->first();
        $replaced = $candidates->filter(fn ($job) => $dateOf($job) === $firstDate)->values();

        $label = $replaced->map(fn ($job) => trim(($job->period ? 'periode '.$job->period.' ' : '').'('.($job->job_number ?: '#'.$job->id).')'))->implode(', ');

        $changeJob->forceFill([
            'internal_notes' => trim($changeJob->internal_notes.' Menggantikan service '.$label.'. '
                .$this->replacesMarkerPrefix($roomId).$replaced->pluck('id')->implode(',').']'),
        ])->save();
    }

    private function replacesMarkerPrefix(int $roomId): string
    {
        return "[change-rental-replaces:{$roomId}:";
    }

    /** @return list<int> */
    private function replacedServiceJobIds(JobSchedule $changeJob, int $roomId): array
    {
        $prefix = preg_quote($this->replacesMarkerPrefix($roomId), '/');
        if (! preg_match('/'.$prefix.'([\d,]+)\]/', (string) $changeJob->fresh()?->internal_notes, $match)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $match[1]))));
    }

    /**
     * Rental lama yang digantikan di ruangan ini.
     *
     * Baris JA Change Rental membawa contract_rental_id baris kontrak asalnya (ditambah lewat
     * "Add Rooms"), jadi itulah sumber pasangan yang pasti. Dulu pasangannya ditebak dari
     * "rental lain di ruangan ini", sehingga di ruangan dengan 2 rental, baris yang TIDAK diubah
     * bisa dipasangkan dengan rental lain dan menimpanya.
     *
     * @return array{0: ?JobAdviceRoom, 1: ?UnitOnWall, 2: ?ContractRental, 3: ?MasterRental}
     */
    private function resolveReplacedRental(JobAdvice $jobAdvice, JobAdviceRoom $newJaRoom, int $roomId, int $newRentalId): array
    {
        $sourceLine = $this->sourceContractRental($jobAdvice, $newJaRoom, $roomId);
        if ($sourceLine) {
            $oldRental = $sourceLine->masterRental;
            $replacedJaRoom = $this->openServiceJobAdviceRooms($jobAdvice, $roomId)
                ->reject(fn ($room) => (int) $room->id === (int) $newJaRoom->id)
                ->sortByDesc('id')
                ->first(fn ($room) => $this->jobAdviceRoomMatchesLine($room, (int) $sourceLine->id, $oldRental));
            $replacedUnit = UnitOnWall::where('room_id', $roomId)
                ->where('contract_id', $jobAdvice->contract_id)
                ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall'])
                ->where('rental_id', $sourceLine->master_rental_id)
                ->orderByDesc('id')
                ->first();

            return [$replacedJaRoom, $replacedUnit, $sourceLine, $oldRental];
        }

        $replacedJaRoom = $this->resolveReplacedJobAdviceRoom($jobAdvice, $newJaRoom, $roomId, $newRentalId);
        $replacedUnit = $this->resolveReplacedUnitOnWall($jobAdvice, $roomId, $newRentalId);
        $contractRental = $this->resolveContractRental($jobAdvice, $roomId, $replacedJaRoom, $replacedUnit);

        $oldRental = $replacedJaRoom?->rentalProduct
            ?? ($replacedUnit?->rental_id ? MasterRental::find($replacedUnit->rental_id) : null)
            ?? $contractRental?->masterRental;

        return [$replacedJaRoom, $replacedUnit, $contractRental, $oldRental];
    }

    private function sourceContractRental(JobAdvice $jobAdvice, JobAdviceRoom $newJaRoom, int $roomId): ?ContractRental
    {
        if (! $newJaRoom->contract_rental_id) {
            // Baris dari form Create JA tidak membawa contract_rental_id. Pasangannya pasti bila
            // ruangan itu hanya punya satu baris kontrak, atau ada baris dengan rental yang sama
            // (rental tak diubah / hanya qty). Disimpan supaya langkah berikutnya memakai yang sama.
            $lines = ContractRental::with('masterRental')
                ->where('contract_id', $jobAdvice->contract_id)
                ->where('room_id', $roomId)
                ->get();
            $line = $lines->count() === 1
                ? $lines->first()
                : $lines->where('master_rental_id', $newJaRoom->rental_product_id)->sortBy('id')->first();

            if ($line) {
                $newJaRoom->forceFill(['contract_rental_id' => $line->id])->save();
            }

            return $line;
        }

        $line = ContractRental::with('masterRental')->find($newJaRoom->contract_rental_id);
        if (! $line || (int) $line->contract_id !== (int) $jobAdvice->contract_id) {
            return null;
        }

        return ! $line->room_id || (int) $line->room_id === $roomId ? $line : null;
    }

    private function jobAdviceRoomMatchesLine(JobAdviceRoom $room, ?int $lineId, ?MasterRental $oldRental): bool
    {
        if ($lineId && $room->contract_rental_id) {
            return (int) $room->contract_rental_id === $lineId;
        }

        return $oldRental && (int) $room->rental_product_id === (int) $oldRental->id;
    }

    /**
     * The job_advice_rooms row that still carries the OLD rental for this physical room (legacy
     * path for JA rows without contract_rental_id).
     */
    private function resolveReplacedJobAdviceRoom(JobAdvice $jobAdvice, JobAdviceRoom $newJaRoom, int $roomId, int $newRentalId): ?JobAdviceRoom
    {
        $fromServices = $this->openServiceJobAdviceRooms($jobAdvice, $roomId)
            ->reject(fn ($room) => (int) $room->id === (int) $newJaRoom->id || (int) $room->rental_product_id === $newRentalId)
            ->sortByDesc('id')
            ->first();

        if ($fromServices) {
            return $fromServices;
        }

        $replacedUnit = $this->resolveReplacedUnitOnWall($jobAdvice, $roomId, $newRentalId);

        if ($replacedUnit && $replacedUnit->install_job_schedule_id) {
            $installJaRoomIds = JobScheduleRoom::where('job_schedule_id', $replacedUnit->install_job_schedule_id)
                ->whereNotNull('job_advice_room_id')
                ->pluck('job_advice_room_id');

            $fromUnit = JobAdviceRoom::with('rentalProduct')
                ->whereIn('id', $installJaRoomIds)
                ->where('id', '!=', $newJaRoom->id)
                ->where('rental_product_id', $replacedUnit->rental_id)
                ->orderByDesc('id')
                ->first();

            if ($fromUnit) {
                return $fromUnit;
            }
        }

        // Last resort: another JA of the same contract that installed into this room.
        return JobAdviceRoom::with('rentalProduct')
            ->where('contract_room_id', $newJaRoom->contract_room_id)
            ->where('id', '!=', $newJaRoom->id)
            ->where('job_advice_id', '!=', $newJaRoom->job_advice_id)
            ->where('rental_product_id', '!=', $newRentalId)
            ->whereNotNull('install_job_schedule_id')
            ->orderByDesc('id')
            ->first();
    }

    private function resolveReplacedUnitOnWall(JobAdvice $jobAdvice, int $roomId, int $newRentalId): ?UnitOnWall
    {
        return UnitOnWall::where('room_id', $roomId)
            ->where('contract_id', $jobAdvice->contract_id)
            ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall'])
            ->where(function ($query) use ($newRentalId) {
                $query->whereNull('rental_id')->orWhere('rental_id', '!=', $newRentalId);
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * job_advice_rooms feeding every service period of this room that has NOT run yet, across
     * every Job Advice of the contract (row pointer + job_schedule_room_rentals).
     *
     * @return Collection<int, JobAdviceRoom>
     */
    private function openServiceJobAdviceRooms(JobAdvice $jobAdvice, int $roomId): Collection
    {
        $ids = collect();
        foreach ($this->openServiceScheduleRooms($jobAdvice, $roomId) as $scheduleRoom) {
            $ids = $ids->merge($this->rentalLinkIds($scheduleRoom));
        }

        return JobAdviceRoom::with('rentalProduct')->whereIn('id', $ids->unique())->get();
    }

    /**
     * job_schedule_rooms of every service period of this room that has not run yet.
     *
     * @return Collection<int, JobScheduleRoom>
     */
    private function openServiceScheduleRooms(JobAdvice $jobAdvice, int $roomId, array $excludedStatuses = self::OPEN_SCHEDULE_STATUSES_EXCLUDED): Collection
    {
        $contractJobAdviceIds = JobAdvice::where('contract_id', $jobAdvice->contract_id)->pluck('id');

        return JobScheduleRoom::with('jobSchedule')
            ->where('room_id', $roomId)
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', JobScheduleRoom::STATUS_CANCELLED))
            ->whereHas('jobSchedule', function ($query) use ($contractJobAdviceIds, $excludedStatuses) {
                $query->whereIn('job_advice_id', $contractJobAdviceIds)
                    ->whereIn(DB::raw('LOWER(type)'), self::SERVICE_SCHEDULE_TYPES)
                    ->whereNotIn(DB::raw('LOWER(status)'), $excludedStatuses);
            })
            ->orderBy('job_schedule_id')
            ->get();
    }

    /** @return Collection<int, int> job_advice_rooms.id dibawa baris ruangan ini */
    private function rentalLinkIds(JobScheduleRoom $scheduleRoom): Collection
    {
        $ids = $this->pivotAvailable()
            ? JobScheduleRoomRental::where('job_schedule_room_id', $scheduleRoom->id)->pluck('job_advice_room_id')
            : collect();

        return $ids->push($scheduleRoom->job_advice_room_id)->filter()->map(fn ($id) => (int) $id)->unique()->values();
    }

    private function resolveContractRental(JobAdvice $jobAdvice, int $roomId, ?JobAdviceRoom $replacedJaRoom, ?UnitOnWall $replacedUnit): ?ContractRental
    {
        $base = fn () => ContractRental::where('contract_id', $jobAdvice->contract_id)->where('room_id', $roomId);

        if ($replacedJaRoom?->contract_rental_id) {
            $byId = ContractRental::find($replacedJaRoom->contract_rental_id);
            if ($byId && (int) $byId->contract_id === (int) $jobAdvice->contract_id) {
                return $byId;
            }
        }

        foreach ([$replacedJaRoom?->rental_product_id, $replacedUnit?->rental_id] as $rentalId) {
            if (! $rentalId) {
                continue;
            }

            $match = $base()->where('master_rental_id', $rentalId)->first();
            if ($match) {
                return $match;
            }
        }

        return $base()->first();
    }

    /**
     * Tim 4 Des 2026 (PDF): rental lama diganti rental baru (1 atau lebih) dengan harga yang
     * diketik di JA. Baris kontrak lama dipakai untuk rental baru pertama; rental tambahan
     * mendapat baris kontrak baru, yang id-nya disimpan ke baris JA-nya.
     *
     * @return list<ContractRental>
     */
    private function replaceContractLine(JobAdvice $jobAdvice, int $roomId, ?ContractRental $contractRental, JobAdviceRoom $newJaRoom): array
    {
        $lines = [];
        foreach ($this->newRentalRows($newJaRoom) as $index => $row) {
            $quantity = max(0, (float) ($row->quantity ?? 0));
            $unitPrice = (float) ($row->unit_price ?? $contractRental?->unit_price ?? 0);
            $payload = [
                'master_rental_id' => $row->rental_product_id,
                'quantity' => $quantity,
                'qty_free' => max(0, (float) ($row->qty_free ?? 0)),
                'unit_price' => $unitPrice,
                'total_price' => round($unitPrice * $quantity, 2),
                'updated_by' => $this->actorId(),
            ];

            if ($index === 0 && $contractRental) {
                if ((int) $contractRental->master_rental_id !== (int) $row->rental_product_id) {
                    // Alias lama menamai rental lama.
                    $payload['rental_alias'] = null;
                }
                $contractRental->update($payload);
                $lines[] = $contractRental->fresh();

                continue;
            }

            $line = ContractRental::create(array_merge($payload, [
                'contract_id' => $jobAdvice->contract_id,
                'room_id' => $roomId,
                'created_by' => $this->actorId(),
            ]));
            $row->forceFill(['contract_rental_id' => $line->id])->save();
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Point the contract at the new rental. The contract row is updated in place: it is
     * what invoicing reads for the NEXT period, and already-issued invoices keep their own
     * snapshot in invoice_rental_details.
     *
     * When only part of a multi-unit line moves, the old row is kept at the remaining
     * quantity and the new rental gets a row of its own instead.
     *
     * @return ContractRental|null the row the NEW rental now lives on
     */
    private function syncContractRental(
        JobAdvice $jobAdvice,
        int $roomId,
        ?ContractRental $contractRental,
        MasterRental $newRental,
        JobAdviceRoom $newJaRoom,
        int $changedQuantity = 1,
        int $remainingQuantity = 0
    ): ?ContractRental {
        $quantity = max(1, $changedQuantity);
        $qtyFree = (int) ($newJaRoom->qty_free ?? $contractRental?->qty_free ?? 0);

        // The Change Rental JA has no negotiated price of its own, so the new rental's
        // master price is the only automatic source. Keep the contract's existing price
        // when the master rental has none (all master prices are 0 on a fresh bootstrap).
        $unitPrice = (float) ($newRental->monthly_price ?? 0);
        if ($unitPrice <= 0) {
            $unitPrice = (float) ($contractRental?->unit_price ?? 0);
        }

        $payload = [
            'master_rental_id' => $newRental->id,
            // The old alias described the old rental; drop it so displays fall back to the
            // real (new) rental name instead of silently keeping the replaced label.
            'rental_alias' => null,
            'quantity' => $quantity,
            'qty_free' => $qtyFree,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice * $quantity,
            'updated_by' => $this->actorId(),
        ];

        if ($contractRental && $remainingQuantity > 0) {
            $oldUnitPrice = (float) ($contractRental->unit_price ?? 0);

            $contractRental->update([
                'quantity' => $remainingQuantity,
                'total_price' => $oldUnitPrice * $remainingQuantity,
                'updated_by' => $this->actorId(),
            ]);

            return ContractRental::create(array_merge($payload, [
                'contract_id' => $jobAdvice->contract_id,
                'room_id' => $roomId,
                'created_by' => $this->actorId(),
            ]));
        }

        if ($contractRental) {
            $contractRental->update($payload);

            return $contractRental;
        }

        return ContractRental::create(array_merge($payload, [
            'contract_id' => $jobAdvice->contract_id,
            'room_id' => $roomId,
            'created_by' => $this->actorId(),
        ]));
    }

    /**
     * Tim 3 Des 2026: rental lama di job service ruangan ini yang BELUM jalan di-cancel, lalu
     * diganti rental baru (baris kontrak $lines). Di periode yang digantikan CU, rental lama
     * hanya di-cancel. Job yang sudah jalan tidak disentuh.
     *
     * Baris rental lama di job_advice_rooms dibiarkan apa adanya (riwayat job yang di-cancel
     * tetap menunjukkan rental lama); rental baru mendapat baris job_advice_rooms sendiri di
     * JA yang sama, ditautkan ke job lewat job_schedule_room_rentals.
     *
     * @param  list<ContractRental>  $lines
     */
    private function replaceOpenServices(
        JobSchedule $changeJob,
        JobAdvice $jobAdvice,
        int $roomId,
        ?ContractRental $sourceLine,
        ?MasterRental $oldRental,
        array $lines,
        bool $replacedPeriodOnly = false
    ): void {
        if (! $sourceLine && ! $oldRental) {
            return;
        }

        $replacedJobIds = $this->replacedServiceJobIds($changeJob, $roomId);
        if ($replacedPeriodOnly && $replacedJobIds === []) {
            return;
        }

        $sourceLineId = $sourceLine?->id;
        $newRooms = [];
        $touchedJobIds = [];
        $reason = 'Ganti Rental '.($changeJob->job_number ?: $jobAdvice->job_advice_number);

        foreach ($this->openServiceScheduleRooms($jobAdvice, $roomId, self::STARTED_SCHEDULE_STATUSES) as $scheduleRoom) {
            $isReplacedPeriod = in_array((int) $scheduleRoom->job_schedule_id, $replacedJobIds, true);
            if ($replacedPeriodOnly && ! $isReplacedPeriod) {
                continue;
            }

            $links = JobAdviceRoom::whereIn('id', $this->rentalLinkIds($scheduleRoom))->get();
            $matched = $links->filter(fn ($room) => $this->jobAdviceRoomMatchesLine($room, $sourceLineId ? (int) $sourceLineId : null, $oldRental));

            if ($matched->isEmpty()) {
                continue;
            }

            $template = $matched->first();
            $replacements = collect();
            if (! $isReplacedPeriod) {
                foreach ($lines as $line) {
                    $key = $template->job_advice_id.':'.$line->id;
                    $newRooms[$key] ??= $this->jobAdviceRoomForLine($template, $line, $changeJob);
                    $replacements->push($newRooms[$key]);
                }
            }

            $this->swapRentalLinks($scheduleRoom, $links, $matched, $replacements, $isReplacedPeriod
                ? "Digantikan {$reason}."
                : "Rental diganti lewat {$reason}.");
            $touchedJobIds[(int) $scheduleRoom->job_schedule_id] = $isReplacedPeriod;
        }

        foreach ($touchedJobIds as $jobId => $isReplacedPeriod) {
            $this->cancelJobWithoutRooms((int) $jobId, $isReplacedPeriod ? "Digantikan {$reason}." : "Semua rental diganti lewat {$reason}.");
        }

        foreach ($newRooms as $room) {
            $latest = $this->pivotAvailable()
                ? JobScheduleRoomRental::where('job_schedule_room_rentals.job_advice_room_id', $room->id)
                    ->join('job_schedule_rooms', 'job_schedule_rooms.id', '=', 'job_schedule_room_rentals.job_schedule_room_id')
                    ->whereNull('job_schedule_rooms.deleted_at')
                    ->max('job_schedule_rooms.job_schedule_id')
                : JobScheduleRoom::where('job_advice_room_id', $room->id)->max('job_schedule_id');
            if ($latest) {
                $room->forceFill(['service_job_schedule_id' => (int) $latest])->save();
            }
        }
    }

    /**
     * Baris job_advice_rooms baru untuk rental hasil perubahan, di JA yang sama dengan baris
     * rental lama (supaya job service tetap milik JA/kontrak yang sama).
     */
    private function jobAdviceRoomForLine(JobAdviceRoom $template, ContractRental $line, JobSchedule $changeJob): JobAdviceRoom
    {
        $rental = MasterRental::find($line->master_rental_id);

        $room = $template->replicate();
        $room->fill([
            'contract_rental_id' => $line->id,
            'rental_product_id' => $line->master_rental_id,
            'rental_name' => $rental?->rental_name ?? $template->rental_name,
            'quantity' => (int) round((float) $line->quantity),
            'qty_free' => (float) ($line->qty_free ?? 0),
            'status' => JobAdviceRoom::STATUS_SCHEDULED,
            'notes' => 'Rental dari Ganti Rental '.($changeJob->job_number ?: $changeJob->jobAdvice?->job_advice_number ?: '#'.$changeJob->id).'.',
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ]);
        $room->save();

        return $room;
    }

    /**
     * @param  Collection<int, JobAdviceRoom>  $links  rental yang sekarang dibawa baris ini
     * @param  Collection<int, JobAdviceRoom>  $removed
     * @param  Collection<int, JobAdviceRoom>  $added
     */
    private function swapRentalLinks(JobScheduleRoom $scheduleRoom, Collection $links, Collection $removed, Collection $added, string $note): void
    {
        $removedIds = $removed->pluck('id')->map(fn ($id) => (int) $id)->all();
        $remaining = $links->reject(fn ($room) => in_array((int) $room->id, $removedIds, true))
            ->merge($added)
            ->unique('id')
            ->values();

        if ($this->pivotAvailable()) {
            JobScheduleRoomRental::where('job_schedule_room_id', $scheduleRoom->id)
                ->whereIn('job_advice_room_id', $removedIds)
                ->get()
                ->each->delete();
        }

        if ($remaining->isEmpty()) {
            $scheduleRoom->forceFill([
                'status' => JobScheduleRoom::STATUS_CANCELLED,
                'notes' => trim(($scheduleRoom->notes ? $scheduleRoom->notes.' ' : '').$note),
                'updated_by' => $this->actorId(),
            ])->save();
            $scheduleRoom->delete();

            return;
        }

        $primaryId = in_array((int) $scheduleRoom->job_advice_room_id, $removedIds, true) || ! $scheduleRoom->job_advice_room_id
            ? (int) $remaining->first()->id
            : (int) $scheduleRoom->job_advice_room_id;

        if ($this->pivotAvailable()) {
            foreach ($remaining as $room) {
                JobScheduleRoomRental::updateOrCreate(
                    ['job_schedule_room_id' => $scheduleRoom->id, 'job_advice_room_id' => $room->id],
                    ['is_primary' => (int) $room->id === $primaryId]
                );
            }
        } else {
            // Tanpa tabel pivot: satu baris ruangan per rental tambahan.
            foreach ($added->reject(fn ($room) => (int) $room->id === $primaryId) as $room) {
                JobScheduleRoom::firstOrCreate(
                    ['job_schedule_id' => $scheduleRoom->job_schedule_id, 'job_advice_room_id' => $room->id],
                    [
                        'room_name' => $scheduleRoom->room_name,
                        'room_id' => $scheduleRoom->room_id,
                        'status' => JobScheduleRoom::STATUS_PENDING,
                        'created_by' => $this->actorId(),
                        'updated_by' => $this->actorId(),
                    ]
                );
            }
        }

        $scheduleRoom->forceFill([
            'job_advice_room_id' => $primaryId,
            'notes' => trim(($scheduleRoom->notes ? $scheduleRoom->notes.' ' : '').$note),
            'updated_by' => $this->actorId(),
        ])->save();
    }

    private function cancelJobWithoutRooms(int $jobId, string $note): void
    {
        if (JobScheduleRoom::where('job_schedule_id', $jobId)->exists()) {
            return;
        }

        $job = JobSchedule::find($jobId);
        if (! $job || strtolower((string) $job->status) === 'cancelled') {
            return;
        }

        $job->forceFill([
            'status' => 'cancelled',
            'internal_notes' => trim($job->internal_notes.' '.$note),
            'updated_by' => $this->actorId(),
        ])->save();
    }

    /**
     * Create the RV job that takes the replaced unit off the wall and back into stock.
     *
     * The replaced rental is frozen onto a dedicated job_advice_rooms row instead of being
     * read from the room's live row, because JobScheduleController::autoRemoveUnitOnWall()
     * picks which unit to pull by `unit_on_walls.rental_id = jobAdviceRoom.rentalProduct->id`.
     *
     * $wholeLine (qty-only change): every unit of the old line comes off the wall.
     */
    private function createRemoveJobForReplacedRental(
        JobSchedule $changeJob,
        JobAdvice $jobAdvice,
        JobAdviceRoom $newJaRoom,
        ?JobAdviceRoom $replacedJaRoom,
        MasterRental $oldRental,
        int $roomId,
        int $changedQuantity = 1,
        bool $preCreated = false,
        ?ContractRental $wholeLine = null
    ): ?JobSchedule {
        $scheduleDate = $changeJob->schedule_date ?? now()->toDateString();

        $jobNumber = $this->documentNumberService->generate(
            'remove',
            null,
            $changeJob->building_id,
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
            // Dibuat bersamaan saat post: ikut status job Change Rental-nya.
            'status' => $preCreated ? ($changeJob->status ?: 'scheduled') : 'new_job',
            'job_advice_id' => $jobAdvice->id,
            'building_id' => $changeJob->building_id,
            'building_name' => $changeJob->building_name,
            'company_name' => $changeJob->company_name,
            'contract_number' => $changeJob->contract_number,
            'quotation_number' => $changeJob->quotation_number,
            'room_id' => $roomId,
            'room_name' => $newJaRoom->room_name,
            'schedule_date' => $scheduleDate,
            'expected_date' => $scheduleDate,
            // Remove jobs take their units from Unit On Wall, never from Material Assign.
            'material_checked' => true,
            'material_checked_at' => now(),
            'internal_notes' => sprintf(
                'Auto-created Remove job for rental "%s" %s by Change Rental %s (JA %s). %s%s',
                $oldRental->rental_name,
                $wholeLine ? 'replaced (all units)' : 'replaced',
                $changeJob->job_number,
                $jobAdvice->job_advice_number,
                $this->changeMarker($newJaRoom),
                $preCreated ? ' '.$this->preCreatedMarker($newJaRoom) : ''
            ),
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ]);

        $removalJaRoom = JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'contract_room_id' => $newJaRoom->contract_room_id,
            'contract_rental_id' => $wholeLine?->id ?? $replacedJaRoom?->contract_rental_id,
            'rental_product_id' => $oldRental->id,
            'room_name' => $newJaRoom->room_name,
            'rental_name' => $oldRental->rental_name,
            // Only the units that were actually swapped come off the wall (QA 6 Sep 2026,
            // SBY-RV/26-09/0006). A qty-only change pulls the whole old line (Tim 3 Des 2026).
            'quantity' => $wholeLine
                ? max(1, (int) round((float) $wholeLine->quantity))
                : max(1, min($changedQuantity, (int) ($replacedJaRoom?->quantity ?: $changedQuantity))),
            'qty_free' => $wholeLine ? (float) ($wholeLine->qty_free ?? 0) : (int) ($replacedJaRoom?->qty_free ?? 0),
            'status' => JobAdviceRoom::STATUS_SCHEDULED,
            // All three pointers deliberately name the Remove job: this row exists only to
            // hand the replaced rental to that job (a NULL pointer means "every job of this JA").
            'install_job_schedule_id' => $removeJob->id,
            'service_job_schedule_id' => $removeJob->id,
            'remove_job_schedule_id' => $removeJob->id,
            'notes' => "Rental lama, digantikan oleh Change Rental {$changeJob->job_number}.",
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ]);

        $scheduleRoom = JobScheduleRoom::create([
            'job_schedule_id' => $removeJob->id,
            'job_advice_room_id' => $removalJaRoom->id,
            'room_name' => $newJaRoom->room_name,
            'room_id' => $roomId,
            'status' => JobScheduleRoom::STATUS_PENDING,
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ]);

        if ($this->pivotAvailable()) {
            JobScheduleRoomRental::create([
                'job_schedule_room_id' => $scheduleRoom->id,
                'job_advice_room_id' => $removalJaRoom->id,
                'is_primary' => true,
            ]);
        }

        return $removeJob;
    }

    private function pivotAvailable(): bool
    {
        return $this->pivotAvailable ??= Schema::hasTable('job_schedule_room_rentals');
    }

    private function actorId(): ?int
    {
        return auth()->id() ?? User::query()->value('id');
    }
}
