<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Models\MasterProduct;
use App\Models\SerialNumber;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Warehouse\BranchWarehouseResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class StockAdjustmentController extends Controller
{
    use AccessControlFilterTrait;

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
            ->values()
            ->all();
    }

    private function getAvailableSerialNumbers(int $warehouseId, int $productId)
    {
        return SerialNumber::query()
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
            ->orderBy('serial_number')
            ->orderBy('id')
            ->get(['id', 'serial_number'])
            ->map(fn (SerialNumber $serialNumber) => [
                'id' => $serialNumber->id,
                'serial_number' => trim((string) $serialNumber->serial_number),
            ])
            ->values();
    }

    private function resolveWarehouseFromRequest(Request $request): Warehouse
    {
        // The create form always submits a specific warehouse_id (it's a
        // required <select>, populated from all active warehouses - a branch
        // can legitimately have several, e.g. separate "barang baru / bekas /
        // rusak / spare part / on wall" warehouses under one branch). Honor
        // that exact pick; only fall back to "the one active warehouse for
        // this branch" when the caller didn't name a warehouse at all -
        // BranchWarehouseResolver assumes exactly one, which does not hold
        // once a branch has more than one active warehouse.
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
        $query = StockAdjustment::with(['warehouse', 'items.masterProduct', 'createdBy', 'updatedBy', 'approvedBy']);

        // Apply access control filter
        // Uses 'warehouse.branch_id' for branch hierarchy check
        // Created By is used for Hierarchy/Peer/None checks
        // warehouse_id is used for Warehouse Manager access
        $query = $this->applyAccessControlFilter($query, null, 'created_by', null, 'warehouse.branch_id', null, 'warehouse_id');

        // Apply AutoFilterable
        $query->filter($request->all());

        $adjustments = $query->orderBy('created_at', 'desc')->paginateStd(25);

        // Return JSON for AJAX requests
        if ($request->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => $adjustments,
            ]);
        }

        $warehouses = Warehouse::all();
        $products = MasterProduct::all();
        $users = User::all();

        return view('warehouse.stock-adjustments.index', compact('adjustments', 'warehouses', 'products', 'users'));
    }

    public function create(Request $request)
    {
        // If warehouse_id is provided, return products linked to that warehouse
        if ($request->ajax() && $request->has('warehouse_id')) {
            // Hanya barang gudang — paket sewa (RNT/RNNQR), item biaya, dan aset
            // tetap tidak pernah di-adjust stoknya. Unit fisik (diffuser, dispenser)
            // tetap muncul.
            // Tim 30 Nov 2026 (implementasi gudang 2 Des): dulu hanya produk yang sudah tercatat di
            // gudang ini, padahal gudang baru belum punya warehouse_products sama sekali sehingga Add
            // Item kosong. Semua barang gudang bisa dipilih (tipe tambah membuat warehouse_products
            // saat approve); daftar SN tersedia hanya dihitung untuk produk yang sudah ada di gudang.
            $registeredProductIds = \App\Models\WarehouseProduct::where('warehouse_id', $request->warehouse_id)
                ->pluck('master_product_id')
                ->map(fn ($id) => (int) $id)
                ->flip();

            // Hengky 10 Des 2026 09.58: produk In-active tidak muncul di Add Item. Produk yang sudah
            // jadi item di adjustment ini tetap ikut supaya item lamanya masih bisa diedit.
            $keepProductIds = $request->filled('adjustment_id')
                ? \App\Models\StockAdjustmentItem::where('stock_adjustment_id', $request->adjustment_id)->pluck('master_product_id')->all()
                : [];

            $products = MasterProduct::query()
                ->stockableGoods()
                ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keepProductIds))
                ->select('id', 'name', 'sku', 'packaging_size_id', 'packaging_size', 'product_category_id', 'product_type_id')
                ->with(['packagingSize:id,name', 'productCategory:id,code,name,has_serial_number,is_unit', 'productType:id,has_serial_number,is_unit'])
                ->withCount('serialNumbers')
                ->orderBy('name')
                ->get()
                ->map(function (MasterProduct $product) use ($request, $registeredProductIds) {
                    $requiresSerialNumber = $product->requiresSerialNumber();
                    $inWarehouse = $registeredProductIds->has((int) $product->id);

                    return [
                        'id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'packaging_size' => $product->packagingSize
                            ? ['id' => $product->packagingSize->id, 'name' => $product->packagingSize->name]
                            : $product->packaging_size,
                        'requires_serial_number' => $requiresSerialNumber,
                        'requires_unique_serial_number' => $product->requiresUniqueSerialNumber(),
                        'in_warehouse' => $inWarehouse,
                        'available_serial_numbers' => $requiresSerialNumber && $inWarehouse
                            ? $this->getAvailableSerialNumbers((int) $request->warehouse_id, (int) $product->id)
                            : [],
                    ];
                });

            return response()->json([
                'status' => 'success',
                'data' => [
                    'products' => $products,
                ],
            ]);
        }

        $warehouses = Warehouse::where('is_active', true)
            ->select('id', 'name', 'warehouse_code')
            ->orderBy('name')
            ->get();

        // Return JSON for initial AJAX requests (warehouses only)
        if ($request->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'warehouses' => $warehouses,
                ],
            ]);
        }

        return redirect()->route('warehouse.stock-adjustments.index');
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'reason' => 'required|string|max:500',
            'adjustment_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $warehouse = $this->resolveWarehouseFromRequest($request);
        $reason = trim((string) $request->reason);
        $notes = $request->filled('notes') ? trim((string) $request->notes) : null;
        $lockKey = 'stock-adjustments:create:'.sha1(implode('|', [
            Auth::id(),
            $warehouse->id,
            $request->adjustment_date,
            $reason,
            $notes ?? '',
        ]));

        try {
            return Cache::lock($lockKey, 10)->block(5, function () use ($request, $warehouse, $reason, $notes) {
                return DB::transaction(function () use ($request, $warehouse, $reason, $notes) {
                    $recentDuplicate = StockAdjustment::where('warehouse_id', $warehouse->id)
                        ->whereDate('adjustment_date', $request->adjustment_date)
                        ->where('reason', $reason)
                        ->where('status', 'draft')
                        ->where('created_by', Auth::id())
                        ->where('created_at', '>=', now()->subMinute())
                        ->whereDoesntHave('items')
                        ->where(function ($query) use ($notes) {
                            if ($notes === null) {
                                $query->whereNull('notes')->orWhere('notes', '');

                                return;
                            }

                            $query->where('notes', $notes);
                        })
                        ->latest('id')
                        ->first();

                    if ($recentDuplicate) {
                        return response()->json([
                            'status' => 'success',
                            'message' => 'Stock adjustment already created from this submission',
                            'data' => $recentDuplicate->load(['warehouse', 'masterProduct', 'createdBy']),
                        ]);
                    }

                    $adjustment = StockAdjustment::create([
                        'adjustment_no' => StockAdjustment::generateAdjustmentNo($warehouse->id),
                        'warehouse_id' => $warehouse->id,
                        'reason' => $reason,
                        'adjustment_date' => $request->adjustment_date,
                        'status' => 'draft',
                        'notes' => $notes,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Stock adjustment created successfully',
                        'data' => $adjustment->load(['warehouse', 'masterProduct', 'createdBy']),
                    ]);
                });
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Stock adjustment is still being created. Please wait a moment.',
            ], 429);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function show(StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        $adjustment->load(['warehouse', 'items.masterProduct', 'createdBy', 'updatedBy', 'approvedBy']);

        // Return JSON for AJAX requests
        if (request()->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => $adjustment,
            ]);
        }

        return view('warehouse.stock-adjustments.show', compact('adjustment'));
    }

    public function edit(StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        $adjustment->load(['warehouse', 'masterProduct', 'createdBy', 'approvedBy']);
        $warehouses = Warehouse::all();
        $products = MasterProduct::all();
        $users = User::all();

        // Return JSON for AJAX requests
        if (request()->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'adjustment' => $adjustment,
                    'warehouses' => $warehouses,
                    'products' => $products,
                    'users' => $users,
                ],
            ]);
        }

        return view('warehouse.stock-adjustments.edit', compact('adjustment', 'warehouses', 'products', 'users'));
    }

    public function update(Request $request, StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        $validator = Validator::make($request->all(), [
            'branch_id' => 'sometimes|nullable|exists:branches,id',
            'warehouse_id' => 'sometimes|nullable|exists:warehouses,id',
            'reason' => 'sometimes|required|string|max:500',
            'adjustment_date' => 'sometimes|required|date',
            'notes' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|in:draft,waiting for approval,approved,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $updateData = $request->only(['reason', 'adjustment_date', 'notes', 'status']);
            if ($request->has('warehouse_id') || $request->has('branch_id')) {
                $updateData['warehouse_id'] = $this->resolveWarehouseFromRequest($request)->id;
            }
            $updateData['updated_by'] = Auth::id();

            $adjustment->update($updateData);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock adjustment updated successfully',
                'data' => $adjustment->load(['warehouse', 'items.masterProduct', 'createdBy', 'updatedBy']),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function destroy(StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;

        // Adjustment approved sudah mengubah stok & SN; menghapusnya membuat stok tanpa jejak.
        if ($adjustment->status === 'approved') {
            return response()->json([
                'status' => 'error',
                'message' => 'Stock adjustment '.$adjustment->adjustment_no.' sudah approved. Rollback dulu sebelum dihapus.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($adjustment) {
                $adjustment->delete();
                $adjustment->reopenSourceStockOpname(Auth::id());
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Stock adjustment deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function bulkDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:stock_adjustments,id',
        ]);

        try {
            $adjustments = StockAdjustment::whereIn('id', $request->ids)->get();
            $approved = $adjustments->where('status', 'approved');
            if ($approved->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Stock adjustment sudah approved tidak bisa dihapus (rollback dulu): '.$approved->pluck('adjustment_no')->implode(', '),
                ], 422);
            }

            DB::beginTransaction();

            $deletedCount = 0;
            foreach ($adjustments as $adjustment) {
                if ($adjustment->delete()) {
                    $deletedCount++;
                    $adjustment->reopenSourceStockOpname(Auth::id());
                }
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => "Successfully deleted {$deletedCount} stock adjustment(s).",
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to bulk delete stock adjustments: '.$e->getMessage(),
            ], 500);
        }
    }

    public function approve(Request $request, StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        if ($adjustment->status === 'approved') {
            return response()->json(['status' => 'error', 'message' => 'Adjustment already approved'], 400);
        }

        try {
            DB::beginTransaction();

            $adjustment->approve(Auth::id());

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock adjustment approved successfully',
                'data' => $adjustment->load(['warehouse', 'items.masterProduct', 'createdBy', 'approvedBy']),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollback();
            $messages = collect($e->errors())->flatten();

            return response()->json([
                'status' => 'error',
                'message' => $messages->count() > 1
                    ? "Ada {$messages->count()} hal yang harus diperbaiki:\n\n- ".$messages->implode("\n- ")
                    : ($messages->first() ?: 'Serial number validation failed.'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function rollback(Request $request, StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        if ($adjustment->status !== 'approved') {
            return response()->json(['status' => 'error', 'message' => 'Hanya stock adjustment yang sudah approved yang bisa di-rollback.'], 400);
        }

        try {
            DB::beginTransaction();

            $adjustment->rollback(Auth::id());

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock adjustment berhasil di-rollback ke draft',
                'data' => $adjustment->load(['warehouse', 'items.masterProduct', 'createdBy', 'updatedBy', 'approvedBy']),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: 'Rollback gagal divalidasi.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to rollback stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function addItem(Request $request, StockAdjustment $stock_adjustment)
    {
        $validator = Validator::make($request->all(), [
            'master_product_id' => 'required|exists:master_products,id',
            'adjustment_qty' => 'required|integer|min:1',
            'adjustment_type' => 'required|in:increase,decrease',
            'notes' => 'nullable|string|max:255',
            'serial_numbers' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Check if adjustment is still editable
            if ($stock_adjustment->status !== 'draft') {
                return response()->json(['status' => 'error', 'message' => 'Cannot add item to non-draft adjustment'], 403);
            }

            $product = MasterProduct::with(['productCategory', 'productType'])->findOrFail($request->master_product_id);
            if (! $product->is_active) {
                DB::rollBack();

                return response()->json(['status' => 'error', 'message' => 'Produk '.$product->name.' berstatus In-active, tidak bisa ditambahkan.'], 422);
            }
            $serialNumbers = $this->validateItemSerialNumbers(
                $stock_adjustment,
                $product,
                (int) $request->adjustment_qty,
                (string) $request->adjustment_type,
                $request->input('serial_numbers', [])
            );

            if (is_string($serialNumbers)) {
                DB::rollBack();

                return response()->json(['status' => 'error', 'message' => $serialNumbers], 422);
            }

            $item = \App\Models\StockAdjustmentItem::create([
                'stock_adjustment_id' => $stock_adjustment->id,
                'master_product_id' => $request->master_product_id,
                'adjustment_qty' => $request->adjustment_qty,
                'adjustment_type' => $request->adjustment_type,
                'notes' => $request->notes,
                'serial_numbers' => $serialNumbers,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Item added successfully',
                'data' => $item->load('masterProduct'),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Aturan SN item adjustment, dipakai Add Item dan Edit Item: produk wajib SN harus punya
     * tepat qty SN; increase tidak boleh SN unit yang sudah terdaftar, decrease harus SN yang
     * tersedia di warehouse dan tidak melebihi stok. Mengembalikan daftar SN yang sudah
     * dinormalisasi, atau pesan error.
     *
     * @return array<int, string>|string
     */
    private function validateItemSerialNumbers(StockAdjustment $adjustment, MasterProduct $product, int $quantity, string $type, $rawSerialNumbers)
    {
        $serialNumbers = $this->normalizeSerialNumbers($rawSerialNumbers ?? []);

        if ($type === 'decrease' && ($stockError = $adjustment->decreaseStockError($product, $quantity))) {
            return $stockError;
        }

        if (! $product->requiresSerialNumber()) {
            return [];
        }

        if (count($serialNumbers) !== $quantity) {
            return "Produk {$product->name} wajib memiliki {$quantity} serial number.";
        }

        if ($product->requiresUniqueSerialNumber()
            && count($serialNumbers) !== count(array_unique($serialNumbers))) {
            return 'Serial number tidak boleh duplikat dalam item adjustment.';
        }

        if ($type === 'increase') {
            if ($product->requiresUniqueSerialNumber()) {
                // Soft-deleted serial numbers (e.g. removed via adjustment rollback)
                // are gone for good and must be re-registrable.
                $existing = SerialNumber::whereIn('serial_number', $serialNumbers)
                    ->pluck('serial_number')
                    ->unique()
                    ->values();

                if ($existing->isNotEmpty()) {
                    return 'Serial number sudah terdaftar: '.$existing->implode(', ');
                }
            }

            return $serialNumbers;
        }

        $availableCounts = collect($this->getAvailableSerialNumbers((int) $adjustment->warehouse_id, (int) $product->id))
            ->pluck('serial_number')
            ->countBy();
        $missing = collect($serialNumbers)
            ->countBy()
            ->filter(fn ($requestedCount, $serialNumber) => ($availableCounts[$serialNumber] ?? 0) < $requestedCount)
            ->keys()
            ->values();

        if ($missing->isNotEmpty()) {
            return 'Serial number tidak tersedia di warehouse ini: '.$missing->implode(', ');
        }

        return $serialNumbers;
    }

    /**
     * QA 30 Nov 2026: item hasil Stock Opname datang tanpa SN (atau SN-nya kurang) dan dulu
     * tidak bisa diperbaiki selain hapus lalu tambah ulang. Saat draft, qty, SN, dan notes
     * boleh diubah; produk dan tipe tetap (ganti produk = hapus item).
     */
    public function updateItem(Request $request, $itemId)
    {
        $validator = Validator::make($request->all(), [
            'adjustment_qty' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:255',
            'serial_numbers' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $item = \App\Models\StockAdjustmentItem::with('stockAdjustment')->findOrFail($itemId);
        $adjustment = $item->stockAdjustment;

        if (! $adjustment || $adjustment->status !== 'draft') {
            return response()->json(['status' => 'error', 'message' => 'Item hanya bisa diedit saat adjustment masih draft.'], 403);
        }

        $product = MasterProduct::with(['productCategory', 'productType'])->findOrFail($item->master_product_id);
        $serialNumbers = $this->validateItemSerialNumbers(
            $adjustment,
            $product,
            (int) $request->adjustment_qty,
            (string) $item->adjustment_type,
            $request->input('serial_numbers', [])
        );

        if (is_string($serialNumbers)) {
            return response()->json(['status' => 'error', 'message' => $serialNumbers], 422);
        }

        $item->update([
            'adjustment_qty' => (int) $request->adjustment_qty,
            'notes' => $request->notes,
            'serial_numbers' => $serialNumbers,
        ]);
        $adjustment->update(['updated_by' => Auth::id()]);

        return response()->json([
            'status' => 'success',
            'message' => 'Item berhasil diperbarui',
            'data' => $item->fresh('masterProduct'),
        ]);
    }

    /**
     * QA 30 Nov 2026: adjustment yang sudah diajukan (atau ditolak) bisa dikembalikan ke draft
     * supaya item/SN-nya bisa diperbaiki. Belum ada efek stok di status ini, jadi cukup ganti status.
     */
    public function unpost(StockAdjustment $stock_adjustment)
    {
        if (! in_array($stock_adjustment->status, ['waiting for approval', 'rejected'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya adjustment Waiting for Approval atau Rejected yang bisa dikembalikan ke draft.',
            ], 400);
        }

        $stock_adjustment->update([
            'status' => 'draft',
            'approved_by' => null,
            'approved_at' => null,
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Stock adjustment dikembalikan ke draft',
        ]);
    }

    public function destroyItem($itemId)
    {
        try {
            DB::beginTransaction();

            $item = \App\Models\StockAdjustmentItem::findOrFail($itemId);

            // Check if adjustment is still editable
            $adjustment = $item->stockAdjustment;
            if ($adjustment->status !== 'draft') {
                return response()->json(['status' => 'error', 'message' => 'Cannot delete item from non-draft adjustment'], 403);
            }

            $item->delete();

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Item deleted successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json(['status' => 'error', 'message' => 'Failed to delete item: '.$e->getMessage()], 500);
        }
    }

    public function reject(Request $request, StockAdjustment $stock_adjustment)
    {
        $adjustment = $stock_adjustment;
        $validator = Validator::make($request->all(), [
            'notes' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $adjustment->reject(Auth::id());
            $adjustment->update(['notes' => $request->notes]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock adjustment rejected successfully',
                'data' => $adjustment->load(['warehouse', 'masterProduct', 'createdBy', 'approvedBy']),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject stock adjustment: '.$e->getMessage(),
            ], 500);
        }
    }

    public function dashboard()
    {
        $totalAdjustments = StockAdjustment::count();
        $pendingAdjustments = StockAdjustment::pending()->count();
        $approvedAdjustments = StockAdjustment::approved()->count();
        $rejectedAdjustments = StockAdjustment::rejected()->count();

        $increaseAdjustments = StockAdjustment::byType('increase')->count();
        $decreaseAdjustments = StockAdjustment::byType('decrease')->count();

        $recentAdjustments = StockAdjustment::with(['warehouse', 'masterProduct', 'createdBy'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        $monthlyAdjustments = StockAdjustment::selectRaw('MONTH(created_at) as month, COUNT(*) as count')
            ->whereYear('created_at', date('Y'))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $warehouseAdjustments = StockAdjustment::with(['warehouse'])
            ->selectRaw('warehouse_id, COUNT(*) as count')
            ->groupBy('warehouse_id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_adjustments' => $totalAdjustments,
                'pending_adjustments' => $pendingAdjustments,
                'approved_adjustments' => $approvedAdjustments,
                'rejected_adjustments' => $rejectedAdjustments,
                'increase_adjustments' => $increaseAdjustments,
                'decrease_adjustments' => $decreaseAdjustments,
                'recent_adjustments' => $recentAdjustments,
                'monthly_adjustments' => $monthlyAdjustments,
                'warehouse_adjustments' => $warehouseAdjustments,
            ],
        ]);
    }
}
