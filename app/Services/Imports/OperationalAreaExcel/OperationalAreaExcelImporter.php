<?php

namespace App\Services\Imports\OperationalAreaExcel;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Operational Area (peta Cabang -> Kota) dari Excel klien "Operational Area-*.xlsx"
 * (Pak Hengky, 30 Nov 2026). Sheet `Import`: Branch | CityName | Province | Total Building,
 * hasil query gedung berkontrak aktif di Catalyst.
 *
 * Operational Area tidak diisi import Catalyst dan kosong di bootstrap; tabelnya ikut
 * dipertahankan script reset (KEEP_TABLES), jadi cukup diisi sekali lewat perintah ini.
 *
 * Aturan pencocokan:
 * - Cabang dicocokkan ke branches.code (tanpa beda huruf besar/kecil).
 * - Provinsi & kota dicocokkan setelah dinormalisasi: tanpa awalan KABUPATEN/KOTA/DKI/DI,
 *   tanpa teks dalam kurung, tanpa spasi/tanda baca ("Surakarta" = "SURAKARTA (SOLO)",
 *   "Sungaipenuh" = "SUNGAI PENUH").
 * - Catalyst tidak membedakan Kabupaten dan Kota bernama sama ("Bandung" = KABUPATEN BANDUNG
 *   dan KOTA BANDUNG), dan master wilayah KGI berisi beberapa baris kembar. SEMUA kota yang
 *   cocok dimasukkan ke cabang yang sama, supaya gedung yang menunjuk id mana pun tetap tercakup.
 * - Mode default MENGGANTI seluruh isi operational_areas (mengikuti cara Master Branch >
 *   Operational Area menyimpan: satu baris per kota, area_type = city).
 */
class OperationalAreaExcelImporter
{
    public const SHEET = 'Import';

    /** @var list<array{row:int, branch:string, city:string, province:string}> */
    private array $rows = [];

    /** @var list<array<string, mixed>> */
    private array $planned = [];

    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $expanded = [];

