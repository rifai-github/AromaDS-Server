@extends('layouts.app')

@section('title', 'Invoice Detail')
@section('breadcrumb', 'Home / Finance / Invoice / Detail')

@section('content')
<!-- Temporary Bootstrap Fix: Project is Tailwind, but this view is Bootstrap -->
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
    /* Contract-style Layout Modifications */
    .invoice-layout-fix {
        display: flex !important;
        flex-wrap: wrap !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    .invoice-card {
        height: 100% !important;
        border: 1px solid #dee2e6 !important;
        border-radius: 8px !important;
        box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075) !important;
        background: #fff;
    }
    .invoice-card-header {
        background-color: #6c757d !important;
        color: white !important;
        padding: 1rem 1.5rem !important;
        border-bottom: 1px solid rgba(0, 0, 0, 0.125) !important;
        border-radius: 8px 8px 0 0 !important;
    }
    .invoice-card-body {
        padding: 1.5rem !important;
    }
    .invoice-field {
        margin-bottom: 1rem !important;
        display: flex !important;
        align-items: center !important;
        border-bottom: 1px dashed #eee; /* Added for better readability in invoice */
        padding-bottom: 0.5rem;
    }
    .invoice-field:last-child {
        border-bottom: none;
        margin-bottom: 0 !important;
    }
    .invoice-field-label {
        flex: 0 0 40% !important;
        font-weight: bold !important;
        color: #495057 !important;
        font-size: 0.9rem;
    }
    .invoice-field-value {
        flex: 0 0 60% !important;
        color: #6c757d !important;
        font-weight: 500;
    }

    /* Tab Navigation - Matching Contract Detail */
    .nav-tabs {
        border-bottom: 2px solid #1e3a8a !important;
        margin: 0 !important;
        display: flex !important;
        flex-direction: row !important;
    }
    .nav-tabs .nav-item {
        margin-bottom: -2px !important;
        flex: 1 !important; /* Make tabs distribute evenly */
    }
    .nav-tabs .nav-link {
        border: none !important;
        border-radius: 0 !important;
        transition: all 0.3s ease !important;
        padding: 12px 20px !important;
        width: 100% !important; /* Full width of flex item */
        text-align: center !important;
        color: #64748b;
        font-weight: 600;
    }
    .nav-tabs .nav-link:hover {
        background-color: #f8f9fa !important;
        color: #1e3a8a !important;
    }
    .nav-tabs .nav-link.active {
        background-color: white !important;
        border-bottom: 3px solid #1e3a8a !important;
        color: #1e3a8a !important;
        font-weight: bold !important;
    }

    /* Table Styles - Matching Contract Detail (Light Headers) */
    .table thead th {
        background-color: #f8f9fa !important;
        color: #495057 !important;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.8rem;
        letter-spacing: 0.05em;
        border-bottom: 2px solid #dee2e6 !important;
        border-top: none !important;
        padding: 12px 15px;
        white-space: nowrap;
    }
    .table tbody td {
        padding: 12px 15px;
        vertical-align: middle;
        color: #495057;
    }
    .table-hover tbody tr:hover {
        background-color: rgba(0,0,0,.02);
    }
        border-radius: 0 !important;
        padding: 12px 20px !important;
        color: #64748b !important;
        font-weight: 500 !important;
        transition: all 0.2s ease !important;
    }
    
    .nav-tabs .nav-link:hover {
        background-color: #f8f9fa !important;
        color: #1e3a8a !important;
    }
    
    .nav-tabs .nav-link.active {
        color: #1e3a8a !important;
        font-weight: 700 !important;
        border-bottom: 3px solid #1e3a8a !important;
        background-color: transparent !important;
    }

    /* Grid Layout for Basic Info */
    .info-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 1.5rem;
    }

    .info-item {
        margin-bottom: 1rem;
    }

    .info-label {
        font-size: 0.75rem;
        font-weight: 700;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.025em;
        margin-bottom: 0.25rem;
    }

    .info-value {
        font-size: 0.95rem;
        color: #1e293b;
        font-weight: 500;
    }

    /* Responsive adjustments */
    @media (max-width: 991.98px) {
        .info-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }
    
    @media (max-width: 575.98px) {
        .info-grid {
            grid-template-columns: 1fr;
        }
    }

    /* Table consistency */
    .table thead th {
        background-color: #f8fafc;
        color: #475569;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.75rem;
        letter-spacing: 0.05em;
        border-bottom: 2px solid #e2e8f0;
    }
</style>

@php
    $invoiceTaxRule = $invoice->tax_code
        ? \App\Models\FinanceTaxCode::where('code', $invoice->tax_code)->first()
        : null;
    $showDiscountSummary = (float) $invoice->discount_amount > 0;
    $showTaxSummary = (float) $invoice->tax_amount > 0 || ($invoiceTaxRule && $invoiceTaxRule->hasZeroTaxPrint());
    $taxSummaryLabel = $showTaxSummary
        ? ($invoiceTaxRule && $invoiceTaxRule->hasZeroTaxPrint() ? 'PPN (0%)' : 'PPN')
        : null;
