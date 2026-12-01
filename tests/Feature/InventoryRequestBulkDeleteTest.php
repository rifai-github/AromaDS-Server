<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryRequestController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 1 Des 2026: hapus MARS-IRQ/26-12/0003 selalu "Terjadi kesalahan jaringan". Halaman
 * memanggil POST /warehouse/inventory-requests/bulk-delete yang tidak pernah terdaftar, dan request
 * baru berstatus draft padahal hanya pending yang boleh dihapus.
 */
class InventoryRequestBulkDeleteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('inventory_request_items');
        Schema::dropIfExists('inventory_requests');
        Schema::create('inventory_requests', function (Blueprint $t) {
            $t->id();
            $t->string('request_number')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('warehouse_id')->nullable();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->date('request_date')->nullable();
            $t->date('required_date')->nullable();
            $t->string('priority')->nullable();
            $t->text('reason')->nullable();
            $t->text('notes')->nullable();
            $t->string('shipping_tracking_number')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_request_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('inventory_request_id');
            $t->unsignedBigInteger('master_product_id')->nullable();
            $t->decimal('quantity', 12, 2)->nullable();
            $t->integer('approved_qty')->nullable();
            $t->integer('issued_qty')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('inventory_requests')->insert([
            ['id' => 1, 'request_number' => 'MARS-IRQ/26-12/0003', 'status' => 'draft'],
            ['id' => 2, 'request_number' => 'MARS-IRQ/26-12/0002', 'status' => 'completed'],
        ]);
        DB::table('inventory_request_items')->insert(['inventory_request_id' => 1]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('inventory_request_items');
        Schema::dropIfExists('inventory_requests');

        parent::tearDown();
    }

    public function test_bulk_delete_route_exists_and_requires_delete_permission(): void
    {
        $route = Route::getRoutes()->getByName('warehouse.inventory-requests.bulk-delete');

        $this->assertNotNull($route);
        $this->assertSame('warehouse/inventory-requests/bulk-delete', $route->uri());
        $this->assertContains('permission:warehouse.inventory-requests.delete', $route->gatherMiddleware());
    }

    public function test_draft_request_can_be_deleted_but_completed_cannot(): void
    {
        $controller = app(InventoryRequestController::class);

        $response = $controller->bulkDelete(Request::create('/x', 'POST', ['ids' => [2]]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull(DB::table('inventory_requests')->where('id', 2)->value('deleted_at'));

        $response = $controller->bulkDelete(Request::create('/x', 'POST', ['ids' => [1]]));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertNotNull(DB::table('inventory_requests')->where('id', 1)->value('deleted_at'));
    }

    /**
     * Pak Hengky 1 Des 2026: setelah resi diisi, item Issued < Approved diduplikasi jadi IRQ baru
     * berstatus Draft dengan qty kekurangannya.
     */
    public function test_shortfall_items_are_duplicated_into_a_new_draft_request(): void
    {
        DB::table('inventory_requests')->insert([
            'id' => 3, 'request_number' => 'MARS-IRQ/26-12/0002', 'status' => 'completed',
            'branch_id' => 4, 'shipping_tracking_number' => '213123454', 'priority' => 'medium',
        ]);
        DB::table('inventory_request_items')->insert([
            ['id' => 30, 'inventory_request_id' => 3, 'master_product_id' => 600, 'quantity' => 4, 'approved_qty' => 4, 'issued_qty' => 2],
            ['id' => 31, 'inventory_request_id' => 3, 'master_product_id' => 601, 'quantity' => 5, 'approved_qty' => 5, 'issued_qty' => 5],
        ]);

        $numbers = \Mockery::mock(\App\Services\DocumentNumberService::class);
        $numbers->shouldReceive('generate')->once()->andReturn('MARS-IRQ/26-12/0004');
        $this->instance(\App\Services\DocumentNumberService::class, $numbers);

        $controller = app(InventoryRequestController::class);
        $response = $controller->duplicateShortfall(Request::create('/x', 'POST', ['item_ids' => [30, 31]]), \App\Models\InventoryRequest::find(3));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $new = DB::table('inventory_requests')->where('request_number', 'MARS-IRQ/26-12/0004')->first();
        $this->assertSame('draft', $new->status);
        $this->assertSame(4, (int) $new->branch_id);
        $items = DB::table('inventory_request_items')->where('inventory_request_id', $new->id)->get();
        $this->assertCount(1, $items, 'item yang tidak kurang tidak ikut');
        $this->assertSame(600, (int) $items[0]->master_product_id);
        $this->assertEquals(2, $items[0]->quantity, 'qty = Approved - Issued');

        // Tanpa nomor resi belum bisa.
        DB::table('inventory_requests')->where('id', 3)->update(['shipping_tracking_number' => null]);
        $response = $controller->duplicateShortfall(Request::create('/x', 'POST', ['item_ids' => [30]]), \App\Models\InventoryRequest::find(3));
        $this->assertSame(422, $response->getStatusCode());
    }
}
