<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryRequestController;
use App\Models\InventoryRequest;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Catatan klien #3 (Des 2026): status Processing dimulai saat Assign Warehouse.
 * Alur: draft → pending → approved → processing → issued → shipped → completed.
 */
class InventoryRequestProcessingStatusTest extends TestCase
{
    private const HO = 10;
    private const BRANCH_WH = 20;
    private const OTHER_BRANCH_WH = 30;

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
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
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

        // HasComprehensiveAuditTrail menulis audit saat ada user login.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('action')->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();
            $table->longText('changed_fields')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('page_name')->nullable();
            $table->string('module_name')->nullable();
            $table->string('reference_number')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'TEST PUSAT', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'name' => 'Planet Mars', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'name' => 'Planet Venus', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('warehouses')->insert([
            ['id' => self::HO, 'name' => 'Gudang TEST PUSAT', 'branch_id' => 1, 'is_center' => true, 'is_active' => true],
            ['id' => self::BRANCH_WH, 'name' => 'Warehouse Mars', 'branch_id' => 3, 'is_center' => false, 'is_active' => true],
            ['id' => self::OTHER_BRANCH_WH, 'name' => 'Warehouse Venus', 'branch_id' => 4, 'is_center' => false, 'is_active' => true],
        ]);
        DB::table('master_products')->insert([
            ['id' => 1, 'name' => 'Refill Amberwood 250 ml'],
            ['id' => 2, 'name' => 'Baterai AA'],
        ]);
        DB::table('warehouse_products')->insert([
            ['warehouse_id' => self::HO, 'master_product_id' => 1, 'quantity' => 10],
            ['warehouse_id' => self::HO, 'master_product_id' => 2, 'quantity' => 5],
        ]);

