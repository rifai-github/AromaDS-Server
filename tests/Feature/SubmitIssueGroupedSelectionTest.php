<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobAssignMaterialIssueController;
use App\Models\JobAssignMaterialIssue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class SubmitIssueGroupedSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('type')->nullable();
            $table->integer('period')->nullable();
            $table->string('status')->nullable();
            $table->boolean('material_checked')->default(false);
            $table->timestamp('material_checked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('status')->nullable();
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

        Schema::create('material_issues', function (Blueprint $table) {
            $table->id();
            $table->string('issue_number')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->string('status')->nullable();
            // Sama dengan produksi: dipakai snapshot qty approved (UAT 18 Nov).
            $table->longText('metadata')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('packaging_sizes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_type_id')->nullable();
            $table->foreignId('packaging_size_id')->nullable();
            $table->string('name')->nullable();
            $table->decimal('bom_quantity', 10, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->string('status')->nullable();
            $table->string('condition_status')->nullable();
            $table->string('location_type')->nullable();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('status')->nullable();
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

        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->decimal('bom_rental_qty', 10, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_issue_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_issue_id')->nullable();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->string('room_name')->nullable();
            $table->integer('quantity')->nullable();
            $table->decimal('bom_quantity', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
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
    }

    protected function tearDown(): void
    {
        foreach ([
            'serial_numbers',
            'unit_on_walls',
            'job_assign_material_issues',
            'material_issue_items',
            'rental_details',
            'warehouse_products',
            'warehouses',
            'master_products',
            'packaging_sizes',
            'product_types',
            'material_issues',
            'job_assign_schedules',
            'job_schedule_rooms',
            'job_schedules',
            'master_rooms',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_material_checked_check_room_without_material_does_not_block_submit_issue(): void
    {
        $now = now();

        DB::table('master_rooms')->insert([
            ['id' => 10, 'room_name' => 'Lobby', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'room_name' => 'VIP Room', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('job_schedules')->insert([
            [
                'id' => 1,
                'job_number' => 'JKT-CSR/26-05/0003',
                'job_advice_id' => 99,
                'building_id' => 7,
                'room_id' => 10,
                'room_name' => 'Lobby',
                'type' => 'service_first',
                'period' => 1,
                'status' => 'assign_material',
                'material_checked' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'job_number' => 'JKT-CSR/26-05/0003',
                'job_advice_id' => 99,
                'building_id' => 7,
                'room_id' => 11,
                'room_name' => 'VIP Room',
                'type' => 'service_first',
                'period' => 1,
                'status' => 'assign_material',
                'material_checked' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 2,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-05/0001',
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateSelectedIssues([40]);

        $this->assertSame([], $errors);
    }

    public function test_stock_validation_uses_total_needed_for_same_product(): void
    {
        $now = now();

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Gudang Surabaya',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'SBY-MI/26-06/0011',
            'warehouse_id' => 1,
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'name' => 'All Purpose Cleaner 100 ml',
            'bom_quantity' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('warehouse_products')->insert([
            'warehouse_id' => 1,
            'master_product_id' => 60,
            'quantity' => 5,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            [
                'material_issue_id' => 30,
                'product_id' => 60,
                'room_name' => 'Lobby',
                'quantity' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'material_issue_id' => 30,
                'product_id' => 60,
                'room_name' => 'Meeting VIP',
                'quantity' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $result = $this->checkStockForRentalItems(40);

        $this->assertFalse($result['can_fulfill']);
        $this->assertStringContainsString('Total butuh: 6', implode("\n", $result['warnings']));
        $this->assertStringContainsString('Stock: 5', implode("\n", $result['warnings']));

        // Topan 16 Des 2026: stok 6 cukup, tapi bila 1 di antaranya Rusak yang siap pakai tinggal 5.
        DB::table('warehouse_products')->update(['quantity' => 6]);
        $this->assertTrue($this->checkStockForRentalItems(40)['can_fulfill']);
        DB::table('serial_numbers')->insert(['warehouse_id' => 1, 'master_product_id' => 60, 'status' => 'broken', 'condition_status' => 'damaged', 'location_type' => 'warehouse']);
        $this->assertFalse($this->checkStockForRentalItems(40)['can_fulfill']);
    }

    public function test_bulk_submit_stock_validation_uses_total_needed_across_selected_material_issues(): void
    {
        $now = now();

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Gudang DKI Jakarta',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'name' => 'Diffuser W300 Black',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('warehouse_products')->insert([
            'warehouse_id' => 1,
            'master_product_id' => 60,
            'quantity' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([30, 31, 32, 33] as $offset => $materialIssueId) {
            DB::table('material_issues')->insert([
                'id' => $materialIssueId,
                'issue_number' => 'JKT-MI/26-06/000'.($offset + 1),
                'warehouse_id' => 1,
                'product_id' => 60,
                'status' => 'approved',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('material_issue_items')->insert([
                'material_issue_id' => $materialIssueId,
                'product_id' => 60,
                'room_name' => 'Room '.($offset + 1),
                'quantity' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('job_assign_material_issues')->insert([
                'id' => 40 + $offset,
                'material_issue_id' => $materialIssueId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $request = Request::create(
            '/operational/job-assign-material-issues/submit-issue',
            'POST',
            ['material_issue_ids' => [40, 41, 42, 43]],
            [],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $response = app(JobAssignMaterialIssueController::class)->submitIssue($request);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('Total butuh: 4', implode("\n", $payload['errors']));
        $this->assertStringContainsString('Stock: 2', implode("\n", $payload['errors']));

        $statuses = DB::table('material_issues')
            ->whereIn('id', [30, 31, 32, 33])
            ->pluck('status')
            ->all();

        $this->assertSame(['out_of_stock', 'out_of_stock', 'out_of_stock', 'out_of_stock'], $statuses);
    }

    public function test_material_assign_list_tolerates_blank_aroma_row(): void
    {
        // 14 Des 2026 13.34: baris Fragrance kosong (product_id NULL) bikin Menu Material Assign 500
        // ("Attempt to read property packagingSize on null") di hitungan volume grup.
        $view = file_get_contents(resource_path('views/operational/job-assign-material-issues/index.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/\$(it|item)->product->(packagingSize|bom_quantity)/', preg_replace('/if \(\$item->product\) \{.*?\n\s{28}\}/s', '', $view));
    }

    public function test_blank_aroma_row_still_gets_copy_material_button(): void
    {
        // Hengky 14 Des 2026 18.29: baris Fragrance yang produknya belum dipilih tak punya tombol copy.
        $view = file_get_contents(resource_path('views/operational/job-assign-material-issues/index.blade.php'));
        $this->assertStringContainsString('$item->product ? null : $materialTypeLabel,', $view);
        $this->assertStringNotContainsString('$isCopyablePackageMaterial = $item->product', $view);
    }

    public function test_blank_aroma_row_blocks_submit_issue(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 5, 'job_number' => 'SMG-CSR/26-12/0010', 'job_advice_id' => 99, 'building_id' => 7,
            'room_name' => 'Lobby Utama', 'type' => 'service', 'period' => 1, 'status' => 'assign_material',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('job_assign_schedules')->insert([
            'id' => 25, 'job_schedule_id' => 5, 'status' => 'assigned', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('material_issues')->insert([
            'id' => 35, 'issue_number' => 'SMG-MI/26-12/0001', 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('material_issue_items')->insert([
            'material_issue_id' => 35, 'job_assign_schedule_id' => 25, 'product_id' => null, 'room_name' => 'Lobby Utama',
            'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('job_assign_material_issues')->insert([
            'id' => 45, 'job_assign_schedule_id' => 25, 'material_issue_id' => 35, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $request = Request::create('/operational/job-assign-material-issues/submit-issue', 'POST',
            ['material_issue_ids' => [45]], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $response = app(JobAssignMaterialIssueController::class)->submitIssue($request);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('SMG-CSR/26-12/0010 - Lobby Utama: material aroma belum dipilih', implode("\n", $payload['errors']));
        $this->assertSame('draft', DB::table('material_issues')->where('id', 35)->value('status'));
    }

    public function test_qty_update_reopens_out_of_stock_material_issue(): void
    {
        $now = now();

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Gudang Surabaya',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'SBY-MI/26-06/0011',
            'warehouse_id' => 1,
            'status' => 'out_of_stock',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('packaging_sizes')->insert([
            'id' => 10,
            'name' => '100ml',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'packaging_size_id' => 10,
            'name' => 'All Purpose Cleaner 100 ml',
            'bom_quantity' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('warehouse_products')->insert([
            'warehouse_id' => 1,
            'master_product_id' => 60,
            'quantity' => 5,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'product_id' => 60,
            'room_name' => 'Lobby',
            'quantity' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $request = Request::create('/operational/job-assign-material-issues/update-qty/80', 'PUT', [
            'quantity' => 1,
        ]);

        app(JobAssignMaterialIssueController::class)->updateQtyIssue($request, 80);

        $this->assertSame('pending', DB::table('material_issues')->where('id', 30)->value('status'));
    }

    public function test_qty_returned_to_the_approved_value_restores_approved_status(): void
    {
        // UAT 18 Nov (Pak Diki): qty kemasan 1 (Approved) -> 10 (Pending) -> 1 tetap Pending.
        $now = now();
        DB::table('warehouses')->insert(['id' => 1, 'name' => 'Gudang Surabaya', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('material_issues')->insert([
            'id' => 31, 'issue_number' => 'SBY-MI/26-06/0012', 'warehouse_id' => 1,
            'status' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('packaging_sizes')->insert(['id' => 10, 'name' => '100ml', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('master_products')->insert([
            'id' => 60, 'packaging_size_id' => 10, 'name' => 'All Purpose Cleaner 100 ml',
            'bom_quantity' => 100, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('warehouse_products')->insert([
            'warehouse_id' => 1, 'master_product_id' => 60, 'quantity' => 50, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('material_issue_items')->insert([
            'id' => 81, 'material_issue_id' => 31, 'product_id' => 60, 'room_name' => 'Lobby',
            'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $update = function (int $qty) {
            $request = Request::create('/operational/job-assign-material-issues/update-qty/81', 'PUT', ['quantity' => $qty]);
            app(JobAssignMaterialIssueController::class)->updateQtyIssue($request, 81);

            return DB::table('material_issues')->where('id', 31)->value('status');
        };

        $this->assertSame('pending', $update(10));
        $this->assertSame('pending', $update(5));
        $this->assertSame('approved', $update(1));
        // Snapshot dibersihkan setelah kembali Approved; perubahan berikutnya mulai dari nol.
        $this->assertSame('pending', $update(3));
    }

    /**
     * Tim 30 Nov 2026: Qty Issue 1,5 x 100 ml diterima (BOM 150 = target) padahal kolom quantity
     * INT menyimpan 2. Qty Issue harus bilangan bulat.
     */
    public function test_qty_issue_must_be_a_whole_number(): void
    {
        $now = now();
        DB::table('material_issues')->insert([
            'id' => 32, 'issue_number' => 'SMG-MI/26-12/0001', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('material_issue_items')->insert([
            'id' => 82, 'material_issue_id' => 32, 'product_id' => null, 'room_name' => 'Lobby',
            'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach (['1.5', '1,5', -1] as $qty) {
            $request = Request::create('/operational/job-assign-material-issues/update-qty/82', 'PUT', ['quantity' => $qty]);
            $response = app(JobAssignMaterialIssueController::class)->updateQtyIssue($request, 82);
            $this->assertSame(422, $response->getStatusCode(), "qty {$qty}");
            if ($qty !== -1) {
                $this->assertStringContainsString('bilangan bulat', $response->getData(true)['message']);
            }
        }
        $this->assertSame(1, (int) DB::table('material_issue_items')->where('id', 82)->value('quantity'), 'qty tidak berubah');

        $request = Request::create('/operational/job-assign-material-issues/update-qty/82', 'PUT', ['quantity' => 2]);
        $this->assertSame(200, app(JobAssignMaterialIssueController::class)->updateQtyIssue($request, 82)->getStatusCode());
        $this->assertSame(2, (int) DB::table('material_issue_items')->where('id', 82)->value('quantity'));
    }

    public function test_unchecked_sibling_without_material_still_blocks_submit_issue(): void
    {
        $now = now();

        DB::table('master_rooms')->insert([
            ['id' => 10, 'room_name' => 'Lobby', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'room_name' => 'VIP Room', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('job_schedules')->insert([
            [
                'id' => 1,
                'job_number' => 'JKT-CSR/26-05/0004',
                'job_advice_id' => 99,
                'building_id' => 7,
                'room_id' => 10,
                'room_name' => 'Lobby',
                'type' => 'service_first',
                'period' => 1,
                'status' => 'assign_material',
                'material_checked' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'job_number' => 'JKT-CSR/26-05/0004',
                'job_advice_id' => 99,
                'building_id' => 7,
                'room_id' => 11,
                'room_name' => 'VIP Room',
                'type' => 'service_first',
                'period' => 1,
                'status' => 'assign_material',
                'material_checked' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 2,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-05/0002',
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateSelectedIssues([40]);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Lobby', $errors[0]);
    }

    public function test_material_issue_bom_target_mismatch_blocks_submit_issue(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-CSR/26-06/0001',
            'room_name' => 'Meeting Room',
            'type' => 'service',
            'status' => 'assign_material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 1,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-06/0001',
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_types')->insert([
            'id' => 50,
            'name' => 'ADS W300',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'product_type_id' => 50,
            'name' => 'ADS W300 Battery',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('rental_details')->insert([
            'id' => 70,
            'bom_rental_qty' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 60,
            'room_name' => 'Meeting Room',
            'quantity' => 1,
            'bom_quantity' => 1,
            'notes' => 'Room: Meeting Room, Rental: ADS W300, ComponentID: 70',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateBomTargets(40);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Qty BOM: 1, Target: 4', $errors[0]);
        $this->assertStringContainsString('JKT-CSR/26-06/0001', $errors[0]);
    }

    /**
     * WA report 2/8/2026: IF, Extra, and Complaint jobs must be issuable with less
     * than the full BOM Rental target (e.g. partial free-install stock). Only these
     * three job types are exempted from the under-target block.
     */
    public function test_material_issue_under_bom_target_allowed_for_install_free_job(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-IF/26-06/0003',
            'room_name' => 'Meeting Room',
            'type' => 'install_free',
            'status' => 'assign_material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 1,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-06/0003',
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_types')->insert([
            'id' => 50,
            'name' => 'ADS W300',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'product_type_id' => 50,
            'name' => 'ADS W300 Battery',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('rental_details')->insert([
            'id' => 70,
            'bom_rental_qty' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 60,
            'room_name' => 'Meeting Room',
            'quantity' => 1,
            'bom_quantity' => 1,
            'notes' => 'Room: Meeting Room, Rental: ADS W300, ComponentID: 70',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateBomTargets(40);

        $this->assertSame([], $errors);

        // Pak Hengky 17 Des 2026 (BTM-IF/26-12/0004): boleh kurang, tapi tidak boleh 0.
        DB::table('material_issue_items')->where('id', 80)->update(['quantity' => 0]);
        $errors = $this->validateBomTargets(40);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('tidak boleh 0', $errors[0]);
    }

    public function test_material_issue_over_bom_target_still_blocked_for_install_free_job(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-IF/26-06/0004',
            'room_name' => 'Meeting Room',
            'type' => 'install_free',
            'status' => 'assign_material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 1,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-06/0004',
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_types')->insert([
            'id' => 50,
            'name' => 'ADS W300',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'product_type_id' => 50,
            'name' => 'ADS W300 Battery',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('rental_details')->insert([
            'id' => 70,
            'bom_rental_qty' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 60,
            'room_name' => 'Meeting Room',
            'quantity' => 5,
            'bom_quantity' => 1,
            'notes' => 'Room: Meeting Room, Rental: ADS W300, ComponentID: 70',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateBomTargets(40);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Qty BOM: 5, Target: 4', $errors[0]);
    }

    public function test_material_issue_under_bom_target_allowed_for_complain_job(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-CMP/26-06/0001',
            'room_name' => 'Meeting Room',
            'type' => 'complain',
            'status' => 'assign_material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 1,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-06/0005',
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_types')->insert([
            'id' => 50,
            'name' => 'ADS W300',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'product_type_id' => 50,
            'name' => 'ADS W300 Battery',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('rental_details')->insert([
            'id' => 70,
            'bom_rental_qty' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 60,
            'room_name' => 'Meeting Room',
            'quantity' => 1,
            'bom_quantity' => 1,
            'notes' => 'Room: Meeting Room, Rental: ADS W300, ComponentID: 70',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateBomTargets(40);

        $this->assertSame([], $errors);
    }

    public function test_material_issue_matching_bom_target_can_submit_issue(): void
    {
        $now = now();

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-IF/26-06/0002',
            'room_name' => 'Meeting Room',
            'type' => 'install_free',
            'status' => 'assign_material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_schedules')->insert([
            'id' => 20,
            'job_schedule_id' => 1,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'JKT-MI/26-06/0002',
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('job_assign_material_issues')->insert([
            'id' => 40,
            'job_assign_schedule_id' => 20,
            'material_issue_id' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_types')->insert([
            'id' => 50,
            'name' => 'ADS W300',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            'id' => 60,
            'product_type_id' => 50,
            'name' => 'ADS W300 Battery',
            'bom_quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('rental_details')->insert([
            'id' => 70,
            'bom_rental_qty' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('material_issue_items')->insert([
            'id' => 80,
            'material_issue_id' => 30,
            'job_assign_schedule_id' => 20,
            'product_id' => 60,
            'room_name' => 'Meeting Room',
            'quantity' => 4,
            'bom_quantity' => 1,
            'notes' => 'Room: Meeting Room, Rental: ADS W300, ComponentID: 70',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $errors = $this->validateBomTargets(40);

        $this->assertSame([], $errors);
    }

    /** Hengky 10 Des 2026 11.10 (SMD-CSR/26-12/0001): 2 ruangan "Lobby" beda lantai = 2 target. */
    public function test_same_named_rooms_on_different_floors_keep_their_own_bom_target(): void
    {
        $now = now();
        DB::table('job_schedules')->insert(['id' => 1, 'job_number' => 'SMD-CSR/26-12/0001', 'room_name' => 'Lobby', 'type' => 'service', 'status' => 'assign_material', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('job_assign_schedules')->insert(['id' => 20, 'job_schedule_id' => 1, 'status' => 'assigned', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('material_issues')->insert(['id' => 30, 'issue_number' => 'SMD-MI/26-12/0001', 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('job_assign_material_issues')->insert(['id' => 40, 'job_assign_schedule_id' => 20, 'material_issue_id' => 30, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_types')->insert(['id' => 50, 'name' => 'Refill', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('master_products')->insert(['id' => 60, 'product_type_id' => 50, 'name' => 'Liquid ADS Cleaner 100 ml', 'bom_quantity' => 100, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('rental_details')->insert(['id' => 70, 'bom_rental_qty' => 200, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([80 => 40064, 81 => 40065] as $itemId => $roomId) {
            DB::table('material_issue_items')->insert([
                'id' => $itemId, 'material_issue_id' => 30, 'job_assign_schedule_id' => 20, 'product_id' => 60,
                'room_name' => 'Lobby', 'quantity' => 2, 'bom_quantity' => 100,
                'notes' => "Room: Lobby, Rental: ADS 304 12 SVC, RentalDetailID: 70, RoomID: {$roomId}",
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->assertSame([], $this->validateBomTargets(40));

        DB::table('material_issue_items')->where('id', 81)->update(['quantity' => 3]);
        $errors = $this->validateBomTargets(40);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Qty BOM: 300, Target: 200', $errors[0]);
    }

    public function test_bulk_submit_stock_validation_counts_a_shared_material_issue_only_once(): void
    {
        $now = now();

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Gudang SEMARANG',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('master_products')->insert([
            [
                'id' => 60,
                'name' => 'Aroma Diffuser Model C100 Pro (White)',
                'bom_quantity' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 61,
                'name' => 'ADS Difusser W600',
                'bom_quantity' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('warehouse_products')->insert([
            [
                'warehouse_id' => 1,
                'master_product_id' => 60,
                'quantity' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'warehouse_id' => 1,
                'master_product_id' => 61,
                'quantity' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('material_issues')->insert([
            'id' => 30,
            'issue_number' => 'SMG-MI/26-09/0007',
            'warehouse_id' => 1,
            'product_id' => 60,
            'status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // One material issue holds every room of the job, and every room has its own
        // job_assign_material_issues link pointing back at that same material issue.
        $rooms = ['Musholla', 'Coridor Lt 3', 'Coridor Lt 4', 'Coridor Lt 5', 'Coridor Lt 6', 'Coridor Lt 7', 'Landing Lift Basement', 'Lobby'];

        foreach ($rooms as $index => $roomName) {
            $jobAssignScheduleId = 20 + $index;

            DB::table('job_assign_schedules')->insert([
                'id' => $jobAssignScheduleId,
                'job_schedule_id' => null,
                'status' => 'assigned',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('material_issue_items')->insert([
                'id' => 80 + $index,
                'material_issue_id' => 30,
                'job_assign_schedule_id' => $jobAssignScheduleId,
                'product_id' => $roomName === 'Lobby' ? 61 : 60,
                'room_name' => $roomName,
                'quantity' => 1,
                'bom_quantity' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('job_assign_material_issues')->insert([
                'id' => 40 + $index,
                'job_assign_schedule_id' => $jobAssignScheduleId,
                'material_issue_id' => 30,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $result = $this->validateBulkStock([40, 41, 42, 43, 44, 45, 46, 47]);

        // Real requirement is 7 diffusers against stock 10. Counting the shared material
        // issue once per link would report 8 x 7 = 56 and wrongly block the submit.
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['affected_material_issue_ids']);
    }

    private function validateBulkStock(array $ids): array
    {
        $selected = JobAssignMaterialIssue::whereIn('id', $ids)->get();

        $method = new ReflectionMethod(JobAssignMaterialIssueController::class, 'validateSelectedIssueStockAvailability');
        $method->setAccessible(true);

        return $method->invoke(app(JobAssignMaterialIssueController::class), $selected);
    }

    private function validateSelectedIssues(array $ids): array
    {
        $selected = JobAssignMaterialIssue::with([
            'jobAssignSchedule.jobSchedule.room',
            'jobAssignSchedule.jobSchedule.jobScheduleRooms',
        ])->whereIn('id', $ids)->get();

        $method = new ReflectionMethod(JobAssignMaterialIssueController::class, 'validateGroupedSubmitIssueSelection');
        $method->setAccessible(true);

        return $method->invoke(app(JobAssignMaterialIssueController::class), $selected);
    }

    private function validateBomTargets(int $id): array
    {
        $jobAssignMaterialIssue = JobAssignMaterialIssue::findOrFail($id);

        $method = new ReflectionMethod(JobAssignMaterialIssueController::class, 'validateMaterialIssueBomTargets');
        $method->setAccessible(true);

        return $method->invoke(app(JobAssignMaterialIssueController::class), $jobAssignMaterialIssue);
    }

    private function checkStockForRentalItems(int $id): array
    {
        $jobAssignMaterialIssue = JobAssignMaterialIssue::findOrFail($id);

        $method = new ReflectionMethod(JobAssignMaterialIssueController::class, 'checkStockForRentalItems');
        $method->setAccessible(true);

        return $method->invoke(app(JobAssignMaterialIssueController::class), $jobAssignMaterialIssue);
    }
}
