<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\LostUnitReportController;
use App\Models\Contract;
use App\Models\MasterRoom;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Lost Unit Report - picker Room & Rental.
 *
 * Klien 6 Des 2026 (#29a): ruangan per kontrak diambil dari Unit On Wall aktif milik kontrak itu
 * (rantai renewal ikut); bila tidak pasti (ambigu) tidak ditampilkan. Kontrak tanpa Unit On Wall
 * aktif tidak menampilkan ruangan dan memberi pesan "Belum ada unit terpasang (Unit On Wall) di
 * kontrak ini." (Sebelumnya, cdd8321c, semua contract_rooms tampil karena kontrak Catalyst belum
 * punya Unit On Wall.)
 */
class LostUnitReportRoomPickerTest extends TestCase
{
    private const CUSTOMER = 99;

    private const TABLES = [
        'contract_rentals', 'contract_rooms', 'master_rooms', 'master_rentals', 'buildings', 'unit_on_walls',
        'job_advices', 'job_schedules', 'job_schedule_rooms', 'contracts', 'quotations',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('nama_gedung')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('building_id')->nullable();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_name')->nullable();
            $table->string('rental_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number')->nullable();
            $table->string('quotation_type')->nullable();
            $table->unsignedBigInteger('existing_contract_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('quotation_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id');
            $table->unsignedBigInteger('room_id')->nullable();
            $table->timestamps();
        });
        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('rental_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_advice_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_schedule_id');
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('buildings')->insert(['id' => 1, 'nama_gedung' => 'Gedung A']);
        DB::table('master_rooms')->insert([
            ['id' => 10, 'building_id' => 1, 'room_name' => 'LOBBY', 'deleted_at' => null],
            ['id' => 11, 'building_id' => 1, 'room_name' => 'TOILET', 'deleted_at' => null],
            ['id' => 12, 'building_id' => 1, 'room_name' => 'GUDANG', 'deleted_at' => now()],
            ['id' => 13, 'building_id' => 1, 'room_name' => 'PANTRY', 'deleted_at' => null],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 100, 'rental_name' => 'Diffuser A'],
            ['id' => 101, 'rental_name' => 'Diffuser B'],
        ]);
        DB::table('contracts')->insert([
            ['id' => 5, 'contract_number' => 'MARS-CA/26-11/0001', 'customer_id' => self::CUSTOMER],
            ['id' => 6, 'contract_number' => 'MARS-CA/26-11/0002', 'customer_id' => self::CUSTOMER],
        ]);
        DB::table('contract_rooms')->insert([
            ['contract_id' => 5, 'room_id' => 10],
            ['contract_id' => 5, 'room_id' => 11],
            ['contract_id' => 5, 'room_id' => 11],
            ['contract_id' => 5, 'room_id' => 12],
            ['contract_id' => 6, 'room_id' => 10],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function contract(int $id): Contract
    {
        return Contract::findOrFail($id);
    }

    private function unit(int $roomId, ?int $contractId, int $rentalId = 100, string $status = 'active', int $customerId = self::CUSTOMER): void
    {
        DB::table('unit_on_walls')->insert([
            'room_id' => $roomId, 'contract_id' => $contractId, 'rental_id' => $rentalId,
            'status' => $status, 'customer_id' => $customerId,
        ]);
    }

    private function rooms(int $contractId): array
    {
        return (new LostUnitReportController)->getRoomsByContract($this->contract($contractId))->getData(true);
    }

    private function rentals(int $contractId, int $roomId): array
    {
        return (new LostUnitReportController)
            ->getRentalsByRoom($this->contract($contractId), MasterRoom::findOrFail($roomId))
            ->getData(true);
    }

    public function test_contract_without_active_unit_on_wall_shows_no_rooms_with_message(): void
    {
        $this->unit(11, 5, 100, 'removed');

        $payload = $this->rooms(5);

        $this->assertSame('success', $payload['status']);
        $this->assertSame([], $payload['data'], 'contract_rooms saja tidak cukup lagi');
        $this->assertSame('Belum ada unit terpasang (Unit On Wall) di kontrak ini.', $payload['message']);
    }

    public function test_rooms_come_from_active_units_of_this_contract_only(): void
    {
        $this->unit(11, 5);
        $this->unit(11, 5, 101);                     // dua unit di ruangan sama -> satu baris
        $this->unit(10, 5, 100, 'removed');          // sudah dicopot
        $this->unit(10, 6);                          // unit kontrak lain (customer sama)
        $this->unit(13, 5, 100, 'active', 77);       // customer lain (mis. sesudah switching)
        $this->unit(12, 5);                          // master room terhapus

        $payload = $this->rooms(5);

        $this->assertSame([11], array_column($payload['data'], 'id'));
        $this->assertSame('TOILET (Gedung A)', $payload['data'][0]['name']);
        $this->assertNull($payload['message']);
        $this->assertSame([10], array_column($this->rooms(6)['data'], 'id'));
    }

    public function test_units_of_renewal_predecessor_belong_to_the_renewal_contract(): void
    {
        DB::table('quotations')->insert(['id' => 70, 'quotation_type' => 'renewal', 'existing_contract_id' => 5]);
        DB::table('contracts')->insert(['id' => 7, 'contract_number' => 'MARS-CA/26-12/0001', 'customer_id' => self::CUSTOMER, 'quotation_id' => 70]);
        $this->unit(11, 5);

        $this->assertSame([11], array_column($this->rooms(7)['data'], 'id'), 'Unit kontrak lama tetap milik kontrak renewal');
        $this->assertSame([], $this->rooms(6)['data'], 'Kontrak lain tidak mewarisi unit itu');
    }

    public function test_unit_without_contract_is_used_only_when_not_ambiguous(): void
    {
        // TOILET hanya tercatat di kontrak 5: unit tanpa contract_id pasti milik kontrak 5.
        $this->unit(11, null);
        // LOBBY tercatat di kontrak 5 dan 6 (customer sama): unit tanpa contract_id ambigu.
        $this->unit(10, null);

        $this->assertSame([11], array_column($this->rooms(5)['data'], 'id'));
        $this->assertSame([], $this->rooms(6)['data']);
    }

    public function test_rental_picker_lists_rentals_of_active_units_in_the_room(): void
    {
        $this->unit(11, 5, 101);
        $this->unit(11, 5, 100);
        $this->unit(11, 5, 100);
        $this->unit(10, 5, 100, 'removed');

        $toilet = $this->rentals(5, 11);
        $this->assertEqualsCanonicalizing([100, 101], array_column($toilet['data'], 'id'));
        $this->assertCount(2, $toilet['data']);

        $lobby = $this->rentals(5, 10);
        $this->assertSame([], $lobby['data']);
        $this->assertNotEmpty($lobby['message']);
    }

    public function test_store_refuses_room_or_rental_without_active_unit(): void
    {
        $this->unit(11, 5, 100);

        $response = (new LostUnitReportController)->store($this->storeRequest([['room_id' => 10, 'master_rental_id' => 100]]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Unit On Wall', $response->getData(true)['message']);

        $response = (new LostUnitReportController)->store($this->storeRequest([['room_id' => 11, 'master_rental_id' => 101]]));
        $this->assertSame(422, $response->getStatusCode());
    }

    private function storeRequest(array $items): Request
    {
        $request = Request::create('/marketing/lost-unit-reports', 'POST', [
            'contract_id' => 5,
            'remark' => 'Unit hilang',
            'items' => $items,
        ]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function removeJob(int $id, int $contractId, int $roomId, string $status): void
    {
        DB::table('job_advices')->insertOrIgnore(['id' => $contractId, 'contract_id' => $contractId]);
        DB::table('job_schedules')->insert(['id' => $id, 'job_advice_id' => $contractId, 'type' => 'remove', 'status' => $status]);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $id, 'room_id' => $roomId]);
    }

    /**
     * Tim 3 Des 2026 (MARS-CA/26-11/0001): kontrak 5 ruangan dengan 1 job Remove yang belum
     * dikerjakan hilang dari daftar kontrak Lost Unit. Hanya Remove yang SELESAI yang menyaring;
     * kontrak hilang hanya bila semua ruangannya sudah di-Remove.
     */
    public function test_only_finished_remove_jobs_hide_contracts(): void
    {
        $controller = new LostUnitReportController;
        $filter = new \ReflectionMethod($controller, 'withoutFullyRemovedContracts');
        $contracts = fn () => collect([$this->contract(5), $this->contract(6)]);

        $this->removeJob(1, 5, 11, 'new_job');
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all());

        DB::table('job_schedules')->where('id', 1)->update(['status' => 'done_job']);
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all());

        $this->removeJob(2, 6, 10, 'done_job');
        $this->assertSame([5], $filter->invoke($controller, $contracts())->pluck('id')->all());
    }

    /**
     * Tim 6 Des 2026 (MARS-CA/26-11/0001, ruangan 46191): RV hasil JA Change Rental bukan
     * pencabutan ruangan, jadi kontraknya tetap tampil. Remove biasa tetap menyaring.
     */
    public function test_remove_job_of_change_rental_ja_does_not_hide_contract(): void
    {
        $controller = new LostUnitReportController;
        $filter = new \ReflectionMethod($controller, 'withoutFullyRemovedContracts');
        $contracts = fn () => collect([$this->contract(5), $this->contract(6)]);

        DB::table('job_advices')->insert([
            ['id' => 50, 'contract_id' => 5, 'type' => 'change_rental'],
            ['id' => 60, 'contract_id' => 6, 'type' => 'Change Rental'],
        ]);
        DB::table('job_schedules')->insert([
            ['id' => 501, 'job_advice_id' => 50, 'type' => 'remove', 'status' => 'done_job'],
            ['id' => 601, 'job_advice_id' => 60, 'type' => 'remove', 'status' => 'done_job'],
        ]);
        DB::table('job_schedule_rooms')->insert([
            ['job_schedule_id' => 501, 'room_id' => 11],
            ['job_schedule_id' => 601, 'room_id' => 10],
        ]);

        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all(),
            'Kontrak yang ruangannya hanya kena RV Change Rental tetap tampil');

        DB::table('job_advices')->insert(['id' => 61, 'contract_id' => 6, 'type' => 'remove']);
        DB::table('job_schedules')->insert(['id' => 602, 'job_advice_id' => 61, 'type' => 'remove', 'status' => 'done_job']);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => 602, 'room_id' => 10]);

        $this->assertSame([5], $filter->invoke($controller, $contracts())->pluck('id')->all());
    }
}
