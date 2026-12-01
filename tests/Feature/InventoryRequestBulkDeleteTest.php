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
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_request_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('inventory_request_id');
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
}
