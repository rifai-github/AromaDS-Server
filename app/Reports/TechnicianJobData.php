<?php

namespace App\Reports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Data job per teknisi untuk benchmark implementasi #2 dan #3 (WA Pak Hengky 6 Des 2026).
 *
 * Fakta skema (dicek 6 Des 2026):
 *  - satu job = satu job_number; job multi-ruangan punya beberapa job_schedules "saudara" dengan
 *    job_number sama (satu per ruangan). Job tanpa nomor (belum assign team / jadwal Catalyst
 *    yang belum dikerjakan) tidak ikut;
 *  - tim ditugaskan lewat job_assign_schedules (per job) dan job_schedule_room_assignments (per
 *    ruangan); teknisi = anggota aktif tim itu (team_members). Kepala tim (teams.team_head_id)
 *    umumnya supervisor lintas tim, jadi hanya dipakai bila tim tak punya anggota aktif. Job
 *    bernomor yang tak punya tim tampil sebagai "(Tanpa tim)";
 *  - job_schedule_rooms = satu baris per rental per ruangan job; jumlah rental = quantity +
 *    qty_free job_advice_rooms-nya (minimal 1 per baris);
 *  - ba_date bertipe DATE. Job "selesai" hasil backfill riwayat Catalyst (catalyst_backfill_at)
 *    bukan pekerjaan teknisi di KGI, jadi tidak ikut.
 */
class TechnicianJobData
{
    public const NO_TEAM = '(Tanpa tim)';

    public function __construct(private ReportData $data) {}

