<?php

namespace App\Console\Commands;

use App\Services\Accurate\AccurateReceiptPullService;
use Illuminate\Console\Command;

class AccuratePullReceipts extends Command
{
    protected $signature = 'accurate:pull-receipts';

    protected $description = 'Tarik pelunasan (Sales Receipt) dari Accurate Online dan perbarui pembayaran invoice ERP';

    public function handle(AccurateReceiptPullService $service): int
    {
        if (! AccurateReceiptPullService::pullActive()) {
            $this->warn('Integrasi Accurate (pull) nonaktif: set ACCURATE_ENABLED=true dan ACCURATE_PULL_ENABLED=true.');

            return self::SUCCESS;
        }

        try {
            $summary = $service->pull();
        } catch (\Throwable $e) {
            $this->error('Gagal menarik pelunasan Accurate: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Receipt dibaca: %d, baris invoice: %d, invoice diperbarui: %d, tidak cocok dengan invoice ERP: %d',
            $summary['receipts'],
            $summary['lines'],
            $summary['invoices_updated'],
            $summary['unmatched']
        ));

        return self::SUCCESS;
    }
}
