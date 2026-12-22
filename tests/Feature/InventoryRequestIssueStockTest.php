<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryRequestController;
use App\Models\InventoryRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Mas Topan 15 Des 2026 (menggantikan aturan Tim 6 Des): gudang pusat unlimited dan tanpa cabang.
 * Complete Issue hanya mencatat barang keluar (Stock Movement), stok pusat tidak dicek/dipotong.
 */
class InventoryRequestIssueStockTest extends TestCase
{
    private const HO = 10;
    private const OLD_HO = 11;
    private const BRANCH_WH = 20;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_center')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id');
            $table->foreignId('master_product_id');
            $table->decimal('quantity', 12, 2)->default(0);
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->string('movement_no')->nullable();
            $table->string('movement_type');
            $table->foreignId('warehouse_id');
            $table->foreignId('master_product_id');
            $table->integer('quantity');
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->decimal('total_value', 12, 2)->nullable();
            $table->date('movement_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->string('reference_type')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('source_warehouse_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->string('status')->default('draft');
            $table->timestamp('processed_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_request_id');
            $table->foreignId('master_product_id')->nullable();
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('approved_qty', 10, 2)->nullable();
            $table->decimal('issued_qty', 10, 2)->nullable();
            $table->decimal('received_qty', 10, 2)->nullable();
            $table->decimal('returned_qty', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $now = now();
        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'TEST PUSAT', 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'BSD-PUSAT', 'deleted_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'name' => 'Planet Mars', 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('warehouses')->insert([
            ['id' => self::HO, 'name' => 'Gudang TEST PUSAT', 'branch_id' => 1, 'is_center' => true, 'is_active' => true],
            ['id' => self::OLD_HO, 'name' => 'Gudang BSD-PUSAT', 'branch_id' => 2, 'is_center' => true, 'is_active' => false],
            ['id' => self::BRANCH_WH, 'name' => 'Warehouse Mars', 'branch_id' => 3, 'is_center' => false, 'is_active' => true],
        ]);
        DB::table('master_products')->insert([
            ['id' => 1, 'name' => 'Refill Amberwood 250 ml'],
            ['id' => 2, 'name' => 'Baterai AA'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['inventory_request_items', 'inventory_requests', 'inventory_movements', 'warehouse_products', 'warehouses', 'branches', 'master_products'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function makeApprovedRequest(array $items): InventoryRequest
    {
        $id = DB::table('inventory_requests')->insertGetId([
            'request_number' => 'MARS-IRQ/26-12/0011',
            'warehouse_id' => self::BRANCH_WH,
            'branch_id' => 3,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($items as $productId => [$approved, $issued]) {
            DB::table('inventory_request_items')->insert([
                'inventory_request_id' => $id,
                'master_product_id' => $productId,
                'quantity' => $approved,
                'approved_qty' => $approved,
                'issued_qty' => $issued,
            ]);
        }

        return InventoryRequest::findOrFail($id);
    }

    private function stock(int $warehouseId, int $productId): ?float
    {
        $qty = DB::table('warehouse_products')->where('warehouse_id', $warehouseId)->where('master_product_id', $productId)->value('quantity');

        return $qty === null ? null : (float) $qty;
    }

    private function completeIssue(InventoryRequest $inventoryRequest, array $input = [])
    {
        return app(InventoryRequestController::class)->completeIssue(Request::create('/', 'POST', $input), $inventoryRequest);
    }

    public function test_complete_issue_records_movement_without_touching_head_office_stock(): void
    {
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => self::HO, 'master_product_id' => 1, 'quantity' => 10],
            ['warehouse_id' => self::HO, 'master_product_id' => 2, 'quantity' => 5],
        ]);
        // Issued 3 diisi manual; baterai masih kosong, user memilih isi otomatis = approved (2).
        $request = $this->makeApprovedRequest([1 => [4, 3], 2 => [2, null]]);

        $response = $this->completeIssue($request, ['auto_fill' => '1']);

        $this->assertSame('issued', $request->fresh()->status, session('error') ?? '');
        $this->assertSame(self::HO, (int) $request->fresh()->source_warehouse_id, 'Satu-satunya gudang pusat aktif dipakai otomatis');
        $this->assertSame(10.0, $this->stock(self::HO, 1), 'Stok pusat unlimited: tidak dipotong');
        $this->assertSame(5.0, $this->stock(self::HO, 2));
        $this->assertNull($this->stock(self::BRANCH_WH, 1), 'Gudang penerima baru bertambah saat Receiving complete');

        $movements = DB::table('inventory_movements')->orderBy('master_product_id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame('out', $movements[0]->movement_type);
        $this->assertSame(-3, (int) $movements[0]->quantity);
        $this->assertSame('inventory_request', $movements[0]->reference_type);
        $this->assertSame('MARS-IRQ/26-12/0011', $movements[0]->reference_no);
        $this->assertStringContainsString('tercatat', session('success'));
    }

    private function issuedQty(int $productId): ?int
    {
        return (int) DB::table('inventory_request_items')->where('master_product_id', $productId)->value('issued_qty');
    }

    /** Pak Hengky 22 Des 2026: Qty Issued mulai dari 0; 0 yang tidak diisi berarti tidak dikirim. */
    public function test_zero_issued_stays_zero_unless_auto_fill_is_chosen(): void
    {
        $request = $this->makeApprovedRequest([1 => [4, 3], 2 => [2, null]]);

        $this->completeIssue($request);

        $this->assertSame('issued', $request->fresh()->status, session('error') ?? '');
        $this->assertSame(3, $this->issuedQty(1));
        $this->assertSame(0, $this->issuedQty(2));
        $this->assertSame([1], DB::table('inventory_movements')->pluck('master_product_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_auto_fill_only_touches_the_checked_items(): void
    {
        $request = $this->makeApprovedRequest([1 => [4, 0], 2 => [2, 0]]);
        $itemId = $request->items()->where('master_product_id', 1)->value('id');

        $this->completeIssue($request, ['auto_fill' => '1', 'item_ids' => [$itemId]]);

        $this->assertSame('issued', $request->fresh()->status, session('error') ?? '');
        $this->assertSame(4, $this->issuedQty(1));
        $this->assertSame(0, $this->issuedQty(2));
    }

    public function test_complete_issue_is_refused_when_every_item_is_zero(): void
    {
        $request = $this->makeApprovedRequest([1 => [4, null], 2 => [2, 0]]);

        $this->completeIssue($request);

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('masih 0', session('error'));
        $this->assertSame(0, DB::table('inventory_movements')->count());
    }

    public function test_remark_is_editable_only_while_processing(): void
    {
        $request = $this->makeApprovedRequest([1 => [2, 2]]);
        $itemId = $request->items()->value('id');
        $save = fn ($remark) => app(InventoryRequestController::class)->updateItemRemark(Request::create('/', 'POST', ['remark' => $remark]), $itemId);

        $this->assertSame(200, $save('Stok tinggal 2')->getStatusCode());
        $this->completeIssue($request);
        $this->assertSame(422, $save('diubah')->getStatusCode());
        $this->assertSame('Stok tinggal 2', DB::table('inventory_request_items')->where('id', $itemId)->value('notes'));
    }

    public function test_head_office_without_any_stock_still_completes_issue(): void
    {
        $request = $this->makeApprovedRequest([1 => [3, 3], 2 => [2, 2]]);

        $this->completeIssue($request);

        $this->assertSame('issued', $request->fresh()->status, session('error') ?? '');
        $this->assertNull($this->stock(self::HO, 1));
        $this->assertSame(2, DB::table('inventory_movements')->count());
    }

    public function test_source_must_be_an_active_center_warehouse_and_is_required_when_ambiguous(): void
    {
        // Gudang pusat kedua yang aktif membuat pilihan wajib.
        DB::table('warehouses')->where('id', self::OLD_HO)->update(['is_active' => true]);
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => self::OLD_HO, 'master_product_id' => 1, 'quantity' => 4],
        ]);
        $request = $this->makeApprovedRequest([1 => [2, 2]]);

        $this->completeIssue($request);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('Pilih Gudang Asal', session('error'));

        $this->completeIssue($request, ['source_warehouse_id' => self::BRANCH_WH]);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('Gudang Pusat yang aktif', session('error'));

        $this->completeIssue($request, ['source_warehouse_id' => self::OLD_HO]);
        $this->assertSame('issued', $request->fresh()->status);
        $this->assertSame(self::OLD_HO, (int) $request->fresh()->source_warehouse_id);
        $this->assertSame(4.0, $this->stock(self::OLD_HO, 1));
    }

    public function test_center_warehouse_without_branch_is_offered(): void
    {
        DB::table('warehouses')->where('id', self::OLD_HO)->update(['is_active' => true, 'branch_id' => null]);
        $request = $this->makeApprovedRequest([1 => [1, 1]]);
        $ids = app(\App\Services\Warehouse\InventoryRequestStockService::class)
            ->eligibleSourceWarehouses($request)->pluck('id')->all();

        $this->assertSame([self::OLD_HO, self::HO], $ids);
    }
    /**
     * QA 7 Des 2026 (PSTEST-IRQ/26-12/0001): request untuk Gudang Pusat sendiri tidak punya Gudang
     * Asal (dropdown kosong). Inventory Request hanya cabang -> pusat; pesannya harus jelas.
     */
    public function test_request_whose_target_is_a_center_warehouse_gets_a_clear_message(): void
    {
        DB::table('warehouse_products')->insert([['warehouse_id' => self::HO, 'master_product_id' => 1, 'quantity' => 10]]);
        $request = $this->makeApprovedRequest([1 => [1, 1]]);
        $request->update(['warehouse_id' => self::HO, 'branch_id' => 1]);

        $this->completeIssue($request->fresh());

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('Gudang TEST PUSAT adalah Gudang Pusat', session('error'));
        $this->assertSame(10.0, $this->stock(self::HO, 1));
    }

    public function test_center_warehouse_cannot_be_assigned_as_request_target(): void
    {
        $request = $this->makeApprovedRequest([1 => [1, 1]]);
        $request->update(['warehouse_id' => null, 'branch_id' => 1]);

        app(InventoryRequestController::class)->assignWarehouse(
            Request::create('/', 'POST', ['warehouse_id' => self::HO]),
            $request->fresh()
        );

        $this->assertNull($request->fresh()->warehouse_id);
        $this->assertStringContainsString('adalah Gudang Pusat', session('error'));
    }
}
