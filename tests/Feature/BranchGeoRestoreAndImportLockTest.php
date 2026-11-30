<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 30 Nov 2026: import Catalyst 27 Nov 04:53 menimpa provinsi/kota 11 cabang dengan DKI Jakarta /
 * Jakarta Barat. (1) branches:restore-geo memulihkan dari snapshot backup; (2) importer tidak
 * lagi menimpa kolom yang dikelola di KGI untuk cabang yang sudah ada.
 */
class BranchGeoRestoreAndImportLockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['branches', 'provinces', 'cities', 'source_import_maps'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->string('address_1')->nullable();
            $t->string('postal_code')->nullable();
            $t->unsignedBigInteger('province_id')->nullable();
            $t->unsignedBigInteger('city_id')->nullable();
            $t->unsignedBigInteger('district_id')->nullable();
            $t->unsignedBigInteger('subdistrict_id')->nullable();
            $t->boolean('has_warehouse')->default(false);
            $t->boolean('is_active')->default(true);
            $t->text('description')->nullable();
            $t->timestamps();
        });
        Schema::create('provinces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('cities', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('source_import_maps', function (Blueprint $t) {
            $t->id();
            $t->string('source_system')->nullable();
            $t->string('source_table')->nullable();
            $t->string('source_key')->nullable();
            $t->string('target_table')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->timestamps();
        });

        DB::table('provinces')->insert([['id' => 55, 'name' => 'DKI JAKARTA'], ['id' => 31, 'name' => 'BALI']]);
        DB::table('cities')->insert([['id' => 558, 'name' => 'JAKARTA BARAT'], ['id' => 265, 'name' => 'DENPASAR']]);
        DB::table('branches')->insert([
            ['id' => 23, 'code' => 'ADS', 'name' => 'Jakarta', 'province_id' => 55, 'city_id' => 558, 'postal_code' => null, 'has_warehouse' => true],
            ['id' => 24, 'code' => 'BAL', 'name' => 'BALI', 'province_id' => 55, 'city_id' => 558, 'postal_code' => null, 'has_warehouse' => true],
        ]);
    }

    public function test_restore_geo_from_snapshot_updates_only_wilayah_and_postal_code(): void
    {
        $file = sys_get_temp_dir().'/branch_geo_'.uniqid().'.json';
        file_put_contents($file, json_encode(['branches' => [
            ['id' => 23, 'code' => 'JKT', 'province_id' => 55, 'city_id' => 558, 'district_id' => null, 'subdistrict_id' => null, 'postal_code' => '11530'],
            ['id' => 24, 'code' => 'BAL', 'province_id' => 31, 'city_id' => 265, 'district_id' => 4089, 'subdistrict_id' => 50636, 'postal_code' => '80117'],
        ]]));

        $this->artisan('branches:restore-geo', ['file' => $file])->assertSuccessful();
        $this->assertSame(55, (int) DB::table('branches')->where('id', 24)->value('province_id'), 'dry-run tidak menulis');

        $this->artisan('branches:restore-geo', ['file' => $file, '--apply' => true])->assertSuccessful();
        $bal = DB::table('branches')->where('id', 24)->first();
        $this->assertSame([31, 265, 4089, '80117'], [(int) $bal->province_id, (int) $bal->city_id, (int) $bal->district_id, $bal->postal_code]);
        $this->assertSame('BALI', $bal->name);
        $ads = DB::table('branches')->where('id', 23)->first();
        $this->assertSame('ADS', $ads->code, 'kode tidak ikut dipulihkan');
        $this->assertSame('11530', $ads->postal_code);
        @unlink($file);
    }

    public function test_importer_keeps_filled_branch_fields_of_existing_branch(): void
    {
        DB::table('branches')->where('id', 24)->update(['province_id' => 31, 'city_id' => 265, 'address_1' => 'Jl. Bali', 'postal_code' => null]);
        $importer = app(CatalystMasterDataImporter::class);
        $method = new \ReflectionMethod($importer, 'keepKgiManagedBranchFields');
        $method->setAccessible(true);

        $catalystPayload = [
            'name' => 'BALI CATALYST', 'address_1' => 'Alamat Catalyst', 'postal_code' => '99999',
            'province_id' => 55, 'city_id' => 558, 'has_warehouse' => false, 'is_active' => true,
            'description' => 'CityCode: 101',
        ];

        $existing = $method->invoke($importer, 'BAL', $catalystPayload);
        $this->assertSame(['postal_code' => '99999', 'description' => 'CityCode: 101'], $existing,
            'hanya kolom yang masih kosong yang diisi Catalyst');

        $new = $method->invoke($importer, 'NEW', $catalystPayload);
        $this->assertSame($catalystPayload, $new, 'cabang baru tetap mendapat data Catalyst lengkap');
    }
}