    /**
     * Satu baris per (teknisi, job).
     *
     * @param  'schedule'|'ba'  $dateBasis  tanggal yang disaring: tanggal jadwal atau tanggal BA
     * @return Collection<int, array{job_key:string,job_number:string,branch_id:?int,branch:string,technician_id:?int,technician:string,schedule_date:?string,ba_date:?string,building:string,rooms:int,rentals:int}>
     */
    public function rows(ReportFilters $filters, string $dateBasis): Collection
    {
        $column = $dateBasis === 'ba' ? 'js.ba_date' : 'js.schedule_date';

        $jobNumbers = $this->baseJobs()
            ->whereBetween($column, [$filters->dateFrom->toDateString(), $filters->dateTo->toDateString()])
            ->distinct()
            ->pluck('js.job_number')
            ->filter()
            ->values();

        if ($jobNumbers->isEmpty()) {
            return collect();
        }

        $schedules = collect();
        foreach ($jobNumbers->chunk(500) as $chunk) {
            $schedules = $schedules->concat($this->baseJobs()
                ->leftJoin('job_advices as ja', 'ja.id', '=', 'js.job_advice_id')
                ->leftJoin('contracts as c', 'c.id', '=', 'ja.contract_id')
                ->leftJoin('quotations as q', 'q.id', '=', DB::raw('COALESCE(ja.quotation_id, c.quotation_id)'))
                ->leftJoin('buildings as b', 'b.id', '=', 'js.building_id')
                ->whereIn('js.job_number', $chunk->all())
                ->get([
                    'js.id', 'js.job_number', 'js.schedule_date', 'js.ba_date', 'js.room_id', 'js.room_name',
                    'js.building_name', 'b.nama_gedung', 'b.name as building_raw_name', 'js.contract_number',
                    'q.branch_id as quotation_branch_id',
                ]));
        }

        $scheduleIds = $schedules->pluck('id')->all();
        $teamsBySchedule = $this->teamsBySchedule($scheduleIds);
        $technicians = $this->techniciansByTeam($teamsBySchedule->flatten()->unique()->values()->all());
        $roomRows = $this->roomRows($scheduleIds)->groupBy('job_schedule_id');

        $rows = collect();
        foreach ($schedules->groupBy('job_number') as $jobNumber => $siblings) {
            $teamIds = $siblings->flatMap(fn ($js) => $teamsBySchedule->get($js->id, []))->unique()->values();

            $first = $siblings->sortBy('id')->first();
            $branch = $this->data->branch(null, $jobNumber) ?? $this->data->branch($first->quotation_branch_id, $first->contract_number);

            $jobRooms = $siblings->flatMap(fn ($js) => $roomRows->get($js->id, collect()));
            // WA Pak Hengky 8 Des 2026: benchmark BA hanya job yang diselesaikan teknisi via APK;
            // job yang ruangannya hanya di-Done dari web tidak dihitung ke teknisinya.
            if ($dateBasis === 'ba' && $jobRooms->contains('completion_source', \App\Models\JobScheduleRoom::SOURCE_WEB)
                && ! $jobRooms->contains('completion_source', \App\Models\JobScheduleRoom::SOURCE_APP)) {
                continue;
            }
            $roomKeys = $jobRooms->map(fn ($room) => $room->room_id ? 'id:'.$room->room_id : 'nm:'.strtolower(trim((string) $room->room_name)));
            foreach ($siblings as $js) {
                if (! $roomRows->has($js->id) && ($js->room_id || $js->room_name)) {
                    $roomKeys->push($js->room_id ? 'id:'.$js->room_id : 'nm:'.strtolower(trim((string) $js->room_name)));
                }
            }

            $rentals = $jobRooms
                ->groupBy(fn ($room) => $room->job_advice_room_id ? 'jar:'.$room->job_advice_room_id : 'jsr:'.$room->id)
                ->sum(fn (Collection $group) => max(1, (int) $group->first()->quantity + (int) $group->first()->qty_free));

            $baDates = $siblings->pluck('ba_date')->filter();
            $building = $siblings->map(fn ($js) => trim((string) ($js->building_name ?: ($js->nama_gedung ?: $js->building_raw_name))))
                ->filter()->unique()->implode(', ');

            $people = $teamIds->flatMap(fn ($teamId) => $technicians->get($teamId, []))->unique(fn ($person) => $person['id'] ?? $person['name']);
            if ($people->isEmpty()) {
                // Job bernomor tanpa tim (mis. Remove yang di-Done dari web) tetap tampil supaya
                // total job/BA per cabang tidak hilang.
                $people = collect([['id' => null, 'name' => self::NO_TEAM]]);
            }
            foreach ($people as $person) {
                $rows->push([
                    'job_key' => $jobNumber,
                    'job_number' => $jobNumber,
                    'branch_id' => $branch?->id,
                    'branch' => $branch?->name ?? '-',
                    'technician_id' => $person['id'],
                    'technician' => $person['name'],
                    'schedule_date' => $siblings->pluck('schedule_date')->filter()->min(),
                    // Job dianggap sudah BA bila semua ruangannya (job saudara) sudah ber-BA.
                    'ba_date' => $baDates->count() === $siblings->count() ? $baDates->max() : null,
                    'building' => $building !== '' ? $building : '-',
                    'rooms' => $roomKeys->filter(fn ($key) => $key !== 'nm:')->unique()->count(),
                    'rentals' => (int) $rentals,
                ]);
            }
        }

        // Tanggal job = jadwal paling awal / BA paling akhir dari job saudaranya; job yang hanya
        // sebagian ruangannya masuk range tetap dinilai dari tanggal job itu.
        $dateKey = $dateBasis === 'ba' ? 'ba_date' : 'schedule_date';
        $from = $filters->dateFrom->toDateString();
        $to = $filters->dateTo->toDateString();

        return $this->visible($rows)
            ->filter(function (array $row) use ($dateKey, $from, $to) {
                $date = $row[$dateKey] ? substr((string) $row[$dateKey], 0, 10) : null;

                return $date !== null && $date >= $from && $date <= $to;
            })
            ->filter(fn (array $row) => ! $filters->branchId || $row['branch_id'] === $filters->branchId)
            ->values();
    }

    private function baseJobs(): \Illuminate\Database\Query\Builder
    {
        return DB::table('job_schedules as js')
            ->whereNull('js.deleted_at')
            ->whereNull('js.catalyst_backfill_at')
            ->whereNotNull('js.job_number')
            ->where('js.job_number', '<>', '')
            ->where(fn ($q) => $q->whereNull('js.status')->orWhere('js.status', '<>', 'cancelled'));
    }

