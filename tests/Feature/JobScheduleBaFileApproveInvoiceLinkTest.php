<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\JobScheduleBaFile;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Item 16 (Des 2026): Verify BA File menampilkan "gagal" padahal setelah refresh sudah verified.
 * approveBaFile() menyimpan verify() lalu menautkan file ke invoice yang sudah ada, tapi insert
 * InvoiceFile memakai kolom file_size/mime_type/uploaded_by/uploaded_at yang tidak ada di
 * invoice_files prod ("Unknown column 'file_size'") sehingga respons 500.
 */
class JobScheduleBaFileApproveInvoiceLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->string('contract_number')->nullable();
            $table->date('schedule_date')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_ba_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('mime_type')->nullable();
            $table->string('file_type')->nullable();
            $table->string('verification_status')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_notes')->nullable();
            $table->boolean('needed_for_invoice')->default(false);
            $table->boolean('is_approved')->default(false);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->date('start_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->string('period_invoice')->nullable();
            $table->string('invoice_status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Skema invoice_files PROD (aroma_fresh_bootstrap.sql): tanpa file_size, mime_type,
        // uploaded_by, uploaded_at.
        Schema::create('invoice_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->string('file_name');
            $table->string('file_path');
            $table->string('file_type');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 7, 'name' => 'Admin Ops', 'email' => 'ops@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => 'JKT-CSR/26-12/0001',
            'type' => 'service_routine',
            'status' => 'done_job',
            'contract_number' => 'JKT-CT/26-10/0001',
            'schedule_date' => '2026-12-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('contracts')->insert([
            'id' => 1,
            'contract_number' => 'JKT-CT/26-10/0001',
            'start_date' => '2026-10-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // 2026-10-01 -> 2026-12-01 = 2 bulan penuh -> "Period 3". (Carbon 3: diffInMonths float,
        // jadi tanggal harus sejajar; lihat catatan laporan.)
        DB::table('invoices')->insert([
            'id' => 50,
            'contract_number' => 'JKT-CT/26-10/0001',
            'period_invoice' => 'Period 3',
            'invoice_status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('job_schedule_ba_files')->insert([
            'id' => 10,
            'job_schedule_id' => 1,
            'room_name' => 'Lobby',
            'file_name' => 'ba-lobby.pdf',
            'file_path' => 'uploads/ba_files/ba-lobby.pdf',
            'file_size' => 12345,
            'mime_type' => 'application/pdf',
            'verification_status' => 'pending',
            'uploaded_by' => 7,
            'uploaded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $approver = new class extends User
        {
            protected $table = 'users';

            public function hasPermission($permission)
            {
                return true;
            }
        };
        $approver->forceFill(['id' => 7, 'name' => 'Admin Ops']);
        $approver->exists = true;
        $this->actingAs($approver);
    }

    protected function tearDown(): void
    {
        foreach (['invoice_files', 'invoices', 'contracts', 'job_schedule_ba_files', 'job_schedules', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_approve_succeeds_and_links_invoice_when_invoice_files_lacks_optional_columns(): void
    {
        $response = (new JobScheduleController)->approveBaFile(new Request, 10);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $payload = $response->getData(true);
        $this->assertSame('success', $payload['status']);
        $this->assertNull($payload['warning']);

        $baFile = JobScheduleBaFile::find(10);
        $this->assertSame('verified', $baFile->verification_status);
        $this->assertSame(7, (int) $baFile->verified_by);

        $invoiceFile = DB::table('invoice_files')->where('invoice_id', 50)->first();
        $this->assertNotNull($invoiceFile, 'BA file harus tetap ditautkan ke invoice yang sudah ada.');
        $this->assertSame('ba_files/ba-lobby.pdf', $invoiceFile->file_path);
        $this->assertSame('attachment', $invoiceFile->file_type);
        $this->assertSame(7, (int) $invoiceFile->created_by);
    }

    public function test_invoice_link_failure_does_not_turn_verified_approve_into_error(): void
    {
        // Tabel invoice_files rusak/tidak ada: menautkan gagal, tapi verify sudah tersimpan.
        Schema::drop('invoice_files');

        $response = (new JobScheduleController)->approveBaFile(new Request, 10);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('success', $payload['status']);
        $this->assertNotEmpty($payload['warning']);
        $this->assertStringContainsString('berhasil di-approve', $payload['message']);

        $this->assertSame('verified', JobScheduleBaFile::find(10)->verification_status);
    }
}
