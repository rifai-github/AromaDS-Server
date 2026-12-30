<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\StockOpname;
use App\Models\StockOpnameDetail;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StockOpnameBlindCountVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('roles')->nullable();
            $table->string('data_restriction')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->json('permissions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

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
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->string('packaging_size')->nullable();
            $table->string('unit')->nullable();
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
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('completion_date')->nullable();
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
            $table->integer('system_stock')->nullable();
            $table->integer('physical_stock')->nullable();
            $table->integer('variance')->nullable();
            $table->json('scanned_serial_numbers')->nullable();
            $table->timestamps();
        });

        // show() builds the scan-modal checklist, which resolves in one query which
        // products carry serial numbers.
        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->string('location_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Tombol Unpost disembunyikan selama Stock Adjustment hasil opname masih ada.
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('reason')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert([
            [
                'id' => 10,
                'name' => 'Warehouse Admin',
                'email' => 'warehouse-admin@example.test',
                'roles' => 'Warehouse Admin',
                'data_restriction' => 'branch',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 11,
                'name' => 'Management User',
                'email' => 'management@example.test',
                'roles' => 'Management Manager',
                'data_restriction' => 'all',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            [
                'id' => 5,
                'name' => 'Warehouse Admin',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 6,
                'name' => 'Management Manager',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('permissions')->insert([
            [
                'id' => 7,
                'name' => 'warehouse.stock-opnames.approve',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 8,
                'name' => 'warehouse.stock-opnames.view-system-stock',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 9,
                'name' => 'warehouse.stock-opnames.create',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 10,
                'name' => 'warehouse.stock-opnames.update',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('user_roles')->insert([
            [
                'user_id' => 10,
                'role_id' => 5,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => 11,
                'role_id' => 6,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('role_permissions')->insert([
            'role_id' => 5,
            'permission_id' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('branches')->insert([
            'id' => 1,
            'name' => 'Bandung Branch',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Warehouse Bandung',
            'branch_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('master_products')->insert([
            'id' => 1,
            'name' => 'Aroma Diffuser Premium',
            'sku' => 'AD001',
            'packaging_size' => '500ml',
            'unit' => 'milliliter',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'stock_adjustments',
            'serial_numbers',
            'stock_opname_details',
            'stock_opnames',
            'master_products',
            'warehouses',
            'branches',
            'user_permission',
            'role_permissions',
            'user_roles',
            'permissions',
            'roles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_approver_cannot_see_system_stock_while_opname_is_in_progress(): void
    {
        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpname('in-progress');

        $this->assertStringNotContainsString('System Stock', $html);
        $this->assertStringNotContainsString('Variance', $html);
        $this->assertDoesNotMatchRegularExpression('/>\s*42\s*<\/td>/', $html);
    }

    public function test_approver_cannot_see_system_stock_after_opname_is_ready_for_approval_without_explicit_permission(): void
    {
        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpname('waiting for approval');

        $this->assertStringNotContainsString('System Stock', $html);
        $this->assertStringNotContainsString('Variance', $html);
        $this->assertDoesNotMatchRegularExpression('/>\s*42\s*<\/td>/', $html);
    }

    public function test_user_with_system_stock_permission_can_see_system_stock_after_opname_is_ready_for_approval(): void
    {
        DB::table('role_permissions')->insert([
            'role_id' => 5,
            'permission_id' => 8,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpname('waiting for approval');

        $this->assertStringContainsString('System Stock', $html);
        $this->assertStringContainsString('Variance', $html);
        $this->assertMatchesRegularExpression('/>\s*42\s*<\/td>/', $html);
    }

    public function test_user_with_system_stock_permission_can_see_system_stock_while_opname_is_in_progress(): void
    {
        DB::table('role_permissions')->insert([
            'role_id' => 5,
            'permission_id' => 8,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpname('in-progress');

        $this->assertStringContainsString('System Stock', $html);
        $this->assertStringContainsString('Variance', $html);
        $this->assertMatchesRegularExpression('/>\s*42\s*<\/td>/', $html);
    }

    public function test_management_user_can_see_system_stock_without_explicit_permission(): void
    {
        Auth::login(User::findOrFail(11));

        $html = $this->renderStockOpname('approved');

        $this->assertStringContainsString('System Stock', $html);
        $this->assertStringContainsString('Variance', $html);
        $this->assertMatchesRegularExpression('/>\s*42\s*<\/td>/', $html);
    }

    public function test_approved_opname_detail_shows_unpost_action_for_approver(): void
    {
        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpname('approved');

        $this->assertStringContainsString('Unpost', $html);
        $this->assertStringContainsString('unpostForm', $html);
    }

    public function test_stock_opname_index_hides_create_action_without_create_permission(): void
    {
        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpnameIndex();

        $this->assertStringNotContainsString('Add New Opname', $html);
    }

    public function test_stock_opname_index_shows_create_action_with_create_permission(): void
    {
        DB::table('role_permissions')->insert([
            'role_id' => 5,
            'permission_id' => 9,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::findOrFail(10));

        $html = $this->renderStockOpnameIndex();

        $this->assertStringContainsString('Add New Opname', $html);
        $this->assertStringContainsString('onclick="openCreateModal()"', $html);
    }

    public function test_stock_opname_detail_hides_update_actions_without_update_permission(): void
    {
        Auth::login(User::findOrFail(10));

        $draftHtml = $this->renderStockOpname('draft');
        $this->assertStringNotContainsString('Start Opname', $draftHtml);

        $inProgressHtml = $this->renderStockOpname('in-progress');
        $this->assertStringContainsString('Export Stock', $inProgressHtml);
        $this->assertStringNotContainsString('Import Stock', $inProgressHtml);
        $this->assertStringNotContainsString('Complete Opname', $inProgressHtml);
        $this->assertStringNotContainsString('class="form-control text-center physical-input font-weight-bold"', $inProgressHtml);
        $this->assertStringNotContainsString('onclick="openQRModal(', $inProgressHtml);

        $approvedHtml = $this->renderStockOpname('approved');
        $this->assertStringNotContainsString('Create Stock Adjustment', $approvedHtml);
    }

    public function test_stock_opname_detail_shows_update_actions_with_update_permission(): void
    {
        DB::table('role_permissions')->insert([
            'role_id' => 5,
            'permission_id' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::findOrFail(10));

        $draftHtml = $this->renderStockOpname('draft');
        $this->assertStringContainsString('Start Opname', $draftHtml);

        $inProgressHtml = $this->renderStockOpname('in-progress');
        $this->assertStringContainsString('Import Stock', $inProgressHtml);
        $this->assertStringContainsString('Complete Opname', $inProgressHtml);
        $this->assertStringContainsString('class="form-control text-center physical-input font-weight-bold"', $inProgressHtml);
        $this->assertStringContainsString('onclick="openQRModal(', $inProgressHtml);

        // Pak Hengky 30 Des 2026: Create Stock Adjustment butuh izin Stock Adjustment juga.
        $this->assertStringNotContainsString('Create Stock Adjustment', $this->renderStockOpname('approved'));

        DB::table('permissions')->insert(['id' => 99, 'name' => 'warehouse.stock-adjustments.create', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => 5, 'permission_id' => 99, 'created_at' => now(), 'updated_at' => now()]);
        Auth::login(User::findOrFail(10));

        $this->assertStringContainsString('Create Stock Adjustment', $this->renderStockOpname('approved'));
    }

    // Pak Hengky 7 Des 2026: Unpost kembali ke In-Progress, bukan Draft (Start Opname).
    public function test_unpost_returns_approved_opname_to_in_progress(): void
    {
        Auth::login(User::findOrFail(10));

        $this->renderStockOpname('approved');

        $request = Request::create('/warehouse/stock-opnames/20/unpost', 'POST');
        $request->headers->set('Accept', 'application/json');

        $response = app(StockOpnameController::class)
            ->unpost($request, StockOpname::findOrFail(20));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('in-progress', DB::table('stock_opnames')->where('id', 20)->value('status'));
    }

    public function test_scanned_serial_numbers_preserve_duplicate_batch_values(): void
    {
        Auth::login(User::findOrFail(10));

        $this->renderStockOpname('in-progress');

        $request = Request::create('/warehouse/stock-opnames/details/1/update', 'POST', [
            'scanned_serial_numbers' => ['BATCH-001', 'BATCH-001', 'BATCH-002'],
        ]);

        $response = app(StockOpnameController::class)
            ->updateDetail($request, StockOpnameDetail::where('stock_opname_id', 20)->firstOrFail());

        $this->assertSame(200, $response->getStatusCode());

        $stored = json_decode(
            DB::table('stock_opname_details')
                ->where('stock_opname_id', 20)
                ->value('scanned_serial_numbers'),
            true
        );

        $this->assertSame(['BATCH-001', 'BATCH-001', 'BATCH-002'], $stored);
    }

    private function renderStockOpname(string $status): string
    {
        DB::table('stock_opnames')->delete();
        DB::table('stock_opname_details')->delete();

        DB::table('stock_opnames')->insert([
            'id' => 20,
            'opname_no' => 'BDG-SO/26-05/0001',
            'opname_number' => 'BDG-SO/26-05/0001',
            'branch_id' => 1,
            'warehouse_id' => 1,
            'person_responsible' => 10,
            'opname_date' => '2026-05-11',
            'status' => $status,
            'created_by' => 10,
            'updated_by' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('stock_opname_details')->insert([
            'stock_opname_id' => 20,
            'master_product_id' => 1,
            'system_stock' => 42,
            'physical_stock' => null,
            'variance' => -42,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return app(StockOpnameController::class)
            ->show(StockOpname::findOrFail(20))
            ->render();
    }

    private function renderStockOpnameIndex(): string
    {
        return view('warehouse.stock-opnames.index', [
            'stockOpnames' => StockOpname::query()->paginate(25),
            'managedWarehouse' => null,
        ])->render();
    }
}
