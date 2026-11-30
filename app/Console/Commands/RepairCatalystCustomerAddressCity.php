<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * DR 30 Nov 2026: customer hasil import Catalyst - alamat dobel (Address1/2 digabung dengan
 * alamat MsCustAddress) dan City kosong (city_id tak pernah diisi). Memperbaiki data yang sudah
 * diimport tanpa import ulang. Alamat yang sudah diubah di KGI tidak disentuh.
 * Jalankan SESUDAH migrate (kolom customers.city_id).
 */
class RepairCatalystCustomerAddressCity extends Command
{
    protected $signature = 'customers:repair-catalyst-address-city {--apply : Tulis ke database (default: dry-run)}';

    protected $description = 'Perbaiki alamat dobel & City kosong customer hasil import Catalyst (dry-run default)';

    public function handle(CatalystMasterDataImporter $importer): int
    {
        if (! Schema::hasColumn('customers', 'city_id')) {
            $this->error('Kolom customers.city_id belum ada - jalankan php artisan migrate --force dulu.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $stats = $importer->repairImportedCustomerAddressAndCity($apply);

        $this->line($apply ? '<info>APPLY selesai.</info>' : '<comment>DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.</comment>');
        $this->table(['item', 'jumlah'], [
            ['baris MsCustomer', $stats['source_rows']],
            ['customer ada di KGI', $stats['mapped']],
            ['alamat dobel diperbaiki', $stats['address_fixed']],
            ['alamat sudah diubah di KGI (dibiarkan)', $stats['address_edited_in_kgi']],
            ['City diisi', $stats['city_filled']],
            ['City tidak ketemu di master wilayah', $stats['city_unresolved']],
        ]);

        return self::SUCCESS;
    }
}
