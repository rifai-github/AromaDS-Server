<?php

namespace App\Console\Commands;

use App\Services\Location\CityPostalCodeResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Tim 30 Nov 2026: customer & gedung hasil import Catalyst tercatat di Kabupaten padahal alamatnya
 * di Kota (Catalyst hanya menulis "Bandung"). Kota dipilih ulang dari kode pos, lalu kecamatan
 * yang kosong diisi dari kode pos (gedung: juga dari AreaServiceName Catalyst).
 *
 * Hanya memindah antar kembaran Kota X / Kabupaten X yang aktif; kota nonaktif (Kota Semarang)
 * tidak pernah dipilih. Aman dijalankan ulang.
 */
class RepairCityByPostalCode extends Command
{
    protected $signature = 'locations:repair-city-by-postal-code {--apply : Tulis perubahan}';

    protected $description = 'Pilih Kota/Kabupaten customer & gedung dari kode pos dan isi kecamatan yang kosong';

    /** @var array<int, array{city_id:int, key:string}> */
    private array $districts = [];

    /** @var array<int, array<string, int|null>> city_id -> nama kecamatan ternormalisasi -> id (null = kembar) */
    private array $districtsByCity = [];

    public function handle(CityPostalCodeResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $this->loadDistricts();
        $cityNames = DB::table('cities')->pluck('name', 'id');

        $rows = [];
        $moves = [];
        foreach (['customers' => ['postal_code'], 'buildings' => ['kode_pos', 'postal_code']] as $table => $postalColumns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $stats = ['diperiksa' => 0, 'kota_dipindah' => 0, 'kecamatan_diisi' => 0, 'kecamatan_dikosongkan' => 0];
            $columns = array_merge(['id', 'city_id', 'province_id', 'district_id', 'subdistrict_id'], $postalColumns);
            if ($table === 'buildings') {
                $columns[] = 'description';
            }

            DB::table($table)->whereNull('deleted_at')->whereNotNull('city_id')->orderBy('id')
                ->select($columns)
                ->chunkById(1000, function ($chunk) use ($table, $postalColumns, $resolver, $apply, $cityNames, &$stats, &$moves) {
                    foreach ($chunk as $row) {
                        $stats['diperiksa']++;
                        $postalCode = collect($postalColumns)->map(fn ($column) => trim((string) ($row->{$column} ?? '')))->first(fn ($value) => $value !== '');
                        $oldCityId = (int) $row->city_id;
                        $cityId = $resolver->resolve($oldCityId, $postalCode);
                        $update = [];

                        if ($cityId !== $oldCityId) {
                            $update['city_id'] = $cityId;
                            $update['province_id'] = $resolver->provinceOf($cityId) ?? $row->province_id;
                            $stats['kota_dipindah']++;
                            $label = $table.': '.($cityNames[$oldCityId] ?? $oldCityId).' -> '.($cityNames[$cityId] ?? $cityId);
                            $moves[$label] = ($moves[$label] ?? 0) + 1;
                        }

                        $districtCityId = $row->district_id ? ($this->districts[(int) $row->district_id]['city_id'] ?? null) : null;
                        $districtWrong = $row->district_id && $districtCityId !== $cityId;

                        if (! $row->district_id || $districtWrong) {
                            $location = $resolver->locate($cityId, $postalCode);
                            if (! $location['district_id'] && $table === 'buildings') {
                                $location = ['district_id' => $this->districtByAreaName($row->description ?? null, $cityId), 'subdistrict_id' => null];
                            }

                            if ($location['district_id']) {
                                $update['district_id'] = $location['district_id'];
                                $update['subdistrict_id'] = $location['subdistrict_id'];
                                $stats['kecamatan_diisi']++;
                            } elseif ($districtWrong && isset($update['city_id'])) {
                                // Kecamatan milik kota lama; lebih baik kosong daripada salah kota.
                                $update['district_id'] = null;
                                $update['subdistrict_id'] = null;
                                $stats['kecamatan_dikosongkan']++;
                            }
                        }

                        if ($update && $apply) {
                            DB::table($table)->where('id', $row->id)->update($update + ['updated_at' => now()]);
                        }
                    }
                });

            $rows[] = array_merge(['tabel' => $table], $stats);
        }

        $this->table(['tabel', 'diperiksa', 'kota dipindah', 'kecamatan diisi', 'kecamatan dikosongkan'], $rows);
        arsort($moves);
        $this->table(['perpindahan', 'jumlah'], collect($moves)->map(fn ($count, $label) => [$label, $count])->values()->all());
        $this->info($apply ? 'APPLY selesai.' : 'DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.');

        return self::SUCCESS;
    }

    private function loadDistricts(): void
    {
        $this->districts = [];
        $this->districtsByCity = [];

        $query = DB::table('districts');
        if (Schema::hasColumn('districts', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        foreach ($query->get(['id', 'city_id', 'name']) as $district) {
            $key = $this->districtKey($district->name);
            $this->districts[(int) $district->id] = ['city_id' => (int) $district->city_id, 'key' => $key];
            if ($key !== '') {
                $cityId = (int) $district->city_id;
                $this->districtsByCity[$cityId][$key] = array_key_exists($key, $this->districtsByCity[$cityId] ?? [])
                    ? null
                    : (int) $district->id;
            }
        }
    }

    /**
     * Gedung Catalyst menyimpan kecamatan sebagai "AreaServiceName: ..." di description.
     */
    private function districtByAreaName(?string $description, int $cityId): ?int
    {
        if (! preg_match('/^AreaServiceName:\s*(.+)$/mi', (string) $description, $match)) {
            return null;
        }

        $key = $this->districtKey($match[1]);

        return $key !== '' ? ($this->districtsByCity[$cityId][$key] ?? null) : null;
    }

    private function districtKey(?string $name): string
    {
        $value = Str::ascii(Str::lower(trim((string) $name)));
        $value = preg_replace('/^\s*(kecamatan|kec)\b\.?/', ' ', $value);

        return (string) preg_replace('/[^a-z0-9]+/', '', (string) $value);
    }
}
