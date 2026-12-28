<?php

namespace App\Services\Finance;

use App\Models\Contract;
use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\ContractDpOpening;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceDpAllocation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Potongan DP kontrak (aturan Pak Hengky 15 & 24 Des 2026): invoice CI bulanan memotong invoice DP
 * periode TOP yang mencakup bulannya, maksimal sisanya. Bulan tanpa service tidak memotong; sisa DP
 * dibiarkan (hanya terlihat di report). DP yang belum dibayar tetap boleh dipotong.
 *
 * Sisa dihitung sebelum PPN karena tarif PPN invoice DP dan CI bisa berbeda.
 */
class DownPaymentService
{
    public static function startDate(): Carbon
    {
        return Carbon::parse(config('contract.dp_start_date'))->startOfDay();
    }

    /** Jumlah bulan (periode CI) dalam kontrak; bulan terakhir yang tidak penuh tetap dihitung. */
    public static function monthCount(Contract $contract): int
    {
        if (! $contract->start_date || ! $contract->end_date) {
            return 0;
        }

        $months = 0;
        while (self::monthStart($contract, $months + 1)->lte($contract->end_date)) {
            $months++;
        }

        return $months;
    }

    public static function monthStart(Contract $contract, int $month): Carbon
    {
        return Carbon::parse($contract->start_date)->startOfDay()->addMonthsNoOverflow($month - 1);
    }

    /**
     * Periode TOP (invoice DP) yang mencakup bulan ke-$month kontrak dan jumlah bulannya.
     *
     * @return array{period: int, months: int}
     */
    public static function periodForMonth(Contract $contract, int $month): array
    {
        if ($contract->invoice_period_type === 'monthly') {
            return ['period' => $month, 'months' => 1];
        }

        $top = max(1, (int) $contract->top_interval_months);
        $period = intdiv($month - 1, $top) + 1;

        return ['period' => $period, 'months' => max(1, min($top, self::monthCount($contract) - ($period - 1) * $top))];
    }

    /**
     * DP yang boleh dipotong untuk periode ini: invoice DP Billing Group yang sama dulu, lalu DP lain
     * kontrak itu, lalu saldo awal Catalyst.
     *
     * @return Collection<int, object{key: string, dp_invoice_id: ?int, dp_opening_id: ?int, number: string, base: float, discount_ratio: float}>
     */
    public function sources(Contract $contract, int $period, ?int $billingGroupId = null): Collection
    {
        $invoices = Invoice::where('contract_id', $contract->id)
            ->where('dp_type', Invoice::DP_TYPE_DOWN_PAYMENT)
            ->where('invoice_status', '!=', Invoice::STATUS_CANCELLED)
            ->where('period_invoice', 'Period '.$period)
            ->orderBy('id')
            ->get()
            ->sortBy(fn (Invoice $invoice) => (int) $invoice->billing_group_id === (int) $billingGroupId ? 0 : 1)
            ->map(fn (Invoice $invoice) => (object) [
                'key' => 'invoice:'.$invoice->id,
                'dp_invoice_id' => $invoice->id,
                'dp_opening_id' => null,
                'number' => $invoice->invoice_number,
                'base' => $this->baseOf($invoice),
                'discount_ratio' => (float) $invoice->subtotal > 0 ? min(1, (float) $invoice->discount_amount / (float) $invoice->subtotal) : 0.0,
            ]);

        $openings = ContractDpOpening::where('contract_id', $contract->id)
            ->where('period_number', $period)
            ->orderBy('id')
            ->get()
            ->map(fn (ContractDpOpening $opening) => (object) [
                'key' => 'opening:'.$opening->id,
                'dp_invoice_id' => null,
                'dp_opening_id' => $opening->id,
                'number' => $opening->dp_number,
                'base' => max(round((float) $opening->base_total - (float) $opening->base_used, 2), 0),
                'discount_ratio' => 0.0,
            ]);

        return $invoices->values()->concat($openings);
    }

    /** Nilai sebelum PPN, setelah diskon. */
    private function baseOf(Invoice $invoice): float
    {
        return max(round((float) $invoice->subtotal - (float) $invoice->discount_amount, 2), 0);
    }

