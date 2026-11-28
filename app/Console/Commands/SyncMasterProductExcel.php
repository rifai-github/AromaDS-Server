<?php

namespace App\Console\Commands;

use App\Services\Imports\MasterProductExcel\MasterProductExcelSync;
use App\Services\Imports\MasterProductExcel\MasterProductWorkbook;
use Illuminate\Console\Command;

/**
 * Terapkan Excel Master Product klien yang diperbarui (mis. "Master Product-281126.xlsx") ke tabel
 * master yang sudah ada sebagai upsert: id lama dipertahankan, tidak ada yang dihapus, editan
 * manual di DB dipertahankan kecuali klien mengubah nilai itu antara Excel lama (--old) dan baru.
 * Dry-run secara default. Aturan rinci: MasterProductExcelSync.
 */
class SyncMasterProductExcel extends Command
{
    protected $signature = 'master-data:sync-product-excel
        {file : Excel Master Product terbaru dari klien}
        {--old= : Excel Master Product sebelumnya (dasar seed) untuk menentukan apa yang diubah klien}
        {--apply : Tulis perubahan (default dry-run)}
        {--report= : Tulis laporan lengkap ke path ini (.csv atau .md)}
        {--material-alias=* : Petakan Material sheet Rental ke kategori, "REFILL=Fragrance" atau "E2K750:REFILL=Refill Enzyme"}
        {--variant-brand=* : Brand line untuk variant produk baru yang Brand Line-nya kosong, "Green Atmosphere=Artisan"}
        {--service-frequency= : Kode rental_service_frequencies untuk rental baru (default: yang terbanyak dipakai rental Excel)}
        {--user= : users.id untuk created_by/updated_by}
        {--no-link-materials : Jangan isi rental_detail_materials untuk baris BOM / produk baru}
        {--limit=40 : Jumlah baris per bagian yang ditampilkan di layar}';

    protected $description = 'Sinkronkan Excel Master Product klien ke master produk/rental yang sudah ada (dry-run default)';

    public function handle(MasterProductExcelSync $sync): int
    {
        $apply = (bool) $this->option('apply');

        try {
            $new = MasterProductWorkbook::fromFile($this->argument('file'));
            $old = $this->option('old') ? MasterProductWorkbook::fromFile($this->option('old')) : null;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $sync->configure([
            'material_aliases' => $this->pairs($this->option('material-alias')),
            'variant_brands' => $this->pairs($this->option('variant-brand')),
            'service_frequency' => $this->option('service-frequency'),
            'user_id' => $this->option('user'),
            'link_materials' => ! $this->option('no-link-materials'),
        ]);

        $this->info(($apply ? 'APPLY' : 'DRY-RUN').": {$new->source}"
            .' ('.count($new->products).' produk, '.count($new->rentals).' rental, '
            .array_sum(array_map(fn ($r) => count($r['rows']), $new->rentals)).' baris BOM, '
            .count($new->structure).' node struktur)'
            .($old ? " vs Excel lama {$old->source}" : ''));

        $summary = $sync->plan($new, $old);
        $report = $sync->report();

        $rows = [];
        foreach ($summary as $section => $actions) {
            foreach ($actions as $action => $count) {
                $rows[] = [$section, $action, $count];
            }
        }
        $this->table(['Bagian', 'Aksi', 'Jumlah'], $rows);
        $this->table(['Tulis', 'Jumlah'], collect($sync->writes())->map(fn ($v, $k) => [$k, $v])->values()->all());

        $limit = max(0, (int) $this->option('limit'));
        foreach (collect($report)->groupBy(fn ($e) => $e['section'].' / '.$e['action']) as $group => $entries) {
            $this->line('');
            $this->line("<comment>{$group}</comment> ({$entries->count()})");
            foreach ($entries->take($limit) as $entry) {
                $this->line("  {$entry['key']}: {$entry['detail']}");
            }
            if ($entries->count() > $limit) {
                $this->line('  ... '.($entries->count() - $limit).' baris lain (lihat --report).');
            }
        }

        if ($path = $this->option('report')) {
            $this->writeReport($path, $report, $summary, $sync->writes(), $new, $old, $apply);
            $this->info("Laporan ditulis ke {$path}");
        }

        if (! $apply) {
            $this->comment('Tidak ada yang ditulis. Jalankan ulang dengan --apply untuk menerapkan.');

            return self::SUCCESS;
        }

        $stats = $sync->apply();
        $this->table(['Tabel', 'Baris'], collect($stats)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info('Selesai (satu transaksi).');

        return self::SUCCESS;
    }

    /** @return array<string, string> */
    private function pairs(array $values): array
    {
        $pairs = [];
        foreach ($values as $value) {
            if (! str_contains((string) $value, '=')) {
                $this->warn("Diabaikan (format KUNCI=NILAI): {$value}");

                continue;
            }
            [$from, $to] = array_map('trim', explode('=', (string) $value, 2));
            $pairs[$from] = $to;
        }

        return $pairs;
    }

    private function writeReport(string $path, array $report, array $summary, array $writes, MasterProductWorkbook $new, ?MasterProductWorkbook $old, bool $apply): void
    {
        $dir = dirname($path);
        if ($dir !== '' && ! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if (str_ends_with(strtolower($path), '.csv')) {
            $handle = fopen($path, 'w');
            fputcsv($handle, ['section', 'action', 'key', 'detail']);
            foreach ($report as $entry) {
                fputcsv($handle, [$entry['section'], $entry['action'], $entry['key'], $entry['detail']]);
            }
            fclose($handle);

            return;
        }

        $md = ['# Sync Master Product Excel - '.($apply ? 'APPLY' : 'DRY-RUN'), '',
            '- File baru: `'.$new->source.'`', '- Excel lama: '.($old ? '`'.$old->source.'`' : '(tidak ada)'),
            '- Waktu: '.now()->toDateTimeString(), '', '## Ringkasan', '', '| Bagian | Aksi | Jumlah |', '|---|---|---|'];
        foreach ($summary as $section => $actions) {
            foreach ($actions as $action => $count) {
                $md[] = "| {$section} | {$action} | {$count} |";
            }
        }
        $md[] = '';
        $md[] = '| Tulis | Jumlah |';
        $md[] = '|---|---|';
        foreach ($writes as $label => $count) {
            $md[] = "| {$label} | {$count} |";
        }
        foreach (collect($report)->groupBy(fn ($e) => $e['section'].' / '.$e['action']) as $group => $entries) {
            $md[] = '';
            $md[] = "## {$group} ({$entries->count()})";
            $md[] = '';
            $md[] = '| Kunci | Keterangan |';
            $md[] = '|---|---|';
            foreach ($entries as $entry) {
                $md[] = '| '.str_replace('|', '\\|', $entry['key']).' | '.str_replace('|', '\\|', $entry['detail']).' |';
            }
        }
        file_put_contents($path, implode("\n", $md)."\n");
    }
}
