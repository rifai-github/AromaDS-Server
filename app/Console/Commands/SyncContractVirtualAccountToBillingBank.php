<?php

namespace App\Console\Commands;

use App\Models\Contract;
use Illuminate\Console\Command;

/**
 * Tim 2 Des 2026 (MARS-CA/26-12/0001): contracts.virtual_account berisi VA customer di bank lain
 * (BII) padahal Billing Group kontrak memakai BCA. Perintah ini mengganti VA kontrak dengan VA
 * customer di bank Billing Group. Hanya kontrak yang VA-nya sudah terisi; kontrak tanpa VA
 * (mayoritas data Catalyst) tidak disentuh. Dry-run default.
 */
class SyncContractVirtualAccountToBillingBank extends Command
{
    protected $signature = 'contracts:sync-virtual-account-bank
        {--contract= : Hanya satu contract_number}
        {--apply : Tulis perubahan (default dry-run)}';

    protected $description = 'Samakan VA kontrak dengan VA customer di bank Billing Group (dry-run default)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $query = Contract::query()
            ->whereNotNull('virtual_account')
            ->where('virtual_account', '!=', '')
            ->whereHas('billingGroups', fn ($q) => $q->whereNotNull('bank_name')->where('bank_name', '!=', ''))
            ->orderBy('id');
        if ($number = $this->option('contract')) {
            $query->where('contract_number', $number);
        }

        $rows = [];
        $query->chunkById(200, function ($contracts) use (&$rows, $apply) {
            foreach ($contracts as $contract) {
                $target = $contract->virtualAccountForBillingBank();
                if (! $target || $target === $contract->virtual_account) {
                    continue;
                }

                $rows[] = [
                    $contract->contract_number,
                    $contract->contract_status ?? $contract->status,
                    $contract->virtual_account,
                    $target,
                    $contract->billingGroups->sortBy('id')->first()?->bank_name,
                ];

                if ($apply) {
                    $contract->syncVirtualAccountToBillingBank();
                }
            }
        });

        $this->info(($apply ? 'Diubah' : 'Akan diubah (dry-run)').': '.count($rows).' kontrak');
        if ($rows) {
            $this->table(['Kontrak', 'Status', 'VA sekarang', 'VA bank Billing Group', 'Bank'], $rows);
        }
        if (! $apply && $rows) {
            $this->line('Jalankan ulang dengan --apply untuk menyimpan.');
        }

        return self::SUCCESS;
    }
}
