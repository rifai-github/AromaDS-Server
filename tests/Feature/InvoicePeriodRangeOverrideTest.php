<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceController;
use App\Models\Finance\Invoice;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Catatan #9 (jawaban klien: "Hanya tanggal itu saja dan hanya invoice itu aja"): Invoice Range di
 * detail invoice hanya berlaku untuk invoice itu - periode tampil disimpan di invoice, preferensi
 * kontrak (contracts.invoice_date_preference) tidak lagi ditulis.
 */
class InvoicePeriodRangeOverrideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->string('contract_status')->nullable();
            $table->string('invoice_date_preference')->nullable();
            $table->string('term_of_payment')->nullable();
            $table->date('start_date')->nullable();
            $table->date('contract_date')->nullable();
            $table->date('first_service_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->string('period_invoice')->nullable();
            $table->string('invoice_status')->nullable();
            $table->string('status')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('invoice_range_mode', 30)->nullable();
            $table->date('period_start_override')->nullable();
            $table->date('period_end_override')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoice_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->string('activity_type');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        foreach (['invoice_activities', 'invoices', 'contracts'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function makeInvoice(array $overrides = []): Invoice
    {
        $id = DB::table('invoices')->insertGetId(array_merge([
            'invoice_number' => 'JKT-INV/26-12/0001',
            'contract_number' => 'JKT-CT/26-01/0001',
            'invoice_status' => 'draft',
            'invoice_date' => '2026-12-10',
            'due_date' => '2027-01-09',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return Invoice::findOrFail($id);
    }

    private function makeContract(array $overrides = []): int
    {
        return DB::table('contracts')->insertGetId(array_merge([
            'contract_number' => 'JKT-CT/26-01/0001',
            'contract_status' => 'active',
            'invoice_date_preference' => 'first_service',
            'term_of_payment' => '30',
            'start_date' => '2026-01-15',
            'contract_date' => '2026-01-10',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function save(Invoice $invoice, array $input)
    {
        $request = Request::create('/finance/invoices/'.$invoice->id.'/update-date-preference', 'POST', $input);

        return app(InvoiceController::class)->updateDatePreference($request, $invoice->id);
    }

    public function test_monthly_range_shows_first_to_last_day_of_the_invoice_date_month(): void
    {
        $invoice = new Invoice([
            'invoice_date' => '2026-12-10',
            'invoice_range_mode' => Invoice::RANGE_MODE_MONTHLY,
        ]);

        $this->assertSame('range 1 December 2026 - 31 December 2026', $invoice->periodRangeText());

        // Follows the current Invoice Date, not a stale stored range.
        $invoice->invoice_date = '2027-02-03';
        $this->assertSame('range 1 February 2027 - 28 February 2027', $invoice->periodRangeText());
    }

    public function test_manual_range_uses_the_stored_period_override(): void
    {
        $invoice = new Invoice([
            'period_invoice' => '2026-12',
            'invoice_range_mode' => Invoice::RANGE_MODE_MANUAL,
            'period_start_override' => '2026-11-15',
            'period_end_override' => '2026-12-14',
        ]);

        $this->assertSame('range 15 November 2026 - 14 December 2026', $invoice->periodRangeText());
    }

    public function test_date_rules_and_empty_override_keep_the_contract_period_text(): void
    {
        $this->assertSame('2026-12', (new Invoice(['period_invoice' => '2026-12', 'invoice_range_mode' => 'first_service']))->periodRangeText());
        $this->assertSame('2026-12', (new Invoice(['period_invoice' => '2026-12', 'invoice_range_mode' => 'manual']))->periodRangeText());
    }

    public function test_saving_monthly_range_stores_it_on_the_invoice_and_leaves_the_contract_untouched(): void
    {
        $contractId = $this->makeContract();
        $invoice = $this->makeInvoice();

        $response = $this->save($invoice, ['preference' => 'monthly', 'manual_date' => '2026-12-10']);

        $this->assertTrue($response->getData(true)['success']);
        $this->assertSame('range 1 December 2026 - 31 December 2026', $response->getData(true)['period_text']);

        $row = DB::table('invoices')->find($invoice->id);
        $this->assertSame('monthly', $row->invoice_range_mode);
        $this->assertSame('2026-12-01', substr($row->period_start_override, 0, 10));
        $this->assertSame('2026-12-31', substr($row->period_end_override, 0, 10));
        // Invoice Date not moved, so the due date is kept.
        $this->assertSame('2026-12-10', substr($row->invoice_date, 0, 10));
        $this->assertSame('2027-01-09', substr($row->due_date, 0, 10));

        $this->assertSame('first_service', DB::table('contracts')->where('id', $contractId)->value('invoice_date_preference'));
        $this->assertTrue(DB::table('invoice_activities')->where('invoice_id', $invoice->id)->where('notes', 'like', '%Monthly Range%')->exists());
    }

    public function test_legacy_end_of_month_value_is_treated_as_monthly_range(): void
    {
        $this->makeContract();
        $invoice = $this->makeInvoice();

        $this->assertTrue($this->save($invoice, ['preference' => 'end_of_month', 'manual_date' => '2026-12-10'])->getData(true)['success']);
        $this->assertSame('monthly', DB::table('invoices')->where('id', $invoice->id)->value('invoice_range_mode'));
    }

    /** Habitat 8 Des 2026: Input Manual cukup tanggal mulai, mis. 9 = tgl 9 s.d. tgl 8. */
    public function test_saving_manual_range_uses_the_typed_start_day(): void
    {
        $contractId = $this->makeContract();
        $invoice = $this->makeInvoice();

        $response = $this->save($invoice, ['preference' => 'manual', 'manual_date' => '2026-12-10', 'anchor_day' => 9]);

        $this->assertTrue($response->getData(true)['success']);
        $fresh = Invoice::findOrFail($invoice->id);
        $this->assertSame('manual', $fresh->invoice_range_mode);
        $this->assertSame('range 9 December 2026 - 8 January 2027', $fresh->periodRangeText());
        $this->assertSame('2026-12-10', $fresh->invoice_date->format('Y-m-d'));
        $this->assertSame('first_service', DB::table('contracts')->where('id', $contractId)->value('invoice_date_preference'));
    }

    public function test_manual_range_requires_a_valid_start_day(): void
    {
        $this->makeContract();
        $invoice = $this->makeInvoice();

        $missing = $this->save($invoice, ['preference' => 'manual', 'manual_date' => '2026-12-10']);
        $this->assertSame(422, $missing->getStatusCode());
        $this->assertSame('Isi tanggal mulai periode (1-31) untuk Input Manual.', $missing->getData(true)['message']);

        $invalid = $this->save($invoice, ['preference' => 'manual', 'manual_date' => '2026-12-10', 'anchor_day' => 32]);
        $this->assertSame(422, $invalid->getStatusCode());
        $this->assertNull(DB::table('invoices')->where('id', $invoice->id)->value('invoice_range_mode'));
    }

    /** Habitat 8 Des 2026: Invoice Range mengubah periode, bukan Invoice Date. */
    public function test_contract_date_rule_changes_the_period_not_the_invoice_date(): void
    {
        $contractId = $this->makeContract(['invoice_date_preference' => 'end_of_month']);
        $invoice = $this->makeInvoice([
            'invoice_range_mode' => 'manual',
            'period_start_override' => '2026-11-01',
            'period_end_override' => '2026-11-30',
        ]);

        $response = $this->save($invoice, ['preference' => 'contract_date', 'manual_date' => '2026-12-10']);

        $this->assertTrue($response->getData(true)['success']);
        $row = DB::table('invoices')->find($invoice->id);
        $this->assertSame('2026-12-10', substr($row->invoice_date, 0, 10));
        $this->assertSame('2027-01-09', substr($row->due_date, 0, 10));
        $this->assertSame('contract_date', $row->invoice_range_mode);
        // Kontrak mulai 15 Jan: periode mulai tgl 15.
        $this->assertSame('2026-12-15', substr($row->period_start_override, 0, 10));
        $this->assertSame('2027-01-14', substr($row->period_end_override, 0, 10));
        $this->assertSame('end_of_month', DB::table('contracts')->where('id', $contractId)->value('invoice_date_preference'));
    }

    public function test_first_service_rule_starts_the_period_on_the_first_service_day(): void
    {
        $this->makeContract(['first_service_date' => '2026-11-03']);
        $invoice = $this->makeInvoice(['invoice_date' => '2026-12-01', 'due_date' => '2026-12-31']);

        $this->assertTrue($this->save($invoice, ['preference' => 'first_service', 'manual_date' => '2026-12-01'])->getData(true)['success']);

        $fresh = Invoice::findOrFail($invoice->id);
        $this->assertSame('range 3 December 2026 - 2 January 2027', $fresh->periodRangeText());
        $this->assertSame('2026-12-01', $fresh->invoice_date->format('Y-m-d'));
    }

    public function test_anchored_period_clamps_short_months_and_follows_period_length(): void
    {
        $range = Invoice::anchoredPeriod(\Illuminate\Support\Carbon::parse('2027-02-20'), 31);
        $this->assertSame(['2027-02-28', '2027-03-30'], [$range['start']->toDateString(), $range['end']->toDateString()]);

        // Tanggal terdekat dengan awal periode kontrak, bukan selalu sesudahnya.
        $nearest = Invoice::anchoredPeriod(\Illuminate\Support\Carbon::parse('2026-06-15'), 9);
        $this->assertSame(['2026-06-09', '2026-07-08'], [$nearest['start']->toDateString(), $nearest['end']->toDateString()]);

        $quarter = Invoice::anchoredPeriod(\Illuminate\Support\Carbon::parse('2026-11-01'), 3, 3);
        $this->assertSame(['2026-11-03', '2027-02-02'], [$quarter['start']->toDateString(), $quarter['end']->toDateString()]);
    }

    public function test_contract_period_clears_the_override(): void
    {
        $this->makeContract();
        $invoice = $this->makeInvoice([
            'invoice_range_mode' => 'monthly',
            'period_start_override' => '2026-12-01',
            'period_end_override' => '2026-12-31',
        ]);

        $this->assertTrue($this->save($invoice, ['preference' => 'contract_period', 'manual_date' => '2026-12-10'])->getData(true)['success']);

        $row = DB::table('invoices')->find($invoice->id);
        $this->assertNull($row->invoice_range_mode);
        $this->assertNull($row->period_start_override);
        $this->assertNull($row->period_end_override);
    }

    public function test_range_can_only_change_while_draft(): void
    {
        $this->makeContract();
        $invoice = $this->makeInvoice(['invoice_status' => 'approved']);

        $response = $this->save($invoice, ['preference' => 'monthly', 'manual_date' => '2026-12-10']);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull(DB::table('invoices')->where('id', $invoice->id)->value('invoice_range_mode'));
    }

    public function test_detail_page_no_longer_reads_or_writes_the_contract_preference(): void
    {
        $show = file_get_contents(resource_path('views/finance/invoices/show.blade.php'));
        $controller = file_get_contents(app_path('Http/Controllers/Finance/InvoiceController.php'));

        $this->assertStringNotContainsString('contract->invoice_date_preference', $show);
        $this->assertStringContainsString('id="invoicePeriodDay"', $show);
        $this->assertStringContainsString('Input Manual', $show);
        $this->assertStringNotContainsString("\$contract->update(['invoice_date_preference'", $controller);
    }
}
