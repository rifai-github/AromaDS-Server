<?php

namespace App\Reports;

use App\Models\JobAdvice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Benchmark harian implementasi #1 (WA Pak Hengky 6 Des 2026): per cabang + marketing, berapa SQ,
 * CA (kontrak) dan JA yang di-approve sejak 29 Nov 2026 17:00 (default, bisa diubah).
 *
 * Sumber waktu approve:
 *  - SQ: quotations.date_approved (diisi saat approve / auto-approve);
 *  - CA: contracts.date_approved (Approve Contract), fallback approved_at (Contract::approve);
 *  - JA: job_advices.date_approval. Kolom ini DATE (tanpa jam), jadi jam approve diambil dari
 *    job_schedules.created_at pertama JA itu (jadwal dibuat dalam transaksi approve yang sama),
 *    fallback updated_at JA. JA migrasi Catalyst (JA-CATALYST-*) dibuat "approved" otomatis saat
 *    Full Migration 29 Nov malam, jadi tidak dihitung.
 *
 * Marketing: SQ = marketing SQ; CA = marketing kontrak (fallback marketing SQ-nya); JA = marketing
 * kontrak/SQ sumber JA (fallback peminta JA).
 */
class ImplementationApprovalReport extends BusinessReport
{
    /** Awal hitungan implementasi (WA 6 Des 2026). */
    public const DEFAULT_FROM = '2026-11-29 17:00:00';

    /** Status SQ yang berarti belum / tidak lagi approved. */
    private const NOT_APPROVED_QUOTATION = ['draft', 'waiting_for_approval', 'pending', 'rejected', 'cancelled'];

    /** Status kontrak yang berarti belum / tidak lagi approved. */
    private const NOT_APPROVED_CONTRACT = ['draft', 'waiting_for_approval', 'rejected', 'cancelled'];

    public function __construct(private ReportData $data) {}

    public function key(): string
    {
        return 'benchmark-approval-marketing';
    }

    public function title(): string
    {
        return 'Benchmark 1 - SQ/CA/JA Approved';
    }

    public function description(): string
    {
        return 'Jumlah SQ, Contract (CA) dan Job Advice (JA) yang di-approve per cabang dan marketing pada rentang tanggal & jam yang dipilih '
            .'(default 29 Nov 2026 17:00 s/d sekarang). JA hasil migrasi Catalyst tidak dihitung.';
    }

    public function dateLabel(): string
    {
        return 'Tanggal approve';
    }

    public function usesDateTime(): bool
    {
        return true;
    }

    public function defaultRange(): array
    {
        return [Carbon::parse(self::DEFAULT_FROM), now()];
    }

    public function columns(): array
    {
        return [
            'branch' => 'Cabang',
            'marketing' => 'Nama Marketing',
            'sq' => 'Total SQ Approved',
            'ca' => 'Total CA Approved',
            'ja' => 'Total JA Approved',
        ];
    }

    public function numericColumns(): array
    {
        return ['sq', 'ca', 'ja'];
    }

