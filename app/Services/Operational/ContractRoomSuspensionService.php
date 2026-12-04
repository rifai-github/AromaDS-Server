<?php

namespace App\Services\Operational;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractRoom;
use App\Models\ContractRoomSuspension;
use App\Models\JobAdviceRoom;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MOM 19 Nov 2026 p6: Suspend/Unsuspend ROOM kontrak. Room yang sedang di-suspend terkunci:
 * job-nya tidak boleh dikerjakan di aplikasi teknisi maupun web sampai di-unsuspend. Setiap
 * aksi dicatat (contract_room_suspensions + audit log).
 *
 * Bukan status job 'suspend' yang lama (job selesai tanpa invoice).
 */
class ContractRoomSuspensionService
{
    /** @var array<string, bool> cache per request: "contract_room_id|tanggal" => suspended */
    private array $roomCache = [];

    private ?bool $tableExists = null;

    /**
     * @param  array<int>  $contractRoomIds
     * @return int jumlah room yang baru di-suspend
     */
    public function suspend(Contract $contract, array $contractRoomIds, string $suspendDate, ?int $userId = null, ?string $notes = null): int
    {
        $rooms = $this->contractRooms($contract, $contractRoomIds);
        $date = Carbon::parse($suspendDate)->toDateString();
        $created = 0;

        DB::transaction(function () use ($rooms, $contract, $date, $userId, $notes, &$created) {
            foreach ($rooms as $room) {
                // Hanya suspensi tanpa tanggal unsuspend yang diperbarui; periode yang sudah
                // ditutup (punya unsuspend_date) tetap, suspend baru = periode baru.
                $open = ContractRoomSuspension::query()
                    ->where('contract_room_id', $room->id)
                    ->openEnded()
                    ->first();

                if ($open) {
                    // UAT 24 Nov 2026: suspend ulang dengan tanggal lain dulu diam-diam
                    // diabaikan; kini tanggal suspensi yang masih terbuka diperbarui.
                    $oldDate = $open->suspend_date?->toDateString();
                    if ($oldDate !== $date) {
                        $open->update(['suspend_date' => $date, 'notes' => $notes ?? $open->notes]);
                        AuditLog::log('contract_room_suspend_date_changed', $open, ['suspend_date' => $oldDate], [
                            'contract_number' => $contract->contract_number,
                            'contract_room_id' => $room->id,
                            'room' => $room->room?->room_name,
                            'suspend_date' => $date,
                        ], $userId);
                        $created++;
                    }

                    continue;
                }

                $suspension = ContractRoomSuspension::create([
                    'contract_id' => $contract->id,
                    'contract_room_id' => $room->id,
                    'room_id' => $room->room_id,
                    'suspend_date' => $date,
                    'suspended_by' => $userId,
                    'suspended_at' => now(),
                    'notes' => $notes,
                ]);

                AuditLog::log('contract_room_suspended', $suspension, null, [
                    'contract_number' => $contract->contract_number,
                    'contract_room_id' => $room->id,
                    'room' => $room->room?->room_name,
                    'suspend_date' => $date,
                ], $userId);

                $created++;
            }
        });

        $this->roomCache = [];

        return $created;
    }

    /**
     * 3 Des 2026: unsuspend MULAI TANGGAL tertentu (default hari ini). Job room mulai tanggal itu
     * jalan lagi; job di periode suspend (suspend_date s.d. sehari sebelum unsuspend) tetap
     * terkunci. Tanggal sebelum tanggal suspend = suspend dibatalkan seluruhnya. Unsuspend ulang
     * pada room yang unsuspend-nya masih terjadwal = ganti tanggalnya.
     *
     * @param  array<int>  $contractRoomIds
     * @return int jumlah room yang di-unsuspend
     */
    public function unsuspend(Contract $contract, array $contractRoomIds, ?int $userId = null, ?string $unsuspendDate = null): int
    {
        $rooms = $this->contractRooms($contract, $contractRoomIds);
        $date = Carbon::parse($unsuspendDate ?: now())->toDateString();
        $released = 0;

        DB::transaction(function () use ($rooms, $contract, $userId, $date, &$released) {
            $suspensions = ContractRoomSuspension::query()
                ->whereIn('contract_room_id', $rooms->pluck('id'))
                ->open()
                ->get();

            // Tim 4 Des 2026 (uji Pak Hengky): tanggal unsuspend sebelum tanggal suspend dulu
            // diterima lalu dicatat sama dengan tanggal suspend. Sekarang ditolak seluruhnya.
            foreach ($suspensions as $suspension) {
                $suspendDate = $suspension->suspend_date?->toDateString();
                if ($suspendDate && $date < $suspendDate) {
                    throw new \InvalidArgumentException(sprintf(
                        'Tanggal unsuspend (%s) tidak boleh sebelum tanggal suspend (%s)%s.',
                        self::formatDate($date),
                        self::formatDate($suspendDate),
                        $suspension->contractRoom?->room?->room_name ? ' untuk room '.$suspension->contractRoom->room->room_name : ''
                    ));
                }
            }

            foreach ($suspensions as $suspension) {
                $suspendDate = $suspension->suspend_date?->toDateString();
                $effectiveDate = $date;
                $oldUnsuspendDate = $suspension->unsuspend_date?->toDateString();

                $suspension->update([
                    'unsuspend_date' => $effectiveDate,
                    'unsuspended_by' => $userId,
                    'unsuspended_at' => now(),
                ]);

                AuditLog::log('contract_room_unsuspended', $suspension, [
                    'suspend_date' => $suspendDate,
                    'unsuspend_date' => $oldUnsuspendDate,
                ], [
                    'contract_number' => $contract->contract_number,
                    'contract_room_id' => $suspension->contract_room_id,
                    'unsuspend_date' => $effectiveDate,
                ], $userId);

                $released++;
            }
        });

        $this->roomCache = [];

        return $released;
    }

