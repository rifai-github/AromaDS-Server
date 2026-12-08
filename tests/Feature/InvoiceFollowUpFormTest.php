<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceFollowUpController;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceFollowUp;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Catatan #30: tombol "Invoice Follow Up" di tab Activities - isian Tanggal Follow Up, Diterima
 * Oleh (terisi dari invoice), Feedback (Master Option "Invoice Follow Up Feedback"), Aktivitas,
 * Target Date; balasan JSON untuk modal; timeline menampilkan isian baru.
 */
class InvoiceFollowUpFormTest extends TestCase
{
    private int $feedbackMasterId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->string('invoice_status')->nullable();
            $table->string('diterima_oleh')->nullable();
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

        Schema::create('invoice_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->date('follow_up_date');
            $table->string('follow_up_type')->nullable();
            $table->text('notes');
            $table->string('status')->nullable()->default('pending');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('bank_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number')->nullable();
            $table->string('invoice_reference')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_options', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('system_reserved')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('option_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_option_id');
            $table->unsignedBigInteger('parent_option_id')->nullable();
            $table->string('option_name');
            $table->string('label')->nullable();
            $table->string('code')->nullable();
            $table->text('option_description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Migration: kolom baru + seed Master Option (dijalankan dua kali = idempotent).
        $migration = require database_path('migrations/2026_12_06_200002_add_feedback_fields_to_invoice_follow_ups_table.php');
        $migration->up();
        $migration->up();

        $this->feedbackMasterId = (int) DB::table('master_options')->where('name', 'Invoice Follow Up Feedback')->value('id');

        DB::table('users')->insert(['id' => 1, 'name' => 'Finance User', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        foreach (['option_details', 'master_options', 'bank_receipts', 'invoice_follow_ups', 'invoice_activities', 'invoices', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function makeInvoice(): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_number' => 'SBY-INV/26-12/0007',
            'invoice_status' => 'sent',
            'diterima_oleh' => 'Bu Rina (resepsionis)',
            'created_by' => 1,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
    }

    private function feedbackId(string $name): int
    {
        return (int) DB::table('option_details')->where('master_option_id', $this->feedbackMasterId)->where('option_name', $name)->value('id');
    }

    private function store(int $invoiceId, array $input)
    {
        $request = Request::create('/finance/invoice-follow-ups/store-for-invoice/'.$invoiceId, 'POST', $input);
        $request->headers->set('Accept', 'application/json');

        return app(InvoiceFollowUpController::class)->storeForInvoice($request, $invoiceId);
    }

    public function test_migration_seeds_the_feedback_master_option_once(): void
    {
        $this->assertSame(1, DB::table('master_options')->where('name', 'Invoice Follow Up Feedback')->count());
        $this->assertSame(
            ['Telpon kembali', 'Siap diambil', 'Kurang kelengkapan'],
            DB::table('option_details')->where('master_option_id', $this->feedbackMasterId)->orderBy('id')->pluck('option_name')->all()
        );
        $this->assertSame(
            ['Telpon kembali', 'Siap diambil', 'Kurang kelengkapan'],
            InvoiceFollowUp::feedbackOptions()->pluck('option_name')->all()
        );
        $this->assertTrue(Schema::hasColumns('invoice_follow_ups', ['received_by', 'feedback_option_id', 'target_date']));
    }

    public function test_follow_up_form_saves_new_fields_and_returns_json_for_the_modal(): void
    {
        $invoiceId = $this->makeInvoice();

        $response = $this->store($invoiceId, [
            'follow_up_date' => '2026-12-06',
            'received_by' => 'Bu Rina (resepsionis)',
            'feedback_option_id' => $this->feedbackId('Siap diambil'),
            'notes' => 'Telepon finance customer, giro siap diambil Jumat.',
            'target_date' => '2026-12-11',
        ]);

        $data = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($data['success']);
        $this->assertSame('Invoice Follow Up', $data['timeline_item']['title']);
        $this->assertStringContainsString('Feedback: Siap diambil', $data['timeline_item']['notes']);
        $this->assertStringContainsString('Target Date: 11/Dec/2026', $data['timeline_item']['notes']);

        $row = DB::table('invoice_follow_ups')->where('invoice_id', $invoiceId)->first();
        $this->assertNull($row->follow_up_type);
        $this->assertSame('pending', $row->status);
        $this->assertSame('Bu Rina (resepsionis)', $row->received_by);
        $this->assertSame($this->feedbackId('Siap diambil'), (int) $row->feedback_option_id);
        $this->assertSame('2026-12-11', substr($row->target_date, 0, 10));
        $this->assertSame(1, (int) $row->created_by);

        // No separate activity log row: the follow up itself is the timeline entry.
        $this->assertSame(0, DB::table('invoice_activities')->where('invoice_id', $invoiceId)->count());
    }

    /** Mas Roy 8 Des 2026: kolom Type di Riwayat Follow Up tampil "N/A" untuk baris form baru. */
    public function test_history_type_label_covers_both_forms(): void
    {
        $invoiceId = $this->makeInvoice();
        $this->store($invoiceId, [
            'follow_up_date' => '2026-12-06',
            'feedback_option_id' => $this->feedbackId('Siap diambil'),
            'notes' => 'x',
        ]);

        $followUp = \App\Models\Finance\InvoiceFollowUp::firstOrFail();
        $this->assertSame('Invoice Follow Up - Siap diambil', $followUp->history_type_label);

        $followUp->follow_up_type = 'email';
        $this->assertSame('Email', $followUp->history_type_label);
    }

    public function test_timeline_shows_the_invoice_follow_up_fields(): void
    {
        $invoiceId = $this->makeInvoice();
        $this->store($invoiceId, [
            'follow_up_date' => '2026-12-06',
            'received_by' => 'Pak Budi',
            'feedback_option_id' => $this->feedbackId('Kurang kelengkapan'),
            'notes' => 'Faktur pajak belum dilampirkan.',
            'target_date' => '2026-12-09',
        ]);

        $entry = Invoice::findOrFail($invoiceId)->activity_timeline->firstWhere('source', 'follow_up');

        $this->assertSame('Invoice Follow Up', $entry['title']);
        $this->assertNull($entry['status']);
        $this->assertStringContainsString('Tanggal Follow Up: 06/Dec/2026', $entry['notes']);
        $this->assertStringContainsString('Diterima Oleh: Pak Budi', $entry['notes']);
        $this->assertStringContainsString('Feedback: Kurang kelengkapan', $entry['notes']);
        $this->assertStringContainsString('Aktivitas: Faktur pajak belum dilampirkan.', $entry['notes']);
        $this->assertStringContainsString('Target Date: 09/Dec/2026', $entry['notes']);
    }

    public function test_validation_errors_are_returned_as_json(): void
    {
        $invoiceId = $this->makeInvoice();

        $otherMasterId = DB::table('master_options')->insertGetId(['name' => 'Kompetitor', 'created_at' => now(), 'updated_at' => now()]);
        $foreignOptionId = DB::table('option_details')->insertGetId(['master_option_id' => $otherMasterId, 'option_name' => 'PT Lain', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->store($invoiceId, [
            'follow_up_date' => '2026-12-06',
            'feedback_option_id' => $foreignOptionId,
            'notes' => '',
            'target_date' => '2026-12-01',
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $errors = $response->getData(true)['errors'];
        $this->assertArrayHasKey('feedback_option_id', $errors);
        $this->assertSame(['Aktivitas wajib diisi.'], $errors['notes']);
        $this->assertSame(['Target Date tidak boleh sebelum Tanggal Follow Up.'], $errors['target_date']);
        $this->assertSame(0, DB::table('invoice_follow_ups')->count());
    }

    public function test_unknown_invoice_returns_404_json(): void
    {
        $response = $this->store(999, ['follow_up_date' => '2026-12-06', 'notes' => 'x']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
    }

    public function test_activities_tab_uses_the_shared_follow_up_form_prefilled_with_diterima_oleh(): void
    {
        $show = file_get_contents(resource_path('views/finance/invoices/show.blade.php'));
        $partial = file_get_contents(resource_path('views/finance/invoice-follow-ups/partials/follow-up-form.blade.php'));

        $this->assertStringContainsString('data-bs-target="#invoiceFollowUpModal"', $show);
        $this->assertStringContainsString("@include('finance.invoice-follow-ups.partials.follow-up-form'", $show);
        $this->assertStringContainsString('$invoice->diterima_oleh', $partial);
        foreach (['follow_up_date', 'received_by', 'feedback_option_id', 'notes', 'target_date'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $partial);
        }
    }
}
