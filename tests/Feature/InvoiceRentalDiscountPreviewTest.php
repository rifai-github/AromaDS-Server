<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceController;
use App\Models\Finance\Invoice;
use App\Models\FinanceTaxCode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Item 10 (Des 2026): diskon per baris rental di tab Rental langsung dipratinjau
 * (Total Setelah Diskon, Total Diskon Rental, Subtotal/Discount/PPN/Grand Total) lewat
 * endpoint preview-discounts yang menghitung seperti SAVE tetapi tidak menyimpan apa pun.
 */
class InvoiceRentalDiscountPreviewTest extends TestCase
{
    private const TABLES = [
        'invoices', 'invoice_rental_details', 'invoice_details', 'customers',
        'tax_settings', 'finance_tax_codes', 'customer_tax_settings',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('invoice_status')->nullable();
            $t->date('invoice_date')->nullable();
            $t->string('tax_code')->nullable();
            $t->boolean('ppn_exempt')->default(false);
            $t->decimal('subtotal', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('subtotal_after_discount', 15, 2)->default(0);
            $t->decimal('tax_amount', 15, 2)->default(0);
            $t->decimal('total_amount', 15, 2)->default(0);
            $t->decimal('grand_total', 15, 2)->default(0);
            $t->decimal('total_paid', 15, 2)->default(0);
            $t->decimal('outstanding', 15, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('invoice_rental_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->decimal('total_price', 15, 2)->default(0);
            $t->decimal('discount_amount', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('invoice_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->decimal('total_price', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('ppn_code')->nullable();
            $t->string('npwp')->nullable();
            $t->text('npwp_address')->nullable();
            $t->text('address')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tax_settings', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('tax_code')->nullable();
            $t->string('tax_type')->nullable();
            $t->decimal('tax_rate', 8, 2)->default(0);
            $t->boolean('is_default')->default(false);
            $t->date('effective_date')->nullable();
            $t->date('end_date')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('finance_tax_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->string('description')->nullable();
            $t->text('ppn_status')->nullable();
            $t->string('invoice_status')->nullable();
            $t->string('faktur_pajak_status')->nullable();
            $t->string('customer_status')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('customer_tax_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('tax_number')->nullable();
            $t->text('tax_address')->nullable();
            $t->string('ppn_code')->nullable();
            $t->date('effective_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        FinanceTaxCode::create([
            'code' => '01',
            'description' => 'PPN normal',
            'invoice_status' => 'Tercetak',
            'faktur_pajak_status' => 'Tercetak',
            'customer_status' => 'Bayar & setor oleh penjual',
            'is_active' => true,
        ]);

        DB::table('customers')->insert(['id' => 1, 'name' => 'PT Uji', 'ppn_code' => '01', 'address' => 'Jakarta']);
        // Tersimpan: subtotal 1.500.000 (rental 1.000.000 + 500.000), diskon 100.000,
        // PPN 11% x 1.400.000 = 154.000, grand total 1.554.000, sudah dibayar 54.000.
        DB::table('invoices')->insert([
            'id' => 10, 'invoice_number' => 'INV/26-12/0001', 'customer_id' => 1, 'invoice_status' => 'draft',
            'invoice_date' => '2026-12-01', 'tax_code' => '01',
            'subtotal' => 1500000, 'discount_amount' => 100000, 'subtotal_after_discount' => 1400000,
            'tax_amount' => 154000, 'total_amount' => 1554000, 'grand_total' => 1554000,
            'total_paid' => 54000, 'outstanding' => 1500000,
        ]);
        DB::table('invoice_rental_details')->insert([
            ['id' => 1, 'invoice_id' => 10, 'total_price' => 1000000, 'discount_amount' => 100000],
            ['id' => 2, 'invoice_id' => 10, 'total_price' => 500000, 'discount_amount' => 0],
        ]);
        DB::table('invoices')->insert(['id' => 11, 'customer_id' => 1, 'invoice_status' => 'draft']);
        DB::table('invoice_rental_details')->insert(['id' => 3, 'invoice_id' => 11, 'total_price' => 700000]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function preview(array $discounts, int $invoiceId = 10)
    {
        $request = Request::create('/x', 'POST', ['discounts' => $discounts]);

        return (new InvoiceController)->previewRentalDiscounts($request, Invoice::find($invoiceId));
    }

    private function snapshot(): array
    {
        return [
            DB::table('invoices')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('invoice_rental_details')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_preview_returns_updated_totals_without_touching_the_database(): void
    {
        $before = $this->snapshot();

        // Baris 1 diskon jadi 200.000, baris 2 jadi 50.000 (belum disimpan).
        $response = $this->preview(['1' => 200000, '2' => 50000]);
        $data = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode(), json_encode($data));
        $this->assertSame('success', $data['status']);
        $this->assertTrue($data['preview']);

        $lines = collect($data['lines'])->keyBy('id');
        $this->assertEquals(800000, $lines[1]['net_total']);
        $this->assertSame('800.000', $lines[1]['formatted_net_total']);
        $this->assertEquals(450000, $lines[2]['net_total']);

        $this->assertEquals(1500000, $data['subtotal']);
        $this->assertEquals(250000, $data['discount_amount']);
        $this->assertSame('250.000', $data['formatted_discount']);
        $this->assertEquals(1250000, $data['subtotal_after_discount']);
        $this->assertEquals(137500, $data['tax_amount']);
        $this->assertSame('137.500', $data['formatted_tax']);
        $this->assertEquals(1387500, $data['grand_total']);
        $this->assertSame('1.387.500', $data['formatted_grand_total']);
        $this->assertEquals(1333500, $data['outstanding']);
        $this->assertTrue($data['show_discount']);
        $this->assertTrue($data['show_tax']);

        $this->assertSame($before, $this->snapshot(), 'pratinjau tidak boleh mengubah database');
    }

    public function test_lines_not_sent_keep_their_stored_discount(): void
    {
        $data = $this->preview(['2' => 100000])->getData(true);

        // Baris 1 tetap 100.000 dari database + baris 2 100.000.
        $this->assertEquals(200000, $data['discount_amount']);
        $this->assertEquals(1300000, $data['subtotal_after_discount']);
        $this->assertEquals(143000, $data['tax_amount']);
    }

    public function test_preview_rejects_discount_above_line_total_and_foreign_lines(): void
    {
        $before = $this->snapshot();

        $tooBig = $this->preview(['2' => 600000]);
        $this->assertSame(422, $tooBig->getStatusCode());
        $this->assertSame(2, $tooBig->getData(true)['rental_detail_id']);

        $foreign = $this->preview(['3' => 1000]);
        $this->assertSame(404, $foreign->getStatusCode());

        $this->assertSame($before, $this->snapshot());
    }

    public function test_preview_is_refused_for_non_draft_invoice(): void
    {
        DB::table('invoices')->where('id', 10)->update(['invoice_status' => 'approved']);

        $this->assertSame(403, $this->preview(['1' => 0])->getStatusCode());
    }

    public function test_route_uses_the_same_permission_as_saving_the_discount(): void
    {
        $preview = Route::getRoutes()->getByName('finance.invoices.preview-discounts');
        $save = Route::getRoutes()->getByName('finance.finance.invoices.rental-details.discount');

        $this->assertNotNull($preview);
        $this->assertSame(['POST'], $preview->methods());
        $this->assertContains('permission:finance.invoices.update', $preview->gatherMiddleware());
        $this->assertContains('permission:finance.invoices.update', $save->gatherMiddleware());
    }
}
