<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\LostUnitReportController;
use App\Models\Contract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Demo 3 Des 2026: Lost Unit Report — setelah pilih kontrak, Room (dan akibatnya Rental) tidak
 * muncul. Room dulu disyaratkan punya Unit On Wall aktif, padahal kontrak migrasi Catalyst tidak
 * punya Unit On Wall sama sekali (prod: 6 baris untuk 3.197 kontrak di dropdown).
 */
class LostUnitReportRoomPickerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['contract_rentals', 'contract_rooms', 'master_rooms', 'buildings', 'unit_on_walls', 'job_advices', 'job_schedules', 'job_schedule_rooms'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('building_name')->nullable();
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
            $table->string('status')->nullable();
            $table->timestamps();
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

        DB::table('buildings')->insert(['id' => 1, 'building_name' => 'Gedung A']);
        DB::table('master_rooms')->insert([
            ['id' => 10, 'building_id' => 1, 'room_name' => 'LOBBY', 'deleted_at' => null],
            ['id' => 11, 'building_id' => 1, 'room_name' => 'TOILET', 'deleted_at' => null],
            ['id' => 12, 'building_id' => 1, 'room_name' => 'GUDANG', 'deleted_at' => now()],
        ]);
        DB::table('contract_rooms')->insert([
            ['contract_id' => 5, 'room_id' => 10],
            ['contract_id' => 5, 'room_id' => 11],
            ['contract_id' => 5, 'room_id' => 11],
            ['contract_id' => 5, 'room_id' => 12],
            ['contract_id' => 6, 'room_id' => 10],
        ]);
    }

    public function test_rooms_of_contract_without_unit_on_wall_are_listed(): void
    {
        $contract = new Contract;
        $contract->id = 5;
        $contract->customer_id = 99;

        $response = (new LostUnitReportController)->getRoomsByContract($contract);
        $payload = $response->getData(true);

        $this->assertSame('success', $payload['status']);
        $this->assertSame([10, 11], array_column($payload['data'], 'id'),
            'Ruangan kontrak tampil walau tanpa Unit On Wall; duplikat & ruangan terhapus dibuang');
        $this->assertStringStartsWith('LOBBY', $payload['data'][0]['name']);
    }

    private function contract(int $id): Contract
    {
        $contract = new Contract;
        $contract->id = $id;
        $contract->exists = true;

        return $contract;
    }

    private function removeJob(int $id, int $contractId, int $roomId, string $status): void
    {
        DB::table('job_advices')->insertOrIgnore(['id' => $contractId, 'contract_id' => $contractId]);
        DB::table('job_schedules')->insert(['id' => $id, 'job_advice_id' => $contractId, 'type' => 'remove', 'status' => $status]);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $id, 'room_id' => $roomId]);
    }

    /**
     * Tim 3 Des 2026 (MARS-CA/26-11/0001): kontrak 5 ruangan dengan 1 job Remove yang belum
     * dikerjakan hilang dari daftar kontrak Lost Unit. Hanya Remove yang SELESAI yang menyaring,
     * per ruangan; kontrak hilang hanya bila semua ruangannya sudah di-Remove.
     */
    public function test_only_finished_remove_jobs_hide_rooms_and_contracts(): void
    {
        $controller = new LostUnitReportController;
        $filter = new \ReflectionMethod($controller, 'withoutFullyRemovedContracts');
        $contracts = fn () => collect([$this->contract(5), $this->contract(6)]);

        // Remove belum dikerjakan: kontrak & ruangan tetap ada.
        $this->removeJob(1, 5, 11, 'new_job');
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all());
        $this->assertSame([10, 11], array_column($controller->getRoomsByContract($this->contract(5))->getData(true)['data'], 'id'));

        // Remove TOILET selesai: TOILET hilang dari pilihan ruangan, kontrak tetap ada (LOBBY).
        DB::table('job_schedules')->where('id', 1)->update(['status' => 'done_job']);
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all());
        $this->assertSame([10], array_column($controller->getRoomsByContract($this->contract(5))->getData(true)['data'], 'id'));

        // Semua ruangan kontrak 6 sudah di-Remove: kontrak 6 tidak tampil.
        $this->removeJob(2, 6, 10, 'done_job');
        $this->assertSame([5], $filter->invoke($controller, $contracts())->pluck('id')->all());
    }

    /**
     * Tim 6 Des 2026 (prod MARS-CA/26-11/0001, ruangan 46191): JA Change Rental membuat job RV
     * (type remove) untuk menarik unit lama, lalu unit baru dipasang di ruangan yang sama
     * (Unit On Wall dari MARS-EXT/26-11/0001). RV itu bukan pencabutan ruangan: ruangan & kontrak
     * harus tetap bisa dipilih di Lost Unit Report. Remove biasa tetap menyaring.
     */
    public function test_remove_job_of_change_rental_ja_does_not_hide_room_or_contract(): void
    {
        $controller = new LostUnitReportController;
        $filter = new \ReflectionMethod($controller, 'withoutFullyRemovedContracts');
        $contracts = fn () => collect([$this->contract(5), $this->contract(6)]);
        $roomIds = fn (int $contractId) => array_column($controller->getRoomsByContract($this->contract($contractId))->getData(true)['data'], 'id');

        // RV hasil JA Change Rental selesai di TOILET (kontrak 5) dan di satu-satunya ruangan kontrak 6.
        // Tipe JA ditulis dalam variasi yang beredar di data ('change_rental' / 'Change Rental').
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

        $this->assertSame([10, 11], $roomIds(5), 'RV Change Rental tidak menyembunyikan ruangan');
        $this->assertSame([10], $roomIds(6));
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all(),
            'Kontrak yang ruangannya hanya kena RV Change Rental tetap tampil');

        // Remove biasa (JA remove, type JA null/remove) di TOILET tetap menyembunyikan ruangan itu.
        DB::table('job_advices')->insert(['id' => 51, 'contract_id' => 5, 'type' => 'remove']);
        DB::table('job_schedules')->insert(['id' => 502, 'job_advice_id' => 51, 'type' => 'remove', 'status' => 'done_job']);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => 502, 'room_id' => 11]);

        $this->assertSame([10], $roomIds(5));
        $this->assertSame([5, 6], $filter->invoke($controller, $contracts())->pluck('id')->all());
    }
}
