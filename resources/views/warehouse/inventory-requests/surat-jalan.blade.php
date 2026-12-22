{{-- Pak Hengky 22 Des 2026: surat jalan Inventory Request, format dari Excel beliau. Pengirim tetap (gudang pusat). --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Surat Jalan - {{ $inventoryRequest->request_number }}</title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; font-size: 10pt; line-height: 1.4; color: #000; background: #fff; }
        .sheet { max-width: 190mm; margin: 0 auto; padding: 4px 0; }
        .parties { display: flex; gap: 24px; margin-bottom: 14px; }
        .parties > div { flex: 1; }
        .doc { margin-bottom: 14px; }
        .doc strong { display: block; }
        .items { width: 100%; border-collapse: collapse; }
        .items th, .items td { border: 1px solid #000; padding: 4px 6px; text-align: left; vertical-align: top; }
        .items thead { display: table-header-group; }
        .items tr { page-break-inside: avoid; }
        .items .qty { text-align: right; width: 60px; }
        .items .remark { width: 40%; }
        .print-button { position: fixed; top: 16px; right: 16px; padding: 8px 16px; background: #007bff; color: #fff; border: none; border-radius: 5px; cursor: pointer; }
        @media print { .no-print { display: none !important; } }
    </style>
</head>
<body>
    <button class="print-button no-print" onclick="window.print()">Cetak</button>

    <div class="sheet">
        <div class="parties">
            <div>
                <div>Pengirim:</div>
                <strong>PT Pink Services Indonesia</strong>
                <div>Pergudangan Taman Tekno</div>
                <div>Blok H12/18</div>
                <div>Setu, Kec. Setu</div>
                <div>Kota Tangerang Selatan, Banten 15314</div>
            </div>
            <div>
                <div>Penerima:</div>
                <strong>PT Pink Services Indonesia ({{ $branch?->name ?? '-' }})</strong>
                {{-- Pak Hengky 22 Des 17.04: alamat gudang tujuan, bukan branch. --}}
                <div>{!! nl2br(e($inventoryRequest->warehouse?->address)) !!}</div>
                @foreach($pics as $pic)
                <div>{{ $pic->user?->name }}{{ $pic->phone ? " ({$pic->phone})" : '' }}</div>
                @endforeach
            </div>
        </div>

        <div class="doc">
            <strong>{{ $inventoryRequest->request_number }}</strong>
            {{ $inventoryRequest->processed_date?->locale('id')->translatedFormat('j F Y') }}
        </div>

        <table class="items">
            <thead>
                <tr><th>Nama Barang</th><th class="qty">Qty</th><th class="remark">Remark</th></tr>
            </thead>
            <tbody>
                @foreach($items as $item)
                <tr>
                    <td>{{ $item->product?->name ?? '-' }}</td>
                    <td class="qty">{{ number_format($item->issued_qty, 0, ',', '.') }}</td>
                    <td>{{ $item->notes }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</body>
</html>
