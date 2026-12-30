<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\TaxFileExportController;
use App\Models\Finance\Invoice;
use App\Models\TaxFileExport;
use App\Services\Finance\CoreTaxExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use Tests\TestCase;

class TaxFileExportDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('npwp')->nullable();
            $table->text('npwp_address')->nullable();
            $table->text('address')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number');
            $table->foreignId('customer_id');
            $table->string('contract_number')->nullable();
            $table->date('invoice_date')->nullable();
            $table->string('invoice_status');
            $table->boolean('is_tax_exported')->default(false);
            $table->string('coretax_status')->nullable();
            $table->string('tax_code')->nullable();
            $table->string('tax_number')->nullable();
            $table->string('npwp_number')->nullable();
            $table->text('tax_address')->nullable();
            $table->text('billing_address')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('subtotal_after_discount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->text('additional_notes')->nullable();
            $table->string('period_invoice')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tax_file_exports', function (Blueprint $table) {
            $table->id();
            $table->string('export_number');
            $table->date('export_date')->nullable();
            $table->string('export_type')->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('file_format')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedInteger('total_records')->nullable();
            $table->text('filter_parameters')->nullable();
            $table->timestamp('exported_at')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('quotation_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->string('price_basis')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('price_basis')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id');
            $table->foreignId('room_id')->nullable();
            $table->foreignId('master_rental_id')->nullable();
            $table->string('rental_alias')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code')->nullable();
            $table->string('rental_name')->nullable();
            $table->string('alias')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('lost_unit_reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_number')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoice_rental_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id');
            $table->foreignId('master_rental_id')->nullable();
            $table->string('job_no')->nullable();
            $table->string('rental_name')->nullable();
            $table->string('building_name')->nullable();
            $table->string('room_name')->nullable();
            $table->integer('quantity')->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_price', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('npwp')->nullable();
            $table->string('nitku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customer_tax_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id');
            $table->string('tax_number')->nullable();
            $table->string('tax_name')->nullable();
            $table->text('tax_address')->nullable();
            $table->string('nitku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        // Left empty on purpose: with no effective setting the service falls back to 11%.
        Schema::create('tax_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('tax_type')->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->date('effective_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('customers')->insert([
            'id' => 1,
            'name' => 'PT Approved Customer',
            'npwp' => '012345678901234',
            'npwp_address' => 'Jl. Pajak No. 1',
            'address' => 'Jl. Umum No. 2',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('invoices')->insert([
            [
                'id' => 1,
                'invoice_number' => 'INV-APPROVED-IN-RANGE',
                'customer_id' => 1,
                'contract_number' => 'ADS-AG/26-07/0001',
                'invoice_date' => '2026-07-10',
                'invoice_status' => 'approved',
                'tax_code' => '04',
                'npwp_number' => '9876543210987650',
                'tax_address' => 'Jl. Snapshot Pajak No. 3',
                'subtotal' => 1000000,
                'subtotal_after_discount' => 900000,
                'tax_amount' => 99000,
                'additional_notes' => 'Approved invoice',
                'period_invoice' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'invoice_number' => 'INV-DRAFT-IN-RANGE',
                'customer_id' => 1,
                'contract_number' => null,
                'invoice_date' => '2026-07-11',
                'invoice_status' => 'draft',
                'tax_code' => null,
                'npwp_number' => null,
                'tax_address' => null,
                'subtotal' => 2000000,
                'subtotal_after_discount' => null,
                'tax_amount' => 220000,
                'additional_notes' => null,
                'period_invoice' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 3,
                'invoice_number' => 'INV-APPROVED-OUTSIDE-RANGE',
                'customer_id' => 1,
                'contract_number' => null,
                'invoice_date' => '2026-08-01',
                'invoice_status' => 'approved',
                'tax_code' => null,
                'npwp_number' => null,
                'tax_address' => null,
                'subtotal' => 3000000,
                'subtotal_after_discount' => null,
                'tax_amount' => 330000,
                'additional_notes' => null,
                'period_invoice' => 'August 2026',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tax_file_exports');
        Schema::dropIfExists('tax_settings');
        Schema::dropIfExists('customer_tax_settings');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('invoice_rental_details');
        foreach (['contracts', 'quotations', 'contract_rentals', 'master_rentals', 'master_rooms', 'lost_unit_reports'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('customers');

        parent::tearDown();
    }

    public function test_date_range_exports_only_approved_invoices_in_range(): void
    {
        $export = new TaxFileExport([
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => [],
        ]);

        $invoices = app(CoreTaxExportService::class)->resolveInvoices($export);

        $this->assertSame(['INV-APPROVED-IN-RANGE'], $invoices->pluck('invoice_number')->all());
    }

    public function test_specific_invoice_selection_lists_approved_invoices_only(): void
    {
        $request = \Illuminate\Http\Request::create('/finance/tax-file-exports/create', 'GET', server: [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        app()->instance('request', $request);

        $response = app(TaxFileExportController::class)->create();
        $invoices = collect($response->getData(true)['invoices']);

        $this->assertSame([3, 1], $invoices->pluck('id')->all());
        $this->assertNotContains(2, $invoices->pluck('id')->all());
    }

    public function test_specific_invoice_export_uses_selected_approved_ids_only(): void
    {
        $export = new TaxFileExport([
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => ['invoice_ids' => [2, 3]],
        ]);

        $invoices = app(CoreTaxExportService::class)->resolveInvoices($export);

        $this->assertSame(['INV-APPROVED-OUTSIDE-RANGE'], $invoices->pluck('invoice_number')->all());
    }

    /** Habitat 9 Des 2026 16.43: invoice di export aktif (walau Pending) tak bisa di-export lagi. */
    public function test_invoice_in_an_active_export_cannot_be_exported_again(): void
    {
        $pending = TaxFileExport::create([
            'export_number' => 'TFE-TEST-PENDING',
            'filter_parameters' => ['invoice_ids' => ['1']],
            'status' => 'pending',
        ]);
        TaxFileExport::create([
            'export_number' => 'TFE-TEST-FAILED',
            'filter_parameters' => ['invoice_ids' => [3]],
            'status' => 'failed',
        ]);

        $this->assertSame([1 => ['number' => 'TFE-TEST-PENDING', 'status' => 'pending']], TaxFileExport::activeExportsByInvoice());

        $request = \Illuminate\Http\Request::create('/finance/tax-file-exports/create', 'GET', server: [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        app()->instance('request', $request);
        $listed = collect(app(TaxFileExportController::class)->create()->getData(true)['invoices'])->pluck('id')->all();
        $this->assertSame([3], $listed);

        $store = \Illuminate\Http\Request::create('/finance/tax-file-exports', 'POST', [
            'export_date' => '2026-07-31',
            'export_type' => 'custom',
            'selection_mode' => 'specific_invoices',
            'invoice_ids' => [1],
            'file_format' => 'xlsx',
        ]);
        $store->headers->set('Accept', 'application/json');
        app()->instance('request', $store);
        $response = app(TaxFileExportController::class)->store($store);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('INV-APPROVED-IN-RANGE di TFE-TEST-PENDING', $response->getData(true)['message']);

        // Completed: FP yang sudah dibatalkan (Cancel FP) melepas invoice-nya.
        $pending->update(['status' => 'completed']);
        $this->assertArrayHasKey(1, TaxFileExport::activeExportsByInvoice());
        DB::table('invoices')->where('id', 1)->update(['coretax_status' => 'CANCELLED']);
        $this->assertSame([], TaxFileExport::activeExportsByInvoice());

        // Dihapus (batal) melepas juga.
        DB::table('invoices')->where('id', 1)->update(['coretax_status' => null]);
        $pending->delete();
        $this->assertSame([], TaxFileExport::activeExportsByInvoice());
    }

    /**
     * `customers.npwp` is unused in this app and `invoices.npwp_number` is only a
     * snapshot that is often blank — the NPWP actually lives on the customer's tax
     * setting, which is also where the NITKU comes from.
     */
    /** Habitat 9 Des 2026 15.58: export Completed bisa dibuat ulang; gagal tak merusak status. */
    public function test_completed_export_can_be_regenerated_and_a_failed_retry_keeps_it_completed(): void
    {
        $this->seedSellerAndLines();
        DB::table('invoices')->where('id', 1)->update(['npwp_number' => '0002026088072026']);

        $export = TaxFileExport::create([
            'export_number' => 'TFE-TEST-REGEN',
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => ['invoice_ids' => [1]],
            'status' => 'completed',
        ]);
        $controller = app(TaxFileExportController::class);

        try {
            $response = $controller->generateCoreTaxExport($export, app(CoreTaxExportService::class));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('completed', $export->fresh()->status);
            $this->assertFileExists(public_path('uploads/'.$export->fresh()->file_path));

            DB::table('invoices')->where('id', 1)->update(['invoice_status' => 'draft']);
            $response = $controller->generateCoreTaxExport($export->fresh(), app(CoreTaxExportService::class));
            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame('completed', $export->fresh()->status);
        } finally {
            @unlink(public_path('uploads/exports/tax-files/TFE-TEST-REGEN.xlsx'));
        }
    }

    public function test_buyer_npwp_falls_back_to_the_customer_tax_setting(): void
    {
        $this->seedSellerAndLines();

        DB::table('customer_tax_settings')->insert([
            'id' => 1,
            'customer_id' => 1,
            'tax_number' => '0002026088072026',
            // tax_name = JENIS identitas (NPWP/NIK/...), bukan nama — jangan sampai jadi Nama Pembeli.
            'tax_name' => 'NPWP',
            'tax_address' => 'Jl. Pajak Customer No. 9',
            'nitku' => '000000',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Blank the invoice snapshot, exactly like the invoices that exported empty.
        DB::table('invoices')->where('id', 1)->update(['npwp_number' => null, 'tax_address' => null]);

        $export = $this->newExport('TFE-TEST-NPWP');
        $result = app(CoreTaxExportService::class)->generate($export);
        $fullPath = public_path('uploads/'.$result['file_path']);

        try {
            $book = (new XlsxReader)->load($fullPath);
            $faktur = $book->getSheetByName('Faktur');

            $this->assertSame('0002026088072026', $faktur->getCell('J4')->getValue());
            $this->assertSame('0002026088072026000000', $faktur->getCell('Q4')->getValue());
            // Nama & alamat pembeli asli (bukan placeholder "A"): nama customer + alamat pajak.
            $this->assertSame('PT Approved Customer', $faktur->getCell('N4')->getValue());
            $this->assertSame('Jl. Pajak Customer No. 9', $faktur->getCell('O4')->getValue());

            $legacy = $book->getSheetByName('E-Faktur-2026-07-01_2026-07-31_');
            $this->assertSame('0002026088072026', $legacy->getCell('H4')->getValue());
            $this->assertSame('PT Approved Customer', $legacy->getCell('I4')->getValue());
            $this->assertSame('Jl. Pajak Customer No. 9', $legacy->getCell('J4')->getValue());

            $book->disconnectWorksheets();
        } finally {
            @unlink($fullPath);
        }
    }

    /** Pak Hengky 30 Des 2026: billing group NIK diexport dengan NIK-nya, bukan NPWP lain milik customer. */
    public function test_nik_billing_group_exports_its_nik(): void
    {
        $this->seedSellerAndLines();
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('billing_group_id')->nullable();
            $table->string('nik_number')->nullable();
        });
        Schema::create('billing_groups', function (Blueprint $table) {
            $table->id();
            $table->string('tax_type')->nullable();
            $table->softDeletes();
        });
        DB::table('billing_groups')->insert(['id' => 1, 'tax_type' => 'NIK']);
        DB::table('customer_tax_settings')->insert(['customer_id' => 1, 'tax_number' => '0002026088072026', 'nitku' => '000003', 'is_active' => true]);
        DB::table('invoices')->where('id', 1)->update(['npwp_number' => null, 'nik_number' => '3500000000000005', 'billing_group_id' => 1]);

        $result = app(CoreTaxExportService::class)->generate($this->newExport('TFE-TEST-NIK'));
        $fullPath = public_path('uploads/'.$result['file_path']);
        try {
            $book = (new XlsxReader)->load($fullPath);
            $this->assertSame('3500000000000005', $book->getSheetByName('Faktur')->getCell('J4')->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($fullPath);
            Schema::dropIfExists('billing_groups');
        }
    }

    /** Topan 16 Des 2026: snapshot invoice sudah NPWP + NITKU, jangan tempel NITKU dua kali. */
    public function test_buyer_tku_does_not_repeat_nitku_already_in_the_invoice_number(): void
    {
        $this->seedSellerAndLines();
        DB::table('customer_tax_settings')->insert([
            ['id' => 1, 'customer_id' => 1, 'tax_number' => '0002026088072026', 'nitku' => '000003', 'is_active' => true],
            ['id' => 2, 'customer_id' => 1, 'tax_number' => '0999999999999999', 'nitku' => '000009', 'is_active' => true],
        ]);

        // nomor di invoice => [NPWP Pembeli, ID TKU Pembeli]
        $cases = [
            '0002026088072026000001' => ['0002026088072026', '0002026088072026000001'],
            '012345678901234000001' => ['012345678901234', '012345678901234000001'],
            '0002026088072026' => ['0002026088072026', '0002026088072026000003'],
        ];

        foreach ($cases as $number => [$npwp, $tku]) {
            DB::table('invoices')->where('id', 1)->update(['npwp_number' => (string) $number, 'is_tax_exported' => false]);
            $result = app(CoreTaxExportService::class)->generate($this->newExport('TFE-TEST-TKU-'.$number));
            $fullPath = public_path('uploads/'.$result['file_path']);

            try {
                $book = (new XlsxReader)->load($fullPath);
                $this->assertSame($npwp, $book->getSheetByName('Faktur')->getCell('J4')->getValue());
                $this->assertSame($tku, $book->getSheetByName('Faktur')->getCell('Q4')->getValue());
                $book->disconnectWorksheets();
            } finally {
                @unlink($fullPath);
            }
        }
    }

    /** Topan 16 Des 2026 17.35: basis harga per ruangan = satu baris per alias per ruangan, total tetap. */
    public function test_room_price_basis_bills_one_line_per_alias_per_room(): void
    {
        DB::table('quotations')->insert(['id' => 1, 'price_basis' => 'room']);
        DB::table('contracts')->insert(['id' => 1, 'contract_number' => 'ADS-AG/26-07/0001', 'quotation_id' => 1]);
        DB::table('master_rooms')->insert([
            ['id' => 1, 'room_name' => 'Lobby'], ['id' => 2, 'room_name' => 'Ruang Meeting'], ['id' => 3, 'room_name' => 'Toilet'], ['id' => 4, 'room_name' => 'Toilet'],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 1, 'rental_code' => 'F5B2500', 'rental_name' => 'ADS F5 2500ml', 'alias' => 'Aroma Delivery Sys Svc'],
            ['id' => 2, 'rental_code' => 'E500300', 'rental_name' => 'ADS E500 300ml', 'alias' => 'Aroma Delivery Sys Svc'],
            ['id' => 3, 'rental_code' => 'SPOO1000', 'rental_name' => 'Shampoo 1000', 'alias' => 'PURE Shampoo Svc'],
            ['id' => 4, 'rental_code' => 'HS7400S3L', 'rental_name' => 'Sanitizer 7400', 'alias' => 'PURE Hand Sanitizer W/DISP Svc'],
        ]);
        // [ruangan, rental, qty, harga satuan]; alias di kontrak = kode rental (import Catalyst) -> pakai alias master.
        $rows = [[1, 1, 1, 100], [1, 2, 2, 100], [1, 3, 1, 300], [1, 4, 1, 400], [2, 3, 1, 500], [3, 4, 1, 600], [4, 4, 1, 600]];
        $rooms = DB::table('master_rooms')->pluck('room_name', 'id');
        $rentals = DB::table('master_rentals')->get()->keyBy('id');
        foreach ($rows as [$room, $rental, $qty, $price]) {
            DB::table('contract_rentals')->insert(['contract_id' => 1, 'room_id' => $room, 'master_rental_id' => $rental, 'rental_alias' => $rentals[$rental]->rental_code]);
            DB::table('invoice_rental_details')->insert([
                'invoice_id' => 1, 'job_no' => 'CSR-1', 'building_name' => 'Gedung AD', 'room_name' => $rooms[$room], 'rental_name' => $rentals[$rental]->rental_name,
                'master_rental_id' => $rental, 'quantity' => $qty, 'unit_price' => $price, 'total_price' => $qty * $price,
            ]);
        }
        $lines = fn () => Invoice::find(1)->billingLines()->map(fn ($l) => [$l['item_label'], $l['room_name'], $l['quantity'], $l['total_price']])->all();

        // Tabel bawah di foto Topan; dua Toilet di ruangan berbeda (beda lantai) tetap dua baris.
        $this->assertSame([
            ['Aroma Delivery Sys Svc', 'Lobby', 1.0, 300.0],
            ['PURE Shampoo Svc', 'Lobby', 1.0, 300.0],
            ['PURE Hand Sanitizer W/DISP Svc', 'Lobby', 1.0, 400.0],
            ['PURE Shampoo Svc', 'Ruang Meeting', 1.0, 500.0],
            ['PURE Hand Sanitizer W/DISP Svc', 'Toilet', 1.0, 600.0],
            ['PURE Hand Sanitizer W/DISP Svc', 'Toilet', 1.0, 600.0],
        ], $lines());

        // Tagihan unit hilang tetap per unit.
        DB::table('lost_unit_reports')->insert(['report_number' => 'CSR-1']);
        $this->assertCount(7, $lines());
        DB::table('lost_unit_reports')->delete();

        // Basis rental di kontrak menang atas SQ: tetap per rental dengan nama asli.
        DB::table('contracts')->update(['price_basis' => 'rental']);
        $this->assertSame(['ADS E500 300ml', 'Lobby', 2.0, 200.0], $lines()[1]);
        $this->assertCount(7, $lines());
        DB::table('contracts')->update(['price_basis' => null]);

        // Tax File Export mengikuti baris yang sama.
        DB::table('companies')->insert(['id' => 1, 'name' => 'KGI', 'npwp' => '0026545548063000', 'is_active' => true]);
        $result = app(CoreTaxExportService::class)->generate($this->newExport('TFE-TEST-ROOM'));
        $fullPath = public_path('uploads/'.$result['file_path']);
        try {
            $book = (new XlsxReader)->load($fullPath);
            $cells = collect($book->getSheetByName('DetailFaktur')->toArray())->flatten()->filter()->map(fn ($v) => (string) $v);
            $this->assertSame(1, $cells->filter(fn ($v) => $v === 'Aroma Delivery Sys Svc - Gedung AD - Lobby')->count());
            $this->assertFalse($cells->contains(fn ($v) => str_contains($v, 'ADS F5')));
            $book->disconnectWorksheets();
        } finally {
            @unlink($fullPath);
        }
    }

    public function test_export_fails_when_the_buyer_has_no_npwp(): void
    {
        $this->seedSellerAndLines();
        // No snapshot, no tax setting, and no customer NPWP anywhere.
        DB::table('invoices')->where('id', 1)->update(['npwp_number' => null]);
        DB::table('customers')->where('id', 1)->update(['npwp' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NPWP pembeli tidak ditemukan');

        app(CoreTaxExportService::class)->generate($this->newExport('TFE-TEST-NONPWP'));
    }

    public function test_export_fails_when_an_invoice_has_no_detail_lines(): void
    {
        DB::table('companies')->insert([
            'id' => 1,
            'name' => 'PT Aroma Delivery System',
            'npwp' => '0017556507035000',
            'nitku' => '000000',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $export = new TaxFileExport([
            'export_number' => 'TFE-TEST-0002',
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => [],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('INV-APPROVED-IN-RANGE');

        app(CoreTaxExportService::class)->generate($export);
    }

    /**
     * Locks the layout CoreTax accepts: sheet names, the seller NPWP on row 1 of
     * "Faktur", headers on row 3, the END terminators, and the DPP Nilai Lain split.
     */
    public function test_generated_workbook_matches_the_coretax_layout(): void
    {
        DB::table('companies')->insert([
            'id' => 1,
            'name' => 'PT Aroma Delivery System',
            'npwp' => '0017556507035000',
            'nitku' => '000000',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('customer_tax_settings')->insert([
            'id' => 1,
            'customer_id' => 1,
            'nitku' => '000007',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('invoice_rental_details')->insert([
            'id' => 1,
            'invoice_id' => 1,
            'rental_name' => 'Aroma Delivery Sys Svc',
            'building_name' => 'GROUND',
            'room_name' => 'STORE (STORE - ADS)',
            'quantity' => 1,
            'unit_price' => 600000,
            'total_price' => 600000,
            // Topan 18 Des 2026: diskon tab Rental masuk Total Diskon, DPP = harga - diskon.
            'discount_amount' => 50000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $export = new TaxFileExport([
            'export_number' => 'TFE-TEST-0001',
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => [],
        ]);

        $result = app(CoreTaxExportService::class)->generate($export);
        $fullPath = public_path('uploads/'.$result['file_path']);

        try {
            $this->assertSame(1, $result['total_records']);
            // QA 5 Okt: invoice yang masuk file harus tertandai "Tax Exported? YES".
            $this->assertSame(1, (int) DB::table('invoices')->where('is_tax_exported', true)->count());

            $book = (new XlsxReader)->load($fullPath);
            $this->assertSame(
                ['Faktur', 'DetailFaktur', 'E-Faktur-2026-07-01_2026-07-31_'],
                $book->getSheetNames()
            );

            $faktur = $book->getSheetByName('Faktur');
            $this->assertSame('0017556507035000', $faktur->getCell('C1')->getValue());
            $this->assertSame('Baris', $faktur->getCell('A3')->getValue());
            $this->assertSame('ID TKU Pembeli', $faktur->getCell('Q3')->getValue());
            $this->assertSame('10/07/2026', $faktur->getCell('B4')->getValue());
            $this->assertSame('Normal', $faktur->getCell('C4')->getValue());
            $this->assertSame('04', $faktur->getCell('D4')->getValue());
            $this->assertSame('INV-APPROVED-IN-RANGE', $faktur->getCell('G4')->getValue());
            $this->assertSame('0017556507035000000000', $faktur->getCell('I4')->getValue());
            $this->assertSame('9876543210987650', $faktur->getCell('J4')->getValue());
            $this->assertSame('9876543210987650000007', $faktur->getCell('Q4')->getValue());
            // Nama customer, bukan placeholder "A".
            $this->assertSame('PT Approved Customer', $faktur->getCell('N4')->getValue());
            $this->assertNotSame('A', $faktur->getCell('O4')->getValue());
            $this->assertSame('END', $faktur->getCell('A5')->getValue());

            $detail = $book->getSheetByName('DetailFaktur');
            $this->assertSame(1, $detail->getCell('A2')->getValue());
            $this->assertSame('B', $detail->getCell('B2')->getValue());
            $this->assertSame('000000', $detail->getCell('C2')->getValue());
            $this->assertSame(
                'Aroma Delivery Sys Svc - GROUND - STORE (STORE - ADS)',
                $detail->getCell('D2')->getValue()
            );
            $this->assertSame('UM.0024', $detail->getCell('E2')->getValue());
            $this->assertSame(600000, $detail->getCell('F2')->getValue());
            $this->assertSame(50000, $detail->getCell('H2')->getValue());
            $this->assertSame(550000, $detail->getCell('I2')->getValue());
            // Code 04 taxes 12% of 11/12 of the DPP, which nets the 11% effective rate.
            $this->assertEqualsWithDelta(504166.6667, $detail->getCell('J2')->getValue(), 0.001);
            $this->assertSame(12, $detail->getCell('K2')->getValue());
            $this->assertSame(60500, $detail->getCell('L2')->getValue());
            $this->assertSame('END', $detail->getCell('A3')->getValue());

            $legacy = $book->getSheetByName('E-Faktur-2026-07-01_2026-07-31_');
            $this->assertSame('FK', $legacy->getCell('A1')->getValue());
            $this->assertSame('LT', $legacy->getCell('A2')->getValue());
            $this->assertSame('OF', $legacy->getCell('A3')->getValue());
            $this->assertSame('FK', $legacy->getCell('A4')->getValue());
            $this->assertSame('INV-APPROVED-IN-RANGE', $legacy->getCell('S4')->getValue());
            $this->assertSame('LT', $legacy->getCell('A5')->getValue());
            $this->assertSame('OF', $legacy->getCell('A6')->getValue());
            $this->assertSame('ADS-AG/26-07/0001', $legacy->getCell('B6')->getValue());
            $this->assertSame('600000.00', $legacy->getCell('F6')->getValue());
            $this->assertSame('50000.00', $legacy->getCell('G6')->getValue());
            $this->assertSame('550000.00', $legacy->getCell('H6')->getValue());
            $this->assertSame('60500.00', $legacy->getCell('I6')->getValue());

            $book->disconnectWorksheets();
        } finally {
            @unlink($fullPath);
        }
    }

    private function seedSellerAndLines(): void
    {
        DB::table('companies')->insert([
            'id' => 1,
            'name' => 'PT Aroma Delivery System',
            'npwp' => '0017556507035000',
            'nitku' => '000000',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('invoice_rental_details')->insert([
            'id' => 1,
            'invoice_id' => 1,
            'rental_name' => 'Aroma Delivery Sys Svc',
            'building_name' => 'GROUND',
            'room_name' => 'STORE (STORE - ADS)',
            'quantity' => 1,
            'unit_price' => 550000,
            'total_price' => 550000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function newExport(string $exportNumber): TaxFileExport
    {
        return new TaxFileExport([
            'export_number' => $exportNumber,
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-31',
            'filter_parameters' => [],
        ]);
    }

    /** Topan 18 Des 2026 13.25: Nama Satuan Ukur ikut TOP - bulanan UM.0024, 2-6 bulan UM.0030, tahunan UM.0023. */
    public function test_nama_satuan_ukur_follows_top_months(): void
    {
        $unit = fn (?int $months) => \App\Services\Finance\CoreTaxExportService::namaSatuanUkurForTopMonths($months);

        $this->assertSame('UM.0024', $unit(null));
        $this->assertSame('UM.0024', $unit(1));
        $this->assertSame('UM.0030', $unit(2));
        $this->assertSame('UM.0030', $unit(6));
        $this->assertSame('UM.0023', $unit(12));
    }
}
