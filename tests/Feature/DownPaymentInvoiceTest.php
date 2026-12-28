<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\AccurateSyncController;
use App\Http\Controllers\Finance\InvoiceController;
use App\Http\Controllers\Finance\TaxFileExportController;
use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\ContractDpOpening;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceDpAllocation;
use App\Models\TaxFileExport;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use App\Services\Accurate\AccurateInvoiceSyncService;
use App\Services\Finance\InvoiceGenerationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fitur DP kontrak (Pak Hengky 15 & 24 Des 2026): kontrak Before Service ditagih di muka per TOP
 * (invoice DP), lalu service bulanan yang Done/DPF membuat invoice CI yang memotong DP periode itu.
 * Contoh dasar: 2 ruangan, Rp300.000 + Rp600.000 per 3 bulan, PPN 11%.
 */
class DownPaymentInvoiceTest extends TestCase
{
    /** Kolom selain id & timestamps; "deleted_at" ikut lewat softDeletes. */
    private const TABLES = [
        'users' => 'name,email,data_restriction',
        'branches' => 'code,name,is_active',
        'customers' => 'name,customer_code,address,city,email,npwp,npwp_address,ppn_code,grace_period_days',
        'customer_tax_settings' => 'customer_id,tax_number,tax_address,ppn_code,effective_date,expiry_date,is_active',
        'finance_tax_codes' => 'code,description,ppn_status,invoice_status,faktur_pajak_status,customer_status,sort_order,is_active',
        'tax_settings' => 'name,tax_code,tax_type,tax_rate,is_default,effective_date,end_date,status',
        'quotations' => 'quotation_number,quotation_type,payment_method,billing_methods,top_months,branch_id',
        'contracts' => 'contract_number,quotation_id,customer_id,start_date,end_date,status,contract_status,term_of_payment,payment_terms,invoice_period_type,invoice_date_preference,hold_invoice,ba_files_supported,ppn_code,billing_group_id,created_by,marketing_id',
        'contract_rentals' => 'contract_id,master_rental_id,room_id,quantity,qty_free,unit_price,total_price',
        'contract_rooms' => 'contract_id,room_id,billing_group_id',
        'buildings' => 'building_name,name',
        'master_rooms' => 'room_name,building_id,floor',
        'master_rentals' => 'rental_name,rental_type,rental_code,alias,service_frequency_id',
        'rental_service_frequencies' => 'name,frequency_times_per_month,frequency_months',
        'billing_groups' => 'contract_id,name,is_active,pic_name,pic_email,invoice_type,branch_id',
        'billing_group_buildings' => 'billing_group_id,building_id,billing_amount,notes,is_active,created_by,updated_by',
        'job_advices' => 'contract_id',
        'job_advice_rooms' => 'job_advice_id,contract_room_id,rental_product_id,contract_rental_id,room_name,rental_name,status,install_job_schedule_id,service_job_schedule_id,remove_job_schedule_id,quotation_room_id',
        'job_schedules' => 'job_advice_id,contract_number,job_number,type,status,period,service_frequency,schedule_date,ba_date,catalyst_backfill_at,room_id,room_name,building_id,building_name,internal_notes',
        'job_schedule_rooms' => 'job_schedule_id,job_advice_room_id,room_id,room_name,status,notes',
        'job_schedule_ba_files' => 'job_schedule_id,file_path,file_name,file_type,status,verification_status',
        'contract_files' => 'contract_id,file_path,file_name,file_type,verification_status,is_invoice_attachment',
        'invoices' => 'invoice_number,contract_id,contract_number,po_number,customer_id,billing_address,period_invoice,invoice_status,status,invoice_date,due_date,ba_date,tax_obligation,ppn_exempt,tax_setting_id,tax_code,tax_number,npwp_number,tax_address,kirim,gedung,alamat_1,alamat_2,catatan_internal,catatan_customer,pic_finance,email,billing_group_id,umur_invoice,outstanding,subtotal,discount_amount,subtotal_after_discount,tax_amount,total_amount,grand_total,total_paid,notes,terms_conditions,created_by,updated_by,reference_number,faktur_pajak,coretax_faktur_number,coretax_status,is_tax_exported,is_emailed,emailed_at',
        'invoice_details' => 'invoice_id,description,quantity,unit_price,total_price',
        'invoice_rental_details' => 'invoice_id,master_rental_id,job_no,building_name,room_name,rental_name,quantity,qty_free,unit_price,total_price,discount_amount,created_by,updated_by',
        'invoice_files' => 'invoice_id,file_type,file_name,file_path,description,created_by',
        'invoice_activities' => 'invoice_id,activity_type,notes,created_by',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 10:00:00');

        foreach (self::TABLES as $table => $columns) {
            Schema::create($table, function (Blueprint $blueprint) use ($columns) {
                $blueprint->id();
                foreach (explode(',', $columns) as $column) {
                    preg_match('/(price|amount|total|outstanding|subtotal|tax_rate)/', $column)
                        ? $blueprint->decimal($column, 18, 2)->nullable()
                        : (str_ends_with($column, '_id') || in_array($column, ['hold_invoice', 'ba_files_supported', 'top_months', 'quantity', 'qty_free', 'created_by', 'updated_by'], true)
                            ? $blueprint->integer($column)->nullable()
                            : $blueprint->string($column)->nullable());
                }
                $blueprint->timestamps();
                $blueprint->softDeletes();
            });
        }
        (require base_path('database/migrations/2026_12_25_000001_add_down_payment_to_invoices.php'))->up();

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin', 'data_restriction' => 'none']);
        DB::table('branches')->insert(['id' => 1, 'code' => 'JKT', 'name' => 'Jakarta', 'is_active' => 1]);
        DB::table('customers')->insert(['id' => 1, 'name' => 'PT Uji']);
        DB::table('finance_tax_codes')->insert(['code' => '01', 'customer_status' => 'Bayar & setor oleh penjual', 'faktur_pajak_status' => 'Tercetak', 'invoice_status' => 'Tercetak', 'is_active' => 1]);
        DB::table('buildings')->insert(['id' => 1, 'building_name' => 'Gedung A']);
        DB::table('master_rooms')->insert([
            ['id' => 1, 'room_name' => 'Lobby', 'building_id' => 1],
            ['id' => 2, 'room_name' => 'Toilet', 'building_id' => 1],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 1, 'rental_name' => 'VG Signature', 'rental_type' => 'unit_refill'],
            ['id' => 2, 'rental_name' => 'ADW Luxo', 'rental_type' => 'unit_refill'],
        ]);
        DB::table('quotations')->insert(['id' => 1, 'quotation_number' => 'JKT-SQ/27-01/0001', 'payment_method' => 'Before Service', 'top_months' => 3]);
        DB::table('contracts')->insert([
            'id' => 1, 'contract_number' => 'JKT-CA/27-01/0001', 'quotation_id' => 1, 'customer_id' => 1,
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'active', 'contract_status' => 'active',
            'term_of_payment' => '3 bulan 1x', 'invoice_period_type' => 'contract_date', 'invoice_date_preference' => 'manual', 'hold_invoice' => 0,
        ]);
        DB::table('contract_rooms')->insert([['id' => 11, 'contract_id' => 1, 'room_id' => 1], ['id' => 12, 'contract_id' => 1, 'room_id' => 2]]);
        DB::table('contract_rentals')->insert([
            ['id' => 21, 'contract_id' => 1, 'master_rental_id' => 1, 'room_id' => 1, 'quantity' => 1, 'unit_price' => 300000, 'total_price' => 300000],
            ['id' => 22, 'contract_id' => 1, 'master_rental_id' => 2, 'room_id' => 2, 'quantity' => 1, 'unit_price' => 600000, 'total_price' => 600000],
        ]);
        DB::table('job_advices')->insert(['id' => 1, 'contract_id' => 1]);
        DB::table('job_advice_rooms')->insert([
            ['id' => 31, 'job_advice_id' => 1, 'contract_room_id' => 11, 'rental_product_id' => 1, 'contract_rental_id' => 21],
            ['id' => 32, 'job_advice_id' => 1, 'contract_room_id' => 12, 'rental_product_id' => 2, 'contract_rental_id' => 22],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Job satu kunjungan untuk ruangan 1 dan/atau 2. */
    private function job(string $type, int $period, string $date, string $status = 'done_job', array $rooms = [1, 2], ?string $baDate = null): int
    {
        $id = DB::table('job_schedules')->insertGetId([
            'job_advice_id' => 1, 'contract_number' => 'JKT-CA/27-01/0001', 'job_number' => strtoupper($type).'-'.$period.'-'.implode($rooms),
            'type' => $type, 'status' => $status, 'period' => $period, 'schedule_date' => $date, 'building_id' => 1,
            'ba_date' => in_array($status, ['done_job', 'dpf'], true) ? ($baDate ?? $date) : null,
        ]);
        foreach ($rooms as $room) {
            DB::table('job_schedule_rooms')->insert([
                'job_schedule_id' => $id, 'job_advice_room_id' => 30 + $room, 'room_id' => $room,
                'room_name' => $room === 1 ? 'Lobby' : 'Toilet', 'status' => 'completed',
            ]);
        }

        return $id;
    }

    private function generate(): void
    {
        app(InvoiceGenerationService::class)->attemptAutoInvoiceForContract(1);
    }

    private function invoice(string $period): ?Invoice
    {
        return Invoice::where('period_invoice', $period)->where('invoice_status', '!=', 'cancelled')->first();
    }

    private function dpRemaining(Invoice $dp): float
    {
        return (float) $dp->subtotal - (float) $dp->discount_amount - (float) InvoiceDpAllocation::where('dp_invoice_id', $dp->id)->sum('base_amount');
    }

    private function opening(int $period, float $base, float $used = 0): ContractDpOpening
    {
        return ContractDpOpening::create([
            'contract_id' => 1, 'dp_number' => 'ADS-DC/26-10/000'.$period, 'period_number' => $period, 'dp_date' => '2026-10-01',
            'base_total' => $base, 'base_used' => $used, 'grand_total' => $base * 1.11, 'paid_total' => $base * 1.11,
        ]);
    }

    public function test_install_bills_the_dp_and_done_service_creates_a_fully_covered_ci(): void
    {
        $this->job('install', 1, '2027-01-02');
        $this->generate();

        $dp = $this->invoice('Period 1');
        $this->assertSame('dp', $dp->dp_type);
        $this->assertEquals(900000, $dp->subtotal);
        $this->assertEquals(999000, $dp->outstanding);
        $this->assertNull($this->invoice('Bulan 1'), 'Belum ada service, belum ada CI.');

        $this->job('service_first', 1, '2027-01-05');
        $this->generate();
        $this->generate();

        $this->assertSame(2, Invoice::count(), 'Dijalankan ulang tidak membuat invoice ganda.');
        $ci = $this->invoice('Bulan 1');
        $this->assertSame('ci', $ci->dp_type);
        $this->assertNotSame($dp->invoice_number, $ci->invoice_number);
        $this->assertEquals(300000, $ci->subtotal);
        $this->assertEquals(333000, $ci->grand_total, 'CI tetap ber-PPN.');
        $this->assertEquals(333000, $ci->dp_applied);
        $this->assertEquals(0, $ci->outstanding);
        $this->assertTrue($ci->isCoveredByDp());
        $this->assertSame('draft', $ci->invoice_status);
        $this->assertEquals(600000, $this->dpRemaining($dp));
        $this->assertEquals(999000, $dp->fresh()->outstanding, 'Tagihan DP sendiri tidak berubah.');
    }

    public function test_next_dp_is_billed_at_the_start_of_its_period(): void
    {
        $this->job('install', 1, '2027-01-20');
        $this->generate();
        Carbon::setTestNow('2027-03-31 01:00:00');
        $this->generate();
        $this->assertNull($this->invoice('Period 2'));

        Carbon::setTestNow('2027-04-01 01:00:00');
        $this->generate();
        $next = $this->invoice('Period 2');
        $this->assertSame('2027-04-01', $next->invoice_date->toDateString(), 'Awal periode, bukan 20 April.');
        $this->assertSame('2027-06-30', $next->due_date->toDateString(), 'Jarak jatuh tempo sama dengan DP sebelumnya (90 hari).');
    }

    public function test_dpf_job_cuts_the_dp_but_a_month_without_service_does_not(): void
    {
        Carbon::setTestNow('2027-03-20');
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05', 'dpf');
        $this->job('service', 2, '2027-02-05', 'suspend');
        $this->job('service', 3, '2027-03-05', 'scheduled');
        $this->generate();

        $this->assertNotNull($this->invoice('Bulan 1'));
        $this->assertNull($this->invoice('Bulan 2'));
        $this->assertNull($this->invoice('Bulan 3'));
        $this->assertEquals(600000, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_partial_service_cuts_only_the_rooms_that_were_done(): void
    {
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05', 'done_job', [1]);
        $this->job('service_first', 1, '2027-01-25', 'scheduled', [2]);
        $this->generate();

        $ci = $this->invoice('Bulan 1');
        $this->assertEquals(100000, $ci->subtotal);
        $this->assertEquals(800000, $this->dpRemaining($this->invoice('Period 1')));

        // Ruangan kedua menyusul: masuk ke CI bulan yang sama.
        DB::table('job_schedules')->where('job_number', 'SERVICE_FIRST-1-2')->update(['status' => 'done_job', 'ba_date' => '2027-01-25']);
        $this->generate();
        $this->assertEquals(300000, $ci->fresh()->subtotal);
        $this->assertEquals(333000, $ci->fresh()->dp_applied);
        $this->assertEquals(600000, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_ci_only_uses_the_dp_of_its_own_top_period_and_bills_what_is_not_covered(): void
    {
        Carbon::setTestNow('2027-04-20');
        $this->opening(1, 900000, 0);
        $this->opening(2, 900000, 700000);
        $this->job('service', 4, '2027-04-05');
        $this->generate();

        $ci = $this->invoice('Bulan 4');
        $this->assertEquals(333000, $ci->grand_total);
        $this->assertEquals(222000, $ci->dp_applied, 'Hanya sisa DP periode 2, sisa DP periode 1 tidak dipakai.');
        $this->assertEquals(111000, $ci->outstanding);
        $this->assertFalse($ci->isCoveredByDp());
    }

    public function test_cancelling_deleting_or_restoring_a_ci_gives_the_dp_back(): void
    {
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();
        $dp = $this->invoice('Period 1');
        $ci = $this->invoice('Bulan 1');

        $ci->update(['invoice_status' => 'cancelled', 'status' => 'cancelled']);
        $this->assertEquals(900000, $this->dpRemaining($dp));
        $this->assertEquals(0, $ci->fresh()->dp_applied);

        $ci->update(['invoice_status' => 'draft', 'status' => 'draft']);
        $this->assertEquals(600000, $this->dpRemaining($dp));

        $ci->delete();
        $this->assertEquals(900000, $this->dpRemaining($dp));
        $ci->restore();
        $this->assertEquals(600000, $this->dpRemaining($dp));
    }

    public function test_cancelled_dp_releases_the_ci_and_a_replacement_dp_covers_it_again(): void
    {
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();
        $ci = $this->invoice('Bulan 1');

        $this->invoice('Period 1')->update(['invoice_status' => 'cancelled', 'status' => 'cancelled']);
        $this->assertEquals(333000, $ci->fresh()->outstanding);

        $this->generate();
        $this->assertTrue($ci->fresh()->isCoveredByDp());
        $this->assertEquals(600000, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_changing_a_ci_value_recalculates_its_cut(): void
    {
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();
        $ci = $this->invoice('Bulan 1');

        $ci->update(['discount_amount' => 100000, 'tax_amount' => 22000, 'grand_total' => 222000, 'total_amount' => 222000]);

        $this->assertEquals(222000, $ci->fresh()->dp_applied);
        $this->assertEquals(0, $ci->fresh()->outstanding);
        $this->assertEquals(700000, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_discounted_dp_is_still_enough_for_every_month_of_its_period(): void
    {
        Carbon::setTestNow('2027-03-20');
        $this->job('install', 1, '2027-01-02');
        $this->generate();
        $this->invoice('Period 1')->update(['discount_amount' => 90000]);
        foreach ([1 => 'service_first', 2 => 'service', 3 => 'service'] as $month => $type) {
            $this->job($type, $month, "2027-0{$month}-05");
        }
        $this->generate();

        foreach ([1, 2, 3] as $month) {
            $this->assertEquals(270000, $this->invoice("Bulan {$month}")->subtotal);
            $this->assertTrue($this->invoice("Bulan {$month}")->isCoveredByDp());
        }
        $this->assertEquals(0, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_quarterly_service_covers_the_whole_top_period(): void
    {
        DB::table('rental_service_frequencies')->insert(['id' => 1, 'frequency_times_per_month' => 1, 'frequency_months' => 3]);
        DB::table('master_rentals')->update(['service_frequency_id' => 1]);
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();

        $this->assertEquals(900000, $this->invoice('Bulan 1')->subtotal);
        $this->assertEquals(0, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_yearly_top_on_a_ten_month_contract_is_divided_by_ten(): void
    {
        DB::table('quotations')->update(['top_months' => 12]);
        DB::table('contracts')->update(['end_date' => '2027-10-31']);
        $this->opening(1, 900000);
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();

        $this->assertEquals(90000, $this->invoice('Bulan 1')->subtotal);
    }

    public function test_opening_dp_is_not_billed_again_and_next_period_starts_from_the_contract(): void
    {
        $opening = $this->opening(1, 900000, 100000);
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();

        $this->assertNull($this->invoice('Period 1'), 'DP periode 1 sudah ditagih di Catalyst.');
        $this->assertTrue($this->invoice('Bulan 1')->isCoveredByDp());
        $this->assertEquals(300000, InvoiceDpAllocation::where('dp_opening_id', $opening->id)->sum('base_amount'));
        $blocked = app(InvoiceGenerationService::class)->autoGenerateInvoiceForRentalPeriod(1, 'Period 1', \Carbon\Carbon::parse('2027-01-01'), \Carbon\Carbon::parse('2027-03-31'));
        $this->assertFalse($blocked['success']);
        $this->assertStringContainsString($opening->dp_number, $blocked['message']);

        $this->assertNull($this->invoice('Period 2'));
        Carbon::setTestNow('2027-04-01 01:00:00');
        $this->generate();
        $this->generate();
        $next = Invoice::where('period_invoice', 'Period 2')->get();
        $this->assertCount(1, $next);
        $this->assertSame('dp', $next[0]->dp_type);
        $this->assertSame('2027-04-01', $next[0]->invoice_date->toDateString());
        $this->assertEquals(900000, $next[0]->subtotal);
        $this->assertNull($this->invoice('Period 3'));
    }

    public function test_service_before_go_live_and_held_contracts_get_no_ci(): void
    {
        $this->opening(1, 900000);
        $this->job('service_first', 1, '2027-01-02', 'done_job', [1], '2026-12-30');
        $this->generate();
        $this->assertSame(0, Invoice::count(), 'BA sebelum 1 Jan 2027 sudah dipotong di Catalyst.');

        $this->job('service_first', 1, '2027-01-06', 'done_job', [2]);
        DB::table('contracts')->update(['hold_invoice' => 1]);
        $this->generate();
        $this->assertSame(0, Invoice::count(), 'Hold juga menahan CI.');

        DB::table('contracts')->update(['hold_invoice' => 0]);
        $this->generate();
        $this->assertEquals(200000, $this->invoice('Bulan 1')->subtotal);
    }

    public function test_ci_waits_until_its_dp_exists(): void
    {
        $this->opening(1, 900000);
        DB::table('contract_dp_openings')->update(['period_number' => 2]);
        $this->job('service_first', 1, '2027-01-05');
        app(\App\Services\Finance\DpServiceInvoiceGenerator::class)->attemptAutoInvoiceForContract(1);

        $this->assertSame(0, Invoice::count());
    }

    public function test_after_service_contract_is_untouched(): void
    {
        DB::table('quotations')->update(['payment_method' => 'After Service', 'top_months' => 1]);
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();

        $invoice = Invoice::sole();
        $this->assertSame('Period 1', $invoice->period_invoice);
        $this->assertNull($invoice->dp_type);
        $this->assertEquals(900000, $invoice->subtotal);
        $this->assertEquals(999000, $invoice->outstanding);
    }

    /** DP periode 1 + CI bulan 1 yang tertutup penuh. */
    private function coveredCi(): Invoice
    {
        $this->job('install', 1, '2027-01-02');
        $this->job('service_first', 1, '2027-01-05');
        $this->generate();

        return $this->invoice('Bulan 1');
    }

    public function test_covered_ci_cannot_be_sent_paid_or_handed_over(): void
    {
        $ci = $this->coveredCi();
        $ci->update(['invoice_status' => 'approved']);
        $controller = app(InvoiceController::class);

        $this->assertSame(422, $controller->send($ci)->getStatusCode());
        $this->assertSame(422, $controller->markPaid($ci)->getStatusCode());
        $this->assertSame(0, $controller->bulkSend(new Request(['ids' => [$ci->id]]))->getData()->count);
        $this->assertSame('approved', $ci->fresh()->invoice_status);

        $this->assertTrue($ci->canPrintDocuments(), 'CI tidak menunggu faktur pajak.');
        $this->assertFalse($this->invoice('Period 1')->canPrintDocuments(), 'Invoice DP tetap menunggu faktur pajak.');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $controller->exportDeliveryReceipt($ci);
    }

    /** CI Rp300.000 (Lobby 100rb, Toilet 200rb) yang DP-nya tinggal Rp200.000: sisanya Rp100.000 + PPN. */
    private function partlyCoveredCi(): Invoice
    {
        Carbon::setTestNow('2027-04-20');
        $this->opening(2, 200000);
        $this->job('service', 4, '2027-04-05');
        $this->generate();
        $ci = $this->invoice('Bulan 4');
        $ci->update(['invoice_status' => 'approved']);

        return $ci;
    }

    public function test_partly_covered_ci_is_sent_and_paid_for_the_remainder_only(): void
    {
        $ci = $this->partlyCoveredCi();
        $controller = app(InvoiceController::class);

        $this->assertFalse($ci->canPrintDocuments(), 'Sisa ber-PPN menunggu faktur pajak.');
        $this->assertSame(422, $controller->send($ci)->getStatusCode());
        $ci->update(['faktur_pajak' => '04002700000009']);
        DB::table('invoice_files')->insert(['invoice_id' => $ci->id, 'file_name' => 'faktur.pdf']);
        $this->assertSame(200, $controller->send($ci)->getStatusCode());
        $this->assertSame(1, Invoice::outstandingForFollowUp()->count());
        $this->assertSame(200, $controller->markPaid($ci)->getStatusCode());
        $this->assertEquals(111000, $ci->fresh()->total_paid);
        $this->assertEquals(0, $ci->fresh()->outstanding);
        $this->assertEquals(222000, $ci->fresh()->dp_applied);
    }

    public function test_money_totals_and_follow_up_do_not_count_the_dp_twice(): void
    {
        $this->coveredCi();
        Invoice::query()->update(['invoice_status' => 'sent']);

        $this->assertEquals(999000, Invoice::sum(Invoice::netOfDpColumn('grand_total')));
        $this->assertSame(['Period 1'], Invoice::outstandingForFollowUp()->pluck('period_invoice')->all());
    }

    public function test_tax_export_skips_a_covered_ci(): void
    {
        Schema::create('tax_file_exports', function (Blueprint $table) {
            $table->id();
            foreach (['export_number', 'status', 'filter_parameters', 'period_from', 'period_to'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        });
        $ci = $this->coveredCi();
        Invoice::query()->update(['invoice_status' => 'approved']);
        $period = ['period_from' => '2027-01-01', 'period_to' => '2027-01-31'];
        $service = app(\App\Services\Finance\CoreTaxExportService::class);

        $this->assertSame(['Period 1'], $service->resolveInvoices(new TaxFileExport($period))->pluck('period_invoice')->all());
        $picked = new TaxFileExport($period + ['filter_parameters' => ['invoice_ids' => [$ci->id]]]);
        $this->assertCount(0, $service->resolveInvoices($picked), 'Dipilih satu per satu pun tetap dilewati.');

        $response = app(TaxFileExportController::class)->store(new Request([
            'export_date' => '2027-01-31', 'export_type' => 'custom', 'selection_mode' => 'specific_invoices',
            'invoice_ids' => [$ci->id], 'file_format' => 'xlsx',
        ]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString($ci->invoice_number, $response->getData()->message);
    }

    public function test_covered_ci_is_never_sent_to_accurate_while_the_dp_is(): void
    {
        config(['accurate.enabled' => true, 'accurate.push_enabled' => true, 'accurate.send_from_date' => null]);
        (require base_path('database/migrations/2026_12_02_000002_create_accurate_integration_tables.php'))->up();
        Http::fake();
        $ci = $this->coveredCi();
        $dp = $this->invoice('Period 1');
        Invoice::query()->update(['invoice_status' => 'approved', 'coretax_faktur_number' => '04002700000001']);
        $service = app(AccurateInvoiceSyncService::class);

        $this->assertNotNull($service->enqueue($dp->fresh()));
        $this->assertNull($service->enqueue($ci->fresh()));
        $this->assertNull($service->enqueue($ci->fresh(), null, true), 'Kirim manual juga ditolak.');
        $this->assertSame(422, app(AccurateSyncController::class)->resend($ci->fresh(), $service)->getStatusCode());
        $this->artisan('accurate:push-invoices', ['--invoice' => $ci->invoice_number])->assertSuccessful();

        // Baris antrean yang terlanjur ada pun dilewati.
        $row = AccurateInvoiceSync::create(['invoice_id' => $ci->id, 'invoice_number' => $ci->invoice_number, 'status' => 'pending', 'next_attempt_at' => now()]);
        $this->assertSame('skipped', $service->push($row));
        Http::assertNothingSent();
    }

    public function test_tax_export_reports_only_the_remainder_of_a_partly_covered_ci(): void
    {
        $ci = $this->partlyCoveredCi();
        $service = app(\App\Services\Finance\CoreTaxExportService::class);
        $export = new TaxFileExport(['period_from' => '2027-04-01', 'period_to' => '2027-04-30']);

        $this->assertContains($ci->id, $service->resolveInvoices($export)->pluck('id')->all());
        $row = (new \ReflectionMethod($service, 'mapInvoice'))->invoke($service, $ci->fresh());
        $this->assertSame([33333.33, 66666.67], array_column($row['lines'], 'dpp'));
        $this->assertSame([33333.33, 66666.67], array_column($row['lines'], 'unit_price'));
        $this->assertSame([1, 1], array_column($row['lines'], 'quantity'));
        $this->assertEqualsWithDelta(100000, $row['total_dpp'], 0.001);
        $this->assertEqualsWithDelta(11000, $row['total_ppn'], 0.001);
        $this->assertEquals(11000, $ci->fresh()->payableTaxAmount());
    }

    public function test_accurate_gets_the_remainder_of_a_partly_covered_ci_after_its_faktur(): void
    {
        config(['accurate.enabled' => true, 'accurate.push_enabled' => true, 'accurate.send_from_date' => null, 'accurate.default_item_no' => 'SEWA']);
        (require base_path('database/migrations/2026_12_02_000002_create_accurate_integration_tables.php'))->up();
        DB::table('customers')->update(['customer_code' => 'C-1']);
        $ci = $this->partlyCoveredCi();
        $service = app(AccurateInvoiceSyncService::class);

        $this->assertNull($service->enqueue($ci->fresh(), null, true), 'Menunggu faktur pajak dulu.');
        $ci->update(['coretax_faktur_number' => '04002700000009', 'coretax_status' => 'APPROVED']);
        $this->assertNotNull($service->enqueue($ci->fresh()));

        $payload = app(\App\Services\Accurate\AccurateInvoicePayloadBuilder::class)->build($ci->fresh());
        $this->assertSame([33333.33, 66666.67], array_column($payload['detailItem'], 'unitPrice'));
        $this->assertSame([1, 1], array_column($payload['detailItem'], 'quantity'));
        $this->assertStringContainsString('Sisa setelah potongan DP', $payload['detailItem'][0]['detailNotes']);
        $this->assertArrayNotHasKey('cashDiscount', $payload);
    }

    public function test_reported_remainder_is_not_cut_again_when_dp_is_added_later(): void
    {
        $ci = $this->partlyCoveredCi();
        DB::table('invoices')->where('id', $ci->id)->update(['is_tax_exported' => 1]);
        ContractDpOpening::query()->update(['base_total' => 700000]);
        app(\App\Services\Finance\DownPaymentService::class)->syncContract(1);
        $this->assertEquals(222000, $ci->fresh()->dp_applied, 'Sudah masuk file pajak: potongan tetap.');

        // Faktur dibatalkan di CoreTax: invoice dihitung ulang sebelum diexport lagi.
        DB::table('invoices')->where('id', $ci->id)->update(['coretax_status' => 'CANCELLED']);
        app(\App\Services\Finance\DownPaymentService::class)->syncContract(1);
        $this->assertTrue($ci->fresh()->isSettledByDp());
    }

    public function test_draft_snapshot_and_bulk_delete_keep_the_cut_in_sync(): void
    {
        $ci = $this->coveredCi();
        $dp = $this->invoice('Period 1');
        $controller = app(InvoiceController::class);
        $sync = new \ReflectionMethod($controller, 'syncDraftInvoiceFinancialSnapshot');

        $sync->invoke($controller, $ci);
        $this->assertEquals(0, $ci->fresh()->outstanding);

        DB::table('invoice_rental_details')->where('invoice_id', $ci->id)->where('room_name', 'Toilet')->delete();
        $sync->invoke($controller, $ci->fresh());
        $this->assertEquals(111000, $ci->fresh()->dp_applied);
        $this->assertEquals(800000, $this->dpRemaining($dp));

        $controller->bulkDelete(new Request(['ids' => [$ci->id]]));
        $this->assertEquals(900000, $this->dpRemaining($dp));
    }

    public function test_cancelled_ci_is_regenerated_as_the_same_month(): void
    {
        $ci = $this->coveredCi();
        $this->assertSame(['seq' => 1, 'total' => 12], array_slice($ci->periodSummary(), 0, 2));
        $this->assertSame(4, $this->invoice('Period 1')->periodSummary()['total']);

        $ci->update(['invoice_status' => 'cancelled', 'status' => 'cancelled']);
        $response = app(InvoiceController::class)->regenerate($ci->fresh());

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData()));
        $new = $this->invoice('Bulan 1');
        $this->assertNotSame($ci->id, $new->id);
        $this->assertTrue($new->isCoveredByDp());
        $this->assertEquals(600000, $this->dpRemaining($this->invoice('Period 1')));
    }

    public function test_each_billing_group_cuts_its_own_dp(): void
    {
        DB::table('billing_groups')->insert([
            ['id' => 1, 'contract_id' => 1, 'name' => 'BG 1', 'is_active' => 1],
            ['id' => 2, 'contract_id' => 1, 'name' => 'BG 2', 'is_active' => 1],
        ]);
        DB::table('contract_rooms')->where('id', 11)->update(['billing_group_id' => 1]);
        DB::table('contract_rooms')->where('id', 12)->update(['billing_group_id' => 2]);
        $this->coveredCi();

        $dps = Invoice::where('dp_type', 'dp')->get()->keyBy('billing_group_id');
        $cis = Invoice::where('dp_type', 'ci')->get()->keyBy('billing_group_id');
        $this->assertCount(2, $dps);
        $this->assertCount(2, $cis);
        foreach ([1, 2] as $group) {
            $this->assertTrue($cis[$group]->isCoveredByDp());
            $this->assertEquals([$dps[$group]->id], $cis[$group]->dpAllocations->pluck('dp_invoice_id')->all());
        }
    }

    public function test_report_shows_what_is_left_of_each_contract_dp(): void
    {
        DB::table('contracts')->insert(['id' => 2, 'contract_number' => 'JKT-CA/27-01/0002', 'quotation_id' => 1, 'customer_id' => 1, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'active', 'contract_status' => 'active']);
        $this->coveredCi();
        $this->opening(2, 900000, 100000);
        $this->actingAs(\App\Models\User::find(1));
        $report = ReportRegistry::find('sisa-dp');
        $rows = fn (array $query = []) => $report->rows(ReportFilters::fromRequest(Request::create('/x', 'GET', $query), $report));

        [$first, $second] = $rows()->all();
        $this->assertSame(['1.800.000', '100.000', '300.000', '1.400.000', 'Sebagian'], [$first['dp_total'], $first['used_catalyst'], $first['used_kgi'], $first['remaining'], $first['payment']]);
        $this->assertStringContainsString('ADS-DC/26-10/0002', $first['dp_numbers']);
        $this->assertSame('Belum ada DP', $second['payment']);
        $this->assertTrue($report->highlightRow($second));
        $this->assertSame(['JKT-CA/27-01/0002'], $rows(['dp' => 'belum'])->pluck('contract_number')->all());
        $this->assertCount(0, $rows(['date_from' => '2028-01-01', 'date_to' => '2028-02-01']));
    }

    public function test_catalyst_openings_are_imported_once_and_skip_periods_already_billed_in_kgi(): void
    {
        config(['database.connections.catalyst_import' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $catalyst = Schema::connection('catalyst_import');
        foreach ([
            'FINDPCustList' => 'TransNmbr,Status,SONo,TransDate,DPPeriod,BaseForex,TotalForex',
            'FINCustInvHd' => 'TransNmbr,Status,TransDate',
            'FINCustInvDP' => 'TransNmbr,DPNo,BaseToPaidForex',
            'FINReceiptHd' => 'TransNmbr,Status',
            'FINReceiptInvDP' => 'TransNmbr,ReffNmbr,TotalToPaid',
        ] as $table => $columns) {
            $catalyst->create($table, function (Blueprint $blueprint) use ($columns) {
                foreach (explode(',', $columns) as $column) {
                    $blueprint->string($column)->nullable();
                }
            });
        }
        $db = DB::connection('catalyst_import');
        $dp = ['Status' => 'P', 'SONo' => 'JKT-CA/27-01/0001', 'BaseForex' => 900000, 'TotalForex' => 999000];
        $db->table('FINDPCustList')->insert([
            $dp + ['TransNmbr' => 'DC-1', 'TransDate' => '2026-10-01', 'DPPeriod' => 1],
            $dp + ['TransNmbr' => 'DC-2', 'TransDate' => '2026-12-01', 'DPPeriod' => 2],
            array_merge($dp, ['TransNmbr' => 'DC-3', 'TransDate' => '2026-12-01', 'DPPeriod' => 3, 'Status' => 'C']),
        ]);
        $db->table('FINCustInvHd')->insert([
            ['TransNmbr' => 'CI-1', 'Status' => 'P', 'TransDate' => '2026-12-27'],
            ['TransNmbr' => 'CI-2', 'Status' => 'D', 'TransDate' => '2026-12-28'],
            ['TransNmbr' => 'CI-3', 'Status' => 'P', 'TransDate' => '2027-01-03'],
        ]);
        $db->table('FINCustInvDP')->insert(array_map(fn ($ci) => ['TransNmbr' => $ci, 'DPNo' => 'DC-2', 'BaseToPaidForex' => 300000], ['CI-1', 'CI-2', 'CI-3']));
        $db->table('FINReceiptHd')->insert(['TransNmbr' => 'OR-1', 'Status' => 'P']);
        $db->table('FINReceiptInvDP')->insert(['TransNmbr' => 'OR-1', 'ReffNmbr' => 'DC-2', 'TotalToPaid' => 999000]);

        $this->job('install', 1, '2027-01-02');
        $this->generate();

        $this->artisan('dp:import-catalyst-openings')->expectsOutputToContain('Dry-run')->assertSuccessful();
        $this->assertSame(0, ContractDpOpening::count());

        $this->artisan('dp:import-catalyst-openings', ['--apply' => true])->assertSuccessful();
        $opening = ContractDpOpening::sole();
        $this->assertSame('DC-2', $opening->dp_number, 'Periode 1 sudah ditagih di KGI, DC-3 batal.');
        $this->assertEquals([300000, 999000], [$opening->base_used, $opening->paid_total], 'Hanya CI berstatus P sebelum go-live.');

        $this->artisan('dp:import-catalyst-openings', ['--apply' => true])->expectsOutputToContain('Baru atau berubah: 0 DP')->assertSuccessful();

        // Invoice KGI-nya dibatalkan: jalankan lagi untuk melengkapi.
        $this->invoice('Period 1')->update(['invoice_status' => 'cancelled']);
        $this->artisan('dp:import-catalyst-openings', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2, ContractDpOpening::count());
        $this->generate();
        $this->assertNull($this->invoice('Period 1'), 'Tidak ditagih ulang.');
        $this->assertSame(1, Invoice::count());
    }
}
