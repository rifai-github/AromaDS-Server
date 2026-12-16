<?php

namespace Tests\Feature;

use App\Models\WarehouseProduct;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Topan 16 Des 2026: Material Assign menampilkan stok 5 padahal ready 4 + rusak 1.
class WarehouseUsableStockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id');
            $table->foreignId('master_product_id');
            $table->integer('quantity')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('condition_status')->nullable();
            $table->string('location_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        foreach (['unit_on_walls', 'serial_numbers', 'warehouse_products'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_broken_units_still_in_the_warehouse_are_not_usable_stock(): void
    {
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => 1, 'master_product_id' => 10, 'quantity' => 5],
            ['warehouse_id' => 1, 'master_product_id' => 11, 'quantity' => 7],
            ['warehouse_id' => 1, 'master_product_id' => 12, 'quantity' => 0],
        ]);
        $sn = fn ($product, $status, $condition, $location = 'warehouse', $warehouse = 1) => DB::table('serial_numbers')->insertGetId([
            'warehouse_id' => $warehouse, 'master_product_id' => $product, 'status' => $status,
            'condition_status' => $condition, 'location_type' => $location,
        ]);

        $sn(10, 'ready', 'new');
        $sn(10, 'broken', 'damaged');                 // dihitung rusak
        $sn(10, 'broken', 'damaged', 'customer');     // bukan di gudang
        $sn(10, 'on_hand', 'damaged', 'technician');  // dibawa teknisi
        $sn(10, 'broken', 'damaged', 'warehouse', 2); // gudang lain
        $sn(12, 'ready', 'damaged');                  // ready tapi kondisi Rusak

        $this->assertSame(4.0, WarehouseProduct::usableQuantity(1, 10));
        $this->assertSame(7.0, WarehouseProduct::usableQuantity(1, 11));
        $this->assertSame(0.0, WarehouseProduct::usableQuantity(1, 12)); // tidak pernah minus
        $this->assertSame(0.0, WarehouseProduct::usableQuantity(1, 99));
    }
}