    /**
     * Hitung ulang potongan semua invoice CI kontrak ini, urut bulan. Invoice CI yang sudah terkirim
     * atau dibayar mempertahankan potongannya selama DP-nya masih berlaku. CI yang sisanya sudah
     * dilaporkan (faktur pajak atau Accurate) juga dikunci: potongannya tidak bertambah lagi.
     */
    public function syncContract(int $contractId): void
    {
        DB::transaction(function () use ($contractId) {
            $contract = Contract::with('quotation')->lockForUpdate()->find($contractId);
            if (! $contract) {
                return;
            }

            $invoices = Invoice::withTrashed()
                ->where('contract_id', $contractId)
                ->where('dp_type', Invoice::DP_TYPE_SERVICE)
                ->get();
            $existing = InvoiceDpAllocation::whereIn('ci_invoice_id', $invoices->pluck('id'))->orderBy('id')->get()->groupBy('ci_invoice_id');

            $inAccurate = Schema::hasTable('accurate_invoice_syncs')
                ? AccurateInvoiceSync::whereIn('invoice_id', $invoices->pluck('id'))->whereNotNull('accurate_id')->pluck('invoice_id')->flip()
                : collect();
            $isReported = fn (Invoice $invoice) => $inAccurate->has($invoice->id)
                || (($invoice->is_tax_exported || filled($invoice->coretax_faktur_number))
                    && strtoupper((string) $invoice->coretax_status) !== Invoice::CORETAX_STATUS_CANCELLED);
            $isLocked = fn (Invoice $invoice) => (float) $invoice->total_paid > 0 || $isReported($invoice)
                || in_array($invoice->invoice_status, [Invoice::STATUS_SENT, Invoice::STATUS_PAID, Invoice::STATUS_OVERDUE], true);
            $live = $invoices
                ->filter(fn (Invoice $invoice) => ! $invoice->trashed() && $invoice->invoice_status !== Invoice::STATUS_CANCELLED)
                ->sortBy(fn (Invoice $invoice) => [$isLocked($invoice) ? 0 : 1, $this->monthOf($invoice), $invoice->id]);

            $remaining = [];
            $planned = [];
            foreach ($live as $invoice) {
                $month = $this->monthOf($invoice);
                if (! $month) {
                    continue;
                }
                $sources = $this->sources($contract, self::periodForMonth($contract, $month)['period'], $invoice->billing_group_id)->keyBy('key');
                foreach ($sources as $source) {
                    $remaining[$source->key] ??= $source->base;
                }

                if ($isLocked($invoice) && ($existing->has($invoice->id) || $isReported($invoice))) {
                    $kept = $existing[$invoice->id] ?? collect();
                    $keys = $kept->map(fn ($row) => $row->dp_invoice_id ? 'invoice:'.$row->dp_invoice_id : 'opening:'.$row->dp_opening_id);
                    $sources = $sources->sortBy(fn ($source) => $keys->contains($source->key) ? 0 : 1);
                    $need = round((float) $kept->sum('base_amount'), 2);
                } else {
                    $need = $this->baseOf($invoice);
                }

                $planned[$invoice->id] = $this->allocate($invoice, $need, $sources, $remaining);
            }

            foreach ($invoices as $invoice) {
                $this->store($invoice, $planned[$invoice->id] ?? [], $existing[$invoice->id] ?? collect());
            }
        });
    }

    /** @return array<int, array{ci_invoice_id: int, dp_invoice_id: ?int, dp_opening_id: ?int, base_amount: float, amount: float, number: string}> */
    private function allocate(Invoice $invoice, float $need, Collection $sources, array &$remaining): array
    {
        $base = $this->baseOf($invoice);
        $rows = [];

        foreach ($sources as $source) {
            $take = round(min($need, $remaining[$source->key]), 2);
            if ($take <= 0) {
                continue;
            }
            $need = round($need - $take, 2);
            $remaining[$source->key] = round($remaining[$source->key] - $take, 2);
            $rows[] = [
                'ci_invoice_id' => $invoice->id,
                'dp_invoice_id' => $source->dp_invoice_id,
                'dp_opening_id' => $source->dp_opening_id,
                'base_amount' => $take,
                'amount' => round($take * (float) $invoice->grand_total / $base, 2),
                'number' => $source->number,
            ];
        }

        // Tertutup penuh: jumlah potongan harus sama persis dengan total invoice (selisih pembulatan PPN).
        if ($rows && round(array_sum(array_column($rows, 'base_amount')), 2) === $base) {
            $last = array_key_last($rows);
            $rows[$last]['amount'] = round($rows[$last]['amount'] + (float) $invoice->grand_total - array_sum(array_column($rows, 'amount')), 2);
        }

        return $rows;
    }

    private function store(Invoice $invoice, array $rows, Collection $existing): void
    {
        $signature = fn ($items) => collect($items)
            ->map(fn ($row) => implode('|', [(int) $row['dp_invoice_id'], (int) $row['dp_opening_id'], number_format((float) $row['base_amount'], 2, '.', ''), number_format((float) $row['amount'], 2, '.', '')]))
            ->implode(';');
        if ($signature($rows) !== $signature($existing)) {
            InvoiceDpAllocation::where('ci_invoice_id', $invoice->id)->delete();
            foreach ($rows as $row) {
                InvoiceDpAllocation::create($row);
            }
        }

        $before = round((float) $invoice->dp_applied, 2);
        $invoice->dp_applied = round(array_sum(array_column($rows, 'amount')), 2);
        $invoice->outstanding = $invoice->outstandingAfterDp();
        if (! $invoice->isDirty(['dp_applied', 'outstanding'])) {
            return;
        }
        $invoice->saveQuietly();

        if ($before !== round((float) $invoice->dp_applied, 2) && ! $invoice->trashed()) {
            $invoice->logActivity('updated', $rows
                ? 'Potongan DP: '.collect($rows)->map(fn ($row) => $row['number'].' '.currency_symbol().number_format($row['amount'], 0, ',', '.'))->implode(', ')
                : 'Potongan DP dikembalikan.');
        }
    }

    /** Bulan ke-n kontrak dari label "Bulan n". */
    public function monthOf(Invoice $invoice): int
    {
        return preg_match('/^Bulan (\d+)$/', (string) $invoice->period_invoice, $match) ? (int) $match[1] : 0;
    }
}
