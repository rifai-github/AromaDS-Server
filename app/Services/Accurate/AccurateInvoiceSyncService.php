<?php

namespace App\Services\Accurate;

use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox for ERP -> Accurate sales invoices.
 *
 * Approving an invoice only writes a pending row here; the scheduler
 * (accurate:push-invoices) does the HTTP work, so an Accurate outage can never
 * block or roll back an approval, and no queue worker is needed.
 */
class AccurateInvoiceSyncService
{
    public function __construct(
        private readonly AccurateClient $client,
        private readonly AccurateInvoicePayloadBuilder $builder,
        private readonly AccurateCustomerService $customers,
    ) {}

    public static function pushActive(): bool
    {
        return (bool) config('accurate.enabled') && (bool) config('accurate.push_enabled');
    }

    /**
     * Queue an invoice for sending. Returns null when the integration is off,
     * the invoice still waits for its faktur pajak, it is a CI that cuts a DP
     * (the DP itself is already in Accurate), or it is outside the cut-off
     * date (unless $manual).
     */
    public function enqueue(Invoice $invoice, ?int $userId = null, bool $manual = false): ?AccurateInvoiceSync
    {
        if (! self::pushActive() || ! Schema::hasTable('accurate_invoice_syncs') || self::waitingForFaktur($invoice) || $invoice->isDpServiceInvoice()) {
            return null;
        }

        if (! $manual && $this->beforeCutOff($invoice)) {
            return null;
        }

        $sync = AccurateInvoiceSync::firstOrNew(['invoice_id' => $invoice->id]);
        $sync->fill([
            'invoice_number' => $invoice->invoice_number,
            'status' => AccurateInvoiceSync::STATUS_PENDING,
            'last_error' => null,
            'next_attempt_at' => now(),
            'queued_by' => $userId,
        ]);

        if ($manual) {
            $sync->attempts = 0;
        }

        $sync->save();

        return $sync;
    }

    /**
     * Client rule (training 9 Dec 2026): an invoice with PPN goes to Accurate
     * only after its CoreTax faktur pajak is imported. Invoices without PPN
     * never get a faktur, so they are sent on approve.
     */
    public static function waitingForFaktur(Invoice $invoice): bool
    {
        return $invoice->requiresFakturPajak() && blank($invoice->coretax_faktur_number);
    }

    /**
     * Invoice kembali ke Draft (Unapprove). Antrean yang belum terkirim dihentikan supaya draft
     * tidak masuk Accurate; yang sudah terkirim dibiarkan - approve ulang mengirim ulang
     * (mengganti baris invoice yang sama di Accurate).
     */
    public function markUnapproved(Invoice $invoice): void
    {
        if (! Schema::hasTable('accurate_invoice_syncs')) {
            return;
        }

        AccurateInvoiceSync::where('invoice_id', $invoice->id)
            ->whereNull('accurate_id')
            ->whereIn('status', [AccurateInvoiceSync::STATUS_PENDING, AccurateInvoiceSync::STATUS_FAILED])
            ->update([
                'status' => AccurateInvoiceSync::STATUS_SKIPPED,
                'last_error' => 'Invoice di-unapprove (kembali ke Draft) sebelum terkirim ke Accurate.',
                'next_attempt_at' => null,
            ]);
    }

    /**
     * Called after an invoice is cancelled in ERP. An invoice already in
     * Accurate is flagged for manual removal there; never deleted automatically.
     */
    public function markCancelled(Invoice $invoice): void
    {
        if (! Schema::hasTable('accurate_invoice_syncs')) {
            return;
        }

        $sync = AccurateInvoiceSync::where('invoice_id', $invoice->id)->first();
        if (! $sync) {
            return;
        }

        if ($sync->accurate_id) {
            $sync->update([
                'status' => AccurateInvoiceSync::STATUS_CANCEL_REQUIRED,
                'last_error' => 'Invoice dibatalkan di ERP setelah masuk Accurate. Hapus/batalkan manual di Accurate.',
                'next_attempt_at' => null,
            ]);
            $invoice->logActivity('updated', 'Invoice batal di ERP, tapi sudah ada di Accurate ('.($sync->accurate_number ?: $sync->accurate_id).'): perlu dihapus manual di Accurate.');

            return;
        }

        $sync->update([
            'status' => AccurateInvoiceSync::STATUS_SKIPPED,
            'last_error' => 'Invoice dibatalkan sebelum terkirim ke Accurate.',
            'next_attempt_at' => null,
        ]);
    }

