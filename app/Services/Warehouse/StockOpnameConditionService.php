<?php

namespace App\Services\Warehouse;

use App\Models\MasterProduct;
use App\Models\SerialNumber;
use App\Models\StockOpname;
use Illuminate\Support\Collection;

/**
 * Tim 6 Des 2026: stock opname per kondisi barang. User opname 3x (Baru, Bekas, Rusak) dan
 * stok tiap kondisi dihitung terpisah, jadi 3 unit Baru + opname 4 unit Bekas = 7 unit
 * (bukan saling menimpa).
 *
 * Kondisi hanya tercatat per Serial Number unit (serial_numbers.condition_status). Barang
 * tanpa SN unit (refill, baterai, consumable) belum punya kondisi di sistem, jadi stoknya
 * dihitung di opname Baru saja; di opname Bekas/Rusak barang itu tidak ditampilkan.
 */
class StockOpnameConditionService
{
    public const LABELS = [
        SerialNumber::CONDITION_NEW => 'Baru',
        SerialNumber::CONDITION_SECOND_READY => 'Bekas',
        SerialNumber::CONDITION_DAMAGED => 'Rusak',
    ];

    /** Status opname yang masih bisa menghasilkan adjustment (belum selesai). */
    private const OPEN_STATUSES = ['in-progress', 'waiting for approval', 'approved'];

    public static function label(?string $condition): string
    {
        if ($condition === null || $condition === '') {
            return 'Semua Kondisi';
        }

        return self::LABELS[$condition] ?? $condition;
    }

    /** SN tanpa kondisi (data lama) dianggap Baru. */
    public static function normalizeCondition(?string $condition): string
    {
        return $condition && isset(self::LABELS[$condition]) ? $condition : SerialNumber::CONDITION_NEW;
    }

    public function tracksCondition(?MasterProduct $product): bool
    {
        return (bool) $product?->requiresUniqueSerialNumber();
    }

    public function allowsProduct(?string $condition, ?MasterProduct $product): bool
    {
        if ($condition === null || $condition === '') {
            return true;
        }

        return $this->tracksCondition($product) || $condition === SerialNumber::CONDITION_NEW;
    }

    /** SN unit yang ada di gudang ini dan bisa dihitung/di-adjust (sama dengan Stock Adjustment). */
    public function warehouseSerialQuery(int $warehouseId)
    {
        return SerialNumber::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('status', ['ready', 'available'])
            ->where(function ($query) {
                $query->whereNull('location_type')->orWhere('location_type', 'warehouse');
            })
            ->whereDoesntHave('unitOnWalls', function ($query) {
                $query->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall']);
            });
    }

    /**
     * @return array<int, int> master_product_id => jumlah SN dengan kondisi ini di gudang
     */
    public function systemStockByProduct(int $warehouseId, string $condition): array
    {
        return $this->warehouseSerialQuery($warehouseId)
            ->where(function ($query) use ($condition) {
                $query->where('condition_status', $condition);
                if ($condition === SerialNumber::CONDITION_NEW) {
                    $query->orWhereNull('condition_status')->orWhere('condition_status', '');
                }
            })
            ->get(['master_product_id', 'serial_number'])
            ->unique(fn ($row) => $row->master_product_id.'|'.trim((string) $row->serial_number))
            ->countBy('master_product_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @return Collection<string, string> serial_number => kondisi, untuk satu produk di gudang
     */
    public function warehouseSerialConditions(int $warehouseId, int $productId): Collection
    {
        return $this->warehouseSerialQuery($warehouseId)
            ->where('master_product_id', $productId)
            ->get(['serial_number', 'condition_status'])
            ->mapWithKeys(fn ($row) => [trim((string) $row->serial_number) => self::normalizeCondition($row->condition_status)]);
    }

    /**
     * SN yang sudah di-scan di opname kondisi LAIN gudang yang sama dan belum selesai. SN ini
     * tidak dikurangi dari stok: unitnya ada, hanya beda tumpukan kondisi.
     *
     * @return array<string, StockOpname> serial_number => opname
     */
    public function serialsScannedInOtherOpenOpnames(StockOpname $stockOpname): array
    {
        $others = StockOpname::query()
            ->with('stockOpnameDetails')
            ->where('warehouse_id', $stockOpname->warehouse_id)
            ->where('id', '!=', $stockOpname->id)
            ->whereNotNull('condition_status')
            ->where('condition_status', '!=', (string) $stockOpname->condition_status)
            ->whereIn('status', self::OPEN_STATUSES)
            ->get();

        $map = [];
        foreach ($others as $other) {
            foreach ($other->stockOpnameDetails as $detail) {
                foreach ((array) ($detail->scanned_serial_numbers ?? []) as $serial) {
                    $serial = trim((string) $serial);
                    if ($serial !== '' && ! isset($map[$serial])) {
                        $map[$serial] = $other;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Catatan untuk operator saat SN di-scan di opname berkondisi.
     */
    public function scanNote(StockOpname $stockOpname, int $productId, string $serialNumber): ?string
    {
        if (! $stockOpname->condition_status) {
            return null;
        }

        $notes = [];
        $recorded = $this->warehouseSerialConditions((int) $stockOpname->warehouse_id, $productId)->get($serialNumber);
        if ($recorded && $recorded !== $stockOpname->condition_status) {
            $notes[] = 'Tercatat '.self::label($recorded).', kondisinya diubah jadi '.self::label($stockOpname->condition_status).' saat Create Adjustment.';
        }

        $other = $this->serialsScannedInOtherOpenOpnames($stockOpname)[$serialNumber] ?? null;
        if ($other) {
            $notes[] = 'SN ini juga sudah di-scan di opname '.self::label($other->condition_status).' '.($other->opname_number ?? $other->opname_no).'.';
        }

        return $notes ? implode(' ', $notes) : null;
    }
}
