<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystServiceScheduleBackfillService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 2 Des 2026 ("Tgl kontrak dan tanggal BA bs berbeda"): jadwal service kontrak import
 * Catalyst (catalyst:generate-service-schedules, 30 Nov) seharusnya berpatokan pada BA service
 * pertama, tapi file export Catalyst untuk anchor tidak ada saat dijalankan, jadi SEMUA kontrak
 * memakai start_date kontrak. Di prod 1.919 dari 3.264 kontrak berbeda dari BAP Catalyst.
 *
 * Command ini membangun ulang jadwal itu dengan anchor = MIN(BAPDate) service Catalyst per kontrak:
 * job hasil backfill dihapus lalu dibuat lagi oleh CatalystServiceScheduleBackfillService::apply()
 * yang sama, dengan batas selesai/outstanding = tanggal backfill awal (bukan hari ini), sehingga
 * pembagian riwayat vs outstanding tidak bergeser hanya karena command dijalankan belakangan.
 *
 * Dilewati: kontrak tanpa BAP di Catalyst, BAP sebelum start_date (kontrak perpanjangan; jadwal
 * harus tetap di dalam masa kontrak) atau sesudah end_date, anchor sudah sama, dan kontrak yang job
 * backfill-nya sudah dipakai (punya nomor job / status selain scheduled / dirujuk tabel lain / ada
 * job non-backfill di JA yang sama).
 *
 * Default dry-run. Tulis ke database hanya dengan --apply.
 */
class ReanchorCatalystServiceSchedules extends Command
{
    protected $signature = 'catalyst:reanchor-service-schedules
        {--apply : Tulis perubahan ke database}
        {--contract= : Hanya satu nomor kontrak}
        {--limit= : Batasi jumlah kontrak yang diproses}
        {--show=30 : Jumlah baris contoh yang ditampilkan}';

    protected $description = 'Bangun ulang jadwal service kontrak import Catalyst dengan patokan tanggal BAP service pertama dari Catalyst';

