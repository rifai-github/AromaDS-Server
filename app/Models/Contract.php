<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\HasComprehensiveAuditTrail;
use App\Http\Traits\AutoFilterable;

class Contract extends Model
{
    use HasFactory, SoftDeletes, HasComprehensiveAuditTrail, AutoFilterable;

    protected $fillable = [
        'contract_number',
        'po_number',
        'price_basis',
        'customer_id',
        'quotation_id',
        'contract_date',
        'start_date',
        'end_date',
        'contract_value',
        'payment_terms',
        'contract_terms',
        'status',
        'contract_type',
        'marketing_id',
        'notes',
        // New editable fields after approval
        'signatory_name',
        'signatory_position',
        'signatory_npwp',
        'signatory_address',
        'marketing_name',
        'marketing_phone',
        'marketing_email',
        'contract_period_type',
        'staff_digital_signature',
        'customer_digital_signature',
        'staff_signed_at',
        'customer_signed_at',
        'qr_code',
        'is_approved',
        'is_posted',
        'approved_at',
        // Ditulis Approve Contract (ContractController::approveContract); dulu tak fillable
        // sehingga tanggal approve CA hilang diam-diam (ditemukan 7 Des 2026, Benchmark 1).
        'date_approved',
        'posted_at',
        'approved_by',
        'posted_by',
        'schedule_generated',
        'schedule_generated_at',
        // Digital Signature Enhancement
        'digital_signature_data',
        'digital_signature_file',
        'signature_at',
        'signed_by',
        'signature_position',
        // NPWP Integration
        'npwp_number',
        'npwp_verified',
        'npwp_verified_at',
        'npwp_verification_data',
        // Auto-generate Schedule
        'schedule_data',
        // Contract Status Enhancement
        'contract_status',
        'created_by',
        'updated_by',
        // MOM6: Contract Notes
        'notes_operation',
        'notes_finance',
        'notes_sales',
        // Contract Wizard Step 3 fields
        'ppn_code',
        'install_date',
        'first_service_date',
        'internal_remark',
        'external_remark',
        'customer_signing_1_id',
        'customer_signing_2_id',
        'customer_signing_3_id',
        'customer_signing_4_id',
        'internal_signing_id',
        'term_of_payment',
        'pic_service_email',
        // Commission fields
        'net_value',
        'is_installed',
        'installed_date',
        'commission_recipient_id',
        'marketing_level_id',
        'ba_files_supported',
        'hold_invoice',
        'virtual_account',
        'invoice_period_type',
        'invoice_date_preference',
        'is_contract',
        // Contract Merge fields
        'merged_from_ids',
    ];

    protected $casts = [
        'contract_date' => 'date',
        'start_date' => 'date',
        'end_date' => 'date',
        'install_date' => 'date',
        'first_service_date' => 'date',
        'installed_date' => 'date',
        'contract_value' => 'decimal:2',
        'net_value' => 'decimal:2',
        'is_installed' => 'boolean',
        'staff_signed_at' => 'datetime',
        'customer_signed_at' => 'datetime',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'schedule_generated_at' => 'datetime',
        'is_approved' => 'boolean',
        'is_posted' => 'boolean',
        'schedule_generated' => 'boolean',
        // Digital Signature Enhancement
        'signature_at' => 'datetime',
        'npwp_verified' => 'boolean',
        'npwp_verified_at' => 'datetime',
        'npwp_verification_data' => 'array',
        'schedule_data' => 'array',
        'ba_files_supported' => 'boolean',
        'hold_invoice' => 'boolean',
        'is_contract' => 'boolean',
        // Contract Merge
        'merged_from_ids' => 'array',
    ];

    /**
     * `contract_status` is the lifecycle column the app writes (approve, unpost,
     * renewal, terminate). The older `status` column — ENUM draft/active/completed/
     * terminated — is still what ~20 readers filter on (`where('status', 'active')`:
     * Billing Group dropdown, finance:auto-generate-invoices cron, reports, Job
     * Advice create, ...). Catalyst-imported contracts get both columns set, but
     * contracts created in the app only ever had `contract_status` changed, so they
     * stayed `status = draft` forever and were invisible to all of those readers.
     *
     * Mapping to the legacy ENUM. Statuses not listed here (cancelled, expired,
     * inactive, ...) have no ENUM equivalent and leave `status` untouched.
     */
    public const LEGACY_STATUS_BY_CONTRACT_STATUS = [
        'draft' => 'draft',
        'waiting_for_approval' => 'draft',
        'pending_signature' => 'draft',
        'signed' => 'draft',
        'rejected' => 'draft',
        'active' => 'active',
        'running' => 'active',
        'completed' => 'completed',
        'renewed' => 'completed',
        'terminated' => 'terminated',
    ];

    public static function legacyStatusFor(?string $contractStatus): ?string
    {
        if ($contractStatus === null) {
            return null;
        }

        return self::LEGACY_STATUS_BY_CONTRACT_STATUS[strtolower(trim($contractStatus))] ?? null;
    }

    protected static function booted(): void
    {
        // Keep `status` in step with `contract_status` on every Eloquent save, so no
        // individual approve/unpost/renewal/terminate path can forget it again.
        // Query-builder updates (Contract::where()->update()) bypass this — none of
        // the live contract_status writers use one.
        static::saving(function (Contract $contract): void {
            if ($contract->exists && ! $contract->isDirty('contract_status')) {
                return;
            }

            // The caller set `status` explicitly in this same save (Catalyst importer,
            // termination unpost, ...): respect it rather than second-guess it.
            if ($contract->isDirty('status')) {
                return;
            }

            $legacyStatus = self::legacyStatusFor($contract->contract_status);

            if ($legacyStatus === null || $contract->getAttribute('status') === $legacyStatus) {
                return;
            }

            // A model read from the DB carries `status` whenever the column exists; only
            // fall back to a schema lookup for new or partially-selected models (some
            // test schemas build a `contracts` table without the legacy column).
            if (! array_key_exists('status', $contract->getAttributes())
                && ! $contract->getConnection()->getSchemaBuilder()->hasColumn($contract->getTable(), 'status')) {
                return;
            }

            $contract->status = $legacyStatus;
        });
    }

    // Relationships
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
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

    public function contractRooms()
    {
        return $this->hasMany(ContractRoom::class);
    }

    // Multiple Survey Enhancement relationships
    public function contractSurveys()
    {
        return $this->hasMany(ContractSurvey::class);
    }

    public function surveys()
    {
        return $this->belongsToMany(Survey::class, 'contract_surveys')
            ->withPivot('added_at', 'added_by', 'sort_order')
            ->withTimestamps();
    }

    // Legacy singular survey relationship (for backward compatibility)
    public function survey()
    {
        return $this->belongsTo(Survey::class, 'survey_id');
    }

    public function contractRentals()
    {
        return $this->hasMany(ContractRental::class);
    }

    public function billingGroups()
    {
        return $this->hasMany(\App\Models\Finance\BillingGroup::class);
    }

    public function billingGroup()
    {
        return $this->hasOne(\App\Models\Finance\BillingGroup::class)->latest();
    }

    public function contractFiles()
    {
        return $this->hasMany(ContractFile::class);
    }

    // Contract Merge Relationships
    public function mergedSources()
    {
        return $this->belongsToMany(Contract::class, 'contract_merges', 'new_contract_id', 'source_contract_id')
            ->withPivot('rooms_copied', 'rentals_copied', 'jobs_cancelled', 'merged_at')
            ->withTimestamps();
    }

    public function mergedInto()
    {
        return $this->hasOneThrough(
            Contract::class,
            \App\Models\ContractMerge::class, // Need to make sure this model exists or use table name
            'source_contract_id', // Foreign key on contract_merges table
            'id', // Foreign key on contracts table
            'id', // Local key on contracts table
            'new_contract_id' // Local key on contract_merges table
        );
    }
    
    // Simpler way for mergedInto if no model:
    public function mergedIntoRecord()
    {
        return \DB::table('contract_merges')->where('source_contract_id', $this->id)->first();
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }
    
    // Customer Signing Relationships
    public function customerSigning1()
    {
        return $this->belongsTo(\App\Models\CustomerContact::class, 'customer_signing_1_id');
    }
    
    public function customerSigning2()
    {
        return $this->belongsTo(\App\Models\CustomerContact::class, 'customer_signing_2_id');
    }
    
    public function customerSigning3()
    {
        return $this->belongsTo(\App\Models\CustomerContact::class, 'customer_signing_3_id');
    }
    
    public function customerSigning4()
    {
        return $this->belongsTo(\App\Models\CustomerContact::class, 'customer_signing_4_id');
    }
    
    /**
     * Penandatangan customer (slot 1-4) yang terisi, urut slot; orang yang sama di dua slot
     * hanya muncul sekali (satu orang satu tanda tangan). Dipakai PDF kontrak & Digital Sign.
     *
     * @return array<int, array{slot: int, role: string, name: string, position: ?string, contact_id: ?int}>
     */
    public function customerSignatories(): array
    {
        $signatories = [];
        $seenContactIds = [];

        foreach ([1, 2, 3, 4] as $slot) {
            // Akses lazy: FK kosong tidak memicu query.
            $contact = $this->{'customerSigning'.$slot};
            $name = trim((string) ($contact->name ?? ''));
            if (! $contact || $name === '') {
                continue;
            }

            $contactId = $contact->getKey() ? (int) $contact->getKey() : null;
            if ($contactId !== null && in_array($contactId, $seenContactIds, true)) {
                continue;
            }
            if ($contactId !== null) {
                $seenContactIds[] = $contactId;
            }

            $position = trim((string) ($contact->position ?? ''));
            $signatories[] = [
                'slot' => $slot,
                'role' => ContractSignatureRequest::customerRole($slot),
                'name' => $name,
                'position' => $position !== '' ? $position : null,
                'contact_id' => $contactId,
            ];
        }

        return $signatories;
    }

