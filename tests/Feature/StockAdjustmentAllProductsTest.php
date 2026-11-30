<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tim 30 Nov 2026 (implementasi gudang 2 Des): Add Item Stock Adjustment kosong karena hanya
 * menampilkan produk yang sudah tercatat di gudang, dan modalnya muncul di kiri.
 */
class StockAdjustmentAllProductsTest extends TestCase
{
    public function test_add_item_lists_every_stockable_good_and_modal_is_centered(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Warehouse/StockAdjustmentController.php'));
        $view = file_get_contents(resource_path('views/warehouse/stock-adjustments/show.blade.php'));

        $this->assertStringNotContainsString("MasterProduct::whereHas('warehouseProducts'", $controller);
        $this->assertStringContainsString("'in_warehouse' => \$inWarehouse,", $controller);
        $this->assertStringContainsString('document.body.appendChild(modal);', $view);
        $this->assertStringContainsString("modal.style.justifyContent = 'center';", $view);
    }
}
