<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\UnitOnWallController;
use App\Models\UnitOnWall;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 22 Des 2026: W300 White tercatat Black; Edit harus mengubah nama di daftar dan produk SN-nya. */
class UnitOnWallEditProductTest extends TestCase
{
    private const TABLES = ['unit_on_walls', 'serial_numbers', 'master_products', 'customers', 'buildings', 'master_rooms', 'master_rentals', 'users', 'warehouses'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->string('name')->nullable();
                if ($table === 'serial_numbers') {
                    $t->string('serial_number');
                    $t->unsignedBigInteger('master_product_id');
                    $t->string('location_type');
                    $t->unsignedBigInteger('warehouse_id')->nullable();
                }
                if ($table === 'unit_on_walls') {
                    foreach (['customer_id', 'building_id', 'room_id', 'rental_id', 'product_id', 'serial_number_id'] as $column) {
                        $t->unsignedBigInteger($column)->nullable();
                    }
                    foreach (['serial_number', 'product_name', 'status', 'notes', 'temperature'] as $column) {
                        $t->string($column)->nullable();
                    }
                    foreach (['install_date', 'last_service_date', 'warranty_expires_at'] as $column) {
                        $t->date($column)->nullable();
                    }
                }
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        DB::table('customers')->insert(['id' => 1]);
        DB::table('buildings')->insert(['id' => 1]);
        DB::table('master_products')->insert([['id' => 610, 'name' => 'W300 Black'], ['id' => 611, 'name' => 'W300 White']]);
        DB::table('serial_numbers')->insert(['id' => 5, 'serial_number' => 'B019', 'master_product_id' => 610, 'location_type' => 'customer']);
        DB::table('unit_on_walls')->insert([
            'id' => 1, 'customer_id' => 1, 'building_id' => 1, 'product_id' => 610, 'product_name' => 'W300 Black',
            'serial_number_id' => 5, 'serial_number' => 'B019', 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function save(array $input): UnitOnWall
    {
        $response = app(UnitOnWallController::class)->update(Request::create('/', 'PUT', $input + [
            'customer_id' => 1, 'building_id' => 1, 'product_id' => 610, 'serial_number' => 'B019', 'status' => 'active',
        ]), UnitOnWall::findOrFail(1));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        return UnitOnWall::findOrFail(1);
    }

    public function test_changing_product_updates_listed_name_and_serial_product(): void
    {
        $unit = $this->save(['product_id' => 611]);

        $this->assertSame('W300 White', $unit->product_name);
        $this->assertSame(5, (int) $unit->serial_number_id, 'Tautan SN tidak boleh lepas');
        $this->assertSame(611, (int) DB::table('serial_numbers')->where('id', 5)->value('master_product_id'));
    }

    public function test_correcting_a_wrong_scan_renames_the_linked_serial(): void
    {
        $unit = $this->save(['serial_number' => ' 2022012364 ']);

        $this->assertSame(['2022012364', 5], [$unit->serial_number, (int) $unit->serial_number_id]);
        $this->assertSame('2022012364', DB::table('serial_numbers')->where('id', 5)->value('serial_number'));
    }

    public function test_serial_registered_elsewhere_is_refused(): void
    {
        DB::table('warehouses')->insert(['id' => 140, 'name' => 'Gudang SEMARANG']);
        DB::table('serial_numbers')->insert(['id' => 6, 'serial_number' => '24020126', 'master_product_id' => 610, 'location_type' => 'warehouse', 'warehouse_id' => 140]);

        $response = app(UnitOnWallController::class)->update(Request::create('/', 'PUT', [
            'customer_id' => 1, 'building_id' => 1, 'product_id' => 610, 'serial_number' => '24020126', 'status' => 'active',
        ]), UnitOnWall::findOrFail(1));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Gudang SEMARANG', $response->getData(true)['message']);
        $this->assertSame('B019', DB::table('unit_on_walls')->where('id', 1)->value('serial_number'));
    }

    public function test_saving_without_product_change_keeps_everything(): void
    {
        $unit = $this->save(['notes' => 'dicek']);

        $this->assertSame(['W300 Black', 5, 'dicek'], [$unit->product_name, (int) $unit->serial_number_id, $unit->notes]);
        $this->assertSame(610, (int) DB::table('serial_numbers')->where('id', 5)->value('master_product_id'));
    }
}
