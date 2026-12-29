<?php

namespace Tests\Unit;

use App\Models\Permission;
use App\Models\Quotation;
use App\Models\QuotationApprovalLevel;
use App\Models\User;
use App\Services\Marketing\QuotationApprovalAuthorizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QuotationApprovalAuthorizerTest extends TestCase
{
    private const LEGACY_PERMISSION = 'marketing.quotations.approve';

    protected function setUp(): void
    {
        parent::setUp();

        $tables = [
            'users', 'roles', 'permissions', 'user_roles', 'role_permissions', 'user_permission',
            'quotations', 'quotation_details', 'master_rentals', 'rental_bottom_prices',
            'quotation_approval_levels', 'quotation_approval_level_users',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('roles')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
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

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('rental_unit')->nullable();
            $table->string('status')->default('waiting_for_approval');
            $table->unsignedBigInteger('marketing_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotation_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('master_rental_id');
            $table->string('room_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->integer('qty_free')->default(0);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('total_price', 15, 2);
            $table->timestamps();
        });

        Schema::create('rental_bottom_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('offer_type')->default('bulan');
            $table->decimal('bottom_price', 15, 2);
            $table->decimal('replacement_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotation_approval_levels', function (Blueprint $table) {
            $table->id();
            $table->string('level_code', 50)->unique();
            $table->string('level_name', 100);
            $table->decimal('max_discount_percentage', 5, 2)->default(0);
            $table->string('permission_name', 150)->unique();
            $table->integer('sort_order')->default(0);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotation_approval_level_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('quotation_approval_level_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Permission::create(['name' => self::LEGACY_PERMISSION, 'is_active' => true]);

        foreach ([['manager', 'Manager', 20], ['gm', 'General Manager', 50], ['director', 'Director', 100]] as [$code, $name, $max]) {
            QuotationApprovalLevel::create([
                'level_code' => $code,
                'level_name' => $name,
                'max_discount_percentage' => $max,
                'is_active' => true,
            ]);
        }

        DB::table('master_rentals')->insert([
            'id' => 10, 'rental_name' => 'Rental 1x 1bln', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_manager_cannot_approve_a_discount_that_needs_a_director(): void
    {
        $quotation = $this->quotationWithDiscount(60); // needs Director
        $user = $this->userWithLevels('manager');

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_a_director_can_approve_the_deepest_discount(): void
    {
        $quotation = $this->quotationWithDiscount(60);
        $user = $this->userWithLevels('director');

        $this->assertTrue($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_a_senior_level_can_approve_what_a_junior_level_covers(): void
    {
        $quotation = $this->quotationWithDiscount(10); // needs only Manager
        $user = $this->userWithLevels('gm');

        $this->assertTrue($this->authorizer()->canApprove($user, $quotation));
    }

    // MOM 18 Nov 2026 p4: tanpa user ditunjuk -> toleransi 0%. Flag legacy tak lagi menyelamatkan.
    public function test_an_approver_without_any_designated_level_cannot_approve_below_the_floor(): void
    {
        config(['quotation.legacy_approve_is_highest' => true]);

        $quotation = $this->quotationWithDiscount(5);
        $user = $this->userWithLevels();

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    // MOM 18 Nov 2026 p4: wewenang per user, bukan role. Role yang masih memegang permission
    // level lama tidak membuat anggotanya berwenang.
    public function test_a_role_holding_the_level_permission_does_not_grant_authority(): void
    {
        $quotation = $this->quotationWithDiscount(10);
        $user = $this->userWithRolePermissionOnly('director');

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_no_level_covering_the_discount_means_nobody_can_approve(): void
    {
        QuotationApprovalLevel::where('level_code', 'director')->delete();

        $quotation = $this->quotationWithDiscount(60); // GM 50% max, Director gone
        $user = $this->userWithLevels('gm');

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_an_inactive_level_assignment_gives_no_authority(): void
    {
        $quotation = $this->quotationWithDiscount(10);
        $user = $this->userWithLevels('manager');
        QuotationApprovalLevel::where('level_code', 'manager')->update(['is_active' => false]);
        // GM (50%) masih aktif dan menutup diskon 10%, tapi user hanya ditunjuk di Manager.

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_a_user_without_the_base_permission_can_never_approve(): void
    {
        $quotation = $this->quotationWithDiscount(10);
        $user = $this->userWithoutBasePermission('director');

        $this->assertFalse($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_an_admin_approves_without_base_permission_or_designation(): void
    {
        // QA 23 Nov: role Admin di bootstrap tak punya izin *.quotations.approve; dulu Admin
        // tertahan di gate izin sebelum bypass-nya sempat dicek.
        $quotation = $this->quotationWithDiscount(90);
        $user = $this->userWithoutBasePermission();
        $adminRoleId = DB::table('roles')->insertGetId(['name' => 'Admin', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $adminRoleId, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue($this->authorizer()->canApprove($user->fresh(), $quotation));
    }

    public function test_a_management_role_approves_without_designation(): void
    {
        // Keputusan user 23 Nov 2026: Management boleh approve di bawah bottom price tanpa dicentang.
        $quotation = $this->quotationWithDiscount(90);
        $user = $this->userWithoutBasePermission();
        $roleId = DB::table('roles')->insertGetId(['name' => 'Management Manager', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue($this->authorizer()->canApprove($user->fresh(), $quotation));
    }

    public function test_a_quotation_that_needs_no_approval_only_needs_the_base_permission(): void
    {
        config(['quotation.legacy_approve_is_highest' => false]);

        $quotation = $this->quotationWithDiscount(0); // priced at the floor
        $user = $this->userWithLevels();

        $this->assertTrue($this->authorizer()->canApprove($user, $quotation));
    }

    public function test_it_reports_the_users_highest_level(): void
    {
        $user = $this->userWithLevels('manager', 'gm');

        $this->assertSame('gm', $this->authorizer()->highestLevelFor($user)->level_code);
    }

    /**
     * Pak Hengky 8 Des 2026: role khusus untuk melewati "bottom price belum diatur" (biasanya
     * wajib level tertinggi). Rental lain yang di bawah bottom price tetap ikut Price Slab.
     */
    public function test_missing_bottom_price_bypass_permission_approves_rentals_without_a_floor(): void
    {
        $quotation = $this->quotationWithMissingBottomPrice();

        $this->assertFalse($this->authorizer()->canApprove($this->userWithLevels('manager'), $quotation), 'tanpa izin: wajib level tertinggi');

        $bypass = $this->grantMissingBottomPriceBypass($this->userWithoutBasePermission());
        $this->assertTrue($this->authorizer()->canApprove($bypass, $quotation));
    }

    public function test_missing_bottom_price_bypass_still_checks_other_rentals_below_the_floor(): void
    {
        $quotation = $this->quotationWithMissingBottomPrice(otherLineDiscount: 30);

        $this->assertFalse($this->authorizer()->canApprove($this->grantMissingBottomPriceBypass($this->userWithoutBasePermission()), $quotation), 'tanpa izin approve & level');
        $this->assertFalse($this->authorizer()->canApprove($this->grantMissingBottomPriceBypass($this->userWithLevels('manager')), $quotation), 'manager hanya 20%');
        $this->assertTrue($this->authorizer()->canApprove($this->grantMissingBottomPriceBypass($this->userWithLevels('gm')), $quotation), 'gm sampai 50%');
        $this->assertFalse($this->authorizer()->canApprove($this->userWithLevels('gm'), $quotation), 'tanpa izin bypass tetap level tertinggi');
    }

    /** Pak Hengky 29 Des 2026 (JKT-SQ/26-12/0162): yang menahan pemegang izin adalah baris free, dan itu yang ditampilkan. */
    public function test_free_line_with_a_floor_still_blocks_the_bypass_user_and_is_the_reason_shown(): void
    {
        $quotation = $this->quotationWithMissingBottomPrice(otherLineDiscount: 100);
        DB::table('quotation_details')->where('master_rental_id', 11)->update(['quantity' => 0, 'qty_free' => 1]);
        $user = $this->grantMissingBottomPriceBypass($this->userWithLevels('gm'));
        $evaluation = $this->authorizer()->evaluate($quotation);

        $this->assertSame(['Ruang 1'], collect($evaluation['issues'])->pluck('room_name')->all());
        $this->assertFalse($this->authorizer()->canApprove($user, $quotation, $evaluation));

        $shown = $this->authorizer()->evaluationFor($user, $quotation, $evaluation)['issues'];
        $this->assertSame([['Ruang 2', 'below_bottom_price', 100.0]], collect($shown)->map(fn ($i) => [$i['room_name'], $i['type'], (float) $i['discount_percentage']])->all());

        DB::table('rental_bottom_prices')->where('master_rental_id', 11)->delete();
        $this->assertTrue($this->authorizer()->canApprove($user, $quotation->fresh()));
    }

    /**
     * Tim/Pak Hengky 8 Des 2026: SQ milik marketing yang punya role khusus langsung lolos (tanpa
     * approval) walau bottom price belum diatur; rental lain di bawah bottom price tetap dinilai.
     */
    public function test_sq_of_a_marketing_with_the_bypass_role_needs_no_approval_for_missing_bottom_price(): void
    {
        $evaluator = app(\App\Services\Marketing\QuotationBottomPriceEvaluator::class);

        $quotation = $this->quotationWithMissingBottomPrice();
        $plainMarketing = $this->userWithoutBasePermission();
        $quotation->update(['marketing_id' => $plainMarketing->id]);
        $this->assertTrue($evaluator->evaluate($quotation->fresh())['requires_approval'], 'marketing biasa: wajib approval');

        $bypassMarketing = $this->grantMissingBottomPriceBypass($this->userWithoutBasePermission());
        $quotation->update(['marketing_id' => $bypassMarketing->id]);
        $this->assertFalse($evaluator->evaluate($quotation->fresh())['requires_approval'], 'marketing dengan role khusus: lolos');
        $this->assertTrue($evaluator->evaluate($quotation->fresh(), false)['requires_approval'], 'false eksplisit tetap menilai semua');

        DB::table('quotations')->delete();
        DB::table('quotation_details')->delete();
        $below = $this->quotationWithMissingBottomPrice(otherLineDiscount: 30);
        $below->update(['marketing_id' => $bypassMarketing->id]);
        $evaluation = $evaluator->evaluate($below->fresh());
        $this->assertTrue($evaluation['requires_approval'], 'rental lain di bawah bottom price tetap approval');
        $this->assertSame(['below_bottom_price'], collect($evaluation['issues'])->pluck('type')->unique()->values()->all());
    }

    /** Baris rental 10 tanpa bottom price; opsional baris rental 11 $otherLineDiscount% di bawah 1.000.000. */
    private function quotationWithMissingBottomPrice(?float $otherLineDiscount = null): Quotation
    {
        DB::table('quotations')->insert([
            'id' => 1, 'quotation_number' => 'SBY-SQ/26-12/0001', 'branch_id' => 2, 'rental_unit' => 'bulan',
            'status' => 'waiting_for_approval', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('quotation_details')->insert([
            'quotation_id' => 1, 'master_rental_id' => 10, 'room_name' => 'Ruang 1', 'quantity' => 1, 'qty_free' => 0,
            'unit_price' => 650_000, 'total_price' => 650_000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($otherLineDiscount !== null) {
            $price = 1_000_000 * (1 - $otherLineDiscount / 100);
            DB::table('master_rentals')->insert(['id' => 11, 'rental_name' => 'Rental 2', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('quotation_details')->insert([
                'quotation_id' => 1, 'master_rental_id' => 11, 'room_name' => 'Ruang 2', 'quantity' => 1, 'qty_free' => 0,
                'unit_price' => $price, 'total_price' => $price, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('rental_bottom_prices')->insert([
                'master_rental_id' => 11, 'branch_id' => 2, 'offer_type' => 'bulan', 'bottom_price' => 1_000_000,
                'replacement_price' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return Quotation::findOrFail(1);
    }

    private function grantMissingBottomPriceBypass(User $user): User
    {
        $permission = Permission::firstOrCreate(['name' => QuotationApprovalAuthorizer::MISSING_BOTTOM_PRICE_PERMISSION], ['is_active' => true]);
        DB::table('user_permission')->insert(['user_id' => $user->id, 'permission_id' => $permission->id]);

        return User::findOrFail($user->id);
    }

    private function authorizer(): QuotationApprovalAuthorizer
    {
        return app(QuotationApprovalAuthorizer::class);
    }

    /** Builds a quotation whose single line sits $discount% below a 1.000.000 floor. */
    private function quotationWithDiscount(float $discount): Quotation
    {
        $unitPrice = 1_000_000 * (1 - ($discount / 100));

        DB::table('quotations')->insert([
            'id' => 1,
            'quotation_number' => 'SBY-SQ/26-08/0001',
            'branch_id' => 2,
            'rental_unit' => 'bulan',
            'status' => 'waiting_for_approval',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('quotation_details')->insert([
            'quotation_id' => 1,
            'master_rental_id' => 10,
            'room_name' => 'Ruang 1',
            'quantity' => 1,
            'qty_free' => 0,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('rental_bottom_prices')->insert([
            'master_rental_id' => 10,
            'branch_id' => 2,
            'offer_type' => 'bulan',
            'bottom_price' => 1_000_000,
            'replacement_price' => 5_000_000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Quotation::findOrFail(1);
    }

    private function userWithLevels(string ...$levelCodes): User
    {
        return $this->buildUser($levelCodes, true);
    }

    private function userWithoutBasePermission(string ...$levelCodes): User
    {
        return $this->buildUser($levelCodes, false);
    }

    /** Pola lama: level dipegang lewat permission di role, tanpa penunjukan user. */
    private function userWithRolePermissionOnly(string ...$levelCodes): User
    {
        return $this->buildUser($levelCodes, true, designate: false);
    }

    private function buildUser(array $levelCodes, bool $withLegacyPermission, bool $designate = true): User
    {
        static $sequence = 0;
        $sequence++;

        $userId = DB::table('users')->insertGetId([
            'name' => 'Approver '.$sequence,
            'email' => 'approver'.$sequence.'@example.test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Approver Role '.$sequence,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionNames = [];

        if ($withLegacyPermission) {
            $permissionNames[] = self::LEGACY_PERMISSION;
        }

        foreach ($levelCodes as $code) {
            $level = QuotationApprovalLevel::where('level_code', $code)->firstOrFail();

            if ($designate) {
                DB::table('quotation_approval_level_users')->insert([
                    'quotation_approval_level_id' => $level->id,
                    'user_id' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $permissionNames[] = $level->permission_name;
            }
        }

        foreach ($permissionNames as $permissionName) {
            $permissionId = Permission::where('name', $permissionName)->firstOrFail()->id;

            DB::table('role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return User::findOrFail($userId);
    }
}
