<?php

namespace App\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Benchmark harian implementasi #4 (WA Pak Hengky 6 Des 2026): jumlah invoice per user yang
 * meng-approve, menurut waktu approve.
 *
 * Tabel invoices tidak punya kolom approved_by/approved_at: approve invoice (draft -> approved,
 * InvoiceController::approve) hanya tercatat di invoice_activities dengan notes "Invoice approved"
 * dan created_by = yang meng-approve. Invoice yang di-approve lebih dari sekali (mis. dikembalikan
 * ke draft lalu di-approve lagi) dihitung sekali, untuk approval terakhir di rentang. Invoice yang
 * sudah dihapus atau dibatalkan tidak dihitung.
 */
class InvoiceApprovalReport extends BusinessReport
{
    public const APPROVAL_NOTE = 'Invoice approved';

    public function __construct(private ReportData $data) {}

    public function key(): string
    {
        return 'benchmark-approval-invoice';
    }

    public function title(): string
    {
        return 'Benchmark 4 - Invoice Approved';
    }

    public function description(): string
    {
        return 'Jumlah dan nilai invoice yang di-approve per user yang meng-approve, pada rentang tanggal & jam yang dipilih '
            .'(default 29 Nov 2026 17:00 s/d sekarang). Invoice yang dibatalkan/dihapus tidak dihitung.';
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
        return [Carbon::parse(ImplementationApprovalReport::DEFAULT_FROM), now()];
    }

    public function columns(): array
    {
        return [
            'approved_by' => 'Approved By',
            'total_invoice' => 'Total Invoice',
            'total_value' => 'Nilai Invoice ('.currency_symbol().')',
        ];
    }

    public function numericColumns(): array
    {
        return ['total_invoice', 'total_value'];
    }

    public function rows(ReportFilters $filters): Collection
    {
        $query = DB::table('invoice_activities as a')
            ->join('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->leftJoin('contracts as c', 'c.id', '=', 'i.contract_id')
            ->leftJoin('quotations as q', 'q.id', '=', 'c.quotation_id')
            ->where('a.notes', self::APPROVAL_NOTE)
            ->whereNull('a.deleted_at')
            ->whereNull('i.deleted_at')
            ->where(fn ($q) => $q->whereNull('i.invoice_status')->orWhere('i.invoice_status', '<>', 'cancelled'))
            ->where(fn ($q) => $q->whereNull('i.status')->orWhere('i.status', '<>', 'cancelled'))
            ->whereBetween('a.created_at', [$filters->dateFrom->toDateTimeString(), $filters->dateTo->toDateTimeString()]);

        // Hirarki data sama dengan daftar Invoice: invoice buatan user yang boleh dilihat, atau
        // kontraknya dibuat / dipegang marketing yang boleh dilihat.
        if (! $this->data->unrestricted()) {
            $userIds = $this->data->accessibleUserIds();
            $query->where(fn ($q) => $q->whereIn('i.created_by', $userIds)
                ->orWhereIn('c.created_by', $userIds)
                ->orWhereIn('c.marketing_id', $userIds));
        }

        $approvals = $query
            ->orderBy('a.created_at')
            ->orderBy('a.id')
            ->get(['a.invoice_id', 'a.created_by', 'i.invoice_number', 'i.contract_number', 'i.grand_total', 'q.branch_id as quotation_branch_id'])
            ->keyBy('invoice_id') // approval terakhir per invoice menang
            ->filter(function ($row) use ($filters) {
                if (! $filters->branchId) {
                    return true;
                }
                $branch = $this->data->branch(null, $row->invoice_number) ?? $this->data->branch($row->quotation_branch_id, $row->contract_number);

                return $branch?->id === $filters->branchId;
            });

        $names = $this->data->userNames($approvals->pluck('created_by')->all());

        return $approvals
            ->groupBy(fn ($row) => (int) $row->created_by)
            ->map(fn (Collection $group, int $userId) => [
                'approved_by' => $userId ? ($names[$userId] ?? 'User #'.$userId) : '(Tidak diketahui)',
                'total_invoice' => $group->count(),
                'total_value' => number_format((float) $group->sum(fn ($row) => (float) $row->grand_total), 0, ',', '.'),
            ])
            ->sortBy('approved_by')
            ->values();
    }
}
