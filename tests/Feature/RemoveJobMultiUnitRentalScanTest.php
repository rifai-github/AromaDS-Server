<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Models\JobAdviceRoom;
use App\Models\JobSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 29 Nov 2026 (BLP-RF/26-12/0002, Ruang-9): rental HIKDisp memegang 2 unit (Dispenser
 * 87400A-3 + Thermal HIKV-1). Kartu rental selesai setelah satu unit di-scan dan APK langsung
 * meminta Verifikasi BA padahal HIKV-1 belum dibongkar.
 */
class RemoveJobMultiUnitRentalScanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['job_advices', 'job_advice_rooms', 'job_schedules', 'job_schedule_units', 'unit_on_walls', 'serial_numbers', 'master_products'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->unsignedBigInteger('contract_room_id')->nullable();
            $t->unsignedBigInteger('rental_product_id')->nullable();
            $t->string('room_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_units', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id');
            $t->unsignedBigInteger('job_advice_room_id')->nullable();
            $t->string('mac')->nullable();
            $t->timestamps();
        });
        Schema::create('unit_on_walls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->unsignedBigInteger('rental_id')->nullable();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('serial_number_id')->nullable();
            $t->string('serial_number')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('serial_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('serial_number')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function missing(JobSchedule $job, JobAdviceRoom $room): array
    {
        $method = new \ReflectionMethod(JobController::class, 'getWallUnitsNotScannedForRemoveRoom');
        $method->setAccessible(true);

        return $method->invoke(app(JobController::class), $job, $room);
    }

    public function test_remove_rental_with_two_units_needs_both_scanned(): void
    {
        $adviceId = DB::table('job_advices')->insertGetId(['customer_id' => 15230]);
        $roomId = DB::table('job_advice_rooms')->insertGetId(['job_advice_id' => $adviceId, 'rental_product_id' => 383, 'room_name' => 'Ruang-9']);
        $otherRentalRoomId = DB::table('job_advice_rooms')->insertGetId(['job_advice_id' => $adviceId, 'rental_product_id' => 382, 'room_name' => 'Ruang-9']);
        $jobId = DB::table('job_schedules')->insertGetId(['job_advice_id' => $adviceId, 'building_id' => 20506, 'type' => 'remove_free']);
        foreach ([['87400A-3', 383], ['HIKV-1', 383], ['87400A-2', 382]] as [$serial, $rental]) {
            DB::table('unit_on_walls')->insert([
                'customer_id' => 15230, 'building_id' => 20506, 'room_name' => 'Ruang-9', 'rental_id' => $rental,
                'serial_number' => $serial, 'status' => 'active',
            ]);
        }
        DB::table('job_schedule_units')->insert(['job_schedule_id' => $jobId, 'job_advice_room_id' => $roomId, 'mac' => '87400A-3']);

        $job = JobSchedule::findOrFail($jobId);
        $room = JobAdviceRoom::findOrFail($roomId);

        $this->assertSame(['HIKV-1'], array_keys($this->missing($job, $room)));

        // Topan 17 Des 23.34: kartu Remove menampilkan "x dari 2 selesai" + daftar unitnya.
        $slots = new \ReflectionMethod(JobController::class, 'requiredUnitSlotCountForRoom');
        $slots->setAccessible(true);
        $this->assertSame(2, $slots->invoke(app(JobController::class), $job, $room));
        $this->assertSame(0, $slots->invoke(app(JobController::class), $job, JobAdviceRoom::findOrFail($otherRentalRoomId)));

        DB::table('job_schedule_units')->insert(['job_schedule_id' => $jobId, 'job_advice_room_id' => $roomId, 'mac' => 'HIKV-1']);
        $this->assertSame([], $this->missing($job, $room));

        // Rental dengan satu unit: alur lama tidak berubah.
        $this->assertSame([], $this->missing($job, JobAdviceRoom::findOrFail($otherRentalRoomId)));

        // Bukan job remove: tidak diperiksa di sini.
        $job->type = 'service';
        $this->assertSame([], $this->missing($job, $room));
    }
}
