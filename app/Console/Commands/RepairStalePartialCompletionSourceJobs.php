<?php

namespace App\Console\Commands;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\Contract;
use App\Models\JobReport;
use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Services\Finance\InvoiceGenerationService;
use Illuminate\Console\Command;

class RepairStalePartialCompletionSourceJobs extends Command
{
    protected $signature = 'jobs:repair-stale-partial-source {contractNumber? : Limit to a single contract number} {--apply : Persist the repair}';

    protected $description = 'Tutup job yang semua ruangannya sudah selesai/pindah lewat "Tidak bisa menyelesaikan semua pekerjaan" tapi statusnya masih menggantung, lalu cek invoice kontraknya.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $candidates = JobSchedule::with('jobScheduleRooms')
            ->whereIn('status', JobSchedule::PARTIAL_SOURCE_STATUSES)
            ->when($this->argument('contractNumber'), fn ($query, $number) => $query->where('contract_number', $number))
            ->whereHas('jobScheduleRooms')
            ->whereDoesntHave('jobScheduleRooms', fn ($room) => $room->whereNotIn('status', [
                JobScheduleRoom::STATUS_COMPLETED,
                JobScheduleRoom::STATUS_CANCELLED,
            ]))
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada job yang menggantung.');

            return self::SUCCESS;
        }

        $this->info(($apply ? 'APPLY' : 'DRY RUN').' - '.$candidates->count().' kandidat');

        if (! $apply) {
            foreach ($candidates as $job) {
                $this->line("- {$job->job_number} [{$job->id}] {$job->status} ".($this->isFinishedVisit($job)
                    ? '-> semua ruangan selesai & BA ada, akan Done'
                    : '-> Done bila semua job lanjutannya sudah selesai'));
            }
            $this->warn('Dry run. Jalankan dengan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        foreach ($candidates->groupBy('contract_number') as $number => $jobs) {
            if ($number) {
                JobSchedule::reconcilePartialCompletionSourceJobs($number);
            }

            foreach ($jobs as $job) {
                if ($this->isFinishedVisit($job->refresh())) {
                    $this->finish($job);
                }
            }

            // Job yang menggantung tadi menahan invoice periode itu.
            $closed = $jobs->filter(fn ($job) => $job->refresh()->status === 'done_job');
            foreach ($closed as $job) {
                $this->info("  {$job->job_number} [{$job->id}] -> Done");
            }
            if ($closed->isNotEmpty() && $contractId = Contract::where('contract_number', $number)->value('id')) {
                app(InvoiceGenerationService::class)->attemptAutoInvoiceForContract($contractId);
            }
        }

        $stillStale = $candidates->reject(fn ($job) => $job->status === 'done_job')->pluck('job_number')->unique();
        $this->info('Masih menunggu job lanjutannya: '.($stillStale->implode(', ') ?: '-'));

        return self::SUCCESS;
    }

    /** Semua ruangan selesai, BA-nya sudah dikirim teknisi (job senomor yang masih terbuka dicek di finish()). */
    private function isFinishedVisit(JobSchedule $job): bool
    {
        return in_array($job->status, JobSchedule::PARTIAL_SOURCE_STATUSES, true)
            && filled($job->ba_number)
            && $job->areAllRoomsCompleted()
            && JobReport::where('job_schedule_id', $job->id)->whereNotNull('completed_at')->exists();
    }

    private function finish(JobSchedule $job): void
    {
        $open = JobSchedule::where('job_number', $job->job_number)
            ->where('id', '!=', $job->id)
            ->whereNotIn('status', ['done_job', 'completed', 'selesai', 'cancelled', 'suspend', 'dpf'])
            ->exists();
        if ($open) {
            return;
        }

        $job->update(['status' => 'done_job', 'completed_at' => $job->completed_at ?? JobReport::where('job_schedule_id', $job->id)->value('completed_at')]);

        $automation = new \ReflectionMethod(JobScheduleController::class, 'runCompletionAutomation');
        $automation->setAccessible(true);
        $automation->invoke(app(JobScheduleController::class), $job, 'done_job');
    }
}
