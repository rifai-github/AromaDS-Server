<?php

namespace Tests\Feature;

use App\Models\InventoryIssuing;
use App\Services\Warehouse\InventoryIssuingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Hengky 10 Des 2026 17.02 (SMG-WI/26-12/0001): Ready to Issue gagal duplicate unique_job_team_assignment. */
class InventoryIssuingReassignedTeamSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['job_schedule_rooms', 'inventory_issuings', 'job_assign_material_issues', 'material_issues', 'job_assign_schedules', 'job_schedules'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->foreignId('team_id')->nullable();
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
            $t->date('assigned_date')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['job_schedule_id', 'team_id'], 'unique_job_team_assignment');
        });
        Schema::create('material_issues', function (Blueprint $t) {
            $t->id();
            $t->string('issue_number')->nullable();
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
            $t->string('issuing_number')->nullable();
            $t->string('reference_no')->nullable();
            $t->foreignId('team_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function test_ready_to_issue_follows_the_new_assignment_after_reassign(): void
    {
        DB::table('job_schedules')->insert(['id' => 1, 'job_number' => 'SMG-CSR/26-12/0002', 'type' => 'service', 'status' => 'done_job']);
        DB::table('job_assign_schedules')->insert([
            ['id' => 183, 'job_schedule_id' => 1, 'team_id' => null, 'status' => 'cancelled'],
            ['id' => 440, 'job_schedule_id' => 1, 'team_id' => 80, 'status' => 'assigned'],
        ]);
        DB::table('material_issues')->insert(['id' => 5, 'issue_number' => 'SMG-MI/26-12/0001']);
        DB::table('job_assign_material_issues')->insert(['id' => 156, 'job_assign_schedule_id' => 183, 'material_issue_id' => 5]);
        DB::table('inventory_issuings')->insert(['id' => 179, 'issuing_number' => 'SMG-WI/26-12/0001', 'reference_no' => 'SMG-MI/26-12/0001', 'team_id' => 80, 'status' => 'processed']);

        app(InventoryIssuingService::class)->syncJobScheduleStatus(InventoryIssuing::findOrFail(179));

        $this->assertSame(440, (int) DB::table('job_assign_material_issues')->where('id', 156)->value('job_assign_schedule_id'));
        $this->assertNull(DB::table('job_assign_schedules')->where('id', 183)->value('team_id'));
    }

    /** Hengky 14 Des 2026 16.49 (SMG-CSR/26-12/0008): issuing dibuka ulang, room tetap "Terkunci". */
    public function test_reopened_issuing_clears_stale_material_checked(): void
    {
        DB::table('job_schedules')->insert(['id' => 2, 'job_number' => 'SMG-CSR/26-12/0008', 'type' => 'service', 'status' => 'barang_diambil', 'team_id' => 80, 'material_checked' => true, 'material_checked_at' => now()]);
        DB::table('job_assign_schedules')->insert(['id' => 647, 'job_schedule_id' => 2, 'team_id' => 80, 'status' => 'assigned']);
        DB::table('material_issues')->insert(['id' => 6, 'issue_number' => 'SMG-MI/26-12/0008']);
        DB::table('job_assign_material_issues')->insert(['id' => 157, 'job_assign_schedule_id' => 647, 'material_issue_id' => 6]);
        DB::table('inventory_issuings')->insert(['id' => 180, 'issuing_number' => 'SMG-WI/26-12/0008', 'reference_no' => 'SMG-MI/26-12/0008', 'team_id' => 80, 'status' => 'processed']);

        app(InventoryIssuingService::class)->syncJobScheduleStatus(InventoryIssuing::findOrFail(180));

        $job = DB::table('job_schedules')->find(2);
        $this->assertSame('barang_siap_diambil', $job->status);
        $this->assertSame(0, (int) $job->material_checked);
        $this->assertNull($job->material_checked_at);
    }
}