    public function handle(CatalystServiceScheduleBackfillService $service): int
    {
        $apply = (bool) $this->option('apply');
        $contractFilter = $this->option('contract') ?: null;
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $show = max(0, (int) $this->option('show'));

        $bapDates = $service->firstBapDatesFromCatalyst($contractFilter);
        $this->info('Kontrak dengan BAP service di Catalyst: '.count($bapDates).' - mode '.($apply ? 'APPLY' : 'dry-run').'.');

        $jobs = DB::table('job_schedules as js')
            ->join('job_advices as ja', 'ja.id', '=', 'js.job_advice_id')
            ->join('contracts as c', 'c.id', '=', 'ja.contract_id')
            ->where('js.internal_notes', 'like', CatalystServiceScheduleBackfillService::NOTES_PREFIX.'%')
            ->where('ja.job_advice_number', 'like', CatalystServiceScheduleBackfillService::JA_PREFIX.'%')
            ->whereNull('js.deleted_at')
            ->when($contractFilter, fn ($q) => $q->where('c.contract_number', $contractFilter))
            ->orderBy('c.contract_number')
            ->orderBy('js.id')
            ->get([
                'js.id', 'js.job_advice_id', 'js.status', 'js.job_number', 'js.catalyst_backfill_at',
                'js.internal_notes', 'js.created_at', 'js.schedule_date',
                'ja.job_advice_number', 'ja.company_name',
                'c.id as contract_id', 'c.contract_number', 'c.start_date', 'c.end_date',
            ]);

        $referenced = $this->referencedJobIds($jobs->pluck('id'));
        $userId = \App\Models\User::where('email', 'admin@aroma.com')->value('id');

        $stats = array_fill_keys(['diproses', 'tanpa_bap', 'bap_sebelum_mulai', 'bap_setelah_selesai', 'sudah_sama', 'sudah_dipakai'], 0);
        $jobCounts = ['lama' => 0, 'baru' => 0];
        $rows = [];
        $inUse = [];

        foreach ($jobs->groupBy('job_advice_id') as $jobAdviceId => $jaJobs) {
            if ($limit !== null && $stats['diproses'] >= $limit) {
                break;
            }

            $first = $jaJobs->first();
            $number = trim((string) $first->contract_number);
            $start = substr((string) $first->start_date, 0, 10);
            $end = substr((string) $first->end_date, 0, 10);
            $currentAnchor = preg_match('/anchor (\d{4}-\d{2}-\d{2})/', (string) $first->internal_notes, $m) ? $m[1] : null;
            $newAnchor = $bapDates[$number] ?? null;

            if (! $newAnchor) {
                $stats['tanpa_bap']++;

                continue;
            }
            if ($newAnchor < $start) {
                $stats['bap_sebelum_mulai']++;

                continue;
            }
            if ($newAnchor > $end) {
                $stats['bap_setelah_selesai']++;

                continue;
            }
            if ($newAnchor === $currentAnchor) {
                $stats['sudah_sama']++;

                continue;
            }

            $hasOtherJobs = DB::table('job_schedules')
                ->where('job_advice_id', $jobAdviceId)
                ->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('internal_notes')
                    ->orWhere('internal_notes', 'not like', CatalystServiceScheduleBackfillService::NOTES_PREFIX.'%'))
                ->exists();
            $usedJob = $jaJobs->first(fn ($job) => ! empty($job->job_number)
                || ! in_array($job->status, ['scheduled', 'done_job'], true)
                || ($job->status === 'done_job' && empty($job->catalyst_backfill_at))
                || isset($referenced[(int) $job->id]));

            if ($hasOtherJobs || $usedJob) {
                $stats['sudah_dipakai']++;
                $inUse[] = $number;

                continue;
            }

            $cutoff = Carbon::parse($jaJobs->min('created_at'))->startOfDay();
            $candidate = (object) [
                'job_advice_id' => (int) $jobAdviceId,
                'job_advice_number' => $first->job_advice_number,
                'company_name' => $first->company_name,
                'contract_id' => (int) $first->contract_id,
                'contract_number' => $number,
                'start_date' => $first->start_date,
                'end_date' => $first->end_date,
            ];
            $service->overrideAnchor($number, $newAnchor);
            $plan = $service->plan($candidate, $cutoff);
            $newTotal = array_sum(array_map(fn ($group) => count($group['dates']), $plan['groups']));

            if ($plan['groups'] === []) {
                // Rental-nya kini tak bisa dijadwalkan (frekuensi/gedung hilang): jangan hapus jadwal lama.
                $stats['sudah_dipakai']++;
                $inUse[] = $number.' (tak ada grup)';

                continue;
            }

            if ($apply) {
                DB::transaction(function () use ($service, $candidate, $plan, $userId, $cutoff, $jaJobs, $jobAdviceId) {
                    $jobIds = $jaJobs->pluck('id')->all();
                    $roomIds = DB::table('job_schedule_rooms')->whereIn('job_schedule_id', $jobIds)->pluck('id')->all();
                    foreach (array_chunk($roomIds, 1000) as $chunk) {
                        DB::table('job_schedule_room_rentals')->whereIn('job_schedule_room_id', $chunk)->delete();
                    }
                    DB::table('job_schedule_rooms')->whereIn('job_schedule_id', $jobIds)->delete();
                    DB::table('job_advice_rooms')->where('job_advice_id', $jobAdviceId)
                        ->whereIn('service_job_schedule_id', $jobIds)
                        ->update(['service_job_schedule_id' => null]);
                    DB::table('job_schedules')->whereIn('id', $jobIds)->delete();

                    $service->apply($candidate, $plan, $userId, $cutoff);
                });
            }

            $stats['diproses']++;
            $jobCounts['lama'] += $jaJobs->count();
            $jobCounts['baru'] += $newTotal;

            if (count($rows) < $show) {
                $nextOld = $jaJobs->where('status', 'scheduled')->min('schedule_date');
                $nextNew = collect($plan['groups'])->flatMap(fn ($group) => $group['dates'])
                    ->filter(fn ($date) => $date >= $cutoff->toDateString())->sort()->first();
                $rows[] = [
                    $number,
                    $currentAnchor ?? '-',
                    $newAnchor,
                    $currentAnchor ? Carbon::parse($currentAnchor)->diffInDays(Carbon::parse($newAnchor), false) : '-',
                    $jaJobs->count().' -> '.$newTotal,
                    ($nextOld ? substr((string) $nextOld, 0, 10) : '-').' -> '.($nextNew ?? '-'),
                ];
            }
        }

