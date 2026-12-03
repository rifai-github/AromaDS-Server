<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * QA 3 Des 2026:
 * - Stock View: sortir ascending/descending tidak jalan (tak ada data-column / sort di server).
 * - Master Customer Tax ikut Hirarki Data seperti Master Customer.
 */
class StockViewSortAndCustomerTaxScopeTest extends TestCase
{
    public function test_stock_view_headers_are_sortable_server_side(): void
    {
        $view = file_get_contents(resource_path('views/marketing/stock-view/index.blade.php'));
        foreach (['name', 'sku', 'warehouse', 'quantity'] as $column) {
            $this->assertStringContainsString('data-column="'.$column.'"', $view);
        }

        $controller = file_get_contents(app_path('Http/Controllers/Marketing/StockViewController.php'));
        $this->assertStringContainsString("\$request->input('direction')", $controller);
        $this->assertStringContainsString('orderByRaw($sortable[$sort]', $controller);
        $this->assertStringNotContainsString("orderBy('quantity', 'desc')", $controller);
    }

    public function test_customer_tax_list_and_dropdowns_follow_customer_access(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Company/CustomerTaxController.php'));

        $this->assertStringContainsString('use AccessControlFilterTrait', $controller);
        $this->assertStringContainsString('applyCustomerAccessFilter(Customer::query(), Auth::user())', $controller);
        $this->assertStringContainsString('$this->applyCustomerTaxAccessFilter($query);', $controller);
        $this->assertStringNotContainsString("Customer::orderBy('name')->get(['id', 'name'])", $controller);
        $this->assertStringNotContainsString("'total' => CustomerTax::count()", $controller);
    }
}