    // Internal Signing Relationship
    public function internalSigning()
    {
        return $this->belongsTo(User::class, 'internal_signing_id');
    }

    // Commission Relationships
    public function commissionRecipient()
    {
        return $this->belongsTo(User::class, 'commission_recipient_id');
    }

    public function marketingLevel()
    {
        return $this->belongsTo(\App\Models\Finance\MarketingLevel::class);
    }

    public function commissionTransfers()
    {
        return $this->hasMany(\App\Models\Finance\CommissionTransfer::class);
    }

    public function commissionCalculations()
    {
        return $this->hasMany(\App\Models\Finance\CommissionCalculation::class);
    }

    // New relationships for enhanced contract management
    public function contractRemarks()
    {
        return $this->hasMany(ContractRemark::class);
    }

    public function contractRevisions()
    {
        return $this->hasMany(ContractRevision::class);
    }

    public function renewals()
    {
        return $this->hasMany(ContractRenewal::class);
    }

    /**
     * Contract baru yang merupakan renewal dari contract ini.
     * Ditemukan via Quotation yang punya existing_contract_id = contract ini.
     */
    public function renewedByContract()
    {
        return $this->hasOneThrough(
            Contract::class,     // Final model (contract baru)
            Quotation::class,    // Through model
            'existing_contract_id', // FK di quotations → mengarah ke contract lama
            'quotation_id',         // FK di contracts → mengarah ke quotation
            'id',                   // Local key di contract lama
            'id'                    // Local key di quotation
        );
    }

    public function terminations()
    {
        return $this->hasMany(ContractTermination::class);
    }

    public function jobAdvices()
    {
        return $this->hasMany(\App\Models\JobAdvice::class);
    }

    /**
     * Contracts yang di-merge INTO contract ini (contract ini adalah hasil merge)
     * Dibaca dari tabel pivot contract_merges
     */
    public function mergeSourceContracts()
    {
        return $this->belongsToMany(
            Contract::class,
            'contract_merges',
            'new_contract_id',
            'source_contract_id'
        )->withPivot('rooms_copied', 'rentals_copied', 'jobs_cancelled', 'merged_by', 'merged_at')
         ->withTimestamps();
    }

    /**
     * Contract baru yang merupakan hasil merge dari contract ini (contract ini adalah source)
     */
    public function mergeTargetContracts()
    {
        return $this->belongsToMany(
            Contract::class,
            'contract_merges',
            'source_contract_id',
            'new_contract_id'
        )->withPivot('rooms_copied', 'rentals_copied', 'jobs_cancelled', 'merged_by', 'merged_at')
         ->withTimestamps();
    }

    /**
     * Audit trail dari semua merge yang melibatkan contract ini sebagai target
     */
    public function contractMerges()
    {
        return $this->hasMany(ContractMerge::class, 'new_contract_id');
    }

    /**
     * Cek apakah contract ini adalah hasil dari merge
     */
    public function getIsMergedContractAttribute()
    {
        return $this->contract_type === 'merge' ||
               (!empty($this->merged_from_ids) && count($this->merged_from_ids) > 0);
    }

    public function getDisplayQuotationNumbersAttribute(): string
    {
        $numbers = $this->display_quotations
            ->map(fn ($quotation) => $quotation->quotation_number)
            ->filter()
            ->unique()
            ->values();

        return $numbers->isNotEmpty() ? $numbers->implode(', ') : '-';
    }

