<?php

namespace App\Console\Commands;

use App\Services\Imports\CustomerContactExcel\CustomerContactExcelImporter;
use Illuminate\Console\Command;

/**
 * Pak Hengky 30 Nov 2026: ganti seluruh kontak customer dari Contact-261130.xlsx (sheet
 * ContactImport). Lihat CustomerContactExcelImporter untuk aturannya.
 */
class ImportCustomerContactsExcel extends Command
{
    protected $signature = 'customer-contacts:import-excel
                            {file : Path file Excel (Contact-261130.xlsx)}
                            {--sheet=ContactImport : Nama sheet}
                            {--apply : Hapus kontak lama dan tulis kontak dari Excel}';

    protected $description = 'Ganti kontak customer dari Excel klien + master option Contact Title';

    public function handle(CustomerContactExcelImporter $importer): int
    {
        ini_set('memory_limit', '-1');
        $apply = (bool) $this->option('apply');

        $rows = $importer->readRows((string) $this->argument('file'), (string) $this->option('sheet'));
        $stats = $importer->run($rows, $apply);

        $this->table(['keterangan', 'jumlah'], [
            ['baris Excel', $stats['excel_rows']],
            ['kontak (1 per customer + nama)', $stats['contacts']],
            ['baris dilewati: kode customer tidak ada di KGI', $stats['missing_customer_rows'].' ('.$stats['missing_customer_codes'].' kode)'],
            ['kontak lama yang dihapus (soft delete)', $stats['old_contacts']],
            ['jabatan (setelah beda huruf besar/kecil disatukan)', $stats['titles']],
            ['jabatan baru di master option Contact Title', $stats['new_titles']],
            ['TTD kontrak / kontak utama / job advice tersambung ulang', $stats['links_relinked']],
            ['... dikosongkan (nama tidak ada di Excel)', $stats['links_cleared']],
        ]);

        if ($stats['missing_customers'] !== []) {
            arsort($stats['missing_customers']);
            $this->line('Contoh kode customer tidak ditemukan: '.implode(', ', array_slice(array_keys($stats['missing_customers']), 0, 15)));
        }

        $this->info($apply ? 'APPLY selesai.' : 'DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.');

        return self::SUCCESS;
    }
}
