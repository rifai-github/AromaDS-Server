<?php

namespace Tests\Unit;

use App\Http\Controllers\Marketing\ContractRenewalController;
use Tests\TestCase;

/**
 * Pak Hengky 12 Des 2026: gabung kontrak di SQ Renewal - ruangan building-lantai-tipe-nama
 * sama persis jadi satu, semua rental pindah ke ruangan itu, rental sama tetap 2 baris.
 */
class RenewalMergeSameRoomTest extends TestCase
{
    private function room(int $contract, int $surveyDetail, int $master, string $name, int $contractRoom): array
    {
        return [
            'room_id' => $surveyDetail, 'survey_detail_id' => $surveyDetail, 'survey_id' => $contract * 10,
            'master_room_id' => $master, 'contract_room_id' => $contractRoom, 'building_id' => 7,
            'room_floor' => '1', 'room_type' => 'Indoor', 'room_name' => $name, 'specifications' => null,
            'source_contract_id' => $contract,
        ];
    }

    private function rental(int $contract, int $rentalId, int $price, int $master, string $name, int $contractRoom): array
    {
        return [
            'rental_id' => $rentalId, 'rental_price' => $price, 'room_id' => $master, 'survey_detail_id' => null,
            'survey_id' => $contract * 10, 'master_room_id' => $master, 'contract_room_id' => $contractRoom,
            'room_name' => $name, 'room_type' => 'Indoor', 'source_contract_id' => $contract,
            'source_contract_number' => "CT-{$contract}",
        ];
    }

    private function merge(array $sources): array
    {
        $method = new \ReflectionMethod(ContractRenewalController::class, 'mergeRenewalSources');
        $method->setAccessible(true);

        return $method->invoke(app(ContractRenewalController::class), collect($sources));
    }

    public function test_same_room_in_two_contracts_becomes_one_room_holding_every_rental(): void
    {
        $merged = $this->merge([
            ['rooms' => [$this->room(1, 101, 501, 'Office', 11), $this->room(1, 102, 502, 'Toilet', 12), $this->room(1, 103, 503, 'Toilet', 13)],
             'rentals' => [$this->rental(1, 1, 300, 501, 'Office', 11), $this->rental(1, 2, 700, 501, 'Office', 11)]],
            // Master room beda (survey lain), tapi building-lantai-tipe-nama sama persis.
            ['rooms' => [$this->room(2, 201, 601, 'office ', 21), $this->room(2, 202, 602, 'Toilet', 22), $this->room(2, 203, 603, 'Lobby', 23)],
             'rentals' => [$this->rental(2, 1, 400, 601, 'office ', 21), $this->rental(2, 3, 100, 601, 'office ', 21), $this->rental(2, 9, 50, 603, 'Lobby', 23)]],
        ]);

        // Topan 15 Des: kontrak terbaru (2) menang. Office sekali (survey kontrak 2), Toilet pertama
        // kontrak 1 menyatu ke Toilet kontrak 2, Toilet kedua kontrak 1 tetap terpisah, Lobby.
        $this->assertSame([201, 202, 203, 103], $merged['rooms']->pluck('survey_detail_id')->all());

        $office = $merged['rentals']->where('contract_room_id', 21);
        $this->assertCount(4, $office);
        $this->assertSame(1500, $office->sum('rental_price'));
        $this->assertSame(['CT-2', 'CT-2', 'CT-1', 'CT-1'], $office->pluck('source_contract_number')->values()->all());
        $this->assertTrue($office->where('source_contract_id', 1)->every(fn ($r) => $r['survey_id'] === 20 && $r['survey_detail_id'] === 201 && $r['master_room_id'] === 601));

        $this->assertSame(23, $merged['rentals']->firstWhere('rental_id', 9)['contract_room_id']);
    }

    public function test_same_room_on_another_floor_is_not_merged(): void
    {
        $other = $this->room(2, 201, 601, 'Office', 21);
        $other['room_floor'] = '2';

        $merged = $this->merge([
            ['rooms' => [$this->room(1, 101, 501, 'Office', 11)], 'rentals' => []],
            ['rooms' => [$other], 'rentals' => [$this->rental(2, 1, 400, 601, 'Office', 21)]],
        ]);

        $this->assertCount(2, $merged['rooms']);
        $this->assertSame(21, $merged['rentals']->first()['contract_room_id']);
    }

    /** Pak Hengky 28 Des 2026 (ADS-AG/26-01/0051): AHU 1 ada di beberapa lantai dan di gedung survey lain. */
    public function test_room_finds_its_own_survey_detail_across_floors_and_surveys(): void
    {
        $survey = function (int $id, int $building, array $details) {
            $survey = (new \App\Models\Survey)->forceFill(['id' => $id, 'building_id' => $building]);

            return $survey->setRelation('surveyDetails', collect($details)->map(
                fn ($d) => (new \App\Models\SurveyDetail)->forceFill(['id' => $d[0], 'room_id' => $d[1], 'room_name' => $d[2]])->setRelation('room', null)
            ));
        };
        $main = $survey(1, 7, [[11, 501, 'AHU 1'], [12, 502, 'AHU 1'], [13, null, 'Lobby']]);
        $other = $survey(2, 8, [[21, 601, 'AHU 1']]);
        $quotation = (new \App\Models\Quotation)->setRelation('survey', $main)
            ->setRelation('quotationSurveys', collect([(object) ['survey' => $main], (object) ['survey' => $other]]));
        $contract = (new \App\Models\Contract)->setRelation('quotation', $quotation)->setRelation('contractSurveys', collect());

        $method = new \ReflectionMethod(ContractRenewalController::class, 'renewalSurveyDetailForRoom');
        $method->setAccessible(true);
        $find = function (int $id, int $building, string $name) use ($method, $contract) {
            $room = (new \App\Models\MasterRoom)->forceFill(['id' => $id, 'building_id' => $building, 'room_name' => $name]);

            return $method->invoke(app(ContractRenewalController::class), $contract, $id, $room)?->id;
        };

        $this->assertSame([11, 12, 21], [$find(501, 7, 'AHU 1'), $find(502, 7, 'AHU 1'), $find(601, 8, 'AHU 1')]);
        $this->assertSame(13, $find(503, 7, 'Lobby'));
        $this->assertNull($find(602, 8, 'Lobby'));
    }
}
