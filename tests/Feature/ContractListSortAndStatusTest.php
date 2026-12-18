<?php

namespace Tests\Feature;

use App\Models\Contract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Tim 8 Des 2026: Contract list — sort header, status Approved/Active, filter "aktif". */
class ContractListSortAndStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['contracts', 'quotations', 'branches', 'job_advices', 'job_schedules'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('branches', fn (Blueprint $t) => [$t->id(), $t->string('code')]);
        Schema::create('quotations', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('branch_id')]);
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number');
            $t->string('contract_status');
            $t->unsignedBigInteger('quotation_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advices', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('contract_id'), $t->softDeletes()]);
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->string('contract_number')->nullable();
            $t->string('type');
            $t->string('status')->nullable();
            $t->date('ba_date')->nullable();
            $t->softDeletes();
        });

        DB::table('branches')->insert([['id' => 1, 'code' => 'SBY'], ['id' => 2, 'code' => 'BDG']]);
        DB::table('quotations')->insert([['id' => 1, 'branch_id' => 1], ['id' => 2, 'branch_id' => 2]]);
        DB::table('contracts')->insert([
            ['id' => 1, 'contract_number' => 'C-SBY-BA', 'contract_status' => 'active', 'quotation_id' => 1],
            ['id' => 2, 'contract_number' => 'C-BDG-NOBA', 'contract_status' => 'active', 'quotation_id' => 2],
            ['id' => 3, 'contract_number' => 'C-DONE', 'contract_status' => 'completed', 'quotation_id' => 1],
            ['id' => 4, 'contract_number' => 'C-CT', 'contract_status' => 'terminated', 'quotation_id' => 1],
        ]);
        DB::table('job_advices')->insert([['id' => 1, 'contract_id' => 1], ['id' => 2, 'contract_id' => 2]]);
        DB::table('job_schedules')->insert([
            ['job_advice_id' => 1, 'type' => 'install', 'ba_date' => '2026-12-01'],
            ['job_advice_id' => 2, 'type' => 'install', 'ba_date' => null],
        ]);
        // Job Remove hasil CT, belum di-BA (tertaut lewat contract_number).
        DB::table('job_schedules')->insert(['job_advice_id' => null, 'contract_number' => 'C-CT', 'type' => 'remove', 'status' => 'new_job', 'ba_date' => null]);
    }

    private function numbers($query): array
    {
        return $query->pluck('contract_number')->all();
    }

    public function test_nested_relation_sort_orders_by_the_last_hop(): void
    {
        request()->merge(['sort' => 'quotation.branch.code', 'direction' => 'asc']);

        $this->assertSame('C-BDG-NOBA', Contract::query()->filter([])->value('contract_number'));
    }

    public function test_unknown_sort_column_is_ignored_instead_of_reaching_sql(): void
    {
        request()->merge(['sort' => 'quotation.id) desc, (select 1', 'direction' => 'asc']);

        $this->assertCount(4, Contract::query()->filter([])->get());
    }

    public function test_active_without_ba_date_is_labelled_approved(): void
    {
        $this->assertSame('Active', Contract::find(1)->list_status_label);
        $this->assertSame('Approved', Contract::find(2)->list_status_label);
    }

    /** Pak Hengky 18 Des 2026 (MARS-CA/26-12/0008): CT approved, Remove belum BA = "CT Approved". */
    public function test_terminated_with_remove_job_without_ba_is_labelled_ct_approved(): void
    {
        $this->assertSame('CT Approved', Contract::find(4)->list_status_label);

        DB::table('job_schedules')->where('type', 'remove')->update(['ba_date' => '2026-12-18', 'status' => 'done_job']);
        $this->assertNotSame('CT Approved', Contract::find(4)->list_status_label);
    }

    public function test_status_filter_accepts_indonesian_and_english_labels(): void
    {
        $filter = function (string $term) {
            $query = Contract::query()->orderBy('id');
            Contract::applyListStatusFilter($query, $term);

            return $this->numbers($query);
        };

        $this->assertSame(['C-SBY-BA'], $filter('aktif'));
        $this->assertSame(['C-SBY-BA'], $filter('Active'));
        $this->assertSame(['C-BDG-NOBA', 'C-CT'], $filter('approved'));
        $this->assertSame(['C-CT'], $filter('ct approved'));
        $this->assertSame(['C-DONE'], $filter('selesai'));
        $this->assertSame([], $filter('zzz'));
    }
}
