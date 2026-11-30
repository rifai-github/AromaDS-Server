<?php

namespace App\Console\Commands;

use App\Services\Finance\CustomerVirtualAccountProvisioner;
use Illuminate\Console\Command;

/**
 * Pak Hengky 30 Nov 2026: customer yang belum punya VA dibuatkan VA di Bank Payment Default VA.
 * Hal yang sama otomatis jalan di akhir step company_virtual_accounts import Catalyst.
 */
class GenerateMissingCustomerVirtualAccounts extends Command
{
    protected $signature = 'customers:generate-missing-virtual-accounts
                            {--limit= : Batasi jumlah customer}
                            {--apply : Buat VA}';

    protected $description = 'Buat VA untuk customer yang belum punya VA (Bank Payment Default VA)';

    public function handle(CustomerVirtualAccountProvisioner $provisioner): int
    {
        $apply = (bool) $this->option('apply');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $result = $provisioner->provision($apply, null, $limit);
        $bank = $result['bank_payment'];

        if ($bank) {
            $this->line(sprintf(
                'Bank Payment Default VA: #%d %s | prefix %s | length %s | range %s-%s',
                $bank->id,
                $bank->option_label,
                $bank->bank_va_number ?: '-',
                $bank->length ?: '-',
                $bank->start_number ?: '-',
                $bank->end_number ?: '-'
            ));
        }

        $created = $result['created'];
        $this->line('Customer tanpa VA: '.$result['pending'].' | '.($apply ? 'VA dibuat' : 'akan dibuat').': '.count($created));
        if ($created !== []) {
            $first = $created[0];
            $last = $created[count($created) - 1];
            $this->line("Nomor pertama: {$first['number']} ({$first['customer']})");
            $this->line("Nomor terakhir".($apply ? '' : ' (perkiraan)').": {$last['number']} ({$last['customer']})");
            $this->line('Panjang nomor: '.strlen($first['number']).' digit');
        }

        if ($result['error']) {
            $this->error($result['error']);
        }

        $this->info($apply ? 'APPLY selesai.' : 'DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk membuat VA.');

        return $result['error'] && ! $created ? self::FAILURE : self::SUCCESS;
    }
}
