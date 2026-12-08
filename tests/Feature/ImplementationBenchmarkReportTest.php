<?php

namespace Tests\Feature;

use App\Exports\BusinessReportExport;
use App\Models\User;
use App\Reports\ImplementationApprovalReport;
use App\Reports\InvoiceApprovalReport;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use App\Reports\TechnicianBaReport;
use App\Reports\TechnicianScheduleReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WA Pak Hengky 6 Des 2026: 4 report sederhana sebagai benchmark harian implementasi, dihitung
 * sejak 29 Nov 2026 17:00 (report 1 & 4 memakai jam; report 2 & 3 memakai tanggal jadwal / BA).
 */
class ImplementationBenchmarkReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-06 10:00:00');

        $tables = [
            'users', 'user_access_levels', 'branches', 'quotations', 'contracts', 'job_advices', 'job_advice_rooms',
            'job_schedules', 'job_schedule_rooms', 'job_assign_schedules', 'job_schedule_room_assignments', 'teams',
            'team_members', 'buildings', 'invoices', 'invoice_activities',
        ];
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('data_restriction')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('user_access_levels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('access_type');
            $table->json('access_config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('marketing_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('date_approved')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->string('contract_status')->nullable();
            $table->unsignedBigInteger('quotation_id')->nullable();
            $table->unsignedBigInteger('marketing_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('date_approved')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->string('job_advice_number')->nullable();
            $table->string('reference_number')->nullable();
            $table->string('status')->nullable();
            $table->date('date_approval')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('quotation_id')->nullable();
            $table->unsignedBigInteger('request_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->integer('quantity')->nullable();
            $table->integer('qty_free')->nullable();
            $table->timestamps();
        });
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('job_advice_id')->nullable();
            $table->unsignedBigInteger('building_id')->nullable();
            $table->string('building_name')->nullable();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->date('schedule_date')->nullable();
            $table->date('ba_date')->nullable();
            $table->timestamp('catalyst_backfill_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_schedule_id');
            $table->unsignedBigInteger('job_advice_room_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('status')->default('pending');
            $table->string('completion_source', 10)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_schedule_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status')->default('assigned');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedule_room_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_schedule_id')->nullable();
            $table->unsignedBigInteger('job_schedule_room_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status')->default('assigned');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('team_name');
            $table->unsignedBigInteger('team_head_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('nama_gedung')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->string('contract_number')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->string('invoice_status')->nullable();
            $table->string('status')->nullable();
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('invoice_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->string('activity_type')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'DKI Jakarta', 'code' => 'JKT'],
            ['id' => 2, 'name' => 'Surabaya', 'code' => 'SBY'],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'data_restriction' => 'none', 'branch_id' => null],
            ['id' => 10, 'name' => 'Mira', 'data_restriction' => null, 'branch_id' => 2],
            ['id' => 11, 'name' => 'Yadi', 'data_restriction' => null, 'branch_id' => 1],
            ['id' => 20, 'name' => 'Budi', 'data_restriction' => null, 'branch_id' => 2],
            ['id' => 21, 'name' => 'Dicky', 'data_restriction' => null, 'branch_id' => 2],
            ['id' => 22, 'name' => 'Eko', 'data_restriction' => null, 'branch_id' => 2],
            ['id' => 23, 'name' => 'Supervisor', 'data_restriction' => null, 'branch_id' => 1],
            ['id' => 24, 'name' => 'Joko', 'data_restriction' => null, 'branch_id' => 1],
            ['id' => 30, 'name' => 'Finance Rina', 'data_restriction' => null, 'branch_id' => 1],
            ['id' => 31, 'name' => 'Finance Tono', 'data_restriction' => null, 'branch_id' => 1],
        ]);

        // Admin: Hirarki tanpa batas (data_restriction none, tanpa baris Hirarki Data).
        $this->actingAs(User::find(1));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function filters(object $report, array $query = []): ReportFilters
    {
        return ReportFilters::fromRequest(Request::create('/x', 'GET', $query), $report);
    }

    public function test_registry_lists_the_four_benchmark_reports_after_the_existing_ones(): void
    {
        $keys = array_map(fn ($report) => $report->key(), ReportRegistry::all());

        $this->assertSame(
            ['benchmark-approval-marketing', 'benchmark-jadwal-teknisi', 'benchmark-ba-teknisi', 'benchmark-approval-invoice'],
            array_slice($keys, -5, 4)
        );
        $this->assertSame('pipeline', end($keys), 'Report Pipeline (7 Des 2026) di urutan terakhir');
        $this->assertSame('reports.benchmark-ba-teknisi', ReportRegistry::find('benchmark-ba-teknisi')->permission());
    }

    public function test_default_ranges_start_at_29_nov_2026_17_00_and_time_filters_round_trip(): void
    {
        $approval = app(ImplementationApprovalReport::class);
        $filters = $this->filters($approval);

        $this->assertTrue($filters->withTime);
        $this->assertSame('2026-11-29 17:00:00', $filters->dateFrom->toDateTimeString());
        $this->assertSame('2026-12-06 10:00:59', $filters->dateTo->toDateTimeString());
        $this->assertSame('29/11/2026 17:00', $filters->displayValue($filters->dateFrom));

        $custom = $this->filters($approval, ['date_from' => '2026-12-01T08:30', 'date_to' => '2026-12-02']);
        $this->assertSame('2026-12-01 08:30:00', $custom->dateFrom->toDateTimeString());
        $this->assertSame('2026-12-02 23:59:59', $custom->dateTo->toDateTimeString(), 'Tanggal tanpa jam = sampai akhir hari');
        $this->assertSame(['date_from' => '2026-12-01T08:30', 'date_to' => '2026-12-02T23:59'], $custom->toQuery());

        $schedule = $this->filters(app(TechnicianScheduleReport::class));
        $this->assertFalse($schedule->withTime);
        $this->assertSame('2026-11-29 00:00:00', $schedule->dateFrom->toDateTimeString());
        $this->assertSame('2026-12-06 23:59:59', $schedule->dateTo->toDateTimeString());
        $this->assertSame('2026-11-29 00:00:00', $this->filters(app(TechnicianBaReport::class))->dateFrom->toDateTimeString());
        $this->assertSame('2026-11-29 17:00:00', $this->filters(app(InvoiceApprovalReport::class))->dateFrom->toDateTimeString());
    }

    public function test_report_1_counts_sq_ca_ja_approved_since_the_cutoff_per_branch_and_marketing(): void
    {
        DB::table('quotations')->insert([
            ['id' => 1, 'quotation_number' => 'SBY-SQ/26-11/0001', 'status' => 'approved', 'branch_id' => 2, 'marketing_id' => 10, 'date_approved' => '2026-11-29 17:00:00'],
            ['id' => 2, 'quotation_number' => 'SBY-SQ/26-11/0002', 'status' => 'contract', 'branch_id' => 2, 'marketing_id' => 10, 'date_approved' => '2026-12-01 09:00:00'],
            // Sebelum cutoff 17:00.
            ['id' => 3, 'quotation_number' => 'SBY-SQ/26-11/0003', 'status' => 'approved', 'branch_id' => 2, 'marketing_id' => 10, 'date_approved' => '2026-11-29 16:59:00'],
            // Tanggal approve diisi manual, tapi SQ masih draft.
            ['id' => 4, 'quotation_number' => 'SBY-SQ/26-12/0004', 'status' => 'draft', 'branch_id' => 2, 'marketing_id' => 10, 'date_approved' => '2026-12-02 09:00:00'],
            // Tanpa branch_id: cabang dari prefix nomor.
            ['id' => 5, 'quotation_number' => 'JKT-SQ/26-12/0001', 'status' => 'approved', 'branch_id' => null, 'marketing_id' => 11, 'date_approved' => '2026-12-03 10:00:00'],
            ['id' => 6, 'quotation_number' => 'JKT-SQ/26-12/0002', 'status' => 'approved', 'branch_id' => 1, 'marketing_id' => 11, 'date_approved' => null],
        ]);
        DB::table('contracts')->insert([
            ['id' => 1, 'contract_number' => 'SBY-CA/26-12/0001', 'contract_status' => 'active', 'quotation_id' => 2, 'marketing_id' => 10, 'date_approved' => '2026-12-01 10:00:00', 'approved_at' => null],
            // Hanya approved_at (Contract::approve), marketing kosong -> marketing SQ.
            ['id' => 2, 'contract_number' => 'JKT-CA/26-12/0001', 'contract_status' => 'running', 'quotation_id' => 5, 'marketing_id' => null, 'date_approved' => null, 'approved_at' => '2026-12-03 11:00:00'],
            ['id' => 3, 'contract_number' => 'JKT-CA/26-12/0002', 'contract_status' => 'cancelled', 'quotation_id' => 5, 'marketing_id' => 11, 'date_approved' => '2026-12-03 12:00:00', 'approved_at' => null],
            ['id' => 4, 'contract_number' => 'JKT-CA/26-12/0003', 'contract_status' => 'waiting_for_approval', 'quotation_id' => 5, 'marketing_id' => 11, 'date_approved' => null, 'approved_at' => null],
        ]);
        DB::table('job_advices')->insert([
            // Approve 29 Nov: jam dari jadwal pertama (18:00) -> masuk.
            ['id' => 1, 'job_advice_number' => 'SBY-JA/26-11/0001', 'status' => 'approved', 'date_approval' => '2026-11-29', 'contract_id' => 1, 'quotation_id' => null, 'request_by' => 10, 'updated_at' => '2026-11-29 18:00:00'],
            // Approve 29 Nov jam 16:30 -> sebelum cutoff.
            ['id' => 2, 'job_advice_number' => 'SBY-JA/26-11/0002', 'status' => 'approved', 'date_approval' => '2026-11-29', 'contract_id' => 1, 'quotation_id' => null, 'request_by' => 10, 'updated_at' => '2026-11-30 08:00:00'],
            // Migrasi Catalyst (dibuat approved saat Full Migration 29 Nov malam) -> tak dihitung.
            ['id' => 3, 'job_advice_number' => 'JA-CATALYST-SBY-CA/26-12/0001', 'status' => 'approved', 'date_approval' => '2026-11-29', 'contract_id' => 1, 'quotation_id' => null, 'request_by' => 10, 'updated_at' => '2026-11-29 21:40:00'],
            // JA dari SQ (tanpa kontrak), marketing SQ, cabang dari SQ.
            ['id' => 4, 'job_advice_number' => 'JKT-JA/26-12/0001', 'status' => 'approved', 'date_approval' => '2026-12-04', 'contract_id' => null, 'quotation_id' => 5, 'request_by' => 1, 'updated_at' => '2026-12-04 09:00:00'],
            ['id' => 5, 'job_advice_number' => 'JKT-JA/26-12/0002', 'status' => 'waiting_for_approval', 'date_approval' => null, 'contract_id' => 2, 'quotation_id' => null, 'request_by' => 11, 'updated_at' => '2026-12-04 09:00:00'],
            ['id' => 6, 'job_advice_number' => 'JKT-JA/26-12/0003', 'status' => 'cancelled', 'date_approval' => '2026-12-04', 'contract_id' => 2, 'quotation_id' => null, 'request_by' => 11, 'updated_at' => '2026-12-04 09:00:00'],
        ]);
        DB::table('job_schedules')->insert([
            ['id' => 1, 'job_advice_id' => 1, 'created_at' => '2026-11-29 18:00:00'],
            ['id' => 2, 'job_advice_id' => 2, 'created_at' => '2026-11-29 16:30:00'],
        ]);

        $rows = app(ImplementationApprovalReport::class)->rows($this->filters(app(ImplementationApprovalReport::class)));

        $this->assertSame([
            ['branch' => 'DKI Jakarta', 'marketing' => 'Yadi', 'sq' => 1, 'ca' => 1, 'ja' => 1],
            ['branch' => 'Surabaya', 'marketing' => 'Mira', 'sq' => 2, 'ca' => 1, 'ja' => 1],
        ], $rows->map(fn ($row) => array_diff_key($row, ['_branch_id' => true]))->all());

        // Filter branch + rentang jam lain.
        $surabaya = app(ImplementationApprovalReport::class)->rows($this->filters(app(ImplementationApprovalReport::class), [
            'date_from' => '2026-11-29T16:00', 'date_to' => '2026-11-29T23:59', 'branch_id' => '2',
        ]));
        $this->assertSame([['branch' => 'Surabaya', 'marketing' => 'Mira', 'sq' => 2, 'ca' => 0, 'ja' => 2]],
            $surabaya->map(fn ($row) => array_diff_key($row, ['_branch_id' => true]))->all());
    }

    private function seedJobs(): void
    {
        DB::table('teams')->insert([
            ['id' => 1, 'team_name' => 'Tim SBY', 'team_head_id' => 23],
            ['id' => 2, 'team_name' => 'Tim JKT', 'team_head_id' => 23],
            ['id' => 3, 'team_name' => 'Tim Kosong', 'team_head_id' => 23],
        ]);
        DB::table('team_members')->insert([
            ['team_id' => 1, 'user_id' => 20, 'is_active' => true],
            ['team_id' => 1, 'user_id' => 21, 'is_active' => true],
            ['team_id' => 1, 'user_id' => 22, 'is_active' => false],
            ['team_id' => 2, 'user_id' => 24, 'is_active' => true],
        ]);
        DB::table('buildings')->insert(['id' => 1, 'nama_gedung' => 'Hotel Melton', 'name' => 'HOTEL MELTON']);
        DB::table('job_advice_rooms')->insert([
            ['id' => 1, 'quantity' => 2, 'qty_free' => 0],
            ['id' => 2, 'quantity' => 1, 'qty_free' => 1],
            ['id' => 3, 'quantity' => 0, 'qty_free' => 0],
            ['id' => 4, 'quantity' => 1, 'qty_free' => 0],
        ]);

        DB::table('job_schedules')->insert([
            // Job 2 ruangan (2 job saudara), tim lewat job_assign_schedules; BA keduanya 1 Des.
            ['id' => 1, 'job_number' => 'SBY-IR/26-11/0001', 'status' => 'done_job', 'building_id' => 1, 'building_name' => null, 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-11-30', 'ba_date' => '2026-12-01', 'catalyst_backfill_at' => null],
            ['id' => 2, 'job_number' => 'SBY-IR/26-11/0001', 'status' => 'done_job', 'building_id' => 1, 'building_name' => null, 'room_id' => 101, 'room_name' => 'VIP', 'schedule_date' => '2026-11-30', 'ba_date' => '2026-12-01', 'catalyst_backfill_at' => null],
            // Tim per ruangan (lewat job_schedule_room_id); baru 1 dari 2 ruangan ber-BA.
            ['id' => 3, 'job_number' => 'JKT-CSR/26-12/0001', 'status' => 'teknisi_sedang_pengerjaan', 'building_id' => null, 'building_name' => 'WIKA', 'room_id' => 200, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-02', 'ba_date' => '2026-12-02', 'catalyst_backfill_at' => null],
            ['id' => 4, 'job_number' => 'JKT-CSR/26-12/0001', 'status' => 'teknisi_sedang_pengerjaan', 'building_id' => null, 'building_name' => 'WIKA', 'room_id' => 201, 'room_name' => 'Toilet', 'schedule_date' => '2026-12-02', 'ba_date' => null, 'catalyst_backfill_at' => null],
            // Remove di-Done dari web tanpa tim.
            ['id' => 5, 'job_number' => 'SBY-RV/26-12/0001', 'status' => 'done_job', 'building_id' => null, 'building_name' => 'Hotel Melton', 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-05', 'ba_date' => '2026-12-05', 'catalyst_backfill_at' => null],
            // Riwayat Catalyst, dibatalkan, belum bernomor, sebelum range: tidak ikut.
            ['id' => 6, 'job_number' => 'SBY-CSR/26-12/0009', 'status' => 'done_job', 'building_id' => null, 'building_name' => 'X', 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-01', 'ba_date' => '2026-12-01', 'catalyst_backfill_at' => '2026-11-30 01:00:00'],
            ['id' => 7, 'job_number' => 'SBY-CSR/26-12/0010', 'status' => 'cancelled', 'building_id' => null, 'building_name' => 'X', 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-01', 'ba_date' => null, 'catalyst_backfill_at' => null],
            ['id' => 8, 'job_number' => null, 'status' => 'new_job', 'building_id' => null, 'building_name' => 'X', 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-01', 'ba_date' => null, 'catalyst_backfill_at' => null],
            ['id' => 9, 'job_number' => 'SBY-CSR/26-11/0001', 'status' => 'done_job', 'building_id' => null, 'building_name' => 'X', 'room_id' => 100, 'room_name' => 'Lobby', 'schedule_date' => '2026-11-28', 'ba_date' => '2026-11-28', 'catalyst_backfill_at' => null],
            // Tim tanpa anggota aktif -> kepala tim.
            ['id' => 10, 'job_number' => 'JKT-IR/26-12/0002', 'status' => 'assign_material', 'building_id' => null, 'building_name' => 'Garena', 'room_id' => 300, 'room_name' => 'Lobby', 'schedule_date' => '2026-12-06', 'ba_date' => null, 'catalyst_backfill_at' => null],
        ]);
        DB::table('job_schedule_rooms')->insert([
            ['id' => 1, 'job_schedule_id' => 1, 'job_advice_room_id' => 1, 'room_id' => 100, 'room_name' => 'Lobby', 'status' => 'completed'],
            ['id' => 2, 'job_schedule_id' => 1, 'job_advice_room_id' => 2, 'room_id' => 100, 'room_name' => 'Lobby', 'status' => 'completed'],
            ['id' => 3, 'job_schedule_id' => 2, 'job_advice_room_id' => 3, 'room_id' => 101, 'room_name' => 'VIP', 'status' => 'completed'],
            ['id' => 4, 'job_schedule_id' => 2, 'job_advice_room_id' => 4, 'room_id' => 101, 'room_name' => 'VIP', 'status' => 'cancelled'],
            ['id' => 5, 'job_schedule_id' => 3, 'job_advice_room_id' => 4, 'room_id' => 200, 'room_name' => 'Lobby', 'status' => 'completed'],
            ['id' => 6, 'job_schedule_id' => 4, 'job_advice_room_id' => null, 'room_id' => 201, 'room_name' => 'Toilet', 'status' => 'pending'],
            ['id' => 7, 'job_schedule_id' => 5, 'job_advice_room_id' => 1, 'room_id' => 100, 'room_name' => 'Lobby', 'status' => 'completed'],
        ]);
        DB::table('job_assign_schedules')->insert([
            ['job_schedule_id' => 1, 'team_id' => 1, 'status' => 'assigned'],
            ['job_schedule_id' => 2, 'team_id' => 1, 'status' => 'assigned'],
            ['job_schedule_id' => 1, 'team_id' => 2, 'status' => 'cancelled'],
            ['job_schedule_id' => 3, 'team_id' => null, 'status' => 'assigned'],
            ['job_schedule_id' => 6, 'team_id' => 1, 'status' => 'assigned'],
            ['job_schedule_id' => 7, 'team_id' => 1, 'status' => 'assigned'],
            ['job_schedule_id' => 9, 'team_id' => 1, 'status' => 'assigned'],
            ['job_schedule_id' => 10, 'team_id' => 3, 'status' => 'assigned'],
        ]);
        DB::table('job_schedule_room_assignments')->insert([
            ['job_schedule_id' => null, 'job_schedule_room_id' => 5, 'team_id' => 2, 'status' => 'assigned'],
        ]);
    }

    public function test_report_2_lists_each_technician_job_with_rooms_rentals_and_ba_date(): void
    {
        $this->seedJobs();
        $report = app(TechnicianScheduleReport::class);

        $rows = $report->rows($this->filters($report))
            ->map(fn ($row) => array_diff_key($row, ['_branch_id' => true]))
            ->all();

        $this->assertSame([
            ['branch' => 'DKI Jakarta', 'technician' => 'Joko', 'schedule_date' => '02/12/2026', 'job_number' => 'JKT-CSR/26-12/0001', 'building' => 'WIKA', 'rooms' => 2, 'rentals' => 2, 'ba_date' => '-'],
            ['branch' => 'DKI Jakarta', 'technician' => 'Supervisor', 'schedule_date' => '06/12/2026', 'job_number' => 'JKT-IR/26-12/0002', 'building' => 'Garena', 'rooms' => 1, 'rentals' => 0, 'ba_date' => '-'],
            ['branch' => 'Surabaya', 'technician' => '(Tanpa tim)', 'schedule_date' => '05/12/2026', 'job_number' => 'SBY-RV/26-12/0001', 'building' => 'Hotel Melton', 'rooms' => 1, 'rentals' => 2, 'ba_date' => '05/12/2026'],
            ['branch' => 'Surabaya', 'technician' => 'Budi', 'schedule_date' => '30/11/2026', 'job_number' => 'SBY-IR/26-11/0001', 'building' => 'Hotel Melton', 'rooms' => 2, 'rentals' => 5, 'ba_date' => '01/12/2026'],
            ['branch' => 'Surabaya', 'technician' => 'Dicky', 'schedule_date' => '30/11/2026', 'job_number' => 'SBY-IR/26-11/0001', 'building' => 'Hotel Melton', 'rooms' => 2, 'rentals' => 5, 'ba_date' => '01/12/2026'],
        ], $rows);
    }

    public function test_report_3_counts_fully_ba_jobs_per_technician_by_ba_date(): void
    {
        $this->seedJobs();
        $report = app(TechnicianBaReport::class);

        $rows = $report->rows($this->filters($report))->map(fn ($row) => array_diff_key($row, ['_branch_id' => true]))->all();
        $this->assertSame([
            ['branch' => 'Surabaya', 'technician' => '(Tanpa tim)', 'total_ba' => 1],
            ['branch' => 'Surabaya', 'technician' => 'Budi', 'total_ba' => 1],
            ['branch' => 'Surabaya', 'technician' => 'Dicky', 'total_ba' => 1],
        ], $rows, 'Job JKT baru 1 dari 2 ruangan ber-BA; job Catalyst/sebelum range tidak dihitung');

        $wide = $report->rows($this->filters($report, ['date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'branch_id' => '2']));
        $this->assertSame(['(Tanpa tim)' => 1, 'Budi' => 2, 'Dicky' => 2], $wide->pluck('total_ba', 'technician')->all());
    }

    public function test_report_3_skips_jobs_done_only_from_the_web(): void
    {
        $this->seedJobs();
        // Job SBY-IR: satu ruangan via APK, satu via web -> tetap dihitung. Job SBY-RV: hanya web -> tidak.
        DB::table('job_schedule_rooms')->whereIn('id', [1, 2])->update(['completion_source' => 'app']);
        DB::table('job_schedule_rooms')->whereIn('id', [3, 7])->update(['completion_source' => 'web']);
        $report = app(TechnicianBaReport::class);

        $this->assertSame(['Budi' => 1, 'Dicky' => 1], $report->rows($this->filters($report))->pluck('total_ba', 'technician')->all());

        $schedule = app(TechnicianScheduleReport::class)->rows($this->filters(app(TechnicianScheduleReport::class)));
        $this->assertContains('SBY-RV/26-12/0001', $schedule->pluck('job_number')->all(), 'Benchmark 2 (jadwal) tidak berubah');
    }

    public function test_report_2_and_3_follow_branch_hierarchy_for_restricted_users(): void
    {
        $this->seedJobs();
        DB::table('user_access_levels')->insert([
            'user_id' => 11, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [1]]), 'is_active' => true,
        ]);
        $this->actingAs(User::find(11));

        $report = app(TechnicianScheduleReport::class);
        $this->assertSame(['DKI Jakarta'], $report->rows($this->filters($report))->pluck('branch')->unique()->values()->all());

        // Teknisi tanpa Hirarki Data melihat job dirinya sendiri saja.
        $this->actingAs(User::find(20));
        $this->assertSame(['SBY-IR/26-11/0001'], $report->rows($this->filters($report))->pluck('job_number')->all());
    }

    public function test_report_4_counts_approved_invoices_per_approver(): void
    {
        DB::table('invoices')->insert([
            ['id' => 1, 'invoice_number' => 'JKT-INV/26-11/0001', 'invoice_status' => 'approved', 'status' => 'draft', 'grand_total' => 1110000],
            ['id' => 2, 'invoice_number' => 'JKT-INV/26-12/0002', 'invoice_status' => 'paid', 'status' => 'paid', 'grand_total' => 500000],
            ['id' => 3, 'invoice_number' => 'SBY-INV/26-12/0001', 'invoice_status' => 'approved', 'status' => 'draft', 'grand_total' => 2000000],
            ['id' => 4, 'invoice_number' => 'SBY-INV/26-12/0002', 'invoice_status' => 'cancelled', 'status' => 'cancelled', 'grand_total' => 9000000],
            ['id' => 5, 'invoice_number' => 'SBY-INV/26-11/0003', 'invoice_status' => 'approved', 'status' => 'draft', 'grand_total' => 7000000],
        ]);
        DB::table('invoice_activities')->insert([
            ['invoice_id' => 1, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 30, 'created_at' => '2026-11-30 09:00:00'],
            ['invoice_id' => 2, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 30, 'created_at' => '2026-12-01 09:00:00'],
            // Dikembalikan ke draft lalu di-approve lagi oleh user lain: dihitung sekali untuk approval terakhir.
            ['invoice_id' => 3, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 30, 'created_at' => '2026-12-01 10:00:00'],
            ['invoice_id' => 3, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 31, 'created_at' => '2026-12-02 10:00:00'],
            ['invoice_id' => 4, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 31, 'created_at' => '2026-12-02 11:00:00'],
            ['invoice_id' => 5, 'activity_type' => 'updated', 'notes' => 'Invoice approved', 'created_by' => 31, 'created_at' => '2026-11-29 16:00:00'],
            ['invoice_id' => 1, 'activity_type' => 'updated', 'notes' => 'Delivery information updated', 'created_by' => 31, 'created_at' => '2026-12-01 09:00:00'],
        ]);

        $report = app(InvoiceApprovalReport::class);
        $this->assertSame([
            ['approved_by' => 'Finance Rina', 'total_invoice' => 2, 'total_value' => '1.610.000'],
            ['approved_by' => 'Finance Tono', 'total_invoice' => 1, 'total_value' => '2.000.000'],
        ], $report->rows($this->filters($report))->all());

        $this->assertSame([['approved_by' => 'Finance Tono', 'total_invoice' => 1, 'total_value' => '2.000.000']],
            $report->rows($this->filters($report, ['branch_id' => '2']))->all());
    }

    public function test_excel_export_writes_the_generated_time_above_the_table(): void
    {
        $export = new BusinessReportExport(['Cabang', 'Total'], [['Surabaya', 0]], [['Judul'], ['Digenerate: 06/12/2026 10:00']]);

        $this->assertSame([['Judul'], ['Digenerate: 06/12/2026 10:00'], [''], ['Cabang', 'Total'], ['Surabaya', 0]], $export->array());
        $this->assertSame(4, $export->headerRow());
        $this->assertSame(1, (new BusinessReportExport(['A'], []))->headerRow());
    }

    public function test_contract_approval_date_is_mass_assignable_so_approve_contract_keeps_it(): void
    {
        // Prod 7 Des 2026: approveContract() menyimpan approved_by tapi date_approved hilang
        // karena kolomnya tak fillable, sehingga CA tak pernah masuk Benchmark 1.
        $this->assertContains('date_approved', (new \App\Models\Contract)->getFillable());
    }

    public function test_backfill_command_fills_missing_contract_approval_date_from_the_log(): void
    {
        DB::table('contracts')->insert([
            ['id' => 501, 'contract_number' => 'MARS-CA/26-11/0001', 'contract_status' => 'active', 'date_approved' => null, 'updated_at' => '2026-12-04 18:48:18'],
            ['id' => 502, 'contract_number' => 'MARS-CA/26-12/0001', 'contract_status' => 'active', 'date_approved' => '2026-12-02 10:00:00', 'updated_at' => null],
        ]);
        $log = tempnam(sys_get_temp_dir(), 'log');
        file_put_contents($log, implode("\n", [
            '[2026-11-30 18:10:00] production.INFO: Contract MARS-CA/26-11/0001 approved by user 28 {"created_on_wall_csr_count":0} ',
            '[2026-11-30 19:00:18] production.INFO: Contract MARS-CA/26-11/0001 approved by user 28 {"created_on_wall_csr_count":0} ',
            '[2026-12-02 17:32:11] production.INFO: Contract MARS-CA/26-12/0001 approved by user 28 {"created_on_wall_csr_count":0} ',
            '[2026-12-02 17:40:00] production.INFO: Something else approved by user 3',
        ]));

        $this->artisan('contracts:backfill-date-approved-from-log', ['--log' => [$log]])->assertSuccessful();
        $this->assertNull(DB::table('contracts')->where('id', 501)->value('date_approved'));

        $this->artisan('contracts:backfill-date-approved-from-log', ['--log' => [$log], '--apply' => true])->assertSuccessful();
        // Approval terakhir yang dipakai; yang sudah punya tanggal dan updated_at tidak disentuh.
        $this->assertSame('2026-11-30 19:00:18', DB::table('contracts')->where('id', 501)->value('date_approved'));
        $this->assertSame('2026-12-04 18:48:18', DB::table('contracts')->where('id', 501)->value('updated_at'));
        $this->assertSame('2026-12-02 10:00:00', DB::table('contracts')->where('id', 502)->value('date_approved'));
        @unlink($log);
    }
}
