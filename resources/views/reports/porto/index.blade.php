@extends('layouts.app')

@section('title', 'Report Porto')
@section('breadcrumb', 'Home / Report / Porto')

@section('content')
<style>
    .po-card { background: #fff; border-radius: 10px; box-shadow: 0 1px 3px rgba(0,0,0,.1); margin-bottom: 16px; }
    .po-head { padding: 16px 20px; border-bottom: 2px solid #1e3a8a; }
    .po-head h2 { margin: 0; font-size: 18px; color: #1e3a8a; font-weight: 700; }
    .po-head p { margin: 4px 0 0; color: #64748b; font-size: 13px; max-width: 820px; line-height: 1.45; }
    .po-form { padding: 14px 20px; display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }
    .po-form label { display: block; font-size: 12px; color: #475569; font-weight: 600; margin-bottom: 4px; }
    .po-form input, .po-form select { padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; min-width: 150px; background: #fff; }
    .po-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; text-decoration: none; border: 0; cursor: pointer; background: #1e3a8a; color: #fff; }
    .po-btn[disabled] { opacity: .5; cursor: not-allowed; }
    .po-btn-excel { background: #15803d; }
    .po-alert { margin: 12px 20px 0; padding: 10px 14px; border-radius: 6px; font-size: 13px; }
    .po-alert-error { background: #fdecec; border: 1px solid #f2a7a7; color: #7f1d1d; }
    .po-alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
    .po-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .po-table th { background: #1e3a8a; color: #fff; padding: 10px 12px; text-align: left; white-space: nowrap; }
    .po-table td { padding: 9px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
</style>

@php
    $periodLabels = ['monthly' => 'Bulanan', 'quarterly' => 'Kuartal', 'yearly' => 'Tahunan'];
    $statusLabels = ['queued' => 'Menunggu', 'running' => 'Diproses', 'done' => 'Selesai', 'failed' => 'Gagal'];
@endphp

<div class="po-card">
    <div class="po-head">
        <h2>Report Porto</h2>
        <p>Portofolio unit dari data Catalyst (query PF-B/PF-C): Active (kontrak &ge; 12 bulan), Job Order (&lt; 12 bulan), Suspend dan Remove, per Departemen, Marketing dan Cabang Gedung. Kontrak yang sudah di-renew tidak dihitung. Satu bulan butuh sekitar 15 menit, jadi file dibuat di belakang lalu diunduh dari daftar di bawah.</p>
    </div>
    @if (session('error'))
        <div class="po-alert po-alert-error">{{ session('error') }}</div>
    @endif
    @if (session('success'))
        <div class="po-alert po-alert-ok">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="po-alert po-alert-error">{{ $errors->first() }}</div>
    @endif
    <form method="POST" action="{{ route('report.porto.store') }}" class="po-form">
        @csrf
        <div>
            <label for="portoPeriodType">Periode</label>
            <select name="period_type" id="portoPeriodType">
                @foreach ($periodLabels as $value => $label)
                    <option value="{{ $value }}" {{ old('period_type', 'monthly') === $value ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="portoMonth">Bulan (kuartal/tahun ikut bulan ini)</label>
            <input type="month" name="month" id="portoMonth" value="{{ old('month', now()->subMonth()->format('Y-m')) }}" required>
        </div>
        <button type="submit" class="po-btn" {{ $hasActiveRun ? 'disabled' : '' }}>Generate</button>
        @if ($hasActiveRun)
            <small class="text-muted">Masih ada Report Porto yang diproses.</small>
        @endif
    </form>
</div>

<div class="po-card">
    <table class="po-table">
        <thead>
            <tr>
                <th>Periode</th>
                <th>Range</th>
                <th>Status</th>
                <th>Baris</th>
                <th>Dibuat</th>
                <th>Selesai</th>
                <th>File</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($runs as $run)
                <tr>
                    <td>{{ $periodLabels[$run->period_type] ?? $run->period_type }}</td>
                    <td>{{ \Carbon\Carbon::parse($run->date_from)->format('d/m/Y') }} - {{ \Carbon\Carbon::parse($run->date_to)->format('d/m/Y') }}</td>
                    <td>
                        {{ $statusLabels[$run->status] ?? $run->status }}
                        @if ($run->status === 'failed' && $run->error)
                            <div class="text-danger small">{{ \Illuminate\Support\Str::limit($run->error, 200) }}</div>
                        @endif
                    </td>
                    <td>{{ $run->row_count !== null ? number_format($run->row_count) : '-' }}</td>
                    <td>{{ \Carbon\Carbon::parse($run->created_at)->format('d/m/Y H:i') }}<br><small class="text-muted">{{ $run->created_by_name ?? '-' }}</small></td>
                    <td>{{ $run->finished_at ? \Carbon\Carbon::parse($run->finished_at)->format('d/m/Y H:i') : '-' }}</td>
                    <td>
                        @if ($run->status === 'done' && $run->file_name)
                            <a href="{{ route('report.porto.download', $run->id) }}" class="po-btn po-btn-excel">{{ $run->file_name }}</a>
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align:center;color:#94a3b8;padding:30px;">Belum ada Report Porto.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
