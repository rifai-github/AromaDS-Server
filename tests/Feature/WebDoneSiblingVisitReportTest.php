<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Models\User;
use App\Services\Operational\JobWebCompletionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Item 21 (MARS-CSR/26-12/0001). One job number = one job_schedules row per room
 * (52378 Office, 52381 Receptionis, 52384 Toilet). Office was finished from the web
 * with BA + PIC/TTD; Receptionis was closed along with it but got NO job_reports row,
 * so its job detail had no PIC/TTD.
 *
 * Also: the Office row of the service job is ONE job_schedule_rooms row carrying two
 * rentals in job_schedule_room_rentals (the generation shape, "1 job per room"). The
 * APK splits it into one row per rental; the web Done only completed the parent row.
 */
class WebDoneSiblingVisitReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->date('ba_date')->nullable();
            $table->string('ba_number')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->string('room_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable();
            $table->string('completion_source')->nullable();
            $table->text('completion_notes')->nullable();
            $table->string('material_return_status')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('technician_id')->nullable();
            $table->string('job_type')->nullable();
            $table->text('notes')->nullable();
            $table->string('photo_pic')->nullable();
            $table->string('signature_file')->nullable();
            $table->text('signature_data')->nullable();
            $table->string('pic_name')->nullable();
            $table->string('pic_position')->nullable();
            $table->json('photos')->nullable();
            $table->string('photo_before')->nullable();
            $table->string('photo_after')->nullable();
            $table->string('unit_serial_number')->nullable();
            $table->string('unit_mac_address')->nullable();
            $table->timestamp('qr_scan_at')->nullable();
            $table->json('device_snapshot')->nullable();
            $table->string('device_online_status')->nullable();
            $table->integer('device_liquid_level')->nullable();
            $table->integer('device_fan_level')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('signature_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_schedule_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('mac')->nullable();
            $table->json('device_snapshot')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_schedule_unit_id')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_type')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('uploaded_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin Ops', 'created_at' => now(), 'updated_at' => now()]);
        Auth::login(User::findOrFail(1));

        // MARS-CSR/26-12/0001: three rooms of one visit.
        foreach ([[52378, 'Office'], [52381, 'Receptionis'], [52384, 'Toilet']] as [$id, $room]) {
            DB::table('job_schedules')->insert([
                'id' => $id,
                'job_number' => 'MARS-CSR/26-12/0001',
                'type' => 'service_first',
                'status' => 'in_progress',
                'job_advice_id' => 70,
                'building_id' => 10,
                'internal_notes' => "Room: {$room}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach ([
            'job_photos', 'job_schedule_units', 'job_reports', 'job_schedule_room_rentals',
            'job_schedule_rooms', 'job_advice_rooms', 'job_schedules', 'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function insertOfficeVisitReport(): void
    {
        DB::table('job_reports')->insert([
            'job_schedule_id' => 52378,
            'technician_id' => 1,
            'job_type' => 'service_first',
            'notes' => 'BA dari web',
            'pic_name' => 'Ibu Mars',
            'pic_position' => 'Office Manager',
            'photo_pic' => 'job-verifications/pic_52378.jpg',
            'signature_file' => 'job-verifications/signature_52378.png',
            'signature_data' => 'data:image/png;base64,c2ln',
            'photos' => json_encode(['job-verifications/work_52378.jpg']),
            'completed_at' => now(),
            'signature_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function completeScheduleRoomsFromWeb(int $jobScheduleId): void
    {
        $method = new ReflectionMethod(JobScheduleController::class, 'completeScheduleRoomsFromWeb');
        $method->setAccessible(true);
        $method->invoke(new JobScheduleController, JobSchedule::findOrFail($jobScheduleId));
    }

    public function test_sibling_closed_by_web_done_gets_the_ba_visit_report(): void
    {
        $this->insertOfficeVisitReport();
        DB::table('job_photos')->insert([
            ['job_schedule_id' => 52381, 'photo_path' => 'job-verifications/before-rec.jpg', 'photo_type' => 'Before Work', 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_id' => 52381, 'photo_path' => 'job-verifications/after-rec.jpg', 'photo_type' => 'After Work', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // runCompletionAutomation() closes the sibling through completeScheduleRoomsFromWeb().
        $this->completeScheduleRoomsFromWeb(52381);

        $report = DB::table('job_reports')->where('job_schedule_id', 52381)->first();
        $this->assertNotNull($report, 'A sibling closed with the visit must not be left without a job report.');
        $this->assertSame('Ibu Mars', $report->pic_name);
        $this->assertSame('Office Manager', $report->pic_position);
        $this->assertSame('job-verifications/pic_52378.jpg', $report->photo_pic);
        $this->assertSame('job-verifications/signature_52378.png', $report->signature_file);
        $this->assertSame('data:image/png;base64,c2ln', $report->signature_data);
        $this->assertSame(['job-verifications/work_52378.jpg'], json_decode($report->photos, true));
        $this->assertSame('job-verifications/before-rec.jpg', $report->photo_before);
        $this->assertSame('job-verifications/after-rec.jpg', $report->photo_after);
        $this->assertSame(1, DB::table('job_reports')->where('job_schedule_id', 52378)->count(), 'The BA owner keeps exactly one report.');
    }

    public function test_repair_command_fills_old_done_siblings_only_with_apply(): void
    {
        // Data lama: semua sudah done, hanya Office (52378) yang punya laporan kunjungan.
        $this->insertOfficeVisitReport();
        DB::table('job_schedules')->update(['status' => 'done_job']);
        DB::table('job_reports')->insert([
            'job_schedule_id' => 52384, 'job_type' => 'service_first', 'pic_name' => 'Pak Toilet',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('job-schedules:repair-sibling-visit-reports', ['job_number' => 'MARS-CSR/26-12/0001'])
            ->expectsOutputToContain('1 job akan diisi')
            ->assertSuccessful();
        $this->assertNull(DB::table('job_reports')->where('job_schedule_id', 52381)->first(), 'Dry-run tidak menyimpan apa pun.');

        $this->artisan('job-schedules:repair-sibling-visit-reports', ['job_number' => 'MARS-CSR/26-12/0001', '--apply' => true])
            ->expectsOutputToContain('1 job sudah diisi')
            ->assertSuccessful();

        $this->assertSame('Ibu Mars', DB::table('job_reports')->where('job_schedule_id', 52381)->value('pic_name'));
        $this->assertSame('Pak Toilet', DB::table('job_reports')->where('job_schedule_id', 52384)->value('pic_name'), 'Laporan milik saudara sendiri tidak ditimpa.');

        $this->artisan('job-schedules:repair-sibling-visit-reports', ['--apply' => true])
            ->expectsOutputToContain('Tidak ada job selesai')
            ->assertSuccessful();
    }

    /** Hengky 29 Des 2026 16.26: PIC dari "Simpan PIC" APK dipakai web, tidak perlu diisi ulang. */
    public function test_web_ba_reuses_pic_saved_from_the_apk_by_this_visit(): void
    {
        $this->insertOfficeVisitReport();
        DB::table('job_reports')->update(['completed_at' => null]); // baru "Simpan PIC", belum BA
        DB::table('job_schedules')->update(['ba_number' => 'BA-1', 'ba_date' => '2026-12-29']);
        $service = app(JobWebCompletionService::class);

        // 52381 = ruangan lain dari nomor job yang sama; 52378 = pemilik "Simpan PIC".
        foreach ([52381, 52378] as $jobId) {
            $service->finalizeWithBa(JobSchedule::findOrFail($jobId), [
                'pic_name' => 'Ibu Mars', 'pic_position' => null, 'notes' => null,
                'signature_base64' => null, 'pic_photo' => null, 'work_photos' => [],
            ], 1);

            $report = DB::table('job_reports')->where('job_schedule_id', $jobId)->first();
            $this->assertSame('job-verifications/pic_52378.jpg', $report->photo_pic);
            $this->assertSame('job-verifications/signature_52378.png', $report->signature_file);
            $this->assertSame('data:image/png;base64,c2ln', $report->signature_data);
            $this->assertSame('Office Manager', $report->pic_position);
        }

        // Laporan saudara yang sudah selesai = kunjungan sebelumnya, tidak dipakai job yang belum punya PIC.
        $this->assertNull($service->savedVisitPic(JobSchedule::findOrFail(52384)));
    }

    public function test_web_done_without_any_visit_report_creates_nothing(): void
    {
        $this->completeScheduleRoomsFromWeb(52381);

        $this->assertSame(0, DB::table('job_reports')->count());
    }

    public function test_sharing_fills_gaps_but_never_overwrites_a_siblings_own_report(): void
    {
        $this->insertOfficeVisitReport();
        DB::table('job_reports')->insert([
            'job_schedule_id' => 52384,
            'technician_id' => 1,
            'job_type' => 'service_first',
            'pic_name' => 'Pak Toilet',
            'notes' => 'catatan sendiri',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shared = app(JobWebCompletionService::class)->shareVisitReportWithSiblings(
            JobSchedule::findOrFail(52378),
            JobSchedule::whereIn('id', [52378, 52381, 52384])->get(),
            1
        );

        $this->assertSame(2, $shared);
        $toilet = DB::table('job_reports')->where('job_schedule_id', 52384)->first();
        $this->assertSame('Pak Toilet', $toilet->pic_name, 'Existing PIC is not overwritten.');
        $this->assertSame('catatan sendiri', $toilet->notes);
        $this->assertSame('job-verifications/signature_52378.png', $toilet->signature_file, 'Missing TTD is filled in.');
        $this->assertSame(1, DB::table('job_reports')->where('job_schedule_id', 52381)->count());

        // Idempotent: a second run adds nothing.
        $this->assertSame(0, app(JobWebCompletionService::class)->shareVisitReportWithSiblings(
            JobSchedule::findOrFail(52378),
            JobSchedule::whereIn('id', [52381, 52384])->get(),
            1
        ));
        $this->assertSame(3, DB::table('job_reports')->count());
    }

    public function test_visit_report_is_not_borrowed_from_another_job_type_or_number(): void
    {
        $this->insertOfficeVisitReport();
        DB::table('job_schedules')->insert([
            ['id' => 60001, 'job_number' => 'MARS-CSR/26-12/0001', 'type' => 'remove', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 60002, 'job_number' => 'MARS-CSR/26-12/0002', 'type' => 'service_first', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $service = app(JobWebCompletionService::class);
        $this->assertNull($service->visitReportFor(JobSchedule::findOrFail(60001)));
        $this->assertNull($service->visitReportFor(JobSchedule::findOrFail(60002)));
        $this->assertSame(52378, (int) $service->visitReportFor(JobSchedule::findOrFail(52384))->job_schedule_id);
    }

    public function test_web_done_completes_every_rental_of_a_two_rental_room_with_its_own_row_and_photos(): void
    {
        DB::table('job_advice_rooms')->insert([
            ['id' => 801, 'job_advice_id' => 70, 'room_name' => 'Office', 'notes' => 'Catatan JA ruangan', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 802, 'job_advice_id' => 70, 'room_name' => 'Office', 'notes' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Generation shape: ONE row for the physical room, both rentals in the pivot. Still open:
        // the "Done Job" button / BA closes it (room Done from the web is covered by the
        // inheritance test below, since it completes the parent before the split).
        DB::table('job_schedule_rooms')->insert([
            'id' => 122402, 'job_schedule_id' => 52378, 'job_advice_room_id' => 801, 'room_name' => 'Office',
            'room_id' => 460, 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('job_schedule_room_rentals')->insert([
            ['job_schedule_room_id' => 122402, 'job_advice_room_id' => 801, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_room_id' => 122402, 'job_advice_room_id' => 802, 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('job_photos')->insert([
            ['job_schedule_id' => 52378, 'job_schedule_room_id' => 122402, 'photo_path' => 'job-verifications/before-office.jpg', 'photo_type' => 'Before Work', 'description' => 'Foto sebelum pekerjaan (web)', 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_id' => 52378, 'job_schedule_room_id' => 122402, 'photo_path' => 'job-verifications/after-office.jpg', 'photo_type' => 'After Work', 'description' => 'Foto sesudah pekerjaan (web)', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->completeScheduleRoomsFromWeb(52378);

        $rentalRow = JobScheduleRoom::where('job_schedule_id', 52378)->where('job_advice_room_id', 802)->first();
        $this->assertNotNull($rentalRow, 'The second rental gets its own row, as the APK makes it.');
        $this->assertSame(JobScheduleRoom::STATUS_COMPLETED, $rentalRow->status);
        $this->assertSame('web', $rentalRow->completion_source);
        $this->assertSame(460, (int) $rentalRow->room_id);
        $this->assertTrue(JobSchedule::findOrFail(52378)->areAllRoomsCompleted());

        $this->assertSame(
            ['After Work' => 'job-verifications/after-office.jpg', 'Before Work' => 'job-verifications/before-office.jpg'],
            DB::table('job_photos')->where('job_schedule_room_id', $rentalRow->id)->orderBy('photo_type')->pluck('photo_path', 'photo_type')->all(),
            'Photos are visible per rental.'
        );

        // Running it again (e.g. sibling cascade) neither duplicates rows nor photos.
        $this->completeScheduleRoomsFromWeb(52378);
        $this->assertSame(2, JobScheduleRoom::where('job_schedule_id', 52378)->count());
        $this->assertSame(4, DB::table('job_photos')->where('job_schedule_id', 52378)->count());
    }

    public function test_apk_opening_a_web_completed_two_rental_room_does_not_reopen_it(): void
    {
        DB::table('job_schedules')->where('id', 52378)->update(['status' => 'done_job']);
        DB::table('job_advice_rooms')->insert([
            ['id' => 801, 'job_advice_id' => 70, 'room_name' => 'Office', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 802, 'job_advice_id' => 70, 'room_name' => 'Office', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Done from the web before this fix: parent completed, no row for rental 802.
        DB::table('job_schedule_rooms')->insert([
            'id' => 122402, 'job_schedule_id' => 52378, 'job_advice_room_id' => 801, 'room_name' => 'Office',
            'room_id' => 460, 'status' => 'completed', 'completed_at' => now()->subDay(), 'completed_by' => 1,
            'completion_source' => 'web', 'completion_notes' => 'Completed via web Done Job', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('job_schedule_room_rentals')->insert([
            ['job_schedule_room_id' => 122402, 'job_advice_room_id' => 801, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()],
            ['job_schedule_room_id' => 122402, 'job_advice_room_id' => 802, 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // getJobRooms() runs ensureMobileRentalScheduleRoomsForJob() on every open.
        $method = new ReflectionMethod(JobController::class, 'ensureMobileRentalScheduleRoomsForJob');
        $method->setAccessible(true);
        $method->invoke(app(JobController::class), JobSchedule::findOrFail(52378));

        $rentalRow = JobScheduleRoom::where('job_schedule_id', 52378)->where('job_advice_room_id', 802)->first();
        $this->assertNotNull($rentalRow);
        $this->assertSame(JobScheduleRoom::STATUS_COMPLETED, $rentalRow->status, 'A done job must not grow a pending rental card.');
        $this->assertSame('web', $rentalRow->completion_source);
        $this->assertTrue(JobSchedule::findOrFail(52378)->areAllRoomsCompleted());
    }
}
