<?php

namespace App\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Benchmark harian implementasi #3 (WA Pak Hengky 6 Des 2026): jumlah job yang sudah di-BA per
 * cabang + teknisi, menurut tanggal BA. Job tim dua orang dihitung untuk masing-masing anggota.
 */
class TechnicianBaReport extends BusinessReport
{
    public function __construct(private TechnicianJobData $jobs) {}

    public function key(): string
    {
        return 'benchmark-ba-teknisi';
    }

    public function title(): string
    {
        return 'Benchmark 3 - Job BA per Teknisi';
    }

    public function description(): string
    {
        return 'Jumlah job yang sudah di-BA per cabang dan teknisi (anggota tim yang di-assign), menurut tanggal BA pada rentang yang dipilih '
            .'(default 29 Nov 2026 s/d hari ini). Job multi-ruangan dihitung 1 job.';
    }

    public function dateLabel(): string
    {
        return 'Tanggal BA';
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
            'total_ba' => 'Total Job yang di BA',
        ];
    }

    public function numericColumns(): array
    {
        return ['total_ba'];
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->jobs->rows($filters, 'ba')
            ->groupBy(fn (array $row) => ($row['branch_id'] ?? 0).'|'.($row['technician_id'] ?? $row['technician']))
            ->map(fn (Collection $group) => [
                '_branch_id' => $group->first()['branch_id'],
                'branch' => $group->first()['branch'],
                'technician' => $group->first()['technician'],
                'total_ba' => $group->pluck('job_key')->unique()->count(),
            ])
            ->sortBy([['branch', 'asc'], ['technician', 'asc']])
            ->values();
    }
}
