<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractAssignedController;
use App\Models\ContractAssigned;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ContractAssignedAccessTest extends TestCase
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
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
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

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_access_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('access_type')->nullable();
            $table->json('access_config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('marketing_id')->nullable();
            $table->string('contract_status')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->date('contract_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->string('type')->nullable();
            $table->date('ba_date')->nullable();
            $table->softDeletes();
        });

        Schema::create('contract_assigned', function (Blueprint $table) {
            $table->id();
            $table->string('switching_number')->nullable();
            $table->foreignId('old_contract_id')->nullable();
            $table->foreignId('old_marketing_id')->nullable();
            $table->foreignId('new_marketing_id')->nullable();
            $table->string('switching_reason')->nullable();
            $table->string('status')->nullable();
            $table->text('approval_notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('initiated_by')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->foreignId('rejected_by')->nullable();
            $table->foreignId('executed_by')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        // Execute menolak kontrak yang komisinya ada di Marketing Target ber-LOCK.
        Schema::create('marketing_targets', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_locked')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('commission_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('marketing_target_id')->nullable();
            $table->string('calculation_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('commission_calculations');
        Schema::dropIfExists('marketing_targets');
        Schema::dropIfExists('contract_assigned');
        Schema::dropIfExists('job_schedules');
        Schema::dropIfExists('job_advices');
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('user_access_levels');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    /**
     * Pak Hengky 1 Des 2026: Current Marketing = marketing yang ada kontraknya, termasuk yang
     * resign dan sudah dinonaktifkan/dihapus di Master User.
     */
    public function test_current_marketing_lists_contract_owners_including_inactive_users(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Manager', 'is_active' => true, 'deleted_at' => null],
            ['id' => 2, 'name' => 'Budi Resign', 'is_active' => false, 'deleted_at' => null],
            ['id' => 3, 'name' => 'Sari Aktif', 'is_active' => true, 'deleted_at' => null],
            ['id' => 4, 'name' => 'Tono Dihapus', 'is_active' => true, 'deleted_at' => now()],
            ['id' => 5, 'name' => 'Tanpa Kontrak Aktif', 'is_active' => true, 'deleted_at' => null],
        ]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Management Manager']);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        DB::table('contracts')->insert([
            ['contract_number' => 'C-1', 'marketing_id' => 2, 'contract_status' => 'active', 'status' => 'active'],
            ['contract_number' => 'C-2', 'marketing_id' => 2, 'contract_status' => 'active', 'status' => 'active'],
            ['contract_number' => 'C-3', 'marketing_id' => 3, 'contract_status' => 'active', 'status' => 'active'],
            ['contract_number' => 'C-4', 'marketing_id' => 4, 'contract_status' => 'active', 'status' => 'active'],
            ['contract_number' => 'C-5', 'marketing_id' => 5, 'contract_status' => 'terminated', 'status' => 'terminated'],
        ]);

        $this->actingAs(User::find(1));
        $method = new \ReflectionMethod(ContractAssignedController::class, 'buildCurrentMarketingCollection');
        $method->setAccessible(true);
        $rows = $method->invoke(app(ContractAssignedController::class))->keyBy('id');

        $this->assertSame([2, 3, 4], $rows->keys()->sort()->values()->all(), 'hanya pemilik kontrak yang bisa ditransfer');
        $this->assertSame('Budi Resign (Nonaktif)', $rows[2]['name']);
        $this->assertSame(2, $rows[2]['contract_count']);
        $this->assertSame('Sari Aktif', $rows[3]['name']);
        $this->assertSame('Tono Dihapus (Nonaktif)', $rows[4]['name']);
    }

    /** Pak Hengky 31 Des 2026 (BDG-CA/26-12/0002): belum ada BA -> dari tanggal kontrak; sudah BA -> dari BA. */
    public function test_period_follows_contract_date_until_the_first_ba(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Manager']);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Management Manager']);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        $dates = ['contract_date' => '2026-12-29', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'active'];
        DB::table('contracts')->insert([
            ['id' => 1, 'contract_number' => 'BELUM-BA'] + $dates,
            ['id' => 2, 'contract_number' => 'SUDAH-BA'] + $dates,
        ]);
        DB::table('job_advices')->insert([['id' => 1, 'contract_id' => 1], ['id' => 2, 'contract_id' => 2]]);
        DB::table('job_schedules')->insert([
            ['job_advice_id' => 1, 'type' => 'install', 'ba_date' => null],
            ['job_advice_id' => 2, 'type' => 'install', 'ba_date' => '2027-01-05'],
        ]);

        $this->actingAs(User::find(1));
        $method = new \ReflectionMethod(ContractAssignedController::class, 'buildTransferableContractCollection');
        $method->setAccessible(true);
        $periods = $method->invoke(app(ContractAssignedController::class))
            ->mapWithKeys(fn ($row) => [$row['contract_number'] => [
                \Carbon\Carbon::parse($row['start_date'])->toDateString(),
                \Carbon\Carbon::parse($row['end_date'])->toDateString(),
            ]]);

        $this->assertSame(['2026-12-29', '2027-12-28'], $periods['BELUM-BA']);
        $this->assertSame(['2027-01-05', '2028-01-04'], $periods['SUDAH-BA']);
    }

    public function test_contract_assigned_list_is_filtered_to_hierarchy_and_peer_users(): void
    {
        DB::table('users')->insert([
            [
                'id' => 87,
                'name' => 'Yadi',
                'email' => 'yadi@example.test',
                'roles' => 'Marketing Manager',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 80,
                'name' => 'Marketing HO',
                'email' => 'mho@example.test',
                'roles' => 'Marketing Staff',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 88,
                'name' => 'Yenny',
                'email' => 'yenny@example.test',
                'roles' => 'Marketing Manager',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 28,
                'name' => 'Administrator',
                'email' => 'admin@example.test',
                'roles' => 'Administrator',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('user_access_levels')->insert([
            [
                'user_id' => 87,
                'access_type' => 'hierarchical',
                'access_config' => json_encode(['subordinates' => [80]]),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => 87,
                'access_type' => 'peer',
                'access_config' => json_encode(['peer_users' => [88]]),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('contracts')->insert([
            [
                'id' => 1,
                'contract_number' => 'MHO-CA/26-05/0001',
                'marketing_id' => 80,
                'contract_status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'contract_number' => 'ADM-CA/26-05/0001',
                'marketing_id' => 28,
                'contract_status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('contract_assigned')->insert([
            [
                'id' => 10,
                'switching_number' => 'CAS-MHO',
                'old_contract_id' => 1,
                'old_marketing_id' => 80,
                'new_marketing_id' => 88,
                'status' => 'draft',
                'created_by' => 80,
                'initiated_by' => 80,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 11,
                'switching_number' => 'CAS-ADMIN',
                'old_contract_id' => 2,
                'old_marketing_id' => 28,
                'new_marketing_id' => 28,
                'status' => 'draft',
                'created_by' => 28,
                'initiated_by' => 28,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Auth::login(User::findOrFail(87));

        $controller = app(ContractAssignedController::class);
        $method = new \ReflectionMethod($controller, 'applyContractAssignedAccessFilter');
        $method->setAccessible(true);

        $filteredQuery = $method->invoke($controller, ContractAssigned::query());

        $this->assertSame([10], $filteredQuery->pluck('id')->all());
    }

    public function test_draft_contract_assigned_can_be_directly_executed_with_explicit_permission(): void
    {
        DB::table('users')->insert([
            [
                'id' => 1,
                'name' => 'Old Marketing',
                'email' => 'old@example.test',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'New Marketing',
                'email' => 'new@example.test',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 3,
                'name' => 'Administrator',
                'email' => 'admin@example.test',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('contracts')->insert([
            'id' => 1,
            'contract_number' => 'JKT-CA/26-05/0001',
            'marketing_id' => 1,
            'contract_status' => 'active',
            'notes' => 'Existing note',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contract_assigned')->insert([
            'id' => 1,
            'switching_number' => 'JKT-CAS/26-05/0001',
            'old_contract_id' => 1,
            'old_marketing_id' => 1,
            'new_marketing_id' => 2,
            'status' => ContractAssigned::STATUS_DRAFT,
            'initiated_by' => 3,
            'created_by' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assigned = ContractAssigned::findOrFail(1);
        $contract = $assigned->execute(3, true, 'Approved while executing');

        $assigned->refresh();

        $this->assertSame(ContractAssigned::STATUS_COMPLETED, $assigned->status);
        $this->assertSame(3, $assigned->approved_by);
        $this->assertSame(3, $assigned->executed_by);
        $this->assertNotNull($assigned->approved_at);
        $this->assertNotNull($assigned->executed_at);
        $this->assertNotNull($assigned->completed_at);
        $this->assertSame(2, $contract->fresh()->marketing_id);
        $this->assertStringContainsString('Marketing transferred from Old Marketing to New Marketing', $contract->fresh()->notes);
    }

    public function test_contract_whose_commission_is_in_a_locked_target_cannot_be_switched(): void
    {
        DB::table('contracts')->insert([
            'id' => 1, 'contract_number' => 'JKT-CA/26-05/0001', 'marketing_id' => 1,
            'contract_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('marketing_targets')->insert(['id' => 7, 'is_locked' => true]);
        DB::table('commission_calculations')->insert([
            'contract_id' => 1, 'marketing_target_id' => 7, 'calculation_type' => 'new',
        ]);
        DB::table('contract_assigned')->insert([
            'id' => 1, 'switching_number' => 'JKT-CAS/26-05/0001', 'old_contract_id' => 1,
            'old_marketing_id' => 1, 'new_marketing_id' => 2, 'status' => ContractAssigned::STATUS_DRAFT,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            ContractAssigned::findOrFail(1)->execute(3, true);
            $this->fail('Switch should be refused for a locked commission.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('LOCK', $e->getMessage());
        }

        $this->assertSame(1, (int) DB::table('contracts')->find(1)->marketing_id);
        $this->assertSame(ContractAssigned::STATUS_DRAFT, DB::table('contract_assigned')->find(1)->status);
    }

    public function test_draft_contract_assigned_still_requires_explicit_direct_execute_permission(): void
    {
        DB::table('contract_assigned')->insert([
            'id' => 1,
            'switching_number' => 'JKT-CAS/26-05/0001',
            'old_contract_id' => 1,
            'old_marketing_id' => 1,
            'new_marketing_id' => 2,
            'status' => ContractAssigned::STATUS_DRAFT,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Switching must be approved before execution');

        ContractAssigned::findOrFail(1)->execute(3);
    }
}
