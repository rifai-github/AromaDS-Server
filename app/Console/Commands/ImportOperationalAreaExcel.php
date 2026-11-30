<?php

namespace App\Console\Commands;

use App\Services\Imports\OperationalAreaExcel\OperationalAreaExcelImporter;
use Illuminate\Console\Command;

/**
 * Isi ulang Operational Area (peta Cabang -> Kota) dari Excel klien, sheet "Import".
 * Default dry-run; --apply mengganti seluruh isi operational_areas dalam satu transaksi.
 */
class ImportOperationalAreaExcel extends Command
{
    protected $signature = 'operational-areas:import-excel
        {file : Path ke "Operational Area-*.xlsx"}
        {--sheet=Import : Nama sheet yang dibaca}
        {--apply : Tulis ke database (default: dry-run)}
        {--user= : ID user pencatat (default: user ber-id terkecil)}
        {--report= : Tulis daftar area hasil pencocokan ke file .csv}';

    protected $description = 'Ganti Operational Area (Cabang -> Kota) dari Excel klien (dry-run default)';

    public function handle(): int
    {
        $rows = OperationalAreaExcelImporter::readFile($this->argument('file'), (string) $this->option('sheet'));
        $apply = (bool) $this->option('apply');
        $importer = new OperationalAreaExcelImporter;
        $summary = $importer->run($rows, $apply, $this->option('user') ? (int) $this->option('user') : null);

        $this->line($apply
            ? '<info>APPLY selesai - isi operational_areas sudah diganti (satu transaksi).</info>'
            : '<comment>DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.</comment>');

        $this->table(['item', 'nilai'], [
            ['baris Excel', $summary['rows']],
            ['area (kota) hasil', $summary['areas_planned']],
            ['area sebelumnya', $summary['areas_existing']],
            ['tetap', $summary['kept']],
            ['baru', $summary['added']],
            ['dihapus', $summary['removed']],
            ['per cabang', collect($summary['branches'])->map(fn ($count, $code) => "{$code}: {$count}")->implode(', ')],
        ]);

        if ($importer->expanded()) {
            $this->line('Kota yang di master wilayah KGI lebih dari satu (semua dimasukkan): '.count($importer->expanded()));
            foreach ($importer->expanded() as $line) {
                $this->line("  {$line}");
            }
        }

        if ($importer->problems()) {
            $this->warn('Masalah: '.count($importer->problems()));
            foreach ($importer->problems() as $line) {
                $this->line("  {$line}");
            }
        }

        if ($path = $this->option('report')) {
            $handle = fopen($path, 'w');
            fputcsv($handle, ['branch_code', 'city_id', 'city', 'province_id', 'province']);
            foreach ($importer->planned() as $area) {
                fputcsv($handle, [$area['branch_code'], $area['city_id'], $area['city'], $area['province_id'], $area['province']]);
            }
            fclose($handle);
            $this->info("Laporan ditulis ke {$path}");
        }

        return self::SUCCESS;
    }
}
