<?php

namespace Tests\Unit;

use App\Http\Controllers\Marketing\ContractWizardController;
use App\Models\Building;
use App\Models\MasterRental;
use App\Models\MasterRoom;
use App\Models\Quotation;
use App\Models\QuotationDetail;
use App\Models\SurveyDetail;
use ReflectionMethod;
use Tests\TestCase;

/** Pak Hengky 23 Des 2026: Step 2 Contract Wizard menampilkan rental per building, nama asli bukan alias. */
class ContractWizardRentalLinesTest extends TestCase
{
    public function test_rental_lines_are_grouped_by_building_with_the_real_rental_name(): void
    {
        $detail = function (int $buildingId, string $building, string $room, string $rental) {
            $masterRoom = (new MasterRoom)->forceFill(['room_name' => $room, 'room_floor' => 'LANTAI 1'])
                ->setRelation('building', (new Building)->forceFill(['id' => $buildingId, 'nama_gedung' => $building]));

            return (new QuotationDetail)->forceFill(['rental_alias' => 'Alias', 'quantity' => 2, 'qty_free' => 1, 'unit_price' => 300000])
                ->setRelation('room', (new SurveyDetail)->setRelation('room', $masterRoom))
                ->setRelation('masterRental', (new MasterRental)->forceFill(['rental_name' => $rental]));
        };
        $quotation = (new Quotation)->setRelation('quotationDetails', collect([
            $detail(2, 'Gedung B', 'Lobby', 'W300'),
            $detail(1, 'Gedung A', 'Toilet', 'W600'),
            $detail(2, 'Gedung B', 'Kantor', 'W200'),
        ]));

        $lines = collect((new ReflectionMethod(ContractWizardController::class, 'resolveQuotationRentalLines'))
            ->invoke(app(ContractWizardController::class), $quotation));

        $this->assertSame([[1, 'W600'], [2, 'W200'], [2, 'W300']], $lines->map(fn ($l) => [$l['building_id'], $l['rental']])->all());
        $this->assertSame([2, 1, 300000.0, 'Toilet'], [$lines[0]['quantity'], $lines[0]['qty_free'], $lines[0]['unit_price'], $lines[0]['room']]);
    }
}
