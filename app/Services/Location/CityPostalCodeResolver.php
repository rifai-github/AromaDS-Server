<?php

namespace App\Services\Location;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Tim 30 Nov 2026: Catalyst hanya menulis nama kota ("Bandung") tanpa Kota/Kabupaten, dan
 * pencarian nama selalu jatuh ke Kabupaten. Kode pos alamat menentukan yang benar: kota yang
 * kelurahannya memakai kode pos itu.
 *
 * Hanya memilih di antara "kembaran" (Kota X dan Kabupaten X yang aktif di provinsi yang sama).
 * Kota yang nonaktif di master wilayah (mis. Kota Semarang, disengaja) tidak pernah dipilih.
 */
class CityPostalCodeResolver
{
    /** @var array<int, array{id:int, key:string, province_id:int|null}>|null */
    private ?array $cities = null;

    /** @var array<string, array<int, int>> "province|key" -> city ids */
    private array $twins = [];

    /** @var array<string, array<int, array{city_id:int, district_id:int, subdistrict_id:int}>> */
    private array $postalRows = [];

    /** @var array<int, string>|null */
    private ?array $softDeleteTables = null;

    /**
     * Kota pengganti untuk $cityId berdasarkan kode pos, atau $cityId sendiri kalau tidak ada
     * kembaran / kode pos tidak membedakan.
     */
    public function resolve(?int $cityId, ?string $postalCode): ?int
    {
        if (! $cityId) {
            return $cityId;
        }

        $twins = $this->twinsOf($cityId);
        if (count($twins) < 2) {
            return $cityId;
        }

        $matching = collect($this->postalRows($postalCode))
            ->pluck('city_id')
            ->unique()
            ->filter(fn ($id) => in_array($id, $twins, true))
            ->values();

        return $matching->count() === 1 ? (int) $matching->first() : $cityId;
    }

    /**
     * Kecamatan/kelurahan dari kode pos di dalam kota itu; kosong kalau kode pos tidak ada di
     * kota itu. Kelurahan hanya diisi kalau satu-satunya.
     *
     * @return array{district_id: int|null, subdistrict_id: int|null}
     */
    public function locate(?int $cityId, ?string $postalCode): array
    {
        $rows = collect($this->postalRows($postalCode))->where('city_id', $cityId)->values();
        $districts = $rows->pluck('district_id')->unique()->values();

        if (! $cityId || $districts->count() !== 1) {
            return ['district_id' => null, 'subdistrict_id' => null];
        }

        return [
            'district_id' => (int) $districts->first(),
            'subdistrict_id' => $rows->count() === 1 ? (int) $rows->first()['subdistrict_id'] : null,
        ];
    }

    public function provinceOf(int $cityId): ?int
    {
        return $this->cities()[$cityId]['province_id'] ?? null;
    }

    /**
     * @return array<int, int>
     */
    public function twinsOf(int $cityId): array
    {
        $city = $this->cities()[$cityId] ?? null;

        return $city ? ($this->twins[$city['province_id'].'|'.$city['key']] ?? [$cityId]) : [$cityId];
    }

    public static function normalize(?string $name): string
    {
        $value = Str::ascii(Str::lower(trim((string) $name)));
        $value = preg_replace('/\(.*?\)/', ' ', $value);
        $value = preg_replace('/\b(kota|kabupaten|kab|city|adm|administrasi)\b\.?/', ' ', (string) $value);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', (string) $value));
    }

    private function cities(): array
    {
        if ($this->cities !== null) {
            return $this->cities;
        }

        $this->cities = [];
        if (! Schema::hasTable('cities')) {
            return $this->cities;
        }

        foreach (DB::table('cities')->whereNull('deleted_at')->get(['id', 'name', 'province_id']) as $row) {
            $key = self::normalize($row->name);
            if ($key === '') {
                continue;
            }

            $id = (int) $row->id;
            $provinceId = $row->province_id !== null ? (int) $row->province_id : null;
            $this->cities[$id] = ['id' => $id, 'key' => $key, 'province_id' => $provinceId];
            $this->twins[$provinceId.'|'.$key][] = $id;
        }

        return $this->cities;
    }

    private function postalRows(?string $postalCode): array
    {
        $postalCode = trim((string) $postalCode);
        if (! preg_match('/^\d{5}$/', $postalCode)) {
            return [];
        }

        if (! array_key_exists($postalCode, $this->postalRows)) {
            $this->softDeleteTables ??= array_values(array_filter(
                ['subdistricts', 'districts'],
                fn ($table) => Schema::hasTable($table) && Schema::hasColumn($table, 'deleted_at')
            ));
            if (! Schema::hasTable('subdistricts')) {
                return $this->postalRows[$postalCode] = [];
            }

            $query = DB::table('subdistricts')
                ->join('districts', 'districts.id', '=', 'subdistricts.district_id')
                ->join('cities', 'cities.id', '=', 'districts.city_id')
                ->where('subdistricts.postal_code', $postalCode)
                ->whereNull('cities.deleted_at');

            foreach ($this->softDeleteTables as $table) {
                $query->whereNull($table.'.deleted_at');
            }

            $this->postalRows[$postalCode] = $query
                ->get(['cities.id as city_id', 'districts.id as district_id', 'subdistricts.id as subdistrict_id'])
                ->map(fn ($row) => [
                    'city_id' => (int) $row->city_id,
                    'district_id' => (int) $row->district_id,
                    'subdistrict_id' => (int) $row->subdistrict_id,
                ])
                ->all();
        }

        return $this->postalRows[$postalCode];
    }
}