    /**
     * Send every pending/failed row whose retry time has come.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function pushDue(?int $limit = null): array
    {
        $summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        $rows = AccurateInvoiceSync::query()
            ->whereIn('status', [AccurateInvoiceSync::STATUS_PENDING, AccurateInvoiceSync::STATUS_FAILED])
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', now())
            ->where('attempts', '<', max((int) config('accurate.max_attempts', 8), 1))
            ->orderBy('next_attempt_at')
            ->limit($limit ?? max((int) config('accurate.push_batch_size', 50), 1))
            ->get();

        foreach ($rows as $sync) {
            $result = $this->push($sync);
            $summary[$result]++;
        }

        return $summary;
    }

    /**
     * @return 'sent'|'failed'|'skipped'
     */
    public function push(AccurateInvoiceSync $sync): string
    {
        $invoice = Invoice::find($sync->invoice_id);

        if (! $invoice) {
            $sync->update(['status' => AccurateInvoiceSync::STATUS_SKIPPED, 'last_error' => 'Invoice tidak ditemukan (terhapus).', 'next_attempt_at' => null]);

            return 'skipped';
        }

        if ($invoice->invoice_status === Invoice::STATUS_CANCELLED) {
            $this->markCancelled($invoice);

            return 'skipped';
        }

        if ($invoice->invoice_status === Invoice::STATUS_DRAFT) {
            $sync->update(['status' => AccurateInvoiceSync::STATUS_SKIPPED, 'last_error' => 'Invoice kembali ke Draft; tidak dikirim.', 'next_attempt_at' => null]);

            return 'skipped';
        }

        if ($invoice->isDpServiceInvoice()) {
            $sync->update(['status' => AccurateInvoiceSync::STATUS_SKIPPED, 'last_error' => 'Invoice CI pemotong DP tidak dikirim ke Accurate.', 'next_attempt_at' => null]);

            return 'skipped';
        }

        $sync->attempts = (int) $sync->attempts + 1;

        try {
            $payload = $this->builder->build($invoice);

            $customerCreated = AccurateCustomerService::autoCreateActive()
                && $this->customers->ensure($invoice->customer);

            $accurateId = $sync->accurate_id ?: $this->findExistingId($payload['number'] ?? null);
            if ($accurateId) {
                $payload['id'] = (int) $accurateId;
                $payload['detailItem'] = $this->replaceExistingLines((int) $accurateId, $payload['detailItem']);
            }

            $response = $this->client->post('sales-invoice/save.do', $payload);
            $saved = is_array($response['r'] ?? null) ? $response['r'] : [];

            $accurateTotal = $this->numberOrNull($saved['totalAmount'] ?? null);
            $mismatch = $accurateTotal !== null
                && abs($accurateTotal - (float) $invoice->grand_total) > (float) config('accurate.total_tolerance', 1);

            $wasSent = $sync->status === AccurateInvoiceSync::STATUS_SENT || $sync->sent_at !== null;

            $sync->fill([
                'status' => AccurateInvoiceSync::STATUS_SENT,
                'invoice_number' => $invoice->invoice_number,
                'accurate_id' => $saved['id'] ?? $accurateId,
                'accurate_number' => $saved['number'] ?? ($payload['number'] ?? $sync->accurate_number),
                'accurate_total' => $accurateTotal,
                'total_mismatch' => $mismatch,
                'last_error' => $mismatch
                    ? 'Total di Accurate ('.number_format($accurateTotal, 2, ',', '.').') beda dengan ERP ('.number_format((float) $invoice->grand_total, 2, ',', '.').').'
                    : null,
                'next_attempt_at' => null,
                'sent_at' => now(),
            ])->save();

            $invoice->logActivity(
                'updated',
                ($wasSent ? 'Invoice diperbarui di Accurate' : 'Invoice terkirim ke Accurate')
                    .' (no. '.($sync->accurate_number ?: '-').').'
                    .($customerCreated ? ' Customer '.$payload['customerNo'].' dibuat otomatis di Accurate.' : '')
                    .($mismatch ? ' Perhatian: total Accurate beda dengan ERP.' : '')
            );

            return 'sent';
        } catch (\Throwable $e) {
            $retryable = ! ($e instanceof AccurateException) || $e->isRetryable();

            $sync->fill([
                'status' => AccurateInvoiceSync::STATUS_FAILED,
                'last_error' => mb_substr($e->getMessage(), 0, 2000),
                'next_attempt_at' => $retryable ? $this->nextAttemptAt((int) $sync->attempts) : null,
            ])->save();

            Log::warning('Accurate invoice push failed', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'attempts' => $sync->attempts,
                'retryable' => $retryable,
                'error' => $e->getMessage(),
            ]);

            return 'failed';
        }
    }

    /**
     * Accurate has no idempotency key. If an earlier attempt saved the invoice
     * but its response was lost, find it by number so we update instead of
     * creating a duplicate.
     */
    private function findExistingId(?string $number): ?int
    {
        if ($number === null || $number === '') {
            return null;
        }

        $response = $this->client->get('sales-invoice/list.do', [
            'fields' => 'id,number',
            'filter.number.op' => 'EQUAL',
            'filter.number.val' => $number,
        ]);

        foreach ((array) ($response['d'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['number'] ?? '') === $number && ! empty($row['id'])) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /**
     * save.do with an invoice id ADDS every detailItem without a line id, so a
     * resend used to double the invoice. Reuse the existing line ids in order
     * and delete the leftovers, all in the same (atomic) save.
     */
    private function replaceExistingLines(int $accurateId, array $lines): array
    {
        $response = $this->client->get('sales-invoice/detail.do', ['id' => $accurateId]);

        $existingIds = [];
        foreach ((array) ($response['d']['detailItem'] ?? []) as $row) {
            if (is_array($row) && ! empty($row['id'])) {
                $existingIds[] = (int) $row['id'];
            }
        }

        foreach ($lines as $i => $line) {
            if (isset($existingIds[$i])) {
                $lines[$i] = ['id' => $existingIds[$i]] + $line;
            }
        }

        foreach (array_slice($existingIds, count($lines)) as $id) {
            $lines[] = ['id' => $id, '_status' => 'delete'];
        }

        return $lines;
    }

    private function beforeCutOff(Invoice $invoice): bool
    {
        $cutOff = config('accurate.send_from_date');
        if (blank($cutOff) || ! $invoice->invoice_date) {
            return false;
        }

        try {
            return $invoice->invoice_date->lt(Carbon::parse($cutOff)->startOfDay());
        } catch (\Throwable) {
            return false;
        }
    }

    private function nextAttemptAt(int $attempts): Carbon
    {
        // 5, 10, 20, 40 ... minutes, capped at 6 hours.
        $minutes = min(5 * (2 ** max($attempts - 1, 0)), 360);

        return now()->addMinutes($minutes);
    }

    private function numberOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
