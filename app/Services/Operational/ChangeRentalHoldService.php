<?php

namespace App\Services\Operational;

use App\Models\JobSchedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 3 Des 2026: setelah JA Change Rental di-post (job Ganti Rental + job Remove rental lama
 * terbit), semua job lain di ruangan itu di-HOLD - Material Assign dan pengerjaan dikunci -
 * sampai job Ganti Rental DAN job Remove-nya selesai (Done Job + BA). Sesudah itu
 * ChangeRentalCompletionService membatalkan baris rental lama di job yang belum jalan dan
 * menggantinya dengan rental baru, lalu hold lepas sendiri.
 *
 * Hold tidak disimpan sebagai status: ia dibaca dari job Remove yang dibuat saat post
 * (penanda [change-rental-pre:..]) dan belum ditandai diterapkan ([change-rental-applied:..]).
 * Job milik JA Change Rental itu sendiri (Ganti Rental & Remove) tidak pernah di-hold.
 */
class ChangeRentalHoldService
{
    private const CLOSED_STATUSES = ['done_job', 'completed', 'selesai', 'cancelled', 'undone', 'suspend', 'dpf'];

    /** @var Collection<string, array{job_advice_ids: list<int>, job_advice_numbers: string, remove_jobs: string}>|null */
    private ?Collection $holds = null;

    /**
     * Hold yang sedang berlaku, per "contract_id:master_room_id".
     */
    public function activeHolds(): Collection
    {
        if ($this->holds !== null) {
            return $this->holds;
        }

        try {
            return $this->holds = $this->loadHolds();
        } catch (\Throwable $e) {
            // Gagal membaca hold tidak boleh mengunci pekerjaan lapangan.
            Log::warning('Change Rental hold: gagal membaca hold aktif: '.$e->getMessage());

            return $this->holds = collect();
        }
    }