        // Approver: Admin/Management selalu lolos canApprove; di sini cukup di-stub.
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('canApprove')->andReturn(true);
        $user->shouldReceive('bypassesPermissionChecks')->andReturn(true);
        $user->id = 7;
        $user->name = 'Logistik HO';
        Auth::setUser($user);
    }

    protected function tearDown(): void
    {
        foreach (['inventory_request_items', 'inventory_requests', 'inventory_movements', 'warehouse_products', 'warehouses', 'branches', 'master_products', 'audit_logs'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function controller(): InventoryRequestController
    {
        return app(InventoryRequestController::class);
    }

    private function makeRequest(string $status, ?int $warehouseId = null, array $items = [1 => 4, 2 => 2]): InventoryRequest
    {
        $id = DB::table('inventory_requests')->insertGetId([
            'request_number' => 'MARS-IRQ/26-12/0042',
            'warehouse_id' => $warehouseId,
            'branch_id' => 3,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($items as $productId => $qty) {
            DB::table('inventory_request_items')->insert([
                'inventory_request_id' => $id,
                'master_product_id' => $productId,
                'quantity' => $qty,
                'approved_qty' => in_array($status, ['approved', 'processing'], true) ? $qty : null,
            ]);
        }

        return InventoryRequest::findOrFail($id);
    }

    private function stock(int $warehouseId, int $productId): ?float
    {
        $qty = DB::table('warehouse_products')->where('warehouse_id', $warehouseId)->where('master_product_id', $productId)->value('quantity');

        return $qty === null ? null : (float) $qty;
    }

    private function updateIssuedQty(InventoryRequest $inventoryRequest, int $productId, $value)
    {
        $itemId = DB::table('inventory_request_items')
            ->where('inventory_request_id', $inventoryRequest->id)
            ->where('master_product_id', $productId)
            ->value('id');

        return $this->controller()->updateItemQty(
            Request::create('/', 'POST', ['field' => 'issued_qty', 'value' => $value]),
            $itemId
        );
    }

    public function test_approve_assign_warehouse_processing_then_complete_issue(): void
    {
        $request = $this->makeRequest('pending');

        // 1. Approve: belum ada gudang, jadi tetap Approved.
        $this->controller()->approve($request);
        $request->refresh();
        $this->assertSame('approved', $request->status, session('error') ?? '');
        $this->assertNull($request->warehouse_id);
        $this->assertFalse($request->isReadyToIssue());

        // 2. Approved tanpa gudang belum bisa di-issue: Qty Issued terkunci & Complete Issue ditolak.
        $locked = $this->updateIssuedQty($request, 1, 3);
        $this->assertSame(422, $locked->getStatusCode());
        $this->assertStringContainsString('Assign Warehouse', $locked->getData(true)['message']);

        $this->controller()->completeIssue(Request::create('/', 'POST'), $request);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('Assign Warehouse', session('error'));
        $this->assertSame(10.0, $this->stock(self::HO, 1), 'Stok pusat belum boleh berkurang');

        // 3. Gudang beda cabang ditolak, status tidak berubah.
        $this->controller()->assignWarehouse(Request::create('/', 'POST', ['warehouse_id' => self::OTHER_BRANCH_WH]), $request);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertNull($request->fresh()->warehouse_id);

        // 4. Assign Warehouse → Processing.
        $this->controller()->assignWarehouse(Request::create('/', 'POST', ['warehouse_id' => self::BRANCH_WH]), $request);
        $request->refresh();
        $this->assertSame('processing', $request->status, session('error') ?? '');
        $this->assertSame(self::BRANCH_WH, (int) $request->warehouse_id);
        $this->assertTrue($request->isReadyToIssue());

        // 5. Processing: Qty Issued bisa diisi (baterai 0 → user memilih isi otomatis = approved).
        $edited = $this->updateIssuedQty($request, 1, 3);
        $this->assertSame(200, $edited->getStatusCode(), json_encode($edited->getData(true)));

        // 6. Complete Issue dari Processing → Issued.
        $this->controller()->completeIssue(Request::create('/', 'POST', ['auto_fill' => '1']), $request);
        $request->refresh();
        $this->assertSame('issued', $request->status, session('error') ?? '');
        $this->assertSame(self::HO, (int) $request->source_warehouse_id);
        // Mas Topan 15 Des 2026: stok pusat unlimited, Complete Issue hanya mencatat movement.
        $this->assertSame(10.0, $this->stock(self::HO, 1));
        $this->assertSame(5.0, $this->stock(self::HO, 2));
        $this->assertSame(2, DB::table('inventory_movements')->count());
    }

    public function test_back_to_pending_from_processing_keeps_warehouse_and_reapprove_returns_to_processing(): void
    {
        $request = $this->makeRequest('processing', self::BRANCH_WH);
        DB::table('inventory_request_items')->where('master_product_id', 1)->update(['issued_qty' => 3]);

        $this->controller()->backToPending($request);
        $request->refresh();
        $this->assertSame('pending', $request->status, session('error') ?? '');
        $this->assertSame(self::BRANCH_WH, (int) $request->warehouse_id, 'Gudang tidak dihapus');
        $this->assertSame(3.0, (float) DB::table('inventory_request_items')->where('master_product_id', 1)->value('issued_qty'));
        $this->assertSame(10.0, $this->stock(self::HO, 1), 'Tidak ada pergerakan stok');

        $this->controller()->approve($request);
        $this->assertSame('processing', $request->fresh()->status, session('error') ?? '');
    }

    public function test_issued_request_cannot_go_back_to_pending(): void
    {
        $request = $this->makeRequest('issued', self::BRANCH_WH);

        $this->controller()->backToPending($request);

        $this->assertSame('issued', $request->fresh()->status);
    }

    public function test_legacy_approved_request_with_warehouse_still_completes_issue(): void
    {
        $request = $this->makeRequest('approved', self::BRANCH_WH);

        $this->assertTrue($request->isReadyToIssue());
        $this->assertSame(200, $this->updateIssuedQty($request, 1, 2)->getStatusCode());

        $this->controller()->completeIssue(Request::create('/', 'POST'), $request);

        $this->assertSame('issued', $request->fresh()->status, session('error') ?? '');
        $this->assertSame(10.0, $this->stock(self::HO, 1));
    }

    public function test_backfill_command_is_dry_run_by_default_and_idempotent(): void
    {
        $legacy = $this->makeRequest('approved', self::BRANCH_WH);
        $noWarehouse = $this->makeRequest('approved');
        $pending = $this->makeRequest('pending', self::BRANCH_WH);

        Artisan::call('inventory-requests:backfill-processing');
        $this->assertSame('approved', $legacy->fresh()->status, 'Dry-run tidak mengubah data');

        Artisan::call('inventory-requests:backfill-processing', ['--apply' => true]);
        $this->assertSame('processing', $legacy->fresh()->status);
        $this->assertSame('approved', $noWarehouse->fresh()->status, 'Tanpa gudang tetap approved');
        $this->assertSame('pending', $pending->fresh()->status);

        Artisan::call('inventory-requests:backfill-processing', ['--apply' => true]);
        $this->assertStringContainsString('Tidak ada', Artisan::output());
    }

    public function test_awaiting_issue_statuses_include_processing(): void
    {
        $this->makeRequest('approved');
        $this->makeRequest('processing', self::BRANCH_WH);
        $this->makeRequest('issued', self::BRANCH_WH);

        $this->assertSame(2, InventoryRequest::whereIn('status', InventoryRequest::AWAITING_ISSUE_STATUSES)->count());
    }
}
