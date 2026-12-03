<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\JobAdviceController;
use App\Models\JobSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 3 Des 2026, MARS-CA/26-11/0001: JA Remove manual untuk Ruang Toilet ditolak
 * ("masih ada pekerjaan bernomor MARS-RV/26-11/0001 yang belum selesai") padahal RV itu
 * hasil Ganti Rental di Ruang Receptionis. Guard job belum selesai kini per ruangan.
 */
class JobAdviceUnfinishedJobRoomGuardTest extends TestCase
{
    private const CONTRACT = 'MARS-CA/26-11/0001';

    private const RECEPTIONIS = 46191;

    private const TOILET = 46192;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['contract_rooms', 'job_schedules', 'job_schedule_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('contract_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->string('contract_number')->nullable();
            $t->string('job_number')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('status')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // Ganti Rental (JA 2) menghasilkan Remove di Receptionis yang masih New Job.
        $rv = DB::table('job_schedules')->insertGetId([
            'job_advice_id' => 2, 'contract_number' => self::CONTRACT, 'job_number' => 'MARS-RV/26-11/0001',
            'type' => 'remove', 'status' => 'new_job', 'room_id' => self::RECEPTIONIS,
        ]);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $rv, 'room_id' => self::RECEPTIONIS, 'status' => 'pending']);

        // Service periode berikut yang belum mulai di Toilet tidak pernah menghalangi.
        $svc = DB::table('job_schedules')->insertGetId([
            'job_advice_id' => 1, 'contract_number' => self::CONTRACT, 'type' => 'service', 'status' => 'scheduled',
        ]);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $svc, 'room_id' => self::TOILET, 'status' => 'pending']);
    }

    public function test_unfinished_job_in_another_room_does_not_block(): void
    {
        $this->assertNull(JobSchedule::findBlockingUnfinishedJob(self::CONTRACT, [self::TOILET]));
    }

    public function test_unfinished_job_in_the_selected_room_still_blocks(): void
    {
        $this->assertSame('MARS-RV/26-11/0001', JobSchedule::findBlockingUnfinishedJob(self::CONTRACT, [self::TOILET, self::RECEPTIONIS])?->job_number);
    }

    public function test_without_rooms_the_whole_contract_is_checked(): void
    {
        $this->assertSame('MARS-RV/26-11/0001', JobSchedule::findBlockingUnfinishedJob(self::CONTRACT)?->job_number);
    }

    public function test_job_whose_room_is_unknown_still_blocks(): void
    {
        DB::table('job_schedules')->insert([
            'job_advice_id' => 3, 'contract_number' => self::CONTRACT, 'job_number' => 'MARS-EXT/26-12/0001',
            'type' => 'extra', 'status' => 'assign_team',
        ]);
        DB::table('job_schedules')->where('job_number', 'MARS-RV/26-11/0001')->update(['status' => 'done_job']);

        $this->assertSame('MARS-EXT/26-12/0001', JobSchedule::findBlockingUnfinishedJob(self::CONTRACT, [self::TOILET])?->job_number);
    }

    public function test_jobs_of_the_same_job_advice_are_ignored_when_adding_rooms(): void
    {
        $this->assertNull(JobSchedule::findBlockingUnfinishedJob(self::CONTRACT, [self::RECEPTIONIS], 2));
        $this->assertSame('MARS-RV/26-11/0001', JobSchedule::findBlockingUnfinishedJob(self::CONTRACT, [self::RECEPTIONIS], 9)?->job_number);
    }

    public function test_selected_contract_rooms_map_to_master_rooms(): void
    {
        DB::table('contract_rooms')->insert([
            ['id' => 44181, 'contract_id' => 13444, 'room_id' => self::RECEPTIONIS],
            ['id' => 44182, 'contract_id' => 13444, 'room_id' => self::TOILET],
            ['id' => 50000, 'contract_id' => 99999, 'room_id' => 1],
        ]);

        $this->assertSame([self::TOILET], $this->roomIds([['contract_room_id' => 44182, 'rental_product_id' => 1]]));
        $this->assertSame([self::TOILET], $this->roomIds([['contract_room_id' => 44182], ['contract_room_id' => '44182']]));
        $this->assertNull($this->roomIds([]), 'Tanpa ruangan: cek seluruh kontrak');
        $this->assertNull($this->roomIds([['contract_room_id' => 44182], ['quotation_room_id' => 5]]));
        $this->assertNull($this->roomIds([['contract_room_id' => 50000]]), 'Ruangan kontrak lain');
    }

    private function roomIds(array $rooms): ?array
    {
        $method = new \ReflectionMethod(JobAdviceController::class, 'masterRoomIdsForUnfinishedJobGuard');
        $method->setAccessible(true);

        return $method->invoke(app(JobAdviceController::class), $rooms, 13444);
    }
}
