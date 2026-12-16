<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Models\InventoryIssuing;
use App\Models\JobAdvice;
use App\Models\JobSchedule;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Reproduces the live QA report (20 Aug 2026, job SBY-IR/26-08/0009): swapping SN
 * DW300W2606010 -> DW300W2606014 via the mobile "Ganti Unit" endpoint queued the old
 * SN's Inventory Receiving correctly, but the new SN never got an Inventory Issuing
 * record. This test drives the actual swapSerialNumber() HTTP-level flow (not just the
 * isolated queueSwappedUnitIssuing() helper covered by SwapUnitInventoryTrailTest) to
 * catch bugs in the wiring itself.
 */
class SwapUnitEndToEndTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->foreignId('update_by_1')->nullable();
            $table->timestamp('update_at_1')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('team_name')->nullable();
            $table->foreignId('team_head_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('assigned_technician_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('assigned_by')->nullable();
            $table->date('assigned_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('warehouse_code')->nullable();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_center')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('condition_status')->nullable();
            $table->string('location_type')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('inventory_receiving_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->date('last_service_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_wall_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_on_wall_id')->nullable();
            $table->string('action')->nullable();
            // Kolom sesuai tabel produksi (dulu fixture ini memakai serial_number_before/after &
            // performed_by yang tidak ada di produksi, sehingga bug riwayat swap tak terdeteksi).
            $table->foreignId('customer_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('location')->nullable();
            $table->date('action_date')->nullable();
            $table->foreignId('technician_id')->nullable();
            $table->string('technician_name')->nullable();
            $table->foreignId('job_schedule_id')->nullable();
            $table->string('job_schedule_number')->nullable();
            $table->text('notes')->nullable();
            $table->longText('metadata')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->foreignId('inventory_request_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->date('issue_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_id')->nullable();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->string('room_name')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('serial_number_id')->nullable();
            $table->integer('quantity_requested')->nullable();
            $table->integer('quantity_issued')->nullable();
            $table->integer('quantity_received')->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('total_price', 15, 2)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_receivings', function (Blueprint $table) {
            $table->id();
            $table->string('receiving_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->unsignedBigInteger('received_from')->nullable();
            $table->unsignedBigInteger('received_by_old')->nullable();
            $table->date('schedule_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_receiving_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_receiving_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->integer('quantity_received')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('inventory_receiving_items');
        Schema::dropIfExists('inventory_receivings');
        Schema::dropIfExists('inventory_issuing_items');
        Schema::dropIfExists('inventory_issuings');
        Schema::dropIfExists('unit_on_wall_histories');
        Schema::dropIfExists('unit_on_walls');
        Schema::dropIfExists('serial_numbers');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('buildings');
        Schema::dropIfExists('master_products');
        Schema::dropIfExists('product_types');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('job_assign_schedules');
        Schema::dropIfExists('job_schedule_room_assignments');
        Schema::dropIfExists('job_schedule_rooms');
        Schema::dropIfExists('job_schedules');
        Schema::dropIfExists('job_advices');
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('user_permission');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    /**
     * Minimal branch/warehouse/user/team/job/unit-on-wall fixture shared by the guard tests
     * below. Returns the pieces each test needs to tweak.
     */
    private function seedSwapFixture(): array
    {
        DB::table('branches')->insert([
            'id' => 1, 'code' => 'SBY', 'name' => 'Surabaya', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $warehouse = Warehouse::create([
            'warehouse_code' => 'WH-SBY', 'name' => 'Gudang Surabaya', 'branch_id' => 1, 'is_active' => true,
        ]);

        DB::table('master_products')->insert([
            ['id' => 31, 'name' => 'Diffuser W300 White', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 1147, 'name' => 'ADS W100', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $user = User::create(['name' => 'Test Teknisi', 'email' => 'teknisi@test.local']);

        $teamId = DB::table('teams')->insertGetId([
            'team_name' => 'Tim Teknisi', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('team_members')->insert([
            'team_id' => $teamId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $jobAdvice = JobAdvice::create(['customer_id' => 500, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-08/0009',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
            'building_id' => 206,
            'room_id' => 99,
        ]);

        DB::table('job_assign_schedules')->insert([
            'job_schedule_id' => $job->id,
            'team_id' => $teamId,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $oldSn = SerialNumber::create([
            'serial_number' => 'DW300W2606010',
            'status' => 'in_use',
            'condition_status' => 'new',
            'location_type' => 'customer',
            'master_product_id' => 31,
            'warehouse_id' => $warehouse->id,
        ]);

        $uow = UnitOnWall::create([
            'customer_id' => 500,
            'building_id' => 206,
            'room_id' => 99,
            'product_id' => 31,
            'serial_number_id' => $oldSn->id,
            'serial_number' => 'DW300W2606010',
            'status' => 'active',
        ]);

        Auth::login($user);

        return compact('warehouse', 'user', 'job', 'oldSn', 'uow');
    }

    private function performSwap(JobSchedule $job, string $oldSn, string $newSn): array
    {
        return app(JobController::class)->swapSerialNumber(Request::create(
            "/api/v1/mobile/jobs/{$job->id}/swap-serial-number",
            'POST',
            [
                'old_serial_number' => $oldSn,
                'new_serial_number' => $newSn,
                'room_id' => 99,
            ]
        ), $job->id)->getData(true);
    }

    /**
     * QA 24 Aug 2026, RR SBY-IRC/26-08/0010: DW300W2606014 was queued out of the field at
     * 16:25 and re-installed by a second swap at 16:46 while still `pending` — i.e. while the
     * warehouse had not yet received it back. It is not stock until that RR is finalized.
     */
    public function test_swap_rejects_serial_number_still_waiting_to_be_received(): void
    {
        $fixture = $this->seedSwapFixture();

        $receiving = \App\Models\InventoryReceiving::create([
            'receiving_number' => 'SBY-IRC/26-08/0010',
            'reference_no' => 'SBY-IR/26-08/0009',
            'branch_id' => 1,
            'status' => 'pending',
            'notes' => 'Auto-return dari Remove Job SBY-IR/26-08/0009 (Unit remove menunggu penerimaan gudang).',
        ]);

        SerialNumber::create([
            'serial_number' => 'DW300W2606014',
            'status' => 'pending',
            'condition_status' => 'new',
            'location_type' => 'technician',
            'master_product_id' => 31,
            'warehouse_id' => $fixture['warehouse']->id,
            'inventory_receiving_id' => $receiving->id,
        ]);

        $payload = $this->performSwap($fixture['job'], 'DW300W2606010', 'DW300W2606014');

        $this->assertSame('error', $payload['status']);
        $this->assertSame('SN_NOT_AVAILABLE', $payload['code'] ?? null);
        $this->assertStringContainsString('SBY-IRC/26-08/0010', $payload['message']);
        $this->assertSame('active', $fixture['uow']->fresh()->status);
        $this->assertSame('in_use', $fixture['oldSn']->fresh()->status, 'A rejected swap must not touch the unit already on the wall.');
    }

    /** Topan 16 Des 2026 (MARS-NR/26-12/0002): SN lama masih tercatat di baris UoW ruangan lain yang sudah dilepas. */
    public function test_swap_updates_the_active_unit_not_an_old_removed_row_with_the_same_serial(): void
    {
        $fixture = $this->seedSwapFixture();
        $fixture['uow']->update(['status' => 'removed', 'room_id' => 77]);
        $active = UnitOnWall::create([
            'customer_id' => 500, 'building_id' => 206, 'room_id' => 99, 'product_id' => 31,
            'serial_number_id' => $fixture['oldSn']->id, 'serial_number' => 'DW300W2606010', 'status' => 'active',
        ]);
        $new = SerialNumber::create([
            'serial_number' => 'c1', 'status' => 'on_hand', 'condition_status' => 'new', 'location_type' => 'technician',
            'master_product_id' => 31, 'warehouse_id' => $fixture['warehouse']->id,
        ]);

        $payload = $this->performSwap($fixture['job'], 'DW300W2606010', 'c1');

        $this->assertSame('success', $payload['status'], json_encode($payload));
        $this->assertSame($new->id, (int) $active->fresh()->serial_number_id);
        $this->assertSame('removed', $fixture['uow']->fresh()->status);
        $this->assertSame($fixture['oldSn']->id, (int) $fixture['uow']->fresh()->serial_number_id);
    }

    /**
     * QA 24 Aug 2026: an ADS W100 (SN ADSW10026080005, contract SBY-CA/26-08/0006) was
     * swapped onto a Diffuser W300 slot of contract SBY-CA/26-08/0010, and was therefore
     * dragged into that job's Inventory Receiving when it came back off the wall.
     */
    public function test_swap_rejects_serial_number_of_a_different_product(): void
    {
        $fixture = $this->seedSwapFixture();

        SerialNumber::create([
            'serial_number' => 'ADSW10026080005',
            'status' => 'ready',
            'condition_status' => 'new',
            'location_type' => 'warehouse',
            'master_product_id' => 1147,
            'warehouse_id' => $fixture['warehouse']->id,
        ]);

        $payload = $this->performSwap($fixture['job'], 'DW300W2606010', 'ADSW10026080005');

        $this->assertSame('error', $payload['status']);
        $this->assertSame('PRODUCT_MISMATCH', $payload['code'] ?? null);
        $this->assertStringContainsString('ADS W100', $payload['message']);
        $this->assertStringContainsString('Diffuser W300 White', $payload['message']);
        $this->assertDatabaseMissing('inventory_receivings', ['reference_no' => 'SBY-IR/26-08/0009']);
    }

    /**
     * Belt-and-braces for the same QA report: even when a serial number reaches the field by
     * some other route while still pointing at an unfinalized RR, installing it must drop it
     * off that RR and shrink the RR item back down — otherwise the warehouse is asked to
     * receive a unit that is hanging on a customer's wall.
     */
    public function test_installing_a_still_queued_serial_number_releases_it_from_the_open_receiving(): void
    {
        $fixture = $this->seedSwapFixture();

        $receiving = \App\Models\InventoryReceiving::create([
            'receiving_number' => 'SBY-IRC/26-08/0010',
            'reference_no' => 'SBY-IR/26-08/0008',
            'branch_id' => 1,
            'status' => 'pending',
        ]);

        $item = \App\Models\InventoryReceivingItem::create([
            'inventory_receiving_id' => $receiving->id,
            'master_product_id' => 31,
            'quantity' => 2,
            'quantity_received' => 0,
            'notes' => 'Auto-return dari Remove Job SBY-IR/26-08/0008 (Product 31)',
        ]);

        SerialNumber::create([
            'serial_number' => 'DW300W2606011',
            'status' => 'pending',
            'condition_status' => 'new',
            'location_type' => 'technician',
            'master_product_id' => 31,
            'warehouse_id' => $fixture['warehouse']->id,
            'inventory_receiving_id' => $receiving->id,
        ]);

        $newSn = SerialNumber::create([
            'serial_number' => 'DW300W2606014',
            'status' => 'ready',
            'condition_status' => 'new',
            'location_type' => 'warehouse',
            'master_product_id' => 31,
            'warehouse_id' => $fixture['warehouse']->id,
            'inventory_receiving_id' => $receiving->id,
            'notes' => "Reissued to Job SBY-IR/26-08/0009.\nQueued to RR SBY-IRC/26-08/0010 from Remove Job SBY-IR/26-08/0008.",
        ]);

        $payload = $this->performSwap($fixture['job'], 'DW300W2606010', 'DW300W2606014');

        $this->assertSame('success', $payload['status'], json_encode($payload));

        $newSn->refresh();
        $this->assertSame('in_use', $newSn->status);
        $this->assertNull($newSn->inventory_receiving_id, 'An installed unit must not stay linked to an open Inventory Receiving.');
        $this->assertStringNotContainsString('Queued to RR SBY-IRC/26-08/0010', (string) $newSn->notes);
        $this->assertStringContainsString('Reissued to Job SBY-IR/26-08/0009.', (string) $newSn->notes);

        $this->assertSame(1, (int) $item->fresh()->quantity, 'The RR item must only count the units still on their way back to the warehouse.');
    }

    /**
     * QA 29 Nov 2026 (ADS-WI/26-11/0008 lalu 0009): unit yang sudah dikeluarkan gudang ke
     * teknisi (on_hand) tidak boleh dibuatkan Inventory Issuing Ganti Unit kedua, tapi tetap
     * tampil di tab Serial Numbers job tempat penggantian.
     */
    public function test_swap_with_unit_already_issued_to_technician_does_not_issue_twice(): void
    {
        DB::table('branches')->insert([
            'id' => 1, 'code' => 'SBY', 'name' => 'Surabaya', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $warehouse = Warehouse::create([
            'warehouse_code' => 'WH-SBY', 'name' => 'Gudang Surabaya', 'branch_id' => 1, 'is_active' => true,
        ]);
        $user = User::create(['name' => 'Test Teknisi', 'email' => 'teknisi@test.local']);
        $teamId = DB::table('teams')->insertGetId(['team_name' => 'Tim Teknisi', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('team_members')->insert(['team_id' => $teamId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        $jobAdvice = JobAdvice::create(['customer_id' => 500, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'ADS-CSR/26-12/0001', 'type' => 'service', 'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id, 'building_id' => 206, 'room_id' => 99,
        ]);
        DB::table('job_assign_schedules')->insert([
            'job_schedule_id' => $job->id, 'team_id' => $teamId, 'status' => 'assigned', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $oldSn = SerialNumber::create([
            'serial_number' => 'DIS005S2611230015', 'status' => 'in_use', 'condition_status' => 'new',
            'location_type' => 'customer', 'master_product_id' => 77, 'warehouse_id' => $warehouse->id,
        ]);
        SerialNumber::create([
            'serial_number' => 'DIS005S2611230014', 'status' => 'on_hand', 'condition_status' => 'new',
            'location_type' => 'technician', 'location_id' => $user->id, 'master_product_id' => 77, 'warehouse_id' => $warehouse->id,
        ]);
        UnitOnWall::create([
            'customer_id' => 500, 'building_id' => 206, 'room_id' => 99, 'product_id' => 77,
            'serial_number_id' => $oldSn->id, 'serial_number' => 'DIS005S2611230015', 'status' => 'active',
        ]);

        Auth::login($user);
        $payload = app(JobController::class)->swapSerialNumber(Request::create(
            "/api/v1/mobile/jobs/{$job->id}/swap-serial-number", 'POST',
            ['old_serial_number' => 'DIS005S2611230015', 'new_serial_number' => 'DIS005S2611230014', 'room_id' => 99]
        ), $job->id)->getData(true);

        $this->assertSame('success', $payload['status'], json_encode($payload));
        $this->assertFalse(
            InventoryIssuing::where('remarks', 'like', 'Auto-generated: Ganti Unit%')->exists(),
            'Unit yang sudah di tangan teknisi tidak boleh dikeluarkan dua kali.'
        );
        $this->assertDatabaseHas('inventory_receivings', ['reference_no' => 'ADS-CSR/26-12/0001']);

        $controller = new \App\Http\Controllers\Operational\JobScheduleController;
        $method = new \ReflectionMethod($controller, 'resolveSwapIssuedSerialNumbersForJob');
        $method->setAccessible(true);
        $this->assertSame(['DIS005S2611230014'], $method->invoke($controller, $job->fresh())->pluck('serial_number')->all());
    }

    public function test_swap_serial_number_creates_both_issuing_and_receiving(): void
    {
        DB::table('branches')->insert([
            'id' => 1, 'code' => 'SBY', 'name' => 'Surabaya', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $warehouse = Warehouse::create([
            'warehouse_code' => 'WH-SBY', 'name' => 'Gudang Surabaya', 'branch_id' => 1, 'is_active' => true,
        ]);

        $user = User::create(['name' => 'Test Teknisi', 'email' => 'teknisi@test.local']);

        $teamId = DB::table('teams')->insertGetId([
            'team_name' => 'Tim Teknisi', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('team_members')->insert([
            'team_id' => $teamId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $jobAdvice = JobAdvice::create(['customer_id' => 500, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-08/0009',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
            'building_id' => 206,
            'room_id' => 99,
        ]);

        DB::table('job_assign_schedules')->insert([
            'job_schedule_id' => $job->id,
            'team_id' => $teamId,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $oldSn = SerialNumber::create([
            'serial_number' => 'DW300W2606010',
            'status' => 'in_use',
            'condition_status' => 'new',
            'location_type' => 'customer',
            'master_product_id' => 77,
            'warehouse_id' => $warehouse->id,
        ]);

        $newSn = SerialNumber::create([
            'serial_number' => 'DW300W2606014',
            'status' => 'ready',
            'condition_status' => 'new',
            'location_type' => 'warehouse',
            'master_product_id' => 77,
            'warehouse_id' => $warehouse->id,
        ]);

        $uow = UnitOnWall::create([
            'customer_id' => 500,
            'building_id' => 206,
            'room_id' => 99,
            'product_id' => 77,
            'serial_number_id' => $oldSn->id,
            'serial_number' => 'DW300W2606010',
            'status' => 'active',
        ]);

        Auth::login($user);

        $response = app(JobController::class)->swapSerialNumber(Request::create(
            "/api/v1/mobile/jobs/{$job->id}/swap-serial-number",
            'POST',
            [
                'old_serial_number' => 'DW300W2606010',
                'new_serial_number' => 'DW300W2606014',
                'room_id' => 99,
            ]
        ), $job->id);

        $payload = $response->getData(true);

        $this->assertSame('success', $payload['status'], json_encode($payload));

        $this->assertDatabaseHas('inventory_receivings', [
            'reference_no' => 'SBY-IR/26-08/0009',
            'status' => 'pending',
        ]);

        $issuing = InventoryIssuing::where('reference_no', 'SBY-IR/26-08/0009')->first();
        $this->assertNotNull($issuing, 'Expected an Inventory Issuing record to be created for the new serial number.');
        $this->assertDatabaseHas('inventory_issuing_items', [
            'inventory_issuing_id' => $issuing->id ?? 0,
            'serial_number_id' => $newSn->id,
        ]);

        $this->assertSame('sent', $issuing->status, 'inventory_issuings.status is a DB enum (pending/processed/sent/received/cancelled) — must be a real value, not "issued".');

        // The Job Schedule "Serial Numbers" tab must also pick up the swapped-in unit
        // (JobScheduleController::resolveSwapIssuedSerialNumbersForJob()) — the swap's own
        // Inventory Issuing uses status 'sent' / reference_no = job_number, which the
        // pre-existing MaterialIssue-driven resolution never matches.
        $jobScheduleController = new \App\Http\Controllers\Operational\JobScheduleController;
        $method = new \ReflectionMethod($jobScheduleController, 'resolveSwapIssuedSerialNumbersForJob');
        $method->setAccessible(true);
        $tabSerialNumbers = $method->invoke($jobScheduleController, $job->fresh());

        $this->assertTrue(
            $tabSerialNumbers->contains(fn ($sn) => $sn->serial_number === 'DW300W2606014'),
            'Expected the swapped-in serial number to appear on the Job Schedule Serial Numbers tab.'
        );
        $this->assertFalse(
            $tabSerialNumbers->contains(fn ($sn) => $sn->serial_number === 'DW300W2606010'),
            'The old (swapped-out) serial number belongs to Inventory Receiving, not this job\'s issued list.'
        );

        // QA 29 Nov 2026: riwayat swap wajib membawa SN lama/baru + nomor job (Check Serial Number).
        $history = \App\Models\UnitOnWallHistory::where('action', 'swap')->firstOrFail();
        $this->assertSame('DW300W2606010', $history->metadata['serial_number_before'] ?? null);
        $this->assertSame('DW300W2606014', $history->metadata['serial_number_after'] ?? null);
        $this->assertSame('SBY-IR/26-08/0009', $history->job_schedule_number);
    }
}