    public function rows(ReportFilters $filters): Collection
    {
        $from = $filters->dateFrom->toDateTimeString();
        $to = $filters->dateTo->toDateTimeString();

        // "branch_id|marketing_id" => [branch, marketing_id, sq, ca, ja]
        $counts = [];
        $add = function (?object $branch, mixed $marketingId, string $kind) use (&$counts) {
            $marketingId = $marketingId ? (int) $marketingId : null;
            $key = ($branch?->id ?? 0).'|'.($marketingId ?? 0);
            $counts[$key] ??= ['branch' => $branch, 'marketing_id' => $marketingId, 'sq' => 0, 'ca' => 0, 'ja' => 0];
            $counts[$key][$kind]++;
        };

        $quotations = $this->data->quotations()
            ->whereNotNull('quotations.date_approved')
            ->whereBetween('quotations.date_approved', [$from, $to])
            ->where(fn ($q) => $q->whereNull('quotations.status')->orWhereNotIn('quotations.status', self::NOT_APPROVED_QUOTATION))
            ->get(['quotations.branch_id', 'quotations.quotation_number', 'quotations.marketing_id']);
        foreach ($quotations as $row) {
            $add($this->data->branch($row->branch_id, $row->quotation_number), $row->marketing_id, 'sq');
        }

        $contracts = $this->data->contracts()
            ->leftJoin('quotations as q', 'q.id', '=', 'contracts.quotation_id')
            ->whereRaw('COALESCE(contracts.date_approved, contracts.approved_at) BETWEEN ? AND ?', [$from, $to])
            ->where(fn ($q) => $q->whereNull('contracts.contract_status')->orWhereNotIn('contracts.contract_status', self::NOT_APPROVED_CONTRACT))
            ->get(['contracts.contract_number', 'contracts.marketing_id', 'q.branch_id as quotation_branch_id', 'q.marketing_id as quotation_marketing_id']);
        foreach ($contracts as $row) {
            $add($this->data->branch($row->quotation_branch_id, $row->contract_number), $row->marketing_id ?: $row->quotation_marketing_id, 'ca');
        }

        $jobAdvices = $this->data->jobAdvices()
            ->leftJoin('contracts as c', 'c.id', '=', 'job_advices.contract_id')
            ->leftJoin('quotations as q', 'q.id', '=', DB::raw('COALESCE(job_advices.quotation_id, c.quotation_id)'))
            ->where('job_advices.status', 'approved')
            ->whereNotNull('job_advices.date_approval')
            ->whereDate('job_advices.date_approval', '>=', $filters->dateFrom->toDateString())
            ->whereDate('job_advices.date_approval', '<=', $filters->dateTo->toDateString())
            ->where(fn ($q) => $q->whereNull('job_advices.job_advice_number')
                ->orWhere('job_advices.job_advice_number', 'not like', JobAdvice::MIGRATED_NUMBER_PREFIX.'%'))
            ->get([
                'job_advices.id', 'job_advices.date_approval', 'job_advices.updated_at', 'job_advices.request_by',
                'job_advices.reference_number', 'c.contract_number', 'c.marketing_id as contract_marketing_id',
                'q.branch_id as quotation_branch_id', 'q.quotation_number', 'q.marketing_id as quotation_marketing_id',
                DB::raw('(SELECT MIN(js.created_at) FROM job_schedules js WHERE js.job_advice_id = job_advices.id) as first_schedule_at'),
            ]);
        foreach ($jobAdvices as $row) {
            $approvedAt = $this->jobAdviceApprovedAt($row->date_approval, $row->first_schedule_at, $row->updated_at);
            if ($approvedAt->lt($filters->dateFrom) || $approvedAt->gt($filters->dateTo)) {
                continue;
            }

            $number = $row->contract_number ?: ($row->quotation_number ?: $row->reference_number);
            $add(
                $this->data->branch($row->quotation_branch_id, $number),
                $row->contract_marketing_id ?: ($row->quotation_marketing_id ?: $row->request_by),
                'ja'
            );
        }

        $names = $this->data->userNames(array_column($counts, 'marketing_id'));

        return collect($counts)
            ->map(fn (array $item) => [
                '_branch_id' => $item['branch']?->id,
                'branch' => $item['branch']?->name ?? '-',
                'marketing' => $item['marketing_id'] ? ($names[$item['marketing_id']] ?? 'User #'.$item['marketing_id']) : '(Tanpa marketing)',
                'sq' => $item['sq'],
                'ca' => $item['ca'],
                'ja' => $item['ja'],
            ])
            ->filter(fn (array $row) => ! $filters->branchId || $row['_branch_id'] === $filters->branchId)
            ->sortBy([['branch', 'asc'], ['marketing', 'asc']])
            ->values();
    }

    /**
     * Jam approve JA. date_approval tanpa jam (kolom DATE): pakai jam jadwal pertama atau
     * updated_at JA bila tanggalnya sama; selain itu awal hari tanggal approve.
     */
    public function jobAdviceApprovedAt(mixed $dateApproval, mixed $firstScheduleAt, mixed $updatedAt): Carbon
    {
        $approved = Carbon::parse($dateApproval);
        if ($approved->format('H:i:s') !== '00:00:00') {
            return $approved;
        }

        foreach ([$firstScheduleAt, $updatedAt] as $candidate) {
            if ($candidate) {
                $moment = Carbon::parse($candidate);
                if ($moment->isSameDay($approved)) {
                    return $moment;
                }
            }
        }

        return $approved->startOfDay();
    }
}
