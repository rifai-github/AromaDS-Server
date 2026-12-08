<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\System\RoleController;
use App\Http\Middleware\CheckPermission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Audit Master Role 27 Nov 2026 (permintaan klien: "Audit Master Role — role harus benar").
 *
 * - Role yang namanya hanya MENGANDUNG "admin" (Admin Cabang, Marketing Admin) tidak lagi lolos
 *   semua cek izin; yang lolos hanya Admin / super_admin / Management*.
 * - Centang di Master Role benar-benar berlaku: izin aksi khusus yang tersimpan sebagai
 *   "<izin>.view", baris "Job Schedule (Suspend)" dsb., dan izin "hantu" report.reports.*.
 * - Halaman admin System (Master Roles/Users/...) tidak bisa lagi dibuka/diubah lewat URL oleh
 *   user tanpa izin menu tersebut.
 * - Simpan role di Master Role tidak lagi menghapus izin yang tidak tampil di grid, dan satu
 *   centang memberi semua izin di sel itu.
 */
class MasterRoleAuditTest extends TestCase
{
    private const TABLES = ['audit_logs', 'user_permission', 'role_permissions', 'user_roles', 'permissions', 'roles', 'users'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nik')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('username')->unique();
            $table->string('password');
            $table->string('roles')->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->text('description')->nullable();
            $table->longText('permissions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('system_reserved')->default(false);
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('system_reserved')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('role_id');
            $table->timestamps();
        });
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id');
            $table->foreignId('permission_id');
            $table->timestamps();
        });
        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('permission_id');
        });
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function permissionId(string $name): int
    {
        return (int) (DB::table('permissions')->where('name', $name)->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));
    }

    private function role(string $name, array $permissions = []): int
    {
        $roleId = DB::table('roles')->insertGetId(['name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($permissions as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $this->permissionId($permission)]);
        }

        return $roleId;
    }

    private function user(string $roleName, array $permissions = []): User
    {
        $user = User::create([
            'nik' => 'N'.uniqid(),
            'name' => $roleName.' user',
            'email' => uniqid().'@example.test',
            'username' => 'u'.uniqid(),
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $this->role($roleName, $permissions)]);

        return $user->fresh();
    }

    private function passesMiddleware(User $user, string ...$permissions): bool
    {
        Auth::login($user);
        try {
            $response = app(CheckPermission::class)->handle(Request::create('/x'), fn () => response('ok'), ...$permissions);

            return $response->getContent() === 'ok';
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());

            return false;
        } finally {
            Auth::logout();
        }
    }

    public function test_only_exact_admin_or_management_roles_bypass_permission_checks(): void
    {
        $this->assertTrue($this->user('Admin')->bypassesPermissionChecks());
        $this->assertTrue($this->user('super_admin')->bypassesPermissionChecks());
        $this->assertTrue($this->user('Management Manager')->bypassesPermissionChecks());
        $this->assertFalse($this->user('Admin Cabang')->bypassesPermissionChecks());
        $this->assertFalse($this->user('Marketing Admin')->bypassesPermissionChecks());

        $this->assertFalse($this->passesMiddleware($this->user('Admin Cabang'), 'system.roles.*'));
        $this->assertFalse($this->passesMiddleware($this->user('Marketing Admin'), 'finance.invoices.update'));
        $this->assertTrue($this->passesMiddleware($this->user('Management Manager'), 'system.roles.*'));
        $this->assertFalse(DashboardController::canView($this->user('Admin Cabang')));
    }

    /**
     * Pak Hengky 8 Des 2026: role "Management Staff" hanya dicentang Pipeline, tapi semua menu
     * Report muncul karena semua role berawalan "Management" lolos cek izin.
     */
    public function test_management_staff_role_follows_its_master_role_checkboxes(): void
    {
        foreach (['Management Staff', 'Management Staf'] as $role) {
            $staff = $this->user($role);
            $this->assertFalse($staff->bypassesPermissionChecks(), $role);
            $this->assertFalse($staff->hasManagementBypassRole(), $role);
            $this->assertFalse($this->passesMiddleware($staff, 'system.roles.*'), $role);
            $this->assertSame([], \App\Reports\ReportRegistry::visibleFor($staff), $role.' tanpa centang report apa pun');
        }

        $this->assertTrue($this->user('Management Manager')->hasManagementBypassRole());
        $this->assertNotEmpty(\App\Reports\ReportRegistry::visibleFor($this->user('Management Manager')));
    }

    private function passesRoute(User $user, string $controllerMethod, string ...$permissions): bool
    {
        Auth::login($user);
        $request = Request::create('/x', 'POST');
        $action = \App\Http\Controllers\Company\CompanyVirtualAccountController::class.'@'.$controllerMethod;
        $route = new \Illuminate\Routing\Route('POST', 'x', ['uses' => $action, 'controller' => $action]);
        $request->setRouteResolver(fn () => $route);
        try {
            return app(CheckPermission::class)->handle($request, fn () => response('ok'), ...$permissions)->getContent() === 'ok';
        } catch (HttpException $e) {
            return false;
        } finally {
            Auth::logout();
        }
    }

    /**
     * Tim 30 Nov 2026: Route::resource Company Virtual Account hanya dijaga ".view", sehingga role
     * yang dicentang View saja bisa membuat/mengubah/menghapus VA.
     */
    public function test_view_only_role_cannot_write_through_view_guarded_resource_route(): void
    {
        foreach (['create', 'update', 'delete'] as $action) {
            $this->permissionId("marketing.company-virtual-accounts.$action");
        }
        $guard = ['marketing.company-virtual-accounts.view', 'company.company-virtual-accounts.view'];

        $viewer = $this->user('VA Viewer', ['marketing.company-virtual-accounts.view']);
        $this->assertTrue($this->passesRoute($viewer, 'index', ...$guard));
        $this->assertTrue($this->passesRoute($viewer, 'show', ...$guard));
        foreach (['create', 'store', 'edit', 'update', 'destroy'] as $method) {
            $this->assertFalse($this->passesRoute($viewer, $method, ...$guard), "view-only tidak boleh $method");
        }

        $creator = $this->user('VA Creator', ['marketing.company-virtual-accounts.view', 'marketing.company-virtual-accounts.create']);
        $this->assertTrue($this->passesRoute($creator, 'store', ...$guard));
        $this->assertFalse($this->passesRoute($creator, 'update', ...$guard));
        $this->assertFalse($this->passesRoute($creator, 'destroy', ...$guard));

        // Menu tanpa izin aksi di master permission: perilaku lama (view) tetap.
        $other = $this->user('Other Viewer', ['warehouse.variant.view']);
        $this->assertTrue($this->passesRoute($other, 'store', 'warehouse.variant.view'));
    }

    /**
     * Tim 30 Nov 2026: edit Billing Group di kontrak butuh izin/role sendiri.
     */
    public function test_contract_billing_group_edit_needs_its_own_permission(): void
    {
        foreach (['finance.billing-groups.edit-for-contract', 'finance.billing-groups.update'] as $name) {
            $this->assertContains(
                'permission:'.User::CONTRACT_BILLING_GROUP_EDIT_PERMISSION,
                Route::getRoutes()->getByName($name)->gatherMiddleware(),
                $name
            );
        }

        $this->assertFalse($this->user('Marketing Staff', ['marketing.contracts.view'])->canEditContractBillingGroup());
        $this->assertTrue($this->user('Edit Billing Group', [User::CONTRACT_BILLING_GROUP_EDIT_PERMISSION])->canEditContractBillingGroup());
        $this->assertTrue($this->user('Management Manager')->canEditContractBillingGroup());
    }

    public function test_menu_wildcard_accepts_any_permission_of_that_menu_only(): void
    {
        $viewer = $this->user('Operational Staff', ['system.roles.view']);
        $this->assertTrue($this->passesMiddleware($viewer, 'system.roles.*'));
        $this->assertFalse($this->passesMiddleware($viewer, 'system.users.*'));

        $lookalike = $this->user('Lookalike', ['system.roles-extra.view']);
        $this->assertFalse($this->passesMiddleware($lookalike, 'system.roles.*'));

        $nobody = $this->user('Teknisi');
        $this->assertFalse($this->passesMiddleware($nobody, 'system.roles.*'));
    }

    public function test_ticks_saved_by_master_role_satisfy_the_keys_the_code_checks(): void
    {
        $user = $this->user('Operational Manager', [
            'operational.job-schedules.approve-ba.view',       // kolom View baris "Approve BA"
            'operational.job-schedules-suspend.view',          // baris "Job Schedule (Suspend)"
            'report.reports.warehouse.view',                   // izin hantu Report > Warehouse
            'marketing.system.salutations.view',               // izin hantu Master Salutation
            'operational.job-schedules.view',
        ]);

        $this->assertTrue($user->hasPermission('operational.job-schedules.approve-ba'));
        // Baris aksi Job Schedule: View tetap berarti lihat saja (OperationalViewOnlyActionPermissionTest).
        $this->assertFalse($user->hasPermission('operational.job-schedules-suspend.update'));
        $this->assertTrue($user->hasPermission('reports.warehouse'));
        $this->assertTrue($user->hasPermission('system.salutations.view'));
        $this->assertTrue($user->canAccessMenuItem('system.salutations'));

        // Aksi standar TIDAK ikut melebar: View tidak memberi Update/Delete.
        $this->assertFalse($user->hasPermission('operational.job-schedules.update'));
        $this->assertFalse($user->hasPermission('operational.job-schedules.delete'));
        $this->assertFalse($user->hasPermission('operational.job-schedules-dpf.update'));
    }

    public function test_system_admin_pages_and_wrong_keys_are_guarded_by_menu_permissions(): void
    {
        $expect = [
            'system.roles.index' => 'permission:system.roles.*',
            'system.roles.update' => 'permission:system.roles.*',
            'system.roles.assign-users' => 'permission:system.roles.*',
            'system.users.store' => 'permission:system.users.*',
            'system.users.destroy' => 'permission:system.users.*',
            'system.department-roles.bulk-assign' => 'permission:system.roles.*',
            'system.role-groups.add-role' => 'permission:system.roles.*',
            'system.departments.update' => 'permission:system.departments.*',
            'system.positions.update' => 'permission:company.positions.*,system.positions.*',
            'settings.system.update' => 'permission:system.settings.*,settings.system.*',
            'audit-trails.index' => 'permission:system.audit-trails.*',
            'report.warehouse.index' => 'permission:reports.warehouse',
            'access-control.index' => 'permission:access-control.view,system.access-control,system.access-control.view',
            'warehouse.inventory-issuings.send' => 'permission:warehouse.inventory-issuings.update',
            'finance.invoices.upload' => 'permission:finance.invoices.update',
            'finance.finance.invoices.update-discount' => 'permission:finance.invoices.update',
            'finance.tax-settings.activate' => 'permission:tax-settings.edit,finance.tax-settings.update',
            'finance.faktur-pajak.approve' => 'permission:faktur-pajak.edit,finance.faktur-pajak.update',
        ];

        foreach ($expect as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains($middleware, $route->gatherMiddleware(), $name);
        }

        // Lookup yang dipakai modul lain tetap terbuka (hanya butuh login).
        foreach (['other.master-options.show', 'system.customer-types.api.list', 'system.provinces.cities'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $effective = array_diff($route->gatherMiddleware(), $route->excludedMiddleware());
            $guards = array_filter($effective, fn ($m) => str_starts_with((string) $m, 'permission:'));
            $this->assertSame([], array_values($guards), $name);
        }
    }

    public function test_saving_a_role_keeps_hidden_permissions_and_grants_every_permission_of_a_ticked_cell(): void
    {
        $roleId = $this->role('Operational Manager', [
            'other.legacy-thing.view',                       // tidak tampil di grid
            'operational.job-schedules.approve-ba',          // kalah tabrakan dgn ...approve-ba.view
        ]);
        $this->permissionId('operational.job-schedules.approve-ba.view');
        $this->permissionId('marketing.contracts.approve');
        $this->permissionId('marketing.contracts.approve-contract-net');
        $this->permissionId('system.dashboard.view');

        $controller = app(RoleController::class);
        $role = Role::find($roleId);

        $grid = (new \ReflectionMethod($controller, 'getGroupedPermissions'))->invoke($controller, $role, false);
        $this->assertSame('Dashboard Utama (Main Dashboard)', $grid['System']['dashboard']['name']);
        $this->assertSame($this->permissionId('marketing.contracts.approve'), $grid['Marketing']['contracts']['permissions']['ids']['approve']);
        $this->assertSame($this->permissionId('marketing.contracts.approve-contract-net'), $grid['Marketing']['contract-net']['permissions']['ids']['approve']);

        // Form Master Role mengirim id utama sel "Approve BA" + "Dashboard Utama".
        $approveBaPrimary = $grid['Operational']['job-schedules.approve-ba']['permissions']['ids']['view'];
        $submitted = [$approveBaPrimary, $this->permissionId('system.dashboard.view')];

        $final = (new \ReflectionMethod($controller, 'resolveSubmittedPermissionIds'))->invoke($controller, $role, $submitted);
        sort($final);

        $expected = [
            $this->permissionId('other.legacy-thing.view'),
            $this->permissionId('operational.job-schedules.approve-ba'),
            $this->permissionId('operational.job-schedules.approve-ba.view'),
            $this->permissionId('system.dashboard.view'),
        ];
        sort($expected);
        $this->assertSame($expected, $final);
    }

    /** DR 8 Des 2026: centang Master Role hilang dan "di audit trail g kelacak". */
    public function test_saving_a_role_writes_the_permission_diff_to_the_audit_trail(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('action');
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();
            $table->longText('changed_fields')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('page_name')->nullable();
            $table->string('module_name')->nullable();
            $table->timestamps();
        });

        $roleId = $this->role('Regional Manager', ['marketing.surveys.view', 'marketing.surveys.create']);
        $quotationsView = $this->permissionId('marketing.quotations.view');
        $admin = $this->user('Admin');
        Auth::login($admin);

        $state = fn (string $name, bool $checked) => [
            'checked' => $checked,
            'has_existing_id' => true,
            'existing_id' => $this->permissionId($name),
        ];
        $request = Request::create("/system/roles/{$roleId}", 'PUT', [
            'name' => 'Regional Manager',
            'system_reserved' => '0',
            'is_active' => '1',
            'checkbox_states' => json_encode([
                'marketing.surveys.view' => $state('marketing.surveys.view', true),
                'marketing.surveys.create' => $state('marketing.surveys.create', false),
                'marketing.quotations.view' => $state('marketing.quotations.view', true),
            ]),
        ]);
        app(RoleController::class)->update($request, $roleId);

        $this->assertTrue(DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $quotationsView)->exists());

        $log = \App\Models\AuditLog::where('model_type', Role::class)->where('model_id', $roleId)
            ->where('page_name', 'Master Role')->firstOrFail();
        $this->assertSame($admin->id, (int) $log->user_id);
        $this->assertSame('Regional Manager', $log->reference_number);
        $this->assertSame('marketing.surveys.create', $log->new_values['izin_dihapus']);
        $this->assertSame('marketing.quotations.view', $log->new_values['izin_ditambah']);
        $this->assertSame(2, $log->old_values['jumlah_izin']);
        $this->assertSame(2, $log->new_values['jumlah_izin']);
        $this->assertSame(['old' => '-', 'new' => 'marketing.surveys.create'], $log->changes['izin_dihapus']);

        // Simpan tanpa perubahan tidak menambah baris audit izin.
        app(RoleController::class)->update($request, $roleId);
        $this->assertSame(1, \App\Models\AuditLog::where('model_type', Role::class)->where('page_name', 'Master Role')->count());
    }

    public function test_grant_command_is_dry_run_by_default_and_applies_with_flag(): void
    {
        $this->permissionId(DashboardController::PERMISSION);
        $this->role('Marketing Manager');

        $this->artisan('permissions:grant', ['permission' => DashboardController::PERMISSION, '--role' => ['Marketing Manager']])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();
        $this->assertSame(0, DB::table('role_permissions')->count());

        $this->artisan('permissions:grant', ['permission' => DashboardController::PERMISSION, '--role' => ['Marketing Manager'], '--apply' => true])
            ->assertSuccessful();
        $this->assertSame(1, DB::table('role_permissions')->count());

        $this->artisan('permissions:grant', ['permission' => DashboardController::PERMISSION, '--role' => ['Tidak Ada'], '--apply' => true])
            ->assertFailed();

        $this->artisan('permissions:grant', ['permission' => DashboardController::PERMISSION, '--role' => ['Marketing Manager'], '--revoke' => true, '--apply' => true])
            ->assertSuccessful();
        $this->assertSame(0, DB::table('role_permissions')->count());
    }
}
