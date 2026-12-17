<?php

namespace Tests\Feature;

use App\Models\Finance\BillingGroup;
use App\Services\DocumentNumberService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DR 17 Des 2026 14.31: kode cabang nomor invoice ikut Billing Group / alamat penagihan (sama
 * dengan Catalyst), bukan cabang gedung pemasangan.
 */
class InvoiceNumberBillingBranchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('branches', function (Blueprint $t) {
            $t->id(); $t->string('code'); $t->string('name')->nullable(); $t->boolean('is_active')->default(true);
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('buildings', function (Blueprint $t) {
            $t->id(); $t->string('address')->nullable(); $t->foreignId('branch_id')->nullable();
            foreach (['subdistrict_id', 'district_id', 'city_id', 'province_id'] as $c) { $t->foreignId($c)->nullable(); }
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('operational_areas', function (Blueprint $t) {
            $t->id(); $t->foreignId('branch_id');
            foreach (['subdistrict_id', 'district_id', 'city_id', 'province_id'] as $c) { $t->foreignId($c)->nullable(); }
            $t->boolean('is_active')->default(true); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) { $t->id(); $t->string('contract_number'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('billing_groups', function (Blueprint $t) {
            $t->id(); $t->string('billing_group_name')->nullable(); $t->foreignId('contract_id')->nullable();
            $t->foreignId('branch_id')->nullable(); $t->text('pic_address')->nullable();
            foreach (['subdistrict_id', 'district_id', 'city_id', 'province_id'] as $c) { $t->foreignId($c)->nullable(); }
            $t->string('postal_code')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('billing_group_buildings', function (Blueprint $t) {
            $t->id(); $t->foreignId('billing_group_id'); $t->foreignId('building_id'); $t->decimal('billing_amount', 15, 2)->nullable();
            $t->text('notes')->nullable(); $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable(); $t->foreignId('updated_by')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('invoices', function (Blueprint $t) { $t->id(); $t->string('invoice_number')->nullable(); $t->timestamps(); $t->softDeletes(); });

        foreach ([1 => 'JKT', 2 => 'MDN', 3 => 'SBY', 4 => 'BDG', 5 => 'DIY'] as $id => $code) {
            DB::table('branches')->insert(['id' => $id, 'code' => $code]);
        }
        // Bogor (kota 50) secara provinsi ikut Bandung, tapi area operasionalnya Jakarta.
        DB::table('operational_areas')->insert([
            ['branch_id' => 1, 'city_id' => 50, 'province_id' => 9], ['branch_id' => 2, 'city_id' => 60, 'province_id' => 8],
            ['branch_id' => 3, 'city_id' => 70, 'province_id' => 7],
        ]);
        DB::table('buildings')->insert([
            ['id' => 1, 'address' => 'Jl. Pajajaran 219', 'city_id' => 50], ['id' => 2, 'address' => 'Jl. Gatot Subroto Medan', 'city_id' => 60],
            ['id' => 3, 'address' => 'Jl. Darmo', 'city_id' => 70], ['id' => 4, 'address' => '-', 'city_id' => 70],
        ]);
        DB::table('contracts')->insert([['id' => 1, 'contract_number' => 'JKT-CA/26-12/0001'], ['id' => 2, 'contract_number' => 'ADS-AG/26-08/0001']]);
    }

    private function number(?string $address, array $buildings, int $contractId = 1, ?int $branchId = null): string
    {
        $group = BillingGroup::withoutEvents(fn () => BillingGroup::create(['contract_id' => $contractId, 'pic_address' => $address, 'branch_id' => $branchId]));
        foreach ($buildings as $id) {
            DB::table('billing_group_buildings')->insert(['billing_group_id' => $group->id, 'building_id' => $id]);
        }

        return explode('/', app(DocumentNumberService::class)->generateInvoiceNumber($group->fresh(), $contractId))[0];
    }

    public function test_cross_branch_contract_billed_to_one_address_follows_the_contract_branch(): void
    {
        // Contoh 1 DR: pemasangan MDN & SBY, alamat penagihan kantor pusat Jakarta.
        $this->assertSame('JKT-INV', $this->number('Jl. Sudirman Kav 86, Jakarta', [2, 3]));
        $this->assertSame('JKT-INV', $this->number('Jl. Sudirman Kav 86, Jakarta', [2, 3], 2), 'ADS = Jakarta');
        $this->assertSame('JKT-INV', $this->number(null, [2]));
        $this->assertSame('JKT-INV', $this->number('Jl. Sudirman - Jakarta', [4]), 'alamat gedung "-" bukan alamat');
    }

    public function test_billing_group_per_branch_gets_its_own_branch_number(): void
    {
        // Contoh 2 DR: satu kontrak, Billing Group per cabang.
        $this->assertSame('MDN-INV', $this->number('Jl. Gatot Subroto Medan, Lt 2', [2]));
        $this->assertSame('SBY-INV', $this->number('jl. darmo', [3]));
        $this->assertSame('JKT-INV', $this->number('Jl. Pajajaran 219, Bogor', [1]), 'Bogor area Jakarta, bukan BDG');
    }

    public function test_stored_branch_wins(): void
    {
        $this->assertSame('DIY-INV', $this->number('Jl. Darmo', [3], 1, 5));

        DB::table('branches')->where('id', 5)->update(['is_active' => false]);
        $this->assertSame('SBY-INV', $this->number('Jl. Darmo', [3], 1, 5), 'cabang nonaktif dilewati');
    }

    public function test_region_of_the_billing_address_decides_the_branch_and_is_printed(): void
    {
        // Pak Hengky 17 Des 2026 15.14: wilayah alamat penagihan seperti master Building; branch ikut area operasional.
        foreach (['provinces', 'cities', 'districts', 'subdistricts'] as $table) {
            Schema::create($table, function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        }
        DB::table('provinces')->insert(['id' => 7, 'name' => 'JAWA TIMUR']);
        DB::table('cities')->insert(['id' => 70, 'name' => 'KOTA SURABAYA']);
        DB::table('subdistricts')->insert(['id' => 700, 'name' => 'SUCI']);

        $group = BillingGroup::withoutEvents(fn () => BillingGroup::create(['contract_id' => 1, 'pic_address' => 'Jl. Gatot Subroto Medan',
            'province_id' => 7, 'city_id' => 70, 'subdistrict_id' => 700, 'postal_code' => '61151']));
        DB::table('billing_group_buildings')->insert(['billing_group_id' => $group->id, 'building_id' => 2]);

        $this->assertSame('SBY', $group->fresh()->invoiceBranch()->code, 'wilayah mengalahkan kecocokan alamat gedung');
        $this->assertSame('Jl. Gatot Subroto Medan, SUCI, KOTA SURABAYA, JAWA TIMUR, 61151', $group->fresh()->billingAddressText());

        $group->update(['pic_address' => 'Jl. Darmo, Suci, Surabaya, Jawa Timur 61151']);
        $this->assertSame('Jl. Darmo, Suci, Surabaya, Jawa Timur 61151', $group->fresh()->billingAddressText(), 'tidak ditulis dua kali');

        $group->update(['pic_address' => 'Jl. Raya Surabaya 9']);
        $this->assertStringContainsString('Surabaya 9, SUCI, KOTA SURABAYA', $group->fresh()->billingAddressText(), 'nama jalan bukan kota');

        $group->update(['branch_id' => 5]);
        $this->assertSame('DIY', $group->fresh()->invoiceBranch()->code, 'branch yang dipilih manual menang');
    }

    public function test_invoice_list_date_filter_sends_the_picked_date(): void
    {
        // DR 17 Des 2026 14.12: toISOString() (UTC) memundurkan tanggal 1 hari tiap klik Apply.
        $source = file_get_contents(resource_path('views/finance/invoices/index.blade.php'));
        $this->assertStringNotContainsString('dateFrom.toISOString', $source);
        $this->assertStringContainsString("params.set('date_from', dateFromInput.value)", $source);
    }
}
