<?php

namespace App\Models\Finance;

use App\Http\Traits\AutoFilterable;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\JobSchedule;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Traits\HasDownPayment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class Invoice extends Model
{
    use AutoFilterable, HasFactory, SoftDeletes, HasDownPayment;

    protected $fillable = [
        'invoice_number',
        'po_number',
        'contract_id',
        'contract_number',
        // What an ad-hoc invoice was raised for: a Lost Unit Report number, or the job
        // number of an Extra. Period invoices leave it null - they are keyed by period_invoice.
        'reference_number',
        'customer_id',
        'billing_address',
        'period_invoice',
        'invoice_status',
        'invoice_date',
        'due_date',
        'tax_obligation',
        'ppn_exempt',
        'tax_setting_id',
        'tax_code',
        'tax_number',
        'npwp_number',
        'tax_address',
        'province_name',
        'city_name',
        'district_name',
        'village_name',
        'postal_code',
        'subtotal',
        'discount_amount',
        'subtotal_after_discount',
        'tax_amount',
        'grand_total',
        'total_amount',
        'total_paid',
        'outstanding',
        'internal_notes',
        'additional_notes',
        'terms_conditions',
        'payment_method',
        'virtual_account_number',
        'faktur_pajak',
        'created_by',
        'creation_source',
        'updated_by',
        'faktur_pajak_status',
        'coretax_faktur_number',
        'coretax_faktur_date',
        'coretax_status',
        'ba_date',
        'is_tax_exported',
        'is_emailed',
        'emailed_at',
        'dikirim_oleh',
        'dikirim_pada',
        'diterima_oleh',
        'pada',
        'catatan_pengiriman',
        'kirim',
        'billing_group_id',
        'is_printed',
        'printed_at',
        // Catatan #9: Invoice Range per invoice (bukan preferensi kontrak).
        'invoice_range_mode',
        'period_start_override',
        'period_end_override',
    ];

    /** Invoice Range yang menentukan Invoice Date (periode tetap periode kontrak). */
    const RANGE_MODE_FIRST_SERVICE = 'first_service';

    const RANGE_MODE_CONTRACT_DATE = 'contract_date';

    /** Periode tampil = tanggal 1 s.d. akhir bulan Invoice Date. */
    const RANGE_MODE_MONTHLY = 'monthly';

    /** Periode tampil = period_start_override s.d. period_end_override yang diisi user. */
    const RANGE_MODE_MANUAL = 'manual';

    // Status Constants
    const STATUS_DRAFT = 'draft';

    const STATUS_APPROVED = 'approved';

    const STATUS_TAX_APPROVED = 'tax_approved';

    const STATUS_SENT = 'sent';

    const STATUS_PAID = 'paid';

    const STATUS_CANCELLED = 'cancelled';

    const STATUS_OVERDUE = 'overdue';

    /** Value CoreTax reports in TaxInvoiceStatus once a faktur pajak is issued. */
    const CORETAX_STATUS_APPROVED = 'APPROVED';

    /** Written by us when the user revokes the faktur pajak from the invoice screen. */
    const CORETAX_STATUS_CANCELLED = 'CANCELLED';

    protected $casts = [
        'invoice_date' => 'date',
        'due_date' => 'date',
        'period_start_override' => 'date',
        'period_end_override' => 'date',
        'coretax_faktur_date' => 'date',
        'tax_obligation' => 'boolean',
        'ppn_exempt' => 'boolean',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'subtotal_after_discount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'outstanding' => 'decimal:2',
        'dikirim_pada' => 'datetime',
        'pada' => 'datetime',
        'ba_date' => 'date',
        'emailed_at' => 'datetime',
        'is_tax_exported' => 'boolean',
        'is_emailed' => 'boolean',
        'is_printed' => 'boolean',
        'printed_at' => 'datetime',
    ];

    // Relationships
    public function contract()
    {
        return $this->belongsTo(Contract::class, 'contract_number', 'contract_number');
    }

    public function contractById()
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function resolvedContract(): ?Contract
    {
        if ($this->relationLoaded('contractById') && $this->contractById) {
            return $this->contractById;
        }

        if ($this->relationLoaded('contract') && $this->contract) {
            return $this->contract;
        }

        if ($this->contract_id) {
            return Contract::with('branch.invoiceAuthorizedByUser')->find($this->contract_id);
        }

        if ($this->contract_number) {
            return Contract::with('branch.invoiceAuthorizedByUser')
                ->where('contract_number', $this->contract_number)
                ->first();
        }

        return null;
    }

    /** Basis Harga kontrak invoice ini: 'room', 'rental', atau '' bila tidak diisi. */
    public function priceBasis(): string
    {
        $contract = $this->resolvedContract();

        return strtolower(trim((string) ($contract?->price_basis ?: $contract?->quotation?->price_basis)));
    }

    /**
     * Baris rental seperti yang ditagihkan, dipakai print invoice, tab Detail, dan Tax File Export supaya
     * selalu sama.
     *
     * Topan 16 Des 2026 (16.58 & 17.35): kontrak basis harga per RUANGAN = satu baris per rental alias per
     * ruangan (per job), qty 1, harga = jumlah rental yang aliasnya sama di ruangan itu. Basis per rental
     * tetap satu baris per rental. Invoice unit hilang tetap per unit karena yang ditagih unitnya.
     *
     * `item_label` = nama rental untuk dokumen (MasterRental::printLabel): alias di basis ruangan, nama asli
     * di basis rental.
     *
     * @return Collection<int, array{detail: InvoiceRentalDetail, is_room: bool, item_label: string, room_name: ?string, quantity: float, unit_price: float, total_price: float}>
     */
    public function billingLines(): Collection
    {
        $details = $this->invoiceRentalDetails;
        $isRoomBasis = $this->priceBasis() === 'room';
        $contractRentals = $isRoomBasis && $details->isNotEmpty()
            ? $this->resolvedContract()->contractRentals()->with('room:id,room_name')->get()
            : collect();
        $normalize = fn ($value) => mb_strtolower(trim((string) $value));
        $roomNameOf = fn ($detail) => $detail->room_name ?: ($detail->jobSchedule->room->room_name ?? null);
        $labelOf = function ($detail) use ($isRoomBasis, $contractRentals, $normalize, $roomNameOf) {
            $originalName = $detail->rental_name ?? $detail->masterRental?->rental_name;
            if (! $isRoomBasis) {
                return $originalName ?: '-';
            }

            // Alias dari rental kontrak yang sama, diutamakan ruangan yang sama.
            $candidates = $contractRentals->filter(fn ($rental) => (int) $rental->master_rental_id === (int) $detail->master_rental_id
                && filled($rental->rental_alias));
            $roomName = $normalize($roomNameOf($detail));
            $match = $candidates->first(fn ($rental) => $roomName !== '' && $normalize($rental->room?->room_name) === $roomName)
                ?? $candidates->first();

            return \App\Models\MasterRental::printLabel(
                $match?->rental_alias,
                $originalName,
                $detail->masterRental?->rental_code,
                'room',
                // Habitat 9 Des 2026 15.18 (MARS-INV/26-12/0001): alias kontrak kosong -> alias master.
                $detail->masterRental?->alias,
            );
        };
        $line = fn ($detail, bool $isRoom, $quantity, $unitPrice, $totalPrice, $discount = null) => [
            'detail' => $detail,
            'is_room' => $isRoom,
            'item_label' => $labelOf($detail),
            'room_name' => $roomNameOf($detail),
            'quantity' => (float) $quantity,
            'unit_price' => (float) $unitPrice,
            'total_price' => (float) $totalPrice,
            // Topan 18 Des 2026: diskon per baris dari tab Rental (dipakai Tax File Export).
            'discount' => (float) ($discount ?? $detail->discount_amount ?? 0),
        ];

        if ($details->isEmpty() || ! $isRoomBasis
            || \App\Models\LostUnitReport::whereIn('report_number', $details->pluck('job_no')->filter()->unique())->exists()) {
            return $details->toBase()->map(fn ($detail) => $line($detail, false, $detail->quantity, $detail->unit_price, $detail->total_price));
        }

        $used = [];

        return $details->toBase()
            ->groupBy(function ($detail) use ($roomNameOf, $labelOf, $normalize, $contractRentals, &$used) {
                $roomName = $normalize($roomNameOf($detail));
                if ($roomName === '') {
                    return 'detail-'.$detail->id;
                }

                // Baris invoice hanya menyimpan NAMA ruangan. Bila kontrak punya ruangan senama (Lobby lt 1
                // & lt 2), tiap baris dipasangkan ke rental kontraknya supaya dua ruangan itu tidak menyatu.
                $sameName = $contractRentals->filter(fn ($rental) => $normalize($rental->room?->room_name) === $roomName);
                $room = $roomName;
                if ($sameName->pluck('room_id')->unique()->count() > 1) {
                    $jobKey = $detail->job_no.'|'.$detail->building_name;
                    $match = $sameName->first(fn ($rental) => (int) $rental->master_rental_id === (int) $detail->master_rental_id
                        && ! isset($used[$jobKey][$rental->id]));
                    if ($match) {
                        $used[$jobKey][$match->id] = true;
                        $room = $match->room_id;
                    }
                }

                return implode('|', [$detail->job_no, $detail->building_name, $room, $normalize($labelOf($detail))]);
            })
            ->map(function ($rows) use ($line) {
                $total = $rows->sum(fn ($detail) => (float) $detail->total_price);

                return $line($rows->first(), true, $rows->sum('quantity') > 0 ? 1 : 0, $total, $total, $rows->sum(fn ($detail) => (float) ($detail->discount_amount ?? 0)));
            })
            ->values();
    }

    public function resolvedInvoiceBranch(): ?\App\Models\Branch
    {
        $contract = $this->resolvedContract();

        if (! $contract) {
            return null;
        }

        if ($contract->relationLoaded('branch')) {
            return $contract->branch;
        }

        return $contract->branch()->with('invoiceAuthorizedByUser')->first();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function invoiceDetails()
    {
        return $this->hasMany(InvoiceDetail::class);
    }

    public function invoiceRentalDetails()
    {
        return $this->hasMany(InvoiceRentalDetail::class);
    }

    public function invoiceActivities()
    {
        return $this->hasMany(InvoiceActivity::class);
    }

    public function invoiceFiles()
    {
        return $this->hasMany(InvoiceFile::class);
    }

    public function invoiceFollowUps()
    {
        return $this->hasMany(InvoiceFollowUp::class);
    }

    /** Accurate Online push status (outbox row), if this invoice was queued. */
    public function accurateSync()
    {
        return $this->hasOne(AccurateInvoiceSync::class);
    }

    public function bankReceipts()
    {
        return $this->hasMany(BankReceipt::class, 'invoice_reference', 'invoice_number');
    }

    public function logActivity(string $type, string $notes, ?int $userId = null): InvoiceActivity
    {
        if (! Schema::hasTable('invoice_activities')) {
            return new InvoiceActivity([
                'invoice_id' => $this->id,
                'activity_type' => $type,
                'notes' => $notes,
                'created_by' => \App\Models\Invoice::resolveActivityUserId([$userId, auth()->id(), $this->updated_by, $this->created_by]),
            ]);
        }

        return $this->invoiceActivities()->create([
            'activity_type' => $type,
            'notes' => $notes,
            'created_by' => \App\Models\Invoice::resolveActivityUserId([$userId, auth()->id(), $this->updated_by, $this->created_by]),
        ]);
    }

    public function getActivityTimelineAttribute(): Collection
    {
        $this->loadMissing([
            'creator',
            'invoiceActivities.creator',
            'invoiceFollowUps.creator',
            'invoiceFollowUps.updater',
            'bankReceipts.creator',
        ]);

        $timeline = collect();

        $hasCreatedActivity = $this->invoiceActivities->contains('activity_type', 'created');

        if (! $hasCreatedActivity) {
            $timeline->push([
                'source' => 'invoice',
                'type' => 'created',
                'title' => 'Invoice Created',
                'notes' => 'Invoice record created',
                'status' => $this->invoice_status,
                'icon' => 'fas fa-file-invoice',
                'color' => 'primary',
                'performed_by' => $this->creator->name ?? 'System',
                'occurred_at' => $this->created_at,
            ]);
        }

        foreach ($this->invoiceActivities as $activity) {
            $timeline->push([
                'source' => 'activity',
                'type' => $activity->activity_type,
                'title' => $activity->activity_type_label,
                'notes' => $activity->notes,
                'status' => null,
                'icon' => $this->timelineIconForActivity($activity->activity_type),
                'color' => $this->timelineColorForActivity($activity->activity_type),
                'performed_by' => $activity->creator->name ?? 'System',
                'occurred_at' => $activity->created_at,
            ]);
        }

        // Catatan #30: feedback dari Master Option; dimuat hanya bila ada yang terisi.
        $withFeedback = $this->invoiceFollowUps->filter(fn ($followUp) => ! empty($followUp->feedback_option_id));
        if ($withFeedback->isNotEmpty()) {
            $withFeedback->load('feedbackOption');
        }

        foreach ($this->invoiceFollowUps as $followUp) {
            $isFormFollowUp = $followUp->isInvoiceFollowUpForm();
            $timeline->push([
                'source' => 'follow_up',
                'type' => $followUp->follow_up_type ?: 'invoice_follow_up',
                'title' => $isFormFollowUp ? 'Invoice Follow Up' : 'Follow Up - '.$followUp->follow_up_type_label,
                'notes' => $isFormFollowUp ? $followUp->timelineNotes() : $followUp->notes,
                'status' => $isFormFollowUp ? null : $followUp->status,
                'icon' => $this->timelineIconForFollowUp($followUp->follow_up_type),
                'color' => 'primary',
                'performed_by' => $followUp->creator->name ?? 'System',
                'occurred_at' => $followUp->created_at,
            ]);

            if ($followUp->updated_by && $followUp->updated_at && $followUp->updated_at->gt($followUp->created_at)) {
                $timeline->push([
                    'source' => 'follow_up',
                    'type' => 'updated',
                    'title' => 'Follow Up Updated',
                    'notes' => $followUp->notes,
                    'status' => $followUp->status,
                    'icon' => 'fas fa-edit',
                    'color' => 'secondary',
                    'performed_by' => $followUp->updater->name ?? 'System',
                    'occurred_at' => $followUp->updated_at,
                ]);
            }
        }

        foreach ($this->bankReceipts as $receipt) {
            $timeline->push([
                'source' => 'receipt',
                'type' => 'paid',
                'title' => 'Payment Receipt',
                'notes' => trim(($receipt->receipt_number ? "Receipt: {$receipt->receipt_number}. " : '').($receipt->notes ?? '')),
                'status' => $receipt->status,
                'icon' => 'fas fa-receipt',
                'color' => $receipt->status === 'verified' ? 'success' : 'info',
                'performed_by' => $receipt->creator->name ?? 'System',
                'occurred_at' => $receipt->payment_date ?? $receipt->created_at,
            ]);
        }

        return $timeline
            ->filter(fn ($item) => $item['occurred_at'])
            ->sortByDesc('occurred_at')
            ->values();
    }

    private function timelineIconForActivity(?string $type): string
    {
        return [
            'created' => 'fas fa-file-invoice',
            'sent' => 'fas fa-paper-plane',
            'viewed' => 'fas fa-eye',
            'paid' => 'fas fa-check-circle',
            'overdue' => 'fas fa-exclamation-triangle',
            'updated' => 'fas fa-edit',
            'cancelled' => 'fas fa-ban',
        ][$type] ?? 'fas fa-history';
    }

    private function timelineColorForActivity(?string $type): string
    {
        return [
            'created' => 'primary',
            'sent' => 'info',
            'viewed' => 'secondary',
            'paid' => 'success',
            'overdue' => 'danger',
            'updated' => 'warning',
            'cancelled' => 'danger',
        ][$type] ?? 'secondary';
    }

    private function timelineIconForFollowUp(?string $type): string
    {
        return [
            'email' => 'fas fa-envelope',
            'phone' => 'fas fa-phone',
            'visit' => 'fas fa-user-friends',
            'letter' => 'fas fa-file-alt',
        ][$type] ?? 'fas fa-comment-dots';
    }

    public function billingGroup()
    {
        return $this->belongsTo(BillingGroup::class);
    }

    public function taxSetting()
    {
        return $this->belongsTo(TaxSetting::class);
    }

    public function jobSchedules()
    {
        return $this->hasMany(JobSchedule::class, 'contract_number', 'contract_number');
    }

    // Scopes
    public function scopeDraft($query)
    {
        return $query->where('invoice_status', 'draft');
    }

    public function scopeSent($query)
    {
        return $query->where('invoice_status', 'sent');
    }

    public function scopePaid($query)
    {
        return $query->where('invoice_status', 'paid');
    }

    public function scopeOverdue($query)
    {
        return $query->where('invoice_status', 'overdue');
    }

    public function scopeCancelled($query)
    {
        return $query->where('invoice_status', 'cancelled');
    }

    public function scopeByCustomer($query, $customerId)
    {
        return $query->where('customer_id', $customerId);
    }

    public function scopeByContract($query, $contractId)
    {
        return $query->where('contract_id', $contractId);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('invoice_date', [$startDate, $endDate]);
    }

    public function scopeOverdueInvoices($query)
    {
        return $query->where('due_date', '<', now()->toDateString())
            ->whereIn('status', ['sent', 'draft']);
    }

    // Accessors & Mutators
    public function getFormattedSubtotalAttribute()
    {
        return currency_symbol().' '.number_format($this->subtotal, 0, ',', '.');
    }

    public function getFormattedTaxAmountAttribute()
    {
        return currency_symbol().' '.number_format($this->tax_amount, 0, ',', '.');
    }

    public function getFormattedTotalAmountAttribute()
    {
        return currency_symbol().' '.number_format($this->total_amount, 0, ',', '.');
    }

    public function getTotalInvoiceAttribute($value)
    {
        return $value ?? $this->grand_total ?? $this->total_amount ?? 0;
    }

    public function setTotalInvoiceAttribute($value): void
    {
        $this->attributes['total_amount'] = $value;
        $this->attributes['grand_total'] = $value;
    }

    public function getStatusBadgeAttribute()
    {
        $badges = [
            'draft' => 'bg-gray-100 text-gray-800',
            'sent' => 'bg-blue-100 text-blue-800',
            'paid' => 'bg-green-100 text-green-800',
            'overdue' => 'bg-red-100 text-red-800',
            'cancelled' => 'bg-yellow-100 text-yellow-800',
        ];

        return $badges[$this->invoice_status] ?? 'bg-gray-100 text-gray-800';
    }

    public function getStatusLabelAttribute()
    {
        $labels = [
            'draft' => 'Draft',
            'sent' => 'Sent',
            'paid' => 'Paid',
            'overdue' => 'Overdue',
            'cancelled' => 'Cancelled',
        ];

        return $labels[$this->invoice_status] ?? ucfirst($this->invoice_status);
    }

    public function getKirimLabelAttribute()
    {
        $labels = [
            'hard_copy' => 'Hard Copy',
            'soft_copy' => 'Soft Copy',
            'both' => 'Both',
            'manual' => 'Manual',
        ];

        return $labels[$this->kirim] ?? ucfirst($this->kirim ?? '-');
    }

    public function getIsOverdueAttribute()
    {
        return $this->due_date < now()->toDateString() && ! in_array($this->invoice_status, ['paid', 'cancelled']);
    }

    public function getDaysOverdueAttribute()
    {
        if (! $this->is_overdue) {
            return 0;
        }

        return now()->diffInDays($this->due_date);
    }

    public function getFormattedInvoiceDateAttribute()
    {
        return $this->invoice_date ? $this->invoice_date->format('d M Y') : '-';
    }

    /**
     * UAT 24 Nov 2026: snapshot identitas customer di invoice (Bill To, NIK, NPWP, alamat
     * pajak) supaya tidak ikut berubah bila master Customer Tax diganti di tengah penagihan.
     * Urutan sumber sama dengan yang dulu dibaca langsung saat cetak: billing group, lalu
     * customer tax pertama, lalu kolom customer.
     *
     * @param  bool  $overwrite  false = hanya isi yang kosong (saat dibuat); true = Reload Tax.
     * @param  array<string>|null  $only  batasi kolom yang distempel
     */
    public function stampIdentitySnapshot(bool $overwrite, ?array $only = null): void
    {
        try {
            $customer = $this->customer;
            if (! $customer) {
                return;
            }

            $group = $this->billingGroup;
            $tax = \Illuminate\Support\Facades\Schema::hasTable('customer_tax_settings')
                ? $customer->customerTaxSettings()->orderBy('id')->first()
                : null;

            $nikOnly = $group && $group->usesNikOnly();
            $values = [
                'bill_to_name' => $customer->name,
                'nik_number' => ($group->nik ?? null) ?: $customer->nik,
                'npwp_number' => $nikOnly ? null : ($group?->tax_identity_number ?: (($tax->tax_number ?? null) ?: $customer->npwp)),
                'tax_address' => $group?->tax_identity_address ?: (($tax->tax_address ?? null) ?: $customer->npwp_address),
            ];

            foreach ($values as $column => $value) {
                if (($only !== null && ! in_array($column, $only, true)) || ! self::hasIdentityColumn($column) || $value === null || $value === '') {
                    continue;
                }
                if ($overwrite || blank($this->getAttribute($column))) {
                    $this->setAttribute($column, $value);
                }
            }
        } catch (\Throwable $e) {
            // Snapshot must never block creating an invoice.
            \Illuminate\Support\Facades\Log::warning('Invoice identity snapshot skipped: '.$e->getMessage());
        }
    }

    private static function hasIdentityColumn(string $column): bool
    {
        $columns = once(fn () => \Illuminate\Support\Facades\Schema::getColumnListing('invoices'));

        return in_array($column, $columns, true);
    }

    /**
     * UAT 24 Nov 2026: posisi invoice di periode kontrak untuk printout ("Period: 5 dari 10
     * (range 1 November 2026 - 30 November 2026)") dan detail invoice.
     *
     * @return array{seq: int, total: int, start: ?\Illuminate\Support\Carbon, end: ?\Illuminate\Support\Carbon}|null
     */
    public function periodSummary(): ?array
    {
        $contract = $this->contract ?: $this->contractById;
        if (! $contract || ! $this->period_invoice) {
            return null;
        }

        try {
            $periods = collect($this->periodGenerator()->getRentalPeriodsForContract($contract->id, false))->values();
        } catch (\Throwable) {
            return null;
        }

        $index = $periods->search(fn ($period) => ($period['rental_period'] ?? null) === $this->period_invoice);
        if ($index === false) {
            return null;
        }

        $period = $periods[$index];

        return [
            'seq' => $index + 1,
            'total' => $periods->count(),
            'start' => ! empty($period['period_start']) ? \Illuminate\Support\Carbon::parse($period['period_start']) : null,
            'end' => ! empty($period['period_end']) ? \Illuminate\Support\Carbon::parse($period['period_end']) : null,
        ];
    }

    /**
     * Catatan #9: periode tampil khusus invoice ini (Invoice Range = Monthly Range / Input Manual).
     * Monthly mengikuti Invoice Date saat ini (1 s.d. akhir bulan), Manual memakai isian user.
     * Hanya untuk tampilan/printout; nilai sewa yang ditagih tidak berubah.
     *
     * @return array{start: \Illuminate\Support\Carbon, end: \Illuminate\Support\Carbon}|null
     */
    public function periodOverrideRange(): ?array
    {
        $mode = $this->invoice_range_mode;

        if ($mode === self::RANGE_MODE_MONTHLY) {
            $base = $this->invoice_date ?: $this->period_start_override;
            if (! $base) {
                return null;
            }
            $base = \Illuminate\Support\Carbon::parse($base);

            return ['start' => $base->copy()->startOfMonth(), 'end' => $base->copy()->endOfMonth()->startOfDay()];
        }

        $anchoredModes = [self::RANGE_MODE_MANUAL, self::RANGE_MODE_FIRST_SERVICE, self::RANGE_MODE_CONTRACT_DATE];
        if (in_array($mode, $anchoredModes, true) && $this->period_start_override && $this->period_end_override) {
            return [
                'start' => \Illuminate\Support\Carbon::parse($this->period_start_override),
                'end' => \Illuminate\Support\Carbon::parse($this->period_end_override),
            ];
        }

        return null;
    }

    /**
     * Habitat 8 Des 2026 (MDN-INV/26-12/0004): periode yang dimulai tiap tanggal $day, mis. first
     * service 3 Nov -> 3 Des s.d. 2 Jan. Dimulai pada tanggal $day yang paling dekat dengan $from
     * (tanggal dipotong ke akhir bulan bila bulan itu lebih pendek), panjang $months bulan.
     *
     * @return array{start: \Illuminate\Support\Carbon, end: \Illuminate\Support\Carbon}
     */
    public static function anchoredPeriod(\Illuminate\Support\Carbon $from, int $day, int $months = 1): array
    {
        $on = fn ($month) => $month->copy()->day(min($day, $month->daysInMonth));
        $from = $from->copy()->startOfDay();
        $month = $from->copy()->startOfMonth();
        $start = collect([$on($month->copy()->subMonthNoOverflow()), $on($month), $on($month->copy()->addMonthNoOverflow())])
            ->sortBy(fn ($candidate) => abs($from->diffInDays($candidate, false)) * 2 - ($candidate->gte($from) ? 1 : 0))
            ->first();

        return ['start' => $start, 'end' => $on($start->copy()->startOfMonth()->addMonthsNoOverflow(max(1, $months)))->subDay()];
    }

    /**
     * Periode berjangkar tanggal $day untuk invoice ini: dimulai dari awal periode kontraknya
     * (panjang ikut periode kontrak), tanpa periode kontrak dari awal bulan Invoice Date.
     */
    public function anchoredPeriodForDay(int $day): array
    {
        $summary = $this->periodSummary();
        if ($summary && $summary['start'] && $summary['end']) {
            $months = (int) round($summary['start']->copy()->startOfDay()->diffInMonths($summary['end']->copy()->startOfDay()->addDay()));

            return self::anchoredPeriod($summary['start'], $day, $months);
        }

        return self::anchoredPeriod(\Illuminate\Support\Carbon::parse($this->invoice_date ?? now())->startOfMonth(), $day);
    }

    /** "5 dari 10 (range 1 November 2026 - 30 November 2026)"; fallback period_invoice mentah. */
    public function periodRangeText(): string
    {
        $override = $this->periodOverrideRange();
        $summary = $this->periodSummary();

        if ($override) {
            $rangeText = $override['start']->format('j F Y').' - '.$override['end']->format('j F Y');

            return $summary
                ? $summary['seq'].' dari '.$summary['total'].' (range '.$rangeText.')'
                : 'range '.$rangeText;
        }

        if (! $summary) {
            return trim((string) $this->period_invoice) ?: '-';
        }

        $range = $summary['start'] && $summary['end']
            ? ' (range '.$summary['start']->format('j F Y').' - '.$summary['end']->format('j F Y').')'
            : '';

        return $summary['seq'].' dari '.$summary['total'].$range;
    }

    /** Status yang tidak perlu di-follow up penagihannya (catatan #31). */
    public const FOLLOW_UP_EXCLUDED_STATUSES = [self::STATUS_DRAFT, self::STATUS_PAID, self::STATUS_CANCELLED];

    /**
     * Catatan #31: invoice OUTSTANDING untuk menu Invoice - Follow Up = status bukan
     * draft/paid/cancelled dan sisa tagihan > 0. Sisa = kolom outstanding (dijaga setiap hitung
     * ulang / pembayaran, sama dengan BankReceiptService); bila kosong, grand_total - total_paid.
     * Draft tidak ikut: belum terbit/terkirim ke customer, jadi belum ada yang ditagih.
     */
    public function scopeOutstandingForFollowUp($query)
    {
        return $query->whereNotIn('invoice_status', self::FOLLOW_UP_EXCLUDED_STATUSES)
            ->whereRaw('COALESCE(outstanding, COALESCE(grand_total, 0) - COALESCE(total_paid, 0)) > 0');
    }

    public function getRemainingForFollowUpAttribute(): float
    {
        if ($this->outstanding !== null) {
            return (float) $this->outstanding;
        }

        return max((float) ($this->grand_total ?? 0) - (float) ($this->total_paid ?? 0), 0);
    }

    /**
     * Catatan #31 (aturan klien): umur invoice dihitung dari "Diterima Pada" (invoices.pada)
     * bila terisi, selain itu dari Invoice Date.
     */
    public function agingStartDate(): ?\Illuminate\Support\Carbon
    {
        $start = $this->pada ?: $this->invoice_date;

        return $start ? \Illuminate\Support\Carbon::parse($start)->startOfDay() : null;
    }

    /**
     * Umur invoice dari agingStartDate() s.d. hari ini: hari, minggu (hari/7 dibulatkan ke bawah),
     * bulan dan tahun kalender penuh. Contoh "45 hari / 6 minggu / 1 bulan / 0 tahun".
     *
     * @return array{start: ?\Illuminate\Support\Carbon, today: \Illuminate\Support\Carbon, source: ?string, days: int, weeks: int, months: int, years: int, text: string}
     */
    public function agingSummary($today = null): array
    {
        $today = ($today ? \Illuminate\Support\Carbon::parse($today) : \Illuminate\Support\Carbon::today())->startOfDay();
        $start = $this->agingStartDate();

        if (! $start || $start->gt($today)) {
            $days = $weeks = $months = $years = 0;
        } else {
            $days = (int) $start->diffInDays($today);
            $weeks = intdiv($days, 7);
            $months = (int) $start->diffInMonths($today);
            $years = (int) $start->diffInYears($today);
        }

        return [
            'start' => $start,
            'today' => $today,
            'source' => $start ? ($this->pada ? 'Diterima Pada' : 'Invoice Date') : null,
            'days' => $days,
            'weeks' => $weeks,
            'months' => $months,
            'years' => $years,
            'text' => "{$days} hari / {$weeks} minggu / {$months} bulan / {$years} tahun",
        ];
    }

    public function getFormattedInvoiceDateWithMonthAttribute()
    {
        return $this->invoice_date ? $this->invoice_date->format('d M Y') : '-';
    }

    public function getFormattedDueDateAttribute()
    {
        return $this->due_date ? $this->due_date->format('d M Y') : '-';
    }

    public function getFormattedDueDateWithMonthAttribute()
    {
        return $this->due_date ? $this->due_date->format('d M Y') : '-';
    }

    /**
     * Rule 43: an invoice may not be cancelled while a faktur pajak is live at DJP.
     *
     * This used to key off `faktur_pajak`, which holds the name of the file someone
     * attached on the FILE(S) tab — so an invoice was locked merely because a file
     * had been uploaded, while an invoice with a genuinely issued faktur stayed
     * cancellable. The CoreTax number is the real record, so that is what locks it.
     */
    public function canCancel()
    {
        return ! $this->hasValidCoreTaxFaktur();
    }

    /**
     * Habitat 9 Des 2026 15.25: invoice yang sudah dibayar (lunas atau sebagian, termasuk
     * pelunasan yang ditarik dari Accurate) tak boleh dibatalkan FP-nya atau di-unapprove.
     */
    public function hasPayment(): bool
    {
        return $this->invoice_status === self::STATUS_PAID || (float) ($this->total_paid ?? 0) > 0;
    }

    /** Alasan tombol Unapprove (Approved -> Draft) dikunci; null = boleh. Habitat 9 Des 2026 15.35. */
    public function unapproveBlockReason(): ?string
    {
        if ($this->invoice_status !== self::STATUS_APPROVED) {
            return 'Hanya invoice berstatus Approved yang bisa di-unapprove.';
        }
        if ($this->hasValidCoreTaxFaktur()) {
            return 'Batalkan Faktur Pajak (Cancel FP) terlebih dahulu.';
        }
        if ($this->hasPayment()) {
            return 'Invoice sudah ada pembayaran.';
        }

        return null;
    }

    /**
     * True once CoreTax has issued a faktur pajak for this invoice and has not
     * revoked it. Set by the CoreTax CSV import, never by hand.
     */
    public function hasValidCoreTaxFaktur(): bool
    {
        return filled($this->coretax_faktur_number)
            && strtoupper((string) $this->coretax_status) === self::CORETAX_STATUS_APPROVED;
    }

    /**
     * Revoke the faktur pajak issued by CoreTax. The invoice drops back to
     * approved so it can be exported to CoreTax again for a fresh number, and
     * its documents lock until that arrives.
     */
    public function cancelCoreTaxFaktur(): void
    {
        $this->deleteArchivedFakturPajakFile();

        $this->update([
            'coretax_status' => self::CORETAX_STATUS_CANCELLED,
            'faktur_pajak_status' => 'cancelled',
            'invoice_status' => $this->invoice_status === self::STATUS_TAX_APPROVED
                ? self::STATUS_APPROVED
                : $this->invoice_status,
        ]);
    }

    /**
     * The faktur pajak PDF that CoreTaxFakturPdfImportService::archiveOnInvoice()
     * copies onto this invoice's FILE(S) tab is only valid for as long as the
     * faktur itself is — once cancelled here, a re-export gets a brand new
     * number, so the stale copy must go rather than sit in FILE(S)/the BA
     * bundle looking like a still-valid document.
     */
    private function deleteArchivedFakturPajakFile(): void
    {
        if (blank($this->coretax_faktur_number)) {
            return;
        }

        $marker = 'Faktur Pajak '.$this->coretax_faktur_number;

        $this->invoiceFiles()
            ->where('description', 'like', '%'.$marker.'%')
            ->get()
            ->each(function (InvoiceFile $file) {
                if ($file->file_path && file_exists(public_path($file->file_path))) {
                    @unlink(public_path($file->file_path));
                }

                $file->delete();
            });
    }

    /**
     * Apply a faktur pajak CoreTax issued for this invoice: stamp the number,
     * promote approved -> tax_approved, and log the activity. Shared by both
     * the CSV/XLSX result import and the individual PDF import so the two
     * paths cannot silently diverge in what counts as "issued".
     *
     * A cancelled invoice is left untouched — a faktur that arrives after the
     * invoice was already cancelled here should not resurrect it.
     *
     * @return array{applied: bool, promoted: bool, note: string}
     */
    public function applyCoreTaxFaktur(string $fakturNumber, ?Carbon $fakturDate, string $status, string $source): array
    {
        if ($this->invoice_status === self::STATUS_CANCELLED) {
            return [
                'applied' => false,
                'promoted' => false,
                'note' => 'Invoice sudah dibatalkan, tidak diubah.',
            ];
        }

        $promoted = $this->invoice_status === self::STATUS_APPROVED;

        $this->update(array_merge([
            'coretax_faktur_number' => $fakturNumber,
            'coretax_faktur_date' => $fakturDate,
            'coretax_status' => $status,
        ], $promoted ? ['invoice_status' => self::STATUS_TAX_APPROVED] : []));

        $note = $promoted
            ? 'Faktur Pajak '.$fakturNumber.' diterima dari CoreTax; invoice terbit (Tax Approved).'
            : 'Faktur Pajak '.$fakturNumber.' diterima dari CoreTax; status invoice tetap '.$this->invoice_status.'.';

        $this->invoiceActivities()->create([
            'activity_type' => 'updated',
            'notes' => $note.' Sumber: '.$source.'.',
            'created_by' => auth()->id(),
        ]);

        // PPN invoices go to Accurate only once their faktur exists; a later
        // replacement faktur re-sends (updates) the same Accurate invoice.
        try {
            app(\App\Services\Accurate\AccurateInvoiceSyncService::class)->enqueue($this, auth()->id());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Accurate queue after faktur failed', ['invoice_id' => $this->id, 'error' => $e->getMessage()]);
        }

        return ['applied' => true, 'promoted' => $promoted, 'note' => $note];
    }

    /**
     * Invoices that carry PPN must wait for their faktur pajak before any
     * document leaves the building. Invoices with no PPN never get one, so they
     * are exempt — otherwise they could never be printed at all.
     *
     * The `tax_obligation` flag alone is not trustworthy: on QA, 49 of the 55
     * invoices that actually bill PPN have it switched off. The tax actually
     * charged is the reliable signal, so either one is enough to require a faktur.
     */
    public function requiresFakturPajak(): bool
    {
        // Fakturnya sudah dibuat di invoice DP; invoice CI tidak diexport pajak (Pak Hengky 24 Des 2026).
        return ! $this->isDpServiceInvoice() && ((bool) $this->tax_obligation || (float) $this->tax_amount > 0);
    }

    /**
     * Raised by the system rather than typed in by someone.
     *
     * created_by still holds whoever was authenticated when the record was
     * written - for an automatic invoice that is the technician who closed the
     * job, not its author - so it must not be shown as the creator here.
     */
    public function isAutoGenerated(): bool
    {
        return ($this->creation_source ?? 'auto') !== 'manual';
    }

    public function canPrintDocuments(): bool
    {
        return ! $this->requiresFakturPajak()
            || $this->hasValidCoreTaxFaktur()
            || $this->wasTaxApprovedBeforeCoreTax();
    }

    /**
     * Invoices cleared by the old manual TAX APPROVE button carry no CoreTax
     * number and never will: that button is gone, and the CoreTax import is now
     * the only thing that sets this status — always writing the number with it.
     * So this combination can only be pre-CoreTax data, and blocking it would
     * strand documents that printed fine before.
     */
    private function wasTaxApprovedBeforeCoreTax(): bool
    {
        return $this->invoice_status === self::STATUS_TAX_APPROVED
            && blank($this->coretax_faktur_number);
    }

    public function documentBlockReason(): ?string
    {
        if ($this->canPrintDocuments()) {
            return null;
        }

        return filled($this->coretax_faktur_number)
            ? 'Faktur Pajak invoice ini sudah dibatalkan di CoreTax.'
            : 'Invoice ini belum punya Faktur Pajak dari CoreTax.';
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($invoice) {
            $invoice->created_by = auth()->id();

            // UAT 24 Nov 2026: identitas pajak customer distempel saat invoice terbit.
            $invoice->stampIdentitySnapshot(false);

            // Auto-generate invoice_number if not provided
            if (empty($invoice->invoice_number)) {
                $contractId = null;

                if (! empty($invoice->contract_number)) {
                    $contractId = Contract::where('contract_number', $invoice->contract_number)->value('id');
                }

                $invoice->invoice_number = app(DocumentNumberService::class)->generateInvoiceNumber(
                    $invoice->billingGroup,
                    $contractId,
                    auth()->user()?->branch_id
                );
            }
        });

        static::saving(function ($invoice) {
            // Ensure grand_total and total_amount are in sync
            if ($invoice->total_amount > 0 && ($invoice->grand_total === null || $invoice->grand_total == 0)) {
                $invoice->grand_total = $invoice->total_amount;
            } elseif ($invoice->grand_total > 0 && ($invoice->total_amount === null || $invoice->total_amount == 0)) {
                $invoice->total_amount = $invoice->grand_total;
            }

            // Sync status columns if needed
            if ($invoice->invoice_status && ! $invoice->status) {
                $invoice->status = $invoice->invoice_status;
            } elseif ($invoice->status && ! $invoice->invoice_status) {
                $invoice->invoice_status = $invoice->status;
            }

            // Auto-detect contract number if missing - Fixed to check current contract_number
            if ((! $invoice->contract_number || trim($invoice->contract_number) === '')) {
                // No change needed if we don't have a way to find it,
                // but at least we don't check for non-existent contract_id column
            }
        });

        static::updating(function ($invoice) {
            $invoice->updated_by = auth()->id();
        });
    }
}
