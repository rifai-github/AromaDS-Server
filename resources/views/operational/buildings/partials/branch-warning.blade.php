{{-- Tanpa backtick: ikut dirender di dalam template literal JS. --}}
<div data-branch-warning role="alert" style="display: {{ ($show ?? false) ? 'block' : 'none' }}; margin-top: .5rem; padding: .5rem .75rem; border: 1px solid #f59e0b; border-radius: .375rem; background: #fffbeb; color: #92400e; font-size: .8125rem;">
    <strong>Lokasi belum dalam cakupan cabang.</strong> Daftarkan kotanya di Operational Area (Master Branch) atau pilih Branch di atas.
</div>
