@extends('layouts.app')

@section('title', 'Invoice Follow Up')
@section('breadcrumb', 'Home / Finance / Invoice Follow Up')

@section('content')
{{-- Catatan #31: pencarian invoice outstanding per kontrak + form Invoice Follow Up. --}}
<div class="flex flex-col w-full min-h-screen">
    <div class="flex flex-col w-full max-w-[96%] mx-auto mb-[20px] md:mb-[30px] lg:mb-[40px]">

        <div class="d-flex justify-content-between align-items-center w-100 bg-white rounded-top p-3">
            <h1 class="text-xl font-semibold text-[#214589] mb-0">Invoice Follow Up</h1>
            <a href="{{ route('finance.invoice-follow-ups.history') }}" class="btn btn-outline-secondary btn-sm">
                <i class="fas fa-history me-1"></i> Riwayat Follow Up
            </a>
        </div>

        <form method="GET" action="{{ route('finance.invoice-follow-ups.index') }}" class="bg-white p-3 border-top">
            <div class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label for="searchCustomer" class="form-label fw-bold mb-1">Nama Customer</label>
                    <input type="text" id="searchCustomer" name="customer" class="form-control" value="{{ $customerSearch }}" placeholder="Ketik nama customer" list="suggestCustomer" autocomplete="off" data-suggest-field="customer" data-suggest-id="searchCustomerId">
                    <input type="hidden" id="searchCustomerId" name="customer_id" value="{{ $customerId ?: '' }}">
                    <datalist id="suggestCustomer"></datalist>
                </div>
                <div class="col-md-2">
                    <label for="searchMarketing" class="form-label fw-bold mb-1">Nama Marketing</label>
                    <input type="text" id="searchMarketing" name="marketing" class="form-control" value="{{ $marketingSearch }}" placeholder="Ketik nama marketing" list="suggestMarketing" autocomplete="off" data-suggest-field="marketing" data-suggest-id="searchMarketingId">
                    <input type="hidden" id="searchMarketingId" name="marketing_id" value="{{ $marketingId ?: '' }}">
                    <datalist id="suggestMarketing"></datalist>
                </div>
                <div class="col-md-2">
                    <label for="searchInvoice" class="form-label fw-bold mb-1">Nomor Invoice</label>
                    <input type="text" id="searchInvoice" name="invoice_number" class="form-control" value="{{ $invoiceSearch }}" placeholder="Ketik nomor invoice" list="suggestInvoice" autocomplete="off" data-suggest-field="invoice_number">
                    <datalist id="suggestInvoice"></datalist>
                </div>
                <div class="col-md-2">
                    <label for="searchMinAge" class="form-label fw-bold mb-1">Umur Invoice (&ge; hari)</label>
                    <input type="number" id="searchMinAge" name="min_age" class="form-control" min="1" value="{{ $minAge ?: '' }}" placeholder="mis. 60">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-fill"><i class="fas fa-search me-1"></i> Cari</button>
                    @if($hasSearch)
                        <a href="{{ route('finance.invoice-follow-ups.index') }}" class="btn btn-outline-secondary">Reset</a>
                    @endif
                </div>
            </div>
            <small class="text-muted d-block mt-2">
                Menampilkan kontrak yang masih punya invoice outstanding (status selain Draft/Paid/Cancelled dan sisa tagihan &gt; 0).
                Umur invoice dihitung dari "Diterima Pada" bila terisi, selain itu dari Invoice Date, sampai hari ini.
            </small>
        </form>

        <div class="bg-white p-3 border-top">
            @if($outstandingTotal === 0)
                <div class="text-center text-muted py-5">
                    <i class="fas fa-inbox fa-2x mb-2"></i>
                    <p class="mb-0">Belum ada invoice outstanding yang bisa di-follow up.</p>
                    <p class="small mb-0">Invoice yang masih <strong>Draft</strong> belum ikut; invoice muncul di sini setelah diterbitkan dan belum lunas.</p>
                </div>
            @elseif(! $hasSearch)
                <div class="text-center text-muted py-5">
                    <i class="fas fa-search fa-2x mb-2"></i>
                    <p class="mb-0">Masukkan nama customer, nomor invoice, atau umur invoice untuk mencari invoice outstanding.</p>
                </div>
            @elseif($groups->isEmpty())
                <div class="text-center text-muted py-5">
                    <i class="fas fa-inbox fa-2x mb-2"></i>
                    <p class="mb-0">Tidak ada invoice outstanding yang cocok dengan pencarian.</p>
                </div>
            @else
                @if($truncated)
                    <div class="alert alert-warning py-2">Hasil dibatasi 200 invoice pertama. Persempit pencarian untuk melihat sisanya.</div>
                @endif

                @php $currentMarketing = null; @endphp
                @foreach($groups as $group)
                    {{-- Training 9 Des 2026: pencarian per marketing dikelompokkan per nama marketing. --}}
                    @if($marketingSearch !== '' && $group['marketing_name'] !== $currentMarketing)
                        @php
                            $currentMarketing = $group['marketing_name'];
                            $marketingGroups = $groups->where('marketing_name', $currentMarketing);
                            $marketingInvoiceCount = $marketingGroups->sum(fn ($g) => count($g['invoices']));
                            $marketingCustomerCount = $marketingGroups->pluck('customer_name')->unique()->count();
                        @endphp
                        <h5 class="fw-bold text-[#214589] mt-2 mb-3">
                            <i class="fas fa-user-tie me-1"></i> {{ $currentMarketing }}
                            <small class="text-muted fw-normal">({{ $marketingCustomerCount }} customer, {{ $marketingInvoiceCount }} invoice)</small>
                        </h5>
                    @endif
                    <div class="card mb-4">
                        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <span class="fw-bold">
                                    @if($group['contract'])
                                        <a href="{{ route('marketing.contracts.show', $group['contract']) }}" target="_blank" rel="noopener noreferrer">{{ $group['contract_number'] }}</a>
                                    @else
                                        {{ $group['contract_number'] ?? 'Tanpa Kontrak' }}
                                    @endif
                                </span>
                                <span class="text-muted ms-2">{{ $group['customer_name'] }}</span>
                            </div>
                            <div class="fw-bold text-danger">
                                Total sisa: {{ currency_symbol() }} {{ number_format($group['total_remaining'], 0, ',', '.') }}
                            </div>
                        </div>
                        <div class="card-body">
                            <h6 class="fw-bold mb-2">PIC Kontrak</h6>
                            @if(empty($group['pics']))
                                <p class="text-muted small">Belum ada PIC / TTD customer di kontrak ini.</p>
                            @else
                                <div class="table-responsive mb-3">
                                    <table class="table table-sm table-bordered mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Peran</th>
                                                <th>Nama</th>
                                                <th>Jabatan</th>
                                                <th>Email</th>
                                                <th>Telepon</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($group['pics'] as $pic)
                                                <tr>
                                                    <td>{{ $pic['role'] }}</td>
                                                    <td>{{ $pic['name'] ?: '-' }}</td>
                                                    <td>{{ $pic['position'] ?: '-' }}</td>
                                                    <td>{{ $pic['email'] ?: '-' }}</td>
                                                    <td>{{ $pic['phone'] ?: '-' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif

                            <h6 class="fw-bold mb-2">Invoice Outstanding</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>No. Invoice</th>
                                            <th>Status</th>
                                            <th>Invoice Date</th>
                                            <th>Jatuh Tempo</th>
                                            <th>Periode</th>
                                            <th class="text-end">Grand Total</th>
                                            <th class="text-end">Dibayar</th>
                                            <th class="text-end">Sisa</th>
                                            <th>Diterima Oleh / Pada</th>
                                            <th>Umur Invoice</th>
                                            <th>Follow Up Terakhir</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($group['invoices'] as $row)
                                            @php
                                                $inv = $row['invoice'];
                                                $aging = $row['aging'];
                                                $override = $inv->periodOverrideRange();
                                                $lastFollowUp = $row['last_follow_up'];
                                            @endphp
                                            <tr>
                                                <td><a href="{{ route('finance.invoices.show', $inv->id) }}" target="_blank" rel="noopener noreferrer">{{ $inv->invoice_number }}</a></td>
                                                <td>{{ $inv->status_label ?? ucfirst((string) $inv->invoice_status) }}</td>
                                                <td>{{ $inv->invoice_date ? $inv->invoice_date->format('d/M/Y') : '-' }}</td>
                                                <td>{{ $inv->due_date ? $inv->due_date->format('d/M/Y') : '-' }}</td>
                                                <td>{{ $override ? $override['start']->format('d/M/Y').' - '.$override['end']->format('d/M/Y') : ($inv->period_invoice ?: '-') }}</td>
                                                <td class="text-end">{{ number_format((float) $inv->grand_total, 0, ',', '.') }}</td>
                                                <td class="text-end">{{ number_format((float) $inv->total_paid, 0, ',', '.') }}</td>
                                                <td class="text-end fw-bold">
                                                    {{ number_format($row['remaining'], 0, ',', '.') }}
                                                    @if((float) $inv->dp_applied > 0)
                                                        <small class="d-block fw-normal text-muted">Potongan DP {{ number_format((float) $inv->dp_applied, 0, ',', '.') }}</small>
                                                    @endif
                                                </td>
                                                <td>
                                                    {{ $inv->diterima_oleh ?: '-' }}<br>
                                                    <small class="text-muted">{{ $inv->pada ? $inv->pada->format('d/M/Y H:i') : 'Belum diterima' }}</small>
                                                </td>
                                                <td>
                                                    @if($aging['start'])
                                                        <div class="small text-muted">Dari {{ $aging['start']->format('d/M/Y') }} ({{ $aging['source'] }}) s.d. {{ $aging['today']->format('d/M/Y') }}</div>
                                                        <div class="fw-bold">{{ $aging['text'] }}</div>
                                                    @else
                                                        <span class="text-muted">-</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($lastFollowUp)
                                                        {{ $lastFollowUp->follow_up_date ? $lastFollowUp->follow_up_date->format('d/M/Y') : '-' }}
                                                        @if($lastFollowUp->feedback_label)
                                                            <br><small class="text-muted">{{ $lastFollowUp->feedback_label }}</small>
                                                        @endif
                                                        @if($lastFollowUp->target_date)
                                                            <br><small class="text-muted">Target: {{ $lastFollowUp->target_date->format('d/M/Y') }}</small>
                                                        @endif
                                                    @else
                                                        <span class="text-muted">Belum ada</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endif
        </div>

        @if($hasSearch && ! empty($invoiceChoices) && $canCreateFollowUp)
            <div class="bg-white p-3 border-top rounded-bottom">
                <h5 class="fw-bold text-[#214589] mb-3"><i class="fas fa-phone-volume me-1"></i> Invoice Follow Up</h5>
                @include('finance.invoice-follow-ups.partials.follow-up-form', [
                    'formId' => 'invoiceFollowUpSearchForm',
                    'invoiceChoices' => $invoiceChoices,
                    'feedbackOptions' => $feedbackOptions,
                    'successMode' => 'reload',
                ])
            </div>
        @endif
    </div>
</div>
@endsection

@push('scripts')
<script>
// Mas Roy 8 Des 2026: saran customer / nomor invoice saat mengetik (min. 2 huruf).
document.querySelectorAll('[data-suggest-field]').forEach(function (input) {
    const list = document.getElementById(input.getAttribute('list'));
    let timer = null;
    let lastTerm = '';

    const idInput = input.dataset.suggestId ? document.getElementById(input.dataset.suggestId) : null;

    input.addEventListener('input', function () {
        const term = input.value.trim();
        const chosen = Array.from(list.options).find(function (option) { return option.value === input.value; });
        if (idInput) {
            // Ketik bebas = cari LIKE; pilih saran = satu customer/marketing itu saja.
            idInput.value = chosen ? (chosen.dataset.id || '') : '';
        }
        if (chosen) {
            input.form.submit();
            return;
        }
        clearTimeout(timer);
        if (term.length < 2 || term === lastTerm) {
            return;
        }
        timer = setTimeout(function () {
            lastTerm = term;
            const url = new URL(@json(route('finance.invoice-follow-ups.suggest')), window.location.origin);
            url.searchParams.set('q', term);
            url.searchParams.set('field', input.dataset.suggestField);
            fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (response) { return response.ok ? response.json() : { data: [] }; })
                .then(function (result) {
                    list.innerHTML = '';
                    (result.data || []).forEach(function (item) {
                        const option = document.createElement('option');
                        if (typeof item === 'object') {
                            option.value = item.value;
                            option.label = item.label;
                            option.textContent = item.label;
                            option.dataset.id = item.id;
                        } else {
                            option.value = item;
                        }
                        list.appendChild(option);
                    });
                })
                .catch(function () {});
        }, 250);
    });
});
</script>
@endpush

