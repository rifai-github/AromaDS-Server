<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\BuildingController;
use App\Models\Building;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 30 Nov 2026: customer CMK dibuat GM; setelah Pak Hengky membuatkan survey/SQ dengan
 * marketing Pak Diki, Pak Diki harus bisa membuka building CMK juga.
 */
class BuildingTeamDocumentVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['users', 'user_access_levels', 'buildings', 'surveys', 'quotations', 'contracts', 'contract_rooms', 'master_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_access_levels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('access_type');
            $t->json('access_config')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->string('nama_gedung')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_id')->nullable();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->timestamps();
        });
        Schema::create('contract_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->timestamps();
        });

        DB::table('users')->insert([['id' => 28, 'name' => 'Hengky'], ['id' => 50, 'name' => 'Diki'], ['id' => 60, 'name' => 'GM'], ['id' => 70, 'name' => 'Manager Diki']]);
        DB::table('user_access_levels')->insert(['user_id' => 70, 'access_type' => 'hierarchical', 'access_config' => json_encode(['subordinates' => [50]]), 'is_active' => true]);
        DB::table('buildings')->insert([
            ['id' => 1, 'nama_gedung' => 'CMK via SQ', 'created_by' => 60],
            ['id' => 2, 'nama_gedung' => 'CMK via kontrak', 'created_by' => 60],
            ['id' => 3, 'nama_gedung' => 'Gedung lain', 'created_by' => 60],
        ]);
        $surveyId = DB::table('surveys')->insertGetId(['building_id' => 1, 'created_by' => 28]);
        DB::table('quotations')->insert(['survey_id' => $surveyId, 'marketing_id' => 50]);
        DB::table('master_rooms')->insert(['id' => 9, 'building_id' => 2]);
        $contractId = DB::table('contracts')->insertGetId(['marketing_id' => 50]);
        DB::table('contract_rooms')->insert(['contract_id' => $contractId, 'room_id' => 9]);
    }

    private function visibleFor(int $userId): array
    {
        $controller = app(BuildingController::class);
        $method = new \ReflectionMethod($controller, 'orWhereBuildingInTeamDocuments');
        $method->setAccessible(true);
        $query = Building::withoutGlobalScopes()->where(function ($q) use ($method, $controller, $userId) {
            $q->whereRaw('1 = 0');
            $method->invoke($controller, $q, User::findOrFail($userId));
        });

        return $query->orderBy('id')->pluck('id')->all();
    }

    public function test_marketing_and_their_manager_see_buildings_of_their_sq_and_contracts(): void
    {
        $this->assertSame([1, 2], $this->visibleFor(50), 'Pak Diki: SQ & kontrak dengan marketing dirinya');
        $this->assertSame([1, 2], $this->visibleFor(70), 'atasan Pak Diki');
        $this->assertSame([1], $this->visibleFor(28), 'pembuat survey');
        $this->assertSame([], $this->visibleFor(60), 'GM tanpa survey/SQ/kontrak: tetap lewat aturan pembuat/cabang biasa');
    }
}
