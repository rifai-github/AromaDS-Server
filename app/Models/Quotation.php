<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\AutoFilterable;
use Illuminate\Validation\ValidationException;

class Quotation extends Model
{
    use HasFactory, SoftDeletes, AutoFilterable;

    protected $fillable = [
        'quotation_number',
        'prospect_id',
        'customer_id',
        'survey_id',
        'quotation_date',
        'valid_until',
        'company_name',
        'pic_name',
        'pic_email',
        'pic_phone',
        'billing_methods',
        'status',
        'rental_period',
        'rental_unit',
        'payment_method',
        'terms_of_payment',
        'marketing_id',
        'branch_id', // Multi-branch support
        'approved_by',
        'date_approved',
        'internal_notes',
        'additional_notes',
        'quotation_type',
        'existing_contract_id',
        'revision_number',
        'is_latest_revision',
        'total_amount',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'terms_conditions',
        'created_by',
        'updated_by',
        // New fields for enhancements
        'price_basis',
        'top_months',
        'goal_sq'
    ];

    protected $casts = [
        'quotation_date' => 'date',
        'valid_until' => 'date',
        'total_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'is_latest_revision' => 'boolean',
        'revision_number' => 'integer',
        'date_approved' => 'datetime'
    ];

    protected $appends = [
        'approved_by_display_name',
        'is_auto_approved',
    ];

