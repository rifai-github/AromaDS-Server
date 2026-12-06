<?php

namespace Tests\Feature;

use App\Models\JobSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Item 12 (Des 2026): filter kolom Status di list Job Schedule kini dropdown yang mengirim kode
 * status. Dulu teks bebas + tebakan LIKE, sehingga "Material Assign" ikut mencocokkan
 * assign_team dan barang_*.
 */
class JobScheduleStatusColumnFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $statuses = [
            'scheduled', 'new_job', 'assign_team', 'assign_material', 'barang_dipersiapkan',
            'barang_siap_diambil', 'barang_diambil', 'done_job', 'completed', 'undone',
        ];
        foreach ($statuses as $i => $status) {
            DB::table('job_schedules')->insert([
                'job_number' => 'JOB-'.($i + 1),
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('job_schedules');

        parent::tearDown();
    }

    public function test_status_text_uses_shared_label_map(): void
    {
        $this->assertSame('Material Assign', (new JobSchedule(['status' => 'assign_material']))->status_text);
        $this->assertSame('New Job', JobSchedule::statusLabel('scheduled'));
        $this->assertSame('Undone', JobSchedule::statusLabel('undone'));
        // Kode tak dikenal tetap pakai fallback lama.
        $this->assertSame('Something odd', JobSchedule::statusLabel('something_odd'));
    }

    public function test_filter_options_list_each_label_once(): void
    {
        $options = JobSchedule::statusFilterOptions();

        $this->assertSame('Material Assign', $options['assign_material']);
        $this->assertSame('New Job', $options['scheduled']);
        $this->assertArrayNotHasKey('new_job', $options, 'Label yang sama tidak boleh muncul dua kali.');
        $this->assertArrayNotHasKey('completed', $options);
        $this->assertSame(count(array_unique(JobSchedule::STATUS_LABELS)), count($options));
    }

    public function test_known_code_matches_exactly(): void
    {
        $this->assertSame(['assign_material'], $this->filteredStatuses('assign_material'));
        $this->assertSame(['assign_team'], $this->filteredStatuses('assign_team'));
        $this->assertSame(['barang_diambil'], $this->filteredStatuses('barang_diambil'));
    }

    public function test_code_sharing_a_label_matches_all_codes_with_that_label(): void
    {
        $this->assertSame(['new_job', 'scheduled'], $this->filteredStatuses('scheduled'));
        $this->assertSame(['completed', 'done_job'], $this->filteredStatuses('done_job'));
    }

    public function test_exact_label_text_no_longer_matches_other_statuses(): void
    {
        // Dulu "Material Assign" ikut mencocokkan assign_team dan semua barang_*.
        $this->assertSame(['assign_material'], $this->filteredStatuses('Material Assign'));
        $this->assertSame(['assign_material'], $this->filteredStatuses('material assign'));
    }

    public function test_free_text_keeps_legacy_like_fallback(): void
    {
        $this->assertSame(
            ['assign_material', 'barang_diambil', 'barang_dipersiapkan', 'barang_siap_diambil'],
            $this->filteredStatuses('material')
        );
        $this->assertSame(['completed', 'done_job', 'undone'], $this->filteredStatuses('done'));
    }

    private function filteredStatuses(string $value): array
    {
        return JobSchedule::query()
            ->statusColumnFilter($value)
            ->pluck('status')
            ->sort()
            ->values()
            ->all();
    }
}
