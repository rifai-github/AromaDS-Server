<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\InvoiceController;
use App\Models\Finance\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Item 15 (Des 2026): tab Files di detail invoice menampilkan file kontrak dua kali —
 * baris "Contract" (contract_files) dan salinannya di invoice_files (baris "Invoice") yang
 * tidak bisa diunduh karena path salinannya tanpa awalan "uploads/". Hal yang sama untuk
 * file BA (Job File) dan salinan "BA File dari Job #".
 */
class InvoiceFilesTabDedupeTest extends TestCase
{
    private const TABLES = [
        'invoices', 'invoice_files', 'invoice_details', 'invoice_rental_details', 'users',
        'contracts', 'contract_files', 'job_schedules', 'job_schedule_ba_files', 'master_rooms',
        'job_assign_schedules', 'teams', 'customers', 'billing_groups', 'branches',
        'bank_receipts', 'tax_settings',
    ];

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_number')->nullable();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->string('contract_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('billing_group_id')->nullable();
            $t->unsignedBigInteger('tax_setting_id')->nullable();
            $t->string('period_invoice')->nullable();
            $t->string('invoice_status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Skema produksi invoice_files: tanpa file_size / mime_type / uploaded_*.
        Schema::create('invoice_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->string('file_name');
            $t->string('file_path');
            $t->string('file_type');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('invoice_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->timestamps();
        });
        Schema::create('invoice_rental_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->string('job_no')->nullable();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contract_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id');
            $t->string('file_type')->nullable();
            $t->string('file_name')->nullable();
            $t->string('file_path')->nullable();
            $t->text('description')->nullable();
            $t->text('verification_notes')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->string('verification_status')->nullable();
            $t->boolean('is_invoice_attachment')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('uploaded_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->string('contract_number')->nullable();
            $t->integer('period')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('assigned_technician_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_ba_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id');
            $t->string('room_name')->nullable();
            $t->string('file_name')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_type')->nullable();
            $t->string('verification_status')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->string('room_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id')->nullable();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('team_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Hanya untuk eager load di collectInvoicePrintPaths (semua kosong).
        foreach (['customers', 'branches', 'tax_settings'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('billing_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('bank_receipts', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_reference')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // File fisik ada di public/uploads/... seperti di server.
        $this->publicDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'inv-files-dedupe-'.uniqid();
        File::ensureDirectoryExists($this->publicDir.'/uploads/contracts');
        File::ensureDirectoryExists($this->publicDir.'/uploads/ba-files/5');
        File::put($this->publicDir.'/uploads/contracts/ttd.pdf', '%PDF-1.4 kontrak');
        File::put($this->publicDir.'/uploads/ba-files/5/ba.pdf', '%PDF-1.4 ba');
        File::put($this->publicDir.'/uploads/ba-files/5/ba-lain.pdf', '%PDF-1.4 ba lain');
        $this->app->usePublicPath($this->publicDir);

        DB::table('users')->insert(['id' => 1, 'name' => 'Finance']);
        DB::table('contracts')->insert(['id' => 1, 'contract_number' => 'JKT-CA/26-11/0001']);
        DB::table('invoices')->insert([
            'id' => 10, 'invoice_number' => 'INV/26-12/0001', 'contract_id' => 1,
            'contract_number' => 'JKT-CA/26-11/0001', 'period_invoice' => 'Period 2', 'invoice_status' => 'approved',
        ]);
        DB::table('contract_files')->insert([
            'id' => 1, 'contract_id' => 1, 'file_type' => 'contract_balik', 'file_name' => 'ttd.pdf',
            'file_path' => 'uploads/contracts/ttd.pdf', 'verification_status' => 'verified',
            'is_invoice_attachment' => true, 'uploaded_by' => 1, 'verified_at' => '2026-12-01 10:00:00',
        ]);
        DB::table('job_schedules')->insert([
            'id' => 5, 'job_number' => 'JKT-IR/26-11/0001', 'contract_number' => 'JKT-CA/26-11/0001',
            'period' => 2, 'type' => 'install', 'status' => 'done_job',
        ]);
        DB::table('job_schedule_ba_files')->insert([
            'id' => 7, 'job_schedule_id' => 5, 'room_name' => 'Lobby', 'file_name' => 'ba.pdf',
            'file_path' => 'uploads/ba-files/5/ba.pdf', 'file_type' => 'report', 'verification_status' => 'verified',
            'uploaded_by' => 1, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);

        // Salinan otomatis persis seperti ContractFileInvoiceAttachmentService /
        // InvoiceGenerationService::attachApprovedBaFiles: path tanpa "uploads/".
        DB::table('invoice_files')->insert([
            [
                'id' => 100, 'invoice_id' => 10, 'file_type' => 'attachment', 'file_name' => 'Contract File - ttd.pdf',
                'file_path' => 'contracts/ttd.pdf', 'description' => 'File Kontrak #JKT-CA/26-11/0001: contract_balik',
                'created_by' => 1, 'created_at' => '2026-12-03 10:00:00', 'updated_at' => '2026-12-03 10:00:00',
            ],
            [
                'id' => 101, 'invoice_id' => 10, 'file_type' => 'attachment', 'file_name' => 'BA File - Lobby - ba.pdf',
                'file_path' => 'ba-files/5/ba.pdf', 'description' => 'BA File dari Job #JKT-IR/26-11/0001 Ruangan Lobby',
                'created_by' => 1, 'created_at' => '2026-12-03 10:00:00', 'updated_at' => '2026-12-03 10:00:00',
            ],
            // Salinan BA dari job yang tidak ikut terdaftar di invoice ini: tetap tampil.
            [
                'id' => 102, 'invoice_id' => 10, 'file_type' => 'attachment', 'file_name' => 'BA File - Gudang - ba-lain.pdf',
                'file_path' => 'ba-files/5/ba-lain.pdf', 'description' => 'BA File dari Job #JKT-IR/26-10/0009 Ruangan Gudang',
                'created_by' => 1, 'created_at' => '2026-12-03 10:00:00', 'updated_at' => '2026-12-03 10:00:00',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        File::deleteDirectory($this->publicDir);

        parent::tearDown();
    }

    private function invoke(string $method, ...$args)
    {
        $reflection = new ReflectionMethod(InvoiceController::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(new InvoiceController, $args);
    }

    private function attachments()
    {
        return $this->invoke('getAllInvoiceAttachments', Invoice::find(10));
    }

    public function test_files_tab_lists_each_physical_file_once_keeping_the_source_row(): void
    {
        $files = $this->attachments();
        $ids = $files->pluck('id')->sort()->values()->all();

        $this->assertSame(['ba-7', 'cont-1', 'inv-102'], $ids, 'salinan inv-100 (kontrak) dan inv-101 (BA) disembunyikan');

        $contract = $files->firstWhere('id', 'cont-1');
        $this->assertStringContainsString('Contract', $contract->source_badge);
        $ba = $files->firstWhere('id', 'ba-7');
        $this->assertStringContainsString('Job File', $ba->source_badge);

        // Salinan tetap ada di tabel (dipakai alur lain).
        $this->assertSame(3, DB::table('invoice_files')->where('invoice_id', 10)->count());
    }

    public function test_copy_is_shown_when_its_source_row_is_not_listed(): void
    {
        DB::table('contract_files')->where('id', 1)->update(['is_invoice_attachment' => false]);

        $ids = $this->attachments()->pluck('id')->all();

        $this->assertContains('inv-100', $ids);
        $this->assertNotContains('cont-1', $ids);
    }

    public function test_every_listed_file_and_every_copy_can_be_downloaded(): void
    {
        $controller = new InvoiceController;

        $requests = [
            ['cont', 1, 'uploads/contracts/ttd.pdf'],
            ['ba', 7, 'uploads/ba-files/5/ba.pdf'],
            ['inv', 100, 'uploads/contracts/ttd.pdf'],
            ['inv', 101, 'uploads/ba-files/5/ba.pdf'],
            ['inv', 102, 'uploads/ba-files/5/ba-lain.pdf'],
        ];

        foreach ($requests as [$type, $id, $expected]) {
            $response = $controller->downloadFile(Request::create('/x', 'GET', ['type' => $type, 'id' => $id]));

            $this->assertInstanceOf(BinaryFileResponse::class, $response, "{$type}-{$id}");
            $this->assertSame(
                realpath($this->publicDir.'/'.$expected),
                realpath($response->getFile()->getPathname()),
                "{$type}-{$id}"
            );
        }
    }

    public function test_combined_print_includes_each_physical_file_once(): void
    {
        $pdf = Pdf::shouldReceive('loadView')->andReturnSelf()->getMock();
        $pdf->shouldReceive('setOption')->andReturnSelf();
        $pdf->shouldReceive('output')->andReturn('%PDF-1.4 invoice');

        $invoice = Invoice::find(10);
        $default = $this->invoke('getDefaultPrintAttachmentIds', $this->attachments());

        // Pilihan eksplisit berisi sumber + salinannya sekaligus tetap dicetak sekali.
        $explicit = ['cont-1', 'inv-100', 'ba-7', 'inv-101', 'inv-102'];

        foreach ([$default, $explicit] as $selectedIds) {
            $generated = [];
            $reflection = new ReflectionMethod(InvoiceController::class, 'collectInvoicePrintPaths');
            $reflection->setAccessible(true);
            $paths = $reflection->invokeArgs(new InvoiceController, [$invoice, $selectedIds, false, &$generated]);

            try {
                $attachments = array_values(array_diff($paths, $generated));
                $real = array_map(fn ($p) => str_replace('\\', '/', realpath($p)), $attachments);

                $this->assertCount(3, $real, json_encode($selectedIds));
                $this->assertSame($real, array_values(array_unique($real)));
            } finally {
                foreach ($generated as $tmp) {
                    @unlink($tmp);
                }
            }
        }
    }
}
