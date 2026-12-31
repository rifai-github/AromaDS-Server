<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RentalDetail extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'master_rental_id',
        'item_type', // 'product_category', 'product', or 'product_type' (legacy)
        'item_id', // polymorphic ID
        'product_type_id', // Legacy - kept for backward compatibility
        'product_category_id',
        'master_product_id',
        'service_frequency_multiplier',
        'quantity',
        'bom_rental_qty',
        'auto_expand', // Auto expand product_category to products
        'unit',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'service_frequency_multiplier' => 'integer',
        'quantity' => 'integer',
        'auto_expand' => 'boolean',
    ];

    // Relationships
    public function masterRental()
    {
        return $this->belongsTo(MasterRental::class);
    }

    public function productType()
    {
        return $this->belongsTo(ProductType::class);
    }

    public function productCategory()
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public function masterProduct()
    {
        return $this->belongsTo(MasterProduct::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * XFreqService interval rule (service_frequency_multiplier).
     *
     * CONFIRMED client rule (10 Jul 2026): the multiplier is an interval measured
     * in SERVICE COUNT, not time. A material is replaced at service #n when
     * (n - 1) % multiplier == 0. Service #1 = install (all materials fresh), so a
     * multiplier of e.g. 12 means the material recurs at services 1, 13, 25...
     * A multiplier of 0 = permanent unit (Diffuser/UV): present only at install,
     * never on a recurring service.
     *
     * Backward compatible: a null multiplier (never configured) always returns
     * true so legacy rentals keep their full-BOM behaviour. An unknown sequence
     * also returns true (fail-open).
     *
     * @param  int|null  $sequence  1-based service ordinal (install = 1)
     */
    public function isDueAtServiceSequence(?int $sequence): bool
    {
        $multiplier = $this->service_frequency_multiplier;

        // Never configured -> preserve legacy behaviour (always include).
        if ($multiplier === null) {
            return true;
        }

        $multiplier = (int) $multiplier;

        // Permanent unit: only fresh at install (sequence 1), never on recurring service.
        if ($multiplier === 0) {
            return $sequence === 1;
        }

        // Cannot determine the ordinal -> fail open (include).
        if ($sequence === null || $sequence < 1) {
            return true;
        }

        return (($sequence - 1) % $multiplier) === 0;
    }

    // Scopes
    public function scopeByProductType($query, $productTypeId)
    {
        return $query->where('product_type_id', $productTypeId);
    }

    public function scopeByProductCategory($query, $productCategoryId)
    {
        return $query->where('product_category_id', $productCategoryId);
    }

    public function scopeByMasterProduct($query, $masterProductId)
    {
        return $query->where('master_product_id', $masterProductId);
    }

    // Many-to-Many relationship for allowed products (Material List)
    public function allowedProducts()
    {
        return $this->belongsToMany(
            MasterProduct::class,
            'rental_detail_materials',
            'rental_detail_id',
            'master_product_id'
        )
            ->withPivot(['is_selected', 'sort_order'])
            ->withTimestamps()
            ->orderBy('rental_detail_materials.sort_order');
    }

    // Get only selected products from material list (raw pivot flag; use effectiveAllowedProducts()
    // to know what is actually allowed)
    public function selectedProducts()
    {
        return $this->allowedProducts()->wherePivot('is_selected', true);
    }

    /*
     * Komponen yang diijinkan (catatan klien #2, dijawab 6 Des 2026).
     *
     * - Keanggotaan Material List = baris rental_detail_materials (diatur di modal "Daftar Material").
     * - Penyempitan = baris yang is_selected = 1 (diatur di modal pensil "Komponen yang diijinkan").
     * - Penyempitan KOSONG = semua produk Material List diijinkan. Bila ada yang dipilih, hanya itu
     *   (ditambah produk default rental_details.master_product_id, yang selalu diijinkan) yang boleh.
     * - Data lama menyimpan semua baris is_selected = 1. Itu (atau pilihan + default yang menutup
     *   seluruh Material List) setara dengan "semua", jadi diperlakukan sebagai TIDAK dipersempit.
     *
     * Berlaku untuk semua pembaca daftar produk rental detail (Material Assign, Job Assign,
     * Job Schedule, Job Advice, ...). Jangan membaca pivot is_selected langsung.
     */

    /**
     * Pak Hengky 12 Des 2026: produk default baris Fragrance dibiarkan kosong (aroma MA ikut SQ;
     * kosong kalau SQ kosong). Diffuser, cleaner, dll tetap punya default.
     */
    public static function isFragranceScope($productCategoryId, $productTypeId = null): bool
    {
        $names = \Illuminate\Support\Facades\DB::table('product_categories')->where('id', $productCategoryId)->value('name')
            .' '.\Illuminate\Support\Facades\DB::table('product_types')->where('id', $productTypeId)->value('name');

        return str_contains(strtolower($names), 'fragran');
    }

    /** ID master rental yang punya komponen Fragrance: hanya ruangan rental ini yang wajib aroma di SQ. */
    public static function fragranceRentalIds(): array
    {
        return static::query()
            ->where(fn ($query) => $query
                ->whereHas('productCategory', fn ($category) => $category->where('name', 'like', '%fragran%'))
                ->orWhereHas('productType', fn ($type) => $type->where('name', 'like', '%fragran%')))
            ->distinct()
            ->pluck('master_rental_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Inti aturan, dipakai juga oleh pembaca berbasis query builder.
     *
     * @param  array<int, int>  $memberIds  produk Material List (urut sort_order)
     * @param  array<int, int>  $selectedIds  produk dengan is_selected = 1
     * @return array{narrowed: bool, allowed: array<int, int>, selected: array<int, int>}
     */
    public static function resolveMaterialSelection(array $memberIds, array $selectedIds, $defaultProductId = null): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        $selected = array_values(array_intersect($memberIds, array_map('intval', $selectedIds)));
        $defaultProductId = $defaultProductId ? (int) $defaultProductId : null;

        $covered = $selected;
        if ($defaultProductId && in_array($defaultProductId, $memberIds, true)) {
            $covered[] = $defaultProductId;
        }

        $narrowed = ! empty($selected) && ! empty(array_diff($memberIds, $covered));
        if (! $narrowed) {
            return ['narrowed' => false, 'allowed' => $memberIds, 'selected' => []];
        }

        $allowed = array_values(array_filter(
            $memberIds,
            fn ($id) => in_array($id, $selected, true) || $id === $defaultProductId
        ));

        return ['narrowed' => true, 'allowed' => $allowed, 'selected' => $selected];
    }

    private function materialSelection(?\Illuminate\Support\Collection $members = null): array
    {
        $members ??= $this->relationLoaded('allowedProducts')
            ? $this->allowedProducts
            : $this->allowedProducts()->get();

        return self::resolveMaterialSelection(
            $members->pluck('id')->all(),
            $members->filter(fn ($product) => (bool) ($product->pivot->is_selected ?? false))->pluck('id')->all(),
            $this->master_product_id
        );
    }

    /** Ada penyempitan "komponen yang diijinkan" yang benar-benar membatasi Material List. */
    public function hasNarrowedMaterialSelection(): bool
    {
        return $this->materialSelection()['narrowed'];
    }

    /** @return array<int, int> produk pilihan penyempitan; [] bila tidak dipersempit (= semua). */
    public function narrowedMaterialProductIds(): array
    {
        return $this->materialSelection()['selected'];
    }

    /** @return array<int, int> id produk yang diijinkan, urut sort_order Material List. */
    public function effectiveAllowedProductIds(): array
    {
        return $this->materialSelection()['allowed'];
    }

    /**
     * Produk yang diijinkan (MasterProduct + pivot), urut sort_order. Memakai relasi allowedProducts
     * yang sudah di-eager-load bila ada, jadi relasi turunan (productType, dst.) ikut terbawa.
     */
    public function effectiveAllowedProducts(): \Illuminate\Support\Collection
    {
        $members = $this->relationLoaded('allowedProducts')
            ? $this->allowedProducts
            : $this->allowedProducts()->get();
        $allowedIds = $this->materialSelection($members)['allowed'];

        return $members->filter(fn ($product) => in_array((int) $product->id, $allowedIds, true))->values();
    }

    /** Query relasi yang sudah dibatasi ke produk yang diijinkan (untuk ->with(...)->get()). */
    public function effectiveAllowedProductsQuery()
    {
        $query = $this->allowedProducts();
        $selection = $this->materialSelection();

        if ($selection['narrowed']) {
            $query->whereIn('master_products.id', $selection['allowed']);
        }

        return $query;
    }

    /**
     * Versi massal untuk pembaca berbasis DB::table.
     *
     * @param  iterable<int>  $rentalDetailIds
     * @return array<int, array{narrowed: bool, allowed: array<int, int>, selected: array<int, int>}>
     */
    public static function materialSelectionsFor(iterable $rentalDetailIds): array
    {
        $ids = collect($rentalDetailIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $defaults = \Illuminate\Support\Facades\DB::table('rental_details')
            ->whereIn('id', $ids)
            ->pluck('master_product_id', 'id');

        return \Illuminate\Support\Facades\DB::table('rental_detail_materials')
            ->select('rental_detail_id', 'master_product_id', 'is_selected')
            ->whereIn('rental_detail_id', $ids)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('rental_detail_id')
            ->map(fn ($rows, $detailId) => self::resolveMaterialSelection(
                $rows->pluck('master_product_id')->all(),
                $rows->filter(fn ($row) => (bool) $row->is_selected)->pluck('master_product_id')->all(),
                $defaults[$detailId] ?? null
            ))
            ->all();
    }

    /** Apakah produk ini diijinkan untuk rental detail tersebut (validasi server). */
    public static function allowsProduct($rentalDetailId, $productId): bool
    {
        $selection = self::materialSelectionsFor([(int) $rentalDetailId])[(int) $rentalDetailId] ?? null;

        return $selection !== null && in_array((int) $productId, $selection['allowed'], true);
    }

    // Polymorphic relationship for item (ProductCategory/ProductType or MasterProduct)
    public function item()
    {
        if ($this->item_type === 'product_category') {
            return $this->belongsTo(ProductCategory::class, 'item_id');
        }
        if ($this->item_type === 'product_type') {
            return $this->belongsTo(ProductType::class, 'item_id');
        }

        return $this->belongsTo(MasterProduct::class, 'item_id');
    }

    // Get the polymorphic item instance
    public function getItemInstance()
    {
        if ($this->item_type === 'product_category') {
            return ProductCategory::find($this->item_id);
        }
        if ($this->item_type === 'product_type') {
            return ProductType::find($this->item_id);
        }

        return MasterProduct::find($this->item_id);
    }

    // Scope for product type items
    public function scopeProductTypeItems($query)
    {
        return $query->where('item_type', 'product_type');
    }

    // Scope for product items
    public function scopeProductItems($query)
    {
        return $query->where('item_type', 'product');
    }

    // Scope for auto-expandable items
    public function scopeAutoExpandable($query)
    {
        return $query->where('auto_expand', true);
    }
}
