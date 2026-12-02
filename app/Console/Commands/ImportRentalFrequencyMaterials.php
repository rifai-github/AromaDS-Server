<?php

namespace App\Console\Commands;

use App\Services\Imports\MasterProductExcel\RentalFrequencyMaterialImport;
use Illuminate\Console\Command;

/**
 * Pak Hengky 2 Des 2026: terapkan sheet "Frekuensi" (service frequency per rental) dan
 * "Allow-Default" (material allowed + default per rental) dari Excel Master Product ke
 * Master Rental yang sudah ada. Dry-run secara default. Aturan rinci: RentalFrequencyMaterialImport.
 */
class ImportRentalFrequencyMaterials extends Command
{
    protected $signature = 'master-rentals:import-frequency-materials
        {file : Excel Master Product yang berisi sheet Frekuensi dan Allow-Default}
        {--apply : Tulis perubahan (default dry-run)}
        {--user= : users.id untuk updated_by}
        {--limit=40 : Jumlah baris per bagian yang ditampilkan}';

    protected $description = 'Impor Frekuensi + Material Allowed/Default rental dari Excel Master Product (dry-run default)';

    public function handle(RentalFrequencyMaterialImport $import): int
    {
        try {
            $data = RentalFrequencyMaterialImport::readWorkbook($this->argument('file'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $this->info(($apply ? 'APPLY' : 'DRY-RUN').': '.count($data['frequency']).' baris Frekuensi, '.count($data['allow']).' baris Allow-Default');

        $summary = $import->plan($data);
        $this->table(['Ringkasan', 'Jumlah'], collect($summary)->map(fn ($v, $k) => [$k, $v])->values()->all());

        $limit = max(0, (int) $this->option('limit'));
        foreach (collect($import->report())->groupBy(fn ($e) => $e['section'].' / '.$e['action']) as $group => $entries) {
            $this->line('');
            $this->line("<comment>{$group}</comment> ({$entries->count()})");
            foreach ($entries->take($limit) as $entry) {
                $this->line("  {$entry['key']}: {$entry['detail']}");
            }
            if ($entries->count() > $limit) {
                $this->line('  ... '.($entries->count() - $limit).' baris lain (pakai --limit=1000 untuk semua).');
            }
        }

        if (! $apply) {
            $this->comment('Tidak ada yang ditulis. Jalankan ulang dengan --apply untuk menerapkan.');

            return self::SUCCESS;
        }

        $stats = $import->apply($this->option('user') ? (int) $this->option('user') : null);
        $this->table(['Tabel', 'Baris'], collect($stats)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info('Selesai (satu transaksi).');

        return self::SUCCESS;
    }
}
