<?php

namespace App\Console\Commands;

use App\Models\Finance\AccurateInvoiceSync;
use App\Models\Finance\Invoice;
use App\Services\Accurate\AccurateInvoiceSyncService;
use Illuminate\Console\Command;

class AccuratePushInvoices extends Command
{
    protected $signature = 'accurate:push-invoices
                            {--invoice= : Kirim satu invoice (nomor invoice) sekarang, abaikan cut-off & jadwal retry}
                            {--limit= : Maksimum invoice per run}';

    protected $description = 'Kirim invoice approved yang mengantre ke Accurate Online (outbox accurate_invoice_syncs)';

    public function handle(AccurateInvoiceSyncService $service): int
    {
        if (! AccurateInvoiceSyncService::pushActive()) {
            $this->warn('Integrasi Accurate (push) nonaktif: set ACCURATE_ENABLED=true dan ACCURATE_PUSH_ENABLED=true.');

            return self::SUCCESS;
        }

        if ($number = $this->option('invoice')) {
            $invoice = Invoice::where('invoice_number', $number)->first();
            if (! $invoice) {
                $this->error("Invoice {$number} tidak ditemukan.");

                return self::FAILURE;
            }

            $sync = $service->enqueue($invoice, null, true);
            if (! $sync) {
                $this->warn("{$number}: tidak dikirim (masih menunggu Faktur Pajak, atau invoice CI yang sudah tertutup DP).");

                return self::SUCCESS;
            }
            $result = $service->push($sync);
            $sync->refresh();
            $this->line("{$number}: {$result}".($sync->last_error ? ' — '.$sync->last_error : ''));

            return $result === 'failed' ? self::FAILURE : self::SUCCESS;
        }

        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $summary = $service->pushDue($limit);

        $this->info(sprintf('Terkirim: %d, gagal: %d, dilewati: %d', $summary['sent'], $summary['failed'], $summary['skipped']));

        $stuck = AccurateInvoiceSync::where('status', AccurateInvoiceSync::STATUS_FAILED)
            ->where('attempts', '>=', max((int) config('accurate.max_attempts', 8), 1))
            ->count();
        if ($stuck > 0) {
            $this->warn("{$stuck} invoice gagal dan sudah mencapai batas retry; perlu dicek dan dikirim ulang manual.");
        }

        return self::SUCCESS;
    }
}
