<?php

namespace Tests\Feature;

use App\Models\JobSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 30 Des 2026 (SMG-IF/26-12/0003): Issue At di Job Schedule List kosong walau barang sudah di-issue. */
class JobScheduleIssuedAtTest extends TestCase
{
    public function test_issue_time_comes_from_the_inventory_issuing_of_the_job(): void
    {
        foreach ([
            'inventory_issuings' => ['issued_at', 'deleted_at'],
            'inventory_issuing_items' => ['inventory_issuing_id', 'job_assign_schedule_id'],
            'job_assign_schedules' => ['job_schedule_id'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
        DB::table('job_assign_schedules')->insert([['id' => 11, 'job_schedule_id' => 1], ['id' => 12, 'job_schedule_id' => 2]]);
        DB::table('inventory_issuings')->insert([
            ['id' => 1, 'issued_at' => '2026-12-15 11:06:01', 'deleted_at' => null],
            ['id' => 2, 'issued_at' => '2026-12-20 09:00:00', 'deleted_at' => '2026-12-21 00:00:00'],
            ['id' => 3, 'issued_at' => null, 'deleted_at' => null],
        ]);
        DB::table('inventory_issuing_items')->insert([
            ['inventory_issuing_id' => 1, 'job_assign_schedule_id' => 11],
            ['inventory_issuing_id' => 2, 'job_assign_schedule_id' => 11],
            ['inventory_issuing_id' => 3, 'job_assign_schedule_id' => 12],
        ]);

        $issuedAt = fn (int $jobId) => JobSchedule::issuedAtQuery()->where('job_assign_schedules.job_schedule_id', $jobId)->value('issued_at');

        $this->assertSame('2026-12-15 11:06:01', $issuedAt(1)->format('Y-m-d H:i:s'));
        $this->assertNull($issuedAt(2)); // belum di-issue
    }
}
