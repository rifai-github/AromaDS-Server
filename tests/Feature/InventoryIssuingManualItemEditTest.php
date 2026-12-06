<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryIssuingController;
use App\Models\InventoryIssuing;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Manual Inventory Issuing (Des 2026):
 *  - #4 Team tidak lagi diminta saat membuat manual issuing; cukup teknisi penerima.
 *  - #5 Tab Products manual issuing: hapus item (satu / terpilih) dan ubah qty, hanya
 *    selama Un Prepare (pending/draft) dan hanya untuk manual issuing.
 */
class InventoryIssuingManualItemEditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('has_serial_number')->default(false);
            $table->boolean('is_unit')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('has_serial_number')->default(false);
            $table->boolean('is_unit')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->unsignedBigInteger('inventory_request_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->date('issue_date')->nullable();
            $table->string('reference_no')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->foreignId('serial_number_id')->nullable();
            $table->decimal('quantity_requested', 12, 2)->default(1);
            $table->decimal('quantity_issued', 12, 2)->default(0);
            $table->decimal('quantity_received', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Sama dengan migration 2026_07_07_000001: tautan SN ikut terhapus bersama itemnya.
        Schema::create('inventory_issuing_item_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_item_id')->constrained('inventory_issuing_items')->cascadeOnDelete();
            $table->foreignId('serial_number_id')->constrained('serial_numbers')->cascadeOnDelete();
            $table->unsignedInteger('unit_index')->default(1);
            $table->unsignedInteger('quantity')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin Gudang', 'email' => 'gudang@example.test', 'password' => 'x', 'branch_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Teknisi Budi', 'email' => 'budi@example.test', 'password' => 'x', 'branch_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('warehouses')->insert([
            'id' => 1,
            'name' => 'Gudang DKI Jakarta',
            'branch_id' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Diffuser = produk unit (1 SN per qty); Fragrance = batch (SN tidak unik).
        DB::table('product_categories')->insert([
            ['id' => 10, 'name' => 'Diffuser', 'has_serial_number' => true, 'is_unit' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 11, 'name' => 'Fragrance', 'has_serial_number' => true, 'is_unit' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('master_products')->insert([
            ['id' => 100, 'product_category_id' => 10, 'name' => 'Diffuser ADS Wall', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 110, 'product_category_id' => 11, 'name' => 'Fragrance Alluring Floral 100 ml', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        foreach ([
            'inventory_issuing_item_serials',
            'serial_numbers',
            'inventory_issuing_items',
            'inventory_issuings',
            'warehouses',
            'master_products',
            'product_types',
            'product_categories',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- #4 Team

    public function test_store_manual_creates_issuing_without_team(): void
    {
        $this->fakeDocumentNumber();

        $response = app(InventoryIssuingController::class)->storeManual(
            Request::create('/warehouse/inventory-issuings/store-manual', 'POST', [
                'received_by' => 2,
                'warehouse_id' => 1,
                'remarks' => 'Barang untuk teknisi',
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $issuing = InventoryIssuing::findOrFail($response->getData(true)['data']['id']);

        $this->assertNull($issuing->team_id);
        $this->assertSame(2, (int) $issuing->received_by);
        $this->assertSame('pending', $issuing->status);
        $this->assertStringStartsWith('MI-', $issuing->reference_no);
        $this->assertTrue($issuing->isManual());
    }

    public function test_store_manual_ignores_team_sent_by_an_old_form(): void
    {
        $this->fakeDocumentNumber();

        $response = app(InventoryIssuingController::class)->storeManual(
            Request::create('/warehouse/inventory-issuings/store-manual', 'POST', [
                'received_by' => 2,
                'team_id' => 99, // tabel teams bahkan tidak ada: tidak boleh divalidasi lagi
                'warehouse_id' => 1,
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertNull(InventoryIssuing::findOrFail($response->getData(true)['data']['id'])->team_id);
    }

    public function test_store_manual_still_requires_receiver(): void
    {
        $this->fakeDocumentNumber();

        $response = app(InventoryIssuingController::class)->storeManual(
            Request::create('/warehouse/inventory-issuings/store-manual', 'POST', [
                'warehouse_id' => 1,
            ])
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('received_by', $response->getData(true)['errors']);
        $this->assertSame(0, InventoryIssuing::count());
    }

    public function test_manual_flag_follows_reference_number(): void
    {
        $this->assertTrue((new InventoryIssuing(['reference_no' => 'MI-AB12C', 'status' => 'pending']))->itemsEditableManually());
        $this->assertTrue((new InventoryIssuing(['reference_no' => null, 'status' => 'draft']))->itemsEditableManually());
        $this->assertFalse((new InventoryIssuing(['reference_no' => 'MI-AB12C', 'status' => 'processed']))->itemsEditableManually());
        // Nomor Material Issue dari Material Assign ("JKT-MI/..") bukan manual.
        $this->assertFalse((new InventoryIssuing(['reference_no' => 'JKT-MI/26-12/0001', 'status' => 'pending']))->isManual());
    }

    // ------------------------------------------------------------- #5 Delete

    public function test_delete_item_removes_item_and_serial_links_without_touching_serial_status(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 2);
        $this->seedSerial(501, 'DIF-001', 100);
        $this->linkSerial(200, 501, 1);
        DB::table('inventory_issuing_items')->where('id', 200)->update(['serial_number_id' => 501]);

        $response = app(InventoryIssuingController::class)->deleteItem(1, 200);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertDatabaseMissing('inventory_issuing_items', ['id' => 200]);
        $this->assertDatabaseMissing('inventory_issuing_item_serials', ['inventory_issuing_item_id' => 200]);
        $this->assertSame('ready', DB::table('serial_numbers')->where('id', 501)->value('status'));
    }

    public function test_delete_item_does_not_reset_a_serial_that_moved_on(): void
    {
        // SN sempat dipakai alur lain setelah di-scan ke WI pending ini: hapus item
        // tidak boleh memaksa status SN kembali ke ready.
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 1);
        $this->seedSerial(501, 'DIF-001', 100, 'on_hand');
        DB::table('inventory_issuing_items')->where('id', 200)->update(['serial_number_id' => 501]);

        $response = app(InventoryIssuingController::class)->deleteItem(1, 200);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('on_hand', DB::table('serial_numbers')->where('id', 501)->value('status'));
    }

    public function test_delete_item_rejected_for_material_assign_issuing(): void
    {
        $this->seedIssuing(1, 'JKT-MI/26-12/0001', 'pending');
        $this->seedItem(200, 1, 100, 1);

        $response = app(InventoryIssuingController::class)->deleteItem(1, 200);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertDatabaseHas('inventory_issuing_items', ['id' => 200]);
    }

    public function test_delete_item_rejected_once_issuing_is_ready(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'processed');
        $this->seedItem(200, 1, 100, 1);

        $response = app(InventoryIssuingController::class)->deleteItem(1, 200);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertDatabaseHas('inventory_issuing_items', ['id' => 200]);
    }

    public function test_delete_selected_items_removes_only_chosen_rows(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 1);
        $this->seedItem(201, 1, 110, 2);
        $this->seedItem(202, 1, 110, 3);

        $response = app(InventoryIssuingController::class)->deleteItems(
            Request::create('/warehouse/inventory-issuings/1/delete-items', 'POST', ['item_ids' => [200, 202]]),
            1
        );

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame([201], DB::table('inventory_issuing_items')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_delete_selected_requires_at_least_one_item(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 1);

        $response = app(InventoryIssuingController::class)->deleteItems(
            Request::create('/warehouse/inventory-issuings/1/delete-items', 'POST', ['item_ids' => []]),
            1
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Pilih minimal satu data yang ingin dihapus.', $response->getData(true)['message']);
        $this->assertDatabaseHas('inventory_issuing_items', ['id' => 200]);
    }

    public function test_delete_selected_refuses_items_of_another_issuing(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedIssuing(2, 'MI-ZZ99Z', 'pending');
        $this->seedItem(200, 1, 100, 1);
        $this->seedItem(300, 2, 100, 1);

        $response = app(InventoryIssuingController::class)->deleteItems(
            Request::create('/warehouse/inventory-issuings/1/delete-items', 'POST', ['item_ids' => [200, 300]]),
            1
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(2, DB::table('inventory_issuing_items')->count());
    }

    // ----------------------------------------------------------- #5 Edit qty

    public function test_update_item_qty_raises_unit_quantity_and_opens_serial_slots(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 2);
        $this->seedSerial(501, 'DIF-001', 100);
        $this->seedSerial(502, 'DIF-002', 100);
        $this->linkSerial(200, 501, 1);
        $this->linkSerial(200, 502, 2);

        $response = $this->updateQty(1, 200, 3);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $data = $response->getData(true)['data'];
        $this->assertSame(3, $data['quantity']);
        $this->assertSame(3, $data['required_serial_count']);
        $this->assertSame(2, $data['linked_serial_count']);
        $this->assertSame(3, (int) DB::table('inventory_issuing_items')->where('id', 200)->value('quantity_requested'));
        // SN yang sudah di-scan tetap terpasang; slot ke-3 menunggu scan.
        $this->assertSame(2, DB::table('inventory_issuing_item_serials')->where('inventory_issuing_item_id', 200)->count());
    }

    public function test_update_item_qty_may_lower_down_to_linked_serial_count(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'draft');
        $this->seedItem(200, 1, 100, 3);
        $this->seedSerial(501, 'DIF-001', 100);
        $this->linkSerial(200, 501, 1);

        $response = $this->updateQty(1, 200, 1);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame(1, (int) DB::table('inventory_issuing_items')->where('id', 200)->value('quantity_requested'));
    }

    public function test_update_item_qty_rejects_quantity_below_linked_serial_count(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 3);
        $this->seedSerial(501, 'DIF-001', 100);
        $this->seedSerial(502, 'DIF-002', 100);
        $this->linkSerial(200, 501, 1);
        $this->linkSerial(200, 502, 2);

        $response = $this->updateQty(1, 200, 1);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('(2 SN)', $response->getData(true)['message']);
        $this->assertSame(3, (int) DB::table('inventory_issuing_items')->where('id', 200)->value('quantity_requested'));
    }

    public function test_update_item_qty_counts_legacy_serial_column_without_pivot(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 100, 2);
        $this->seedSerial(501, 'DIF-001', 100);
        DB::table('inventory_issuing_items')->where('id', 200)->update(['serial_number_id' => 501]);

        $this->assertSame(422, $this->updateQty(1, 200, 0)->getStatusCode());
        $this->assertSame(200, $this->updateQty(1, 200, 1)->getStatusCode());
    }

    public function test_update_item_qty_rejects_below_allocated_batch_bottles(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 110, 4);
        $this->seedSerial(601, 'RAF100B1', 110);
        $this->seedSerial(602, 'RAF100B2', 110);
        $this->linkSerial(200, 601, 1, 2);
        $this->linkSerial(200, 602, 2, 2);

        $rejected = $this->updateQty(1, 200, 3);
        $this->assertSame(422, $rejected->getStatusCode());
        $this->assertStringContainsString('(4)', $rejected->getData(true)['message']);

        $this->assertSame(200, $this->updateQty(1, 200, 6)->getStatusCode());
    }

    public function test_update_item_qty_rejected_for_material_assign_issuing(): void
    {
        $this->seedIssuing(1, 'JKT-MI/26-12/0001', 'pending');
        $this->seedItem(200, 1, 110, 2);

        $response = $this->updateQty(1, 200, 5);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(2, (int) DB::table('inventory_issuing_items')->where('id', 200)->value('quantity_requested'));
    }

    public function test_update_item_qty_rejected_once_issuing_is_ready(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'processed');
        $this->seedItem(200, 1, 110, 2);

        $this->assertSame(403, $this->updateQty(1, 200, 5)->getStatusCode());
    }

    public function test_update_item_qty_rejects_zero_and_fractions(): void
    {
        $this->seedIssuing(1, 'MI-AB12C', 'pending');
        $this->seedItem(200, 1, 110, 2);

        $this->assertSame(422, $this->updateQty(1, 200, 0)->getStatusCode());
        $this->assertSame(422, $this->updateQty(1, 200, 1.5)->getStatusCode());
        $this->assertSame(422, $this->updateQty(1, 200, 'abc')->getStatusCode());
        $this->assertSame(2, (int) DB::table('inventory_issuing_items')->where('id', 200)->value('quantity_requested'));
    }

    // ------------------------------------------------------------- helpers

    private function fakeDocumentNumber(): void
    {
        $this->app->instance(DocumentNumberService::class, new class extends DocumentNumberService {
            public function __construct()
            {
            }

            public function generate(...$args): string
            {
                return 'JKT-WI/26-12/0001';
            }
        });
    }

    private function updateQty(int $issuingId, int $itemId, mixed $quantity)
    {
        return app(InventoryIssuingController::class)->updateItemQty(
            Request::create("/warehouse/inventory-issuings/{$issuingId}/items/{$itemId}/quantity", 'POST', ['quantity' => $quantity]),
            $issuingId,
            $itemId
        );
    }

    private function seedIssuing(int $id, ?string $referenceNo, string $status): void
    {
        DB::table('inventory_issuings')->insert([
            'id' => $id,
            'issuing_number' => 'JKT-WI/26-12/000'.$id,
            'branch_id' => 1,
            'warehouse_id' => 1,
            'reference_no' => $referenceNo,
            'received_by' => 2,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedItem(int $itemId, int $issuingId, int $productId, float $quantity): void
    {
        DB::table('inventory_issuing_items')->insert([
            'id' => $itemId,
            'inventory_issuing_id' => $issuingId,
            'product_id' => $productId,
            'quantity_requested' => $quantity,
            'quantity_issued' => 0,
            'quantity_received' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedSerial(int $serialId, string $serialNumber, int $productId, string $status = 'ready'): void
    {
        DB::table('serial_numbers')->insert([
            'id' => $serialId,
            'serial_number' => $serialNumber,
            'master_product_id' => $productId,
            'warehouse_id' => 1,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkSerial(int $itemId, int $serialId, int $unitIndex, ?int $quantity = null): void
    {
        DB::table('inventory_issuing_item_serials')->insert([
            'inventory_issuing_item_id' => $itemId,
            'serial_number_id' => $serialId,
            'unit_index' => $unitIndex,
            'quantity' => $quantity,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
