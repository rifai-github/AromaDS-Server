<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobScheduleRoom extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'job_schedule_id',
        'job_advice_room_id',
        'room_name',
        'room_id',
        'status',
        'started_at',
        'started_by',
        'start_latitude',
        'start_longitude',
        'completed_at',
        'completed_by',
        'completion_source',
        'material_return_status',
        'material_return_at',
        'material_return_by',
        'material_return_id',
        'notes',
        'completion_notes',
        'rental_notes',
        'material_return_notes',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'material_return_at' => 'datetime',
    ];

    // Status constants
    const STATUS_PENDING = 'pending';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_CANCELLED = 'cancelled';

    // Material return status constants
    const MATERIAL_RETURN_NOT_REQUIRED = 'not_required';
    const MATERIAL_RETURN_PENDING = 'pending';
    const MATERIAL_RETURN_RETURNED = 'returned';
    const MATERIAL_RETURN_CANCELLED = 'cancelled';

    /**
     * Relationships
     */
    
    public function jobSchedule()
    {
        return $this->belongsTo(JobSchedule::class);
    }

    public function jobAdviceRoom()
    {
        return $this->belongsTo(JobAdviceRoom::class);
    }

    public function room()
    {
        return $this->belongsTo(MasterRoom::class, 'room_id');
    }

    public function completedBy()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function startedBy()
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function materialReturnBy()
    {
        return $this->belongsTo(User::class, 'material_return_by');
    }

    public function materialReturn()
    {
        return $this->belongsTo(MaterialReturn::class, 'material_return_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * STUDY CASE B2: Relationship with room assignment
     */
    public function roomAssignment()
    {
        return $this->hasOne(JobScheduleRoomAssignment::class);
    }

    /**
     * Multi-rental support: Relationship to all rentals linked to this room
     * Via pivot table job_schedule_room_rentals
     */
    public function rentals()
    {
        return $this->hasMany(JobScheduleRoomRental::class);
    }

    /**
     * Get all JobAdviceRooms linked to this JobScheduleRoom via pivot
     */
    public function jobAdviceRooms()
    {
        return $this->hasManyThrough(
            JobAdviceRoom::class,
            JobScheduleRoomRental::class,
            'job_schedule_room_id', // FK on pivot
            'id', // PK on JobAdviceRoom
            'id', // PK on this model
            'job_advice_room_id' // FK on pivot pointing to JobAdviceRoom
        );
    }

    /**
     * Scopes
     */
    
    public function scopeByJobSchedule($query, $jobScheduleId)
    {
        return $query->where('job_schedule_id', $jobScheduleId);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', self::STATUS_IN_PROGRESS);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    public function scopeNotCompleted($query)
    {
        return $query->where('status', '!=', self::STATUS_COMPLETED);
    }

    /**
     * Methods
     */
    
    /**
     * Mark room as completed
     */
    /**
     * UAT 24 Nov 2026: jumlah rental per room dulu ditulis sistem ke kolom notes
     * ("Rentals in this room: 2", "Auto CSR for active Unit On Wall rentals: 1") dan tampil
     * sebagai Rental Remark seolah diisi teknisi/admin. Teks itu kini tak ditulis lagi dan
     * yang sudah tersimpan disembunyikan dari tampilan.
     */
    public static function isSystemNote(?string $notes): bool
    {
        if ($notes === null) {
            return false;
        }

        // QA 26 Nov 2026: penanda baris pelacak rental APK juga tampil sebagai Rental Remark.
        // Teksnya tetap ditulis (isMobileTrackingPlaceholderRoom mencocokkannya), hanya disembunyikan.
        return preg_match('/^\s*(Rentals in this room|Auto CSR for active Unit On Wall rentals):\s*\d+\s*$/i', $notes) === 1
            || in_array(strtolower(trim($notes)), [
                'mobile rental-level tracking',
                'fallback mobile room for remove job without room linkage.',
            ], true);
    }

    /**
     * Catatan penyelesaian otomatis buatan sistem (bukan ketikan teknisi/admin). QA 26 Nov 2026:
     * "Auto-synced from active Unit On Wall during mobile verification retry" tampil di kolom
     * Catatan Teknisi. Teksnya tetap disimpan (label Done lama membacanya), hanya disembunyikan.
     */
    public static function isSystemCompletionNote(?string $notes): bool
    {
        return $notes !== null && in_array(strtolower(trim($notes)), [
            'completed via mobile app',
            'completed with unit package via mobile app',
            'auto-synced from active unit on wall during mobile verification retry',
            'completed manually via web admin',
            'completed via web done job',
        ], true);
    }

    /** completion_notes tanpa teks otomatis sistem (kolom Catatan Teknisi). */
    public function getDisplayCompletionNotesAttribute(): ?string
    {
        $notes = $this->completion_notes;

        return self::isSystemCompletionNote($notes) || trim((string) $notes) === '' ? null : $notes;
    }

    /** notes tanpa teks sistem jumlah rental. */
    public function getRemarkNotesAttribute(): ?string
    {
        $notes = $this->notes;

        return self::isSystemNote($notes) || trim((string) $notes) === '' ? null : $notes;
    }

    public const SOURCE_WEB = 'web';

    public const SOURCE_APP = 'app';

    /** Kolom completion_source ada (migration 2026_11_25_000002); fixture test lama tanpa kolom ini. */
    public static function supportsCompletionSource(): bool
    {
        return once(fn () => \Illuminate\Support\Facades\Schema::hasColumn('job_schedule_rooms', 'completion_source'));
    }

    /**
     * @param  string|null  $source  self::SOURCE_WEB / self::SOURCE_APP (UAT 24 Nov 2026: kolom "Done")
     */
    public function markAsCompleted($userId = null, $notes = null, ?string $source = null)
    {
        $updateData = [
            'status' => self::STATUS_COMPLETED,
            'completed_at' => now(),
            'completed_by' => $userId ?? auth()->id(),
        ];

        if ($notes) {
            $updateData['completion_notes'] = trim($notes);
        }

        if ($source && self::supportsCompletionSource()) {
            $updateData['completion_source'] = $source;
        }

        $this->update($updateData);
    }

    /**
     * UAT 24 Nov 2026: label kolom "Done" di tab Rental & Team - "Done by Web" / "Done by App",
     * atau null bila room belum selesai. Room yang selesai sebelum kolom completion_source ada
     * ditebak dari catatan penyelesaiannya; baris backfill Catalyst (tanpa user, jam 00:00) =
     * "Import".
     */
    /**
     * true = ada log complete_room APK untuk room ini; false = tidak ada padahal log APK sudah
     * berjalan saat room ini selesai; null = tidak bisa dipastikan (tabel log belum ada / room
     * selesai sebelum log pertama).
     */
    private function completedThroughMobileSyncLog(): ?bool
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('mobile_sync_logs') || ! $this->completed_at) {
            return null;
        }

        $firstLogAt = once(fn () => \Illuminate\Support\Facades\DB::table('mobile_sync_logs')->min('created_at'));
        if (! $firstLogAt || $this->completed_at->lt(\Carbon\Carbon::parse($firstLogAt))) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::table('mobile_sync_logs')
            ->where('job_schedule_room_id', $this->id)
            ->where('action', 'complete_room')
            ->exists();
    }

    public function getCompletionSourceLabelAttribute(): ?string
    {
        if ($this->status !== self::STATUS_COMPLETED) {
            return null;
        }

        $source = $this->attributes['completion_source'] ?? null;
        if (! $source) {
            $notes = strtolower((string) $this->completion_notes);
            if (str_contains($notes, 'via web') || str_contains($notes, 'web admin')) {
                $source = self::SOURCE_WEB;
            } elseif (str_contains($notes, 'via mobile app') || str_contains($notes, 'auto-synced from active unit on wall')) {
                $source = self::SOURCE_APP;
            } elseif (! $this->completed_by && $this->completed_at && $this->completed_at->format('H:i:s') === '00:00:00') {
                return 'Import';
            } else {
                // Selesai sebelum kolom completion_source ada, dengan catatan ketikan pengguna.
                // QA 26 Nov (JKT-IF/26-11/0001): room yang diselesaikan di web berlabel "Done by
                // App" karena catatannya ketikan admin. APK selalu meninggalkan log complete_room
                // di mobile_sync_logs; tanpa log itu, room ini diselesaikan dari web.
                $source = $this->completedThroughMobileSyncLog() === false ? self::SOURCE_WEB : self::SOURCE_APP;
            }
        }

        return $source === self::SOURCE_WEB ? 'Done by Web' : 'Done by App';
    }

    /**
     * Record when the technician opened this room, once.
     *
     * First open wins: a technician reopens a room card several times per visit, and
     * overwriting would drag the start towards the finish until the pair says nothing.
     * A room already closed keeps its status - only a pending room moves to in_progress.
     */
    public function markAsStarted($userId = null, $startedAt = null, $latitude = null, $longitude = null): bool
    {
        if ($this->started_at) {
            return false;
        }

        $this->started_at = $startedAt ?? now();
        $this->started_by = $userId ?? auth()->id();
        $this->start_latitude = $latitude;
        $this->start_longitude = $longitude;

        if ($this->status === self::STATUS_PENDING) {
            $this->status = self::STATUS_IN_PROGRESS;
        }

        $this->save();

        return true;
    }

    /**
     * Mark room as in progress
     */
    public function markAsInProgress()
    {
        $this->update([
            'status' => self::STATUS_IN_PROGRESS
        ]);
    }

    /**
     * Check if room is completed
     */
    public function isCompleted()
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * Check if material return is required
     */
    public function requiresMaterialReturn()
    {
        return $this->material_return_status === self::MATERIAL_RETURN_PENDING;
    }

    /**
     * Get display rental name attribute
     * Used for display in Job Schedule view
     * priority: rental_alias -> rental_name
     */
    public function getDisplayRentalNameAttribute()
    {
        $rentalLinks = $this->relationLoaded('rentals')
            ? $this->rentals
            : $this->rentals()->with([
                'jobAdviceRoom.rentalProduct',
            ])->get();

        if ($rentalLinks->isNotEmpty()) {
            $names = $rentalLinks
                ->map(function ($link) {
                    $jaRoom = $link->jobAdviceRoom;
                    if (! $jaRoom) {
                        return null;
                    }

                    if ($jaRoom->contract_rental_id) {
                        $contractRental = \App\Models\ContractRental::find($jaRoom->contract_rental_id);
                        if ($contractRental && ! empty($contractRental->rental_alias)) {
                            return $contractRental->rental_alias;
                        }
                    }

                    if ($jaRoom->quotation_detail_id) {
                        $quotationDetail = \App\Models\QuotationDetail::find($jaRoom->quotation_detail_id);
                        if ($quotationDetail && ! empty($quotationDetail->rental_alias)) {
                            return $quotationDetail->rental_alias;
                        }
                    }

                    return $jaRoom->rentalProduct?->rental_name
                        ?? $jaRoom->rental_name
                        ?? null;
                })
                ->filter()
                ->unique()
                ->values();

            if ($names->isNotEmpty()) {
                return $names->implode(', ');
            }
        }

        // Try getting the rental_alias first
        if ($this->jobAdviceRoom) {
            // 1. From Job Advice Room IDs directly
            if ($this->jobAdviceRoom->contract_rental_id) {
                $cr = \App\Models\ContractRental::find($this->jobAdviceRoom->contract_rental_id);
                if ($cr && !empty($cr->rental_alias)) {
                    return $cr->rental_alias;
                }
            } elseif ($this->jobAdviceRoom->quotation_detail_id) {
                $qd = \App\Models\QuotationDetail::find($this->jobAdviceRoom->quotation_detail_id);
                if ($qd && !empty($qd->rental_alias)) {
                    return $qd->rental_alias;
                }
            }
            
            // 2. Fallback to ContractRoom if ids not available
            if ($this->jobAdviceRoom->contractRoom) {
                $crQuery = \App\Models\ContractRental::where('contract_id', $this->jobAdviceRoom->contractRoom->contract_id);
                
                // Try to match by master_rental_id if available on contractRoom's rentalProduct
                if ($this->jobAdviceRoom->contractRoom->rentalProduct) {
                    $crQuery->where('master_rental_id', $this->jobAdviceRoom->contractRoom->rentalProduct->id);
                } else {
                    // Otherwise try to match by room_id or null
                    $crQuery->where(function($q) {
                        $q->where('room_id', $this->jobAdviceRoom->contractRoom->room_id)->orWhereNull('room_id');
                    });
                }
                
                $cr = $crQuery->first();
                if ($cr && !empty($cr->rental_alias)) {
                    return $cr->rental_alias;
                }
            }
            
            // 3. Fallback to QuotationDetail if ids not available
            if ($this->jobAdviceRoom->quotationRoom) {
                $qdQuery = \App\Models\QuotationDetail::where('quotation_id', $this->jobAdviceRoom->quotationRoom->quotation_id);
                
                if ($this->jobAdviceRoom->quotationRoom->room_id) {
                    $qdQuery->where('room_id', $this->jobAdviceRoom->quotationRoom->room_id);
                }
                
                if ($this->jobAdviceRoom->quotationRoom->rentalProduct) {
                    $qdQuery->where('master_rental_id', $this->jobAdviceRoom->quotationRoom->rentalProduct->id);
                }
                
                $qd = $qdQuery->first();
                if ($qd && !empty($qd->rental_alias)) {
                    return $qd->rental_alias;
                }
            }
        }

        // Check if this is a Change Rental job
        $isChangeRental = false;
        if ($this->jobAdviceRoom && $this->jobAdviceRoom->jobAdvice) {
            $type = strtolower($this->jobAdviceRoom->jobAdvice->type ?? '');
            $isChangeRental = in_array($type, ['change rental', 'change_rental', 'change', 'change unit', 'change_unit']);
        }

        // STUDY CASE B3: For Change Rental, ALWAYS prioritize the rentalProduct (New Rental)
        // because the snapshot (rental_name) might still hold the Old Rental name
        if ($isChangeRental) {
            if ($this->jobAdviceRoom && $this->jobAdviceRoom->rentalProduct) {
                return $this->jobAdviceRoom->rentalProduct->rental_name;
            }
        }

        // 3. Try from JobAdviceRoom snapshot (if available and NOT change rental)
        if ($this->jobAdviceRoom && $this->jobAdviceRoom->rental_name) {
            return $this->jobAdviceRoom->rental_name;
        }

        // 4. Try from JobAdviceRoom relationship to MasterRental
        if ($this->jobAdviceRoom && $this->jobAdviceRoom->rentalProduct) {
            return $this->jobAdviceRoom->rentalProduct->rental_name;
        }

        // 5. Try from ContractRoom relationship (Contract fallback)
        if ($this->jobAdviceRoom && $this->jobAdviceRoom->contractRoom && $this->jobAdviceRoom->contractRoom->rentalProduct) {
            return $this->jobAdviceRoom->contractRoom->rentalProduct->rental_name;
        }

        return '-';
    }

    /**
     * MOM: Status Text Accessor with Granular Logic
     * Standardize status labels and colors across the application
     * Implementation follows logic from JobScheduleController to ensure consistency
     */
    public function getStatusTextAttribute()
    {
        $job = $this->jobSchedule;
        if (!$job) return ucfirst($this->status ?? 'pending');

        $status = $this->resolveStatusLogicKey();

        $statusMap = [
            'scheduled' => 'New Job',
            'new_job' => 'New Job',
            'assign_team' => 'Assign Team',
            'assign_material' => 'Material Assign',
            'barang_dipersiapkan' => 'Material in Prep',
            'material_issue' => 'Material in Prep',
            'barang_siap_diambil' => 'Material Ready',
            'barang_diambil' => 'Material Issued',
            'teknisi_tiba_dilokasi' => 'Teknisi tiba dilokasi',
            'teknisi_sedang_pengerjaan' => 'Teknisi sedang pengerjaan',
            'teknisi_selesai_pengerjaan' => 'Teknisi selesai pengerjaan',
            'meninggalkan_lokasi' => 'Meninggalkan lokasi',
            'done_job' => 'Done Job',
            'completed' => 'Done Job',
            'in_progress' => 'In Progress',
            'cancelled' => 'Cancelled',
            'pending' => 'Pending',
            'force_majeure' => 'Force Majeure',
            'rescheduled' => 'Rescheduled',
            'suspend' => 'Suspend (No Invoice)',
            'dpf' => 'DPF (Done but Force-charged)',
        ];

        return $statusMap[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    public function getStatusBadgeClassAttribute()
    {
        return 'status-' . str_replace('_', '-', $this->resolveStatusLogicKey());
    }

    /**
     * Internal helper to get the status key for badge class calculation
     * without duplicating the heavy logic
     */
    public function getStatusLogicKeyAttribute()
    {
        return $this->resolveStatusLogicKey();
    }

    private function resolveStatusLogicKey(): string
    {
        $job = $this->jobSchedule;
        if (!$job) return $this->status ?? 'pending';

        $status = $job->status;
        if (in_array($status, ['assign_material', 'barang_dipersiapkan', 'barang_siap_diambil', 'barang_diambil', 'material_issue'])) {
            $materialIssuesByRoom = $this->materialIssuesByRoomForStatus($job);
            $roomKey = $this->normalizeRoomNameForStatus($this->room_name);
            $roomMaterialIssues = $materialIssuesByRoom->get($roomKey, collect());
            $thisRoomHasMaterial = $roomMaterialIssues->isNotEmpty();

            if ($thisRoomHasMaterial) {
                $issueNumbers = $roomMaterialIssues
                    ->pluck('issue_number')
                    ->filter()
                    ->unique()
                    ->values();

                if ($issueNumbers->isNotEmpty()) {
                    $inventoryIssuingStatuses = \App\Models\InventoryIssuing::whereIn('reference_no', $issueNumbers->all())
                        ->whereNull('deleted_at')
                        ->pluck('status');

                    if ($inventoryIssuingStatuses->contains(fn ($status) => in_array($status, ['sent', 'received'], true))) {
                        return 'barang_diambil';
                    }

                    if ($inventoryIssuingStatuses->contains('processed')) {
                        return 'barang_siap_diambil';
                    }

                    if ($inventoryIssuingStatuses->contains('pending')) {
                        return 'barang_dipersiapkan';
                    }
                }

                if ($roomMaterialIssues->contains(fn ($issue) => $issue->status === 'issued')) {
                    return 'barang_dipersiapkan';
                }

                return 'assign_material';
            }

            if (!$thisRoomHasMaterial) {
                if ($materialIssuesByRoom->isNotEmpty()) {
                    return 'scheduled';
                }
            }
        }
        return $status;
    }

    private function materialIssuesByRoomForStatus(JobSchedule $job)
    {
        $jobs = collect([$job]);

        // Hengky 11 Des 2026: filter Material Assign 504 - tiap ruangan mengulang query yang sama
        // untuk semua job se-nomor. Simpan per request web (bukan di console/queue yang hidup lama).
        $memo = (! app()->runningInConsole() && request()->isMethod('GET') && !empty($job->job_number)) ? request()->attributes : null;
        $memoKey = 'job-room-status-material-issues:'.$job->job_number;
        if ($memo?->has($memoKey)) {
            return $memo->get($memoKey);
        }

        if (!empty($job->job_number)) {
            $jobs = JobSchedule::with([
                    'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
                ])
                ->where('job_number', $job->job_number)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->get();
        } elseif (!$job->relationLoaded('jobAssignSchedules')) {
            $job->loadMissing('jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items');
        }

        return $jobs->flatMap(function ($groupJob) {
            return $groupJob->jobAssignSchedules
                ->flatMap(fn ($jas) => $jas->jobAssignMaterialIssues)
                ->map(fn ($jami) => $jami->materialIssue)
                ->filter()
                ->flatMap(function ($materialIssue) {
                    return $materialIssue->items->map(function ($item) use ($materialIssue) {
                        return [
                            'room_key' => $this->normalizeRoomNameForStatus($item->room_name),
                            'material_issue' => $materialIssue,
                        ];
                    });
                });
        })
        ->filter(fn ($row) => $row['room_key'] !== '')
        ->groupBy('room_key')
        ->map(fn ($rows) => $rows->pluck('material_issue')->unique('id')->values())
        ->tap(fn ($result) => $memo?->set($memoKey, $result));
    }

    private function normalizeRoomNameForStatus(?string $roomName): string
    {
        return strtolower(trim((string) $roomName));
    }
}
