<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 30 Nov 2026: user yang tidak ada di Excel Employee dihapus, kecuali admin.
 */
class DeleteUsersNotInEmployeeReportTest extends TestCase
{
    private string $report;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['users', 'team_members'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('username')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('team_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });

        $old = now()->subDay();
        DB::table('users')->insert([
            ['id' => 28, 'name' => 'Administrator', 'username' => 'admin', 'created_at' => $old],
            ['id' => 812, 'name' => 'Hengky', 'username' => 'hengky1', 'created_at' => $old],
            ['id' => 47, 'name' => 'Test', 'username' => 'test@test.com', 'created_at' => $old],
            ['id' => 600, 'name' => 'Marketing lama', 'username' => 'lama01', 'created_at' => $old],
        ]);
        DB::table('team_members')->insert([['team_id' => 1, 'user_id' => 600], ['team_id' => 1, 'user_id' => 812]]);

        $this->report = sys_get_temp_dir().'/employee_report_'.uniqid().'.csv';
        file_put_contents($this->report, "\u{FEFF}section,row,emp_numb,username,name,action,matched_by,user_id\nuser,37,EMP124,hengky1,Hengky,update,import_map,812\nteam,,,,,,,\n");
        touch($this->report, time() - 60);

        // Dibuat lewat KGI sesudah laporan: bukan "user gelap".
        DB::table('users')->insert(['id' => 999, 'name' => 'User baru', 'username' => 'baru01', 'created_at' => now()]);
    }

    protected function tearDown(): void
    {
        @unlink($this->report);
        parent::tearDown();
    }

    public function test_dry_run_deletes_nothing(): void
    {
        $this->artisan('users:delete-not-in-employee-report', ['report' => $this->report])->assertSuccessful();

        $this->assertSame(0, DB::table('users')->whereNotNull('deleted_at')->count());
    }

    public function test_apply_soft_deletes_users_outside_the_excel_except_admin_and_new_users(): void
    {
        $this->artisan('users:delete-not-in-employee-report', ['report' => $this->report, '--apply' => true])->assertSuccessful();

        $deleted = DB::table('users')->whereNotNull('deleted_at')->orderBy('id')->pluck('id')->all();
        $this->assertSame([47, 600], $deleted);
        $this->assertSame(0, (int) DB::table('users')->where('id', 600)->value('is_active'));
        $this->assertSame([812], DB::table('team_members')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }
}
