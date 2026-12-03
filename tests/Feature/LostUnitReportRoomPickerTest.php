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

        foreach (['contract_rentals', 'contract_rooms', 'master_rooms', 'buildings', 'unit_on_walls'] as $table) {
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
}
