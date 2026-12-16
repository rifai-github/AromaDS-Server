<?php

namespace Tests\Feature;

use App\Services\DocumentNumberService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 16 Des 2026: JKT-SO/26-12/0001 dipindah ke Palembang (stock-opnames:move-branch).
 */
class StockOpnameMoveBranchTest extends TestCase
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

        DB::table('branches')->insert([['id' => 23, 'name' => 'Jakarta', 'code' => 'JKT'], ['id' => 39, 'name' => 'PALEMBANG', 'code' => 'PLB']]);
        DB::table('warehouses')->insert([['id' => 122, 'name' => 'Gudang Jakarta', 'branch_id' => 23], ['id' => 137, 'name' => 'Gudang PALEMBANG', 'branch_id' => 39]]);
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => 122, 'master_product_id' => 1, 'quantity' => 24],
            ['warehouse_id' => 122, 'master_product_id' => 2, 'quantity' => 10],
            ['warehouse_id' => 137, 'master_product_id' => 1, 'quantity' => 3],
            ['warehouse_id' => 137, 'master_product_id' => 3, 'quantity' => 7],
        ]);
        DB::table('stock_opnames')->insert(['id' => 82, 'opname_no' => 'JKT-SO/26-12/0001', 'opname_number' => 'JKT-SO/26-12/0001',
            'branch_id' => 23, 'warehouse_id' => 122, 'status' => 'in-progress']);
        DB::table('stock_opname_details')->insert([
            ['stock_opname_id' => 82, 'master_product_id' => 1, 'system_stock' => 24, 'physical_stock' => 5, 'variance' => -19, 'scanned_serial_numbers' => '["A1"]'],
            ['stock_opname_id' => 82, 'master_product_id' => 2, 'system_stock' => 10, 'physical_stock' => null, 'variance' => -10, 'scanned_serial_numbers' => null],
        ]);
        $this->mock(DocumentNumberService::class, fn ($m) => $m->shouldReceive('generate')->andReturn('PLB-SO/26-12/0001'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->artisan('stock-opnames:move-branch', ['opname' => 'JKT-SO/26-12/0001', 'branch' => 'PLB'])->assertSuccessful();

        $this->assertSame(122, (int) DB::table('stock_opnames')->value('warehouse_id'));
    }

    public function test_apply_moves_branch_and_takes_system_stock_from_new_warehouse(): void
    {
        $this->artisan('stock-opnames:move-branch', ['opname' => 'JKT-SO/26-12/0001', 'branch' => 'PLB', '--apply' => true])->assertSuccessful();

        $opname = DB::table('stock_opnames')->first();
        $this->assertSame(['PLB-SO/26-12/0001', 39, 137], [$opname->opname_number, (int) $opname->branch_id, (int) $opname->warehouse_id]);
        $this->assertStringContainsString('JKT-SO/26-12/0001', $opname->notes);

        $rows = DB::table('stock_opname_details')->orderBy('master_product_id')->get()->keyBy('master_product_id');
        $this->assertSame([3, 5, 2, '["A1"]'], [(int) $rows[1]->system_stock, (int) $rows[1]->physical_stock, (int) $rows[1]->variance, $rows[1]->scanned_serial_numbers]);
        $this->assertSame([0, null, 0], [(int) $rows[2]->system_stock, $rows[2]->physical_stock, (int) $rows[2]->variance]);
        $this->assertSame([7, null, -7], [(int) $rows[3]->system_stock, $rows[3]->physical_stock, (int) $rows[3]->variance]);
    }

    public function test_completed_opname_is_refused(): void
    {
        DB::table('stock_opnames')->update(['status' => 'completed']);

        $this->artisan('stock-opnames:move-branch', ['opname' => 'JKT-SO/26-12/0001', 'branch' => 'PLB', '--apply' => true])->assertFailed();
    }
}