@endphp

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <!-- Header -->
            <div class="card mb-3" style="background-color: #1e3a8a; color: white; border: none; border-radius: 10px;">
                <div class="card-header" style="background-color: #1e3a8a; border: none; padding: 1rem 1.5rem;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <a href="{{ route('finance.invoices.index') }}" class="btn btn-light btn-sm">
                                <i class="fas fa-arrow-left"></i> Back to List
                            </a>
                        </div>
                        <div>
                            <h3 class="card-title mb-0" style="color: white; font-size: 1.5rem; font-weight: bold;">
                                {{ $invoice->invoice_number }} - {{ $invoice->customer->name ?? 'N/A' }}
                            </h3>
                            <div class="text-center mt-1">
                                <span class="badge bg-light text-dark">{{ $invoice->status_text }}</span>
                                @if($invoice->isDownPaymentInvoice())
                                    <span class="badge bg-info text-dark">Invoice DP</span>
                                @elseif($invoice->isDpServiceInvoice())
                                    <span class="badge bg-secondary">Invoice CI (potong DP)</span>
                                @endif
                            </div>
                        </div>
                        <div>
                            <div class="d-flex gap-2">
                                @php
                                    $documentBlockReason = $invoice->documentBlockReason();
                                @endphp
                                <button type="button" id="btnHeaderSave" class="btn btn-info btn-sm text-white"><i class="fas fa-save me-1"></i> SAVE</button>
                                @php $dpCoveredReason = $invoice->dpCoveredBlockReason(); @endphp
                                <button type="button" id="btnHeaderReceipt" class="btn btn-info btn-sm text-white" {{ $documentBlockReason || $dpCoveredReason ? 'disabled' : '' }} title="{{ $documentBlockReason ?: $dpCoveredReason }}"><i class="fas fa-receipt me-1"></i> T. TERIMA</button>
                                @if($invoice->hasValidCoreTaxFaktur())
                                    {{-- Habitat 9 Des 2026 15.25: FP tak bisa dibatalkan bila sudah ada pembayaran. --}}
                                    <button type="button" id="btnCancelFaktur" class="btn btn-warning btn-sm" {{ $invoice->hasPayment() ? 'disabled' : '' }} title="{{ $invoice->hasPayment() ? 'Invoice sudah ada pembayaran' : '' }}"><i class="fas fa-times-circle me-1"></i> CANCEL FP</button>
                                @endif
                                <button type="button" id="btnCancelInvoice" class="btn btn-danger btn-sm" {{ $invoice->canCancel() ? '' : 'disabled' }} title="{{ $invoice->canCancel() ? '' : 'Batalkan Faktur Pajak dulu' }}">
                                    <i class="fas fa-ban me-1"></i> CANCEL
                                </button>
                                @if(($regenerationContext['can_regenerate'] ?? false) && $invoice->invoice_status === 'cancelled')
                                    <button type="button" id="btnRegenerateInvoice" class="btn btn-secondary btn-sm">
                                        <i class="fas fa-rotate-right me-1"></i> REGENERATE
                                    </button>
                                @endif
                                <button type="button" id="btnHeaderPrint" class="btn btn-primary btn-sm" {{ $documentBlockReason ? 'disabled' : '' }} title="{{ $documentBlockReason }}"><i class="fas fa-print me-1"></i> PRINT</button>
                                @if($invoice->invoice_status === 'draft')
                                    <button type="button" id="btnApprove" class="btn btn-success btn-sm"><i class="fas fa-check-circle me-1"></i> APPROVE</button>
                                @endif
                                @if($invoice->invoice_status === 'approved')
                                    @php $unapproveBlockReason = $invoice->unapproveBlockReason(); @endphp
                                    <button type="button" id="btnUnapprove" class="btn btn-outline-light btn-sm" {{ $unapproveBlockReason ? 'disabled' : '' }} title="{{ $unapproveBlockReason ?: 'Kembalikan ke Draft agar bisa diedit' }}"><i class="fas fa-undo me-1"></i> UNAPPROVE</button>
                                @endif
                                @if(! in_array($invoice->invoice_status, ['draft', 'paid', 'cancelled'], true))
                                    <button type="button" id="btnMarkPaid" class="btn btn-success btn-sm" {{ $dpCoveredReason ? 'disabled' : '' }} title="{{ $dpCoveredReason ?: 'Tandai invoice sudah dibayar (memicu komisi otomatis)' }}"><i class="fas fa-money-check-alt me-1"></i> MARK AS PAID</button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Navigation Tabs -->
            <div class="card mb-3">
                <div class="card-body p-0">
                    <ul class="nav nav-tabs" id="invoiceTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="basic-info-tab" data-bs-toggle="tab" data-bs-target="#basic-info" type="button" role="tab">
                                <i class="fas fa-info-circle me-2"></i>BASIC INFO
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="detail-tab" data-bs-toggle="tab" data-bs-target="#detail" type="button" role="tab">
                                <i class="fas fa-list me-2"></i>DETAIL
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="rental-tab" data-bs-toggle="tab" data-bs-target="#rental" type="button" role="tab">
                                <i class="fas fa-building me-2"></i>RENTAL
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="files-tab" data-bs-toggle="tab" data-bs-target="#files" type="button" role="tab">
                                <i class="fas fa-file me-2"></i>FILE(S)
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="bank-receipt-tab" data-bs-toggle="tab" data-bs-target="#bank-receipt" type="button" role="tab">
                                <i class="fas fa-receipt me-2"></i>RECEIPT
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="activities-tab" data-bs-toggle="tab" data-bs-target="#activities" type="button" role="tab">
                                <i class="fas fa-history me-2"></i>ACTIVITIES
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="other-info-tab" data-bs-toggle="tab" data-bs-target="#other-info" type="button" role="tab">
                                <i class="fas fa-ellipsis-h me-2"></i>OTHER INFO
                            </button>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
            <div class="tab-content" id="invoiceTabsContent">
                <div class="tab-pane fade show active" id="basic-info" role="tabpanel">
                    <div class="row invoice-layout-fix">
                        <!-- Invoice Information Section -->
                        <div class="col-lg-6 mb-4">
                            <div class="card invoice-card">
                                <div class="invoice-card-header">
                                    <h5 class="card-title mb-0">
                                        Invoice Information
                                    </h5>
                                </div>
                                <div class="invoice-card-body">
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Invoice Number</div>
                                        <div class="invoice-field-value copyable text-primary fw-bold" title="Click to copy">{{ $invoice->invoice_number }}</div>
                                    </div>

                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Contract Number</div>
                                        <div class="invoice-field-value">
                                            @if($invoice->contract)
                                                <a href="{{ route('marketing.contracts.show', $invoice->contract) }}" target="_blank" rel="noopener noreferrer">{{ $invoice->contract_number ?? $invoice->contract->contract_number ?? '-' }}</a>
                                            @else
                                                {{ $invoice->contract_number ?? '-' }}
                                            @endif
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Invoice Period</div>
                                        <div class="invoice-field-value" id="invoicePeriodText">{{ $invoice->periodRangeText() }}</div>
                                    </div>
                                    {{-- UAT 24 Nov 2026: dua isian - Invoice Date (tanggal terbit) dan Invoice Range
                                         (aturan tanggal). Tidak ada yang tersimpan otomatis: semua lewat tombol SAVE. --}}
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Invoice Date</div>
                                        <div class="invoice-field-value">
                                            @if($invoice->invoice_status === 'draft')
                                                <input type="date" id="invoiceDateInput" class="form-control form-control-sm" style="max-width: 200px;"
                                                       value="{{ $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '' }}"
                                                       data-saved="{{ $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '' }}">
                                                <small class="text-muted d-block">Tanggal terbit invoice. Tidak ikut berubah saat Invoice Range diganti.</small>
                                            @else
                                                <span class="fw-bold text-dark">{{ $invoice->invoice_date ? $invoice->invoice_date->format('j F Y') : '-' }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Invoice Range</div>
                                        <div class="invoice-field-value">
                                            @if($invoice->invoice_status === 'draft')
                                                {{-- Catatan #9: Invoice Range hanya untuk invoice ini (tidak menulis preferensi kontrak). --}}
                                                @php
                                                    $savedRangeMode = $invoice->invoice_range_mode ?: 'contract_period';
                                                @endphp
                                                <select id="invoiceDatePreference" class="form-select form-select-sm" style="min-width: 250px;"
                                                        data-saved="{{ $savedRangeMode }}">
                                                    <option value="contract_period" {{ $savedRangeMode === 'contract_period' ? 'selected' : '' }}>Sesuai Periode Kontrak</option>

                                                            @if(isset($dateOptions['first_service']))
                                                                <option value="first_service" data-date="{{ $dateOptions['first_service']['date'] }}" {{ $savedRangeMode === 'first_service' ? 'selected' : '' }}>
                                                                    {{ $dateOptions['first_service']['label'] }}
                                                                </option>
                                                            @endif

                                                            @if(isset($dateOptions['contract_date']))
                                                                <option value="contract_date" data-date="{{ $dateOptions['contract_date']['date'] }}" {{ $savedRangeMode === 'contract_date' ? 'selected' : '' }}>
                                                                    {{ $dateOptions['contract_date']['label'] }}
                                                                </option>
                                                            @endif

                                                            @if(isset($dateOptions['monthly']))
                                                                <option value="monthly" {{ $savedRangeMode === 'monthly' ? 'selected' : '' }}>
                                                                    {{ $dateOptions['monthly']['label'] }}
                                                                </option>
                                                            @endif

                                                            <option value="manual" {{ $savedRangeMode === 'manual' ? 'selected' : '' }}>Input Manual</option>
                                                </select>
                                                {{-- Habitat 8 Des 2026: cukup ketik tanggal mulai, mis. 9 = tgl 9 s.d. tgl 8 bulan berikutnya. --}}
                                                <div id="invoicePeriodManualFields" class="mt-2 {{ $savedRangeMode === 'manual' ? '' : 'd-none' }}">
                                                    <label for="invoicePeriodDay" class="small text-muted mb-0">Periode mulai tanggal (1-31)</label>
                                                    <input type="number" min="1" max="31" id="invoicePeriodDay" class="form-control form-control-sm" style="max-width: 120px;"
                                                           value="{{ $invoice->period_start_override ? $invoice->period_start_override->day : '' }}"
                                                           data-saved="{{ $savedRangeMode === 'manual' && $invoice->period_start_override ? $invoice->period_start_override->day : '' }}">
                                                </div>
                                                <small id="invoicePeriodPreview" class="text-muted d-block"></small>
                                                <small class="text-muted d-block">Hanya untuk invoice ini (tampilan &amp; printout). Nilai sewa tidak dihitung ulang.</small>
                                                <small id="invoiceDateUnsaved" class="text-warning d-none">Belum disimpan - tekan SAVE.</small>
                                            @else
                                                @php
                                                    $rangeRuleLabels = ['first_service' => 'First Service', 'contract_date' => 'Contract Date', 'monthly' => 'Monthly Range', 'manual' => 'Input Manual'];
                                                @endphp
                                                {{ $rangeRuleLabels[$invoice->invoice_range_mode ?? ''] ?? 'Sesuai Periode Kontrak' }}
                                            @endif
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>

                        <!-- Customer Information Section -->
                        <div class="col-lg-6 mb-4">
                            <div class="card invoice-card">
                                <div class="invoice-card-header d-flex justify-content-between align-items-center">
                                    <h5 class="card-title mb-0">
                                        Customer Information
                                    </h5>
                                    @if($invoice->invoice_status === 'draft' && empty($invoice->faktur_pajak))
                                        <button type="button" id="btnReloadTax" class="btn btn-sm btn-info" title="Reload Tax Data from Customer Master">
                                            <i class="fas fa-sync-alt me-1"></i> Reload Tax
                                        </button>
                                    @endif
                                </div>
                                <div class="invoice-card-body">
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Customer Name</div>
                                        <div class="invoice-field-value fw-bold">
                                            @if($invoice->customer)
                                                <a href="{{ route('company.customers.show', $invoice->customer) }}" target="_blank" rel="noopener noreferrer">{{ $invoice->bill_to_name ?: $invoice->customer->name }}</a>
                                            @else
                                                -
                                            @endif
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Billing Group</div>
                                        <div class="invoice-field-value text-primary fw-bold">
                                            {{ $invoice->billingGroup->billing_group_name ?? $invoice->contract->billingGroup->billing_group_name ?? '-' }}
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Billing Address</div>
                                        <div class="invoice-field-value text-secondary" style="line-height: 1.4;">{{ $invoice->billing_address ?? '-' }}</div>
                                    </div>
                                    @php
                                        // UAT 24 Nov 2026: snapshot saat invoice terbit, bukan master Customer Tax.
                                        $taxSetting = null;
                                        // Habitat 8 Des 2026: satu "Identitas Pajak" = nomor + jenisnya (NPWP/KTP/KITAS),
                                        // jenis diambil dari Tipe Pajak billing group bila nomornya cocok.
                                        $identityGroup = $invoice->billingGroup ?? $invoice->contract?->billingGroup;
                                        $digitsOf = fn ($v) => preg_replace('/\D/', '', (string) $v);
                                        $identityTypes = [];
                                        $groupNumbers = explode(',', (string) ($identityGroup->tax_number ?? ''));
                                        foreach (explode(',', (string) ($identityGroup->tax_type ?? '')) as $i => $type) {
                                            if (trim($type) !== '' && $digitsOf($groupNumbers[$i] ?? '') !== '') {
                                                $identityTypes[$digitsOf($groupNumbers[$i])] = strtoupper(trim($type));
                                            }
                                        }
                                        $taxIdentities = collect([[$invoice->npwp_number, 'NPWP'], [$invoice->nik_number, 'KTP']])
                                            ->filter(fn ($row) => filled($row[0]))
                                            ->map(fn ($row) => trim($row[0]).' ('.($identityTypes[$digitsOf($row[0])] ?? $row[1]).')')
                                            ->unique();
                                    @endphp
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Identitas Pajak</div>
                                        <div class="invoice-field-value">{!! $taxIdentities->map(fn ($v) => e($v))->implode('<br>') ?: '-' !!}</div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Tax Address</div>
                                        <div class="invoice-field-value">{{ $invoice->tax_address ?: '-' }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Financial Summary Section -->
                        <div class="col-lg-6 mb-4">
                            <div class="card invoice-card">
                                <div class="invoice-card-header">
                                    <h5 class="card-title mb-0">
                                        Financial Summary
                                    </h5>
                                </div>
                                <div class="invoice-card-body">
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Subtotal</div>
                                        <div class="invoice-field-value" id="basic-subtotal">{{ currency_symbol() }} {{ number_format($invoice->subtotal, 0, ',', '.') }}</div>
                                    </div>
                                    <div class="invoice-field" id="basic-tax-row" style="{{ $showTaxSummary ? '' : 'display:none;' }}">
                                        <div class="invoice-field-label" id="basic-tax-label">{{ $taxSummaryLabel }}</div>
                                        <div class="invoice-field-value" id="basic-tax">{{ currency_symbol() }} {{ number_format($invoice->tax_amount, 0, ',', '.') }}</div>
                                    </div>
                                    <div class="invoice-field" id="basic-discount-row" style="{{ $showDiscountSummary ? '' : 'display:none;' }}">
                                        <div class="invoice-field-label">Discount</div>
                                        <div class="invoice-field-value text-danger" id="basic-discount">{{ currency_symbol() }} {{ number_format($invoice->discount_amount, 0, ',', '.') }}</div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Total Amount</div>
                                        <div class="invoice-field-value text-primary fw-bold fs-5" id="basic-grand-total">{{ currency_symbol() }} {{ number_format($invoice->total_amount, 0, ',', '.') }}</div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Paid Amount</div>
                                        <div class="invoice-field-value text-success">{{ currency_symbol() }} {{ number_format((float) $invoice->total_paid, 0, ',', '.') }}</div>
                                    </div>
                                    @if($invoice->isDpServiceInvoice())
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Potongan DP</div>
                                            <div class="invoice-field-value">
                                                {{ currency_symbol() }} {{ number_format((float) $invoice->dp_applied, 0, ',', '.') }}
                                                @foreach($invoice->dpAllocations as $allocation)
                                                    <small class="d-block text-muted">
                                                        @if($allocation->dpInvoice)
                                                            <a href="{{ route('finance.invoices.show', $allocation->dpInvoice) }}">{{ $allocation->dpNumber() }}</a>
                                                        @else
                                                            {{ $allocation->dpNumber() }} (saldo awal Catalyst)
                                                        @endif
                                                        : {{ number_format((float) $allocation->amount, 0, ',', '.') }}
                                                    </small>
                                                @endforeach
                                            </div>
                                        </div>
                                    @elseif($invoice->isDownPaymentInvoice() && $invoice->invoice_status !== 'cancelled')
                                        @php
                                            $dpBase = max((float) $invoice->subtotal - (float) $invoice->discount_amount, 0);
                                            $dpUsed = (float) $invoice->dpUsages->sum('base_amount');
                                        @endphp
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">DP terpakai (sebelum PPN)</div>
                                            <div class="invoice-field-value">
                                                {{ currency_symbol() }} {{ number_format($dpUsed, 0, ',', '.') }}
                                                @foreach($invoice->dpUsages as $usage)
                                                    <small class="d-block text-muted">
                                                        <a href="{{ route('finance.invoices.show', $usage->ciInvoice) }}">{{ $usage->ciInvoice->invoice_number }}</a>
                                                        ({{ $usage->ciInvoice->period_invoice }}): {{ number_format((float) $usage->base_amount, 0, ',', '.') }}
                                                    </small>
                                                @endforeach
                                            </div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Sisa DP (sebelum PPN)</div>
                                            <div class="invoice-field-value fw-bold">{{ currency_symbol() }} {{ number_format(max($dpBase - $dpUsed, 0), 0, ',', '.') }}</div>
                                        </div>
                                    @endif
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Outstanding</div>
                                        @php
                                            $outstanding = $invoice->outstanding > 0 ? $invoice->outstanding : ($invoice->total_amount - $invoice->total_paid - $invoice->dp_applied);
                                            // Ensure no negative outstanding if paid > total (shouldn't happen but safe to handle)
                                            $outstanding = max(0, $outstanding);
                                        @endphp
                                        <div class="invoice-field-value text-danger fw-bold" id="basic-outstanding">{{ currency_symbol() }} {{ number_format($outstanding, 0, ',', '.') }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Status & Tax Info Section -->
                        <div class="col-lg-6 mb-4">
                            <div class="card invoice-card">
                                <div class="invoice-card-header">
                                    <h5 class="card-title mb-0">
                                        Status & Tax Info
                                    </h5>
                                </div>
                                <div class="invoice-card-body">
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Tax Exported?</div>
                                        <div class="invoice-field-value">
                                            @if($invoice->is_tax_exported)
                                                <span class="badge bg-primary rounded-pill px-3">YES</span>
                                            @else
                                                <span class="badge bg-light text-dark border rounded-pill px-3">NO</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Email Status</div>
                                        <div class="invoice-field-value">
                                            @if($invoice->is_emailed)
                                                <span class="badge bg-success rounded-pill px-3" title="Sent at {{ $invoice->emailed_at->format('d/M/Y H:i') }}">SENT</span>
                                            @else
                                                <span class="badge bg-warning text-dark rounded-pill px-3">NOT SENT</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Tax Code</div>
                                        <div class="invoice-field-value">{{ $invoice->tax_code ?? '010' }}</div>
                                    </div>
                                    <div class="invoice-field">
                                        <div class="invoice-field-label">Faktur Pajak</div>
                                        <div class="invoice-field-value">
                                            @php
                                                // The number comes from the CoreTax import; the document itself is
                                                // still uploaded by hand on the FILE(S) tab, so look it up there.
                                                $fakturPajakFile = $files->first(function ($f) use ($invoice) {
                                                    return str_contains((string) $f->description, 'Faktur Pajak')
                                                        || (filled($invoice->faktur_pajak) && $f->file_name === $invoice->faktur_pajak);
                                                });
                                            @endphp

                                            @if($invoice->coretax_faktur_number)
                                                <span class="fw-bold">{{ $invoice->coretax_faktur_number }}</span>
                                                @unless($invoice->hasValidCoreTaxFaktur())
                                                    <span class="badge bg-danger ms-2">{{ strtoupper($invoice->coretax_status ?: 'TIDAK AKTIF') }}</span>
                                                @endunless
                                                <div class="text-muted small">
                                                    {{ $invoice->coretax_faktur_date?->format('d M Y') ?? '-' }} &middot; dari CoreTax
                                                </div>
                                            @elseif($invoice->isSettledByDp())
                                                <span class="text-muted">Sudah di invoice DP</span>
                                            @else
                                                <span class="text-muted">Belum terbit</span>
                                                <div class="text-muted small">Menunggu impor hasil CoreTax di Tax File Import</div>
                                            @endif

                                            @if($fakturPajakFile)
                                                <a href="{{ $fakturPajakFile->file_url }}" target="_blank" rel="noopener noreferrer" class="d-inline-block mt-1 small">
                                                    <i class="fas fa-paperclip me-1"></i>{{ $fakturPajakFile->file_name }}
                                                </a>
                                            @endif
                                        </div>
                                    </div>
                                    @if(config('accurate.enabled') && \Illuminate\Support\Facades\Schema::hasTable('accurate_invoice_syncs'))
                                        @php $accurateSync = $invoice->accurateSync; @endphp
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Accurate</div>
                                            <div class="invoice-field-value">
                                                @if($accurateSync)
                                                    <span class="badge {{ $accurateSync->statusBadgeClass() }}">{{ $accurateSync->statusLabel() }}</span>
                                                    @if($accurateSync->accurate_number)
                                                        <span class="fw-bold ms-1">{{ $accurateSync->accurate_number }}</span>
                                                    @endif
                                                    @if($accurateSync->sent_at)
                                                        <div class="text-muted small">Dikirim {{ $accurateSync->sent_at->format('d M Y H:i') }}</div>
                                                    @endif
                                                    @if((float) $accurateSync->accurate_paid_amount > 0)
                                                        <div class="text-muted small">Pelunasan di Accurate: {{ currency_symbol() }} {{ number_format((float) $accurateSync->accurate_paid_amount, 0, ',', '.') }}</div>
                                                    @endif
                                                    @if($accurateSync->payment_mismatch)
                                                        <div class="text-danger small">Pembayaran di Accurate lebih kecil dari yang tercatat di ERP.</div>
                                                    @endif
                                                    @if($accurateSync->last_error)
                                                        <div class="text-danger small">{{ $accurateSync->last_error }}</div>
                                                    @endif
                                                @elseif($invoice->isSettledByDp())
                                                    <span class="text-muted">Sudah lewat invoice DP</span>
                                                @elseif(\App\Services\Accurate\AccurateInvoiceSyncService::waitingForFaktur($invoice))
                                                    <span class="text-muted">Menunggu Faktur Pajak CoreTax</span>
                                                @else
                                                    <span class="text-muted">Belum dikirim</span>
                                                @endif
                                                @if(config('accurate.push_enabled') && ! $invoice->isSettledByDp() && ! \App\Services\Accurate\AccurateInvoiceSyncService::waitingForFaktur($invoice) && in_array($invoice->invoice_status, ['approved', 'tax_approved', 'sent', 'paid', 'overdue'], true))
                                                    <div class="mt-1">
                                                        <button type="button" id="btnAccurateResend" class="btn btn-outline-primary btn-sm">
                                                            <i class="fas fa-paper-plane me-1"></i>{{ $accurateSync && $accurateSync->accurate_id ? 'Kirim ulang ke Accurate' : 'Kirim ke Accurate' }}
                                                        </button>
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- Notes Section (Full Width) -->
                        <div class="col-12 mb-4">
                            <div class="card invoice-card">
                                <div class="invoice-card-header">
                                    <h5 class="card-title mb-0">
                                        Additional Notes
                                    </h5>
                                </div>
                                <div class="invoice-card-body">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="invoice-field border-0">
                                                <div class="invoice-field-label">Catatan Internal</div>
                                                @if($invoice->invoice_status === 'draft')
                                                    <textarea 
                                                        id="internal-notes-input"
                                                        class="form-control bg-light text-muted"
                                                        data-invoice-id="{{ $invoice->id }}"
                                                        style="min-height: 80px; font-style: italic;"
                                                        placeholder="Press Enter to save internal notes...">{{ $invoice->internal_notes }}</textarea>
                                                    <small class="text-muted">Press Enter to save</small>
                                                @else
                                                    <div class="invoice-field-value p-2 bg-light rounded text-muted fst-italic w-100" style="min-height: 60px;">{{ $invoice->internal_notes ?? 'No internal notes.' }}</div>
                                                @endif
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="invoice-field border-0">
                                                <div class="invoice-field-label">Catatan Tambahan</div>
                                                @if($invoice->invoice_status === 'draft')
                                                    <textarea 
                                                        id="additional-notes-input"
                                                        class="form-control bg-light text-muted"
                                                        data-invoice-id="{{ $invoice->id }}"
                                                        style="min-height: 80px; font-style: italic;"
                                                        placeholder="Press Enter to save notes...">{{ $invoice->additional_notes }}</textarea>
                                                    <small class="text-muted">Press Enter to save</small>
                                                @else
                                                    <div class="invoice-field-value p-2 bg-light rounded text-muted fst-italic w-100" style="min-height: 60px;">{{ $invoice->additional_notes ?? 'No additional notes.' }}</div>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tab 2: DETAIL -->
                <div class="tab-pane fade" id="detail" role="tabpanel">
                    @php
                        $invoiceDetailRows = $invoice->invoiceDetails
                            ->map(function ($detail) use ($invoice) {
                                return [
                                    'reference_no' => trim((string) (\Illuminate\Support\Str::of($detail->description ?? '')->explode('|')->last() ?? '')) ?: ($invoice->contract_number ?? '-'),
                                    'item_name' => $detail->description ?? '-',
                                    'unit_price' => $detail->unit_price,
                                    'quantity' => $detail->quantity,
                                    'total_price' => $detail->total_price,
                                    'updated_at' => $detail->updated_at,
                                    'updated_by' => $detail->updater->name ?? $invoice->updater->name ?? '-',
                                ];
                            })
                            ->concat($invoice->billingLines()->map(function ($line) use ($invoice) {
                                $rental = $line['detail'];
                                $roomName = $line['room_name'];
                                $rentalName = $rental->rental_name ?? $rental->masterRental->rental_name ?? 'Rental';

                                return [
                                    'reference_no' => $rental->job_no ?? $invoice->contract_number ?? '-',
                                    // Training 9 Des 2026: Reference No (nomor job) bisa diklik ke Job tujuannya.
                                    'job_url' => $rental->jobSchedule ? route('operational.job-schedules.show', $rental->jobSchedule->id) : null,
                                    // Topan 16 Des 2026: basis harga per ruangan cukup nama ruangan (alias kecil di bawahnya).
                                    'alias' => $line['is_room'] && $roomName ? $line['item_label'] : null,
                                    'item_name' => $line['is_room'] && $roomName ? $roomName : ($roomName ? "{$rentalName} - {$roomName}" : $rentalName),
                                    'unit_price' => $line['unit_price'],
                                    'quantity' => $line['quantity'],
                                    'total_price' => $line['total_price'],
                                    'updated_at' => $rental->updated_at,
                                    'updated_by' => $rental->updater->name ?? $invoice->updater->name ?? '-',
                                ];
                            }));
                    @endphp
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th style="width: 40px;"><input type="checkbox"></th>
                                    <th>Invoice No</th>
                                    <th>Reference No</th>
                                    <th>Nama Item</th>
                                    <th class="text-end">Price</th>
                                    <th class="text-center">Quantity</th>
                                    <th class="text-end">Total</th>
                                    <th>Terakhir Update</th>
                                    <th>Oleh</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($invoiceDetailRows as $detail)
                                <tr>
                                    <td><input type="checkbox"></td>
                                    <td>{{ $invoice->invoice_number }}</td>
                                    <td>
                                        @if(!empty($detail['job_url']))
                                            <a href="{{ $detail['job_url'] }}" target="_blank" rel="noopener noreferrer">{{ $detail['reference_no'] }}</a>
                                        @else
                                            {{ $detail['reference_no'] }}
                                        @endif
                                    </td>
                                    <td>
                                        {{ $detail['item_name'] }}
                                        @if(!empty($detail['alias']))
                                            <small class="text-muted d-block">Alias: {{ $detail['alias'] }}</small>
                                        @endif
                                    </td>
                                    <td class="text-end">{{ currency_symbol() }} {{ number_format($detail['unit_price'], 0, ',', '.') }}</td>
                                    <td class="text-center">{{ number_format($detail['quantity'], 0) }}</td>
                                    <td class="text-end fw-bold">{{ currency_symbol() }} {{ number_format($detail['total_price'], 0, ',', '.') }}</td>
                                    <td>{{ $detail['updated_at']?->format('d/M/Y - H:i') ?? '-' }}</td>
                                    <td>{{ $detail['updated_by'] }}</td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="9" class="text-center py-5 text-muted">
                                        <i class="fas fa-info-circle me-2"></i>No data found in detail.
                                    </td>
                                </tr>
                                @endforelse
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="6" class="text-end fw-bold">Subtotal</td>
                                    <td class="text-end fw-bold" id="detail-subtotal">{{ currency_symbol() }} {{ number_format($invoice->subtotal, 0, ',', '.') }}</td>
                                    <td colspan="2"></td>
                                </tr>
                                {{-- Read-only here: the discount is entered per rental line on the
                                     Rental tab, and this row only totals it up so the summary adds up. --}}
                                <tr id="detail-discount-row" style="{{ $showDiscountSummary ? '' : 'display:none;' }}">
                                    <td colspan="6" class="text-end fw-bold text-danger" id="detail-discount-label">Discount</td>
                                    <td class="text-end fw-bold text-danger">
                                        <span id="detail-discount">{{ currency_symbol() }} {{ number_format($invoice->discount_amount, 0, ',', '.') }}</span>
                                    </td>
                                    <td colspan="2"></td>
                                </tr>
                                <tr id="detail-tax-row" style="{{ $showTaxSummary ? '' : 'display:none;' }}">
                                    <td colspan="6" class="text-end fw-bold" id="detail-tax-label">{{ $taxSummaryLabel }}</td>
                                    <td class="text-end fw-bold" id="detail-tax">{{ currency_symbol() }} {{ number_format($invoice->tax_amount, 0, ',', '.') }}</td>
                                    <td colspan="2"></td>
                                </tr>
                                <tr>
                                    <td colspan="6" class="text-end fw-bold text-primary fs-6">Grand Total</td>
                                    <td class="text-end fw-bold text-primary fs-6" id="detail-grand-total">{{ currency_symbol() }} {{ number_format($invoice->total_amount, 0, ',', '.') }}</td>
                                    <td colspan="2"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <!-- Tab 3: INVOICE RENTAL -->
                <div class="tab-pane fade" id="rental" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th style="width: 40px;"><input type="checkbox"></th>
                                    <th>Job No</th>
                                    <th>Ruangan</th>
                                    {{-- Tim 8 Des 2026 (MARS-INV/26-12/0002): nama rental panjang dibungkus, bukan memanjangkan tabel --}}
                                    <th style="min-width: 260px;">Rental</th>
                                    <th class="text-center">Quantity</th>
                                    <th class="text-center">Qty Free</th>
                                    <th class="text-end">Price</th>
                                    <th class="text-end">Total</th>
                                    <th class="text-end">Discount</th>
                                    <th class="text-end">Total Setelah Diskon</th>
                                    <th>Terakhir Update</th>
                                    <th>Oleh</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($invoice->invoiceRentalDetails as $rental)
                                <tr>
                                    <td><input type="checkbox"></td>
                                    <td>{{ $rental->job_no ?? $invoice->contract_number ?? '-' }}</td>
                                    <td>{{ $rental->room_name ?: ($rental->jobSchedule->room->room_name ?? '-') }}</td>
                                    <td style="min-width: 260px; white-space: normal; word-break: break-word;">{{ $rental->rental_name ?? $rental->masterRental->rental_name ?? '-' }}</td>
                                    <td class="text-center">{{ number_format($rental->quantity, 0) }}</td>
                                    <td class="text-center">{{ number_format($rental->qty_free ?? 0, 0) }}</td>
                                    <td class="text-end">
                                        {{ currency_symbol() }} {{ number_format($rental->unit_price, 0, ',', '.') }}
                                    </td>
                                    <td class="text-end rental-total-{{ $rental->id }}">{{ currency_symbol() }} {{ number_format($rental->total_price, 0, ',', '.') }}</td>
                                    <td class="text-end text-danger fw-bold">
                                        @if($invoice->invoice_status === 'draft')
                                            <input type="number"
                                                   class="form-control form-control-sm text-end rental-discount-input"
                                                   data-invoice-id="{{ $invoice->id }}"
                                                   data-rental-id="{{ $rental->id }}"
                                                   data-line-total="{{ (float) $rental->total_price }}"
                                                   value="{{ (float) ($rental->discount_amount ?? 0) }}"
                                                   step="1000"
                                                   min="0"
                                                   max="{{ (float) $rental->total_price }}"
                                                   style="width: 140px; display: inline-block;">
                                        @else
                                            <span class="rental-discount-{{ $rental->id }}">{{ currency_symbol() }} {{ number_format($rental->discount_amount ?? 0, 0, ',', '.') }}</span>
                                        @endif
                                    </td>
                                    <td class="text-end fw-bold rental-net-total-{{ $rental->id }}">{{ currency_symbol() }} {{ number_format($rental->net_total, 0, ',', '.') }}</td>
                                    <td>{{ $rental->updated_at->format('d/M/Y - H:i') }}</td>
                                    <td>{{ $invoice->updater->name ?? '-' }}</td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="12" class="text-center py-5 text-muted">
                                        <i class="fas fa-info-circle me-2"></i>No data found in rentals.
                                    </td>
                                </tr>
                                @endforelse
                            </tbody>
                            @if($invoice->invoiceRentalDetails->isNotEmpty())
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="8" class="text-end fw-bold">Total Diskon Rental</td>
                                    <td class="text-end fw-bold text-danger" id="rental-total-discount">{{ currency_symbol() }} {{ number_format($invoice->invoiceRentalDetails->sum('discount_amount'), 0, ',', '.') }}</td>
                                    <td colspan="3"></td>
                                </tr>
                            </tfoot>
                            @endif
                        </table>
                        @if($invoice->invoice_status === 'draft')
                            <small class="text-muted d-block mt-2">
                                <i class="fas fa-info-circle me-1"></i>Isi diskon per baris rental dalam rupiah. Total Setelah Diskon, Subtotal, PPN, dan Grand Total langsung ditampilkan sebagai pratinjau, tetapi diskon baru tersimpan setelah tombol SAVE ditekan. Jika halaman ditinggalkan tanpa SAVE, perubahan diskon dibatalkan.
                            </small>
                        @endif
                    </div>
                </div>

                <div class="tab-pane fade" id="files" role="tabpanel">
                    <form action="{{ route('finance.invoices.download-combined', $invoice->id) }}" method="POST" target="_blank">
                        @csrf
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h6 class="card-title mb-0">Files & Attachments</h6>
                                <small class="text-muted">Select files to include in the combined PDF download.</small>
                            </div>
                            <div>
                                <!-- <button type="submit" class="btn btn-primary btn-sm rounded-pill px-4 me-2">
                                    <i class="fas fa-file-pdf me-2"></i>Download Combined PDF
                                </button> -->
                                <button type="button" id="btnAddFile" class="btn btn-outline-secondary btn-sm rounded-pill px-4"><i class="fas fa-plus me-2"></i>ADD NEW</button>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead>
                                    <tr>
                                        <th style="width: 40px;"><input type="checkbox" id="checkAll"></th>
                                        <th>Nomor Invoice</th>
                                        <th>Jenis File</th>
                                        <th>File Name</th>
                                        <th>Action</th>
                                        <th>Description</th>
                                        <th>Terakhir Update</th>
                                        <th>Oleh</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($files as $file)
                                    <tr>
                                        <td>
                                            <input type="checkbox" name="file_ids[]" value="{{ $file->id }}" class="file-checkbox form-check-input">
                                        </td>
                                        <td>{{ $file->invoice_number }}</td>
                                        <td>
                                            {!! $file->source_badge !!}
                                            <br><small class="text-muted">{{ $file->file_type_label }}</small>
                                        </td>
                                        <td>{{ $file->file_name }}</td>
                                        <td>
                                            <a href="{{ $file->file_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm px-3">
                                                <i class="fas fa-download me-2"></i>Download
                                            </a>
                                        </td>
                                        <td>{{ $file->description ?? '-' }}</td>
                                        <td>{{ $file->updated_at->format('d/M/Y - H:i') }}</td>
                                        <td>{{ $file->uploaded_by_name ?? '-' }}</td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="8" class="text-center py-5">
                                            <div class="bg-light p-4 rounded d-inline-block">No files found from Invoice, Contract, or related Jobs.</div>
                                        </td>
                                    </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </form>
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            const checkAll = document.getElementById('checkAll');
                            if(checkAll) {
                                checkAll.addEventListener('change', function() {
                                    const checkboxes = document.querySelectorAll('.file-checkbox');
                                    checkboxes.forEach(cb => cb.checked = this.checked);
                                });
                            }
                        });
                    </script>
                </div>

                <!-- Tab 5: BANK RECEIPT -->
                <div class="tab-pane fade" id="bank-receipt" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Receipt Number</th>
                                    <th>Account Number</th>
                                    <th>Account Holder</th>
                                    <th>Payment Date</th>
                                    <th class="text-end">Amount</th>
                                    <th>Method</th>
                                    <th>Oleh</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($invoice->bankReceipts as $receipt)
                                <tr>
                                    <td class="fw-bold">{{ $receipt->receipt_number }}</td>
                                    <td>{{ $receipt->account_number ?? '-' }}</td>
                                    <td>{{ $receipt->account_holder_name ?? '-' }}</td>
                                    <td>{{ $receipt->payment_date ? $receipt->payment_date->format('d/M/Y') : '-' }}</td>
                                    <td class="text-end">{{ currency_symbol() }} {{ number_format($receipt->amount, 0, ',', '.') }}</td>
                                    <td><span class="badge bg-light text-dark border">{{ ucfirst($receipt->payment_method) }}</span></td>
                                    <td>{{ $receipt->creator->name ?? '-' }}</td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">No receipts recorded yet.</td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Tab 6: ACTIVITIES -->
                <div class="tab-pane fade" id="activities" role="tabpanel">
                    {{-- Catatan #30: tombol Invoice Follow Up (form bersama dengan menu Invoice - Follow Up). --}}
                    @if(auth()->user()?->canPerform('finance.invoice-follow-ups.create') || auth()->user()?->canPerform('invoice-follow-ups.create'))
                    <div class="d-flex justify-content-end px-3 pt-3">
                        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#invoiceFollowUpModal">
                            <i class="fas fa-phone-volume me-1"></i> Invoice Follow Up
                        </button>
                    </div>
                    @endif
                    <div class="timeline p-3">
                        @forelse($invoice->activity_timeline as $activity)
                        <div class="activity-item d-flex gap-3 mb-4 pb-4 border-bottom">
                            <div class="activity-icon">
                                <span class="bg-{{ $activity['color'] }} bg-opacity-10 text-{{ $activity['color'] }} p-3 rounded-circle d-flex align-items-center justify-content-center" style="width: 50px; height: 50px;">
                                    <i class="{{ $activity['icon'] }} fa-lg"></i>
                                </span>
                            </div>
                            <div class="activity-content flex-grow-1">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <h6 class="fw-bold text-dark mb-1">{{ $activity['title'] }}</h6>
                                        <div class="text-muted small">
                                            <i class="fas fa-calendar me-1"></i> {{ $activity['occurred_at']->format('d/M/Y') }}
                                            <span class="mx-2">|</span>
                                            <i class="fas fa-user-circle me-1"></i> {{ $activity['performed_by'] }}
                                            <span class="mx-2">|</span>
                                            <i class="fas fa-clock me-1"></i> {{ $activity['occurred_at']->format('d/M/Y H:i') }}
                                        </div>
                                    </div>
                                    @if($activity['status'])
                                    <span class="badge bg-info">{{ ucfirst($activity['status']) }}</span>
                                    @endif
                                </div>
                                
                                @if($activity['notes'])
                                <div class="mt-2 p-3 bg-light rounded border-start border-primary border-4">
                                    <div class="small text-muted mb-1"><i class="fas fa-sticky-note me-1"></i> Catatan:</div>
                                    <div style="white-space: pre-wrap;">{{ $activity['notes'] }}</div>
                                </div>
                                @endif
                            </div>
                        </div>
                        @empty
                        <div class="text-center py-5 js-timeline-empty">
                            <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                            <p class="text-muted">Belum ada aktivitas untuk invoice ini.</p>
                        </div>
                        @endforelse
                    </div>
                </div>

                <!-- Tab 7: OTHER INFO (Delivery) -->
                <!-- Tab 7: OTHER INFO (Delivery) -->
                <div class="tab-pane fade" id="other-info" role="tabpanel">
                    <form id="deliveryForm">
                        @csrf
                        <div class="row invoice-layout-fix">
                            <!-- Delivery Information -->
                            <div class="col-lg-6 mb-4">
                                <div class="card invoice-card">
                                    <div class="invoice-card-header">
                                        <h5 class="card-title mb-0">
                                            Delivery Information
                                        </h5>
                                    </div>
                                    <div class="invoice-card-body">
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Metode Pengiriman</div>
                                            <div class="invoice-field-value w-100">
                                                <select name="kirim" class="form-select form-select-sm border-0 bg-light">
                                                    <option value="soft_copy" {{ ($invoice->kirim ?? 'soft_copy') == 'soft_copy' ? 'selected' : '' }}>Soft Copy</option>
                                                    <option value="hard_copy" {{ ($invoice->kirim ?? '') == 'hard_copy' ? 'selected' : '' }}>Hard Copy</option>
                                                    <option value="both" {{ ($invoice->kirim ?? '') == 'both' ? 'selected' : '' }}>Both</option>
                                                    <option value="manual" {{ ($invoice->kirim ?? '') == 'manual' ? 'selected' : '' }}>Manual</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Dikirim Oleh</div>
                                            <div class="invoice-field-value w-100">
                                                <input type="text" name="dikirim_oleh" class="form-control form-control-sm border-0 bg-light" value="{{ $invoice->dikirim_oleh }}" placeholder="Nama Pengirim">
                                            </div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Dikirim Pada</div>
                                            <div class="invoice-field-value w-100">
                                                <input type="datetime-local" name="dikirim_pada" class="form-control form-control-sm border-0 bg-light" value="{{ $invoice->dikirim_pada ? $invoice->dikirim_pada->format('Y-m-d\TH:i') : '' }}">
                                            </div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Diterima Oleh</div>
                                            <div class="invoice-field-value w-100">
                                                <input type="text" name="diterima_oleh" class="form-control form-control-sm border-0 bg-light" value="{{ $invoice->diterima_oleh }}" placeholder="Nama Penerima">
                                            </div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Diterima Pada</div>
                                            <div class="invoice-field-value w-100">
                                                <input type="datetime-local" name="pada" class="form-control form-control-sm border-0 bg-light" value="{{ $invoice->pada ? $invoice->pada->format('Y-m-d\TH:i') : '' }}">
                                            </div>
                                        </div>
                                        <div class="invoice-field border-0 flex-column align-items-start">
                                            <div class="invoice-field-label mb-2 w-100">Catatan Pengiriman</div>
                                            <div class="invoice-field-value w-100">
                                                <textarea name="catatan_pengiriman" class="form-control border-0 bg-light" rows="3" placeholder="Tambahkan catatan pengiriman...">{{ $invoice->catatan_pengiriman }}</textarea>
                                            </div>
                                        </div>
                                        <div class="mt-3 text-end">
                                            <button type="button" id="btnSaveDelivery" class="btn btn-primary btn-sm">
                                                <i class="fas fa-save me-2"></i>SAVE INFO
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Audit Information -->
                            <div class="col-lg-6 mb-4">
                                <div class="card invoice-card">
                                    <div class="invoice-card-header">
                                        <h5 class="card-title mb-0">
                                            Audit Information
                                        </h5>
                                    </div>
                                    <div class="invoice-card-body">
                                        {{-- An auto-generated invoice has no author: created_by only records
                                             whoever was logged in when the system raised it. --}}
                                        @if(! $invoice->isAutoGenerated())
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Created By</div>
                                            <div class="invoice-field-value">{{ $invoice->creator->name ?? '-' }}</div>
                                        </div>
                                        @endif
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Created At</div>
                                            <div class="invoice-field-value">{{ $invoice->created_at->format('d/M/Y - H:i:s') }}</div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Last Updated By</div>
                                            <div class="invoice-field-value">{{ $invoice->updater->name ?? '-' }}</div>
                                        </div>
                                        <div class="invoice-field">
                                            <div class="invoice-field-label">Last Updated At</div>
                                            <div class="invoice-field-value">{{ $invoice->updated_at->format('d/M/Y - H:i:s') }}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
{{-- Bootstrap sudah dimuat layout; salinan kedua bikin modal dibuka 2x -> backdrop tertinggal (Follow Up, 10 Des 2026 17.38). --}}

<!-- Invoice Follow Up Modal (catatan #30) -->
@if(auth()->user()?->canPerform('finance.invoice-follow-ups.create') || auth()->user()?->canPerform('invoice-follow-ups.create'))
<div class="modal fade" id="invoiceFollowUpModal" tabindex="-1" aria-labelledby="invoiceFollowUpModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="invoiceFollowUpModalLabel">Invoice Follow Up - {{ $invoice->invoice_number }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                @include('finance.invoice-follow-ups.partials.follow-up-form', [
                    'formId' => 'invoiceFollowUpForm',
                    'invoice' => $invoice,
                    'successMode' => 'timeline',
                ])
            </div>
        </div>
    </div>
</div>
@endif

<!-- Add New File Modal -->
<div class="modal fade" id="addFileModal" tabindex="-1" aria-labelledby="addFileModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addFileModalLabel">Add New File</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="uploadFileForm" enctype="multipart/form-data">
                <div class="modal-body">
                    @csrf
                    <!-- File Category Selection -->
                    <div class="mb-3">
                        <label class="form-label fw-bold">File Category</label>
                        <div class="d-flex gap-3">
                            <div class="form-check card p-3 flex-fill text-center" style="cursor: pointer;" onclick="document.getElementById('cat_tax').checked = true">
                                <input class="form-check-input float-none mb-2" type="radio" name="file_category" id="cat_tax" value="tax_invoice">
                                <label class="form-check-label d-block text-primary fw-bold" for="cat_tax">
                                    Faktur Pajak
                                </label>
                                <small class="text-muted d-block" style="font-size: 0.75rem;">Triggers tax invoice features</small>
                            </div>
                            <div class="form-check card p-3 flex-fill text-center" style="cursor: pointer;" onclick="document.getElementById('cat_attach').checked = true">
                                <input class="form-check-input float-none mb-2" type="radio" name="file_category" id="cat_attach" value="attachment" checked>
                                <label class="form-check-label d-block text-secondary fw-bold" for="cat_attach">
                                    Supporting File
                                </label>
                                <small class="text-muted d-block" style="font-size: 0.75rem;">Standard attachment</small>
                            </div>
                        </div>
                    </div>

                    <!-- File Input -->
                    <div class="mb-3">
                        <label for="fileInput" class="form-label">Select File</label>
                        <input class="form-control" type="file" id="fileInput" name="file" required>
                        <div class="form-text">Allowed: PDF, Images, Word, Excel (Max 10MB)</div>
                    </div>

                    <!-- Description -->
                    <div class="mb-3">
                        <label for="fileDescription" class="form-label">Description (Optional)</label>
                        <textarea class="form-control" id="fileDescription" name="description" rows="2" placeholder="e.g., Bukti Potong, Memo, etc."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" id="btnSubmitUpload">
                        <i class="fas fa-upload me-1"></i> Upload
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {

    // --- Save Functions Helpers ---

    function saveDeliveryInfo() {
        const btn = $('#btnSaveDelivery');
        const originalText = btn.html();
        
        // Provide feedback on the button itself if visible
        if(btn.is(':visible')) {
            btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-2"></i>SAVING...');
        }
        
        // Return promise for chaining
        return $.ajax({
            url: "{{ route('finance.invoices.update-delivery', $invoice->id) }}",
            type: "POST",
            data: $('#deliveryForm').serialize(),
            success: function(response) {
                if (response.success) {
                    showNotification('success', response.message || 'Informasi pengiriman berhasil disimpan.');
                } else {
                    showNotification('error', response.message || 'Gagal menyimpan informasi pengiriman.');
                }
            },
            error: function(xhr) {
                let errorMsg = 'Terjadi kesalahan saat menyimpan informasi pengiriman.';
                if (xhr.status === 422) {
                    const errors = xhr.responseJSON.errors;
                    errorMsg = Object.values(errors).flat().join(', ');
                }
                showNotification('error', errorMsg);
            },
            complete: function() {
                if(btn.is(':visible')) {
                    btn.prop('disabled', false).html(originalText);
                }
            }
        });
    }

    function saveAdditionalNotes(inputSelector = '#additional-notes-input', silent = false) {
        const input = $(inputSelector);
        if(input.length === 0) return Promise.resolve(); // Skip if not present

        const invoiceId = input.data('invoice-id');
        const notes = input.val();
        
        return $.ajax({
            url: `/finance/invoices/${invoiceId}/update-notes`,
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                additional_notes: notes
            },
            success: function(response) {
                if(!silent) showNotification('success', 'Catatan tambahan berhasil disimpan.');
            },
            error: function(xhr) {
                if(!silent) showNotification('error', 'Gagal menyimpan catatan tambahan.');
            }
        });
    }

    function saveInternalNotes(inputSelector = '#internal-notes-input', silent = false) {
        const input = $(inputSelector);
        if(input.length === 0) return Promise.resolve();

        const invoiceId = input.data('invoice-id');
        const internalNotes = input.val();
        
        return $.ajax({
            url: `/finance/invoices/${invoiceId}/update-internal-notes`,
            method: 'POST',
            data: {
                internal_notes: internalNotes,
                _token: '{{ csrf_token() }}'
            },
            success: function(response) {
                if(!silent) showNotification('success', 'Catatan internal berhasil disimpan.');
            },
            error: function(xhr) {
                if(!silent) showNotification('error', 'Gagal menyimpan catatan internal.');
            }
        });
    }

    // Open Modal
    $('#btnAddFile').on('click', function() {
        $('#uploadFileForm')[0].reset();
        $('#addFileModal').modal('show');
    });

    // Handle Upload
    $('#uploadFileForm').on('submit', function(e) {
        e.preventDefault();
        
        var formData = new FormData(this);
        var btn = $('#btnSubmitUpload');
        var originalText = btn.html();

        btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i> Mengunggah...');

        $.ajax({
            url: "{{ route('finance.invoices.upload', $invoice->id) }}",
            type: "POST",
            data: formData,
            contentType: false,
            processData: false,
            success: function(response) {
                if(response.status === 'success') {
                    showNotification('success', response.message);
                    $('#addFileModal').modal('hide');
                    setTimeout(function() {
                        location.reload(); // Simple reload to show new file
                    }, 1000);
                } else {
                    showNotification('error', response.message);
                    btn.prop('disabled', false).html(originalText);
                }
            },
            error: function(xhr) {
                var errorMsg = 'Gagal mengunggah file.';
                if(xhr.responseJSON && xhr.responseJSON.message) {
                    errorMsg = xhr.responseJSON.message;
                } else if (xhr.responseJSON && xhr.responseJSON.errors) {
                    errorMsg = Object.values(xhr.responseJSON.errors).flat().join(', ');
                }
                showNotification('error', errorMsg);
                btn.prop('disabled', false).html(originalText);
            }
        });
    });

    // Ensure tabs work with query params if needed
    var url = window.location.href;
    if (url.indexOf("#") != -1) {
        var activeTab = url.substring(url.indexOf("#") + 1);
        $('.nav-tabs button[data-bs-target="#' + activeTab + '"]').tab('show');
    }

    // Update URL when tab changes
    $('.nav-tabs button').on('shown.bs.tab', function(e) {
        var id = $(this).attr('data-bs-target');
        window.history.replaceState(null, null, id);
    });

    // Handle Delivery Info Save
    $('#btnSaveDelivery').on('click', function() {
        saveDeliveryInfo();
    });

    // Handle Reload Tax Data button
    $('#btnReloadTax').on('click', function() {
        const btn = $(this);
        const originalHtml = btn.html();
        
        Swal.fire({
            title: 'Muat Ulang Data Pajak?',
            text: "NPWP dan alamat pajak akan diperbarui dari data master customer.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#3085d6',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Ya, muat ulang',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i> Memuat...');
                
                $.ajax({
                    url: "{{ route('finance.invoices.reload-tax', $invoice->id) }}",
                    type: "POST",
                    data: {
                        _token: "{{ csrf_token() }}"
                    },
                    success: function(response) {
                        if (response.success) {
                            showNotification('success', response.message);
                            // Reload page to show updated data
                            setTimeout(function() {
                                location.reload();
                            }, 1000);
                        } else {
                            showNotification('error', response.message);
                            btn.prop('disabled', false).html(originalHtml);
                        }
                    },
                    error: function(xhr) {
                        let errorMsg = 'Gagal memuat ulang data pajak.';
                        if (xhr.responseJSON && xhr.responseJSON.message) {
                            errorMsg = xhr.responseJSON.message;
                        }
                        showNotification('error', errorMsg);
                        btn.prop('disabled', false).html(originalHtml);
                    }
                });
            }
        });
    });

    // Rule 43: Cancel Faktur Pajak
    $('#btnCancelFaktur').on('click', function() {
        Swal.fire({
            title: 'Batalkan Faktur Pajak?',
            text: "Faktur pajak akan ditandai sebagai dibatalkan.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ffc107',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Ya, batalkan',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-2"></i>MEMBATALKAN...');
                $.ajax({
                    url: "{{ route('finance.invoices.cancel-faktur', $invoice->id) }}",
                    type: "POST",
                    data: { _token: "{{ csrf_token() }}" },
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Berhasil Dibatalkan', response.message, 'success').then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire('Gagal', response.message, 'error');
                        }
                    },
                    error: function(xhr) {
                        Swal.fire('Gagal', (xhr.responseJSON && xhr.responseJSON.message) || 'Terjadi kesalahan sistem.', 'error');
                    },
                    complete: function() {
                        $('#btnCancelFaktur').prop('disabled', false).html('<i class="fas fa-times-circle me-2"></i>CANCEL FAKTUR PAJAK');
                    }
                });
            }
        });
    });

    // Cancel Invoice with restriction check
    $('#btnCancelInvoice').on('click', function() {
        @if(!$invoice->canCancel())
            Swal.fire('Diblokir', 'Invoice tidak dapat dibatalkan. Batalkan faktur pajak terlebih dahulu.', 'warning');
            return;
        @endif

        Swal.fire({
            title: 'Batalkan Invoice?',
            text: "Anda yakin ingin membatalkan invoice ini?",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Ya, batalkan invoice',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                // ... same AJAX logic as existing cancel if any, or standard update
                $.ajax({
                    url: "{{ route('finance.invoices.cancel', $invoice->id) }}",
                    type: "POST",
                    data: { _token: "{{ csrf_token() }}" },
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Berhasil Dibatalkan', 'Invoice berhasil dibatalkan.', 'success').then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire('Gagal', response.message, 'error');
                        }
                    },
                    error: function(xhr) {
                        let msg = 'Invoice gagal dibatalkan.';
                        if (xhr.responseJSON && xhr.responseJSON.message) {
                            msg = xhr.responseJSON.message;
                        }
                        Swal.fire('Gagal', msg, 'error');
                    }
                });
            }
        });
    });

    // Mark as Paid: memakai endpoint mark-paid yang sama dengan jalur pembayaran lain, sehingga
    // total_paid/outstanding terisi dan komisi otomatis dihitung (kontrak harus sudah Tanggal Install).
    $('#btnMarkPaid').on('click', function() {
        Swal.fire({
            title: 'Tandai invoice sudah dibayar?',
            text: 'Invoice {{ $invoice->invoice_number }} akan berstatus Paid dan komisi otomatis dihitung.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, sudah dibayar',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (!result.isConfirmed) {
                return;
            }

            $.ajax({
                url: "{{ route('finance.invoices.mark-paid', $invoice->id) }}",
                type: "POST",
                data: { _token: "{{ csrf_token() }}" },
                success: function() {
                    Swal.fire('Berhasil', 'Invoice ditandai Paid.', 'success').then(() => location.reload());
                },
                error: function(xhr) {
                    let msg = 'Invoice gagal ditandai Paid.';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        msg = xhr.responseJSON.message;
                    }
                    Swal.fire('Gagal', msg, 'error');
                }
            });
        });
    });

    $('#btnRegenerateInvoice').on('click', function() {
        Swal.fire({
            title: 'Regenerate invoice?',
            text: 'Invoice cancelled ini akan dibuatkan invoice baru berdasarkan data job/invoice terbaru.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, regenerate',
            cancelButtonText: 'Batal',
            reverseButtons: true
        }).then((result) => {
            if (!result.isConfirmed) {
                return;
            }

            const $button = $(this);
            const originalHtml = $button.html();
            $button.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i> REGENERATING...');

            fetch("{{ route('finance.invoices.regenerate', $invoice->id) }}", {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': "{{ csrf_token() }}",
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(async response => {
                const data = await response.json();
                if (!response.ok) {
                    throw new Error(data.message || `HTTP error! status: ${response.status}`);
                }
                return data;
            })
            .then(data => {
                Swal.fire('Berhasil', data.message || 'Invoice berhasil diregenerate.', 'success').then(() => {
                    window.location.href = "{{ route('finance.invoices.index') }}";
                });
            })
            .catch(error => {
                console.error('Error regenerating invoice:', error);
                Swal.fire('Gagal', error.message || 'Gagal regenerate invoice.', 'error');
            })
            .finally(() => {
                $button.prop('disabled', false).html(originalHtml);
            });
        });
    });

    // Update Send Email Button (assuming it has ID or class, usually btn-primary or similar)
    // For now, I'll add a specific ID if I can find it, or use a selector.
    // Based on usual patterns, let's assume it's handling via a common class or I'll add one.
    
    $('#btnSendEmail').on('click', function() {
        $.ajax({
            url: "{{ route('finance.invoices.send', $invoice->id) }}",
            type: "POST",
            data: { _token: "{{ csrf_token() }}" },
            success: function(response) {
                if (response.status === 'success') {
                    Swal.fire('Berhasil Dikirim', response.message, 'success').then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire('Gagal', response.message, 'error');
                }
            },
            error: function(xhr) {
                let msg = 'Gagal mengirim email.';
                if (xhr.status === 422) {
                    msg = xhr.responseJSON.message;
                }
                Swal.fire('Validasi Gagal', msg, 'error');
            }
        });
    });

    // Habitat 9 Des 2026 15.35: Unapprove (Approved -> Draft)
    $('#btnUnapprove').on('click', function() {
        Swal.fire({
            title: 'Unapprove Invoice?',
            text: "Status invoice kembali ke DRAFT supaya bisa diedit, lalu di-approve lagi.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#6c757d',
            cancelButtonColor: '#adb5bd',
            confirmButtonText: 'Ya, kembalikan ke Draft',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (!result.isConfirmed) return;
            const $btn = $('#btnUnapprove').prop('disabled', true);
            $.ajax({
                url: "{{ route('finance.invoices.unapprove', $invoice->id) }}",
                type: "POST",
                data: { _token: "{{ csrf_token() }}" },
                success: function(response) {
                    Swal.fire('Berhasil', response.message, 'success').then(() => location.reload());
                },
                error: function(xhr) {
                    Swal.fire('Gagal', (xhr.responseJSON && xhr.responseJSON.message) || 'Terjadi kesalahan sistem.', 'error');
                    $btn.prop('disabled', false);
                }
            });
        });
    });

    // Approve Invoice
    $('#btnApprove').on('click', function() {
        Swal.fire({
            title: 'Setujui Invoice?',
            text: "Invoice akan ditandai sebagai APPROVED.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#198754',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Ya, approve',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-2"></i>Memproses...');
                $.ajax({
                    url: "{{ route('finance.invoices.approve', $invoice->id) }}",
                    type: "POST",
                    data: { _token: "{{ csrf_token() }}" },
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Berhasil Di-Approve', response.message, 'success').then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire('Gagal', response.message, 'error');
                            $('#btnApprove').prop('disabled', false).html('<i class="fas fa-check-circle me-1"></i> APPROVE');
                        }
                    },
                    error: function(xhr) {
                        let msg = 'Terjadi kesalahan sistem.';
                        if (xhr.status === 422) { msg = xhr.responseJSON.message; }
                        Swal.fire('Gagal', msg, 'error');
                        $('#btnApprove').prop('disabled', false).html('<i class="fas fa-check-circle me-1"></i> APPROVE');
                    }
                });
            }
        });
    });
    // Accurate Online: kirim / kirim ulang invoice sekarang (tanpa menunggu scheduler).
    $('#btnAccurateResend').on('click', function() {
        const $btn = $(this);
        const originalHtml = $btn.html();
        $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i>Mengirim...');
        $.ajax({
            url: "{{ route('finance.invoices.accurate-resend', $invoice->id) }}",
            type: "POST",
            data: { _token: "{{ csrf_token() }}" },
            success: function(response) {
                Swal.fire('Accurate', response.message, 'success').then(() => location.reload());
            },
            error: function(xhr) {
                const msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Terjadi kesalahan sistem.';
                Swal.fire('Gagal', msg, 'error').then(() => location.reload());
                $btn.prop('disabled', false).html(originalHtml);
            }
        });
    });

    // Invoice moves to Tax Approved automatically when the CoreTax result file is
    // imported on Finance > Tax File Imports — there is no manual tax approval.

    // --- Header Buttons Handlers ---
    
    // UAT 24 Nov 2026: tidak ada autosave di detail invoice. Tanggal/range, diskon rental
    // dan catatan hanya tersimpan saat tombol SAVE ditekan.
    $('#btnHeaderSave').on('click', async function() {
        const $btn = $(this);
        const originalHtml = $btn.html();
        $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i> SAVING...');

        let reloadAfter = false;
        let failed = false;
        try {
            await saveDeliveryInfo();
            await saveInternalNotes('#internal-notes-input', true);
            await saveAdditionalNotes('#additional-notes-input', true);
            if (typeof window.invoiceSavePendingDiscounts === 'function') {
                await window.invoiceSavePendingDiscounts();
            }
            if (typeof window.invoiceSavePendingDate === 'function') {
                reloadAfter = await window.invoiceSavePendingDate();
            }
        } catch (error) {
            failed = true;
        }

        $btn.prop('disabled', false).html(originalHtml);
        if (failed) {
            showNotification('error', 'Sebagian perubahan gagal disimpan. Periksa isian lalu tekan SAVE lagi.');
            return;
        }

        window.invoiceHasUnsavedChanges = false;
        showNotification('success', 'Perubahan invoice tersimpan.');
        if (reloadAfter) {
            location.reload();
        }
    });

    window.addEventListener('beforeunload', function(event) {
        if (window.invoiceHasUnsavedChanges) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // Header PRINT -> Window Print
    // Header PRINT -> Open Print Template with Validation
    $('#btnHeaderPrint').on('click', function() {
        const status = "{{ $invoice->invoice_status }}";

        if (status === 'draft') {
            Swal.fire({
                title: 'Belum di-Approve',
                text: 'Mohon Approve Invoice terlebih dahulu sebelum mencetak.',
                icon: 'warning',
                confirmButtonColor: '#3085d6'
            });
            return;
        }

        // Use Combined Download logic but inline for printing
        window.open("{{ route('finance.invoices.download-combined', $invoice->id) }}?inline=true", '_blank');
    });

    // Header T. TERIMA -> Export Delivery Receipt
    $('#btnHeaderReceipt').on('click', function() {
        // Validate delivery info filled (Dikirim Oleh & Pada/Diterima Pada)
        // Kita cek field inputnya langsung atau value dari PHP jika view belum di-update via AJAX
        // Untuk amannya, kita cek value input field di tab Other Info karena user mungkin baru saja input
        const dikirimOleh = $('input[name="dikirim_oleh"]').val();
        const pada = $('input[name="pada"]').val();

        if (!dikirimOleh || !pada) {
            showNotification('warning', 'Mohon lengkapi "Dikirim Oleh" dan "Diterima Pada" di tab Other Info terlebih dahulu.');
            // Switch to Other Info tab
            $('.nav-tabs button[data-bs-target="#other-info"]').tab('show');
            return;
        }
        
        // Open PDF in new tab
        window.open("{{ route('finance.invoices.delivery-receipt', $invoice->id) }}", '_blank');
    });

    // --- Invoice Date + Invoice Range (UAT 24 Nov 2026: disimpan lewat tombol SAVE) ---
    const datePrefSelect = $('#invoiceDatePreference');
    const dateInput = $('#invoiceDateInput');

    if (datePrefSelect.length) {
        // Catatan #9: Invoice Range hanya untuk invoice ini. Habitat 8 Des 2026: Invoice Range hanya
        // mengubah periode tampil, Invoice Date tidak pernah ikut berubah.
        const periodDayInput = $('#invoicePeriodDay');
        const monthNamesId = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        function formatRangeDate(date) {
            return date.getDate() + ' ' + monthNamesId[date.getMonth()] + ' ' + date.getFullYear();
        }

        function updatePeriodPreview() {
            const pref = datePrefSelect.val();
            let text = '';
            if (pref === 'monthly' && dateInput.val()) {
                const parts = dateInput.val().split('-').map(Number);
                const start = new Date(parts[0], parts[1] - 1, 1);
                const end = new Date(parts[0], parts[1], 0);
                text = 'Periode tampil: ' + formatRangeDate(start) + ' - ' + formatRangeDate(end);
            } else if (pref === 'manual' && periodDayInput.val()) {
                const day = Number(periodDayInput.val());
                text = 'Periode tampil: tgl ' + day + ' s.d. tgl ' + (day === 1 ? 'akhir bulan' : (day - 1) + ' bulan berikutnya');
            }
            $('#invoicePeriodPreview').text(text);
        }

        function syncDateInputWithRange() {
            const pref = datePrefSelect.val();
            $('#invoicePeriodManualFields').toggleClass('d-none', pref !== 'manual');
            updatePeriodPreview();
        }

        function dateIsDirty() {
            const pref = datePrefSelect.val() || '';
            const periodDirty = pref === 'manual'
                && (periodDayInput.val() || '') !== String(periodDayInput.data('saved') || '');
            return pref !== String(datePrefSelect.data('saved') || '')
                || (dateInput.val() || '') !== String(dateInput.data('saved') || '')
                || periodDirty;
        }

        function markDateDirty() {
            const dirty = dateIsDirty();
            $('#invoiceDateUnsaved').toggleClass('d-none', !dirty);
            if (dirty) {
                window.invoiceHasUnsavedChanges = true;
            }
        }

        syncDateInputWithRange();

        datePrefSelect.on('change', function() {
            syncDateInputWithRange();
            markDateDirty();
        });
        dateInput.on('change', function() {
            updatePeriodPreview();
            markDateDirty();
        });
        periodDayInput.on('input change', function() {
            updatePeriodPreview();
            markDateDirty();
        });

        // Returns true when the page should reload (due date is recalculated server-side).
        window.invoiceSavePendingDate = function() {
            if (!dateIsDirty()) {
                return Promise.resolve(false);
            }

            const preference = datePrefSelect.val();
            const manualDate = dateInput.val();
            const anchorDay = periodDayInput.val();
            if (!preference) {
                showNotification('error', 'Pilih Invoice Range.');
                return Promise.reject(new Error('missing range'));
            }
            if (!manualDate) {
                showNotification('error', 'Lengkapi Invoice Date.');
                return Promise.reject(new Error('missing date'));
            }
            if (preference === 'manual' && !(Number(anchorDay) >= 1 && Number(anchorDay) <= 31)) {
                showNotification('error', 'Isi tanggal mulai periode (1-31) untuk Input Manual.');
                return Promise.reject(new Error('missing period'));
            }

            return new Promise(function(resolve, reject) {
                $.ajax({
                    url: "{{ route('finance.invoices.update-date-preference', $invoice->id) }}",
                    type: "POST",
                    data: {
                        _token: "{{ csrf_token() }}",
                        preference: preference,
                        manual_date: manualDate,
                        anchor_day: preference === 'manual' ? anchorDay : ''
                    },
                    success: function(response) {
                        if (response.success) {
                            datePrefSelect.data('saved', preference);
                            dateInput.data('saved', response.new_date || manualDate);
                            periodDayInput.data('saved', preference === 'manual' ? anchorDay : '');
                            if (response.period_text) {
                                $('#invoicePeriodText').text(response.period_text);
                            }
                            $('#invoiceDateUnsaved').addClass('d-none');
                            resolve(true);
                        } else {
                            showNotification('error', response.message || 'Gagal menyimpan tanggal invoice.');
                            reject(new Error('date'));
                        }
                    },
                    error: function(xhr) {
                        showNotification('error', xhr.responseJSON?.message || 'Gagal menyimpan tanggal invoice.');
                        reject(new Error('date'));
                    }
                });
            });
        };
    }

    // Auto-save rental price on change
    function syncInvoiceTotals(response) {
        $('#detail-subtotal').text('{{ currency_symbol() }} ' + response.formatted_subtotal);
        $('#detail-tax').text('{{ currency_symbol() }} ' + response.formatted_tax);
        $('#detail-grand-total').text('{{ currency_symbol() }} ' + response.formatted_grand_total);

        $('#basic-subtotal').text('{{ currency_symbol() }} ' + response.formatted_subtotal);
        $('#basic-discount').text('{{ currency_symbol() }} ' + response.formatted_discount);
        $('#basic-tax').text('{{ currency_symbol() }} ' + response.formatted_tax);
        $('#basic-grand-total').text('{{ currency_symbol() }} ' + response.formatted_grand_total);
        $('#basic-outstanding').text('{{ currency_symbol() }} ' + response.formatted_outstanding);

        $('#basic-discount-row').toggle(!!response.show_discount);
        $('#detail-discount-row').toggle(!!response.show_discount);
        $('#detail-discount').text('{{ currency_symbol() }} ' + response.formatted_discount);
        $('#basic-tax-row').toggle(!!response.show_tax);
        $('#detail-tax-row').toggle(!!response.show_tax);

        if (response.tax_label) {
            $('#basic-tax-label').text(response.tax_label);
            $('#detail-tax-label').text(response.tax_label);
        }
    }

    // Repaint every rental line from the server's own figures. Without this a
    // row can keep showing a discount that was never stored - the input would
    // then already hold that number, no change event fires, and the value stays
    // unsaved while the screen insists otherwise.
    function syncRentalDiscountLines(lines) {
        if (!Array.isArray(lines)) {
            return;
        }

        lines.forEach(function(line) {
            const $input = $('.rental-discount-input[data-rental-id="' + line.id + '"]');

            if ($input.length) {
                if (!$input.is(':focus')) {
                    $input.val(line.discount_amount);
                }
                $input.data('previous-value', line.discount_amount);
            }

            $('.rental-discount-' + line.id).text('{{ currency_symbol() }} ' + line.formatted_discount);
            $('.rental-net-total-' + line.id).text('{{ currency_symbol() }} ' + line.formatted_net_total);
        });
    }

    // Discount per rental line (Rental tab). UAT 24 Nov 2026: tidak langsung tersimpan;
    // baris yang berubah ditandai dan dikirim saat tombol SAVE ditekan.
    const pendingDiscounts = {};

    function recordPendingDiscount($input, discountAmount) {
        const rentalId = $input.data('rental-id');
        pendingDiscounts[rentalId] = { invoiceId: $input.data('invoice-id'), amount: discountAmount, $input: $input };
        $input.removeClass('is-invalid').addClass('border-warning').attr('title', 'Belum disimpan - tekan SAVE');
        window.invoiceHasUnsavedChanges = true;
    }

    // Item 10 (Des 2026): pratinjau total saat mengetik. Server menghitung dengan aturan
    // PPN yang sama seperti SAVE (preview-discounts) tanpa menyimpan apa pun; tanpa SAVE,
    // reload halaman mengembalikan angka tersimpan.
    let discountPreviewTimer = null;
    let discountPreviewSeq = 0;

    function paintDiscountPreviewLines(lines) {
        if (!Array.isArray(lines)) {
            return;
        }

        // Only the derived cells: the inputs keep what the user is typing.
        lines.forEach(function(line) {
            $('.rental-net-total-' + line.id).text('{{ currency_symbol() }} ' + line.formatted_net_total);
        });
    }

    function runDiscountPreview() {
        const seq = ++discountPreviewSeq;
        const discounts = {};
        Object.keys(pendingDiscounts).forEach(function(rentalId) {
            discounts[rentalId] = pendingDiscounts[rentalId].amount;
        });

        $.ajax({
            url: "{{ route('finance.invoices.preview-discounts', $invoice->id) }}",
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                discounts: discounts
            }
        }).done(function(response) {
            if (seq !== discountPreviewSeq || !response || response.status !== 'success') {
                return;
            }

            syncInvoiceTotals(response);
            paintDiscountPreviewLines(response.lines);
            $('#rental-total-discount').text('{{ currency_symbol() }} ' + response.formatted_discount);
        }).fail(function(xhr) {
            if (seq !== discountPreviewSeq) {
                return;
            }

            const rentalId = xhr.responseJSON?.rental_detail_id;
            if (rentalId) {
                $('.rental-discount-input[data-rental-id="' + rentalId + '"]').addClass('is-invalid');
            }
        });
    }

    function scheduleDiscountPreview() {
        clearTimeout(discountPreviewTimer);
        discountPreviewTimer = setTimeout(runDiscountPreview, 300);
    }

    function cancelDiscountPreview() {
        clearTimeout(discountPreviewTimer);
        discountPreviewSeq++;
    }

    $('.rental-discount-input').on('input', function() {
        const $input = $(this);
        const lineTotal = parseFloat($input.data('line-total')) || 0;
        let discountAmount = parseFloat($input.val());

        // Field kosong / belum valid dihitung 0 untuk pratinjau; isinya tidak diubah.
        if (isNaN(discountAmount) || discountAmount < 0) {
            discountAmount = 0;
        }

        if (discountAmount > lineTotal) {
            $input.addClass('is-invalid').attr('title', 'Diskon tidak boleh melebihi total baris ini.');
            return;
        }

        recordPendingDiscount($input, discountAmount);
        scheduleDiscountPreview();
    });

    $('.rental-discount-input').on('change', function() {
        const $input = $(this);
        const lineTotal = parseFloat($input.data('line-total')) || 0;
        const previousValue = $input.data('previous-value') ?? $input.prop('defaultValue');
        let discountAmount = parseFloat($input.val());

        if (isNaN(discountAmount) || discountAmount < 0) {
            discountAmount = 0;
            $input.val(0);
        }

        if (discountAmount > lineTotal) {
            showNotification('error', 'Diskon tidak boleh melebihi total baris ini.');
            $input.val(previousValue);
            // The preview may still hold a lower value typed on the way; bring it
            // back in line with what the field shows now.
            recordPendingDiscount($input, parseFloat(previousValue) || 0);
            scheduleDiscountPreview();
            return;
        }

        recordPendingDiscount($input, discountAmount);
        scheduleDiscountPreview();
    });

    window.invoiceSavePendingDiscounts = async function() {
        // A preview still in flight must not repaint over the saved figures.
        cancelDiscountPreview();

        for (const rentalId of Object.keys(pendingDiscounts)) {
            const pending = pendingDiscounts[rentalId];
            const response = await $.ajax({
                url: `/finance/invoices/${pending.invoiceId}/rental-details/${rentalId}/discount`,
                method: 'POST',
                data: {
                    _token: '{{ csrf_token() }}',
                    discount_amount: pending.amount
                }
            }).catch(function(xhr) {
                showNotification('error', xhr.responseJSON?.message || 'Gagal menyimpan diskon rental.');
                throw new Error('discount');
            });

            syncInvoiceTotals(response);
            syncRentalDiscountLines(response.lines);
            $('#rental-total-discount').text('{{ currency_symbol() }} ' + response.formatted_discount);
            pending.$input.removeClass('border-warning').removeAttr('title');
            delete pendingDiscounts[rentalId];
        }
    };

    // Notes (UAT 24 Nov 2026): no autosave on Enter/blur - saved by the header SAVE.
    $('#additional-notes-input, #internal-notes-input').on('input', function() {
        window.invoiceHasUnsavedChanges = true;
    });

});
</script>

<!-- Toastr JS -->
@endpush
