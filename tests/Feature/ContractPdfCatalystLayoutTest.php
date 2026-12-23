<?php

namespace Tests\Feature;

use App\Models\Building;
use App\Models\Contract;
use App\Models\ContractRental;
use App\Models\ContractRoom;
use App\Models\Customer;
use App\Models\Finance\BillingGroup;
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
        // Catatan klien #6 (Des 2026): Room dulu, baru rental (seragam dengan SQ).
        $this->assertStringContainsString('GROUND, LOBBY - LOBBY ADS&nbsp;&nbsp;&nbsp;&nbsp;ADS 303 12 SVC / YR PCKG + ADS 005S 12 SVC / YR PCKG 924,000', $text);
        $this->assertStringContainsString('GROUND, TOILET - MALE TOILET&nbsp;&nbsp;&nbsp;&nbsp;ADS 105 12 SVC / YR PCKG 225,750', $text);

        // Tanpa billing group: satu blok cadangan dengan identitas customer.
        // Habitat 8 Des 2026: Billing To = alamat penagihan, Alamat Pajak, gedung + alamat satu baris.
        $this->assertStringContainsString('Billing To : Jl. Braga No.10, Braga NPWP : - Alamat Pajak : - De Braga Hotel - Jl. Braga No.10 1,711,500', $text);
    }

    public function test_room_basis_prints_room_then_alias_on_room_page(): void
    {
        $contract = $this->contract();
        $contract->price_basis = 'room';
        $contract->contractRentals->each(function ($rental) {
            $rental->rental_alias = 'Alias '.$rental->room_id;
            $rental->masterRental->rental_code = 'CODE'.$rental->room_id;
        });
        $contract->contractRentals->firstWhere('room_id', 22)->rental_alias = null;
        // Alias kontrak = kode rental (import Catalyst): pakai alias master.
        $contract->contractRentals->firstWhere('room_id', 12)->rental_alias = 'CODE12';
        $contract->contractRentals->firstWhere('room_id', 12)->masterRental->alias = 'Master Alias 12';

        $text = preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));

        $this->assertStringContainsString('GROUND, LOBBY - LOBBY ADS&nbsp;&nbsp;&nbsp;&nbsp;Alias 11 924,000', $text);
        $this->assertStringContainsString('GROUND, TOILET - FEMALE TOILET&nbsp;&nbsp;&nbsp;&nbsp;Alias 21 225,750', $text);
        $this->assertStringContainsString('GROUND, MEETING ROOM - MEETING ROOM&nbsp;&nbsp;&nbsp;&nbsp;Master Alias 12 561,750', $text);
        $this->assertStringNotContainsString('ADS 303 12 SVC / YR PCKG', $text);
        // Alias kosong: printLabel jatuh ke nama rental asli (perilaku 3 Des dipertahankan).
        $this->assertStringContainsString('GROUND, TOILET - MALE TOILET&nbsp;&nbsp;&nbsp;&nbsp;ADS 105 12 SVC / YR PCKG 225,750', $text);

        $contract->price_basis = 'rental';
        $text = preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));
        $this->assertStringContainsString('GROUND, LOBBY - LOBBY ADS&nbsp;&nbsp;&nbsp;&nbsp;ADS 303 12 SVC / YR PCKG + ADS 005S 12 SVC / YR PCKG 924,000', $text);
        $this->assertStringNotContainsString('Alias 11', $text);
    }

    /**
     * Catatan klien #19 (Des 2026): halaman 1 per Billing Group — nama, NPWP dan Alamat
     * Penagihan milik billing group (bukan customer), lalu gedung anggotanya beserta total.
     * Gedung yang tak masuk billing group mana pun tetap tercetak di blok cadangan customer.
     */
    public function test_page_one_groups_buildings_per_billing_group_with_its_own_npwp_and_address(): void
    {
        $contract = $this->contract();
        $contract->customer->npwp = '01.111.111.1-111.000';

        $braga = $contract->contractRooms->first()->room->building;
        $wika = $contract->contractRooms->last()->room->building;
        $kantor = (new Building)->forceFill(['id' => 3, 'nama_gedung' => 'Kantor Pusat WIKA', 'alamat_1' => 'Jl. MT Haryono']);
        $orphan = (new ContractRoom)->forceFill(['room_id' => 31]);
        $orphan->setRelation('room', $this->room(31, 'RESEPSIONIS', 'Lobby', $kantor));
        $contract->setRelation('contractRooms', $contract->contractRooms->push($orphan));
        $orphanRental = (new ContractRental)->forceFill(['room_id' => 31, 'quantity' => 1, 'unit_price' => 100000, 'total_price' => 100000]);
        $orphanRental->setRelation('masterRental', (new MasterRental)->forceFill(['rental_name' => 'ADS 100 12 SVC / YR PCKG']));
        $contract->setRelation('contractRentals', $contract->contractRentals->push($orphanRental));

        $groupHotel = (new BillingGroup)->forceFill([
            'id' => 7,
            'billing_group_name' => 'ADS-BIL-11/0007',
            'npwp' => '02.222.222.2-222.000',
            'npwp_name' => 'PT WIKA Hotel Braga',
            'pic_address' => 'Jl. Braga No.99 (Finance)',
        ]);
        $groupHotel->setRelation('buildings', collect([$braga]));
        $groupWika = (new BillingGroup)->forceFill([
            'id' => 8,
            'billing_group_name' => 'ADS-BIL-11/0008',
            'tax_type' => 'NIK,NPWP',
            'tax_number' => '3171000000000001,03.333.333.3-333.000',
            'pic_address' => null,
        ]);
        $groupWika->setRelation('buildings', collect([$wika]));
        $contract->setRelation('billingGroups', collect([$groupWika, $groupHotel]));

        $text = preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));

        $this->assertStringContainsString(
            'Billing To : Jl. Braga No.99 (Finance) NPWP : 02.222.222.2-222.000 Alamat Pajak : - De Braga Hotel - Jl. Braga No.10 1,711,500',
            $text
        );
        // NPWP dari tax_type/tax_number; alamat penagihan kosong -> alamat customer.
        $this->assertStringContainsString(
            'Billing To : Jl. Braga No.10, Braga NPWP : 03.333.333.3-333.000 Alamat Pajak : - Wijaya Karya Bangunan Gedung - De Braga Hotel - Jl. Braga No.10, Braga 451,500',
            $text
        );
        // Gedung tanpa billing group: blok cadangan dengan NPWP & alamat customer.
        $this->assertStringContainsString(
            'Billing To : Jl. Braga No.10, Braga NPWP : 01.111.111.1-111.000 Alamat Pajak : - Kantor Pusat WIKA - Jl. MT Haryono 100,000',
            $text
        );
        // Urutan blok mengikuti id billing group; NPWP customer tak dipakai untuk blok BG.
        $this->assertLessThan(strpos($text, '03.333.333.3-333.000'), strpos($text, '02.222.222.2-222.000'));
        $this->assertStringNotContainsString('ADS-BIL-11/0007', $text);
        $this->assertSame(1, substr_count($text, '01.111.111.1-111.000'));
        $this->assertMatchesRegularExpression('/TOTAL \/ TOP :\S*\s*2,263,000/', $text);
    }

    public function test_single_billing_group_without_building_pivot_covers_all_buildings(): void
    {
        $contract = $this->contract();
        $group = (new BillingGroup)->forceFill(['id' => 9, 'billing_group_name' => 'ADS-BIL-11/0009', 'npwp' => '04.444.444.4-444.000', 'pic_address' => 'Jl. Tagihan 1']);
        $group->setRelation('buildings', collect());
        $contract->setRelation('billingGroups', collect([$group]));

        $text = preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));

        $this->assertSame(1, substr_count($text, 'Billing To :'));
        $this->assertStringContainsString('Billing To : Jl. Tagihan 1 NPWP : 04.444.444.4-444.000 Alamat Pajak : - De Braga Hotel', $text);
        $this->assertStringContainsString('Jl. Braga No.10, Braga 451,500', $text);
    }

    public function test_tax_label_follows_billing_group_tax_type_and_prints_tax_address(): void
    {
        $contract = $this->contract();
        $group = (new BillingGroup)->forceFill([
            'id' => 10, 'billing_group_name' => 'ADS-BIL-12/0515', 'tax_type' => 'KTP', 'tax_number' => '3171000000000009',
            'pic_address' => 'JL. NUSA DUA SELATAN', 'npwp_address' => 'Jl. Pajak 5',
        ]);
        $group->setRelation('buildings', collect());
        $contract->setRelation('billingGroups', collect([$group]));

        $text = preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));

        $this->assertStringContainsString('Billing To : JL. NUSA DUA SELATAN KTP : 3171000000000009 Alamat Pajak : Jl. Pajak 5', $text);
    }

    /** Pak Hengky 23 Des 2026 (JKT-CA/26-12/0085): bank selain VA default = VA dan rekening terpilih. */
    public function test_payment_to_prints_va_and_selected_non_va_account(): void
    {
        Schema::dropIfExists('banks');
        Schema::create('banks', function (Blueprint $t) {
            $t->id();
            $t->string('bank_name')->nullable();
            $t->string('name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::dropIfExists('bank_payments');
        Schema::create('bank_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bank_id')->nullable();
            $t->string('payment_type_name')->nullable();
            $t->string('account_number')->nullable();
            $t->string('branch_name')->nullable();
            $t->string('address')->nullable();
            $t->boolean('is_default_va')->default(false);
            $t->boolean('is_active')->default(true);
            $t->softDeletes();
            $t->timestamps();
        });
        \DB::table('bank_payments')->insert([
            ['payment_type_name' => 'BANK MANDIRI 1650055801899', 'account_number' => '165-00-5580189-9', 'branch_name' => 'KCP PERJUANGAN', 'address' => 'Gedung The Vida', 'is_default_va' => 0],
            ['payment_type_name' => 'BCA VA 3727777116', 'account_number' => '372.7777.116', 'branch_name' => 'KCP KEDOYA', 'address' => 'Ruko Kedoya', 'is_default_va' => 1],
        ]);

        $print = function (string $selected, string $bankName) {
            $contract = $this->contract();
            $contract->forceFill(['virtual_account' => '00007303869']);
            $group = (new BillingGroup)->forceFill(['id' => 11, 'bank_name' => $bankName, 'virtual_account_number' => $selected]);
            $group->setRelation('buildings', collect());
            $contract->setRelation('billingGroups', collect([$group]));

            return preg_replace('/\s+/', ' ', strip_tags(view('marketing.contracts.pdf', ['contract' => $contract])->render()));
        };

        $this->assertStringContainsString(
            'Virtual Account Bank : 00007303869 BANK MANDIRI 1650055801899 KCP PERJUANGAN 165-00-5580189-9 Gedung The Vida',
            $print('Bank Mandiri - PT PINK SERVICES INDONESIA (165-00-5580189-9)', 'Bank Mandiri')
        );

        $text = $print('Bank BCA - PT PINK SERVICES INDONESIA (372.7777.116)', 'Bank BCA');
        $this->assertStringContainsString('Virtual Account Bank BCA : 00007303869', $text);
        $this->assertStringNotContainsString('372.7777.116', $text);
    }

    public function test_legacy_virtual_account_gets_bank_prefix(): void
    {
        $bank = (new \App\Models\BankPayment)->forceFill(['bank_va_number' => '00007', 'length' => 11]);
        $account = (new \App\Models\CompanyVirtualAccount)->forceFill(['account_number' => '003690']);
        $account->setRelation('bankPayment', $bank);
        $this->assertSame('00007003690', $account->full_account_number);

        $account->account_number = '00007003691';
        $this->assertSame('00007003691', $account->full_account_number);
    }
}