    public function getDisplayQuotationsAttribute()
    {
        if ($this->quotation?->quotation_number) {
            return collect([$this->quotation]);
        }

        return $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation)
            ->filter(fn ($quotation) => $quotation && $quotation->quotation_number)
            ->unique('id')
            ->values();
    }

    /**
     * VA yang berlaku untuk kontrak ini, sudah dibersihkan dan unik per nomor.
     *
     * Bentuknya list ['number' => ..., 'bank' => ..., 'source' => ...] supaya
     * tampilan bisa menyebut asal nomornya (kolom kontrak, billing group, atau
     * VA milik customer - termasuk hasil import Catalyst/MsVirtualAccount).
     */
    public function getVirtualAccountEntriesAttribute()
    {
        // Tim 2 Des 2026 (MARS-CA/26-12/0001): customer bisa punya VA di beberapa bank (BII untuk
        // kontrak lain, BCA untuk kontrak ini). Basic Info kontrak hanya menampilkan VA customer di
        // bank yang dipakai Billing Group kontrak ini; tanpa bank di Billing Group, semua seperti dulu.
        $billingBanks = $this->billingGroupBankKeys();
        $customerAccounts = $this->collectCustomerVirtualAccounts();
        // VA kontrak yang tersimpan tanpa prefix (import Catalyst) ditampilkan lengkap.
        $contractNumber = trim((string) $this->virtual_account);
        $contractNumber = $customerAccounts->firstWhere('raw', $contractNumber)['number'] ?? $contractNumber;
        if ($billingBanks->isNotEmpty()) {
            $customerAccounts = $customerAccounts->filter(
                fn ($entry) => $billingBanks->contains(self::bankKey($entry['bank'] ?? null))
            );
        }

        $entries = collect([['number' => $contractNumber, 'bank' => null, 'source' => 'Kontrak']])
            ->merge($this->collectBillingGroupVirtualAccounts($this))
            ->merge($customerAccounts);

        if ($this->is_merged_contract) {
            $entries = $entries->merge(
                $this->mergeDisplaySources()
                    ->flatMap(function ($sourceContract) {
                        return collect([[
                            'number' => $sourceContract->virtual_account,
                            'bank' => null,
                            'source' => 'Kontrak '.($sourceContract->contract_number ?? 'gabungan'),
                        ]])->merge($this->collectBillingGroupVirtualAccounts($sourceContract));
                    })
            );
        }

        return $entries
            ->filter(fn ($entry) => filled($entry['number']))
            ->map(fn ($entry) => [
                'number' => trim((string) $entry['number']),
                'bank' => filled($entry['bank'] ?? null) ? trim((string) $entry['bank']) : null,
                'source' => $entry['source'] ?? null,
            ])
            // A real VA is always digits-only (see VirtualAccountRuleService /
            // CompanyVirtualAccount::generateAccountNumber). Legacy Catalyst
            // imports stuffed descriptive bank-account text (e.g. "Bank Central
            // Asia - PT Pink Services Indonesia (123...)") into this same
            // column, which is the company's own receiving account, not a
            // per-customer VA — exclude it so this field only ever shows a
            // real, usable VA number.
            ->filter(fn ($entry) => ctype_digit($entry['number']))
            ->unique('number')
            ->values();
    }

    public function getDisplayVirtualAccountsAttribute(): string
    {
        $entries = $this->virtual_account_entries
            ->map(fn ($entry) => $entry['bank'] ? "{$entry['bank']} - {$entry['number']}" : $entry['number']);

        return $entries->isNotEmpty() ? $entries->implode(', ') : '-';
    }

    public function getDisplayContractTypeAttribute(): string
    {
        return ucfirst($this->quotation?->quotation_type ?? $this->contract_type ?? 'New');
    }

    public function getDisplayContractPeriodAttribute(): string
    {
        $period = $this->quotation?->rental_period;

        if (!$period && $this->start_date && $this->end_date) {
            $months = \Carbon\Carbon::parse($this->start_date)
                ->diffInMonths(\Carbon\Carbon::parse($this->end_date));
            $period = $months > 0 ? (string) $months : null;
        }

        if (!$period) {
            return '-';
        }

        if (preg_match('/\d+/', (string) $period, $matches)) {
            return $matches[0];
        }

        return (string) $period;
    }

    public function getDisplayBranchCodeAttribute(): string
    {
        if ($this->quotation?->branch?->code) {
            return $this->quotation->branch->code;
        }

        $codes = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->branch?->code)
            ->filter()
            ->unique()
            ->values();

        if ($codes->isNotEmpty()) {
            return $codes->implode(', ');
        }

        if ($this->contract_number && str_contains($this->contract_number, '-')) {
            return explode('-', $this->contract_number, 2)[0];
        }

        return '-';
    }

    public function getDisplayBranchNameAttribute(): string
    {
        if ($this->quotation?->branch?->name) {
            return $this->quotation->branch->name;
        }

        $names = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->branch?->name)
            ->filter()
            ->unique()
            ->values();

        if ($names->isNotEmpty()) {
            return $names->implode(', ');
        }

        $branch = \App\Models\Branch::where('code', $this->display_branch_code)->first();
        return $branch->name ?? '-';
    }

    public function getDisplayQuotationDateAttribute(): string
    {
        return $this->formatMergeDisplayDates('quotation_date');
    }

    public function getDisplayValidUntilAttribute(): string
    {
        return $this->formatMergeDisplayDates('valid_until');
    }

    public function getDisplayQuotationTotalAmountAttribute(): float
    {
        return $this->quotation
            ? (float) ($this->quotation->total_amount ?? 0)
            : (float) $this->mergeDisplaySources()->sum(fn ($contract) => (float) ($contract->quotation?->total_amount ?? 0));
    }

    public function getDisplayQuotationGrandTotalAttribute(): float
    {
        return $this->quotation
            ? (float) ($this->quotation->grand_total ?? 0)
            : (float) $this->mergeDisplaySources()->sum(fn ($contract) => (float) ($contract->quotation?->grand_total ?? 0));
    }

    public function getDisplayQuotationStatusAttribute(): string
    {
        if ($this->quotation?->status) {
            return ucfirst($this->quotation->status);
        }

        $statuses = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->status)
            ->filter()
            ->unique()
            ->values();

        return $statuses->isNotEmpty()
            ? $statuses->map(fn ($status) => ucfirst($status))->implode(', ')
            : '-';
    }

    public function getDisplayRentalPeriodAttribute(): string
    {
        // Rental period lives on the quotation only — the contracts table never
        // stores it (the wizard just uses it to derive end_date).
        if ($this->quotation?->rental_period) {
            return $this->formatRentalPeriod(
                $this->quotation->rental_period,
                $this->quotation->rental_unit
            );
        }

        $periods = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->rental_period
                ? $this->formatRentalPeriod($contract->quotation->rental_period, $contract->quotation->rental_unit)
                : null)
            ->filter()
            ->unique()
            ->values();

        if ($periods->isNotEmpty()) {
            return $periods->implode(', ');
        }

        // Fallback for contracts without a quotation (e.g. imported ones):
        // derive the span from the contract's own dates.
        if ($this->start_date && $this->end_date) {
            $months = (int) round(
                \Carbon\Carbon::parse($this->start_date)->diffInMonths(\Carbon\Carbon::parse($this->end_date))
            );

            if ($months > 0) {
                return $months . ' Bulan';
            }
        }

        return '-';
    }

    protected function formatRentalPeriod($period, $unit): string
    {
        return trim($period . ' ' . ($unit ? ucfirst($unit) : ''));
    }

    public function getDisplayPaymentMethodAttribute(): string
    {
        // Quotation stores the same value in both columns; billing_methods is the
        // older one, so keep it as a fallback for pre-wizard quotations.
        $method = $this->quotation?->payment_method ?: $this->quotation?->billing_methods;

        if ($method) {
            return ucwords(str_replace('_', ' ', $method));
        }

        $methods = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->payment_method ?: $contract->quotation?->billing_methods)
            ->filter()
            ->map(fn ($value) => ucwords(str_replace('_', ' ', $value)))
            ->unique()
            ->values();

        return $methods->isNotEmpty() ? $methods->implode(', ') : '-';
    }

    public function getDisplayTermOfPaymentAttribute(): string
    {
        // Contract's own term_of_payment is authoritative (e.g. reset by Contract Switching
        // when "Continue TOP" is unchecked) — the quotation label is only a fallback for
        // contracts that never had their own term_of_payment set.
        if ($this->term_of_payment) {
            return $this->term_of_payment;
        }

        if ($this->quotation?->terms_of_payment_label) {
            return $this->quotation->terms_of_payment_label;
        }

        $terms = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->term_of_payment ?: $contract->payment_terms)
            ->filter()
            ->unique()
            ->values();

        if ($terms->isNotEmpty()) {
            return $terms->implode(', ');
        }

        return $this->payment_terms ?: '-';
    }

    public function mergeDisplaySources()
    {
        if (!$this->is_merged_contract) {
            return collect();
        }

        $this->loadMissing([
            'mergedSources.quotation.branch',
            'mergedSources.quotation.quotationSurveys.survey',
            'mergedSources.quotation.survey',
            'mergedSources.contractSurveys.survey',
            'mergedSources.billingGroups',
        ]);

        return $this->mergedSources;
    }

    /**
     * Tim 3 Des 2026 (MARS-CA/26-12/0003): NPWP di cetakan kontrak dulu hanya contracts.npwp_number
     * atau customers.npwp, padahal NPWP dari wizard tersimpan di Billing Group dan Customer Tax.
     * Urutan: kontrak -> Billing Group pertama -> customer -> Customer Tax aktif.
     */
    public function getPrintNpwpAttribute(): ?string
    {
        if (filled($this->npwp_number)) {
            return trim((string) $this->npwp_number);
        }

        $groups = $this->relationLoaded('billingGroups')
            ? $this->billingGroups
            : (($this->exists && \Illuminate\Support\Facades\Schema::hasTable('billing_groups')) ? $this->billingGroups()->get() : collect());
        foreach ($groups->sortBy('id') as $group) {
            if (filled($group->npwp)) {
                return trim((string) $group->npwp);
            }

            $types = array_map('trim', explode(',', (string) $group->tax_type));
            $numbers = array_map('trim', explode(',', (string) $group->tax_number));
            $index = array_search('NPWP', array_map('strtoupper', $types), true);
            if ($index !== false && filled($numbers[$index] ?? null)) {
                return $numbers[$index];
            }
        }

        if (filled($this->customer?->npwp)) {
            return trim((string) $this->customer->npwp);
        }

        if ($this->customer_id && \Illuminate\Support\Facades\Schema::hasTable('customer_tax_settings')) {
            $tax = \App\Models\CustomerTax::query()
                ->where('customer_id', $this->customer_id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('tax_name')->orWhere('tax_name', 'like', '%NPWP%'))
                ->whereNotNull('tax_number')
                ->where('tax_number', '!=', '')
                ->orderByDesc('effective_date')
                ->orderByDesc('id')
                ->first();
            if ($tax) {
                return trim((string) $tax->tax_number);
            }
        }

        return null;
    }

    /**
     * VA customer (company_virtual_accounts aktif) di bank Billing Group pertama kontrak ini.
     */
    public function virtualAccountForBillingBank(): ?string
    {
        $bank = $this->billingGroupBankKeys()->first();
        if (! $bank || ! $this->customer_id || ! \Illuminate\Support\Facades\Schema::hasTable('company_virtual_accounts')) {
            return null;
        }

        $accounts = \App\Models\CompanyVirtualAccount::query()
            ->where('customer_id', $this->customer_id)
            ->where('is_active', true)
            ->with('bankPayment.bank')
            ->orderByDesc('id')
            ->get()
            ->filter(fn ($account) => self::bankKey($account->bankPayment?->bank?->bank_name) === $bank);

        if ($accounts->contains('account_number', $this->virtual_account)) {
            return $this->virtual_account;
        }

        return $accounts->first()?->account_number;
    }

    /**
     * Tim 2 Des 2026: contracts.virtual_account (dipakai cetak invoice & PDF kontrak) harus VA di
     * bank Billing Group. Dulu diisi VA customer terbaru di bank mana pun saat kontrak dibuat dan
     * tidak ikut berubah saat bank Billing Group diganti. Tanpa VA di bank itu, nilai lama dibiarkan.
     */
    public function syncVirtualAccountToBillingBank(): bool
    {
        $this->unsetRelation('billingGroups');
        $number = $this->virtualAccountForBillingBank();

        if (! $number || $number === $this->virtual_account) {
            return false;
        }

        $this->forceFill(['virtual_account' => $number])->save();

        return true;
    }

    private function billingGroupBankKeys()
    {
        $this->loadMissing('billingGroups');

        return $this->billingGroups
            ->sortBy('id')
            ->map(fn ($group) => self::bankKey($group->bank_name))
            ->filter()
            ->unique()
            ->values();
    }

    private static function bankKey($name): ?string
    {
        $key = strtolower(trim((string) $name));

        return $key === '' ? null : $key;
    }

    private function collectBillingGroupVirtualAccounts(self $contract)
    {
        $contract->loadMissing('billingGroups');

        return $contract->billingGroups
            ->map(fn ($group) => [
                'number' => $group->virtual_account_number,
                'bank' => $group->bank_name,
                'source' => 'Billing Group '.($group->billing_group_name ?? ''),
            ]);
    }

    private function collectCustomerVirtualAccounts()
    {
        if (!$this->customer_id) {
            return collect();
        }

        $entries = collect();

        if (\Illuminate\Support\Facades\Schema::hasTable('virtual_accounts')) {
            $this->loadMissing('customer.virtualAccounts.bankPayment.bank');

            $entries = $entries->merge(
                $this->customer?->virtualAccounts
                    ?->filter(fn ($account) => $account->status_active ?? true)
                    ->map(fn ($account) => [
                        'number' => $account->full_va_number ?? $account->va_number,
                        'bank' => $account->bankPayment?->bank?->bank_name,
                        'source' => 'VA Customer',
                    ])
                    ?? collect()
            );
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('company_virtual_accounts')) {
            $entries = $entries->merge(
                \App\Models\CompanyVirtualAccount::query()
                    ->where('customer_id', $this->customer_id)
                    ->where('is_active', true)
                    ->with('bankPayment.bank')
                    ->get()
                    ->map(fn ($account) => [
                        'number' => $account->full_account_number,
                        'raw' => trim((string) $account->account_number),
                        'bank' => $account->bankPayment?->bank?->bank_name,
                        'source' => 'VA Customer',
                    ])
            );
        }

        return $entries;
    }

    private function formatMergeDisplayDates(string $field): string
    {
        if ($this->quotation && $this->quotation->{$field}) {
            return \Carbon\Carbon::parse($this->quotation->{$field})->format('d/M/Y');
        }

        $dates = $this->mergeDisplaySources()
            ->map(fn ($contract) => $contract->quotation?->{$field})
            ->filter()
            ->map(fn ($date) => \Carbon\Carbon::parse($date)->format('d/M/Y'))
            ->unique()
            ->values();

        return $dates->isNotEmpty() ? $dates->implode(', ') : '-';
    }

    public static function findRenewalSource($contractId): ?self
    {
        if (!$contractId) {
            return null;
        }

        $contract = static::withoutGlobalScopes()
            ->whereKey($contractId)
            ->first();

        if ($contract) {
            return $contract;
        }

        $row = \Illuminate\Support\Facades\DB::table((new static)->getTable())
            ->where('id', $contractId)
            ->first();

        return $row ? (new static)->newFromBuilder((array) $row) : null;
    }

    /**
     * Kontrak ini beserta seluruh kontrak pendahulunya (rantai renewal lewat
     * quotations.existing_contract_id, sama dengan field "Old Contract").
     *
     * Unit On Wall menyimpan contract_id kontrak yang MEMASANGnya; setelah renewal,
     * unit itu tetap milik rantai yang sama. Scope unit ke kontrak renewal saja tidak
     * pernah cocok, lalu scopedToContracts() fail-open dan ikut menarik unit kontrak
     * lain di ruangan yang sama (QA 15 Okt 2026, MDO-CSR/26-10/0006).
     *
     * Klien 6 Des 2026 (#25): satu SQ renewal bisa menggabung beberapa kontrak lama
     * (quotation_renewal_sources), dan Merge lama mencatat sumbernya di contract_merges.
     * Semua sumber itu ikut dihitung pendahulu, jadi rantai bisa bercabang; urutannya
     * tetap: kontrak ini dulu, lalu pendahulu (breadth-first).
     *
     * @return int[] dimulai dari kontrak ini, lalu pendahulunya berurutan
     */
    public static function renewalLineageIds($contractId): array
    {
        $ids = [];
        $pending = [(int) $contractId];
        $hasRenewalSources = Quotation::renewalSourcesTableExists();
        $hasMerges = \Illuminate\Support\Facades\Schema::hasTable('contract_merges');

        while (! empty($pending) && count($ids) < 50) {
            $current = (int) array_shift($pending);
            if ($current <= 0 || in_array($current, $ids, true)) {
                continue;
            }

            $ids[] = $current;
            $predecessors = [];

            $row = \Illuminate\Support\Facades\DB::table('contracts')
                ->join('quotations', 'quotations.id', '=', 'contracts.quotation_id')
                ->where('contracts.id', $current)
                ->first(['quotations.id as quotation_id', 'quotations.existing_contract_id']);

            if ($row) {
                $predecessors[] = (int) $row->existing_contract_id;

                if ($hasRenewalSources) {
                    $predecessors = array_merge($predecessors, \Illuminate\Support\Facades\DB::table('quotation_renewal_sources')
                        ->where('quotation_id', $row->quotation_id)
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->pluck('contract_id')
                        ->all());
                }
            }

            if ($hasMerges) {
                $predecessors = array_merge($predecessors, \Illuminate\Support\Facades\DB::table('contract_merges')
                    ->where('new_contract_id', $current)
                    ->orderBy('id')
                    ->pluck('source_contract_id')
                    ->all());
            }

            foreach ($predecessors as $predecessorId) {
                $predecessorId = (int) $predecessorId;
                if ($predecessorId > 0 && ! in_array($predecessorId, $ids, true)) {
                    $pending[] = $predecessorId;
                }
            }
        }

        return $ids;
    }

    /**
     * Kontrak lama yang diperbarui oleh kontrak ini (SQ renewal: existing_contract_id +
     * kontrak gabungan di quotation_renewal_sources). Kosong bila bukan renewal.
     *
     * @return int[]
     */
    public function renewalSourceContractIds(): array
    {
        $quotation = $this->quotation;

        if (! $quotation || $quotation->quotation_type !== 'renewal' || ! $quotation->existing_contract_id) {
            return [];
        }

        return array_values(array_filter(
            $quotation->renewalSourceContractIds(),
            fn ($id) => (int) $id !== (int) $this->id
        ));
    }

    /**
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function renewalSourceContracts(): \Illuminate\Support\Collection
    {
        return collect($this->renewalSourceContractIds())
            ->map(fn ($id) => static::findRenewalSource($id))
            ->filter()
            ->values();
    }

    /**
     * Semua kontrak yang unit-nya sah dianggap "unit kontrak ini": kontrak itu sendiri,
     * pendahulu renewal-nya (quotations.existing_contract_id dan contract_renewals yang
     * completed), serta kontrak SUMBER Contract Switching (executed/completed) - switching
     * hanya memindah customer_id unit, contract_id-nya tetap kontrak lama
     * (ContractSwitching::reassignActiveUnitsOnWall()). Ditelusuri berulang, jadi
     * switching dari kontrak hasil renewal (atau sebaliknya) ikut tercakup.
     *
     * Dipakai UnitOnWall::scopeScopedToContracts() untuk membedakan unit "milik rantai
     * ini" dari unit yang terikat ke kontrak LAIN di ruangan yang sama (QA 27 Nov 2026,
     * ADS-CSR/26-11/0001: unit ...0016 milik BLP-CA/26-11/0004 ikut tampil di CSR
     * BLP-CA/26-11/0006).
     *
     * @param  int|int[]|null  $contractIds
     * @return int[]
     */
    public static function unitOwnershipLineageIds($contractIds): array
    {
        $pending = collect(is_array($contractIds) ? $contractIds : [$contractIds])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $ids = [];
        $hasQuotationLineage = \Illuminate\Support\Facades\Schema::hasTable('quotations')
            && \Illuminate\Support\Facades\Schema::hasColumn('quotations', 'existing_contract_id');
        $hasSwitchings = \Illuminate\Support\Facades\Schema::hasTable('contract_switchings');
        $switchingsSoftDelete = $hasSwitchings && \Illuminate\Support\Facades\Schema::hasColumn('contract_switchings', 'deleted_at');
        $hasRenewals = \Illuminate\Support\Facades\Schema::hasTable('contract_renewals')
            && \Illuminate\Support\Facades\Schema::hasColumn('contract_renewals', 'new_contract_id');

        while (! empty($pending) && count($ids) < 100) {
            $current = (int) array_shift($pending);
            if ($current <= 0 || in_array($current, $ids, true)) {
                continue;
            }

            $ids[] = $current;
            $predecessors = $hasQuotationLineage ? array_slice(static::renewalLineageIds($current), 1) : [];

            if ($hasSwitchings) {
                $predecessors = array_merge($predecessors, \Illuminate\Support\Facades\DB::table('contract_switchings')
                    ->where('new_contract_id', $current)
                    ->whereIn('status', ['executed', 'completed'])
                    ->when($switchingsSoftDelete, fn ($query) => $query->whereNull('deleted_at'))
                    ->pluck('old_contract_id')
                    ->all());
            }

            if ($hasRenewals) {
                $predecessors = array_merge($predecessors, \Illuminate\Support\Facades\DB::table('contract_renewals')
                    ->where('new_contract_id', $current)
                    ->where('status', 'completed')
                    ->pluck('contract_id')
                    ->all());
            }

            foreach ($predecessors as $predecessorId) {
                $predecessorId = (int) $predecessorId;
                if ($predecessorId > 0 && ! in_array($predecessorId, $ids, true)) {
                    $pending[] = $predecessorId;
                }
            }
        }

        return $ids;
    }

    /**
     * Get all job schedules through job advices
     */
    public function jobSchedules()
    {
        return $this->hasManyThrough(
            \App\Models\JobSchedule::class,
            \App\Models\JobAdvice::class,
            'contract_id',      // Foreign key on job_advices table
            'job_advice_id',    // Foreign key on job_schedules table
            'id',               // Local key on contracts table
            'id'                // Local key on job_advices table
        );
    }

    public static function finalJobScheduleStatuses(): array
    {
        return [
            'completed',
            'done_job',
            'done job',
            'selesai',
            'cancelled',
            'canceled',
            'terminated',
        ];
    }

    public function hasRenewalSuccessor(?int $exceptContractId = null): bool
    {
        $renewedByQuery = $this->renewedByContract();
        if ($exceptContractId) {
            $renewedByQuery->where('contracts.id', '!=', $exceptContractId);
        }

        if ($renewedByQuery->exists()) {
            return true;
        }

        // Klien 6 Des 2026 (#25): kontrak ini bisa jadi sumber TAMBAHAN sebuah SQ renewal gabungan.
        if (Quotation::renewalSourcesTableExists()) {
            $mergedSuccessorExists = static::query()
                ->whereIn('quotation_id', function ($query) {
                    $query->select('quotation_renewal_sources.quotation_id')
                        ->from('quotation_renewal_sources')
                        ->join('quotations', 'quotations.id', '=', 'quotation_renewal_sources.quotation_id')
                        ->where('quotations.quotation_type', 'renewal')
                        ->where('quotation_renewal_sources.contract_id', $this->id);
                })
                ->whereKeyNot($this->id)
                ->when($exceptContractId, fn ($query) => $query->whereKeyNot($exceptContractId))
                ->exists();

            if ($mergedSuccessorExists) {
                return true;
            }
        }

        $renewalQuery = $this->renewals()
            ->where('status', \App\Models\ContractRenewal::STATUS_COMPLETED)
            // Kontrak renewal yang sudah dihapus bukan penerus lagi (JKT-SQ/26-12/0020, Pak Hengky 17 Des 2026).
            ->whereHas('newContract');

        if ($exceptContractId) {
            $renewalQuery->where('new_contract_id', '!=', $exceptContractId);
        }

        return $renewalQuery
            ->exists();
    }

    public function hasActiveRenewalQuotation(?int $exceptQuotationId = null): bool
    {
        $hasRenewalSources = Quotation::renewalSourcesTableExists();

        return Quotation::query()
            ->where('quotation_type', 'renewal')
            ->where(function ($query) use ($hasRenewalSources) {
                $query->where('existing_contract_id', $this->id);

                // Klien 6 Des 2026 (#25): juga SQ renewal gabungan yang memuat kontrak ini.
                if ($hasRenewalSources) {
                    $query->orWhereIn('id', function ($sourceQuery) {
                        $sourceQuery->select('quotation_id')
                            ->from('quotation_renewal_sources')
                            ->where('contract_id', $this->id);
                    });
                }
            })
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), [
                'cancelled',
                'canceled',
                'rejected',
                'expired',
                'lost',
                \App\Models\Quotation::STATUS_REVISED,
            ])
            ->when($exceptQuotationId, function ($query) use ($exceptQuotationId) {
                $query->whereKeyNot($exceptQuotationId);

                // Tim 8 Des 2026 (LPG-SQ/26-12/0001): revisi lain dari SQ yang sama (mis. revisi 0
                // yang sudah Approved saat revisi 1 diedit) adalah SQ yang sama, bukan SQ renewal lain.
                $quotationNumber = Quotation::withTrashed()->whereKey($exceptQuotationId)->value('quotation_number');
                if (filled($quotationNumber)) {
                    $query->where(fn ($number) => $number->whereNull('quotation_number')
                        ->orWhere('quotation_number', '!=', $quotationNumber));
                }
            })
            ->exists();
    }

    public function getRenewalAlreadyInProgressBlockReason(?int $exceptSuccessorContractId = null, ?int $exceptQuotationId = null): ?string
    {
        if ($this->hasRenewalSuccessor($exceptSuccessorContractId)) {
            return "Contract {$this->contract_number} sudah memiliki contract renewal/current contract.";
        }

        if ($this->hasActiveRenewalQuotation($exceptQuotationId)) {
            return "Contract {$this->contract_number} sudah memiliki SQ renewal yang masih aktif/approved.";
        }

        return null;
    }

    /**
     * Versi massal hasActiveRenewalQuotation() (kriteria status sama): id kontrak dari
     * $contractIds yang punya SQ renewal aktif, termasuk Draft. Dipakai picker JA Change Rental.
     *
     * @param  iterable<int>  $contractIds
     * @return array<int, int>
     */
    public static function idsWithActiveRenewalQuotation(iterable $contractIds): array
    {
        $ids = collect($contractIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $inactiveStatuses = ['cancelled', 'canceled', 'rejected', 'expired', 'lost', Quotation::STATUS_REVISED];
        $hasRenewalSources = Quotation::renewalSourcesTableExists();

        return $ids->chunk(1000)
            ->flatMap(function ($chunk) use ($inactiveStatuses, $hasRenewalSources) {
                $direct = Quotation::query()
                    ->where('quotation_type', 'renewal')
                    ->whereIn('existing_contract_id', $chunk->all())
                    ->whereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), $inactiveStatuses)
                    ->pluck('existing_contract_id');

                if (! $hasRenewalSources) {
                    return $direct;
                }

                // #25: kontrak yang ikut digabung di SQ renewal (pivot quotation_renewal_sources).
                $merged = \Illuminate\Support\Facades\DB::table('quotation_renewal_sources as qrs')
                    ->join('quotations as q', 'q.id', '=', 'qrs.quotation_id')
                    ->where('q.quotation_type', 'renewal')
                    ->whereNull('q.deleted_at')
                    ->whereIn('qrs.contract_id', $chunk->all())
                    ->whereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(q.status))'), $inactiveStatuses)
                    ->pluck('qrs.contract_id');

                return $direct->merge($merged);
            })
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Klien 6 Des 2026 (#26a): Change Rental dianggap "sedang berjalan" sejak JA Change Rental
     * ada (Draft) sampai job-nya (Ganti Rental + Remove) selesai. JA yang dibatalkan / ditolak
     * tidak dihitung; JA approved/completed hanya dihitung bila masih ada job yang belum final.
     */
    public function changeRentalJobAdviceInProgress(): ?JobAdvice
    {
        if (! self::canDetectChangeRentalInProgress()) {
            return null;
        }

        return self::changeRentalInProgressJobAdvicesQuery()
            ->where('contract_id', $this->id)
            ->orderBy('id')
            ->first();
    }

    /**
     * id kontrak (dari $contractIds) yang Change Rental-nya masih berjalan - satu query untuk
     * daftar/picker kontrak.
     *
     * @param  iterable<int>  $contractIds
     * @return array<int, int>
     */
    public static function idsWithChangeRentalInProgress(iterable $contractIds): array
    {
        $ids = collect($contractIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty() || ! self::canDetectChangeRentalInProgress()) {
            return [];
        }

        return self::changeRentalInProgressJobAdvicesQuery()
            ->whereIn('contract_id', $ids->all())
            ->pluck('contract_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Skema tanpa job_advices.type/status (fixture lama) tidak bisa punya JA Change Rental. */
    private static function canDetectChangeRentalInProgress(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('job_advices')
            && \Illuminate\Support\Facades\Schema::hasColumns('job_advices', ['type', 'status']);
    }

    private static function changeRentalInProgressJobAdvicesQuery()
    {
        $finalJobStatuses = self::finalJobScheduleStatuses();

        return JobAdvice::query()
            ->whereRaw("REPLACE(LOWER(TRIM(type)), ' ', '_') = ?", ['change_rental'])
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), ['cancelled', 'canceled', 'rejected']);
            })
            ->where(function ($query) use ($finalJobStatuses) {
                $query->whereNull('status')
                    ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), ['approved', 'completed'])
                    ->orWhereHas('jobSchedules', function ($jobQuery) use ($finalJobStatuses) {
                        $jobQuery->where(function ($statusQuery) use ($finalJobStatuses) {
                            $statusQuery->whereNull('status')
                                ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), $finalJobStatuses);
                        });
                    });
            });
    }

    public function getChangeRentalInProgressBlockReason(): ?string
    {
        $jobAdvice = $this->changeRentalJobAdviceInProgress();
        if (! $jobAdvice) {
            return null;
        }

        $number = $jobAdvice->job_advice_number ?: '#'.$jobAdvice->id;

        return "Kontrak {$this->contract_number} sedang dalam proses Change Rental (JA {$number}). "
            .'SQ Renewal baru bisa dibuat setelah Change Rental selesai.';
    }

    public function blockingOperationalJobsForRenewal()
    {
        $contractNumber = $this->contract_number;
        $finalStatuses = self::finalJobScheduleStatuses();

        return \App\Models\JobSchedule::query()
            ->where(function ($query) use ($contractNumber) {
                $query->whereHas('jobAdvice', function ($jobAdviceQuery) {
                    $jobAdviceQuery->where('contract_id', $this->id);
                });

                if ($contractNumber) {
                    $query->orWhere('contract_number', $contractNumber);
                }
            })
            ->where(function ($query) use ($finalStatuses) {
                $query->whereNull('status')
                    ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(status))'), $finalStatuses);
            })
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(type))'), [
                'install',
                'install_free',
                'service_first',
            ]);
    }

    public function hasBlockingOperationalJobsForRenewal(): bool
    {
        return $this->blockingOperationalJobsForRenewal()->exists();
    }

    public function getRenewalBlockReason(?int $exceptSuccessorContractId = null, ?int $exceptQuotationId = null): ?string
    {
        if ($this->hasBlockingOperationalJobsForRenewal()) {
            return "Contract {$this->contract_number} masih memiliki Job Schedule aktif/belum selesai. Selesaikan atau cancel job tersebut sebelum membuat renewal.";
        }

        $renewalInProgressReason = $this->getRenewalAlreadyInProgressBlockReason($exceptSuccessorContractId, $exceptQuotationId);
        if ($renewalInProgressReason) {
            return $renewalInProgressReason;
        }

        if (!$this->actual_start_date || !$this->actual_end_date) {
            return "Contract {$this->contract_number} belum dimulai/belum memiliki BA date. Renewal hanya bisa dibuat setelah seluruh job contract lama selesai.";
        }

        return null;
    }

    public function canBeRenewedSafely(): bool
    {
        return $this->getRenewalBlockReason() === null;
    }

    /**
     * Instance-level cache for getActualStartDateAttribute(), since it isn't backed
     * by a real column and Eloquent won't memoize a plain accessor call on its own.
     * Also settable via primeActualStartDate() so list pages can batch-load this
     * for a whole page of contracts in one query instead of one query per row.
     */
    protected $actualStartDateCached = false;
    protected $cachedActualStartDate;

    /**
     * Job types whose BA date can start the contract period. A renewal contract has no
     * install job - its first visit is the first CSR (service_first) - so without the
     * service_* types its Start/End Date stayed empty after the first job was done.
     */
    public const START_DATE_JOB_TYPES = ['install', 'install_free', 'service', 'service_first', 'service_routine'];

    /**
     * Get actual contract start date from BA date of first completed job schedule
     * Contract period starts after installation/service is completed (done_job with ba_date)
     * Returns null if no BA date exists (contract hasn't started yet)
     */
    public function getActualStartDateAttribute()
    {
        if (! $this->actualStartDateCached) {
            // Get first BA date from completed job schedules (install or service type)
            $this->cachedActualStartDate = $this->jobSchedules()
                ->whereNotNull('ba_date')
                ->whereIn('job_schedules.type', self::START_DATE_JOB_TYPES)
                ->orderBy('ba_date', 'asc')
                ->value('ba_date');
            $this->actualStartDateCached = true;
        }

        // Return BA date ONLY - no fallback (contract hasn't started if no BA date)
        return $this->cachedActualStartDate;
    }

    /**
     * Pre-seed the actual_start_date cache (e.g. from a bulk query on a list page)
     * so getActualStartDateAttribute() skips its per-row DB query.
     */
    public function primeActualStartDate($baDate): void
    {
        $this->cachedActualStartDate = $baDate;
        $this->actualStartDateCached = true;
    }

    /**
     * Batch-load the first BA date per contract in one query instead of letting
     * getActualStartDateAttribute() run its own query per row.
     */
    public static function primeActualStartDates(iterable $contracts): void
    {
        $contracts = collect($contracts);
        if ($contracts->isEmpty()) {
            return;
        }

        $firstBaDates = \Illuminate\Support\Facades\DB::table('job_schedules')
            ->join('job_advices', 'job_advices.id', '=', 'job_schedules.job_advice_id')
            ->whereIn('job_advices.contract_id', $contracts->pluck('id'))
            ->whereNotNull('job_schedules.ba_date')
            ->whereIn('job_schedules.type', self::START_DATE_JOB_TYPES)
            ->whereNull('job_schedules.deleted_at')
            ->whereNull('job_advices.deleted_at')
            ->selectRaw('job_advices.contract_id, MIN(job_schedules.ba_date) as first_ba_date')
            ->groupBy('job_advices.contract_id')
            ->pluck('first_ba_date', 'contract_id');

        foreach ($contracts as $contract) {
            $contract->primeActualStartDate($firstBaDates[$contract->id] ?? null);
        }
    }

    /**
     * Get actual contract end date based on actual_start_date + contract duration
     * Returns null if actual_start_date is null
     */
    public function getActualEndDateAttribute()
    {
        $actualStartDate = $this->actual_start_date;
        
        // If no start date (no BA date), end date is also empty
        if (!$actualStartDate) {
            return null;
        }
        
        // Calculate contract duration in months from original start_date and end_date
        $originalStartDate = $this->attributes['start_date'] ?? null;
        $originalEndDate = $this->attributes['end_date'] ?? null;
        
        if ($originalStartDate && $originalEndDate) {
            // Calculate duration from original dates
            $start = \Carbon\Carbon::parse($originalStartDate);
            $end = \Carbon\Carbon::parse($originalEndDate);
            
            // Carbon 3: diffInMonths() mengembalikan float (14 Okt -> 13 Apr = 5,97) dan
            // addMonths() memotongnya jadi 5, sehingga End Date kontrak 6 bulan maju sebulan.
            // Periode kontrak inklusif (14 Okt - 13 Apr = 6 bulan), jadi bulan penuh dihitung
            // sampai end + 1 hari, sisa harinya ditambahkan, lalu dikurangi 1 hari lagi.
            $endExclusive = $end->copy()->addDay();
            $durationMonths = (int) floor($start->diffInMonths($endExclusive));
            $leftoverDays = (int) $start->copy()->addMonthsNoOverflow($durationMonths)->diffInDays($endExclusive);

            return \Carbon\Carbon::parse($actualStartDate)
                ->addMonthsNoOverflow($durationMonths)
                ->addDays($leftoverDays)
                ->subDay();
        }
        
        // Fallback: return original end_date if can't calculate
        return $originalEndDate ? \Carbon\Carbon::parse($originalEndDate) : null;
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function poster()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }


    // Scopes
    public function scopeByStatus($query, $status)
    {
        return $query->where('contract_status', $status);
    }

    public function scopeByCustomer($query, $customerId)
    {
        return $query->where('customer_id', $customerId);
    }

    public function scopeByQuotation($query, $quotationId)
    {
        return $query->where('quotation_id', $quotationId);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('contract_date', [$startDate, $endDate]);
    }

    public function scopeActive($query)
    {
        return $query->where('contract_status', 'active');
    }

    public function scopeExpired($query)
    {
        return $query->where('contract_status', 'expired');
    }

    public function scopeTerminated($query)
    {
        return $query->where('contract_status', 'terminated');
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        $statuses = [
            'draft' => 'Draft',
            'pending_signature' => 'Menunggu Tanda Tangan',
            'signed' => 'Ditandatangani',
            'active' => 'Aktif',
            'completed' => 'Selesai',
            'cancelled' => 'Dibatalkan',
            'expired' => 'Kadaluarsa',
            'terminated' => 'Dihentikan',
            'waiting_for_approval' => 'Menunggu Persetujuan',
            'rejected' => 'Ditolak'
        ];

        return $statuses[$this->contract_status] ?? $this->contract_status;
    }

    /**
     * Tim 8 Des 2026: kontrak yang sudah di-approve tampil "Approved", baru "Active" setelah ada
     * JA dan BA Date dari job-nya. Hanya label; contract_status tetap 'active' untuk alur lain.
     */
    public function getListStatusLabelAttribute(): string
    {
        if ($this->contract_status === 'active') {
            return $this->actual_start_date ? 'Active' : 'Approved';
        }

        // Pak Hengky 18 Des 2026 (MARS-CA/26-12/0008): CT sudah di-approve tapi job Remove belum
        // di-BA = "CT Approved"; baru "Terminated" setelah semua job Remove-nya punya BA Date.
        if ($this->contract_status === 'terminated' && $this->hasRemoveJobWithoutBa()) {
            return 'CT Approved';
        }

        return (string) ($this->status_text ?? ucfirst((string) $this->contract_status));
    }

    public function hasRemoveJobWithoutBa(): bool
    {
        return \Illuminate\Support\Facades\DB::table('job_schedules')
            ->leftJoin('job_advices', 'job_advices.id', '=', 'job_schedules.job_advice_id')
            ->where(fn ($owner) => $owner->where('job_advices.contract_id', $this->id)
                ->orWhere('job_schedules.contract_number', $this->contract_number))
            ->whereIn('job_schedules.type', ['remove', 'remove_free'])
            ->whereNull('job_schedules.ba_date')
            ->whereNotIn('job_schedules.status', ['cancelled', 'terminated'])
            ->whereNull('job_schedules.deleted_at')
            ->exists();
    }

    /**
     * Filter kolom Status Contract list: cocokkan teks yang diketik ke label tampilan (Indonesia
     * maupun Inggris), bukan hanya ke nilai database. "aktif" dan "active" sama-sama ketemu.
     */
    public static function applyListStatusFilter($query, string $term): void
    {
        $term = mb_strtolower(trim($term));
        $labels = [
            'draft' => ['draft'],
            'pending_signature' => ['menunggu tanda tangan', 'pending signature'],
            'signed' => ['ditandatangani', 'signed'],
            'completed' => ['selesai', 'completed'],
            'cancelled' => ['dibatalkan', 'cancelled'],
            'expired' => ['kadaluarsa', 'expired'],
            'terminated' => ['dihentikan', 'terminated'],
            'waiting_for_approval' => ['menunggu persetujuan', 'waiting for approval'],
            'rejected' => ['ditolak', 'rejected'],
        ];
        $matches = fn (array $words) => collect($words)->contains(fn ($word) => str_contains($word, $term));

        $statuses = collect($labels)->filter($matches)->keys()->all();
        $wantsActive = $matches(['active', 'aktif']);
        $wantsApproved = $matches(['approved', 'disetujui']);

        $hasBaDate = function ($exists) {
            $exists->selectRaw('1')
                ->from('job_schedules')
                ->join('job_advices', 'job_advices.id', '=', 'job_schedules.job_advice_id')
                ->whereColumn('job_advices.contract_id', 'contracts.id')
                ->whereNotNull('job_schedules.ba_date')
                ->whereIn('job_schedules.type', self::START_DATE_JOB_TYPES)
                ->whereNull('job_schedules.deleted_at')
                ->whereNull('job_advices.deleted_at');
        };

        $wantsCtApproved = $matches(['ct approved']);
        $removeWithoutBa = function ($exists) {
            $exists->selectRaw('1')
                ->from('job_schedules')
                ->leftJoin('job_advices', 'job_advices.id', '=', 'job_schedules.job_advice_id')
                ->where(fn ($owner) => $owner->whereColumn('job_advices.contract_id', 'contracts.id')
                    ->orWhereColumn('job_schedules.contract_number', 'contracts.contract_number'))
                ->whereIn('job_schedules.type', ['remove', 'remove_free'])
                ->whereNull('job_schedules.ba_date')
                ->whereNotIn('job_schedules.status', ['cancelled', 'terminated'])
                ->whereNull('job_schedules.deleted_at');
        };

        $query->where(function ($where) use ($statuses, $wantsActive, $wantsApproved, $hasBaDate, $wantsCtApproved, $removeWithoutBa) {
            $where->whereRaw('1 = 0');
            if ($statuses) {
                $where->orWhereIn('contract_status', $statuses);
            }
            if ($wantsActive && $wantsApproved) {
                $where->orWhere('contract_status', 'active');
            } elseif ($wantsActive) {
                $where->orWhere(fn ($active) => $active->where('contract_status', 'active')->whereExists($hasBaDate));
            } elseif ($wantsApproved) {
                $where->orWhere(fn ($approved) => $approved->where('contract_status', 'active')->whereNotExists($hasBaDate));
            }
            if ($wantsCtApproved) {
                $where->orWhere(fn ($ct) => $ct->where('contract_status', 'terminated')->whereExists($removeWithoutBa));
            }
        });
    }

    public function getPaymentTermsTextAttribute()
    {
        $terms = [
            'cash' => 'Tunai',
            'credit_30' => 'Kredit 30 Hari',
            'credit_60' => 'Kredit 60 Hari',
            'credit_90' => 'Kredit 90 Hari'
        ];

        return $terms[$this->payment_terms] ?? $this->payment_terms;
    }

    public function getFormattedContractValueAttribute()
    {
        return currency_symbol().' ' . number_format($this->contract_value, 0, ',', '.');
    }

    public function getFormattedDateAttribute()
    {
        return $this->contract_date ? $this->contract_date->format('d/m/Y') : '-';
    }

    public function getFormattedStartDateAttribute()
    {
        return $this->start_date ? $this->start_date->format('d/m/Y') : '-';
    }

    public function getFormattedEndDateAttribute()
    {
        return $this->end_date ? $this->end_date->format('d/m/Y') : '-';
    }

    public function getIsActiveAttribute()
    {
        return $this->status === 'active';
    }

    public function getIsExpiredAttribute()
    {
        return $this->status === 'expired' || ($this->end_date && $this->end_date < now());
    }

    // New accessors for enhanced contract management
    public function getContractPeriodTypeLabelAttribute()
    {
        $types = [
            'job_order' => 'Job Order (Harian)',
            'contract' => 'Contract (Bulanan)'
        ];

        return $types[$this->contract_period_type] ?? $this->contract_period_type;
    }

    /**
     * Kontrak DP: ditagih di muka per periode TOP (invoice DP), lalu dipotong invoice CI bulanan.
     * Pak Hengky 28 Des 2026: semua kontrak Before Service adalah kontrak DP.
     */
    public function usesDownPayment(): bool
    {
        $method = $this->quotation?->payment_method ?? $this->quotation?->billing_methods ?? '';

        return str_contains(strtolower((string) $method), 'before');
    }

    /**
     * Get numeric TOP interval in months from term_of_payment string
     * Standard formats: "1 bulan", "2 bulan", "3 bulan", "Bulan", "Monthly"
     * Default returns 1 if not found or "Cash"
     */
    public function getTopIntervalMonthsAttribute()
    {
        $term = strtolower(trim($this->term_of_payment ?? $this->payment_terms ?? ''));
        
        if (empty($term) || $term === 'cash') {
            return 1;
        }

        if ($this->quotation && $this->quotation->top_months) {
            return (int) $this->quotation->top_months;
        }

        if (preg_match('/(\d+)\s*x.*(periode|period|contract|kontrak|advance)/i', $term, $matches)) {
            $paymentCount = (int) $matches[1];
            $contractMonths = $this->getContractDurationMonthsForTop();

            if ($paymentCount > 0 && $contractMonths > 0) {
                return max(1, (int) floor($contractMonths / $paymentCount));
            }
        }

        // Match patterns like "1 bulan", "2 bulan", "12 bulan"
        if (preg_match('/(\d+)\s*(bulan|month)/i', $term, $matches)) {
            return (int) $matches[1];
        }

        // Descriptive terms
        if (strpos($term, 'bulanan') !== false || strpos($term, 'monthly') !== false) {
            return 1;
        }

        if (strpos($term, 'triwulan') !== false || strpos($term, 'quarter') !== false) {
            return 3;
        }

        if (strpos($term, 'semester') !== false) {
            return 6;
        }

        if (strpos($term, 'tahunan') !== false || strpos($term, 'yearly') !== false || strpos($term, 'annual') !== false) {
            return 12;
        }

        return 1;
    }

    private function getContractDurationMonthsForTop(): int
    {
        if ($this->start_date && $this->end_date) {
            $start = \Carbon\Carbon::parse($this->start_date)->startOfDay();
            $end = \Carbon\Carbon::parse($this->end_date)->startOfDay()->addDay();

            return max(1, (int) ceil($start->diffInDays($end) / 30));
        }

        $quotation = $this->quotation;
        if (! $quotation || ! $quotation->rental_period) {
            return 0;
        }

        $period = (int) $quotation->rental_period;
        if ($period <= 0) {
            return 0;
        }

        return $quotation->rental_unit === 'hari'
            ? ($period < 30 ? 1 : (int) ceil($period / 30))
            : $period;
    }

    public function getIsFullySignedAttribute()
    {
        return $this->staff_signed_at && $this->customer_signed_at;
    }

    public function getCanBeEditedAttribute()
    {
        return !$this->is_approved || $this->is_posted;
    }

    public function getHasQrCodeAttribute()
    {
        return !empty($this->qr_code);
    }

    public function getFormattedApprovedAtAttribute()
    {
        return $this->approved_at ? $this->approved_at->format('d/m/Y H:i') : '-';
    }

    public function getFormattedPostedAtAttribute()
    {
        return $this->posted_at ? $this->posted_at->format('d/m/Y H:i') : '-';
    }

    // New methods for enhanced contract management
    public function generateQrCode()
    {
        if (empty($this->qr_code)) {
            $this->qr_code = 'QR-' . $this->contract_number . '-' . time();
            $this->save();
        }
        return $this->qr_code;
    }

    public function approve($approvedBy)
    {
        $this->update([
            'is_approved' => true,
            'approved_at' => now(),
            'approved_by' => $approvedBy
        ]);
        
        // Auto-calculate and set start_date and end_date based on approval date
        $this->calculateAndSetDates();
    }
    
    /**
     * Calculate and set start_date and end_date based on approved_at and rental_period
     */
    public function calculateAndSetDates()
    {
        if ($this->approved_at && $this->quotation) {
            // Load quotation if not already loaded
            if (!$this->relationLoaded('quotation')) {
                $this->load('quotation');
            }
            
            $startDate = \Carbon\Carbon::parse($this->approved_at);
            $endDate = $this->calculateEndDate($startDate, $this->quotation->rental_period);
            
            $this->update([
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate
            ]);
            
            \Log::info('Contract dates auto-calculated', [
                'contract_id' => $this->id,
                'contract_number' => $this->contract_number,
                'approved_at' => $this->approved_at->toDateString(),
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate,
                'rental_period' => $this->quotation->rental_period
            ]);
        }
    }
    
    /**
     * Calculate end date based on start date and rental period
     * Format: "3 bulan", "6 hari", "12 bulan", etc.
     * Returns: start_date + period - 1 day
     */
    private function calculateEndDate($startDate, $rentalPeriod)
    {
        $start = \Carbon\Carbon::parse($startDate);
        
        if (empty($rentalPeriod)) {
            \Log::warning("Empty rental_period, defaulting to 12 months");
            return $start->copy()->addMonths(12)->subDay()->toDateString();
        }
        
        // Normalize rental period string
        $period = strtolower(trim($rentalPeriod));
        
        // Parse format like "3 bulan", "6 hari", "12 bulan"
        // Support both Indonesian and English
        if (preg_match('/(\d+)\s*(bulan|month|months|hari|day|days|tahun|year|years)/i', $period, $matches)) {
            $number = (int) $matches[1];
            $unit = strtolower(trim($matches[2]));
            
            if (in_array($unit, ['hari', 'day', 'days'])) {
                return $start->copy()->addDays($number)->subDay()->toDateString();
            } elseif (in_array($unit, ['bulan', 'month', 'months'])) {
                return $start->copy()->addMonths($number)->subDay()->toDateString();
            } elseif (in_array($unit, ['tahun', 'year', 'years'])) {
                return $start->copy()->addYears($number)->subDay()->toDateString();
            }
        }
        
        // If parsing failed, try to parse as number only (assume months)
        if (preg_match('/^(\d+)$/', $period, $matches)) {
            $number = (int) $matches[1];
            return $start->copy()->addMonths($number)->subDay()->toDateString();
        }
        
        // Default to 12 months if can't parse
        \Log::warning("Could not parse rental_period: {$rentalPeriod}, defaulting to 12 months");
        return $start->copy()->addMonths(12)->subDay()->toDateString();
    }

    public function post($postedBy)
    {
        $this->update([
            'is_posted' => true,
            'posted_at' => now(),
            'posted_by' => $postedBy
        ]);
    }

    public function generateSchedule()
    {
        if (!$this->schedule_generated) {
            // Logic to generate schedule based on contract period and service frequency
            $this->update([
                'schedule_generated' => true,
                'schedule_generated_at' => now()
            ]);
        }
    }

    public function canEditField($fieldName)
    {
        $editableFields = [
            'signatory_name', 'signatory_position', 'signatory_npwp', 'signatory_address',
            'marketing_name', 'marketing_phone', 'marketing_email'
        ];

        return in_array($fieldName, $editableFields) && $this->is_approved;
    }

    public function getRemarksByType($type)
    {
        return $this->contractRemarks()
            ->where('remark_type', $type)
            ->where('is_active', true)
            ->get();
    }

    // Digital Signature Methods
    public function addDigitalSignature($signatureData, $signedBy, $position = null)
    {
        $this->update([
            'digital_signature_data' => $signatureData,
            'signature_at' => now(),
            'signed_by' => $signedBy,
            'signature_position' => $position,
            'contract_status' => 'signed'
        ]);
    }

    public function hasDigitalSignature()
    {
        return !empty($this->digital_signature_data) && !empty($this->signature_at);
    }

    public function getDigitalSignatureStatusAttribute()
    {
        if ($this->hasDigitalSignature()) {
            return 'signed';
        } elseif ($this->contract_status === 'pending_signature') {
            return 'pending';
        }
        return 'not_signed';
    }

    // NPWP Integration Methods
    public function verifyNPWP($npwpNumber, $verificationData = [])
    {
        $this->update([
            'npwp_number' => $npwpNumber,
            'npwp_verified' => true,
            'npwp_verified_at' => now(),
            'npwp_verification_data' => $verificationData
        ]);
    }

    public function isNPWPVerified()
    {
        return $this->npwp_verified && !empty($this->npwp_verified_at);
    }

    public function getNPWPStatusAttribute()
    {
        if ($this->isNPWPVerified()) {
            return 'verified';
        } elseif (!empty($this->npwp_number)) {
            return 'pending_verification';
        }
        return 'not_provided';
    }

    // Auto-generate Schedule Methods
    public function generateScheduleAutomatically()
    {
        if (!$this->schedule_generated && $this->is_posted) {
            $scheduleData = $this->calculateScheduleData();
            
            $this->update([
                'schedule_generated' => true,
                'schedule_generated_at' => now(),
                'schedule_data' => $scheduleData
            ]);
        }
    }

    public function calculateScheduleData()
    {
        $scheduleData = [
            'generated_at' => now()->toISOString(),
            'contract_period' => $this->contract_period_type,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'service_frequency' => $this->getServiceFrequency(),
            'schedules' => $this->generateServiceSchedules()
        ];

        return $scheduleData;
    }

    public function getServiceFrequency()
    {
        // Determine service frequency based on contract type and period
        if ($this->contract_period_type === 'job_order') {
            return 'daily';
        } elseif ($this->contract_period_type === 'contract') {
            return 'monthly';
        }
        return 'weekly';
    }

    public function generateServiceSchedules()
    {
        $schedules = [];
        $currentDate = $this->start_date;
        $frequency = $this->getServiceFrequency();

        while ($currentDate <= $this->end_date) {
            $schedules[] = [
                'scheduled_date' => $currentDate->toDateString(),
                'status' => 'pending',
                'service_type' => 'maintenance'
            ];

            // Increment based on frequency
            if ($frequency === 'daily') {
                $currentDate = $currentDate->addDay();
            } elseif ($frequency === 'weekly') {
                $currentDate = $currentDate->addWeek();
            } elseif ($frequency === 'monthly') {
                $currentDate = $currentDate->addMonth();
            }
        }

        return $schedules;
    }

    // Contract Status Methods
    public function updateContractStatus($status)
    {
        $validStatuses = ['draft', 'pending_signature', 'signed', 'active', 'completed', 'cancelled', 'rejected', 'waiting_for_approval'];

        if (in_array($status, $validStatuses)) {
            $this->update(['contract_status' => $status]);

            return true;
        }

        return false;
    }

    public function getContractStatusBadgeAttribute()
    {
        $badges = [
            'draft' => 'secondary',
            'pending_signature' => 'warning',
            'signed' => 'info',
            'active' => 'success',
            'completed' => 'primary',
            'cancelled' => 'danger',
            'rejected' => 'danger',
            'waiting_for_approval' => 'warning'
        ];

        return $badges[$this->contract_status] ?? 'secondary';
    }

    public function getContractStatusTextAttribute()
    {
        $texts = [
            'draft' => 'Draft',
            'pending_signature' => 'Menunggu Tanda Tangan',
            'signed' => 'Ditandatangani',
            'active' => 'Aktif',
            'completed' => 'Selesai',
            'cancelled' => 'Dibatalkan',
            'rejected' => 'Ditolak',
            'waiting_for_approval' => 'Menunggu Persetujuan'
        ];

        return $texts[$this->contract_status] ?? $this->contract_status;
    }

    // Validation Methods
    public function canBeSigned()
    {
        return $this->contract_status === 'pending_signature' && 
               $this->is_approved && 
               !$this->hasDigitalSignature();
    }

    public function canGenerateSchedule()
    {
        return $this->is_posted && 
               !$this->schedule_generated && 
               $this->contract_status === 'active';
    }

    public function isReadyForPosting()
    {
        return $this->is_approved && 
               $this->hasDigitalSignature() && 
               $this->isNPWPVerified() &&
               $this->contract_status === 'signed';
    }
    /**
     * Cancel semua job schedule yang masih aktif (belum selesai) dari contract ini.
     * Dipanggil saat contract di-renewal agar job schedule lama tidak dijadwalkan kembali.
     *
     * Pak Hengky 23 Des 2026: saat renewal hanya job mulai tanggal kontrak baru yang di-cancel;
     * job sebelum tanggal itu tetap harus dikerjakan di kontrak lama.
     *
     * @param string|null $reason Alasan pembatalan
     * @param \DateTimeInterface|string|null $fromDate Hanya cancel job dengan expected_date >= tanggal ini
     * @return int Jumlah job schedule yang di-cancel
     */
    public function cancelRemainingJobSchedules($reason = 'Contract telah di-renewal', $fromDate = null)
    {
        $contractNumber = $this->contract_number;
        $finalStatuses = array_unique(array_merge(self::finalJobScheduleStatuses(), ['suspend', 'dpf']));

        $activeJobSchedules = \App\Models\JobSchedule::query()
            ->where(function ($query) use ($contractNumber) {
                $query->whereHas('jobAdvice', function ($jobAdviceQuery) {
                    $jobAdviceQuery->where('contract_id', $this->id);
                });

                if ($contractNumber) {
                    $query->orWhere('contract_number', $contractNumber);
                }
            })
            ->where(function ($query) use ($finalStatuses) {
                $query->whereNull('status')
                    ->orWhereNotIn('status', $finalStatuses);
            })
            ->when($fromDate, fn ($query) => $query->where(fn ($dateQuery) => $dateQuery
                ->whereNull('expected_date')
                ->orWhereDate('expected_date', '>=', $fromDate)))
            ->get();

        $cancelledCount = 0;

        foreach ($activeJobSchedules as $jobSchedule) {
            $jobSchedule->update([
                'status' => 'cancelled',
                'internal_notes' => trim(($jobSchedule->internal_notes ?? '') . "\n[AUTO-CANCELLED] {$reason} pada " . now()->format('d/m/Y H:i')),
                'updated_by' => \Illuminate\Support\Facades\Auth::id() ?? 1
            ]);
            $cancelledCount++;
        }

        \Illuminate\Support\Facades\Log::info("Contract #{$this->contract_number}: {$cancelledCount} job schedule(s) auto-cancelled karena renewal", [
            'contract_id' => $this->id,
            'contract_number' => $this->contract_number,
            'cancelled_count' => $cancelledCount,
            'cancelled_job_ids' => $activeJobSchedules->pluck('id')->toArray()
        ]);

        return $cancelledCount;
    }

    public function branch()
    {
        return $this->belongsTo(\App\Models\Branch::class);
    }

    /**
     * Calculate the next invoice date based on preference.
     *
     * @param string|null $preference
     * @param string|null $manualDate
     * @param string|\Carbon\Carbon|null $baseDate
     * @return \Carbon\Carbon|null
     */
    public function calculateInvoiceDate($preference = null, $manualDate = null, $baseDate = null)
    {
        $preference = $preference ?? $this->invoice_date_preference ?? 'manual';
        $newDate = null;
        $base = $baseDate ? \Carbon\Carbon::parse($baseDate) : \Carbon\Carbon::now();

        switch ($preference) {
            case 'first_service':
                // Option 1: First Service Date (CSR)
                // Try from Contract first, then JobSchedule
                if ($this->first_service_date) {
                    $newDate = \Carbon\Carbon::parse($this->first_service_date);
                } else {
                    // Look for service_first job
                    $firstJob = \App\Models\JobSchedule::where('contract_number', $this->contract_number)
                        ->where('type', 'service_first')
                        ->orderBy('schedule_date', 'asc')
                        ->first();
                    
                    if ($firstJob) {
                        // User Request: "contract datenya yang berasal dari ba date" implies preference for BA Date
                        if ($firstJob->ba_date) {
                            $newDate = \Carbon\Carbon::parse($firstJob->ba_date);
                        } elseif ($firstJob->schedule_date) {
                            $newDate = \Carbon\Carbon::parse($firstJob->schedule_date);
                        }
                    }
                }
                break;

            case 'contract_date':
                // Option 2: Contract Date / Effective Date
                // User Request: Prioritize start_date as it is the effective date
                if ($this->start_date) {
                    $newDate = \Carbon\Carbon::parse($this->start_date);
                } elseif ($this->contract_date) {
                    $newDate = \Carbon\Carbon::parse($this->contract_date);
                }
                break;

            case 'end_of_month':
                // Option 3: End of Month of the base date
                $newDate = $base->copy()->endOfMonth();
                break;

            case 'manual':
                // Option 4: Manual Date
                if ($manualDate) {
                    try {
                        $newDate = \Carbon\Carbon::parse($manualDate);
                    } catch (\Exception $e) {
                        // invalid date, handle gracefully or return null
                    }
                }
                break;
        }

        return $newDate;
    }
}
