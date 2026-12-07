<?php

namespace App\Services\Warehouse;

use App\Models\InventoryMovement;
use App\Models\InventoryRequest;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Tim 6 Des 2026: stok gudang pusat (Logistik HO) berkurang saat Complete Issue di Inventory
 * Request, yaitu saat kolom Issued terisi. Stok gudang penerima tetap bertambah saat Inventory
 * Receiving di-complete (kolom Received). Dulu stok gudang pusat tidak pernah berkurang sama sekali.
 */
class InventoryRequestStockService
{
    public const REFERENCE_TYPE = 'inventory_request';

    public static function tracksSourceWarehouse(): bool
    {
        return Schema::hasColumn('inventory_requests', 'source_warehouse_id');
    }

    /**
     * Gudang pusat aktif yang boleh jadi gudang asal. Gudang pusat yang cabangnya sudah dihapus
     * tidak ikut, begitu juga gudang penerima request itu sendiri.
     */
    public function eligibleSourceWarehouses(InventoryRequest $inventoryRequest): Collection
    {
        return Warehouse::query()
            ->where('is_center', true)
            ->where('is_active', true)
            ->when($inventoryRequest->warehouse_id, fn ($q) => $q->where('id', '!=', $inventoryRequest->warehouse_id))
            ->where(function ($q) {
                $q->whereNull('branch_id')->orWhereHas('branch');
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * QA 7 Des 2026 (PSTEST-IRQ/26-12/0001): Inventory Request = cabang meminta barang ke
     * gudang pusat. Gudang pusat tidak bisa jadi tujuannya sendiri; stok gudang pusat
     * bertambah lewat Inventory Receiving (barang dari supplier) atau Stock Adjustment.
     */
    public static function centerTargetMessage(?Warehouse $warehouse): ?string
    {
        if (! $warehouse || ! $warehouse->is_center) {
            return null;
        }

        return "{$warehouse->name} adalah Gudang Pusat. Inventory Request hanya untuk cabang yang meminta barang ke Gudang Pusat. "
            .'Untuk menambah stok Gudang Pusat pakai Inventory Receiving (barang dari supplier) atau Stock Adjustment.';
    }

    /**
     * Gudang asal yang dipilih admin. Bila tidak dipilih dan hanya ada satu gudang pusat, itu yang dipakai.
     */
    public function resolveSourceWarehouse(InventoryRequest $inventoryRequest, $sourceWarehouseId = null): Warehouse
    {
        $inventoryRequest->loadMissing('warehouse');
        if ($message = self::centerTargetMessage($inventoryRequest->warehouse)) {
            throw new RuntimeException($message);
        }

        $eligible = $this->eligibleSourceWarehouses($inventoryRequest);

        if ($eligible->isEmpty()) {
            throw new RuntimeException('Belum ada Gudang Pusat yang aktif. Tandai gudang Logistik HO sebagai Gudang Pusat di Master Warehouse dulu.');
        }

        if ($sourceWarehouseId) {
            $warehouse = $eligible->firstWhere('id', (int) $sourceWarehouseId);
            if (! $warehouse) {
                throw new RuntimeException('Gudang Asal harus Gudang Pusat yang aktif.');
            }

            return $warehouse;
        }

        if ($eligible->count() === 1) {
            return $eligible->first();
        }

        throw new RuntimeException('Pilih Gudang Asal (Gudang Pusat) dulu sebelum Complete Issue.');
    }

    /**
     * Kurangi stok gudang asal sebesar Qty Issued tiap item dan catat Stock Movement keluar.
     * Seluruhnya ditolak bila ada satu item yang stoknya tidak cukup.
     *
     * @return array<int, array{product: string, issued: float, before: float, after: float}>
     */
    public function issueFromSource(InventoryRequest $inventoryRequest, Warehouse $source): array
    {
        $inventoryRequest->loadMissing(['items.product', 'warehouse']);

        $rows = [];
        $shortages = [];

        foreach ($inventoryRequest->items as $item) {
            $issued = (float) ($item->issued_qty ?? 0);
            if (! $item->master_product_id || $issued <= 0) {
                continue;
            }

            $stock = WarehouseProduct::where('warehouse_id', $source->id)
                ->where('master_product_id', $item->master_product_id)
                ->lockForUpdate()
                ->first();

            $available = (float) ($stock?->quantity ?? 0);
            $productName = $item->product?->name ?? 'Produk #'.$item->master_product_id;

            if (! $stock || $available < $issued) {
                $shortages[] = "{$productName} (butuh ".$this->formatQty($issued).', tersedia '.$this->formatQty($available).')';

                continue;
            }

            $rows[] = compact('item', 'stock', 'issued', 'available', 'productName');
        }

        if ($shortages) {
            throw new RuntimeException("Stok {$source->name} tidak cukup: ".implode('; ', $shortages).'.');
        }

        $requestNumber = $inventoryRequest->request_number ?: 'IRQ-'.$inventoryRequest->id;
        $targetName = $inventoryRequest->warehouse?->name ?? '-';
        $result = [];

        foreach ($rows as $row) {
            $row['stock']->decrement('quantity', $row['issued'], ['updated_by' => Auth::id() ?? 1]);

            InventoryMovement::create([
                'warehouse_id' => $source->id,
                'master_product_id' => $row['item']->master_product_id,
                'movement_type' => 'out',
                'quantity' => -abs($row['issued']),
                'notes' => "{$requestNumber} - {$row['productName']} dikirim ke {$targetName} (Inventory Request, Complete Issue).",
                'movement_date' => now()->toDateString(),
                'reference_no' => $requestNumber,
                'reference_type' => self::REFERENCE_TYPE,
                'movement_no' => $requestNumber,
                'created_by' => Auth::id() ?? 1,
                'updated_by' => Auth::id() ?? 1,
            ]);

            $result[] = [
                'product' => $row['productName'],
                'issued' => $row['issued'],
                'before' => $row['available'],
                'after' => $row['available'] - $row['issued'],
            ];
        }

        return $result;
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }
}
