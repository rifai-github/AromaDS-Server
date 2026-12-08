<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 8 Des 2026: SQ & survey kontrak Catalyst ikut marketing kontrak (Sales2). */
class SyncQuotationMarketingFromContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['contracts', 'quotations', 'quotation_surveys', 'surveys', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number');
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->string('quotation_number');
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
        });
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotation_surveys', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('quotation_id'), $t->unsignedBigInteger('survey_id')]);

        DB::table('users')->insert([['id' => 959, 'name' => 'Yenni'], ['id' => 771, 'name' => 'Edward'], ['id' => 5, 'name' => 'Lain']]);
        DB::table('quotations')->insert([['id' => 1, 'quotation_number' => 'ADS-SQ/25-12/2427', 'marketing_id' => 959]]);
        DB::table('contracts')->insert([['id' => 1, 'contract_number' => 'ADS-AG/25-12/0080', 'quotation_id' => 1, 'marketing_id' => 771]]);
        DB::table('surveys')->insert([['id' => 10, 'marketing_id' => 959], ['id' => 11, 'marketing_id' => 5]]);
        DB::table('quotation_surveys')->insert([['quotation_id' => 1, 'survey_id' => 10], ['quotation_id' => 1, 'survey_id' => 11]]);
    }

    public function test_dry_run_changes_nothing_and_apply_follows_the_contract_marketing(): void
    {
        $this->artisan('quotations:sync-marketing-from-contract')->assertSuccessful();
        $this->assertSame(959, (int) DB::table('quotations')->where('id', 1)->value('marketing_id'));

        $this->artisan('quotations:sync-marketing-from-contract', ['--apply' => true])->assertSuccessful();

        $this->assertSame(771, (int) DB::table('quotations')->where('id', 1)->value('marketing_id'));
        $this->assertSame(771, (int) DB::table('surveys')->where('id', 10)->value('marketing_id'));
        $this->assertSame(5, (int) DB::table('surveys')->where('id', 11)->value('marketing_id'), 'survey marketing lain tidak disentuh');
    }
}
