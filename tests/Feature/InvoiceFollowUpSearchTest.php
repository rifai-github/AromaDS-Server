<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceFollowUpController;
use App\Models\Finance\Invoice;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Catatan #31: menu Invoice - Follow Up = pencarian kontrak dengan invoice OUTSTANDING (status
 * bukan draft/paid/cancelled, sisa > 0), PIC kontrak (email/telepon ikut izin "PIC Info"), detail
 * dan umur invoice (dari "Diterima Pada" bila ada, selain itu Invoice Date, s.d. hari ini).
 */
class InvoiceFollowUpSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('data_restriction')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customer_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('salutation')->nullable();
            $table->string('position')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('customer_signing_1_id')->nullable();
            $table->unsignedBigInteger('customer_signing_2_id')->nullable();
            $table->unsignedBigInteger('customer_signing_3_id')->nullable();
            $table->unsignedBigInteger('customer_signing_4_id')->nullable();
            $table->string('pic_service_email')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('marketing_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('billing_groups', function (Blueprint $table) {
            $table->id();
            $table->string('billing_group_name')->nullable();
            $table->string('pic_name')->nullable();
            $table->string('pic_email')->nullable();
            $table->string('pic_phone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('billing_group_id')->nullable();
            $table->string('period_invoice')->nullable();
            $table->string('invoice_status')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('grand_total', 15, 2)->nullable();
            $table->decimal('total_paid', 15, 2)->nullable();
            $table->decimal('outstanding', 15, 2)->nullable();
            $table->string('diterima_oleh')->nullable();
            $table->dateTime('pada')->nullable();
            $table->string('invoice_range_mode', 30)->nullable();
            $table->date('period_start_override')->nullable();
            $table->date('period_end_override')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoice_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->date('follow_up_date');
            $table->string('follow_up_type')->nullable();
            $table->text('notes');
            $table->string('status')->nullable();
            $table->string('received_by')->nullable();
            $table->unsignedBigInteger('feedback_option_id')->nullable();
            $table->date('target_date')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_options', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('option_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_option_id');
            $table->string('option_name');
            $table->string('label')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ([
            'option_details', 'master_options', 'invoice_follow_ups', 'invoices', 'billing_groups',
            'contracts', 'customer_contacts', 'customers', 'user_roles', 'roles', 'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function invoice(array $values): int
    {
        return DB::table('invoices')->insertGetId(array_merge([
            'invoice_status' => 'sent',
            'invoice_date' => '2026-10-01',
            'grand_total' => 1000000,
            'total_paid' => 0,
            'outstanding' => 1000000,
            'created_at' => now(),
            'updated_at' => now(),
        ], $values));
    }

    public function test_aging_counts_from_diterima_pada_when_filled(): void
    {
        $invoice = new Invoice(['invoice_date' => '2026-09-01', 'pada' => '2026-10-22 14:30:00']);

        $aging = $invoice->agingSummary('2026-12-06');

        $this->assertSame('2026-10-22', $aging['start']->format('Y-m-d'));
        $this->assertSame('Diterima Pada', $aging['source']);
        $this->assertSame('2026-12-06', $aging['today']->format('Y-m-d'));
        $this->assertSame(45, $aging['days']);
        $this->assertSame('45 hari / 6 minggu / 1 bulan / 0 tahun', $aging['text']);
    }

    public function test_aging_falls_back_to_invoice_date(): void
    {
        $invoice = new Invoice(['invoice_date' => '2025-11-20']);

        $aging = $invoice->agingSummary('2026-12-06');

        $this->assertSame('Invoice Date', $aging['source']);
        $this->assertSame(381, $aging['days']);
        $this->assertSame('381 hari / 54 minggu / 12 bulan / 1 tahun', $aging['text']);
    }

    public function test_aging_is_zero_without_a_start_date_or_for_a_future_date(): void
    {
        $this->assertSame('0 hari / 0 minggu / 0 bulan / 0 tahun', (new Invoice)->agingSummary('2026-12-06')['text']);
        $this->assertNull((new Invoice)->agingSummary('2026-12-06')['start']);
        $this->assertSame(0, (new Invoice(['invoice_date' => '2026-12-20']))->agingSummary('2026-12-06')['days']);
    }

    public function test_outstanding_filter_excludes_draft_paid_cancelled_and_settled_invoices(): void
    {
        $open = $this->invoice(['invoice_number' => 'INV-OPEN', 'invoice_status' => 'approved']);
        $sent = $this->invoice(['invoice_number' => 'INV-SENT', 'invoice_status' => 'sent', 'outstanding' => 250000]);
        $overdue = $this->invoice(['invoice_number' => 'INV-OVERDUE', 'invoice_status' => 'overdue']);
        $nullOutstanding = $this->invoice(['invoice_number' => 'INV-NULL', 'invoice_status' => 'tax_approved', 'outstanding' => null, 'grand_total' => 500000, 'total_paid' => 100000]);
        $this->invoice(['invoice_number' => 'INV-DRAFT', 'invoice_status' => 'draft']);
        $this->invoice(['invoice_number' => 'INV-PAID', 'invoice_status' => 'paid', 'outstanding' => 0, 'total_paid' => 1000000]);
        $this->invoice(['invoice_number' => 'INV-CANCEL', 'invoice_status' => 'cancelled']);
        $this->invoice(['invoice_number' => 'INV-SETTLED', 'invoice_status' => 'sent', 'outstanding' => 0, 'total_paid' => 1000000]);
        $this->invoice(['invoice_number' => 'INV-NULL-PAID', 'invoice_status' => 'sent', 'outstanding' => null, 'grand_total' => 500000, 'total_paid' => 500000]);

        $ids = Invoice::query()->outstandingForFollowUp()->orderBy('id')->pluck('id')->all();

        $this->assertSame([$open, $sent, $overdue, $nullOutstanding], $ids);
        $this->assertSame(400000.0, Invoice::findOrFail($nullOutstanding)->remaining_for_follow_up);
    }

    public function test_search_groups_outstanding_invoices_per_contract_with_pic_and_aging(): void
    {
        Carbon::setTestNow('2026-12-06 10:00:00');

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        $this->actingAs(User::findOrFail(1));

        DB::table('customers')->insert([
            ['id' => 1, 'name' => 'PT Harum Sejahtera', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'CV Lain', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('customer_contacts')->insert([
            'id' => 10, 'customer_id' => 1, 'salutation' => 'Ibu', 'name' => 'Sari', 'position' => 'Finance Manager',
            'email' => 'sari@harum.test', 'phone' => '0812', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_contacts')->insert([
            'id' => 11, 'customer_id' => 1, 'name' => 'Ellyn', 'position' => 'Acc & Finance Manager',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('contracts')->insert([
            'id' => 1, 'contract_number' => 'SBY-CT/26-01/0001', 'customer_id' => 1, 'customer_signing_1_id' => 10,
            'pic_service_email' => 'ops@harum.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('billing_groups')->insert([
            'id' => 5, 'billing_group_name' => 'Kantor Pusat', 'pic_name' => 'Pak Andi', 'pic_email' => 'andi@harum.test',
            'pic_phone' => '0813', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $received = $this->invoice([
            'invoice_number' => 'SBY-INV/26-10/0001', 'contract_number' => 'SBY-CT/26-01/0001', 'customer_id' => 1,
            'billing_group_id' => 5, 'invoice_date' => '2026-10-01', 'pada' => '2026-10-22 09:00:00', 'diterima_oleh' => 'Resepsionis',
        ]);
        $notReceived = $this->invoice([
            'invoice_number' => 'SBY-INV/26-11/0002', 'contract_number' => 'SBY-CT/26-01/0001', 'customer_id' => 1,
            'billing_group_id' => 5, 'invoice_date' => '2026-11-01', 'outstanding' => 300000,
        ]);
        $this->invoice(['invoice_number' => 'SBY-INV/26-11/0003', 'contract_number' => 'SBY-CT/26-01/0001', 'customer_id' => 1, 'invoice_status' => 'paid', 'outstanding' => 0]);
        $this->invoice(['invoice_number' => 'SBY-INV/26-11/0009', 'customer_id' => 2]);

        $request = Request::create('/finance/invoice-follow-ups', 'GET', ['customer' => 'harum']);
        $data = app(InvoiceFollowUpController::class)->index($request)->getData();

        $this->assertTrue($data['hasSearch']);
        $this->assertCount(1, $data['groups']);
        $group = $data['groups'][0];
        $this->assertSame('SBY-CT/26-01/0001', $group['contract_number']);
        $this->assertSame('PT Harum Sejahtera', $group['customer_name']);
        $this->assertSame(1300000.0, $group['total_remaining']);
        $this->assertSame([$received, $notReceived], $group['invoices']->pluck('invoice.id')->all());

        $this->assertSame('2026-10-22', $group['invoices'][0]['aging']['start']->format('Y-m-d'));
        $this->assertSame('45 hari / 6 minggu / 1 bulan / 0 tahun', $group['invoices'][0]['aging']['text']);
        $this->assertSame('Invoice Date', $group['invoices'][1]['aging']['source']);
        $this->assertSame(35, $group['invoices'][1]['aging']['days']);

        // Admin melihat email/telepon PIC.
        $roles = array_column($group['pics'], 'role');
        // Tim 8 Des 2026: kontak customer non-penandatangan ikut, PIC Service tidak.
        $this->assertSame(['TTD Customer 1', 'Kontak Customer', 'PIC Billing Group (Kantor Pusat)'], $roles);
        $this->assertSame('Ellyn', $group['pics'][1]['name']);
        $this->assertSame('Ibu Sari', $group['pics'][0]['name']);
        $this->assertSame('sari@harum.test', $group['pics'][0]['email']);

        // Pemilih invoice untuk form follow up: prefill Diterima Oleh.
        $this->assertSame([$received, $notReceived], array_column($data['invoiceChoices'], 'id'));
        $this->assertSame('Resepsionis', $data['invoiceChoices'][0]['received_by']);

        // Cari per nomor invoice.
        $byNumber = app(InvoiceFollowUpController::class)
            ->index(Request::create('/finance/invoice-follow-ups', 'GET', ['invoice_number' => '26-11/0002']))
            ->getData();
        $this->assertSame([$notReceived], $byNumber['groups'][0]['invoices']->pluck('invoice.id')->all());

        // Tanpa kata kunci tidak ada hasil.
        $empty = app(InvoiceFollowUpController::class)->index(Request::create('/finance/invoice-follow-ups', 'GET'))->getData();
        $this->assertFalse($empty['hasSearch']);
        $this->assertCount(0, $empty['groups']);
    }

    /** Mas Roy 8 Des 2026: saran customer / nomor invoice saat mengetik + pesan "belum ada outstanding". */
    public function test_suggestions_come_from_outstanding_invoices_only(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        $this->actingAs(User::findOrFail(1));

        DB::table('customers')->insert([
            ['id' => 1, 'name' => 'PT Harum Sejahtera', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'PT Harum Draft', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->invoice(['invoice_number' => 'SBY-INV/26-10/0001', 'customer_id' => 1]);
        $this->invoice(['invoice_number' => 'SBY-INV/26-10/0002', 'customer_id' => 2, 'invoice_status' => 'draft']);

        $controller = app(InvoiceFollowUpController::class);
        $suggest = fn (array $query) => $controller->suggest(Request::create('/x', 'GET', $query))->getData(true)['data'];

        $this->assertSame(['PT Harum Sejahtera'], $suggest(['q' => 'har', 'field' => 'customer']));
        $this->assertSame(['SBY-INV/26-10/0001'], $suggest(['q' => '26-10', 'field' => 'invoice_number']));
        $this->assertSame([], $suggest(['q' => 'h', 'field' => 'customer']), 'minimal 2 huruf');

        $this->assertSame(1, $controller->index(Request::create('/x', 'GET'))->getData()['outstandingTotal']);
        DB::table('invoices')->update(['invoice_status' => 'draft']);
        $this->assertSame(0, $controller->index(Request::create('/x', 'GET'))->getData()['outstandingTotal']);
    }

    public function test_pic_email_and_phone_are_masked_without_pic_info_permission(): void
    {
        DB::table('customer_contacts')->insert([
            'id' => 10, 'customer_id' => 1, 'name' => 'Sari', 'email' => 'sari@harum.test', 'phone' => '0812',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('contracts')->insert(['id' => 1, 'contract_number' => 'CT-1', 'customer_signing_1_id' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $this->invoice(['invoice_number' => 'INV-1', 'contract_number' => 'CT-1']);

        $invoices = Invoice::with('contract.customerSigning1', 'customer', 'billingGroup', 'invoiceFollowUps')->get();
        $groups = InvoiceFollowUpController::groupOutstandingInvoices($invoices, false, '2026-12-06');

        $pic = $groups[0]['pics'][0];
        $this->assertSame('Sari', $pic['name']);
        $this->assertSame(User::PIC_INFO_HIDDEN_LABEL, $pic['email']);
        $this->assertSame(User::PIC_INFO_HIDDEN_LABEL, $pic['phone']);
    }

    public function test_old_crud_list_stays_reachable_as_history(): void
    {
        $routes = file_get_contents(base_path('routes/web.php'));
        $sidebar = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertStringContainsString("Route::get('invoice-follow-ups-history', [InvoiceFollowUpController::class, 'history'])", $routes);
        $this->assertStringContainsString("route('finance.invoice-follow-ups.index')", $sidebar);
    }

    public function test_min_age_filter_keeps_invoices_at_least_that_old(): void
    {
        // Tim 8 Des 2026: "Umur Invoice" >= N hari, dihitung dari Diterima Pada atau Invoice Date.
        Carbon::setTestNow('2026-12-06 10:00:00');
        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        $this->actingAs(User::findOrFail(1));
        DB::table('customers')->insert(['id' => 1, 'name' => 'PT Umur', 'created_at' => now(), 'updated_at' => now()]);

        $old = $this->invoice(['invoice_number' => 'INV-OLD', 'customer_id' => 1, 'invoice_date' => '2026-10-01']);
        $this->invoice(['invoice_number' => 'INV-RECEIVED-LATE', 'customer_id' => 1, 'invoice_date' => '2026-09-01', 'pada' => '2026-11-20 08:00:00']);
        $this->invoice(['invoice_number' => 'INV-NEW', 'customer_id' => 1, 'invoice_date' => '2026-11-30']);

        $data = app(InvoiceFollowUpController::class)
            ->index(Request::create('/finance/invoice-follow-ups', 'GET', ['min_age' => 60]))
            ->getData();

        $this->assertTrue($data['hasSearch']);
        $this->assertSame([$old], collect($data['groups'])->flatMap(fn ($group) => $group['invoices']->pluck('invoice.id'))->all());
    }

    public function test_process_marks_follow_up_completed(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::findOrFail(1));
        $invoiceId = $this->invoice(['invoice_number' => 'INV-P']);
        $followUpId = DB::table('invoice_follow_ups')->insertGetId([
            'invoice_id' => $invoiceId, 'follow_up_date' => '2026-12-01', 'notes' => 'telepon', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = app(InvoiceFollowUpController::class)->process($followUpId);

        $this->assertTrue($response->getData(true)['success']);
        $this->assertSame('completed', DB::table('invoice_follow_ups')->where('id', $followUpId)->value('status'));
    }
}
