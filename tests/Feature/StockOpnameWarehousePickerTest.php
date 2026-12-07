<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Same bug and same fix shape as StockAdjustmentWarehousePickerTest: the
 * create form always submits a specific warehouse_id (a required <select>
 * populated from every active warehouse), but
 * StockOpnameController::resolveWarehouseFromRequest() discarded that pick
 * and re-derived "the" warehouse from the branch via
 * BranchWarehouseResolver::resolveActiveForBranch(), which throws unless the
 * branch has exactly one active warehouse. Confirmed on QA for branch_id=2
 * (Gudang Surabaya + 5 sibling warehouses) - "Failed to create stock opname:
 * Branch ini memiliki lebih dari 1 warehouse aktif."
 */
class StockOpnameWarehousePickerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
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
            $table->string('warehouse_code')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_no')->nullable();
            $table->string('opname_number')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('person_responsible')->nullable();
            $table->date('opname_date')->nullable();
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_opname_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_opname_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->decimal('system_stock', 10, 2)->default(0);
            $table->decimal('physical_stock', 10, 2)->nullable();
            $table->decimal('variance', 10, 2)->default(0);
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Warehouse Manager']);
        Auth::login(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('stock_opname_details');
        Schema::dropIfExists('stock_opnames');
        Schema::dropIfExists('warehouse_products');
        Schema::dropIfExists('master_products');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    /**
     * Tim 30 Nov 2026 (implementasi gudang 2 Des): gudang baru belum punya warehouse_products, jadi
     * opname kosong. "Sertakan semua produk" memuat semua barang gudang dengan stok sistem 0.
     */
    public function test_include_all_products_loads_every_stockable_good_for_an_empty_warehouse(): void
    {
        Schema::table('master_products', function (Blueprint $table) {
            $table->unsignedBigInteger('product_type_id')->nullable();
        });
        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('sku_prefix')->nullable();
            $table->string('source_category')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $branchId = DB::table('branches')->insertGetId(['name' => 'Cabang Mars', 'code' => 'MARS']);
        $warehouse = Warehouse::create(['warehouse_code' => 'WHM', 'name' => 'Warehouse Mars', 'branch_id' => $branchId, 'is_active' => true]);
        $stocked = DB::table('master_products')->insertGetId(['name' => 'Refill A']);
        DB::table('master_products')->insert([['name' => 'Diffuser B'], ['name' => 'Cleaner C']]);
        DB::table('warehouse_products')->insert(['warehouse_id' => $warehouse->id, 'master_product_id' => $stocked, 'quantity' => 7]);

        $store = fn (array $extra) => app(StockOpnameController::class)->store(Request::create('/warehouse/stock-opnames', 'POST', [
            'warehouse_id' => $warehouse->id,
            'opname_date' => now()->toDateString(),
            'status' => 'draft',
        ] + $extra));

        $store([]);
        $this->assertSame(1, DB::table('stock_opname_details')->count(), 'tanpa centang: hanya produk yang tercatat di gudang');

        $store(['include_all_products' => '1']);
        $opnameId = StockOpname::orderByDesc('id')->value('id');
        $details = DB::table('stock_opname_details')->where('stock_opname_id', $opnameId)->get();
        $this->assertCount(3, $details);
        $this->assertSame(7.0, (float) $details->firstWhere('master_product_id', $stocked)->system_stock);
        $this->assertSame(0.0, (float) $details->where('master_product_id', '!=', $stocked)->sum('system_stock'));

        Schema::dropIfExists('product_types');
    }

    /**
     * Pak Hengky 7 Des 2026: DISW600 (ADS Dispenser W600) sudah non-aktif tapi masih muncul di opname
     * baru. Produk non-aktif hanya ikut bila gudang masih mencatat stoknya.
     */
    public function test_inactive_products_without_stock_are_left_out_of_a_new_opname(): void
    {
        Schema::table('master_products', function (Blueprint $table) {
            $table->unsignedBigInteger('product_type_id')->nullable();
        });
        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('sku_prefix')->nullable();
            $table->string('source_category')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $branchId = DB::table('branches')->insertGetId(['name' => 'Cabang Makassar', 'code' => 'MKS']);
        $warehouse = Warehouse::create(['warehouse_code' => 'WHK', 'name' => 'Gudang Makassar', 'branch_id' => $branchId, 'is_active' => true]);
        $active = DB::table('master_products')->insertGetId(['name' => 'Refill A']);
        $inactiveNoStock = DB::table('master_products')->insertGetId(['name' => 'ADS Dispenser W600', 'is_active' => false]);
        $inactiveWithStock = DB::table('master_products')->insertGetId(['name' => 'Diffuser Lama', 'is_active' => false]);
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => $warehouse->id, 'master_product_id' => $inactiveNoStock, 'quantity' => 0],
            ['warehouse_id' => $warehouse->id, 'master_product_id' => $inactiveWithStock, 'quantity' => 4],
        ]);

        foreach ([[], ['include_all_products' => '1']] as $extra) {
            app(StockOpnameController::class)->store(Request::create('/warehouse/stock-opnames', 'POST', [
                'warehouse_id' => $warehouse->id,
                'opname_date' => now()->toDateString(),
                'status' => 'draft',
            ] + $extra));

            $opnameId = StockOpname::orderByDesc('id')->value('id');
            $productIds = DB::table('stock_opname_details')->where('stock_opname_id', $opnameId)->pluck('master_product_id')->all();

            $this->assertNotContains($inactiveNoStock, $productIds, 'non-aktif tanpa stok tidak ikut');
            $this->assertContains($inactiveWithStock, $productIds, 'non-aktif yang masih ada stoknya tetap dihitung');
            if ($extra) {
                $this->assertContains($active, $productIds);
            }
        }

        Schema::dropIfExists('product_types');
    }

    public function test_store_uses_the_exact_picked_warehouse_when_the_branch_has_several(): void
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Cabang Surabaya', 'code' => 'SBY']);
        $main = Warehouse::create(['warehouse_code' => 'WH01', 'name' => 'Gudang Surabaya', 'branch_id' => $branchId, 'is_active' => true]);
        Warehouse::create(['warehouse_code' => 'WH02', 'name' => 'Gudang 1 (Barang Baru) - Surabaya', 'branch_id' => $branchId, 'is_active' => true]);
        Warehouse::create(['warehouse_code' => 'WH03', 'name' => 'Gudang 2 (Barang Bekas) - Surabaya', 'branch_id' => $branchId, 'is_active' => true]);

        $response = app(StockOpnameController::class)->store(Request::create('/warehouse/stock-opnames', 'POST', [
            'warehouse_id' => $main->id,
            'opname_date' => now()->toDateString(),
            'status' => 'draft',
            'notes' => 'test SO',
        ]));

        $payload = json_decode($response->getContent(), true);
        $this->assertSame(200, $response->getStatusCode(), $payload['message'] ?? json_encode($payload));

        $opname = StockOpname::first();
        $this->assertNotNull($opname);
        $this->assertSame($main->id, $opname->warehouse_id, 'Must use the exact warehouse the user picked, not a re-derived one.');
    }

    public function test_branch_fallback_still_rejects_an_ambiguous_branch_when_no_warehouse_was_picked(): void
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Cabang Bali', 'code' => 'BAL']);
        Warehouse::create(['warehouse_code' => 'WH20', 'name' => 'Gudang 1 - Bali', 'branch_id' => $branchId, 'is_active' => true]);
        Warehouse::create(['warehouse_code' => 'WH21', 'name' => 'Gudang 2 - Bali', 'branch_id' => $branchId, 'is_active' => true]);

        $response = app(StockOpnameController::class)->store(Request::create('/warehouse/stock-opnames', 'POST', [
            'branch_id' => $branchId,
            'opname_date' => now()->toDateString(),
            'status' => 'draft',
        ]));

        $payload = json_decode($response->getContent(), true);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('belum ada Gudang Default', $payload['message']);
    }
}
