<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\AutoFilterable;

class JobSchedule extends Model
{
    use HasFactory, SoftDeletes, AutoFilterable;

    /**
     * MOM 17 Nov 2026 p3: komisi berbasis kontrak EFEKTIF menurut BA Date. Setiap kali BA Date
     * job install/service diisi atau diubah (Job Operation, done job web/APK), komisi kontraknya
     * dihitung atau dipindah ke periode BA Date. Tidak boleh menggagalkan penyimpanan job.
     */
    protected static function booted(): void
    {
        static::updated(function (self $jobSchedule) {
            if (! $jobSchedule->wasChanged('ba_date') || ! $jobSchedule->ba_date) {
                return;
            }

            if (! in_array($jobSchedule->type, Contract::START_DATE_JOB_TYPES, true)) {
                return;
            }

            $jobScheduleId = $jobSchedule->id;

            \Illuminate\Support\Facades\DB::afterCommit(function () use ($jobScheduleId) {
                try {
                    if (! \Illuminate\Support\Facades\Schema::hasTable('commission_calculations')) {
                        return;
                    }

                    $contract = static::query()->find($jobScheduleId)?->jobAdvice?->contract;
                    if ($contract) {
                        app(\App\Services\Finance\CommissionPeriodService::class)->syncContractToBaDate($contract);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Sinkron komisi dari BA Date job #{$jobScheduleId} gagal: ".$e->getMessage());
                }
            });
        });
    }

    protected $appends = [
        'completed_rooms_count',
        'total_rooms_count',
        'status_text',
        'status_badge',
        'display_type',
    ];

    protected $fillable = [
        'job_number',
        'job_reference_number', // Job Reference Enhancement
        'type',
        'status',
        'job_advice_id',
        'periodic_job_id',
        'building_id',
        'building_name',
        'company_name',
        'quotation_number',
        'contract_number',
        'period',
        'reference_number',
        'day',
        'room_id',
        'room_name',
        'schedule_date',
        'expected_date',
        'assign_date',
        'issue_date',
        'ba_date',
        'ba_number',
        'postal_code',
        'district',
        'sub_district',
        'internal_notes',
        'latitude',
        'longitude',
        'technician_location',
        'location_updated_at',
        'started_at',
        'completed_at',
        'assigned_technician_id',
        'technician_notes',
        'work_status',
        'notes',
        'service_frequency',
        'service_period_type',
        'service_interval_days',
        'next_service_date',
        'created_by',
        'updated_by',
        // Force Majeure Fields
        'force_majeure_status',
        'force_majeure_reason',
        'force_majeure_at',
        'backup_technician_id',
        'reassigned_by',
        'reassigned_at',
        'reschedule_date',
        'reschedule_time',
        'reschedule_reason',
        'material_status',
        'material_return_notes',
        'material_return_at',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_notes',
        'resolution_status',
        'resolution_notes',
        'resolved_at',
        'material_checked',
        'material_checked_at',
        'catalyst_backfill_at',
    ];

    protected $casts = [
        'schedule_date' => 'date',
        'assign_date' => 'date',
        'issue_date' => 'date',
        'ba_date' => 'date',
        'expected_date' => 'date',
        'reschedule_date' => 'date',
        'reschedule_time' => 'datetime',
        'next_service_date' => 'date',
        'force_majeure_at' => 'datetime',
        'reassigned_at' => 'datetime',
        'material_return_at' => 'datetime',
        'resolved_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'material_checked' => 'boolean',
        'material_checked_at' => 'datetime',
        'catalyst_backfill_at' => 'datetime',
    ];

    // Relationships
    public function jobAdvice()
    {
        return $this->belongsTo(JobAdvice::class);
    }

    public function building()
    {
        return $this->belongsTo(Building::class);
    }

    public function room()
    {
        return $this->belongsTo(MasterRoom::class, 'room_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function jobAssignSchedules()
    {
        return $this->hasMany(JobAssignSchedule::class);
    }

    /**
     * Waktu barang job dikeluarkan gudang (Submit Issue), untuk kolom Issue At. Pak Hengky 30 Des 2026
     * (SMG-IF/26-12/0003): kolom issue_date tidak pernah diisi alur issue, jadi dibaca dari issuing-nya.
     * Pemanggil membatasi job lewat job_assign_schedules.job_schedule_id.
     */
    public static function issuedAtQuery()
    {
        return InventoryIssuing::query()
            ->join('inventory_issuing_items', 'inventory_issuing_items.inventory_issuing_id', '=', 'inventory_issuings.id')
            ->join('job_assign_schedules', 'job_assign_schedules.id', '=', 'inventory_issuing_items.job_assign_schedule_id')
            ->selectRaw('max(inventory_issuings.issued_at) as issued_at');
    }

    /**
     * Tanggal job ini di-assign ke tim. Pakai kolom assign_date lebih dulu, lalu
     * jatuh ke assigned_date paling awal di job_assign_schedules bila kolomnya kosong.
     * Dipakai sebagai batas bawah BA Date.
     */
    public function resolveAssignDate(): ?\Carbon\Carbon
    {
        $assignDate = $this->assign_date;

        if (!$assignDate) {
            $assignDate = $this->jobAssignSchedules()
                ->whereNotNull('assigned_date')
                ->min('assigned_date');
        }

        return $assignDate ? \Carbon\Carbon::parse($assignDate)->startOfDay() : null;
    }

    /**
     * Pak Hengky 28 Des 2026 (MDN-RV/26-09/0001): job yang telat diinput boleh diberi BA mundur
     * sampai Schedule Date. Job yang di-assign sebelum jadwalnya tetap dibatasi tanggal assign.
     */
    public function earliestBaDate(): ?\Carbon\Carbon
    {
        $assignDate = $this->resolveAssignDate();

        return $assignDate && $this->schedule_date?->lt($assignDate)
            ? $this->schedule_date->copy()->startOfDay()
            : $assignDate;
    }

    public function jobAssignments()
    {
        return $this->hasMany(JobAssignment::class, 'job_number', 'job_number');
    }

    public function jobMaterials()
    {
        return $this->hasMany(JobMaterial::class);
    }

    public function periodicJob()
    {
        return $this->belongsTo(PeriodicJob::class);
    }

    public function jobReports()
    {
        return $this->hasMany(JobReport::class);
    }

    public function jobPhotos()
    {
        return $this->hasMany(JobPhoto::class);
    }

    public function baFiles()
    {
        return $this->hasMany(JobScheduleBaFile::class);
    }

    /**
     * STUDY CASE B1: Relationship with JobScheduleRoom for tracking per-room completion
     */
    public function jobScheduleRooms()
    {
        return $this->hasMany(JobScheduleRoom::class);
    }

    public function jobScheduleRoomAssignments()
    {
        return $this->hasMany(JobScheduleRoomAssignment::class);
    }

    /**
     * STUDY CASE B1: Get completed rooms count
     */
    public function getCompletedRoomsCountAttribute()
    {
        return $this->jobScheduleRooms()->where('status', JobScheduleRoom::STATUS_COMPLETED)->count();
    }

    /**
     * STUDY CASE B1: Get total rooms count
     */
    public function getTotalRoomsCountAttribute()
    {
        return $this->jobScheduleRooms()->count();
    }

    /**
     * STUDY CASE B1: Check if all rooms are completed
     */
    public function areAllRoomsCompleted()
    {
        $totalRooms = $this->jobScheduleRooms()->count();
        if ($totalRooms === 0) {
            return true; // No rooms to track, consider completed
        }

        $completedRooms = $this->jobScheduleRooms()->where('status', JobScheduleRoom::STATUS_COMPLETED)->count();
        return $completedRooms === $totalRooms;
    }

    /**
     * STUDY CASE B1: Alias for checkAllRoomsCompleted (for consistency)
     */
    public function checkAllRoomsCompleted(): bool
    {
        return $this->areAllRoomsCompleted();
    }

    /**
     * BUG #30: generate a BA (Berita Acara) number by counting existing
     * job_schedules.ba_number rows for the month — NOT via
     * DocumentNumberService::generate('berita_acara', ...), which reads from
     * the separate `berita_acara` table. That table is never actually
     * populated (0 rows), so every call to the DocumentNumberService path
     * always found "no existing number" and returned sequence 1, handing out
     * the exact same "JKT-BA/{yy}-{mm}/0001" to every job that went through
     * it — confirmed on live QA data where 16 different done_job rows all
     * shared ba_number "JKT-BA/26-06/0001". This mirrors
     * JobScheduleController::generateBANumber(), the one path that was
     * already reading from the correct table, so all three BA-stamping call
     * sites (web JobScheduleController, JobWebCompletionService, mobile
     * JobController::verifyJob) share one correct implementation.
     */
    public static function generateBaNumber(?\DateTimeInterface $date = null): string
    {
        $branchCode = 'JKT';
        $typeCode = 'BA';
        $yearMonth = ($date ?? now())->format('y-m');
        $prefix = "{$branchCode}-{$typeCode}/{$yearMonth}/";

        // lockForUpdate() takes an InnoDB gap lock on the ba_number LIKE range,
        // so a second caller (e.g. two sibling rooms verified a second apart via
        // mobile verifyJob) blocks here until the first caller's transaction
        // commits, instead of both reading the same count and generating the
        // identical ba_number. Only effective when the caller already has an
        // open transaction (verifyJob/finalizeWithBa do) — Laravel nests this
        // as a savepoint rather than committing early, so the lock is held
        // until the outer transaction commits.
        $count = self::withTrashed()
            ->where('ba_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->count();

        return $prefix . str_pad($count + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Resolve the BA number to stamp on $job when completing it: reuse an
     * already-assigned sibling room's BA number if this job group (same
     * job_number+type — multi-room jobs are stored as one job_schedules row
     * PER ROOM) was already partly verified elsewhere (mobile or web),
     * instead of minting a second BA for one logical job. Otherwise generate
     * a fresh one via generateBaNumber().
     *
     * lockForUpdate() also takes a row lock across the sibling group, so a
     * concurrent call for a sibling room (two rooms verified a second apart)
     * blocks here until this transaction commits instead of both concluding
     * "no BA yet" and each minting their own. The caller must already be
     * inside a DB transaction (verifyJob/finalizeWithBa/JobScheduleController
     * completion paths all are) for the lock to have effect.
     */
    public static function resolveBaNumberForGroup(self $job): string
    {
        // Tim 9 Des 2026 (Suspend MDN-AG/26-02/0010): job tanpa nomor tidak punya grup; dulu
        // where(job_number, null) = whereNull, memuat + mengunci 48 ribu job service -> memori habis.
        if (blank($job->job_number)) {
            return self::generateBaNumber();
        }

        $existingBaNumber = self::where('job_number', $job->job_number)
            ->where('type', $job->type)
            ->where('id', '!=', $job->id)
            ->whereNotNull('ba_number')
            ->where('ba_number', '!=', '')
            ->lockForUpdate()
            ->value('ba_number');

        return $existingBaNumber ?: self::generateBaNumber();
    }

    /**
     * "Tidak bisa menyelesaikan semua pekerjaan" memindahkan SEMUA ruangan job ini ke job lanjutan,
     * jadi tidak ada lagi yang bisa dikerjakan atau ditagih di job ini.
     */
    public function allRoomsMovedToFollowUp(): bool
    {
        $this->loadMissing('jobScheduleRooms');

        return $this->jobScheduleRooms->isNotEmpty()
            && $this->jobScheduleRooms->every(fn ($room) => $room->status === JobScheduleRoom::STATUS_CANCELLED
                && str_contains((string) $room->notes, 'Pekerjaan tidak selesai'));
    }

    public const PARTIAL_SOURCE_STATUSES = ['meninggalkan_lokasi', 'teknisi_tiba_dilokasi', 'in_progress'];

    /**
     * Reconcile stale 'meninggalkan_lokasi' jobs left behind by the partial-completion
     * flow (handleCannotCompleteAllRooms): once every room moved to a follow-up job
     * ("Lanjutan dari Job {job_number}") has reached a terminal status, the source job
     * itself is otherwise never updated and blocks MOM14 unfinished-job validation forever.
     */
    public static function reconcilePartialCompletionSourceJobs(string $contractNumber): void
    {
        $terminalStatuses = ['done_job', 'completed', 'cancelled', 'terminated', 'suspend', 'dpf'];

        // 'Tiba di Lokasi'/'Mulai' yang ditekan lagi setelah ruangannya pindah menimpa meninggalkan_lokasi.
        $staleJobs = self::where('contract_number', $contractNumber)
            ->whereIn('status', self::PARTIAL_SOURCE_STATUSES)
            ->get();

        foreach ($staleJobs as $sourceJob) {
            if (!$sourceJob->job_number) {
                continue;
            }

            $sourceJob->loadMissing('jobScheduleRooms');

            $cancelledRooms = $sourceJob->jobScheduleRooms
                ->where('status', JobScheduleRoom::STATUS_CANCELLED)
                ->filter(fn ($room) => str_contains((string) $room->notes, 'Pekerjaan tidak selesai'));

            $otherRooms = $sourceJob->jobScheduleRooms
                ->reject(fn ($room) => in_array($room->status, [
                    JobScheduleRoom::STATUS_COMPLETED,
                    JobScheduleRoom::STATUS_CANCELLED,
                ], true));

            if ($cancelledRooms->isEmpty() || $otherRooms->isNotEmpty()) {
                continue;
            }

            $followUps = self::where('job_advice_id', $sourceJob->job_advice_id)
                ->where('building_id', $sourceJob->building_id)
                ->where('internal_notes', 'like', "Lanjutan dari Job {$sourceJob->job_number}%")
                ->get();

            // BUG #15: a room can be marked 'cancelled' with the "dipindahkan ke Job
            // baru" note while its follow-up job was never actually created (or was
            // later deleted) — e.g. findOrCreatePartialCompletionFollowUpJob() failed
            // partway through, or the room/job linkage changed since. The old check
            // here treated "no follow-up found" the same as "follow-up still pending"
            // and skipped reconciliation either way, leaving the source job blocking
            // MOM14 forever with nothing left to actually wait for. If there's
            // genuinely no follow-up to track, there's nothing pending — reconcile.
            if ($followUps->isNotEmpty() && $followUps->contains(fn ($job) => !in_array($job->status, $terminalStatuses, true))) {
                continue;
            }

            $sourceJob->status = 'done_job';
            $sourceJob->completed_at = $sourceJob->completed_at ?? now();
            $sourceJob->save();
        }
    }

    /**
     * MOM14 "unfinished job" guard used before creating a Change Rental / Remove Job
     * Advice or a Contract Termination: find a job on this contract that genuinely still
     * has work outstanding. Auto-generated future periodic service/check placeholders
     * (status still 'scheduled'/'assign_team'/etc., never actually started) must NOT
     * count as blocking — every active contract has these queued up for months ahead,
     * so treating them as "unfinished" would block the action on virtually any contract.
     *
     * $roomIds (master_rooms.id) membatasi pengecekan ke ruangan yang dipilih: QA 3 Des 2026
     * MARS-CA/26-11/0001 - Remove manual Ruang Toilet ditolak karena Remove hasil Ganti Rental
     * di Ruang Receptionis belum selesai. Job di ruangan lain tidak menghalangi; job yang
     * ruangannya tidak bisa diketahui tetap menghalangi. Null = seluruh kontrak (terminasi).
     * $ignoreJobAdviceId: job milik JA itu sendiri tidak dihitung (tambah ruangan ke JA).
     *
     * @param  array<int, int>|null  $roomIds
     */
    public static function findBlockingUnfinishedJob(string $contractNumber, ?array $roomIds = null, ?int $ignoreJobAdviceId = null): ?self
    {
        self::reconcilePartialCompletionSourceJobs($contractNumber);

        $terminalStatuses = ['completed', 'done_job', 'cancelled', 'terminated', 'suspend', 'dpf'];
        $roomIds = $roomIds === null ? null : array_values(array_unique(array_map('intval', $roomIds)));

        return self::where('contract_number', $contractNumber)
            ->whereNotIn('status', $terminalStatuses)
            ->when($ignoreJobAdviceId, fn ($query) => $query->where(fn ($q) => $q->whereNull('job_advice_id')
                ->orWhere('job_advice_id', '!=', $ignoreJobAdviceId)))
            ->with('jobScheduleRooms:id,job_schedule_id,room_id')
            ->get()
            ->first(fn (self $job) => self::blocksUnfinishedJobCheck($job)
                && ($roomIds === null || self::unfinishedJobTouchesRooms($job, $roomIds)));
    }

    /** @param  array<int, int>  $roomIds */
    private static function unfinishedJobTouchesRooms(self $job, array $roomIds): bool
    {
        $jobRoomIds = $job->jobScheduleRooms->pluck('room_id')
            ->push($job->room_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique();

        // Ruangan job tidak diketahui: anggap menghalangi seperti sebelumnya.
        if ($jobRoomIds->isEmpty()) {
            return true;
        }

        return $jobRoomIds->intersect($roomIds)->isNotEmpty();
    }

    private static function blocksUnfinishedJobCheck(self $job): bool
    {
        $type = strtolower(trim(str_replace('-', '_', (string) $job->type)));
        $status = strtolower(trim((string) $job->status));

        $stoppableServiceTypes = [
            'service',
            'service_first',
            'service first',
            'service_routine',
            'service routine',
            'csr',
            'customer_service_report',
            'customer service report',
            'check',
        ];

        $notStartedStatuses = [
            'new_job',
            'scheduled',
            'assign_team',
            'assign_material',
            'barang_dipersiapkan',
            'barang_siap_diambil',
        ];

        return ! (
            in_array($type, $stoppableServiceTypes, true)
            && in_array($status, $notStartedStatuses, true)
        );
    }

    /**
     * Get the location logs for the job schedule.
     */
    public function locationLogs()
    {
        return $this->hasMany(TechnicianLocation::class);
    }

    /**
     * Get the favorites for this job.
     */
    public function favorites()
    {
        return $this->hasMany(JobFavorite::class);
    }

    public function assignedTechnician()
    {
        return $this->belongsTo(User::class, 'assigned_technician_id');
    }

    public function backupTechnician()
    {
        return $this->belongsTo(User::class, 'backup_technician_id');
    }

    public function reassignedBy()
    {
        return $this->belongsTo(User::class, 'reassigned_by');
    }

    // Scopes
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('schedule_date', [$startDate, $endDate]);
    }

    public function scopeByBuilding($query, $buildingId)
    {
        return $query->where('building_id', $buildingId);
    }

    public function scopeScheduled($query)
    {
        return $query->whereIn('status', ['scheduled', 'new_job']);
    }

    public function scopeInProgress($query)
    {
        // Include all active statuses (not completed/cancelled)
        return $query->whereNotIn('status', ['completed', 'done_job', 'cancelled']);
    }

    public function scopeCompleted($query)
    {
        return $query->whereIn('status', ['completed', 'done_job']);
    }

    public function scopeForceMajeure($query)
    {
        return $query->where('force_majeure_status', '!=', 'none');
    }

    public function scopeByForceMajeureStatus($query, $status)
    {
        return $query->where('force_majeure_status', $status);
    }

    public function scopePendingResolution($query)
    {
        return $query->where('resolution_status', 'pending');
    }

    public function scopeSuspended($query)
    {
        return $query->where('status', 'suspend');
    }

    public function scopeDpf($query)
    {
        return $query->where('status', 'dpf');
    }

    public function scopeTerminated($query)
    {
        return $query->where('status', 'terminated');
    }

    public function scopeNotTerminated($query)
    {
        return $query->where('status', '!=', 'terminated');
    }

    /**
     * Check if job can be edited/processed
     */
    public function getIsLockedAttribute()
    {
        return in_array($this->status, ['terminated', 'completed', 'cancelled']);
    }

    public function getIsTerminatedAttribute()
    {
        return $this->status === 'terminated';
    }

    // Accessors
    public function getStatusBadgeAttribute()
    {
        $badges = [
            'scheduled' => 'badge-info',
            'in_progress' => 'badge-warning',
            'completed' => 'badge-success',
            'cancelled' => 'badge-danger',
            'pending' => 'badge-secondary',
            'force_majeure' => 'badge-danger',
            'rescheduled' => 'badge-warning',
            'suspend' => 'badge-dark',      // Suspend: Job diselesaikan tapi TIDAK ditagih (MOM6)
            'dpf' => 'badge-warning',       // DPF: Done but Force-charged - Job diselesaikan tapi TETAP ditagih (MOM6)
            'terminated' => 'badge-dark',   // Terminated: Contract terminated, job locked (hitam)

            // Refactored Statuses
            'assign_material' => 'badge-primary',   // Blue (Confirmed/Taken) - Replaces material_assign
            'material_issue' => 'badge-warning',    // Orange/Yellow
            'barang_dipersiapkan' => 'badge-warning',
            'barang_siap_diambil' => 'badge-info',
            'barang_diambil' => 'badge-primary',
        ];

        return $badges[$this->status] ?? 'badge-secondary';
    }

    /**
     * MOM: Status Badge Class for index.blade.php styling
     */
    public function getStatusBadgeClassAttribute()
    {
        return 'status-' . str_replace('_', '-', $this->status);
    }

    public function getForceMajeureBadgeAttribute()
    {
        $badges = [
            'none' => 'badge-success',
            'technician_unavailable' => 'badge-danger',
            'material_shortage' => 'badge-warning',
            'weather' => 'badge-info',
            'emergency' => 'badge-danger',
            'equipment_failure' => 'badge-warning',
            'other' => 'badge-secondary',
        ];

        return $badges[$this->force_majeure_status] ?? 'badge-secondary';
    }

    /**
     * Label status yang tampil di Job Schedule. Satu-satunya sumber label: dipakai
     * getStatusTextAttribute() dan dropdown filter kolom Status di list Job Schedule.
     * Beberapa kode berbagi label (mis. scheduled/new_job = New Job).
     */
    public const STATUS_LABELS = [
        'scheduled' => 'New Job',
        'new_job' => 'New Job',
        'assign_team' => 'Assign Team',
        'assign_material' => 'Material Assign', // User requested label

        // Refactored Statuses
        'material_issue' => 'Material Prepare',     // Permintaan harmonisasi

        // Legacy Statuses
        'barang_dipersiapkan' => 'Material Prepare',
        'barang_siap_diambil' => 'Material Ready',
        'barang_diambil' => 'Material Issued',     // Sesuai permintaan: "material telah di issue"

        'teknisi_tiba_dilokasi' => 'Teknisi tiba dilokasi',
        'teknisi_sedang_pengerjaan' => 'Teknisi sedang pengerjaan',
        'teknisi_selesai_pengerjaan' => 'Teknisi selesai pengerjaan',
        'meninggalkan_lokasi' => 'Meninggalkan lokasi',
        'done_job' => 'Done Job',
        'completed' => 'Done Job',
        'undone' => 'Undone',
        'in_progress' => 'In Progress',
        'cancelled' => 'Cancelled',
        'pending' => 'Pending',
        'force_majeure' => 'Force Majeure',
        'rescheduled' => 'Rescheduled',
        'suspend' => 'Suspend (No Invoice)',
        'dpf' => 'DPF (Done but Force-charged)',
        'terminated' => 'Terminated',
    ];

    public static function statusLabel(?string $status): string
    {
        $status = (string) $status;

        return self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /**
     * Opsi dropdown filter Status: satu opsi per label (kode pertama sebagai value),
     * supaya label yang sama tidak muncul dua kali.
     *
     * @return array<string, string> kode => label
     */
    public static function statusFilterOptions(): array
    {
        $options = [];
        foreach (self::STATUS_LABELS as $code => $label) {
            if (! in_array($label, $options, true)) {
                $options[$code] = $label;
            }
        }

        return $options;
    }

    /**
     * Kode status yang cocok dengan nilai filter bila nilainya kode status yang dikenal
     * (atau persis label-nya, tanpa beda huruf besar/kecil). Semua kode yang berbagi
     * label ikut, karena tampil sama di list. Null = bukan kode/label yang dikenal.
     *
     * @return array<int, string>|null
     */
    public static function statusCodesForFilter(?string $value): ?array
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $label = self::STATUS_LABELS[$value] ?? null;
        if ($label === null) {
            foreach (self::STATUS_LABELS as $knownLabel) {
                if (strcasecmp($knownLabel, $value) === 0) {
                    $label = $knownLabel;
                    break;
                }
            }
        }

        if ($label === null) {
            return null;
        }

        return array_keys(self::STATUS_LABELS, $label, true);
    }

    /**
     * Filter kolom Status di list Job Schedule. Kode/label yang dikenal dicocokkan persis
     * (dropdown mengirim kode). Teks bebas lain tetap memakai pencocokan LIKE lama.
     */
    public function scopeStatusColumnFilter($query, ?string $value)
    {
        $codes = self::statusCodesForFilter($value);
        if ($codes !== null) {
            return $query->whereIn($query->qualifyColumn('status'), $codes);
        }

        $value = trim((string) $value);
        $searchValues = [$value];
        $valLower = strtolower($value);

        if (str_contains($valLower, 'new') || str_contains($valLower, 'schedul')) {
            $searchValues = array_unique(array_merge($searchValues, ['new_job', 'scheduled']));
        }
        if (str_contains($valLower, 'done') || str_contains($valLower, 'complete')) {
            $searchValues = array_unique(array_merge($searchValues, ['done_job', 'completed']));
        }
        if (str_contains($valLower, 'material')) {
            $searchValues = array_unique(array_merge($searchValues, ['assign_material', 'barang_dipersiapkan', 'barang_siap_diambil', 'barang_diambil', 'material_issue']));
        }
        if (str_contains($valLower, 'prep')) {
            $searchValues = array_unique(array_merge($searchValues, ['material_issue', 'barang_dipersiapkan']));
        }
        if (str_contains($valLower, 'issue')) {
            // Matches both 'Material in Prep' (internal code material_issue)
            // and 'Material Issued' (internal code barang_diambil)
            $searchValues = array_unique(array_merge($searchValues, ['material_issue', 'barang_diambil']));
        }
        if (str_contains($valLower, 'ready')) {
            $searchValues = array_unique(array_merge($searchValues, ['barang_siap_diambil']));
        }
        if (str_contains($valLower, 'assign')) {
            $searchValues = array_unique(array_merge($searchValues, ['assign_material', 'assign_team']));
        }

        return $query->where(function ($sub) use ($searchValues, $query) {
            foreach ($searchValues as $sv) {
                $sub->orWhere($query->qualifyColumn('status'), 'like', "%{$sv}%");
            }
        });
    }

    public function getStatusTextAttribute()
    {
        return self::statusLabel($this->status);
    }

    /**
     * Get calculated invoice period based on service period and TOP
     * Formula: ceil(period / TOP_interval)
     */
    public function getInvoicePeriodAttribute()
    {
        // For non-service/check jobs, invoice period usually doesn't apply
        // or coincides with its period if set.
        if (!in_array($this->type, ['service', 'service_routine', 'service_first', 'check', 'service routine', 'service first'])) {
            return $this->period ?? '-';
        }

        if (empty($this->period)) {
            return 1;
        }

        if (!is_numeric($this->period)) {
            return '-';
        }

        // Get TOP interval from contract
        $contract = $this->jobAdvice?->contract ?? null;
        $topInterval = $contract ? $contract->top_interval_months : 1;

        // Get Service Frequency Times (e.g. 4x per month)
        $freqTimes = 1;
        if ($this->service_frequency && is_numeric($this->service_frequency)) {
            $freqTimes = (int) $this->service_frequency;
        }

        // Klien 27 Nov 2026: rental service tiap N bulan (mis. 3 bulan 1x) → service ke-n jatuh
        // di bulan ke-((n-1) x N + 1). Sama dengan InvoiceGenerationService::computeInvoicePeriodForJob().
        if ($freqTimes <= 1 && $this->id) {
            try {
                $intervalMonths = (int) (\Illuminate\Support\Facades\DB::table('job_schedule_rooms as jsr')
                ->join('job_advice_rooms as jar', 'jar.id', '=', 'jsr.job_advice_room_id')
                ->join('master_rentals as mr', 'mr.id', '=', 'jar.rental_product_id')
                ->join('rental_service_frequencies as rsf', 'rsf.id', '=', 'mr.service_frequency_id')
                ->where('jsr.job_schedule_id', $this->id)
                ->whereNull('jsr.deleted_at')
                ->where(fn ($q) => $q->whereNull('rsf.frequency_times_per_month')->orWhere('rsf.frequency_times_per_month', '<=', 1))
                ->max('rsf.frequency_months') ?? 1);
            } catch (\Throwable $e) {
                $intervalMonths = 1;
            }
            if ($intervalMonths > 1) {
                return intdiv(((int) $this->period - 1) * $intervalMonths, max(1, (int) $topInterval)) + 1;
            }
        }

        // Calculate Divisor
        // Example: 4x service per month, Monthly Invoice (TOP=1) -> Divisor = 4
        // PS 1,2,3,4 / 4 -> ceil -> 1.
        $divisor = $freqTimes * $topInterval;
        if ($divisor < 1) $divisor = 1;

        // Formula: ceil(current_period / divisor)
        return ceil((int) $this->period / $divisor);
    }

    public function getScheduleDateFormattedAttribute()
    {
        return $this->schedule_date ? $this->schedule_date->format('d M Y') : '-';
    }

    public function getExpectedDateFormattedAttribute()
    {
        return $this->expected_date ? $this->expected_date->format('d M Y') : '-';
    }

    // MOM10 UPDATE: Removed getJobNumberAttribute() accessor
    // job_number should be accessed directly from database field (with IR/CSR/RR codes)
    // Job Advice Number can be accessed via: $jobSchedule->jobAdvice->job_advice_number

    public function getJobReferenceNumberAttribute()
    {
        return $this->attributes['job_reference_number'] ?? '-';
    }

    public function getCustomerNameAttribute()
    {
        return $this->jobAdvice ? $this->jobAdvice->customer->name : '-';
    }

    public function getBuildingNameAttribute()
    {
        return $this->building ? $this->building->building_name : '-';
    }

    public function getRoomNameAttribute()
    {
        return $this->room ? $this->room->room_name : '-';
    }

    /**
     * Get display type label for human-readable display
     * Maps internal type values to user-friendly labels
     */
    /**
     * UAT 24 Nov 2026: log di internal_notes (mis. "[BA_DATE_EDIT] ... by User ID: 918")
     * ditampilkan dengan nama user, juga untuk log lama yang sudah tersimpan. Data asli
     * tidak diubah.
     */
    public function getInternalNotesDisplayAttribute(): ?string
    {
        $notes = $this->internal_notes;
        if ($notes === null || ! preg_match_all('/User ID:\s*(\d+)/', $notes, $matches)) {
            return $notes;
        }

        $names = User::whereIn('id', array_unique(array_map('intval', $matches[1])))->pluck('name', 'id');

        return preg_replace_callback('/User ID:\s*(\d+)/', function ($match) use ($names) {
            $name = $names[(int) $match[1]] ?? null;

            return $name ? $name : $match[0];
        }, $notes);
    }

    public function getDisplayTypeAttribute()
    {
        // Unit-only follow-up jobs are stored as service enum values, but the
        // client-confirmed workflow displays them as Job Check and keeps the IR
        // document prefix.
        $typeLabels = [
            'install' => 'Install (IR)',
            'install_free' => 'Install Free',
            'service' => 'Service',
            'service_first' => 'Service Pertama (CSR)',
            'service_routine' => 'Service Routine',
            'check' => 'Job Check',
            'remove' => 'Remove',
            'remove_free' => 'Remove Free',
            'maintenance' => 'Maintenance',
        ];

        $type = strtolower($this->type ?? '');

        if (in_array($type, ['service', 'service_first', 'service_routine'], true)
            && $this->hasOnlyRentalFlow(['unit_only'])
        ) {
            return 'Job Check';
        }

        return $typeLabels[$type] ?? ucfirst(str_replace('_', ' ', $this->type ?? '-'));
    }

    /**
     * Whether this job skips the material-assign flow (can assign team directly).
     *
     * Remove jobs and unit-only periodic services have no material to prepare.
     * The job-schedule list UI reads this explicit flag instead of relying only
     * on the "Job Check" display label.
     */
    public function getSkipsMaterialAssignmentAttribute(): bool
    {
        $type = strtolower(trim((string) ($this->type ?? '')));

        if (in_array($type, ['remove', 'remove_free', 'remove free', 'removal', 'check'], true)) {
            return true;
        }

        if ($this->skipsMaterialByJobAdviceDeclaration()) {
            return true;
        }

        return in_array($type, ['service', 'service_first', 'service_routine'], true)
            && $this->material_checked
            && $this->hasOnlyRentalFlow(['unit_only']);
    }

    /**
     * Whether the Job Advice itself declared there is no material to prepare
     * ("With Materials: No" on the Job Advice form).
     *
     * Until now that answer was stored and displayed but never read by the workflow, so a
     * Complain Job Advice marked "No" still had to go through Material Assign - QA could not
     * test the no-material path at all (25 Aug 2026).
     *
     * Deliberately scoped to Complain and Extra Job Advices. The create form's "With Materials"
     * default is "No", so honouring the flag for every type would let real installs walk
     * past the warehouse: 52 install Job Advices on QA alone carry that unintended "No".
     * Widening this to other types is a data-cleanup task, not a one-line change.
     * Extra ikut sejak Tim 2 Des 2026: "with material no, itu tetap bisa material assign,
     * harusnya ga bs ... action nya pilih langsung teamnya" (prod belum punya JA Extra).
     *
     * Guarded on an actual recorded MaterialIssue, NOT the material_checked flag: a
     * Complain job that legitimately bypasses Material Assign has its material_checked
     * auto-flipped to true as a display convenience the very first time the technician
     * opens the job (Api\Mobile\JobController::markJobMaterialCheckedIfNeeded, called from
     * getJobDetail's "auto-set material_checked for jobs that do not need warehouse pickup"
     * branch). Guarding on that same flag here made the check self-defeating - viewing the
     * job once permanently locked out its own bypass, blocking "Tiba di Lokasi" with
     * "Material issue tidak ditemukan" even though nothing was ever assigned by the
     * warehouse (confirmed live 30 Aug 2026, job 725 SBY-NR/26-08/0004: material_checked
     * true, with_materials false, status still assign_team, zero MaterialIssue rows).
     * Checking for a real MaterialIssue instead only trips the guard when material was
     * genuinely prepared.
     */
    public function skipsMaterialByJobAdviceDeclaration(): bool
    {
        // Resolve without touching the database when there is nothing to resolve: a job with
        // no job_advice_id can never have a declaration, and jobs are asked this question in
        // list loops where an extra query per row would be pure waste. Keep this ahead of the
        // hasRecordedMaterialIssue() query below for the same reason - it should only run for
        // the narrow set of jobs that can actually match.
        if (! $this->relationLoaded('jobAdvice') && empty($this->job_advice_id)) {
            return false;
        }

        $jobAdvice = $this->relationLoaded('jobAdvice')
            ? $this->jobAdvice
            : $this->jobAdvice()->first();

        if (! $jobAdvice) {
            return false;
        }

        $jobAdviceType = strtolower(trim(str_replace(['-', ' '], '_', (string) $jobAdvice->type)));

        if (! in_array($jobAdviceType, ['complain', 'extra'], true) || $jobAdvice->with_materials) {
            return false;
        }

        return ! $this->hasRecordedMaterialIssue();
    }

    /**
     * Whether the warehouse has actually issued material for this job (a real
     * MaterialIssue row exists), as opposed to `material_checked` which can also be
     * true purely because a bypass path (Remove/check/no-material Complain) auto-flags
     * it for display. See skipsMaterialByJobAdviceDeclaration() for why this matters.
     */
    public function hasRecordedMaterialIssue(): bool
    {
        return $this->jobAssignSchedules()
            ->whereHas('jobAssignMaterialIssues')
            ->exists();
    }

    /**
     * Whether assign-team (web) / arrived-at-location (mobile) may bypass the
     * material-assign flow for this job, regardless of `material_checked`.
     *
     * Unlike `skips_material_assignment` (UI display flag, requires material_checked
     * to already be true), this is the gate used BEFORE material has ever been
     * prepared: remove/check jobs and unit-only periodic services never have
     * material to prepare in the first place, so they may go straight to
     * Assign Team / arrived-at-location. Every other job (including a brand-new
     * service_first/service_routine job) must go through Material Assign first.
     */
    public function canBypassMaterialAssignFlow(): bool
    {
        $type = strtolower(trim((string) ($this->type ?? '')));

        if (in_array($type, ['remove', 'remove_free', 'remove free', 'removal', 'check'], true)) {
            return true;
        }

        if ($this->skipsMaterialByJobAdviceDeclaration()) {
            return true;
        }

        return in_array($type, ['service', 'service_first', 'service_routine'], true)
            && $this->hasOnlyRentalFlow(['unit_only']);
    }

    private function hasOnlyRentalFlow(array $allowedRentalTypes): bool
    {
        $rooms = $this->relationLoaded('jobScheduleRooms')
            ? $this->jobScheduleRooms
            : $this->jobScheduleRooms()
                ->with(['rentals.jobAdviceRoom.rentalProduct', 'jobAdviceRoom.rentalProduct'])
                ->get();

        $rentalTypes = collect();

        foreach ($rooms as $room) {
            $rentals = $room->relationLoaded('rentals') ? $room->rentals : collect();

            if ($rentals->isNotEmpty()) {
                foreach ($rentals as $rentalLink) {
                    $rentalTypes->push($this->resolveRentalFlowType($rentalLink->jobAdviceRoom));
                }

                continue;
            }

            $rentalTypes->push($this->resolveRentalFlowType($room->jobAdviceRoom));
        }

        $rentalTypes = $rentalTypes
            ->filter()
            ->map(fn ($type) => strtolower(trim((string) $type)))
            ->values();

        return $rentalTypes->isNotEmpty()
            && $rentalTypes->every(fn ($type) => in_array($type, $allowedRentalTypes, true));
    }

    private function resolveRentalFlowType($jobAdviceRoom): ?string
    {
        $rental = $jobAdviceRoom?->rentalProduct;
        if (! $rental) {
            return $this->computeRentalFlowType(null);
        }

        // Daftar Job Schedule memanggil ini untuk setiap ruangan setiap job, dan tiap ruangan
        // membawa instance master_rentals sendiri: tanpa cache, BOM rental (termasuk semua
        // allowedProducts + kategori/tipe) dimuat ulang per ruangan. Prod 25 Nov 2026: kontrak
        // ADS-AG/25-06/0002 (221 ruangan, 1 rental) -> 2.434 query, 805MB, 500 OOM.
        // Cache hanya hidup selama satu request/proses CLI pendek; queue worker tidak memakainya
        // supaya perubahan BOM rental tetap terbaca.
        $key = (int) $rental->getKey();
        $cache = $key > 0 ? self::rentalFlowTypeCache() : null;
        if ($cache === null) {
            return $this->computeRentalFlowType($rental);
        }

        if (! $cache->offsetExists($key)) {
            $cache[$key] = $this->computeRentalFlowType($rental);
        }

        return $cache[$key];
    }

    private static function rentalFlowTypeCache(): ?\ArrayObject
    {
        $app = app();
        if ($app->runningInConsole() && in_array($_SERVER['argv'][1] ?? '', ['queue:work', 'queue:listen', 'horizon:work'], true)) {
            return null;
        }

        if (! $app->bound('job_schedule.rental_flow_type_cache')) {
            $app->instance('job_schedule.rental_flow_type_cache', new \ArrayObject);
        }

        return $app->make('job_schedule.rental_flow_type_cache');
    }

    private function computeRentalFlowType($rental): ?string
    {
        $rentalType = strtolower(trim((string) ($rental?->rental_type ?? '')));

        if (in_array($rentalType, ['unit_only', 'refill_only'], true)) {
            return $rentalType;
        }

        $composition = $this->detectRentalMaterialComposition($rental);

        if ($composition['has_unit'] && !$composition['has_non_unit']) {
            return 'unit_only';
        }

        if (!$composition['has_unit'] && $composition['has_non_unit']) {
            return 'refill_only';
        }

        return $rentalType ?: null;
    }

    private function detectRentalMaterialComposition($rental): array
    {
        $hasUnit = false;
        $hasNonUnit = false;

        if (!$rental) {
            return ['has_unit' => false, 'has_non_unit' => false];
        }

        try {
            $rental->loadMissing([
                'rentalDetails.productCategory',
                'rentalDetails.productType',
                'rentalDetails.masterProduct.productCategory',
                'rentalDetails.masterProduct.productType',
                'rentalDetails.allowedProducts.productCategory',
                'rentalDetails.allowedProducts.productType',
            ]);
        } catch (\Throwable $e) {
            return ['has_unit' => false, 'has_non_unit' => false];
        }

        foreach ($rental->rentalDetails as $detail) {
            $isUnit = $this->rentalDetailIsUnit($detail);

            if ($isUnit === true) {
                $hasUnit = true;
            } elseif ($isUnit === false) {
                $hasNonUnit = true;
            }

            if ($hasUnit && $hasNonUnit) {
                break;
            }
        }

        return ['has_unit' => $hasUnit, 'has_non_unit' => $hasNonUnit];
    }

    private function rentalDetailIsUnit($detail): ?bool
    {
        return MasterRental::detailIsUnit($detail);
    }

    // Methods
    public function canAssign()
    {
        return in_array($this->status, ['scheduled', 'new_job']);
    }

    public function canStart()
    {
        return in_array($this->status, ['scheduled', 'new_job']);
    }

    public function canComplete()
    {
        // Can complete from any active status (not already completed/cancelled)
        return !in_array($this->status, ['completed', 'done_job', 'cancelled']);
    }

    public function canCancel()
    {
        // Can cancel from any active status
        return !in_array($this->status, ['completed', 'done_job', 'cancelled']);
    }

    public function canReportForceMajeure()
    {
        // Can report force majeure from any active status
        return !in_array($this->status, ['completed', 'done_job', 'cancelled']);
    }

    public function canReassign()
    {
        return $this->force_majeure_status !== 'none' && $this->resolution_status === 'pending';
    }

    public function canReschedule()
    {
        return $this->force_majeure_status !== 'none' && $this->resolution_status === 'pending';
    }

    public function start()
    {
        $this->update(['status' => 'in_progress']);
    }

    public function complete()
    {
        $this->update(['status' => 'completed']);
    }

    public function cancel()
    {
        $this->update(['status' => 'cancelled']);
    }

    public function suspend()
    {
        if (!$this->canBeSuspendedOrDpf()) {
            throw new \RuntimeException("Suspend/DPF tidak dapat diberlakukan pada job type '{$this->display_type}'. Hanya service routine yang bisa di-suspend/dpf.");
        }

        // Suspend: Job diselesaikan tapi TIDAK ditagih (MOM6)
        $this->update(['status' => 'suspend']);
    }

    public function markAsDpf()
    {
        if (!$this->canBeSuspendedOrDpf()) {
            throw new \RuntimeException("Suspend/DPF tidak dapat diberlakukan pada job type '{$this->display_type}'. Hanya service routine yang bisa di-suspend/dpf.");
        }

        // DPF (Done but Force-charged): Job diselesaikan tapi TETAP ditagih (MOM6)
        $this->update(['status' => 'dpf']);
    }

    /**
     * Whether this job may be suspended or marked DPF.
     *
     * MOM: IR (install) and S1 (service_first) jobs are the markers that a
     * contract has gone active and must not be suspendable/DPF-able. Only
     * periodic service jobs (service_routine, legacy service) qualify.
     */
    public function canBeSuspendedOrDpf(): bool
    {
        $type = strtolower(trim((string) ($this->type ?? '')));

        return in_array($type, ['service_routine', 'service'], true);
    }

    public function isSuspended()
    {
        return $this->status === 'suspend';
    }

    public function isDpf()
    {
        return $this->status === 'dpf';
    }

    public function shouldBeInvoiced()
    {
        // Job yang harus ditagih: completed dan dpf
        // Suspend TIDAK ditagih
        return in_array($this->status, ['completed', 'dpf']);
    }

    public function getRelatedCustomer()
    {
        return $this->jobAdvice ? $this->jobAdvice->customer : null;
    }

    public function getRelatedContract()
    {
        return $this->jobAdvice ? $this->jobAdvice->contract : null;
    }

    // Force Majeure Methods
    public function reportForceMajeure($status, $reason, $userId = null)
    {
        $this->update([
            'force_majeure_status' => $status,
            'force_majeure_reason' => $reason,
            'force_majeure_at' => now(),
            'resolution_status' => 'pending',
            'updated_by' => $userId ?? auth()->id()
        ]);

        // Update main status if needed
        if ($status !== 'none') {
            $this->update(['status' => 'force_majeure']);
        }
    }

    public function reassignToBackupTechnician($backupTechnicianId, $userId = null)
    {
        $this->update([
            'backup_technician_id' => $backupTechnicianId,
            'reassigned_by' => $userId ?? auth()->id(),
            'reassigned_at' => now(),
            'assigned_technician_id' => $backupTechnicianId,
            'resolution_status' => 'resolved',
            'resolved_at' => now()
        ]);
    }

    public function rescheduleJob($newDate, $newTime = null, $reason = null, $userId = null)
    {
        $this->update([
            'reschedule_date' => $newDate,
            'reschedule_time' => $newTime,
            'reschedule_reason' => $reason,
            'schedule_date' => $newDate,
            'status' => 'rescheduled',
            'resolution_status' => 'resolved',
            'resolved_at' => now(),
            'updated_by' => $userId ?? auth()->id()
        ]);
    }

    public function handleMaterialReturn($status, $notes = null, $userId = null)
    {
        $this->update([
            'material_status' => $status,
            'material_return_notes' => $notes,
            'material_return_at' => now(),
            'updated_by' => $userId ?? auth()->id()
        ]);
    }

    public function resolveForceMajeure($notes = null, $userId = null)
    {
        $this->update([
            'resolution_status' => 'resolved',
            'resolution_notes' => $notes,
            'resolved_at' => now(),
            'updated_by' => $userId ?? auth()->id()
        ]);
    }

    /** Interval (hari) seri service bulanan 1x — dipakai untuk NULL (data lama). */
    public const DEFAULT_SERVICE_SERIES_INTERVAL_DAYS = 30;

    /**
     * QA batch 4 (27 Nov 2026, JA ADS-JA/26-11/0007 Ruang-5): satu ruangan bisa memegang dua
     * rental dengan frekuensi service berbeda (TestRO2b1x 2 bulan 1x + TestVG1b1x 1 bulan 1x).
     * Masing-masing punya seri job service sendiri dan `period` dihitung per seri, jadi nomor
     * periode saja tidak lagi menunjukkan kunjungan yang sama.
     *
     * Klien 28 Nov 2026: "2 job dengan 1 kali kunjungan" — job rental-rental yang jatuh di bulan
     * yang sama tetap 2 baris job, tetapi SATU kunjungan (satu baris Job View, satu batch Material
     * Assign, satu nomor JS). Kunci kunjungannya: jarak hari dari service pertama =
     * (period - 1) x service_interval_days (NULL = 30, data lama/bulanan). TestRO2b1x periode 2
     * (60 hari) dan TestVG1b1x periode 3 (2 x 30) → kunjungan yang sama; bulan berbeda tetap terpisah.
     *
     * Dihitung dari period (bukan schedule_date), jadi ruangan-ruangan satu periode yang tanggalnya
     * sedikit berbeda tetap satu kunjungan, dan untuk data lama/seri bulanan kuncinya sebanding satu-
     * satu dengan period (perilaku lama tidak berubah). Harus sama dengan serviceVisitGroupingSql().
     */
    public function serviceVisitKey(): string
    {
        if ($this->usesServiceVisitOffset()) {
            $days = (int) ($this->getAttributes()['service_interval_days'] ?? 0);
            $days = $days > 0 ? $days : self::DEFAULT_SERVICE_SERIES_INTERVAL_DAYS;

            return 'visit:'.(((int) $this->period - 1) * $days);
        }

        return 'period:'.($this->period ?? 'no-period');
    }

    /** Job service berperiode: kunjungannya dikenali dari jarak hari, bukan nomor periode. */
    public function usesServiceVisitOffset(): bool
    {
        $type = strtolower(trim((string) ($this->type ?? '')));

        return in_array($type, ['service', 'service_first', 'service_routine'], true)
            && filled($this->period)
            && is_numeric($this->period);
    }

    /**
     * Batasi query saudara ke kunjungan yang sama. Untuk job service, nomor periode saudara bisa
     * berbeda (seri rental lain), jadi query tidak dibatasi period; pemanggil wajib menyaring hasil
     * dengan isSameServiceVisitAs(). Job lain tetap dibatasi period seperti dulu.
     */
    public function constrainToSameServiceVisit($query)
    {
        if ($this->usesServiceVisitOffset()) {
            return $query->whereNotNull('period');
        }

        return $this->period !== null
            ? $query->where('period', $this->period)
            : $query->whereNull('period');
    }

    public function isSameServiceVisitAs(self $other): bool
    {
        return $this->serviceVisitKey() === $other->serviceVisitKey();
    }

    /**
     * Ekspresi SQL padanan serviceVisitKey() untuk GROUP BY: [pengganti kolom period, jarak hari].
     *
     * @return array{0: string, 1: string}
     */
    public static function serviceVisitGroupingSql(bool $hasIntervalColumn): array
    {
        $isServiceWithPeriod = "LOWER(COALESCE(type, '')) IN ('service', 'service_first', 'service_routine') AND period IS NOT NULL AND period <> ''";
        $interval = $hasIntervalColumn
            ? 'COALESCE(NULLIF(service_interval_days, 0), '.self::DEFAULT_SERVICE_SERIES_INTERVAL_DAYS.')'
            : (string) self::DEFAULT_SERVICE_SERIES_INTERVAL_DAYS;

        return [
            "CASE WHEN {$isServiceWithPeriod} THEN NULL ELSE period END",
            "CASE WHEN {$isServiceWithPeriod} THEN (period - 1) * {$interval} ELSE NULL END",
        ];
    }

    /** Interval hari seri service dari RentalServiceFrequency (bulanan 1x = 30). */
    public static function serviceSeriesIntervalDays(?int $frequencyMonths, ?int $frequencyTimesPerMonth): int
    {
        $months = max(1, (int) $frequencyMonths);
        $times = max(1, (int) $frequencyTimesPerMonth);

        return max(1, (int) floor((30 * $months) / $times));
    }

    // Service Frequency Methods
    public function calculateServiceInterval()
    {
        if (!$this->service_frequency || !$this->schedule_date) {
            return null;
        }

        // Formula from CLIENT-FEEDBACK-ENHANCEMENT.md
        // 1. Add one month to start date
        $endOfMonth = $this->schedule_date->copy()->addMonth();

        // 2. Calculate difference in days
        $daysDifference = $this->schedule_date->diffInDays($endOfMonth);

        // 3. Divide by service frequency
        $interval = $daysDifference / $this->service_frequency;

        // 4. Round up the result
        $intervalDays = ceil($interval);

        $this->update([
            'service_interval_days' => $intervalDays,
            'next_service_date' => $this->schedule_date->copy()->addDays($intervalDays)
        ]);

        return $intervalDays;
    }

    /**
     * Types that occupy a slot in the rental's service timeline. Install counts
     * as service #1 (all materials fresh at install per the XFreqService rule).
     */
    private const SERVICE_SEQUENCE_ANCHOR_TYPES = [
        'install', 'install_free', 'service', 'service_first', 'service_routine',
    ];

    /** Recurring service types that the XFreqService interval spreads material across. */
    private const RECURRING_SERVICE_TYPES = ['service', 'service_first', 'service_routine'];

    private ?int $cachedServiceSequenceNumber = null;
    private bool $serviceSequenceNumberResolved = false;

    /**
     * 1-based ordinal of this job within its contract's service timeline, counting
     * install as #1. Used with RentalDetail::isDueAtServiceSequence() to decide which
     * materials are due on this service. Computed dynamically (no stored column) so it
     * works for existing contracts without a backfill. Returns null when not applicable.
     */
    public function getServiceSequenceNumber(): ?int
    {
        if ($this->serviceSequenceNumberResolved) {
            return $this->cachedServiceSequenceNumber;
        }
        $this->serviceSequenceNumberResolved = true;

        $date = $this->schedule_date ?? $this->expected_date;
        // job_schedules has no contract_id column of its own — contract linkage
        // only exists via job_advices.contract_id, so it must be resolved through
        // the jobAdvice relation (not $this->contract_id, which is always null).
        $contractId = $this->jobAdvice?->contract_id;

        if (!$contractId
            || !in_array($this->type, self::SERVICE_SEQUENCE_ANCHOR_TYPES, true)
            || !$date) {
            return $this->cachedServiceSequenceNumber = null;
        }

        // QA 29 Nov 2026 (BLP-CA/26-11/0006, Ruang-5 TestVG1b1x PRE 1x / CARBON 6x / HEPA 12x):
        // menghitung urutan dari SELURUH job kontrak ikut menghitung ruangan & rental lain, jadi
        // service periode 6 jadi urutan ke-37 (semua filter keluar) dan periode 12 jadi ke-75
        // (hanya PRE). Job service yang punya `period` sudah membawa nomor urutnya sendiri per
        // ruangan/seri rental: urutan = period, +1 bila JA-nya punya job install (install = #1).
        $period = $this->getAttributes()['period'] ?? null;
        if (in_array($this->type, self::RECURRING_SERVICE_TYPES, true)
            && is_numeric($period) && (int) $period >= 1) {
            $installed = $this->job_advice_id
                && static::query()
                    ->where('job_advice_id', $this->job_advice_id)
                    ->whereIn('type', ['install', 'install_free'])
                    ->exists();

            return $this->cachedServiceSequenceNumber = (int) $period + ($installed ? 1 : 0);
        }

        // Position of this job among the contract's anchor jobs, ordered by
        // (date, install-before-service, id). Install = 1, first service = 2, ...
        //
        // The install-before-service tie-break is load-bearing: install and the first
        // service are routinely created on the SAME date, and ordering by id alone puts
        // whichever row was inserted first at #1. When that was the service, install
        // became #2 and every material's due-service shifted by one for the whole
        // contract. Install anchors the timeline by definition (see the class constant
        // docblock), so it must win a same-date tie regardless of insertion order.
        $anchors = static::query()
            ->whereHas('jobAdvice', fn ($q) => $q->where('contract_id', $contractId))
            ->whereIn('type', self::SERVICE_SEQUENCE_ANCHOR_TYPES)
            ->get(['id', 'type', 'schedule_date', 'expected_date'])
            ->sortBy(fn ($anchor) => sprintf(
                '%s|%d|%012d',
                $this->anchorDateKey($anchor),
                $this->anchorTypeRank($anchor),
                (int) $anchor->id
            ))
            ->values();

        $position = $anchors->search(fn ($anchor) => (int) $anchor->id === (int) $this->id);

        if ($position === false) {
            return $this->cachedServiceSequenceNumber = null;
        }

        return $this->cachedServiceSequenceNumber = $position + 1;
    }

    /** Sortable date for the service timeline; falls back to expected_date. */
    private function anchorDateKey($schedule): string
    {
        $date = $schedule->schedule_date ?? $schedule->expected_date;

        return $date ? $date->format('Y-m-d') : '9999-12-31';
    }

    /** Install types sort before service types on the same date. */
    private function anchorTypeRank($schedule): int
    {
        return in_array($schedule->type, ['install', 'install_free'], true) ? 0 : 1;
    }

    /**
     * Whether the XFreqService per-service material interval filter should be applied
     * for this job against the given rental details. False (no filtering) unless this is
     * a recurring service job and the rental actually has XFreqService configured (any
     * detail with a multiplier >= 1) — so un-configured rentals keep their current
     * full-BOM behaviour.
     */
    public function serviceIntervalFilteringActive($rentalDetails): bool
    {
        if (!in_array($this->type, self::RECURRING_SERVICE_TYPES, true)) {
            return false;
        }

        // 0x juga "terkonfigurasi" (install saja, aturan klien 26 Nov): rental Unit Only yang
        // semua komponennya 0x (DHS7600S--A) dulu lolos filter dan Standing/Tray keluar di CSR.
        return collect($rentalDetails)
            ->contains(fn ($detail) => $detail->service_frequency_multiplier !== null);
    }

    public function generateNextServiceDates($months = 6)
    {
        if (!$this->service_interval_days || !$this->schedule_date) {
            return [];
        }

        $dates = [];
        $currentDate = $this->schedule_date->copy();

        for ($i = 0; $i < $months; $i++) {
            $currentDate->addDays($this->service_interval_days);
            $dates[] = $currentDate->copy();
        }

        return $dates;
    }

    public function getServiceFrequencyLabel()
    {
        if (!$this->service_frequency) {
            return 'Not Set';
        }

        $labels = [
            1 => 'Once per month',
            2 => 'Twice per month',
            3 => 'Three times per month',
            4 => 'Four times per month',
            6 => 'Every 2 months',
            9 => 'Every 3 months',
            12 => 'Every 4 months',
            15 => 'Every 5 months',
            18 => 'Every 6 months',
            36 => 'Once per year'
        ];

        return $labels[$this->service_frequency] ?? "{$this->service_frequency} times per month";
    }

    public function getServicePeriodTypeLabel()
    {
        $labels = [
            'monthly' => 'Monthly',
            'bi_monthly' => 'Bi-Monthly',
            'quarterly' => 'Quarterly',
            'semi_annually' => 'Semi-Annually',
            'annually' => 'Annually'
        ];

        return $labels[$this->service_period_type] ?? ucfirst($this->service_period_type);
    }

    /**
     * Auto-update expected date based on service frequency
     * This method should be called daily via cron job
     */
    public function updateExpectedDateBasedOnFrequency()
    {
        if (!$this->service_frequency || !$this->schedule_date) {
            return false;
        }

        $today = now()->startOfDay();
        $scheduleDate = $this->schedule_date->startOfDay();

        // Calculate days since schedule date
        $daysSinceSchedule = $today->diffInDays($scheduleDate);

        // Calculate service interval in days
        $serviceIntervalDays = $this->calculateServiceIntervalDays();

        if (!$serviceIntervalDays) {
            return false;
        }

        // Find the next service date based on frequency
        $nextServiceDate = $this->calculateNextServiceDate($today, $scheduleDate, $serviceIntervalDays);

        if ($nextServiceDate && $nextServiceDate != $this->expected_date) {
            $this->update([
                'expected_date' => $nextServiceDate,
                'updated_by' => 1 // System update
            ]);

            return true;
        }

        return false;
    }

    /**
     * Calculate service interval in days based on frequency
     */
    private function calculateServiceIntervalDays()
    {
        if (!$this->service_frequency) {
            return null;
        }

        // For monthly frequency, calculate days per service
        $daysInMonth = 30; // Approximate
        $intervalDays = $daysInMonth / $this->service_frequency;

        return ceil($intervalDays);
    }

    /**
     * Calculate next service date based on current date and frequency
     */
    private function calculateNextServiceDate($today, $scheduleDate, $intervalDays)
    {
        $currentDate = $scheduleDate->copy();
        $serviceDates = [];

        // Generate service dates for the next 3 months
        for ($i = 0; $i < 12; $i++) { // 12 iterations to cover 3 months with 3x/month
            $currentDate->addDays($intervalDays);
            $serviceDates[] = $currentDate->copy();
        }

        // Find the next service date that is >= today
        foreach ($serviceDates as $serviceDate) {
            if ($serviceDate->gte($today)) {
                return $serviceDate;
            }
        }

        return null;
    }

    /**
     * Static method to update all job schedules' expected dates
     * This should be called daily via cron job
     */
    public static function updateAllExpectedDates()
    {
        $updatedCount = 0;

        $jobSchedules = self::whereNotNull('service_frequency')
            ->whereNotNull('schedule_date')
            ->where('status', '!=', 'completed')
            ->get();

        foreach ($jobSchedules as $jobSchedule) {
            if ($jobSchedule->updateExpectedDateBasedOnFrequency()) {
                $updatedCount++;
            }
        }

        return $updatedCount;
    }

    // Job Reference Enhancement Methods
    public function assignJobReference($referenceNumber, $userId = null)
    {
        $this->update([
            'job_reference_number' => $referenceNumber,
            'updated_by' => $userId ?? auth()->id()
        ]);
    }

    public function hasJobReference()
    {
        return !empty($this->job_reference_number);
    }

    public function getJobReferenceDisplayAttribute()
    {
        return $this->job_reference_number ?: 'Not Assigned';
    }

    public function scopeWithJobReference($query)
    {
        return $query->whereNotNull('job_reference_number');
    }

    public function scopeWithoutJobReference($query)
    {
        return $query->whereNull('job_reference_number');
    }

    public function scopeByJobReference($query, $referenceNumber)
    {
        return $query->where('job_reference_number', $referenceNumber);
    }
}
