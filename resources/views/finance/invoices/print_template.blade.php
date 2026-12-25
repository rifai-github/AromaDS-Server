<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        @page {
            margin: 30px 36px 30px 36px;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 13px;
            color: #111;
        }

        .page-break {
            page-break-after: always;
        }

        /* ===== Letterhead ===== */
        .letterhead {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 28px;
        }

        .letterhead td {
            vertical-align: top;
        }

        .logo {
            width: 70px;
        }

        .company-name {
            font-size: 12px;
            font-weight: bold;
            text-align: right;
            line-height: 1.25;
        }

        .doc-title {
            font-size: 18px;
            font-weight: bold;
            text-align: center;
            margin: 24px 0 0 40x;
        }

        .header-qr {
            text-align: right;
            margin-top: 6px;
        }

        .header-qr img,
        .header-qr svg {
            width: 50px;
            height: 50px;
        }

        /* ===== Info block ===== */
        .info-wrap {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }

        .info-wrap>tbody>tr>td {
            vertical-align: top;
        }

        .info-left {
            width: 54%;
            padding-right: 22px;
        }

        .info-right {
            width: 46%;
        }

        .info-left .lbl {
            font-size: 10px;
        }

        .info-left .party-name {
            font-size: 10px;
            font-weight: bold;
            margin: 4px 0 6px;
        }

        .info-left .party-addr {
            line-height: 1.1;
            font-size: 10px;
            margin-bottom: 12px;
        }

        .meta-table {
            width: 100%;
            border-collapse: collapse;
        }

        .meta-table td {
            padding: 2px 0;
            vertical-align: top;
            font-size: 10px;
        }

        .meta-label {
            width: 110px;
        }

        .meta-sep {
            width: 12px;
            font-weight: bold;
        }

        /* ===== Items table ===== */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
        }

        .items-table thead th {
            border-top: 2px solid #222;
            border-bottom: 2px solid #222;
            padding: 8px 6px;
            font-size: 10px;
            font-weight: bold;
            text-align: left;
        }

        .items-table td {
            padding: 3px 3px;
            vertical-align: top;
            font-size: 10px;
        }

        .items-table tr.building-row td {
            padding-top: 10px;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 10px;
        }

        /* ===== Totals ===== */
        .totals-wrap {
            width: 100%;
            border-collapse: collapse;
            margin-top: 16px;
        }

        .totals-wrap td {
            vertical-align: top;
        }

        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }

        .totals-table td {
            padding: 3px 3px;
            font-size: 10px;
        }

        .totals-table .t-label {
            text-align: right;
            font-weight: bold;
        }

        .totals-table .t-sep {
            width: 12px;
            text-align: center;
            font-weight: bold;
        }

        .totals-table .t-value {
            text-align: right;
            width: 120px;
        }

        .rule-top td {
            border-top: 2px solid #777;
            padding: 0;
            height: 0;
        }

        .rule-bottom td {
            border-bottom: 2px solid #777;
            padding: 0;
            height: 0;
        }

        .terbilang {
            font-size: 10px;
            padding-top: 3px;
        }

        .terbilang .t-key {
            font-weight: bold;
        }

        /* ===== Payment ===== */
        .payment-info {
            margin-top: 32px;
            line-height: 1;
            font-size: 10px;
        }

        .payment-info-title {
            font-weight: bold;
            margin-bottom: 6px;
        }

        .payment-info-row {
            margin-bottom: 2px;
        }

        .payment-email a {
            color: #1a56db;
            text-decoration: none;
        }

        .generated-note {
            margin-top: 26px;
            border-top: 1px solid #aaa;
            padding-top: 10px;
            text-align: center;
            color: #888;
            font-size: 10px;
            font-weight: bold;
        }

        .center {
            text-align: center;
        }

        .right {
            text-align: right;
        }

        /* ===== Bottom-pin wrapper =====
         * Forces the totals/payment/footer block to the bottom of the page on short
         * invoices (empty spacer row eats the remaining height), while staying purely
         * in normal flow so it never overlaps table rows on multi-page invoices.
         */
        .bottom-spacer {
            line-height: 0;
            font-size: 0;
        }

        /* ===== Footer ===== */
        .page-footer {
            margin-top: 14px;
        }

        .footer-grid {
            width: 100%;
            border-collapse: collapse;
        }

        .footer-grid td {
            vertical-align: bottom;
        }

        .find-us {
            font-size: 8px;
            font-weight: bold;
            line-height: 1;
        }

        .find-us img,
        .find-us svg {
            width: 70px;
            height: 70px;
            margin-top: 3px;
        }

        .footer-center {
            text-align: center;
            font-size: 8px;
            color: #777;
            line-height: 1;
        }

        .footer-center .iso-line {
            font-weight: bold;
            color: #333;
            font-size: 8px;
        }

        .footer-center .branch-line {
            color: #9a9a9a;
        }

        .seal-cell {
            width: 96px;
            text-align: right;
        }

        .seal-img {
            width: 92px;
            height: auto;
        }

        .footer-meta {
            width: 100%;
            border-collapse: collapse;
            font-size: 8px;
            color: #555;
            font-weight: bold;
            margin-top: 8px;
        }

        .footer-meta td {
            padding-top: 4px;
        }
    </style>
