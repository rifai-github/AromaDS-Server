<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractController;
use App\Http\Controllers\Marketing\ContractRenewalController;
use App\Http\Controllers\Marketing\JobAdviceController;
use App\Http\Controllers\Marketing\QuotationWizardController;
use App\Models\Contract;
use App\Models\JobAdvice;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Klien 6 Des 2026 (#26):
 * (a) SQ Renewal tidak boleh dibuat selama Change Rental kontrak itu berjalan - sejak JA Change
 *     Rental ada (Draft) sampai job-nya (Ganti Rental + Remove) selesai.
 * (b) Picker kontrak JA Change Rental menyembunyikan kontrak yang punya SQ Renewal aktif
 *     (termasuk Draft); store / addRooms JA Change Rental juga menolak.
 */
class ChangeRentalRenewalGuardTest extends TestCase
{
    private const TABLES = [
        'customers', 'contracts', 'quotations', 'contract_renewals', 'job_advices', 'job_advice_rooms',
        'job_schedules', 'contract_rooms', 'master_rooms', 'users',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->string('status')->nullable();
            $table->string('contract_status')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('marketing_id')->nullable();
            $table->foreignId('quotation_id')->nullable();
            $table->date('contract_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('contract_value', 12, 2)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number')->nullable();
            $table->string('quotation_type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('existing_contract_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('new_contract_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->string('job_advice_number')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->string('job_number')->nullable();
            $table->string('contract_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->date('ba_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
        });

        DB::table('customers')->insert(['id' => 1, 'name' => 'PT Maju']);
        DB::table('contracts')->insert([
            ['id' => 10, 'contract_number' => 'JKT-CA/26-11/0001', 'status' => 'active', 'contract_status' => 'active', 'customer_id' => 1, 'end_date' => '2027-06-01'],
            ['id' => 11, 'contract_number' => 'JKT-CA/26-11/0002', 'status' => 'active', 'contract_status' => 'active', 'customer_id' => 1, 'end_date' => '2027-07-01'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function changeRental(int $id, string $status, string $type = 'change_rental', int $contractId = 10): void
    {
        DB::table('job_advices')->insert([
            'id' => $id, 'job_advice_number' => "JKT-JA/26-12/000{$id}", 'contract_id' => $contractId,
            'type' => $type, 'status' => $status,
        ]);
    }

    private function job(int $jobAdviceId, string $type, string $status): int
    {
        return DB::table('job_schedules')->insertGetId([
            'job_advice_id' => $jobAdviceId, 'contract_number' => 'JKT-CA/26-11/0001', 'type' => $type, 'status' => $status,
        ]);
    }

    private function contract(int $id = 10): Contract
    {
        return Contract::findOrFail($id);
    }

    public function test_change_rental_is_in_progress_from_draft_until_its_jobs_are_done(): void
    {
        $this->assertNull($this->contract()->getChangeRentalInProgressBlockReason());

        $this->changeRental(1, 'draft');
        $reason = $this->contract()->getChangeRentalInProgressBlockReason();
        $this->assertStringContainsString('sedang dalam proses Change Rental (JA JKT-JA/26-12/0001)', $reason);
        $this->assertStringContainsString('SQ Renewal baru bisa dibuat setelah Change Rental selesai', $reason);

        DB::table('job_advices')->where('id', 1)->update(['status' => 'waiting_for_approval']);
        $this->assertNotNull($this->contract()->changeRentalJobAdviceInProgress());

        // Di-approve: job Ganti Rental + Remove terbit. Selama salah satunya belum selesai, masih berjalan.
        DB::table('job_advices')->where('id', 1)->update(['status' => 'approved']);
        $change = $this->job(1, 'change', 'done_job');
        $remove = $this->job(1, 'remove', 'assign_team');
        $this->assertNotNull($this->contract()->changeRentalJobAdviceInProgress());

        DB::table('job_schedules')->where('id', $remove)->update(['status' => 'done_job']);
        $this->assertNull($this->contract()->changeRentalJobAdviceInProgress(), 'CHR + RV selesai');

        DB::table('job_schedules')->where('id', $change)->update(['status' => 'scheduled']);
        $this->assertNotNull($this->contract()->changeRentalJobAdviceInProgress());
    }

    public function test_cancelled_rejected_and_other_types_do_not_count(): void
    {
        $this->changeRental(1, 'cancelled');
        $this->changeRental(2, 'rejected');
        $this->changeRental(3, 'draft', 'remove');
        $this->changeRental(4, 'draft', 'change_rental', 11);

        $this->assertNull($this->contract()->changeRentalJobAdviceInProgress());

        $this->changeRental(5, 'draft', 'Change Rental');
        $this->assertSame(5, $this->contract()->changeRentalJobAdviceInProgress()?->id, 'Tipe "Change Rental" (spasi) ikut');
        $this->assertEqualsCanonicalizing([10, 11], Contract::idsWithChangeRentalInProgress([10, 11, 12]));
    }

    public function test_sq_renewal_wizard_refuses_new_renewal_while_change_rental_runs(): void
    {
        $this->changeRental(1, 'draft');
        $guard = new \ReflectionMethod(QuotationWizardController::class, 'ensureRenewalSourceCanProceed');
        $controller = app(QuotationWizardController::class);

        try {
            $guard->invoke($controller, 'renewal', 10, null);
            $this->fail('SQ Renewal harus ditolak selama Change Rental berjalan');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sedang dalam proses Change Rental', $e->errors()['existing_contract_id'][0]);
        }

        // Kontrak lain bebas; approve SQ yang sudah ada (pengecualian) tidak ikut diblok.
        $guard->invoke($controller, 'renewal', 11, null);
        $guard->invoke($controller, 'renewal', 10, 999);
        $this->assertTrue(true);
    }

    public function test_sq_renewal_contract_picker_hides_contract_with_change_rental_in_progress(): void
    {
        $this->changeRental(1, 'draft');

        $payload = app(ContractRenewalController::class)
            ->getEligibleContracts(Request::create('/marketing/contract-renewals/eligible-contracts', 'GET'))
            ->getData(true);

        $this->assertSame('success', $payload['status']);
        $numbers = collect($payload['data'])->pluck('contract_number')->all();
        $this->assertNotContains('JKT-CA/26-11/0001', $numbers);
        $this->assertContains('JKT-CA/26-11/0002', $numbers);
    }

    private function renewalQuotation(string $status, int $contractId = 10): void
    {
        DB::table('quotations')->insert([
            'quotation_number' => 'JKT-SQ/26-12/'.uniqid(), 'quotation_type' => 'renewal',
            'status' => $status, 'existing_contract_id' => $contractId,
        ]);
    }

    public function test_change_rental_contract_picker_hides_contract_with_active_renewal_sq(): void
    {
        $this->renewalQuotation('draft');
        $this->renewalQuotation('cancelled', 11);

        $dropdown = fn (array $query) => app(ContractController::class)
            ->getForDropdown(Request::create('/api/contracts/dropdown', 'GET', $query))
            ->getData(true);

        $changeRental = $dropdown(['status' => 'active', 'for_job_advice' => 1, 'job_advice_type' => 'change_rental']);
        $this->assertSame([11], array_column($changeRental['data'], 'id'));
        $this->assertSame(1, $changeRental['meta']['excluded_for_renewal_quotation_count']);

        $remove = $dropdown(['status' => 'active', 'for_job_advice' => 1, 'job_advice_type' => 'remove']);
        $this->assertSame([10, 11], array_column($remove['data'], 'id'), 'Tipe lain tidak terpengaruh');

        $this->assertSame([10], Contract::idsWithActiveRenewalQuotation([10, 11]));
    }

    public function test_job_advice_change_rental_store_and_add_rooms_refuse_contract_with_active_renewal_sq(): void
    {
        $this->renewalQuotation('draft');

        $request = Request::create('/marketing/job-advices', 'POST', [
            'contract_id' => 10,
            'type' => 'Change Rental',
            'expected_date' => '2026-12-10',
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(JobAdviceController::class)->store($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('sudah memiliki SQ Renewal yang masih aktif', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('job_advices')->count());

        // JA Change Rental lama (dibuat sebelum SQ Renewal) tidak bisa ditambah ruangan.
        $this->changeRental(1, 'draft');
        DB::table('master_rooms')->insert(['id' => 5, 'room_name' => 'Lobby']);
        DB::table('contract_rooms')->insert(['id' => 50, 'contract_id' => 10, 'room_id' => 5]);
        $response = app(JobAdviceController::class)->addRooms(
            Request::create('/marketing/job-advices/1/add-rooms', 'POST', ['rooms' => [['contract_room_id' => 50]]]),
            JobAdvice::findOrFail(1)
        );
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('JA Change Rental tidak bisa dibuat', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('job_advice_rooms')->count());
    }
}