    private function loadHolds(): Collection
    {
        if (! Schema::hasTable('job_schedules') || ! Schema::hasColumn('job_schedules', 'internal_notes')) {
            return collect();
        }

        return JobSchedule::query()
            ->with('jobAdvice:id,contract_id,job_advice_number')
            ->whereIn(DB::raw('LOWER(type)'), ['remove', 'removal'])
            ->where('internal_notes', 'like', '%[change-rental-pre:%')
            ->where('internal_notes', 'not like', '%[change-rental-applied:%')
            ->where(DB::raw('LOWER(status)'), '!=', 'cancelled')
            ->get(['id', 'job_number', 'job_advice_id', 'room_id', 'status', 'internal_notes'])
            ->filter(fn ($rv) => $rv->room_id && $rv->jobAdvice?->contract_id)
            ->groupBy(fn ($rv) => $this->key((int) $rv->jobAdvice->contract_id, (int) $rv->room_id))
            ->map(fn (Collection $removeJobs) => [
                'job_advice_ids' => $removeJobs->pluck('job_advice_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                'job_advice_numbers' => $removeJobs->pluck('jobAdvice.job_advice_number')->filter()->unique()->implode(', '),
                'remove_jobs' => $removeJobs->pluck('job_number')->filter()->unique()->implode(', '),
            ]);
    }

    public function flush(): void
    {
        $this->holds = null;
    }

    public function isRoomHeld(?int $contractId, ?int $masterRoomId, ?JobSchedule $job = null): bool
    {
        return $this->holdFor($contractId, $masterRoomId, $job) !== null;
    }

    /**
     * Alasan job tidak boleh dikerjakan / di-Material Assign karena Ganti Rental, atau null.
     * $requireAll mengikuti ContractRoomSuspensionService::jobBlockReason.
     */
    public function jobBlockReason(?JobSchedule $job, bool $requireAll = true): ?string
    {
        if (! $job || $this->activeHolds()->isEmpty()) {
            return null;
        }

        $states = $this->jobRoomStates($job);
        $held = $states->filter(fn ($state) => $state['hold'] !== null);
        if ($held->isEmpty() || ($requireAll && $held->count() < $states->count())) {
            return null;
        }

        $names = $held->pluck('name')->filter()->unique()->implode(', ');
        $advices = $held->pluck('hold.job_advice_numbers')->filter()->unique()->implode(', ');

        return ($requireAll ? 'Semua room job ini' : 'Ada room yang')
            .' sedang di-HOLD karena Ganti Rental'.($advices ? " ({$advices})" : '')
            .($names ? " - {$names}" : '')
            .'. Job bisa dilanjutkan setelah job Ganti Rental dan job Remove-nya selesai.';
    }

    /**
     * @return array{rooms: string, job_advices: string, all_rooms: bool}|null
     */
    public function jobHoldBadge(?JobSchedule $job): ?array
    {
        if (! $job || $this->activeHolds()->isEmpty()) {
            return null;
        }

        $states = $this->jobRoomStates($job);
        $held = $states->filter(fn ($state) => $state['hold'] !== null);
        if ($held->isEmpty()) {
            return null;
        }

        return [
            'rooms' => $held->pluck('name')->filter()->unique()->implode(', '),
            'job_advices' => $held->pluck('hold.job_advice_numbers')->filter()->unique()->implode(', '),
            'all_rooms' => $held->count() === $states->count(),
        ];
    }

    public function isJobScheduleRoomHeld($jobScheduleRoom, ?JobSchedule $job = null): bool
    {
        if (! $jobScheduleRoom || $this->activeHolds()->isEmpty()) {
            return false;
        }

        $job = $job ?: $jobScheduleRoom->jobSchedule;
        if (! $job) {
            return false;
        }

        $job->loadMissing('jobAdvice');

        return $this->isRoomHeld(
            $job->jobAdvice?->contract_id ? (int) $job->jobAdvice->contract_id : null,
            $this->masterRoomId($jobScheduleRoom, $job),
            $job
        );
    }

    private function holdFor(?int $contractId, ?int $masterRoomId, ?JobSchedule $job): ?array
    {
        if (! $contractId || ! $masterRoomId) {
            return null;
        }

        $hold = $this->activeHolds()->get($this->key($contractId, $masterRoomId));
        if (! $hold) {
            return null;
        }

        // Job yang sudah selesai / batal tidak perlu (dan tidak bisa) di-hold.
        if ($job && in_array(strtolower(trim((string) $job->status)), self::CLOSED_STATUSES, true)) {
            return null;
        }

        // Job Ganti Rental & Remove milik JA Change Rental itu sendiri tetap jalan.
        if ($job && in_array((int) $job->job_advice_id, $hold['job_advice_ids'], true)) {
            return null;
        }

        return $hold;
    }

    /** @return Collection<int, array{name: ?string, hold: ?array}> */
    private function jobRoomStates(JobSchedule $job): Collection
    {
        $job->loadMissing(['jobScheduleRooms.jobAdviceRoom.contractRoom.room', 'jobScheduleRooms.room', 'jobAdvice']);
        $contractId = $job->jobAdvice?->contract_id ? (int) $job->jobAdvice->contract_id : null;

        $rooms = $job->jobScheduleRooms->reject(fn ($room) => $room->status === 'cancelled');
        if ($rooms->isNotEmpty()) {
            return $rooms->map(fn ($room) => [
                'name' => $room->jobAdviceRoom?->contractRoom?->room?->room_name ?? $room->room?->room_name ?? $room->room_name,
                'hold' => $this->holdFor($contractId, $this->masterRoomId($room, $job), $job),
            ])->values();
        }

        if ($job->room_id) {
            return collect([[
                'name' => $job->room_name,
                'hold' => $this->holdFor($contractId, (int) $job->room_id, $job),
            ]]);
        }

        return collect();
    }

    private function masterRoomId($jobScheduleRoom, JobSchedule $job): ?int
    {
        $roomId = $jobScheduleRoom->room_id
            ?? $jobScheduleRoom->jobAdviceRoom?->contractRoom?->room_id
            ?? $job->room_id;

        return $roomId ? (int) $roomId : null;
    }

    private function key(int $contractId, int $masterRoomId): string
    {
        return $contractId.':'.$masterRoomId;
    }
}
