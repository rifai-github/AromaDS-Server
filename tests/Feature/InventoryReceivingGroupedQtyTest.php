<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryReceivingController;
use App\Models\InventoryReceiving;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 18 Des 2026 10.15 (JKT-IRC/26-12/0016): produk sama tampil 1 baris, qty total dibagi
 * ke baris-barisnya; tombol "Isi Semua" = Qty Received = Quantity untuk produk tanpa SN.
 */
class InventoryReceivingGroupedQtyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('product_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->boolean('has_serial_number')->default(false);
            $t->boolean('is_unit')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_category_id')->nullable();
            $t->foreignId('product_type_id')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_receivings', function (Blueprint $t) {
            $t->id();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_receiving_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_receiving_id')->nullable();
            $t->foreignId('master_product_id')->nullable();
            $t->decimal('quantity', 10, 2)->default(0);
            $t->decimal('quantity_received', 10, 2)->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
        });

        DB::table('product_categories')->insert([['id' => 1, 'name' => 'Cleaner'], ['id' => 2, 'name' => 'Unit']]);
        DB::table('product_categories')->where('id', 2)->update(['has_serial_number' => true, 'is_unit' => true]);
        DB::table('master_products')->insert([
            ['id' => 10, 'name' => 'Liquid ADS Cleaner', 'product_category_id' => 1],
            ['id' => 20, 'name' => 'Diffuser', 'product_category_id' => 2],
        ]);
        DB::table('inventory_receivings')->insert(['id' => 1, 'status' => 'pending']);
        foreach ([[1, 10], [2, 10], [3, 10], [4, 20]] as [$id, $product]) {
            DB::table('inventory_receiving_items')->insert([
                'id' => $id, 'inventory_receiving_id' => 1, 'master_product_id' => $product, 'quantity' => 1, 'quantity_received' => 0,
            ]);
        }
    }

    private function saveQty(array $data): array
    {
        $response = app(InventoryReceivingController::class)
            ->updateItemQuantity(Request::create('/x', 'POST', $data), InventoryReceiving::findOrFail(1));

        return [$response->getStatusCode(), DB::table('inventory_receiving_items')->orderBy('id')->pluck('quantity_received')->map(fn ($q) => (int) $q)->all()];
    }

    public function test_group_total_is_spread_over_rows_of_the_same_product(): void
    {
        $this->assertSame([200, [1, 1, 0, 0]], $this->saveQty(['item_ids' => [1, 2, 3], 'quantity_received' => 2]));
        $this->assertSame(422, $this->saveQty(['item_ids' => [1, 2, 3], 'quantity_received' => 4])[0]);
    }

    public function test_fill_full_sets_received_to_quantity_except_serial_products(): void
    {
        $this->assertSame([200, [1, 1, 1, 0]], $this->saveQty(['fill_full' => 1]));
    }
}
