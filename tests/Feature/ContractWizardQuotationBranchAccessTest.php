<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractWizardController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * Prod 7 Des 2026: ratna01 (Marketing Admin, Hirarki Data Cabang: Bali) membuka Contract > Add New
 * dan dropdown "Select Quotation" kosong, karena wizard hanya menampilkan SQ dengan marketing_id =
 * dirinya. Seharusnya semua SQ cabang Bali yang memenuhi syarat kontrak.
 */
class ContractWizardQuotationBranchAccessTest extends TestCase
{
    private const BALI = 24;

    private const JKT = 23;

    private const TABLES = [
        'contracts', 'quotations', 'user_access_levels', 'user_permission', 'role_permissions',
        'permissions', 'user_roles', 'roles', 'branch_user', 'warehouse_admins', 'warehouses', 'users',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('data_restriction')->nullable();
            $t->text('roles')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('role_id');
            $t->timestamps();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('role_permissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('permission_id');
            $t->timestamps();
        });
        Schema::create('user_permission', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('permission_id');
            $t->timestamps();
        });
        Schema::create('user_access_levels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('access_type');
            $t->json('access_config')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('branch_user', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('manager')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('warehouse_admins', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->timestamps();
        });
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->string('quotation_number')->nullable();
            $t->integer('revision_number')->default(0);
            $t->boolean('is_latest_revision')->default(true);
            $t->string('status')->nullable();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'Marketing Admin'],
            ['id' => 2, 'name' => 'Marketing'],
        ]);
        DB::table('users')->insert([
            ['id' => 894, 'name' => 'Ratna (Marketing Admin Bali)', 'branch_id' => self::BALI, 'data_restriction' => 'none'],
            ['id' => 501, 'name' => 'Sales Bali', 'branch_id' => self::BALI, 'data_restriction' => null],
            ['id' => 700, 'name' => 'Sales Jakarta', 'branch_id' => self::JKT, 'data_restriction' => null],
            ['id' => 28, 'name' => 'Administrator', 'branch_id' => self::JKT, 'data_restriction' => null],
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => 894, 'role_id' => 1],
            ['user_id' => 501, 'role_id' => 2],
            ['user_id' => 700, 'role_id' => 2],
        ]);

        DB::table('quotations')->insert([
            // Eligible SQ cabang Bali, marketing orang lain (dibuat Administrator saat import).
            ['id' => 1, 'quotation_number' => 'BAL-SQ/1', 'status' => 'approved', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::BALI, 'is_latest_revision' => true],
            ['id' => 2, 'quotation_number' => 'BAL-SQ/2', 'status' => 'approved', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::BALI, 'is_latest_revision' => true],
            // Bali tapi belum approved / sudah berkontrak / bukan revisi terakhir: tetap tidak muncul.
            ['id' => 3, 'quotation_number' => 'BAL-SQ/3', 'status' => 'draft', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::BALI, 'is_latest_revision' => true],
            ['id' => 4, 'quotation_number' => 'BAL-SQ/4', 'status' => 'approved', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::BALI, 'is_latest_revision' => true],
            ['id' => 5, 'quotation_number' => 'BAL-SQ/5', 'status' => 'approved', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::BALI, 'is_latest_revision' => false],
            // Cabang lain: tidak terlihat oleh Hirarki Cabang Bali.
            ['id' => 6, 'quotation_number' => 'JKT-SQ/6', 'status' => 'approved', 'marketing_id' => 700, 'created_by' => 28, 'branch_id' => self::JKT, 'is_latest_revision' => true],
            ['id' => 7, 'quotation_number' => 'JKT-SQ/7', 'status' => 'approved', 'marketing_id' => 501, 'created_by' => 28, 'branch_id' => self::JKT, 'is_latest_revision' => true],
        ]);
        DB::table('contracts')->insert(['quotation_id' => 4]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function contractableIds(int $userId): array
    {
        $controller = app(ContractWizardController::class);
        $method = (new ReflectionClass($controller))->getMethod('contractableQuotationsQuery');
        $method->setAccessible(true);

        return $method->invoke($controller, User::find($userId))->orderBy('id')->pluck('id')->all();
    }

    public function test_branch_hierarchy_lists_every_eligible_quotation_of_that_branch_regardless_of_marketing(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 894, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [self::BALI]]), 'is_active' => true,
        ]);

        $this->assertSame([1, 2], $this->contractableIds(894));
    }

    public function test_user_without_hierarchy_only_sees_own_quotations(): void
    {
        $this->assertSame([6], $this->contractableIds(700));
        $this->assertSame([1, 2, 7], $this->contractableIds(501));
    }

    public function test_contract_approver_still_sees_every_eligible_quotation(): void
    {
        DB::table('permissions')->insert(['id' => 1, 'name' => 'marketing.contracts.approve']);
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission_id' => 1]);

        $this->assertSame([1, 2, 6, 7], $this->contractableIds(700));
    }

    public function test_company_hierarchy_sees_every_eligible_quotation(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 894, 'access_type' => 'company', 'access_config' => json_encode([]), 'is_active' => true,
        ]);

        $this->assertSame([1, 2, 6, 7], $this->contractableIds(894));
    }
}
