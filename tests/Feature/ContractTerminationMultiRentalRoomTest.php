<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractTerminationController;
use App\Models\Contract;
use App\Models\ContractRoom;
use App\Models\ContractTermination;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 29 Nov 2026, BLP-CA/26-11/0004: 5 ruangan di 3 gedung, Ruang-2 & Ruang-5 masing-masing
 * dua rental. Terminasi hanya membuat Remove untuk Ruang-1 dan satu unit Ruang-2: gedung dicek
 * dengan gedung kontrak (Ruang-4/Ruang-6 di gedung lain terlewat) dan hanya rental pertama
 * ruangan yang dicek. Lalu termination yang di-reject meninggalkan Remove New Job yang memblokir
 * termination baru.
 */
class ContractTerminationMultiRentalRoomTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['contracts', 'contract_rooms', 'contract_rentals', 'master_rentals', 'master_rooms', 'unit_on_walls',
            'job_schedules', 'job_advice_rooms', 'job_assign_schedules', 'contract_terminations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contract_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->timestamps();
        });
        Schema::create('contract_rentals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('master_rental_id')->nullable();
            $t->timestamps();
        });
        Schema::create('master_rentals', function (Blueprint $t) {
            $t->id();
            $t->string('rental_type')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->string('room_name')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('unit_on_walls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('rental_id')->nullable();
            $t->unsignedBigInteger('serial_number_id')->nullable();
            $t->string('serial_number')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->string('contract_number')->nullable();
            $t->string('reference_number')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('assigned_technician_id')->nullable();
            $t->date('ba_date')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('remove_job_schedule_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id');
            $t->softDeletes();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('contract_terminations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->string('termination_number')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function invokeController(string $method, ...$args)
    {
        $reflection = new \ReflectionMethod(ContractTerminationController::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke(app(ContractTerminationController::class), ...$args);
    }

    public function test_every_rental_of_a_room_is_checked_in_the_rooms_own_building(): void
    {
        $contractId = DB::table('contracts')->insertGetId(['contract_number' => 'BLP-CA/26-11/0004', 'customer_id' => 15230]);
        DB::table('master_rooms')->insert([
            ['id' => 45025, 'room_name' => 'Ruang-2', 'building_id' => 20024],
            ['id' => 45027, 'room_name' => 'Ruang-4', 'building_id' => 20025],
            ['id' => 45028, 'room_name' => 'Ruang-5', 'building_id' => 20027],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 380, 'rental_type' => 'unit_refill'],
            ['id' => 381, 'rental_type' => 'unit_refill'],
            ['id' => 384, 'rental_type' => 'unit_refill'],
            ['id' => 385, 'rental_type' => 'refill_only'],
            ['id' => 386, 'rental_type' => 'unit_only'],
        ]);
        foreach ([[45025, 380], [45025, 381], [45027, 384], [45028, 385], [45028, 386]] as [$room, $rental]) {
            DB::table('contract_rentals')->insert(['contract_id' => $contractId, 'room_id' => $room, 'master_rental_id' => $rental]);
        }
        foreach ([[20024, 45025, 380], [20024, 45025, 381], [20025, 45027, 384], [20027, 45028, 386]] as [$building, $room, $rental]) {
            DB::table('unit_on_walls')->insert([
                'customer_id' => 15230, 'building_id' => $building, 'room_id' => $room, 'rental_id' => $rental,
                'serial_number' => "SN-{$room}-{$rental}", 'status' => 'active',
            ]);
        }

        $contract = Contract::findOrFail($contractId);
        $removable = function (int $roomId) use ($contract, $contractId) {
            $contractRoom = ContractRoom::create(['contract_id' => $contractId, 'room_id' => $roomId]);
            $building = $this->invokeController('buildingIdForContractRoom', $contractRoom, 20024);

            return $this->invokeController('rentalsForContractRoom', $contractRoom)
                ->filter(fn ($rental) => $rental->rental_type !== 'refill_only'
                    && $this->invokeController('activeOnWallUnitExistsForContractRoom', $contractRoom, $contract, $building, (int) $rental->id))
                ->pluck('id')->sort()->values()->all();
        };

        $this->assertSame([380, 381], $removable(45025), 'kedua rental Ruang-2');
        $this->assertSame([384], $removable(45027), 'Ruang-4 di gedung lain dari gedung kontrak');
        $this->assertSame([386], $removable(45028), 'rental unit di belakang rental refill-only');
    }

    public function test_room_that_never_had_a_unit_on_wall_still_gets_a_remove_job(): void
    {
        // Hengky 11 Des 2026: kontrak import Catalyst MDN-AG/26-07/0011 tak punya Unit On Wall sama sekali.
        $contractId = DB::table('contracts')->insertGetId(['contract_number' => 'MDN-AG/26-07/0011', 'customer_id' => 777]);
        DB::table('master_rooms')->insert([
            ['id' => 42648, 'room_name' => 'Lobby', 'building_id' => 18871],
            ['id' => 42649, 'room_name' => 'Toilet', 'building_id' => 18871],
        ]);
        DB::table('master_rentals')->insert(['id' => 135, 'rental_type' => 'unit_refill']);
        DB::table('contract_rentals')->insert([
            ['contract_id' => $contractId, 'room_id' => 42648, 'master_rental_id' => 135],
            ['contract_id' => $contractId, 'room_id' => 42649, 'master_rental_id' => 135],
        ]);
        // Toilet pernah punya unit yang sudah dicabut: aturan lama (wajib UoW aktif ber-SN) tetap berlaku.
        DB::table('unit_on_walls')->insert([
            'customer_id' => 777, 'building_id' => 18871, 'room_id' => 42649, 'rental_id' => 135,
            'serial_number' => 'SN-LAMA', 'status' => 'removed',
        ]);

        $contract = Contract::findOrFail($contractId);
        $hasUnit = fn (int $roomId) => $this->invokeController(
            'activeOnWallUnitExistsForContractRoom',
            ContractRoom::create(['contract_id' => $contractId, 'room_id' => $roomId]),
            $contract, 18871, 135
        );

        $this->assertTrue($hasUnit(42648), 'ruangan tanpa riwayat Unit On Wall');
        $this->assertFalse($hasUnit(42649), 'ruangan yang unitnya sudah removed');
    }

    public function test_rejecting_releases_untouched_remove_jobs_but_keeps_worked_ones(): void
    {
        $contractId = DB::table('contracts')->insertGetId(['contract_number' => 'BLP-CA/26-11/0004', 'customer_id' => 15230]);
        $terminationId = DB::table('contract_terminations')->insertGetId([
            'contract_id' => $contractId, 'termination_number' => 'ADS-CT/26-11/0002', 'status' => 'pending_approval',
        ]);
        $fresh = DB::table('job_schedules')->insertGetId([
            'job_number' => 'ADS-RV/26-11/0001', 'type' => 'remove', 'status' => 'new_job',
            'contract_number' => 'BLP-CA/26-11/0004', 'reference_number' => 'ADS-CT/26-11/0002',
        ]);
        $worked = DB::table('job_schedules')->insertGetId([
            'job_number' => 'ADS-RV/26-11/0002', 'type' => 'remove', 'status' => 'done_job', 'ba_date' => '2026-11-29',
            'contract_number' => 'BLP-CA/26-11/0004', 'reference_number' => 'ADS-CT/26-11/0002',
        ]);
        $otherTermination = DB::table('job_schedules')->insertGetId([
            'job_number' => 'ADS-RV/26-11/0003', 'type' => 'remove', 'status' => 'new_job',
            'contract_number' => 'BLP-CA/26-11/0004', 'reference_number' => 'ADS-CT/26-11/0009',
        ]);
        $room = DB::table('job_advice_rooms')->insertGetId(['remove_job_schedule_id' => $fresh]);

        $released = $this->invokeController('releaseFreshRemoveJobs', ContractTermination::findOrFail($terminationId));

        $this->assertSame(1, $released);
        $this->assertSoftDeleted('job_schedules', ['id' => $fresh]);
        $this->assertNotSoftDeleted('job_schedules', ['id' => $worked]);
        $this->assertNotSoftDeleted('job_schedules', ['id' => $otherTermination]);
        $this->assertNull(DB::table('job_advice_rooms')->where('id', $room)->value('remove_job_schedule_id'));
    }

    /** Topan 18 Des 2026 15.18: Unpost CT -> job yang di-Terminate CT itu kembali New Job. */
    public function test_unpost_restores_jobs_terminated_by_that_termination_only(): void
    {
        $contractId = DB::table('contracts')->insertGetId(['contract_number' => 'MARS-CA/26-12/0009']);
        $terminationId = DB::table('contract_terminations')->insertGetId([
            'contract_id' => $contractId, 'termination_number' => 'MARS-CT/26-12/0004', 'status' => 'approved',
        ]);
        $mine = DB::table('job_schedules')->insertGetId([
            'type' => 'service', 'status' => 'terminated', 'notes' => 'Terminated due to contract termination: MARS-CT/26-12/0004',
        ]);
        $other = DB::table('job_schedules')->insertGetId([
            'type' => 'service', 'status' => 'terminated', 'notes' => 'Terminated due to contract termination: MARS-CT/26-12/0003',
        ]);

        $this->assertSame(1, $this->invokeController('restoreTerminatedJobs', ContractTermination::findOrFail($terminationId)));
        $this->assertSame('new_job', DB::table('job_schedules')->where('id', $mine)->value('status'));
        $this->assertSame('terminated', DB::table('job_schedules')->where('id', $other)->value('status'));
    }
}
