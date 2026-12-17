<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystServiceScheduleBackfillService as Backfill;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * DR & Pak Hengky 17 Des 2026 (SBY-SQ/26-04/0266, LOBBY - HS): rental yang belum punya frekuensi
 * service saat jadwal Catalyst dibuat 30 Nov dilewati, sehingga ruangannya tidak ada di job.
 * Ruangan itu dimasukkan ke job outstanding yang gedung + frekuensinya sama; bila job seperti itu
 * belum pernah ada, jadwalnya dibuat. Job yang materialnya sudah keluar tidak disentuh.
 */
class ScheduleMissingCatalystRooms extends Command
{
    protected $signature = 'catalyst:schedule-missing-rooms
        {--apply : Tulis perubahan (default hanya laporan)}
        {--contract= : Hanya satu nomor kontrak}
        {--since=2026-11-30 : Jadwal baru sebelum tanggal ini dianggap sudah selesai di Catalyst}';

    protected $description = 'Masukkan ruangan kontrak import yang tertinggal ke job service';

    private const OPEN_STATUSES = ['new_job', 'scheduled', 'assign_material'];

    public function handle(Backfill $service): int
    {
        $apply = (bool) $this->option('apply');
        $since = Carbon::parse($this->option('since'));
        $userId = DB::table('users')->where('email', 'admin@aroma.com')->value('id');
        $rows = [];

        foreach ($this->candidates() as $candidate) {
            $missing = $this->missingRoomIds($candidate->job_advice_id);
            $jobs = $this->serviceJobs($candidate->job_advice_id);

            // Anchor sama dengan jadwal kontrak itu yang sudah ada.
            if (preg_match('/\(anchor (\d{4}-\d{2}-\d{2}) dari (\w+)\)/', (string) $jobs->pluck('internal_notes')->implode(' '), $m)) {
                $service->overrideAnchor($candidate->contract_number, $m[1], $m[2]);
            } elseif (($bap = $this->firstBapDate($service, $candidate->contract_number)) && $bap >= substr((string) $candidate->start_date, 0, 10)) {
                $service->overrideAnchor($candidate->contract_number, $bap);
            }

            $plan = $service->plan($candidate, $since);
            $newGroups = [];
            foreach ($plan['groups'] as $group) {
                $group['rooms'] = collect($group['rooms'])
                    ->map(fn ($rentals) => collect($rentals)->filter(fn ($rental) => $missing->contains($rental->id))->values())
                    ->filter(fn ($rentals) => $rentals->isNotEmpty())
                    ->values()->all();
                if ($group['rooms'] === []) {
                    continue;
                }

                $roomNames = collect($group['rooms'])->flatten(1)->pluck('room_name')->implode(', ');
                $matching = $jobs->filter(fn ($job) => (int) $job->building_id === $group['building_id']
                    && $job->service_period_type === $group['frequency_name']
                    && (int) $job->service_frequency === $group['frequency_times_per_month']
                    && $job->unit_only === $group['unit_only']);

                if ($matching->isEmpty() && $group['done'] === count($group['dates'])) {
                    $rows[] = [$candidate->contract_number, $roomNames, 'tidak ada jadwal tersisa sampai kontrak berakhir, tidak diubah', ''];

                    continue;
                }

                if ($matching->isEmpty()) {
                    $newGroups[] = $group;
                    $rows[] = [$candidate->contract_number, $roomNames, sprintf(
                        'jadwal baru: %d selesai, %d outstanding', $group['done'], count($group['dates']) - $group['done']
                    ), ''];

                    continue;
                }

                $open = $matching->filter(fn ($job) => in_array($job->status, self::OPEN_STATUSES, true) && ! $this->materialIssued($job->id));
                if ($apply && $open->isNotEmpty()) {
                    DB::transaction(fn () => $this->attach($open, $group['rooms'], $userId));
                }
                $rows[] = [
                    $candidate->contract_number,
                    $roomNames,
                    $open->isEmpty() ? 'semua job sudah berjalan/selesai, tidak diubah' : 'masuk ke '.$open->count().' job outstanding',
                    $open->where('status', 'assign_material')->map(fn ($job) => $job->job_number ?: '#'.$job->id)->implode(', '),
                ];
            }

            if ($apply && $newGroups !== []) {
                $service->apply($candidate, ['groups' => $newGroups] + $plan, $userId, $since);
            }
        }

        $this->table(['Kontrak', 'Ruangan', 'Hasil', 'Material Assign perlu dihapus & dibuat ulang'], $rows);
        if (! $apply) {
            $this->warn('Dry-run: belum ada yang ditulis. Jalankan ulang dengan --apply untuk menyimpan.');
        }

        return self::SUCCESS;
    }

