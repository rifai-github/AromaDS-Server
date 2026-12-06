<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\Invoice;
use App\Models\JobSchedule;
use App\Models\JobScheduleBaFile;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Services\Finance\InvoiceGenerationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Catatan klien #11 (Des 2026): BA Files harus per JOB (nomor job = satu kunjungan,
 * semua ruangannya), bukan per ruangan.
 *
 * Kasus prod: MARS-CSR/26-11/0001 terpecah ke job_schedules 52373, 52375, 52377; kedua BA
 * tersimpan di 52373 sehingga 52375/52377 dianggap "tanpa BA" dan invoice kontrak dengan
 * ba_files_supported=1 terblokir.
 */
class JobScheduleBaFilePerJobTest extends TestCase
{
    private const JOB_NUMBER = 'MARS-CSR/26-11/0001';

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
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_ba_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id');
            $table->foreignId('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('file_name');
            $table->string('file_path');
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('mime_type')->nullable();
            $table->string('file_type')->default('report');
            $table->string('verification_status')->default('pending');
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

        // Skema invoice_files prod (tanpa file_size/mime_type/uploaded_by/uploaded_at).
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
        DB::table('master_rooms')->insert([
            ['id' => 501, 'room_name' => 'Lobby', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 502, 'room_name' => 'Toilet Pria', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Satu kunjungan (nomor job) terpecah ke 3 job_schedules (satu per ruangan).
        foreach ([52373 => 501, 52375 => 502, 52377 => null] as $id => $roomId) {
            DB::table('job_schedules')->insert([
                'id' => $id,
                'job_number' => self::JOB_NUMBER,
                'type' => 'service_routine',
                'status' => 'done_job',
                'contract_number' => 'MARS-CT/26-01/0001',
                'schedule_date' => '2026-11-10',
                'room_id' => $roomId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        // Nomor job lain + nomor job sama tapi type beda: tidak boleh ikut terhitung.
        DB::table('job_schedules')->insert([
            ['id' => 60001, 'job_number' => 'MARS-CSR/26-11/0002', 'type' => 'service_routine', 'status' => 'done_job', 'room_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 60002, 'job_number' => self::JOB_NUMBER, 'type' => 'remove', 'status' => 'done_job', 'room_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $user = new class extends User
        {
            protected $table = 'users';

            public function hasPermission($permission)
            {
                return true;
            }
        };
        $user->forceFill(['id' => 7, 'name' => 'Admin Ops']);
        $user->exists = true;
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        foreach ([52373, 52375, 52377] as $id) {
            File::deleteDirectory(public_path('uploads/ba-files/'.$id));
        }

        foreach (['invoice_files', 'job_schedule_ba_files', 'master_rooms', 'job_schedules', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function insertBaFile(int $id, int $jobScheduleId, string $status, ?int $roomId = null, ?string $roomName = null): void
    {
        DB::table('job_schedule_ba_files')->insert([
            'id' => $id,
            'job_schedule_id' => $jobScheduleId,
            'room_id' => $roomId,
            'room_name' => $roomName,
            'file_name' => "ba-{$id}.pdf",
            'file_path' => "uploads/ba-files/{$jobScheduleId}/ba-{$id}.pdf",
            'file_size' => 2048,
            'mime_type' => 'application/pdf',
            'verification_status' => $status,
            'is_approved' => $status === 'verified',
            'uploaded_by' => 7,
            'uploaded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_upload_without_room_is_stored_on_viewed_job_schedule_with_null_room(): void
    {
        $request = Request::create('/operational/job-schedules/52375/ba-files', 'POST', [], [], [
            'file' => UploadedFile::fake()->create('BA MARS.pdf', 20, 'application/pdf'),
        ]);

        $response = (new JobScheduleController)->uploadBaFile($request, JobSchedule::find(52375));

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame('success', $response->getData(true)['status']);

        $baFile = JobScheduleBaFile::first();
        $this->assertNotNull($baFile);
        $this->assertSame(52375, (int) $baFile->job_schedule_id);
        $this->assertNull($baFile->room_id);
        $this->assertNull($baFile->room_name);
        $this->assertSame('BA MARS.pdf', $baFile->file_name);
        $this->assertFileExists(public_path($baFile->file_path));
    }

    public function test_upload_still_accepts_optional_legacy_room(): void
    {
        $request = Request::create('/operational/job-schedules/52373/ba-files', 'POST', ['room_id' => 501], [], [
            'file' => UploadedFile::fake()->create('ba-lobby.pdf', 20, 'application/pdf'),
        ]);

        $response = (new JobScheduleController)->uploadBaFile($request, JobSchedule::find(52373));

        $this->assertSame(200, $response->getStatusCode());
        $baFile = JobScheduleBaFile::first();
        $this->assertSame(501, (int) $baFile->room_id);
        $this->assertSame('Lobby', $baFile->room_name);
    }

    public function test_job_schedule_ids_sharing_ba_follow_job_number_and_type(): void
    {
        $ids = JobScheduleBaFile::jobScheduleIdsSharingBa(JobSchedule::find(52377));
        sort($ids);

        $this->assertSame([52373, 52375, 52377], $ids);

        DB::table('job_schedules')->insert(['id' => 60003, 'job_number' => null, 'type' => 'service_routine', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([60003], JobScheduleBaFile::jobScheduleIdsSharingBa(JobSchedule::find(60003)));
    }

    public function test_tab_renders_one_section_per_job_number_with_files_from_all_rooms(): void
    {
        $this->insertBaFile(1, 52373, 'verified', 501, 'Lobby');   // file lama per ruangan
        $this->insertBaFile(2, 52373, 'pending', 502, 'Toilet Pria');
        $this->insertBaFile(3, 52375, 'pending');                  // file baru per job, tanpa ruangan

        $jobSchedule = JobSchedule::find(52377);
        $baFiles = JobScheduleBaFile::forJob($jobSchedule)->with(['uploader', 'jobSchedule:id,job_number,type'])->orderBy('id')->get();
        $relatedRooms = collect([
            (object) ['id' => 1, 'jobAdviceRoom' => null, 'room_id' => 501, 'room_name' => 'Lobby'],
            (object) ['id' => 2, 'jobAdviceRoom' => null, 'room_id' => 502, 'room_name' => 'Toilet Pria'],
            (object) ['id' => 3, 'jobAdviceRoom' => null, 'room_id' => 503, 'room_name' => 'Pantry'],
        ]);

        $html = view('operational.job-schedules.partials.ba-files-tab', [
            'jobSchedule' => $jobSchedule,
            'baFiles' => $baFiles,
            'relatedJobScheduleRooms' => $relatedRooms,
        ])->render();

        // Satu baris/area per nomor job, bukan tiga per ruangan.
        $this->assertSame(1, substr_count($html, 'class="ba-job-section'));
        $this->assertSame(1, substr_count($html, 'class="ba-upload-form'));
        $this->assertStringContainsString('data-ba-job-number="'.self::JOB_NUMBER.'"', $html);
        $this->assertStringContainsString('Job '.self::JOB_NUMBER, $html);
        $this->assertStringContainsString('Ruangan: Lobby, Toilet Pria, Pantry', $html);
        // Upload ke job_schedule yang sedang dibuka, tanpa room id.
        $this->assertStringContainsString('data-job-schedule-id="52377"', $html);
        $this->assertStringNotContainsString('data-room-id', $html);
        // Semua file job tampil, file lama dengan info ruangan.
        foreach (['ba-1.pdf', 'ba-2.pdf', 'ba-3.pdf'] as $fileName) {
            $this->assertStringContainsString($fileName, $html);
        }
        $this->assertStringContainsString('Ruangan: Toilet Pria</small>', $html);
        $this->assertSame(3, substr_count($html, '<tr data-file-id='));
    }

    public function test_tab_shows_upload_area_when_job_has_no_files_yet(): void
    {
        $html = view('operational.job-schedules.partials.ba-files-tab', [
            'jobSchedule' => JobSchedule::find(52375),
            'baFiles' => collect(),
            'relatedJobScheduleRooms' => collect(),
        ])->render();

        $this->assertSame(1, substr_count($html, 'class="ba-upload-form'));
        $this->assertStringContainsString('Belum ada BA File untuk job ini.', $html);
    }

    public function test_get_ba_files_endpoint_returns_files_of_sibling_job_schedules(): void
    {
        $this->insertBaFile(1, 52373, 'verified');
        $this->insertBaFile(2, 60001, 'verified'); // nomor job lain

        $payload = (new JobScheduleController)->getBaFiles(JobSchedule::find(52377))->getData(true);

        $this->assertSame([1], array_column($payload['data'], 'id'));
    }

    public function test_invoice_gate_counts_verified_ba_stored_on_sibling_job_schedule(): void
    {
        $service = new InvoiceGenerationService(new DocumentNumberService);
        $gate = new \ReflectionMethod($service, 'jobsHaveVerifiedBaFiles');
        $gate->setAccessible(true);
        $jobs = JobSchedule::whereIn('id', [52373, 52375, 52377])->get();

        // Belum ada BA terverifikasi sama sekali -> terblokir.
        $this->insertBaFile(1, 52373, 'pending');
        $this->assertFalse($gate->invoke($service, $jobs));

        // BA terverifikasi hanya di 52373 -> 52375 & 52377 (job sama) ikut lolos.
        DB::table('job_schedule_ba_files')->where('id', 1)->update(['verification_status' => 'verified']);
        $this->assertTrue($gate->invoke($service, $jobs));

        // Nomor job lain tetap butuh BA sendiri; job type beda dengan nomor sama juga.
        $this->assertFalse($gate->invoke($service, JobSchedule::whereIn('id', [52375, 60001])->get()));
        $this->assertFalse($gate->invoke($service, JobSchedule::whereIn('id', [60002])->get()));

        // BA yang di-soft delete tidak dihitung.
        JobScheduleBaFile::find(1)->delete();
        $this->assertFalse($gate->invoke($service, $jobs));
    }

    public function test_invoice_attaches_sibling_ba_files_once_without_duplicates(): void
    {
        $this->insertBaFile(1, 52373, 'verified', 501, 'Lobby');
        $this->insertBaFile(2, 52373, 'verified');
        $this->insertBaFile(3, 52375, 'pending');

        $service = new InvoiceGenerationService(new DocumentNumberService);
        $attach = new \ReflectionMethod($service, 'attachApprovedBaFiles');
        $attach->setAccessible(true);

        $invoice = new Invoice;
        $invoice->id = 900;
        $jobs = JobSchedule::whereIn('id', [52373, 52375, 52377])->get();

        $attach->invoke($service, $invoice, $jobs);
        $attach->invoke($service, $invoice, $jobs); // dijalankan ulang tetap tidak dobel

        $rows = DB::table('invoice_files')->where('invoice_id', 900)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['ba-files/52373/ba-1.pdf', 'ba-files/52373/ba-2.pdf'], $rows->pluck('file_path')->all());
        $this->assertSame('BA File - Lobby - ba-1.pdf', $rows[0]->file_name);
        $this->assertSame('BA File dari Job #'.self::JOB_NUMBER.' Ruangan Lobby', $rows[0]->description);
        // BA baru tanpa ruangan: tidak ada "Unknown Room".
        $this->assertSame('BA File - ba-2.pdf', $rows[1]->file_name);
        $this->assertSame('BA File dari Job #'.self::JOB_NUMBER, $rows[1]->description);
    }

    public function test_approve_ba_without_room_still_verifies(): void
    {
        $this->insertBaFile(1, 52375, 'pending');

        $response = (new JobScheduleController)->approveBaFile(new Request, 1);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame('verified', JobScheduleBaFile::find(1)->verification_status);
    }
}
