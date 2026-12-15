<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 15 Des 2026 17.17: IRQ approved (selain Hengky/Dicky/Administrator) langsung dibuatkan
 * Stock Adjustment supaya stok cabang masuk dulu.
 */
class InventoryRequestApprovedToStockAdjustmentTest extends TestCase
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
            $table->boolean('is_default')->default(false);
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

        Schema::create('inventory_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('source_warehouse_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('inventory_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_request_id');
            $table->foreignId('master_product_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->integer('approved_qty')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Mantaria'], ['id' => 2, 'name' => 'Hengky'], ['id' => 3, 'name' => 'Administrator'],
        ]);
        DB::table('branches')->insert(['id' => 1, 'name' => 'Jakarta', 'code' => 'JKT']);
        DB::table('warehouses')->insert([
            ['id' => 1, 'name' => 'Gudang BSD-PUSAT', 'branch_id' => 1, 'is_center' => true, 'is_default' => true],
            ['id' => 2, 'name' => 'Gudang Jakarta', 'branch_id' => 1, 'is_center' => false, 'is_default' => false],
        ]);
        DB::table('product_types')->insert([
            ['id' => 1, 'name' => 'Refill', 'has_serial_number' => false, 'is_unit' => false],
            ['id' => 2, 'name' => 'Diffuser', 'has_serial_number' => true, 'is_unit' => true],
        ]);
        DB::table('master_products')->insert([
            ['id' => 10, 'product_type_id' => 1, 'name' => 'Refill A'],
            ['id' => 11, 'product_type_id' => 2, 'name' => 'Diffuser E2000'],
        ]);
        foreach ([[1, 'JKT-IRQ/26-12/0314', 1], [2, 'JKT-IRQ/26-12/0001', 2], [3, 'JKT-IRQ/26-12/0002', 3]] as [$id, $number, $approver]) {
            DB::table('inventory_requests')->insert([
                'id' => $id, 'request_number' => $number, 'branch_id' => 1, 'status' => 'approved', 'approved_by' => $approver,
            ]);
            DB::table('inventory_request_items')->insert([
                ['inventory_request_id' => $id, 'master_product_id' => 10, 'quantity' => 30, 'approved_qty' => 25],
                ['inventory_request_id' => $id, 'master_product_id' => 11, 'quantity' => 5, 'approved_qty' => null],
            ]);
        }
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('inventory-requests:approved-to-stock-adjustment')->assertSuccessful();

        $this->assertSame(0, DB::table('stock_adjustments')->count());
        $this->assertSame('approved', DB::table('inventory_requests')->where('id', 1)->value('status'));
    }

    public function test_apply_puts_plain_stock_in_branch_warehouse_and_leaves_sn_items_as_draft(): void
    {
        $this->artisan('inventory-requests:approved-to-stock-adjustment', ['--apply' => true])->assertSuccessful();

        // Hanya IRQ yang di-approve Mantaria; Hengky & Administrator dilewati.
        $this->assertSame(['completed', 'approved', 'approved'], DB::table('inventory_requests')->orderBy('id')->pluck('status')->all());

        $adjustments = DB::table('stock_adjustments')->orderBy('id')->get();
        $this->assertCount(2, $adjustments);
        $this->assertSame([2, 2], $adjustments->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all(), 'Gudang cabang, bukan pusat');
        $this->assertSame(['approved', 'draft'], $adjustments->pluck('status')->all());
        $this->assertSame(25, (int) DB::table('warehouse_products')->where('warehouse_id', 2)->where('master_product_id', 10)->value('quantity'));
        $this->assertSame(5, (int) DB::table('stock_adjustment_items')->where('stock_adjustment_id', $adjustments[1]->id)->where('master_product_id', 11)->value('adjustment_qty'));
        $this->assertNull(DB::table('warehouse_products')->where('master_product_id', 11)->value('quantity'));
        $this->assertStringContainsString($adjustments[0]->adjustment_no, DB::table('inventory_requests')->where('id', 1)->value('notes'));

        // Diulang: IRQ sudah completed, tidak dobel.
        $this->artisan('inventory-requests:approved-to-stock-adjustment', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('stock_adjustments')->count());
    }
}
