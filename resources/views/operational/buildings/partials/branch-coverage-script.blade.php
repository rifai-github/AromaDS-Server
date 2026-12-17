{{-- Opsi "Ikut area operasional (…)" + peringatan lokasi di luar cakupan cabang (Pak Hengky 17 Des 2026 18.04/18.10).
     Dipakai form Master Building dan alamat penagihan Billing Group. Butuh [data-branch-warning] di samping select Branch. --}}
@once
<script>
window.refreshBranchCoverage = function (branchSelect, region, emptyText) {
    const warning = branchSelect.parentElement.querySelector('[data-branch-warning]');
    const key = branchSelect.dataset.region_key = JSON.stringify(region);
    let covered = true;
    const toggle = () => { warning.style.display = covered || branchSelect.value ? 'none' : 'block'; };

    toggle();
    branchSelect.onchange = toggle;
    fetch('/api/operational-branch?' + new URLSearchParams(region), { headers: { Accept: 'application/json' } })
        .then(res => res.ok ? res.json() : Promise.reject(new Error(res.status)))
        .then(data => {
            if (branchSelect.dataset.region_key !== key) return; // pilihan sudah berganti
            branchSelect.options[0].textContent = data.name ? 'Ikut area operasional (' + data.name + ')' : emptyText;
            covered = !! data.name || ! region.city_id;
            toggle();
        }).catch(console.error);
};
</script>
@endonce
