<?php

namespace Tests\Feature;

use App\Models\InventoryRequest;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InventoryRequestApprovalPermissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            \App\Http\Middleware\CheckFrozenAccount::class,
            \App\Http\Middleware\CheckLoginRestriction::class,
            \App\Http\Middleware\CheckMultiLogin::class,
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nik')->unique();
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
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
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

        Schema::create('inventory_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('requested_by')->nullable();
            $table->date('request_date')->nullable();
            $table->date('required_date')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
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
            $table->foreignId('update_by_1')->nullable();
            $table->timestamp('update_at_1')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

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

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_logs',
            'inventory_request_items',
            'master_products',
            'inventory_requests',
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

    public function test_user_with_update_but_without_approve_permission_cannot_approve_pending_request(): void
    {
        $user = $this->createUserWithPermissions(['warehouse.inventory-requests.update']);
        $inventoryRequest = InventoryRequest::create([
            'request_number' => 'BDG-IRQ/26-05/0003',
            'status' => 'pending',
            'requested_by' => $user->id,
            'request_date' => now()->toDateString(),
            'required_date' => now()->toDateString(),
        ]);
        \DB::table('master_products')->insert(['id' => 1, 'name' => 'Test Product']);
        $inventoryRequest->items()->create([
            'master_product_id' => 1,
            'quantity' => 1,
        ]);

        $this->actingAs($user)
            ->from(route('warehouse.inventory-requests.show', $inventoryRequest))
            ->post(route('warehouse.inventory-requests.approve', $inventoryRequest))
            ->assertRedirect(route('warehouse.inventory-requests.show', $inventoryRequest))
            ->assertSessionHas('error', 'Anda tidak memiliki akses untuk approve Inventory Request.');

        $this->assertDatabaseHas('inventory_requests', [
            'id' => $inventoryRequest->id,
            'status' => 'pending',
            'approved_by' => null,
        ]);
    }

    /** Pak Hengky 24 Des 2026 15.23: tiap bagian hanya bisa mengisi kolomnya sendiri. */
    public function test_each_role_only_reaches_its_own_step(): void
    {
        \DB::table('master_products')->insert(['id' => 1, 'name' => 'Test Product']);
        $menu = 'warehouse.inventory-requests';
        $users = [
            'request' => $this->createUserWithPermissions(["{$menu}.update"]),
            'approve' => $this->createUserWithPermissions(["{$menu}.approve"]),
            'issue' => $this->createUserWithPermissions(["{$menu}-issue.update"]),
            'ship' => $this->createUserWithPermissions(["{$menu}-shipping.update"]),
        ];

        // kolom => [status, bagian yang boleh]
        foreach ([
            'quantity' => ['draft', 'request'],
            'approved_qty' => ['pending', 'approve'],
            'issued_qty' => ['processing', 'issue'],
        ] as $field => [$status, $owner]) {
            $inventoryRequest = InventoryRequest::create(['request_number' => $field, 'status' => $status]);
            $item = $inventoryRequest->items()->create(['master_product_id' => 1, 'quantity' => 5, 'approved_qty' => 5]);

            foreach ($users as $role => $user) {
                $this->actingAs($user)
                    ->postJson(route("{$menu}.items.update-qty", $item->id), ['field' => $field, 'value' => 3])
                    ->assertStatus($role === $owner ? 200 : 403);

                if ($field !== 'quantity') {
                    $this->postJson(route("{$menu}.bulk-update-qty", $inventoryRequest), [
                        'source' => 'quantity', 'target' => $field, 'item_ids' => [$item->id],
                    ])->assertStatus($role === $owner ? 200 : 403);
                }
            }
        }

        foreach (['assign-warehouse' => 'issue', 'complete-issue' => 'issue', 'complete-shipping' => 'ship', 'reject' => 'approve'] as $action => $owner) {
            $inventoryRequest = InventoryRequest::create(['request_number' => $action, 'status' => 'completed']);
            foreach ($users as $role => $user) {
                $status = $this->actingAs($user)->postJson(route("{$menu}.{$action}", $inventoryRequest))->status();
                $role === $owner ? $this->assertNotSame(403, $status, "$role $action") : $this->assertSame(403, $status, "$role $action");
            }
        }

        // Submit draft hanya oleh bagian Request.
        $draft = InventoryRequest::create(['request_number' => 'D', 'status' => 'draft']);
        $this->actingAs($users['approve'])->post(route("{$menu}.approve", $draft));
        $this->assertSame('draft', $draft->fresh()->status);
        $this->actingAs($users['request'])->post(route("{$menu}.approve", $draft));
        $this->assertSame('pending', $draft->fresh()->status);
    }

    public function test_migration_gives_new_permissions_to_roles_that_had_update(): void
    {
        $updater = $this->createUserWithPermissions(['warehouse.inventory-requests.update']);
        $viewer = $this->createUserWithPermissions(['warehouse.inventory-requests.view']);
        $migration = require database_path('migrations/2026_12_24_000001_split_inventory_request_permissions.php');
        $migration->up();
        $migration->up();

        foreach (['issue', 'shipping'] as $part) {
            $this->assertTrue($updater->fresh()->hasPermission("warehouse.inventory-requests-{$part}.update"));
            $this->assertFalse($viewer->fresh()->hasPermission("warehouse.inventory-requests-{$part}.update"));
        }
        $this->assertSame(4, \DB::table('permissions')->count());
    }

    private function createUserWithPermissions(array $permissionNames): User
    {
        $user = User::create([
            'nik' => 'NIK'.uniqid(),
            'name' => 'Warehouse User',
            'email' => uniqid().'@example.test',
            'username' => 'user'.uniqid(),
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $roleId = \DB::table('roles')->insertGetId([
            'name' => 'Operation Gudang',
            'permissions' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \DB::table('user_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($permissionNames as $permissionName) {
            $permissionId = \DB::table('permissions')->insertGetId([
                'name' => $permissionName,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            \DB::table('role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user->fresh();
    }
}