        $this->table(['Kontrak', 'Anchor lama', 'BAP Catalyst', 'Selisih (hari)', 'Job', 'Outstanding pertama'], $rows);
        $this->line("Kontrak {$this->verb($apply)}: {$stats['diproses']} (job {$jobCounts['lama']} -> {$jobCounts['baru']}).");
        $this->line("Dilewati: tanpa BAP di Catalyst {$stats['tanpa_bap']}, BAP sebelum mulai kontrak {$stats['bap_sebelum_mulai']}, "
            ."BAP setelah kontrak berakhir {$stats['bap_setelah_selesai']}, anchor sudah sama {$stats['sudah_sama']}, "
            ."jadwal sudah dipakai {$stats['sudah_dipakai']}.");
        if ($inUse !== []) {
            $this->warn('Jadwal sudah dipakai (tidak diubah): '.implode(', ', array_slice($inUse, 0, 20)).(count($inUse) > 20 ? ' ...' : ''));
        }
        if (! $apply) {
            $this->warn('Dry-run: belum ada yang ditulis. Jalankan ulang dengan --apply untuk menyimpan.');
        }

        return self::SUCCESS;
    }

    private function verb(bool $apply): string
    {
        return $apply ? 'dibangun ulang' : 'akan dibangun ulang';
    }

    /**
     * Id job yang dirujuk tabel lain (assign team, laporan, material, invoice, log mobile, ...).
     * Job seperti itu sudah "dipakai" dan tidak boleh dihapus-buat ulang.
     *
     * @return array<int, true>
     */
    private function referencedJobIds(Collection $jobIds): array
    {
        if ($jobIds->isEmpty()) {
            return [];
        }

        $ids = $jobIds->map(fn ($id) => (int) $id)->all();
        $roomIds = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('job_schedule_rooms')->whereIn('job_schedule_id', $chunk)->get(['id', 'job_schedule_id']) as $room) {
                $roomIds[(int) $room->id] = (int) $room->job_schedule_id;
            }
        }

        $referenced = [];
        foreach (Schema::getTables() as $table) {
            $name = is_array($table) ? ($table['name'] ?? null) : ($table->name ?? null);
            if (! $name || in_array($name, ['job_schedules', 'job_schedule_rooms', 'job_schedule_room_rentals'], true)) {
                continue;
            }

            if (Schema::hasColumn($name, 'job_schedule_id')) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    foreach (DB::table($name)->whereIn('job_schedule_id', $chunk)->distinct()->pluck('job_schedule_id') as $id) {
                        $referenced[(int) $id] = true;
                    }
                }
            }

            if ($roomIds !== [] && Schema::hasColumn($name, 'job_schedule_room_id')) {
                foreach (array_chunk(array_keys($roomIds), 1000) as $chunk) {
                    foreach (DB::table($name)->whereIn('job_schedule_room_id', $chunk)->distinct()->pluck('job_schedule_room_id') as $roomId) {
                        $referenced[$roomIds[(int) $roomId]] = true;
                    }
                }
            }
        }

        return $referenced;
    }
}