    /**
     * @return list<array{row:int, branch:string, city:string, province:string}>
     */
    public static function readFile(string $path, string $sheet = self::SHEET): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$sheet]);
        $worksheet = $reader->load($path)->getSheetByName($sheet);
        if (! $worksheet) {
            throw new RuntimeException("Sheet \"{$sheet}\" tidak ada di file.");
        }

        return self::parseRows($worksheet->toArray(null, false, false, false));
    }

    /**
     * @param  list<list<mixed>>  $table  baris pertama = judul kolom
     * @return list<array{row:int, branch:string, city:string, province:string}>
     */
    public static function parseRows(array $table): array
    {
        $header = array_map(fn ($h) => strtolower(preg_replace('/[^a-z]/i', '', (string) $h)), $table[0] ?? []);
        $find = function (array $names) use ($header): ?int {
            foreach ($names as $name) {
                $index = array_search($name, $header, true);
                if ($index !== false) {
                    return $index;
                }
            }

            return null;
        };

        $branchCol = $find(['branch', 'cabang', 'branchcode']);
        $cityCol = $find(['cityname', 'city', 'kota']);
        $provinceCol = $find(['province', 'provinsi', 'regionalname']);
        if ($branchCol === null || $cityCol === null || $provinceCol === null) {
            throw new RuntimeException('Kolom Branch, CityName, dan Province wajib ada di baris judul.');
        }

        $rows = [];
        foreach (array_slice($table, 1) as $offset => $line) {
            $branch = trim((string) ($line[$branchCol] ?? ''));
            $city = trim((string) ($line[$cityCol] ?? ''));
            if ($branch === '' && $city === '') {
                continue;
            }
            $rows[] = [
                'row' => $offset + 2,
                'branch' => $branch,
                'city' => $city,
                'province' => trim((string) ($line[$provinceCol] ?? '')),
            ];
        }

        return $rows;
    }

    public static function normalizeCity(?string $name): string
    {
        $value = strtoupper(trim((string) $name));
        $value = preg_replace('/\(.*?\)/', ' ', $value);
        $value = preg_replace('/^(KABUPATEN|KAB\.?|KOTA ADMINISTRASI|KOTA ADM\.?|KOTA)\s+/', '', trim($value));

        return preg_replace('/[^A-Z0-9]/', '', $value);
    }

    public static function normalizeProvince(?string $name): string
    {
        $value = strtoupper(trim((string) $name));
        $value = preg_replace('/\(.*?\)/', ' ', $value);
        $value = preg_replace('/^(PROVINSI|DAERAH KHUSUS IBUKOTA|DAERAH KHUSUS|DAERAH ISTIMEWA|DKI|DI)\s+/', '', trim($value));
        $value = preg_replace('/[^A-Z0-9]/', '', $value);

        return str_starts_with($value, 'NANGGROEACEH') ? 'ACEH' : $value;
    }

    /**
     * @param  list<array{row:int, branch:string, city:string, province:string}>  $rows
     * @return array<string, mixed>  ringkasan
     */
    public function run(array $rows, bool $apply, ?int $actorId = null): array
    {
        $this->rows = $rows;
        $this->planned = [];
        $this->problems = [];
        $this->expanded = [];

        $branches = DB::table('branches')->get(['id', 'code', 'name'])
            ->keyBy(fn ($branch) => strtoupper(trim((string) $branch->code)));
        $provinces = DB::table('provinces')->get(['id', 'name']);
        $cities = DB::table('cities')->get(['id', 'name', 'province_id']);
        $citiesByKey = $cities->groupBy(fn ($city) => self::normalizeCity($city->name));
        $provinceName = $provinces->pluck('name', 'id');

        $assignedTo = [];
        foreach ($rows as $row) {
            $branch = $branches->get(strtoupper($row['branch']));
            if (! $branch) {
                $this->problems[] = "baris {$row['row']}: kode cabang '{$row['branch']}' tidak ada di Master Branch - dilewati.";

                continue;
            }

            $provinceKey = self::normalizeProvince($row['province']);
            $provinceIds = $provinces
                ->filter(fn ($province) => self::normalizeProvince($province->name) === $provinceKey)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $candidates = collect($citiesByKey->get(self::normalizeCity($row['city']), []));
            $inProvince = $provinceIds
                ? $candidates->filter(fn ($city) => in_array((int) $city->province_id, $provinceIds, true))
                : collect();
            $matches = $inProvince->isNotEmpty() ? $inProvince : $candidates;

            if ($matches->isEmpty()) {
                $this->problems[] = "baris {$row['row']}: kota '{$row['city']}' ({$row['province']}) tidak ditemukan di master wilayah - dilewati.";

                continue;
            }
            if ($inProvince->isEmpty() && $provinceIds) {
                $this->problems[] = "baris {$row['row']}: kota '{$row['city']}' tidak ada di provinsi {$row['province']}; dipakai yang cocok di provinsi lain.";
            }
            if ($matches->count() > 1) {
                $this->expanded[] = "{$row['city']} ({$branch->code}): ".$matches->pluck('name')->implode(' / ');
            }

            foreach ($matches as $city) {
                $cityId = (int) $city->id;
                if (isset($assignedTo[$cityId])) {
                    if ($assignedTo[$cityId] !== (int) $branch->id) {
                        $this->problems[] = "baris {$row['row']}: {$city->name} sudah dipetakan ke cabang lain di file ini - baris ini dilewati untuk kota tersebut.";
                    }

                    continue;
                }
                $assignedTo[$cityId] = (int) $branch->id;
                $this->planned[] = [
                    'branch_id' => (int) $branch->id,
                    'branch_code' => $branch->code,
                    'name' => $city->name,
                    'city_id' => $cityId,
                    'province_id' => (int) $city->province_id,
                    'city' => mb_substr((string) $city->name, 0, 100),
                    'province' => mb_substr((string) ($provinceName[$city->province_id] ?? ''), 0, 100),
                ];
            }
        }

        $existing = DB::table('operational_areas')->get(['id', 'branch_id', 'city_id']);
        $before = $existing->map(fn ($area) => $area->branch_id.':'.$area->city_id)->unique();
        $after = collect($this->planned)->map(fn ($area) => $area['branch_id'].':'.$area['city_id'])->unique();

        $summary = [
            'rows' => count($rows),
            'branches' => collect($this->planned)->countBy('branch_code')->sortKeys()->all(),
            'areas_planned' => count($this->planned),
            'areas_existing' => $existing->count(),
            'kept' => $after->intersect($before)->count(),
            'added' => $after->diff($before)->count(),
            'removed' => $before->diff($after)->count(),
            'expanded' => count($this->expanded),
            'problems' => count($this->problems),
        ];

        if (! $apply) {
            return $summary;
        }

        if (empty($this->planned)) {
            throw new RuntimeException('Tidak ada baris yang bisa diimport; isi operational_areas tidak diubah.');
        }

        $actorId ??= (int) DB::table('users')->orderBy('id')->value('id');
        $now = now();

        DB::transaction(function () use ($actorId, $now) {
            DB::table('operational_areas')->delete();
            foreach (array_chunk($this->planned, 200) as $chunk) {
                DB::table('operational_areas')->insert(array_map(fn ($area) => [
                    'branch_id' => $area['branch_id'],
                    'name' => $area['name'],
                    'description' => 'Import Operational Area Excel '.$now->format('d M Y'),
                    'area_type' => 'city',
                    'province_id' => $area['province_id'],
                    'city_id' => $area['city_id'],
                    'city' => $area['city'],
                    'province' => $area['province'],
                    'is_active' => true,
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
        });

        return $summary;
    }

    /** @return list<array<string, mixed>> */
    public function planned(): array
    {
        return $this->planned;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return list<string> */
    public function expanded(): array
    {
        return $this->expanded;
    }
}
