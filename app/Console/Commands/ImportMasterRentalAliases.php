<?php

namespace App\Console\Commands;

use App\Models\MasterOption;
use App\Models\MasterRental;
use App\Models\OptionDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Pak Hengky 3 Des 2026: kolom I "Category" sheet Rental (Excel Master Product-281126) adalah
 * Rental Alias tiap rental. Dulu sheet Rental hanya diimpor kolom A–F, jadi master_rentals.alias
 * kosong semua dan alias di step rental SQ tidak pernah terisi otomatis.
 *
 * Command ini mengisi master_rentals.alias dari kolom itu (cocok per ProductCode = rental_code)
 * dan memastikan tiap alias ada di Master Option "rental_alias". Dry-run secara default.
 */
class ImportMasterRentalAliases extends Command
{
    protected $signature = 'master-rentals:import-alias
        {file : Excel Master Product yang berisi sheet Rental (kolom ProductCode ... Category)}
        {--apply : Tulis perubahan (default dry-run)}
        {--user= : users.id untuk updated_by/created_by}
        {--limit=40 : Jumlah baris per bagian yang ditampilkan}';

    protected $description = 'Isi Rental Alias master rental dari kolom Category sheet Rental Excel Master Product (dry-run default)';

    public function handle(): int
    {
        try {
            $rows = self::readRentalAliasRows($this->argument('file'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $userId = $this->option('user') ? (int) $this->option('user') : null;
        $limit = max(0, (int) $this->option('limit'));

        $plan = self::plan($rows);
        $this->info(($apply ? 'APPLY' : 'DRY-RUN').': '.count($plan['aliases']).' rental code dengan alias di Excel');
        $this->table(['Ringkasan', 'Jumlah'], [
            ['Alias rental diisi/diubah', count($plan['updates'])],
            ['Alias rental sudah sama', $plan['unchanged']],
            ['Kode rental di Excel tak ada di master', count($plan['unknown'])],
            ['Kode rental dengan alias bentrok (dilewati)', count($plan['conflicts'])],
            ['Option rental_alias baru', count($plan['new_options'])],
            ['Option rental_alias diaktifkan ulang', count($plan['reactivate_options'])],
        ]);

        $show = function (string $title, array $lines) use ($limit) {
            if ($lines === []) {
                return;
            }
            $this->line('');
            $this->line("<comment>{$title}</comment> (".count($lines).')');
            foreach (array_slice($lines, 0, $limit) as $line) {
                $this->line('  '.$line);
            }
            if (count($lines) > $limit) {
                $this->line('  ... '.(count($lines) - $limit).' baris lain (pakai --limit=1000 untuk semua).');
            }
        };
        $show('Alias diisi/diubah', array_map(fn ($u) => "{$u['rental_code']}: ".($u['old'] ?? '(kosong)')." -> {$u['new']}", $plan['updates']));
        $show('Kode tak ditemukan', $plan['unknown']);
        $show('Alias bentrok', array_map(fn ($code, $values) => "{$code}: ".implode(' | ', $values), array_keys($plan['conflicts']), $plan['conflicts']));
        $show('Option baru', $plan['new_options']);
        $show('Option diaktifkan ulang', $plan['reactivate_options']);

        if (! $apply) {
            $this->comment('Tidak ada yang ditulis. Jalankan ulang dengan --apply untuk menerapkan.');

            return self::SUCCESS;
        }

        $stats = self::apply($plan, $userId);
        $this->table(['Perubahan', 'Baris'], collect($stats)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info('Selesai (satu transaksi).');

        return self::SUCCESS;
    }

    /**
     * Baris [rental_code, alias] dari sheet yang kolom A-nya "ProductCode" dan punya kolom "Category".
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    public static function readRentalAliasRows(string $path): array
    {
        if (! is_file($path)) {
            throw new \RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $sheets = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
        }
        $spreadsheet->disconnectWorksheets();

        return self::rowsFromSheets($sheets);
    }

    /**
     * @param  array<string, array<int, array<int, mixed>>>  $sheets
     * @return array<int, array{0: string, 1: ?string}>
     */
    public static function rowsFromSheets(array $sheets): array
    {
        $clean = fn ($v) => ($v = trim((string) $v)) === '' || in_array(strtolower($v), ['#n/a', 'n/a', 'null', '\\n'], true) ? null : $v;

        foreach ($sheets as $rows) {
            $header = array_map(fn ($v) => strtolower(trim((string) $v)), $rows[0] ?? []);
            $categoryIndex = array_search('category', $header, true);
            if (($header[0] ?? null) !== 'productcode' || ! in_array('namarental', $header, true) || $categoryIndex === false) {
                continue;
            }

            $result = [];
            foreach (array_slice($rows, 1) as $row) {
                if ($code = $clean($row[0] ?? null)) {
                    $result[] = [$code, $clean($row[$categoryIndex] ?? null)];
                }
            }

            return $result;
        }

        throw new \RuntimeException('Sheet Rental (kolom ProductCode, NamaRental, ..., Category) tidak ditemukan.');
    }

    /**
     * @param  array<int, array{0: string, 1: ?string}>  $rows
     */
    public static function plan(array $rows): array
    {
        $aliases = [];
        foreach ($rows as [$code, $alias]) {
            $key = strtoupper($code);
            $aliases[$key] ??= ['code' => $code, 'values' => []];
            if ($alias !== null) {
                $aliases[$key]['values'][$alias] = true;
            }
        }

        $rentals = MasterRental::query()->get(['id', 'rental_code', 'alias'])
            ->groupBy(fn ($rental) => strtoupper(trim((string) $rental->rental_code)));

        $plan = ['aliases' => [], 'updates' => [], 'unchanged' => 0, 'unknown' => [], 'conflicts' => [], 'new_options' => [], 'reactivate_options' => []];
        foreach ($aliases as $key => $entry) {
            $values = array_keys($entry['values']);
            if ($values === []) {
                continue;
            }
            if (count($values) > 1) {
                $plan['conflicts'][$entry['code']] = $values;

                continue;
            }
            $plan['aliases'][$key] = $values[0];

            $matched = $rentals->get($key);
            if (! $matched) {
                $plan['unknown'][] = $entry['code'];

                continue;
            }
            foreach ($matched as $rental) {
                if (trim((string) $rental->alias) === $values[0]) {
                    $plan['unchanged']++;
                } else {
                    $plan['updates'][] = ['id' => $rental->id, 'rental_code' => $rental->rental_code, 'old' => $rental->alias, 'new' => $values[0]];
                }
            }
        }

        $existing = OptionDetail::query()
            ->whereHas('masterOption', fn ($query) => $query->where('name', 'rental_alias'))
            ->get(['id', 'option_name', 'is_active'])
            ->groupBy(fn ($option) => trim((string) $option->option_name));
        foreach (array_unique(array_values($plan['aliases'])) as $alias) {
            $options = $existing->get($alias);
            if (! $options) {
                $plan['new_options'][] = $alias;
            } elseif (! $options->contains(fn ($option) => (bool) $option->is_active)) {
                $plan['reactivate_options'][] = $alias;
            }
        }

        return $plan;
    }

    public static function apply(array $plan, ?int $userId = null): array
    {
        $stats = ['master_rentals.alias' => 0, 'option_details baru' => 0, 'option_details aktif ulang' => 0];

        DB::transaction(function () use ($plan, $userId, &$stats) {
            foreach ($plan['updates'] as $update) {
                $stats['master_rentals.alias'] += MasterRental::query()->whereKey($update['id'])
                    ->update(array_filter(['alias' => $update['new'], 'updated_by' => $userId, 'updated_at' => now()], fn ($v) => $v !== null));
            }

            if ($plan['new_options'] !== [] || $plan['reactivate_options'] !== []) {
                $masterOption = MasterOption::query()->firstOrCreate(['name' => 'rental_alias']);
                foreach ($plan['new_options'] as $alias) {
                    OptionDetail::query()->create([
                        'master_option_id' => $masterOption->id,
                        'option_name' => $alias,
                        'is_active' => true,
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ]);
                    $stats['option_details baru']++;
                }
                foreach ($plan['reactivate_options'] as $alias) {
                    $stats['option_details aktif ulang'] += OptionDetail::query()
                        ->where('master_option_id', $masterOption->id)
                        ->where('option_name', $alias)
                        ->update(['is_active' => true]);
                }
            }
        });

        Cache::forget('quotation-wizard:rental-aliases');

        return $stats;
    }
}
