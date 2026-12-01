<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 1 Des 2026: nilai header SQ & kontrak hasil import Catalyst (Sub Total, Total
 * Penawaran, Contract Value, Contract Net) masih nilai SELURUH periode kontrak, padahal harga baris
 * rental sudah per TOP (standar KGI). Importer kini menyimpan header per TOP
 * (CatalystMasterDataImporter::catalystHeaderAmountPerTop()); perintah ini memperbaiki data yang
 * sudah ter-import tanpa import ulang.
 *
 * Aman diulang: nilai hanya diubah bila masih SAMA dengan nilai Catalyst (belum diubah siapa pun).
 * Nilai yang sudah per TOP dihitung "sudah benar"; nilai yang diubah manual (mis. Contract Net)
 * dibiarkan dan dilaporkan.
 */
class RepairCatalystHeaderValuesPerTop extends Command
{
    protected $signature = 'catalyst:repair-header-values-per-top
                            {--apply : Simpan perubahan (default: dry-run)}
                            {--sample=10 : Jumlah contoh yang ditampilkan per tabel}';

    protected $description = 'Ubah nilai header SQ & kontrak hasil import Catalyst dari nilai per periode menjadi per TOP.';

    private const QUOTATION_FIELDS = [
        'total_amount' => 'BaseForex',
        'discount_amount' => 'DiscForex',
        'tax_amount' => 'PPnForex',
        'grand_total' => 'TotalForex',
    ];

    private const CONTRACT_FIELDS = [
        'contract_value' => 'BaseForex',
        'net_value' => 'BaseForex',
    ];

    public function handle(CatalystMasterDataImporter $importer): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Mode: APPLY (menulis ke database)' : 'Mode: DRY-RUN (tidak menulis apa pun)');

        $quotations = $this->repair($importer, $apply, 'quotations', 'quotation_number', self::QUOTATION_FIELDS, 'Term',
            fn ($number) => $importer->sourceQuotationHeaderFor($number));
        $contracts = $this->repair($importer, $apply, 'contracts', 'contract_number', self::CONTRACT_FIELDS, 'Terms',
            fn ($number) => $importer->sourceContractHeaderFor($number));

        $this->newLine();
        $this->table(
            ['Tabel', 'Dari Catalyst', 'Diubah ke per TOP', 'Sudah per TOP', 'TOP = periode (tetap)', 'Kolom diubah manual (dibiarkan)'],
            [
                ['quotations', $quotations['matched'], $quotations['updated'], $quotations['already'], $quotations['same'], $quotations['manual']],
                ['contracts', $contracts['matched'], $contracts['updated'], $contracts['already'], $contracts['same'], $contracts['manual']],
            ]
        );

        foreach (['quotations' => $quotations, 'contracts' => $contracts] as $table => $stats) {
            if ($stats['samples']) {
                $this->newLine();
                $this->line("Contoh {$table}:");
                $this->table(['Nomor', 'Kolom', 'Sekarang', 'Per TOP'], $stats['samples']);
            }
            if ($stats['manual_samples']) {
                $this->warn("Kolom {$table} yang sudah diubah manual (tidak disentuh):");
                $this->table(['Nomor', 'Kolom', 'Sekarang', 'Nilai Catalyst'], $stats['manual_samples']);
            }
        }

        if (Schema::hasTable('commission_calculations') && $contracts['updated_ids']) {
            $withCommission = DB::table('commission_calculations')->whereIn('contract_id', $contracts['updated_ids'])->distinct()->count('contract_id');
            $this->line("Kontrak terdampak yang sudah punya perhitungan komisi: {$withCommission} (perhitungan lama tidak diubah).");
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Jalankan ulang dengan --apply untuk menyimpan perubahan.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $fields  kolom target => kolom sumber Catalyst
     */
    private function repair(CatalystMasterDataImporter $importer, bool $apply, string $table, string $numberColumn, array $fields, string $termColumn, callable $sourceHeader): array
    {
        $stats = ['matched' => 0, 'updated' => 0, 'already' => 0, 'same' => 0, 'manual' => 0,
            'samples' => [], 'manual_samples' => [], 'updated_ids' => []];
        $sampleLimit = max(0, (int) $this->option('sample'));
        $columns = array_values(array_filter(array_keys($fields), fn ($c) => Schema::hasColumn($table, $c)));

        DB::table($table)
            ->select(array_merge(['id', $numberColumn], $columns))
            ->whereNotNull($numberColumn)
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($importer, $apply, $table, $numberColumn, $fields, $columns, $termColumn, $sourceHeader, $sampleLimit, &$stats) {
                foreach ($rows as $row) {
                    $header = $sourceHeader($row->{$numberColumn});
                    if (! $header) {
                        continue; // bukan hasil import Catalyst
                    }
                    $stats['matched']++;

                    $period = max(1, (int) ($header['ContractPeriod'] ?? 12));
                    $term = $header[$termColumn] ?? null;
                    $payload = [];
                    $already = true;
                    $noChange = true;

                    foreach ($columns as $column) {
                        $periodValue = (float) ($this->headerValue($header, $fields[$column]) ?? 0);
                        $perTop = $importer->catalystHeaderAmountPerTop($periodValue, $term, $period);
                        $current = $row->{$column} === null ? null : (float) $row->{$column};

                        if (abs($perTop - $periodValue) >= 0.01) {
                            $noChange = false;
                        }

                        if ($current !== null && abs($current - $perTop) < 0.01) {
                            continue; // sudah per TOP
                        }
                        $already = false;

                        if ($current === null || abs($current - $periodValue) < 0.01) {
                            $payload[$column] = $perTop;
                            if (count($stats['samples']) < $sampleLimit) {
                                $stats['samples'][] = [$row->{$numberColumn}, $column, $this->money($current), $this->money($perTop)];
                            }
                        } else {
                            $stats['manual']++;
                            if (count($stats['manual_samples']) < $sampleLimit) {
                                $stats['manual_samples'][] = [$row->{$numberColumn}, $column, $this->money($current), $this->money($periodValue)];
                            }
                        }
                    }

                    if ($noChange) {
                        $stats['same']++;

                        continue;
                    }

                    if (! $payload) {
                        if ($already) {
                            $stats['already']++;
                        }

                        continue;
                    }

                    $stats['updated']++;
                    $stats['updated_ids'][] = $row->id;

                    if ($apply) {
                        DB::table($table)->where('id', $row->id)->update($payload + ['updated_at' => now()]);
                    }
                }
            });

        return $stats;
    }

    private function headerValue(array $header, string $column)
    {
        if ($column === 'PPnForex') {
            return $header['PPnForex'] ?? $header['PPNForex'] ?? $header['PpnForex'] ?? null;
        }

        return $header[$column] ?? null;
    }

    private function money(?float $value): string
    {
        return $value === null ? '-' : number_format($value, 0, ',', '.');
    }
}
