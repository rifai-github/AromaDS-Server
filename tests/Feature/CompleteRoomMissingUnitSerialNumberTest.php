<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Http\Controllers\Api\Mobile\MaterialVerificationController;
use App\Models\InventoryIssuing;
use App\Models\InventoryIssuingItem;
use App\Models\JobAdvice;
use App\Models\JobAssignMaterialIssue;
use App\Models\JobAssignSchedule;
use App\Models\JobSchedule;
use App\Models\MasterProduct;
use App\Models\MaterialIssue;
use App\Models\ProductCategory;
use App\Models\SerialNumber;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Covers the bug reported by the client: a room with multiple serialized
 * products (e.g. unit + refill) only required ONE serial number scan from
 * the technician before the whole room was marked "completed". The unit's
 * SN was never actually verified in the field, yet autoCreateUnitOnWall()
 * later treated it as installed based on the warehouse issuing record alone.
 *
 * getMissingUnitSerialNumbersForRoom() is the gate added to completeRoom()
 * to close that gap: it diffs is_unit products issued for the room against
 * what's actually been scanned into job_schedule_units.
 */
class CompleteRoomMissingUnitSerialNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
            $table->string('material_issue_number')->nullable();
            $table->boolean('material_checked')->nullable();
            $table->timestamp('material_checked_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->foreignId('unit_id')->nullable();
            $table->foreignId('unit_on_wall_id')->nullable();
            $table->string('mac')->nullable();
            $table->string('device_type')->nullable();
            $table->string('device_name')->nullable();
            $table->json('device_snapshot')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->string('photo_path')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('location_type')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_unit')->default(false);
            $table->boolean('has_serial_number')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->string('unit')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_issues', function (Blueprint $table) {
            $table->id();
            $table->string('issue_number')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_issue_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_issue_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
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

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->date('issue_date')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('serial_number_id')->nullable();
            $table->string('room_name')->nullable();
            $table->integer('quantity_requested')->default(0);
            $table->integer('quantity_issued')->default(0);
            $table->integer('quantity_received')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_issuing_item_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_item_id');
            $table->foreignId('serial_number_id');
            $table->integer('unit_index')->default(1);
            $table->unsignedInteger('quantity')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_unit')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->unsignedBigInteger('rental_product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id')->nullable();
            $table->string('item_type')->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->unsignedBigInteger('product_type_id')->nullable();
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->integer('service_frequency_multiplier')->nullable();
            $table->integer('quantity')->nullable();
            $table->integer('bom_rental_qty')->nullable();
            $table->boolean('auto_expand')->default(false);
            $table->string('unit')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->decimal('quantity', 12, 2)->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->string('movement_type')->nullable();
            $table->decimal('quantity', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->date('movement_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->string('reference_type')->nullable();
            $table->string('movement_no')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('action')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('changed_fields')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('page_name')->nullable();
            $table->string('module_name')->nullable();
            $table->timestamps();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('serial_number_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('unit_on_walls');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('warehouse_products');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('users');
        Schema::dropIfExists('rental_details');
        Schema::dropIfExists('job_advice_rooms');
        Schema::dropIfExists('product_types');
        Schema::dropIfExists('inventory_issuing_item_serials');
        Schema::dropIfExists('inventory_issuing_items');
        Schema::dropIfExists('inventory_issuings');
        Schema::dropIfExists('job_assign_material_issues');
        Schema::dropIfExists('job_assign_schedules');
        Schema::dropIfExists('material_issues');
        Schema::dropIfExists('material_issue_items');
        Schema::dropIfExists('master_products');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('serial_numbers');
        Schema::dropIfExists('job_schedule_units');
        Schema::dropIfExists('job_schedules');
        Schema::dropIfExists('job_advices');

        parent::tearDown();
    }

    private function invokeGetMissingUnitSerialNumbersForRoom(JobSchedule $job, int $roomId, ?string $roomName): array
    {
        $controller = app(JobController::class);
        $method = new \ReflectionMethod($controller, 'getMissingUnitSerialNumbersForRoom');
        $method->setAccessible(true);

        return $method->invoke($controller, $job, $roomId, $roomName);
    }

    private function invokeRequiredUnitSlotCountForRoom(JobSchedule $job, $room, ?string $roomName): int
    {
        $controller = app(JobController::class);
        $method = new \ReflectionMethod($controller, 'requiredUnitSlotCountForRoom');
        $method->setAccessible(true);

        return $method->invoke($controller, $job, $room, $roomName, null);
    }

    public function test_room_with_unit_and_refill_reports_missing_unit_when_only_refill_was_scanned(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'JKT-IF/26-06/0001',
            'type' => 'install_free',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $refillCategory = ProductCategory::create(['code' => 'REF', 'name' => 'Refill', 'is_unit' => false]);

        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);
        $refillProduct = MasterProduct::create(['product_category_id' => $refillCategory->id, 'name' => 'Fragrance Amberwood Sport Mix 100 ml']);

        $unitSn = SerialNumber::create(['serial_number' => 'DW300B2606039', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $refillSn = SerialNumber::create(['serial_number' => 'AMBERW100001', 'master_product_id' => $refillProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'JKT-MI/26-06/0008', 'status' => 'issued']);

        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'JKT-WI/26-06/0007',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $unitSn->id,
            'room_name' => 'Studio 1',
        ]);
        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $refillProduct->id,
            'serial_number_id' => $refillSn->id,
            'room_name' => 'Studio 1',
        ]);

        // Technician only scanned the refill's SN, never the unit's.
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => 410,
            'mac' => 'AMBERW100001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, 410, 'Studio 1');

        $this->assertArrayHasKey('DW300B2606039', $missing);
        $this->assertArrayNotHasKey('AMBERW100001', $missing);
    }

    public function test_room_reports_no_missing_unit_once_unit_serial_is_scanned(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'JKT-IF/26-06/0001',
            'type' => 'install_free',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);
        $unitSn = SerialNumber::create(['serial_number' => 'DW300B2606039', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'JKT-MI/26-06/0008', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'JKT-WI/26-06/0007',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $unitSn->id,
            'room_name' => 'Studio 1',
        ]);

        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => 410,
            'mac' => 'DW300B2606039',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, 410, 'Studio 1');

        $this->assertSame([], $missing);
    }

    public function test_qty_two_unit_item_requires_both_serial_links_before_room_can_complete(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-07/0063',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser 303']);
        $rentalId = 6301;

        \DB::table('rental_details')->insert([
            'master_rental_id' => $rentalId,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $rentalId,
            'room_name' => 'Ruang 1 Room 1 Rental QTY 2',
            'quantity' => 2,
        ]);

        $firstSn = SerialNumber::create(['serial_number' => 'DIFF3030021', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $secondSn = SerialNumber::create(['serial_number' => 'DIFF3030022', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-07/0063', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-07/0063',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        $item = InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $firstSn->id,
            'room_name' => $room->room_name,
            'quantity_requested' => 2,
            'quantity_issued' => 2,
        ]);

        \DB::table('inventory_issuing_item_serials')->insert([
            [
                'inventory_issuing_item_id' => $item->id,
                'serial_number_id' => $firstSn->id,
                'unit_index' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'inventory_issuing_item_id' => $item->id,
                'serial_number_id' => $secondSn->id,
                'unit_index' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => $firstSn->serial_number,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missingAfterOneScan = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, $room->room_name);
        $this->assertArrayHasKey('Diffuser (x1)', $missingAfterOneScan);

        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => $secondSn->serial_number,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame([], $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, $room->room_name));
    }

    /**
     * QA 6 Sep 2026, SBY-IR/26-09/0006: the warehouse issued TWO Diffusers for a
     * qty-2 room (SBY-WI/26-09/0016, quantity_requested/issued/received = 2) but
     * only ONE of them was ever registered as a serial number on the row. The
     * requirement used to be capped at the number of linked serials, so the room
     * asked for a single scan and closed on it - the technician could not tell
     * which of the two units was already on the wall, and the second one was never
     * recorded. Cap at the quantity the row says was issued instead.
     */
    public function test_required_unit_count_follows_issued_quantity_when_a_serial_was_not_registered(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-09/0006',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);
        $rentalId = 6309;

        \DB::table('rental_details')->insert([
            'master_rental_id' => $rentalId,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $rentalId,
            'room_name' => 'Ruang Ganti Rental Qty 2',
            'quantity' => 2,
        ]);

        // Only the first of the two issued units made it into the serial master.
        $registeredSn = SerialNumber::create(['serial_number' => 'DW300B2606024', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-09/0015', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-09/0016',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        $item = InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $registeredSn->id,
            'room_name' => $room->room_name,
            'quantity_requested' => 2,
            'quantity_issued' => 2,
            'quantity_received' => 2,
        ]);

        \DB::table('inventory_issuing_item_serials')->insert([
            'inventory_issuing_item_id' => $item->id,
            'serial_number_id' => $registeredSn->id,
            'unit_index' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => $registeredSn->serial_number,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertArrayHasKey(
            'Diffuser (x1)',
            $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, $room->room_name),
            'Two units were issued, so scanning one of them must not be enough to close the room.'
        );

        // The second unit is not in the serial master at all - the technician scans
        // the code off the box, and the unknown-scan tolerance credits it.
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => 'DW300B2606022',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            [],
            $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, $room->room_name)
        );
    }

    /**
     * The slot count the room payload sends the app must match what the completion
     * gate demands, or the technician is shown one work slot for a room the server
     * will refuse to close (QA 6 Sep 2026, SBY-IR/26-09/0006).
     */
    public function test_room_payload_slot_count_matches_the_units_the_gate_demands(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-09/0007',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);
        $rentalId = 6310;

        \DB::table('rental_details')->insert([
            'master_rental_id' => $rentalId,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $rentalId,
            'room_name' => 'Ruang Qty 2 Rental Sama',
            'quantity' => 2,
        ]);

        $registeredSn = SerialNumber::create(['serial_number' => 'DW300B2606044', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-09/0016', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-09/0017',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        $item = InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $registeredSn->id,
            'room_name' => $room->room_name,
            'quantity_requested' => 2,
            'quantity_issued' => 2,
            'quantity_received' => 2,
        ]);

        \DB::table('inventory_issuing_item_serials')->insert([
            'inventory_issuing_item_id' => $item->id,
            'serial_number_id' => $registeredSn->id,
            'unit_index' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            2,
            $this->invokeRequiredUnitSlotCountForRoom($job, $room, $room->room_name),
            'A qty-2 room must offer two work slots, one per unit the warehouse issued.'
        );
    }

    public function test_material_verification_exposes_two_prepared_serials_and_rejects_only_one_scan(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-07/0016',
            'type' => 'install',
            'status' => 'barang_siap_diambil',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true, 'has_serial_number' => true]);
        $unitProduct = MasterProduct::create([
            'product_category_id' => $unitCategory->id,
            'name' => 'Diffuser W300 White',
            'sku' => 'DW300W',
            'unit' => 'pcs',
        ]);
        $firstSn = SerialNumber::create(['serial_number' => 'DW300W2606011', 'master_product_id' => $unitProduct->id, 'status' => 'ready']);
        $secondSn = SerialNumber::create(['serial_number' => 'DW300W2606012', 'master_product_id' => $unitProduct->id, 'status' => 'ready']);
        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-07/0078', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $issuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-07/0067',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'processed',
            'warehouse_id' => 1,
            'issue_date' => now()->toDateString(),
        ]);
        $item = InventoryIssuingItem::create([
            'inventory_issuing_id' => $issuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $firstSn->id,
            'room_name' => 'Ruang 1 Room 1 Rental QTY 2',
            'quantity_requested' => 2,
            'quantity_issued' => 2,
        ]);
        \DB::table('inventory_issuing_item_serials')->insert([
            ['inventory_issuing_item_id' => $item->id, 'serial_number_id' => $firstSn->id, 'unit_index' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['inventory_issuing_item_id' => $item->id, 'serial_number_id' => $secondSn->id, 'unit_index' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $controller = app(MaterialVerificationController::class);
        // DR 30 Des 2026 (SBY-WI/26-12/0180): selama gudang belum Ready to Issue, daftar material ditolak.
        InventoryIssuing::query()->update(['status' => 'pending']);
        $this->assertSame(409, $controller->getMaterialsForVerification($job->id)->getStatusCode());
        InventoryIssuing::query()->update(['status' => 'processed']);

        $materialsResponse = $controller->getMaterialsForVerification($job->id);
        $materialsPayload = $materialsResponse->getData(true);
        $materialPayload = $materialsPayload['data']['materials'][0];

        $this->assertSame(2, $materialPayload['required_serial_count']);
        $this->assertSame(['DW300W2606011', 'DW300W2606012'], array_column($materialPayload['serial_numbers'], 'serial_number'));

        $verifyResponse = $controller->verifyMaterials(Request::create('/', 'POST', [
            'inventory_issuing_id' => $issuing->id,
            'materials' => [[
                'item_id' => $item->id,
                'quantity_received' => 2,
                'verified' => true,
                'serial_numbers' => [[
                    'serial_number_id' => $firstSn->id,
                    'serial_number' => $firstSn->serial_number,
                ]],
            ]],
        ]), $job->id);

        $this->assertSame(422, $verifyResponse->getStatusCode());
        $this->assertSame('MATERIAL_SERIALS_INCOMPLETE', $verifyResponse->getData(true)['code']);
    }

    /**
     * Bug #25 (live QA case: job_schedule_room 154/155, "Ruang Ballroom" with 3
     * rental links): a single physical room hosts 2 DIFFERENT rentals, each with
     * its own Diffuser unit but the SAME room_name. The old exact-serial-match
     * query pulled in BOTH rentals' units and demanded both serials be scanned
     * under whichever job_advice_room_id was being completed — so finishing the
     * "unit komplit" rental failed because the OTHER rental's diffuser serial
     * (tracked under a different job_advice_room_id) could never match. Scoping
     * by per-rental BOM quantity instead of exact serial fixes this: completing
     * rental A only requires as many scanned units as rental A's own BOM calls
     * for, ignoring rental B's separate unit entirely.
     */
    public function test_room_with_two_different_rentals_does_not_demand_the_other_rentals_unit_serial(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-06/0099',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);

        $masterRentalA = 501; // rental A's MasterRental id (BOM: 1x Diffuser)
        $masterRentalB = 502; // rental B's MasterRental id (separate BOM: 1x Diffuser)

        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRentalA,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRentalB,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Rental A and Rental B are two DIFFERENT JobAdviceRoom rows for the
        // SAME physical room ("Ruang Ballroom"), each with its own unit.
        $roomA = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRentalA,
            'room_name' => 'Ruang Ballroom',
            'quantity' => 1,
        ]);
        $roomB = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRentalB,
            'room_name' => 'Ruang Ballroom',
            'quantity' => 1,
        ]);

        $unitSnA = SerialNumber::create(['serial_number' => 'DW300B260001', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);
        $unitSnB = SerialNumber::create(['serial_number' => 'DW300B260002', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-06/0099', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-06/0099',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        // Both rentals' units were issued under the SAME room_name.
        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $unitSnA->id,
            'room_name' => 'Ruang Ballroom',
        ]);
        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $unitSnB->id,
            'room_name' => 'Ruang Ballroom',
        ]);

        // Technician only scanned Rental A's own unit serial, under Rental A's
        // job_advice_room_id. Rental B's unit (under a different room id) has
        // not been touched at all — and shouldn't need to be, to finish A.
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $roomA->id,
            'mac' => 'DW300B260001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $roomA->id, 'Ruang Ballroom');

        $this->assertSame(
            [],
            $missing,
            'Completing Rental A must not be blocked by Rental B\'s separate, not-yet-scanned unit.'
        );
    }

    /**
     * Bug #25 (round 2, live QA case: job 187 "SBY-IR/26-06/0014",
     * job_advice_room_id 49, "Toilet Umum"): the rental's BOM calls for an
     * exact master_product_id ("Diffuser W300 Black"), but the technician
     * scanned a different product in the same unit category ("Diffuser W300
     * White") — a legitimate variant swap, same flow the system already
     * allows elsewhere (Aroma Switching). The old exact-product_id match
     * never recognized the swapped variant as fulfilling the requirement, so
     * the "unit komplit" rental could never be completed even though an
     * equivalent unit had been scanned. Matching by product_category_id
     * instead of master_product_id fixes this.
     */
    public function test_room_completion_accepts_a_different_product_in_the_same_unit_category(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'SBY-IR/26-06/0014',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $bomProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);
        $scannedVariant = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 White']);

        $masterRental = 503; // BOM: 1x Diffuser (specific variant: Black)
        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRental,
            'item_type' => 'product',
            'master_product_id' => $bomProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRental,
            'room_name' => 'Toilet Umum',
            'quantity' => 1,
        ]);

        $scannedSn = SerialNumber::create(['serial_number' => 'DW300W2606003', 'master_product_id' => $scannedVariant->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-06/0014', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-06/0014',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        // Inventory was issued for the BOM's exact variant (Black)...
        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $bomProduct->id,
            'serial_number_id' => SerialNumber::create(['serial_number' => 'DW300B2606999', 'master_product_id' => $bomProduct->id, 'status' => 'pending'])->id,
            'room_name' => 'Toilet Umum',
        ]);

        // ...but the technician actually scanned a different variant (White) in the field.
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => 'DW300W2606003',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, 'Toilet Umum');

        $this->assertSame(
            [],
            $missing,
            'Scanning a different product in the same unit category should fulfill the BOM requirement.'
        );
    }

    /**
     * Bug #72 (QA): the previous validator joined job_schedule_units.mac to
     * serial_numbers.serial_number with an INNER JOIN, silently dropping any
     * scanned MAC that didn't already exist in the serial_numbers master.
     * That made it impossible to complete a room when the technician scanned
     * a brand-new SN not yet registered by the warehouse — the scan vanished
     * from the count, the category stayed reported as "missing", and the
     * technician saw the same "still has unscanned unit" message no matter
     * how many times they re-scanned. Scans not present in serial_numbers
     * should still count toward unmet required categories so the technician
     * is unblocked.
     */
    public function test_room_completion_accepts_scanned_sn_not_yet_in_serial_numbers_master(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'JKT-IR/26-06/0099',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);

        $masterRental = 510; // BOM: 1x Diffuser
        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRental,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRental,
            'room_name' => 'Lobby',
            'quantity' => 1,
        ]);

        // Warehouse issued a registered SN, but the technician (per the QA
        // bug report) scans a different, NOT-YET-REGISTERED SN in the field.
        $issuedSn = SerialNumber::create(['serial_number' => 'DW300B2606REG', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'JKT-MI/26-06/0099', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'JKT-WI/26-06/0099',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $issuedSn->id,
            'room_name' => 'Lobby',
        ]);

        // Technician scans a MAC that has NO row in serial_numbers (typed
        // manually or a brand-new physical unit not yet registered).
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => 'DHS2605001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, 'Lobby');

        $this->assertSame(
            [],
            $missing,
            'A scanned SN not yet present in the serial_numbers master should still count toward the required category and unblock completion.'
        );
    }

    /**
     * QA bug (kode IF, job 417 "SBY-IF/26-07/0011", job_advice_room 106 "Ruang
     * 1R1RQ2"): a unit_refill room with quantity=2 whose BOM implies 2 Diffusers
     * (bom_rental_qty 1 × room quantity 2), but the warehouse only issued ONE
     * serialized Diffuser. The technician scanned that single Diffuser, yet the
     * validator kept demanding a second unit scan ("Diffuser (x1)") that no
     * physical unit existed for — permanently blocking room completion. The
     * required count must be capped at the number of units actually issued.
     */
    public function test_required_unit_count_is_capped_at_the_number_of_units_actually_issued(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'SBY-IF/26-07/0011',
            'type' => 'install_free',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser 303']);

        $masterRental = 520; // BOM: 1x Diffuser per room-unit
        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRental,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Room quantity 2 → BOM-derived requirement is 2 Diffusers...
        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRental,
            'room_name' => 'Ruang 1R1RQ2',
            'quantity' => 2,
        ]);

        // ...but the warehouse only issued ONE serialized Diffuser.
        $issuedSn = SerialNumber::create(['serial_number' => 'DIFF3030017', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'SBY-MI/26-07/0053', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'SBY-WI/26-07/0053',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $issuedSn->id,
            'room_name' => 'Ruang 1R1RQ2',
        ]);

        // Technician scanned the one and only Diffuser that exists.
        \DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'mac' => 'DIFF3030017',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, 'Ruang 1R1RQ2');

        $this->assertSame(
            [],
            $missing,
            'Requirement must be capped at the number of units issued; scanning the only issued Diffuser must complete the room.'
        );
    }

    /**
     * Bug #72 regression guard: validator must still block completion when the
     * technician has scanned nothing at all for the room's required units.
     * The unknown-scan tolerance added in the fix must not turn the validator
     * into a no-op.
     */
    public function test_room_with_unit_required_but_zero_scans_still_blocks_completion(): void
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'JKT-IR/26-06/0100',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'Diffuser W300 Black']);

        $masterRental = 511;
        \DB::table('rental_details')->insert([
            'master_rental_id' => $masterRental,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => $masterRental,
            'room_name' => 'Lobby',
            'quantity' => 1,
        ]);

        $issuedSn = SerialNumber::create(['serial_number' => 'DW300B2606AAA', 'master_product_id' => $unitProduct->id, 'status' => 'pending']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'JKT-MI/26-06/0100', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'JKT-WI/26-06/0100',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $issuedSn->id,
            'room_name' => 'Lobby',
        ]);

        // No scans at all.
        $missing = $this->invokeGetMissingUnitSerialNumbersForRoom($job, $room->id, 'Lobby');

        $this->assertNotEmpty(
            $missing,
            'Validator must still block completion when no unit SN has been scanned.'
        );
    }

    /**
     * QA bug (WI SMG-WI/26-08/0005, issuing 179): "All Purpose Cleaner 100 ml"
     * (a refill/batch product, not a unit) was issued for the SAME job under
     * two different rooms ("Main Entrance KW" and "Manajemen Office KW"),
     * producing two InventoryIssuingItem rows for the one product, both
     * legitimately linked to the same batch SN row (one code covers any
     * quantity). getMaterialsForVerification()/verifyMaterials() grouped
     * these sibling rows and SUMMED each row's requiredSerialCount() (1+1=2),
     * even though only one distinct SN code was ever needed -- so the
     * technician was told to scan 2 SNs while only 1 unique one existed,
     * making "Verifikasi Material" permanently unfinishable for this item.
     */
    public function test_batch_product_split_across_two_rooms_only_requires_one_serial_scan(): void
    {
        \DB::table('users')->insert(['id' => 1, 'name' => 'Teknisi Test', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(\App\Models\User::findOrFail(1));

        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);
        $job = JobSchedule::create([
            'job_number' => 'SMG-IR/26-08/0005',
            'type' => 'install',
            'status' => 'barang_siap_diambil',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $refillCategory = ProductCategory::create(['code' => 'REF', 'name' => 'Refill', 'is_unit' => false, 'has_serial_number' => true]);
        $refillProduct = MasterProduct::create([
            'product_category_id' => $refillCategory->id,
            'name' => 'All Purpose Cleaner 100 ml',
            'sku' => 'CLN100',
            'unit' => 'pcs',
        ]);

        // The row actually linked to both issuing items (warehouse's batch pool).
        $linkedSn = SerialNumber::create(['serial_number' => 'CLN1000005', 'master_product_id' => $refillProduct->id, 'status' => 'ready']);
        // A DIFFERENT physical row sharing the identical batch code -- what the
        // mobile "Cek Serial Number" endpoint may resolve to instead, since its
        // lookup isn't scoped to this issuing's warehouse/pool.
        $otherPoolSn = SerialNumber::create(['serial_number' => 'CLN1000005', 'master_product_id' => $refillProduct->id, 'status' => 'ready']);

        \DB::table('warehouse_products')->insert([
            'warehouse_id' => 106, 'master_product_id' => $refillProduct->id, 'quantity' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $materialIssue = MaterialIssue::create(['issue_number' => 'SMG-MI/26-08/0005', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $issuing = InventoryIssuing::create([
            'issuing_number' => 'SMG-WI/26-08/0005',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'processed',
            'warehouse_id' => 106,
            'issue_date' => now()->toDateString(),
        ]);

        $itemMainEntrance = InventoryIssuingItem::create([
            'inventory_issuing_id' => $issuing->id,
            'product_id' => $refillProduct->id,
            'serial_number_id' => $linkedSn->id,
            'room_name' => 'Main Entrance KW',
            'quantity_requested' => 1,
            'quantity_issued' => 1,
        ]);
        InventoryIssuingItem::create([
            'inventory_issuing_id' => $issuing->id,
            'product_id' => $refillProduct->id,
            'serial_number_id' => $linkedSn->id,
            'room_name' => 'Manajemen Office KW',
            'quantity_requested' => 1,
            'quantity_issued' => 1,
        ]);

        $controller = app(MaterialVerificationController::class);
        $materialsPayload = $controller->getMaterialsForVerification($job->id)->getData(true);
        $materialPayload = collect($materialsPayload['data']['materials'])
            ->firstWhere('product_id', $refillProduct->id);

        $this->assertSame(1, $materialPayload['required_serial_count'], 'Batch product split across rooms must only need 1 SN, not one per row.');
        $this->assertCount(1, $materialPayload['serial_numbers']);

        // Technician scans the batch code, but the server resolves it to the
        // OTHER pool row (different id, same code) -- must still be accepted.
        $verifyResponse = $controller->verifyMaterials(Request::create('/', 'POST', [
            'inventory_issuing_id' => $issuing->id,
            'materials' => [[
                'item_id' => $itemMainEntrance->id,
                'quantity_received' => 2,
                'verified' => true,
                'serial_numbers' => [[
                    'serial_number_id' => $otherPoolSn->id,
                    'serial_number' => $otherPoolSn->serial_number,
                ]],
            ]],
        ]), $job->id);

        $this->assertSame(200, $verifyResponse->getStatusCode(), 'Verification failed: ' . json_encode($verifyResponse->getData(true)));
        $this->assertSame('success', $verifyResponse->getData(true)['status']);
    }

    /**
     * QA 21 Oct 2026 (MDO-IR/26-10/0005): a room closed from the web "Upload Foto &
     * Done" dialog never asked for the unit SN, so no job_schedule_units row existed
     * and Device Details showed "NO MAC". The web now runs the APK's own gate through
     * webRoomMissingUnitSerials(), and records the SN through the web saveScannedUnit.
     */
    public function test_web_room_completion_requires_the_unit_serial_the_apk_requires(): void
    {
        [$job, $room] = $this->makeIssuedSingleUnitInstallRoom();

        $scheduleRoom = new \App\Models\JobScheduleRoom([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $room->id,
            'room_name' => 'Lobby',
        ]);
        $scheduleRoom->id = 9001;

        $bridge = app(JobController::class);

        $requirement = $bridge->webRoomUnitRequirement($job, $scheduleRoom);
        $this->assertSame(1, $requirement['required_slots']);
        $this->assertSame('DW300B2606AAA', $requirement['expected_units'][0]['serial_number']);
        $this->assertSame('Diffuser', $requirement['expected_units'][0]['product_type']);
        $this->assertSame([], $requirement['scanned_units']);

        $this->assertNotEmpty(
            $bridge->webRoomMissingUnitSerials($job, $scheduleRoom),
            'A web room must not close before its unit SN is recorded, same as the APK.'
        );

        $saved = app(\App\Services\Operational\JobWebCompletionService::class)
            ->saveScannedUnit($job, $room->id, ' DW300B2606AAA ', 'Diffuser', null, [], null, null);
        $this->assertTrue($saved['ok'], $saved['message']);

        $this->assertSame([], $bridge->webRoomMissingUnitSerials($job, $scheduleRoom));

        $unit = \DB::table('job_schedule_units')->where('id', $saved['job_schedule_unit_id'])->first();
        $this->assertSame('DW300B2606AAA', $unit->mac);
        $this->assertSame($room->id, (int) $unit->job_advice_room_id);
        $this->assertSame('{}', $unit->device_snapshot, 'IR keeps the APK empty-snapshot shape.');
    }

    /**
     * Re-saving a unit without device data (closing the room after "Set Unit &
     * Jadwal Aroma") must keep the schedule recorded earlier.
     */
    public function test_web_unit_resave_without_device_data_keeps_existing_schedule(): void
    {
        [$job, $room] = $this->makeIssuedSingleUnitInstallRoom();
        $service = app(\App\Services\Operational\JobWebCompletionService::class);

        $service->saveScannedUnit($job, $room->id, 'DW300B2606AAA', 'Diffuser', null, [
            'liquidLevel' => '50',
            'schedule' => [['days' => [1, 3, 5], 'startTime' => '08:00', 'endTime' => '17:00', 'gear' => 40]],
        ], null, null);
        $service->saveScannedUnit($job, $room->id, 'DW300B2606AAA', 'Diffuser', null, [], null, null);

        $this->assertSame(1, \DB::table('job_schedule_units')->where('job_schedule_id', $job->id)->count());
        $snapshot = json_decode(\DB::table('job_schedule_units')->where('job_schedule_id', $job->id)->value('device_snapshot'), true);
        $this->assertSame('50', $snapshot['liquidLevel']);
        $this->assertSame([1, 3, 5], $snapshot['schedule'][0]['days']);
    }

    private function makeIssuedSingleUnitInstallRoom(): array
    {
        $jobAdvice = JobAdvice::create(['customer_id' => 7, 'type' => 'install']);

        $job = JobSchedule::create([
            'job_number' => 'MDO-IR/26-10/0005',
            'type' => 'install',
            'status' => 'in_progress',
            'job_advice_id' => $jobAdvice->id,
        ]);

        $unitCategory = ProductCategory::create(['code' => 'UNIT', 'name' => 'Diffuser', 'is_unit' => true]);
        $unitProduct = MasterProduct::create(['product_category_id' => $unitCategory->id, 'name' => 'ADS Dispenser W300']);

        \DB::table('rental_details')->insert([
            'master_rental_id' => 332,
            'item_type' => 'product',
            'master_product_id' => $unitProduct->id,
            'product_category_id' => $unitCategory->id,
            'bom_rental_qty' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $room = \App\Models\JobAdviceRoom::create([
            'job_advice_id' => $jobAdvice->id,
            'rental_product_id' => 332,
            'room_name' => 'Lobby',
            'quantity' => 1,
        ]);

        $issuedSn = SerialNumber::create(['serial_number' => 'DW300B2606AAA', 'master_product_id' => $unitProduct->id, 'status' => 'on_hand']);

        $materialIssue = MaterialIssue::create(['issue_number' => 'MDO-MI/26-10/0005', 'status' => 'issued']);
        $jobAssignSchedule = JobAssignSchedule::create(['job_schedule_id' => $job->id, 'status' => 'assigned']);
        JobAssignMaterialIssue::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'material_issue_id' => $materialIssue->id,
        ]);

        $inventoryIssuing = InventoryIssuing::create([
            'issuing_number' => 'MDO-WI/26-10/0005',
            'reference_no' => $materialIssue->issue_number,
            'status' => 'sent',
            'warehouse_id' => 1,
        ]);

        InventoryIssuingItem::create([
            'inventory_issuing_id' => $inventoryIssuing->id,
            'product_id' => $unitProduct->id,
            'serial_number_id' => $issuedSn->id,
            'room_name' => 'Lobby',
        ]);

        return [$job, $room];
    }
}
