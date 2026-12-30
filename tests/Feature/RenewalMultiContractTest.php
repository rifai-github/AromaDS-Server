<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\JobAdviceController;
use App\Models\Contract;
use App\Models\ContractRoom;
use App\Models\JobAdvice;
use App\Models\JobAdviceRoom;
use App\Models\Quotation;
use App\Models\UnitOnWall;
use App\Services\ContractMergeService;
use App\Services\DocumentNumberService;
use App\Services\Finance\InvoiceGenerationService;
use App\Services\Operational\ContractOnWallCsrService;
use App\Services\Operational\ContractRenewalRemovalService;
use App\Services\Operational\RenewalContractLifecycleService;
use App\Services\Operational\RenewalOnWallScope;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Klien 6 Des 2026 (#25, #27, #28): SQ Renewal bisa menggabung beberapa kontrak lama,
 * hanya menarik ruangan/rental yang unitnya masih terpasang, kontrak renewal tanpa Billing
 * Group, dan job otomatis (RV / CSR pertama) dibuat saat JA renewal di-approve.
 */
class RenewalMultiContractTest extends TestCase
{
    private const TABLES = [
        'quotation_renewal_sources', 'contract_merges', 'contract_renewals', 'billing_groups',
        'customers', 'unit_on_walls', 'job_schedules', 'job_advices', 'contract_rentals',
        'contract_rooms', 'master_rentals', 'master_products', 'master_rooms', 'contracts', 'quotations',
        'contract_surveys',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number')->nullable();
            $table->string('quotation_type')->nullable();
            $table->unsignedBigInteger('existing_contract_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotation_renewal_sources', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('contract_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('contract_merges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('new_contract_id')->nullable();
            $table->unsignedBigInteger('source_contract_id')->nullable();
            $table->timestamps();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('quotation_id')->nullable();
            $table->string('contract_status')->nullable();
            $table->date('start_date')->nullable();
            $table->boolean('hold_invoice')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_renewals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('new_contract_id')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_name')->nullable();
            $table->unsignedBigInteger('building_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_name')->nullable();
            $table->string('rental_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('billing_group_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rentals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('master_rental_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->string('job_advice_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_advice_id')->nullable();
            $table->string('contract_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->date('expected_date')->nullable();
            $table->text('internal_notes')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->unsignedBigInteger('rental_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('install_job_schedule_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('install_date')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('billing_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('master_rooms')->insert([
            ['id' => 1, 'room_name' => 'Lobby', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'room_name' => 'Toilet Pria', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'room_name' => 'Pantry', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 10, 'rental_name' => 'Unit + Refill', 'rental_type' => 'unit_refill', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 11, 'rental_name' => 'Refill Only', 'rental_type' => 'refill_only', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 12, 'rental_name' => 'Unit Baru', 'rental_type' => 'unit_refill', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function contract(int $id, string $number, string $status = 'active', ?int $quotationId = null): void
    {
        DB::table('contracts')->insert([
            'id' => $id,
            'contract_number' => $number,
            'customer_id' => 7,
            'quotation_id' => $quotationId,
            'contract_status' => $status,
            'start_date' => '2026-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** SQ renewal $quotationId memperbarui $primary + $additional menjadi kontrak $newId. */
    private function renewal(int $quotationId, int $primary, array $additional, int $newId, string $newStatus = 'active'): Contract
    {
        DB::table('quotations')->insert([
            'id' => $quotationId,
            'quotation_number' => "SQ-{$quotationId}",
            'quotation_type' => 'renewal',
            'existing_contract_id' => $primary,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Quotation::findOrFail($quotationId)->syncRenewalSources($additional);
        $this->contract($newId, "CA-NEW-{$newId}", $newStatus, $quotationId);

        return Contract::findOrFail($newId);
    }

    private function rental(int $contractId, int $roomId, int $rentalId, int $qty): void
    {
        DB::table('contract_rentals')->insert([
            'contract_id' => $contractId,
            'master_rental_id' => $rentalId,
            'room_id' => $roomId,
            'quantity' => $qty,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! DB::table('contract_rooms')->where('contract_id', $contractId)->where('room_id', $roomId)->exists()) {
            DB::table('contract_rooms')->insert([
                'contract_id' => $contractId,
                'room_id' => $roomId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function unit(?int $contractId, int $roomId, int $rentalId, string $serial, string $installDate = '2026-01-01'): int
    {
        return DB::table('unit_on_walls')->insertGetId([
            'contract_id' => $contractId,
            'customer_id' => 7,
            'room_id' => $roomId,
            'rental_id' => $rentalId,
            'serial_number' => $serial,
            'install_date' => $installDate,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function job(int $contractId, string $contractNumber, string $type, string $status): int
    {
        $jobAdviceId = DB::table('job_advices')->insertGetId([
            'contract_id' => $contractId,
            'type' => 'install',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('job_schedules')->insertGetId([
            'job_advice_id' => $jobAdviceId,
            'contract_number' => $contractNumber,
            'type' => $type,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function invokePrivate(object $target, string $method, ...$args)
    {
        $reflection = new \ReflectionMethod($target, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($target, ...$args);
    }

    /** Ganti service RV & CSR dengan perekam supaya alur pemicu bisa diuji tanpa skema lengkap. */
    private function recordAutoJobServices(): \ArrayObject
    {
        $calls = new \ArrayObject;
        $documentNumbers = app(DocumentNumberService::class);

        app()->instance(ContractRenewalRemovalService::class, new class($documentNumbers, $calls) extends ContractRenewalRemovalService
        {
            public function __construct(DocumentNumberService $documentNumbers, private \ArrayObject $calls)
            {
                parent::__construct($documentNumbers);
            }

            public function handleRenewal(?Contract $newContract, iterable $oldContracts): int
            {
                $ids = [];
                foreach ($oldContracts as $oldContract) {
                    $ids[] = (int) $oldContract->id;
                }
                $this->calls[] = ['rv', $newContract?->id, $ids];

                return 0;
            }
        });

        app()->instance(ContractOnWallCsrService::class, new class($documentNumbers, $calls) extends ContractOnWallCsrService
        {
            public function __construct(DocumentNumberService $documentNumbers, private \ArrayObject $calls)
            {
                parent::__construct($documentNumbers);
            }

            public function createForContract(Contract $contract, ?int $userId = null, string $trigger = 'contract_activation'): int
            {
                $this->calls[] = ['csr', $contract->id, $trigger];

                return 0;
            }
        });

        return $calls;
    }

    // ------------------------------------------------------------------ #25 data model / lineage

    public function test_renewal_quotation_keeps_primary_and_merged_sources(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(2, 'CA-B');
        $this->contract(3, 'CA-C');
        $new = $this->renewal(50, 1, [2, 3, 1, 0], 9);

        $quotation = Quotation::findOrFail(50);
        $this->assertSame([1, 2, 3], $quotation->renewalSourceContractIds());
        $this->assertSame([2, 3], $quotation->additionalRenewalSourceContractIds());
        $this->assertSame([1, 2, 3], $new->renewalSourceContractIds());
        $this->assertEqualsCanonicalizing([9, 1, 2, 3], Contract::renewalLineageIds(9));

        // Kontrak gabungan juga dianggap sedang di-renewal (tidak bisa dipakai SQ renewal lain).
        $this->assertTrue(Contract::findOrFail(3)->hasActiveRenewalQuotation());
        $this->assertFalse(Contract::findOrFail(3)->hasActiveRenewalQuotation(50));

        // Revisi daftar gabungan: kontrak yang dibuang hilang dari pivot.
        $quotation->syncRenewalSources([3]);
        $this->assertSame([1, 3], Quotation::findOrFail(50)->renewalSourceContractIds());
    }

    /** Pak Hengky 23 Des 2026 (JKT-SQ/26-12/0120): Old Contract per baris rental, bukan kontrak utama SQ. */
    public function test_each_rental_line_keeps_the_contract_it_came_from(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(2, 'CA-B');
        $this->contract(3, 'CA-C');
        $request = \Illuminate\Http\Request::create('/', 'POST', [
            'quotation_type' => 'renewal', 'existing_contract_id' => 1, 'additional_renewal_contract_ids' => [2],
        ]);
        $room = (new ContractRoom)->forceFill(['contract_id' => 2]);
        $controller = app(\App\Http\Controllers\Marketing\QuotationWizardController::class);
        $number = fn (array $item, $contractRoom = null) => $this->invokePrivate($controller, 'sourceContractNumber', $request, $item, $contractRoom);

        $this->assertSame('CA-B', $number(['source_contract_number' => 'CA-B']));
        // Ruangan digabung ke kontrak lain: asal rentalnya tetap yang dikirim wizard.
        $this->assertSame('CA-A', $number(['source_contract_number' => 'CA-A'], $room));
        // Rental tambahan / nomor di luar kontrak sumber: ikut kontrak ruangannya.
        $this->assertSame('CA-B', $number(['source_contract_number' => 'CA-C'], $room));
        $this->assertNull($number([]));
    }

    public function test_remarks_of_all_merged_contracts_are_combined(): void
    {
        $make = fn ($number, $internal, $external) => (new Contract)->forceFill([
            'contract_number' => $number, 'internal_remark' => $internal, 'external_remark' => $external,
        ])->setRelation('quotation', null);
        $contracts = collect([$make('CA-A', 'Aroma A', 'Tagih tgl 1'), $make('CA-B', 'Pindah gedung', 'Tagih tgl 1'), $make('CA-C', '', null)]);
        $controller = app(\App\Http\Controllers\Marketing\ContractRenewalController::class);

        $this->assertSame("CA-A:\nAroma A\nCA-B:\nPindah gedung", $this->invokePrivate($controller, 'mergeRenewalRemarks', $contracts, 'internal_remark', 'internal_notes', true));
        $this->assertSame('Tagih tgl 1', $this->invokePrivate($controller, 'mergeRenewalRemarks', $contracts, 'external_remark', 'additional_notes'));
        $this->assertSame('Aroma A', $this->invokePrivate($controller, 'mergeRenewalRemarks', $contracts->take(1), 'internal_remark', 'internal_notes', true));
    }

    /** Tim 8 Des 2026 (LPG-SQ/26-12/0001): revisi 1 draft tidak terhalang revisi 0 yang Approved. */
    public function test_other_revisions_of_the_same_sq_do_not_block_editing_a_renewal_revision(): void
    {
        $this->contract(1, 'CA-A');
        DB::table('quotations')->insert([
            ['id' => 60, 'quotation_number' => 'LPG-SQ/26-12/0001', 'quotation_type' => 'renewal', 'existing_contract_id' => 1, 'status' => 'approved'], // data lama: belum "revised"
            ['id' => 61, 'quotation_number' => 'LPG-SQ/26-12/0001', 'quotation_type' => 'renewal', 'existing_contract_id' => 1, 'status' => 'draft'],
        ]);
        $contract = Contract::findOrFail(1);

        $this->assertNull($contract->getRenewalAlreadyInProgressBlockReason(null, 61));
        $this->assertNull($contract->getRenewalAlreadyInProgressBlockReason(null, 60));
        // SQ renewal baru (tanpa pengecualian) dan SQ dengan nomor lain tetap terhalang.
        $this->assertNotNull($contract->getRenewalAlreadyInProgressBlockReason());
        DB::table('quotations')->insert(['id' => 62, 'quotation_number' => 'LPG-SQ/26-12/0002', 'quotation_type' => 'renewal', 'existing_contract_id' => 1, 'status' => 'draft']);
        $this->assertNotNull($contract->getRenewalAlreadyInProgressBlockReason(null, 62));
    }

    public function test_non_renewal_quotation_clears_renewal_sources(): void
    {
        $this->contract(1, 'CA-A');
        $this->renewal(50, 1, [], 9);
        DB::table('quotations')->where('id', 50)->update(['quotation_type' => 'new']);

        Quotation::findOrFail(50)->syncRenewalSources([1]);

        $this->assertSame(0, DB::table('quotation_renewal_sources')->where('quotation_id', 50)->count());
    }

    // ------------------------------------------------------------------ #28 on-wall only

    public function test_renewal_pulls_only_rooms_with_units_on_the_wall_plus_refill_only(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(99, 'CA-OTHER');
        $this->rental(1, 1, 10, 1); // Lobby: unit masih terpasang
        $this->rental(1, 2, 10, 1); // Toilet: unit sudah tidak ada
        $this->rental(1, 3, 11, 1); // Pantry: refill only, memang tanpa unit
        $this->unit(1, 1, 10, 'SN-LOBBY');
        $this->unit(99, 2, 10, 'SN-OTHER-CONTRACT'); // unit kontrak lain di ruangan yang sama

        $contract = Contract::findOrFail(1);
        $allocation = app(RenewalOnWallScope::class)->allocateContractRentals($contract);
        $byRoom = [];
        foreach ($contract->contractRentals as $rental) {
            $byRoom[$rental->room_id] = $allocation[$rental->id];
        }

        $this->assertTrue($byRoom[1]['keep']);
        $this->assertSame('unit_on_wall', $byRoom[1]['reason']);
        $this->assertSame('SN-LOBBY', $byRoom[1]['unit']->serial_number);

        $this->assertFalse($byRoom[2]['keep']);
        $this->assertSame('no_unit', $byRoom[2]['reason']);

        $this->assertTrue($byRoom[3]['keep']);
        $this->assertSame('refill_only', $byRoom[3]['reason']);
    }

    public function test_on_wall_lookup_follows_renewal_lineage_including_merged_sources(): void
    {
        // Unit dipasang oleh kontrak B (sumber gabungan), kontrak baru 9 harus tetap melihatnya.
        $this->contract(1, 'CA-A', 'completed');
        $this->contract(2, 'CA-B', 'completed');
        $this->renewal(50, 1, [2], 9);
        $this->rental(9, 2, 10, 1);
        $this->unit(2, 2, 10, 'SN-FROM-B');

        $units = app(RenewalOnWallScope::class)->activeUnitsForContract(Contract::findOrFail(9));

        $this->assertSame(['SN-FROM-B'], $units->pluck('serial_number')->all());
    }

    public function test_one_unit_covers_only_one_row_of_the_same_rental(): void
    {
        $this->contract(1, 'CA-A');
        $this->rental(1, 1, 10, 1);
        $this->rental(1, 1, 12, 1);
        $this->unit(1, 1, 10, 'SN-ONLY-ONE');

        $contract = Contract::findOrFail(1);
        $allocation = app(RenewalOnWallScope::class)->allocateContractRentals($contract);
        $byRental = [];
        foreach ($contract->contractRentals as $rental) {
            $byRental[$rental->master_rental_id] = $allocation[$rental->id];
        }

        $this->assertTrue($byRental[10]['keep']);
        $this->assertFalse($byRental[12]['keep']);
    }

    // ------------------------------------------------------------------ #28 ruangan tanpa pelacakan UoW (bug 7 Des)

    public function test_rooms_never_tracked_by_unit_on_wall_keep_their_rentals(): void
    {
        // Kontrak import Catalyst (prod: MKS-AG/25-12/0001): 2 ruangan, tanpa satu pun baris UoW.
        $this->contract(1, 'MKS-AG/25-12/0001');
        DB::table('job_advices')->insert(['contract_id' => 1, 'job_advice_number' => 'JA-CATALYST-X', 'type' => 'install']);
        $this->rental(1, 1, 10, 1);
        $this->rental(1, 2, 10, 1);

        $contract = Contract::findOrFail(1);
        $allocation = app(RenewalOnWallScope::class)->allocateContractRentals($contract);

        foreach ($contract->contractRentals as $rental) {
            $this->assertTrue($allocation[$rental->id]['keep'], "rental ruangan {$rental->room_id} harus ikut renewal");
            $this->assertSame('untracked', $allocation[$rental->id]['reason']);
            $this->assertNull($allocation[$rental->id]['unit']);
        }

        // Tanpa $history perilaku literal lama tetap tersedia (semua dibuang).
        $literal = app(RenewalOnWallScope::class)->allocate(
            $contract->contractRentals->map(fn ($rental) => [
                'key' => $rental->id, 'room_id' => $rental->room_id, 'room_name' => null,
                'rental_id' => $rental->master_rental_id, 'rental_type' => 'unit_refill',
            ])->all(),
            collect()
        );
        $this->assertSame([false, false], array_values(array_map(fn ($row) => $row['keep'], $literal)));
    }

    public function test_tracked_room_whose_unit_was_removed_is_still_dropped(): void
    {
        $this->contract(1, 'CA-A');
        DB::table('job_advices')->insert(['contract_id' => 1, 'job_advice_number' => 'JA-CATALYST-X', 'type' => 'install']); // kontrak Catalyst, sebagian ruangan sudah dilacak ADS
        $this->rental(1, 1, 10, 1); // Lobby: unit pernah terpasang lalu dilepas lewat ADS
        $this->rental(1, 2, 10, 1); // Toilet: tidak pernah dilacak UoW
        $removed = $this->unit(1, 1, 10, 'SN-REMOVED');
        DB::table('unit_on_walls')->where('id', $removed)->update(['status' => 'removed']);

        $contract = Contract::findOrFail(1);
        $allocation = app(RenewalOnWallScope::class)->allocateContractRentals($contract);
        $byRoom = [];
        foreach ($contract->contractRentals as $rental) {
            $byRoom[$rental->room_id] = $allocation[$rental->id];
        }

        $this->assertFalse($byRoom[1]['keep']);
        $this->assertSame('no_unit', $byRoom[1]['reason']);
        $this->assertTrue($byRoom[2]['keep']);
        $this->assertSame('untracked', $byRoom[2]['reason']);
    }

    public function test_contract_without_rooms_and_roomless_rental_does_not_crash(): void
    {
        // Prod: MKS-AG/24-11/0004-1 - tanpa contract_rooms, rental tanpa ruangan. Dulu
        // activeUnitsForContract() crash "getKey() on null" (merge koleksi Eloquent kosong).
        $this->contract(1, 'MKS-AG/24-11/0004-1');
        DB::table('job_advices')->insert(['contract_id' => 1, 'job_advice_number' => 'JA-CATALYST-X', 'type' => 'install']);
        DB::table('contract_rentals')->insert([
            'contract_id' => 1, 'master_rental_id' => 10, 'room_id' => null, 'quantity' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $contract = Contract::findOrFail(1);
        $scope = app(RenewalOnWallScope::class);

        $this->assertCount(0, $scope->activeUnitsForContract($contract));
        $allocation = $scope->allocateContractRentals($contract);
        $this->assertSame('untracked', $allocation[$contract->contractRentals->first()->id]['reason']);
    }

    public function test_renewal_payload_prefills_rentals_of_a_contract_without_unit_on_wall_rows(): void
    {
        Schema::create('contract_surveys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('survey_id')->nullable();
            $table->timestamps();
        });
        Schema::table('contract_rentals', function (Blueprint $table) {
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->string('rental_alias')->nullable();
        });

        $this->contract(1, 'MKS-AG/25-12/0001');
        DB::table('job_advices')->insert(['contract_id' => 1, 'job_advice_number' => 'JA-CATALYST-MKS-AG/25-12/0001', 'type' => 'install']);
        $this->rental(1, 1, 10, 1);
        $this->rental(1, 2, 10, 1);
        DB::table('contract_rentals')->update(['unit_price' => 2000000]);
        // Ruangan lain milik customer yang dilacak UoW & unitnya sudah dilepas -> tetap dibuang.
        $this->rental(1, 3, 12, 1);
        DB::table('unit_on_walls')->where('id', $this->unit(1, 3, 12, 'SN-OLD'))->update(['status' => 'removed']);

        $controller = app(\App\Http\Controllers\Marketing\ContractRenewalController::class);
        $contract = $this->invokePrivate($controller, 'loadContractForRenewal', 1);
        $payload = $this->invokePrivate($controller, 'buildRenewalSourcePayload', $contract);

        $rentals = collect($payload['rentals'])->sortBy('master_room_id')->values();
        $this->assertSame([1, 2], $rentals->pluck('master_room_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([10, 10], $rentals->pluck('rental_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['Unit + Refill', 'Unit + Refill'], $rentals->pluck('rental_name')->all());
        $this->assertEquals([2000000, 2000000], $rentals->pluck('rental_price')->map(fn ($price) => (float) $price)->all());
        $this->assertSame(['contract', 'contract'], $rentals->pluck('source')->all());

        $rooms = collect($payload['rooms'])->sortBy('master_room_id')->values();
        $this->assertSame([1, 2], $rooms->pluck('master_room_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['contract', 'contract'], $rooms->pluck('source')->all());
        $this->assertNotNull($rooms[0]['contract_room_id']);

        $this->assertCount(1, $payload['excluded_rentals']);
        $this->assertSame('Pantry', $payload['excluded_rentals'][0]['room_name']);
    }

    public function test_ads_contract_room_that_was_never_installed_is_not_pulled_into_renewal(): void
    {
        // Hengky 11 Des 2026 (MARS-CA/26-11/0001): Ruang Meeting tak pernah di-install, tetap ikut ditarik.
        Schema::create('contract_surveys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('survey_id')->nullable();
            $table->timestamps();
        });
        Schema::table('contract_rentals', function (Blueprint $table) {
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->string('rental_alias')->nullable();
        });

        $this->contract(1, 'MARS-CA/26-11/0001');
        $this->rental(1, 1, 10, 1);
        $this->unit(1, 1, 10, 'SN-A');
        $this->rental(1, 2, 10, 1); // tidak pernah di-install: tanpa baris UoW

        $controller = app(\App\Http\Controllers\Marketing\ContractRenewalController::class);
        $payload = $this->invokePrivate($controller, 'buildRenewalSourcePayload', $this->invokePrivate($controller, 'loadContractForRenewal', 1));

        $this->assertSame([1], collect($payload['rentals'])->pluck('master_room_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([1], collect($payload['rooms'])->pluck('master_room_id')->map(fn ($id) => (int) $id)->all());
        $this->assertCount(1, $payload['excluded_rentals']);
    }

    // ------------------------------------------------------------------ #25 activation / cancel

    public function test_activating_a_merged_renewal_completes_every_source_and_cancels_their_open_jobs(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(2, 'CA-B');
        $new = $this->renewal(50, 1, [2], 9);

        $openStatuses = ['new_job', 'assign_team', 'assign_material', 'barang_diambil', 'scheduled'];
        $open = [];
        foreach ($openStatuses as $status) {
            $open[] = $this->job(1, 'CA-A', 'service_routine', $status);
            $open[] = $this->job(2, 'CA-B', 'service_routine', $status);
        }
        $completed = $this->job(1, 'CA-A', 'service_first', 'completed');
        $suspended = $this->job(2, 'CA-B', 'service_routine', 'suspend');

        $result = app(RenewalContractLifecycleService::class)->completeSourceContracts($new);

        $this->assertSame(['CA-A' => 5, 'CA-B' => 5], $result['cancelled_jobs']);
        $this->assertSame(0, DB::table('job_schedules')->whereIn('id', $open)->where('status', '!=', 'cancelled')->count());
        $this->assertSame('completed', DB::table('job_schedules')->where('id', $completed)->value('status'));
        $this->assertSame('suspend', DB::table('job_schedules')->where('id', $suspended)->value('status'));
        $this->assertSame('completed', Contract::findOrFail(1)->contract_status);
        $this->assertSame('completed', Contract::findOrFail(2)->contract_status);
    }

    /** Pak Hengky 23 Des 2026 (JKT-CA/26-12/0056): job sebelum tanggal kontrak baru tetap jalan. */
    public function test_activation_keeps_old_jobs_dated_before_the_new_contract_starts(): void
    {
        $this->contract(1, 'CA-A');
        $this->renewal(50, 1, [], 9);
        DB::table('contracts')->where('id', 9)->update(['start_date' => '2027-01-26']);

        $jobs = [];
        foreach (['2026-12-26', '2027-01-25', '2027-01-26', '2027-02-26', null] as $date) {
            $id = $this->job(1, 'CA-A', 'service', 'scheduled');
            DB::table('job_schedules')->where('id', $id)->update(['expected_date' => $date]);
            $jobs[] = $id;
        }

        $result = app(RenewalContractLifecycleService::class)->completeSourceContracts(Contract::findOrFail(9));

        $this->assertSame(['CA-A' => 3], $result['cancelled_jobs']);
        $this->assertSame(
            ['scheduled', 'scheduled', 'cancelled', 'cancelled', 'cancelled'],
            array_map(fn ($id) => DB::table('job_schedules')->where('id', $id)->value('status'), $jobs)
        );
    }

    public function test_activation_reports_a_missing_source_contract(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(2, 'CA-B');
        $new = $this->renewal(50, 1, [2], 9);
        DB::table('contracts')->where('id', 1)->delete();

        $this->assertSame(
            'Contract lama untuk renewal tidak ditemukan.',
            app(RenewalContractLifecycleService::class)->activationBlockReason($new)
        );
    }

    /** Pak Hengky 30 Des 2026 (MDN-CA/26-12/0007): rental tanpa ruangan dulu berujung JA Remove. */
    public function test_activation_is_blocked_while_a_rental_has_no_room(): void
    {
        $this->contract(1, 'CA-A');
        $new = $this->renewal(50, 1, [], 9);
        $this->rental(1, 101, 11, 1);
        $this->rental(9, 101, 11, 1);
        $service = app(RenewalContractLifecycleService::class);

        $this->assertStringNotContainsString('belum terhubung ke ruangan', (string) $service->activationBlockReason($new));

        DB::table('contract_rentals')->where('contract_id', 9)->update(['room_id' => null]);

        $this->assertStringContainsString('belum terhubung ke ruangan', (string) $service->activationBlockReason($new));
    }

    // ------------------------------------------------------------------ auto jobs at JA approval

    public function test_renewal_ja_approval_raises_auto_jobs_only_once_the_contract_is_active(): void
    {
        $calls = $this->recordAutoJobServices();
        $this->contract(1, 'CA-A');
        $this->contract(2, 'CA-B');
        $this->renewal(50, 1, [2], 9, 'approved');

        $jobAdvice = (new JobAdvice)->forceFill(['id' => 70, 'contract_id' => 9, 'type' => 'install', 'status' => 'approved']);
        $service = app(RenewalContractLifecycleService::class);

        // Kontrak renewal belum aktif: ditunda.
        $this->assertSame([], $service->handleJobAdviceApproved($jobAdvice));
        $this->assertCount(0, $calls);

        DB::table('contracts')->where('id', 9)->update(['contract_status' => 'active']);
        $service->handleJobAdviceApproved($jobAdvice);

        $this->assertSame([
            ['rv', 9, [1, 2]],
            ['csr', 9, 'renewal_job_advice_approved'],
        ], $calls->getArrayCopy());
    }

    public function test_system_generated_csr_job_advice_does_not_trigger_renewal_auto_jobs(): void
    {
        $calls = $this->recordAutoJobServices();
        $this->contract(1, 'CA-A');
        $this->renewal(50, 1, [], 9);

        $jobAdvice = (new JobAdvice)->forceFill([
            'contract_id' => 9,
            'type' => 'service',
            'status' => 'approved',
            'notes' => 'Auto-generated first CSR for renewal',
        ]);

        $this->assertSame([], app(RenewalContractLifecycleService::class)->handleJobAdviceApproved($jobAdvice));
        $this->assertCount(0, $calls);
    }

    public function test_renewal_ja_approved_before_activation_creates_auto_jobs_at_activation(): void
    {
        $calls = $this->recordAutoJobServices();
        $this->contract(1, 'CA-A');
        $new = $this->renewal(50, 1, [], 9);
        DB::table('job_advices')->insert([
            'contract_id' => 9,
            'type' => 'install',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(RenewalContractLifecycleService::class)->completeSourceContracts($new);

        $this->assertSame([
            ['rv', 9, [1]],
            ['csr', 9, 'renewal_contract_activated'],
        ], $calls->getArrayCopy());
    }

    public function test_activation_creates_auto_jobs_without_a_manual_renewal_ja(): void
    {
        // Pak Hengky 15 Des 2026 12.04: tidak menunggu JA renewal manual lagi.
        $calls = $this->recordAutoJobServices();
        $this->contract(1, 'CA-A');
        $new = $this->renewal(50, 1, [], 9);

        app(RenewalContractLifecycleService::class)->completeSourceContracts($new);

        $this->assertSame([
            ['rv', 9, [1]],
            ['csr', 9, 'renewal_contract_activated'],
        ], $calls->getArrayCopy());
    }

    public function test_additions_are_the_increase_per_room_and_rental(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $new = $this->renewal(50, 1, [], 9);
        $this->rental(1, 1, 10, 1);
        $this->rental(1, 2, 10, 1);
        $this->rental(9, 1, 10, 2);   // Lobby 1 -> 2: tambah 1
        $this->rental(9, 2, 10, 1);   // Toilet tetap
        $this->rental(9, 3, 12, 1);   // Pantry: rental baru

        $additions = app(ContractRenewalRemovalService::class)->resolveAdditions($new, [Contract::findOrFail(1)]);

        $this->assertSame([
            ['room_id' => 1, 'rental_id' => 10, 'quantity' => 1],
            ['room_id' => 3, 'rental_id' => 12, 'quantity' => 1],
        ], $additions);
    }

    public function test_addition_install_is_skipped_without_additions_or_when_an_install_ja_exists(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $new = $this->renewal(50, 1, [], 9);
        $this->rental(1, 1, 10, 1);
        $this->rental(9, 1, 10, 1);
        $service = app(RenewalContractLifecycleService::class);

        $this->assertNull($service->createAdditionInstall($new));

        $this->rental(9, 3, 12, 1);
        DB::table('job_advices')->insert([
            'contract_id' => 9, 'type' => 'Install', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertNull($service->createAdditionInstall($new));
        $this->assertSame(1, DB::table('job_advices')->where('contract_id', 9)->count());
    }

    public function test_rental_swap_with_the_same_unit_is_a_continuation_not_remove_and_install(): void
    {
        // Mas Topan 15 Des 2026 12.28: unit sama -> cukup service / Job Check.
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_unit')->default(false);
        });
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id');
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->softDeletes();
        });
        Schema::table('master_products', fn (Blueprint $table) => $table->unsignedBigInteger('product_category_id')->nullable());
        DB::table('product_categories')->insert([['id' => 1, 'is_unit' => true], ['id' => 2, 'is_unit' => false]]);
        DB::table('master_products')->insert([
            ['id' => 566, 'product_category_id' => 1], ['id' => 605, 'product_category_id' => 1], ['id' => 561, 'product_category_id' => 2],
        ]);
        DB::table('master_rentals')->insert(['id' => 13, 'rental_name' => 'Paket W600 lain', 'rental_type' => 'unit_refill']);
        foreach ([[10, 605], [12, 566], [13, 566], [10, 561], [13, 561]] as [$rentalId, $productId]) {
            DB::table('rental_details')->insert(['master_rental_id' => $rentalId, 'master_product_id' => $productId]);
        }

        $this->contract(1, 'CA-A', 'completed');
        $new = $this->renewal(50, 1, [], 9);
        $this->rental(1, 1, 12, 1);   // Lobby: W600 paket lama
        $this->rental(9, 1, 13, 1);   // Lobby: paket baru, unit W600 sama -> lanjut
        $this->rental(1, 2, 12, 1);   // Toilet: W600
        $this->rental(9, 2, 10, 1);   // Toilet: C100 -> unit beda -> RV + IR

        $removal = app(ContractRenewalRemovalService::class);
        $old = [Contract::findOrFail(1)];

        $this->assertSame([['room_id' => 2, 'rental_id' => 10, 'quantity' => 1]], $removal->resolveAdditions($new, $old));
        $shortfalls = $this->invokePrivate($removal, 'resolveShortfalls', $new, $old);
        $this->assertSame([[2, 12]], array_map(fn ($s) => [$s['room_id'], $s['rental_id']], $shortfalls));
        $this->assertSame(1, $removal->previousQuantities($new, $old)['1:13']);

        Schema::dropIfExists('rental_details');
        Schema::dropIfExists('product_categories');
    }

    public function test_drop_without_any_unit_on_wall_row_is_untracked(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->renewal(50, 1, [], 9);
        $service = app(ContractRenewalRemovalService::class);
        $old = [Contract::findOrFail(1)];

        // Catalyst: kontrak tanpa catatan UoW sama sekali -> RV dibuat dari selisih qty.
        $this->assertFalse($this->invokePrivate($service, 'unitOnWallTracked', $old, 1, 10));

        // Mas Topan 15 Des 2026 (MARS-CA/26-11/0001): kontrak ber-UoW -> ruangan tanpa UoW
        // (Lobby/Meeting yang memang tidak dipasang) tidak dapat RV.
        $removed = $this->unit(1, 2, 10, 'SN-REMOVED');
        DB::table('unit_on_walls')->where('id', $removed)->update(['status' => 'removed']);
        $this->assertTrue($this->invokePrivate($service, 'unitOnWallTracked', $old, 1, 10));
        $this->assertTrue($this->invokePrivate($service, 'unitOnWallTracked', $old, 2, 10));
    }

    public function test_renewal_csr_carries_over_rentals_of_the_old_contract(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->contract(2, 'CA-B', 'completed');
        $new = $this->renewal(50, 1, [2], 9);
        $this->rental(1, 1, 10, 1);
        $this->rental(2, 1, 10, 1);
        $this->rental(2, 2, 11, 1);
        $this->rental(9, 1, 10, 2);

        $carried = $this->invokePrivate(app(ContractOnWallCsrService::class), 'renewalCarriedOverQuantities', $new);

        $this->assertSame(['1:10' => 2, '2:11' => 1], $carried);
        $this->assertSame([], $this->invokePrivate(app(ContractOnWallCsrService::class), 'renewalCarriedOverQuantities', Contract::findOrFail(1)));
    }

    // ------------------------------------------------------------------ RV: reductions, lineage

    public function test_reductions_are_aggregated_across_merged_sources(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->contract(2, 'CA-B', 'completed');
        $new = $this->renewal(50, 1, [2], 9);

        $this->rental(1, 1, 10, 1);
        $this->rental(2, 1, 10, 1);   // Lobby total 2 di kontrak lama
        $this->rental(2, 2, 10, 1);   // Toilet: dibuang di renewal
        $this->rental(9, 1, 10, 2);   // Lobby tetap 2 -> tanpa RV

        $shortfalls = $this->invokePrivate(
            app(ContractRenewalRemovalService::class),
            'resolveShortfalls',
            $new,
            [Contract::findOrFail(1), Contract::findOrFail(2)]
        );

        $this->assertCount(1, $shortfalls);
        $this->assertSame(2, (int) $shortfalls[0]['room_id']);
        $this->assertSame(1, (int) $shortfalls[0]['drop']);
        $this->assertSame(2, (int) $shortfalls[0]['source_contract_id']);
    }

    public function test_units_to_remove_follow_the_lineage_of_a_merged_source(): void
    {
        // Unit dipasang kontrak P, P di-renewal jadi B, B digabung ke renewal baru.
        $this->contract(1, 'CA-A', 'completed');
        $this->contract(5, 'CA-P', 'completed');
        DB::table('quotations')->insert([
            'id' => 40, 'quotation_number' => 'SQ-40', 'quotation_type' => 'renewal',
            'existing_contract_id' => 5, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->contract(2, 'CA-B', 'completed', 40);
        $this->renewal(50, 1, [2], 9);
        $this->contract(99, 'CA-OTHER');

        $this->unit(5, 2, 10, 'SN-FROM-P', '2025-01-01');
        $this->unit(99, 2, 10, 'SN-OTHER-CONTRACT', '2024-01-01');

        $units = $this->invokePrivate(
            app(ContractRenewalRemovalService::class),
            'unitsToRemove',
            [Contract::findOrFail(1), Contract::findOrFail(2)],
            2,
            10,
            5
        );

        $this->assertSame(['SN-FROM-P'], collect($units)->pluck('serial_number')->all());
    }

    // ------------------------------------------------------------------ JA install in on-wall room

    public function test_install_ja_still_installs_a_new_rental_in_a_room_that_already_has_a_unit(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->renewal(50, 1, [], 9);
        $this->unit(1, 1, 10, 'SN-LOBBY');
        $contractRoomId = DB::table('contract_rooms')->insertGetId([
            'contract_id' => 9, 'room_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $contractRoom = ContractRoom::findOrFail($contractRoomId);

        $existing = (new JobAdviceRoom)->forceFill(['id' => 1, 'rental_product_id' => 10, 'quantity' => 1]);
        $added = (new JobAdviceRoom)->forceFill(['id' => 2, 'rental_product_id' => 12, 'quantity' => 1]);
        $existing->setRelation('contractRoom', $contractRoom)->setRelation('quotationRoom', null);
        $added->setRelation('contractRoom', $contractRoom)->setRelation('quotationRoom', null);

        $jobAdvice = JobAdvice::make()->forceFill(['contract_id' => 9, 'type' => 'install']);
        $jobAdvice->setRelation('contract', Contract::findOrFail(9))->setRelation('quotation', null);

        $kept = $this->invokePrivate(
            app(JobAdviceController::class),
            'installRoomsNotCoveredByUnitOnWall',
            $jobAdvice,
            collect([$existing, $added])
        );

        $this->assertSame([2], $kept->pluck('id')->all());
    }

    public function test_install_ja_installs_the_extra_quantity_of_the_same_rental(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->renewal(50, 1, [], 9);
        $this->unit(1, 1, 10, 'SN-LOBBY');
        $contractRoomId = DB::table('contract_rooms')->insertGetId([
            'contract_id' => 9, 'room_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $row = (new JobAdviceRoom)->forceFill(['id' => 1, 'rental_product_id' => 10, 'quantity' => 2]);
        $row->setRelation('contractRoom', ContractRoom::findOrFail($contractRoomId))->setRelation('quotationRoom', null);
        $covered = (new JobAdviceRoom)->forceFill(['id' => 3, 'rental_product_id' => 10, 'quantity' => 1]);
        $covered->setRelation('contractRoom', ContractRoom::findOrFail($contractRoomId))->setRelation('quotationRoom', null);

        $jobAdvice = JobAdvice::make()->forceFill(['contract_id' => 9, 'type' => 'install']);
        $jobAdvice->setRelation('contract', Contract::findOrFail(9))->setRelation('quotation', null);
        $controller = app(JobAdviceController::class);

        $this->assertSame([1], $this->invokePrivate($controller, 'installRoomsNotCoveredByUnitOnWall', $jobAdvice, collect([$row]))->pluck('id')->all());
        $this->assertSame([], $this->invokePrivate($controller, 'installRoomsNotCoveredByUnitOnWall', $jobAdvice, collect([$covered]))->pluck('id')->all());
    }

    // ------------------------------------------------------------------ #27 no billing group

    public function test_renewal_contract_without_billing_group_does_not_generate_an_invoice(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->renewal(50, 1, [], 9);

        $result = app(InvoiceGenerationService::class)->autoGenerateInvoiceForRentalPeriod(
            9,
            'Period 1',
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31')
        );

        $this->assertFalse($result['success']);
        $this->assertTrue($result['missing_billing_group']);
    }

    public function test_renewal_quotation_is_detected_without_billing_group_but_not_once_one_exists(): void
    {
        $this->contract(1, 'CA-A', 'completed');
        $this->renewal(50, 1, [], 9);
        $this->contract(10, 'CA-REGULAR');
        $service = app(InvoiceGenerationService::class);

        $this->assertTrue($this->invokePrivate($service, 'isRenewalContractWithoutBillingGroup', Contract::findOrFail(9), collect()));
        $this->assertFalse($this->invokePrivate($service, 'isRenewalContractWithoutBillingGroup', Contract::findOrFail(9), collect([1])));
        $this->assertFalse($this->invokePrivate($service, 'isRenewalContractWithoutBillingGroup', Contract::findOrFail(10), collect()));
    }

    // ------------------------------------------------------------------ merge service statuses

    public function test_contract_merge_cancels_jobs_in_their_real_open_statuses(): void
    {
        $this->contract(1, 'CA-A');
        $this->contract(9, 'CA-MERGE');
        $newJob = $this->job(1, 'CA-A', 'service_routine', 'new_job');
        $assignTeam = $this->job(1, 'CA-A', 'service_routine', 'assign_team');
        $done = $this->job(1, 'CA-A', 'service_first', 'completed');

        $preview = app(ContractMergeService::class)->preview([1]);
        $this->assertSame(2, $preview['totals']['jobs_to_cancel']);

        $cancelled = app(ContractMergeService::class)->cancelOutstandingJobSchedules([Contract::findOrFail(1)], Contract::findOrFail(9));

        $this->assertSame(2, $cancelled);
        $this->assertSame('cancelled', DB::table('job_schedules')->where('id', $newJob)->value('status'));
        $this->assertSame('cancelled', DB::table('job_schedules')->where('id', $assignTeam)->value('status'));
        $this->assertSame('completed', DB::table('job_schedules')->where('id', $done)->value('status'));
    }
}
