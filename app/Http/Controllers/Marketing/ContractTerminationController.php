<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\ContractTermination;
use App\Models\Contract;
use App\Models\MasterOption;
use App\Models\OptionDetail;
use App\Models\JobSchedule;
use App\Services\DocumentNumberService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ContractTerminationController extends Controller
{
    use \App\Http\Traits\AccessControlFilterTrait;

    protected $documentNumberService;

    public function __construct(DocumentNumberService $documentNumberService)
    {
        $this->documentNumberService = $documentNumberService;
    }

    private function shouldCreateRemoveJobForContractRoom(\App\Models\ContractRoom $contractRoom, ?Contract $contract = null, ?int $buildingId = null): bool
    {
        $rentalType = strtolower(trim((string) ($contractRoom->rental_product?->rental_type ?? '')));

        if ($rentalType === 'refill_only') {
            return false;
        }

        return $this->activeOnWallUnitExistsForContractRoom($contractRoom, $contract, $buildingId);
    }

    /**
     * QA 29 Nov 2026 (BLP-CA/26-11/0004): satu ruangan kontrak bisa memegang lebih dari satu
     * rental (contract_rentals per room_id). Dulu hanya rental pertama yang dicek, sehingga unit
     * rental kedua (Ruang-2 rental 381, Ruang-5 rental 386 di belakang rental refill-only) tidak
     * pernah dibuatkan job Remove. Kembalikan semua rental ruangan ini.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\MasterRental>
     */
    private function rentalsForContractRoom(\App\Models\ContractRoom $contractRoom)
    {
        $rentals = \App\Models\ContractRental::where('contract_id', $contractRoom->contract_id)
            ->where('room_id', $contractRoom->room_id)
            ->with('masterRental')
            ->get()
            ->pluck('masterRental')
            ->filter()
            ->unique('id')
            ->values();

        if ($rentals->isEmpty() && $contractRoom->rental_product) {
            $rentals = collect([$contractRoom->rental_product]);
        }

        return $rentals;
    }

    /** Gedung ruangan itu sendiri — satu kontrak bisa mencakup ruangan di beberapa gedung. */
    private function buildingIdForContractRoom(\App\Models\ContractRoom $contractRoom, ?int $fallbackBuildingId): ?int
    {
        return $contractRoom->room?->building_id ?: $fallbackBuildingId;
    }

    private function activeOnWallUnitExistsForContractRoom(\App\Models\ContractRoom $contractRoom, ?Contract $contract = null, ?int $buildingId = null, ?int $rentalIdOverride = null): bool
    {
        $contract ??= $contractRoom->contract;
        $customerId = $contract?->customer_id;
        $roomId = $contractRoom->room_id;
        $rentalId = $rentalIdOverride ?: $contractRoom->rental_product?->id;

        if (! $customerId || ! $roomId || ! $rentalId) {
            return false;
        }

        $activeStatuses = ['active', 'installed', 'on_wall', 'on wall', 'onwall'];

        return \App\Models\UnitOnWall::query()
            ->where('customer_id', $customerId)
            ->when($buildingId, fn ($query) => $query->where('building_id', $buildingId))
            ->where('room_id', $roomId)
            ->where('rental_id', $rentalId)
            ->whereIn('status', $activeStatuses)
            ->where(function ($query) {
                $query->whereNotNull('serial_number_id')
                    ->orWhereNotNull('serial_number');
            })
            ->exists()
            || \App\Models\UnitOnWall::roomNeverHadUnit((int) $customerId, (int) $roomId);
    }

    private function findBlockingUnfinishedJobForTermination(Contract $contract): ?JobSchedule
    {
        return JobSchedule::findBlockingUnfinishedJob($contract->contract_number);
    }

    /**
     * Find the first removal job that still blocks rollback of a contract termination.
     * Unpost is only allowed when all generated remove jobs are back to a fresh state.
     */
    /** Job yang di-Terminate saat approve CT ini (dikenali dari catatannya) kembali ke New Job. */
    private function restoreTerminatedJobs(ContractTermination $contractTermination): int
    {
        return JobSchedule::where('status', 'terminated')
            ->where('notes', 'Terminated due to contract termination: ' . $contractTermination->termination_number)
            ->update(['status' => 'new_job', 'notes' => null, 'updated_by' => Auth::id()]);
    }

    private function findBlockingRemoveJob(ContractTermination $contractTermination): ?JobSchedule
    {
        $contract = $contractTermination->contract;

        if (!$contract) {
            return null;
        }

        return JobSchedule::where('contract_number', $contract->contract_number)
            ->whereIn('type', ['remove', 'remove_free', 'remove free'])
            ->where(function ($query) use ($contractTermination) {
                $query->where('reference_number', $contractTermination->termination_number)
                    ->orWhere('notes', 'like', '%' . $contractTermination->termination_number . '%');
            })
            ->where(function ($query) {
                $query->whereNotIn('status', ['new_job', 'scheduled', 'assigned', 'prepared', 'issued'])
                    ->orWhereNotNull('assigned_technician_id')
                    ->orWhereNotNull('ba_date')
                    ->orWhereHas('jobAssignSchedules', function ($assignmentQuery) {
                        $assignmentQuery->where('status', '!=', 'cancelled');
                    })
                    ->orWhereHas('jobScheduleRoomAssignments', function ($roomAssignmentQuery) {
                        $roomAssignmentQuery->where('status', '!=', 'cancelled')
                            ->whereNull('deleted_at');
                    });
            })
            ->first();
    }

    /**
     * QA 29 Nov 2026 (BLP-CA/26-11/0004): termination yang di-unpost lalu di-reject meninggalkan
     * job Remove berstatus New Job, dan job itu memblokir pembuatan Contract Termination baru
     * ("masih ada pekerjaan ... yang belum selesai"). Termination yang ditolak tidak akan
     * dijalankan, jadi job Remove-nya yang belum disentuh (masih New Job, belum di-assign, tanpa
     * BA) dihapus dan tautan ruangannya dilepas. Job yang sudah dikerjakan dibiarkan.
     */
    private function releaseFreshRemoveJobs(ContractTermination $contractTermination): int
    {
        $contract = $contractTermination->contract;
        if (! $contract) {
            return 0;
        }

        $jobs = JobSchedule::where('contract_number', $contract->contract_number)
            ->whereIn('type', ['remove', 'remove_free', 'remove free'])
            ->where(function ($query) use ($contractTermination) {
                $query->where('reference_number', $contractTermination->termination_number)
                    ->orWhere('notes', 'like', '%' . $contractTermination->termination_number . '%');
            })
            ->whereIn('status', ['new_job', 'scheduled'])
            ->whereNull('assigned_technician_id')
            ->whereNull('ba_date')
            ->whereDoesntHave('jobAssignSchedules', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->get();

        foreach ($jobs as $job) {
            \App\Models\JobAdviceRoom::where('remove_job_schedule_id', $job->id)
                ->update(['remove_job_schedule_id' => null]);
            $job->delete();
        }

        return $jobs->count();
    }

    /**
     * Display a listing of contract terminations
     */
    public function index(Request $request)
    {
        // QA 23 Nov: ikut Hirarki Data (dulu semua terminasi tampil ke semua user).
        $query = $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->with([
            'contract.customer',
            'requestedBy',
            'approvedBy',
            'createdBy',
            'updatedBy'
        ]);

        // Search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('termination_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('contract', function ($q2) use ($search) {
                        $q2->where('contract_number', 'like', "%{$search}%")
                            ->orWhereHas('customer', function ($q3) use ($search) {
                                $q3->where('name', 'like', "%{$search}%");
                                
                            });
                    });
            });
        }

        // Filter by status
        if ($request->filled('status')) {
            $status = $request->status;
            // Map waiting_for_approval to pending_approval for consistency with other modules
            if ($status === 'waiting_for_approval') {
                $status = 'pending_approval';
            }
            $query->where('status', $status);
        }

        // Filter by date range
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $terminations = $query->orderBy('created_at', 'desc')->paginateStd(25)->withQueryString();

        // Validasi Manual Cleanup: Cek apakah pengerjaan sudah berjalan
        foreach ($terminations as $t) {
            $t->is_unpostable = true;
            $t->unpostable_reason = '';

            if ($t->status === 'approved' && $t->contract) {
                $dirtyJob = $this->findBlockingRemoveJob($t);

                if ($dirtyJob) {
                    $t->is_unpostable = false;
                    $t->unpostable_reason = 'Job Remove (' . ($dirtyJob->job_number ?? 'tanpa nomor') . ') belum kembali ke New Job. Silakan unpost BA/job remove lalu unassign team sampai statusnya kembali New Job.';
                }
            }
        }

        // Statistics
        $statistics = [
            'total' => $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->count(),
            'draft' => $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->where('status', 'draft')->count(),
            'pending_approval' => $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->where('status', 'pending_approval')->count(),
            'approved' => $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->where('status', 'approved')->count(),
            'rejected' => $this->applyContractRelatedAccessControlFilter(ContractTermination::query(), null, 'contract', 'requested_by', true)->where('status', 'rejected')->count(),
        ];

        return view('marketing.contract-terminations.index', compact('terminations', 'statistics'));
    }

    /**
     * Get data for create modal
     */
    public function create()
    {
        // Get active contracts
        $contracts = Contract::with('customer')
            ->where('contract_status', 'active')
            ->whereHas('jobSchedules', function($q) {
                $q->whereNotNull('ba_date');
            })
            ->whereDoesntHave('terminations', function ($q) {
                $q->whereNotIn('status', [ContractTermination::STATUS_REJECTED, ContractTermination::STATUS_CANCELLED]);
            })
            ->orderBy('contract_number')
            ->get();

        // Get termination reasons from master options
        $masterOption = MasterOption::where('name', 'Termination Reason')->first();
        $reasons = [];
        if ($masterOption) {
            $reasons = OptionDetail::where('master_option_id', $masterOption->id)
                ->where('is_active', true)
                ->orderBy('option_name')
                ->get();
        }

        if (request()->expectsJson() || request()->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'contracts' => $contracts,
                    'reasons' => $reasons,
                    'current_user' => Auth::user(),
                ]
            ]);
        }

        return view('marketing.contract-terminations.create', compact('contracts', 'reasons'));
    }

    /**
     * Store a newly created contract termination
     */
    public function store(Request $request)
    {
        $request->validate([
            'contract_id' => 'required|exists:contracts,id',
            'reason' => 'required|string',
            'expected_termination_date' => 'required|date',
            'penalty_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $contract = Contract::lockForUpdate()->findOrFail($request->contract_id);

            $existingTermination = ContractTermination::openForContract($contract->id);
            if ($existingTermination) {
                DB::rollBack();
                $errorMsg = "Contract {$contract->contract_number} sudah punya Contract Terminate {$existingTermination->termination_number} ({$existingTermination->status_text}). Satu kontrak hanya boleh 1 Contract Terminate.";

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => 'error', 'message' => $errorMsg], 422);
                }

                return back()->with('error', $errorMsg);
            }

            // MOM14: Validation for unfinished jobs before creating Contract Termination.
            // Future service/check schedules may be intentionally stopped by this termination.
            $unfinishedJob = $this->findBlockingUnfinishedJobForTermination($contract);

            if ($unfinishedJob) {
                $errorMsg = "maaf job advice untuk referensi no {$contract->contract_number} tidak dapat di buat karena masih ada pekerjaan bernomor {$unfinishedJob->job_number} yang belum selesai";
                
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $errorMsg
                    ], 422);
                }
                
                return back()->with('error', $errorMsg);
            }
            // Pak Hengky 14 Des 2026: nomor terminate ikut kode kontrak (BDG), bukan cabang
            // building (SMG); job Remove-nya tetap ikut building.
            $terminationNumber = $this->documentNumberService->generate(
                'contract_termination',
                $this->contractBranchCode($contract),
                null,
                $contract->id
            );

            $termination = ContractTermination::create([
                'termination_number' => $terminationNumber,
                'contract_id' => $contract->id,
                'customer_id' => $contract->customer_id, // Auto-fill from contract
                'reason' => $request->reason,
                'expected_termination_date' => $request->expected_termination_date,
                'penalty_amount' => $request->penalty_amount,
                'notes' => $request->notes,
                'status' => 'draft',
                'requested_by' => Auth::id(),
                'requested_at' => now(),
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Contract termination created successfully.',
                    'data' => $termination->load('contract.customer')
                ]);
            }

            return redirect()->route('marketing.contract-terminations.show', $termination)
                ->with('success', 'Contract termination created successfully.');

        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Failed to create contract termination: ' . $e->getMessage());

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to create contract termination: ' . $e->getMessage()
                ], 500);
            }

            return back()->with('error', 'Failed to create contract termination: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified contract termination
     */
    public function show(ContractTermination $contractTermination)
    {
        $contractTermination->load([
            'contract.customer',
            'contract.billingGroups.buildings',
            'requestedBy',
            'approvedBy',
            'createdBy',
            'updatedBy'
        ]);

        // Validasi Manual Cleanup Status
        $contractTermination->is_unpostable = true;
        $contractTermination->unpostable_reason = '';

        if ($contractTermination->status === 'approved' && $contractTermination->contract) {
            $dirtyJob = $this->findBlockingRemoveJob($contractTermination);

            if ($dirtyJob) {
                $contractTermination->is_unpostable = false;
                $contractTermination->unpostable_reason = 'Job Remove (' . ($dirtyJob->job_number ?? 'tanpa nomor') . ') belum kembali ke New Job. Silakan unpost BA/job remove lalu unassign team sampai statusnya kembali New Job di menu Job Schedule.';
            }
        }

        return view('marketing.contract-terminations.show', compact('contractTermination'));
    }

    /**
     * Update the specified contract termination (only if draft)
     */
    public function update(Request $request, ContractTermination $contractTermination)
    {
        // Only allow update if status is draft
        if ($contractTermination->status !== 'draft') {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Can only update termination in draft status.'
                ], 400);
            }
            return back()->with('error', 'Can only update termination in draft status.');
        }

        $request->validate([
            'reason' => 'required|string',
            'expected_termination_date' => 'nullable|date',
            'penalty_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $contractTermination->update([
                'reason' => $request->reason,
                'expected_termination_date' => $request->expected_termination_date ?? $contractTermination->expected_termination_date,
                'penalty_amount' => $request->penalty_amount,
                'notes' => $request->notes,
                'updated_by' => Auth::id(),
            ]);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Contract termination updated successfully.',
                    'data' => $contractTermination
                ]);
            }

            return redirect()->route('marketing.contract-terminations.show', $contractTermination)
                ->with('success', 'Contract termination updated successfully.');

        } catch (\Exception $e) {
            Log::error('Failed to update contract termination: ' . $e->getMessage());

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to update contract termination: ' . $e->getMessage()
                ], 500);
            }

            return back()->with('error', 'Failed to update contract termination: ' . $e->getMessage());
        }
    }

    /**
     * Submit for approval
     */
    public function submitForApproval(ContractTermination $contractTermination)
    {
        if ($contractTermination->status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Can only submit draft termination for approval.'
            ], 400);
        }

        try {
            $contractTermination->update([
                'status' => 'pending_approval',
                'updated_by' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Contract termination submitted for approval.'
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to submit contract termination: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to submit contract termination: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve contract termination
     */
    public function approve(Request $request, ContractTermination $contractTermination)
    {
        // Check permission using canApprove (checks permission checkbox first)
        $user = Auth::user();
        
        if (!$user->canApprove('contract_terminations')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk approve Contract Termination. Pastikan role Anda memiliki permission "Approve" untuk Contract Terminations.'
            ], 403);
        }

        if ($contractTermination->status !== 'pending_approval') {
            return response()->json([
                'status' => 'error',
                'message' => 'Can only approve termination in pending approval status.'
            ], 400);
        }

        $request->validate([
            'approval_notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            // Update termination status
            $contractTermination->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'approval_notes' => $request->approval_notes,
                'updated_by' => Auth::id(),
            ]);

            // Update contract status to terminated
            $contract = $contractTermination->contract;
            $contract->update([
                'status' => 'terminated',
                'contract_status' => 'terminated',
                'updated_by' => Auth::id(),
            ]);

            // Get all JobAdvice IDs for this contract 
            $jobAdviceIds = \App\Models\JobAdvice::where('contract_id', $contract->id)->pluck('id');
            
            // Terminate all pending/in-progress job schedules
            $terminatedJobCount = 0;
            if ($jobAdviceIds->isNotEmpty()) {
                // Exclude type 'remove': those are the termination's own generated jobs
                // (created below) and must not be force-terminated here, otherwise a
                // repeated/duplicate approve() call retroactively terminates the remove
                // job that a prior call just created.
                $terminatedJobCount = JobSchedule::whereIn('job_advice_id', $jobAdviceIds)
                    ->where('type', '!=', 'remove')
                    ->whereNotIn('status', ['completed', 'cancelled', 'done_job', 'terminated'])
                    ->update([
                        'status' => 'terminated',
                        'notes' => 'Terminated due to contract termination: ' . $contractTermination->termination_number,
                        'updated_by' => Auth::id(),
                    ]);
            }

            // Also terminate jobs linked directly to contract (if any)
            $directTerminatedCount = JobSchedule::where('contract_number', $contract->contract_number)
                ->where('type', '!=', 'remove')
                ->whereNotIn('status', ['completed', 'cancelled', 'done_job', 'terminated'])
                ->update([
                    'status' => 'terminated',
                    'notes' => 'Terminated due to contract termination: ' . $contractTermination->termination_number,
                    'updated_by' => Auth::id(),
                ]);
            
            $terminatedJobCount += $directTerminatedCount;

            // Auto-generate Job Schedule type 'remove' only for rooms that have a physical unit.
            $contractRooms = \App\Models\ContractRoom::where('contract_id', $contract->id)->get();
            $removeJobsCreated = 0;
            $refillOnlyRoomsSkipped = 0;
            $roomsWithoutActiveUnitSkipped = 0;
            $processedRemoveKeys = [];
            
            // Get building ID from contract.
            // contracts has no building_id column, so this only ever resolved through the
            // quotation's survey - and a renewal quotation is allowed to have no survey.
            // job_schedules.building_id is NOT NULL, so approving the termination of such
            // a contract died on the insert (QA 5 Sep 2026, JKT-CT/26-09/0001). The rooms
            // being terminated know which building they are in.
            $buildingId = $contract->building_id;
            if (!$buildingId && $contract->quotation && $contract->quotation->survey) {
                $buildingId = $contract->quotation->survey->building_id;
            }
            if (!$buildingId) {
                $buildingId = $contractRooms
                    ->map(fn ($contractRoom) => $contractRoom->room?->building_id)
                    ->filter()
                    ->first();
            }

            foreach ($contractRooms as $contractRoom) {
                $rentalType = strtolower(trim((string) ($contractRoom->rental_product?->rental_type ?? '')));
                $removeKey = ($contractRoom->room_id ?: 'room-name:' . strtolower(trim((string) ($contractRoom->room?->room_name ?? ''))));

                if (isset($processedRemoveKeys[$removeKey])) {
                    continue;
                }

                // Guard against duplicate remove-job creation if approve() is ever
                // invoked more than once for the same termination (e.g. double submit).
                // Without this, a second run can spawn a second remove job for the same
                // room while the direct-terminate query above force-terminates the first.
                $existingRemoveJob = JobSchedule::where('type', 'remove')
                    ->where('contract_number', $contract->contract_number)
                    ->where('reference_number', $contractTermination->termination_number)
                    ->where('room_id', $contractRoom->room_id)
                    ->first();

                if ($existingRemoveJob) {
                    $processedRemoveKeys[$removeKey] = true;

                    Log::info('Skipping duplicate remove job creation for contract room during termination: remove job already exists', [
                        'termination_number' => $contractTermination->termination_number,
                        'contract_id' => $contract->id,
                        'contract_room_id' => $contractRoom->id,
                        'room_id' => $contractRoom->room_id,
                        'existing_job_schedule_id' => $existingRemoveJob->id,
                        'existing_job_number' => $existingRemoveJob->job_number,
                    ]);
                    continue;
                }

                // QA 29 Nov 2026 (BLP-CA/26-11/0004): cek unit per gedung ruangan itu sendiri dan
                // untuk SEMUA rental ruangan (bukan hanya rental pertama). Satu job Remove per
                // ruangan; setiap rental yang unitnya masih terpasang ikut ditautkan ke job itu.
                $roomBuildingId = $this->buildingIdForContractRoom($contractRoom, $buildingId);
                $roomRentals = $this->rentalsForContractRoom($contractRoom);
                $removableRentals = $roomRentals->filter(function ($rental) use ($contractRoom, $contract, $roomBuildingId) {
                    return strtolower(trim((string) ($rental->rental_type ?? ''))) !== 'refill_only'
                        && $this->activeOnWallUnitExistsForContractRoom($contractRoom, $contract, $roomBuildingId, (int) $rental->id);
                })->values();

                if ($removableRentals->isEmpty()) {
                    $allRefillOnly = $roomRentals->isNotEmpty() && $roomRentals->every(
                        fn ($rental) => strtolower(trim((string) ($rental->rental_type ?? ''))) === 'refill_only'
                    );
                    if ($allRefillOnly || ($roomRentals->isEmpty() && $rentalType === 'refill_only')) {
                        $refillOnlyRoomsSkipped++;
                        $skipMessage = 'Skipping remove job for refill-only contract room during termination';
                    } else {
                        $roomsWithoutActiveUnitSkipped++;
                        $skipMessage = 'Skipping remove job for contract room during termination because it has no removable active Unit On Wall';
                    }

                    Log::info($skipMessage, [
                        'termination_number' => $contractTermination->termination_number,
                        'contract_id' => $contract->id,
                        'contract_room_id' => $contractRoom->id,
                        'room_id' => $contractRoom->room_id,
                        'rental_type' => $rentalType,
                        'has_active_unit_on_wall' => false,
                    ]);
                    continue;
                }

                $processedRemoveKeys[$removeKey] = true;

                // Generate job number for remove
                $jobNumber = $this->documentNumberService->generate(
                    'remove',
                    null,
                    $roomBuildingId,
                    $contract->id
                );

                // Link to the JobAdvice room(s) that originally installed this room so the
                // job is visible in the mobile technician app, which requires
                // jobAdvice to render customer/room data (see JobController::getTodayJobs).
                // Topan 18 Des 2026 (MARS-CA/26-12/0009): hanya JA yang approved. Dulu ikut JA Remove
                // draft, lalu waktu JA draft itu dihapus job Remove CT ikut terhapus.
                $approvedJobAdvice = fn ($jobAdvice) => $jobAdvice->where('status', 'approved');
                $jobAdviceRooms = $removableRentals
                    ->map(fn ($rental) => \App\Models\JobAdviceRoom::where('contract_room_id', $contractRoom->id)
                        ->whereNull('deleted_at')
                        ->whereHas('jobAdvice', $approvedJobAdvice)
                        ->where('rental_product_id', $rental->id)
                        ->latest('id')
                        ->first())
                    ->filter()
                    ->unique('id')
                    ->values();
                if ($jobAdviceRooms->isEmpty()) {
                    $fallbackJobAdviceRoom = \App\Models\JobAdviceRoom::where('contract_room_id', $contractRoom->id)
                        ->whereNull('deleted_at')
                        ->whereHas('jobAdvice', $approvedJobAdvice)
                        ->latest('id')
                        ->first();
                    if ($fallbackJobAdviceRoom) {
                        $jobAdviceRooms = collect([$fallbackJobAdviceRoom]);
                    }
                }
                $jobAdviceRoom = $jobAdviceRooms->first();

                // Create remove job schedule
                $removeJob = JobSchedule::create([
                    'job_advice_id' => $jobAdviceRoom->job_advice_id ?? null,
                    'building_id' => $roomBuildingId,
                    'room_id' => $contractRoom->room_id,
                    'room_name' => $contractRoom->room_name ?? $contractRoom->room->room_name ?? null,
                    'job_number' => $jobNumber,
                    'schedule_date' => $contractTermination->removeJobDate(),
                    'expected_date' => $contractTermination->removeJobDate(),
                    'type' => 'remove',
                    'status' => 'new_job',
                    'reference_number' => $contractTermination->termination_number,
                    'company_name' => $contract->customer->name ?? null,
                    'notes' => 'Auto-generated for contract termination: ' . $contractTermination->termination_number,
                    'contract_number' => $contract->contract_number,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);

                if ($jobAdviceRoom) {
                    $jobScheduleRoom = \App\Models\JobScheduleRoom::create([
                        'job_schedule_id' => $removeJob->id,
                        'job_advice_room_id' => $jobAdviceRoom->id,
                        'room_name' => $contractRoom->room_name ?? $contractRoom->room?->room_name,
                        'room_id' => $contractRoom->room_id,
                        'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
                        'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_NOT_REQUIRED,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);

                    foreach ($jobAdviceRooms as $index => $linkedJobAdviceRoom) {
                        $linkedJobAdviceRoom->update(['remove_job_schedule_id' => $removeJob->id]);

                        \App\Models\JobScheduleRoomRental::create([
                            'job_schedule_room_id' => $jobScheduleRoom->id,
                            'job_advice_room_id' => $linkedJobAdviceRoom->id,
                            'is_primary' => $index === 0,
                        ]);
                    }
                }

                $removeJobsCreated++;
            }

            DB::commit();

            Log::info("Contract termination approved: {$contractTermination->termination_number} by user {$user->name}. Terminated {$terminatedJobCount} jobs, created {$removeJobsCreated} remove jobs, skipped {$refillOnlyRoomsSkipped} refill-only rooms, skipped {$roomsWithoutActiveUnitSkipped} rooms without active Unit On Wall.");

            return response()->json([
                'status' => 'success',
                'message' => "Contract termination approved successfully. {$terminatedJobCount} job(s) terminated, {$removeJobsCreated} remove job(s) created." . ($refillOnlyRoomsSkipped > 0 ? " {$refillOnlyRoomsSkipped} refill-only room(s) skipped for remove job." : "") . ($roomsWithoutActiveUnitSkipped > 0 ? " {$roomsWithoutActiveUnitSkipped} room(s) without active unit skipped for remove job." : "")
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Failed to approve contract termination: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve contract termination: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject contract termination
     */
    public function reject(Request $request, ContractTermination $contractTermination)
    {
        // Check permission using canApprove (checks permission checkbox first)
        $user = Auth::user();
        
        if (!$user->canApprove('contract_terminations')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk reject Contract Termination. Pastikan role Anda memiliki permission "Approve" untuk Contract Terminations.'
            ], 403);
        }

        if ($contractTermination->status !== 'pending_approval') {
            return response()->json([
                'status' => 'error',
                'message' => 'Can only reject termination in pending approval status.'
            ], 400);
        }

        $request->validate([
            'approval_notes' => 'required|string',
        ]);

        try {
            DB::beginTransaction();

            $contractTermination->update([
                'status' => 'rejected',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'approval_notes' => $request->approval_notes,
                'updated_by' => Auth::id(),
            ]);

            $releasedRemoveJobs = $this->releaseFreshRemoveJobs($contractTermination);

            DB::commit();

            Log::info("Contract termination rejected: {$contractTermination->termination_number} by user {$user->name}. Released {$releasedRemoveJobs} untouched remove job(s).");

            return response()->json([
                'status' => 'success',
                'message' => 'Contract termination rejected.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to reject contract termination: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject contract termination: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete contract termination (only if draft)
     */
    public function destroy(ContractTermination $contractTermination)
    {
        if ($contractTermination->status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Can only delete termination in draft status.'
            ], 400);
        }

        try {
            $contractTermination->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Contract termination deleted successfully.'
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to delete contract termination: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete contract termination: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Unpost/Rollback Approved Contract Termination
     */
    public function unpost(Request $request, ContractTermination $contractTermination)
    {
        $user = Auth::user();
        
        // Cek permission unpost (sesuai config master roles)
        if (!$user->canApprove('contract_terminations')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk unpost Contract Termination.'
            ], 403);
        }

        if ($contractTermination->status !== 'approved') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya transaksi yang sudah Approved/Posted yang bisa diunpost.'
            ], 400);
        }

        // VALIDASI MANUAL CLEANUP (Sesuai permintaan USER)
        $contract = $contractTermination->contract;
        if ($contract) {
            $dirtyJob = $this->findBlockingRemoveJob($contractTermination);

            if ($dirtyJob) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Gagal Unpost. Job Remove (' . ($dirtyJob->job_number ?? 'tanpa nomor') . ') belum kembali ke New Job. Silakan unpost BA/job remove lalu unassign team sampai statusnya kembali New Job di menu Job Schedule.'
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            // 1. Kembalikan status kontrak ke active
            if ($contract) {
                $contract->update([
                    'status' => 'active',
                    'contract_status' => 'active',
                    'updated_by' => Auth::id()
                ]);
            }

            // Topan 18 Des 2026 15.18: job yang di-Terminate oleh CT ini kembali ke New Job.
            $this->restoreTerminatedJobs($contractTermination);

            // Topan 20 Des 2026: job Remove buatan CT ini (pasti masih New Job, dicek di atas) ikut dihapus;
            // approve ulang membuatnya lagi.
            $this->releaseFreshRemoveJobs($contractTermination);

            // 2. Kembalikan status terminasi ke draft
            $contractTermination->update([
                'status' => 'draft',
                'approved_by' => null,
                'approved_at' => null,
                'approval_notes' => $contractTermination->approval_notes . "\n[Unposted at " . now() . " by " . $user->name . "]",
                'updated_by' => Auth::id()
            ]);

            DB::commit();

            Log::info("Contract termination unposted: {$contractTermination->termination_number} by user {$user->name}. Manual cleanup verified.");

            return response()->json([
                'status' => 'success',
                'message' => 'Contract Termination berhasil di-unpost. Status kembali menjadi Draft dan Kontrak kembali Active.'
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Failed to unpost contract termination: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal melakukan unpost: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Kode cabang kontrak: prefix nomor kontrak kalau itu kode cabang (BDG-AG/..), lalu cabang
     * SQ-nya. Prefix import Catalyst ("ADS-AG/..") bukan cabang -> null = aturan lama (building).
     */
    private function contractBranchCode(Contract $contract): ?string
    {
        $prefix = preg_match('/^([A-Z]+)-/', (string) $contract->contract_number, $m) ? $m[1] : null;
        if ($prefix && \App\Models\Branch::where('code', $prefix)->exists()) {
            return $prefix;
        }

        return $contract->quotation?->branch?->code;
    }
}