</head>

<body>
    @php
        $company = \App\Models\Company::first();
        $taxCodeRule = $invoice->tax_code
            ? \App\Models\FinanceTaxCode::where('code', $invoice->tax_code)->first()
            : null;
        $showTaxRow = $invoice->tax_amount > 0 || ($taxCodeRule && $taxCodeRule->hasZeroTaxPrint());

        $invoiceBranch = $invoice->resolvedInvoiceBranch();

        $billingGroup = $invoice->billingGroup ?: $invoice->contract?->billingGroup;
        $contractVirtualAccount = trim(
            (string) ($invoice->contract?->virtual_account ?: $invoice->contractById?->virtual_account ?: ''),
        );
        $rawPaymentAccount = trim(
            (string) ($contractVirtualAccount ?:
            $invoice->virtual_account_number ?:
            $billingGroup?->virtual_account_number ?:
            ''),
        );
        $paymentMethod = trim((string) ($invoice->payment_method ?: $billingGroup?->payment_method ?: ''));
        $paymentBankName = trim((string) ($billingGroup?->bank_name ?: ''));
        $paymentAccountName = '';
        $paymentAccountNumber = '';

        if ($rawPaymentAccount !== '') {
            if (preg_match('/^\s*(?:(.*?)\s*-\s*)?(.*?)\s*\((.*?)\)\s*$/', $rawPaymentAccount, $matches)) {
                $parsedBankName = trim((string) ($matches[1] ?? ''));
                $paymentAccountName = trim((string) ($matches[2] ?? ''));
                $paymentAccountNumber = trim((string) ($matches[3] ?? ''));

                if ($parsedBankName !== '') {
                    $paymentBankName = $parsedBankName;
                }
            } else {
                $paymentAccountNumber = $rawPaymentAccount;
            }
        }

        $bankPayment = null;
        if ($paymentAccountNumber !== '' && \Illuminate\Support\Facades\Schema::hasTable('bank_payments')) {
            $bankPayment = \App\Models\BankPayment::with('bank')
                ->where('account_number', $paymentAccountNumber)
                ->first();
        }

        if (!$bankPayment && $paymentAccountNumber === '' && $invoice->customer?->defaultBankPayment) {
            $bankPayment = $invoice->customer->defaultBankPayment;
        }

        $companyVirtualAccount = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('company_virtual_accounts') && $invoice->customer) {
            $companyVirtualAccountQuery = function () use ($invoice) {
                $customerName = trim((string) ($invoice->customer?->name ?? ''));

                return \App\Models\CompanyVirtualAccount::with('bankPayment.bank')
                    ->where('is_active', true)
                    ->where(function ($query) use ($invoice, $customerName) {
                        $query->where('customer_id', $invoice->customer_id);

                        if ($customerName !== '') {
                            $query
                                ->orWhere('account_name', $customerName)
                                ->orWhere('account_name', 'like', "%{$customerName}%")
                                ->orWhere('description', 'like', "%{$customerName}%");
                        }
                    })
                    ->orderByDesc('updated_at')
                    ->orderByDesc('created_at');
            };

            if ($contractVirtualAccount !== '') {
                $companyVirtualAccount = \App\Models\CompanyVirtualAccount::with('bankPayment.bank')
                    ->where('account_number', $contractVirtualAccount)
                    ->where('is_active', true)
                    ->first();
            }

            if ($bankPayment) {
                $companyVirtualAccount =
                    $companyVirtualAccount ?:
                    $companyVirtualAccountQuery()->where('bank_payment_id', $bankPayment->id)->first();
            }

            $companyVirtualAccount = $companyVirtualAccount ?: $companyVirtualAccountQuery()->first();
        }

        if ($companyVirtualAccount) {
            $bankPayment = $companyVirtualAccount->bankPayment ?: $bankPayment;
            $paymentAccountName = trim((string) ($companyVirtualAccount->account_name ?: $paymentAccountName));
            $paymentAccountNumber =
                $contractVirtualAccount !== '' && $contractVirtualAccount !== trim((string) $companyVirtualAccount->account_number)
                    ? $contractVirtualAccount
                    : $companyVirtualAccount->full_account_number;
        }

        // Pak Hengky 23 Des 2026: bank payment selain VA default mencetak VA DAN rekening terpilih,
        // dan nama bank di baris VA mengikuti bank VA, bukan bank Billing Group.
        $selectedBank = $billingGroup && \Illuminate\Support\Facades\Schema::hasTable('bank_payments')
            ? $billingGroup->selectedBankPayment()
            : null;
        $selectedBank = $selectedBank?->is_default_va ? null : $selectedBank;
        $printsSelectedBank = $selectedBank && $paymentAccountNumber === trim((string) $selectedBank->account_number);
        $selectedBankLines = $selectedBank && !$printsSelectedBank ? $selectedBank->printLines() : [];
        if ($companyVirtualAccount || $selectedBankLines) {
            $paymentBankName = '';
        }

        if ($bankPayment) {
            $bankNameFromModel = trim((string) ($bankPayment->bank?->bank_name ?: $bankPayment->bank?->name ?: ''));
            $paymentBankName = $paymentBankName ?: $bankNameFromModel;
            $paymentAccountName = $paymentAccountName ?: trim((string) $bankPayment->account_name);
            $paymentAccountNumber = $paymentAccountNumber ?: trim((string) $bankPayment->account_number);
        }

        $paymentAccountName = $paymentAccountName ?: trim((string) ($company->name ?? ''));
        $paymentBranchName = trim((string) ($bankPayment?->branch_name ?? ''));
        $paymentAddress = trim((string) ($bankPayment?->address ?? ''));
        $displayBankName = trim(preg_replace('/^bank\s+/i', '', $paymentBankName));
        $isVirtualAccount =
            !$printsSelectedBank &&
            (str_starts_with(strtolower($paymentMethod), 'va_') ||
                str_contains(strtolower($paymentMethod), 'virtual') ||
                (bool) ($bankPayment?->is_default_va ?? false));
        $paymentNumberLabel = $isVirtualAccount ? 'Virtual Account Bank' : 'Nomor Rekening Bank';
        $paymentNumberLabel .= $displayBankName !== '' ? ' ' . $displayBankName : '';
        $bankBranchLine = trim(
            ($displayBankName !== '' ? 'Bank ' . $displayBankName : 'Bank') .
                ($paymentBranchName !== '' ? ' ' . $paymentBranchName : ''),
        );
        $hasPaymentInfo =
            $paymentAccountNumber !== '' ||
            $paymentBankName !== '' ||
            $paymentBranchName !== '' ||
            $paymentAddress !== '';

        /* ===== Company identity for header/footer ===== */
        $companyName = strtoupper(trim((string) ($company->name ?? 'PT. PINK SERVICES INDONESIA')));
        $companyAddress = trim(
            (string) ($company->address ??
                'Komplek Kedoya Center Blok C 8- 9 Jl. Raya Pejuangan No. 1 Kebon Jeruk. Jakarta 11530, Indonesia.'),
        );
        $companyPhone = trim((string) ($company->phone ?? '+62 811-9350-083'));
        $companyEmail = trim((string) ($company->email ?? 'invoice@adsscent.com'));
        $companyWebsite = trim((string) ($company->website ?? 'www.adsscent.com'));
        $headOfficeLine = trim(
            collect([
                $companyAddress ? 'Head Office :  ' . $companyAddress : null,
                $companyPhone ? 'Whatsapp: ' . $companyPhone : null,
            ])
                ->filter()
                ->implode('  '),
        );

        /* ===== NPWP / NIK / Bill To: snapshot saat invoice terbit (UAT 24 Nov 2026) =====
         * Tidak lagi dibaca langsung dari master Customer Tax / Customer, supaya perubahan master
         * di tengah penagihan tidak mengubah invoice yang sudah terbit. Disegarkan lewat Reload Tax.
         */
        $npwpNumber = trim((string) ($invoice->npwp_number ?? ''));
        $nikNumber = trim((string) ($invoice->nik_number ?? ''));

        /* ===== Bill To / Shipment addresses ===== */
        $billToName = trim((string) ($invoice->bill_to_name ?: ($invoice->customer->name ?? '-')));
        $invoiceBillingAddress = trim((string) ($invoice->billing_address ?: $billingGroup?->billingAddressText() ?: $invoice->customer?->address ?: '-'));
        // Training 9 Des 2026: Bill To = Alamat Penagihan Pajak (NPWP) billing group kontrak,
        // Invoice Shipment to = Alamat Penagihan billing group (bukan alamat gedung).
        $billToAddress = trim((string) ($billingGroup?->npwp_address ?: $invoiceBillingAddress));

        $shipmentAddress = $invoiceBillingAddress;

