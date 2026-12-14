<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\InventoryIssuing;
use App\Models\InventoryMovement;
use App\Models\InventoryRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Models\MasterProduct;
use App\Models\User;
use App\Services\Warehouse\BranchWarehouseResolver;
use App\Services\Warehouse\SerialNumberIssuingLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Http\Traits\AccessControlFilterTrait;

class InventoryIssuingController extends Controller
{
    use AccessControlFilterTrait;

    private function extractRoomNameFromItemNotes(?string $notes): ?string
    {
        if (!$notes) {
            return null;
        }

        if (preg_match('/Room:\s*([^,]+)/i', $notes, $matches)) {
            $roomName = trim($matches[1]);
            return $roomName !== '' ? $roomName : null;
        }

        return null;
    }

    private function resolveWarehouseForBranch(int|string|null $branchId): Warehouse
    {
        return app(BranchWarehouseResolver::class)->resolveActiveForBranch($branchId);
    }

    private function warehouseIssuingBranchScopeIds(User $user): array
    {
        if (
            !$user->branch_id
            || !(
                $user->hasRoleStartingWith('Warehouse')
                || $user->hasRoleStartingWith('Gudang')
                || $user->canAccessMenuItem('warehouse.inventory-issuings')
            )
        ) {
            return [];
        }

        return [(int) $user->branch_id];
    }

    public function index(Request $request)
    {
        $query = InventoryIssuing::with(['inventoryRequest', 'branch', 'warehouse.branch', 'requestedBy', 'issuedBy', 'receivedBy', 'createdBy', 'updatedBy']);
        
        // Access Control Logic
        $user = Auth::user();
        $warehouseIssuingBranchIds = $this->warehouseIssuingBranchScopeIds($user);
        
        // Get user's teams for "Assigned Team" exception
        $userTeamIds = \DB::table('teams')
                ->where('team_head_id', $user->id)
                ->pluck('id')
                ->merge(
                    \DB::table('team_members')
                        ->where('user_id', $user->id)
                        ->pluck('team_id')
                )
                ->unique()
                ->toArray();

        // Apply Access Control with Team Exception
        // 'requested_by' added as marketing field to allow requestors to see the data
        $query = $this->applyAccessControlFilter($query, $user, 'created_by', 'requested_by', 'branch_id', function($q) use ($userTeamIds, $user, $warehouseIssuingBranchIds) {
            // Check if user is assigned valid team
            if (!empty($userTeamIds)) {
                $q->orWhereIn('team_id', $userTeamIds);
            }
            // Also allow if user is the receiver/technician directly (just in case logic expands)
            $q->orWhere('received_by', $user->id);

            if (!empty($warehouseIssuingBranchIds)) {
                $q->orWhereIn('branch_id', $warehouseIssuingBranchIds)
                    ->orWhereHas('warehouse', function($warehouseQuery) use ($warehouseIssuingBranchIds) {
                        $warehouseQuery->whereIn('branch_id', $warehouseIssuingBranchIds);
                    });
            }
        }, 'warehouse_id');

        // DR 14 Des 2026: kolom Building + Customer - dari job schedule lewat MI (reference_no).
        $jobsOfIssuing = 'FROM material_issues mi'
            .' JOIN job_assign_material_issues jami ON jami.material_issue_id = mi.id AND jami.deleted_at IS NULL'
            .' JOIN job_assign_schedules jas ON jas.id = jami.job_assign_schedule_id'
            .' JOIN job_schedules js ON js.id = jas.job_schedule_id';
        $whereIssuing = ' WHERE mi.issue_number = inventory_issuings.reference_no AND mi.deleted_at IS NULL';
        $buildingSql = "(SELECT GROUP_CONCAT(DISTINCT COALESCE(NULLIF(b.name, ''), b.nama_gedung)) {$jobsOfIssuing} JOIN buildings b ON b.id = js.building_id{$whereIssuing})";
        $customerSql = "(SELECT GROUP_CONCAT(DISTINCT c.name) {$jobsOfIssuing} JOIN job_advices ja ON ja.id = js.job_advice_id JOIN customers c ON c.id = ja.customer_id{$whereIssuing})";
        $query->select('inventory_issuings.*')
            ->selectRaw("{$buildingSql} AS building_names")
            ->selectRaw("{$customerSql} AS customer_names");

        // Filter by branch (Top-level filter)
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }
        
        // Filter by date range (Top-level filter)
        if ($request->filled('date_from')) {
            $query->where('issue_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('issue_date', '<=', $request->date_to);
        }

        // Global Column Filters (from layout/app.blade.php)
        if ($request->filled('filter')) {
            $filters = $request->filter;

            // Direct column filters
            if (!empty($filters['issuing_number'])) {
                $query->where('issuing_number', 'like', '%' . $filters['issuing_number'] . '%');
            }

            if (!empty($filters['status'])) {
                $statusSearch = strtolower($filters['status']);
                $query->where(function($q) use ($statusSearch) {
                    $q->where('status', 'like', '%' . $statusSearch . '%');
                    
                    // Map user-friendly labels to database values
                    if (str_contains('material in prep', $statusSearch) || str_contains($statusSearch, 'prep')) {
                        $q->orWhere('status', 'pending');
                    }
                    if (str_contains('material ready', $statusSearch) || str_contains($statusSearch, 'ready')) {
                        $q->orWhere('status', 'processed');
                    }
                    if (str_contains('material issued', $statusSearch) || str_contains($statusSearch, 'issue')) {
                        $q->orWhere('status', 'sent');
                    }
                    if (str_contains('received', $statusSearch)) {
                        $q->orWhere('status', 'received');
                    }
                    if (str_contains('cancelled', $statusSearch)) {
                        $q->orWhere('status', 'cancelled');
                    }
                });
            }

            if (!empty($filters['reference_no'])) {
                $query->where('reference_no', 'like', '%' . $filters['reference_no'] . '%');
            }

            if (!empty($filters['remarks'])) {
                $query->where('remarks', 'like', '%' . $filters['remarks'] . '%');
            }

            if (!empty($filters['id'])) {
                $query->where('id', 'like', '%' . $filters['id'] . '%');
            }

            if (!empty($filters['issue_date'])) {
                $query->where('issue_date', 'like', '%' . $filters['issue_date'] . '%');
            }

            // Relation filters (matching data-column names with double underscores)
            if (!empty($filters['branch__name'])) {
                $query->whereHas('branch', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['branch__name'] . '%');
                });
            }