    private function candidates(): Collection
    {
        return DB::table('job_advices as ja')
            ->join('contracts as c', 'c.id', '=', 'ja.contract_id')
            ->where('ja.job_advice_number', 'like', Backfill::JA_PREFIX.'%')
            ->whereNull('ja.deleted_at')
            ->whereNull('c.deleted_at')
            ->whereIn('c.contract_status', ['active', 'running'])
            ->whereNotNull('c.start_date')
            ->where('c.end_date', '>=', now()->toDateString())
            ->when($this->option('contract'), fn ($q, $number) => $q->where('c.contract_number', $number))
            ->orderBy('c.contract_number')
            ->get(['ja.id as job_advice_id', 'ja.job_advice_number', 'ja.company_name', 'c.id as contract_id', 'c.contract_number', 'c.start_date', 'c.end_date'])
            ->filter(fn ($candidate) => $this->missingRoomIds($candidate->job_advice_id)->isNotEmpty());
    }

    private function missingRoomIds(int $jobAdviceId): Collection
    {
        return DB::table('job_advice_rooms as jar')
            ->where('jar.job_advice_id', $jobAdviceId)
            ->whereNull('jar.deleted_at')
            ->whereNull('jar.service_job_schedule_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('job_schedule_room_rentals as r')
                ->whereColumn('r.job_advice_room_id', 'jar.id'))
            ->pluck('jar.id');
    }

    private function serviceJobs(int $jobAdviceId): Collection
    {
        $unitOnly = DB::table('job_schedule_rooms as jsr')
            ->join('job_schedules as js', 'js.id', '=', 'jsr.job_schedule_id')
            ->join('job_advice_rooms as jar', 'jar.id', '=', 'jsr.job_advice_room_id')
            ->join('master_rentals as mr', 'mr.id', '=', 'jar.rental_product_id')
            ->where('js.job_advice_id', $jobAdviceId)
            ->where('mr.rental_type', 'unit_only')
            ->pluck('jsr.job_schedule_id')->flip();

        return DB::table('job_schedules')
            ->where('job_advice_id', $jobAdviceId)
            ->whereIn('type', ['service_first', 'service', 'service_routine'])
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->orderBy('schedule_date')
            ->orderBy('id')
            ->get(['id', 'job_number', 'status', 'building_id', 'service_period_type', 'service_frequency', 'internal_notes'])
            ->map(function ($job) use ($unitOnly) {
                $job->unit_only = $unitOnly->has($job->id);

                return $job;
            });
    }

    private function materialIssued(int $jobId): bool
    {
        return DB::table('job_assign_material_issues as jami')
            ->join('job_assign_schedules as jas', 'jas.id', '=', 'jami.job_assign_schedule_id')
            ->join('material_issues as mi', 'mi.id', '=', 'jami.material_issue_id')
            ->where('jas.job_schedule_id', $jobId)
            ->whereNull('jami.deleted_at')
            ->whereNull('jas.deleted_at') // penugasan yang sudah dibatalkan tidak dihitung
            ->whereIn('mi.status', ['issued', 'sent', 'received', 'returned'])
            ->exists();
    }

    /** Satu ruangan kontrak = satu baris ruangan job; rental kedua di ruangan yang sama ikut baris itu. */
    private function attach(Collection $jobs, array $rooms, ?int $userId): void
    {
        $now = now();
        foreach ($jobs as $job) {
            foreach ($rooms as $rentals) {
                $primary = $rentals[0];
                $jobRoomId = $primary->contract_room_id ? DB::table('job_schedule_rooms as jsr')
                    ->join('job_advice_rooms as jar', 'jar.id', '=', 'jsr.job_advice_room_id')
                    ->where('jsr.job_schedule_id', $job->id)
                    ->where('jar.contract_room_id', $primary->contract_room_id)
                    ->value('jsr.id') : null;
                $isNewRoom = ! $jobRoomId;

                $jobRoomId ??= DB::table('job_schedule_rooms')->insertGetId([
                    'job_schedule_id' => $job->id,
                    'job_advice_room_id' => $primary->id,
                    'room_name' => $primary->room_name,
                    'room_id' => $primary->room_id,
                    'status' => 'pending',
                    'material_return_status' => 'not_required',
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($rentals as $index => $rental) {
                    DB::table('job_schedule_room_rentals')->insert([
                        'job_schedule_room_id' => $jobRoomId,
                        'job_advice_room_id' => $rental->id,
                        'is_primary' => $isNewRoom && $index === 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            // Job multi ruangan tidak menunjuk satu ruangan di header (sama dengan Backfill::apply).
            if (DB::table('job_schedule_rooms')->where('job_schedule_id', $job->id)->count() > 1) {
                DB::table('job_schedules')->where('id', $job->id)->update(['room_id' => null, 'room_name' => null, 'updated_at' => $now]);
            }
        }

        DB::table('job_advice_rooms')
            ->whereIn('id', collect($rooms)->flatten(1)->pluck('id'))
            ->update(['service_job_schedule_id' => $jobs->first()->id, 'updated_at' => $now]);
    }

    private function firstBapDate(Backfill $service, string $contractNumber): ?string
    {
        try {
            return $service->firstBapDatesFromCatalyst($contractNumber)[$contractNumber] ?? null;
        } catch (\Throwable $e) {
            $this->warn("{$contractNumber}: BAP Catalyst tidak terbaca, jadwal dihitung dari tanggal mulai kontrak.");

            return null;
        }
    }
}
