<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WarehouseProduct extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'warehouse_id',
        'master_product_id',
        'quantity',
        'minimum_stock',
        'maximum_stock',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'quantity' => 'integer',
        'minimum_stock' => 'integer',
        'maximum_stock' => 'integer'
    ];

    // Relationships
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function masterProduct()
    {
        return $this->belongsTo(MasterProduct::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class, 'master_product_id', 'master_product_id')
                    ->where('warehouse_id', $this->warehouse_id);
    }

    /**
     * Stok siap pakai = quantity - unit Rusak yang masih di gudang, aturan yang sama dengan
     * Warehouse Detail Stock (Topan 15 & 16 Des 2026: Material Assign 5 padahal ready 4 + rusak 1).
     *
     * @return array<string, float> kunci "warehouse_id:master_product_id"
     */
    public static function usableQuantities(iterable $warehouseIds, iterable $productIds): array
    {
        $broken = SerialNumber::query()
            ->brokenInWarehouse()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('master_product_id', $productIds)
            ->selectRaw('warehouse_id, master_product_id, count(*) as total')
            ->groupBy('warehouse_id', 'master_product_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->warehouse_id.':'.$row->master_product_id => (int) $row->total]);

        return self::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('master_product_id', $productIds)
            ->get(['warehouse_id', 'master_product_id', 'quantity'])
            ->mapWithKeys(function ($stock) use ($broken) {
                $key = $stock->warehouse_id.':'.$stock->master_product_id;

                return [$key => max(0, (float) $stock->quantity - $broken->get($key, 0))];
            })
            ->all();
    }

    public static function usableQuantity($warehouseId, $productId): float
    {
        return self::usableQuantities([$warehouseId], [$productId])[$warehouseId.':'.$productId] ?? 0;
    }

    // Scopes
    public function scopeByWarehouse($query, $warehouseId)
    {
        return $query->where('warehouse_id', $warehouseId);
    }

    public function scopeByMasterProduct($query, $masterProductId)
    {
        return $query->where('master_product_id', $masterProductId);
    }

    public function scopeLowStock($query)
    {
        return $query->whereColumn('quantity', '<=', 'minimum_stock');
    }

    public function scopeOutOfStock($query)
    {
        return $query->where('quantity', '<=', 0);
    }

    public function scopeOverStock($query)
    {
        return $query->whereColumn('quantity', '>', 'maximum_stock');
    }

    public function scopeInStock($query)
    {
        return $query->where('quantity', '>', 0);
    }

    // Accessors
    public function getFormattedQuantityAttribute()
    {
        return number_format($this->quantity, 0, ',', '.');
    }

    public function getFormattedMinStockAttribute()
    {
        return number_format($this->minimum_stock, 0, ',', '.');
    }

    public function getFormattedMaxStockAttribute()
    {
        return number_format($this->maximum_stock, 0, ',', '.');
    }

    public function getIsLowStockAttribute()
    {
        return $this->quantity <= $this->minimum_stock;
    }

    public function getIsOutOfStockAttribute()
    {
        return $this->quantity <= 0;
    }

    public function getIsOverStockAttribute()
    {
        return $this->quantity > $this->maximum_stock;
    }

    public function getStockStatusAttribute()
    {
        if ($this->is_out_of_stock) {
            return 'out_of_stock';
        } elseif ($this->is_low_stock) {
            return 'low_stock';
        } elseif ($this->is_over_stock) {
            return 'over_stock';
        } else {
            return 'normal';
        }
    }

    public function getStockStatusTextAttribute()
    {
        $statuses = [
            'out_of_stock' => 'Out of Stock',
            'low_stock' => 'Low Stock',
            'over_stock' => 'Over Stock',
            'normal' => 'Normal'
        ];
        return $statuses[$this->stock_status] ?? 'Unknown';
    }

    public function getStockValueAttribute()
    {
        return $this->quantity * 0; // No average_cost column in database
    }

    public function getFormattedStockValueAttribute()
    {
        return currency_symbol().' ' . number_format($this->stock_value, 0, ',', '.');
    }
}
