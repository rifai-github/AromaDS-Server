<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Console\Command;

/**
 * Isi nomor kontrak lama per baris rental (detail SQ & Room & Rental kontrak) dari Catalyst untuk
 * data yang sudah diimport. Import Catalyst berikutnya mengisinya sendiri lewat step
 * quotation_details / contract_rentals; perintah ini hanya untuk data yang sudah ada.
 */
class BackfillOldContractNumbers extends Command
{
    protected $signature = 'contracts:backfill-old-contract-numbers {--apply : Tulis ke database (default: dry-run)}';

    protected $description = 'Isi old_contract_number baris SQ/kontrak hasil import dari Catalyst (dry-run default)';

    public function handle(CatalystMasterDataImporter $importer): int
    {
        $apply = (bool) $this->option('apply');
        $stats = $importer->backfillRentalOldContractNumbers($apply);

        $this->line($apply ? '<info>APPLY selesai.</info>' : '<comment>DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.</comment>');
        $this->table(['tabel', 'baris Catalyst ber-old contract', 'diisi/diubah', 'sudah sama', 'tidak ada di KGI'], collect($stats)->map(fn ($s, $table) => [
            $table, $s['with_old'], $s['updated'], $s['unchanged'], $s['unmapped'],
        ])->values()->all());

        return self::SUCCESS;
    }
}