    /**
     * Hirarki data: Admin/Management/Hirarki Company melihat semua; selain itu job di cabang
     * Hirarki Data Branch-nya, atau job yang teknisinya dirinya / bawahannya.
     */
    private function visible(Collection $rows): Collection
    {
        if ($this->data->unrestricted()) {
            return $rows;
        }

        $branchIds = $this->data->accessBranchIds();
        $userIds = $this->data->accessibleUserIds();

        return $rows->filter(fn (array $row) => in_array($row['branch_id'], $branchIds, true)
            || in_array($row['technician_id'], $userIds, true));
    }

    /** @return Collection<int, array<int, int>> job_schedule_id => team ids */
    private function teamsBySchedule(array $scheduleIds): Collection
    {
        $pairs = collect();
        foreach (array_chunk($scheduleIds, 1000) as $chunk) {
            $pairs = $pairs
                ->concat(DB::table('job_assign_schedules')
                    ->whereIn('job_schedule_id', $chunk)
                    ->whereNull('deleted_at')
                    ->whereNotNull('team_id')
                    ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'cancelled'))
                    ->get(['job_schedule_id', 'team_id']))
                // APK membaca tim per ruangan lewat job_schedule_room_id (JobScheduleRoom::roomAssignment).
                ->concat(DB::table('job_schedule_room_assignments as ra')
                    ->leftJoin('job_schedule_rooms as jsr', 'jsr.id', '=', 'ra.job_schedule_room_id')
                    ->where(fn ($q) => $q->whereIn('ra.job_schedule_id', $chunk)->orWhereIn('jsr.job_schedule_id', $chunk))
                    ->whereNull('ra.deleted_at')
                    ->whereNotNull('ra.team_id')
                    ->where(fn ($q) => $q->whereNull('ra.status')->orWhere('ra.status', '<>', 'cancelled'))
                    ->get([DB::raw('COALESCE(jsr.job_schedule_id, ra.job_schedule_id) as job_schedule_id'), 'ra.team_id']));
        }

        return $pairs->groupBy('job_schedule_id')
            ->map(fn (Collection $group) => $group->pluck('team_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    /** @return Collection<int, array<int, array{id:?int,name:string}>> team id => teknisi */
    private function techniciansByTeam(array $teamIds): Collection
    {
        if ($teamIds === []) {
            return collect();
        }

        $members = DB::table('team_members as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereIn('m.team_id', $teamIds)
            ->where('m.is_active', true)
            ->orderBy('u.name')
            ->get(['m.team_id', 'u.id', 'u.name'])
            ->groupBy('team_id');

        $teams = DB::table('teams as t')
            ->leftJoin('users as u', 'u.id', '=', 't.team_head_id')
            ->whereIn('t.id', $teamIds)
            ->get(['t.id', 't.team_name', 'u.id as head_id', 'u.name as head_name'])
            ->keyBy('id');

        return collect($teamIds)->mapWithKeys(function (int $teamId) use ($members, $teams) {
            if ($members->has($teamId)) {
                return [$teamId => $members->get($teamId)
                    ->map(fn ($member) => ['id' => (int) $member->id, 'name' => (string) $member->name])
                    ->all()];
            }

            $team = $teams->get($teamId);
            if ($team?->head_id) {
                return [$teamId => [['id' => (int) $team->head_id, 'name' => (string) $team->head_name]]];
            }

            return [$teamId => [['id' => null, 'name' => 'Tim '.($team->team_name ?? '#'.$teamId).' (tanpa anggota)']]];
        });
    }

    private function roomRows(array $scheduleIds): Collection
    {
        $rows = collect();
        foreach (array_chunk($scheduleIds, 1000) as $chunk) {
            $rows = $rows->concat(DB::table('job_schedule_rooms as jsr')
                ->leftJoin('job_advice_rooms as jar', 'jar.id', '=', 'jsr.job_advice_room_id')
                ->whereIn('jsr.job_schedule_id', $chunk)
                ->whereNull('jsr.deleted_at')
                ->where(fn ($q) => $q->whereNull('jsr.status')->orWhere('jsr.status', '<>', 'cancelled'))
                ->get(array_merge(
                    ['jsr.id', 'jsr.job_schedule_id', 'jsr.job_advice_room_id', 'jsr.room_id', 'jsr.room_name', 'jar.quantity', 'jar.qty_free'],
                    \App\Models\JobScheduleRoom::supportsCompletionSource() ? ['jsr.completion_source'] : []
                )));
        }

        return $rows;
    }
}
