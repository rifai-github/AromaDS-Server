<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\StockAdjustment;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 7 Des 2026: Stock Opname TIDAK dipisah per kondisi barang. Tiap opname membuat
 * stock adjustment sendiri, dan stok gudang (yang dipakai Material Assign) = hasil hitung
 * opname terakhir. 3 opname = 3 adjustment, bukan dijumlahkan.
 */
class StockOpnameLastCountWinsTest extends TestCase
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
        foreach (['product_categories', 'product_types'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->boolean('has_serial_number')->default(false);
                $table->boolean('is_unit')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->integer('minimum_stock')->nullable();
            $table->integer('maximum_stock')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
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
        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id');
            $table->foreignId('master_product_id');
            $table->integer('quantity')->default(0);
            $table->integer('minimum_stock')->nullable();
            $table->integer('maximum_stock')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->string('movement_type')->nullable();
            $table->string('movement_no')->nullable();
            $table->date('movement_date')->nullable();
            $table->integer('quantity')->default(0);
            $table->string('reference_no')->nullable();
            $table->string('reference_type')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_no')->nullable();
            $table->string('opname_number')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('person_responsible')->nullable();
            $table->date('opname_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('completion_date')->nullable();
            $table->text('completion_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opname_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('system_stock')->default(0);
            $table->integer('physical_stock')->nullable();
            $table->integer('variance')->default(0);
            $table->text('notes')->nullable();
            $table->json('scanned_serial_numbers')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->date('adjustment_date')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('adjustment_qty')->default(0);
            $table->string('adjustment_type')->nullable();
            $table->string('notes')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Petugas Gudang', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branches')->insert(['id' => 1, 'name' => 'Jakarta', 'code' => 'JKT']);
        DB::table('warehouses')->insert(['id' => 1, 'name' => 'Gudang Jakarta', 'branch_id' => 1]);
        DB::table('product_types')->insert(['id' => 2, 'name' => 'Refill', 'has_serial_number' => false, 'is_unit' => false]);
        DB::table('master_products')->insert(['id' => 20, 'product_type_id' => 2, 'name' => 'Refill Bakers Life', 'sku' => 'RF-BL']);
        DB::table('warehouse_products')->insert(['warehouse_id' => 1, 'master_product_id' => 20, 'quantity' => 3]);

        $this->actingAs(User::findOrFail(1));
    }

    private function stock(): int
    {
        return (int) DB::table('warehouse_products')->where('warehouse_id', 1)->where('master_product_id', 20)->value('quantity');
    }

    /** Buat opname lewat controller (stok sistem diambil saat itu), hitung fisik, approve, buat & approve adjustment. */
    private function runOpname(int $physical): void
    {
        $controller = app(StockOpnameController::class);
        $response = $controller->store(Request::create('/', 'POST', [
            'warehouse_id' => 1,
            'opname_date' => now()->toDateString(),
            'status' => 'draft',
        ]));
        $this->assertSame('success', $response->getData(true)['status'], json_encode($response->getData(true)));
        $opname = StockOpname::latest('id')->firstOrFail();

        $detail = $opname->stockOpnameDetails()->where('master_product_id', 20)->firstOrFail();
        $detail->update(['physical_stock' => $physical, 'variance' => $physical - $detail->system_stock]);
        $opname->update(['status' => 'approved']);

        $controller->createAdjustment(Request::create('/', 'POST'), $opname);
        $adjustment = StockAdjustment::where('reason', 'Adjustment from Stock Opname '.$opname->opname_number)->firstOrFail();
        $adjustment->approve(1);
    }

    public function test_three_opnames_make_three_adjustments_and_last_count_is_the_stock(): void
    {
        $this->runOpname(5); // 3 -> 5 (+2)
        $this->assertSame(5, $this->stock());

        $this->runOpname(4); // 5 -> 4 (-1), bukan 5 + 4
        $this->assertSame(4, $this->stock());

        $this->runOpname(7); // 4 -> 7 (+3)
        $this->assertSame(7, $this->stock(), 'Stok gudang = hitungan opname terakhir');

        $this->assertSame(3, StockAdjustment::where('reason', 'like', 'Adjustment from Stock Opname %')->count());
        $this->assertSame(3, StockOpname::count());
    }

    /** Pak Hengky 31 Des 2026 (JKT-SO/26-12/0001): stok dikunci saat opname selesai; mutasi sesudahnya tidak masalah. */
    public function test_system_stock_is_locked_when_the_opname_is_completed(): void
    {
        $setStock = fn (int $qty) => DB::table('warehouse_products')->update(['quantity' => $qty]);
        $controller = app(StockOpnameController::class);
        $setStock(100);
        $controller->store(Request::create('/', 'POST', ['warehouse_id' => 1, 'opname_date' => now()->toDateString(), 'status' => 'draft']));
        $opname = StockOpname::latest('id')->firstOrFail();
        $detail = $opname->stockOpnameDetails()->where('master_product_id', 20)->firstOrFail();
        $opname->start();
        $detail->update(['physical_stock' => 60, 'variance' => 60 - $detail->system_stock]);

        $setStock(95); // keluar 5 selama penghitungan
        $this->travel(1)->hours();
        $opname->fresh()->complete();
        $this->assertSame([95, -35], [$detail->fresh()->system_stock, $detail->fresh()->variance]);

        $setStock(93); // keluar 2 setelah selesai
        $this->travel(1)->hours();
        $opname->fresh()->unpost();
        $opname->fresh()->submitForApproval();
        $this->assertSame(-35, $detail->fresh()->variance, 'tidak dihitung ulang -> kuncinya tetap');

        $opname->fresh()->approve();
        $controller->createAdjustment(Request::create('/', 'POST'), $opname->fresh());
        $adjustment = StockAdjustment::where('reason', $opname->adjustmentReason())->firstOrFail();
        $adjustment->approve(1);
        $this->assertSame(58, $this->stock(), 'fisik 60 - keluar 2 setelah selesai');

        $adjustment->fresh()->rollback(1);
        $adjustment->fresh()->delete();
        $this->travel(1)->hours();
        $opname->fresh()->unpost();
        $detail->fresh()->update(['physical_stock' => 50]);
        $this->travel(1)->hours();
        $opname->fresh()->complete();
        $this->assertSame([93, -43], [$detail->fresh()->system_stock, $detail->fresh()->variance], 'dihitung ulang -> dikunci lagi');
    }

    public function test_stock_issued_after_the_opname_does_not_block_its_adjustment(): void
    {
        [, $adjustment] = $this->opnameWithDraftAdjustment(0); // sistem 3, fisik 0 -> decrease 3
        DB::table('warehouse_products')->update(['quantity' => 2]);

        $adjustment->approve(1);

        $this->assertSame(0, $this->stock());
        $item = $adjustment->items()->first();
        $this->assertSame(2, $item->adjustment_qty);
        $this->assertStringContainsString('semula 3', $item->notes);
    }

    /** Opname approved + adjustment draft dibuat, belum di-approve. */
    private function opnameWithDraftAdjustment(int $physical): array
    {
        $controller = app(StockOpnameController::class);
        $controller->store(Request::create('/', 'POST', [
            'warehouse_id' => 1,
            'opname_date' => now()->toDateString(),
            'status' => 'draft',
        ]));
        $opname = StockOpname::latest('id')->firstOrFail();
        $detail = $opname->stockOpnameDetails()->where('master_product_id', 20)->firstOrFail();
        $detail->update(['physical_stock' => $physical, 'variance' => $physical - $detail->system_stock]);
        $opname->update(['status' => 'approved']);
        $controller->createAdjustment(Request::create('/', 'POST'), $opname);

        return [$opname->fresh(), StockAdjustment::where('reason', $opname->adjustmentReason())->firstOrFail()];
    }

    public function test_deleting_draft_opname_adjustment_reopens_opname_so_it_can_be_recreated(): void
    {
        // Tim 7 Des 2026 (BTM-SO/26-12/0002): adjustment dihapus -> opname tidak bisa dibuatkan lagi.
        [$opname, $adjustment] = $this->opnameWithDraftAdjustment(5);
        $this->assertSame('completed', $opname->status);
        $this->assertFalse($opname->canCreateStockAdjustment());

        $response = app(\App\Http\Controllers\Warehouse\StockAdjustmentController::class)->destroy($adjustment);
        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertSame('approved', $opname->fresh()->status);

        app(StockOpnameController::class)->createAdjustment(Request::create('/', 'POST'), $opname->fresh());
        $recreated = StockAdjustment::where('reason', $opname->adjustmentReason())->firstOrFail();
        $this->assertNotSame($adjustment->id, $recreated->id);
        $recreated->approve(1);
        $this->assertSame(5, $this->stock());
    }

    public function test_opname_completed_whose_adjustment_was_already_deleted_can_create_again(): void
    {
        // Data prod yang sudah terlanjur: adjustment terhapus dengan kode lama, opname tetap completed.
        [$opname, $adjustment] = $this->opnameWithDraftAdjustment(6);
        $adjustment->delete();
        $opname->update(['status' => 'completed']);

        $this->assertTrue($opname->fresh()->canCreateStockAdjustment());
        $response = app(StockOpnameController::class)->createAdjustment(Request::create('/', 'POST'), $opname->fresh());
        $this->assertSame('success', $response->getData(true)['status'], json_encode($response->getData(true)));
        $this->assertFalse($opname->fresh()->canCreateStockAdjustment(), 'Tidak bisa dobel setelah dibuat ulang');
    }

    public function test_approved_adjustment_cannot_be_deleted(): void
    {
        [$opname, $adjustment] = $this->opnameWithDraftAdjustment(5);
        $adjustment->approve(1);

        $response = app(\App\Http\Controllers\Warehouse\StockAdjustmentController::class)->destroy($adjustment->fresh());
        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotNull(StockAdjustment::find($adjustment->id));
        $this->assertSame('completed', $opname->fresh()->status);
        $this->assertSame(5, $this->stock());
    }

    public function test_create_opname_form_has_no_condition_picker(): void
    {
        $view = file_get_contents(resource_path('views/warehouse/stock-opnames/index.blade.php'));
        $this->assertStringNotContainsString('Kondisi Barang', $view);
        $this->assertStringNotContainsString('condition_status', $view);
    }
}
