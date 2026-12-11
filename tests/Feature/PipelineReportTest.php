<?php

namespace Tests\Feature;

use App\Http\Controllers\Reports\BusinessReportController;
use App\Models\User;
use App\Reports\PipelineReport;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Report Pipeline (tim 4 Des 2026 poin 5, format Pak Hengky 7 Des 2026): kunjungan dikelompokkan
 * per customer; kolom Marketing, Visit Date, FollUp Date, Created At, Agenda, Dokumen, Kompetitor,
 * Catatan Kompetitor, Catatan; filter Visit Date, FollUp Date, Branch, Marketing, Cari.
 */
class PipelineReportTest extends TestCase
{
    private const TABLES = [
        'users', 'user_access_levels', 'branches', 'customers', 'buildings', 'option_details',
        'marketing_pipelines', 'quotations', 'contracts', 'surveys', 'job_advices',
        'roles', 'user_roles', 'permissions', 'user_permission', 'role_permissions', 'warehouses', 'warehouse_admins',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 16:00:00');

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('data_restriction')->nullable();
            $t->boolean('multi_login')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_access_levels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('access_type');
            $t->json('access_config')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['customers', 'option_details'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->string('option_name')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->string('nama_gedung')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('marketing_pipelines', function (Blueprint $t) {
            $t->id();
            $t->dateTime('visit_date')->nullable();
            $t->dateTime('follow_up_date')->nullable();
            $t->string('company_name')->nullable();
            $t->text('visit_result')->nullable();
            foreach (['agenda_list', 'contract_list', 'quotation_list', 'survey_list', 'job_advice_list'] as $column) {
                $t->json($column)->nullable();
            }
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('competitor_option_id')->nullable();
            $t->text('competitor_remark')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['quotations' => 'quotation_number', 'contracts' => 'contract_number', 'surveys' => 'survey_number', 'job_advices' => 'job_advice_number'] as $table => $column) {
            Schema::create($table, function (Blueprint $t) use ($column) {
                $t->id();
                $t->string($column)->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }

        foreach (['roles', 'permissions'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        foreach (['user_roles' => ['user_id', 'role_id'], 'user_permission' => ['user_id', 'permission_id'],
            'role_permissions' => ['role_id', 'permission_id'], 'warehouse_admins' => ['user_id', 'warehouse_id']] as $table => $columns) {
            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $column) {
                    $t->unsignedBigInteger($column)->nullable();
                }
                $t->timestamps();
            });
        }
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('manager')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin']);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);

        DB::table('branches')->insert([['id' => 23, 'name' => 'Jakarta', 'code' => 'ADS'], ['id' => 40, 'name' => 'SURABAYA', 'code' => 'SBY']]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'branch_id' => 23, 'data_restriction' => 'none'],
            ['id' => 812, 'name' => 'Hengky', 'branch_id' => 23, 'data_restriction' => null],
            ['id' => 595, 'name' => 'Cindy', 'branch_id' => 40, 'data_restriction' => null],
        ]);
        DB::table('customers')->insert([['id' => 14840, 'name' => 'CV Karya Sepatu Mandiri'], ['id' => 15569, 'name' => 'Bank Syariah Indonesia']]);
        DB::table('option_details')->insert(['id' => 5, 'option_name' => 'Ecocare']);
        DB::table('quotations')->insert(['id' => 1234, 'quotation_number' => 'ADS-SQ/26-11/1234']);
        DB::table('contracts')->insert(['id' => 7695, 'contract_number' => 'ADS-AG/26-10/7695']);

        DB::table('buildings')->insert(['id' => 77, 'nama_gedung' => 'Gedung Karya Sepatu']);
        $visit = [
            'building_id' => 77, 'customer_id' => 14840, 'company_name' => 'CV KARYA SEPATU MANDIRI', 'created_by' => 812,
            'agenda_list' => json_encode(['Meeting', 'Antar sample Aroma', 'Nobar']),
            'quotation_list' => json_encode(['1234']), 'contract_list' => json_encode([7695]),
            'competitor_option_id' => 5, 'competitor_remark' => 'Kompetitor scenting', 'notes' => 'Follow up minggu depan',
            'created_at' => '2026-12-01 20:00:00',
        ];
        DB::table('marketing_pipelines')->insert([
            ['id' => 1, 'visit_date' => '2026-12-01 19:30:00', 'follow_up_date' => '2026-12-08 10:00:00'] + $visit,
            ['id' => 2, 'visit_date' => '2026-12-03 00:00:00', 'follow_up_date' => null] + $visit,
            ['id' => 3, 'visit_date' => '2026-12-05 09:00:00', 'follow_up_date' => null, 'building_id' => null, 'customer_id' => 15569, 'company_name' => 'Bank Syariah',
                'created_by' => 595, 'agenda_list' => json_encode(['Ttd FOC']), 'quotation_list' => null, 'contract_list' => null,
                'competitor_option_id' => null, 'competitor_remark' => null, 'notes' => null, 'created_at' => '2026-12-05 10:00:00'],
            ['id' => 4, 'visit_date' => '2026-09-01 09:00:00', 'follow_up_date' => null] + $visit, // di luar range default
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function rows(array $query = [], int $userId = 1): array
    {
        $this->actingAs(User::find($userId));
        $report = app(PipelineReport::class);

        return $report->rows(ReportFilters::fromRequest(Request::create('/', 'GET', $query), $report))->all();
    }

    public function test_registered_with_its_own_permission(): void
    {
        $this->assertSame('reports.pipeline', ReportRegistry::find('pipeline')->permission());
        $this->assertSame('building', app(PipelineReport::class)->groupColumn());
    }

    public function test_rows_follow_the_requested_format(): void
    {
        $rows = $this->rows();

        $this->assertCount(3, $rows, 'Kunjungan September di luar range default');
        $this->assertSame([
            'building' => 'Bank Syariah Indonesia',
            'marketing' => 'Cindy',
            'visit_date' => '05 Des 2026 - 09:00',
            'follow_up_date' => '-',
            'created_at' => '05 Des 2026 - 10:00',
            'agenda' => 'Ttd FOC',
            'documents' => '-',
            'competitor' => '-',
            'competitor_remark' => '-',
            'notes' => '-',
        ], $rows[0], 'Diurut per gedung; tanpa gedung pakai nama customer');
        $this->assertSame([
            'building' => 'Gedung Karya Sepatu',
            'marketing' => 'Hengky',
            'visit_date' => '01 Des 2026 - 19:30',
            'follow_up_date' => '08 Des 2026 - 10:00',
            'created_at' => '01 Des 2026 - 20:00',
            'agenda' => "Meeting\nAntar sample Aroma\nNobar",
            'documents' => "ADS-SQ/26-11/1234\nADS-AG/26-10/7695",
            'competitor' => 'Ecocare',
            'competitor_remark' => 'Kompetitor scenting',
            'notes' => 'Follow up minggu depan',
        ], $rows[1]);
        $this->assertSame('03 Des 2026', $rows[2]['visit_date'], 'Visit date tanpa jam: jam tidak ditulis');
    }

    public function test_follow_up_marketing_and_branch_filters(): void
    {
        $this->assertSame(['08 Des 2026 - 10:00'], array_column($this->rows(['follow_up_from' => '2026-12-08', 'follow_up_to' => '2026-12-08']), 'follow_up_date'));
        $this->assertSame(['Cindy'], array_column($this->rows(['marketing_id' => '595']), 'marketing'));
        $this->assertSame(['Cindy'], array_column($this->rows(['branch_id' => '40']), 'marketing'), 'Branch = cabang marketing bila gedung tanpa cabang');
        $this->assertSame(['595' => 'Cindy', '812' => 'Hengky'], app(PipelineReport::class)->extraFilters()['marketing_id']['options']);
    }

    public function test_restricted_user_sees_only_pipelines_allowed_by_hierarchy(): void
    {
        $this->assertSame(['Hengky', 'Hengky'], array_column($this->rows([], 812), 'marketing'));
    }

    public function test_pdf_renders_customer_group_rows_and_multiline_cells(): void
    {
        $this->actingAs(User::find(1));
        $report = app(PipelineReport::class);
        $filters = ReportFilters::fromRequest(Request::create('/', 'GET'), $report);

        $html = view('reports.business.pdf', [
            'report' => $report, 'filters' => $filters, 'rows' => $report->rows($filters),
            'branchName' => null, 'generatedAt' => now(),
        ])->render();

        $this->assertSame(2, substr_count($html, '<tr class="grp">'), 'Satu baris grup per customer');
        $this->assertStringContainsString('<td colspan="10">Gedung Karya Sepatu</td>', $html);
        $this->assertStringNotContainsString('<th class="">Building</th>', $html);
        $this->assertStringContainsString("Meeting\nAntar sample Aroma\nNobar", $html);

        $response = app(BusinessReportController::class)->export(Request::create('/', 'GET'), 'pipeline', 'pdf');
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_excel_puts_the_customer_on_its_own_row_in_column_a(): void
    {
        Excel::fake();
        $this->actingAs(User::find(1));

        app(BusinessReportController::class)->export(Request::create('/', 'GET', ['marketing_id' => '812']), 'pipeline', 'xlsx');

        Excel::assertDownloaded('pipeline_20261107-20270106.xlsx', function ($export) {
            $array = $export->array();
            $header = $export->headerRow() - 1;

            $this->assertSame(['', 'Marketing', 'Visit Date', 'FollUp Date', 'Created At', 'Agenda', 'Dokumen', 'Kompetitor', 'Catatan Kompetitor', 'Catatan'], $array[$header]);
            $this->assertSame(['Gedung Karya Sepatu'], $array[$header + 1]);
            $this->assertSame(['', 'Hengky', '01 Des 2026 - 19:30'], array_slice($array[$header + 2], 0, 3));
            $this->assertSame('', $array[$header + 3][0]);
            $this->assertCount($header + 4, $array, 'Satu baris grup + dua kunjungan');
            $this->assertContains(['Filter: Marketing: Hengky'], $array);

            return true;
        });
    }
}
