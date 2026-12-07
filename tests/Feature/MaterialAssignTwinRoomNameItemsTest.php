<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\MasterProduct;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 7 Des 2026: aroma/material spesifik per kontrak-gedung-lantai-jenis ruang-nama
 * ruang. Prod MDN-CSR/26-12/0013: dua ruangan "Lift P2" (UPPER GROUND & LANTAI 1) hanya
 * mendapat satu baris material, karena idempotensi Material Assign mencocokkan nama ruangan +
 * catatan saja. Catatan kini memuat RoomID sehingga tiap ruangan punya barisnya sendiri.
 */
class MaterialAssignTwinRoomNameItemsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('material_issue_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('material_issue_id')->nullable();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->foreignId('product_id')->nullable();
            $t->string('room_name')->nullable();
            $t->integer('quantity')->default(1);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function material(int $roomId): array
    {
        $product = new MasterProduct;
        $product->id = 386;

        return [
            'product' => $product,
            'room_name' => 'Lift P2',
            'notes' => 'Room: Lift P2, Rental: ADS C100 100ml 1 bln 1x, RentalDetailID: 386, RoomID: '.$roomId,
        ];
    }

    private function claim(array $material, array &$claimed): bool
    {
        $method = new \ReflectionMethod(JobScheduleController::class, 'claimExistingMaterialIssueItem');
        $method->setAccessible(true);
        $controller = (new \ReflectionClass(JobScheduleController::class))->newInstanceWithoutConstructor();

        return $method->invokeArgs($controller, [81, 5, $material, &$claimed]);
    }

    private function createItem(array $material): void
    {
        DB::table('material_issue_items')->insert([
            'material_issue_id' => 81, 'job_assign_schedule_id' => 5, 'product_id' => 386,
            'room_name' => $material['room_name'], 'notes' => $material['notes'],
        ]);
    }

    public function test_twin_named_rooms_on_different_floors_each_get_their_own_item(): void
    {
        $claimed = [];
        foreach ([26442, 25420] as $roomId) { // UPPER GROUND, LANTAI 1
            if (! $this->claim($this->material($roomId), $claimed)) {
                $this->createItem($this->material($roomId));
            }
        }

        $this->assertSame(2, DB::table('material_issue_items')->count());

        // Dijalankan ulang (Material Assign idempoten): tidak menambah baris.
        $claimed = [];
        $this->assertTrue($this->claim($this->material(26442), $claimed));
        $this->assertTrue($this->claim($this->material(25420), $claimed));
    }

    public function test_legacy_collapsed_item_is_reused_for_one_room_and_the_twin_gets_a_new_row(): void
    {
        // Baris lama (sebelum RoomID): satu baris untuk dua Lift P2.
        DB::table('material_issue_items')->insert([
            'material_issue_id' => 81, 'job_assign_schedule_id' => 5, 'product_id' => 386,
            'room_name' => 'Lift P2', 'notes' => 'Room: Lift P2, Rental: ADS C100 100ml 1 bln 1x, RentalDetailID: 386',
        ]);

        $claimed = [];
        $this->assertTrue($this->claim($this->material(26442), $claimed), 'Baris lama dipakai ruangan pertama');
        $this->assertFalse($this->claim($this->material(25420), $claimed), 'Ruangan kembar dibuatkan baris baru');
        $this->createItem($this->material(25420));

        $notes = DB::table('material_issue_items')->orderBy('id')->pluck('notes')->all();
        $this->assertSame([
            'Room: Lift P2, Rental: ADS C100 100ml 1 bln 1x, RentalDetailID: 386, RoomID: 26442',
            'Room: Lift P2, Rental: ADS C100 100ml 1 bln 1x, RentalDetailID: 386, RoomID: 25420',
        ], $notes);
    }
}