/* ===== Periode: "N dari Total (range start - end)" (UAT 24 Nov 2026) ===== */
// Training 9 Des 2026 15.13: di print tanpa kata "range", mis. "1 dari 4 (2 December 2026 - 1 January 2027)".
$periodeText = trim(preg_replace('/\brange\s+/', '', $invoice->periodRangeText()));
$periodeText = ($periodeText !== '' ? $periodeText : '-').($invoice->isDownPaymentInvoice() ? ' - Down Payment' : '');

/* ===== Terbilang (spell amount in Indonesian) ===== */
$terbilang = function ($number) use (&$terbilang) {
    $number = (int) abs($number);
    $words = [
        '',
        'satu',
        'dua',
        'tiga',
        'empat',
        'lima',
        'enam',
        'tujuh',
        'delapan',
        'sembilan',
        'sepuluh',
        'sebelas',
    ];

    if ($number < 12) {
        return $words[$number];
    } elseif ($number < 20) {
        return trim($terbilang($number - 10) . ' belas');
    } elseif ($number < 100) {
        return trim($terbilang(intdiv($number, 10)) . ' puluh ' . $terbilang($number % 10));
    } elseif ($number < 200) {
        return trim('seratus ' . $terbilang($number - 100));
    } elseif ($number < 1000) {
        return trim($terbilang(intdiv($number, 100)) . ' ratus ' . $terbilang($number % 100));
    } elseif ($number < 2000) {
        return trim('seribu ' . $terbilang($number - 1000));
    } elseif ($number < 1000000) {
        return trim($terbilang(intdiv($number, 1000)) . ' ribu ' . $terbilang($number % 1000));
    } elseif ($number < 1000000000) {
        return trim($terbilang(intdiv($number, 1000000)) . ' juta ' . $terbilang($number % 1000000));
    } elseif ($number < 1000000000000) {
        return trim($terbilang(intdiv($number, 1000000000)) . ' milyar ' . $terbilang($number % 1000000000));
    }
    return trim($terbilang(intdiv($number, 1000000000000)) . ' triliun ' . $terbilang($number % 1000000000000));
};
// Invoice CI: yang ditagih hanya sisa setelah potongan DP.
$terbilangText = strtoupper(trim(preg_replace('/\s+/', ' ', $terbilang($invoice->payableAmount()))) ?: 'nol') . '  '.\App\Support\AppCurrency::word();

