<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClearMarketingTargetsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['marketing_targets', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('marketing_targets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('achievement_period_id');
            $t->string('target_type');
            $t->decimal('target_amount', 15, 2);
            $t->decimal('achieved_amount', 15, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        DB::table('users')->insert(['id' => 979, 'name' => 'Marketing Staff KLTM 1']);
        DB::table('marketing_targets')->insert([
            ['user_id' => 979, 'achievement_period_id' => 1, 'target_type' => 'new', 'target_amount' => 5000000],
            ['user_id' => 979, 'achievement_period_id' => 2, 'target_type' => 'new', 'target_amount' => 50000000],
        ]);
    }

    public function test_dry_run_keeps_rows(): void
    {
        $this->artisan('marketing-targets:clear')->assertSuccessful();

        $this->assertSame(2, DB::table('marketing_targets')->count());
    }

    public function test_apply_hard_deletes_all_rows_after_writing_a_backup(): void
    {
        $backup = sys_get_temp_dir().'/mt_backup_'.uniqid().'.json';

        $this->artisan('marketing-targets:clear', ['--apply' => true, '--backup' => $backup])->assertSuccessful();

        $this->assertSame(0, DB::table('marketing_targets')->count(), 'hapus permanen, termasuk dari unique key');
        $this->assertCount(2, json_decode(file_get_contents($backup), true));
        @unlink($backup);
    }
}
