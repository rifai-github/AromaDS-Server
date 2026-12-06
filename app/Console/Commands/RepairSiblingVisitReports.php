<?php

namespace App\Console\Commands;

use App\Models\JobReport;
use App\Models\JobSchedule;
use App\Services\Operational\JobWebCompletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Catatan tim 6 Des 2026 #21 (MARS-CSR/26-12/0001): job saudara (nomor job + tipe sama) yang ikut
 * ditutup bersama dulu selesai TANPA laporan kunjungan (nama/foto PIC, tanda tangan). Sejak
 * be0f0c73 laporan itu otomatis disalin saat job ditutup; command ini menyalinnya untuk job lama.
 * Isian yang sudah ada tidak ditimpa. Default hanya laporan; --apply untuk menyimpan.
 */
class RepairSiblingVisitReports extends Command
{
    protected $signature = 'job-schedules:repair-sibling-visit-reports
        {job_number? : Nomor job, mis. MARS-CSR/26-12/0001 (kosong = semua job selesai)}
        {--apply : Simpan perubahan (default hanya laporan)}';

    protected $description = 'Salin laporan kunjungan (PIC, TTD, foto PIC) ke job saudara yang selesai tanpa laporan';

    private const DONE_STATUSES = ['done_job', 'completed'];

    public function handle(JobWebCompletionService $service): int
    {
        $jobNumber = $this->argument('job_number');

        $query = JobSchedule::query()
            ->whereIn('status', self::DONE_STATUSES)
            ->whereNotNull('job_number')
            ->where('job_number', '!=', '')
            ->when($jobNumber, fn ($q) => $q->where('job_number', $jobNumber))
            ->orderBy('id');

        if ($jobNumber && ! (clone $query)->exists()) {
            $this->error("Tidak ada job selesai dengan nomor {$jobNumber}.");

            return self::FAILURE;
        }

        $rows = [];
        $targets = [];

        $query->with('room')->chunkById(500, function ($jobs) use ($service, &$rows, &$targets) {
            foreach ($jobs as $job) {
                $own = JobReport::where('job_schedule_id', $job->id)->first();
                if ($own && (filled($own->pic_name) || filled($own->signature_file) || filled($own->signature_data) || filled($own->photo_pic))) {
                    continue;
                }

                $source = $service->visitReportFor($job);
                if (! $source) {
                    continue;
                }

                $sourceJob = JobSchedule::with('room')->find($source->job_schedule_id);
                $rows[] = [
                    $job->job_number,
                    $job->id,
                    $job->room?->room_name ?? '-',
                    $own ? 'Ada, tanpa PIC/TTD' : 'Tidak ada',
                    $source->job_schedule_id.' ('.($sourceJob?->room?->room_name ?? '-').')',
                    $source->pic_name ?: '-',
                ];
                $targets[] = [$sourceJob ?? $job, $job];
            }
        });

        if (! $rows) {
            $this->info('Tidak ada job selesai yang kehilangan laporan kunjungan. Tidak ada yang diubah.');

            return self::SUCCESS;
        }

        $this->table(['Nomor Job', 'Job ID', 'Ruangan', 'Laporan Sekarang', 'Disalin Dari (Job ID)', 'PIC'], $rows);

        if (! $this->option('apply')) {
            $this->warn(count($rows).' job akan diisi laporan kunjungan. Jalankan ulang dengan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        $shared = DB::transaction(function () use ($service, $targets) {
            $count = 0;
            foreach ($targets as [$sourceJob, $job]) {
                $count += $service->shareVisitReportWithSiblings($sourceJob, [$job], null);
            }

            return $count;
        });

        $this->info("{$shared} job sudah diisi laporan kunjungan.");

        return self::SUCCESS;
    }
}
