<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 30 Nov 2026: Kota/Kabupaten ditentukan dari kode pos; Kota Semarang nonaktif disengaja.
 */
class RepairCityByPostalCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['cities', 'districts', 'subdistricts', 'customers', 'buildings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('cities', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('province_id')->nullable();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('districts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('city_id');
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('subdistricts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('district_id');
            $t->string('name');
            $t->string('postal_code')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['customers', 'buildings'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->unsignedBigInteger('city_id')->nullable();
                $t->unsignedBigInteger('province_id')->nullable();
                $t->unsignedBigInteger('district_id')->nullable();
                $t->unsignedBigInteger('subdistrict_id')->nullable();
                $t->string('postal_code')->nullable();
                if ($table === 'buildings') {
                    $t->string('kode_pos')->nullable();
                    $t->text('description')->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        }

        DB::table('cities')->insert([
            ['id' => 10, 'province_id' => 1, 'name' => 'KABUPATEN BANDUNG'],
            ['id' => 20, 'province_id' => 1, 'name' => 'KOTA BANDUNG'],
            ['id' => 30, 'province_id' => 2, 'name' => 'KABUPATEN SEMARANG'],
            ['id' => 40, 'province_id' => 2, 'name' => 'KOTA SEMARANG'],
        ]);
        DB::table('cities')->where('id', 40)->update(['deleted_at' => now()]);
        DB::table('districts')->insert([
            ['id' => 100, 'city_id' => 20, 'name' => 'COBLONG'],
            ['id' => 101, 'city_id' => 10, 'name' => 'SOREANG'],
            ['id' => 102, 'city_id' => 40, 'name' => 'SEMARANG TENGAH'],
        ]);
        DB::table('subdistricts')->insert([
            ['id' => 1000, 'district_id' => 100, 'name' => 'DAGO', 'postal_code' => '40135'],
            ['id' => 1010, 'district_id' => 101, 'name' => 'SOREANG', 'postal_code' => '40911'],
            ['id' => 1020, 'district_id' => 102, 'name' => 'PEKUNDEN', 'postal_code' => '50134'],
        ]);
        DB::table('customers')->insert([
            ['id' => 1, 'city_id' => 10, 'province_id' => 1, 'postal_code' => '40135'],
            ['id' => 2, 'city_id' => 10, 'province_id' => 1, 'postal_code' => '40911'],
            ['id' => 3, 'city_id' => 30, 'province_id' => 2, 'postal_code' => '50134'],
        ]);
        DB::table('buildings')->insert([
            ['id' => 1, 'city_id' => 10, 'province_id' => 1, 'district_id' => 101, 'kode_pos' => '40135', 'postal_code' => null, 'description' => null],
            ['id' => 2, 'city_id' => 10, 'province_id' => 1, 'district_id' => null, 'kode_pos' => null, 'postal_code' => null, 'description' => "BuildingCode: 001\nAreaServiceName: Soreang"],
        ]);
    }

    public function test_dry_run_changes_nothing_and_apply_moves_to_kota_and_fills_districts(): void
    {
        $this->artisan('locations:repair-city-by-postal-code')->assertSuccessful();
        $this->assertSame(10, (int) DB::table('customers')->where('id', 1)->value('city_id'));

        $this->artisan('locations:repair-city-by-postal-code', ['--apply' => true])->assertSuccessful();

        $customer = fn ($id) => DB::table('customers')->where('id', $id)->first();
        $this->assertSame([20, 100, 1000], [(int) $customer(1)->city_id, (int) $customer(1)->district_id, (int) $customer(1)->subdistrict_id], 'kode pos Kota Bandung');
        $this->assertSame([10, 101], [(int) $customer(2)->city_id, (int) $customer(2)->district_id], 'kode pos Kabupaten: tetap, kecamatan terisi');
        $this->assertSame(30, (int) $customer(3)->city_id, 'Kota Semarang nonaktif: tetap Kab. Semarang');
        $this->assertNull($customer(3)->district_id);

        $building = fn ($id) => DB::table('buildings')->where('id', $id)->first();
        $this->assertSame([20, 100], [(int) $building(1)->city_id, (int) $building(1)->district_id], 'kecamatan kota lama diganti');
        $this->assertSame([10, 101], [(int) $building(2)->city_id, (int) $building(2)->district_id], 'tanpa kode pos: kecamatan dari AreaServiceName');
    }

    public function test_importer_picks_kota_from_postal_code(): void
    {
        $importer = app(CatalystMasterDataImporter::class);
        $method = new \ReflectionMethod($importer, 'disambiguateCityByPostalCode');
        $method->setAccessible(true);

        $city = ['name' => 'Bandung', 'target_city_id' => 10, 'target_province_id' => 1];

        $this->assertSame(20, $method->invoke($importer, $city, '40135')['target_city_id']);
        $this->assertSame(10, $method->invoke($importer, $city, '40911')['target_city_id']);
        $this->assertSame(10, $method->invoke($importer, $city, null)['target_city_id']);
    }
}