            if (!empty($filters['requestedBy__name'])) {
                $query->whereHas('requestedBy', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['requestedBy__name'] . '%');
                });
            }

            if (!empty($filters['issuedBy__name'])) {
                $query->whereHas('issuedBy', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['issuedBy__name'] . '%');
                });
            }

            if (!empty($filters['receivedBy__name'])) {
                $query->whereHas('receivedBy', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['receivedBy__name'] . '%');
                });
            }

            if (!empty($filters['createdBy__name'])) {
                $query->whereHas('createdBy', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['createdBy__name'] . '%');
                });
            }

            if (!empty($filters['updatedBy__name'])) {
                $query->whereHas('updatedBy', function($q) use ($filters) {
                    $q->where('name', 'like', '%' . $filters['updatedBy__name'] . '%');
                });
            }

            if (!empty($filters['building__name'])) {
                $query->whereRaw("{$buildingSql} LIKE ?", ['%' . $filters['building__name'] . '%']);
            }

            if (!empty($filters['customer__name'])) {
                $query->whereRaw("{$customerSql} LIKE ?", ['%' . $filters['customer__name'] . '%']);
            }
        }

        // DR 14 Des 2026: sort header kolom dulu diabaikan (selalu created_at desc).
        $users = fn (string $fk) => "(SELECT u.name FROM users u WHERE u.id = inventory_issuings.{$fk})";
        $sortable = [
            'issuing_number' => 'inventory_issuings.issuing_number',
            'id' => 'inventory_issuings.id',
            'branch__name' => '(SELECT br.name FROM branches br WHERE br.id = inventory_issuings.branch_id)',
            'issue_date' => 'inventory_issuings.issue_date',
            'status' => 'inventory_issuings.status',
            'reference_no' => 'inventory_issuings.reference_no',
            'building__name' => $buildingSql,
            'customer__name' => $customerSql,
            'requestedBy__name' => $users('requested_by'),
            'issuedBy__name' => $users('issued_by'),
            'receivedBy__name' => $users('received_by'),
            'remarks' => 'inventory_issuings.remarks',
            'createdBy__name' => $users('created_by'),
            'created_at' => 'inventory_issuings.created_at',
            'updatedBy__name' => $users('updated_by'),
            'updated_at' => 'inventory_issuings.updated_at',
        ];
        $sort = (string) $request->input('sort');
        if (isset($sortable[$sort])) {
            $direction = strtolower((string) $request->input('direction')) === 'desc' ? 'desc' : 'asc';
            $query->orderByRaw("{$sortable[$sort]} {$direction}");
        }

        $issuings = $query->orderBy('inventory_issuings.created_at', 'desc')->paginateStd(25);
        
        // Pass filter values back to view
        $branches = \App\Models\Branch::where('is_active', true)->orderBy('name')->get();

        return view('warehouse.inventory-issuings.index', compact('issuings', 'branches'));
    }

    public function create()
    {
        $inventoryRequests = InventoryRequest::whereIn('status', InventoryRequest::AWAITING_ISSUE_STATUSES)->get();
        $branches = Branch::where('is_active', true)->get();
        $warehouses = Warehouse::where('is_active', true)->get();
        $products = MasterProduct::where('is_active', true)->stockableGoods()->get();
        $users = User::where('department_id', 4)->get(); // Warehouse department

        return view('warehouse.inventory-issuings.create', compact('inventoryRequests', 'branches', 'warehouses', 'products', 'users'));
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'inventory_request_id' => 'nullable|exists:inventory_requests,id',
                'branch_id' => 'required|exists:branches,id',
                'warehouse_id' => 'nullable|exists:warehouses,id',
                'issue_date' => 'required|date',
                'reference_no' => 'nullable|string|max:100',
                'requested_by' => 'required|exists:users,id',
                'issued_by' => 'nullable|exists:users,id',
                'received_by' => 'nullable|exists:users,id',
                'status' => 'required|in:pending,processed,sent,received,cancelled',
                'remarks' => 'nullable|string|max:500',
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:master_products,id',
                'items.*.quantity_requested' => 'required|numeric|min:0.01',
                'items.*.unit_price' => 'nullable|numeric|min:0',
                'items.*.notes' => 'nullable|string|max:200',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        }

        try {
            $warehouse = $this->resolveWarehouseForBranch($request->branch_id);
            $request->merge(['warehouse_id' => $warehouse->id]);

            DB::beginTransaction();

            // Generate issuing number using DocumentNumberService
            // Format: [BRANCH]-WI/YY-MM/NNNN (e.g., JKT-WI/25-12/0001)
            $issuingNumber = app(\App\Services\DocumentNumberService::class)->generate(
                'inventory_issuing',
                null,
                null,
                null,
                null,
                null,
                $request->warehouse_id
            );

            $issuing = InventoryIssuing::create([
                'issuing_number' => $issuingNumber,
                'inventory_request_id' => $request->inventory_request_id,
                'branch_id' => $request->branch_id,
                'warehouse_id' => $request->warehouse_id,
                'issue_date' => $request->issue_date,
                'reference_no' => $request->reference_no,
                'requested_by' => $request->requested_by,
                'issued_by' => $request->issued_by,
                'received_by' => $request->received_by,
                'status' => $request->status,
                'remarks' => $request->remarks,
                'created_by' => Auth::id(),
            ]);

            // Create issuing items
            foreach ($request->items as $item) {
                $issuing->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity_requested' => $item['quantity_requested'],
                    'unit_price' => $item['unit_price'] ?? 0,
                    'total_price' => ($item['unit_price'] ?? 0) * $item['quantity_requested'],
                    'notes' => $item['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);
            }

            DB::commit();

            // Always return JSON for AJAX requests
            return response()->json([
                'status' => 'success',
                'message' => 'Inventory issuing created successfully.',
                'data' => $issuing->load(['branch', 'warehouse', 'requestedBy', 'items.product'])
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollback();
            }
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create inventory issuing: ' . $e->getMessage()
            ], 422);
        }
    }

    public function show($id)
    {
        $issuing = InventoryIssuing::with(['inventoryRequest', 'branch', 'warehouse', 'requestedBy', 'issuedBy', 'receivedBy', 'team', 'items.product.productType', 'items.product.productCategory'])
            ->findOrFail($id);

        // Load issuing items with serial numbers. QA "1 Rental banyak Qty": items.serialLinks
        // carries every SN linked to a qty>1 unit row (items.serialNumber only holds the first).
        $issuing->load([
            'items.serialNumber.warehouse',
            'items.serialLinks.serialNumber.warehouse',
            'items.product.productType',
            'items.product.productCategory',
        ]);

        $scanSerialProductIds = $this->resolveScanSerialProductIds($issuing);

        // Checklist rendered inside the scan modal: which rows still owe an SN, and
        // which slot of a qty>1 row is still empty. Kept in sync by scanSerialNumber().
        $serialChecklist = $this->buildSerialChecklist($issuing);

        // Check if can unpost (MOM16 logic)
        // Can unpost if status is 'sent' (Finish) AND work has not started/completed
        $canUnpost = false;
        if ($issuing->status === 'sent') {
            $materialIssue = \App\Models\MaterialIssue::where('issue_number', $issuing->reference_no)->first();
            $jobSchedule = null;
            if ($materialIssue) {
                // Get first related JobAssignMaterialIssue
                $jami = $materialIssue->jobAssignMaterialIssues()
                    ->with('jobAssignSchedule.jobSchedule')
                    ->first();
                
                if ($jami && $jami->jobAssignSchedule && $jami->jobAssignSchedule->jobSchedule) {
                    $jobSchedule = $jami->jobAssignSchedule->jobSchedule;
                }
            }

            if ($jobSchedule) {
                $workStartedStatuses = [
                    'teknisi_sedang_pengerjaan', 
                    'in_progress', 
                    'teknisi_selesai_pengerjaan', 
                    'done_job', 
                    'completed'
                ];
                $canUnpost = !in_array($jobSchedule->status, $workStartedStatuses);
            } else {
                // If manual issuing or no job found, allow unpost as long as it's 'sent'
                $canUnpost = true; 
            }
        }

        // Hengky 10 Des 2026 19.16: tampilkan customer & gedung dari job terkait.
        $relatedJobs = (new \App\Services\Warehouse\InventoryIssuingService())->resolveRelatedJobSchedules($issuing)
            ->each(fn ($job) => $job->loadMissing('building'));
        $customerNames = $relatedJobs->pluck('company_name')->filter()->unique()->implode(', ');
        $buildingNames = $relatedJobs
            ->map(fn ($job) => $job->building->building_name ?? $job->building_name)
            ->filter()->unique()->implode(', ');

        return view('warehouse.inventory-issuings.show', compact('issuing', 'canUnpost', 'scanSerialProductIds', 'serialChecklist', 'customerNames', 'buildingNames'));
    }

    public function edit($id)
    {
        $issuing = InventoryIssuing::with(['items'])->findOrFail($id);
        $inventoryRequests = InventoryRequest::whereIn('status', InventoryRequest::AWAITING_ISSUE_STATUSES)->get();
        $branches = Branch::where('is_active', true)->get();
        $warehouses = Warehouse::where('is_active', true)->get();
        $products = MasterProduct::where('is_active', true)->stockableGoods()->get();
        $users = User::where('department_id', 4)->get();

        return view('warehouse.inventory-issuings.edit', compact('issuing', 'inventoryRequests', 'branches', 'warehouses', 'products', 'users'));
    }

    public function update(Request $request, $id)
    {
        // Support partial update (for modal edits)
        $validationRules = [];
        $updateData = ['updated_by' => Auth::id()];
        
        if ($request->has('received_by')) {
            $validationRules['received_by'] = 'nullable|exists:users,id';
            $updateData['received_by'] = $request->received_by;
        }
        
        if ($request->has('remarks')) {
            $validationRules['remarks'] = 'nullable|string|max:500';
            $updateData['remarks'] = $request->remarks;
        }
        
        if ($request->has('team_id')) {
            // Tim baru harus aktif; tim yang sudah tercatat di issuing ini tetap boleh disimpan ulang.
            $currentTeamId = \App\Models\InventoryIssuing::whereKey($id)->value('team_id');
            $validationRules['team_id'] = ['nullable', \Illuminate\Validation\Rule::exists('teams', 'id')->where(
                fn ($query) => $query->where('active_status', true)->when($currentTeamId, fn ($q) => $q->orWhere('id', $currentTeamId))
            )];
            $updateData['team_id'] = $request->team_id;
        }
        
        // Full update validation
        if ($request->has('inventory_request_id')) {
            $validationRules = array_merge($validationRules, [
                'inventory_request_id' => 'nullable|exists:inventory_requests,id',
                'branch_id' => 'required|exists:branches,id',
                'warehouse_id' => 'nullable|exists:warehouses,id',
                'issue_date' => 'required|date',
                'reference_no' => 'nullable|string|max:100',
                'requested_by' => 'required|exists:users,id',
                'issued_by' => 'nullable|exists:users,id',
                'status' => 'required|in:pending,processed,sent,received,cancelled',
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:master_products,id',
                'items.*.quantity_requested' => 'required|numeric|min:0.01',
                'items.*.unit_price' => 'nullable|numeric|min:0',
                'items.*.notes' => 'nullable|string|max:200',
            ]);
            
            $updateData = array_merge($updateData, [
                'inventory_request_id' => $request->inventory_request_id,
                'branch_id' => $request->branch_id,
                'issue_date' => $request->issue_date,
                'reference_no' => $request->reference_no,
                'requested_by' => $request->requested_by,
                'issued_by' => $request->issued_by,
                'status' => $request->status,
            ]);
        }
        
        $request->validate($validationRules);

        try {
            if ($request->has('inventory_request_id')) {
                $updateData['warehouse_id'] = $this->resolveWarehouseForBranch($request->branch_id)->id;
            }

            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);
            $issuing->update($updateData);

            // Update issuing items only if items array is provided
            if ($request->has('items')) {
                $issuing->items()->delete(); // Delete existing items
                foreach ($request->items as $item) {
                    $issuing->items()->create([
                        'product_id' => $item['product_id'],
                        'quantity_requested' => $item['quantity_requested'],
                        'unit_price' => $item['unit_price'] ?? 0,
                        'total_price' => ($item['unit_price'] ?? 0) * $item['quantity_requested'],
                        'notes' => $item['notes'] ?? null,
                        'created_by' => Auth::id(),
                    ]);
                }
            }

            DB::commit();

            // MOM: Sync team/status to Job Schedule if it's already processed/sent
            // This ensures team changes via modal are reflected in Job Schedule detail/index
            try {
                $this->syncJobScheduleStatus($issuing);
            } catch (\Exception $e) {
                \Log::error("Sync Error in update: " . $e->getMessage());
            }

            $issuing->load(['branch', 'warehouse', 'requestedBy', 'receivedBy', 'items.product']);
            
            // Always return JSON for AJAX requests
            return response()->json([
                'status' => 'success',
                'message' => 'Inventory issuing updated successfully.',
                'data' => [
                    'id' => $issuing->id,
                    'remarks' => $issuing->remarks,
                    'received_by' => $issuing->received_by,
                    'received_by_name' => $issuing->receivedBy?->name,
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            // Always return JSON for AJAX requests
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update inventory issuing: ' . $e->getMessage()
            ], 422);
        }
    }

    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $issuing = InventoryIssuing::with('items.product')->findOrFail($id);
            $syncService = new \App\Services\Warehouse\InventoryIssuingService();
            
            // Only allow deletion if status is pending
            if ($issuing->status !== 'pending') {
                return back()->with('error', 'Cannot delete issued inventory. Only pending (Un-prepared) issuings can be deleted.');
            }

            // Roll back stock only if this pending WI came from legacy code that
            // posted stock before the WI was processed to Ready.
            $syncService->rollbackPostedStock($issuing);

            // 2. RESET RELATED MATERIAL ISSUE STATUS
            $materialIssues = $syncService->reopenMaterialIssuesForPendingIssuingDeletion($issuing);
            foreach ($materialIssues as $materialIssue) {
                \Log::info("Reset MaterialIssue {$materialIssue->issue_number} status to 'approved'");
            }

            // 4. CLEANUP WI RECORDS
            \App\Models\InventoryReceiving::where('issuing_id', $issuing->id)->delete();
            
            // Delete movements directly linked to THIS WI number (if any exist)
            \App\Models\InventoryMovement::where('reference_no', $issuing->issuing_number)
                ->where('reference_type', 'inventory_issuing')
                ->delete();

            $issuing->items()->delete();
            $issuing->delete();

            foreach ($materialIssues as $materialIssue) {
                $syncService->syncGroupedJobMaterialLifecycleFromMaterialIssue($materialIssue);
            }

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.index')
                ->with('success', 'Inventory issuing deleted and records reverted successfully. Stock has been returned and Job status reset to Material Assign.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Failed to delete and revert WI ID {$id}: " . $e->getMessage());
            return back()->with('error', 'Failed to delete inventory issuing: ' . $e->getMessage());
        }
    }

    public function process($id)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::with(['items.product.productCategory', 'items.product.productType', 'items.serialLinks'])->findOrFail($id);

            if ($issuing->status !== 'pending') {
                DB::rollBack();
                return back()->with('error', 'Only pending (Un Prepare) issuings can be processed to Ready.');
            }

            // Validasi: Semua item yang butuh SN harus sudah di-scan/isi. QA "1 Rental
            // banyak Qty": unit rows with quantity_requested > 1 need that many distinct
            // SNs linked, not just one.
            $missingSNItems = [];
            foreach ($issuing->items as $item) {
                if (!$item->hasAllRequiredSerials()) {
                    if ($item->usesBatchSerial()) {
                        // Jawaban klien #7: batch rows are complete once their linked
                        // batches cover the whole quantity.
                        $missingSNItems[] = ($item->product->name ?? 'Unknown Product') . " ({$item->coveredBatchQuantity()}/{$item->serialQuantity()} pcs)";
                        continue;
                    }

                    $required = $item->requiredSerialCount();
                    $linked = $item->linkedSerialCount();
                    $missingSNItems[] = ($item->product->name ?? 'Unknown Product') . " ({$linked}/{$required})";
                }
            }

            if (!empty($missingSNItems)) {
                DB::rollBack();
                $itemNames = implode(', ', array_unique($missingSNItems));
                return back()->with('error', "Gagal! Item berikut membutuhkan Serial Number namun belum diisi: {$itemNames}. Harap isi SN terlebih dahulu di tab Serial Number.");
            }

            $syncService = new \App\Services\Warehouse\InventoryIssuingService();

            // postReadyStockIfMissing() also refuses a batch/refill row whose SN code
            // has fewer physical rows in this warehouse than the row's qty -- the check
            // above cannot see that, because batch rows only ever need 1 linked SN.
            $syncService->postReadyStockIfMissing($issuing);

            $issuing->update([
                'status' => 'processed', // Status: Ready
                'issued_by' => Auth::id(),
                'issued_at' => now(),
            ]);

            // MOM9: Sinkronisasi status ke Job Schedule
            $syncService->syncJobScheduleStatus($issuing);

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.show', $issuing->id)
                ->with('success', 'Inventory status berubah menjadi Ready.');
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', 'Failed to process inventory: ' . $e->getMessage());
        }
    }

    /**
     * Draft: Change status from Ready (processed) back to Un Prepare (pending)
     */
    public function draft($id)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);
            
            if ($issuing->status !== 'processed') {
                return back()->with('error', 'Hanya bisa kembalikan status dari Ready (processed) ke Un Prepare (pending).');
            }

            // Fix: Delete associated auto-created InventoryReceiving if exists
            // Since we are reverting to draft/pending, the "receiving" (verification) is also invalid
            $receiving = \App\Models\InventoryReceiving::where('issuing_id', $issuing->id)->first();
            if ($receiving) {
                $receiving->delete();
                \Log::info("Deleted associated InventoryReceiving ID {$receiving->id} for Issuing ID {$issuing->id} (Reverted to Draft)");
            }

            $syncService = new \App\Services\Warehouse\InventoryIssuingService();
            $syncService->rollbackPostedStock($issuing);

            $issuing->update([
                'status' => 'pending', // Status: Un Prepare
                'team_id' => null,
                'issued_by' => null,
                'received_by' => null,
                'received_at' => null, // Clear received_at as well
                'issued_at' => null,   // Clear issued_at as well
                'updated_by' => Auth::id(),
            ]);

            // Sync deletion to Job Schedule
            $syncService->syncJobScheduleStatus($issuing);

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.show', $issuing->id)
                ->with('success', 'Status berhasil dikembalikan ke Un Prepare dan penugasan tim telah dihapus.');
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', 'Failed to draft inventory: ' . $e->getMessage());
        }
    }

    /**
     * Finalize: Change status from Ready (processed) to Finish (sent)
     */
    public function finalize($id)
    {
        try {
            $service = new \App\Services\Warehouse\InventoryIssuingService();
            $service->finalize($id);

            return redirect()->route('warehouse.inventory-issuings.show', $id)
                ->with('success', 'Inventory berhasil di-finalize. Status: Finish.');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to finalize inventory: ' . $e->getMessage());
        }
    }

    /**
     * Unpost: Revert status from Finish (sent) back to Ready (processed)
     */
    public function unpost($id)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);
            $syncService = new \App\Services\Warehouse\InventoryIssuingService();
            $relatedJobs = $syncService->resolveRelatedJobSchedules($issuing);
            
            if ($issuing->status !== 'sent') {
                return back()->with('error', 'Hanya bisa unpost dari status Finish (sent).');
            }

            if ($relatedJobs->isNotEmpty()) {
                $workStartedStatuses = ['teknisi_sedang_pengerjaan', 'in_progress', 'teknisi_selesai_pengerjaan', 'done_job', 'completed'];

                if ($relatedJobs->contains(fn ($jobSchedule) => in_array($jobSchedule->status, $workStartedStatuses))) {
                    return back()->with('error', 'Tidak bisa unpost karena teknisi sudah mulai pengerjaan di aplikasi mobile.');
                }
            }

            // Delete associated InventoryReceiving (if exists)
            \App\Models\InventoryReceiving::where('issuing_id', $issuing->id)->delete();

            // Revert Issuing status to processed (Ready)
            $issuing->update([
                'status' => 'processed',
                'received_at' => null,
                'issued_at' => null,
                'updated_by' => Auth::id(),
            ]);

            $syncService->syncJobScheduleStatus($issuing);

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.show', $issuing->id)
                ->with('success', 'Inventory berhasil di-unpost kembali ke status Ready (Processed). Verifikasi material dan mutasi stok telah dibatalkan.');
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', 'Failed to unpost inventory: ' . $e->getMessage());
        }
    }

    public function send($id)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);
            
            if ($issuing->status !== 'processed') {
                return back()->with('error', 'Only processed issuings can be sent.');
            }

            $syncService = new \App\Services\Warehouse\InventoryIssuingService();
            $syncService->postReadyStockIfMissing($issuing);

            $issuing->update([
                'status' => 'sent',
            ]);

            $this->updateSerialNumberLifecycle($issuing);

            // Note: Inventory Receiving is NOT auto-created from Issuing
            // - Issuing = barang KELUAR (ke teknisi/customer)
            // - Receiving = barang MASUK (dari supplier/vendor)
            // They are separate, unrelated flows.

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.index')
                ->with('success', 'Inventory sent successfully.');
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', 'Failed to send inventory: ' . $e->getMessage());
        }
    }

    private function updateSerialNumberLifecycle($issuing)
    {
        try {
            if ($issuing->status === 'sent') {
                // QA "1 Rental banyak Qty": pull every linked SN per item (pivot), not just
                // the first one held in serial_number_id, so all N unit SNs move to on-hand.
                $serialNumberIds = $issuing->items()
                    ->with(['product.productCategory', 'product.productType', 'serialLinks'])
                    ->get()
                    ->filter(fn ($item) => $item->product?->requiresUniqueSerialNumber() ?? true)
                    ->flatMap(function ($item) {
                        $ids = $item->serialLinks->pluck('serial_number_id')->all();

                        return !empty($ids) ? $ids : array_filter([$item->serial_number_id]);
                    })
                    ->unique()
                    ->values()
                    ->toArray();

                if (!empty($serialNumberIds)) {
                    \App\Models\SerialNumber::whereIn('id', $serialNumberIds)->update([
                        'status' => 'on_hand',
                        'location_type' => 'technician',
                        'location_id' => $issuing->received_by,
                        'updated_by' => \Auth::id() ?? 1
                    ]);
                    
                    \Log::info("Serial Numbers updated to On Hand for Issuing ID: {$issuing->id}, Technician ID: {$issuing->received_by}");
                }
            }
        } catch (\Exception $e) {
            \Log::error("Failed to update Serial Number lifecycle for Issuing ID: {$issuing->id}: " . $e->getMessage());
        }
    }

    // generateReceivingNumberForIssuing() removed - Receiving is not auto-created from Issuing

    public function receive($id)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);
            
            if ($issuing->status !== 'sent') {
                return back()->with('error', 'Only sent inventory can be received.');
            }

            $issuing->update([
                'status' => 'received',
                'received_by' => Auth::id(),
                'received_at' => now(),
            ]);

            DB::commit();

            return redirect()->route('warehouse.inventory-issuings.index')
                ->with('success', 'Inventory received successfully.');
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', 'Failed to receive inventory: ' . $e->getMessage());
        }
    }

    // API Methods
    public function getIssuingsByWarehouse($warehouseId)
    {
        $issuings = InventoryIssuing::with(['inventoryRequest', 'branch', 'warehouse', 'requestedBy', 'issuedBy'])
            ->where('warehouse_id', $warehouseId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $issuings
        ]);
    }

    public function getIssuingStatistics()
    {
        $stats = [
            'total_issuings' => InventoryIssuing::count(),
            'pending_issuings' => InventoryIssuing::where('status', 'pending')->count(),
            'processed_issuings' => InventoryIssuing::where('status', 'processed')->count(),
            'sent_issuings' => InventoryIssuing::where('status', 'sent')->count(),
            'received_issuings' => InventoryIssuing::where('status', 'received')->count(),
            'cancelled_issuings' => InventoryIssuing::where('status', 'cancelled')->count(),
        ];

        return response()->json([
            'status' => 'success',
            'data' => $stats
        ]);
    }

    public function getIssuingsByDateRange(Request $request)
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'warehouse_id' => 'nullable|exists:warehouses,id',
        ]);

        $query = InventoryIssuing::with(['inventoryRequest', 'branch', 'warehouse', 'requestedBy', 'issuedBy'])
            ->whereBetween('issue_date', [$request->start_date, $request->end_date]);

        if ($request->warehouse_id) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        $issuings = $query->orderBy('issue_date', 'desc')->get();

        return response()->json([
            'status' => 'success',
            'data' => $issuings
        ]);
    }

    // API Methods for Modal Data
    public function getModalData()
    {
        try {
            $user = Auth::user();
            $inventoryRequests = InventoryRequest::whereIn('status', InventoryRequest::AWAITING_ISSUE_STATUSES)
                ->select('id', 'request_number', 'branch_id')
                ->with('branch:id,name')
                ->get();
            
            $branches = Branch::where('is_active', true)
                ->select('id', 'name')
                ->get();
            
            $warehousesQuery = Warehouse::where('is_active', true)
                ->select('id', 'name', 'branch_id', 'manager')
                ->with('branch:id,name');
            
            // Warehouse Manager / Admin Lock Logic
            $isWarehouseManager = $user->hasRole('Warehouse Manager');
            $isAdmin = $user->hasRole('Admin') || $user->hasRole('super_admin') || $user->hasManagementBypassRole();
            $managedWarehouseId = null;

            // If it's a Warehouse Manager, find their assigned warehouse
            if ($isWarehouseManager && !$isAdmin) {
                $managedWarehouse = Warehouse::where('manager', $user->id)->first();
                if ($managedWarehouse) {
                    $managedWarehouseId = $managedWarehouse->id;
                }
            }

            $warehouses = $warehousesQuery->get();
            
            $users = User::where('is_active', true)
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->get();

            // Fetch all active teams for Team Selection dropdown
            $teams = \App\Models\Team::where('active_status', true)
                ->select('id', 'team_name', 'team_code')
                ->orderBy('team_name')
                ->get();

            return response()->json([
                'status' => 'success',
                'data' => [
                    'inventory_requests' => $inventoryRequests,
                    'branches' => $branches,
                    'warehouses' => $warehouses,
                    'users' => $users,
                    'teams' => $teams,
                    'user_context' => [
                        'is_warehouse_manager' => $isWarehouseManager && !$isAdmin,
                        'managed_warehouse_id' => $managedWarehouseId,
                        'is_admin' => $isAdmin
                    ]
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to load modal data: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getIssuingDetails($id)
    {
        $issuing = InventoryIssuing::with([
            'inventoryRequest:id,request_number',
            'branch:id,name',
            'warehouse:id,name',
            'requestedBy:id,name',
            'issuedBy:id,name',
            'receivedBy:id,name',
            'items.product:id,name,sku'
        ])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $issuing
        ]);
    }

    public function bulkDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:inventory_issuings,id'
        ]);

        try {
            DB::beginTransaction();
            $countDeleted = 0;
            $skipped = 0;
            $syncService = new \App\Services\Warehouse\InventoryIssuingService();

            foreach (InventoryIssuing::whereIn('id', $request->ids)->get() as $issuing) {
                if ($issuing->status !== 'pending') {
                    $skipped++;
                    continue;
                }

                $materialIssues = $syncService->reopenMaterialIssuesForPendingIssuingDeletion($issuing);

                \App\Models\InventoryReceiving::where('issuing_id', $issuing->id)->delete();
                $syncService->rollbackPostedStock($issuing);

                $issuing->items()->delete();
                $issuing->delete();

                foreach ($materialIssues as $materialIssue) {
                    $syncService->syncGroupedJobMaterialLifecycleFromMaterialIssue($materialIssue);
                }

                $countDeleted++;
            }

            DB::commit();
            
            $message = "Successfully deleted {$countDeleted} inventory issuing(s).";
            if ($skipped > 0) {
                $message .= " {$skipped} items were skipped because they are not in pending status.";
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'count' => $countDeleted
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete inventory issuings: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Scan/Validate Serial Number for Inventory Issuing
     * Validates SN: must exist, match product, not used in Unit On Wall, status available
     */
    public function scanSerialNumber(Request $request, $id)
    {
        $request->validate([
            'issuing_item_id' => 'nullable|exists:inventory_issuing_items,id',
            'unit_index' => 'nullable|integer|min:1',
            'serial_number' => 'required|string|max:100',
        ]);

        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);

            if ($issuing->status !== 'pending') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Hanya bisa scan Serial Number untuk issuing dengan status pending (Un Prepare).'
                ], 422);
            }

            $serialNumber = trim($request->serial_number);
            $targetUnitIndex = $request->filled('unit_index') ? (int) $request->unit_index : null;

            if ($request->filled('issuing_item_id')) {
                // Explicit target ("Ubah SN"): one named row, optionally one named slot.
                $issuingItem = \App\Models\InventoryIssuingItem::with(['product.productCategory', 'product.productType', 'serialLinks'])
                    ->findOrFail($request->issuing_item_id);

                if ($issuingItem->inventory_issuing_id != $issuing->id) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Item tidak sesuai dengan issuing ini.'
                    ], 422);
                }

                if (! ($issuingItem->product?->requiresSerialNumber() ?? false)) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => ($issuingItem->product?->name ?? 'Produk ini').' tidak memakai Serial Number (setting Has Serial Number = No di Category / Product Type).',
                    ], 422);
                }
            } else {
                // Continuous scanning: the SN finds its own row in this issuing, so the
                // operator picks neither a product nor a room - the scan simply lands on
                // the next slot still waiting for that product.
                $resolution = $this->resolveIssuingItemForScannedSerial($issuing, $serialNumber);

                if ($resolution['status'] !== 'ok') {
                    DB::rollBack();

                    return response()->json([
                        'status'    => $resolution['status'],
                        'message'   => $resolution['message'],
                        'checklist' => $this->buildSerialChecklist($issuing),
                    ], 422);
                }

                $issuingItem = $resolution['item'];
                $targetUnitIndex = null;
            }

            $outcome = $this->linkScannedSerialToIssuingItem($issuing, $issuingItem, $serialNumber, $targetUnitIndex);

            if ($outcome['status'] !== 'success') {
                DB::rollBack();

                return response()->json([
                    'status'    => 'error',
                    'message'   => $outcome['message'],
                    'checklist' => $this->buildSerialChecklist($issuing),
                ], $outcome['code'] ?? 422);
            }

            DB::commit();

            $data = $outcome['data'];

            \Log::info("Serial Number {$serialNumber} linked to Inventory Issuing Item {$data['issuing_item_id']} ({$data['linked_count']}/{$data['required_count']}) for Issuing {$issuing->issuing_number}");

            return response()->json([
                'status'  => 'success',
                'message' => "Serial Number {$serialNumber} berhasil divalidasi dan di-link ke item! ({$data['linked_count']}/{$data['required_count']})",
                'data'    => $data,
                'checklist' => $this->buildSerialChecklist($issuing),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to scan serial number: ' . $e->getMessage());
            \Log::error('Stack trace: ' . $e->getTraceAsString());

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memvalidasi Serial Number: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Validate one scanned SN and link it to one issuing row/slot.
     *
     * Runs inside the caller's transaction and reports failure by returning it, so the
     * caller owns the rollback and the HTTP shape.
     */
    private function linkScannedSerialToIssuingItem(InventoryIssuing $issuing, \App\Models\InventoryIssuingItem $issuingItem, string $serialNumber, ?int $targetUnitIndex): array
    {
        $issuingItem->loadMissing(['product.productCategory', 'product.productType']);
        $issuingItem->load('serialLinks.serialNumber');

        // QA "1 Rental banyak Qty": unit products with quantity_requested > 1 need one
        // distinct SN per unit. A full row can still be corrected, but only by naming
        // the slot to overwrite - a stray scan must never silently replace one.
        $requiredSerialCount = $issuingItem->requiredSerialCount();
        $linkedSerialCount = $issuingItem->linkedSerialCount();
        $replaceUnitIndex = null;
        $isBatch = $issuingItem->usesBatchSerial();

        if ($targetUnitIndex !== null) {
            $replaceUnitIndex = $targetUnitIndex;
        } elseif ($isBatch) {
            // Jawaban klien #7: a batch row takes further batches until its quantity is
            // covered. Once covered, a single batch can still be swapped by scanning again
            // (old "Ubah SN"); with several batches the slot to replace must be named.
            // QA 23 Nov (WI JKT-WI/26-11/0002): link batch dari sebelum #7 (quantity NULL)
            // menutup SELURUH qty walau stok bebas kode itu kurang, sehingga scan kode kedua
            // malah MENGGANTI batch lama dan Ready to Issue gagal "butuh 2, tersedia 1".
            // Bila kode yang discan berbeda, bekukan link lama ke stok bebasnya lalu tambahkan.
            if ($issuingItem->hasAllRequiredSerials() && $linkedSerialCount === 1) {
                $onlyLink = $issuingItem->serialLinks->first();
                $onlyCode = $onlyLink?->serialNumber?->serial_number;

                if ($onlyLink && $onlyLink->quantity === null && $onlyCode !== null && $onlyCode !== $serialNumber) {
                    $freeForOnlyCode = app(\App\Services\Warehouse\InventoryIssuingService::class)
                        ->countAvailableBatchSerials($issuing, $issuingItem, $onlyCode);

                    if ($freeForOnlyCode > 0 && $freeForOnlyCode < $issuingItem->serialQuantity()) {
                        $onlyLink->update(['quantity' => $freeForOnlyCode]);
                        $issuingItem->unsetRelation('serialLinks');
                        $issuingItem->load('serialLinks.serialNumber');
                        $linkedSerialCount = $issuingItem->linkedSerialCount();
                    }
                }
            }

            if ($issuingItem->hasAllRequiredSerials()) {
                if ($linkedSerialCount <= 1) {
                    $replaceUnitIndex = (int) ($issuingItem->serialLinks->min('unit_index') ?? 1);
                } else {
                    return [
                        'status'  => 'error',
                        'code'    => 422,
                        'message' => "Serial Number batch untuk item ini sudah menutup seluruh qty ({$issuingItem->coveredBatchQuantity()}/{$issuingItem->serialQuantity()} pcs). Ubah qty atau ganti salah satu batch.",
                    ];
                }
            }
        } elseif ($requiredSerialCount > 0 && $linkedSerialCount >= $requiredSerialCount) {
            if ($requiredSerialCount <= 1) {
                // Pre-existing "Ubah SN" flow: a row that only ever needs 1 SN (qty 1
                // unit, or any aroma/refill batch row) can have its single serial
                // replaced by scanning again, same as before this pivot table existed.
                $replaceUnitIndex = (int) ($issuingItem->serialLinks->min('unit_index') ?? 1);
            } else {
                return [
                    'status'  => 'error',
                    'code'    => 422,
                    'message' => "Serial Number untuk item ini sudah lengkap ({$linkedSerialCount}/{$requiredSerialCount}). Pilih slot yang ingin diganti.",
                ];
            }
        }

        // Validasi 1: SN harus ada di serial_numbers table. Batch/refill SN may have
        // duplicate rows, so choose an available row for this item before falling back.
        $sn = $this->findSerialNumberForIssuingScan($serialNumber, $issuing, $issuingItem);

        if (!$sn) {
            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} tidak ditemukan. Pastikan SN sudah diinput di Inventory Receiving.",
            ];
        }

        // Validasi 2: SN harus sesuai dengan produk yang di-issue
        if ($sn->master_product_id !== $issuingItem->product_id) {
            $productName = $issuingItem->product->name ?? 'Unknown';

            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} tidak sesuai dengan produk yang di-issue ({$productName}).",
            ];
        }

        $serialLinkService = app(SerialNumberIssuingLinkService::class);
        $requiresExclusiveSerial = $serialLinkService->requiresExclusiveLink($sn);

        if ($requiresExclusiveSerial) {
            // Validasi 3: SN Unit tidak boleh sudah terpakai di Unit On Wall
            $unitOnWall = \App\Models\UnitOnWall::where('serial_number_id', $sn->id)
                ->where('status', 'active')
                ->first();

            if ($unitOnWall) {
                return [
                    'status'  => 'error',
                    'code'    => 422,
                    'message' => "Serial Number {$serialNumber} sudah terpasang di Unit On Wall. Tidak bisa digunakan lagi.",
                ];
            }
        }

        // Validasi 4: SN status harus ready (standardized)
        if (!in_array($sn->status, ['ready', 'available'])) { // Legacy support for 'available'
            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} status tidak ready (Status: {$sn->status_text}).",
            ];
        }

        if (! $sn->can_install) {
            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} dalam kondisi {$sn->condition_label}. Tidak boleh dipakai untuk pemasangan.",
            ];
        }

        if ((int) $sn->warehouse_id !== (int) $issuing->warehouse_id) {
            $correctWarehouse = $issuing->warehouse?->name ?? 'warehouse issue';
            $sourceWarehouse = $sn->warehouse?->name ?? 'warehouse lain';

            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} berasal dari {$sourceWarehouse}. SN ini harus dari warehouse {$correctWarehouse}.",
            ];
        }

        if ($requiresExclusiveSerial) {
            $serialLinkService->releaseStaleLinks($sn, $issuingItem->id, Auth::id());

            $reservedItem = $this->findActiveIssuingItemUsingSerial($sn->id, $issuingItem->id);
            if ($reservedItem) {
                return [
                    'status'  => 'error',
                    'code'    => 422,
                    'message' => "Serial Number {$serialNumber} masih dipakai di Inventory Issuing {$reservedItem->inventoryIssuing?->issuing_number}. Tidak bisa dipakai di dua WI yang masih disiapkan.",
                ];
            }
        }

        // Pertahankan room yang sudah ada / tersimpan di notes agar tidak ketimpa
        // oleh item MI pertama ketika ada beberapa room dengan produk yang sama.
        $roomName = $issuingItem->room_name ?: $this->extractRoomNameFromItemNotes($issuingItem->notes);
        if ($issuing->reference_no) {
            $materialIssue = \App\Models\MaterialIssue::where('issue_number', $issuing->reference_no)->first();
            if ($materialIssue && !$roomName) {
                $miQuery = \App\Models\MaterialIssueItem::where('material_issue_id', $materialIssue->id)
                    ->where('product_id', $issuingItem->product_id)
                    ->whereNotNull('room_name');

                $noteRoomName = $this->extractRoomNameFromItemNotes($issuingItem->notes);
                if ($noteRoomName) {
                    $miQuery->where('room_name', $noteRoomName);
                }

                $miItem = $miQuery->first();
                if ($miItem) {
                    $roomName = $miItem->room_name;
                }
            }
        }

        $batchQuantity = null;
        if ($isBatch) {
            $batchPlan = $this->planBatchLinkQuantity($issuing, $issuingItem, $sn, $replaceUnitIndex);
            if ($batchPlan['status'] !== 'ok') {
                return ['status' => 'error', 'code' => 422, 'message' => $batchPlan['message']];
            }
            $batchQuantity = $batchPlan['quantity'];
        }

        // Guard the (item, serial) unique index: one SN cannot hold two slots of the
        // same row. Re-scanning into the slot it already occupies stays a no-op.
        $existingLink = $issuingItem->serialLinks->firstWhere('serial_number_id', $sn->id);
        if ($existingLink && (int) $existingLink->unit_index !== (int) $replaceUnitIndex) {
            return [
                'status'  => 'error',
                'code'    => 422,
                'message' => "Serial Number {$serialNumber} sudah terpasang di slot {$existingLink->unit_index} pada item ini.",
            ];
        }

        // Replace one named slot, or append the next one. The pivot table holds every
        // SN for a qty>1 unit row; serial_number_id is kept in sync with the lowest
        // slot for backward compatibility with code reading it directly.
        if ($replaceUnitIndex !== null) {
            $issuingItem->serialLinks()->where('unit_index', $replaceUnitIndex)->delete();
            $nextUnitIndex = $replaceUnitIndex;
        } else {
            $nextUnitIndex = ((int) ($issuingItem->serialLinks->max('unit_index') ?? 0)) + 1;
        }

        \App\Models\InventoryIssuingItemSerial::create([
            'inventory_issuing_item_id' => $issuingItem->id,
            'serial_number_id' => $sn->id,
            'unit_index' => $nextUnitIndex,
            'quantity' => $batchQuantity,
            'created_by' => Auth::id(),
        ]);

        $issuingItem->load('serialLinks.serialNumber');
        $primarySerialId = $issuingItem->serialLinks->sortBy('unit_index')->first()?->serial_number_id;

        $issuingItem->update([
            'serial_number_id' => $primarySerialId ?? $sn->id,
            'room_name'        => $roomName ?: $issuingItem->room_name,
            'updated_by'       => Auth::id()
        ]);

        $linkedSerialCount = $issuingItem->serialLinks->count();
        if ($isBatch) {
            // Batch rows count bottles covered, not SN codes linked.
            $linkedSerialCount = $issuingItem->coveredBatchQuantity();
            $requiredSerialCount = $issuingItem->serialQuantity();
        }

        // Update SN status to in_use (optional, bisa juga tetap available sampai benar-benar terpasang)
        // $sn->update(['status' => 'in_use']);

        return [
            'status' => 'success',
            'data'   => [
                'serial_number' => $sn->serial_number,
                'product_name' => $issuingItem->product->name ?? 'Unknown',
                'status' => $sn->status,
                'linked_count' => $linkedSerialCount,
                'required_count' => $requiredSerialCount,
                // Auto-resolved target, so the UI can point at the row it just filled.
                'issuing_item_id' => (int) $issuingItem->id,
                'unit_index' => (int) $nextUnitIndex,
                'room_name' => $issuingItem->room_name,
                'replaced' => $replaceUnitIndex !== null,
                'batch_quantity' => $isBatch
                    ? (int) ($issuingItem->batchSerialAllocations()->firstWhere('unit_index', $nextUnitIndex)['quantity'] ?? 0)
                    : null,
            ],
        ];
    }

    /**
     * Jawaban klien #7 (UAT 18 Nov 2026): how many bottles a newly scanned batch code
     * covers on a batch row. The other batches keep what they already cover (their
     * counts are written down first, so the "rest" link cannot silently shift), and the
     * new code takes the remainder - or only as many bottles as that code still has free
     * in this warehouse, leaving the rest of the row waiting for the next batch.
     *
     * NULL is stored for a lone batch that covers everything: that is the old single-batch
     * meaning, so later qty edits keep working as before.
     */
    private function planBatchLinkQuantity(InventoryIssuing $issuing, \App\Models\InventoryIssuingItem $issuingItem, \App\Models\SerialNumber $sn, ?int $replaceUnitIndex): array
    {
        $issuingItem->loadMissing('serialLinks.serialNumber');

        $sameCodeLink = $issuingItem->serialLinks->first(function ($link) use ($sn, $replaceUnitIndex) {
            return $link->serialNumber?->serial_number === $sn->serial_number
                && ($replaceUnitIndex === null || (int) $link->unit_index !== (int) $replaceUnitIndex);
        });
        if ($sameCodeLink) {
            return [
                'status' => 'error',
                'message' => "Serial Number batch {$sn->serial_number} sudah dipakai di item ini (slot {$sameCodeLink->unit_index}). Ubah qty batch itu bila perlu.",
            ];
        }

        $others = $issuingItem->batchSerialAllocations()
            ->reject(fn ($allocation) => $replaceUnitIndex !== null && $allocation['unit_index'] === (int) $replaceUnitIndex);

        foreach ($others as $allocation) {
            if (! $allocation['explicit'] && $allocation['link_id']) {
                \App\Models\InventoryIssuingItemSerial::whereKey($allocation['link_id'])->update(['quantity' => $allocation['quantity']]);
            }
        }

        $quantity = $issuingItem->serialQuantity();
        $remaining = $quantity - (int) $others->sum('quantity');

        if ($remaining <= 0) {
            return [
                'status' => 'error',
                'message' => "Serial Number batch untuk item ini sudah menutup seluruh qty ({$quantity} pcs). Kurangi qty salah satu batch dulu.",
            ];
        }

        $available = app(\App\Services\Warehouse\InventoryIssuingService::class)
            ->countAvailableBatchSerials($issuing, $issuingItem, $sn->serial_number);

        // No free bottle left under this code: keep the pre-#7 behaviour (the code covers
        // the rest of the row) and let the Ready to Issue stock guard judge it, as before.
        $covered = $available > 0 ? min($remaining, $available) : $remaining;

        return [
            'status' => 'ok',
            'quantity' => ($others->isEmpty() && $covered === $quantity) ? null : $covered,
        ];
    }

    /**
     * Jawaban klien #7: change how many bottles one linked batch covers on a batch row,
     * or drop the batch (quantity 0). Used when the operator physically takes, say, 2
     * bottles from batch A and 2 from batch B although batch A alone has enough.
     */
    public function updateSerialLinkQuantity(Request $request, $id, $linkId)
    {
        $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);

            if ($issuing->status !== 'pending') {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Qty batch hanya bisa diubah selama issuing berstatus pending (Un Prepare).',
                ], 422);
            }

            $link = \App\Models\InventoryIssuingItemSerial::with('serialNumber')->findOrFail($linkId);
            $issuingItem = \App\Models\InventoryIssuingItem::with(['product.productCategory', 'product.productType', 'serialLinks.serialNumber'])
                ->findOrFail($link->inventory_issuing_item_id);

            if ((int) $issuingItem->inventory_issuing_id !== (int) $issuing->id || ! $issuingItem->usesBatchSerial()) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Qty hanya bisa diatur untuk SN batch (refill/aroma) pada issuing ini.',
                ], 422);
            }

            $newQuantity = (int) $request->quantity;
            $others = $issuingItem->batchSerialAllocations()->reject(fn ($allocation) => $allocation['link_id'] === (int) $link->id);

            if ($newQuantity > 0) {
                $room = $issuingItem->serialQuantity() - (int) $others->sum('quantity');
                if ($newQuantity > $room) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'message' => "Qty batch maksimal {$room} pcs (qty item {$issuingItem->serialQuantity()} dikurangi batch lain).",
                    ], 422);
                }

                $available = app(\App\Services\Warehouse\InventoryIssuingService::class)
                    ->countAvailableBatchSerials($issuing, $issuingItem, (string) $link->serialNumber?->serial_number);
                if ($newQuantity > $available) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'message' => "Stok SN batch {$link->serialNumber?->serial_number} di gudang ini hanya {$available} pcs.",
                    ], 422);
                }
            }

            // Freeze the other batches' counts so the "rest" link does not absorb the change.
            foreach ($others as $allocation) {
                if (! $allocation['explicit'] && $allocation['link_id']) {
                    \App\Models\InventoryIssuingItemSerial::whereKey($allocation['link_id'])->update(['quantity' => $allocation['quantity']]);
                }
            }

            if ($newQuantity === 0) {
                $link->delete();
            } else {
                $link->update(['quantity' => $newQuantity]);
            }

            $primarySerialId = \App\Models\InventoryIssuingItemSerial::where('inventory_issuing_item_id', $issuingItem->id)
                ->orderBy('unit_index')
                ->value('serial_number_id');
            $issuingItem->update([
                'serial_number_id' => $primarySerialId,
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            $issuingItem->load('serialLinks.serialNumber');

            return response()->json([
                'status' => 'success',
                'message' => $newQuantity === 0
                    ? "Batch {$link->serialNumber?->serial_number} dilepas dari item."
                    : "Qty batch {$link->serialNumber?->serial_number} menjadi {$newQuantity} pcs ({$issuingItem->coveredBatchQuantity()}/{$issuingItem->serialQuantity()} pcs ber-SN).",
                'checklist' => $this->buildSerialChecklist($issuing),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to update batch serial quantity: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengubah qty batch: ' . $e->getMessage(),
            ], 500);
        }
    }
    
    /**
     * Print receipt for inventory issuing
     * Shows logo, QR code, items list, and signatures
     */
    public function printReceipt($id)
    {
        $issuing = InventoryIssuing::with([
            'inventoryRequest',
            'branch',
            'warehouse',
            'requestedBy',
            'issuedBy',
            'receivedBy',
            'items.product'
        ])->findOrFail($id);

        // Hengky 10 Des 2026 15.10: receipt sederhana berisi nomor job, customer dan gedung.
        $relatedJobs = (new \App\Services\Warehouse\InventoryIssuingService())->resolveRelatedJobSchedules($issuing)
            ->each(fn ($job) => $job->loadMissing('building'));

        return view('warehouse.inventory-issuings.receipt', compact('issuing', 'relatedJobs'));
    }

    /**
     * Get products from a rental (for manual issuing modal)
     * Returns all products in the rental with their details
     */
    public function getRentalProducts($rentalId)
    {
        try {
            $rental = \App\Models\MasterRental::with(['rentalDetails.masterProduct.productType'])
                ->findOrFail($rentalId);

            $products = $rental->rentalDetails
                ->filter(function($detail) {
                    return $detail->master_product_id !== null;
                })
                ->map(function($detail) {
                    return [
                        'id' => $detail->master_product_id,
                        'name' => $detail->masterProduct->name ?? 'Unknown',
                        'sku' => $detail->masterProduct->sku ?? '-',
                        'type' => $detail->masterProduct->productType->name ?? '-',
                        'is_unit' => $detail->masterProduct->productType->is_unit ?? false,
                        'quantity' => $detail->quantity ?? 1,
                    ];
                })->values();

            return response()->json([
                'status' => 'success',
                'data' => [
                    'rental' => [
                        'id' => $rental->id,
                        'name' => $rental->rental_name,
                    ],
                    'products' => $products
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to load rental products: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get available serial numbers for a product (status = ready)
     * For manual issuing modal - serial number dropdown
     * Accepts optional warehouse_id filter for warehouse lock feature
     */
    public function getAvailableSerials(Request $request, $productId)
    {
        try {
            $warehouseId = $request->input('warehouse_id');
            
            $product = \App\Models\MasterProduct::with(['productCategory', 'productType'])->find($productId);
            $requiresExclusiveSerial = (bool) ($product?->requiresUniqueSerialNumber() ?? true);

            $query = \App\Models\SerialNumber::where('master_product_id', $productId)
                ->whereIn('status', ['ready', 'available']) // Support both statuses
                ->where('location_type', 'warehouse') // MUST be in warehouse
                ->with('warehouse:id,name')
                ->orderBy('serial_number');

            if ($requiresExclusiveSerial) {
                $query->whereNotIn('id', function ($subQuery) {
                    $subQuery->select('inventory_issuing_items.serial_number_id')
                        ->from('inventory_issuing_items')
                        ->join('inventory_issuings', 'inventory_issuings.id', '=', 'inventory_issuing_items.inventory_issuing_id')
                        ->whereNotNull('inventory_issuing_items.serial_number_id')
                        ->whereIn('inventory_issuings.status', ['pending', 'processed']);
                });
            }
            
            // Filter by warehouse if specified (for warehouse lock feature)
            if ($warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            }

            $serials = $query->get()->map(function($sn) {
                return [
                    'id' => $sn->id,
                    'serial_number' => $sn->serial_number,
                    'warehouse_id' => $sn->warehouse_id,
                    'warehouse_name' => $sn->warehouse->name ?? '-',
                    'status' => $sn->status,
                ];
            });

            return response()->json([
                'status' => 'success',
                'data' => $serials
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to load serial numbers: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
 * Get teams for a user (for manual issuing - team selection)
 * Returns all teams that the user is a member of OR is the team head
 */
public function getUserTeams($userId)
{
    try {
        $user = User::findOrFail($userId);
        
        // Get teams where user is a member (via team_members pivot)
        // QA 25 Nov 2026: tim nonaktif tidak boleh dipilih (masih menerima tugas di prod).
        $memberTeams = $user->teams()
            ->wherePivot('is_active', true)
            ->where('teams.active_status', true)
            ->select('teams.id', 'teams.team_name', 'teams.team_code')
            ->get();
        
        // Get teams where user is the team head
        $headTeams = \App\Models\Team::where('team_head_id', $userId)
            ->where('active_status', true)
            ->select('id', 'team_name', 'team_code')
            ->get();
        
        // Merge and remove duplicates
        $allTeams = $memberTeams->merge($headTeams)->unique('id')->values();

        $teams = $allTeams->map(function($team) {
            return [
                'id' => $team->id,
                'team_name' => $team->team_name,
                'team_code' => $team->team_code,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                ],
                'teams' => $teams
            ]
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Failed to load user teams: ' . $e->getMessage()
        ], 500);
    }
}
    /**
     * Store manual inventory issuing (without Material Issue)
     * Creates issuing with selected products and serial numbers
     */
    public function storeManual(Request $request)
    {
        try {
            $request->validate([
                // Manual issuing cukup nama teknisi penerima; Team tidak lagi diminta.
                // SN berpindah ke received_by saat finalize, bukan ke team.
                'received_by' => 'required|exists:users,id',
                'warehouse_id' => 'required|exists:warehouses,id',
                'remarks' => 'nullable|string|max:500',
            ]);

            DB::beginTransaction();

            // Get warehouse and branch. Any active warehouse may be the source (a
            // branch can run several); an inactive one cannot hand out stock.
            $warehouse = Warehouse::findOrFail($request->warehouse_id);
            if (! $warehouse->is_active) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => "Warehouse {$warehouse->name} tidak aktif.",
                ], 422);
            }
            $branchId = $warehouse->branch_id ?? Auth::user()->branch_id ?? 1;

            // Generate issuing number
            $issuingNumber = app(\App\Services\DocumentNumberService::class)->generate(
                'inventory_issuing',
                null,
                null,
                null,
                null,
                null,
                $request->warehouse_id
            );

            // Create inventory issuing (manual = no reference_no)
            $issuing = InventoryIssuing::create([
                'issuing_number' => $issuingNumber,
                'branch_id' => $branchId,
                'warehouse_id' => $request->warehouse_id,
                'issue_date' => now(),
                'reference_no' => 'MI-' . strtoupper(\Illuminate\Support\Str::random(5)), // Marker for Manual Issuing
                'requested_by' => Auth::id(),
                'received_by' => $request->received_by,
                'team_id' => null,
                'status' => 'pending',
                'remarks' => $request->remarks,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            // Products will be added later on show page via Add Item button

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Manual inventory issuing created successfully.',
                'data' => [
                    'id' => $issuing->id,
                    'issuing_number' => $issuing->issuing_number,
                    'redirect_url' => route('warehouse.inventory-issuings.show', $issuing->id)
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error('Failed to create manual inventory issuing: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create manual inventory issuing: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all active master products for manual issuing. Paket sewa (RNT/RNNQR)
     * dan item biaya/aset tetap dibuang - ini barang yang dikeluarkan dari gudang
     * secara fisik, sama seperti Inventory Request & Stock Adjustment.
     */
    public function getAllProducts()
    {
        try {
            $products = MasterProduct::where('is_active', true)
                ->stockableGoods()
                ->with(['productType', 'productCategory'])
                ->orderBy('name')
                ->get()
                ->map(function($p) {
                    return [
                        'id' => $p->id,
                        'name' => $p->name,
                        'code' => $p->sku,
                        'type_name' => $p->productType?->name ?? 'N/A',
                        'has_serial' => $p->requiresSerialNumber()
                    ];
                });

            return response()->json([
                'status' => 'success',
                'data' => $products
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to load products: ' . $e->getMessage()
            ], 500);
        }
    }

    private function findActiveIssuingItemUsingSerial(int $serialNumberId, ?int $exceptItemId = null): ?\App\Models\InventoryIssuingItem
    {
        // QA "1 Rental banyak Qty": a unit SN can be the 2nd/3rd slot linked only via the
        // pivot table (serial_number_id column holds just the first slot), so this must
        // check both to prevent the same SN being scanned into two different WI rows.
        return \App\Models\InventoryIssuingItem::with('inventoryIssuing')
            ->where(function ($query) use ($serialNumberId) {
                $query->where('serial_number_id', $serialNumberId)
                    ->orWhereHas('serialLinks', function ($linkQuery) use ($serialNumberId) {
                        $linkQuery->where('serial_number_id', $serialNumberId);
                    });
            })
            ->when($exceptItemId, fn ($query) => $query->where('id', '!=', $exceptItemId))
            ->whereHas('inventoryIssuing', function ($query) {
                $query->whereIn('status', ['pending', 'processed']);
            })
            ->latest('id')
            ->first();
    }

    /**
     * Baris serial_numbers ber-nomor $serialNumber yang sedang dipegang item WI lain yang
     * masih disiapkan (status WI pending/processed), lewat kolom serial_number_id maupun
     * pivot inventory_issuing_item_serials. Baris milik item ini sendiri tidak dihitung,
     * supaya scan ulang (Ubah SN) tetap bisa memilih barisnya sendiri.
     */
    private function reservedBatchSerialIds(string $serialNumber, int $exceptItemId): array
    {
        $activeItemIds = \App\Models\InventoryIssuingItem::query()
            ->where('id', '!=', $exceptItemId)
            ->whereHas('inventoryIssuing', fn ($query) => $query->whereIn('status', ['pending', 'processed']))
            ->select('id');

        $serialIds = \App\Models\SerialNumber::where('serial_number', $serialNumber)->pluck('id');

        if ($serialIds->isEmpty()) {
            return [];
        }

        $viaColumn = \App\Models\InventoryIssuingItem::whereIn('id', $activeItemIds)
            ->whereIn('serial_number_id', $serialIds)
            ->pluck('serial_number_id');

        $viaPivot = \App\Models\InventoryIssuingItemSerial::whereIn('inventory_issuing_item_id', $activeItemIds)
            ->whereIn('serial_number_id', $serialIds)
            ->pluck('serial_number_id');

        return $viaColumn->merge($viaPivot)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function findSerialNumberForIssuingScan(string $serialNumber, InventoryIssuing $issuing, \App\Models\InventoryIssuingItem $issuingItem): ?\App\Models\SerialNumber
    {
        $baseQuery = \App\Models\SerialNumber::with(['masterProduct.productCategory', 'masterProduct.productType', 'warehouse'])
            ->where('serial_number', $serialNumber)
            ->lockForUpdate();

        $requiresUniqueSerial = $issuingItem->product?->requiresUniqueSerialNumber() ?? true;

        if (! $requiresUniqueSerial) {
            // Satu nomor SN batch = banyak baris (satu per pcs). Baris yang sudah ditautkan ke
            // item WI lain yang masih disiapkan (pending/processed) tetap berstatus ready
            // sampai job selesai, jadi harus dilewati di sini. Dulu baris id terkecil selalu
            // dipilih: dua WI (bahkan dua ruangan dalam satu WI) memegang baris yang sama,
            // dan begitu job pertama selesai, baris itu In Use sementara WI kedua masih
            // menunjuknya - verifikasi material APK lalu menolak SN-nya.
            $reservedSerialIds = $this->reservedBatchSerialIds($serialNumber, $issuingItem->id);

            $availableBatchSerial = (clone $baseQuery)
                ->where('master_product_id', $issuingItem->product_id)
                ->when($reservedSerialIds !== [], fn ($query) => $query->whereNotIn('id', $reservedSerialIds))
                ->whereIn('status', ['ready', 'available'])
                ->where(function ($query) {
                    $query->whereNull('location_type')
                        ->orWhere('location_type', 'warehouse');
                })
                ->when($issuing->warehouse_id, fn ($query) => $query->where('warehouse_id', $issuing->warehouse_id))
                ->orderBy('id')
                ->first();

            if ($availableBatchSerial) {
                return $availableBatchSerial;
            }

            $sameProductSerial = (clone $baseQuery)
                ->where('master_product_id', $issuingItem->product_id)
                ->orderBy('id')
                ->first();

            if ($sameProductSerial) {
                return $sameProductSerial;
            }
        }

        return $baseQuery
            ->orderBy('id')
            ->first();
    }

    /**
     * Product ids in this issuing whose rows can carry an SN. Klien 23 Nov 2026: hanya
     * produk dengan setting Has SN = Yes. Dulu produk yang kebetulan punya SN ready di
     * gudang (SN opsional dari Receiving) juga ikut bisa/harus di-scan.
     */
    private function resolveScanSerialProductIds(InventoryIssuing $issuing): array
    {
        $issuing->loadMissing(['items.product.productCategory', 'items.product.productType']);

        return $issuing->items
            ->filter(fn ($item) => $item->product?->requiresSerialNumber() ?? false)
            ->pluck('product_id')
            ->map(fn ($productId) => (int) $productId)
            ->unique()
            ->values()
            ->all();
    }

    private function itemCanScanSerialNumber($item, array $scanSerialProductIds): bool
    {
        return ($item->product?->requiresSerialNumber() ?? false)
            || in_array((int) $item->product_id, $scanSerialProductIds, true);
    }

    /**
     * Find which row of this issuing a freely-scanned SN belongs to, so the operator can
     * scan continuously without picking an item first.
     *
     * Returns ['status' => 'ok', 'item' => ...]: the next row still waiting for this
     * product, in list order. The operator is never asked to pick a room, and one scan
     * never fills more than one slot. Corrections go through the per-slot "Ubah SN"
     * click, which sends an explicit issuing_item_id + unit_index.
     */
    private function resolveIssuingItemForScannedSerial(InventoryIssuing $issuing, string $serialNumber): array
    {
        $productIds = \App\Models\SerialNumber::where('serial_number', $serialNumber)
            ->pluck('master_product_id')
            ->filter()
            ->map(fn ($productId) => (int) $productId)
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return [
                'status' => 'error',
                'message' => "Serial Number {$serialNumber} tidak ditemukan. Pastikan SN sudah diinput di Inventory Receiving.",
            ];
        }

        $issuing->loadMissing(['items.product.productCategory', 'items.product.productType', 'items.serialLinks']);
        $scanSerialProductIds = $this->resolveScanSerialProductIds($issuing);

        $candidates = $issuing->items
            ->filter(function ($item) use ($productIds, $scanSerialProductIds) {
                return in_array((int) $item->product_id, $productIds, true)
                    && $this->itemCanScanSerialNumber($item, $scanSerialProductIds);
            })
            ->values();

        if ($candidates->isEmpty()) {
            return [
                'status' => 'error',
                'message' => "Serial Number {$serialNumber} bukan bagian dari Inventory Issuing ini. Produknya tidak ada di daftar item.",
            ];
        }

        // Rows that still owe a mandatory SN win; optional-SN rows only take the scan
        // when nothing mandatory is waiting for it.
        $pool = $candidates
            ->filter(fn ($item) => $item->isAwaitingSerial())
            ->values();

        if ($pool->isEmpty()) {
            $pool = $candidates->filter(fn ($item) => $item->requiredSerialCount() === 0)->values();
        }

        if ($pool->isEmpty()) {
            $productName = $candidates->first()->product->name ?? 'produk ini';

            return [
                'status' => 'error',
                'message' => "Semua slot Serial Number untuk {$productName} sudah terisi. Pakai tombol Ubah SN pada baris yang ingin diganti.",
            ];
        }

        // One scan fills exactly one slot - the next row still waiting, in list order -
        // for an aroma refill just as much as for a unit. Which room a given bottle or
        // machine ends up in is settled at install, not at the warehouse counter, so
        // there is nothing for the operator to decide here: the counter just advances
        // (1/7, 2/7, ...). A batch code needed by 15 rooms is therefore 15 scans, one
        // per physical item, which is also what the operator is holding.
        return ['status' => 'ok', 'item' => $pool->sortBy('id')->first()];
    }

    /**
     * Per-slot SN progress of the whole issuing, rendered by the scan modal and refreshed
     * from every scan response so continuous scanning never needs a page reload.
     *
     * Rows are grouped per product, not per issuing row: rooms are no longer shown, so 16
     * rows of the same aroma would otherwise be 16 lines nobody can tell apart. One line
     * carries the total quantity and n/total, and each slot keeps its own item_id so the
     * per-slot "Ganti" click still names exactly one row.
     */
    private function buildSerialChecklist(InventoryIssuing $issuing): array
    {
        $issuing->load([
            'items.product.productCategory',
            'items.product.productType',
            'items.serialNumber',
            'items.serialLinks.serialNumber',
        ]);

        $scanSerialProductIds = $this->resolveScanSerialProductIds($issuing);

        $groups = [];
        $totalRequired = 0;
        $totalFilled = 0;
        $allComplete = true;

        foreach ($issuing->items as $item) {
            if (! $this->itemCanScanSerialNumber($item, $scanSerialProductIds)) {
                continue;
            }

            $required = $item->requiredSerialCount();
            $links = $item->serialLinks->sortBy('unit_index')->values();

            if ($item->usesBatchSerial()) {
                // Jawaban klien #7: one slot per linked batch with its bottle count, and
                // one empty slot while the batches do not yet cover the quantity.
                $quantity = $item->serialQuantity();
                $allocations = $item->batchSerialAllocations();
                $covered = (int) $allocations->sum('quantity');

                $slots = $allocations->map(fn ($allocation) => [
                    'unit_index' => $allocation['unit_index'],
                    'filled' => true,
                    'serial_number' => $allocation['serial_number']?->serial_number,
                    'sn_status' => $allocation['serial_number']?->status,
                    'batch_quantity' => $allocation['quantity'],
                    'link_id' => $allocation['link_id'],
                ])->all();

                if ($covered < $quantity) {
                    $slots[] = [
                        'unit_index' => $slots ? (max(array_column($slots, 'unit_index')) + 1) : 1,
                        'filled' => false,
                        'serial_number' => null,
                        'sn_status' => null,
                        'batch_quantity' => $quantity - $covered,
                        'link_id' => null,
                    ];
                    $allComplete = false;
                }

                $totalRequired += $quantity;
                $totalFilled += min($covered, $quantity);

                $productId = (int) $item->product_id;
                if (! isset($groups[$productId])) {
                    $groups[$productId] = [
                        'product_id' => $productId,
                        'product_name' => $item->product->name ?? 'Unknown Product',
                        'category_name' => $item->product?->productCategory?->name,
                        'quantity' => 0.0,
                        'required' => 0,
                        'filled' => 0,
                        'slots' => [],
                        'batch' => true,
                    ];
                }

                $groups[$productId]['quantity'] += (float) ($item->quantity_requested ?? 1);
                $groups[$productId]['required'] += $quantity;
                $groups[$productId]['filled'] += min($covered, $quantity);

                foreach ($slots as $slot) {
                    $groups[$productId]['slots'][] = array_merge($slot, ['item_id' => (int) $item->id]);
                }

                continue;
            }

            if ($links->isEmpty() && $item->serial_number_id && $item->serialNumber) {
                // Legacy row written before the pivot table existed.
                $slots = [[
                    'unit_index' => 1,
                    'filled' => true,
                    'serial_number' => $item->serialNumber->serial_number,
                    'sn_status' => $item->serialNumber->status,
                ]];
            } else {
                $slots = $links->map(fn ($link) => [
                    'unit_index' => (int) $link->unit_index,
                    'filled' => true,
                    'serial_number' => $link->serialNumber?->serial_number,
                    'sn_status' => $link->serialNumber?->status,
                ])->all();
            }

            $filled = count($slots);

            // Pad out the slots this row still owes, so empty ones are clickable targets.
            $nextIndex = $filled > 0 ? (max(array_column($slots, 'unit_index')) + 1) : 1;
            for ($i = $filled; $i < $required; $i++) {
                $slots[] = [
                    'unit_index' => $nextIndex++,
                    'filled' => false,
                    'serial_number' => null,
                    'sn_status' => null,
                ];
            }

            if ($required > 0 && $filled < $required) {
                $allComplete = false;
            }

            $totalRequired += $required;
            $totalFilled += min($filled, $required);

            $productId = (int) $item->product_id;

            if (! isset($groups[$productId])) {
                $groups[$productId] = [
                    'product_id' => $productId,
                    'product_name' => $item->product->name ?? 'Unknown Product',
                    'category_name' => $item->product?->productCategory?->name,
                    'quantity' => 0.0,
                    'required' => 0,
                    'filled' => 0,
                    'slots' => [],
                ];
            }

            $groups[$productId]['quantity'] += (float) ($item->quantity_requested ?? 1);
            $groups[$productId]['required'] += $required;
            $groups[$productId]['filled'] += $filled;

            foreach ($slots as $slot) {
                // The slot carries its own row: "Ganti"/"Pilih" still targets one exact
                // issuing item even though the line above it covers several.
                $groups[$productId]['slots'][] = array_merge($slot, ['item_id' => (int) $item->id]);
            }
        }

        $rows = array_values(array_map(function ($group) {
            $group['optional'] = $group['required'] === 0;
            $group['complete'] = $group['required'] === 0 || $group['filled'] >= $group['required'];

            // Waiting slots last, so the filled ones read as a list of what is done.
            usort($group['slots'], function ($a, $b) {
                if ($a['filled'] !== $b['filled']) {
                    return $a['filled'] ? -1 : 1;
                }

                return [$a['item_id'], $a['unit_index']] <=> [$b['item_id'], $b['unit_index']];
            });

            return $group;
        }, $groups));

        // Rows still waiting float to the top: the operator always sees what is left.
        usort($rows, function ($a, $b) {
            if ($a['complete'] !== $b['complete']) {
                return $a['complete'] ? 1 : -1;
            }

            return strcmp($a['product_name'], $b['product_name']);
        });

        return [
            'rows' => $rows,
            'total_required' => $totalRequired,
            'total_filled' => $totalFilled,
            'all_complete' => $allComplete,
        ];
    }

    private function normalizeProductBrandLine(?string $brandLine): ?string
    {
        $normalized = trim(strtolower((string) $brandLine));

        return $normalized !== '' ? preg_replace('/\s+/', ' ', $normalized) : null;
    }


    /**
     * Get candidate products for replacement (same brand line, includes all sizes/stock status)
     */
    public function getReplacementCandidates(Request $request)
    {
        try {
            $packagingSizeId = $request->packaging_size_id;
            $brandLine = $request->brand_line;
            $warehouseId = $request->warehouse_id;

            if (!$brandLine || !$warehouseId) {
                return response()->json(['status' => 'error', 'message' => 'Missing required parameters.']);
            }

            $normalizedBrandLine = $this->normalizeProductBrandLine($brandLine);
            if (!$normalizedBrandLine) {
                return response()->json(['status' => 'error', 'message' => 'Brand line produk saat ini kosong. Change aroma tidak bisa diproses karena rawan cross brand line.']);
            }

            $products = \App\Models\MasterProduct::where('is_active', true)
                ->whereRaw('LOWER(TRIM(brand_line)) = ?', [$normalizedBrandLine])
                ->when($packagingSizeId, function ($query) use ($packagingSizeId) {
                    $query->where('packaging_size_id', $packagingSizeId);
                })
                ->with(['productType', 'productCategory', 'warehouseProducts' => function($q) use ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                }])
                ->get()
                ->filter(function($product) {
                    $isUnit = (bool) ($product->productCategory?->is_unit ?? $product->productType?->is_unit ?? false);

                    return !$isUnit;
                })
                ->map(function($product) {
                    $quantity = $product->warehouseProducts->first()->quantity ?? 0;

                    $isSelectable = $quantity > 0;

                    return [
                        'id' => $product->id,
                        'name' => $product->name,
                        'stock' => $quantity,
                        'is_selectable' => $isSelectable,
                        'reason' => $isSelectable ? null : 'Stok Kosong'
                    ];
                });

            return response()->json([
                'status' => 'success',
                'data' => $products
            ]);

        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /**
     * Add an item to an existing inventory issuing
     */
    public function addItem(Request $request, $id)
    {
        try {
            $request->validate([
                'product_id' => 'required|exists:master_products,id',
                'quantity' => 'required|numeric|min:0.01',
                'serial_number_id' => 'nullable|exists:serial_numbers,id',
                'remarks' => 'nullable|string|max:255'
            ]);

            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($id);

            if ($issuing->status === 'sent' || $issuing->status === 'received') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot add items to completed or sent issuing.'
                ], 403);
            }

            if ($request->serial_number_id) {
                $sn = \App\Models\SerialNumber::whereKey($request->serial_number_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $sn->master_product_id !== (int) $request->product_id) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Serial Number tidak sesuai dengan produk yang ditambahkan.'
                    ], 422);
                }

                if (!in_array($sn->status, ['ready', 'available'], true)) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => "Serial Number {$sn->serial_number} status tidak ready (Status: {$sn->status_text})."
                    ], 422);
                }

                $serialLinkService = app(SerialNumberIssuingLinkService::class);
                if ($serialLinkService->requiresExclusiveLink($sn)) {
                    $serialLinkService->releaseStaleLinks($sn, null, Auth::id());

                    $reservedItem = $this->findActiveIssuingItemUsingSerial($sn->id);
                    if ($reservedItem) {
                        DB::rollBack();
                        return response()->json([
                            'status' => 'error',
                            'message' => "Serial Number {$sn->serial_number} masih dipakai di Inventory Issuing {$reservedItem->inventoryIssuing?->issuing_number}. Tidak bisa dipakai di dua WI yang masih disiapkan."
                        ], 422);
                    }
                }
            }

            $item = $issuing->items()->create([
                'product_id' => $request->product_id,
                'quantity_requested' => $request->quantity,
                'serial_number_id' => $request->serial_number_id,
                'notes' => $request->remarks,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Item added successfully.',
                'data' => $item->load('product')
            ]);

        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to add item: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete an item from an existing inventory issuing
     */
    public function deleteItem($issuingId, $itemId)
    {
        return $this->deleteManualIssuingItems($issuingId, [(int) $itemId]);
    }

    /**
     * Hapus beberapa item sekaligus (checkbox "Delete Selected" di tab Products).
     */
    public function deleteItems(Request $request, $issuingId)
    {
        $itemIds = collect((array) $request->input('item_ids', []))
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($itemIds)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pilih minimal satu data yang ingin dihapus.',
            ], 422);
        }

        return $this->deleteManualIssuingItems($issuingId, $itemIds);
    }

    /**
     * Item hanya boleh dihapus dari Manual Inventory Issuing yang masih Un Prepare
     * (pending/draft). Issuing dari Material Assign mengikuti Material Issue-nya.
     *
     * Status SN tidak disentuh: scan SN selama pending tidak mengubah status SN
     * (tetap ready), jadi tidak ada yang perlu dikembalikan. Tautan SN di
     * inventory_issuing_item_serials dihapus eksplisit (FK-nya juga ON DELETE CASCADE).
     */
    private function deleteManualIssuingItems($issuingId, array $itemIds)
    {
        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::findOrFail($issuingId);

            if (! $issuing->itemsEditableManually()) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Item hanya bisa dihapus pada Manual Inventory Issuing yang masih berstatus Un Prepare (pending/draft).',
                ], 403);
            }

            $items = \App\Models\InventoryIssuingItem::where('inventory_issuing_id', $issuing->id)
                ->whereIn('id', $itemIds)
                ->get();

            if ($items->count() !== count(array_unique($itemIds))) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Data item tidak ditemukan pada issuing ini. Muat ulang halaman lalu coba lagi.',
                ], 404);
            }

            $hasSerialLinkTable = \Illuminate\Support\Facades\Schema::hasTable('inventory_issuing_item_serials');
            foreach ($items as $item) {
                if ($hasSerialLinkTable) {
                    $item->serialLinks()->delete();
                }
                $item->delete();
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => $items->count() > 1
                    ? "{$items->count()} item berhasil dihapus."
                    : 'Item berhasil dihapus.',
                'data' => ['deleted_ids' => $items->pluck('id')->values()],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Inventory issuing tidak ditemukan.',
            ], 404);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menghapus item: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Ubah qty item Manual Inventory Issuing (pending/draft). Qty tidak boleh lebih
     * kecil dari jumlah SN yang sudah terhubung ke item itu. Slot SN mengikuti qty
     * dengan sendirinya: produk unit butuh 1 SN per qty (requiredSerialCount), jadi
     * menaikkan qty menambah slot kosong yang wajib di-scan sebelum Ready to Issue.
     */
    public function updateItemQty(Request $request, $issuingId, $itemId)
    {
        $quantity = $request->input('quantity');
        if (! is_numeric($quantity) || (float) $quantity != (int) $quantity || (int) $quantity < 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Qty harus berupa angka bulat lebih dari 0.',
            ], 422);
        }
        $quantity = (int) $quantity;

        try {
            DB::beginTransaction();

            $issuing = InventoryIssuing::lockForUpdate()->findOrFail($issuingId);

            if (! $issuing->itemsEditableManually()) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Qty hanya bisa diubah pada Manual Inventory Issuing yang masih berstatus Un Prepare (pending/draft).',
                ], 403);
            }

            $item = \App\Models\InventoryIssuingItem::with(['product.productCategory', 'product.productType', 'serialLinks'])
                ->where('inventory_issuing_id', $issuing->id)
                ->findOrFail($itemId);

            // Jumlah SN yang sudah terhubung: pivot, atau kolom lama serial_number_id
            // untuk baris yang ditulis sebelum pivot ada.
            $linkedSerialCount = $item->serialLinks->count();
            if ($linkedSerialCount === 0 && $item->serial_number_id) {
                $linkedSerialCount = 1;
            }

            if ($quantity < $linkedSerialCount) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => "Qty tidak boleh lebih kecil dari jumlah Serial Number yang sudah di-scan ({$linkedSerialCount} SN). Hapus item ini lalu tambahkan ulang jika qty memang harus dikurangi.",
                ], 422);
            }

            if ($item->usesBatchSerial()) {
                $allocatedBatchQuantity = (int) $item->serialLinks->whereNotNull('quantity')->sum('quantity');
                if ($quantity < $allocatedBatchQuantity) {
                    DB::rollBack();

                    return response()->json([
                        'status' => 'error',
                        'message' => "Qty tidak boleh lebih kecil dari jumlah botol yang sudah dialokasikan ke batch Serial Number ({$allocatedBatchQuantity}). Ubah jumlah per batch di tab Serial Number terlebih dahulu.",
                    ], 422);
                }
            }

            $updateData = [
                'quantity_requested' => $quantity,
                'updated_by' => Auth::id(),
            ];
            if ($item->unit_price !== null) {
                $updateData['total_price'] = (float) $item->unit_price * $quantity;
            }
            $item->update($updateData);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Qty berhasil diperbarui.',
                'data' => [
                    'id' => $item->id,
                    'quantity' => (int) $item->quantity_requested,
                    'required_serial_count' => $item->requiredSerialCount(),
                    'linked_serial_count' => $linkedSerialCount,
                ],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Data item tidak ditemukan pada issuing ini.',
            ], 404);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengubah qty: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Change aroma of an issuing item
     */
    public function changeAroma(Request $request, $itemId)
    {
        $request->validate([
            'new_product_id' => 'required|exists:master_products,id',
            'quantity' => 'required|numeric|min:0.01',
            'change_reason' => 'nullable|string'
        ]);

        DB::beginTransaction();
        try {
            $item = \App\Models\InventoryIssuingItem::with('inventoryIssuing', 'product.productType', 'product.productCategory')->findOrFail($itemId);
            $issuing = $item->inventoryIssuing;

            // 1. Validation
            if (in_array($issuing->status, ['sent', 'received', 'cancelled'], true)) {
                throw new \Exception("Cannot change aroma after issuing has been finalized/sent.");
            }

            // Check if Item is a Unit (Machine) - Restriction
            if ($item->product->productCategory?->is_unit ?? $item->product->productType?->is_unit ?? false) {
                throw new \Exception("Cannot change aroma for Unit items (Machines). This feature is for Aromas/Refills only.");
            }

            $newProduct = MasterProduct::with('productType', 'productCategory')->findOrFail($request->new_product_id);

            // Ensure New Product is also NOT a Unit
            if ($newProduct->productCategory?->is_unit ?? $newProduct->productType?->is_unit ?? false) {
                throw new \Exception("Selected new product is a Unit. Please select an Aroma/Refill.");
            }

            // Check Brand Line & Size. Aroma/refill may change variant/stock source,
            // but it must stay in the same commercial brand line.
            $currentBrandLine = $this->normalizeProductBrandLine($item->product->brand_line ?? null);
            $newBrandLine = $this->normalizeProductBrandLine($newProduct->brand_line ?? null);
            if (!$currentBrandLine || !$newBrandLine) {
                throw new \Exception('Brand Line produk tidak lengkap. Aroma tidak boleh diganti sebelum brand line produk lama dan baru valid.');
            }

            if ($currentBrandLine !== $newBrandLine) {
                throw new \Exception(sprintf(
                    'Brand Line mismatch. Aroma tidak boleh pindah brand line dari %s ke %s.',
                    $item->product->brand_line ?: '-',
                    $newProduct->brand_line ?: '-'
                ));
            }

            if ($item->product->packaging_size_id != $newProduct->packaging_size_id) {
                throw new \Exception("Packaging Size mismatch.");
            }
            
            // Check Quantity
            if ($request->quantity > $item->quantity_requested) {
                throw new \Exception("Quantity cannot exceed current item quantity.");
            }

            $oldProductId = $item->product_id;
            $oldProductName = $item->product->name;

            // Check Stock
            $stock = \App\Models\WarehouseProduct::where('warehouse_id', $issuing->warehouse_id)
                ->where('master_product_id', $newProduct->id)
                ->value('quantity');
            
            if ($stock < $request->quantity) {
                throw new \Exception("Insufficient stock for new aroma.");
            }

            // 2. Resolve Contract
        $jobSchedule = \App\Models\JobSchedule::where('job_number', $issuing->reference_no)->first();
        
        // MOM: Fallback logic - if Reference No is a Material Issue number
        if (!$jobSchedule) {
            $materialIssue = \App\Models\MaterialIssue::where('issue_number', $issuing->reference_no)->first();
            if ($materialIssue) {
                // Get JobSchedule from the first related JAMI
                $jami = $materialIssue->jobAssignMaterialIssues->first();
                if ($jami) {
                    $jobSchedule = $jami->getJobSchedule();
                }
            }
        }

        if (!$jobSchedule) {
             throw new \Exception("Cannot verify Contract. Issuing Reference No ({$issuing->reference_no}) must match a Job Number or Material Issue Number.");
        }    
            
            $jobSchedule->loadMissing([
                'jobAdvice.contract',
                'jobAdvice.quotation',
                'jobAdvice.rooms.quotationRoom',
                'jobAdvice.rooms.contractRoom.room',
                'jobScheduleRooms',
            ]);

            $jobAdvice = $jobSchedule->jobAdvice;
            if (!$jobAdvice) {
                throw new \Exception("Job linked to this issuing has no valid Job Advice.");
            }

            $roomName = trim((string) ($item->room_name ?: $jobSchedule->room_name));
            $roomId = $jobSchedule->room_id;
            if (!$roomId && $roomName) {
                $roomId = $jobSchedule->jobScheduleRooms
                    ->first(fn ($room) => trim(strtolower((string) $room->room_name)) === trim(strtolower($roomName)))
                    ?->room_id;
            }

            // A job's own JobAdvice may not carry a contract_id yet (e.g. an Install Free job
            // advice created before signing), even though the underlying Quotation already has
            // a Contract via a different JobAdvice (e.g. a later CSR/service job). Without this
            // fallback, changing aroma from the IF side would silently skip the AromaChange audit
            // trail and miss syncing already-issued Material Issues on the CSR side of the same room.
            $contract = $jobAdvice->contract
                ?: ($jobAdvice->quotation_id ? \App\Models\Contract::where('quotation_id', $jobAdvice->quotation_id)->first() : null);
            $contractRoom = null;
            if ($contract) {
                $contractRoomQuery = \App\Models\ContractRoom::where('contract_id', $contract->id);
                if ($roomId) {
                    $contractRoomQuery->where('room_id', $roomId);
                } elseif ($roomName) {
                    $contractRoomQuery->whereHas('room', function ($query) use ($roomName) {
                        $query->whereRaw('LOWER(TRIM(room_name)) = ?', [strtolower($roomName)]);
                    });
                }

                $contractRoom = $contractRoomQuery->first();

                if (!$contractRoom) {
                    throw new \Exception("Contract Room not found for this Job.");
                }
            }

            // 3. Perform Split
            // Reduce old item
            $remainQty = $item->quantity_requested - $request->quantity;
            if ($remainQty > 0) {
                // Sync quantity_issued as well
                $item->update([
                    'quantity_requested' => $remainQty,
                    'quantity_issued' => $remainQty
                ]);
            } else {
                $item->delete(); // Full swap
            }

            // Create new item
            $newItem = \App\Models\InventoryIssuingItem::create([
                'inventory_issuing_id' => $issuing->id,
                'job_assign_schedule_id' => $item->job_assign_schedule_id, // MOM: Carry over assignment ID for mobile sync
                'room_name' => $item->room_name,
                'product_id' => $newProduct->id,
                'quantity_requested' => $request->quantity,
                'quantity_issued' => $request->quantity, // Sync quantity_issued
                'unit_price' => $newProduct->unit_price ?? 0,
                'notes' => 'Aroma Changed from ' . $oldProductName . '. ' . ($request->change_reason ?? ''),
                'created_by' => Auth::id()
            ]);

            // Stock is only posted once WI is Ready (processed). Pending WI edits only
            // change the preparation document; Ready WI edits must rebalance stock.
            if ($issuing->status === 'processed') {
                $oldMasterProduct = \App\Models\MasterProduct::find($oldProductId);
                $oldWarehouseStock = \App\Models\WarehouseProduct::firstOrCreate(
                    [
                        'warehouse_id' => $issuing->warehouse_id,
                        'master_product_id' => $oldProductId,
                    ],
                    [
                        'quantity' => 0,
                        'minimum_stock' => $oldMasterProduct->minimum_stock ?? 0,
                        'maximum_stock' => $oldMasterProduct->maximum_stock ?? 0,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]
                );
                $oldWarehouseStock->increment('quantity', $request->quantity);

                $newWarehouseStock = \App\Models\WarehouseProduct::where('warehouse_id', $issuing->warehouse_id)
                    ->where('master_product_id', $newProduct->id)
                    ->lockForUpdate()
                    ->first();

                if (!$newWarehouseStock || $newWarehouseStock->quantity < $request->quantity) {
                    throw new \Exception("Insufficient stock for new aroma.");
                }

                $newWarehouseStock->decrement('quantity', $request->quantity);
            }

            if ($contract && $contractRoom) {
                // 4. Create and Approve Aroma Change for contract-based jobs.
                 $aromaChange = \App\Models\AromaChange::create([
                    'change_number' => \App\Models\AromaChange::generateChangeNumber($contract),
                    'contract_id' => $contract->id,
                    'building_id' => $contractRoom->room->building_id,
                    'unit_id' => $contract->unit_id ?? null, // MOM fixes 0 to null for FK constraint
                    'room_id' => $roomId,
                    'contract_room_id' => $contractRoom->id,
                    
                    'previous_aroma_code' => $item->product->product_code, 
                    'previous_aroma_name' => $item->product->name, 
                    'previous_product_type_id' => $item->product->product_type_id, 
                    'previous_product_category_id' => $item->product->product_category_id, 
                    'previous_product_id' => $item->product_id, // Added for precise product tracking
                    
                    'new_aroma' => $newProduct->variant_name ?? $newProduct->name,
                    'new_aroma_code' => $newProduct->variant ?? $newProduct->product_code,
                    'new_aroma_name' => $newProduct->variant_name ?? $newProduct->name,
                    'new_product_type_id' => $newProduct->product_type_id,
                    'new_product_category_id' => $newProduct->product_category_id,
                    'new_product_id' => $newProduct->id, // Added for precise product tracking
                    
                    'change_reason' => $request->change_reason ?? 'Warehouse Issuing Change',
                    'status' => \App\Models\AromaChange::STATUS_APPROVED, // Auto-approve
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                    'requested_by' => Auth::id(),
                    'created_by' => Auth::id(),
                    'approval_notes' => 'Auto-approved via Warehouse Issuing Change'
                ]);
                
                // 5. Apply Change (Update ContractRoom/Quotation/MaterialIssue)
                // Note: applyChange now handles synchronization to MaterialIssueItem automatically
                $aromaChange->applyChange(Auth::id());
            } else {
                // Install Free / quotation-based jobs may not have a contract yet.
                // Keep the operational documents in sync without forcing an AromaChange contract record.
                $quotationRoom = $jobAdvice->rooms
                    ->first(function ($jaRoom) use ($roomId, $roomName) {
                        $qr = $jaRoom->quotationRoom;
                        if (!$qr) {
                            return false;
                        }

                        if ($roomId && (int) $qr->room_id === (int) $roomId) {
                            return true;
                        }

                        return $roomName && trim(strtolower((string) $qr->room_name)) === trim(strtolower($roomName));
                    })
                    ?->quotationRoom;

                if ($quotationRoom) {
                    $quotationRoom->update([
                        'aroma_product_id' => $newProduct->id,
                        'aroma_variant' => $newProduct->variant_name ?? $newProduct->name,
                        'updated_by' => Auth::id(),
                    ]);
                }

                // Record this direct swap in the Aroma Switching history too, even though
                // there's no Contract yet, so it isn't invisible to that audit trail.
                \App\Models\AromaChange::create([
                    'change_number' => \App\Models\AromaChange::generateChangeNumber(null, strtok($jobSchedule->job_number ?: '', '-')),
                    'contract_id' => null,
                    'building_id' => $quotationRoom?->room?->building_id,
                    'room_id' => $roomId,

                    'previous_aroma_code' => $item->product->product_code,
                    'previous_aroma_name' => $item->product->name,
                    'previous_product_type_id' => $item->product->product_type_id,
                    'previous_product_category_id' => $item->product->product_category_id,
                    'previous_product_id' => $oldProductId,

                    'new_aroma' => $newProduct->variant_name ?? $newProduct->name,
                    'new_aroma_code' => $newProduct->variant ?? $newProduct->product_code,
                    'new_aroma_name' => $newProduct->variant_name ?? $newProduct->name,
                    'new_product_type_id' => $newProduct->product_type_id,
                    'new_product_category_id' => $newProduct->product_category_id,
                    'new_product_id' => $newProduct->id,

                    'change_reason' => $request->change_reason ?? 'Warehouse Issuing Change (Quotation/Free-Install)',
                    'status' => \App\Models\AromaChange::STATUS_COMPLETED,
                    'applied_by' => Auth::id(),
                    'applied_at' => now(),
                    'requested_by' => Auth::id(),
                    'created_by' => Auth::id(),
                    'approval_notes' => 'Auto-completed via Warehouse Issuing Change (no Contract yet)',
                ]);

                // Sync ALL matching MaterialIssueItem rows for this job/room, not just the one
                // tied to the specific InventoryIssuingItem, so already-issued MIs created from a
                // different JobAssignSchedule for the same room still pick up the new aroma.
                $jobAssignScheduleIds = \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
                    ->pluck('id');

                $materialIssueItems = \App\Models\MaterialIssueItem::whereIn('job_assign_schedule_id', $jobAssignScheduleIds)
                    ->where('product_id', $oldProductId)
                    ->when($roomName, function ($query) use ($roomName) {
                        $query->whereRaw('LOWER(TRIM(room_name)) = ?', [strtolower($roomName)]);
                    })
                    ->whereHas('materialIssue', function ($query) {
                        $query->whereIn('status', ['pending', 'approved', 'issued']);
                    })
                    ->get();

                foreach ($materialIssueItems as $materialIssueItem) {
                    if ($remainQty > 0) {
                        $materialIssueItem->update([
                            'quantity' => $remainQty,
                            'updated_by' => Auth::id(),
                        ]);

                        \App\Models\MaterialIssueItem::create([
                            'material_issue_id' => $materialIssueItem->material_issue_id,
                            'job_assign_schedule_id' => $materialIssueItem->job_assign_schedule_id,
                            'product_id' => $newProduct->id,
                            'room_name' => $materialIssueItem->room_name,
                            'quantity' => $request->quantity,
                            'convert' => $materialIssueItem->convert,
                            'bom_quantity' => $newProduct->bom_quantity ?? $materialIssueItem->bom_quantity,
                            'unit_price' => $newProduct->unit_price ?? $materialIssueItem->unit_price,
                            'total_price' => ($newProduct->unit_price ?? $materialIssueItem->unit_price ?? 0) * $request->quantity,
                            'notes' => trim(($materialIssueItem->notes ? $materialIssueItem->notes . "\n" : '') . "Aroma changed from {$oldProductName} to {$newProduct->name}."),
                            'is_copied' => $materialIssueItem->is_copied,
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]);
                    } else {
                        $materialIssueItem->update([
                            'product_id' => $newProduct->id,
                            'quantity' => $request->quantity,
                            'bom_quantity' => $newProduct->bom_quantity ?? $materialIssueItem->bom_quantity,
                            'unit_price' => $newProduct->unit_price ?? $materialIssueItem->unit_price,
                            'total_price' => ($newProduct->unit_price ?? $materialIssueItem->unit_price ?? 0) * $request->quantity,
                            'notes' => trim(($materialIssueItem->notes ? $materialIssueItem->notes . "\n" : '') . "Aroma changed from {$oldProductName} to {$newProduct->name}."),
                            'updated_by' => Auth::id(),
                        ]);
                    }
                }

                \Log::info('Change aroma applied for quotation/free-install job without contract.', [
                    'inventory_issuing_id' => $issuing->id,
                    'inventory_issuing_item_id' => $newItem->id,
                    'job_schedule_id' => $jobSchedule->id,
                    'job_number' => $jobSchedule->job_number,
                    'room_name' => $roomName,
                    'old_product_id' => $oldProductId,
                    'new_product_id' => $newProduct->id,
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => $contract
                    ? 'Aroma changed, Contract updated, and Job Schedule synced.'
                    : 'Aroma changed for this free-install/quotation job and issuing synced.'
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * MOM9: Sync JobSchedule status to 'barang_siap_diambil' when inventory is ready/issued
     */
    private function syncJobScheduleStatus($issuing)
    {
        try {
            (new \App\Services\Warehouse\InventoryIssuingService())->syncJobScheduleStatus($issuing);
        } catch (\Exception $e) {
            \Log::error("CRITICAL SYNC ERROR for Issuing ID {$issuing->id}: " . $e->getMessage());
        }
    }
    /**
     * Get Team Members for Dropdown (Includes Head Team)
     */
    public function getTeamMembers(\App\Models\Team $team)
    {
        // Get Head Team
        $head = $team->teamHead()->select('users.id', 'users.name')->first();
        
        // Get Members
        $members = $team->users()
            ->select('users.id', 'users.name')
            ->orderBy('users.name')
            ->get();
            
        // Combine and Unique
        $all = collect();
        if ($head) {
            $all->push($head);
        }
        
        foreach ($members as $member) {
            // Avoid duplicate if head is also a member
            if (!$all->contains('id', $member->id)) {
                $all->push($member);
            }
        }
        
        return response()->json([
            'status' => 'success',
            'data' => $all->sortBy('name')->values()
        ]);
    }
}
