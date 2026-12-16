<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\QuotationWizardController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DR 16 Des 2026 (PKU-SQ/26-12/0001): ruangan senama beda lantai tidak boleh menyatu ke satu master room.
class QuotationRoomSameNameFloorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('survey_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('survey_id');
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->timestamps();
        });
        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('room_floor')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('surveys')->insert(['id' => 1, 'building_id' => 5]);
        DB::table('master_rooms')->insert([
            ['id' => 70, 'building_id' => 5, 'room_name' => 'TOILET PRIA', 'room_floor' => '7th Floor'],
            ['id' => 50, 'building_id' => 5, 'room_name' => 'TOILET PRIA', 'room_floor' => '5th Floor'],
        ]);
        DB::table('survey_details')->insert([
            ['id' => 1, 'survey_id' => 1, 'room_id' => 70, 'room_name' => 'TOILET PRIA'],
            ['id' => 2, 'survey_id' => 1, 'room_id' => 50, 'room_name' => 'TOILET PRIA'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['survey_details', 'surveys', 'master_rooms'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_same_named_rooms_on_different_floors_keep_their_own_master_room(): void
    {
        $resolve = fn (int $detailId) => (new \ReflectionMethod(QuotationWizardController::class, 'resolveQuotationRoomSelection'))
            ->invoke(app(QuotationWizardController::class), ['survey_id' => 1, 'survey_detail_id' => $detailId, 'room_name' => 'TOILET PRIA']);

        $this->assertSame([70, 'TOILET PRIA'], $resolve(1));
        $this->assertSame([50, 'TOILET PRIA'], $resolve(2));
    }
}
