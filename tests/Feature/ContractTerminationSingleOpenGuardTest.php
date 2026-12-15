<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractTerminationController;
use App\Models\ContractTermination;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 15 Des 2026: satu kontrak hanya boleh punya satu Contract Terminate yang berlaku. */
class ContractTerminationSingleOpenGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('contracts');
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('contract_status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::dropIfExists('contract_terminations');
        Schema::create('contract_terminations', function (Blueprint $t) {
            $t->id();
            $t->string('termination_number')->nullable();
            $t->unsignedBigInteger('contract_id');
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('contracts')->insert(['id' => 1, 'contract_number' => 'BDG-AG/25-12/0012', 'contract_status' => 'active']);
    }

    public function test_rejected_and_cancelled_do_not_count_as_open(): void
    {
        DB::table('contract_terminations')->insert([
            ['termination_number' => 'BDG-CT/26-12/0001', 'contract_id' => 1, 'status' => 'rejected'],
            ['termination_number' => 'BDG-CT/26-12/0002', 'contract_id' => 1, 'status' => 'cancelled'],
        ]);
        $this->assertNull(ContractTermination::openForContract(1));

        DB::table('contract_terminations')->insert(['termination_number' => 'BDG-CT/26-12/0003', 'contract_id' => 1, 'status' => 'approved']);
        $this->assertSame('BDG-CT/26-12/0003', ContractTermination::openForContract(1)?->termination_number);
    }

    public function test_store_rejects_second_termination_for_same_contract(): void
    {
        DB::table('contract_terminations')->insert(['termination_number' => 'SMG-CT/26-12/0002', 'contract_id' => 1, 'status' => 'approved']);

        $request = Request::create('/', 'POST', [
            'contract_id' => 1,
            'reason' => 'Tutup',
            'expected_termination_date' => '2026-12-31',
            'penalty_amount' => 0,
        ]);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);

        $response = app(ContractTerminationController::class)->store($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('SMG-CT/26-12/0002', $response->getData(true)['message']);
        $this->assertSame(1, DB::table('contract_terminations')->count());
    }
}
