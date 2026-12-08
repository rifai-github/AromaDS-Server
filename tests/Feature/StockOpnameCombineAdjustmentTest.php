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
 * Pak Hengky 7 Des 2026: Bali/Makassar/Yogya/Pekanbaru sempat opname per kondisi (Baru/Bekas/Rusak
 * = 3 opname satu gudang). Dengan aturan "opname terakhir berlaku" stok jadi hanya hitungan kondisi
 * terakhir; stock-opnames:combine-adjustment menjumlah ketiganya menjadi satu adjustment.
 */
class StockOpnameCombineAdjustmentTest extends TestCase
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

        DB::table('users')->insert(['id' => 1, 'name' => 'Petugas Gudang', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branches')->insert(['id' => 1, 'name' => 'Jakarta', 'code' => 'JKT']);
        DB::table('warehouses')->insert(['id' => 1, 'name' => 'Gudang Jakarta', 'branch_id' => 1]);
        DB::table('product_types')->insert(['id' => 2, 'name' => 'Refill', 'has_serial_number' => false, 'is_unit' => false]);
        DB::table('master_products')->insert(['id' => 20, 'product_type_id' => 2, 'name' => 'Refill Bakers Life', 'sku' => 'RF-BL']);
        DB::table('warehouse_products')->insert(['warehouse_id' => 1, 'master_product_id' => 20, 'quantity' => 3]);

        $this->actingAs(User::findOrFail(1));
    }

    private function stock(int $productId = 20): int
    {
        return (int) DB::table('warehouse_products')->where('warehouse_id', 1)->where('master_product_id', $productId)->value('quantity');
    }

    /** 3 opname approved (Baru 5, Bekas 2, Rusak 1 untuk produk 20), stok gudang 3. */
    private function conditionOpnames(): array
    {
        DB::table('master_products')->insert([
            ['id' => 21, 'product_type_id' => 2, 'name' => 'Baterai', 'sku' => 'BAT'],
            ['id' => 22, 'product_type_id' => 2, 'name' => 'Refill Tidak Dihitung', 'sku' => 'RF-X'],
        ]);
        DB::table('warehouse_products')->insert(['warehouse_id' => 1, 'master_product_id' => 22, 'quantity' => 6]);

        $numbers = [];
        foreach ([[5, 4], [2, null], [1, null]] as $index => [$refill, $battery]) {
            $number = 'JKT-SO/26-12/000'.($index + 2);
            $id = DB::table('stock_opnames')->insertGetId([
                'opname_number' => $number, 'warehouse_id' => 1, 'branch_id' => 1, 'status' => 'approved', 'created_by' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('stock_opname_details')->insert([
                ['stock_opname_id' => $id, 'master_product_id' => 20, 'system_stock' => 3, 'physical_stock' => $refill, 'variance' => $refill - 3],
                ['stock_opname_id' => $id, 'master_product_id' => 21, 'system_stock' => 0, 'physical_stock' => $battery, 'variance' => (int) $battery],
                ['stock_opname_id' => $id, 'master_product_id' => 22, 'system_stock' => 6, 'physical_stock' => null, 'variance' => -6],
            ]);
            $numbers[] = $number;
        }

        // Adjustment draft "terakhir berlaku" yang sudah terlanjur dibuat dari opname Bekas.
        DB::table('stock_adjustments')->insert([
            'adjustment_no' => 'JKT-ADJ/26-12/0002', 'warehouse_id' => 1, 'status' => 'draft', 'created_by' => 1,
            'reason' => 'Adjustment from Stock Opname '.$numbers[1], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $numbers;
    }

    public function test_dry_run_writes_nothing(): void
    {
        $numbers = $this->conditionOpnames();

        $this->artisan('stock-opnames:combine-adjustment', ['opnames' => $numbers])->assertExitCode(0);

        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(['approved'], StockOpname::pluck('status')->unique()->values()->all());
    }

    public function test_apply_sums_the_conditions_into_one_adjustment(): void
    {
        $numbers = $this->conditionOpnames();

        $this->artisan('stock-opnames:combine-adjustment', ['opnames' => $numbers, '--apply' => true])->assertExitCode(0);

        $this->assertSame(0, StockAdjustment::where('reason', 'Adjustment from Stock Opname '.$numbers[1])->count(), 'draft lama dihapus');
        $adjustment = StockAdjustment::firstOrFail();
        $this->assertSame('Adjustment from Stock Opname '.implode(' + ', $numbers), $adjustment->reason);
        $this->assertSame('draft', $adjustment->status);
        $this->assertSame(1, (int) $adjustment->created_by, 'created_by wajib di prod');

        $items = DB::table('stock_adjustment_items')->where('stock_adjustment_id', $adjustment->id)->get()->keyBy('master_product_id');
        $this->assertSame(['increase', 5], [$items[20]->adjustment_type, (int) $items[20]->adjustment_qty], '5+2+1 = 8, stok 3');
        $this->assertSame(['increase', 4], [$items[21]->adjustment_type, (int) $items[21]->adjustment_qty]);
        $this->assertFalse($items->has(22), 'produk yang tidak dihitung tidak disentuh');

        $adjustment->approve(1);
        $this->assertSame(8, $this->stock(20));
        $this->assertSame(4, $this->stock(21));
        $this->assertSame(6, $this->stock(22));

        foreach (StockOpname::all() as $opname) {
            $this->assertSame('completed', $opname->status);
            $this->assertFalse($opname->canCreateStockAdjustment(), $opname->opname_number.' tidak boleh bikin adjustment sendiri lagi');
            $this->assertNotNull($opname->unpostBlockedReason());
            $this->assertSame([$adjustment->id], $opname->liveStockAdjustments()->pluck('id')->all());
        }
        $this->assertSame($numbers, $adjustment->sourceStockOpnames()->pluck('opname_number')->all());
    }

    public function test_deleting_the_combined_draft_reopens_every_source_opname(): void
    {
        $numbers = $this->conditionOpnames();
        $this->artisan('stock-opnames:combine-adjustment', ['opnames' => $numbers, '--apply' => true])->assertExitCode(0);
        $adjustment = StockAdjustment::firstOrFail();

        $response = app(\App\Http\Controllers\Warehouse\StockAdjustmentController::class)->destroy($adjustment);
        $this->assertSame('success', $response->getData(true)['status']);

        $this->assertSame(['approved'], StockOpname::pluck('status')->unique()->values()->all());
    }

    public function test_refuses_opnames_from_different_warehouses_or_already_approved_adjustments(): void
    {
        $numbers = $this->conditionOpnames();
        DB::table('stock_opnames')->where('opname_number', $numbers[2])->update(['warehouse_id' => 2]);
        $this->artisan('stock-opnames:combine-adjustment', ['opnames' => $numbers, '--apply' => true])->assertExitCode(1);

        DB::table('stock_opnames')->where('opname_number', $numbers[2])->update(['warehouse_id' => 1]);
        DB::table('stock_adjustments')->update(['status' => 'approved']);
        $this->artisan('stock-opnames:combine-adjustment', ['opnames' => $numbers, '--apply' => true])->assertExitCode(1);
        $this->assertSame(1, StockAdjustment::count());
    }

    public function test_approve_names_serials_scanned_in_two_source_opnames(): void
    {
        // Pak Hengky 8 Des 2026 (DIY-ADJ/26-12/0001): SN 25090278 discan di SO Bekas dan SO "-",
        // gabungan qty 38 tapi SN unik 37. Pesan gagal approve harus menyebut SN itu.
        DB::table('product_types')->insert(['id' => 3, 'name' => 'Dispenser', 'has_serial_number' => true, 'is_unit' => true]);
        DB::table('master_products')->insert(['id' => 30, 'product_type_id' => 3, 'name' => 'ADS Dispenser 108', 'sku' => 'DIS108']);
        foreach ([['DIY-SO/26-12/0005', ['A1', 'DUP']], ['DIY-SO/26-12/0006', ['DUP']]] as [$number, $serials]) {
            $id = DB::table('stock_opnames')->insertGetId(['opname_number' => $number, 'warehouse_id' => 1, 'status' => 'completed']);
            DB::table('stock_opname_details')->insert([
                'stock_opname_id' => $id, 'master_product_id' => 30, 'physical_stock' => count($serials),
                'variance' => count($serials), 'scanned_serial_numbers' => json_encode($serials),
            ]);
        }
        $adjustmentId = DB::table('stock_adjustments')->insertGetId([
            'adjustment_no' => 'DIY-ADJ/26-12/0001', 'warehouse_id' => 1, 'status' => 'waiting for approval', 'created_by' => 1,
            'reason' => StockAdjustment::OPNAME_REASON_PREFIX.'DIY-SO/26-12/0005'.StockAdjustment::OPNAME_REASON_SEPARATOR.'DIY-SO/26-12/0006',
        ]);
        DB::table('stock_adjustment_items')->insert([
            'stock_adjustment_id' => $adjustmentId, 'master_product_id' => 30, 'adjustment_qty' => 3,
            'adjustment_type' => 'increase', 'serial_numbers' => json_encode(['A1', 'DUP']),
        ]);

        try {
            StockAdjustment::findOrFail($adjustmentId)->approve(1);
            $this->fail('Approve seharusnya ditolak.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $message = $e->errors()['serial_numbers'][0];
            $this->assertStringContainsString('baru ada 2', $message);
            $this->assertStringContainsString('lebih dari satu opname: DUP', $message);
        }
    }
}
