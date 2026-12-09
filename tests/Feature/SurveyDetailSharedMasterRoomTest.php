<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\SurveyController;
use App\Models\SurveyDetail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 9 Des 2026 (PKU-SR/26-12/0001): dua baris CORRIDOR di satu survey berbagi master room,
 * mengubah lantai satu baris ikut mengubah baris lain.
 */
class SurveyDetailSharedMasterRoomTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['survey_details', 'surveys', 'master_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('survey_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('room_type')->nullable();
            $t->decimal('room_area', 12, 2)->nullable();
            $t->integer('quantity_needed')->nullable();
            $t->text('specifications')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('room_code')->nullable();
            $t->string('room_name')->nullable();
            $t->string('room_type')->nullable();
            $t->string('room_floor')->nullable();
            $t->integer('room_qty')->nullable();
            $t->decimal('room_temperature', 8, 2)->nullable();
            $t->string('room_intensity')->nullable();
            $t->string('room_installation_type')->nullable();
            $t->decimal('room_length', 8, 2)->nullable();
            $t->decimal('room_width', 8, 2)->nullable();
            $t->decimal('room_height', 8, 2)->nullable();
            $t->text('room_remark')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('surveys')->insert(['id' => 1, 'customer_id' => 7, 'building_id' => 3]);
        DB::table('master_rooms')->insert(['id' => 50, 'building_id' => 3, 'room_code' => 'RM000050', 'room_name' => 'CORRIDOR', 'room_floor' => '5th Floor']);
        foreach ([10, 11] as $id) {
            DB::table('survey_details')->insert([
                'id' => $id, 'survey_id' => 1, 'room_id' => 50, 'room_name' => 'CORRIDOR', 'room_type' => 'Corridor',
                'specifications' => json_encode(['floor' => '5th Floor']),
            ]);
        }
    }

    private function edit(int $detailId, string $floor): void
    {
        $request = Request::create('/', 'PUT', [
            'room_name' => 'CORRIDOR', 'room_type' => 'Corridor', 'floor' => $floor,
            'scent_intensity' => 'KUAT', 'installation_type' => 'Portable Type', 'qty' => 1,
        ]);
        $response = app(SurveyController::class)->updateDetail($request, SurveyDetail::findOrFail($detailId));
        $this->assertSame('success', $response->getData(true)['status']);
    }

    public function test_editing_one_row_does_not_change_the_other_row_sharing_its_room(): void
    {
        $this->edit(10, '6th Floor');

        $edited = DB::table('survey_details')->find(10);
        $this->assertNotEquals(50, $edited->room_id);
        $this->assertSame('6th Floor', DB::table('master_rooms')->find($edited->room_id)->room_floor);
        $this->assertNotSame('RM000050', DB::table('master_rooms')->find($edited->room_id)->room_code);

        $this->assertEquals(50, DB::table('survey_details')->find(11)->room_id);
        $this->assertSame('5th Floor', DB::table('master_rooms')->find(50)->room_floor);
        $this->assertSame('5th Floor', SurveyDetail::find(11)->specifications['floor'] ?? json_decode(SurveyDetail::find(11)->specifications, true)['floor']);
    }

    public function test_a_room_used_by_one_row_only_is_still_updated_in_place(): void
    {
        DB::table('survey_details')->where('id', 11)->delete();

        $this->edit(10, '6th Floor');

        $this->assertEquals(50, DB::table('survey_details')->find(10)->room_id);
        $this->assertSame('6th Floor', DB::table('master_rooms')->find(50)->room_floor);
        $this->assertSame(1, DB::table('master_rooms')->count());
    }

    public function test_survey_wizard_does_not_reuse_a_room_already_used_in_the_same_survey(): void
    {
        $wizard = file_get_contents(app_path('Http/Controllers/Marketing/SurveyWizardController.php'));

        // 4 jalur find-or-create MOM11 (buat, update, buat ulang, tambah ruangan).
        $this->assertSame(4, substr_count($wizard, "->whereNotIn('id', \$this->roomIdsUsedBySurvey(\$survey->id))"));
    }
}
