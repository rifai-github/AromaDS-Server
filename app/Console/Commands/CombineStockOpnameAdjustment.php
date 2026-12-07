<?php

namespace App\Console\Commands;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\MasterProduct;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockOpname;
use App\Models\StockOpnameDetail;
use App\Models\WarehouseProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 7 Des 2026: Bali, Makassar, Yogya, Pekanbaru sempat opname dengan dropdown Kondisi
 * (Baru / Bekas / Rusak = 3 opname per gudang). Aturan yang berlaku: tiap opname membuat
 * adjustment sendiri dan stok = hitungan opname TERAKHIR, jadi 3 adjustment terpisah membuat stok
 * hanya berisi hitungan kondisi terakhir. Command ini menjumlah Stock Fisik ketiga opname per
 * produk lalu membuat SATU Stock Adjustment (Draft) per gudang:
 *   selisih = (fisik Baru + Bekas + Rusak) - stok gudang saat ini.
 *
 * Reason adjustment = "Adjustment from Stock Opname A + B + C", sehingga guard Unpost, tombol
 * Create Adjustment dan buka-ulang saat adjustment dihapus berlaku untuk ketiga opname.
 * Adjustment Draft lama dari opname-opname itu dihapus (seperti tombol Hapus). Produk yang tidak
 * dihitung di opname mana pun tidak disentuh. Default dry-run; --apply untuk menulis.
 */