    // Relationships
    public function prospect()
    {
        return $this->belongsTo(Prospect::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }

    // Multiple Survey Enhancement relationships
    public function quotationSurveys()
    {
        return $this->hasMany(QuotationSurvey::class);
    }

    public function surveys()
    {
        return $this->belongsToMany(Survey::class, 'quotation_surveys')
            ->withPivot('added_at', 'added_by', 'sort_order')
            ->withTimestamps();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function marketing()
    {
        // 30 Nov 2026: user di luar Excel Employee di-soft delete; nama marketing SQ/kontrak lama tetap tampil.
        return $this->belongsTo(User::class, 'marketing_id')->withTrashed();
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function getIsAutoApprovedAttribute(): bool
    {
        return $this->status === 'approved'
            && $this->approved_by === null
            && $this->date_approved !== null;
    }

    public function getApprovedByDisplayNameAttribute(): string
    {
        if ($this->approver) {
            return $this->approver->name;
        }

        if ($this->is_auto_approved) {
            $marketingName = $this->marketing?->name
                ?? $this->creator?->name
                ?? 'System';

            return "{$marketingName} (Auto Approve)";
        }

        return 'N/A';
    }

    public function contracts()
    {
        return $this->hasMany(Contract::class, 'quotation_id');
    }

    public static function formatTermsOfPaymentLabel($value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        $value = trim((string) $value);

        if (strcasecmp($value, 'Tahunan') === 0) {
            return '1x Advance';
        }

        return ucwords(str_replace('_', ' ', $value));
    }

    public function getTermsOfPaymentLabelAttribute(): string
    {
        return self::formatTermsOfPaymentLabel($this->terms_of_payment);
    }

    /** Basis Harga SQ (quotations.price_basis): 'room' = per ruangan, 'rental' = per rental. */
    public const PRICE_BASIS_LABELS = [
        'room' => 'Per Ruangan',
        'rental' => 'Per Rental',
    ];

    public static function priceBasisLabel($value): string
    {
        return self::PRICE_BASIS_LABELS[strtolower(trim((string) $value))] ?? '-';
    }

    public function existingContract()
    {
        return $this->belongsTo(Contract::class, 'existing_contract_id')
            ->withTrashed()
            ->withoutGlobalScopes();
    }

    /**
     * Klien 6 Des 2026 (#25): SQ Renewal boleh menggabung lebih dari satu kontrak lama.
     * Pivot quotation_renewal_sources memuat SEMUA sumber (yang utama = existing_contract_id,
     * sort_order 0). Pakai renewalSourceContractIds() untuk membaca: aman bila tabel belum ada.
     */
    public function renewalSourceContracts()
    {
        return $this->belongsToMany(Contract::class, 'quotation_renewal_sources', 'quotation_id', 'contract_id')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('quotation_renewal_sources.sort_order');
    }

    /**
     * Kontrak lama SQ ini: kontrak renewal ADS (existing + sumber gabungan) atau nomor lama Catalyst.
     * Dipakai filter/kotak search list SQ & Contract (DR, Pak Hengky 21 Des 2026).
     */
    public function scopeOldContractLike($query, string $like)
    {
        return $query->where(function ($old) use ($like) {
            $old->whereHas('existingContract', fn ($contract) => $contract->where('contract_number', 'like', $like))
                ->orWhereHas('quotationDetails', fn ($detail) => $detail->where('old_contract_number', 'like', $like));
            if (static::renewalSourcesTableExists()) {
                $old->orWhereHas('renewalSourceContracts', fn ($contract) => $contract->where('contracts.contract_number', 'like', $like));
            }
        });
    }

    public static function renewalSourcesTableExists(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('quotation_renewal_sources');
    }

    /**
     * Semua kontrak sumber renewal, kontrak utama (existing_contract_id) selalu pertama.
     *
     * @return int[]
     */
    public function renewalSourceContractIds(): array
    {
        return static::renewalSourceContractIdsFor($this->id, $this->existing_contract_id);
    }

    /**
     * @return int[]
     */
    public static function renewalSourceContractIdsFor($quotationId, $existingContractId = null): array
    {
        $ids = [];

        if ($existingContractId) {
            $ids[] = (int) $existingContractId;
        }

        if ($quotationId && static::renewalSourcesTableExists()) {
            $ids = array_merge($ids, \Illuminate\Support\Facades\DB::table('quotation_renewal_sources')
                ->where('quotation_id', $quotationId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->pluck('contract_id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));
    }

    /**
     * Kontrak sumber TAMBAHAN (selain existing_contract_id).
     *
     * @return int[]
     */
    public function additionalRenewalSourceContractIds(): array
    {
        return array_values(array_filter(
            $this->renewalSourceContractIds(),
            fn ($id) => (int) $id !== (int) $this->existing_contract_id
        ));
    }

    /**
     * Simpan daftar kontrak sumber renewal. Kontrak utama = existing_contract_id (urutan 0);
     * id tambahan ikut sesudahnya. Quotation non-renewal dikosongkan.
     *
     * @param  int[]  $additionalContractIds
     */
    public function syncRenewalSources(array $additionalContractIds = [], ?int $userId = null): void
    {
        if (! static::renewalSourcesTableExists() || ! $this->id) {
            return;
        }

        $ids = [];
        if ($this->quotation_type === 'renewal' && $this->existing_contract_id) {
            $ids = array_merge([(int) $this->existing_contract_id], array_map('intval', $additionalContractIds));
        }
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));

        \Illuminate\Support\Facades\DB::table('quotation_renewal_sources')
            ->where('quotation_id', $this->id)
            ->when(! empty($ids), fn ($query) => $query->whereNotIn('contract_id', $ids))
            ->delete();

        $now = now();
        foreach ($ids as $index => $contractId) {
            $updated = \Illuminate\Support\Facades\DB::table('quotation_renewal_sources')
                ->where('quotation_id', $this->id)
                ->where('contract_id', $contractId)
                ->update(['sort_order' => $index, 'updated_at' => $now]);

            if (! $updated) {
                \Illuminate\Support\Facades\DB::table('quotation_renewal_sources')->insert([
                    'quotation_id' => $this->id,
                    'contract_id' => $contractId,
                    'sort_order' => $index,
                    'created_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function quotationDetails()
    {
        return $this->hasMany(QuotationDetail::class);
    }

    public function revisions()
    {
        return $this->hasMany(QuotationRevision::class);
    }

    public function latestRevision()
    {
        return $this->hasOne(QuotationRevision::class)->where('is_latest', true);
    }

    public function approvals()
    {
        return $this->hasMany(QuotationApproval::class);
    }

    public function freeTrials()
    {
        return $this->hasMany(FreeTrial::class);
    }

    public function quotationRooms()
    {
        return $this->hasMany(QuotationRoom::class);
    }

    // Alias for quotationRooms for easier access
    public function rooms()
    {
        return $this->quotationRooms();
    }

    public function quotationRentals()
    {
        return $this->hasMany(QuotationRental::class);
    }

    public function getRentalPeriodMonthsAttribute(): int
    {
        $period = (int) $this->rental_period;

        if ($period <= 0) {
            return 0;
        }

        return $this->rental_unit === 'hari'
            ? ($period < 30 ? 1 : (int) ceil($period / 30))
            : $period;
    }

    public function getServiceFrequencyPeriodValidationErrors(): array
    {
        $rentalMonths = $this->rental_period_months;

        if ($rentalMonths <= 0) {
            return [];
        }

        $this->loadMissing([
            'quotationDetails.masterRental.serviceFrequency',
            'quotationRentals.masterRental.serviceFrequency',
        ]);

        $errors = [];
        $seenRentalFrequencyKeys = [];

        foreach ([$this->quotationDetails, $this->quotationRentals] as $items) {
            foreach ($items as $item) {
                $rental = $item->masterRental;
                $serviceFrequency = $rental?->serviceFrequency;
                $frequencyMonths = (int) ($serviceFrequency?->frequency_months ?? 0);

                if (! $rental || ! $serviceFrequency || $frequencyMonths <= 1) {
                    continue;
                }

                $key = ($rental->id ? 'id:'.$rental->id : 'name:'.$rental->rental_name).'|'.$frequencyMonths;

                if (isset($seenRentalFrequencyKeys[$key])) {
                    continue;
                }

                $seenRentalFrequencyKeys[$key] = true;

                if ($rentalMonths % $frequencyMonths === 0) {
                    continue;
                }

                $times = max(1, (int) ($serviceFrequency->frequency_times_per_month ?? 1));
                $errors[] = sprintf(
                    '%s memiliki frekuensi service %dx per %d bulan, tetapi periode sewa %d bulan. Periode sewa harus kelipatan %d bulan agar jadwal service habis rata.',
                    $rental->rental_name ?: 'Rental',
                    $times,
                    $frequencyMonths,
                    $rentalMonths,
                    $frequencyMonths
                );
            }
        }

        return $errors;
    }

    public function ensureServiceFrequencyPeriodCompatible(): void
    {
        $errors = $this->getServiceFrequencyPeriodValidationErrors();

        if ($errors) {
            throw ValidationException::withMessages([
                'rental_period' => $errors,
            ]);
        }
    }

    public function quotationPics()
    {
        return $this->hasMany(QuotationPic::class);
    }

    public function primaryPic()
    {
        return $this->hasOne(QuotationPic::class)->where('is_primary', true);
    }

    // Scopes
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeByProspect($query, $prospectId)
    {
        return $query->where('prospect_id', $prospectId);
    }

    public function scopeBySurvey($query, $surveyId)
    {
        return $query->where('survey_id', $surveyId);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('quotation_date', [$startDate, $endDate]);
    }

    public function scopeValid($query)
    {
        return $query->where('valid_until', '>=', now());
    }

    public function scopeExpired($query)
    {
        return $query->where('valid_until', '<', now());
    }

    /**
     * Scope to filter only the latest revision quotations.
     * Use this for Job Advice and Contract dropdowns.
     */
    public function scopeUsable($query)
    {
        return $query
            ->where('is_latest_revision', true)
            ->whereNotExists(function ($subQuery) {
                $subQuery->selectRaw('1')
                    ->from('quotations as newer_quotations')
                    ->whereColumn('newer_quotations.quotation_number', 'quotations.quotation_number')
                    ->whereColumn('newer_quotations.revision_number', '>', 'quotations.revision_number')
                    ->whereNull('newer_quotations.deleted_at')
                    // QA 26 Nov 2026: revisi yang dihapus (cancelled) tidak lagi menutup revisi sebelumnya.
                    ->where(fn ($status) => $status->whereNull('newer_quotations.status')
                        ->orWhere('newer_quotations.status', '!=', 'cancelled'));
            });
    }

    /**
     * QA 26 Nov 2026 (BLP-SQ/26-11/0003): menghapus revisi draft terbaru hanya mengubah statusnya
     * jadi cancelled, tetapi tanda "revisi terakhir" tetap padanya sehingga revisi sebelumnya
     * kehilangan tombol Revisi dan tak bisa dipakai untuk kontrak. Kembalikan tanda itu ke revisi
     * aktif tertinggi sebelumnya.
     */
    public function releaseLatestRevisionAfterCancel(): void
    {
        if (! $this->is_latest_revision || $this->status !== 'cancelled') {
            return;
        }

        $this->update(['is_latest_revision' => false]);

        $previous = static::where('quotation_number', $this->quotation_number)
            ->where('id', '!=', $this->id)
            ->where('revision_number', '<', $this->revision_number)
            ->where(fn ($status) => $status->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->orderByDesc('revision_number')
            ->first();

        $previous?->update(array_filter([
            'is_latest_revision' => true,
            // Pak Hengky 8 Des 2026: revisi yang dihapus -> SQ sebelumnya kembali Approved.
            'status' => $previous->status === self::STATUS_REVISED ? 'approved' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * DR 15 Des 2026: Cancel SQ membatalkan satu paket - semua revisinya ikut Cancelled dan tetap
     * tampil di list (catatan "[CANCELLED" jadi penandanya). Delete tetap lewat releaseLatestRevisionAfterCancel().
     */
    public function cancelWithAllRevisions(string $cancellationNote, ?int $userId): void
    {
        $this->update(['status' => 'cancelled', 'internal_notes' => $cancellationNote, 'updated_by' => $userId]);

        static::where('quotation_number', $this->quotation_number)
            ->where('id', '!=', $this->id)
            ->where(fn ($status) => $status->whereNull('status')->orWhereNotIn('status', ['cancelled', 'contract']))
            ->whereDoesntHave('contracts')
            ->get()
            ->each(fn (self $revision) => $revision->update([
                'status' => 'cancelled',
                'internal_notes' => trim(strtok($cancellationNote, "\n")." Ikut batal bersama revisi {$this->revision_number}.\n".($revision->internal_notes ?? '')),
                'updated_by' => $userId,
            ]));
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        $statuses = [
            'draft' => 'Draft',
            'sent' => 'Terkirim',
            'waiting_for_approval' => 'Menunggu Persetujuan',
            'approved' => 'Disetujui Manager',
            'accepted' => 'Disetujui Pelanggan',
            'rejected' => 'Ditolak',
            'cancelled' => 'Dibatalkan',
            'expired' => 'Kadaluarsa',
            'revised' => 'Revised',
            'contract' => 'Contract'
        ];

        return $statuses[$this->status] ?? $this->status;
    }

    public function getIsValidAttribute()
    {
        return $this->valid_until >= now();
    }

    public function getIsExpiredAttribute()
    {
        return $this->valid_until < now();
    }

    public function getFormattedDateAttribute()
    {
        return $this->quotation_date ? $this->quotation_date->format('d/m/Y') : '-';
    }

    public function getFormattedValidUntilAttribute()
    {
        return $this->valid_until ? $this->valid_until->format('d/m/Y') : '-';
    }

    public function getFormattedTotalAmountAttribute()
    {
        return currency_symbol().' ' . number_format($this->total_amount, 0, ',', '.');
    }

    public function getFormattedGrandTotalAttribute()
    {
        return currency_symbol().' ' . number_format($this->grand_total, 0, ',', '.');
    }

    // Approval Methods
    public function requiresApproval()
    {
        // Check if any rental requires approval
        return $this->quotationRentals()->where('requires_approval', true)->exists();
    }

    public function hasBottomPriceIssues()
    {
        // Check if any rental doesn't have bottom price
        return $this->quotationRentals()->where('has_bottom_price', false)->exists();
    }

    public function canSelfApprove()
    {
        // Marketing can self-approve if total >= bottom price total
        $totalAmount = $this->grand_total;
        $bottomPriceTotal = $this->quotationRentals()
            ->where('has_bottom_price', true)
            ->sum('bottom_price');
        
        return $totalAmount >= $bottomPriceTotal;
    }

    public function getPriceSlabSummary()
    {
        $summary = [];
        
        foreach ($this->quotationRentals as $rental) {
            $priceSlabInfo = $rental->getPriceSlabInfo();
            $summary[] = [
                'rental_name' => $rental->masterRental->rental_name,
                'aroma_name' => $rental->aroma_name,
                'quantity' => $rental->quantity,
                'unit_price' => $rental->unit_price,
                'slab_name' => $priceSlabInfo['slab_name'],
                'discount_percentage' => $priceSlabInfo['discount_percentage'],
                'bottom_price' => $priceSlabInfo['bottom_price'],
                'requires_approval' => $rental->requires_approval,
                'has_slab' => $priceSlabInfo['has_slab']
            ];
        }
        
        return $summary;
    }

    public function getApprovalSummary()
    {
        $rentals = $this->quotationRentals;
        $totalRentals = $rentals->count();
        $rentalsWithSlab = $rentals->where('has_bottom_price', true)->count();
        $rentalsRequiringApproval = $rentals->where('requires_approval', true)->count();
        
        return [
            'total_rentals' => $totalRentals,
            'rentals_with_slab' => $rentalsWithSlab,
            'rentals_requiring_approval' => $rentalsRequiringApproval,
            'can_self_approve' => $this->canSelfApprove(),
            'requires_approval' => $this->requiresApproval(),
            'has_bottom_price_issues' => $this->hasBottomPriceIssues()
        ];
    }

    public function createApproval($approvalType, $requestedBy, $data = [])
    {
        return $this->approvals()->create([
            'approval_type' => $approvalType,
            'status' => 'pending',
            'requested_by' => $requestedBy,
            'requested_at' => now(),
            'approval_data' => $data
        ]);
    }

    public function approveQuotation($approvedBy, $notes = null)
    {
        $this->ensureServiceFrequencyPeriodCompatible();

        $this->update([
            'status' => 'approved',
            'approved_by' => $approvedBy,
            'date_approved' => now()
        ]);

        // Update all pending approvals
        $this->approvals()->where('status', 'pending')->update([
            'status' => 'approved',
            'approved_by' => $approvedBy,
            'approved_at' => now(),
            'approval_notes' => $notes
        ]);
    }

    public function rejectQuotation($approvedBy, $reason)
    {
        $this->update([
            'status' => 'rejected'
        ]);

        // Update all pending approvals
        $this->approvals()->where('status', 'pending')->update([
            'status' => 'rejected',
            'approved_by' => $approvedBy,
            'approved_at' => now(),
            'rejection_reason' => $reason
        ]);
    }

    public function createRevision($revisionData, $createdBy)
    {
        // Set current revision as not latest
        $this->revisions()->update(['is_latest' => false]);

        // Create new revision
        $revision = $this->revisions()->create(array_merge($revisionData, [
            'revision_number' => $this->generateRevisionNumber(),
            'is_latest' => true,
            'created_by' => $createdBy
        ]));

        return $revision;
    }

    public function generateRevisionNumber()
    {
        $count = $this->revisions()->count() + 1;
        return $this->quotation_number . '-R' . str_pad($count, 2, '0', STR_PAD_LEFT);
    }

    public function getLatestRevision()
    {
        return $this->revisions()->where('is_latest', true)->first();
    }

    public function hasActiveFreeTrials()
    {
        return $this->freeTrials()->whereIn('status', ['approved', 'active'])->exists();
    }

    public function canCreateContract()
    {
        return $this->status === 'approved'
            && $this->is_latest_revision
            && !$this->contracts()->exists()
            && !$this->hasActiveFreeTrials()
            && empty($this->getServiceFrequencyPeriodValidationErrors());
    }

    /**
     * Pak Hengky 8 Des 2026: SQ Approved yang direvisi berstatus "revised" (bukan lagi approved),
     * dan kembali ke approved bila revisi penggantinya dihapus.
     */
    public const STATUS_REVISED = 'revised';

    /**
     * Copy this quotation as a new draft revision.
     * - Keeps the same quotation_number
     * - Increments revision_number
     * - Sets the old quotation's is_latest_revision to false
     * - Copies all related data (details, rooms, surveys)
     */
    public function copyAsRevision()
    {
        return \DB::transaction(function () {
            // Mark current (and any stale sibling) as not latest
            $this->update([
                'is_latest_revision' => false,
                'status' => $this->status === 'approved' ? self::STATUS_REVISED : $this->status,
            ]);
            static::withTrashed()
                ->where('quotation_number', $this->quotation_number)
                ->where('id', '!=', $this->id)
                ->where('is_latest_revision', true)
                ->update(['is_latest_revision' => false]);

            // Calculate new revision number. QA 26 Nov 2026: revisi yang pernah dihapus
            // (cancelled / soft-deleted) tetap memegang nomornya (unique index), jadi pakai
            // nomor tertinggi + 1, bukan revisi ini + 1.
            $newRevisionNumber = max(
                (int) $this->revision_number,
                (int) static::withTrashed()->where('quotation_number', $this->quotation_number)->max('revision_number')
            ) + 1;

            // Create the new quotation copy
            $newQuotation = $this->replicate();
            $newQuotation->status = 'draft';
            $newQuotation->revision_number = $newRevisionNumber;
            $newQuotation->is_latest_revision = true;
            $newQuotation->approved_by = null;
            $newQuotation->date_approved = null;
            $newQuotation->created_at = now();
            $newQuotation->updated_at = now();
            $newQuotation->save();

            // Copy quotation details
            foreach ($this->quotationDetails as $detail) {
                $newDetail = $detail->replicate();
                $newDetail->quotation_id = $newQuotation->id;
                $newDetail->save();
            }

            // Copy quotation rooms
            foreach ($this->quotationRooms as $room) {
                $newRoom = $room->replicate();
                $newRoom->quotation_id = $newQuotation->id;
                $newRoom->save();
            }

            // Copy survey relationships
            foreach ($this->surveys as $survey) {
                $newQuotation->surveys()->attach($survey->id, [
                    'added_at' => now(),
                    'added_by' => auth()->id()
                ]);
            }

            // Klien 6 Des 2026: revisi SQ renewal membawa semua kontrak sumbernya.
            $newQuotation->syncRenewalSources($this->additionalRenewalSourceContractIds(), auth()->id());

            return $newQuotation;
        });
    }
}
