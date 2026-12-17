<?php

namespace App\Console\Commands;

use App\Models\Finance\BillingGroup;
use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Console\Command;

/**
 * DR 17 Des 2026 14.31: isi cabang Billing Group hasil import dari Catalyst (MsBillingGroup.Branch).
 * Hanya mengisi yang masih kosong, jadi pilihan manual tidak tertimpa. Billing Group buatan KGI
 * dibiarkan kosong = otomatis ikut alamat penagihan.
 */
class BackfillBillingGroupBranch extends Command
{
    protected $signature = 'billing-groups:backfill-branch {--apply : Simpan. Default dry-run}';

    protected $description = 'Isi cabang Billing Group Catalyst yang masih kosong';

    public function handle(CatalystMasterDataImporter $importer): int
    {
        $branches = $importer->billingGroupBranchIds();
        $counts = [];

        BillingGroup::query()->whereNull('branch_id')->whereNotNull('transaction_number')
            ->select('id', 'transaction_number')
            ->chunkById(1000, function ($groups) use ($branches, &$counts) {
                foreach ($groups->groupBy(fn ($group) => $branches[mb_strtoupper(trim($group->transaction_number))] ?? 0) as $branchId => $rows) {
                    $counts[$branchId] = ($counts[$branchId] ?? 0) + $rows->count();
                    if ($branchId && $this->option('apply')) {
                        BillingGroup::query()->whereKey($rows->modelKeys())->toBase()->update(['branch_id' => $branchId]);
                    }
                }
            });

        $codes = \App\Models\Branch::withTrashed()->pluck('code', 'id');
        $this->table(['Cabang', 'Billing Group'], collect($counts)->map(fn ($n, $id) => [$id ? ($codes[$id] ?? $id) : 'tidak ada di Catalyst (dilewati)', $n])->values()->all());
        $this->info($this->option('apply') ? 'Tersimpan.' : 'DRY-RUN, belum ada yang disimpan. Tambahkan --apply.');

        return self::SUCCESS;
    }
}
