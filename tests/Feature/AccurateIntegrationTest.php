<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceController;
use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\AccurateReceipt;
use App\Models\Finance\Invoice;
use App\Services\Accurate\AccurateInvoicePayloadBuilder;
use App\Services\Accurate\AccurateInvoiceSyncService;
use App\Services\Accurate\AccurateReceiptPullService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccurateIntegrationTest extends TestCase
{
    private const HOST = 'https://zeus.accurate.id';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'accurate.enabled' => true,
            'accurate.push_enabled' => true,
            'accurate.pull_enabled' => true,
            'accurate.api_token' => 'test-token',
            'accurate.signature_secret' => 'test-secret',
            'accurate.account_url' => 'https://account.accurate.id',
            'accurate.host' => null,
            'accurate.min_interval_ms' => 0,
            'accurate.use_erp_number' => true,
            'accurate.item_source' => 'rental_code',
            'accurate.default_item_no' => 'JASA-SEWA',
            'accurate.auto_create_customer' => false,
            'accurate.branch_map' => ['JKT' => 'Jakarta'],
            'accurate.send_from_date' => null,
            'accurate.max_attempts' => 8,
        ]);
        Cache::flush();

        $this->createSchema();
        (require base_path('database/migrations/2026_12_02_000002_create_accurate_integration_tables.php'))->up();
        $this->seedInvoice();
    }

    public function test_integration_is_off_by_default(): void
    {
        // Check the code default, not the developer's .env.
        $source = file_get_contents(base_path('config/accurate.php'));

        foreach (['ACCURATE_ENABLED', 'ACCURATE_PUSH_ENABLED', 'ACCURATE_PULL_ENABLED', 'ACCURATE_AUTO_CREATE_CUSTOMER'] as $key) {
            $this->assertStringContainsString("env('{$key}', false)", $source);
        }
    }

    public function test_nothing_is_queued_when_push_disabled(): void
    {
        config(['accurate.push_enabled' => false]);

        $sync = app(AccurateInvoiceSyncService::class)->enqueue(Invoice::find(1));

        $this->assertNull($sync);
        $this->assertSame(0, AccurateInvoiceSync::count());
    }

    public function test_cut_off_date_skips_older_invoices_but_manual_send_still_works(): void
    {
        config(['accurate.send_from_date' => '2026-12-01']);
        $service = app(AccurateInvoiceSyncService::class);

        $this->assertNull($service->enqueue(Invoice::find(1)));
        $this->assertNotNull($service->enqueue(Invoice::find(1), null, true));
    }

    public function test_payload_maps_customer_items_tax_branch_and_discount(): void
    {
        $payload = app(AccurateInvoicePayloadBuilder::class)->build(Invoice::find(1));

        $this->assertSame('00003', $payload['customerNo']);
        $this->assertSame('JKT-INV/26-11/0001', $payload['number']);
        $this->assertSame('15/11/2026', $payload['transDate']);
        $this->assertSame('PO-77', $payload['poNumber']);
        $this->assertSame('Jakarta', $payload['branchName']);
        $this->assertTrue($payload['taxable']);
        $this->assertCount(3, $payload['detailItem']);

        [$rental, $prorated, $manual] = $payload['detailItem'];
        $this->assertSame('W300500', $rental['itemNo']);
        $this->assertSame(2, $rental['quantity']);
        $this->assertEquals(100000, $rental['unitPrice']);
        $this->assertEquals(10000, $rental['itemCashDiscount']);
        $this->assertTrue($rental['useTax1']);
        $this->assertStringContainsString('Job JKT-IR/26-11/0001', $rental['detailNotes']);

        // qty x price != total (free qty) -> sent as 1 x total, money preserved.
        $this->assertSame(1, $prorated['quantity']);
        $this->assertEquals(50000, $prorated['unitPrice']);
        $this->assertStringContainsString('Qty 3', $prorated['detailNotes']);

        $this->assertSame('JASA-SEWA', $manual['itemNo']);
        $this->assertArrayNotHasKey('cashDiscount', $payload);
    }

    public function test_missing_customer_code_fails_without_retry(): void
    {
        DB::table('customers')->where('id', 1)->update(['customer_code' => null]);
        Http::fake();

        $service = app(AccurateInvoiceSyncService::class);
        $sync = $service->enqueue(Invoice::find(1));
        $this->assertSame('failed', $service->push($sync));

        $sync->refresh();
        $this->assertSame(AccurateInvoiceSync::STATUS_FAILED, $sync->status);
        $this->assertNull($sync->next_attempt_at);
        $this->assertStringContainsString('kode customer', $sync->last_error);
        Http::assertNothingSent();
    }

    public function test_push_creates_invoice_with_signed_headers_and_records_accurate_id(): void
    {
        Http::fake([
            'account.accurate.id/api/api-token.do' => Http::response(['s' => true, 'd' => ['data usaha' => ['host' => self::HOST]]]),
            self::HOST.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => [], 'sp' => ['pageCount' => 0]]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'd' => ['Berhasil'], 'r' => ['id' => 9001, 'number' => 'JKT-INV/26-11/0001', 'totalAmount' => 288600]]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1), 5);

        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0], $service->pushDue());

        $sync = AccurateInvoiceSync::first();
        $this->assertSame(AccurateInvoiceSync::STATUS_SENT, $sync->status);
        $this->assertSame(9001, (int) $sync->accurate_id);
        $this->assertFalse($sync->total_mismatch);
        $this->assertNotNull($sync->sent_at);

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/sales-invoice/save.do')) {
                return false;
            }

            $timestamp = $request->header('X-Api-Timestamp')[0];
            $expected = base64_encode(hash_hmac('sha256', $timestamp, 'test-secret', true));

            return $request->header('Authorization')[0] === 'Bearer test-token'
                && $request->header('X-Api-Signature')[0] === $expected
                && $request['customerNo'] === '00003'
                && ! isset($request['id']);
        });

        $this->assertDatabaseHas('invoice_activities', ['invoice_id' => 1, 'activity_type' => 'updated']);
    }

    public function test_retry_finds_existing_invoice_by_number_and_updates_instead_of_duplicating(): void
    {
        Http::fake([
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => self::HOST]]),
            self::HOST.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => [['id' => 777, 'number' => 'JKT-INV/26-11/0001']]]),
            self::HOST.'/accurate/api/sales-invoice/detail.do*' => Http::response(['s' => true, 'd' => ['id' => 777, 'detailItem' => [['id' => 31], ['id' => 32], ['id' => 33]]]]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'r' => ['id' => 777, 'number' => 'JKT-INV/26-11/0001']]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $this->assertSame('sent', $service->push($service->enqueue(Invoice::find(1))));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sales-invoice/save.do') && $r['id'] === 777
            && array_column($r['detailItem'], 'id') === [31, 32, 33]);
        $this->assertSame(777, (int) AccurateInvoiceSync::first()->accurate_id);
    }

    public function test_resend_replaces_existing_lines_instead_of_adding(): void
    {
        Http::fake([
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => self::HOST]]),
            // Accurate holds 5 lines (the old doubled invoice); ERP has 3.
            self::HOST.'/accurate/api/sales-invoice/detail.do*' => Http::response(['s' => true, 'd' => ['id' => 777, 'detailItem' => [
                ['id' => 11], ['id' => 12], ['id' => 13], ['id' => 14], ['id' => 15],
            ]]]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'r' => ['id' => 777, 'number' => 'JKT-INV/26-11/0001', 'totalAmount' => 288600]]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $sync = $service->enqueue(Invoice::find(1));
        $sync->update(['accurate_id' => 777, 'status' => AccurateInvoiceSync::STATUS_SENT, 'sent_at' => now()]);

        $this->assertSame('sent', $service->push($service->enqueue(Invoice::find(1), null, true)));

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/sales-invoice/save.do')) {
                return false;
            }
            $lines = $r['detailItem'];

            return $r['id'] === 777
                && count($lines) === 5
                && array_column(array_slice($lines, 0, 3), 'id') === [11, 12, 13]
                && $lines[0]['itemNo'] === 'W300500'
                && $lines[3] === ['id' => 14, '_status' => 'delete']
                && $lines[4] === ['id' => 15, '_status' => 'delete'];
        });
        $this->assertFalse(AccurateInvoiceSync::first()->total_mismatch);
    }

    public function test_ppn_invoice_waits_for_faktur_then_is_queued_on_coretax_import(): void
    {
        DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'draft', 'status' => 'draft', 'coretax_faktur_number' => null]);

        $this->assertTrue($this->controller()->approve(Invoice::find(1))->getData(true)['success']);
        $this->assertSame(0, AccurateInvoiceSync::count());

        $resend = app(\App\Http\Controllers\Finance\AccurateSyncController::class)
            ->resend(Invoice::find(1), app(AccurateInvoiceSyncService::class));
        $this->assertSame(422, $resend->getStatusCode());
        $this->assertSame(0, AccurateInvoiceSync::count());

        Invoice::find(1)->applyCoreTaxFaktur('04002600000000001', now(), 'APPROVED', 'test');

        $sync = AccurateInvoiceSync::where('invoice_id', 1)->first();
        $this->assertNotNull($sync);
        $this->assertSame(AccurateInvoiceSync::STATUS_PENDING, $sync->status);
    }

    public function test_invoice_without_ppn_is_queued_on_approve(): void
    {
        DB::table('invoices')->where('id', 1)->update([
            'invoice_status' => 'draft', 'status' => 'draft', 'coretax_faktur_number' => null, 'tax_amount' => 0, 'tax_obligation' => false,
        ]);

        $this->assertTrue($this->controller()->approve(Invoice::find(1))->getData(true)['success']);

        $this->assertSame(AccurateInvoiceSync::STATUS_PENDING, AccurateInvoiceSync::where('invoice_id', 1)->value('status'));
    }

    public function test_accurate_error_is_stored_and_retried_later(): void
    {
        Http::fake([
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => self::HOST]]),
            self::HOST.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => []]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => false, 'd' => ['Pelanggan dengan no 00003 tidak ditemukan']]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $this->assertSame('failed', $service->push($service->enqueue(Invoice::find(1))));

        $sync = AccurateInvoiceSync::first();
        $this->assertSame(AccurateInvoiceSync::STATUS_FAILED, $sync->status);
        $this->assertSame(1, $sync->attempts);
        $this->assertStringContainsString('tidak ditemukan', $sync->last_error);
        $this->assertTrue($sync->next_attempt_at->isFuture());

        // Not due yet -> the scheduler leaves it alone.
        $this->assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 0], $service->pushDue());
    }

    public function test_total_mismatch_is_flagged(): void
    {
        Http::fake([
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => self::HOST]]),
            self::HOST.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => []]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'r' => ['id' => 1, 'number' => 'JKT-INV/26-11/0001', 'totalAmount' => 291200]]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->push($service->enqueue(Invoice::find(1)));

        $sync = AccurateInvoiceSync::first();
        $this->assertSame(AccurateInvoiceSync::STATUS_SENT, $sync->status);
        $this->assertTrue($sync->total_mismatch);
        $this->assertStringContainsString('beda dengan ERP', $sync->last_error);
    }

    public function test_host_moved_308_rediscovers_host_and_retries(): void
    {
        $newHost = 'https://hera.accurate.id';
        Cache::put('accurate.database_host', self::HOST, now()->addDay());

        Http::fake([
            self::HOST.'/*' => Http::response('', 308),
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => $newHost]]),
            $newHost.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => []]),
            $newHost.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'r' => ['id' => 5, 'number' => 'JKT-INV/26-11/0001']]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $this->assertSame('sent', $service->push($service->enqueue(Invoice::find(1))));
        $this->assertSame($newHost, Cache::get('accurate.database_host'));
    }

    public function test_approve_endpoint_queues_invoice_and_cancel_flags_sent_invoice(): void
    {
        DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'draft', 'status' => 'draft']);

        $this->assertTrue($this->controller()->approve(Invoice::find(1))->getData(true)['success']);

        $sync = AccurateInvoiceSync::where('invoice_id', 1)->first();
        $this->assertNotNull($sync);
        $this->assertSame(AccurateInvoiceSync::STATUS_PENDING, $sync->status);

        $sync->update(['status' => AccurateInvoiceSync::STATUS_SENT, 'accurate_id' => 9001, 'accurate_number' => 'JKT-INV/26-11/0001']);

        $this->assertTrue($this->controller()->cancel(Invoice::find(1))->getData(true)['success']);

        $this->assertSame(AccurateInvoiceSync::STATUS_CANCEL_REQUIRED, $sync->fresh()->status);
    }

    public function test_approve_still_succeeds_when_integration_is_off(): void
    {
        config(['accurate.enabled' => false]);
        DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'draft', 'status' => 'draft']);

        $this->assertTrue($this->controller()->approve(Invoice::find(1))->getData(true)['success']);

        $this->assertSame('approved', Invoice::find(1)->invoice_status);
        $this->assertSame(0, AccurateInvoiceSync::count());
    }

    public function test_pull_receipts_marks_invoice_paid_and_is_idempotent(): void
    {
        $this->fakeReceipts([
            ['id' => 501, 'number' => 'SR-001', 'transDate' => '20/11/2026', 'customer' => ['customerNo' => '00003'],
                'detailInvoice' => [['invoice' => ['number' => 'JKT-INV/26-11/0001'], 'paymentAmount' => 100000]]],
            ['id' => 502, 'number' => 'SR-002', 'transDate' => '25/11/2026', 'customer' => ['customerNo' => '00003'],
                'detailInvoice' => [['invoice' => ['number' => 'JKT-INV/26-11/0001'], 'paymentAmount' => 188600]]],
        ]);

        $service = app(AccurateReceiptPullService::class);
        $summary = $service->pull();

        $this->assertSame(2, $summary['receipts']);
        $this->assertSame(1, $summary['invoices_updated']);

        $invoice = Invoice::find(1);
        $this->assertSame('paid', $invoice->invoice_status);
        $this->assertEquals(288600, (float) $invoice->total_paid);
        $this->assertEquals(0, (float) $invoice->outstanding);
        $this->assertDatabaseHas('invoice_activities', ['invoice_id' => 1, 'activity_type' => 'paid']);

        // Reading the same receipts again must not double count.
        $again = $service->pull();
        $this->assertSame(0, $again['invoices_updated']);
        $this->assertSame(2, AccurateReceipt::count());
        $this->assertEquals(288600, (float) Invoice::find(1)->total_paid);

        $cursor = DB::table('accurate_sync_states')->where('key', AccurateReceiptPullService::CURSOR_KEY)->value('value');
        $this->assertSame('2026-11-25 10:00:00', $cursor);
    }

    public function test_partial_receipt_updates_outstanding_without_marking_paid(): void
    {
        $this->fakeReceipts([
            ['id' => 601, 'number' => 'SR-010', 'transDate' => '20/11/2026',
                'detailInvoice' => [['invoiceNo' => 'JKT-INV/26-11/0001', 'paymentAmount' => 88600]]],
        ]);

        app(AccurateReceiptPullService::class)->pull();

        $invoice = Invoice::find(1);
        $this->assertSame('approved', $invoice->invoice_status);
        $this->assertEquals(88600, (float) $invoice->total_paid);
        $this->assertEquals(200000, (float) $invoice->outstanding);
    }

    public function test_receipt_already_paid_in_erp_via_va_is_not_double_counted(): void
    {
        DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'paid', 'total_paid' => 288600, 'outstanding' => 0]);
        AccurateInvoiceSync::create(['invoice_id' => 1, 'invoice_number' => 'JKT-INV/26-11/0001', 'status' => 'sent', 'accurate_id' => 9001, 'accurate_number' => 'JKT-INV/26-11/0001']);

        $this->fakeReceipts([
            ['id' => 701, 'number' => 'SR-020', 'transDate' => '20/11/2026',
                'detailInvoice' => [['invoice' => ['number' => 'JKT-INV/26-11/0001'], 'paymentAmount' => 288600]]],
        ]);

        $summary = app(AccurateReceiptPullService::class)->pull();

        $this->assertSame(0, $summary['invoices_updated']);
        $this->assertEquals(288600, (float) Invoice::find(1)->total_paid);
        $sync = AccurateInvoiceSync::first();
        $this->assertEquals(288600, (float) $sync->accurate_paid_amount);
        $this->assertFalse($sync->payment_mismatch);
    }

    public function test_receipt_lower_than_erp_payment_is_flagged_not_lowered(): void
    {
        DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'paid', 'total_paid' => 288600, 'outstanding' => 0]);
        AccurateInvoiceSync::create(['invoice_id' => 1, 'invoice_number' => 'JKT-INV/26-11/0001', 'status' => 'sent', 'accurate_id' => 9001, 'accurate_number' => 'JKT-INV/26-11/0001']);

        $this->fakeReceipts([
            ['id' => 801, 'number' => 'SR-030', 'transDate' => '20/11/2026',
                'detailInvoice' => [['invoice' => ['number' => 'JKT-INV/26-11/0001'], 'paymentAmount' => 1000]]],
        ]);

        app(AccurateReceiptPullService::class)->pull();

        $this->assertEquals(288600, (float) Invoice::find(1)->total_paid);
        $this->assertTrue(AccurateInvoiceSync::first()->payment_mismatch);
    }

    public function test_unknown_invoice_number_in_receipt_is_kept_as_unmatched(): void
    {
        $this->fakeReceipts([
            ['id' => 901, 'number' => 'SR-040', 'transDate' => '20/11/2026',
                'detailInvoice' => [['invoice' => ['number' => 'CATALYST-OLD-1'], 'paymentAmount' => 5000]]],
        ]);

        $summary = app(AccurateReceiptPullService::class)->pull();

        $this->assertSame(1, $summary['unmatched']);
        $this->assertDatabaseHas('accurate_receipts', ['invoice_number' => 'CATALYST-OLD-1', 'invoice_id' => null]);
    }

    public function test_customer_missing_in_accurate_is_created_before_invoice(): void
    {
        config(['accurate.auto_create_customer' => true]);
        $this->fakeInvoicePush(customers: []);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));

        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0], $service->pushDue());

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/customer/save.do')
            && $r['customerNo'] === '00003'
            && $r['name'] === 'PT Contoh'
            && $r['email'] === 'ap@contoh.test'
            && $r['billStreet'] === 'Jl. Sudirman 1'
            && $r['billCity'] === 'Jakarta'
            && preg_match('#^\d{2}/\d{2}/\d{4}$#', $r['transDate']) === 1
            && ! isset($r['workPhone']));

        // The customer is saved before the invoice that references it.
        $urls = collect(Http::recorded())->map(fn ($pair) => $pair[0]->url())->values();
        $customerSave = $urls->search(fn ($u) => str_ends_with($u, '/customer/save.do'));
        $invoiceSave = $urls->search(fn ($u) => str_ends_with($u, '/sales-invoice/save.do'));
        $this->assertNotFalse($customerSave);
        $this->assertNotFalse($invoiceSave);
        $this->assertLessThan($invoiceSave, $customerSave);

        $this->assertSame('55', DB::table('accurate_sync_states')->where('key', 'customer:00003')->value('value'));

        $log = DB::table('invoice_activities')->where('invoice_id', 1)->orderByDesc('id')->value('notes');
        $this->assertStringContainsString('Customer 00003 dibuat otomatis di Accurate', (string) $log);
    }

    public function test_existing_accurate_customer_is_not_created_or_changed(): void
    {
        config(['accurate.auto_create_customer' => true]);
        $this->fakeInvoicePush(customers: [['id' => 12, 'customerNo' => '00003', 'name' => 'PT Contoh (Accurate)']]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));
        $service->pushDue();

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/customer/save.do'));
        $this->assertSame('12', DB::table('accurate_sync_states')->where('key', 'customer:00003')->value('value'));
        $this->assertSame(AccurateInvoiceSync::STATUS_SENT, AccurateInvoiceSync::first()->status);
    }

    public function test_known_customer_is_not_looked_up_again(): void
    {
        config(['accurate.auto_create_customer' => true]);
        $this->fakeInvoicePush(customers: [['id' => 12, 'customerNo' => '00003']]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));
        $service->pushDue();
        $service->enqueue(Invoice::find(1), null, true);
        $service->pushDue();

        $recorded = collect(Http::recorded());
        $this->assertCount(1, $recorded->filter(fn ($pair) => str_contains($pair[0]->url(), '/customer/list.do')));
        $this->assertCount(2, $recorded->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/sales-invoice/save.do')));
    }

    public function test_other_customer_in_lookup_result_does_not_count_as_found(): void
    {
        config(['accurate.auto_create_customer' => true]);
        // If Accurate ignored the filter we must not reuse another customer.
        $this->fakeInvoicePush(customers: [['id' => 99, 'customerNo' => '00004']]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));
        $service->pushDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/customer/save.do') && $r['customerNo'] === '00003');
    }

    public function test_customer_create_failure_stops_invoice_and_retries_later(): void
    {
        config(['accurate.auto_create_customer' => true]);
        Http::fake([
            'account.accurate.id/api/api-token.do' => Http::response(['s' => true, 'd' => ['data usaha' => ['host' => self::HOST]]]),
            self::HOST.'/accurate/api/customer/list.do*' => Http::response(['s' => true, 'd' => []]),
            self::HOST.'/accurate/api/customer/save.do' => Http::response(['s' => false, 'd' => ['Nama Pelanggan harus diisi']]),
            self::HOST.'/accurate/api/sales-invoice/*' => Http::response(['s' => true, 'd' => []]),
        ]);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));

        $this->assertSame(['sent' => 0, 'failed' => 1, 'skipped' => 0], $service->pushDue());

        $sync = AccurateInvoiceSync::first();
        $this->assertSame(AccurateInvoiceSync::STATUS_FAILED, $sync->status);
        $this->assertStringContainsString('Nama Pelanggan', $sync->last_error);
        $this->assertNotNull($sync->next_attempt_at);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/sales-invoice/save.do'));
        $this->assertFalse(DB::table('accurate_sync_states')->where('key', 'customer:00003')->exists());
    }

    public function test_customer_is_not_touched_when_auto_create_is_off(): void
    {
        $this->fakeInvoicePush(customers: []);

        $service = app(AccurateInvoiceSyncService::class);
        $service->enqueue(Invoice::find(1));
        $service->pushDue();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/customer/'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sales-invoice/save.do'));
    }

    public function test_commands_are_noop_when_disabled(): void
    {
        config(['accurate.enabled' => false]);
        Http::fake();

        $this->artisan('accurate:push-invoices')->assertSuccessful();
        $this->artisan('accurate:pull-receipts')->assertSuccessful();
        Http::assertNothingSent();
    }

    private function controller(): InvoiceController
    {
        return app(InvoiceController::class);
    }

    private function fakeInvoicePush(array $customers): void
    {
        Http::fake([
            'account.accurate.id/api/api-token.do' => Http::response(['s' => true, 'd' => ['data usaha' => ['host' => self::HOST]]]),
            self::HOST.'/accurate/api/customer/list.do*' => Http::response(['s' => true, 'd' => $customers]),
            self::HOST.'/accurate/api/customer/save.do' => Http::response(['s' => true, 'd' => ['Berhasil'], 'r' => ['id' => 55, 'customerNo' => '00003']]),
            self::HOST.'/accurate/api/sales-invoice/list.do*' => Http::response(['s' => true, 'd' => []]),
            self::HOST.'/accurate/api/sales-invoice/detail.do*' => Http::response(['s' => true, 'd' => ['id' => 9001, 'detailItem' => []]]),
            self::HOST.'/accurate/api/sales-invoice/save.do' => Http::response(['s' => true, 'd' => ['Berhasil'], 'r' => ['id' => 9001, 'number' => 'JKT-INV/26-11/0001', 'totalAmount' => 288600]]),
        ]);
    }

    private function fakeReceipts(array $receipts): void
    {
        $list = array_map(fn ($r, $i) => ['id' => $r['id'], 'number' => $r['number'], 'lastUpdate' => sprintf('%s 10:00:00', $r['transDate'])], $receipts, array_keys($receipts));
        $details = collect($receipts)->keyBy('id');

        Http::fake([
            'account.accurate.id/*' => Http::response(['s' => true, 'd' => ['host' => self::HOST]]),
            self::HOST.'/accurate/api/sales-receipt/list.do*' => function (Request $request) use ($list) {
                $page = (int) ($request->data()['sp.page'] ?? 1);

                return Http::response(['s' => true, 'd' => $page === 1 ? $list : [], 'sp' => ['page' => $page, 'pageCount' => 1]]);
            },
            self::HOST.'/accurate/api/sales-receipt/detail.do*' => function (Request $request) use ($details) {
                return Http::response(['s' => true, 'd' => $details[(int) $request->data()['id']] ?? []]);
            },
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_code')->nullable();
            $table->string('name')->nullable();
            $table->string('npwp')->nullable();
            $table->string('nik')->nullable();
            $table->string('npwp_address')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('postal_code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code')->nullable();
            $table->string('rental_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number');
            $table->string('po_number')->nullable();
            $table->string('reference_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('billing_group_id')->nullable();
            $table->string('contract_number')->nullable();
            $table->string('period_invoice')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('invoice_status');
            $table->string('status')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('subtotal_after_discount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->decimal('total_paid', 15, 2)->default(0);
            $table->decimal('outstanding', 15, 2)->default(0);
            $table->boolean('tax_obligation')->default(false);
            $table->string('additional_notes')->nullable();
            $table->string('coretax_faktur_number')->nullable();
            $table->date('coretax_faktur_date')->nullable();
            $table->string('coretax_status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoice_rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('master_rental_id')->nullable();
            $table->string('job_no')->nullable();
            $table->string('building_name')->nullable();
            $table->string('rental_name')->nullable();
            $table->string('room_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->integer('qty_free')->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_price', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->string('description')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_price', 15, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id');
            $table->string('activity_type')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Invoice 1: rental 2 x 100.000 (line discount 10.000) + rental billed 50.000 for
     * qty 3 (1 free) + manual line 20.000 = 270.000 - 10.000 = 260.000 + PPN 11% = 288.600.
     */
    private function seedInvoice(): void
    {
        DB::table('customers')->insert(['id' => 1, 'customer_code' => '00003', 'name' => 'PT Contoh', 'email' => 'ap@contoh.test', 'address' => 'Jl. Sudirman 1', 'city' => 'Jakarta']);
        DB::table('branches')->insert(['id' => 1, 'code' => 'JKT', 'name' => 'DKI Jakarta']);
        DB::table('contracts')->insert(['id' => 1, 'contract_number' => 'JKT-CA/26-06/0001', 'branch_id' => 1]);
        DB::table('master_rentals')->insert([
            ['id' => 1, 'rental_code' => 'W300500', 'rental_name' => 'ADS W300 500 ml'],
            ['id' => 2, 'rental_code' => '', 'rental_name' => 'Rental tanpa kode'],
        ]);

        DB::table('invoices')->insert([
            'id' => 1,
            'invoice_number' => 'JKT-INV/26-11/0001',
            'po_number' => 'PO-77',
            'customer_id' => 1,
            'contract_id' => 1,
            'contract_number' => 'JKT-CA/26-06/0001',
            'period_invoice' => '2026-11',
            'invoice_date' => '2026-11-15',
            'due_date' => '2026-12-15',
            'invoice_status' => 'approved',
            'status' => 'approved',
            'subtotal' => 270000,
            'discount_amount' => 10000,
            'subtotal_after_discount' => 260000,
            'tax_amount' => 28600,
            'grand_total' => 288600,
            'total_amount' => 288600,
            'total_paid' => 0,
            'outstanding' => 288600,
            'coretax_faktur_number' => '04002600000000001',
        ]);

        DB::table('invoice_rental_details')->insert([
            ['invoice_id' => 1, 'master_rental_id' => 1, 'job_no' => 'JKT-IR/26-11/0001', 'building_name' => 'Gedung A', 'room_name' => 'Lobby',
                'rental_name' => 'ADS W300 500 ml', 'quantity' => 2, 'qty_free' => 0, 'unit_price' => 100000, 'total_price' => 200000, 'discount_amount' => 10000],
            ['invoice_id' => 1, 'master_rental_id' => 2, 'job_no' => null, 'building_name' => null, 'room_name' => null,
                'rental_name' => 'Rental tanpa kode', 'quantity' => 3, 'qty_free' => 1, 'unit_price' => 20000, 'total_price' => 50000, 'discount_amount' => 0],
        ]);

        DB::table('invoice_details')->insert([
            'invoice_id' => 1, 'description' => 'Ongkos kirim', 'quantity' => 1, 'unit_price' => 20000, 'total_price' => 20000,
        ]);
    }
}
