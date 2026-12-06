<?php

namespace App\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Benchmark harian implementasi #2 (WA Pak Hengky 6 Des 2026): jadwal job per teknisi dengan
 * gedung, jumlah ruangan, jumlah rental dan tanggal BA. Satu baris per teknisi per job (job tim
 * dua orang tampil untuk keduanya). Lihat TechnicianJobData untuk aturan datanya.
 */
class TechnicianScheduleReport extends BusinessReport
{
    public function __construct(private TechnicianJobData $jobs) {}

    public function key(): string
    {
        return 'benchmark-jadwal-teknisi';
    }

    public function title(): string
    {
        return 'Benchmark 2 - Jadwal Teknisi';
    }

    public function description(): string
    {
        return 'Job yang sudah di-assign ke tim teknisi, per teknisi (anggota tim), dengan tanggal jadwal pada rentang yang dipilih '
            .'(default 29 Nov 2026 s/d hari ini). Tgl BA kosong = job belum selesai di-BA.';
    }

    public function dateLabel(): string
    {
        return 'Tanggal schedule';
    }

    public function defaultRange(): array
    {
        return [Carbon::parse(ImplementationApprovalReport::DEFAULT_FROM)->startOfDay(), now()->startOfDay()];
    }

    public function columns(): array
    {
        return [
            'branch' => 'Cabang',
            'technician' => 'Nama Teknisi',
            'schedule_date' => 'Tgl Schedule',
            'job_number' => 'Nomor Job',
            'building' => 'Building',
            'rooms' => 'Total Room',
            'rentals' => 'Total Rental',
            'ba_date' => 'Tgl BA',
        ];
    }

    public function numericColumns(): array
    {
        return ['rooms', 'rentals'];
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->jobs->rows($filters, 'schedule')
            ->sortBy([['branch', 'asc'], ['technician', 'asc'], ['schedule_date', 'asc'], ['job_number', 'asc']])
            ->map(fn (array $row) => [
                '_branch_id' => $row['branch_id'],
                'branch' => $row['branch'],
                'technician' => $row['technician'],
                'schedule_date' => $this->date($row['schedule_date']),
                'job_number' => $row['job_number'],
                'building' => $row['building'],
                'rooms' => $row['rooms'],
                'rentals' => $row['rentals'],
                'ba_date' => $this->date($row['ba_date']),
            ])
            ->values();
    }
}
