<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\WarehouseController;
use App\Models\Warehouse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 17 Des 2026: tab Inventory Movements hanya memuat 100 transaksi terbaru. */
class WarehouseMovementsDatatableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('sku')->nullable();
            $table->softDeletes();
        });
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('master_product_id')->nullable();
            foreach (['movement_no', 'movement_type', 'reference_no', 'reference_type', 'notes'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('quantity')->default(0);
            $table->timestamps();
        });

        DB::table('master_products')->insert([['id' => 1, 'name' => 'Pyruz', 'sku' => 'REFSPY50'], ['id' => 2, 'name' => 'Lemon', 'sku' => 'LMN']]);
        DB::table('inventory_movements')->insert(collect(range(1, 150))->map(fn ($i) => [
            'warehouse_id' => 1,
            'master_product_id' => $i === 1 ? 1 : 2,
            'movement_type' => $i === 1 ? 'in' : 'out',
            'reference_no' => 'REF-'.$i,
            'notes' => $i === 1 ? '<b>stok awal</b>' : null,
            'quantity' => $i,
            'created_at' => $i === 1 ? '2026-11-30 08:00:00' : '2026-12-17 08:00:00',
        ])->push([
            'warehouse_id' => 2, 'master_product_id' => 1, 'movement_type' => 'in', 'reference_no' => 'GUDANG-LAIN',
            'notes' => null, 'quantity' => 9, 'created_at' => '2026-11-30 08:00:00',
        ])->all());
    }

    private function movements(array $params = []): array
    {
        $warehouse = (new Warehouse)->forceFill(['id' => 1]);
        $warehouse->exists = true;

        return app(WarehouseController::class)->movements(new Request($params), $warehouse)->getData(true);
    }

    public function test_every_movement_is_reachable_by_paging(): void
    {
        $page = $this->movements(['start' => 100, 'length' => 100]);

        $this->assertSame(150, $page['recordsTotal']);
        $this->assertCount(50, $page['data']);
        $this->assertStringContainsString('REF-1<', $page['data'][49][4], 'transaksi tertua ada di halaman terakhir');
        $this->assertSame('&lt;b&gt;stok awal&lt;/b&gt;', $page['data'][49][5]);
    }

    public function test_column_and_global_search_cover_old_movements(): void
    {
        $column = fn (int $index, string $term) => ['columns' => [$index => ['search' => ['value' => $term]]]];

        $this->assertSame(1, $this->movements($column(0, '30/Nov/2026'))['recordsFiltered']);
        $this->assertSame(149, $this->movements($column(0, '17/Des/2026'))['recordsFiltered']);
        $this->assertSame(1, $this->movements($column(2, 'REFSPY'))['recordsFiltered']);
        $this->assertSame(149, $this->movements($column(1, 'out'))['recordsFiltered']);
        $this->assertSame(1, $this->movements(['search' => ['value' => 'stok awal']])['recordsFiltered']);
    }
}
