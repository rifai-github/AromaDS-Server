<?php

namespace App\Services\Imports\MasterProductExcel;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Pak Hengky 2 Des 2026 ("Master Product-281126.xlsx", sheet Frekuensi + Allow-Default):
 *
 * - Frekuensi (ProductCode, FrequencyName "1 BULAN 1 x") -> master_rentals.service_frequency_id.
 *   Dicocokkan lewat angka (frequency_months, frequency_times_per_month), bukan nama, karena master
 *   frekuensi punya beberapa baris dengan angka sama; dipilih yang paling banyak dipakai rental.
 *   Rental yang frekuensinya sudah sama angkanya tidak diubah.
 * - Allow-Default (ProductRental, AllowedMaterial, DefaultMaterial) -> material list baris BOM
 *   rental (rental_detail_materials) + default (rental_details.master_product_id, urutan pertama),
 *   persis seperti tombol "Simpan" Material List di Master Rental. Baris BOM dipilih lewat kategori
 *   produk; bila tidak ada yang sama dan produknya unit, dipakai satu-satunya baris BOM unit
 *   (mis. produk Dispenser Hand Sanitizer di baris "Dispenser Hand Soap"). auto_expand dimatikan
 *   supaya daftar tidak dilebarkan lagi ke seluruh kategori. Baris BOM lain tidak disentuh.
 *
 * Tidak ada yang dihapus selain pivot material list baris yang diganti; rental/produk yang tidak
 * ada di DB hanya dilaporkan.
 */
class RentalFrequencyMaterialImport
{
    /** @var array<int, array{section:string, action:string, key:string, detail:string}> */
    private array $report = [];

    /** @var array<int, array{rental_id:int, frequency_id:int}> */
    private array $frequencyWrites = [];

    /** @var array<int, array{detail_id:int, product_ids:array<int,int>}> */
    private array $materialWrites = [];

    /**
     * @return array{frequency: array<int, array{0:string,1:string}>, allow: array<int, array{0:string,1:?string,2:?string}>}
     */
    public static function readWorkbook(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $sheets = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
        }
        $spreadsheet->disconnectWorksheets();

