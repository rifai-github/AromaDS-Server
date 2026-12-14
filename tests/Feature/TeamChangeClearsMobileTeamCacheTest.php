<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\TeamController;
use App\Models\Team;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DR 14 Des 2026 13.53: user baru dimasukkan ke tim JKT-BASUKI, login APK, "Tidak ada pekerjaan" -
 * daftar tim user di-cache 5 menit (mobile:user-team-ids) dan perubahan Master Team tidak menghapusnya.
 */
class TeamChangeClearsMobileTeamCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['teams', 'team_members', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->softDeletes();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('team_name')->nullable();
            $t->unsignedBigInteger('team_head_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('team_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role')->nullable();
            $t->boolean('is_active')->default(true);
            $t->date('joined_date')->nullable();
            $t->date('left_date')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        DB::table('users')->insert([['id' => 59, 'name' => 'Dicky'], ['id' => 60, 'name' => 'Lain']]);
        DB::table('teams')->insert(['id' => 36, 'team_name' => 'JKT-BASUKI']);
        DB::table('team_members')->insert(['team_id' => 36, 'user_id' => 60]);
    }

    public function test_adding_and_removing_a_member_clears_their_cached_team_ids(): void
    {
        Cache::put('mobile:user-team-ids:59:v1', [85], 300);
        app(TeamController::class)->addMember(new Request(['user_id' => 59]), Team::find(36));
        $this->assertNull(Cache::get('mobile:user-team-ids:59:v1'));

        Cache::put('mobile:user-team-ids:59:v1', [85, 36], 300);
        app(TeamController::class)->removeMember(new Request(['user_id' => 59]), Team::find(36));
        $this->assertNull(Cache::get('mobile:user-team-ids:59:v1'));
    }

    public function test_destroy_clears_cache_of_every_former_member(): void
    {
        Cache::put('mobile:user-team-ids:60:v1', [36], 300);
        app(TeamController::class)->destroy(Team::find(36));
        $this->assertNull(Cache::get('mobile:user-team-ids:60:v1'));
    }
}
