<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobAssignMaterialIssueController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Hengky 14 Des 2026 18.42 (JKT-CSR/26-12/0276 -> 0366): Delete di Material Assign
 * meninggalkan JobAssignSchedule. Saat MA dibuat ulang, assignment lama ikut dapat item
 * sehingga barisnya dobel.
 */
class MaterialAssignDeleteDropsAssignmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->date('assign_date')->nullable();
            $t->boolean('material_checked')->default(false);
            $t->timestamp('material_checked_at')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->foreignId('team_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issues', function (Blueprint $t) {
            $t->id();
            $t->string('issue_number')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issue_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('material_issue_id')->nullable();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_material_issues', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->foreignId('material_issue_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_issuings', function (Blueprint $t) {
            $t->id();
            $t->string('reference_no')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin']);
        Auth::login(User::findOrFail(1));
    }

    public function test_delete_drops_assignment_left_without_material(): void
    {
        DB::table('job_schedules')->insert(['id' => 1, 'job_number' => 'JKT-CSR/26-12/0276', 'type' => 'service', 'status' => 'assign_material']);
        DB::table('job_assign_schedules')->insert(['id' => 726, 'job_schedule_id' => 1, 'team_id' => null, 'status' => 'assigned']);
        DB::table('material_issues')->insert(['id' => 600, 'issue_number' => 'JKT-MI/26-12/0281', 'status' => 'pending']);
        DB::table('material_issue_items')->insert(['id' => 2567, 'material_issue_id' => 600, 'job_assign_schedule_id' => 726]);
        DB::table('job_assign_material_issues')->insert(['id' => 652, 'job_assign_schedule_id' => 726, 'material_issue_id' => 600]);

        $request = Request::create('/operational/job-assign-material-issues/bulk-delete', 'POST', ['ids' => [652]]);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $response = app(JobAssignMaterialIssueController::class)->bulkDelete($request);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSoftDeleted('job_assign_material_issues', ['id' => 652]);
        $this->assertSoftDeleted('job_assign_schedules', ['id' => 726]);
        $this->assertDatabaseHas('job_schedules', ['id' => 1, 'status' => 'new_job', 'job_number' => null]);
    }

    public function test_assignment_still_holding_another_material_issue_is_kept(): void
    {
        DB::table('job_schedules')->insert(['id' => 1, 'job_number' => 'JKT-CSR/26-12/0276', 'type' => 'service', 'status' => 'assign_material']);
        DB::table('job_assign_schedules')->insert(['id' => 726, 'job_schedule_id' => 1, 'status' => 'assigned']);
        DB::table('material_issues')->insert([
            ['id' => 600, 'issue_number' => 'JKT-MI/26-12/0281', 'status' => 'pending'],
            ['id' => 601, 'issue_number' => 'JKT-MI/26-12/0282', 'status' => 'pending'],
        ]);
        DB::table('job_assign_material_issues')->insert([
            ['id' => 652, 'job_assign_schedule_id' => 726, 'material_issue_id' => 600],
            ['id' => 653, 'job_assign_schedule_id' => 726, 'material_issue_id' => 601],
        ]);

        $request = Request::create('/operational/job-assign-material-issues/bulk-delete', 'POST', ['ids' => [652]]);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        app(JobAssignMaterialIssueController::class)->bulkDelete($request);

        $this->assertDatabaseHas('job_assign_schedules', ['id' => 726, 'deleted_at' => null]);
    }
}