class CombineStockOpnameAdjustment extends Command
{
    protected $signature = 'stock-opnames:combine-adjustment
        {opnames* : Nomor opname yang dijumlah, mis. BAL-SO/26-12/0002 BAL-SO/26-12/0003 BAL-SO/26-12/0004}
        {--user= : ID user pembuat adjustment (default: pembuat opname pertama)}
        {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Gabungkan Stock Fisik beberapa opname (per kondisi) satu gudang menjadi satu Stock Adjustment';

    private const CONDITION_LABELS = [
        'new' => 'Baru',
        'second_ready' => 'Bekas',
        'damaged' => 'Rusak',
    ];

    public function handle(): int
    {
        $numbers = collect($this->argument('opnames'))->map(fn ($number) => trim($number))->filter()->unique()->values();
        if ($numbers->count() < 2) {
            $this->error('Sebutkan minimal 2 nomor opname.');

            return self::FAILURE;
        }

        $opnames = $numbers->map(fn ($number) => StockOpname::query()
            ->where(fn ($query) => $query->where('opname_number', $number)->orWhere('opname_no', $number))
            ->first());

        if ($missing = $numbers->filter(fn ($number, $index) => $opnames[$index] === null)->values()->all()) {
            $this->error('Opname tidak ditemukan: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $warehouseIds = $opnames->pluck('warehouse_id')->unique();
        if ($warehouseIds->count() !== 1) {
            $this->error('Opname harus dari gudang yang sama.');

            return self::FAILURE;
        }
        $warehouseId = (int) $warehouseIds->first();

        if ($bad = $opnames->reject(fn ($opname) => in_array($opname->status, ['approved', 'completed'], true))->all()) {
            $this->error('Opname harus berstatus Approved: '.collect($bad)->map(fn ($opname) => $opname->opname_number.' ('.$opname->status.')')->implode(', '));

            return self::FAILURE;
        }

        $existing = $opnames
            ->flatMap(fn ($opname) => $opname->stockAdjustmentsQuery()->get())
            ->unique('id')
            ->values();
        if ($approved = $existing->where('status', 'approved')->pluck('adjustment_no')->all()) {
            $this->error('Sudah ada adjustment Approved (stoknya sudah masuk): '.implode(', ', $approved).'. Rollback & hapus dulu.');

            return self::FAILURE;
        }

        $labels = $opnames->mapWithKeys(fn ($opname) => [
            $opname->id => $opname->opname_number.' ('.(self::CONDITION_LABELS[$opname->getAttribute('condition_status')] ?? '-').')',
        ]);

        $details = StockOpnameDetail::query()
            ->whereIn('stock_opname_id', $opnames->pluck('id'))
            ->whereNotNull('physical_stock')
            ->get()
            ->groupBy('master_product_id');

        $products = MasterProduct::query()->whereIn('id', $details->keys())->get()->keyBy('id');
        $stock = WarehouseProduct::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('master_product_id', $details->keys())
            ->pluck('quantity', 'master_product_id');

        $lines = $details->map(function (Collection $rows, $productId) use ($opnames, $stock) {
            $physical = (int) $rows->sum('physical_stock');
            $current = (int) ($stock[$productId] ?? 0);

            return [
                'product_id' => (int) $productId,
                'per_opname' => $opnames->mapWithKeys(fn ($opname) => [
                    $opname->id => $rows->firstWhere('stock_opname_id', $opname->id)?->physical_stock,
                ]),
                'physical' => $physical,
                'current' => $current,
                'variance' => $physical - $current,
                'serials' => $rows->flatMap(fn ($row) => (array) ($row->scanned_serial_numbers ?? []))
                    ->map(fn ($serial) => trim((string) $serial))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            ];
        })->filter(fn ($line) => $line['variance'] !== 0)
            ->sortBy(fn ($line) => $products[$line['product_id']]->name ?? '')
            ->values();

        $this->info('Gudang #'.$warehouseId.': '.$labels->implode(' + '));
        $this->table(
            array_merge(['SKU', 'Produk'], $opnames->map(fn ($opname) => self::CONDITION_LABELS[$opname->getAttribute('condition_status')] ?? $opname->opname_number)->all(), ['Gabungan', 'Stok gudang', 'Selisih']),
            $lines->map(fn ($line) => array_merge(
                [$products[$line['product_id']]->sku ?? '-', $products[$line['product_id']]->name ?? '#'.$line['product_id']],
                $opnames->map(fn ($opname) => $line['per_opname'][$opname->id] ?? '')->all(),
                [$line['physical'], $line['current'], ($line['variance'] > 0 ? '+' : '').$line['variance']]
            ))->all()
        );
        $this->line(sprintf(
            'Produk dihitung: %d, berubah: %d (naik %d, turun %d). Adjustment lama yang akan dihapus: %s',
            $details->count(),
            $lines->count(),
            $lines->where('variance', '>', 0)->count(),
            $lines->where('variance', '<', 0)->count(),
            $existing->isEmpty() ? '-' : $existing->map(fn ($adjustment) => $adjustment->adjustment_no.' ('.$adjustment->status.')')->implode(', ')
        ));

        if (! $this->option('apply')) {
            $this->warn('Dry-run: belum ada yang ditulis. Ulangi dengan --apply.');

            return self::SUCCESS;
        }

        if ($lines->isEmpty()) {
            $this->warn('Tidak ada selisih; tidak ada adjustment yang dibuat.');

            return self::SUCCESS;
        }

        // stock_adjustments.created_by NOT NULL di prod (8 Des 2026: --apply pertama gagal, ter-rollback).
        $userId = (int) ($this->option('user') ?: $opnames->first()->created_by ?: $opnames->first()->updated_by);
        if ($userId <= 0) {
            $this->error('Tidak tahu user pembuat; isi --user=ID.');

            return self::FAILURE;
        }

        $adjustment = DB::transaction(function () use ($existing, $opnames, $warehouseId, $lines, $products, $labels, $userId) {
            foreach ($existing as $old) {
                $old->delete();
            }

            $adjustment = StockAdjustment::create([
                'adjustment_no' => StockAdjustment::generateAdjustmentNo($warehouseId),
                'warehouse_id' => $warehouseId,
                'reason' => StockAdjustment::OPNAME_REASON_PREFIX
                    .$opnames->map(fn ($opname) => $opname->opname_number ?: $opname->opname_no)->implode(StockAdjustment::OPNAME_REASON_SEPARATOR),
                'notes' => 'Gabungan opname per kondisi: '.$labels->implode(' + ').'. Stok = jumlah Stock Fisik ketiganya (Pak Hengky 7 Des 2026).',
                'adjustment_date' => now(),
                'status' => 'draft',
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $controller = app(StockOpnameController::class);
            foreach ($lines as $line) {
                $detail = new StockOpnameDetail([
                    'master_product_id' => $line['product_id'],
                    'variance' => $line['variance'],
                    'scanned_serial_numbers' => $line['serials'],
                ]);
                $detail->setRelation('masterProduct', $products[$line['product_id']] ?? null);

                StockAdjustmentItem::create([
                    'stock_adjustment_id' => $adjustment->id,
                    'master_product_id' => $line['product_id'],
                    'adjustment_qty' => abs($line['variance']),
                    'adjustment_type' => $line['variance'] > 0 ? 'increase' : 'decrease',
                    'notes' => 'Gabungan '.$opnames->map(fn ($opname) => ($labels[$opname->id] ?? '').' '.($line['per_opname'][$opname->id] ?? 0))->implode(' + '),
                    'serial_numbers' => $controller->resolveAdjustmentSerialNumbersFromOpnameDetail($detail, $warehouseId),
                ]);
            }

            foreach ($opnames as $opname) {
                $opname->update(['status' => 'completed']);
            }

            return $adjustment;
        });

        $this->info("Dibuat {$adjustment->adjustment_no} (Draft) dengan {$lines->count()} produk. Cek lalu Approve dari menu Stock Adjustment.");

        return self::SUCCESS;
    }
}