/* ===== Logo (base64) ===== */
$logoPath = public_path('images/logo.png');
$logoSrc = asset('images/logo.png');
if (file_exists($logoPath)) {
    $logoType = pathinfo($logoPath, PATHINFO_EXTENSION);
    $logoSrc = 'data:image/' . $logoType . ';base64,' . base64_encode(file_get_contents($logoPath));
}

/* ===== ISO / Otabu / IAS certification seal (base64) ===== */
$sealPath = public_path('certified-company.png');
$sealSrc = null;
if (file_exists($sealPath)) {
    $sealType = pathinfo($sealPath, PATHINFO_EXTENSION);
    $sealSrc = 'data:image/' . $sealType . ';base64,' . base64_encode(file_get_contents($sealPath));
}

/* ===== QR codes =====
 * Rendered as PNG data-URIs via bacon-qr-code matrix + GD. DomPDF v3 does NOT
 * render bacon's inline SVG (nested fractional transforms), and PNG output needs
         * imagick which is unavailable here — so we rasterize the matrix with GD directly.
         */
        $qrPng = function (string $data, int $size): ?string {
            try {
                $matrix = \BaconQrCode\Encoder\Encoder::encode(
                    $data,
                    \BaconQrCode\Common\ErrorCorrectionLevel::valueOf('M'),
                )->getMatrix();

                $count = $matrix->getWidth();
                $scale = max(1, (int) floor($size / $count));
                $img = max($count * $scale, $count);

                $im = imagecreatetruecolor($img, $img);
                $white = imagecolorallocate($im, 255, 255, 255);
                $black = imagecolorallocate($im, 0, 0, 0);
                imagefilledrectangle($im, 0, 0, $img, $img, $white);

                for ($y = 0; $y < $count; $y++) {
                    for ($x = 0; $x < $count; $x++) {
                        if ($matrix->get($x, $y)) {
                            imagefilledrectangle(
                                $im,
                                $x * $scale,
                                $y * $scale,
                                ($x + 1) * $scale - 1,
                                ($y + 1) * $scale - 1,
                                $black,
                            );
                        }
                    }
                }

                ob_start();
                imagepng($im);
                $png = ob_get_clean();
                imagedestroy($im);

                return 'data:image/png;base64,' . base64_encode($png);
            } catch (\Throwable $e) {
                return null;
            }
        };

        $qrHeaderSrc = $qrPng($invoice->invoice_number ?: 'INVOICE', 78);
        $qrFooterSrc = $qrPng($companyWebsite !== '' ? $companyWebsite : 'https://www.adsscent.com', 56);

        /* ===== Group rental rows by building ===== */
        $billingLines = $invoice->billingLines();
        $rentalGroups = $billingLines->groupBy(fn($line) => trim((string) ($line['detail']->building_name ?? '')));
        $displayedRentalNames = $invoice->invoiceRentalDetails->pluck('rental_name')->filter()->toArray();

        /* Kolom Item & penggabungan per alias + ruangan: lihat Invoice::billingLines(). */
        $invoicePriceBasis = $invoice->priceBasis();

        /* ===== Bottom-pin spacer height =====
         * Pushes totals/payment/footer to the bottom of the page on short invoices.
         * Estimated from row counts since DomPDF v3.1.2 ignores `height` on <table>/<div>
         * when content is shorter — only an explicit pixel value on a plain block works.
         * Page content area ≈ 1063px (A4 @96dpi minus 30px top/bottom margins).
         */
        $buildingGroupCount = $rentalGroups->filter(fn ($g, $name) => trim((string) $name) !== '')->count();
        $itemRowCount = $billingLines->count()
            + $invoice->invoiceDetails->filter(fn ($i) => !in_array($i->description, $displayedRentalNames) && $i->description)->count();
        $extraTotalsRowCount = ($invoice->discount_amount > 0 ? 1 : 0) + ($showTaxRow ? 1 : 0) + ((float) $invoice->dp_applied > 0 ? 3 : 0);
        $estimatedContentHeight = 215 // letterhead + bill-to/meta block
            + 40 // items table header
            + ($buildingGroupCount * 28)
            + ($itemRowCount * 38)
            + ($extraTotalsRowCount * 22)
            + (count($selectedBankLines) * 16)
            + 250; // totals + terbilang + payment-info + period line + generated-note + footer block itself
        $bottomSpacerHeight = max(0, 900 - $estimatedContentHeight);
    @endphp

    <!-- ===== Letterhead ===== -->
    <table class="letterhead">
        <tr>
            <td style="width: 26%;">
                <img src="{{ $logoSrc }}" class="logo" alt="Logo" onerror="this.style.display='none'">
            </td>
            <td style="width: 42%;">
                <div class="doc-title">CUSTOMER INVOICE</div>
            </td>
            <td style="width: 32%;">
                <div class="company-name">{{ $companyName }}</div>
                <div class="header-qr">
                    @if ($qrHeaderSrc)
                        <img src="{{ $qrHeaderSrc }}" alt="QR">
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <!-- ===== Info block ===== -->
    <table class="info-wrap">
        <tr>
            <td class="info-left">
                <div class="lbl">Bill To&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;:</div>
                <div class="party-name">{{ strtoupper($billToName) }}</div>
                <div class="party-addr">{{ $billToAddress }}</div>

                <div class="lbl">Invoice Shipment to :</div>
                <div class="party-addr">{{ $shipmentAddress }}</div>
            </td>
            <td class="info-right">
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Invoice Number</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $invoice->invoice_number }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Invoice Date</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $invoice->invoice_date ? $invoice->invoice_date->format('j F Y') : '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Contract Number</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $invoice->contract_number ?: $invoice->contract?->contract_number ?? '-' }}</td>
                    </tr>
                    {{-- UAT 19 Nov: Customer PO Number dari kontrak (salinan di invoice menang bila ada). --}}
                    {{-- Blok @php (bukan inline @php(...)): inline ditelan sampai @endphp berikutnya dan merusak template. --}}
                    @php $customerPoNumber = trim((string) ($invoice->po_number ?: $invoice->contract?->po_number)); @endphp
                    @if($customerPoNumber !== '')
                    <tr>
                        <td class="meta-label">Customer PO</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $customerPoNumber }}</td>
                    </tr>
                    @endif
                    <tr>
                        <td class="meta-label">NPWP</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $npwpNumber !== '' ? $npwpNumber : '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">NIK</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $nikNumber !== '' ? $nikNumber : '-' }}</td>
                    </tr>
                    {{-- Training 9 Des 2026: periode di header, di bawah NIK. --}}
                    <tr>
                        <td class="meta-label">Period</td>
                        <td class="meta-sep">:</td>
                        <td>{{ $periodeText }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- ===== Items table ===== -->
    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 18%;">Reference</th>
                <th style="width: 22%;">Item</th>
                {{-- AR 16 Des 2026: kolom Qty hanya untuk basis harga per rental. --}}
                <th style="width: {{ $invoicePriceBasis === 'room' ? 37 : 30 }}%;">Room</th>
                @if ($invoicePriceBasis !== 'room')
                <th style="width: 7%;" class="center">Qty</th>
                @endif
                <th style="width: 11%;" class="right">Price</th>
                <th style="width: 12%;" class="right">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rentalGroups as $buildingName => $rentals)
                @if (trim((string) $buildingName) !== '')
                    <tr class="building-row">
                        <td></td>
                        <td colspan="{{ $invoicePriceBasis === 'room' ? 4 : 5 }}">{{ $buildingName }}</td>
                    </tr>
                @endif
                @foreach ($rentals as $line)
                    <tr>
                        <td>{{ $line['detail']->job_no ?: '-' }}</td>
                        <td>{{ $line['item_label'] }}</td>
                        <td>{{ $line['room_name'] ?? '-' }}</td>
                        @if ($invoicePriceBasis !== 'room')
                        <td class="center">{{ number_format($line['quantity'], 0) }}</td>
                        @endif
                        <td class="right">{{ number_format($line['unit_price'], 0) }}</td>
                        <td class="right">{{ number_format($line['total_price'], 0) }}</td>
                    </tr>
                @endforeach
            @empty
            @endforelse

            @foreach ($invoice->invoiceDetails as $item)
                @php
                    // Skip rows already represented by a rental detail (legacy duplicate records).
                    $isDuplicate = in_array($item->description, $displayedRentalNames);
                @endphp
                @if (!$isDuplicate && $item->description)
                    <tr>
                        <td>-</td>
                        <td>{{ $item->description }}</td>
                        <td>-</td>
                        @if ($invoicePriceBasis !== 'room')
                        <td class="center">{{ number_format($item->quantity, 0) }}</td>
                        @endif
                        <td class="right">{{ number_format($item->unit_price, 0) }}</td>
                        <td class="right">{{ number_format($item->total_price, 0) }}</td>
                    </tr>
                @endif
            @endforeach
        </tbody>
    </table>

    <!-- ===== Bottom-pin spacer: pushes totals/payment/footer to page bottom on short invoices ===== -->
    @if ($bottomSpacerHeight > 0)
        <div class="bottom-spacer" style="height: {{ $bottomSpacerHeight }}px;">&nbsp;</div>
    @endif

    <!-- ===== Totals ===== -->
    <table class="totals-wrap">
        <tr class="rule-top">
            <td></td>
            <td></td>
        </tr>
        <tr>
            <td style="width: 50%; vertical-align: top;">&nbsp;</td>
            <td style="width: 50%;">
                <table class="totals-table">
                    <tr>
                        <td class="t-label">TOTAL</td>
                        <td class="t-sep">:</td>
                        <td class="t-value">{{ number_format($invoice->subtotal, 0) }}</td>
                    </tr>
                    @if ($invoice->discount_amount > 0)
                        <tr>
                            <td class="t-label">DISCOUNT</td>
                            <td class="t-sep">:</td>
                            <td class="t-value">-{{ number_format($invoice->discount_amount, 0) }}</td>
                        </tr>
                    @endif
                    @if ($showTaxRow)
                        <tr>
                            <td class="t-label">PPN</td>
                            <td class="t-sep">:</td>
                            <td class="t-value">{{ number_format($invoice->tax_amount, 0) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
        <tr class="rule-bottom">
            <td></td>
            <td></td>
            <td></td>
        </tr>
        <td class="terbilang">
            <span class="t-key">Terbilang</span>&nbsp;&nbsp;:&nbsp;&nbsp;{{ $terbilangText }}
        </td>
        <td>
            <table class="totals-table">
                <tr>
                    <td class="t-label">GRAND TOTAL</td>
                    <td class="t-sep">:</td>
                    <td class="t-value">{{ number_format($invoice->grand_total, 0) }}</td>
                </tr>
                @if ((float) $invoice->dp_applied > 0)
                    <tr>
                        <td class="t-label">DOWN PAYMENT</td>
                        <td class="t-sep">:</td>
                        <td class="t-value">-{{ number_format((float) $invoice->dp_applied, 0) }}</td>
                    </tr>
                    <tr>
                        <td class="t-label">SISA TAGIHAN</td>
                        <td class="t-sep">:</td>
                        <td class="t-value">{{ number_format($invoice->payableAmount(), 0) }}</td>
                    </tr>
                    <tr>
                        <td colspan="3" class="t-label" style="font-weight: normal;">DP: {{ $invoice->dpAllocations->map->dpNumber()->implode(', ') }}</td>
                    </tr>
                @endif
            </table>
        </td>
    </table>

    <!-- ===== Payment info ===== -->
    @if ($hasPaymentInfo)
        <div class="payment-info">
            @if ($paymentAccountName)
                <div class="payment-info-title">Payment to : {{ $paymentAccountName }}</div>
            @endif
            @if ($paymentAccountNumber)
                <div class="payment-info-row">{{ $paymentNumberLabel }} : {{ $paymentAccountNumber }}</div>
            @endif
            @if ($paymentBranchName || $paymentBankName)
                <div class="payment-info-row">{{ $bankBranchLine }}</div>
            @endif
            @if ($paymentAddress)
                <div class="payment-info-row">{{ $paymentAddress }}</div>
            @endif
            @foreach ($selectedBankLines as $bankLine)
                <div class="payment-info-row" @if ($loop->first) style="margin-top: 8px;" @endif>{{ $bankLine }}</div>
            @endforeach
            @if ($companyEmail)
                <div class="payment-info-row payment-email" style="margin-top: 16px;">Email:&nbsp; <a
                        href="mailto:{{ $companyEmail }}">{{ $companyEmail }}</a></div>
            @endif
        </div>
    @endif

    <div class="generated-note">
        This Invoice Report was generated on {{ now()->format('d M Y H:i:s') }} and is valid without the signature and
        seal.
    </div>

    <div class="generated-note"></div>
    <!-- ===== Fixed footer ===== -->
    <div class="page-footer">
        @include('pdf.partials.identity-footer')
        <table class="footer-meta">
            <tr>
                <td style="text-align: left;">{{ now()->format('d M Y H:i:s') }}</td>
                <td style="text-align: right;">&nbsp;</td>
            </tr>
        </table>
    </div>
</body>

</html>
