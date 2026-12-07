<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $report->title() }}</title>
    <style>
        @page { margin: 18px 18px 26px; }
        /* Helvetica = font bawaan PDF (tak di-embed), file jauh lebih kecil dari DejaVu. */
        body { font-family: Helvetica, Arial, sans-serif; font-size: 8px; color: #1f2937; }
        h1 { font-size: 13px; margin: 0 0 4px; color: #1e3a8a; }
        .meta { font-size: 8px; color: #475569; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #1e3a8a; color: #fff; padding: 4px 5px; text-align: left; font-weight: bold; }
        td { padding: 3px 5px; border-bottom: 0.5px solid #cbd5e1; vertical-align: top; white-space: pre-line; }
        tr.grp td { background: #e0e7ff; color: #1e3a8a; font-weight: bold; }
        tr:nth-child(even) td { background: #f1f5f9; }
        tr.hl td { background: #fef3c7; }
        .num { text-align: right; }
        .footer { position: fixed; bottom: -14px; left: 0; right: 0; font-size: 7px; color: #94a3b8; }
    </style>
</head>
<body>
    <h1>{{ $report->title() }}</h1>
    <div class="meta">
        {{ $report->dateLabel() }}: {{ $filters->displayValue($filters->dateFrom) }} – {{ $filters->displayValue($filters->dateTo) }}
        · Branch: {{ $branchName ?? 'Semua' }}
        @if($filters->search) · Cari: "{{ $filters->search }}" @endif
        · {{ number_format($rows->count(), 0, ',', '.') }} baris
        · Digenerate {{ $generatedAt->format('d/m/Y H:i') }} oleh {{ auth()->user()->name ?? '-' }}
    </div>

    <table>
        <thead>
            @php
                $groupKey = $report->groupColumn();
                $visibleColumns = array_filter($report->columns(), fn ($key) => $key !== $groupKey, ARRAY_FILTER_USE_KEY);
                $previousGroup = null;
            @endphp
            <tr>
                <th class="num">No</th>
                @foreach($visibleColumns as $key => $label)
                    <th class="{{ in_array($key, $report->numericColumns(), true) ? 'num' : '' }}">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $index => $row)
                @if($groupKey && ($index === 0 || ($row[$groupKey] ?? null) !== $previousGroup))
                    <tr class="grp"><td colspan="{{ count($visibleColumns) + 1 }}">{{ $row[$groupKey] ?? '-' }}</td></tr>
                    @php($previousGroup = $row[$groupKey] ?? null)
                @endif
                <tr class="{{ $report->highlightRow($row) ? 'hl' : '' }}">
                    <td class="num">{{ $index + 1 }}</td>
                    @foreach($visibleColumns as $key => $label)
                        <td class="{{ in_array($key, $report->numericColumns(), true) ? 'num' : '' }}">{{ $row[$key] ?? '-' }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visibleColumns) + 1 }}">Tidak ada data untuk filter ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">Aroma ERP · {{ $report->title() }}</div>
</body>
</html>
