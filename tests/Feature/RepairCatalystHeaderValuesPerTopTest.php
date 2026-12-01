<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 1 Des 2026: Sub Total / Total Penawaran SQ dan Contract Value / Net kontrak hasil
 * import Catalyst masih nilai per periode (per tahun) -> diubah ke per TOP.
 */
class RepairCatalystHeaderValuesPerTopTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('quotations');
        Schema::dropIfExists('contracts');
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->string('quotation_number')->nullable();
            $t->decimal('total_amount', 18, 2)->nullable();
            $t->decimal('discount_amount', 18, 2)->nullable();
            $t->decimal('tax_amount', 18, 2)->nullable();
            $t->decimal('grand_total', 18, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->decimal('contract_value', 18, 2)->nullable();
            $t->decimal('net_value', 18, 2)->nullable();
            $t->timestamps();
        });

        DB::table('quotations')->insert([
            ['id' => 28775, 'quotation_number' => 'SBY-SQ/26-07/0502', 'total_amount' => 4560000, 'discount_amount' => 0, 'tax_amount' => 501600, 'grand_total' => 5061600],
            ['id' => 30000, 'quotation_number' => 'SBY-SQ/26-12/0001', 'total_amount' => 1000000, 'discount_amount' => 0, 'tax_amount' => 110000, 'grand_total' => 1110000], // SQ ADS
        ]);
        DB::table('contracts')->insert([
            ['id' => 13105, 'contract_number' => 'SBY-AG/26-07/0065', 'contract_value' => 4560000, 'net_value' => 4560000],
            ['id' => 13106, 'contract_number' => 'SBY-AG/26-07/0066', 'contract_value' => 4560000, 'net_value' => 4000000], // Net diubah manual
        ]);

        $sqHeader = ['ContractPeriod' => 12, 'Term' => '2x', 'BaseForex' => 4560000, 'DiscForex' => 0, 'PPnForex' => 501600, 'TotalForex' => 5061600];
        $contractHeader = ['ContractPeriod' => 12, 'Terms' => '2x', 'BaseForex' => 4560000];

        $importer = \Mockery::mock(CatalystMasterDataImporter::class)->makePartial();
        $importer->shouldReceive('sourceQuotationHeaderFor')->andReturnUsing(fn ($n) => $n === 'SBY-SQ/26-07/0502' ? $sqHeader : null);
        $importer->shouldReceive('sourceContractHeaderFor')->andReturnUsing(fn ($n) => str_starts_with((string) $n, 'SBY-AG/26-07/') ? $contractHeader : null);
        $importer->shouldReceive('mapCatalystTermOfPayment')->andReturn(['mode' => 'per_contract_period', 'payment_count' => 2]);
        $this->instance(CatalystMasterDataImporter::class, $importer);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('quotations');
        Schema::dropIfExists('contracts');

        parent::tearDown();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->artisan('catalyst:repair-header-values-per-top')->assertSuccessful();

        $this->assertEquals(4560000, DB::table('quotations')->where('id', 28775)->value('total_amount'));
        $this->assertEquals(4560000, DB::table('contracts')->where('id', 13105)->value('contract_value'));
    }

    public function test_apply_converts_to_per_top_and_is_idempotent(): void
    {
        $this->artisan('catalyst:repair-header-values-per-top', ['--apply' => true])->assertSuccessful();
        $this->artisan('catalyst:repair-header-values-per-top', ['--apply' => true])->assertSuccessful();

        $sq = DB::table('quotations')->where('id', 28775)->first();
        $this->assertEquals(2280000, $sq->total_amount, 'sama dengan jumlah Total baris (2 x 1.140.000)');
        $this->assertEquals(250800, $sq->tax_amount);
        $this->assertEquals(2530800, $sq->grand_total);
        $this->assertEquals(1000000, DB::table('quotations')->where('id', 30000)->value('total_amount'), 'SQ ADS tidak disentuh');

        $this->assertEquals(2280000, DB::table('contracts')->where('id', 13105)->value('contract_value'));
        $this->assertEquals(2280000, DB::table('contracts')->where('id', 13105)->value('net_value'));
        $this->assertEquals(2280000, DB::table('contracts')->where('id', 13106)->value('contract_value'));
        $this->assertEquals(4000000, DB::table('contracts')->where('id', 13106)->value('net_value'), 'Net yang diubah manual dibiarkan');
    }
}