        return self::fromSheets($sheets);
    }

    /**
     * Sheet dicari dari judul kolomnya (bukan nama sheet).
     *
     * @param  array<string, array<int, array<int, mixed>>>  $sheets
     */
    public static function fromSheets(array $sheets): array
    {
        $result = ['frequency' => [], 'allow' => []];
        $clean = fn ($v) => ($v = trim((string) $v)) === '' || in_array(strtolower($v), ['#n/a', 'n/a', 'null'], true) ? null : $v;

        foreach ($sheets as $rows) {
            $header = array_map(fn ($v) => strtolower(trim((string) $v)), array_slice($rows[0] ?? [], 0, 3));

            if (($header[0] ?? null) === 'productcode' && ($header[1] ?? null) === 'frequencyname') {
                foreach (array_slice($rows, 1) as $row) {
                    if ($code = $clean($row[0] ?? null)) {
                        $result['frequency'][] = [$code, (string) $clean($row[1] ?? null)];
                    }
                }
            }

            if (($header[0] ?? null) === 'productrental' && ($header[1] ?? null) === 'allowedmaterial') {
                foreach (array_slice($rows, 1) as $row) {
                    if ($code = $clean($row[0] ?? null)) {
                        $result['allow'][] = [$code, $clean($row[1] ?? null), $clean($row[2] ?? null)];
                    }
                }
            }
        }

        if (! $result['frequency'] && ! $result['allow']) {
            throw new RuntimeException('Sheet Frekuensi (ProductCode, FrequencyName) dan Allow-Default (ProductRental, AllowedMaterial, DefaultMaterial) tidak ditemukan.');
        }

        return $result;
    }

    /**
     * @return array<string, int> ringkasan
     */
    public function plan(array $data): array
    {
        $this->report = [];
        $this->frequencyWrites = [];
        $this->materialWrites = [];

        $rentals = DB::table('master_rentals')->whereNull('deleted_at')->get(['id', 'rental_code', 'service_frequency_id'])->keyBy('rental_code');

        return array_merge(
            $this->planFrequencies($data['frequency'] ?? [], $rentals),
            $this->planMaterials($data['allow'] ?? [], $rentals)
        );
    }

    private function planFrequencies(array $rows, Collection $rentals): array
    {
        $summary = ['frekuensi_diubah' => 0, 'frekuensi_sama' => 0, 'frekuensi_dilewati' => 0];
        if (! $rows) {
            return $summary;
        }

        $usage = DB::table('master_rentals')->whereNull('deleted_at')->whereNotNull('service_frequency_id')
            ->selectRaw('service_frequency_id, count(*) as n')->groupBy('service_frequency_id')->pluck('n', 'service_frequency_id');
        $frequencies = DB::table('rental_service_frequencies')->whereNull('deleted_at')->where('is_active', true)->get()
            ->sortBy([fn ($a, $b) => ($usage[$b->id] ?? 0) <=> ($usage[$a->id] ?? 0), fn ($a, $b) => $a->id <=> $b->id])
            ->values();
        $all = DB::table('rental_service_frequencies')->get()->keyBy('id');

        foreach ($rows as [$code, $name]) {
            if (! preg_match('/(\d+)\s*bulan\s*(\d+)\s*x/i', $name, $m)) {
                $this->note('Frekuensi', 'tidak terbaca', $code, "\"{$name}\"");
                $summary['frekuensi_dilewati']++;

                continue;
            }
            [$months, $times] = [(int) $m[1], (int) $m[2]];

            $rental = $rentals[$code] ?? null;
            if (! $rental) {
                $this->note('Frekuensi', 'rental tidak ada di Master Rental', $code, $name);
                $summary['frekuensi_dilewati']++;

                continue;
            }

            $current = $rental->service_frequency_id ? ($all[$rental->service_frequency_id] ?? null) : null;
            if ($current && ! $current->deleted_at && (int) $current->frequency_months === $months && (int) $current->frequency_times_per_month === $times) {
                $summary['frekuensi_sama']++;

                continue;
            }

            $target = $frequencies->first(fn ($f) => (int) $f->frequency_months === $months && (int) $f->frequency_times_per_month === $times);
            if (! $target) {
                $this->note('Frekuensi', 'tidak ada di Master Frekuensi', $code, "{$name} ({$months} bulan {$times}x)");
                $summary['frekuensi_dilewati']++;

                continue;
            }

            $this->frequencyWrites[] = ['rental_id' => (int) $rental->id, 'frequency_id' => (int) $target->id];
            $this->note('Frekuensi', 'diubah', $code, ($current->name ?? '(kosong)')." -> {$target->name} ({$name})");
            $summary['frekuensi_diubah']++;
        }

        return $summary;
    }

    private function planMaterials(array $rows, Collection $rentals): array
    {
        $summary = ['material_diubah' => 0, 'material_sama' => 0, 'material_dilewati' => 0];
        if (! $rows) {
            return $summary;
        }

        $codes = collect($rows)->flatMap(fn ($r) => [$r[1], $r[2]])->filter()->unique()->values();
        $products = DB::table('master_products')->whereNull('deleted_at')->whereIn('sku', $codes)
            ->get(['id', 'sku', 'product_category_id'])->keyBy('sku');
        $categories = DB::table('product_categories')->get(['id', 'name', 'is_unit'])->keyBy('id');

        foreach (collect($rows)->groupBy(0) as $code => $group) {
            $rental = $rentals[$code] ?? null;
            if (! $rental) {
                $this->note('Allow-Default', 'rental tidak ada di Master Rental', $code, $group->pluck(1)->filter()->implode(', '));
                $summary['material_dilewati']++;

                continue;
            }

            $details = DB::table('rental_details')->where('master_rental_id', $rental->id)->whereNull('deleted_at')->get();
            $unitDetails = $details->filter(fn ($d) => (bool) ($categories[$d->product_category_id]->is_unit ?? false))->values();

            // detail_id => [product ids in Excel order]
            $perDetail = [];
            $defaults = [];
            $declaredDefault = $group->pluck(2)->filter()->first();

            foreach ($group->pluck(1)->filter()->push($declaredDefault)->filter()->unique() as $sku) {
                $product = $products[$sku] ?? null;
                if (! $product) {
                    $this->note('Allow-Default', 'produk tidak ada di Master Product', $code, $sku);

                    continue;
                }

                $detail = $details->firstWhere('product_category_id', $product->product_category_id);
                if (! $detail && ($categories[$product->product_category_id]->is_unit ?? false) && $unitDetails->count() === 1) {
                    $detail = $unitDetails->first();
                }
                if (! $detail) {
                    $this->note('Allow-Default', 'tidak ada baris BOM yang cocok', $code,
                        "{$sku} (kategori ".($categories[$product->product_category_id]->name ?? '-').')');

                    continue;
                }

                $perDetail[$detail->id][] = (int) $product->id;
                if ($sku === $declaredDefault) {
                    $defaults[$detail->id] = (int) $product->id;
                }
            }

            if ($declaredDefault && ! $group->pluck(1)->contains($declaredDefault)) {
                $this->note('Allow-Default', 'default tidak ada di daftar allow (ikut ditambahkan)', $code, $declaredDefault);
            }
            if (! $declaredDefault) {
                $this->note('Allow-Default', 'default kosong (dipakai material pertama)', $code, $group->pluck(1)->filter()->implode(', '));
            }

            if (! $perDetail) {
                $summary['material_dilewati']++;

                continue;
            }

            foreach ($perDetail as $detailId => $productIds) {
                $default = $defaults[$detailId] ?? $productIds[0];
                $ordered = array_values(array_unique(array_merge([$default], $productIds)));
                $detail = $details->firstWhere('id', $detailId);

                $current = DB::table('rental_detail_materials')->where('rental_detail_id', $detailId)
                    ->orderBy('sort_order')->orderBy('id')->get();
                $unchanged = ! $detail->auto_expand
                    && (int) $detail->master_product_id === $default
                    && $current->every(fn ($r) => (bool) $r->is_selected)
                    && $current->pluck('master_product_id')->map(fn ($id) => (int) $id)->all() === $ordered;

                if ($unchanged) {
                    $summary['material_sama']++;

                    continue;
                }

                $this->materialWrites[] = ['detail_id' => (int) $detailId, 'product_ids' => $ordered];
                $skus = $products->whereIn('id', $ordered)->sortBy(fn ($p) => array_search((int) $p->id, $ordered, true))->pluck('sku');
                $this->note('Allow-Default', 'diubah', $code,
                    ($categories[$detail->product_category_id]->name ?? '-').": {$current->count()} material"
                    .($detail->auto_expand ? ' (auto semua kategori)' : '')
                    .' -> '.$skus->implode(', ').' (default '.$skus->first().')');
                $summary['material_diubah']++;
            }
        }

        return $summary;
    }

    /** @return array<string, int> */
    public function apply(?int $userId = null): array
    {
        $stats = ['master_rentals' => 0, 'rental_details' => 0, 'rental_detail_materials' => 0];

        DB::transaction(function () use (&$stats, $userId) {
            $now = now();
            $by = $userId ? ['updated_by' => $userId] : [];

            foreach ($this->frequencyWrites as $write) {
                $stats['master_rentals'] += DB::table('master_rentals')->where('id', $write['rental_id'])
                    ->update(['service_frequency_id' => $write['frequency_id'], 'updated_at' => $now] + $by);
            }

            foreach ($this->materialWrites as $write) {
                $default = $write['product_ids'][0];
                $stats['rental_details'] += DB::table('rental_details')->where('id', $write['detail_id'])->update([
                    'item_type' => 'product',
                    'item_id' => $default,
                    'master_product_id' => $default,
                    'auto_expand' => false,
                    'updated_at' => $now,
                ] + $by);

                DB::table('rental_detail_materials')->where('rental_detail_id', $write['detail_id'])->delete();
                foreach ($write['product_ids'] as $index => $productId) {
                    DB::table('rental_detail_materials')->insert([
                        'rental_detail_id' => $write['detail_id'],
                        'master_product_id' => $productId,
                        'is_selected' => true,
                        'sort_order' => $index,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $stats['rental_detail_materials']++;
                }
            }
        });

        return $stats;
    }

    public function report(): array
    {
        return $this->report;
    }

    private function note(string $section, string $action, string $key, string $detail): void
    {
        $this->report[] = compact('section', 'action', 'key', 'detail');
    }
}
