<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use Illuminate\Http\Request;

class StockViewController extends Controller
{
    /**
     * Read-only stock listing (item name + warehouse qty) for Marketing.
     */
    public function index(Request $request)
    {
        $warehouses = Warehouse::orderBy('name')->get(['id', 'name', 'warehouse_code']);

        $query = WarehouseProduct::with(['masterProduct:id,name,sku', 'warehouse:id,name'])
            ->whereHas('masterProduct', function ($q) {
                $q->where('is_active', true);
            });

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('masterProduct', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        // Kotak "Filter..." per kolom dari layout (th[data-column] -> filter[kolom]).
        $filters = (array) $request->input('filter', []);
        foreach (['name' => 'name', 'sku' => 'sku'] as $key => $column) {
            if (filled($filters[$key] ?? null)) {
                $value = trim((string) $filters[$key]);
                $query->whereHas('masterProduct', fn ($q) => $q->where($column, 'like', "%{$value}%"));
            }
        }
        if (filled($filters['warehouse'] ?? null)) {
            $value = trim((string) $filters['warehouse']);
            $query->whereHas('warehouse', fn ($q) => $q->where('name', 'like', "%{$value}%"));
        }
        if (filled($filters['quantity'] ?? null) && is_numeric(str_replace(['.', ','], ['', '.'], (string) $filters['quantity']))) {
            $query->where('warehouse_products.quantity', (float) str_replace(['.', ','], ['', '.'], (string) $filters['quantity']));
        }

        // QA 3 Des 2026: sortir ascending/descending dari judul kolom (sort & direction, pola
        // global layout th[data-column]). Diurutkan di server supaya berlaku lintas halaman,
        // bukan hanya 25 baris yang sedang tampil. Default tetap qty terbanyak dulu.
        $direction = strtolower((string) $request->input('direction')) === 'asc' ? 'asc' : 'desc';
        $sortable = [
            'name' => '(SELECT name FROM master_products WHERE master_products.id = warehouse_products.master_product_id)',
            'sku' => '(SELECT sku FROM master_products WHERE master_products.id = warehouse_products.master_product_id)',
            'warehouse' => '(SELECT name FROM warehouses WHERE warehouses.id = warehouse_products.warehouse_id)',
            'quantity' => 'warehouse_products.quantity',
        ];
        $sort = array_key_exists((string) $request->input('sort'), $sortable) ? (string) $request->input('sort') : 'quantity';
        if (! $request->filled('sort')) {
            $direction = 'desc';
        }

        $stocks = $query->orderByRaw($sortable[$sort].' '.$direction)
            ->orderBy('warehouse_products.id')
            ->paginateStd(25)
            ->withQueryString();

        return view('marketing.stock-view.index', compact('stocks', 'warehouses'));
    }
}
