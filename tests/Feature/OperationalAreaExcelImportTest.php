<?php

namespace Tests\Feature;

use App\Services\Imports\OperationalAreaExcel\OperationalAreaExcelImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Operational Area dari Excel Pak Hengky (30 Nov 2026, sheet Import: Branch | CityName | Province).
 */
class OperationalAreaExcelImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['operational_areas', 'branches', 'provinces', 'cities', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('provinces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('cities', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('province_id');
            $t->timestamps();
        });
        Schema::create('operational_areas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('area_type');
            $t->unsignedBigInteger('province_id')->nullable();
            $t->unsignedBigInteger('city_id')->nullable();
            $t->string('city');
            $t->string('province');
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        DB::table('users')->insert(['id' => 28, 'name' => 'Admin']);
        DB::table('branches')->insert([
            ['id' => 1, 'code' => 'ADS', 'name' => 'Jakarta'],
            ['id' => 2, 'code' => 'BDG', 'name' => 'Bandung'],
            ['id' => 3, 'code' => 'DIY', 'name' => 'Yogyakarta'],
        ]);
        DB::table('provinces')->insert([
            ['id' => 55, 'name' => 'DAERAH KHUSUS IBUKOTA JAKARTA'],
            ['id' => 9, 'name' => 'JAWA BARAT'],
            ['id' => 22, 'name' => 'JAWA TENGAH'],
            ['id' => 56, 'name' => 'JAWA TENGAH'],
            ['id' => 36, 'name' => 'BANTEN'],
        ]);
        DB::table('cities')->insert([
            ['id' => 558, 'name' => 'JAKARTA BARAT', 'province_id' => 55],
            ['id' => 100, 'name' => 'KABUPATEN BANDUNG', 'province_id' => 9],
            ['id' => 101, 'name' => 'KOTA BANDUNG', 'province_id' => 9],
            ['id' => 213, 'name' => 'SURAKARTA (SOLO)', 'province_id' => 22],
            ['id' => 592, 'name' => 'SURAKARTA (SOLO)', 'province_id' => 56],
            ['id' => 637, 'name' => 'KOTA CILEGON', 'province_id' => 36],
        ]);
        // Isi lama (data uji): Cilegon salah dipetakan ke BDG.
        DB::table('operational_areas')->insert([
            'branch_id' => 2, 'name' => 'KOTA CILEGON', 'area_type' => 'city', 'province_id' => 36, 'city_id' => 637,
            'city' => 'KOTA CILEGON', 'province' => 'BANTEN', 'created_by' => 28,
        ]);
    }

    private function rows(): array
    {
        return OperationalAreaExcelImporter::parseRows([
            ['Branch', 'CityName', 'Province', 'Total Building'],
            ['ADS', 'Jakarta Barat', 'DKI JAKARTA', 151],
            ['BDG', 'Bandung', 'JAWA BARAT', 159],
            ['DIY', 'Surakarta', 'JAWA TENGAH', 4],
            ['ADS', 'Cilegon', 'BANTEN', 3],
            ['XXX', 'Bandung', 'JAWA BARAT', 1],
        ]);
    }

    public function test_dry_run_matches_names_and_writes_nothing(): void
    {
        $importer = new OperationalAreaExcelImporter;
        $summary = $importer->run($this->rows(), false);

        $this->assertSame(6, $summary['areas_planned'], 'Jakarta Barat + Kab/Kota Bandung + 2x Surakarta + Cilegon');
        $this->assertSame(['ADS' => 2, 'BDG' => 2, 'DIY' => 2], $summary['branches']);
        $this->assertSame(1, $summary['removed'], 'Cilegon lama di BDG');
        $this->assertCount(1, $importer->problems(), 'kode cabang XXX');
        $this->assertSame(1, DB::table('operational_areas')->count());
    }

    public function test_apply_replaces_all_areas(): void
    {
        (new OperationalAreaExcelImporter)->run($this->rows(), true);

        $areas = DB::table('operational_areas')->orderBy('city_id')->get();
        $this->assertSame([100, 101, 213, 558, 592, 637], $areas->pluck('city_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(1, (int) $areas->firstWhere('city_id', 637)->branch_id, 'Cilegon pindah ke ADS');
        $this->assertSame('city', $areas->first()->area_type);
        $this->assertSame(28, (int) $areas->first()->created_by);

        // Diulang dengan file yang sama: hasil sama, tidak dobel.
        (new OperationalAreaExcelImporter)->run($this->rows(), true);
        $this->assertSame(6, DB::table('operational_areas')->count());
    }

    public function test_normalizers(): void
    {
        $this->assertSame('SUNGAIPENUH', OperationalAreaExcelImporter::normalizeCity('Sungaipenuh'));
        $this->assertSame('SUNGAIPENUH', OperationalAreaExcelImporter::normalizeCity('KOTA SUNGAI PENUH'));
        $this->assertSame('YOGYAKARTA', OperationalAreaExcelImporter::normalizeProvince('DI YOGYAKARTA'));
        $this->assertSame('YOGYAKARTA', OperationalAreaExcelImporter::normalizeProvince('DAERAH ISTIMEWA YOGYAKARTA'));
        $this->assertSame('ACEH', OperationalAreaExcelImporter::normalizeProvince('NANGGROE ACEH DARUSSALAM (NAD)'));
    }
}
