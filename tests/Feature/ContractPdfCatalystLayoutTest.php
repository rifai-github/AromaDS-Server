<?php

namespace Tests\Feature;

use App\Models\Building;
use App\Models\Contract;
use App\Models\ContractRental;
use App\Models\ContractRoom;
use App\Models\Customer;
use App\Models\MasterRental;
use App\Models\MasterRoom;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DR 30 Nov 2026 (BDG-AG/27-03/0001): print kontrak kurang 1 room karena hanya rental pertama
 * per ruangan yang dicetak (LOBBY ADS punya 2 rental). Format disamakan dengan print Catalyst:
 * halaman 1 total per gedung, halaman ruangan satu baris per ruangan (rental digabung),
 * TOTAL / TOP = tagihan per periode TOP.
 */
class ContractPdfCatalystLayoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('companies');
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('address')->nullable();
            $t->string('phone')->nullable();
            $t->string('website')->nullable();
            $t->text('footer_line_1')->nullable();
            $t->text('footer_line_2')->nullable();
            $t->text('footer_line_3')->nullable();
            $t->string('currency_code')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    private function room(int $id, string $name, string $type, Building $building): MasterRoom
    {
        $room = new MasterRoom;
        $room->forceFill(['id' => $id, 'room_name' => $name, 'room_type' => $type, 'room_floor' => 'GROUND']);
        $room->setRelation('building', $building);

        return $room;
    }

    private function contract(): Contract
    {
        $braga = (new Building)->forceFill(['id' => 1, 'nama_gedung' => 'De Braga Hotel', 'alamat_1' => 'Jl. Braga No.10']);
        $wika = (new Building)->forceFill(['id' => 2, 'nama_gedung' => 'Wijaya Karya Bangunan Gedung - De Braga Hotel', 'alamat_1' => 'Jl. Braga No.10, Braga']);

        $rooms = [
            [11, 'LOBBY ADS', 'Lobby', $braga],
            [12, 'MEETING ROOM', 'Meeting Room', $braga],
            [13, 'Room', 'Room', $braga],
            [14, 'Lobby', 'Lobby', $braga],
            [21, 'FEMALE TOILET', 'Toilet', $wika],
            [22, 'MALE TOILET', 'Toilet', $wika],
        ];
        $contractRooms = collect($rooms)->map(function ($r) {
            $contractRoom = (new ContractRoom)->forceFill(['room_id' => $r[0]]);
            $contractRoom->setRelation('room', $this->room($r[0], $r[1], $r[2], $r[3]));

            return $contractRoom;
        });

        $rentals = [
            [11, 'ADS 303 12 SVC / YR PCKG', 462000],
            [11, 'ADS 005S 12 SVC / YR PCKG', 462000],
            [12, 'ADS 100 12 SVC / YR PCKG', 561750],
            [13, 'ADS 108 12 SVC / YR PCKG', 225750],
            [14, 'Dispenser Hand Sanitizer 7200S--A', 0],
            [21, 'ADS 105 12 SVC / YR PCKG', 225750],
            [22, 'ADS 105 12 SVC / YR PCKG', 225750],
        ];
        $contractRentals = collect($rentals)->map(function ($r) {
            $rental = (new ContractRental)->forceFill(['room_id' => $r[0], 'quantity' => 1, 'unit_price' => $r[2], 'total_price' => $r[2]]);
            $rental->setRelation('masterRental', (new MasterRental)->forceFill(['rental_name' => $r[1]]));

            return $rental;
        });

        $contract = (new Contract)->forceFill([
            'contract_number' => 'BDG-AG/27-03/0001',
            'contract_date' => '2027-03-13',
            'contract_value' => 25956000,
        ]);
        $contract->setRelation('contractRooms', $contractRooms);
        $contract->setRelation('contractRentals', $contractRentals);
        $contract->setRelation('customer', (new Customer)->forceFill(['name' => 'PT. Wijaya Karya Bangunan Gedung', 'address' => 'Jl. Braga No.10, Braga']));
        foreach (['quotation', 'marketing', 'internalSigning', 'customerSigning1'] as $relation) {
            $contract->setRelation($relation, null);
        }

        return $contract;
    }

    public function test_contract_print_follows_catalyst_layout(): void
    {
        $html = view('marketing.contracts.pdf', ['contract' => $this->contract()])->render();
        $text = preg_replace('/\s+/', ' ', strip_tags($html));

        // Halaman 1: total per gedung + TOTAL / TOP per periode.
        $this->assertStringContainsString('Jl. Braga No.10 1,711,500', $text);
        $this->assertStringContainsString('Jl. Braga No.10, Braga 451,500', $text);
        $this->assertMatchesRegularExpression('/TOTAL \/ TOP :\S*\s*2,163,000/', $text);
        $this->assertStringContainsString('DUA JUTA SERATUS ENAM PULUH TIGA RIBU', $text);
        $this->assertStringNotContainsString('25,956,000', $text);

        // Halaman ruangan: satu baris per ruangan, rental satu ruangan digabung.
        $this->assertStringContainsString('ADS 303 12 SVC / YR PCKG + ADS 005S 12 SVC / YR PCKG', $text);
        $this->assertStringContainsString('GROUND, LOBBY - LOBBY ADS 924,000', $text);
        $this->assertStringContainsString('GROUND, TOILET - MALE TOILET 225,750', $text);
    }
}
