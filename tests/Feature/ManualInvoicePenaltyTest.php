<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tim 30 Nov 2026: invoice penalti terminasi dibuat manual, tanpa PPN, masuk Billing Group kontrak
 * yang diterminasi. Dicoba di browser lokal (Create Invoice -> Billing Group + Tanpa PPN ->
 * tersimpan billing_group_id, contract_number, ppn_exempt, PPN 0; Recalculate tetap PPN 0).
 */
class ManualInvoicePenaltyTest extends TestCase
{
    public function test_manual_invoice_supports_billing_group_reference_and_ppn_exemption(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Finance/InvoiceController.php'));
        $view = file_get_contents(resource_path('views/finance/invoices/index.blade.php'));
        $routes = file_get_contents(base_path('routes/web.php'));

        $this->assertStringContainsString("'billing_group_id' => 'nullable|integer|exists:billing_groups,id',", $controller);
        $this->assertStringContainsString("'billing_group_id' => \$billingGroup?->id,", $controller);
        $this->assertStringContainsString("if (\$ppnExempt) {", $controller);
        // Semua jalur hitung ulang memakai tanda tanpa PPN yang tersimpan.
        // (Item 10 Des 2026: + pratinjau diskon rental previewRentalDiscounts = 6 jalur.)
        $this->assertSame(6, substr_count($controller, '(bool) $invoice->ppn_exempt'));
        $this->assertStringContainsString('name="ppn_exempt" id="ppn_exempt"', $view);
        $this->assertStringContainsString('name="billing_group_id" id="billing_group_id"', $view);
        $this->assertStringContainsString("Route::get('invoices/customer-billing-groups'", $routes);
    }

    public function test_recalculate_keeps_header_amount_of_invoice_without_lines(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Finance/InvoiceController.php'));

        $this->assertStringContainsString('$hasLines = $invoice->invoiceRentalDetails()->exists() || $invoice->invoiceDetails()->exists();', $controller);
        $this->assertStringContainsString("\$subtotal = \$hasLines ? \$this->calculateInvoiceSubtotal(\$invoice) : round((float) \$invoice->subtotal, 2);", $controller);
    }
}
