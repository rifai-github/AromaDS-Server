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
 * Mas Topan 15 Des 2026 (menggantikan aturan Tim 6 Des): gudang pusat = "gudang dewa", stoknya
 * unlimited dan stok aslinya ada di Accurate. Complete Issue di Inventory Request hanya
 * mendokumentasikan barang keluar (Stock Movement), tanpa cek dan tanpa potong stok pusat.
 * Stok gudang penerima tetap bertambah saat Inventory Receiving di-complete (kolom Received).
 */
class InventoryRequestStockService
{
    public const REFERENCE_TYPE = 'inventory_request';

    public static function tracksSourceWarehouse(): bool
    {
        return Schema::hasColumn('inventory_requests', 'source_warehouse_id');
    }

    /**
     * Gudang pusat aktif yang boleh jadi gudang asal, selain gudang penerima request itu sendiri.
     * Gudang pusat tidak memakai cabang (Mas Topan 15 Des 2026), jadi cabangnya tidak disaring.
     */
    public function eligibleSourceWarehouses(InventoryRequest $inventoryRequest): Collection
    {
        return Warehouse::query()
            ->where('is_center', true)
            ->where('is_active', true)
            ->when($inventoryRequest->warehouse_id, fn ($q) => $q->where('id', '!=', $inventoryRequest->warehouse_id))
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
     * Catat Stock Movement keluar dari gudang asal sebesar Qty Issued tiap item (dokumentasi).
     * Stok gudang pusat unlimited: tidak dicek dan tidak dikurangi.
     *
     * @return array<int, array{product: string, issued: float}>
     */
    public function issueFromSource(InventoryRequest $inventoryRequest, Warehouse $source): array
    {
        $inventoryRequest->loadMissing(['items.product', 'warehouse']);

        $rows = [];

        foreach ($inventoryRequest->items as $item) {
            $issued = (float) ($item->issued_qty ?? 0);
            if (! $item->master_product_id || $issued <= 0) {
                continue;
            }

            $productName = $item->product?->name ?? 'Produk #'.$item->master_product_id;
            $rows[] = compact('item', 'issued', 'productName');
        }

        $requestNumber = $inventoryRequest->request_number ?: 'IRQ-'.$inventoryRequest->id;
        $targetName = $inventoryRequest->warehouse?->name ?? '-';
        $result = [];

        foreach ($rows as $row) {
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
            ];
        }

        return $result;
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }
}
