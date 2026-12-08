<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\StockAdjustment;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 8 Des 2026: DISW600 (non-aktif) masih dihitung di opname, seharusnya ADSW600.
 * stock-opnames:replace-product memindahkan hasil opname/adjustment ke produk yang benar.
 */
class StockOpnameReplaceProductTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        foreach (['product_categories', 'product_types'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->boolean('has_serial_number')->default(false);
                $table->boolean('is_unit')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->integer('minimum_stock')->nullable();
            $table->integer('maximum_stock')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_center')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id');
            $table->foreignId('master_product_id');
            $table->integer('quantity')->default(0);
            $table->integer('minimum_stock')->nullable();
            $table->integer('maximum_stock')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->string('movement_type')->nullable();
            $table->string('movement_no')->nullable();
            $table->date('movement_date')->nullable();
            $table->integer('quantity')->default(0);
            $table->string('reference_no')->nullable();
            $table->string('reference_type')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_no')->nullable();
            $table->string('opname_number')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('person_responsible')->nullable();
            $table->date('opname_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opname_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('system_stock')->default(0);
            $table->integer('physical_stock')->nullable();
            $table->integer('variance')->default(0);
            $table->text('notes')->nullable();
            $table->json('scanned_serial_numbers')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->date('adjustment_date')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by'); // NOT NULL seperti prod
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('adjustment_qty')->default(0);
            $table->string('adjustment_type')->nullable();
            $table->string('notes')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->timestamps();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number');
            $table->foreignId('master_product_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Petugas Gudang', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branches')->insert(['id' => 1, 'name' => 'Jakarta', 'code' => 'JKT']);
        DB::table('warehouses')->insert(['id' => 1, 'name' => 'Gudang Jakarta', 'branch_id' => 1]);
        DB::table('product_types')->insert(['id' => 2, 'name' => 'Refill', 'has_serial_number' => false, 'is_unit' => false]);
        DB::table('master_products')->insert(['id' => 20, 'product_type_id' => 2, 'name' => 'Refill Bakers Life', 'sku' => 'RF-BL']);
        DB::table('warehouse_products')->insert(['warehouse_id' => 1, 'master_product_id' => 20, 'quantity' => 3]);

        $this->actingAs(User::findOrFail(1));
    }

    private function seedW600(): array
    {
        DB::table('master_products')->insert([
            ['id' => 600, 'product_type_id' => 2, 'name' => 'ADS Dispenser W600', 'sku' => 'DISW600', 'is_active' => false],
            ['id' => 566, 'product_type_id' => 2, 'name' => 'ADS Difusser W600', 'sku' => 'ADSW600', 'is_active' => true],
        ]);

        // Opname A: hanya DISW600 dihitung. Opname B: DISW600 dan ADSW600 sama-sama dihitung.
        $a = DB::table('stock_opnames')->insertGetId(['opname_number' => 'JKT-SO/26-12/0001', 'warehouse_id' => 1, 'status' => 'in-progress', 'created_by' => 1]);
        $b = DB::table('stock_opnames')->insertGetId(['opname_number' => 'JKT-SO/26-12/0002', 'warehouse_id' => 1, 'status' => 'completed', 'created_by' => 1]);
        DB::table('stock_opname_details')->insert([
            ['stock_opname_id' => $a, 'master_product_id' => 600, 'system_stock' => 0, 'physical_stock' => 2, 'variance' => 2, 'scanned_serial_numbers' => json_encode(['W1', 'W2'])],
            ['stock_opname_id' => $b, 'master_product_id' => 600, 'system_stock' => 0, 'physical_stock' => 3, 'variance' => 3, 'scanned_serial_numbers' => json_encode(['W3', 'W4', 'W5'])],
            ['stock_opname_id' => $b, 'master_product_id' => 566, 'system_stock' => 0, 'physical_stock' => 1, 'variance' => 1, 'scanned_serial_numbers' => json_encode(['A1'])],
        ]);

        $draft = DB::table('stock_adjustments')->insertGetId(['adjustment_no' => 'JKT-ADJ/26-12/0001', 'warehouse_id' => 1, 'status' => 'draft', 'created_by' => 1, 'reason' => 'Adjustment from Stock Opname JKT-SO/26-12/0002']);
        DB::table('stock_adjustment_items')->insert([
            ['stock_adjustment_id' => $draft, 'master_product_id' => 600, 'adjustment_qty' => 3, 'adjustment_type' => 'increase', 'serial_numbers' => json_encode(['W3', 'W4', 'W5'])],
            ['stock_adjustment_id' => $draft, 'master_product_id' => 566, 'adjustment_qty' => 1, 'adjustment_type' => 'increase', 'serial_numbers' => json_encode(['A1'])],
        ]);

        // Adjustment approved di gudang 1: DISW600 +2 sudah masuk stok, SN M1/M2 terdaftar.
        $approved = DB::table('stock_adjustments')->insertGetId(['adjustment_no' => 'JKT-ADJ/26-12/0002', 'warehouse_id' => 1, 'status' => 'approved', 'created_by' => 1, 'reason' => 'x']);
        DB::table('stock_adjustment_items')->insert(['stock_adjustment_id' => $approved, 'master_product_id' => 600, 'adjustment_qty' => 2, 'adjustment_type' => 'increase', 'serial_numbers' => json_encode(['M1', 'M2'])]);
        DB::table('warehouse_products')->insert(['warehouse_id' => 1, 'master_product_id' => 600, 'quantity' => 2]);
        DB::table('serial_numbers')->insert([
            ['serial_number' => 'M1', 'master_product_id' => 600, 'warehouse_id' => 1, 'status' => 'ready'],
            ['serial_number' => 'M2', 'master_product_id' => 600, 'warehouse_id' => 1, 'status' => 'ready'],
        ]);
        DB::table('inventory_movements')->insert(['warehouse_id' => 1, 'master_product_id' => 600, 'movement_type' => 'in', 'quantity' => 2, 'reference_no' => 'JKT-ADJ/26-12/0002', 'notes' => 'opname']);

        return [$a, $b, $draft, $approved];
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->seedW600();

        $this->artisan('stock-opnames:replace-product', ['from' => 'DISW600', 'to' => 'ADSW600'])->assertExitCode(0);

        $this->assertSame(2, DB::table('stock_opname_details')->where('master_product_id', 600)->count());
        $this->assertSame(2, DB::table('stock_adjustment_items')->where('master_product_id', 600)->count());
    }

    public function test_apply_moves_opname_counts_adjustments_and_approved_stock(): void
    {
        [$a, $b, $draft, $approved] = $this->seedW600();

        $this->artisan('stock-opnames:replace-product', ['from' => 'DISW600', 'to' => 'ADSW600', '--apply' => true])->assertExitCode(0);

        $this->assertSame(0, DB::table('stock_opname_details')->where('master_product_id', 600)->count());
        $rowA = DB::table('stock_opname_details')->where('stock_opname_id', $a)->first();
        $this->assertSame([566, 2], [(int) $rowA->master_product_id, (int) $rowA->physical_stock], 'opname A: produk diganti');
        $rowB = DB::table('stock_opname_details')->where('stock_opname_id', $b)->get();
        $this->assertCount(1, $rowB, 'opname B: baris digabung');
        $this->assertSame([4, 4], [(int) $rowB[0]->physical_stock, (int) $rowB[0]->variance]);
        $this->assertEqualsCanonicalizing(['A1', 'W3', 'W4', 'W5'], json_decode($rowB[0]->scanned_serial_numbers, true));

        $items = DB::table('stock_adjustment_items')->where('stock_adjustment_id', $draft)->get();
        $this->assertCount(1, $items);
        $this->assertSame([566, 4], [(int) $items[0]->master_product_id, (int) $items[0]->adjustment_qty]);
        $this->assertEqualsCanonicalizing(['A1', 'W3', 'W4', 'W5'], json_decode($items[0]->serial_numbers, true));

        $this->assertSame(0, $this->stock(600));
        $this->assertSame(2, $this->stock(566));
        $this->assertSame(2, DB::table('serial_numbers')->where('master_product_id', 566)->count());
        $this->assertSame(566, (int) DB::table('inventory_movements')->where('reference_no', 'JKT-ADJ/26-12/0002')->value('master_product_id'));
        $this->assertSame(566, (int) DB::table('stock_adjustment_items')->where('stock_adjustment_id', $approved)->value('master_product_id'));
    }

    public function test_refuses_when_the_approved_stock_was_already_used(): void
    {
        $this->seedW600();
        DB::table('warehouse_products')->where('master_product_id', 600)->update(['quantity' => 1]);

        $this->artisan('stock-opnames:replace-product', ['from' => 'DISW600', 'to' => 'ADSW600', '--apply' => true])->assertExitCode(1);
        $this->assertSame(2, DB::table('stock_opname_details')->where('master_product_id', 600)->count());
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('warehouse_products')->where('warehouse_id', 1)->where('master_product_id', $productId)->value('quantity');
    }
}
