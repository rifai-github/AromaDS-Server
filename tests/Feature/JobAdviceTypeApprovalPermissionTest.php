<?php

namespace Tests\Feature;

use App\Models\JobAdvice;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 4 Des 2026: role approval Job Advice per tipe. Izin lama "Approve" Job Advices tetap
 * berarti semua tipe; izin marketing.job-advice-type-<tipe>.approve hanya tipe itu.
 */
class JobAdviceTypeApprovalPermissionTest extends TestCase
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
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['role_permissions', 'user_permission', 'user_roles', 'permissions', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_general_approve_permission_still_approves_every_type(): void
    {
        $user = $this->createUser(['marketing.job-advices.approve']);

        foreach (['install', 'Extra', 'change_rental', 'Complain', 'install_free', 'Remove'] as $type) {
            $this->assertTrue($user->canApproveJobAdvice(new JobAdvice(['type' => $type])), $type);
        }
    }

    public function test_type_permission_only_approves_that_type(): void
    {
        $user = $this->createUser([
            'marketing.job-advices.view',
            'marketing.job-advice-type-change-rental.approve',
        ]);

        $this->assertTrue($user->canApproveJobAdvice(new JobAdvice(['type' => 'change_rental'])));
        $this->assertTrue($user->canApproveJobAdvice(new JobAdvice(['type' => 'Change Rental'])));
        $this->assertFalse($user->canApproveJobAdvice(new JobAdvice(['type' => 'Complain'])));
        $this->assertFalse($user->canApproveJobAdvice(new JobAdvice(['type' => 'install'])));
        $this->assertFalse($user->canApprove('job_advices'));
    }

    public function test_permission_names_per_type(): void
    {
        $this->assertSame('marketing.job-advice-type-complain.approve', User::jobAdviceTypeApprovalPermission('Complain'));
        $this->assertSame('marketing.job-advice-type-install-free.approve', User::jobAdviceTypeApprovalPermission('install_free'));
        $this->assertNull(User::jobAdviceTypeApprovalPermission('service'));

        $user = $this->createUser(['marketing.job-advice-type-complain.approve']);
        $this->assertTrue($user->canApproveJobAdvice(new JobAdvice(['type' => 'Complain'])));
        $this->assertFalse($user->canApproveJobAdvice(new JobAdvice(['type' => 'Extra'])));
    }

    public function test_user_without_any_approve_permission_cannot_approve(): void
    {
        $user = $this->createUser(['marketing.job-advices.view']);

        $this->assertFalse($user->canApproveJobAdvice(new JobAdvice(['type' => 'install'])));
    }

    private function createUser(array $permissionNames): User
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Approver JA',
            'email' => 'approver@example.test',
            'password' => 'password',
            'roles' => 'Approval JA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Approval JA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($permissionNames as $permissionName) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => $permissionName,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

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
