{{-- Wilayah alamat penagihan + Branch, sama seperti master Building (Pak Hengky 17 Des 2026 15.14).
     Branch menentukan kode cabang di nomor invoice. Di Contract Wizard partial ini berada di dalam
     template literal JS (Branch tanpa select2: teks opsi pertamanya berubah, select2 menyimpan teks awal): $prefix/$suffix berisi ${addressIndex} dan tidak boleh ada backtick di markup. --}}
@php
    $prefix = $prefix ?? '';
    $suffix = $suffix ?? '';
    $group = $group ?? null;
    $star = ($required ?? false) ? ' *' : '';
    $fieldName = fn ($field) => $prefix === '' ? $field : $prefix.'['.$field.']';
    $value = fn ($field) => $prefix === '' ? old($field, $group?->{$field}) : null;
    $region = new \App\Models\Finance\BillingGroup(collect(['province_id', 'city_id', 'district_id', 'subdistrict_id'])->mapWithKeys(fn ($f) => [$f => $value($f)])->all());
    $autoBranch = app(\App\Services\Operational\BuildingBranchResolver::class)->operationalAreaBranch($region);
    $levels = [
        ['province', 'Province', \App\Models\Province::orderBy('name')->get(['id', 'name'])],
        ['city', 'City', $region->province_id ? \App\Models\City::where('province_id', $region->province_id)->orderBy('name')->get(['id', 'name']) : []],
        ['district', 'District', $region->city_id ? \App\Models\District::where('city_id', $region->city_id)->orderBy('name')->get(['id', 'name']) : []],
        ['subdistrict', 'Subdistrict', $region->district_id ? \App\Models\Subdistrict::where('district_id', $region->district_id)->orderBy('name')->get(['id', 'name']) : []],
    ];
@endphp
<div class="billing-region" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0 1rem;">
    @foreach($levels as [$level, $label, $options])
    <div class="form-group mb-3">
        <label class="form-label" for="{{ $level }}_id{{ $suffix }}">{{ $label }}{{ $star }}</label>
        <select name="{{ $fieldName($level.'_id') }}" id="{{ $level }}_id{{ $suffix }}" class="form-control" data-region="{{ $level }}" data-force-select2>
            <option value="">Pilih {{ $label }}</option>
            @foreach($options as $option)
            <option value="{{ $option->id }}" @selected((string) $value($level.'_id') === (string) $option->id)>{{ $option->name }}</option>
            @endforeach
        </select>
    </div>
    @endforeach
    <div class="form-group mb-3">
        <label class="form-label" for="postal_code{{ $suffix }}">Postal Code</label>
        <input type="text" name="{{ $fieldName('postal_code') }}" id="postal_code{{ $suffix }}" class="form-control" data-region="postal" value="{{ $value('postal_code') }}" maxlength="10" readonly>
    </div>
    <div class="form-group mb-3">
        <label class="form-label" for="branch_id{{ $suffix }}">Branch</label>
        <select name="{{ $fieldName('branch_id') }}" id="branch_id{{ $suffix }}" class="form-control" data-region="branch" data-no-select2>
            <option value="">{{ $autoBranch ? 'Ikut area operasional ('.$autoBranch->name.')' : 'Otomatis (ikut alamat penagihan)' }}</option>
            @foreach(\App\Models\Branch::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']) as $branch)
            <option value="{{ $branch->id }}" @selected((string) $value('branch_id') === (string) $branch->id)>{{ $branch->code }} - {{ $branch->name }}</option>
            @endforeach
        </select>
        <small class="text-muted text-gray-500">Menentukan kode cabang di nomor invoice.</small>
    </div>
</div>
@once
@push('scripts')
<script>
jQuery(document).on('change', '.billing-region select', function () {
    const levels = ['province', 'city', 'district', 'subdistrict'];
    const level = levels.indexOf(this.dataset.region);
    if (level < 0) return;

    const box = this.closest('.billing-region');
    const field = name => box.querySelector('[data-region="' + name + '"]');
    const getJson = url => fetch(url, { headers: { Accept: 'application/json' } }).then(res => res.ok ? res.json() : Promise.reject(new Error(res.status)));
    const fill = (select, items) => {
        select.length = 1;
        items.forEach(item => select.add(new Option(item.name, item.id)));
        select.value = '';
        jQuery(select).trigger('change.select2'); // hanya segarkan tampilan select2
    };
    const picked = this.value;
    const next = levels[level + 1];
    // Jawaban lama yang datang terlambat tidak boleh menimpa pilihan terbaru.
    const stillPicked = () => this.value === picked;

    levels.slice(level + 1).forEach(name => fill(field(name), []));
    field('postal').value = '';

    if (picked && next) {
        const path = { city: 'cities', district: 'districts', subdistrict: 'subdistricts' }[next];
        getJson('/api/' + path + '/' + picked).then(items => stillPicked() && fill(field(next), items)).catch(console.error);
    } else if (picked) {
        getJson('/api/subdistricts/' + picked + '/postal-code').then(data => { if (stillPicked()) field('postal').value = data.postal_code || ''; }).catch(console.error);
    }

    const query = new URLSearchParams(levels.map(name => [name + '_id', field(name).value]));
    getJson('/api/operational-branch?' + query).then(data => {
        if (! stillPicked()) return;
        field('branch').options[0].textContent = data.name ? 'Ikut area operasional (' + data.name + ')' : 'Otomatis (ikut alamat penagihan)';
    }).catch(console.error);
});
</script>
@endpush
@endonce