    /**
     * Tim 4 Des 2026: tanggal suspend/unsuspend ditampilkan "1 Januari 2027", bukan 01/01/2027.
     */
    public static function formatDate($date): string
    {
        if (! $date) {
            return '-';
        }

        return Carbon::parse($date)->locale('id')->translatedFormat('j F Y');
    }

    /** Suspensi terbuka (aktif atau terjadwal) per contract_room_id untuk satu kontrak. */
    public function openSuspensionsForContract(Contract $contract): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        return ContractRoomSuspension::query()
            ->where('contract_id', $contract->id)
            ->open()
            ->get()
            ->keyBy('contract_room_id');
    }

    public function isContractRoomSuspended(?int $contractRoomId, $date = null): bool
    {
        if (! $contractRoomId || ! $this->available()) {
            return false;
        }

        $cacheKey = $contractRoomId.'|'.$this->dateKey($date);
        if (array_key_exists($cacheKey, $this->roomCache)) {
            return (bool) $this->roomCache[$cacheKey];
        }

        $suspended = ContractRoomSuspension::query()
            ->where('contract_room_id', $contractRoomId)
            ->inEffect($date)
            ->exists();

        $this->roomCache[$cacheKey] = $suspended;

        return $suspended;
    }

    /** Fallback untuk baris tanpa contract_room_id: kontrak + master room. */
    public function isMasterRoomSuspended(?int $contractId, ?int $masterRoomId, $date = null): bool
    {
        if (! $contractId || ! $masterRoomId || ! $this->available()) {
            return false;
        }

        return ContractRoomSuspension::query()
            ->where('contract_id', $contractId)
            ->where('room_id', $masterRoomId)
            ->inEffect($date)
            ->exists();
    }

    /**
     * UAT 24 Nov 2026: suspensi berlaku untuk job yang TANGGAL JOB-nya >= tanggal suspend,
     * bukan dibandingkan dengan hari ini. Kasus klien: suspend per 2 Feb -> job 23 Feb,
     * 23 Mar, dst langsung terkunci walau sekarang masih November; job sebelum 2 Feb tetap
     * jalan. $job (atau $date) menentukan tanggalnya; tanpa keduanya dipakai hari ini.
     */
    public function isJobAdviceRoomSuspended(?JobAdviceRoom $room, ?JobSchedule $job = null, $date = null): bool
    {
        if (! $room || ! $this->available()) {
            return false;
        }

        $date ??= $this->jobEffectiveDate($job);

        if ($room->contract_room_id) {
            return $this->isContractRoomSuspended((int) $room->contract_room_id, $date);
        }

        $contractId = $room->jobAdvice?->contract_id;
        $masterRoomId = $room->contractRoom?->room_id ?? $room->quotationRoom?->room_id ?? null;

        return $this->isMasterRoomSuspended($contractId ? (int) $contractId : null, $masterRoomId ? (int) $masterRoomId : null, $date);
    }

    public function isJobScheduleRoomSuspended(?JobScheduleRoom $room, ?JobSchedule $job = null): bool
    {
        if (! $room || ! $this->available()) {
            return false;
        }

        $job ??= $room->jobSchedule;
        $date = $this->jobEffectiveDate($job);

        if ($room->jobAdviceRoom && $this->isJobAdviceRoomSuspended($room->jobAdviceRoom, null, $date)) {
            return true;
        }

        $contractId = $job?->jobAdvice?->contract_id;

        return $this->isMasterRoomSuspended($contractId ? (int) $contractId : null, $room->room_id ? (int) $room->room_id : null, $date);
    }

    /** Tanggal yang menentukan apakah suspensi mengenai job: reschedule, lalu jadwal. */
    public function jobEffectiveDate(?JobSchedule $job): ?string
    {
        $date = $job?->reschedule_date ?? $job?->schedule_date;

        return $date ? Carbon::parse($date)->toDateString() : null;
    }

    /**
     * Suspensi room yang mengenai job ini, untuk badge di daftar/detail Job Schedule.
     *
     * @return array{rooms: string, since: string}|null
     */
    public function jobSuspensionBadge(?JobSchedule $job): ?array
    {
        if (! $job || ! $this->available()) {
            return null;
        }

        $suspended = $this->jobRoomStates($job)->filter(fn ($state) => $state['suspended']);
        if ($suspended->isEmpty()) {
            return null;
        }

        return [
            'rooms' => $suspended->pluck('name')->filter()->unique()->implode(', '),
            'since' => (string) ($suspended->pluck('since')->filter()->sort()->first() ?? ''),
        ];
    }

    private function dateKey($date): string
    {
        return ($date ? Carbon::parse($date) : now())->toDateString();
    }

    private function suspendSince(?int $contractId, $contractRoomId, $masterRoomId, $date = null): ?string
    {
        $query = ContractRoomSuspension::query()->inEffect($date);
        if ($contractRoomId) {
            $query->where('contract_room_id', $contractRoomId);
        } elseif ($contractId && $masterRoomId) {
            $query->where('contract_id', $contractId)->where('room_id', $masterRoomId);
        } else {
            return null;
        }

        $min = $query->min('suspend_date');

        return $min ? Carbon::parse($min)->toDateString() : null;
    }

    public function roomBlockMessage(?string $roomName = null): string
    {
        return 'Room '.($roomName ? "\"{$roomName}\" " : '').'sedang di-SUSPEND di kontrak; job room ini tidak bisa dikerjakan sampai di-unsuspend.';
    }

    /**
     * Alasan job tidak boleh dikerjakan karena suspend room, atau null.
     *  - $requireAll = true: tolak hanya bila SEMUA room job di-suspend (aksi level job: tiba,
     *    mulai). Job dengan sebagian room aktif tetap bisa dikerjakan untuk room lainnya.
     *  - $requireAll = false: tolak bila ADA room yang di-suspend (aksi yang menyelesaikan semua
     *    room sekaligus: Done Job / BA dari web).
     */
    public function jobBlockReason(?JobSchedule $job, bool $requireAll = true): ?string
    {
        // Tim 3 Des 2026: room yang sedang Ganti Rental di-HOLD dengan aturan yang sama
        // (lewat gate ini supaya semua aksi web & APK yang sudah menolak suspend ikut menolak).
        if ($job && ($holdReason = app(ChangeRentalHoldService::class)->jobBlockReason($job, $requireAll))) {
            return $holdReason;
        }

        if (! $job || ! $this->available()) {
            return null;
        }

        $states = $this->jobRoomStates($job);
        if ($states->isEmpty()) {
            return null;
        }

        $suspended = $states->filter(fn ($state) => $state['suspended']);
        if ($suspended->isEmpty()) {
            return null;
        }

        if ($requireAll && $suspended->count() < $states->count()) {
            return null;
        }

        $names = $suspended->pluck('name')->filter()->unique()->implode(', ');

        return $requireAll
            ? 'Semua room job ini sedang di-SUSPEND di kontrak'.($names ? " ({$names})" : '').'; job tidak bisa dikerjakan sampai di-unsuspend.'
            : 'Ada room yang sedang di-SUSPEND di kontrak'.($names ? " ({$names})" : '').'; job tidak bisa diselesaikan sampai room itu di-unsuspend.';
    }

    /** @return Collection<int, array{name: ?string, suspended: bool}> */
    private function jobRoomStates(JobSchedule $job): Collection
    {
        $job->loadMissing(['jobScheduleRooms.jobAdviceRoom.contractRoom.room', 'jobAdvice']);
        $contractId = $job->jobAdvice?->contract_id ? (int) $job->jobAdvice->contract_id : null;

        if ($job->jobScheduleRooms->isNotEmpty()) {
            return $job->jobScheduleRooms
                ->reject(fn ($room) => $room->status === 'cancelled')
                ->map(function ($room) use ($job, $contractId) {
                    $suspended = $this->isJobScheduleRoomSuspended($room, $job);

                    return [
                        'name' => $room->jobAdviceRoom?->contractRoom?->room?->room_name ?? $room->room?->room_name ?? null,
                        'suspended' => $suspended,
                        'since' => $suspended
                            ? $this->suspendSince($contractId, $room->jobAdviceRoom?->contract_room_id, $room->jobAdviceRoom?->contractRoom?->room_id ?? $room->room_id, $this->jobEffectiveDate($job))
                            : null,
                    ];
                })
                ->values();
        }

        if ($job->room_id) {
            $suspended = $this->isMasterRoomSuspended($contractId, (int) $job->room_id, $this->jobEffectiveDate($job));

            return collect([[
                'name' => $job->room?->room_name,
                'suspended' => $suspended,
                'since' => $suspended ? $this->suspendSince($contractId, null, (int) $job->room_id, $this->jobEffectiveDate($job)) : null,
            ]]);
        }

        return collect();
    }

    private function contractRooms(Contract $contract, array $contractRoomIds): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $contractRoomIds))));

        $rooms = ContractRoom::with('room')
            ->where('contract_id', $contract->id)
            ->whereIn('id', $ids)
            ->get();

        if ($rooms->isEmpty()) {
            throw new \InvalidArgumentException('Pilih minimal satu room kontrak ini.');
        }

        return $rooms;
    }

    private function available(): bool
    {
        return $this->tableExists ??= Schema::hasTable('contract_room_suspensions');
    }
}
