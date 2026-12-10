<?php

namespace App\Console\Commands;

use App\Models\Finance\BillingGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * DR 10 Des 2026 10.32 (MKS-CA/26-12/0003): billing group dari Contract Wizard dulu tersimpan tanpa
 * Alamat Penagihan (pic_address), sehingga invoice memakai alamat customer (= alamat pajak).
 * Isi dengan alamat gedung pertama billing group itu. Invoice yang sudah terbit tidak disentuh.
 */
class FillBillingGroupAddressFromBuilding extends Command
{
    protected $signature = 'billing-groups:fill-address-from-building {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Isi Alamat Penagihan billing group yang kosong dengan alamat gedung pertamanya';

    public function handle(): int
    {
        $groups = BillingGroup::with('contract:id,contract_number')
            ->where(fn ($q) => $q->whereNull('pic_address')->orWhere('pic_address', ''))
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($groups as $group) {
            $address = DB::table('billing_group_buildings')
                ->join('buildings', 'buildings.id', '=', 'billing_group_buildings.building_id')
                ->where('billing_group_buildings.billing_group_id', $group->id)
                ->orderBy('billing_group_buildings.id')
                ->value('buildings.address');
            $address = trim((string) $address);

            $rows[] = [$group->id, $group->contract->contract_number ?? '-', $address !== '' ? $address : '(gedung tanpa alamat - dilewati)'];

            if ($address !== '' && $this->option('apply')) {
                $group->forceFill(['pic_address' => $address])->saveQuietly();
            }
        }

        $this->table(['BG', 'Kontrak', 'Alamat Penagihan baru'], $rows);
        $this->info(count($rows).' billing group tanpa Alamat Penagihan.');
        $this->line($this->option('apply') ? 'Diterapkan.' : 'Dry-run: belum ada yang ditulis. Ulangi dengan --apply.');

        return self::SUCCESS;
    }
}
