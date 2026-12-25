<?php

namespace App\Reports;

use App\Models\Finance\Invoice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Report sisa DP per kontrak (Pak Hengky 24 Des 2026: sisa DP dibiarkan, cukup di report).
 * Nilai sebelum PPN, sama dengan hitungan potongan di DownPaymentService. DP Catalyst berasal dari
 * saldo awal (contract_dp_openings).
 */
class DownPaymentReport extends BusinessReport
{
    public function __construct(private ReportData $data) {}

    public function key(): string
    {
        return 'sisa-dp';
    }

    public function title(): string
    {
        return 'Report Sisa DP';
    }

    public function description(): string
    {
        return 'Kontrak Before Service (DP): nilai DP, yang sudah terpakai di Catalyst dan di KGI, dan sisanya. Semua nilai sebelum PPN. '
            .'Baris kuning = kontrak aktif yang belum punya DP. Perlebar tanggal untuk melihat kontrak yang sudah berakhir.';
    }

    public function dateLabel(): string
    {
        return 'Kontrak berjalan pada tanggal';
    }

    public function columns(): array
    {
        return [
            'branch' => 'Branch',
            'contract_number' => 'Nomor Kontrak',
            'customer' => 'Customer',
            'period' => 'Periode Kontrak',
            'dp_numbers' => 'Nomor DP',
            'dp_total' => 'Nilai DP ('.currency_symbol().')',
            'used_catalyst' => 'Terpakai Catalyst ('.currency_symbol().')',
            'used_kgi' => 'Terpakai KGI ('.currency_symbol().')',
            'remaining' => 'Sisa DP ('.currency_symbol().')',
            'payment' => 'Status Bayar',
        ];
    }

    public function numericColumns(): array
    {
        return ['dp_total', 'used_catalyst', 'used_kgi', 'remaining'];
    }

    public function extraFilters(): array
    {
        return ['dp' => ['label' => 'DP', 'options' => ['sisa' => 'Masih ada sisa', 'habis' => 'Sudah habis', 'belum' => 'Belum ada DP']]];
    }

    public function highlightRow(array $row): bool
    {
        return ($row['payment'] ?? '') === 'Belum ada DP';
    }

    public function rows(ReportFilters $filters): Collection
    {
        $contracts = $this->data->contracts()
            ->join('quotations as q', 'q.id', '=', 'contracts.quotation_id')
            ->leftJoin('customers as cu', 'cu.id', '=', 'contracts.customer_id')
            // Sama dengan Contract::usesDownPayment().
            ->whereRaw("LOWER(COALESCE(q.payment_method, q.billing_methods, '')) LIKE '%before%'")
            ->whereDate('contracts.start_date', '<=', $filters->dateTo->toDateString())
            ->whereDate('contracts.end_date', '>=', $filters->dateFrom->toDateString())
            ->orderBy('contracts.contract_number')
            ->get(['contracts.id', 'contracts.contract_number', 'contracts.contract_status', 'contracts.start_date', 'contracts.end_date', 'q.branch_id as quotation_branch_id', 'cu.name as customer_name']);

        $sources = $this->sources($contracts->pluck('id')->all());

        return $contracts->map(function ($contract) use ($sources) {
            $dps = $sources->get($contract->id, collect());
            if ($dps->isEmpty() && $contract->contract_status !== 'active') {
                return null;
            }

            $branch = $this->data->branch($contract->quotation_branch_id, $contract->contract_number);
            $remaining = $dps->sum(fn ($dp) => max($dp->base - $dp->used_catalyst - $dp->used_kgi, 0));

            return [
                '_branch_id' => $branch?->id,
                '_dp' => $dps->isEmpty() ? 'belum' : ($remaining > 0 ? 'sisa' : 'habis'),
                'branch' => $branch?->name ?? '-',
                'contract_number' => $contract->contract_number,
                'customer' => $contract->customer_name ?? '-',
                'period' => $this->date($contract->start_date).' - '.$this->date($contract->end_date),
                'dp_numbers' => $dps->pluck('number')->implode(', ') ?: '-',
                'dp_total' => $this->money($dps->sum('base')),
                'used_catalyst' => $this->money($dps->sum('used_catalyst')),
                'used_kgi' => $this->money($dps->sum('used_kgi')),
                'remaining' => $this->money($remaining),
                'payment' => $this->paymentStatus($dps),
            ];
        })
            ->filter()
            ->when($filters->branchId, fn ($rows) => $rows->where('_branch_id', $filters->branchId))
            ->when($filters->extra('dp'), fn ($rows, $dp) => $rows->where('_dp', $dp))
            ->values();
    }

    /** @return Collection<int, Collection<int, object>> contract_id => DP saldo awal Catalyst lalu invoice DP KGI */
    private function sources(array $contractIds): Collection
    {
        $used = DB::table('invoice_dp_allocations')->whereNotNull('dp_invoice_id')->groupBy('dp_invoice_id')->select('dp_invoice_id', DB::raw('SUM(base_amount) as used'));
        $openingUsed = DB::table('invoice_dp_allocations')->whereNotNull('dp_opening_id')->groupBy('dp_opening_id')->select('dp_opening_id', DB::raw('SUM(base_amount) as used'));

        $invoices = DB::table('invoices as i')
            ->leftJoinSub($used, 'u', 'u.dp_invoice_id', '=', 'i.id')
            ->whereIn('i.contract_id', $contractIds)
            ->where('i.dp_type', Invoice::DP_TYPE_DOWN_PAYMENT)
            ->where('i.invoice_status', '!=', Invoice::STATUS_CANCELLED)
            ->whereNull('i.deleted_at')
            ->orderBy('i.id')
            ->get(['i.contract_id', 'i.invoice_number', 'i.subtotal', 'i.discount_amount', 'i.grand_total', 'i.total_paid', 'u.used'])
            ->map(fn ($row) => (object) [
                'contract_id' => $row->contract_id, 'number' => $row->invoice_number,
                'base' => round((float) $row->subtotal - (float) $row->discount_amount, 2),
                'used_catalyst' => 0.0, 'used_kgi' => (float) $row->used,
                'total' => (float) $row->grand_total, 'paid' => (float) $row->total_paid,
            ]);

        return DB::table('contract_dp_openings as o')
            ->leftJoinSub($openingUsed, 'u', 'u.dp_opening_id', '=', 'o.id')
            ->whereIn('o.contract_id', $contractIds)
            ->orderBy('o.period_number')
            ->orderBy('o.id')
            ->get(['o.contract_id', 'o.dp_number', 'o.base_total', 'o.base_used', 'o.grand_total', 'o.paid_total', 'u.used'])
            ->map(fn ($row) => (object) [
                'contract_id' => $row->contract_id, 'number' => $row->dp_number,
                'base' => (float) $row->base_total,
                'used_catalyst' => (float) $row->base_used, 'used_kgi' => (float) $row->used,
                'total' => (float) $row->grand_total, 'paid' => (float) $row->paid_total,
            ])
            ->concat($invoices)
            ->groupBy('contract_id');
    }

    private function paymentStatus(Collection $dps): string
    {
        if ($dps->isEmpty()) {
            return 'Belum ada DP';
        }

        $paid = $dps->sum('paid');

        return match (true) {
            $paid >= $dps->sum('total') - 1 => 'Lunas',
            $paid > 0 => 'Sebagian',
            default => 'Belum dibayar',
        };
    }

    private function money(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
