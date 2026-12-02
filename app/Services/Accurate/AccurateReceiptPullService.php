<?php

namespace App\Services\Accurate;

use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\AccurateReceipt;
use App\Models\Finance\Invoice;
use App\Services\Finance\CommissionCalculationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pulls Sales Receipts (pelunasan) entered in Accurate back into ERP.
 *
 * Polls sales-receipt/list.do by lastUpdate, reads each receipt's detail, and
 * stores one accurate_receipts row per (receipt, invoice) — upserted, so the
 * same receipt read twice never counts twice.
 *
 * Invoice payment is then recomputed as the SUM of its Accurate receipt rows.
 * ERP only ever RAISES total_paid from that sum (it never lowers it): payments
 * recorded in ERP itself (VA webhook, bank receipt verification) are usually
 * also entered in Accurate, so taking the larger of the two avoids counting the
 * same money twice. A lower Accurate sum is flagged as payment_mismatch.
 */
class AccurateReceiptPullService
{
    public const CURSOR_KEY = 'receipts_last_update';

    public function __construct(private readonly AccurateClient $client) {}

    public static function pullActive(): bool
    {
        return (bool) config('accurate.enabled') && (bool) config('accurate.pull_enabled');
    }

    /**
     * @return array{receipts: int, lines: int, invoices_updated: int, unmatched: int}
     */
    public function pull(): array
    {
        $summary = ['receipts' => 0, 'lines' => 0, 'invoices_updated' => 0, 'unmatched' => 0];

        $runStartedAt = now('Asia/Jakarta');
        $from = $this->cursor()->copy()->subMinutes(max((int) config('accurate.receipt_overlap_minutes', 10), 0));
        $maxSeen = null;
        $touchedInvoiceIds = [];

        $page = 1;
        do {
            $response = $this->client->get('sales-receipt/list.do', [
                'fields' => 'id,number,lastUpdate',
                'filter.lastUpdate.op' => 'GREATER_EQUAL_THAN',
                'filter.lastUpdate.val' => $from->format('d/m/Y H:i:s'),
                'sp.page' => $page,
                'sp.pageSize' => max((int) config('accurate.receipt_page_size', 100), 1),
                'sp.sort' => 'id|asc',
            ]);

            $rows = array_values(array_filter((array) ($response['d'] ?? []), 'is_array'));

            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    continue;
                }

                $detail = $this->client->get('sales-receipt/detail.do', ['id' => $row['id']]);
                $result = $this->storeReceipt(is_array($detail['d'] ?? null) ? $detail['d'] : []);

                $summary['receipts']++;
                $summary['lines'] += $result['lines'];
                $summary['unmatched'] += $result['unmatched'];
                $touchedInvoiceIds = array_merge($touchedInvoiceIds, $result['invoice_ids']);

                $updatedAt = $this->parseDateTime($row['lastUpdate'] ?? null);
                if ($updatedAt && (! $maxSeen || $updatedAt->gt($maxSeen))) {
                    $maxSeen = $updatedAt;
                }
            }

