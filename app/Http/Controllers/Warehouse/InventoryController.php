<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InventoryIssuing;
use App\Models\InventoryMovement;
use App\Models\InventoryReceiving;
use App\Models\InventoryReceivingItem;
use App\Models\InventoryRequest;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferApprovalHistory;
use App\Models\InventoryTransferItem;
use App\Models\MasterProduct;
use App\Models\SerialNumber;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    use \App\Http\Traits\AccessControlFilterTrait;

    // Inventory Transfer Index
    public function index(Request $request)
    {
        // Apply access control filter
        $user = Auth::user();
        $query = InventoryTransfer::with(['fromWarehouse', 'toWarehouse', 'creator', 'updatedBy']);
        $accessibleBranchIds = $this->getInventoryTransferAccessibleBranchIds($user);
        $explicitBranchIds = $this->hasUnrestrictedAccessControlData($user) ? [] : $this->explicitAccessBranchIds($user);

        // Keputusan klien 26 Nov 2026: Hirarki Data Cabang adalah batas. Transfer hanya tampil
        // bila gudang asal/tujuannya di cabang yang dipilih (atau gudang yang ia kelola).
        if (! empty($explicitBranchIds)) {
            $managedWarehouseIds = \App\Models\Warehouse::where('manager', $user->id)
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();
            $query->where(function ($q) use ($explicitBranchIds, $managedWarehouseIds) {
                $q->whereHas('fromWarehouse', fn ($w) => $w->whereIn('branch_id', $explicitBranchIds))
                    ->orWhereHas('toWarehouse', fn ($w) => $w->whereIn('branch_id', $explicitBranchIds));
                if (! empty($managedWarehouseIds)) {
                    $q->orWhereIn('from_warehouse_id', $managedWarehouseIds)
                        ->orWhereIn('to_warehouse_id', $managedWarehouseIds);
                }
            });
        } else {
        $query = $this->applyAccessControlFilter($query, null, 'created_by', null, null, function ($q) use ($user, $accessibleBranchIds) {
            if (! empty($accessibleBranchIds)) {
                $q->orWhereHas('fromWarehouse', function ($warehouseQuery) use ($accessibleBranchIds) {
                    $warehouseQuery->whereIn('branch_id', $accessibleBranchIds);
                })->orWhereHas('toWarehouse', function ($warehouseQuery) use ($accessibleBranchIds) {
                    $warehouseQuery->whereIn('branch_id', $accessibleBranchIds);
                });
            }

            // Logic for Warehouse Manager on either from or to warehouse
            $managedWarehouseIds = \App\Models\Warehouse::where('manager', $user->id)
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();
            if (! empty($managedWarehouseIds)) {
                $q->orWhereIn('from_warehouse_id', $managedWarehouseIds)
                    ->orWhereIn('to_warehouse_id', $managedWarehouseIds);
            }
        });
        }

        $query->orderBy('created_at', 'desc');

        // Apply filters
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('warehouse_id')) {
            $query->byWarehouse($request->warehouse_id);
        }

        if ($request->filled('date_from')) {
            $query->where('transfer_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('transfer_date', '<=', $request->date_to);
        }

        $paginatedTransfers = $query->paginateStd(25);

        return view('warehouse.inventory-transfers.index', compact('paginatedTransfers'));
    }

    protected function getInventoryTransferAccessibleBranchIds(User $user): array
    {
        $branchIds = [];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('user_access_levels')) {
                $branchAccess = $user->accessLevels()
                    ->where('access_type', 'branch')
                    ->where('is_active', true)
                    ->first();

                if ($branchAccess) {
                    $config = $branchAccess->access_config ?? [];
                    $branchIds = array_merge($branchIds, $config['allowed_branches'] ?? []);

                    if (empty($branchIds) && $user->branch_id) {
                        $branchIds[] = $user->branch_id;
                    }
                }
            }
        } catch (\Throwable) {
            // Keep the list usable in focused tests or partial schemas.
        }

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('branch_user')) {
                $branchIds = array_merge($branchIds, $user->assignedBranches()->pluck('branches.id')->all());
            }
        } catch (\Throwable) {
            // Ignore optional multi-branch data when the pivot is unavailable.
        }

        return array_values(array_unique(array_filter(array_map('intval', $branchIds))));
    }

    // Inventory Issuing
    public function issuingIndex(Request $request)
    {
        $query = InventoryIssuing::with(['warehouse', 'requestedBy', 'handedBy', 'receivedBy', 'createdBy', 'updatedBy']);

        // Filter by branch
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        // Filter by date
        if ($request->filled('start_date')) {
            $query->whereDate('issue_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('issue_date', '<=', $request->end_date);
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by reference number
        if ($request->filled('reference_no')) {
            $query->where('reference_no', 'like', '%'.$request->reference_no.'%');
        }

        $issuings = $query->orderBy('issue_date', 'desc')->paginateStd(25);

        return view('warehouse.inventory.issuing.index', compact('issuings'));
    }

    public function issuingCreate()
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.issuing.create', compact('warehouses', 'users'));
    }

    public function issuingStore(Request $request)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'reference_no' => 'required|string|max:100',
            'requested_by' => 'required|exists:users,id',
            'handed_by' => 'required|exists:users,id',
            'received_by' => 'nullable|exists:users,id',
            'issue_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::create([
                'issuing_no' => 'IS-'.date('Ymd').'-'.str_pad(InventoryIssuing::count() + 1, 4, '0', STR_PAD_LEFT),
                'branch_id' => $request->branch_id,
                'reference_no' => $request->reference_no,
                'requested_by' => $request->requested_by,
                'handed_by' => $request->handed_by,
                'received_by' => $request->received_by,
                'issue_date' => $request->issue_date,
                'status' => 'pending',
                'notes' => $request->notes,
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.issuing.show', $issuing)
                ->with('success', 'Inventory Issuing berhasil dibuat.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function issuingShow(InventoryIssuing $issuing)
    {
        $issuing->load(['warehouse', 'requestedBy', 'handedBy', 'receivedBy']);

        return view('warehouse.inventory.issuing.show', compact('issuing'));
    }

    public function issuingEdit(InventoryIssuing $issuing)
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.issuing.edit', compact('issuing', 'warehouses', 'users'));
    }

    public function issuingUpdate(Request $request, InventoryIssuing $issuing)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'reference_no' => 'required|string|max:100',
            'requested_by' => 'required|exists:users,id',
            'handed_by' => 'required|exists:users,id',
            'received_by' => 'nullable|exists:users,id',
            'issue_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $issuing->update([
                'branch_id' => $request->branch_id,
                'reference_no' => $request->reference_no,
                'requested_by' => $request->requested_by,
                'handed_by' => $request->handed_by,
                'received_by' => $request->received_by,
                'issue_date' => $request->issue_date,
                'notes' => $request->notes,
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.issuing.show', $issuing)
                ->with('success', 'Inventory Issuing berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function issuingDestroy(InventoryIssuing $issuing)
    {
        try {
            $issuing->delete();

            return redirect()->route('warehouse.inventory.issuing.index')
                ->with('success', 'Inventory Issuing berhasil dihapus.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    // Inventory Receiving
    public function receivingIndex(Request $request)
    {
        $query = InventoryReceiving::with(['warehouse', 'receivedFrom', 'createdBy', 'updatedBy']);

        // Filter by branch
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        // Filter by date
        if ($request->filled('start_date')) {
            $query->whereDate('receive_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('receive_date', '<=', $request->end_date);
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by reference number
        if ($request->filled('reference_no')) {
            $query->where('reference_no', 'like', '%'.$request->reference_no.'%');
        }

        $receivings = $query->orderBy('receive_date', 'desc')->paginateStd(25);

        return view('warehouse.inventory.receiving.index', compact('receivings'));
    }

    public function receivingCreate()
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.receiving.create', compact('warehouses', 'users'));
    }

    public function receivingStore(Request $request)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'reference_no' => 'required|string|max:100',
            'received_from' => 'required|exists:users,id',
            'issue_date' => 'required|date',
            'receive_date' => 'required|date|after_or_equal:issue_date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $receiving = InventoryReceiving::create([
                'receiving_no' => 'RC-'.date('Ymd').'-'.str_pad(InventoryReceiving::count() + 1, 4, '0', STR_PAD_LEFT),
                'branch_id' => $request->branch_id,
                'reference_no' => $request->reference_no,
                'received_from' => $request->received_from,
                'issue_date' => $request->issue_date,
                'receive_date' => $request->receive_date,
                'status' => 'pending',
                'notes' => $request->notes,
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.receiving.show', $receiving)
                ->with('success', 'Inventory Receiving berhasil dibuat.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function receivingShow(InventoryReceiving $receiving)
    {
        $receiving->load(['warehouse', 'receivedFrom']);

        return view('warehouse.inventory.receiving.show', compact('receiving'));
    }

    public function receivingEdit(InventoryReceiving $receiving)
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.receiving.edit', compact('receiving', 'warehouses', 'users'));
    }

    public function receivingUpdate(Request $request, InventoryReceiving $receiving)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'reference_no' => 'required|string|max:100',
            'received_from' => 'required|exists:users,id',
            'issue_date' => 'required|date',
            'receive_date' => 'required|date|after_or_equal:issue_date',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $receiving->update([
                'branch_id' => $request->branch_id,
                'reference_no' => $request->reference_no,
                'received_from' => $request->received_from,
                'issue_date' => $request->issue_date,
                'receive_date' => $request->receive_date,
                'notes' => $request->notes,
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.receiving.show', $receiving)
                ->with('success', 'Inventory Receiving berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function receivingDestroy(InventoryReceiving $receiving)
    {
        try {
            $receiving->delete();

            return redirect()->route('warehouse.inventory.receiving.index')
                ->with('success', 'Inventory Receiving berhasil dihapus.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    // Inventory Request
    public function requestIndex(Request $request)
    {
        $query = InventoryRequest::with(['warehouse', 'requestedBy', 'approvedBy', 'issuedBy', 'receivedBy', 'createdBy', 'updatedBy']);

        // Filter by branch
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        // Filter by date
        if ($request->filled('start_date')) {
            $query->whereDate('needed_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('needed_date', '<=', $request->end_date);
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $requests = $query->orderBy('needed_date', 'desc')->paginateStd(25);

        return view('warehouse.inventory.request.index', compact('requests'));
    }

    public function requestCreate()
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.request.create', compact('warehouses', 'users'));
    }

    public function requestStore(Request $request)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'needed_date' => 'required|date',
            'requested_by' => 'required|exists:users,id',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $inventoryRequest = InventoryRequest::create([
                'request_no' => 'IR-'.date('Ymd').'-'.str_pad(InventoryRequest::count() + 1, 4, '0', STR_PAD_LEFT),
                'branch_id' => $request->branch_id,
                'needed_date' => $request->needed_date,
                'requested_by' => $request->requested_by,
                'status' => 'pending',
                'notes' => $request->notes,
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.request.show', $inventoryRequest)
                ->with('success', 'Inventory Request berhasil dibuat.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function requestShow(InventoryRequest $inventoryRequest)
    {
        $inventoryRequest->load(['warehouse', 'requestedBy', 'approvedBy', 'issuedBy', 'receivedBy']);

        return view('warehouse.inventory.request.show', compact('inventoryRequest'));
    }

    public function requestEdit(InventoryRequest $inventoryRequest)
    {
        $warehouses = Warehouse::where('status', 'active')->get();
        $users = User::where('status', 'active')->get();

        return view('warehouse.inventory.request.edit', compact('inventoryRequest', 'warehouses', 'users'));
    }

    public function requestUpdate(Request $request, InventoryRequest $inventoryRequest)
    {
        $request->validate([
            'branch_id' => 'required|exists:warehouses,id',
            'needed_date' => 'required|date',
            'requested_by' => 'required|exists:users,id',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $inventoryRequest->update([
                'branch_id' => $request->branch_id,
                'needed_date' => $request->needed_date,
                'requested_by' => $request->requested_by,
                'notes' => $request->notes,
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory.request.show', $inventoryRequest)
                ->with('success', 'Inventory Request berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollback();

            return back()->withInput()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function requestDestroy(InventoryRequest $inventoryRequest)
    {
        try {
            $inventoryRequest->delete();

            return redirect()->route('warehouse.inventory.request.index')
                ->with('success', 'Inventory Request berhasil dihapus.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function requestApprove(Request $request, InventoryRequest $inventoryRequest)
    {
        $request->validate([
            'approved_by' => 'required|exists:users,id',
        ]);

        try {
            $inventoryRequest->update([
                'status' => 'approved',
                'approved_by' => $request->approved_by,
                'approved_at' => now(),
            ]);

            return back()->with('success', 'Inventory Request berhasil disetujui.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function requestIssue(Request $request, InventoryRequest $inventoryRequest)
    {
        $request->validate([
            'issued_by' => 'required|exists:users,id',
        ]);

        try {
            $inventoryRequest->update([
                'status' => 'issued',
                'issued_by' => $request->issued_by,
                'issued_at' => now(),
            ]);

            return back()->with('success', 'Inventory Request berhasil dikeluarkan.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    public function requestReceive(Request $request, InventoryRequest $inventoryRequest)
    {
        $request->validate([
            'received_by' => 'required|exists:users,id',
        ]);

        try {
            $inventoryRequest->update([
                'status' => 'received',
                'received_by' => $request->received_by,
                'received_at' => now(),
            ]);

            return back()->with('success', 'Inventory Request berhasil diterima.');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan: '.$e->getMessage());
        }
    }

    // ==================== INVENTORY TRANSFER METHODS ====================

    // Get warehouses for dropdown
    public function getWarehouses()
    {
        $warehouses = Warehouse::active()
            ->select('id', 'name', 'warehouse_code', 'is_center')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $warehouses,
        ]);
    }

    // Get warehouses filtered by transfer rules
    public function getTransferWarehouses($fromWarehouseId = null)
    {
        $warehouses = Warehouse::active()
            ->select('id', 'name', 'warehouse_code', 'branch_id', 'is_center')
            ->orderBy('name')
            ->get();

        // If from warehouse is specified, filter by transfer rules
        if ($fromWarehouseId) {
            $fromWarehouse = Warehouse::find($fromWarehouseId);
            if ($fromWarehouse) {
                $warehouses = $warehouses->filter(function ($warehouse) use ($fromWarehouse) {
                    if ((int) $fromWarehouse->id === (int) $warehouse->id && $fromWarehouse->isBranch()) {
                        return false;
                    }

                    return $fromWarehouse->canTransferTo($warehouse);
                });

                // Let the form tell the user up front which destinations skip
                // central approval (same branch) and which need it.
                $warehouses->each(function ($warehouse) use ($fromWarehouse) {
                    $warehouse->setAttribute('same_branch', $fromWarehouse->isSameBranchAs($warehouse));
                    $warehouse->setAttribute('needs_central_approval', $fromWarehouse->transferNeedsCentralApproval($warehouse));
                });
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $warehouses->values(),
        ]);
    }

    // Get users for dropdown
    public function getUsers()
    {
        $users = User::active()
            ->select('id', 'name', 'email')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $users,
        ]);
    }

    // Get products with stock for a specific warehouse
    public function getProductsWithStock($warehouseId)
    {
        try {
            // Check if warehouse exists
            $warehouse = Warehouse::find($warehouseId);
            if (! $warehouse) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Warehouse not found',
                ], 404);
            }

            $products = WarehouseProduct::with(['masterProduct.productCategory', 'masterProduct.productType'])
                ->where('warehouse_id', $warehouseId)
                ->where('quantity', '>', 0) // Only products with stock
                ->select('id', 'warehouse_id', 'master_product_id', 'quantity')
                ->orderBy('quantity', 'desc')
                ->get();

            // Tim 2 Des 2026: produk ber-SN wajib pilih SN; kirim daftar SN di gudang ini
            // (Ready, plus Broken untuk retur ke pusat - server yang memutuskan per tujuan).
            $serialsByProduct = SerialNumber::where('warehouse_id', $warehouseId)
                ->whereIn('master_product_id', $products->pluck('master_product_id'))
                ->whereIn('status', ['ready', 'broken', 'damaged'])
                ->orderBy('serial_number')
                ->get(['master_product_id', 'serial_number', 'status'])
                ->groupBy('master_product_id');

            $products = $products->filter(fn ($row) => $row->masterProduct !== null)->map(function ($row) use ($serialsByProduct) {
                $requiresSerial = $row->masterProduct->requiresSerialNumber();

                return [
                    'id' => $row->id,
                    'warehouse_id' => $row->warehouse_id,
                    'master_product_id' => $row->master_product_id,
                    'quantity' => $row->quantity,
                    'master_product' => [
                        'id' => $row->masterProduct->id,
                        'name' => $row->masterProduct->name,
                        'sku' => $row->masterProduct->sku,
                    ],
                    'requires_serial_number' => $requiresSerial,
                    'available_serial_numbers' => $requiresSerial
                        ? ($serialsByProduct[$row->master_product_id] ?? collect())->map(fn ($sn) => [
                            'serial_number' => $sn->serial_number,
                            'status' => $sn->status,
                        ])->values()
                        : [],
                ];
            })->values();

            return response()->json([
                'status' => 'success',
                'data' => $products,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error getting products with stock:', [
                'warehouse_id' => $warehouseId,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get products: '.$e->getMessage(),
            ], 500);
        }
    }

    // Get single inventory transfer with relationships
    public function getTransfer($id)
    {
        try {
            $transfer = InventoryTransfer::with([
                'fromWarehouse:id,name,warehouse_code',
                'toWarehouse:id,name,warehouse_code',
                'creator:id,name,email',
                'centralApprover:id,name,email',
                'approvalSubmitter:id,name,email',
                'centralRejector:id,name,email',
                'transferItems.product:id,name,sku',
            ])->findOrFail($id);

            // Format transfer_date for the HTML date input as a plain array value.
            // Assigning a 'Y-m-d' string directly on the model gets re-cast back to a
            // Carbon date (transfer_date is cast as 'date') and re-serializes as a
            // UTC ISO timestamp, shifting the displayed date back a day in timezones
            // ahead of UTC (e.g. WIB). Overwriting after toArray() avoids the re-cast.
            $data = $transfer->toArray();
            $data['transfer_date'] = $transfer->transfer_date ? $transfer->transfer_date->format('Y-m-d') : null;

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transfer not found',
            ], 404);
        }
    }

    // Inventory Transfer full-page detail (mirrors inventory-requests/show.blade.php layout)
    public function showTransfer($id)
    {
        $transfer = InventoryTransfer::with([
            'fromWarehouse',
            'toWarehouse',
            'creator',
            'updatedBy',
            'submissionLetterUploader',
            'deliveryNoteUploader',
            'sourceMaterialReturn',
            'centralApprover',
            'approvalSubmitter',
            'centralRejector',
            'approvalHistories.actor',
            'transferItems.product',
        ])->findOrFail($id);

        // SN-tracked items get queued into an auto-created Inventory Receiving when
        // they leave the source warehouse (see queueSerialNumberItemsForTransfer());
        // surface it so the destination warehouse knows where to go verify/finalize.
        $serializedReceiving = InventoryReceiving::where('reference_no', $transfer->transfer_number)->first();

        return view('warehouse.inventory-transfers.show', ['transfer' => $transfer, 'serializedReceiving' => $serializedReceiving]);
    }

    // Store new inventory transfer
    public function storeTransfer(Request $request)
    {
        $request->validate([
            'transfer_date' => 'required|date',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id',
            'status' => 'required|in:draft,transferred,received',
            'is_direct_branch_transfer' => 'nullable|boolean',
            'delivery_order_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'central_approval_notes' => 'nullable|string|max:1000',
            'submission_letter_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'delivery_note_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'notes' => 'nullable|string|max:1000',
            'return_reason' => 'nullable|string|max:1000',
            'return_reason_category' => 'nullable|in:slow_moving,near_expired,customer_need_changed,damaged,other',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:master_products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.serial_numbers' => 'nullable|array',
            'items.*.serial_numbers.*' => 'nullable|string|max:191',
        ]);

        try {
            DB::beginTransaction();

            // Center may transfer to any warehouse. A branch must transfer to center.
            $fromWarehouse = Warehouse::findOrFail($request->from_warehouse_id);
            $toWarehouse = Warehouse::findOrFail($request->to_warehouse_id);

            $isBranchToBranch = $fromWarehouse->isBranch() && $toWarehouse->isBranch();
            // Only cross-branch transfers need central approval; warehouses of
            // the same branch move stock between themselves directly.
            $isDirectBranchTransfer = $fromWarehouse->transferNeedsCentralApproval($toWarehouse);

            if ($isBranchToBranch && (int) $fromWarehouse->id === (int) $toWarehouse->id) {
                DB::rollBack();

                return response()->json(['status' => 'error', 'message' => 'Gudang cabang asal dan tujuan harus berbeda.'], 422);
            }

            // Tim 2 Des 2026: cabang tidak boleh transfer ke cabang lain; hanya ke Gudang Pusat
            // (atau antar gudang dalam cabang yang sama).
            if (! $fromWarehouse->canTransferTo($toWarehouse)) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Transfer dari gudang cabang hanya boleh ke Gudang Pusat (atau gudang lain di cabang yang sama).',
                ], 422);
            }

            $requestedStatus = $isDirectBranchTransfer ? 'draft' : $request->status;

            // Validate stock availability for each item. SN-tracked products (unit
            // diffuser/aroma/refill) additionally need enough 'ready' SN units, not
            // just enough aggregate quantity - the actual SN records get queued into
            // an auto-created Inventory Receiving for the destination warehouse to
            // verify/finalize (see queueSerialNumberItemsForTransfer()), since
            // Inventory Transfer's own stock movement never touches SerialNumber rows.
            foreach ($request->items as $item) {
                $warehouseProduct = WarehouseProduct::where('warehouse_id', $request->from_warehouse_id)
                    ->where('master_product_id', $item['product_id'])
                    ->first();

                if (! $warehouseProduct || $warehouseProduct->quantity < $item['quantity']) {
                    $product = MasterProduct::find($item['product_id']);
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'message' => "Stok tidak mencukupi untuk produk {$product->name}. Stok tersedia: ".($warehouseProduct->quantity ?? 0),
                    ], 422);
                }

            }

            // Tim 2 Des 2026: SN dipilih/scan user (bukan diambil acak saat Transferred).
            $serialSelections = $this->resolveTransferSerialSelections($request->items, $fromWarehouse, $toWarehouse);
            if (is_string($serialSelections)) {
                DB::rollBack();

                return response()->json(['status' => 'error', 'message' => $serialSelections], 422);
            }

            $transfer = InventoryTransfer::create([
                'transfer_date' => $request->transfer_date,
                'from_warehouse_id' => $request->from_warehouse_id,
                'to_warehouse_id' => $request->to_warehouse_id,
                'status' => $requestedStatus,
                'approval_status' => $isDirectBranchTransfer ? 'draft' : 'not_required',
                'is_direct_branch_transfer' => $isDirectBranchTransfer,
                'delivery_order_file' => $request->hasFile('delivery_order_file')
                    ? $request->file('delivery_order_file')->store('inventory-transfers/do', 'public')
                    : null,
                'delivery_order_uploaded_by' => $request->hasFile('delivery_order_file') ? Auth::id() : null,
                'delivery_order_uploaded_at' => $request->hasFile('delivery_order_file') ? now() : null,
                'central_approved_by' => null,
                'central_approved_at' => null,
                'central_approval_notes' => null,
                'submission_letter_file' => $request->hasFile('submission_letter_file')
                    ? $request->file('submission_letter_file')->store('inventory-transfers/submission-letter', 'public')
                    : null,
                'submission_letter_uploaded_by' => $request->hasFile('submission_letter_file') ? Auth::id() : null,
                'submission_letter_uploaded_at' => $request->hasFile('submission_letter_file') ? now() : null,
                'delivery_note_file' => $request->hasFile('delivery_note_file')
                    ? $request->file('delivery_note_file')->store('inventory-transfers/delivery-note', 'public')
                    : null,
                'delivery_note_uploaded_by' => $request->hasFile('delivery_note_file') ? Auth::id() : null,
                'delivery_note_uploaded_at' => $request->hasFile('delivery_note_file') ? now() : null,
                'notes' => $request->notes,
                'return_reason' => $request->return_reason,
                'return_reason_category' => $request->return_reason_category,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            // Create transfer items
            foreach ($request->items as $index => $item) {
                InventoryTransferItem::create([
                    'inventory_transfer_id' => $transfer->id,
                    'master_product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'serial_numbers' => $serialSelections[$index] ?? null,
                    'notes' => $item['notes'] ?? null,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            // A brand-new transfer has no prior state, so treat it as if it started
            // from 'draft' - creating one directly as transferred/received still
            // moves whichever stock that status implies.
            $this->applyStockForTransferStatusChange($transfer, 'draft', $requestedStatus);

            $queuedReceiving = null;
            if ($requestedStatus !== 'draft') {
                $queuedReceiving = $this->queueSerialNumberItemsForTransfer($transfer);
            }

            DB::commit();

            $message = 'Inventory transfer created successfully';
            if ($queuedReceiving) {
                $message .= ". Item ber-Serial Number di-queue ke Inventory Receiving {$queuedReceiving->receiving_number} (menunggu verifikasi & finalize gudang tujuan).";
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => $transfer->load(['fromWarehouse', 'toWarehouse', 'creator', 'transferItems.product']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create transfer: '.$e->getMessage(),
            ], 500);
        }
    }

    // Update inventory transfer
    public function updateTransfer(Request $request, $id)
    {
        $request->validate([
            'transfer_date' => 'required|date',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id',
            'status' => 'required|in:draft,transferred,received',
            'is_direct_branch_transfer' => 'nullable|boolean',
            'delivery_order_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'central_approval_notes' => 'nullable|string|max:1000',
            'submission_letter_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'delivery_note_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'notes' => 'nullable|string|max:1000',
            'return_reason' => 'nullable|string|max:1000',
            'return_reason_category' => 'nullable|in:slow_moving,near_expired,customer_need_changed,damaged,other',
            'items' => 'sometimes|array|min:1',
            'items.*.product_id' => 'required_with:items|exists:master_products,id',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.serial_numbers' => 'nullable|array',
            'items.*.serial_numbers.*' => 'nullable|string|max:191',
        ]);

        try {
            $transfer = InventoryTransfer::findOrFail($id);
            $oldStatus = $transfer->status;

            if ($oldStatus !== 'draft') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Transfer hanya dapat diedit saat status logistik masih Draft.',
                ], 422);
            }

            if ($transfer->requiresCentralApproval() && ! in_array($transfer->approval_status, ['draft', 'rejected'], true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Transfer yang sedang atau sudah di-approve tidak dapat diedit.',
                ], 422);
            }

            DB::beginTransaction();

            $fromWarehouse = Warehouse::findOrFail($request->from_warehouse_id);
            $toWarehouse = Warehouse::findOrFail($request->to_warehouse_id);
            $isBranchToBranch = $fromWarehouse->isBranch() && $toWarehouse->isBranch();
            // Only cross-branch transfers need central approval; warehouses of
            // the same branch move stock between themselves directly.
            $isDirectBranchTransfer = $fromWarehouse->transferNeedsCentralApproval($toWarehouse);

            if ($isBranchToBranch && (int) $fromWarehouse->id === (int) $toWarehouse->id) {
                DB::rollBack();

                return response()->json(['status' => 'error', 'message' => 'Gudang cabang asal dan tujuan harus berbeda.'], 422);
            }

            // Tim 2 Des 2026: cabang tidak boleh transfer ke cabang lain; hanya ke Gudang Pusat
            // (atau antar gudang dalam cabang yang sama).
            if (! $fromWarehouse->canTransferTo($toWarehouse)) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Transfer dari gudang cabang hanya boleh ke Gudang Pusat (atau gudang lain di cabang yang sama).',
                ], 422);
            }

            if ($request->status !== $oldStatus) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Gunakan action Transferred/Received untuk mengubah status logistik.',
                ], 422);
            }

            if ($request->has('items')) {
                foreach ($request->items as $item) {
                    $warehouseProduct = WarehouseProduct::where('warehouse_id', $request->from_warehouse_id)
                        ->where('master_product_id', $item['product_id'])
                        ->first();

                    if (! $warehouseProduct || $warehouseProduct->quantity < $item['quantity']) {
                        $product = MasterProduct::find($item['product_id']);
                        DB::rollBack();

                        return response()->json([
                            'status' => 'error',
                            'message' => 'Stok tidak mencukupi untuk produk '.($product->name ?? "#{$item['product_id']}").'. Stok tersedia: '.($warehouseProduct->quantity ?? 0),
                        ], 422);
                    }

                }

                $serialSelections = $this->resolveTransferSerialSelections($request->items, $fromWarehouse, $toWarehouse, (int) $transfer->id);
                if (is_string($serialSelections)) {
                    DB::rollBack();

                    return response()->json(['status' => 'error', 'message' => $serialSelections], 422);
                }
            }

            $deliveryOrderFile = $transfer->delivery_order_file;
            $deliveryOrderUploadedBy = $transfer->delivery_order_uploaded_by;
            $deliveryOrderUploadedAt = $transfer->delivery_order_uploaded_at;
            if ($request->hasFile('delivery_order_file')) {
                if ($deliveryOrderFile) {
                    Storage::disk('public')->delete($deliveryOrderFile);
                }
                $deliveryOrderFile = $request->file('delivery_order_file')->store('inventory-transfers/do', 'public');
                $deliveryOrderUploadedBy = Auth::id();
                $deliveryOrderUploadedAt = now();
            }

            // Surat pengajuan (branch's submission letter). Kept once uploaded; only
            // replaced (and the old file removed) when a new one is attached.
            $submissionLetterFile = $transfer->submission_letter_file;
            $submissionLetterUploadedBy = $transfer->submission_letter_uploaded_by;
            $submissionLetterUploadedAt = $transfer->submission_letter_uploaded_at;
            if ($request->hasFile('submission_letter_file')) {
                if ($submissionLetterFile) {
                    Storage::disk('public')->delete($submissionLetterFile);
                }
                $submissionLetterFile = $request->file('submission_letter_file')->store('inventory-transfers/submission-letter', 'public');
                $submissionLetterUploadedBy = Auth::id();
                $submissionLetterUploadedAt = now();
            }

            // Surat jalan (center's dispatch/acknowledgement document for the branch).
            $deliveryNoteFile = $transfer->delivery_note_file;
            $deliveryNoteUploadedBy = $transfer->delivery_note_uploaded_by;
            $deliveryNoteUploadedAt = $transfer->delivery_note_uploaded_at;
            if ($request->hasFile('delivery_note_file')) {
                if ($deliveryNoteFile) {
                    Storage::disk('public')->delete($deliveryNoteFile);
                }
                $deliveryNoteFile = $request->file('delivery_note_file')->store('inventory-transfers/delivery-note', 'public');
                $deliveryNoteUploadedBy = Auth::id();
                $deliveryNoteUploadedAt = now();
            }

            // Goods leave the source warehouse once a transfer is marked Transferred;
            // storeTransfer applies this at creation for non-draft transfers, drafts
            // created earlier (e.g. auto-created from a branch material return) commit
            // it here. Destination stock is only credited once marked Received - being
            // merely "Transferred" means the goods are still in transit. Validate
            // source stock before the source-deducting transition, mirroring storeTransfer.
            $shouldDeductSource = $oldStatus === 'draft' && in_array($request->status, ['transferred', 'received'], true);

            if ($shouldDeductSource) {
                $transfer->load(['transferItems.product.productCategory', 'transferItems.product.productType']);

                foreach ($transfer->transferItems as $item) {
                    $warehouseProduct = WarehouseProduct::where('warehouse_id', $request->from_warehouse_id)
                        ->where('master_product_id', $item->master_product_id)
                        ->first();

                    if (! $warehouseProduct || $warehouseProduct->quantity < $item->quantity) {
                        $product = MasterProduct::find($item->master_product_id);
                        DB::rollBack();

                        return response()->json([
                            'status' => 'error',
                            'message' => 'Stok tidak mencukupi untuk produk '.($product->name ?? "#{$item->master_product_id}").'. Stok tersedia: '.($warehouseProduct->quantity ?? 0),
                        ], 422);
                    }

                    // SN-tracked products additionally need enough 'ready' SN units at
                    // the source (see queueSerialNumberItemsForTransfer() for where
                    // they actually get moved - not by this quantity check).
                    if ($item->product && $item->product->requiresSerialNumber()) {
                        $availableSnCount = SerialNumber::where('warehouse_id', $request->from_warehouse_id)
                            ->where('master_product_id', $item->master_product_id)
                            ->where('status', 'ready')
                            ->count();

                        if ($availableSnCount < $item->quantity) {
                            DB::rollBack();

                            return response()->json([
                                'status' => 'error',
                                'message' => "Serial Number tersedia untuk produk {$item->product->name} tidak mencukupi. Tersedia: {$availableSnCount}, dibutuhkan: {$item->quantity}.",
                            ], 422);
                        }
                    }
                }
            }

            $transfer->update([
                'transfer_date' => $request->transfer_date,
                'from_warehouse_id' => $request->from_warehouse_id,
                'to_warehouse_id' => $request->to_warehouse_id,
                'status' => $request->status,
                'is_direct_branch_transfer' => $isDirectBranchTransfer,
                'approval_status' => $isDirectBranchTransfer ? 'draft' : 'not_required',
                'delivery_order_file' => $deliveryOrderFile,
                'delivery_order_uploaded_by' => $deliveryOrderUploadedBy,
                'delivery_order_uploaded_at' => $deliveryOrderUploadedAt,
                'central_approved_by' => null,
                'central_approved_at' => null,
                'central_approval_notes' => null,
                'submitted_for_approval_by' => null,
                'submitted_for_approval_at' => null,
                'central_rejected_by' => null,
                'central_rejected_at' => null,
                'central_rejection_reason' => null,
                'submission_letter_file' => $submissionLetterFile,
                'submission_letter_uploaded_by' => $submissionLetterUploadedBy,
                'submission_letter_uploaded_at' => $submissionLetterUploadedAt,
                'delivery_note_file' => $deliveryNoteFile,
                'delivery_note_uploaded_by' => $deliveryNoteUploadedBy,
                'delivery_note_uploaded_at' => $deliveryNoteUploadedAt,
                'notes' => $request->notes,
                'return_reason' => $request->return_reason,
                'return_reason_category' => $request->return_reason_category,
                'updated_by' => Auth::id(),
            ]);

            if ($request->has('items')) {
                $transfer->transferItems()->delete();
                foreach ($request->items as $index => $item) {
                    InventoryTransferItem::create([
                        'inventory_transfer_id' => $transfer->id,
                        'master_product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        'serial_numbers' => $serialSelections[$index] ?? null,
                        'notes' => $item['notes'] ?? null,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                }
            }

            $this->applyStockForTransferStatusChange(
                $transfer->load(['transferItems', 'fromWarehouse', 'toWarehouse']),
                $oldStatus,
                $request->status
            );

            $queuedReceiving = null;
            if ($shouldDeductSource) {
                $queuedReceiving = $this->queueSerialNumberItemsForTransfer($transfer);
            }

            DB::commit();

            $message = 'Inventory transfer updated successfully';
            if ($queuedReceiving) {
                $message .= ". Item ber-Serial Number di-queue ke Inventory Receiving {$queuedReceiving->receiving_number} (menunggu verifikasi & finalize gudang tujuan).";
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => $transfer->load(['fromWarehouse', 'toWarehouse', 'creator']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update transfer: '.$e->getMessage(),
            ], 500);
        }
    }

    public function submitTransferForApproval(InventoryTransfer $inventoryTransfer)
    {
        if (! $inventoryTransfer->requiresCentralApproval()) {
            return response()->json(['status' => 'error', 'message' => 'Transfer ini tidak memerlukan approval pusat.'], 422);
        }

        if ($inventoryTransfer->status !== 'draft' || ! in_array($inventoryTransfer->approval_status, ['draft', 'rejected'], true)) {
            return response()->json(['status' => 'error', 'message' => 'Hanya draft atau transfer yang ditolak yang dapat diajukan.'], 422);
        }

        if (! $inventoryTransfer->submission_letter_file) {
            return response()->json(['status' => 'error', 'message' => 'Surat Pengajuan wajib diupload sebelum submit approval.'], 422);
        }

        DB::transaction(function () use ($inventoryTransfer) {
            $lockedTransfer = InventoryTransfer::whereKey($inventoryTransfer->id)->lockForUpdate()->firstOrFail();
            if ($lockedTransfer->status !== 'draft' || ! in_array($lockedTransfer->approval_status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages(['approval_status' => 'Status approval berubah. Muat ulang halaman sebelum submit.']);
            }

            $lockedTransfer->update([
                'approval_status' => 'pending',
                'submitted_for_approval_by' => Auth::id(),
                'submitted_for_approval_at' => now(),
                'central_rejected_by' => null,
                'central_rejected_at' => null,
                'central_rejection_reason' => null,
                'updated_by' => Auth::id(),
            ]);
            $this->recordTransferApprovalAction($lockedTransfer, 'submitted');
        });

        return response()->json(['status' => 'success', 'message' => 'Transfer berhasil diajukan ke pusat untuk approval.']);
    }

    public function approveTransfer(Request $request, InventoryTransfer $inventoryTransfer)
    {
        $request->validate(['notes' => 'nullable|string|max:1000']);

        if (! $inventoryTransfer->requiresCentralApproval() || $inventoryTransfer->approval_status !== 'pending') {
            return response()->json(['status' => 'error', 'message' => 'Transfer tidak sedang menunggu approval pusat.'], 422);
        }

        if ((int) $inventoryTransfer->created_by === (int) Auth::id()) {
            return response()->json(['status' => 'error', 'message' => 'Pembuat transfer tidak boleh meng-approve transfernya sendiri.'], 403);
        }

        DB::transaction(function () use ($inventoryTransfer, $request) {
            $lockedTransfer = InventoryTransfer::whereKey($inventoryTransfer->id)->lockForUpdate()->firstOrFail();
            if ($lockedTransfer->approval_status !== 'pending') {
                throw ValidationException::withMessages(['approval_status' => 'Transfer sudah diproses oleh user lain.']);
            }

            $lockedTransfer->update([
                'approval_status' => 'approved',
                'central_approved_by' => Auth::id(),
                'central_approved_at' => now(),
                'central_approval_notes' => $request->notes,
                'central_rejected_by' => null,
                'central_rejected_at' => null,
                'central_rejection_reason' => null,
                'updated_by' => Auth::id(),
            ]);
            $this->recordTransferApprovalAction($lockedTransfer, 'approved', $request->notes);
        });

        return response()->json(['status' => 'success', 'message' => 'Transfer antar cabang disetujui.']);
    }

    public function rejectTransfer(Request $request, InventoryTransfer $inventoryTransfer)
    {
        $validated = $request->validate(['reason' => 'required|string|max:1000']);

        if (! $inventoryTransfer->requiresCentralApproval() || $inventoryTransfer->approval_status !== 'pending') {
            return response()->json(['status' => 'error', 'message' => 'Transfer tidak sedang menunggu approval pusat.'], 422);
        }

        DB::transaction(function () use ($inventoryTransfer, $validated) {
            $lockedTransfer = InventoryTransfer::whereKey($inventoryTransfer->id)->lockForUpdate()->firstOrFail();
            if ($lockedTransfer->approval_status !== 'pending') {
                throw ValidationException::withMessages(['approval_status' => 'Transfer sudah diproses oleh user lain.']);
            }

            $lockedTransfer->update([
                'approval_status' => 'rejected',
                'central_approved_by' => null,
                'central_approved_at' => null,
                'central_approval_notes' => null,
                'central_rejected_by' => Auth::id(),
                'central_rejected_at' => now(),
                'central_rejection_reason' => $validated['reason'],
                'updated_by' => Auth::id(),
            ]);
            $this->recordTransferApprovalAction($lockedTransfer, 'rejected', $validated['reason']);
        });

        return response()->json(['status' => 'success', 'message' => 'Transfer ditolak dan dapat diperbaiki oleh cabang asal.']);
    }

    public function markTransferAsTransferred(InventoryTransfer $inventoryTransfer)
    {
        if (! $inventoryTransfer->userCanMarkTransferredFromSource(Auth::user())) {
            return response()->json(['status' => 'error', 'message' => 'Hanya user cabang asal atau pusat yang dapat menandai transfer sebagai Transferred.'], 403);
        }

        if ($inventoryTransfer->status !== 'draft') {
            return response()->json(['status' => 'error', 'message' => 'Hanya transfer Draft yang dapat ditandai Transferred.'], 422);
        }

        if ($inventoryTransfer->requiresCentralApproval() && $inventoryTransfer->approval_status !== 'approved') {
            return response()->json(['status' => 'error', 'message' => 'Transfer antar cabang harus disetujui pusat sebelum barang dikirim.'], 422);
        }

        if ($inventoryTransfer->requiresCentralApproval() && ! $inventoryTransfer->delivery_order_file && ! $inventoryTransfer->delivery_note_file) {
            return response()->json(['status' => 'error', 'message' => 'DO atau Surat Jalan wajib diupload sebelum barang dikirim.'], 422);
        }

        if ($stockError = $this->getTransferStockValidationError($inventoryTransfer)) {
            return response()->json(['status' => 'error', 'message' => $stockError], 422);
        }

        $queuedReceiving = DB::transaction(function () use ($inventoryTransfer) {
            $lockedTransfer = InventoryTransfer::whereKey($inventoryTransfer->id)->lockForUpdate()->firstOrFail();
            if ($lockedTransfer->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Transfer sudah diproses oleh user lain.']);
            }

            $lockedTransfer->update(['status' => 'transferred', 'updated_by' => Auth::id()]);
            $this->applyStockForTransferStatusChange($lockedTransfer->fresh('transferItems'), 'draft', 'transferred');
            $queuedReceiving = $this->queueSerialNumberItemsForTransfer($lockedTransfer->fresh('transferItems.product'));
            $this->recordTransferApprovalAction($lockedTransfer, 'transferred');

            return $queuedReceiving;
        });

        $message = 'Transfer ditandai Transferred. Stok gudang asal sudah dikurangi.';
        if ($queuedReceiving) {
            $message .= " Item ber-Serial Number di-queue ke Inventory Receiving {$queuedReceiving->receiving_number}.";
        }

        return response()->json(['status' => 'success', 'message' => $message]);
    }

    public function markTransferAsReceived(InventoryTransfer $inventoryTransfer)
    {
        if (! $inventoryTransfer->userCanMarkReceivedAtDestination(Auth::user())) {
            return response()->json(['status' => 'error', 'message' => 'Hanya user cabang tujuan atau pusat yang dapat menandai transfer sebagai Received.'], 403);
        }

        if ($inventoryTransfer->status !== 'transferred') {
            return response()->json(['status' => 'error', 'message' => 'Hanya transfer Transferred yang dapat diterima.'], 422);
        }

        DB::transaction(function () use ($inventoryTransfer) {
            $lockedTransfer = InventoryTransfer::whereKey($inventoryTransfer->id)->lockForUpdate()->firstOrFail();
            if ($lockedTransfer->status !== 'transferred') {
                throw ValidationException::withMessages(['status' => 'Transfer sudah diproses oleh user lain.']);
            }

            $lockedTransfer->update(['status' => 'received', 'updated_by' => Auth::id()]);
            $this->applyStockForTransferStatusChange($lockedTransfer->fresh('transferItems'), 'transferred', 'received');
            $this->recordTransferApprovalAction($lockedTransfer, 'received');
        });

        return response()->json(['status' => 'success', 'message' => 'Transfer diterima. Stok gudang tujuan sudah diperbarui.']);
    }

    public function updateTransferDocuments(Request $request, InventoryTransfer $inventoryTransfer)
    {
        $request->validate([
            'submission_letter_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'delivery_note_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
            'delivery_order_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
        ]);

        $hasTransferDocumentFile = collect([
            'submission_letter_file',
            'delivery_note_file',
            'delivery_order_file',
        ])->contains(fn ($field) => $request->hasFile($field));

        if (! $hasTransferDocumentFile) {
            return response()->json(['status' => 'error', 'message' => 'Pilih minimal satu dokumen untuk diupload.'], 422);
        }

        $updates = ['updated_by' => Auth::id()];
        foreach ([
            'submission_letter_file' => ['inventory-transfers/submission-letter', 'submission_letter_uploaded_by', 'submission_letter_uploaded_at'],
            'delivery_note_file' => ['inventory-transfers/delivery-note', 'delivery_note_uploaded_by', 'delivery_note_uploaded_at'],
            'delivery_order_file' => ['inventory-transfers/do', 'delivery_order_uploaded_by', 'delivery_order_uploaded_at'],
        ] as $field => [$directory, $userField, $timeField]) {
            if (! $request->hasFile($field)) {
                continue;
            }

            if ($inventoryTransfer->{$field}) {
                Storage::disk('public')->delete($inventoryTransfer->{$field});
            }

            $updates[$field] = $request->file($field)->store($directory, 'public');
            if ($userField) {
                $updates[$userField] = Auth::id();
                $updates[$timeField] = now();
            }
        }

        $inventoryTransfer->update($updates);

        return response()->json(['status' => 'success', 'message' => 'Dokumen transfer berhasil diperbarui.']);
    }

    private function recordTransferApprovalAction(InventoryTransfer $transfer, string $action, ?string $notes = null): void
    {
        $transfer->loadMissing('transferItems');

        InventoryTransferApprovalHistory::create([
            'inventory_transfer_id' => $transfer->id,
            'action' => $action,
            'actor_id' => Auth::id(),
            'notes' => $notes,
            'snapshot' => [
                'from_warehouse_id' => $transfer->from_warehouse_id,
                'to_warehouse_id' => $transfer->to_warehouse_id,
                'status' => $transfer->status,
                'approval_status' => $transfer->approval_status,
                'items' => $transfer->transferItems->map(fn ($item) => [
                    'master_product_id' => $item->master_product_id,
                    'quantity' => $item->quantity,
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * SN status that may leave the source warehouse. A broken unit only goes to a center
     * warehouse (retur barang rusak, tim 2 Des 2026), never to another branch.
     */
    private function transferableSerialStatuses(Warehouse $toWarehouse): array
    {
        return $toWarehouse->isCenter() ? ['ready', 'broken', 'damaged'] : ['ready'];
    }

    /**
     * Tim 2 Des 2026: SN untuk produk ber-SN dipilih/scan user saat membuat transfer.
     *
     * @return array<int|string, array<int, string>|null>|string  SN per item index, or an error message
     */
    private function resolveTransferSerialSelections(array $items, Warehouse $fromWarehouse, Warehouse $toWarehouse, ?int $ignoreTransferId = null): array|string
    {
        $selections = [];

        foreach ($items as $index => $item) {
            $product = MasterProduct::with(['productCategory', 'productType'])->find($item['product_id'] ?? null);
            if (! $product || ! $product->requiresSerialNumber()) {
                $selections[$index] = null;

                continue;
            }

            // SN case-sensitive: hanya di-trim.
            $codes = collect($item['serial_numbers'] ?? [])
                ->map(fn ($code) => trim((string) $code))
                ->filter(fn ($code) => $code !== '')
                ->values()
                ->all();
            $quantity = (int) ($item['quantity'] ?? 0);

            if (count($codes) !== $quantity) {
                return "Produk {$product->name} memakai Serial Number: scan/isi {$quantity} SN sesuai qty (baru ".count($codes).' SN).';
            }

            if ($error = $this->transferSerialAvailabilityError($product, $codes, $fromWarehouse, $toWarehouse, $ignoreTransferId)) {
                return $error;
            }

            $selections[$index] = $codes;
        }

        return $selections;
    }

    private function transferSerialAvailabilityError(MasterProduct $product, array $codes, Warehouse $fromWarehouse, Warehouse $toWarehouse, ?int $ignoreTransferId = null): ?string
    {
        $needed = collect($codes)->map(fn ($code) => (string) $code)->countBy();

        $available = SerialNumber::where('warehouse_id', $fromWarehouse->id)
            ->where('master_product_id', $product->id)
            ->whereIn('serial_number', $needed->keys()->map(fn ($code) => (string) $code)->all())
            ->whereIn('status', $this->transferableSerialStatuses($toWarehouse))
            ->pluck('serial_number')
            ->countBy();

        $reserved = InventoryTransferItem::where('master_product_id', $product->id)
            ->whereNotNull('serial_numbers')
            ->whereHas('inventoryTransfer', function ($query) use ($fromWarehouse, $ignoreTransferId) {
                $query->where('status', 'draft')->where('from_warehouse_id', $fromWarehouse->id);
                if ($ignoreTransferId) {
                    $query->where('id', '!=', $ignoreTransferId);
                }
            })
            ->get()
            ->flatMap(fn ($item) => $item->serial_numbers ?? [])
            ->countBy();

        foreach ($needed as $code => $count) {
            $inWarehouse = (int) ($available[$code] ?? 0);
            if ($inWarehouse < $count) {
                return "SN {$code} ({$product->name}) tidak ada di {$fromWarehouse->name} atau statusnya tidak bisa ditransfer.";
            }
            if ($inWarehouse - (int) ($reserved[$code] ?? 0) < $count) {
                return "SN {$code} ({$product->name}) sudah dipakai di transfer lain yang masih Draft.";
            }
        }

        return null;
    }

    private function getTransferStockValidationError(InventoryTransfer $transfer): ?string
    {
        $transfer->loadMissing('transferItems.product.productCategory', 'transferItems.product.productType');

        foreach ($transfer->transferItems as $item) {
            $stock = WarehouseProduct::where('warehouse_id', $transfer->from_warehouse_id)
                ->where('master_product_id', $item->master_product_id)
                ->value('quantity') ?? 0;

            if ((float) $stock < (float) $item->quantity) {
                return "Stok {$item->product?->name} tidak mencukupi. Tersedia: {$stock}, dibutuhkan: {$item->quantity}.";
            }

            if ($item->product?->requiresSerialNumber() && ! empty($item->serial_numbers)) {
                $transfer->loadMissing(['fromWarehouse', 'toWarehouse']);
                $error = $this->transferSerialAvailabilityError(
                    $item->product, $item->serial_numbers, $transfer->fromWarehouse, $transfer->toWarehouse, (int) $transfer->id
                );
                if ($error) {
                    return $error;
                }

                continue;
            }

            // Transfer lama/otomatis tanpa SN pilihan: cukup hitung SN ready.
            if ($item->product?->requiresSerialNumber()) {
                $serialCount = SerialNumber::where('warehouse_id', $transfer->from_warehouse_id)
                    ->where('master_product_id', $item->master_product_id)
                    ->where('status', 'ready')
                    ->count();

                if ($serialCount < $item->quantity) {
                    return "Serial Number {$item->product->name} tidak mencukupi. Tersedia: {$serialCount}, dibutuhkan: {$item->quantity}.";
                }
            }
        }

        return null;
    }

    // Delete inventory transfer (soft delete)
    public function deleteTransfer($id)
    {
        try {
            $transfer = InventoryTransfer::findOrFail($id);
            if ($transfer->status !== 'draft' || ! in_array($transfer->approval_status, ['not_required', 'draft', 'rejected'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya transfer draft yang belum diajukan atau sudah ditolak yang dapat disembunyikan.',
                ], 422);
            }
            $transfer->delete();

            return response()->json([
                'success' => true,
                'message' => 'Inventory transfer hidden successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to hide transfer: '.$e->getMessage(),
            ], 500);
        }
    }

    // Bulk delete inventory transfers (soft delete)
    public function bulkDeleteTransfers(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:inventory_transfers,id',
        ]);

        // Debug: Log the received IDs
        \Log::info('Bulk delete request - IDs received:', $request->ids);

        try {
            DB::beginTransaction();

            $eligibleQuery = InventoryTransfer::whereIn('id', $request->ids)
                ->where('status', 'draft')
                ->whereIn('approval_status', ['not_required', 'draft', 'rejected']);
            $eligibleCount = (clone $eligibleQuery)->count();

            if ($eligibleCount !== count($request->ids)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Pilihan berisi transfer yang sedang diproses atau sudah bergerak. Hanya draft yang dapat disembunyikan.',
                ], 422);
            }

            $deletedCount = $eligibleQuery->delete();

            DB::commit();

            \Log::info('Bulk delete completed - Count:', ['deleted_count' => $deletedCount]);

            return response()->json([
                'success' => true,
                'count' => $deletedCount,
                'message' => "Successfully hidden {$deletedCount} inventory transfer(s)",
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Bulk delete failed:', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to hide transfers: '.$e->getMessage(),
            ], 500);
        }
    }

    // Inventory Transfer's own stock movement (deductSourceStockForTransfer /
    // creditDestinationStockForTransfer) only ever touches the WarehouseProduct
    // quantity aggregate - it has no concept of which physical units move, so it
    // can't safely update SerialNumber rows itself. Instead, once a transfer's
    // SN-tracked items leave the source (see the $shouldDeductSource call site),
    // this auto-creates an Inventory Receiving at the destination warehouse and
    // queues the specific SN units into it - mirroring exactly how a branch
    // material return with SN items gets queued (queueSerialNumberReturnItem() in
    // JobScheduleController). The destination warehouse then verifies/finalizes
    // that Receiving through the existing, already-correct SN flow
    // (InventoryReceivingController::finalize() ->
    // releaseReceivedSerialNumbersToWarehouse()), which is what actually moves
    // SerialNumber.warehouse_id and credits WarehouseProduct there - Inventory
    // Transfer's own "Received" status does NOT credit destination stock for
    // these items (see creditDestinationStockForTransfer()'s SN skip).
    //
    // SN units are auto-picked FIFO (oldest 'ready' unit first) at the source
    // warehouse - no manual per-unit selection UI.
    //
    // Returns the created InventoryReceiving, or null if the transfer has no
    // SN-tracked items.
    private function queueSerialNumberItemsForTransfer(InventoryTransfer $transfer)
    {
        $transfer->loadMissing(['transferItems.product.productCategory', 'transferItems.product.productType', 'toWarehouse']);

        $serializedItems = $transfer->transferItems->filter(
            fn ($item) => $item->product && $item->product->requiresSerialNumber()
        );

        if ($serializedItems->isEmpty()) {
            return null;
        }

        $toWarehouse = $transfer->toWarehouse;

        $inventoryReceiving = InventoryReceiving::create([
            'receiving_number' => app(\App\Services\DocumentNumberService::class)->generate(
                'inventory_receiving',
                $toWarehouse->branch_id ? Branch::find($toWarehouse->branch_id)?->code : null
            ),
            'reference_no' => $transfer->transfer_number,
            'branch_id' => $toWarehouse->branch_id,
            // NOT received_from/received_by_old here: this record is auto-created when
            // the SENDER marks the transfer Transferred, so Auth::id() at this point is
            // the sender, not whoever will actually receive it at the destination. Leave
            // both null; finalize() below stamps them with whoever finalizes, and the
            // "pending" edit modal lets someone pick a different receiver before that.
            'schedule_date' => now()->toDateString(),
            'status' => 'pending',
            'notes' => "Auto dari Inventory Transfer {$transfer->transfer_number} (item ber-Serial Number, menunggu verifikasi & finalize gudang tujuan).",
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        foreach ($serializedItems as $item) {
            $receivingItem = InventoryReceivingItem::create([
                'inventory_receiving_id' => $inventoryReceiving->id,
                'master_product_id' => $item->master_product_id,
                'quantity' => $item->quantity,
                'quantity_received' => 0,
                'notes' => "Transfer item #{$item->id} dari {$transfer->transfer_number}",
            ]);

            if (! empty($item->serial_numbers)) {
                // Tim 2 Des 2026: kirim persis SN yang dipilih user. Kode batch bisa muncul
                // lebih dari sekali (satu baris per unit fisik), jadi ambil sebanyak itu.
                $pickedSerialNumbers = collect();
                foreach (collect($item->serial_numbers)->countBy() as $code => $count) {
                    $pickedSerialNumbers = $pickedSerialNumbers->concat(
                        SerialNumber::where('warehouse_id', $transfer->from_warehouse_id)
                            ->where('master_product_id', $item->master_product_id)
                            ->where('serial_number', (string) $code)
                            ->whereIn('status', $this->transferableSerialStatuses($toWarehouse))
                            ->orderBy('created_at')
                            ->limit((int) $count)
                            ->get()
                    );
                }
            } else {
                $pickedSerialNumbers = SerialNumber::where('warehouse_id', $transfer->from_warehouse_id)
                    ->where('master_product_id', $item->master_product_id)
                    ->where('status', 'ready')
                    ->orderBy('created_at')
                    ->limit((int) $item->quantity)
                    ->get();
            }

            foreach ($pickedSerialNumbers as $serialNumber) {
                $serialNumber->update([
                    'inventory_receiving_id' => $inventoryReceiving->id,
                    'warehouse_id' => $toWarehouse->id,
                    'status' => 'pending',
                    'updated_by' => Auth::id(),
                ]);
            }

            // Tim 2 Des 2026 (PSTEST-IRC/26-12/0002): SN sudah ikut terpasang ke receiving ini,
            // jadi Qty Received = jumlah SN yang terpasang, sama seperti saat SN di-scan manual
            // (syncReceivedQuantitiesForProduct). Sebelumnya 0 sampai Finalize sehingga layar
            // menampilkan "SN 2/2, Qty Received 0".
            $receivingItem->update([
                'quantity_received' => min((float) $item->quantity, (float) $pickedSerialNumbers->count()),
            ]);
        }

        return $inventoryReceiving;
    }

    // Applies the stock movement(s) that correspond to a transfer's old -> new
    // status change. Goods leave the source warehouse once a transfer is marked
    // Transferred; they only credit the destination warehouse once marked
    // Received (i.e. physically confirmed arrived) - Transferred alone does not
    // add stock at the destination, since the goods are still in transit.
    // $oldStatus is treated as 'draft' for a brand-new transfer (nothing has
    // moved yet), so creating one directly as transferred/received still moves
    // the stock that status implies.
    private function applyStockForTransferStatusChange($transfer, $oldStatus, $newStatus)
    {
        if ($oldStatus === 'draft' && in_array($newStatus, ['transferred', 'received'], true)) {
            $this->deductSourceStockForTransfer($transfer);
        }

        if (in_array($oldStatus, ['draft', 'transferred'], true) && $newStatus === 'received') {
            $this->creditDestinationStockForTransfer($transfer);
        }
    }

    // Reduce stock from the source warehouse (goods have physically left).
    private function deductSourceStockForTransfer($transfer)
    {
        foreach ($transfer->transferItems as $item) {
            $fromWarehouseProduct = WarehouseProduct::where('warehouse_id', $transfer->from_warehouse_id)
                ->where('master_product_id', $item->master_product_id)
                ->first();

            if ($fromWarehouseProduct) {
                $fromWarehouseProduct->quantity -= $item->quantity;
                $fromWarehouseProduct->save();
            }

            InventoryMovement::create([
                'movement_no' => 'TRF-'.$transfer->transfer_number,
                'movement_type' => 'out',
                'warehouse_id' => $transfer->from_warehouse_id,
                'master_product_id' => $item->master_product_id,
                'quantity' => -$item->quantity,
                'movement_date' => $transfer->transfer_date,
                'reference_no' => $transfer->transfer_number,
                'reference_type' => 'inventory_transfer',
                'notes' => "Transfer keluar ke {$transfer->toWarehouse->name}",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }
    }

    // Add stock to the destination warehouse (goods confirmed received).
    private function creditDestinationStockForTransfer($transfer)
    {
        foreach ($transfer->transferItems as $item) {
            // SN-tracked items don't credit destination stock here - they were
            // queued into an Inventory Receiving (see
            // queueSerialNumberItemsForTransfer()) when the transfer left the
            // source, and only get credited when that Receiving is finalized by
            // the destination warehouse, so the SerialNumber rows move alongside
            // the quantity instead of the two silently going out of sync.
            if ($item->product && $item->product->requiresSerialNumber()) {
                continue;
            }

            $toWarehouseProduct = WarehouseProduct::where('warehouse_id', $transfer->to_warehouse_id)
                ->where('master_product_id', $item->master_product_id)
                ->first();

            if ($toWarehouseProduct) {
                $toWarehouseProduct->quantity += $item->quantity;
                $toWarehouseProduct->save();
            } else {
                // Create new warehouse product if doesn't exist
                $masterProduct = MasterProduct::find($item->master_product_id);
                $fromWarehouseProduct = WarehouseProduct::where('warehouse_id', $transfer->from_warehouse_id)
                    ->where('master_product_id', $item->master_product_id)
                    ->first();
                WarehouseProduct::create([
                    'warehouse_id' => $transfer->to_warehouse_id,
                    'master_product_id' => $item->master_product_id,
                    'quantity' => $item->quantity,
                    'minimum_stock' => $fromWarehouseProduct->minimum_stock ?? $masterProduct->minimum_stock ?? 0,
                    'maximum_stock' => $fromWarehouseProduct->maximum_stock ?? $masterProduct->maximum_stock ?? 0,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            InventoryMovement::create([
                'movement_no' => 'TRF-'.$transfer->transfer_number,
                'movement_type' => 'in',
                'warehouse_id' => $transfer->to_warehouse_id,
                'master_product_id' => $item->master_product_id,
                'quantity' => $item->quantity,
                'movement_date' => $transfer->transfer_date,
                'reference_no' => $transfer->transfer_number,
                'reference_type' => 'inventory_transfer',
                'notes' => "Transfer masuk langsung dari Inventory Transfer {$transfer->transfer_number} ({$transfer->fromWarehouse->name} ke {$transfer->toWarehouse->name}) - item tanpa Serial Number.",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }
    }
}
