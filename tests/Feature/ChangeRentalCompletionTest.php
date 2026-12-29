<?php

namespace Tests\Feature;

use App\Models\ContractRental;
use App\Models\JobAdvice;
use App\Models\JobAdviceRoom;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Services\DocumentNumberService;
use App\Services\Operational\ChangeRentalCompletionService;
use App\Services\Operational\ChangeRentalHoldService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * QA (SBY-JA/26-08/0033 on contract SBY-CA/26-08/0011): a Change Rental job reached
 * Done Job but the contract still billed the old rental, service periods 3 and 4 still
 * pulled the old rental, and no RV job ever appeared for the replaced unit.
 */
class ChangeRentalCompletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
        });

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_name')->nullable();
            $table->string('rental_type')->nullable();
            $table->decimal('monthly_price', 15, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('master_rental_id')->nullable();
            $table->string('rental_alias')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->integer('qty_free')->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_price', 15, 2)->default(0);
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->string('job_advice_number')->nullable();
            $table->string('type')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->date('remove_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('quotation_room_id')->nullable();
            $table->foreignId('contract_rental_id')->nullable();
            $table->foreignId('change_parent_id')->nullable();
            $table->foreignId('quotation_rental_id')->nullable();
            $table->foreignId('quotation_detail_id')->nullable();
            $table->foreignId('rental_product_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('rental_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->integer('qty_free')->default(0);
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->json('change_snapshot')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('install_job_schedule_id')->nullable();
            $table->foreignId('service_job_schedule_id')->nullable();
            $table->foreignId('remove_job_schedule_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->string('building_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('contract_number')->nullable();
            $table->string('quotation_number')->nullable();
            $table->integer('period')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->date('schedule_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->boolean('material_checked')->default(false);
            $table->timestamp('material_checked_at')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable();
            $table->string('material_return_status')->nullable();
            $table->text('notes')->nullable();
            $table->text('completion_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('install_job_schedule_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('rental_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('install_date')->nullable();
            $table->date('last_service_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->string('company_name')->nullable();
            $table->string('room_name')->nullable();
            $table->string('rental_name')->nullable();
            $table->string('product_name')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $documentNumbers = Mockery::mock(DocumentNumberService::class);
        $documentNumbers->shouldReceive('generate')->andReturn('SBY-RV/26-08/0001');
        $this->instance(DocumentNumberService::class, $documentNumbers);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Builds the QA scenario: an Install JA whose room runs on the old rental with two
     * service periods still pending, plus a completed Change Rental job carrying the new
     * rental.
     */
    private function makeScenario(): array
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Tester']);
        DB::table('buildings')->insert(['id' => 7, 'name' => 'Gedung Test']);
        DB::table('master_rooms')->insert(['id' => 13, 'building_id' => 7, 'room_name' => 'Ruang Test Ganti Rental']);
        DB::table('contracts')->insert(['id' => 5, 'contract_number' => 'SBY-CA/26-08/0011', 'customer_id' => 9]);
        DB::table('contract_rooms')->insert(['id' => 18, 'contract_id' => 5, 'room_id' => 13]);

        DB::table('master_rentals')->insert([
            ['id' => 10, 'rental_name' => 'Rental07 - 1 x 1 Bulan', 'rental_type' => 'unit_refill', 'monthly_price' => 1500000],
            ['id' => 4, 'rental_name' => 'Rental 1x 1bln', 'rental_type' => 'unit_refill', 'monthly_price' => 1000000],
        ]);

        $contractRental = ContractRental::create([
            'contract_id' => 5,
            'master_rental_id' => 10,
            'rental_alias' => 'Alias Lama',
            'room_id' => 13,
            'quantity' => 1,
            'qty_free' => 0,
            'unit_price' => 1500000,
            'total_price' => 1500000,
        ]);

        $installAdvice = JobAdvice::create([
            'job_advice_number' => 'SBY-JA/26-08/0030',
            'type' => 'Install',
            'contract_id' => 5,
            'customer_id' => 9,
        ]);

        $oldRoom = JobAdviceRoom::create([
            'job_advice_id' => $installAdvice->id,
            'contract_room_id' => 18,
            'contract_rental_id' => $contractRental->id,
            'rental_product_id' => 10,
            'room_name' => 'Ruang Test Ganti Rental',
            'rental_name' => 'Rental07 - 1 x 1 Bulan',
            'quantity' => 1,
            'status' => JobAdviceRoom::STATUS_COMPLETED,
        ]);

        $installJob = JobSchedule::create([
            'job_number' => 'SBY-IR/26-08/0010',
            'type' => 'install',
            'status' => 'done_job',
            'job_advice_id' => $installAdvice->id,
            'building_id' => 7,
            'room_id' => 13,
            'schedule_date' => '2026-08-19',
        ]);
        $oldRoom->update(['install_job_schedule_id' => $installJob->id]);

        // Period 3 and 4: still open, still hanging off the old rental's JA room.
        $pendingServiceJobs = [];
        foreach ([3 => '2026-10-19', 4 => '2026-11-19'] as $period => $date) {
            $serviceJob = JobSchedule::create([
                'type' => 'service',
                'status' => $period === 3 ? 'new_job' : 'scheduled',
                'job_advice_id' => $installAdvice->id,
                'building_id' => 7,
                'period' => $period,
                'room_id' => 13,
                'schedule_date' => $date,
            ]);

            $serviceRoom = JobScheduleRoom::create([
                'job_schedule_id' => $serviceJob->id,
                'job_advice_room_id' => $oldRoom->id,
                'room_id' => 13,
                'room_name' => 'Ruang Test Ganti Rental',
                'status' => JobScheduleRoom::STATUS_PENDING,
            ]);
            DB::table('job_schedule_room_rentals')->insert([
                'job_schedule_room_id' => $serviceRoom->id,
                'job_advice_room_id' => $oldRoom->id,
                'is_primary' => true,
            ]);

            $pendingServiceJobs[$period] = $serviceJob;
        }

        DB::table('unit_on_walls')->insert([
            'contract_id' => 5,
            'customer_id' => 9,
            'contract_room_id' => 18,
            'install_job_schedule_id' => $installJob->id,
            'building_id' => 7,
            'room_id' => 13,
            'rental_id' => 10,
            'serial_number' => 'DIFF3030005',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $changeAdvice = JobAdvice::create([
            'job_advice_number' => 'SBY-JA/26-08/0033',
            'type' => 'change_rental',
            'contract_id' => 5,
            'customer_id' => 9,
        ]);

        $newRoom = JobAdviceRoom::create([
            'job_advice_id' => $changeAdvice->id,
            'contract_room_id' => 18,
            'rental_product_id' => 4,
            'room_name' => 'Ruang Test Ganti Rental',
            'rental_name' => 'Rental 1x 1bln',
            'quantity' => 1,
            'status' => JobAdviceRoom::STATUS_COMPLETED,
        ]);

        $changeJob = JobSchedule::create([
            'job_number' => 'SBY-EXT/26-08/0007',
            'type' => 'change',
            'status' => 'done_job',
            'job_advice_id' => $changeAdvice->id,
            'building_id' => 7,
            'room_id' => 13,
            'room_name' => 'Ruang Test Ganti Rental',
            'contract_number' => 'SBY-CA/26-08/0011',
            'schedule_date' => '2026-08-24',
        ]);

        JobScheduleRoom::create([
            'job_schedule_id' => $changeJob->id,
            'job_advice_room_id' => $newRoom->id,
            'room_id' => 13,
            'room_name' => 'Ruang Test Ganti Rental',
            'status' => JobScheduleRoom::STATUS_COMPLETED,
        ]);

        return compact('contractRental', 'oldRoom', 'newRoom', 'changeJob', 'changeAdvice', 'installJob', 'pendingServiceJobs');
    }

    private function service(): ChangeRentalCompletionService
    {
        return app(ChangeRentalCompletionService::class);
    }

    /**
     * Rental (master_rental id => qty) yang masih dibawa job ini, lewat job_schedule_room_rentals.
     *
     * @return array<int, int>
     */
    private function activeRentals(JobSchedule $job): array
    {
        $roomIds = JobScheduleRoom::where('job_schedule_id', $job->id)->pluck('id');
        $jaRoomIds = DB::table('job_schedule_room_rentals')
            ->whereIn('job_schedule_room_id', $roomIds)
            ->whereNull('deleted_at')
            ->pluck('job_advice_room_id');

        return JobAdviceRoom::whereIn('id', $jaRoomIds)->get()
            ->mapWithKeys(fn ($room) => [(int) $room->rental_product_id => (int) $room->quantity])
            ->sortKeys()
            ->all();
    }

    private function holds(): ChangeRentalHoldService
    {
        return new ChangeRentalHoldService;
    }

    public function test_completed_ja_remove_takes_the_room_off_later_service_jobs(): void
    {
        // Hengky 11 Des 2026 (MDN-AG/26-07/0011): RV selesai, job service berikutnya masih memuat ruangannya.
        ['pendingServiceJobs' => $services] = $this->makeScenario();

        // Periode 3 juga melayani ruangan lain yang tidak di-remove.
        DB::table('master_rooms')->insert(['id' => 14, 'building_id' => 7, 'room_name' => 'Ruang Lain']);
        DB::table('contract_rooms')->insert(['id' => 19, 'contract_id' => 5, 'room_id' => 14]);
        $otherRoom = JobAdviceRoom::create([
            'job_advice_id' => $services[3]->job_advice_id, 'contract_room_id' => 19, 'rental_product_id' => 4,
            'room_name' => 'Ruang Lain', 'quantity' => 1, 'status' => JobAdviceRoom::STATUS_COMPLETED,
        ]);
        $otherScheduleRoom = JobScheduleRoom::create([
            'job_schedule_id' => $services[3]->id, 'job_advice_room_id' => $otherRoom->id,
            'room_id' => 14, 'room_name' => 'Ruang Lain', 'status' => JobScheduleRoom::STATUS_PENDING,
        ]);
        DB::table('job_schedule_room_rentals')->insert([
            'job_schedule_room_id' => $otherScheduleRoom->id, 'job_advice_room_id' => $otherRoom->id, 'is_primary' => true,
        ]);

        $removeAdvice = JobAdvice::create(['job_advice_number' => 'SBY-JA/26-12/0001', 'type' => 'Remove', 'contract_id' => 5, 'customer_id' => 9]);
        $removeRoom = JobAdviceRoom::create([
            'job_advice_id' => $removeAdvice->id, 'contract_room_id' => 18, 'rental_product_id' => 10,
            'room_name' => 'Ruang Test Ganti Rental', 'quantity' => 1, 'status' => JobAdviceRoom::STATUS_COMPLETED,
        ]);
        $removeJob = JobSchedule::create([
            'job_number' => 'SBY-RV/26-12/0001', 'type' => 'remove', 'status' => 'done_job',
            'job_advice_id' => $removeAdvice->id, 'building_id' => 7, 'room_id' => 13, 'schedule_date' => '2026-12-01',
        ]);
        JobScheduleRoom::create([
            'job_schedule_id' => $removeJob->id, 'job_advice_room_id' => $removeRoom->id,
            'room_id' => 13, 'room_name' => 'Ruang Test Ganti Rental', 'status' => JobScheduleRoom::STATUS_COMPLETED,
        ]);

        $this->service()->handleCompletedJob($removeJob->fresh(), $removeAdvice);

        $this->assertSame([14], JobScheduleRoom::where('job_schedule_id', $services[3]->id)->pluck('room_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('new_job', $services[3]->fresh()->status, 'ruangan lain tetap dilayani');
        $this->assertSame('cancelled', $services[4]->fresh()->status, 'job tanpa ruangan tersisa dibatalkan');
        $this->assertSame('done_job', $removeJob->fresh()->status);
    }

    public function test_partial_or_renewal_ja_remove_keeps_later_service_jobs(): void
    {
        ['pendingServiceJobs' => $services, 'contractRental' => $line] = $this->makeScenario();
        $line->update(['quantity' => 2]); // 1 dari 2 unit dicabut: unit sisanya tetap di-service

        $makeRemove = function (string $number, ?string $reference) {
            $advice = JobAdvice::create(['job_advice_number' => $number, 'type' => 'Remove', 'contract_id' => 5, 'customer_id' => 9, 'reference_number' => $reference]);
            $room = JobAdviceRoom::create([
                'job_advice_id' => $advice->id, 'contract_room_id' => 18, 'rental_product_id' => 10,
                'room_name' => 'Ruang Test Ganti Rental', 'quantity' => 1, 'status' => JobAdviceRoom::STATUS_COMPLETED,
            ]);
            $job = JobSchedule::create([
                'job_number' => str_replace('JA', 'RV', $number), 'type' => 'remove', 'status' => 'done_job',
                'job_advice_id' => $advice->id, 'building_id' => 7, 'room_id' => 13,
            ]);
            JobScheduleRoom::create(['job_schedule_id' => $job->id, 'job_advice_room_id' => $room->id, 'room_id' => 13, 'status' => JobScheduleRoom::STATUS_COMPLETED]);
            $this->service()->handleCompletedJob($job->fresh(), $advice);
        };

        $makeRemove('SBY-JA/26-12/0002', 'SBY-CA/26-08/0011');
        $line->update(['quantity' => 1]);
        $makeRemove('SBY-JA/26-12/0003', 'SBY-CA/25-08/0001'); // JA renewal: merujuk kontrak lama

        foreach ($services as $service) {
            $this->assertSame([10 => 1], $this->activeRentals($service->fresh()));
            $this->assertNotSame('cancelled', $service->fresh()->status);
        }
    }

    public function test_completed_change_rental_moves_the_contract_onto_the_new_rental(): void
    {
        $scenario = $this->makeScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        $contractRental = $scenario['contractRental']->fresh();

        $this->assertSame(4, (int) $contractRental->master_rental_id);
        $this->assertSame(1000000.0, (float) $contractRental->unit_price);
        $this->assertSame(1000000.0, (float) $contractRental->total_price);
        $this->assertNull($contractRental->rental_alias, 'The replaced rental alias must not survive the change.');
    }

    public function test_completed_change_rental_moves_remaining_service_periods_onto_the_new_rental(): void
    {
        $scenario = $this->makeScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        // Tim 3 Des 2026: rental lama di periode yang belum jalan di-cancel dan diganti baris
        // rental baru; baris JA lama tetap rental lama (riwayat).
        $this->assertSame(10, (int) $scenario['oldRoom']->fresh()->rental_product_id);

        foreach ($scenario['pendingServiceJobs'] as $serviceJob) {
            $this->assertSame([4 => 1], $this->activeRentals($serviceJob));

            $scheduleRoom = JobScheduleRoom::where('job_schedule_id', $serviceJob->id)->first();
            $this->assertSame(4, (int) JobAdviceRoom::find($scheduleRoom->job_advice_room_id)->rental_product_id, 'baris ruangan menunjuk rental baru');
        }
    }

    public function test_completed_change_rental_raises_a_remove_job_for_the_replaced_rental(): void
    {
        $scenario = $this->makeScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        $removeJob = JobSchedule::where('type', 'remove')->first();

        $this->assertNotNull($removeJob, 'A Change Rental must return the replaced unit via an RV job.');
        $this->assertSame('new_job', $removeJob->status);
        $this->assertSame('2026-08-24', $removeJob->schedule_date->toDateString());
        $this->assertTrue((bool) $removeJob->material_checked);

        // The RV job must hold the OLD rental, even though the room itself has already been
        // moved onto the new one — autoRemoveUnitOnWall() matches units by that rental id.
        $removeScheduleRoom = JobScheduleRoom::where('job_schedule_id', $removeJob->id)->first();
        $this->assertNotNull($removeScheduleRoom);

        $removeAdviceRoom = JobAdviceRoom::find($removeScheduleRoom->job_advice_room_id);
        $this->assertSame(10, (int) $removeAdviceRoom->rental_product_id);
        $this->assertSame('Rental07 - 1 x 1 Bulan', $removeAdviceRoom->rental_name);
        $this->assertSame((int) $removeJob->id, (int) $removeAdviceRoom->remove_job_schedule_id);

        // Never NULL: a NULL pointer means "belongs to every job of this JA" and would leak
        // the replaced rental back into the Change job's own room list.
        $this->assertSame((int) $removeJob->id, (int) $removeAdviceRoom->install_job_schedule_id);
        $this->assertSame((int) $removeJob->id, (int) $removeAdviceRoom->service_job_schedule_id);
    }

    /**
     * QA 6 Sep 2026, contract SBY-CA/26-09/0003: "Ruang Ganti Rental Qty 2" held two units
     * of one rental and only ONE was swapped. Every step treated the change as replacing
     * the whole line, so the contract row was overwritten (2 x Rental 1 became 1 x
     * Rental07), the later service periods lost Rental 1 entirely, and the auto Remove job
     * asked for both units - emptying the room.
     */
    private function makePartialScenario(): array
    {
        $scenario = $this->makeScenario();

        // The room really holds two units of the old rental; only one is being changed.
        $scenario['contractRental']->update(['quantity' => 2, 'total_price' => 3000000]);
        $scenario['oldRoom']->update(['quantity' => 2]);

        DB::table('unit_on_walls')->insert([
            'contract_id' => 5,
            'customer_id' => 9,
            'contract_room_id' => 18,
            'install_job_schedule_id' => $scenario['installJob']->id,
            'building_id' => 7,
            'room_id' => 13,
            'rental_id' => 10,
            'serial_number' => 'DIFF3030006',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $scenario;
    }

    public function test_changing_one_unit_of_a_two_unit_line_keeps_the_other_on_the_contract(): void
    {
        $scenario = $this->makePartialScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        $oldContractRental = $scenario['contractRental']->fresh();

        // The untouched unit stays on the old rental and keeps being billed.
        $this->assertSame(10, (int) $oldContractRental->master_rental_id);
        $this->assertSame(1, (int) $oldContractRental->quantity);
        $this->assertSame(1500000.0, (float) $oldContractRental->total_price);

        $newContractRental = ContractRental::where('contract_id', 5)
            ->where('master_rental_id', 4)
            ->first();

        $this->assertNotNull($newContractRental, 'The changed unit needs a contract row of its own.');
        $this->assertSame(1, (int) $newContractRental->quantity);
        $this->assertSame(13, (int) $newContractRental->room_id);

        $this->assertSame(2, ContractRental::where('contract_id', 5)->count());
    }

    public function test_a_partial_change_gives_the_later_services_both_rentals(): void
    {
        $scenario = $this->makePartialScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        foreach ($scenario['pendingServiceJobs'] as $serviceJob) {
            $this->assertSame(
                [4 => 1, 10 => 1],
                $this->activeRentals($serviceJob),
                'Every remaining service period must cover the unit that stayed AND the one that changed.'
            );
        }
    }

    public function test_a_partial_change_only_takes_back_the_unit_that_was_swapped(): void
    {
        $scenario = $this->makePartialScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);

        $removeJob = JobSchedule::where('type', 'remove')->first();
        $this->assertNotNull($removeJob);

        $removeScheduleRoom = JobScheduleRoom::where('job_schedule_id', $removeJob->id)->first();
        $removeAdviceRoom = JobAdviceRoom::find($removeScheduleRoom->job_advice_room_id);

        $this->assertSame(10, (int) $removeAdviceRoom->rental_product_id);
        $this->assertSame(
            1,
            (int) $removeAdviceRoom->quantity,
            'Only the swapped unit comes off the wall; the other one stays.'
        );
    }

    public function test_change_rental_completion_is_idempotent(): void
    {
        $scenario = $this->makeScenario();

        $this->service()->handleCompletedJob($scenario['changeJob']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());

        $this->assertSame(1, JobSchedule::where('type', 'remove')->count());
    }

    public function test_change_unit_job_advice_never_swaps_the_rental(): void
    {
        $scenario = $this->makeScenario();

        // Same schedule type ('change'), different Job Advice intent: the physical unit is
        // swapped but the rental stays put.
        $scenario['changeAdvice']->update(['type' => 'Change Unit']);

        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());

        $this->assertSame(10, (int) $scenario['contractRental']->fresh()->master_rental_id);
        $this->assertSame(10, (int) $scenario['oldRoom']->fresh()->rental_product_id);
        $this->assertSame(0, JobSchedule::where('type', 'remove')->count());
    }

    public function test_unfinished_change_rental_job_changes_nothing(): void
    {
        $scenario = $this->makeScenario();
        $scenario['changeJob']->update(['status' => 'teknisi_sedang_pengerjaan']);

        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());

        $this->assertSame(10, (int) $scenario['contractRental']->fresh()->master_rental_id);
        $this->assertSame(0, JobSchedule::where('type', 'remove')->count());
    }
    /**
     * Tim 30 Nov 2026: Remove job rental lama dibuat bersamaan dengan job Change Rental saat
     * Job Advice di-post, bukan setelah job Change Rental selesai. Kontrak baru pindah saat
     * job Change Rental selesai, dan tidak ada Remove job kedua.
     */
    public function test_remove_job_is_created_together_with_the_change_rental_job(): void
    {
        $scenario = $this->makeScenario();
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $created = $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh());
        $this->assertCount(1, $created);
        $this->assertSame([], $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()), 'tidak dobel');

        $removeJob = JobSchedule::where('type', 'remove')->first();
        $this->assertSame('scheduled', $removeJob->status, 'ikut status job Change Rental');
        $this->assertSame('2026-08-24', $removeJob->schedule_date->toDateString());
        $removeAdviceRoom = JobAdviceRoom::find(JobScheduleRoom::where('job_schedule_id', $removeJob->id)->value('job_advice_room_id'));
        $this->assertSame(10, (int) $removeAdviceRoom->rental_product_id, 'Remove job membawa rental lama');

        // Belum selesai: kontrak belum pindah.
        $this->assertSame(10, (int) $scenario['contractRental']->fresh()->master_rental_id);

        // Tim 3 Des 2026: CU menggantikan periode service berikutnya yang belum jalan (periode 3).
        $period3 = $scenario['pendingServiceJobs'][3];
        $period4 = $scenario['pendingServiceJobs'][4];
        $this->assertStringContainsString('[change-rental-replaces:13:'.$period3->id.']', (string) $scenario['changeJob']->fresh()->internal_notes);

        // CU selesai, RV belum: kontrak belum pindah, ruangan tetap di-HOLD.
        $scenario['changeJob']->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $this->assertSame(10, (int) $scenario['contractRental']->fresh()->master_rental_id, 'menunggu job Remove selesai');
        $this->assertNotNull($this->holds()->jobBlockReason($period4->fresh()));

        // RV selesai: perubahan diterapkan.
        $removeJob->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($removeJob->fresh());

        $this->assertSame(4, (int) $scenario['contractRental']->fresh()->master_rental_id, 'kontrak pindah setelah job Ganti Rental & Remove selesai');
        $this->assertSame(1, JobSchedule::where('type', 'remove')->count(), 'Remove job yang sudah ada dipakai, bukan dibuat lagi');
        $this->assertStringContainsString('[change-rental-applied:', (string) $removeJob->fresh()->internal_notes);

        $this->assertSame('cancelled', $period3->fresh()->status, 'periode 3 digantikan job Ganti Rental');
        $this->assertSame([], $this->activeRentals($period3));
        $this->assertSame('scheduled', $period4->fresh()->status);
        $this->assertSame([4 => 1], $this->activeRentals($period4), 'periode 4 memakai rental baru');
        $this->assertNull($this->holds()->jobBlockReason($period4->fresh()), 'hold lepas');

        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $this->service()->handleCompletedJob($removeJob->fresh());
        $this->assertSame(1, JobSchedule::where('type', 'remove')->count(), 'tetap idempotent');
        $this->assertSame([4 => 1], $this->activeRentals($period4), 'tetap idempotent');
    }

    /**
     * Tim 3 Des 2026 aturan 1: rental sama, cuma qty yang berubah (2 → 1). Dulu dianggap "tidak
     * ada perubahan". Kini RV menarik SEMUA unit lama dan CU memasang qty baru.
     */
    public function test_quantity_only_change_removes_every_old_unit_and_keeps_the_rental(): void
    {
        $scenario = $this->makeScenario();
        $scenario['contractRental']->update(['quantity' => 2, 'qty_free' => 1, 'unit_price' => 100, 'total_price' => 200]);
        $scenario['oldRoom']->update(['quantity' => 2, 'qty_free' => 1]);
        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'rental_product_id' => 10,
            'rental_name' => 'Rental07 - 1 x 1 Bulan',
            'quantity' => 1,
            'qty_free' => 0,
        ]);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $this->assertCount(1, $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()));

        $removeJob = JobSchedule::where('type', 'remove')->first();
        $removeRoom = JobAdviceRoom::find(JobScheduleRoom::where('job_schedule_id', $removeJob->id)->value('job_advice_room_id'));
        $this->assertSame(10, (int) $removeRoom->rental_product_id);
        $this->assertSame(2, (int) $removeRoom->quantity, 'semua unit berbayar lama ditarik');
        $this->assertSame(1, (int) $removeRoom->qty_free, 'unit free lama juga ditarik');

        $scenario['changeJob']->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $removeJob->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($removeJob->fresh());

        $line = $scenario['contractRental']->fresh();
        $this->assertSame(10, (int) $line->master_rental_id);
        $this->assertSame(1, (int) $line->quantity);
        $this->assertSame(0, (int) $line->qty_free);
        $this->assertSame(100.0, (float) $line->total_price);
        $this->assertSame(1, ContractRental::count());

        $this->assertSame('cancelled', $scenario['pendingServiceJobs'][3]->fresh()->status);
        $this->assertSame([10 => 1], $this->activeRentals($scenario['pendingServiceJobs'][4]), 'periode 4 memakai qty baru');
    }

    /**
     * Tim 4 Des 2026 (PDF): satu rental lama diganti dua rental baru dengan harga manual yang
     * totalnya sama dengan harga rental lama. RV menarik rental lama, baris kontrak lama dipakai
     * rental baru pertama, rental kedua mendapat baris kontrak sendiri, dan periode service
     * berikutnya membawa kedua rental baru.
     */
    public function test_priced_change_replaces_the_old_line_with_several_new_rentals(): void
    {
        $scenario = $this->makeScenario();
        DB::table('master_rentals')->insert(['id' => 11, 'rental_name' => 'Rental Baru B', 'rental_type' => 'unit_refill', 'monthly_price' => 0]);

        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'unit_price' => 1000000,
        ]);
        $child = JobAdviceRoom::create([
            'job_advice_id' => $scenario['changeAdvice']->id,
            'contract_room_id' => 18,
            'change_parent_id' => $scenario['newRoom']->id,
            'rental_product_id' => 11,
            'room_name' => 'Ruang Test Ganti Rental',
            'rental_name' => 'Rental Baru B',
            'quantity' => 1,
            'qty_free' => 1,
            'unit_price' => 500000,
            'status' => JobAdviceRoom::STATUS_COMPLETED,
        ]);
        $changeRoom = JobScheduleRoom::where('job_schedule_id', $scenario['changeJob']->id)->first();
        DB::table('job_schedule_room_rentals')->insert([
            ['job_schedule_room_id' => $changeRoom->id, 'job_advice_room_id' => $scenario['newRoom']->id, 'is_primary' => true],
            ['job_schedule_room_id' => $changeRoom->id, 'job_advice_room_id' => $child->id, 'is_primary' => false],
        ]);

        $this->assertSame(1500000.0, ChangeRentalCompletionService::contractLineTotal($scenario['contractRental']));
        $this->assertSame([$scenario['newRoom']->id, $child->id], $this->service()->newRentalRows($scenario['newRoom']->fresh())->pluck('id')->all());

        $scenario['changeJob']->update(['status' => 'scheduled']);
        $this->assertCount(1, $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()), 'satu RV untuk rental lama, bukan per rental baru');

        $removeJob = JobSchedule::where('type', 'remove')->first();
        $removeRoom = JobAdviceRoom::find(JobScheduleRoom::where('job_schedule_id', $removeJob->id)->value('job_advice_room_id'));
        $this->assertSame(10, (int) $removeRoom->rental_product_id);
        $this->assertSame(1, (int) $removeRoom->quantity);

        $scenario['changeJob']->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $this->assertSame(10, (int) $scenario['contractRental']->fresh()->master_rental_id, 'menunggu RV');

        $removeJob->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($removeJob->fresh());

        $line = $scenario['contractRental']->fresh();
        $this->assertSame(4, (int) $line->master_rental_id);
        $this->assertNull($line->rental_alias);
        $this->assertSame(1000000.0, (float) $line->unit_price, 'harga dari JA, bukan harga master');
        $this->assertSame(1000000.0, (float) $line->total_price);

        $second = ContractRental::where('master_rental_id', 11)->first();
        $this->assertNotNull($second, 'rental kedua mendapat baris kontrak sendiri');
        $this->assertSame(500000.0, (float) $second->unit_price);
        $this->assertSame(1, (int) $second->qty_free);
        $this->assertSame(13, (int) $second->room_id);
        $this->assertSame($second->id, (int) $child->fresh()->contract_rental_id);
        $this->assertSame(1500000.0, (float) ContractRental::sum('total_price'), 'total kontrak tetap');

        $this->assertSame('cancelled', $scenario['pendingServiceJobs'][3]->fresh()->status);
        $this->assertSame([4 => 1, 11 => 1], $this->activeRentals($scenario['pendingServiceJobs'][4]), 'periode 4 membawa kedua rental baru');
        $this->assertNull($this->holds()->jobBlockReason($scenario['pendingServiceJobs'][4]->fresh()));

        $this->service()->handleCompletedJob($removeJob->fresh());
        $this->assertSame(2, ContractRental::count(), 'idempotent');
    }

    /**
     * Tim 4 Des 2026 (dijawab "Betul"): qty naik 1 → 2 dengan rental sama — RV menarik 1 unit
     * lama, CU memasang 2, baris kontrak jadi qty 2 dengan total tetap.
     */
    public function test_priced_quantity_increase_removes_the_old_unit_and_installs_the_new_quantity(): void
    {
        $scenario = $this->makeScenario();
        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'rental_product_id' => 10,
            'rental_name' => 'Rental07 - 1 x 1 Bulan',
            'quantity' => 2,
            'qty_free' => 0,
            'unit_price' => 750000,
        ]);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $this->assertCount(1, $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()));
        $removeJob = JobSchedule::where('type', 'remove')->first();
        $removeRoom = JobAdviceRoom::find(JobScheduleRoom::where('job_schedule_id', $removeJob->id)->value('job_advice_room_id'));
        $this->assertSame(10, (int) $removeRoom->rental_product_id);
        $this->assertSame(1, (int) $removeRoom->quantity, 'RV menarik 1 unit lama');

        $scenario['changeJob']->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $removeJob->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($removeJob->fresh());

        $line = $scenario['contractRental']->fresh();
        $this->assertSame(10, (int) $line->master_rental_id);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertSame(750000.0, (float) $line->unit_price);
        $this->assertSame(1500000.0, (float) $line->total_price);
        $this->assertSame(1, ContractRental::count());
        $this->assertSame([10 => 2], $this->activeRentals($scenario['pendingServiceJobs'][4]), 'periode 4 memakai qty 2');
    }

    public function test_priced_change_with_identical_rental_qty_and_price_raises_no_remove_job(): void
    {
        $scenario = $this->makeScenario();
        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'rental_product_id' => 10,
            'quantity' => 1,
            'qty_free' => 0,
            'unit_price' => 1500000,
        ]);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $this->assertSame([], $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()));
    }

    public function test_unchanged_quantity_and_rental_raises_no_remove_job(): void
    {
        $scenario = $this->makeScenario();
        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'rental_product_id' => 10,
            'quantity' => 1,
            'qty_free' => 0,
        ]);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $this->assertSame([], $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()));
        $this->assertNull($this->holds()->jobBlockReason($scenario['pendingServiceJobs'][3]->fresh()));
    }

    /**
     * Ruangan dengan 2 rental: yang satu diganti, yang satu ikut di JA tanpa diubah. Dulu baris
     * yang tidak diubah dipasangkan dengan "rental lain di ruangan ini" dan menimpanya.
     */
    public function test_untouched_rental_in_a_two_rental_room_is_never_paired_with_the_other_one(): void
    {
        $scenario = $this->makeScenario();
        DB::table('master_rentals')->insert(['id' => 11, 'rental_name' => 'Rental Baru', 'rental_type' => 'unit_refill', 'monthly_price' => 0]);

        // Rental kedua di ruangan yang sama (dibawa pivot job service yang sama).
        $secondLine = ContractRental::create([
            'contract_id' => 5, 'master_rental_id' => 4, 'room_id' => 13, 'quantity' => 1, 'unit_price' => 1000000, 'total_price' => 1000000,
        ]);
        $secondOldRoom = JobAdviceRoom::create([
            'job_advice_id' => $scenario['oldRoom']->job_advice_id,
            'contract_room_id' => 18,
            'contract_rental_id' => $secondLine->id,
            'rental_product_id' => 4,
            'room_name' => 'Ruang Test Ganti Rental',
            'rental_name' => 'Rental 1x 1bln',
            'quantity' => 1,
        ]);
        foreach ($scenario['pendingServiceJobs'] as $serviceJob) {
            DB::table('job_schedule_room_rentals')->insert([
                'job_schedule_room_id' => JobScheduleRoom::where('job_schedule_id', $serviceJob->id)->value('id'),
                'job_advice_room_id' => $secondOldRoom->id,
                'is_primary' => false,
            ]);
        }

        // JA: rental 10 → 11, rental 4 ikut tanpa diubah.
        $scenario['newRoom']->update([
            'contract_rental_id' => $scenario['contractRental']->id,
            'rental_product_id' => 11,
            'rental_name' => 'Rental Baru',
        ]);
        $untouched = JobAdviceRoom::create([
            'job_advice_id' => $scenario['changeAdvice']->id,
            'contract_room_id' => 18,
            'contract_rental_id' => $secondLine->id,
            'rental_product_id' => 4,
            'room_name' => 'Ruang Test Ganti Rental',
            'rental_name' => 'Rental 1x 1bln',
            'quantity' => 1,
        ]);
        DB::table('job_schedule_room_rentals')->insert([
            ['job_schedule_room_id' => JobScheduleRoom::where('job_schedule_id', $scenario['changeJob']->id)->value('id'), 'job_advice_room_id' => $scenario['newRoom']->id, 'is_primary' => true],
            ['job_schedule_room_id' => JobScheduleRoom::where('job_schedule_id', $scenario['changeJob']->id)->value('id'), 'job_advice_room_id' => $untouched->id, 'is_primary' => false],
        ]);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $created = $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh());
        $this->assertCount(1, $created, 'hanya rental yang berubah yang ditarik');
        $removeRoom = JobAdviceRoom::find(JobScheduleRoom::where('job_schedule_id', $created[0]->id)->value('job_advice_room_id'));
        $this->assertSame(10, (int) $removeRoom->rental_product_id);

        $scenario['changeJob']->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($scenario['changeJob']->fresh());
        $created[0]->update(['status' => 'done_job']);
        $this->service()->handleCompletedJob($created[0]->fresh());

        $this->assertSame(11, (int) $scenario['contractRental']->fresh()->master_rental_id);
        $this->assertSame(4, (int) $secondLine->fresh()->master_rental_id, 'rental yang tidak diubah tetap');

        // Periode 3 digantikan CU (kedua rental dikerjakan di kunjungan CU); periode 4: 11 + 4.
        $this->assertSame('cancelled', $scenario['pendingServiceJobs'][3]->fresh()->status);
        $this->assertSame([4 => 1, 11 => 1], $this->activeRentals($scenario['pendingServiceJobs'][4]));
    }

    public function test_hold_covers_other_jobs_of_the_room_but_not_the_change_jobs_themselves(): void
    {
        $scenario = $this->makeScenario();
        $scenario['changeJob']->update(['status' => 'scheduled']);
        $this->assertNull($this->holds()->jobBlockReason($scenario['pendingServiceJobs'][4]->fresh()), 'belum di-post: tidak hold');

        $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh());

        $holds = $this->holds();
        $this->assertStringContainsString('HOLD', (string) $holds->jobBlockReason($scenario['pendingServiceJobs'][4]->fresh()));
        $this->assertTrue($holds->jobHoldBadge($scenario['pendingServiceJobs'][4]->fresh())['all_rooms']);
        $this->assertNull($holds->jobBlockReason($scenario['changeJob']->fresh()), 'job Ganti Rental tetap jalan');
        $this->assertNull($holds->jobBlockReason(JobSchedule::where('type', 'remove')->first()), 'job Remove tetap jalan');
    }

    /** DR 29 Des 2026: Room View (baris JobScheduleRoom) error 500 selama ada hold aktif. */
    public function test_list_hold_badge_works_for_job_view_and_room_view_rows(): void
    {
        $scenario = $this->makeScenario();
        $scenario['changeJob']->update(['status' => 'scheduled']);
        $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh());
        $job = $scenario['pendingServiceJobs'][4]->fresh();
        $this->app->instance(ChangeRentalHoldService::class, $this->holds());

        $method = new \ReflectionMethod(\App\Http\Controllers\Operational\JobScheduleController::class, 'changeRentalHoldBadgesFor');
        $badges = fn ($rows) => $method->invoke(app(\App\Http\Controllers\Operational\JobScheduleController::class), collect($rows));

        $jobView = $badges([$job, $scenario['changeJob']->fresh()]);
        $this->assertSame([$job->id], array_keys($jobView));
        $this->assertTrue($jobView[$job->id]['all_rooms']);
        $this->assertSame($jobView, $badges(JobScheduleRoom::where('job_schedule_id', $job->id)->get()->all()));
    }

    public function test_change_unit_job_advice_gets_no_early_remove_job(): void
    {
        $scenario = $this->makeScenario();
        $scenario['changeAdvice']->update(['type' => 'Change Unit']);
        $scenario['changeJob']->update(['status' => 'scheduled']);

        $this->assertSame([], $this->service()->createRemoveJobsForNewChangeJob($scenario['changeJob']->fresh()));
        $this->assertSame(0, JobSchedule::where('type', 'remove')->count());
    }
}
