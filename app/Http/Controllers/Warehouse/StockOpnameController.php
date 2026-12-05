<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\StockOpname;
use App\Models\Warehouse;
use App\Models\Branch;
use App\Models\User;
use App\Services\Warehouse\BranchWarehouseResolver;
use App\Services\Warehouse\StockOpnameConditionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class StockOpnameController extends Controller
{
    use \App\Http\Traits\ColumnFilterTrait;
    use \App\Http\Traits\AccessControlFilterTrait;

    private function normalizeSerialNumbers($serialNumbers): array
    {
        if (is_string($serialNumbers)) {
            $serialNumbers = preg_split('/[\s,;]+/', $serialNumbers) ?: [];
        }

        if (! is_array($serialNumbers)) {
            return [];
        }

        return collect($serialNumbers)
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function availableWarehouseSerialNumbers(int $warehouseId, int $productId)
    {
        return \App\Models\SerialNumber::query()
            ->where('warehouse_id', $warehouseId)
            ->where('master_product_id', $productId)
            ->whereIn('status', ['ready', 'available'])
            ->where(function ($query) {
                $query->whereNull('location_type')
                    ->orWhere('location_type', 'warehouse');
            })
            ->whereDoesntHave('unitOnWalls', function ($query) {
                $query->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall']);
            })
            ->pluck('serial_number')
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->unique()
            ->values();
    }

    private function resolveAdjustmentSerialNumbersFromOpnameDetail($detail, int $warehouseId): array
    {
        $product = $detail->masterProduct;
        if (! $product?->requiresSerialNumber()) {
            return [];
        }

        $variance = (int) $detail->variance;
        $requiredQuantity = abs($variance);
        if ($requiredQuantity < 1) {
            return [];
        }

        $scanned = collect($this->normalizeSerialNumbers($detail->scanned_serial_numbers ?? []));
        if ($scanned->isEmpty()) {
            return [];
        }

        $available = $this->availableWarehouseSerialNumbers($warehouseId, (int) $detail->master_product_id);

        if ($variance > 0) {
            $newSerials = $scanned->diff($available)->values();

            if ($newSerials->count() === $requiredQuantity) {
                return $newSerials->all();
            }

            if ($scanned->count() === $requiredQuantity) {
                return $scanned->all();
            }

            return $newSerials->take($requiredQuantity)->all();
        }

        return $available->diff($scanned)->take($requiredQuantity)->values()->all();
    }

    /**
     * Tim 6 Des 2026: daftar produk opname berkondisi. Unit ber-SN dihitung dari SN dengan
     * kondisi itu di gudang ini; barang tanpa SN unit hanya ikut opname Baru.
     */
    private function applyOpnameCondition($products, int $warehouseId, string $condition)
    {
        $service = app(StockOpnameConditionService::class);
        $serialStock = $service->systemStockByProduct($warehouseId, $condition);

        $rows = collect($products)->keyBy('master_product_id');
        foreach (array_keys($serialStock) as $productId) {
            if (! $rows->has($productId)) {
                $rows->put($productId, (object) ['master_product_id' => $productId, 'system_stock' => 0]);
            }
        }

        $models = \App\Models\MasterProduct::with(['productCategory', 'productType'])
            ->whereIn('id', $rows->keys()->all())
            ->get()
            ->keyBy('id');

        return $rows
            ->filter(fn ($row) => $models->has($row->master_product_id)
                && $service->allowsProduct($condition, $models->get($row->master_product_id)))
            ->map(function ($row) use ($service, $models, $serialStock) {
                if ($service->tracksCondition($models->get($row->master_product_id))) {
                    return (object) [
                        'master_product_id' => $row->master_product_id,
                        'system_stock' => $serialStock[$row->master_product_id] ?? 0,
                    ];
                }

                return $row;
            })
            ->values();
    }

    private function resolveWarehouseFromRequest(Request $request): Warehouse
    {
        // The create form always submits a specific warehouse_id (a required
        // <select> populated from every active warehouse) - a branch can
        // legitimately have several (e.g. separate barang-baru/bekas/rusak/
        // spare-part/on-wall warehouses under one branch). Honor that exact
        // pick; only fall back to "the one active warehouse for this branch"
        // when the caller didn't name a warehouse at all - BranchWarehouseResolver
        // assumes exactly one, which does not hold once a branch has more than
        // one active warehouse. Mirrors the identical fix in
        // StockAdjustmentController::resolveWarehouseFromRequest().
        if ($request->filled('warehouse_id')) {
            $warehouse = Warehouse::where('id', $request->warehouse_id)
                ->where('is_active', true)
                ->first();

            if ($warehouse) {
                return $warehouse;
            }
        }

        $branchId = $request->branch_id ?? Auth::user()?->branch_id;

        return app(BranchWarehouseResolver::class)->resolveActiveForBranch($branchId);
    }

    public function index(Request $request)
    {
        $query = StockOpname::with(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy']);
        
        // Fix for Hierarchy Access Leaks: Apply access control filter
        // Use 'person_responsible' instead of default 'marketing_id'
        // warehouse_id for Warehouse Manager access
        $query = $this->applyAccessControlFilter($query, null, 'created_by', 'person_responsible', 'branch_id', null, 'warehouse_id');

        // Filtering
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('person_responsible')) {
            $query->where('person_responsible', $request->person_responsible);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('opname_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('opname_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('opname_number', 'like', '%' . $search . '%')
                  ->orWhere('notes', 'like', '%' . $search . '%')
                  ->orWhere('completion_notes', 'like', '%' . $search . '%')
                  ->orWhereHas('branch', function ($branchQuery) use ($search) {
                      $branchQuery->where('name', 'like', '%' . $search . '%');
                  })
                  ->orWhereHas('warehouse', function ($warehouseQuery) use ($search) {
                      $warehouseQuery->where('name', 'like', '%' . $search . '%');
                  })
                  ->orWhereHas('personResponsible', function ($userQuery) use ($search) {
                      $userQuery->where('name', 'like', '%' . $search . '%');
                  })
                  ->orWhereHas('createdBy', function ($userQuery) use ($search) {
                      $userQuery->where('name', 'like', '%' . $search . '%');
                  });
            });
        }

        // Apply column filters
        $columnMap = [
            'opname_number' => ['column' => 'opname_number'],
            'branch.name' => ['relation' => 'branch', 'column' => 'name'],
            'warehouse.name' => ['relation' => 'warehouse', 'column' => 'name'],
            'personResponsible.name' => ['relation' => 'personResponsible', 'column' => 'name'],
            'opname_date' => ['column' => 'opname_date', 'type' => 'date'],
            'status' => ['column' => 'status'],
            'createdBy.name' => ['relation' => 'createdBy', 'column' => 'name'],
            'created_at' => ['column' => 'created_at', 'type' => 'date'],
            'updatedBy.name' => ['relation' => 'updatedBy', 'column' => 'name'],
            'updated_at' => ['column' => 'updated_at', 'type' => 'date'],
        ];
        $this->applyColumnFilters($query, 'stock_opnames', $columnMap);

        $stockOpnames = $query->orderBy('created_at', 'desc')->paginateStd(25);

        if ($request->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => $stockOpnames->items(),
                'pagination' => [
                    'total' => $stockOpnames->total(),
                    'per_page' => $stockOpnames->perPage(),
                    'current_page' => $stockOpnames->currentPage(),
                    'last_page' => $stockOpnames->lastPage(),
                    'from' => $stockOpnames->firstItem(),
                    'to' => $stockOpnames->lastItem(),
                ]
            ]);
        }

        $managedWarehouse = \App\Models\Warehouse::where('manager', Auth::id())->first();

        return view('warehouse.stock-opnames.index', compact('stockOpnames', 'managedWarehouse'));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'person_responsible' => 'nullable|exists:users,id',
            'opname_date' => 'required|date',
            'condition_status' => 'nullable|in:new,second_ready,damaged',
            'status' => 'required|in:draft,in-progress,completed,waiting for approval,approved',
            'notes' => 'nullable|string|max:500',
            'started_at' => 'nullable|date',
            'completed_at' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed: ' . implode(', ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $warehouse = $this->resolveWarehouseFromRequest($request);
            $branchId = $request->branch_id ?: $warehouse->branch_id;

            // 2. Generate Opname Number with new format: BRANCH-SO/YYYY-MM/0001
            $opnameNumber = StockOpname::generateOpnameNumber($branchId);

            $stockOpname = StockOpname::create([
                'opname_no' => $opnameNumber,
                'opname_number' => $opnameNumber, // Populate both to handle dual column schema
                'branch_id' => $branchId,
                'warehouse_id' => $warehouse->id,
                'person_responsible' => $request->person_responsible ?? Auth::id(),
                'opname_date' => $request->opname_date,
                'status' => 'draft',
                'notes' => $request->notes,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ] + ($request->filled('condition_status') ? ['condition_status' => $request->input('condition_status')] : []));

            // Optimized: Create Stock Opname only for products registered in this warehouse
            $products = DB::table('master_products')
                ->join('warehouse_products', function($join) use ($warehouse) {
                    $join->on('master_products.id', '=', 'warehouse_products.master_product_id')
                         ->where('warehouse_products.warehouse_id', '=', $warehouse->id);
                })
                ->where('master_products.deleted_at', null)
                ->select(
                    'master_products.id as master_product_id',
                    'warehouse_products.quantity as system_stock'
                )
                ->get();

            // Tim 30 Nov 2026 (implementasi gudang 2 Des): gudang baru belum punya warehouse_products,
            // jadi opname kosong. "Sertakan semua produk" memuat semua barang gudang (stockableGoods)
            // dengan stok sistem 0 untuk yang belum tercatat; hasil hitung fisik menjadi stok awal
            // lewat Create Adjustment (selisih +).
            if ($request->boolean('include_all_products')) {
                $registered = $products->keyBy('master_product_id');
                $products = \App\Models\MasterProduct::query()
                    ->stockableGoods()
                    ->orderBy('name')
                    ->pluck('id')
                    ->map(fn ($productId) => (object) [
                        'master_product_id' => $productId,
                        'system_stock' => $registered->get($productId)->system_stock ?? 0,
                    ]);
            }

            // Tim 6 Des 2026: opname per kondisi (Baru / Bekas / Rusak).
            if ($stockOpname->condition_status) {
                $products = $this->applyOpnameCondition($products, (int) $warehouse->id, $stockOpname->condition_status);
            }

            // Prepare data for bulk insert
            $detailsData = [];
            $now = now()->toDateTimeString(); // Ensure string format for insert
            
            foreach ($products as $product) {
                // Determine completion variance: 
                // Initially physical_stock is NULL, so variance = -system_stock (loss of everything)
                // However, logically variance should be 0 until counted, or -system if we assume 0 physical.
                // Based on previous code: variance = -systemStock.
                
                $systemStock = (float) $product->system_stock;

                $detailsData[] = [
                    'stock_opname_id' => $stockOpname->id,
                    'master_product_id' => $product->master_product_id,
                    'system_stock' => $systemStock,
                    'physical_stock' => null,
                    'variance' => -$systemStock, 
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Insert in chunks to avoid query size limits
            foreach (array_chunk($detailsData, 500) as $chunk) {
                \App\Models\StockOpnameDetail::insert($chunk);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock opname created successfully',
                'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create stock opname: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show(StockOpname $stockOpname)
    {
        $stockOpname->load([
            'branch', 
            'warehouse', 
            'personResponsible', 
            'createdBy', 
            'updatedBy', 
            'stockOpnameDetails.masterProduct' // Fix: Eager load product for details
        ]);

        // Per-product scan progress rendered inside the scan modal, kept in sync by
        // scanSerialNumber()/removeSerialNumber() without reloading the page.
        $serialChecklist = $this->buildOpnameScanChecklist($stockOpname);

        return view('warehouse.stock-opnames.show', compact('stockOpname', 'serialChecklist'));
    }

    public function edit(StockOpname $stockOpname)
    {
        $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy']);

        return response()->json([
            'status' => 'success',
            'data' => $stockOpname
        ]);
    }

    public function update(Request $request, StockOpname $stockOpname)
    {
        $validator = Validator::make($request->all(), [
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'person_responsible' => 'nullable|exists:users,id',
            'opname_date' => 'required|date',
            'status' => 'required|in:draft,in-progress,completed,waiting for approval,approved',
            'notes' => 'nullable|string|max:500',
            'started_at' => 'nullable|date',
            'completed_at' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $warehouse = $this->resolveWarehouseFromRequest($request);
            $branchId = $request->branch_id ?: $warehouse->branch_id;

            $stockOpname->update([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouse->id,
                'person_responsible' => $request->person_responsible,
                'opname_date' => $request->opname_date,
                'status' => $request->status,
                'notes' => $request->notes,
                'started_at' => $request->started_at,
                'completed_at' => $request->completed_at,
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock opname updated successfully',
                'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update stock opname: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy(StockOpname $stockOpname)
    {
        try {
            DB::beginTransaction();
            $stockOpname->delete();
            DB::commit();
            return response()->json([
                'status' => 'success',
                'message' => 'Stock opname deleted successfully'
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete stock opname: ' . $e->getMessage()
            ], 500);
        }
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:stock_opnames,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();
            $deletedCount = StockOpname::whereIn('id', $request->ids)->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted {$deletedCount} stock opname(s).",
                'count' => $deletedCount
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Failed to bulk delete stock opnames: ' . $e->getMessage()
            ], 500);
        }
    }

    public function start(Request $request, StockOpname $stockOpname)
    {
        if ($stockOpname->status !== 'draft') {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only draft opnames can be started.'
                ], 400);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Only draft opnames can be started.');
        }

        try {
            DB::beginTransaction();
            $stockOpname->start();
            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Stock opname started successfully',
                    'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
                ]);
            }
            
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('success', 'Stock opname started successfully');
        } catch (\Exception $e) {
            DB::rollback();
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to start stock opname: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Failed to start stock opname: ' . $e->getMessage());
        }
    }

    public function complete(Request $request, StockOpname $stockOpname)
    {
        if ($stockOpname->status !== 'in-progress') {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only in-progress opnames can be completed.'
                ], 400);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Only in-progress opnames can be completed.');
        }

        $validator = Validator::make($request->all(), [
            'completion_notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->withErrors($validator)->withInput();
        }

        try {
            DB::beginTransaction();
            $stockOpname->complete($request->completion_notes);
            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Stock opname completed successfully',
                    'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
                ]);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('success', 'Stock opname completed successfully');
        } catch (\Exception $e) {
            DB::rollback();
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to complete stock opname: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Failed to complete stock opname: ' . $e->getMessage());
        }
    }

    public function approve(Request $request, StockOpname $stockOpname)
    {
        if ($stockOpname->status !== 'waiting for approval') {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only opnames waiting for approval can be approved.'
                ], 400);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Only opnames waiting for approval can be approved.');
        }

        try {
            DB::beginTransaction();
            $stockOpname->approve();
            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Stock opname approved successfully',
                    'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
                ]);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('success', 'Stock opname approved successfully');
        } catch (\Exception $e) {
            DB::rollback();
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to approve stock opname: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Failed to approve stock opname: ' . $e->getMessage());
        }
    }

    public function submit(Request $request, StockOpname $stockOpname)
    {
        if (!in_array($stockOpname->status, ['draft', 'in-progress', 'completed'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft, in-progress, or completed opnames can be submitted for approval.'
            ], 400);
        }

        try {
            DB::beginTransaction();
            $stockOpname->submitForApproval();
            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock opname submitted for approval successfully',
                'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to submit stock opname: ' . $e->getMessage()
            ], 500);
        }
    }

    public function unpost(Request $request, StockOpname $stockOpname)
    {
        if ($stockOpname->status !== 'approved') {
            if (!$request->expectsJson()) {
                return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                    ->with('error', 'Only approved opnames can be unposted.');
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Only approved opnames can be unposted.'
            ], 400);
        }

        try {
            DB::beginTransaction();
            $stockOpname->unpost();
            DB::commit();

            if (!$request->expectsJson()) {
                return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                    ->with('success', 'Stock opname unposted successfully');
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Stock opname unposted successfully',
                'data' => $stockOpname->load(['branch', 'warehouse', 'personResponsible', 'createdBy', 'updatedBy'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            if (!$request->expectsJson()) {
                return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                    ->with('error', 'Failed to unpost stock opname: ' . $e->getMessage());
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to unpost stock opname: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateDetail(Request $request, \App\Models\StockOpnameDetail $detail)
    {
        $validator = Validator::make($request->all(), [
            'physical_stock' => 'nullable|numeric|min:0', // Optional - hanya update jika dikirim
            'notes' => 'nullable|string|max:255',
            'scanned_serial_numbers' => 'nullable|array'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();
            
            $updateData = [];
            
            // Hanya update physical_stock jika dikirim
            if ($request->has('physical_stock') && $request->physical_stock !== null) {
                $physicalStock = $request->physical_stock;
                $variance = $physicalStock - $detail->system_stock;
                $updateData['physical_stock'] = $physicalStock;
                $updateData['variance'] = $variance;
            }
            
            if ($request->has('notes')) {
                $updateData['notes'] = $request->notes;
            }

            if ($request->has('scanned_serial_numbers')) {
                $updateData['scanned_serial_numbers'] = $request->scanned_serial_numbers;
            }
            
            if (!empty($updateData)) {
                $detail->update($updateData);
            }

            DB::commit();

            $detail->load(['masterProduct', 'stockOpname']);
            $canViewSystemStock = $this->userCanViewSystemStock();

            $detailData = $detail->toArray();
            if (!$canViewSystemStock) {
                $detailData['system_stock'] = null;
                $detailData['variance'] = null;
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Detail updated successfully',
                'data' => $detailData
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update detail: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Scan one SN into this opname without picking a product row first.
     *
     * The scanned code resolves its own row via the product it is registered to, so
     * counting a rack is a continuous scan instead of open-modal-per-product. Two cases
     * cannot be resolved and are asked rather than guessed:
     *  - the code is not registered at all (barang temuan), and
     *  - the code maps to more than one product (batch SN reused across products).
     * Pass detail_id to answer either, or to correct a row on purpose.
     */
    public function scanSerialNumber(Request $request, StockOpname $stockOpname)
    {
        $validator = Validator::make($request->all(), [
            'serial_number' => 'required|string|max:100',
            'detail_id' => 'nullable|exists:stock_opname_details,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($stockOpname->status !== 'in-progress') {
            return response()->json([
                'status' => 'error',
                'message' => 'Scan Serial Number hanya bisa saat opname berstatus In Progress.',
            ], 422);
        }

        $serialNumber = trim($request->serial_number);

        try {
            DB::beginTransaction();

            if ($request->filled('detail_id')) {
                $detail = \App\Models\StockOpnameDetail::with('masterProduct')->findOrFail($request->detail_id);

                if ((int) $detail->stock_opname_id !== (int) $stockOpname->id) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'message' => 'Produk tidak sesuai dengan stock opname ini.',
                    ], 422);
                }
            } else {
                $resolution = $this->resolveOpnameDetailForScannedSerial($stockOpname, $serialNumber);

                if ($resolution['status'] !== 'ok') {
                    DB::rollBack();

                    return response()->json([
                        'status' => $resolution['status'],
                        'message' => $resolution['message'],
                        'data' => ['candidate_detail_ids' => $resolution['candidates'] ?? []],
                        'checklist' => $this->buildOpnameScanChecklist($stockOpname),
                    ], in_array($resolution['status'], ['unknown', 'ambiguous'], true) ? 200 : 422);
                }

                $detail = $resolution['detail'];
            }

            // One unit carries one unique SN, so scanning it twice is the same unit counted
            // twice - the old modal pushed every scan in unchecked and silently overstated
            // physical stock. A batch/refill code repeats per bottle, so there it is a
            // genuine second item and must still be appended.
            $requiresUniqueSerial = $detail->masterProduct?->requiresUniqueSerialNumber() ?? true;
            $current = $this->normalizeOpnameScanList($detail->scanned_serial_numbers ?? []);

            if ($requiresUniqueSerial && in_array($serialNumber, $current, true)) {
                DB::rollBack();

                return response()->json([
                    'status' => 'duplicate',
                    'message' => "Serial Number {$serialNumber} sudah tercatat di {$detail->masterProduct?->name}. Tidak dihitung dua kali.",
                    'data' => ['detail_id' => (int) $detail->id],
                    'checklist' => $this->buildOpnameScanChecklist($stockOpname),
                ], 200);
            }

            $owner = $requiresUniqueSerial
                ? $this->findOpnameDetailHoldingSerial($stockOpname, $serialNumber, (int) $detail->id)
                : null;

            if ($owner) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => "Serial Number {$serialNumber} sudah tercatat di produk {$owner->masterProduct?->name}. Hapus dari sana dulu kalau memang salah produk.",
                    'checklist' => $this->buildOpnameScanChecklist($stockOpname),
                ], 422);
            }

            $current[] = $serialNumber;
            $this->syncOpnameDetailSerials($detail, $current);

            DB::commit();

            $detail->refresh()->load('masterProduct');

            return response()->json([
                'status' => 'success',
                'message' => "Serial Number {$serialNumber} tercatat di {$detail->masterProduct?->name}.",
                'data' => [
                    'detail_id' => (int) $detail->id,
                    'serial_number' => $serialNumber,
                    'product_name' => $detail->masterProduct?->name,
                    'scanned_count' => (int) $detail->physical_stock,
                    // A unit found here while the system has it elsewhere is a real opname
                    // finding, so it is recorded and flagged - not refused.
                    'warehouse_note' => collect([
                        $this->resolveSerialWarehouseNote($stockOpname, $serialNumber),
                        app(StockOpnameConditionService::class)->scanNote($stockOpname, (int) $detail->master_product_id, $serialNumber),
                    ])->filter()->implode(' ') ?: null,
                ],
                'checklist' => $this->buildOpnameScanChecklist($stockOpname),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mencatat Serial Number: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function removeSerialNumber(Request $request, StockOpname $stockOpname)
    {
        $validator = Validator::make($request->all(), [
            'serial_number' => 'required|string|max:100',
            'detail_id' => 'required|exists:stock_opname_details,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($stockOpname->status !== 'in-progress') {
            return response()->json([
                'status' => 'error',
                'message' => 'Serial Number hanya bisa diubah saat opname berstatus In Progress.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $detail = \App\Models\StockOpnameDetail::with('masterProduct')->findOrFail($request->detail_id);

            if ((int) $detail->stock_opname_id !== (int) $stockOpname->id) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Produk tidak sesuai dengan stock opname ini.',
                ], 422);
            }

            $serialNumber = trim($request->serial_number);
            $remaining = $this->normalizeOpnameScanList($detail->scanned_serial_numbers ?? []);

            // Drop one occurrence, not every match: a batch code scanned three times means
            // three bottles, and removing one chip must leave the other two counted.
            $position = array_search($serialNumber, $remaining, true);
            if ($position !== false) {
                array_splice($remaining, $position, 1);
            }

            $this->syncOpnameDetailSerials($detail, $remaining);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => "Serial Number {$serialNumber} dihapus dari {$detail->masterProduct?->name}.",
                'data' => ['detail_id' => (int) $detail->id],
                'checklist' => $this->buildOpnameScanChecklist($stockOpname),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menghapus Serial Number: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Trim and drop empties while KEEPING duplicates: a batch/refill code is printed on
     * every bottle, so scanning it twice legitimately counts two items (locked by
     * StockOpnameBlindCountVisibilityTest). Unit products are guarded at scan time
     * instead, where a repeated scan really is the same physical unit counted twice.
     */
    private function normalizeOpnameScanList($serialNumbers): array
    {
        if (is_string($serialNumbers)) {
            $serialNumbers = preg_split('/[\s,;]+/', $serialNumbers) ?: [];
        }

        if (! is_array($serialNumbers)) {
            return [];
        }

        return collect($serialNumbers)
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Physical stock of an SN-counted row is the number of serials scanned into it, so
     * writing the list and writing the count must never drift apart.
     */
    private function syncOpnameDetailSerials(\App\Models\StockOpnameDetail $detail, array $serialNumbers): void
    {
        $serialNumbers = $this->normalizeOpnameScanList($serialNumbers);
        $physicalStock = count($serialNumbers);

        $detail->update([
            'scanned_serial_numbers' => $serialNumbers,
            'physical_stock' => $physicalStock,
            'variance' => $physicalStock - (int) $detail->system_stock,
        ]);
    }

    private function findOpnameDetailHoldingSerial(StockOpname $stockOpname, string $serialNumber, ?int $exceptDetailId = null)
    {
        $stockOpname->loadMissing('stockOpnameDetails.masterProduct');

        return $stockOpname->stockOpnameDetails
            ->first(function ($detail) use ($serialNumber, $exceptDetailId) {
                if ($exceptDetailId && (int) $detail->id === $exceptDetailId) {
                    return false;
                }

                return in_array($serialNumber, $this->normalizeOpnameScanList($detail->scanned_serial_numbers ?? []), true);
            });
    }

    private function resolveOpnameDetailForScannedSerial(StockOpname $stockOpname, string $serialNumber): array
    {
        $productIds = \App\Models\SerialNumber::where('serial_number', $serialNumber)
            ->pluck('master_product_id')
            ->filter()
            ->map(fn ($productId) => (int) $productId)
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            // Not an error: an uncatalogued unit found on the shelf is exactly what an
            // opname is for. The operator says which product it is.
            return [
                'status' => 'unknown',
                'message' => "Serial Number {$serialNumber} belum terdaftar di sistem. Pilih produknya kalau ini barang temuan.",
            ];
        }

        $stockOpname->loadMissing('stockOpnameDetails.masterProduct');

        $candidates = $stockOpname->stockOpnameDetails
            ->filter(fn ($detail) => in_array((int) $detail->master_product_id, $productIds, true))
            ->values();

        if ($candidates->isEmpty()) {
            $productName = \App\Models\MasterProduct::whereIn('id', $productIds)->value('name') ?? 'produk lain';
            $conditionHint = $stockOpname->condition_status && $stockOpname->condition_status !== \App\Models\SerialNumber::CONDITION_NEW
                ? ' Opname '.$stockOpname->condition_label.' hanya untuk unit ber-SN; barang tanpa SN unit dihitung di opname Baru.'
                : '';

            return [
                'status' => 'error',
                'message' => "Serial Number {$serialNumber} terdaftar sebagai {$productName}, dan produk itu tidak ada di daftar opname ini.".$conditionHint,
            ];
        }

        if ($candidates->count() > 1) {
            return [
                'status' => 'ambiguous',
                'message' => "Serial Number {$serialNumber} terdaftar di lebih dari satu produk. Pilih produk yang benar.",
                'candidates' => $candidates->pluck('id')->map(fn ($detailId) => (int) $detailId)->all(),
            ];
        }

        return ['status' => 'ok', 'detail' => $candidates->first()];
    }

    private function resolveSerialWarehouseNote(StockOpname $stockOpname, string $serialNumber): ?string
    {
        $records = \App\Models\SerialNumber::with('warehouse')
            ->where('serial_number', $serialNumber)
            ->get();

        if ($records->isEmpty()) {
            return 'SN belum terdaftar - akan dibuat saat adjustment.';
        }

        if ($records->contains(fn ($record) => (int) $record->warehouse_id === (int) $stockOpname->warehouse_id)) {
            return null;
        }

        $warehouseName = $records->first()->warehouse?->name ?? 'gudang lain';

        return "Sistem mencatat SN ini di {$warehouseName}.";
    }

    private function userCanViewSystemStock(): bool
    {
        $user = Auth::user();

        return (bool) ($user?->hasPermission('warehouse.stock-opnames.view-system-stock')
            || $user?->hasRole('Admin')
            || $user?->hasRole('super_admin')
            || $user?->hasRoleStartingWith('Management'));
    }

    /**
     * Per-product scan progress of the whole opname, rendered inside the scan modal and
     * refreshed from every scan response so counting never needs a page reload.
     *
     * Only SN-bearing rows are listed: products counted by hand keep the plain number
     * input in the table behind the modal.
     */
    private function buildOpnameScanChecklist(StockOpname $stockOpname): array
    {
        $stockOpname->load([
            'stockOpnameDetails.masterProduct.productCategory',
            'stockOpnameDetails.masterProduct.productType',
        ]);

        $canViewSystemStock = $this->userCanViewSystemStock();

        $rows = [];
        $totalScanned = 0;

        foreach ($stockOpname->stockOpnameDetails as $detail) {
            $serials = $this->normalizeOpnameScanList($detail->scanned_serial_numbers ?? []);
            $product = $detail->masterProduct;

            $requiresSerial = (bool) $product?->requiresSerialNumber();

            if (! $requiresSerial && empty($serials)) {
                continue;
            }

            $totalScanned += count($serials);

            $rows[] = [
                'detail_id' => (int) $detail->id,
                'product_id' => (int) $detail->master_product_id,
                'product_name' => $detail->masterProduct->name ?? 'Product Not Found',
                'sku' => $detail->masterProduct->sku ?? null,
                'category_name' => $detail->masterProduct?->productCategory?->name,
                'scanned' => $serials,
                'scanned_count' => count($serials),
                'system_stock' => $canViewSystemStock ? (int) $detail->system_stock : null,
                'variance' => $canViewSystemStock ? (count($serials) - (int) $detail->system_stock) : null,
                'requires_serial' => $requiresSerial,
                // Mirrors MasterProduct::requiresUniqueSerialNumber() without the per-row
                // existence query. Non-unique rows are batch/refill: one code per bottle.
                'requires_unique' => $requiresSerial && (bool) (
                    optional($product?->productCategory)->is_unit
                    || optional($product?->productType)->is_unit
                ),
            ];
        }

        // Rows nobody has counted yet float to the top, so what is left is always visible.
        usort($rows, function ($a, $b) {
            $aTouched = $a['scanned_count'] > 0;
            $bTouched = $b['scanned_count'] > 0;

            if ($aTouched !== $bTouched) {
                return $aTouched ? 1 : -1;
            }

            return strcmp($a['product_name'], $b['product_name']);
        });

        return [
            'rows' => $rows,
            'total_rows' => count($rows),
            'counted_rows' => count(array_filter($rows, fn ($row) => $row['scanned_count'] > 0)),
            'total_scanned' => $totalScanned,
            'can_view_system_stock' => $canViewSystemStock,
        ];
    }

    public function dashboard()
    {
        $totalOpnames = StockOpname::count();
        $draftOpnames = StockOpname::where('status', 'draft')->count();
        $inProgressOpnames = StockOpname::where('status', 'in-progress')->count();
        $completedOpnames = StockOpname::where('status', 'completed')->count();
        $approvedOpnames = StockOpname::where('status', 'approved')->count();

        $recentOpnames = StockOpname::with(['branch', 'warehouse', 'personResponsible', 'createdBy'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        $monthlyOpnames = StockOpname::selectRaw('MONTH(created_at) as month, COUNT(*) as count')
            ->whereYear('created_at', date('Y'))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $warehouseOpnames = StockOpname::with(['warehouse'])
            ->selectRaw('warehouse_id, COUNT(*) as count')
            ->groupBy('warehouse_id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_opnames' => $totalOpnames,
                'draft_opnames' => $draftOpnames,
                'in_progress_opnames' => $inProgressOpnames,
                'completed_opnames' => $completedOpnames,
                'approved_opnames' => $approvedOpnames,
                'recent_opnames' => $recentOpnames,
                'monthly_opnames' => $monthlyOpnames,
                'warehouse_opnames' => $warehouseOpnames
            ]
        ]);
    }
    public function createAdjustment(Request $request, StockOpname $stockOpname)
    {
        try {
            return Cache::lock('stock-opnames:create-adjustment:' . $stockOpname->id, 10)->block(5, function () use ($stockOpname) {
                return DB::transaction(function () use ($stockOpname) {
                    $stockOpname = StockOpname::whereKey($stockOpname->id)->lockForUpdate()->firstOrFail();
                    $adjustmentReason = 'Adjustment from Stock Opname ' . $stockOpname->opname_number;

                    $existingAdjustment = \App\Models\StockAdjustment::where('warehouse_id', $stockOpname->warehouse_id)
                        ->where('reason', $adjustmentReason)
                        ->latest('id')
                        ->first();

                    if ($existingAdjustment) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Stock adjustment for this opname already exists.',
                            'data' => [
                                'adjustment_id' => $existingAdjustment->id,
                                'adjustment_number' => $existingAdjustment->adjustment_no,
                            ],
                        ], 400);
                    }

                    if ($stockOpname->status !== 'approved') {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Only approved opnames can create adjustment.'
                        ], 400);
                    }

                    if ($stockOpname->condition_status) {
                        return $this->createConditionAdjustment($stockOpname, $adjustmentReason);
                    }

                    $detailsWithVariance = $stockOpname->stockOpnameDetails()
                        ->with(['masterProduct.productCategory', 'masterProduct.productType'])
                        ->where('variance', '!=', 0)
                        ->get();
                    if ($detailsWithVariance->count() === 0) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'No variance found in this opname. No adjustment needed.'
                        ], 400);
                    }

                    $adjustment = \App\Models\StockAdjustment::create([
                        'adjustment_no' => \App\Models\StockAdjustment::generateAdjustmentNo($stockOpname->warehouse_id),
                        'warehouse_id' => $stockOpname->warehouse_id,
                        'reason' => $adjustmentReason,
                        'adjustment_date' => now(),
                        'status' => 'draft',
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);

                    foreach ($detailsWithVariance as $detail) {
                        \App\Models\StockAdjustmentItem::create([
                            'stock_adjustment_id' => $adjustment->id,
                            'master_product_id' => $detail->master_product_id,
                            'adjustment_qty' => abs($detail->variance),
                            'adjustment_type' => $detail->variance > 0 ? 'increase' : 'decrease',
                            'notes' => 'From SO ' . $stockOpname->opname_number,
                            'serial_numbers' => $this->resolveAdjustmentSerialNumbersFromOpnameDetail($detail, (int) $stockOpname->warehouse_id),
                        ]);
                    }

                    // Update Stock Opname status to completed
                    $stockOpname->update([
                        'status' => 'completed',
                        'updated_by' => Auth::id()
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Stock adjustment created successfully',
                        'data' => [
                            'adjustment_id' => $adjustment->id,
                            'adjustment_number' => $adjustment->adjustment_no
                        ]
                    ]);
                });
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Stock adjustment is still being created. Please wait a moment.'
            ], 429);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create adjustment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Tim 6 Des 2026: adjustment opname berkondisi. Untuk unit yang di-scan, selisih dihitung
     * dari SN, bukan dari angka:
     *  - SN belum ada di gudang ini        -> tambah stok, SN baru berkondisi opname ini;
     *  - SN ada di gudang, beda kondisi     -> hanya kondisinya diubah (stok tetap);
     *  - SN kondisi ini yang tidak di-scan -> kurangi stok, kecuali SN itu sudah di-scan di
     *    opname kondisi lain gudang ini yang belum selesai (unitnya ada, beda tumpukan).
     * Barang tanpa SN unit, atau unit yang dihitung tanpa scan, tetap memakai selisih angka.
     */
    private function createConditionAdjustment(StockOpname $stockOpname, string $adjustmentReason)
    {
        $service = app(StockOpnameConditionService::class);
        $condition = (string) $stockOpname->condition_status;
        $warehouseId = (int) $stockOpname->warehouse_id;
        $scannedElsewhere = $service->serialsScannedInOtherOpenOpnames($stockOpname);
        $note = 'From SO ' . $stockOpname->opname_number;

        $items = [];
        $conditionChanges = [];

        $details = $stockOpname->stockOpnameDetails()
            ->with(['masterProduct.productCategory', 'masterProduct.productType'])
            ->get();

        foreach ($details as $detail) {
            $scanned = collect($this->normalizeSerialNumbers($detail->scanned_serial_numbers ?? []))
                ->map(fn ($serial) => (string) $serial);

            if (! $service->tracksCondition($detail->masterProduct) || $scanned->isEmpty()) {
                if ((int) $detail->variance !== 0) {
                    $items[] = [
                        'master_product_id' => $detail->master_product_id,
                        'adjustment_qty' => abs((int) $detail->variance),
                        'adjustment_type' => $detail->variance > 0 ? 'increase' : 'decrease',
                        'notes' => $note,
                        'serial_numbers' => $this->resolveAdjustmentSerialNumbersFromOpnameDetail($detail, $warehouseId),
                        'serial_condition_status' => $detail->variance > 0 ? $condition : null,
                    ];
                }

                continue;
            }

            $recorded = [];
            foreach ($service->warehouseSerialConditions($warehouseId, (int) $detail->master_product_id) as $serial => $recordedCondition) {
                $recorded[(string) $serial] = $recordedCondition;
            }
            $recordedSerials = array_map('strval', array_keys($recorded));

            $found = $scanned->reject(fn ($serial) => in_array($serial, $recordedSerials, true))->values();
            $moved = $scanned->filter(fn ($serial) => in_array($serial, $recordedSerials, true)
                && $recorded[$serial] !== $condition)->values();
            $scannedList = $scanned->all();
            $missing = collect($recordedSerials)
                ->filter(fn ($serial) => $recorded[$serial] === $condition
                    && ! in_array($serial, $scannedList, true)
                    && ! isset($scannedElsewhere[$serial]))
                ->values();

            if ($found->isNotEmpty()) {
                $items[] = [
                    'master_product_id' => $detail->master_product_id,
                    'adjustment_qty' => $found->count(),
                    'adjustment_type' => 'increase',
                    'notes' => $note,
                    'serial_numbers' => $found->all(),
                    'serial_condition_status' => $condition,
                ];
            }

            if ($missing->isNotEmpty()) {
                $items[] = [
                    'master_product_id' => $detail->master_product_id,
                    'adjustment_qty' => $missing->count(),
                    'adjustment_type' => 'decrease',
                    'notes' => $note,
                    'serial_numbers' => $missing->all(),
                    'serial_condition_status' => null,
                ];
            }

            foreach ($moved as $serial) {
                $conditionChanges[] = [(int) $detail->master_product_id, $serial];
            }
        }

        if (empty($items) && empty($conditionChanges)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No variance found in this opname. No adjustment needed.'
            ], 400);
        }

        $changedCount = 0;
        foreach ($conditionChanges as [$productId, $serial]) {
            $changedCount += $service->warehouseSerialQuery($warehouseId)
                ->where('master_product_id', $productId)
                ->where('serial_number', $serial)
                ->update([
                    'condition_status' => $condition,
                    'updated_by' => Auth::id(),
                    'updated_at' => now(),
                ]);
        }

        $adjustment = null;
        if (! empty($items)) {
            $adjustment = \App\Models\StockAdjustment::create([
                'adjustment_no' => \App\Models\StockAdjustment::generateAdjustmentNo($warehouseId),
                'warehouse_id' => $warehouseId,
                'reason' => $adjustmentReason,
                'adjustment_date' => now(),
                'status' => 'draft',
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            foreach ($items as $item) {
                \App\Models\StockAdjustmentItem::create(['stock_adjustment_id' => $adjustment->id] + $item);
            }
        }

        $stockOpname->update([
            'status' => 'completed',
            'updated_by' => Auth::id()
        ]);

        $conditionText = $changedCount > 0
            ? " Kondisi {$changedCount} SN diubah jadi {$stockOpname->condition_label}."
            : '';

        return response()->json([
            'status' => 'success',
            'message' => ($adjustment
                ? "Stock Adjustment {$adjustment->adjustment_no} berhasil dibuat."
                : 'Tidak ada selisih jumlah stok, jadi Stock Adjustment tidak dibuat.').$conditionText,
            'data' => [
                'adjustment_id' => $adjustment?->id,
                'adjustment_number' => $adjustment?->adjustment_no,
                'condition_changed' => $changedCount,
            ]
        ]);
    }

    /**
     * Import physical stock from Excel file
     */
    public function importStock(Request $request, StockOpname $stockOpname)
    {
        // Validate status
        if ($stockOpname->status !== 'in-progress') {
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Import hanya bisa dilakukan saat status In Progress.');
        }

        // Validate file - check extension instead of MIME type
        // because HTML-based .xls files have text/html MIME type
        if (!$request->hasFile('import_file')) {
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'File tidak ditemukan. Silakan pilih file terlebih dahulu.');
        }
        
        $file = $request->file('import_file');
        $extension = strtolower($file->getClientOriginalExtension());
        
        if (!in_array($extension, ['xlsx', 'xls'])) {
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Format file tidak valid. Pastikan file berformat .xlsx atau .xls');
        }
        
        if ($file->getSize() > 5120 * 1024) { // 5MB
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Ukuran file terlalu besar. Maksimum 5MB.');
        }

        try {
            $filePath = $file->getPathname();
            
            // Try to detect file type and use appropriate reader
            // The export is HTML-based XLS, so we need to handle that
            $spreadsheet = null;
            
            try {
                // First try with IOFactory auto-detect
                $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
            } catch (\Exception $e) {
                // If failed, try Html reader (for HTML-based XLS files)
                try {
                    $reader = new \PhpOffice\PhpSpreadsheet\Reader\Html();
                    $spreadsheet = $reader->load($filePath);
                } catch (\Exception $e2) {
                    // If still failed, try reading as CSV
                    try {
                        $reader = new \PhpOffice\PhpSpreadsheet\Reader\Csv();
                        $spreadsheet = $reader->load($filePath);
                    } catch (\Exception $e3) {
                        throw new \Exception('Tidak dapat membaca file. Pastikan file adalah format Excel yang valid (.xlsx atau .xls)');
                    }
                }
            }
            
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray();
            
            // Build lookup map: SKU => physical_stock
            // Export format: No, Product Code, Product Name, Stock Fisik
            // Data starts after header rows (skip first ~10 rows that contain warehouse info + header)
            $stockData = [];
            $emptyOrZeroSkus = [];
            $dataStarted = false;
            
            foreach ($rows as $row) {
                // Detect when data rows start (header row: No, Product Code, Product Name, Stock Fisik)
                if (!$dataStarted) {
                    if (isset($row[0]) && strtolower(trim($row[0])) === 'no') {
                        $dataStarted = true;
                        continue; // Skip header row
                    }
                    continue;
                }
                
                // Process data rows
                $productCode = trim($row[1] ?? ''); // Column B: Product Code (SKU)
                $stockFisik = trim($row[3] ?? '');  // Column D: Stock Fisik
                
                if ($productCode === '') {
                    continue;
                }

                // UAT 18 Nov: klien minta baris Stock Fisik kosong ATAU 0 dilewati (tidak diimport),
                // supaya produk yang belum dihitung tak tertimpa jadi 0. Dulu hanya kosong yang dilewati.
                if ($stockFisik === '' || (is_numeric($stockFisik) && (float) $stockFisik == 0)) {
                    $emptyOrZeroSkus[$productCode] = true;
                    continue;
                }

                if (is_numeric($stockFisik)) {
                    $stockData[$productCode] = (int) $stockFisik;
                }
            }

            if (empty($stockData)) {
                return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                    ->with('error', 'Tidak ada data valid ditemukan dalam file. Pastikan kolom Stock Fisik sudah diisi (baris kosong atau 0 dilewati).');
            }
            
            // Update stock opname details
            DB::beginTransaction();
            
            $updatedCount = 0;
            $skippedCount = 0;
            $emptyOrZeroCount = 0;

            $details = $stockOpname->stockOpnameDetails()
                ->with('masterProduct')
                ->get();

            // Tim 1 Des 2026 (MARS-SO/26-11/0003): opname dibuat saat gudang belum punya stok, jadi
            // daftarnya kosong, sedangkan Export menampilkan 8 produk gudang. Import dulu hanya mengisi
            // baris daftar opname -> "Berhasil import 0 produk". Produk di file yang belum ada di daftar
            // opname kini ditambahkan. Tim 2 Des 2026: template berisi seluruh Master Product, jadi
            // semua barang gudang yang aktif diterima (stok sistem = stok gudang ini, 0 bila belum ada).
            $opnameSkus = [];
            foreach ($details as $detail) {
                $sku = $detail->masterProduct->sku ?? $detail->masterProduct->sku_code ?? '';
                if ($sku !== '') {
                    $opnameSkus[$sku] = true;
                }
            }

            $missingSkus = array_keys(array_diff_key($stockData, $opnameSkus));
            if ($missingSkus) {
                $conditionService = app(StockOpnameConditionService::class);
                $newProducts = \App\Models\MasterProduct::query()
                    ->with(['productCategory', 'productType'])
                    ->where('is_active', true)
                    ->stockableGoods()
                    ->whereIn('sku', $missingSkus)
                    ->get()
                    ->filter(fn ($product) => $conditionService->allowsProduct($stockOpname->condition_status, $product));
                $serialStock = $stockOpname->condition_status
                    ? $conditionService->systemStockByProduct((int) $stockOpname->warehouse_id, $stockOpname->condition_status)
                    : [];
                $warehouseStock = \App\Models\WarehouseProduct::query()
                    ->where('warehouse_id', $stockOpname->warehouse_id)
                    ->whereIn('master_product_id', $newProducts->pluck('id'))
                    ->pluck('quantity', 'master_product_id');

                foreach ($newProducts->unique('sku') as $product) {
                    $systemStock = $stockOpname->condition_status && $conditionService->tracksCondition($product)
                        ? (float) ($serialStock[$product->id] ?? 0)
                        : (float) ($warehouseStock[$product->id] ?? 0);
                    $stockOpname->stockOpnameDetails()->create([
                        'master_product_id' => $product->id,
                        'system_stock' => $systemStock,
                        'physical_stock' => null,
                        'variance' => -$systemStock,
                    ]);
                    $opnameSkus[$product->sku] = true;
                }

                if ($newProducts->isNotEmpty()) {
                    $details = $stockOpname->stockOpnameDetails()->with('masterProduct')->get();
                }
            }
            $notInOpname = array_keys(array_diff_key($stockData, $opnameSkus));

            foreach ($details as $detail) {
                $sku = $detail->masterProduct->sku ?? $detail->masterProduct->sku_code ?? '';

                if (isset($stockData[$sku])) {
                    $newPhysicalStock = $stockData[$sku];
                    $variance = $newPhysicalStock - $detail->system_stock;
                    
                    $detail->update([
                        'physical_stock' => $newPhysicalStock,
                        'variance' => $variance,
                        'updated_by' => Auth::id(),
                    ]);
                    
                    $updatedCount++;
                } elseif (isset($emptyOrZeroSkus[$sku])) {
                    $emptyOrZeroCount++;
                } else {
                    $skippedCount++;
                }
            }

            $notInOpnameText = '';
            if ($notInOpname) {
                $sample = implode(', ', array_slice($notInOpname, 0, 5)).(count($notInOpname) > 5 ? ', ...' : '');
                $notInOpnameText = ' '.count($notInOpname)." produk di file tidak ada di daftar opname ini ({$sample}).";
            }

            if ($updatedCount === 0) {
                DB::rollBack();

                $hint = $details->isEmpty()
                    ? 'Tidak ada produk yang terisi: Product Code di file tidak ditemukan di Master Product (atau bukan barang gudang). Gunakan file dari tombol Export Stock dan jangan ubah kolom Product Code.'
                    : 'Tidak ada produk yang terisi. Pastikan file berasal dari tombol Export Stock opname ini dan kolom Product Code tidak diubah.';

                return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                    ->with('error', $hint.$notInOpnameText);
            }

            DB::commit();

            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('success', "Berhasil import {$updatedCount} produk. {$emptyOrZeroCount} produk dilewati karena Stock Fisik kosong/0. {$skippedCount} produk tidak ditemukan dalam file.".$notInOpnameText);
                
        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->route('warehouse.stock-opnames.show', $stockOpname->id)
                ->with('error', 'Gagal import file: ' . $e->getMessage());
        }
    }
    
    /**
     * Export stock for Stock Opname (blind count - no system stock)
     * Uses PhpSpreadsheet for proper .xlsx format
     */
    public function exportStock(StockOpname $stockOpname)
    {
        $stockOpname->load(['warehouse.branch', 'warehouse.managerUser']);
        $warehouse = $stockOpname->warehouse;
        
        // Tim 2 Des 2026: template Export = SELURUH produk di Master Product (barang gudang yang aktif),
        // supaya user cukup mengisi Stock Fisik tanpa mengetik nama produk. Produk yang diisi lalu
        // ditambahkan ke daftar opname saat import. (1 Des: dulu hanya produk yang tercatat di gudang,
        // sehingga opname gudang baru / "semua produk" hanya ter-export sebagian.)
        $opnameRows = $stockOpname->stockOpnameDetails()
            ->with('masterProduct')
            ->get()
            ->filter(fn ($detail) => $detail->masterProduct !== null && $detail->masterProduct->is_active);
        $inOpname = $opnameRows->pluck('master_product_id')->flip();
        $conditionService = app(StockOpnameConditionService::class);
        $masterOnly = \App\Models\MasterProduct::query()
            ->with(['productCategory', 'productType'])
            ->where('is_active', true)
            ->stockableGoods()
            ->get()
            ->reject(fn ($product) => $inOpname->has($product->id))
            ->filter(fn ($product) => $conditionService->allowsProduct($stockOpname->condition_status, $product))
            ->map(fn ($product) => (object) ['master_product_id' => $product->id, 'masterProduct' => $product]);

        $warehouseProducts = $opnameRows->concat($masterOnly)
            ->unique('master_product_id')
            ->sortBy(fn ($row) => $row->masterProduct->name ?? '');
        
        // Create spreadsheet
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stock Opname');
        
        // Header info
        $sheet->setCellValue('A1', 'FORM STOCK OPNAME');
        $sheet->setCellValue('A2', 'Opname Number');
        $sheet->setCellValue('B2', ': ' . ($stockOpname->opname_number ?? '-'));
        $sheet->setCellValue('A3', 'Warehouse Name');
        $sheet->setCellValue('B3', ': ' . ($warehouse->name ?? '-'));
        $sheet->setCellValue('A4', 'Warehouse Code');
        $sheet->setCellValue('B4', ': ' . ($warehouse->warehouse_code ?? '-'));
        $sheet->setCellValue('A5', 'Branch');
        $sheet->setCellValue('B5', ': ' . ($warehouse->branch->name ?? '-'));
        $sheet->setCellValue('A6', 'Date Export');
        $sheet->setCellValue('B6', ': ' . date('d M Y H:i'));
        $sheet->setCellValue('A7', 'Total Products');
        $sheet->setCellValue('B7', ': ' . $warehouseProducts->count() . ' produk');
        $sheet->setCellValue('C2', 'Kondisi Barang');
        $sheet->setCellValue('D2', ': ' . $stockOpname->condition_label);
        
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
        $filename = 'StockOpname_' . str_replace(['/', '\\'], '-', $stockOpname->opname_number) . '_' . date('Ymd_His') . '.xlsx';
        
        // Output to browser
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }
}
