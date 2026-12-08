<?php

namespace App\Console\Commands;

use App\Models\MasterProduct;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockOpnameDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 8 Des 2026: DISW600 (ADS Dispenser W600) sudah non-aktif tapi tetap dihitung di
 * opname; yang benar ADSW600 (ADS Difusser W600). Command ini memindahkan hasil hitung satu
 * produk ke produk lain:
 *
 *  - Stock Opname (semua yang belum dihapus): baris produk lama digabung ke baris produk baru di
 *    opname yang sama (Stock Fisik dijumlah, SN digabung, selisih dihitung ulang), atau diganti
 *    produknya kalau baris produk baru belum ada.
 *  - Stock Adjustment Draft: item produk lama digabung ke item produk baru (jenis sama) atau
 *    diganti produknya.
 *  - Stock Adjustment Approved (stok sudah masuk): stok gudang, Serial Number di item itu dan
 *    Inventory Movement adjustment itu dipindah ke produk baru.
 *
 * Default dry-run; --apply untuk menulis.
 */
class ReplaceStockOpnameProduct extends Command
{
    protected $signature = 'stock-opnames:replace-product
        {from : SKU produk yang salah, mis. DISW600}
        {to : SKU produk yang benar, mis. ADSW600}
        {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Pindahkan hasil Stock Opname / Stock Adjustment dari satu produk ke produk lain';

    public function handle(): int
    {
        $from = MasterProduct::where('sku', $this->argument('from'))->first();
        $to = MasterProduct::where('sku', $this->argument('to'))->first();
        if (! $from || ! $to || $from->id === $to->id) {
            $this->error('SKU asal/tujuan tidak ditemukan atau sama.');

            return self::FAILURE;
        }

        $note = "Produk dikoreksi dari {$from->sku} ke {$to->sku}";
        $this->info("{$from->sku} ({$from->name}) -> {$to->sku} ({$to->name})");

        $details = StockOpnameDetail::query()
            ->with('stockOpname')
            ->where('master_product_id', $from->id)
            ->whereHas('stockOpname')
            ->get()
            ->filter(fn (StockOpnameDetail $detail) => $detail->physical_stock !== null || (int) $detail->system_stock !== 0
                || ! empty($detail->scanned_serial_numbers))
            ->values();

        $items = StockAdjustmentItem::query()
            ->with('stockAdjustment')
            ->where('master_product_id', $from->id)
            ->whereHas('stockAdjustment')
            ->get();

        $this->table(['Dokumen', 'Status', 'Qty', 'SN', 'Tindakan'], array_merge(
            $details->map(fn ($detail) => [
                $detail->stockOpname->opname_number ?: $detail->stockOpname->opname_no,
                $detail->stockOpname->status,
                $detail->physical_stock ?? '-',
                count((array) ($detail->scanned_serial_numbers ?? [])),
                $this->targetDetail($detail, $to) ? 'gabung ke baris '.$to->sku : 'ganti produk',
            ])->all(),
            $items->map(fn ($item) => [
                $item->stockAdjustment->adjustment_no,
                $item->stockAdjustment->status,
                ($item->adjustment_type === 'decrease' ? '-' : '+').(int) $item->adjustment_qty,
                count((array) ($item->serial_numbers ?? [])),
                $item->stockAdjustment->status === 'approved'
                    ? 'pindah stok gudang + SN + movement'
                    : ($this->targetItem($item, $to) ? 'gabung ke item '.$to->sku : 'ganti produk'),
            ])->all()
        ));

        $blocked = $items->filter(function (StockAdjustmentItem $item) use ($from) {
            if ($item->stockAdjustment->status !== 'approved' || $item->adjustment_type !== 'increase') {
                return false;
            }

            $stock = (int) DB::table('warehouse_products')
                ->where('warehouse_id', $item->stockAdjustment->warehouse_id)
                ->where('master_product_id', $from->id)
                ->value('quantity');

            return $stock < (int) $item->adjustment_qty;
        });
        if ($blocked->isNotEmpty()) {
            $this->error('Stok gudang '.$from->sku.' sudah tidak cukup untuk dipindah: '.$blocked->map(fn ($item) => $item->stockAdjustment->adjustment_no)->implode(', '));

            return self::FAILURE;
        }
        if ($items->contains(fn ($item) => $item->stockAdjustment->status === 'approved' && $item->adjustment_type !== 'increase')) {
            $this->error('Ada adjustment Approved jenis decrease; tangani manual.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->warn('Dry-run: belum ada yang ditulis. Ulangi dengan --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($details, $items, $from, $to, $note) {
            foreach ($details as $detail) {
                $this->moveDetail($detail, $to);
            }

            foreach ($items as $item) {
                if ($item->stockAdjustment->status === 'approved') {
                    $this->moveApprovedItem($item, $from, $to, $note);
                }
                $this->moveItem($item, $to, $note);
            }
        });

        $this->info("Selesai: {$details->count()} baris opname, {$items->count()} item adjustment dipindah ke {$to->sku}.");

        return self::SUCCESS;
    }

    private function targetDetail(StockOpnameDetail $detail, MasterProduct $to): ?StockOpnameDetail
    {
        return StockOpnameDetail::where('stock_opname_id', $detail->stock_opname_id)
            ->where('master_product_id', $to->id)
            ->first();
    }

    private function targetItem(StockAdjustmentItem $item, MasterProduct $to): ?StockAdjustmentItem
    {
        return StockAdjustmentItem::where('stock_adjustment_id', $item->stock_adjustment_id)
            ->where('master_product_id', $to->id)
            ->where('adjustment_type', $item->adjustment_type)
            ->first();
    }

    private function moveDetail(StockOpnameDetail $detail, MasterProduct $to): void
    {
        $target = $this->targetDetail($detail, $to);
        if (! $target) {
            $detail->update(['master_product_id' => $to->id]);

            return;
        }

        $physical = $target->physical_stock === null && $detail->physical_stock === null
            ? null
            : (int) $target->physical_stock + (int) $detail->physical_stock;

        $target->update([
            'physical_stock' => $physical,
            'variance' => $physical === null ? (int) $target->variance : $physical - (int) $target->system_stock,
            'scanned_serial_numbers' => $this->mergeSerials($target->scanned_serial_numbers, $detail->scanned_serial_numbers),
        ]);
        $detail->delete();
    }

    private function moveItem(StockAdjustmentItem $item, MasterProduct $to, string $note): void
    {
        $notes = trim(($item->notes ? $item->notes.'. ' : '').$note);
        $target = $this->targetItem($item, $to);
        if (! $target) {
            $item->update(['master_product_id' => $to->id, 'notes' => mb_substr($notes, 0, 255)]);

            return;
        }

        $target->update([
            'adjustment_qty' => (int) $target->adjustment_qty + (int) $item->adjustment_qty,
            'serial_numbers' => $this->mergeSerials($target->serial_numbers, $item->serial_numbers),
            'notes' => mb_substr(trim(($target->notes ? $target->notes.'. ' : '').$note), 0, 255),
        ]);
        $item->delete();
    }

    /** Adjustment approved (increase): stok, SN dan movement-nya ikut pindah produk. */
    private function moveApprovedItem(StockAdjustmentItem $item, MasterProduct $from, MasterProduct $to, string $note): void
    {
        $adjustment = $item->stockAdjustment;
        $qty = (int) $item->adjustment_qty;

        DB::table('warehouse_products')
            ->where('warehouse_id', $adjustment->warehouse_id)
            ->where('master_product_id', $from->id)
            ->decrement('quantity', $qty);

        $targetStock = DB::table('warehouse_products')
            ->where('warehouse_id', $adjustment->warehouse_id)
            ->where('master_product_id', $to->id);
        if ($targetStock->exists()) {
            $targetStock->increment('quantity', $qty);
        } else {
            DB::table('warehouse_products')->insert([
                'warehouse_id' => $adjustment->warehouse_id,
                'master_product_id' => $to->id,
                'quantity' => $qty,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $serials = $this->mergeSerials($item->serial_numbers, []);
        if ($serials !== []) {
            DB::table('serial_numbers')
                ->where('master_product_id', $from->id)
                ->where('warehouse_id', $adjustment->warehouse_id)
                ->whereIn('serial_number', $serials)
                ->update(['master_product_id' => $to->id, 'updated_at' => now()]);
        }

        $movements = DB::table('inventory_movements')
            ->where('reference_no', $adjustment->adjustment_no)
            ->where('master_product_id', $from->id)
            ->get(['id', 'notes']);
        foreach ($movements as $movement) {
            DB::table('inventory_movements')->where('id', $movement->id)->update([
                'master_product_id' => $to->id,
                'notes' => trim(($movement->notes ? $movement->notes.' | ' : '').$note),
                'updated_at' => now(),
            ]);
        }
    }

    private function mergeSerials($first, $second): array
    {
        return collect((array) ($first ?? []))
            ->merge((array) ($second ?? []))
            ->map(fn ($serial) => trim((string) $serial))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
