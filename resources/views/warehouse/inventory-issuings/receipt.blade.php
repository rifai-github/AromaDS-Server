@php
    // Hengky 10 Des 2026 15.10 + 15.16: receipt sederhana, hemat kertas - tanpa judul, kotak, logo,
    // dan tanda tangan penerima/penyerah. Isi: nomor WI + tanggal, nomor job, customer, gedung, item.
    $relatedJobs = collect($relatedJobs ?? []);
    $jobNumbers = $relatedJobs->pluck('job_number')->filter()->unique()->implode(', ');
    $customerNames = $relatedJobs->pluck('company_name')->filter()->unique()->implode(', ');
    $buildingNames = $relatedJobs
        ->map(fn ($job) => $job->building->building_name ?? $job->building_name)
        ->filter()->unique()->implode(', ');
    $issueDate = $issuing->issue_date
        ? \Carbon\Carbon::parse($issuing->issue_date)->locale('id')->translatedFormat('j M Y')
        : null;
@endphp

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Receipt - {{ $issuing->issuing_number }}</title>
    <style>
        @page { size: A4 portrait; margin: 8mm; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; font-size: 10pt; line-height: 1.35; color: #000; background: #fff; }
        .receipt { max-width: 520px; padding: 4px 0; }
        .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 6px; }
        .doc-number { font-weight: bold; margin-bottom: 6px; }
        .info { border-collapse: collapse; }
        .info td { padding: 0 8px 1px 0; vertical-align: top; }
        .items { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .items td { padding: 1px 0; vertical-align: top; }
        .items .qty { text-align: right; width: 50px; }
        .print-button { position: fixed; top: 16px; right: 16px; padding: 8px 16px; background: #007bff; color: #fff; border: none; border-radius: 5px; cursor: pointer; }
        @media print { .no-print { display: none !important; } }
    </style>
</head>
<body>
    <button class="print-button no-print" onclick="window.print()">🖨️ Print Receipt</button>

    <div class="receipt">
        <div class="head">
            <div>
                <div class="doc-number">{{ $issuing->issuing_number }}@if($issueDate) ({{ $issueDate }})@endif</div>
                <table class="info">
                    @if($jobNumbers !== '')
                        <tr><td colspan="2">{{ $jobNumbers }}</td></tr>
                    @endif
                    <tr><td>Customer:</td><td>{{ $customerNames !== '' ? $customerNames : '-' }}</td></tr>
                    <tr><td>Building:</td><td>{{ $buildingNames !== '' ? $buildingNames : '-' }}</td></tr>
                </table>
            </div>
            <div>{!! QrCode::size(80)->generate(route('warehouse.inventory-issuings.show', $issuing->id)) !!}</div>
        </div>

        <table class="items">
            @forelse ($issuing->items as $item)
                <tr>
                    <td>{{ $item->product->name ?? 'Unknown Product' }}</td>
                    <td class="qty">{{ number_format($item->quantity_requested, 0) }}</td>
                </tr>
            @empty
                <tr><td colspan="2">-</td></tr>
            @endforelse
        </table>
    </div>
</body>
</html>
