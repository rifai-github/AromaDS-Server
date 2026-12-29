<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * DR 29 Des 2026 15.38 (ADS-AG/26-09/0182): Room View, centang 1 room lalu Suspend, semua room
 * di job periode itu ikut suspend karena satu job Catalyst berisi 9 room.
 */
class RoomViewSuspendSelectedRoomsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->string('period')->nullable();
            $table->date('ba_date')->nullable();
            $table->string('ba_number')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        foreach ([
            'job_schedule_rooms' => ['job_schedule_id', 'room_name', 'status'],
            'job_schedule_room_assignments' => ['job_schedule_id', 'job_schedule_room_id'],
            'job_assign_schedules' => ['job_schedule_id'],
            'job_assign_material_issues' => ['job_assign_schedule_id', 'material_issue_id'],
            'material_issues' => ['issue_number'],
            'material_issue_items' => ['material_issue_id', 'room_name'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function test_only_the_ticked_room_moves_to_the_suspended_job(): void
    {
        [$job, $rooms] = $this->jobWithRooms(['Lobby', 'Toilet Lt 2 2', 'Ballroom']);
        DB::table('job_schedule_room_assignments')->insert(['job_schedule_id' => $job->id, 'job_schedule_room_id' => $rooms[1]]);

        $target = $this->resolve($job, [$rooms[1]]);

        $this->assertNotSame($job->id, $target->id);
        $this->assertSame('33', (string) $target->period);
        $this->assertSame(['Toilet Lt 2 2'], $target->jobScheduleRooms()->pluck('room_name')->all());
        $this->assertSame(['Lobby', 'Ballroom'], $job->jobScheduleRooms()->pluck('room_name')->all());
        $this->assertSame($target->id, (int) DB::table('job_schedule_room_assignments')->value('job_schedule_id'));

        // Halaman lama: room itu sudah pindah job, jadi job asal tidak boleh ikut ter-suspend.
        $this->assertRefused('Refresh', $job, [$rooms[1]]);
    }

    public function test_whole_job_is_used_when_every_open_room_is_ticked_or_no_room_is_sent(): void
    {
        [$job, $rooms] = $this->jobWithRooms(['Lobby', 'Ballroom', 'Batal']);
        JobScheduleRoom::whereKey($rooms[2])->update(['status' => 'cancelled']);

        $this->assertSame($job->id, $this->resolve($job, [])->id);
        $this->assertSame($job->id, $this->resolve($job, [$rooms[0], $rooms[1]])->id);
        $this->assertSame(1, JobSchedule::count());
    }

    public function test_room_with_material_is_refused_without_splitting(): void
    {
        [$job, $rooms] = $this->jobWithRooms(['Lobby', 'Ballroom']);
        $assign = DB::table('job_assign_schedules')->insertGetId(['job_schedule_id' => $job->id]);
        $issue = DB::table('material_issues')->insertGetId(['issue_number' => 'MI-1']);
        DB::table('job_assign_material_issues')->insert(['job_assign_schedule_id' => $assign, 'material_issue_id' => $issue]);
        DB::table('material_issue_items')->insert(['material_issue_id' => $issue, 'room_name' => 'Lobby']);

        $this->assertRefused('Unassign Material', $job, [$rooms[0]]);
        $this->assertSame(1, JobSchedule::count());
        $this->assertNotSame($job->id, $this->resolve($job, [$rooms[1]])->id, 'room tanpa material tetap bisa');
    }

    private function jobWithRooms(array $names): array
    {
        $job = JobSchedule::create(['type' => 'service', 'status' => 'new_job', 'period' => 33]);
        $ids = array_map(fn ($name) => JobScheduleRoom::create([
            'job_schedule_id' => $job->id, 'room_name' => $name, 'status' => 'pending',
        ])->id, $names);

        return [$job, $ids];
    }

    private function resolve(JobSchedule $job, array $roomIds): JobSchedule
    {
        return (new ReflectionMethod(JobScheduleController::class, 'jobForSelectedRooms'))
            ->invoke(app(JobScheduleController::class), $job, $roomIds);
    }

    private function assertRefused(string $needle, JobSchedule $job, array $roomIds): void
    {
        try {
            $this->resolve($job, $roomIds);
            $this->fail('seharusnya ditolak');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }
}
