<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryIssuingController;
use App\Models\InventoryIssuing;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InventoryIssuingRemarksFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->text('roles')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->string('data_restriction')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->foreignId('update_by_1')->nullable();
            $table->timestamp('update_at_1')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('user_access_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('access_type')->nullable();
            $table->json('access_config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_head_id')->nullable();
            $table->timestamps();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('manager')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_admins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_requests', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->foreignId('inventory_request_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->date('issue_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('requested_by')->nullable();
            $table->foreignId('issued_by')->nullable();
            $table->foreignId('received_by')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Kolom Building/Customer (DR 14 Des 2026): issuing -> MI -> job assign -> job schedule.
        Schema::create('material_issues', function (Blueprint $table) {
            $table->id();
            $table->string('issue_number')->nullable();
            $table->softDeletes();
        });
        Schema::create('job_assign_material_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_issue_id');
            $table->foreignId('job_assign_schedule_id');
            $table->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id');
        });
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('job_advice_id')->nullable();
        });
        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('nama_gedung')->nullable();
        });
        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
        });
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
        });
    }

    public function test_list_shows_building_and_customer_and_sorts_by_header(): void
    {
        $user = User::create(['name' => 'Management User', 'email' => 'm@example.test', 'password' => 'x', 'roles' => 'Management Manager']);
        Auth::login($user);
        \DB::table('customers')->insert([['id' => 1, 'name' => 'Tomorrow World'], ['id' => 2, 'name' => 'Alfatih']]);
        \DB::table('buildings')->insert([['id' => 1, 'name' => 'Umara House'], ['id' => 2, 'name' => 'Padang']]);
        \DB::table('job_advices')->insert([['id' => 1, 'customer_id' => 1], ['id' => 2, 'customer_id' => 2]]);
        \DB::table('job_schedules')->insert([['id' => 1, 'building_id' => 1, 'job_advice_id' => 1], ['id' => 2, 'building_id' => 2, 'job_advice_id' => 2]]);
        \DB::table('job_assign_schedules')->insert([['id' => 1, 'job_schedule_id' => 1], ['id' => 2, 'job_schedule_id' => 2]]);
        \DB::table('material_issues')->insert([['id' => 1, 'issue_number' => 'MI-1'], ['id' => 2, 'issue_number' => 'MI-2']]);
        \DB::table('job_assign_material_issues')->insert([['material_issue_id' => 1, 'job_assign_schedule_id' => 1], ['material_issue_id' => 2, 'job_assign_schedule_id' => 2]]);
        InventoryIssuing::create(['issuing_number' => 'WI-A', 'reference_no' => 'MI-1', 'status' => 'pending', 'created_by' => $user->id]);
        InventoryIssuing::create(['issuing_number' => 'WI-B', 'reference_no' => 'MI-2', 'status' => 'pending', 'created_by' => $user->id]);

        $list = fn (array $query) => app(InventoryIssuingController::class)
            ->index(Request::create('/warehouse/inventory-issuings', 'GET', $query))->getData()['issuings'];

        $sorted = $list(['sort' => 'customer__name', 'direction' => 'asc']);
        $this->assertSame(['WI-B', 'WI-A'], $sorted->pluck('issuing_number')->all());
        $this->assertSame('Padang', $sorted->first()->building_names);
        $this->assertSame(['WI-A', 'WI-B'], $list(['sort' => 'issuing_number', 'direction' => 'asc'])->pluck('issuing_number')->all());
        $this->assertSame(['WI-A'], $list(['filter' => ['building__name' => 'umara']])->pluck('issuing_number')->all());
    }

    public function test_inventory_issuing_remarks_filter_uses_contains_search(): void
    {
        $user = User::create([
            'name' => 'Management User',
            'email' => 'management@example.test',
            'password' => 'password',
            'roles' => 'Management Manager',
        ]);

        Auth::login($user);

        InventoryIssuing::create([
            'issuing_number' => 'ISS-BDG',
            'status' => 'sent',
            'remarks' => 'Auto-created from Job Schedule BDG-CSR/26-06/0005',
            'created_by' => $user->id,
        ]);

        InventoryIssuing::create([
            'issuing_number' => 'ISS-JKT',
            'status' => 'sent',
            'remarks' => 'Auto-created from Job Schedule JKT-IF/26-05/0015',
            'created_by' => $user->id,
        ]);

        $request = Request::create('/warehouse/inventory-issuings', 'GET', [
            'filter' => [
                'remarks' => 'BDG-CSR/26-06/',
            ],
        ]);

        $response = app(InventoryIssuingController::class)->index($request);
        $issuings = $response->getData()['issuings'];

        $this->assertSame(1, $issuings->total());
        $this->assertSame('ISS-BDG', $issuings->first()->issuing_number);
    }

    public function test_operation_gudang_can_see_inventory_issuings_for_own_branch_without_access_level(): void
    {
        $operationGudangRoleId = \DB::table('roles')->insertGetId([
            'name' => 'Operation Gudang',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $inventoryIssuingViewPermissionId = \DB::table('permissions')->insertGetId([
            'name' => 'warehouse.inventory-issuings.view',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \DB::table('role_permissions')->insert([
            'role_id' => $operationGudangRoleId,
            'permission_id' => $inventoryIssuingViewPermissionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $staff = User::create([
            'name' => 'Untung Sinaga',
            'email' => 'warehouse@example.test',
            'password' => 'password',
            'roles' => 'Operation Gudang',
            'branch_id' => 1,
        ]);

        \DB::table('user_roles')->insert([
            'user_id' => $staff->id,
            'role_id' => $operationGudangRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherUser = User::create([
            'name' => 'Operational User',
            'email' => 'operational@example.test',
            'password' => 'password',
            'roles' => 'Operational Staff',
            'branch_id' => 2,
        ]);

        Auth::login($staff);

        \DB::table('branches')->insert([
            ['id' => 1, 'name' => 'DKI Jakarta', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Bandung', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        \DB::table('warehouses')->insert([
            ['id' => 10, 'name' => 'Warehouse Jakarta', 'branch_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 20, 'name' => 'Warehouse Bandung', 'branch_id' => 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        InventoryIssuing::create([
            'issuing_number' => 'JKT-IIS/26-06/0001',
            'branch_id' => 1,
            'warehouse_id' => 10,
            'status' => 'pending',
            'reference_no' => 'JKT-MI/26-06/0001',
            'requested_by' => $otherUser->id,
            'created_by' => $otherUser->id,
        ]);

        InventoryIssuing::create([
            'issuing_number' => 'BDG-IIS/26-06/0001',
            'branch_id' => 2,
            'warehouse_id' => 20,
            'status' => 'pending',
            'reference_no' => 'BDG-MI/26-06/0001',
            'requested_by' => $otherUser->id,
            'created_by' => $otherUser->id,
        ]);

        $request = Request::create('/warehouse/inventory-issuings', 'GET');

        $response = app(InventoryIssuingController::class)->index($request);
        $issuings = $response->getData()['issuings'];

        $this->assertSame(1, $issuings->total());
        $this->assertSame('JKT-IIS/26-06/0001', $issuings->first()->issuing_number);
    }

    public function test_pending_inventory_issuing_list_does_not_show_issued_by(): void
    {
        $view = file_get_contents(resource_path('views/warehouse/inventory-issuings/index.blade.php'));

        $this->assertStringContainsString("\$issuing->status !== 'pending' ?", $view);
        $this->assertStringContainsString("\$issuing->issuedBy?->name", $view);
    }

    public function test_auto_created_inventory_issuing_prefills_team_and_planned_receiver(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Operational/JobAssignMaterialIssueController.php'));

        $this->assertStringContainsString("'team_id' => \$jobAssignMaterialIssue->jobAssignSchedule?->team_id", $controller);
        $this->assertStringContainsString("'received_by' => \$assignedReceiverId", $controller);
        $this->assertStringContainsString("'issued_by' => null", $controller);
    }

    public function test_inventory_issuing_detail_loads_team_and_uses_readable_room_badge(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Warehouse/InventoryIssuingController.php'));
        $view = file_get_contents(resource_path('views/warehouse/inventory-issuings/show.blade.php'));

        $this->assertStringContainsString("'receivedBy', 'team'", $controller);
        $this->assertStringContainsString('color: #0f172a', $view);
        $this->assertStringContainsString('{{ $displayRoomName }}', $view);
    }
}
