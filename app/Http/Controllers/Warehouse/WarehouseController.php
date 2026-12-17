<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Warehouse;
use App\Http\Traits\ColumnFilterTrait;
use App\Models\Branch;
use App\Models\User;
use App\Models\MasterProduct;
use App\Models\WarehouseType;
use App\Services\Warehouse\BranchWarehouseResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class WarehouseController extends Controller
{
    private const BRANCH_WAREHOUSE_TYPE_CODE = 'BRANCH';
    private const CENTER_WAREHOUSE_TYPE_CODE = 'CENTER';

    use ColumnFilterTrait, \App\Http\Traits\AccessControlFilterTrait;

    public function index(Request $request)
    {
        // Optimized JSON response for Select Options / Dropdowns
        if ($request->expectsJson() || $request->is('api/*')) {
            $query = Warehouse::select('id', 'name', 'warehouse_code', 'branch_id')
                ->where('is_active', true)
                ->orderBy('name');

            if ($request->filled('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            // Apply Access Control for dropdowns
            $query = $this->applyAccessControlFilter($query, null, 'created_by', null, 'branch_id', null, 'id');

            return response()->json([
                'status' => 'success',
                'data' => $query->get()
            ]);
        }

        $query = Warehouse::with(['branch', 'warehouseType', 'managerUser', 'updatedBy', 'createdBy']);

        // Apply column filters
        $this->applyColumnFilters($query, 'warehousesTable', [
            'warehouse_code' => ['column' => 'warehouse_code'],
            'name' => ['column' => 'name'],
            'branch__name' => ['relation' => 'branch', 'column' => 'name'],
            'warehouseType__name' => ['relation' => 'warehouseType', 'column' => 'name'],
            'address' => ['column' => 'address'],
            'manager' => ['column' => 'manager'], // String column
            'is_center' => ['column' => 'is_center', 'boolean' => true],
            'is_default' => ['column' => 'is_default', 'boolean' => true],
            'is_active' => ['column' => 'is_active', 'boolean' => true],
            'createdBy__name' => ['relation' => 'createdBy', 'column' => 'name'],
            'created_at' => ['column' => 'created_at', 'type' => 'date'],
            'updatedBy__name' => ['relation' => 'updatedBy', 'column' => 'name'],
            'updated_at' => ['column' => 'updated_at', 'type' => 'date'],
        ]);

        // Apply Access Control
        // Uses 'branch_id' for branch separation and 'id' (itself) for warehouse manager matching
        $query = $this->applyAccessControlFilter($query, null, 'created_by', null, 'branch_id', null, 'id');

        // Filtering
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        // [Global Soft Delete] Default Filter: Active Only
        // If no is_active/status filter is present, default to active
        $isActiveKey = null;
        if ($request->has('is_active')) $isActiveKey = 'is_active';
        elseif ($request->has('status')) $isActiveKey = 'status';

        if (!$isActiveKey) {
             // Default to Active
             $request->merge(['is_active' => '1']);
             $query->where('is_active', true);
        } elseif ($request->input($isActiveKey) === 'all') {
            // Show all (do nothing to query)
        } else {
            // Handle specific status (active/inactive)
            $val = $request->input($isActiveKey);
            $boolVal = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            // Handle 'active'/'inactive' strings if passed
            if ($val === 'active') $boolVal = true;
            if ($val === 'inactive') $boolVal = false;
            
            $query->where('is_active', $boolVal);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('warehouse_code', 'like', '%' . $search . '%')
                  ->orWhere('name', 'like', '%' . $search . '%')
                  ->orWhere('address', 'like', '%' . $search . '%')
                  ->orWhereHas('branch', function ($branchQuery) use ($search) {
                      $branchQuery->where('name', 'like', '%' . $search . '%');
                  });
            });
        }

        $warehouses = $query->orderBy('created_at', 'desc')->paginateStd(25);

        $branches = Branch::all();
        $users = User::all();

        return view('warehouse.warehouses.index', compact('warehouses', 'branches', 'users'));
    }

    public function create()
    {
        $branches = Branch::all();
        $users = User::all();
        $warehouseTypes = WarehouseType::active()->get();

        // Return JSON for API requests
        if (request()->expectsJson() || request()->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'branches' => $branches,
                    'users' => $users,
                    'warehouse_types' => $warehouseTypes
                ]
            ]);
        }

        return view('warehouse.warehouses.create', compact('branches', 'users', 'warehouseTypes'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'warehouse_type_id' => $request->input('warehouse_type_id')
                ?: $this->resolveDefaultWarehouseTypeId($request),
        ]);

        $this->normalizeBooleanFlags($request, ['is_active', 'is_center', 'is_default']);

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            // Mas Topan 15 Des 2026: gudang pusat tidak memakai cabang.
            'branch_id' => [\Illuminate\Validation\Rule::requiredIf(! filter_var($request->is_center, FILTER_VALIDATE_BOOLEAN)), 'nullable', 'exists:branches,id'],
            'warehouse_type_id' => 'required|exists:warehouse_types,id',
            'is_default' => 'nullable|boolean',
            'warehouse_code' => 'nullable|string|max:50|unique:warehouses,warehouse_code',
            'address' => 'nullable|string',
            'phone' => 'nullable|string|max:20',
            'manager' => 'nullable|string|max:100',
            'is_active' => 'required|boolean',
            'is_center' => 'required|boolean',
        ]);

        $isActive = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN);
        $isDefault = $request->branch_id ? $this->resolveRequestedDefault($request, $isActive, $request->branch_id) : false;

        if ($isDefault && ! $isActive) {
            $validator->after(function ($validator) {
                $validator->errors()->add('is_default', 'Warehouse nonaktif tidak bisa menjadi Gudang Default.');
            });
        }

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        // Use provided warehouse code or auto-generate
        $warehouseCode = $request->warehouse_code ?: $this->generateWarehouseCode();

        $warehouse = DB::transaction(function () use ($request, $warehouseCode, $isDefault) {
            $warehouse = Warehouse::create([
                'warehouse_code' => $warehouseCode,
                'name' => $request->name,
                'branch_id' => $request->branch_id ?: null,
                'warehouse_type_id' => $request->warehouse_type_id,
                'address' => $request->address,
                'phone' => $request->phone,
                'manager' => $request->manager,
                'is_active' => $request->is_active,
                'is_center' => $request->is_center,
                'is_default' => $isDefault,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            if ($isDefault) {
                $this->clearOtherDefaults($warehouse);
            }

            return $warehouse;
        });

        // Sync admins if provided
        if ($request->has('admins')) {
            $warehouse->admins()->sync($request->admins);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Warehouse created successfully',
            'data' => $warehouse->load(['branch', 'warehouseType', 'createdBy', 'updatedBy'])
        ]);
    }

    public function show(Warehouse $warehouse)
    {
        $warehouse->load([
            'branch', 
            'warehouseType', 
            'updatedBy', 
            'createdBy',
            'managerUser',
            'admins',
            'warehouseProducts.masterProduct.productCategory',
            'warehouseProducts.masterProduct.packagingSize'
        ]);
        
        // Return JSON for API requests
        if (request()->expectsJson() || request()->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'data' => $warehouse
            ]);
        }
        
        // Return view for web requests
        $warehouse->load([
            'stockOpnames',
            'stockAdjustments',
            'serialNumbers.masterProduct'
        ]);
        
        // Get warehouse statistics from warehouseProducts
        $totalProducts = $warehouse->warehouseProducts()->count();
        $totalStock = $warehouse->warehouseProducts()->sum('quantity');
        $lowStockProducts = $warehouse->warehouseProducts()
            ->whereColumn('quantity', '<=', 'minimum_stock')
            ->where('quantity', '>', 0)
            ->count();
        $outOfStockProducts = $warehouse->warehouseProducts()
            ->where('quantity', '<=', 0)
            ->count();

        return view('warehouse.warehouses.show', compact('warehouse', 'totalProducts', 'totalStock', 'lowStockProducts', 'outOfStockProducts'));
    }

    private const MOVEMENT_TYPE_LABELS = [
        'in' => 'In',
        'out' => 'Out',
        'purchase' => 'Purchase',
        'sale' => 'Sale',
        'transfer_in' => 'Transfer In',
        'transfer_out' => 'Transfer Out',
        'adjustment_in' => 'Adjustment In',
        'adjustment_out' => 'Adjustment Out',
        'issue' => 'Issue',
        'return' => 'Return',
    ];

    /**
     * Pak Hengky 17 Des 2026: tab Inventory Movements dulu hanya memuat 100 transaksi terbaru.
     * Sekarang per halaman dari server, jadi semua transaksi bisa dilihat & dicari.
     */
    public function movements(Request $request, Warehouse $warehouse)
    {
        $total = $warehouse->inventoryMovements()->count();
        $query = $warehouse->inventoryMovements()->with('masterProduct:id,name,sku');

        $filters = [
            'type' => function ($q, $term) {
                $types = array_keys(array_filter(self::MOVEMENT_TYPE_LABELS, fn ($label) => stripos($label, $term) !== false));
                $q->whereIn('movement_type', $types);
            },
            'product' => fn ($q, $term) => $q->whereHas('masterProduct', fn ($p) => $p
                ->where(fn ($n) => $n->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%"))),
            'quantity' => fn ($q, $term) => $q->where('quantity', 'like', '%'.ltrim($term, '+').'%'),
            'reference' => fn ($q, $term) => $q->where(fn ($r) => $r
                ->where('reference_no', 'like', "%{$term}%")->orWhere('movement_no', 'like', "%{$term}%")),
            'notes' => fn ($q, $term) => $q->where('notes', 'like', "%{$term}%"),
        ];
        $columns = ['date', 'type', 'product', 'quantity', 'reference', 'notes'];

        $search = trim((string) $request->input('search.value'));
        if ($search !== '') {
            $query->where(function ($any) use ($filters, $search) {
                foreach ($filters as $filter) {
                    $any->orWhere(fn ($q) => $filter($q, $search));
                }
            });
        }

        foreach ($columns as $index => $column) {
            $term = trim((string) $request->input("columns.{$index}.search.value"));
            if ($term === '') {
                continue;
            }
            if ($column === 'date') {
                // Datepicker memakai nama bulan Indonesia (17/Des/2026).
                $term = strtr($term, ['Mei' => 'May', 'Agu' => 'Aug', 'Okt' => 'Oct', 'Des' => 'Dec']);
                $date = \Carbon\Carbon::canBeCreatedFromFormat($term, 'd/M/Y') ? \Carbon\Carbon::createFromFormat('d/M/Y', $term) : null;
                $date ? $query->whereDate('created_at', $date->toDateString()) : $query->whereRaw('1 = 0');
            } else {
                $query->where(fn ($q) => $filters[$column]($q, $term));
            }
        }

        $filtered = (clone $query)->count();

        $direction = $request->input('order.0.dir') === 'asc' ? 'asc' : 'desc';
        match ($columns[(int) $request->input('order.0.column')] ?? 'date') {
            'type' => $query->orderBy('movement_type', $direction),
            'product' => $query->orderBy(
                \App\Models\MasterProduct::select('name')->whereColumn('master_products.id', 'inventory_movements.master_product_id')->limit(1),
                $direction
            ),
            'quantity' => $query->orderBy('quantity', $direction),
            'reference' => $query->orderBy('reference_no', $direction),
            'notes' => $query->orderBy('notes', $direction),
            default => $query->orderBy('created_at', $direction),
        };

        $rows = $query->orderBy('id', $direction)
            ->skip(max(0, (int) $request->input('start')))
            ->take(min(100, max(1, (int) $request->input('length', 25))))
            ->get();

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $rows->map(function ($movement) {
                $incoming = in_array($movement->movement_type, ['in', 'purchase', 'transfer_in', 'adjustment_in', 'return'], true);
                $quantity = (int) $movement->quantity;
                $product = $movement->masterProduct;
                $reference = $movement->reference_no ?: $movement->movement_no;

                return [
                    e($movement->created_at?->format('d/M/Y H:i') ?? '-'),
                    '<span class="badge '.($incoming ? 'badge-success' : 'badge-danger').'">'
                        .e(self::MOVEMENT_TYPE_LABELS[$movement->movement_type] ?? ($movement->movement_type ?: 'Unknown')).'</span>',
                    $product
                        ? '<strong>'.e($product->name).'</strong>'.($product->sku ? '<br><small class="text-gray-500">'.e($product->sku).'</small>' : '')
                        : '<span class="text-gray-400">Product ID: '.e($movement->master_product_id ?? '-').'</span>',
                    '<span class="badge '.($quantity >= 0 ? 'badge-success' : 'badge-danger').'" style="font-size: 0.9em;">'
                        .($quantity >= 0 ? '+' : '').number_format($quantity, 0, ',', '.').'</span>',
                    $reference
                        ? '<span class="badge badge-info">'.e($reference).'</span>'
                            .($movement->reference_no && $movement->reference_type ? '<br><small class="text-gray-500">'.e(str_replace('_', ' ', ucfirst($movement->reference_type))).'</small>' : '')
                        : '<span class="text-gray-400">-</span>',
                    e(trim((string) $movement->notes) ?: '-'),
                ];
            }),
        ]);
    }

    public function edit(Warehouse $warehouse)
    {
        $branches = Branch::all();

        // 2 Des 2026: cabang BSD-PUSAT di-soft-delete di Master Branch, gudangnya tetap aktif.
        // Tanpa ini dropdown Branch kosong dan browser diam-diam menolak Update (field required).
        if ($warehouse->branch_id && ! $branches->contains('id', $warehouse->branch_id)) {
            $currentBranch = Branch::withTrashed()->find($warehouse->branch_id);
            if ($currentBranch) {
                $branches->push($currentBranch);
            }
        }
        $users = User::all();
        $warehouseTypes = WarehouseType::active()->get();

        // Return JSON for API requests
        if (request()->expectsJson() || request()->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'warehouse' => $warehouse->load(['branch', 'warehouseType', 'updatedBy', 'createdBy', 'managerUser', 'admins']),
                    'branches' => $branches,
                    'users' => $users,
                    'warehouse_types' => $warehouseTypes
                ]
            ]);
        }

        return view('warehouse.warehouses.edit', compact('warehouse', 'branches', 'users', 'warehouseTypes'));
    }

    public function update(Request $request, Warehouse $warehouse)
    {
        $request->merge([
            'warehouse_type_id' => $request->input('warehouse_type_id')
                ?: $this->resolveDefaultWarehouseTypeId($request),
        ]);

        // The edit modal posts JSON booleans; the old `in:0,1,true,false` rule
        // casts false to '' and rejected every non-center/inactive edit.
        $this->normalizeBooleanFlags($request, ['is_active', 'is_center', 'is_default']);

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            // Mas Topan 15 Des 2026: gudang pusat tidak memakai cabang.
            'branch_id' => [\Illuminate\Validation\Rule::requiredIf(! filter_var($request->is_center, FILTER_VALIDATE_BOOLEAN)), 'nullable', 'exists:branches,id'],
            'warehouse_type_id' => 'required|exists:warehouse_types,id',
            'is_default' => 'nullable|boolean',
            'warehouse_code' => 'nullable|string|max:50|unique:warehouses,warehouse_code,' . $warehouse->id,
            'address' => 'nullable|string',
            'phone' => 'nullable|string|max:20',
            'manager' => 'nullable|string|max:100',
            'is_active' => 'required|boolean',
            'is_center' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'errors' => $validator->errors()
                ], 422);
            }
            return back()->withErrors($validator)->withInput();
        }

        // Use provided warehouse code or keep existing
        $warehouseCode = $request->warehouse_code ?: $warehouse->warehouse_code;

        // Convert boolean fields
        $isActive = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN);
        $isCenter = filter_var($request->is_center, FILTER_VALIDATE_BOOLEAN);

        $isDefault = $request->branch_id ? $this->resolveRequestedDefault($request, $isActive, $request->branch_id, $warehouse) : false;

        $defaultError = $isDefault && ! $isActive
            ? 'Warehouse nonaktif tidak bisa menjadi Gudang Default.'
            : $this->defaultLeavingError(
                $warehouse,
                $isActive && $isDefault && (int) $request->branch_id === (int) $warehouse->branch_id
            );

        if ($defaultError) {
            $validator->after(function ($validator) use ($defaultError) {
                $validator->errors()->add('is_default', $defaultError);
            });
        }

        if ($warehouse->is_active && ! $isActive && ! $this->canDeactivateWarehouse($warehouse)) {
            $validator->after(function ($validator) {
                $validator->errors()->add('is_active', 'Warehouse tidak bisa dinonaktifkan karena masih memiliki stok, SN aktif, atau dokumen inventory terbuka.');
            });
        }

        if ($validator->fails()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'errors' => $validator->errors()
                ], 422);
            }
            return back()->withErrors($validator)->withInput();
        }

        DB::transaction(function () use ($warehouse, $request, $warehouseCode, $isActive, $isCenter, $isDefault) {
            $warehouse->update([
                'warehouse_code' => $warehouseCode,
                'name' => $request->name,
                'branch_id' => $request->branch_id ?: null,
                'warehouse_type_id' => $request->warehouse_type_id,
                'address' => $request->address,
                'phone' => $request->phone,
                'manager' => $request->manager,
                'is_active' => $isActive,
                'is_center' => $isCenter,
                'is_default' => $isDefault,
                'updated_by' => Auth::id(),
            ]);

            if ($isDefault) {
                $this->clearOtherDefaults($warehouse);
            }
        });

        // Sync admins if provided
        if ($request->has('admins')) {
            $warehouse->admins()->sync($request->admins);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => 'Warehouse updated successfully',
                'data' => $warehouse->load(['branch', 'warehouseType', 'createdBy', 'updatedBy'])
            ]);
        }

        return redirect()->route('warehouse.warehouses.show', $warehouse->id)
            ->with('success', 'Warehouse updated successfully');
    }



    public function dashboard()
    {
        $totalWarehouses = Warehouse::count();
        $activeWarehouses = Warehouse::where('status', 'Active')->count();
        $inactiveWarehouses = Warehouse::where('status', 'Inactive')->count();

        $totalProducts = \App\Models\WarehouseProduct::sum('quantity');
        $totalValue = \App\Models\WarehouseProduct::join('master_products', 'warehouse_products.master_product_id', '=', 'master_products.id')
            ->selectRaw('SUM(warehouse_products.quantity * master_products.price) as total_value')
            ->first()->total_value ?? 0;

        $lowStockProducts = \App\Models\WarehouseProduct::where('quantity', '<=', 10)->count();
        $outOfStockProducts = \App\Models\WarehouseProduct::where('quantity', 0)->count();

        $recentWarehouses = Warehouse::with(['branch', 'pic'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        $warehouseStats = Warehouse::with(['products'])
            ->get()
            ->map(function ($warehouse) {
                return [
                    'warehouse_name' => $warehouse->warehouse_name,
                    'total_products' => $warehouse->products->count(),
                    'total_stock' => $warehouse->products->sum('quantity'),
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_warehouses' => $totalWarehouses,
                'active_warehouses' => $activeWarehouses,
                'inactive_warehouses' => $inactiveWarehouses,
                'total_products' => $totalProducts,
                'total_value' => $totalValue,
                'low_stock_products' => $lowStockProducts,
                'out_of_stock_products' => $outOfStockProducts,
                'recent_warehouses' => $recentWarehouses,
                'warehouse_stats' => $warehouseStats
            ]
        ]);
    }

    public function getWarehouses(Request $request)
    {
        $query = Warehouse::where('is_active', true)
            ->with(['branch'])
            ->orderBy('name');

        // Apply Access Control
        $query = $this->applyAccessControlFilter($query, null, 'created_by', null, 'branch_id', null, 'id');

        $warehouses = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $warehouses
        ]);
    }

    private function generateWarehouseCode()
    {
        $prefix = 'WH';
        $year = date('Y');
        $month = date('m');
        
        $lastWarehouse = Warehouse::where('warehouse_code', 'like', $prefix . $year . $month . '%')
            ->orderBy('warehouse_code', 'desc')
            ->first();

        if ($lastWarehouse) {
            $lastNumber = intval(substr($lastWarehouse->warehouse_code, -3));
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return $prefix . $year . $month . str_pad($newNumber, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Show detail stock for a specific product in warehouse
     */
    public function detailStock(Warehouse $warehouse, $productId)
    {
        $warehouse->load('admins');
        // Find the product with packaging size relationship
        $product = MasterProduct::with('packagingSize')->findOrFail($productId);
        
        // Get warehouse product
        $warehouseProduct = \App\Models\WarehouseProduct::where('warehouse_id', $warehouse->id)
            ->where('master_product_id', $productId)
            ->first();
        
        if (!$warehouseProduct) {
            return back()->with('error', 'Product not found in this warehouse.');
        }
        
        // Load inventory movements for this product in this warehouse
        $movements = \App\Models\InventoryMovement::where('warehouse_id', $warehouse->id)
            ->where('master_product_id', $productId)
            ->with(['creator', 'updater', 'masterProduct'])
            ->orderBy('movement_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();
        
        // Load serial numbers for this product in this warehouse
        // Eager load unitOnWalls with status filter for better performance
        $serialNumbers = \App\Models\SerialNumber::where('warehouse_id', $warehouse->id)
            ->where('master_product_id', $productId)
            ->with([
                'masterProduct', 
                'inventoryReceiving', 
                'unitOnWalls' => function($q) {
                    $q->where('status', 'active'); // Only load active unit on walls
                }
            ])
            ->orderBy('created_at', 'desc')
            ->get();
        
        // Format movements with description including SN info
        $formattedMovements = $movements->map(function($movement) use ($productId) {
            $description = $movement->notes ?? '';
            $userName = $movement->creator->name ?? ($movement->updater->name ?? 'System');
            $displayUserName = $userName;
            $displayUpdatedAt = $movement->updated_at ?? $movement->created_at;
            
            // Try to get SN info from reference
            if ($movement->reference_type === 'inventory_receiving' && $movement->reference_no) {
                $receiving = \App\Models\InventoryReceiving::where('receiving_number', $movement->reference_no)->first();
                if ($receiving) {
                    // Get SNs yang diinput di receiving ini untuk product ini
                    $sns = \App\Models\SerialNumber::where('inventory_receiving_id', $receiving->id)
                        ->where('master_product_id', $productId)
                        ->pluck('serial_number')
                        ->toArray();
                    
                    if (!empty($sns)) {
                        $snList = implode(', ', $sns);
                        $description = "{$movement->reference_no} - Produk baru dengan nomor SN {$snList}, ditambah dari {$userName}.";
                    } else {
                        $description = "{$movement->reference_no} - Produk baru, ditambah dari {$userName}.";
                    }
                } else {
                    // Fallback jika receiving tidak ditemukan
                    $description = "{$movement->reference_no} - Produk baru, ditambah dari {$userName}.";
                }
            } elseif ($movement->reference_type === 'inventory_issuing' && $movement->reference_no) {
                $issuing = \App\Models\InventoryIssuing::with('receivedBy')
                    ->where('issuing_number', $movement->reference_no)
                    ->first();
                if ($issuing) {
                    $takenByName = $issuing->receivedBy->name ?? $userName;
                    $displayUserName = $takenByName;
                    $displayUpdatedAt = $issuing->received_at ?? $displayUpdatedAt;

                    // Get SNs yang di-scan di issuing ini untuk product ini
                    $issuingItemRelations = ['serialNumber'];
                    if (\Illuminate\Support\Facades\Schema::hasTable('inventory_issuing_item_serials')) {
                        $issuingItemRelations[] = 'serialLinks.serialNumber';
                    }

                    $issuingItems = \App\Models\InventoryIssuingItem::where('inventory_issuing_id', $issuing->id)
                        ->where('product_id', $productId)
                        ->whereNotNull('serial_number_id')
                        ->with($issuingItemRelations)
                        ->get();
                    
                    $sns = $issuingItems->flatMap(function($item) {
                        $linkedSerials = $item->relationLoaded('serialLinks')
                            ? $item->serialLinks->pluck('serialNumber.serial_number')->filter()
                            : collect();

                        return $linkedSerials->isNotEmpty()
                            ? $linkedSerials
                            : collect([$item->serialNumber?->serial_number])->filter();
                    })->filter()->unique()->values()->toArray();
                    
                    if (!empty($sns)) {
                        $snList = implode(', ', $sns);
                        $description = "{$movement->reference_no} - Produk dengan nomor SN {$snList}, diambil oleh {$takenByName}.";
                    } else {
                        $description = "{$movement->reference_no} - Produk, diambil oleh {$takenByName}.";
                    }
                } else {
                    // Fallback jika issuing tidak ditemukan
                    $description = "{$movement->reference_no} - Produk, diambil oleh {$userName}.";
                }
            } else {
                // Untuk movement type lain, gunakan notes yang ada atau buat description default
                if (empty($description)) {
                    $typeText = $movement->movement_type === 'in' ? 'masuk' : 'keluar';
                    $referenceNo = $movement->reference_no ?? 'N/A';
                    $description = "Stock {$typeText} - {$referenceNo}, oleh {$userName}.";
                }
            }
            
            return [
                'id' => $movement->id,
                'date' => $movement->created_at,
                // quantity is always stored unsigned (magnitude); movement_type
                // carries direction. 'out' is the only decrementing type
                // (WarehouseProduct::decrement() vs increment() elsewhere) - sign
                // it here so the +/- shown matches what actually happened to stock.
                'adjustment' => $movement->movement_type === 'out' ? -abs($movement->quantity) : abs($movement->quantity),
                'description' => $description,
                'updated_by' => $displayUserName,
                'updated_at' => $displayUpdatedAt,
            ];
        });
        
        // Format serial numbers with status
        $formattedSerialNumbers = $serialNumbers->map(function($sn) {
            // Transfer status: unit on wall atau warehouse
            // Cek apakah SN sudah terpasang di unit on wall
            // Check if relationship is already loaded first (to avoid N+1 queries)
            $unitOnWall = null;
            if ($sn->relationLoaded('unitOnWalls')) {
                $unitOnWall = $sn->unitOnWalls->first(function($uow) {
                    return $uow->status === 'active';
                });
            } else {
                $unitOnWall = $sn->unitOnWalls()->where('status', 'active')->first();
            }
            
            $transferStatus = 'in warehouse';
            if ($unitOnWall || $sn->location_type === 'customer') {
                $transferStatus = 'unit on wall';
            } elseif ($sn->location_type === 'technician') {
                $transferStatus = 'with technician';
            }
            
            // Unit status: ready, broken, on service, in_use, on hand
            // Active Unit On Wall is the source of truth: installed units must remain "in use"
            // even if the SN status was temporarily changed to on_hand/on_hand_remove by an RF flow.
            $snStatus = strtolower($sn->status ?? 'ready');
            
            if ($unitOnWall) {
                $unitStatus = 'in use';
            } elseif ($snStatus === 'on_hand' || $snStatus === 'on_hand_remove') {
                $unitStatus = 'on hand';
            } else {
                $unitStatus = match (true) {
                    in_array($snStatus, ['broken', 'damaged'], true) => 'broken',
                    // Topan 15 Des 2026 (SN a1): status Ready + kondisi Rusak (Check SN) tampil Broken, bukan Ready.
                    $sn->effective_condition_status === \App\Models\SerialNumber::CONDITION_DAMAGED => 'broken',
                    in_array($snStatus, ['on_service', 'maintenance', 'in_repair'], true) => 'on service',
                    $snStatus === 'in_use' => 'in use',
                    in_array($snStatus, ['ready', 'available', 'in_stock'], true) => 'ready',
                    default => $snStatus ?: 'unknown',
                };
            }
            
            return [
                'id' => $sn->id,
                'serial_number' => $sn->serial_number,
                'unit_status' => $unitStatus,
                'transfer_status' => $transferStatus,
                'status' => $sn->status,
                'created_at' => $sn->created_at,
            ];
        });
        
        // Topan 15 Des 2026 (SN a1): Current Stock hanya menghitung yang Ready - unit Rusak yang
        // masih di gudang tidak dihitung (stok 6 = Ready 5 + Rusak 1 tampil 5).
        $brokenStock = $formattedSerialNumbers
            ->where('transfer_status', 'in warehouse')
            ->where('unit_status', 'broken')
            ->count();
        $currentStock = max(0, (int) ($warehouseProduct->quantity ?? 0) - $brokenStock);

        return view('warehouse.warehouses.detail-stock', compact(
            'warehouse',
            'product',
            'warehouseProduct',
            'formattedMovements',
            'formattedSerialNumbers',
            'currentStock',
            'brokenStock'
        ));
    }

    /**
     * Export stock to Excel (.xlsx) using PhpSpreadsheet
     * Format same as Stock Opname export for consistency
     */
    public function exportStock(Warehouse $warehouse)
    {
        $warehouse->load(['branch', 'managerUser']);
        
        // Get ONLY products that exist in this warehouse
        $warehouseProducts = \App\Models\WarehouseProduct::where('warehouse_id', $warehouse->id)
            ->with(['masterProduct' => function($q) {
                $q->where('is_active', true);
            }])
            ->whereHas('masterProduct', function($q) {
                $q->where('is_active', true);
            })
            ->get()
            ->sortBy(function($wp) {
                return $wp->masterProduct->name ?? '';
            });
        
        // Create spreadsheet
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stock Opname');
        
        // Header info
        $sheet->setCellValue('A1', 'FORM STOCK OPNAME');
        $sheet->setCellValue('A2', 'Warehouse Name');
        $sheet->setCellValue('B2', ': ' . ($warehouse->name ?? '-'));
        $sheet->setCellValue('A3', 'Warehouse Code');
        $sheet->setCellValue('B3', ': ' . ($warehouse->warehouse_code ?? '-'));
        $sheet->setCellValue('A4', 'Branch');
        $sheet->setCellValue('B4', ': ' . ($warehouse->branch->name ?? '-'));
        $sheet->setCellValue('A5', 'Manager');
        $sheet->setCellValue('B5', ': ' . ($warehouse->managerUser->name ?? '-'));
        $sheet->setCellValue('A6', 'Date Export');
        $sheet->setCellValue('B6', ': ' . date('d M Y H:i'));
        $sheet->setCellValue('A7', 'Total Products');
        $sheet->setCellValue('B7', ': ' . $warehouseProducts->count() . ' produk');
        
        // Bold title
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        
        // Data header row at row 9
        $headerRow = 9;
        $sheet->setCellValue('A' . $headerRow, 'No');
        $sheet->setCellValue('B' . $headerRow, 'Product Code');
        $sheet->setCellValue('C' . $headerRow, 'Product Name');
        $sheet->setCellValue('D' . $headerRow, 'Stock Fisik');
        
        // Style header
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E5E7EB']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN
                ]
            ]
        ];
        $sheet->getStyle('A' . $headerRow . ':D' . $headerRow)->applyFromArray($headerStyle);
        
        // Data rows
        $row = $headerRow + 1;
        $index = 1;
        foreach ($warehouseProducts as $wp) {
            $product = $wp->masterProduct;
            if (!$product) continue;
            
            $sheet->setCellValue('A' . $row, $index);
            $sheet->setCellValue('B' . $row, $product->sku ?? ($product->sku_code ?? '-'));
            $sheet->setCellValue('C' . $row, $product->name ?? '-');
            $sheet->setCellValue('D' . $row, ''); // Empty for user to fill
            
            // Add borders to data rows
            $sheet->getStyle('A' . $row . ':D' . $row)->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            
            $row++;
            $index++;
        }
        
        // Auto-size columns
        foreach (range('A', 'D') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        
        // Center the No column
        $sheet->getStyle('A' . $headerRow . ':A' . ($row - 1))->getAlignment()
            ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        
        // Generate filename
        $filename = 'Export_Stock_' . str_replace([' ', '/', '\\'], '_', $warehouse->name) . '_' . date('Ymd_His') . '.xlsx';
        
        // Output to browser
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }
    public function destroy(Warehouse $warehouse)
    {
        try {
            // Checks:
            // 1. Is it a center warehouse?
            if ($warehouse->is_center) {
                $errorMessage = 'Cannot deactivate center warehouse.';
                 if (request()->ajax() || request()->wantsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $errorMessage,
                        'errors' => [$errorMessage]
                    ], 422);
                }
                return back()->with('error', $errorMessage);
            }
            
            $defaultError = $this->defaultLeavingError($warehouse, false);
            if ($defaultError) {
                if (request()->ajax() || request()->wantsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $defaultError,
                        'errors' => [$defaultError]
                    ], 422);
                }
                return back()->with('error', $defaultError);
            }

            if (! $this->canDeactivateWarehouse($warehouse)) {
                $errorMessage = 'Cannot deactivate warehouse with remaining stock, active serial numbers, or open inventory documents.';
                if (request()->ajax() || request()->wantsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $errorMessage,
                        'errors' => [$errorMessage]
                    ], 422);
                }
                return back()->with('error', $errorMessage);
            }

            // Perform Deactivation
            $warehouse->update(['is_active' => false]);
            
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Warehouse successfully deactivated.'
                ]);
            }

            return back()->with('success', 'Warehouse successfully deactivated.');
        } catch (\Exception $e) {
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Error: ' . $e->getMessage(),
                    'errors' => ['Error: ' . $e->getMessage()]
                ], 500);
            }
            return back()->with('error', 'Error: ' . $e->getMessage());
        }
    }

    public function bulkDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:warehouses,id'
        ]);

        try {
            DB::beginTransaction();

            $ids = $request->ids;
            $errors = [];
            $processedIds = [];
            
            // Filter invalid deletions
            foreach ($ids as $id) {
                $warehouse = Warehouse::find($id);
                if (!$warehouse) continue;

                if ($warehouse->is_center) {
                    $errors[] = "Warehouse '{$warehouse->name}': Cannot deactivate center warehouse.";
                    continue;
                }

                // The default may only go when every other active warehouse of
                // its branch is deactivated in the same batch.
                $defaultError = $this->defaultLeavingError($warehouse, false, array_map('intval', $ids));
                if ($defaultError) {
                    $errors[] = "Warehouse '{$warehouse->name}': {$defaultError}";
                    continue;
                }

                if (! $this->canDeactivateWarehouse($warehouse)) {
                    $errors[] = "Warehouse '{$warehouse->name}': Cannot deactivate warehouse with remaining stock, active serial numbers, or open inventory documents.";
                    continue;
                }
                
                $processedIds[] = $id;
            }

            if (empty($processedIds) && !empty($errors)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $errors
                ], 422);
            }

            // Perform deactivation on valid IDs
            Warehouse::whereIn('id', $processedIds)->update(['is_active' => false]);
            
            DB::commit();

            $count = count($processedIds);
            $message = "Successfully deactivated {$count} warehouses.";
            $success = true;
            $statusCode = 200;

            if ($count === 0 && !empty($errors)) {
                $message = "Failed to deactivate warehouses.";
                $success = false;
                $statusCode = 422;
            } elseif (!empty($errors)) {
                 $message = "Deactivated {$count} warehouses. Some failed.";
            }

            return response()->json([
                'status' => $success ? 'success' : 'error',
                'success' => $success,
                'message' => $message,
                'count' => $count,
                'errors' => $errors
            ], $statusCode);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Error: ' . $e->getMessage(),
                'errors' => ['Error: ' . $e->getMessage()]
            ], 500);
        }
    }

    /**
     * "Jadikan Default": make an active warehouse its branch's default and
     * clear the flag on the previous default, in one transaction.
     */
    public function setDefault(Warehouse $warehouse)
    {
        if (! $warehouse->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Warehouse nonaktif tidak bisa menjadi Gudang Default. Aktifkan warehouse ini terlebih dahulu.',
            ], 422);
        }

        if (! $warehouse->isDefault()) {
            DB::transaction(function () use ($warehouse) {
                $warehouse->update([
                    'is_default' => true,
                    'updated_by' => Auth::id(),
                ]);

                $this->clearOtherDefaults($warehouse);
            });
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$warehouse->name} sekarang menjadi Gudang Default branch.",
            'data' => $warehouse->fresh(['branch', 'warehouseType']),
        ]);
    }

    private function normalizeBooleanFlags(Request $request, array $flags): void
    {
        foreach ($flags as $flag) {
            if ($request->has($flag)) {
                $normalized = filter_var($request->input($flag), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($normalized !== null) {
                    $request->merge([$flag => $normalized]);
                }
            }
        }
    }

    /**
     * Whether the warehouse being saved should be its branch's default.
     * - An explicit `is_default` wins; callers that omit it keep the current flag.
     * - An active warehouse in a branch with no other active default always
     *   becomes the default, so every branch keeps exactly one.
     */
    private function resolveRequestedDefault(Request $request, bool $isActive, int|string|null $branchId, ?Warehouse $existing = null): bool
    {
        $requested = $request->input('is_default') !== null
            ? filter_var($request->input('is_default'), FILTER_VALIDATE_BOOLEAN)
            : (bool) ($existing?->is_default);

        if (! $isActive || $requested || ! $branchId
            || app(BranchWarehouseResolver::class)->activeDefaultCountForBranch($branchId, $existing?->id) > 0) {
            return $requested;
        }

        // Unticking the current default while sibling warehouses stay active is
        // not silently undone here - defaultLeavingError() reports it instead.
        $isCurrentDefaultHere = $existing
            && $existing->is_active
            && $existing->isDefault()
            && (int) $existing->branch_id === (int) $branchId;

        if ($isCurrentDefaultHere && Warehouse::where('branch_id', $branchId)
            ->where('is_active', true)
            ->where('id', '!=', $existing->id)
            ->exists()) {
            return false;
        }

        return true;
    }

    private function clearOtherDefaults(Warehouse $warehouse): void
    {
        Warehouse::where('branch_id', $warehouse->branch_id)
            ->where('id', '!=', $warehouse->id)
            ->where('is_default', true)
            ->update(['is_default' => false, 'updated_by' => Auth::id()]);
    }

    /**
     * Blocks the current active default from losing that status (deactivate,
     * unset, branch move) while its branch still has other active warehouses -
     * they would be left without a default. $ignoredIds are warehouses being
     * deactivated in the same batch.
     */
    private function defaultLeavingError(Warehouse $warehouse, bool $staysActiveDefaultInSameBranch, array $ignoredIds = []): ?string
    {
        if (! $warehouse->is_active || ! $warehouse->isDefault() || $staysActiveDefaultInSameBranch) {
            return null;
        }

        $othersRemain = Warehouse::where('branch_id', $warehouse->branch_id)
            ->where('is_active', true)
            ->where('id', '!=', $warehouse->id)
            ->when($ignoredIds, fn ($query) => $query->whereNotIn('id', $ignoredIds))
            ->exists();

        return $othersRemain
            ? 'Warehouse ini adalah Gudang Default branch. Jadikan warehouse lain sebagai Gudang Default terlebih dahulu.'
            : null;
    }

    private function canDeactivateWarehouse(Warehouse $warehouse): bool
    {
        if ($warehouse->warehouseProducts()->where('quantity', '>', 0)->exists()) {
            return false;
        }

        if ($warehouse->serialNumbers()
            ->whereNotIn('status', ['retired'])
            ->where(function ($query) {
                $query->whereNull('location_type')
                    ->orWhereIn('location_type', ['warehouse', 'technician', 'customer']);
            })
            ->exists()) {
            return false;
        }

        if (\App\Models\InventoryIssuing::where('warehouse_id', $warehouse->id)
            ->whereNotIn('status', ['received', 'cancelled'])
            ->exists()) {
            return false;
        }

        if (\App\Models\InventoryReceiving::whereNotIn('status', ['received', 'cancelled'])
            ->where(function ($query) use ($warehouse) {
                $query->whereHas('issuing', function ($issuingQuery) use ($warehouse) {
                    $issuingQuery->where('warehouse_id', $warehouse->id);
                });

                if ($warehouse->branch_id) {
                    $query->orWhere(function ($branchQuery) use ($warehouse) {
                        $branchQuery->where('branch_id', $warehouse->branch_id)
                            ->whereNull('issuing_id');
                    });
                }
            })
            ->exists()) {
            return false;
        }

        if (\App\Models\InventoryRequest::where('warehouse_id', $warehouse->id)
            ->whereNotIn('status', ['issued', 'rejected', 'cancelled'])
            ->exists()) {
            return false;
        }

        return true;
    }

    private function resolveDefaultWarehouseTypeId(Request $request): int
    {
        $isCenter = filter_var($request->input('is_center', false), FILTER_VALIDATE_BOOLEAN);
        $code = $isCenter ? self::CENTER_WAREHOUSE_TYPE_CODE : self::BRANCH_WAREHOUSE_TYPE_CODE;
        $name = $isCenter ? 'Central Warehouse' : 'Branch Warehouse';

        $type = WarehouseType::where('code', $code)->first()
            ?: WarehouseType::where('name', $name)->first();

        if (! $type) {
            $type = WarehouseType::create([
                'code' => $code,
                'name' => $name,
                'description' => $isCenter
                    ? 'Default type for central warehouse locations.'
                    : 'Default type for single warehouse per branch flow.',
                'is_active' => true,
            ]);
        } elseif (! $type->is_active || $type->code !== $code || $type->name !== $name) {
            $type->update([
                'code' => $code,
                'name' => $name,
                'is_active' => true,
            ]);
        }

        return $type->id;
    }
}