            $pageCount = (int) ($response['sp']['pageCount'] ?? 1);
            $page++;
        } while ($rows !== [] && $page <= $pageCount);

        foreach (array_unique($touchedInvoiceIds) as $invoiceId) {
            if ($this->applyToInvoice((int) $invoiceId)) {
                $summary['invoices_updated']++;
            }
        }

        // If Accurate did not return lastUpdate, fall back to when this run began.
        $newCursor = $maxSeen ?? ($summary['receipts'] > 0 ? $runStartedAt : null);
        if ($newCursor) {
            $this->saveCursor($newCursor);
        }

        return $summary;
    }

    /**
     * Store one receipt's invoice lines.
     *
     * @return array{lines: int, unmatched: int, invoice_ids: int[]}
     */
    public function storeReceipt(array $receipt): array
    {
        $result = ['lines' => 0, 'unmatched' => 0, 'invoice_ids' => []];

        $receiptId = (int) ($receipt['id'] ?? 0);
        if ($receiptId <= 0) {
            return $result;
        }

        $transDate = $this->parseDate($receipt['transDate'] ?? null);
        $customerNo = $receipt['customer']['customerNo'] ?? $receipt['customerNo'] ?? $receipt['customer']['no'] ?? null;
        $seenNumbers = [];

        foreach ((array) ($receipt['detailInvoice'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $number = $this->lineInvoiceNumber($line);
            $amount = $this->lineAmount($line);
            if ($number === null || $amount === null) {
                continue;
            }

            $invoiceId = $this->matchInvoiceId($number);
            $previousInvoiceId = AccurateReceipt::where('accurate_receipt_id', $receiptId)->where('invoice_number', $number)->value('invoice_id');

            AccurateReceipt::updateOrCreate(
                ['accurate_receipt_id' => $receiptId, 'invoice_number' => $number],
                [
                    'receipt_number' => $receipt['number'] ?? null,
                    'trans_date' => $transDate,
                    'customer_no' => is_scalar($customerNo) ? (string) $customerNo : null,
                    'invoice_id' => $invoiceId,
                    'amount' => $amount,
                ]
            );

            $seenNumbers[] = $number;
            $result['lines']++;

            if ($invoiceId) {
                $result['invoice_ids'][] = $invoiceId;
            } else {
                $result['unmatched']++;
            }

            if ($previousInvoiceId && $previousInvoiceId !== $invoiceId) {
                $result['invoice_ids'][] = (int) $previousInvoiceId;
            }
        }

        // Lines removed from the receipt in Accurate since the last read.
        $removed = AccurateReceipt::where('accurate_receipt_id', $receiptId)
            ->when($seenNumbers !== [], fn ($q) => $q->whereNotIn('invoice_number', $seenNumbers))
            ->get();
        foreach ($removed as $row) {
            if ($row->invoice_id) {
                $result['invoice_ids'][] = (int) $row->invoice_id;
            }
            $row->delete();
        }

        return $result;
    }

    /**
     * Recompute one invoice's payment from its Accurate receipts.
     * Returns true when ERP total_paid/outstanding/status changed.
     */
    public function applyToInvoice(int $invoiceId): bool
    {
        $paidInvoice = null;

        $changed = DB::transaction(function () use ($invoiceId, &$paidInvoice) {
            $invoice = Invoice::lockForUpdate()->find($invoiceId);
            if (! $invoice) {
                return false;
            }

            $accuratePaid = round((float) AccurateReceipt::where('invoice_id', $invoiceId)->sum('amount'), 2);
            $currentPaid = round((float) $invoice->total_paid, 2);
            $grandTotal = round((float) $invoice->grand_total, 2);

            $sync = AccurateInvoiceSync::where('invoice_id', $invoiceId)->first();

            if ($invoice->invoice_status === Invoice::STATUS_CANCELLED) {
                $sync?->update(['accurate_paid_amount' => $accuratePaid, 'payment_mismatch' => $accuratePaid > 0]);

                return false;
            }

            if ($accuratePaid < $currentPaid - 0.009) {
                $sync?->update(['accurate_paid_amount' => $accuratePaid, 'payment_mismatch' => true]);

                return false;
            }

            $sync?->update(['accurate_paid_amount' => $accuratePaid, 'payment_mismatch' => false]);

            if ($accuratePaid <= $currentPaid + 0.009) {
                return false;
            }

            $outstanding = max(round($grandTotal - $accuratePaid, 2), 0);
            $becomesPaid = $outstanding <= 0.009 && $invoice->invoice_status !== Invoice::STATUS_PAID;

            $invoice->update(array_merge([
                'total_paid' => $accuratePaid,
                'outstanding' => $outstanding,
            ], $becomesPaid ? ['invoice_status' => Invoice::STATUS_PAID] : []));

            $invoice->logActivity(
                $becomesPaid ? 'paid' : 'updated',
                ($becomesPaid ? 'Invoice lunas dari pelunasan Accurate.' : 'Pembayaran sebagian dari Accurate.')
                    .' Total dibayar '.currency_symbol().' '.number_format($accuratePaid, 0, ',', '.')
                    .', sisa '.currency_symbol().' '.number_format($outstanding, 0, ',', '.').'.'
            );

            if ($becomesPaid) {
                $paidInvoice = $invoice;
            }

            return true;
        });

        // Outside the transaction, like the VA flow: a commission problem must
        // never roll back the payment update.
        if ($paidInvoice) {
            $this->triggerCommission($paidInvoice);
        }

        return $changed;
    }

    public function cursor(): Carbon
    {
        $value = DB::table('accurate_sync_states')->where('key', self::CURSOR_KEY)->value('value');

        if ($value) {
            try {
                return Carbon::parse($value, 'Asia/Jakarta');
            } catch (\Throwable) {
                // fall through to the initial look-back
            }
        }

        return now('Asia/Jakarta')->subDays(max((int) config('accurate.receipt_initial_lookback_days', 7), 0));
    }

    private function saveCursor(Carbon $value): void
    {
        DB::table('accurate_sync_states')->updateOrInsert(
            ['key' => self::CURSOR_KEY],
            ['value' => $value->format('Y-m-d H:i:s'), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    private function matchInvoiceId(string $number): ?int
    {
        $id = AccurateInvoiceSync::where('accurate_number', $number)->value('invoice_id')
            ?? Invoice::where('invoice_number', $number)->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Field names of detailInvoice[] in the detail response are not in the
     * public schema; accept the plausible shapes (confirm with accurate:check).
     */
    private function lineInvoiceNumber(array $line): ?string
    {
        $number = $line['invoice']['number'] ?? $line['invoiceNo'] ?? $line['invoiceNumber'] ?? $line['salesInvoice']['number'] ?? null;

        return is_scalar($number) && trim((string) $number) !== '' ? trim((string) $number) : null;
    }

    private function lineAmount(array $line): ?float
    {
        $amount = $line['paymentAmount'] ?? $line['amount'] ?? null;

        return is_numeric($amount) ? round((float) $amount, 2) : null;
    }

    private function triggerCommission(Invoice $invoice): void
    {
        try {
            $date = AccurateReceipt::where('invoice_id', $invoice->id)->max('trans_date') ?: now()->toDateString();
            $result = app(CommissionCalculationService::class)->calculateCommissionOnCashReceipt($invoice, $date);

            if (! ($result['success'] ?? false)) {
                Log::warning("Commission skipped for invoice {$invoice->invoice_number} (Accurate receipt): ".($result['message'] ?? '-'));
            }
        } catch (\Throwable $e) {
            Log::error("Commission failed for invoice {$invoice->invoice_number} (Accurate receipt): ".$e->getMessage());
        }
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d/m/Y', trim($value))->toDateString();
        } catch (\Throwable) {
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }
    }

    private function parseDateTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d/m/Y H:i:s', trim($value), 'Asia/Jakarta');
        } catch (\Throwable) {
            try {
                return Carbon::parse($value, 'Asia/Jakarta');
            } catch (\Throwable) {
                return null;
            }
        }
    }
}
