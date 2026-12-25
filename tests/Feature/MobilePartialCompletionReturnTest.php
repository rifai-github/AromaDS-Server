<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Models\JobSchedule;
use App\Models\User;
use App\Services\Operational\JobWebCompletionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class MobilePartialCompletionReturnTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_office')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_center')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->boolean('material_checked')->default(false);
            $table->timestamp('material_checked_at')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->string('building_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('contract_number')->nullable();
            $table->string('quotation_number')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->integer('period')->nullable();
            $table->integer('service_frequency')->nullable();
            $table->string('service_period_type')->nullable();
            $table->integer('service_interval_days')->nullable();
            $table->date('next_service_date')->nullable();
            $table->string('reference_number')->nullable();
            $table->string('job_reference_number')->nullable();
            $table->date('schedule_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->date('ba_date')->nullable();
            $table->string('ba_number')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('status')->nullable();
            $table->string('material_return_status')->nullable();
            $table->foreignId('material_return_id')->nullable();
            $table->timestamp('material_return_at')->nullable();
            $table->foreignId('material_return_by')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->boolean('is_custom')->default(false);
            $table->foreignId('assigned_by')->nullable();
            $table->date('assigned_date')->nullable();
            $table->text('notes')->nullable();
            $table->string('status')->default('assigned');
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('material_issues', function (Blueprint $table) {
            $table->id();
            $table->string('issue_number')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_material_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->foreignId('material_issue_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_issue_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_issue_id')->nullable();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->decimal('quantity', 10, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number')->nullable();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->date('return_date')->nullable();
            $table->string('return_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('returned_by')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_return_id')->nullable();
            $table->foreignId('material_issue_item_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->decimal('quantity', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_receivings', function (Blueprint $table) {
            $table->id();
            $table->string('receiving_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('received_from')->nullable();
            $table->foreignId('received_by_old')->nullable();
            $table->date('receive_date')->nullable();
            $table->date('schedule_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_receiving_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_receiving_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->decimal('quantity', 10, 2)->default(0);
            $table->decimal('quantity_received', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_id')->nullable();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->decimal('quantity_requested', 10, 2)->default(0);
            $table->decimal('quantity_issued', 10, 2)->default(0);
            $table->foreignId('serial_number_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('location_type')->nullable();
            $table->foreignId('location_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->foreignId('inventory_receiving_id')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->decimal('quantity', 10, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->string('movement_type')->nullable();
            $table->decimal('quantity', 10, 2)->default(0);
            $table->date('movement_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->string('reference_type')->nullable();
            $table->string('movement_no')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('job_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('technician_id')->nullable();
            $table->string('job_type')->nullable();
            $table->text('notes')->nullable();
            $table->string('photo_pic')->nullable();
            $table->string('signature_file')->nullable();
            $table->text('signature_data')->nullable();
            $table->string('pic_name')->nullable();
            $table->json('photos')->nullable();
            $table->string('photo_before')->nullable();
            $table->string('photo_after')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('signature_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_team_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('device_info')->nullable();
            $table->string('action')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->string('mac')->nullable();
            $table->json('device_snapshot')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_schedule_unit_id')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_type')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('uploaded_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => 'password',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('teams')->insert([
            'id' => 12,
            'name' => 'Tim Teknisi Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('team_members')->insert([
            'team_id' => 12,
            'user_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        foreach ([
            'rental_details',
            'inventory_movements',
            'warehouse_products',
            'unit_on_walls',
            'serial_numbers',
            'inventory_issuing_items',
            'inventory_issuings',
            'inventory_receiving_items',
            'inventory_receivings',
            'material_return_items',
            'material_returns',
            'material_issue_items',
            'job_assign_material_issues',
            'material_issues',
            'team_members',
            'job_assign_schedules',
            'job_team_locations',
            'job_photos',
            'job_schedule_units',
            'job_reports',
            'job_schedule_room_rentals',
            'job_schedule_room_assignments',
            'job_schedule_rooms',
            'job_schedules',
            'job_advice_rooms',
            'job_advices',
            'warehouses',
            'teams',
            'buildings',
            'branches',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_partial_completion_creates_pending_return_without_receiving_stock_or_releasing_serial_number(): void
    {
        $this->seedPartialCompletionScenario();

        $service = app(JobWebCompletionService::class);
        $job = JobSchedule::findOrFail(10);
        $room = (object) [
            'room_name' => 'VIP ROOM',
            'room_id' => 900,
        ];

        $contextMethod = new ReflectionMethod($service, 'preparePartialCompletionReturnContext');
        $contextMethod->setAccessible(true);
        $returnContext = $contextMethod->invoke($service, $job, collect([$room]), now(), 1);

        $processMethod = new ReflectionMethod($service, 'processPartialCompletionMaterialReturnItems');
        $processMethod->setAccessible(true);
        $processMethod->invoke($service, $job, $room, collect([20]), $returnContext, 1);

        $this->assertDatabaseHas('material_returns', [
            'job_schedule_id' => 10,
            'warehouse_id' => 5,
            'status' => 'pending',
            'returned_by' => null,
            'returned_at' => null,
        ]);

        $this->assertDatabaseHas('inventory_receivings', [
            'reference_no' => 'BDG-IR/26-05/0002',
            'branch_id' => 2,
            'status' => 'pending',
            'receive_date' => null,
        ]);
        $this->assertStringStartsWith('BDG-IRC/', DB::table('inventory_receivings')->value('receiving_number'));

        $this->assertDatabaseHas('inventory_receiving_items', [
            'master_product_id' => 100,
            'quantity' => 1,
            'quantity_received' => 0,
        ]);

        $this->assertDatabaseHas('serial_numbers', [
            'id' => 200,
            'status' => 'pending',
            'location_type' => 'technician',
            'location_id' => 1,
            'inventory_receiving_id' => 1,
        ]);

        $this->assertDatabaseHas('inventory_issuing_items', [
            'id' => 60,
            'serial_number_id' => 200,
        ]);

        $this->assertDatabaseCount('warehouse_products', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_arrival_rejects_job_with_stale_material_checked_before_technician_receives_material(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_schedules')->where('id', 10)->update([
            'type' => 'service_first',
            'status' => 'assign_team',
            'material_checked' => true,
            'material_checked_at' => now()->subMinutes(10),
            'updated_at' => now(),
        ]);
        DB::table('inventory_issuings')->where('id', 55)->update([
            'status' => 'processed',
            'updated_at' => now(),
        ]);
        $request = Request::create('/api/v1/mobile/jobs/10/arrived-at-location', 'POST', [
            'latitude' => -6.1910233,
            'longitude' => 106.7625460,
        ]);
        $request->setUserResolver(fn () => User::find(1));

        $response = app(JobController::class)->arrivedAtLocation($request, 10);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('belum diverifikasi', $payload['message']);
        $this->assertDatabaseHas('job_schedules', [
            'id' => 10,
            'status' => 'assign_team',
            'material_checked' => true,
        ]);
        $this->assertDatabaseMissing('job_team_locations', [
            'job_schedule_id' => 10,
            'action' => 'arrived',
        ]);
    }

    public function test_arrival_rejects_job_whose_rooms_all_moved_to_a_follow_up(): void
    {
        $this->seedPartialCompletionScenario();
        DB::table('job_schedules')->where('id', 10)->update(['status' => 'meninggalkan_lokasi']);
        DB::table('job_schedule_rooms')->where('job_schedule_id', 10)->delete();
        DB::table('job_schedule_rooms')->insert([
            'job_schedule_id' => 10,
            'room_name' => 'VIP ROOM',
            'status' => 'cancelled',
            'notes' => 'Pekerjaan tidak selesai, dipindahkan ke Job baru.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $request = Request::create('/api/v1/mobile/jobs/10/arrived-at-location', 'POST');
        $request->setUserResolver(fn () => User::find(1));

        $response = app(JobController::class)->arrivedAtLocation($request, 10);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('job lanjutan', $response->getContent());
        $this->assertDatabaseHas('job_schedules', ['id' => 10, 'status' => 'meninggalkan_lokasi']);
    }

    public function test_arrival_rejects_assigned_service_job_with_no_material_issue_created_yet(): void
    {
        $this->seedPartialCompletionScenario();

        // Job has already been through "Assign Team" (so the technician's team has access),
        // but "Material Assign" was never run for it: no job_number, no JobAssignMaterialIssue,
        // no MaterialIssue at all. This must NOT be confused with a partial-completion follow-up
        // job (which also has period null/1 and no material_checked, but is tagged via
        // internal_notes) - a brand-new service job must still be blocked.
        DB::table('job_schedules')->where('id', 10)->delete();
        DB::table('job_assign_schedules')->where('id', 20)->delete();
        DB::table('job_assign_material_issues')->where('id', 40)->delete();

        DB::table('job_schedules')->insert([
            'id' => 11,
            'job_number' => null,
            'type' => 'service_first',
            'status' => 'assign_team',
            'period' => 1,
            'building_id' => 10,
            'branch_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 21,
            'job_schedule_id' => 11,
            'team_id' => 12,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $request = Request::create('/api/v1/mobile/jobs/11/arrived-at-location', 'POST', [
            'latitude' => -6.1910233,
            'longitude' => 106.7625460,
        ]);
        $request->setUserResolver(fn () => User::find(1));

        $response = app(JobController::class)->arrivedAtLocation($request, 11);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('Material issue tidak ditemukan', $payload['message']);
        $this->assertDatabaseHas('job_schedules', [
            'id' => 11,
            'status' => 'assign_team',
            'job_number' => null,
        ]);
        $this->assertDatabaseMissing('job_team_locations', [
            'job_schedule_id' => 11,
            'action' => 'arrived',
        ]);
    }

    public function test_partial_completion_keeps_source_job_waiting_and_moves_unfinished_room_to_follow_up(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
            'type' => 'service',
            'material_checked' => true,
            'material_checked_at' => now()->subMinutes(10),
            'period' => 3,
            'schedule_date' => '2026-08-05',
            'service_frequency' => 1,
            'service_period_type' => '1 Bulan 1x',
            'service_interval_days' => 30,
            'next_service_date' => '2026-09-03',
            'reference_number' => 'BDG-JA/26-05/0002',
            'job_reference_number' => 'BDG-JA/26-05/0002',
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 90,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 80,
                'room_name' => 'OFFICE ROOM',
                'room_id' => 800,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 91,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 81,
                'room_name' => 'VIP ROOM',
                'room_id' => 900,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $controller = app(JobController::class);
        $job = JobSchedule::findOrFail(10);

        $method = new ReflectionMethod($controller, 'handleCannotCompleteAllRooms');
        $method->setAccessible(true);
        $method->invoke($controller, $job, now());

        $this->assertDatabaseHas('job_schedules', [
            'id' => 10,
            'status' => 'meninggalkan_lokasi',
        ]);
        $this->assertNull(DB::table('job_schedules')->where('id', 10)->value('completed_at'));

        $this->assertDatabaseHas('job_schedule_rooms', [
            'id' => 91,
            'status' => 'cancelled',
            'material_return_status' => 'pending',
        ]);

        $followUpJob = DB::table('job_schedules')
            ->where('id', '!=', 10)
            ->where('job_advice_id', 70)
            ->first();

        $this->assertNotNull($followUpJob);
        $this->assertSame('new_job', $followUpJob->status);
        $this->assertSame(3, (int) $followUpJob->period);
        $this->assertSame('2026-08-05', \Illuminate\Support\Carbon::parse($followUpJob->schedule_date)->toDateString());
        $this->assertSame(3, (int) JobSchedule::findOrFail($followUpJob->id)->invoice_period);
        $this->assertSame(1, (int) $followUpJob->service_frequency);
        $this->assertSame('1 Bulan 1x', $followUpJob->service_period_type);
        $this->assertSame(30, (int) $followUpJob->service_interval_days);
        $this->assertSame('BDG-JA/26-05/0002', $followUpJob->reference_number);
        $this->assertFalse((bool) $followUpJob->material_checked);
        $this->assertNull($followUpJob->material_checked_at);

        $this->assertDatabaseHas('job_schedule_rooms', [
            'job_schedule_id' => $followUpJob->id,
            'job_advice_room_id' => 81,
            'room_name' => 'VIP ROOM',
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('material_returns', [
            'job_schedule_id' => 10,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('inventory_receivings', [
            'reference_no' => 'BDG-IR/26-05/0002',
            'status' => 'pending',
        ]);
    }

    public function test_partial_completion_does_not_mark_completed_sibling_job_as_left_location(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
            'type' => 'Install (IR)',
            'building_name' => 'Gedung Cabang B 110526',
            'reference_number' => 'BDG-JA/26-05/0012',
            'job_reference_number' => 'BDG-JA/26-05/0012',
        ]);

        DB::table('job_schedules')->insert([
            'id' => 11,
            'job_number' => 'BDG-IR/26-05/0002',
            'type' => 'Install (IR)',
            'status' => 'teknisi_selesai_pengerjaan',
            'job_advice_id' => 70,
            'building_id' => 10,
            'building_name' => 'Gedung Cabang B 110526',
            'branch_id' => 1,
            'reference_number' => 'BDG-JA/26-05/0012',
            'job_reference_number' => 'BDG-JA/26-05/0012',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 90,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 80,
                'room_name' => 'Ruang Mawar',
                'room_id' => 800,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 91,
                'job_schedule_id' => 11,
                'job_advice_room_id' => 81,
                'room_name' => 'Ruang Melati',
                'room_id' => 900,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $controller = app(JobController::class);

        $method = new ReflectionMethod($controller, 'handleCannotCompleteAllRooms');
        $method->setAccessible(true);
        $method->invoke($controller, JobSchedule::findOrFail(10), now());

        $this->assertDatabaseHas('job_schedules', [
            'id' => 10,
            'status' => 'meninggalkan_lokasi',
        ]);
        $this->assertDatabaseHas('job_schedule_rooms', [
            'id' => 90,
            'status' => 'cancelled',
        ]);

        $this->assertDatabaseHas('job_schedules', [
            'id' => 11,
            'status' => 'teknisi_selesai_pengerjaan',
        ]);
        $this->assertDatabaseHas('job_schedule_rooms', [
            'id' => 91,
            'status' => 'completed',
        ]);
        $this->assertDatabaseMissing('material_returns', [
            'job_schedule_id' => 11,
        ]);
    }

    public function test_partial_completion_verification_saves_pic_photo_signature_and_pic_name(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
            'type' => 'service',
            'ba_date' => now()->toDateString(),
            'ba_number' => 'BA-TEST-001',
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 90,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 80,
                'room_name' => 'OFFICE ROOM',
                'room_id' => 800,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 91,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 81,
                'room_name' => 'VIP ROOM',
                'room_id' => 900,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $request = Request::create('/api/v1/mobile/jobs/10/verify', 'POST', [
            'pic_name' => 'Bapak Client',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
            'notes' => 'Tidak semua ruangan selesai.',
            'cannot_complete_all_rooms' => '1',
        ], [], [
            'pic_photo' => UploadedFile::fake()->image('pic.jpg'),
        ]);

        $response = app(JobController::class)->verifyJob($request, 10);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $payload['status']);
        $this->assertSame('meninggalkan_lokasi', $payload['data']['job_status']);

        $report = DB::table('job_reports')->where('job_schedule_id', 10)->first();
        $this->assertNotNull($report);
        $this->assertSame('Bapak Client', $report->pic_name);
        $this->assertNotEmpty($report->photo_pic);
        $this->assertNotEmpty($report->signature_file);

        $this->assertDatabaseHas('job_photos', [
            'job_schedule_id' => 10,
            'photo_type' => 'PIC Photo',
            'photo_path' => $report->photo_pic,
        ]);
        $this->assertDatabaseHas('job_photos', [
            'job_schedule_id' => 10,
            'photo_type' => 'Digital Signature',
            'photo_path' => $report->signature_file,
        ]);
    }

    /** Training teknisi 16 Des 2026: "Simpan PIC" sebelum kerja tidak menutup job dan tidak membuat BA. */
    public function test_pic_saved_before_work_keeps_the_job_open_and_is_used_by_verification(): void
    {
        $this->seedPartialCompletionScenario();
        DB::table('job_advices')->insert(['id' => 70, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('job_advice_rooms')->insert(['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('job_schedules')->where('id', 10)->update(['job_advice_id' => 70, 'status' => 'teknisi_tiba_dilokasi', 'type' => 'service']);
        DB::table('job_schedule_rooms')->insert([
            'id' => 90, 'job_schedule_id' => 10, 'job_advice_room_id' => 80, 'room_name' => 'OFFICE ROOM', 'room_id' => 800,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = app(JobController::class)->savePic(Request::create('/api/v1/mobile/jobs/10/pic', 'POST', [
            'pic_name' => 'Bapak Client',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], ['pic_photo' => UploadedFile::fake()->image('pic.jpg')]), 10);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['data']['has_photo']);
        $job = DB::table('job_schedules')->find(10);
        $this->assertSame('teknisi_tiba_dilokasi', $job->status);
        $this->assertNull($job->ba_date);
        $this->assertNull($job->ba_number);
        $saved = DB::table('job_reports')->where('job_schedule_id', 10)->first();
        $this->assertNull($saved->completed_at);

        // Simpan ulang tanpa foto/TTD baru tidak menghapus yang lama.
        app(JobController::class)->savePic(Request::create('/api/v1/mobile/jobs/10/pic', 'POST', ['pic_name' => 'Ibu Client']), 10);
        $this->assertSame($saved->photo_pic, DB::table('job_reports')->where('job_schedule_id', 10)->value('photo_pic'));

        $verify = app(JobController::class)->verifyJob(Request::create('/api/v1/mobile/jobs/10/verify', 'POST', [
            'pic_name' => 'Ibu Client', 'cannot_complete_all_rooms' => '1',
        ]), 10);
        $this->assertSame(200, $verify->getStatusCode(), $verify->getContent());
        $report = DB::table('job_reports')->where('job_schedule_id', 10)->first();
        $this->assertSame($saved->photo_pic, $report->photo_pic);
        $this->assertSame($saved->signature_file, $report->signature_file);
        $this->assertNotNull($report->completed_at);
        $this->assertNotNull(DB::table('job_schedules')->where('id', 10)->value('ba_date'));
    }

    public function test_sibling_room_verified_separately_reuses_same_ba_number(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
            'type' => 'Install (IR)',
            'ba_date' => null,
            'ba_number' => null,
        ]);

        DB::table('job_schedules')->insert([
            'id' => 11,
            'job_number' => 'BDG-IR/26-05/0002',
            'type' => 'Install (IR)',
            'status' => 'in_progress',
            'job_advice_id' => 70,
            'building_id' => 10,
            'building_name' => 'Gedung Cabang B 110526',
            'branch_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 21,
            'job_schedule_id' => 11,
            'team_id' => 12,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 90,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 80,
                'room_name' => 'Ruang Mawar',
                'room_id' => 800,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                // Not completed yet when job 10 finishes, so job 10's sibling
                // cascade must skip it — it only gets its ba_number when its
                // own room is completed and it goes through verifyJob() on
                // its own, later.
                'id' => 91,
                'job_schedule_id' => 11,
                'job_advice_room_id' => 81,
                'room_name' => 'Ruang Melati',
                'room_id' => 900,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('job_photos')->insert([
            [
                'job_schedule_id' => 10,
                'job_schedule_room_id' => 90,
                'photo_path' => 'job-verifications/before-90.jpg',
                'photo_type' => 'Before Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'job_schedule_id' => 10,
                'job_schedule_room_id' => 90,
                'photo_path' => 'job-verifications/after-90.jpg',
                'photo_type' => 'After Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $requestOne = Request::create('/api/v1/mobile/jobs/10/verify', 'POST', [
            'pic_name' => 'Bapak Client',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], [
            'pic_photo' => UploadedFile::fake()->image('pic.jpg'),
        ]);

        $responseOne = app(JobController::class)->verifyJob($requestOne, 10);
        $this->assertSame(200, $responseOne->getStatusCode(), $responseOne->getContent());

        $jobTen = DB::table('job_schedules')->where('id', 10)->first();
        $this->assertSame('done_job', $jobTen->status);
        $this->assertNotEmpty($jobTen->ba_number);

        $jobElevenBefore = DB::table('job_schedules')->where('id', 11)->first();
        $this->assertNull($jobElevenBefore->ba_number);

        // Technician now finishes room 11's own work and verifies it in a
        // separate request — job 10 is already 'done_job' by this point, so
        // the old code path (no cross-sibling BA lookup) would mint a brand
        // new, DIFFERENT ba_number for job 11 here: the "2 BA for 1 job" bug.
        DB::table('job_schedule_rooms')->where('id', 91)->update(['status' => 'completed']);

        DB::table('job_photos')->insert([
            [
                'job_schedule_id' => 11,
                'job_schedule_room_id' => 91,
                'photo_path' => 'job-verifications/before-91.jpg',
                'photo_type' => 'Before Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'job_schedule_id' => 11,
                'job_schedule_room_id' => 91,
                'photo_path' => 'job-verifications/after-91.jpg',
                'photo_type' => 'After Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $requestTwo = Request::create('/api/v1/mobile/jobs/11/verify', 'POST', [
            'pic_name' => 'Bapak Client',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], [
            'pic_photo' => UploadedFile::fake()->image('pic.jpg'),
        ]);

        $responseTwo = app(JobController::class)->verifyJob($requestTwo, 11);
        $this->assertSame(200, $responseTwo->getStatusCode(), $responseTwo->getContent());

        $jobEleven = DB::table('job_schedules')->where('id', 11)->first();
        $this->assertSame('done_job', $jobEleven->status);
        $this->assertSame(
            $jobTen->ba_number,
            $jobEleven->ba_number,
            'Sibling room verified separately must reuse the same BA number, not mint a second one.'
        );
    }

    /**
     * Item 21 (MARS-CSR/26-12/0001): sibling 52381 became done_job through the verifyJob
     * cascade without any job_reports row, so its job detail had no PIC/TTD.
     */
    public function test_sibling_closed_by_verify_job_cascade_gets_the_visit_report(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert(['id' => 70, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 82, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
            'type' => 'Install (IR)',
        ]);
        DB::table('job_schedules')->insert([
            [
                'id' => 11, 'job_number' => 'BDG-IR/26-05/0002', 'type' => 'Install (IR)', 'status' => 'teknisi_selesai_pengerjaan',
                'job_advice_id' => 70, 'building_id' => 10, 'branch_id' => 1, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                // Its own room is still pending: the cascade must leave it open and report-less.
                'id' => 12, 'job_number' => 'BDG-IR/26-05/0002', 'type' => 'Install (IR)', 'status' => 'in_progress',
                'job_advice_id' => 70, 'building_id' => 10, 'branch_id' => 1, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('job_schedule_rooms')->insert([
            ['id' => 90, 'job_schedule_id' => 10, 'job_advice_room_id' => 80, 'room_name' => 'Office', 'room_id' => 800, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 91, 'job_schedule_id' => 11, 'job_advice_room_id' => 81, 'room_name' => 'Receptionis', 'room_id' => 801, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 92, 'job_schedule_id' => 12, 'job_advice_room_id' => 82, 'room_name' => 'Toilet', 'room_id' => 802, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_photos')->insert([
            ['job_schedule_id' => 10, 'job_schedule_room_id' => 90, 'photo_path' => 'job-verifications/before-90.jpg', 'photo_type' => 'Before Work', 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_id' => 10, 'job_schedule_room_id' => 90, 'photo_path' => 'job-verifications/after-90.jpg', 'photo_type' => 'After Work', 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_id' => 11, 'job_schedule_room_id' => 91, 'photo_path' => 'job-verifications/before-91.jpg', 'photo_type' => 'Before Work', 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_id' => 11, 'job_schedule_room_id' => 91, 'photo_path' => 'job-verifications/after-91.jpg', 'photo_type' => 'After Work', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $request = Request::create('/api/v1/mobile/jobs/10/verify', 'POST', [
            'pic_name' => 'Ibu Mars',
            'notes' => 'Semua ruangan beres.',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], [
            'pic_photo' => UploadedFile::fake()->image('pic.jpg'),
        ]);

        $response = app(JobController::class)->verifyJob($request, 10);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $this->assertSame('done_job', DB::table('job_schedules')->where('id', 11)->value('status'));

        $own = DB::table('job_reports')->where('job_schedule_id', 10)->first();
        $sibling = DB::table('job_reports')->where('job_schedule_id', 11)->first();

        $this->assertNotNull($sibling, 'The cascaded sibling must not end up done_job without a job report.');
        $this->assertSame('Ibu Mars', $sibling->pic_name);
        $this->assertSame($own->photo_pic, $sibling->photo_pic);
        $this->assertSame($own->signature_file, $sibling->signature_file);
        $this->assertSame($own->signature_data, $sibling->signature_data);
        $this->assertSame('Semua ruangan beres.', $sibling->notes);
        $this->assertSame('Install (IR)', $sibling->job_type);
        $this->assertSame('job-verifications/before-91.jpg', $sibling->photo_before, 'Before/after stay the sibling room\'s own.');
        $this->assertSame('job-verifications/after-91.jpg', $sibling->photo_after);

        $this->assertNull(DB::table('job_reports')->where('job_schedule_id', 12)->first());
        $this->assertSame('in_progress', DB::table('job_schedules')->where('id', 12)->value('status'));
    }

    /** Pak Hengky 17 Des 2026 18.26 (JKT-CSR/26-12/0529): satu kunjungan, satu ruangan selesai, satu pindah. */
    #[\PHPUnit\Framework\Attributes\DataProvider('tappedScheduleProvider')]
    public function test_partial_completion_closes_the_finished_schedule_of_the_same_visit(int $tapped): void
    {
        $this->seedPartialCompletionScenario();
        $now = ['created_at' => now(), 'updated_at' => now()];

        DB::table('job_advices')->insert(['id' => 70] + $now);
        DB::table('job_advice_rooms')->insert([['id' => 80, 'job_advice_id' => 70] + $now, ['id' => 81, 'job_advice_id' => 70] + $now]);
        DB::table('job_schedules')->where('id', 10)->update(['job_advice_id' => 70, 'status' => 'in_progress', 'type' => 'Install (IR)']);
        DB::table('job_schedules')->insert(['id' => 11, 'job_number' => 'BDG-IR/26-05/0002', 'type' => 'Install (IR)', 'status' => 'in_progress', 'job_advice_id' => 70, 'building_id' => 10, 'branch_id' => 1] + $now);
        DB::table('job_schedule_rooms')->insert([
            ['id' => 90, 'job_schedule_id' => 10, 'job_advice_room_id' => 80, 'room_name' => 'Ruang Komisaris', 'room_id' => 800, 'status' => 'completed'] + $now,
            ['id' => 91, 'job_schedule_id' => 11, 'job_advice_room_id' => 81, 'room_name' => 'Private Room', 'room_id' => 801, 'status' => 'pending'] + $now,
        ]);
        DB::table('job_assign_schedules')->insert(['id' => 21, 'job_schedule_id' => 11, 'team_id' => 12, 'status' => 'assigned'] + $now);
        foreach (['Before Work', 'After Work'] as $type) {
            DB::table('job_photos')->insert(['job_schedule_id' => 10, 'job_schedule_room_id' => 90, 'photo_path' => "job-verifications/{$type}.jpg", 'photo_type' => $type] + $now);
        }

        $response = app(JobController::class)->verifyJob(Request::create("/api/v1/mobile/jobs/{$tapped}/verify", 'POST', [
            'pic_name' => 'Bapak Patra',
            'cannot_complete_all_rooms' => '1',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], ['pic_photo' => UploadedFile::fake()->image('pic.jpg')]), $tapped);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame('done_job', DB::table('job_schedules')->where('id', 10)->value('status'));
        $this->assertNotNull(DB::table('job_schedules')->where('id', 10)->value('ba_number'));
        $this->assertSame('Bapak Patra', DB::table('job_reports')->where('job_schedule_id', 10)->value('pic_name'));
        $this->assertSame('meninggalkan_lokasi', DB::table('job_schedules')->where('id', 11)->value('status'));
        $this->assertSame('cancelled', DB::table('job_schedule_rooms')->where('id', 91)->value('status'));
        $this->assertSame($tapped, json_decode($response->getContent(), true)['data']['job_schedule_id']);
    }

    public static function tappedScheduleProvider(): array
    {
        return ['kartu yang selesai' => [10], 'kartu yang ruangannya pindah' => [11]];
    }

    public function test_csr_final_verification_waits_until_ir_is_done_job(): void
    {
        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            'id' => 80,
            'job_advice_id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_schedules')->insert([
            [
                'id' => 20,
                'job_advice_id' => 70,
                'job_number' => 'JKT-IR/26-06/0001',
                'type' => 'install',
                'status' => 'teknisi_selesai_pengerjaan',
                'ba_date' => null,
                'ba_number' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 21,
                'job_advice_id' => 70,
                'job_number' => 'JKT-CSR/26-06/0001',
                'type' => 'service_first',
                'status' => 'in_progress',
                'ba_date' => now()->toDateString(),
                'ba_number' => 'BA-CSR-001',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 209,
                'job_schedule_id' => 20,
                'job_advice_room_id' => 80,
                'room_name' => 'Lobby',
                'room_id' => 800,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 210,
                'job_schedule_id' => 21,
                'job_advice_room_id' => 80,
                'room_name' => 'Lobby',
                'room_id' => 800,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 21,
            'job_schedule_id' => 21,
            'team_id' => 12,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_photos')->insert([
            [
                'job_schedule_id' => 21,
                'job_schedule_room_id' => 210,
                'photo_type' => 'Before Work',
                'photo_path' => 'job-verifications/csr-before.jpg',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'job_schedule_id' => 21,
                'job_schedule_room_id' => 210,
                'photo_type' => 'After Work',
                'photo_path' => 'job-verifications/csr-after.jpg',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $request = Request::create('/api/v1/mobile/jobs/21/verify', 'POST', [
            'pic_name' => 'Bapak Client',
            'signature' => 'data:image/png;base64,'.base64_encode('test-signature'),
        ], [], [
            'pic_photo' => UploadedFile::fake()->image('pic.jpg'),
        ]);

        $response = app(JobController::class)->verifyJob($request, 21);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('JKT-IR/26-06/0001', $payload['message']);
        $this->assertDatabaseHas('job_schedules', [
            'id' => 21,
            'status' => 'in_progress',
        ]);
    }

    public function test_partial_completion_final_verification_waits_until_follow_up_is_suspend_or_dpf(): void
    {
        $this->seedPartialCompletionScenario();

        DB::table('job_advices')->insert([
            'id' => 70,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 81, 'job_advice_id' => 70, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('job_schedules')->where('id', 10)->update([
            'job_advice_id' => 70,
            'status' => 'in_progress',
        ]);

        DB::table('job_schedule_rooms')->insert([
            [
                'id' => 90,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 80,
                'room_name' => 'OFFICE ROOM',
                'room_id' => 800,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 91,
                'job_schedule_id' => 10,
                'job_advice_room_id' => 81,
                'room_name' => 'VIP ROOM',
                'room_id' => 900,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $controller = app(JobController::class);

        $partialMethod = new ReflectionMethod($controller, 'handleCannotCompleteAllRooms');
        $partialMethod->setAccessible(true);
        $partialMethod->invoke($controller, JobSchedule::findOrFail(10), now());

        $validateMethod = new ReflectionMethod($controller, 'validateJobReadyForMobileCompletion');
        $validateMethod->setAccessible(true);

        $waitingResult = $validateMethod->invoke($controller, JobSchedule::findOrFail(10));
        $this->assertFalse($waitingResult['ok']);
        $this->assertStringContainsString('Selesaikan job lanjutannya dulu', $waitingResult['message']);

        $followUpJob = DB::table('job_schedules')
            ->where('id', '!=', 10)
            ->where('job_advice_id', 70)
            ->first();

        DB::table('job_schedules')->where('id', $followUpJob->id)->update([
            'status' => 'suspend',
            'updated_at' => now(),
        ]);

        DB::table('job_photos')->insert([
            [
                'job_schedule_id' => 10,
                'job_schedule_room_id' => 90,
                'photo_path' => 'before.jpg',
                'photo_type' => 'Before Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'job_schedule_id' => 10,
                'job_schedule_room_id' => 90,
                'photo_path' => 'after.jpg',
                'photo_type' => 'After Work',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $readyResult = $validateMethod->invoke($controller, JobSchedule::findOrFail(10));
        $this->assertTrue($readyResult['ok']);
    }

    /**
     * Topan 24 Des 2026, MARS-CSR/27-01/0005: satu ruangan berisi ADS 108 (qty 2) dan W600. APK
     * mencatat selesai per rental, jadi hanya rental yang belum selesai yang dipindah dan diretur.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('finishedRentalProvider')]
    public function test_partial_completion_of_one_rental_leaves_the_finished_rental_behind(int $finished, int $pending, array $returned): void
    {
        $this->seedPartialCompletionScenario();
        Schema::table('job_advice_rooms', fn (Blueprint $table) => $table->foreignId('rental_product_id')->nullable());
        Schema::table('material_issue_items', fn (Blueprint $table) => $table->text('notes')->nullable());
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_rental_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('job_advices')->insert(['id' => 70]);
        DB::table('job_advice_rooms')->insert([
            ['id' => 80, 'job_advice_id' => 70, 'rental_product_id' => 108],
            ['id' => 81, 'job_advice_id' => 70, 'rental_product_id' => 600],
        ]);
        DB::table('rental_details')->insert([
            ['id' => 37, 'master_rental_id' => 108],
            ['id' => 39, 'master_rental_id' => 108],
            ['id' => 1026, 'master_rental_id' => 600],
            ['id' => 1028, 'master_rental_id' => 600],
        ]);
        DB::table('job_schedules')->where('id', 10)->update(['type' => 'service', 'job_advice_id' => 70, 'status' => 'in_progress']);
        DB::table('job_schedule_rooms')->insert([
            ['id' => 60, 'job_schedule_id' => 10, 'job_advice_room_id' => 80, 'room_name' => 'GUDANG III', 'room_id' => 900, 'status' => $finished === 80 ? 'completed' : 'pending', 'notes' => null],
            ['id' => 61, 'job_schedule_id' => 10, 'job_advice_room_id' => 81, 'room_name' => 'GUDANG III', 'room_id' => 900, 'status' => $finished === 81 ? 'completed' : 'pending', 'notes' => 'Mobile rental-level tracking'],
        ]);
        DB::table('job_schedule_room_rentals')->insert([
            ['job_schedule_room_id' => 60, 'job_advice_room_id' => 80, 'is_primary' => true],
            ['job_schedule_room_id' => 60, 'job_advice_room_id' => 81, 'is_primary' => false],
            ['job_schedule_room_id' => 61, 'job_advice_room_id' => 81, 'is_primary' => false],
        ]);

        // [id, produk, qty, rental detail]: Cleaner (561) dan Amberwood 100 ml (20) dipakai kedua rental.
        foreach ([[91, 561, 2, 37], [92, 20, 2, 39], [93, 561, 1, 1026], [94, 20, 1, 1028], [95, 23, 1, 1028]] as [$id, $product, $qty, $detail]) {
            DB::table('material_issue_items')->insert([
                'id' => $id, 'material_issue_id' => 30, 'job_assign_schedule_id' => 20, 'product_id' => $product,
                'room_name' => 'GUDANG III', 'quantity' => $qty, 'notes' => "Room: GUDANG III, Rental: X, RentalDetailID: {$detail}, RoomID: 900",
            ]);
            DB::table('inventory_issuing_items')->insert([
                'id' => $id, 'inventory_issuing_id' => 55, 'job_assign_schedule_id' => 20, 'product_id' => $product,
                'room_name' => 'GUDANG III', 'quantity_requested' => $qty, 'quantity_issued' => $qty,
            ]);
        }

        app(JobWebCompletionService::class)->handlePartialCompletion(JobSchedule::findOrFail(10), now(), 1);

        $followUp = JobSchedule::where('internal_notes', 'like', 'Lanjutan dari Job BDG-IR/26-05/0002%')->sole();
        $this->assertSame([$pending], $followUp->jobScheduleRooms()->with('rentals')->get()
            ->flatMap(fn ($room) => $room->rentals->pluck('job_advice_room_id'))->all());
        $this->assertSame('completed', DB::table('job_schedule_rooms')->where('job_schedule_id', 10)->where('job_advice_room_id', $finished)->value('status'));

        foreach (['inventory_receiving_items' => 'master_product_id', 'material_return_items' => 'product_id'] as $table => $column) {
            $this->assertEquals($returned, DB::table($table)->orderBy('id')->get()->map(fn ($row) => [(int) $row->{$column}, (int) $row->quantity])->all(), $table);
        }
    }

    public static function finishedRentalProvider(): array
    {
        return [
            'W600 selesai, ADS 108 belum' => [81, 80, [[561, 2], [20, 2]]],
            'ADS 108 selesai, W600 belum' => [80, 81, [[561, 1], [20, 1], [23, 1]]],
        ];
    }

    private function seedPartialCompletionScenario(): void
    {
        DB::table('branches')->insert([
            [
                'id' => 1,
                'code' => 'JKT',
                'name' => 'Jakarta Branch',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'code' => 'BDG',
                'name' => 'Bandung Branch',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('buildings')->insert([
            'id' => 10,
            'branch_id' => 1,
            'name' => 'Spektrum Biologi I',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('warehouses')->insert([
            'id' => 5,
            'name' => 'Warehouse Bandung',
            'branch_id' => 2,
            'is_active' => true,
            'is_center' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_schedules')->insert([
            'id' => 10,
            'job_number' => 'BDG-IR/26-05/0002',
            'type' => 'Install (IR)',
            'status' => 'meninggalkan_lokasi',
            'building_id' => 10,
            'branch_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 10,
            'team_id' => 12,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'BDG-MA/26-05/0002',
            'warehouse_id' => 5,
            'status' => 'issued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 50,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 100,
            'room_name' => 'VIP ROOM',
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('inventory_issuings')->insert([
            'id' => 55,
            'issuing_number' => 'BDG-WI/26-05/0002',
            'reference_no' => 'BDG-MA/26-05/0002',
            'warehouse_id' => 5,
            'status' => 'sent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('inventory_issuing_items')->insert([
            'id' => 60,
            'inventory_issuing_id' => 55,
            'job_assign_schedule_id' => 20,
            'product_id' => 100,
            'room_name' => 'VIP ROOM',
            'quantity_requested' => 1,
            'quantity_issued' => 1,
            'serial_number_id' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('serial_numbers')->insert([
            'id' => 200,
            'serial_number' => 'C100B0526002',
            'status' => 'on_hand',
            'location_type' => 'technician',
            'location_id' => 1,
            'master_product_id' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
