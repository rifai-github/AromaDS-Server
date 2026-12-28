<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\ContractRenewal;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Survey;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Services\Operational\RenewalOnWallScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ContractRenewalController extends Controller
{
    /** How many contracts one page of the renewal contract picker returns. */
    private const ELIGIBLE_CONTRACTS_PAGE_SIZE = 25;

    /**
     * SQL expression resolving which branch a contract belongs to.
     *
     * A contract normally inherits the branch of the quotation it came from. Contracts
     * imported without a quotation - 2.325 live ones - fall back to the branch of their
     * marketing user, which is the only complete signal available: buildings.branch_id
     * is empty for every row and customers carry no branch column at all.
     */
    private function contractBranchExpression(): string
    {
        return '(COALESCE('
            . '(SELECT q.branch_id FROM quotations q WHERE q.id = contracts.quotation_id),'
            . '(SELECT u.branch_id FROM users u WHERE u.id = contracts.marketing_id)'
            . '))';
    }

    public function index(Request $request)
    {
        $query = ContractRenewal::with([
            'contract.customer',
            'customer',
            'newContract',
            'initiatedBy',
            'customerApprovedBy',
            'internalApprovedBy'
        ]);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('renewal_number', 'like', "%{$search}%")
                    ->orWhereHas('contract', function ($q2) use ($search) {
                        $q2->where('contract_number', 'like', "%{$search}%");
                    })
                    ->orWhereHas('customer', function ($q2) use ($search) {
                        $q2->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('contract_status', $request->status);
        }

        if ($request->filled('auto_renewal')) {
            $query->where('auto_renewal', $request->auto_renewal);
        }

        if ($request->filled('expiring_in_days')) {
            $query->expiringIn($request->expiring_in_days);
        }

        $renewals = $query->orderBy('created_at', 'desc')->paginateStd(25);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'success', 'data' => $renewals]);
        }

        return view('marketing.contract-renewals.index', compact('renewals'));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contract_id' => 'required|exists:contracts,id',
            'renewal_duration_months' => 'required|integer|min:1|max:60',
            'proposed_start_date' => 'required|date',
            'same_terms' => 'boolean',
            'price_adjustment' => 'boolean',
            'price_adjustment_percentage' => 'nullable|numeric|min:-100|max:100',
            'price_adjustment_reason' => 'nullable|string|max:1000',
            'renewal_notes' => 'nullable|string|max:2000'
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $contract = Contract::findOrFail($request->contract_id);
            $blockReason = $contract->getRenewalBlockReason()
                ?? $contract->getChangeRentalInProgressBlockReason();

            if ($blockReason) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => $blockReason,
                ], 422);
            }

            $proposedEndDate = \Carbon\Carbon::parse($request->proposed_start_date)
                                ->addMonths($request->renewal_duration_months);

            $renewal = ContractRenewal::create([
                'renewal_number' => ContractRenewal::generateRenewalNumber(),
                'contract_id' => $contract->id,
                'customer_id' => $contract->customer_id,
                'current_end_date' => $contract->end_date,
                'proposed_start_date' => $request->proposed_start_date,
                'proposed_end_date' => $proposedEndDate,
                'renewal_duration_months' => $request->renewal_duration_months,
                'same_terms' => $request->same_terms ?? true,
                'previous_total_value' => $contract->total_value,
                'price_adjustment' => $request->price_adjustment ?? false,
                'price_adjustment_percentage' => $request->price_adjustment_percentage,
                'price_adjustment_reason' => $request->price_adjustment_reason,
                'renewal_notes' => $request->renewal_notes,
                'status' => ContractRenewal::STATUS_DRAFT,
                'initiated_by' => Auth::id(),
                'created_by' => Auth::id()
            ]);

            // Calculate new total value if price adjustment
            if ($renewal->price_adjustment) {
                $newValue = $renewal->calculateNewTotalValue();
                $renewal->update(['new_total_value' => $newValue]);
            }

            DB::commit();

            Log::info("Contract Renewal created: {$renewal->renewal_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Contract renewal created successfully',
                'data' => $renewal->load(['contract.customer', 'customer', 'initiatedBy'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error("Error creating contract renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to create contract renewal: ' . $e->getMessage()], 500);
        }
    }

    public function show(ContractRenewal $contractRenewal)
    {
        $contractRenewal->load([
            'contract.customer',
            'customer',
            'newContract',
            'initiatedBy',
            'customerApprovedBy',
            'internalApprovedBy'
        ]);

        return response()->json(['status' => 'success', 'data' => $contractRenewal]);
    }

    public function submitToCustomer(ContractRenewal $contractRenewal)
    {
        if (!$contractRenewal->isDraft) {
            return response()->json(['status' => 'error', 'message' => 'Renewal must be in draft status'], 403);
        }

        try {
            $contractRenewal->submitToCustomer();
            Log::info("Contract Renewal submitted to customer: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Renewal submitted to customer']);
        } catch (\Exception $e) {
            Log::error("Error submitting renewal to customer: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to submit: ' . $e->getMessage()], 500);
        }
    }

    public function customerApprove(ContractRenewal $contractRenewal)
    {
        if (!$contractRenewal->isPendingCustomer) {
            return response()->json(['status' => 'error', 'message' => 'Renewal must be pending customer approval'], 403);
        }

        try {
            $contractRenewal->customerApprove(Auth::id());
            Log::info("Contract Renewal customer approved: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Renewal approved by customer']);
        } catch (\Exception $e) {
            Log::error("Error customer approving renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to approve: ' . $e->getMessage()], 500);
        }
    }

    public function internalApprove(Request $request, ContractRenewal $contractRenewal)
    {
        if (!$contractRenewal->isPendingInternal && !$contractRenewal->isCustomerApproved) {
            return response()->json(['status' => 'error', 'message' => 'Invalid status for internal approval'], 403);
        }

        $validator = Validator::make($request->all(), [
            'approval_notes' => 'nullable|string|max:2000'
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        try {
            $contractRenewal->internalApprove(Auth::id(), $request->approval_notes);
            Log::info("Contract Renewal internal approved: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Renewal approved internally']);
        } catch (\Exception $e) {
            Log::error("Error internal approving renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to approve: ' . $e->getMessage()], 500);
        }
    }

    public function reject(Request $request, ContractRenewal $contractRenewal)
    {
        $validator = Validator::make($request->all(), [
            'rejection_reason' => 'required|string|max:2000'
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        try {
            $contractRenewal->reject(Auth::id(), $request->rejection_reason);
            Log::info("Contract Renewal rejected: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Renewal rejected']);
        } catch (\Exception $e) {
            Log::error("Error rejecting renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to reject: ' . $e->getMessage()], 500);
        }
    }

    public function cancel(ContractRenewal $contractRenewal)
    {
        if ($contractRenewal->isCompleted) {
            return response()->json(['status' => 'error', 'message' => 'Cannot cancel completed renewal'], 403);
        }

        try {
            $contractRenewal->cancel();
            Log::info("Contract Renewal cancelled: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Renewal cancelled']);
        } catch (\Exception $e) {
            Log::error("Error cancelling renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to cancel: ' . $e->getMessage()], 500);
        }
    }

    public function sendReminder(ContractRenewal $contractRenewal)
    {
        try {
            $contractRenewal->sendReminder();
            Log::info("Reminder sent for Contract Renewal: {$contractRenewal->renewal_number}");
            return response()->json(['status' => 'success', 'message' => 'Reminder sent successfully']);
        } catch (\Exception $e) {
            Log::error("Error sending reminder: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to send reminder: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Auto-create renewals for expiring contracts (can be called via schedule/command)
     */
    public function autoCreate(Request $request)
    {
        try {
            $renewals = ContractRenewal::autoCreateForExpiringContracts();
            Log::info("Auto-created " . count($renewals) . " contract renewals");

            return response()->json([
                'status' => 'success',
                'message' => count($renewals) . ' renewals created',
                'data' => $renewals
            ]);
        } catch (\Exception $e) {
            Log::error("Error auto-creating renewals: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to auto-create renewals: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get active contracts eligible for renewal (for quotation wizard)
     */
    /**
     * Get active contracts eligible for renewal (for quotation wizard)
     */
    public function getEligibleContracts(Request $request)
    {
        try {
            $branchId = $request->filled('branch_id') ? (int) $request->integer('branch_id') : null;
            $search = trim((string) ($request->input('q') ?? ''));
            $limit = max(1, min((int) $request->input('limit', self::ELIGIBLE_CONTRACTS_PAGE_SIZE), 100));
            // Tim 8 Des 2026 (ADS-SQ/26-12/0005 rev 1): SQ yang sedang diedit/direvisi tidak membuat
            // kontraknya sendiri hilang dari pencarian ("Contract tidak ditemukan").
            $exceptQuotationId = $request->filled('except_quotation_id') ? (int) $request->integer('except_quotation_id') : null;

            $query = Contract::query()
                ->with(['customer:id,name'])
                ->withCount('contractRooms')
                ->where(function ($statusQuery) {
                    $statusQuery->whereNull('status')
                        ->orWhereRaw('LOWER(TRIM(status)) != ?', ['terminated']);
                })
                ->where(function ($statusQuery) {
                    $statusQuery->whereNull('contract_status')
                        ->orWhereRaw('LOWER(TRIM(contract_status)) != ?', ['terminated']);
                });

            // Optional: Filter by customer
            if ($request->filled('customer_id')) {
                $query->where('customer_id', $request->customer_id);
            }

            // Klien 6 Des 2026 (#25): picker kontrak gabungan tidak menawarkan kontrak yang
            // sudah dipilih (utama / gabungan lain).
            $excludeIds = collect((array) $request->input('exclude_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->values();
            if ($excludeIds->isNotEmpty()) {
                $query->whereNotIn('id', $excludeIds->all());
            }

            if ($search !== '') {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $query->where(function ($searchQuery) use ($like) {
                    $searchQuery->where('contract_number', 'like', $like)
                        ->orWhereHas('customer', fn ($customerQuery) => $customerQuery->where('name', 'like', $like));
                });
            }

            if ($branchId !== null) {
                $branchExpression = $this->contractBranchExpression();

                if ($search === '') {
                    // Nothing typed yet: keep the list scoped to the branch the quotation
                    // is being written for.
                    $query->whereRaw($branchExpression . ' = ?', [$branchId]);
                } else {
                    // Once someone types, branch only ranks the results. Branch attribution
                    // on imported contracts is unreliable - their contract number and their
                    // marketing's branch disagree for roughly a fifth of them - and a hard
                    // filter over that turns into "contract not found" all over again.
                    $query->orderByRaw('CASE WHEN ' . $branchExpression . ' = ? THEN 0 ELSE 1 END', [$branchId]);
                }
            }

            $query->orderBy('end_date', 'asc'); // Sort by expiry date (soonest first)

            // Include specific contract ID if provided (for edit mode)
            $includeId = $request->input('include_id');

            // getRenewalAlreadyInProgressBlockReason() costs a few existence queries per
            // contract, so it runs over a bounded window instead of over every contract in
            // the database - that full sweep is what made this endpoint take 23s on a
            // branch with 316 contracts and time out completely without a branch filter.
            $window = $query->limit(max($limit * 4, 100))->get()->values();

            // Selalu paling depan: di urutan belakang window ia terpotong batas halaman dan SQ yang
            // diedit/direvisi tampil tanpa kontrak lamanya (JKT-SQ/26-12/0020).
            if ($includeId) {
                $window = $window->reject(fn ($contract) => $contract->id == $includeId)->values();
                $current = Contract::query()
                    ->with(['customer:id,name'])
                    ->withCount('contractRooms')
                    ->find($includeId);

                if ($current) {
                    $window->prepend($current);
                }
            }

            // Stop checking as soon as the page is full: over the whole window the guard
            // costs 1.4s on QA, against 0.3s for the ~25 contracts a page actually needs.
            $eligible = collect();

            // Klien 6 Des 2026 (#26a): kontrak yang Change Rental-nya masih berjalan tidak bisa
            // dibuatkan SQ Renewal, jadi tidak ditawarkan di picker (satu query untuk window).
            $changeRentalBusyIds = Contract::idsWithChangeRentalInProgress($window->pluck('id'));

            foreach ($window as $contract) {
                if ($eligible->count() >= $limit) {
                    break;
                }

                if (($includeId && $contract->id == $includeId)
                    || (! in_array((int) $contract->id, $changeRentalBusyIds, true)
                        && $contract->getRenewalAlreadyInProgressBlockReason(null, $exceptQuotationId) === null)) {
                    $eligible->push($contract);
                }
            }

            $contracts = $eligible
                ->values()
                ->map(function ($contract) use ($includeId, $exceptQuotationId) {
                    $blockReason = $contract->getRenewalBlockReason(null, $exceptQuotationId);
                // Calculate remaining duration string
                $endDate = \Carbon\Carbon::parse($contract->end_date);
                $now = now();
                
                // Calculate difference
                $diff = $now->diff($endDate);
                
                $parts = [];
                if ($diff->y > 0) $parts[] = $diff->y . ' tahun';
                if ($diff->m > 0) $parts[] = $diff->m . ' bulan';
                if ($diff->d > 0) $parts[] = $diff->d . ' hari';
                
                // If expire today/tomorrow
                if (empty($parts)) {
                    $remainingDuration = 'hari ini';
                } else {
                    $remainingDuration = implode(' ', $parts);
                }

                return [
                    'id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'customer_id' => $contract->customer_id,
                    'customer_name' => $contract->customer->name ?? '',
                    'start_date' => $contract->start_date,
                    'end_date' => $contract->end_date,
                    'contract_value' => $contract->contract_value,
                    // Pass formatted string for frontend
                    'remaining_duration' => 'sisa masa kontrak ' . $remainingDuration,
                    // The room rows themselves are not sent: the wizard never read them,
                    // and serialising them for every contract is most of the payload.
                    'contract_rooms_count' => $contract->contract_rooms_count ?? 0,
                    'eligible' => $blockReason === null,
                    'block_reason' => $blockReason,
                    'is_current' => ($includeId && $contract->id == $includeId)
                ];
            });

            return response()->json([
                'status' => 'success',
                'data' => $contracts
            ]);
        } catch (\Exception $e) {
            Log::error("Error fetching eligible contracts: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to fetch contracts: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get contract details for renewal (copy data to quotation)
     *
     * Klien 6 Des 2026:
     * - #25: SQ Renewal boleh menggabung lebih dari satu kontrak lama. Kontrak tambahan dikirim
     *   lewat ?additional_contract_ids[]=..; ruangan/rental/survey semua kontrak digabung di
     *   sini supaya wizard tetap membaca satu payload.
     * - #28: hanya ruangan/rental yang unitnya MASIH terpasang (Unit On Wall aktif milik rantai
     *   kontrak itu) yang ditarik; rental Refill Only tetap ikut (tidak pernah punya unit).
     *   Qty default = qty kontrak lama, tetap bisa diubah di SQ.
     */
    public function getContractForRenewal($contractId)
    {
        try {
            $contract = $this->loadContractForRenewal($contractId);

            $additionalIds = collect((array) request()->input('additional_contract_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0 && $id !== (int) $contract->id)
                ->unique()
                ->values();

            $additionalContracts = collect();
            foreach ($additionalIds as $additionalId) {
                $additional = $this->loadContractForRenewal($additionalId);

                if ((int) $additional->customer_id !== (int) $contract->customer_id) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Contract {$additional->contract_number} milik customer lain. Kontrak yang digabung dalam satu SQ Renewal harus milik customer yang sama.",
                    ], 422);
                }

                $additionalContracts->push($additional);
            }

            $blockReason = $contract->getRenewalBlockReason();
            foreach ($additionalContracts as $additional) {
                $blockReason ??= $additional->getRenewalBlockReason();
            }

            // Explicitly calculate days until expiry for frontend display
            // Use actual_end_date (BA date based) - if null, contract hasn't started yet
            $actualStartDate = $contract->actual_start_date;
            $actualEndDate = $contract->actual_end_date;
            $daysUntilExpiry = null;
            $renewalWindowDays = null;

            if ($actualEndDate) {
                $daysUntilExpiry = \Carbon\Carbon::now()->diffInDays(\Carbon\Carbon::parse($actualEndDate), false);
            }

            if ($actualStartDate && $actualEndDate) {
                $renewalWindowDays = ContractRenewal::calculateRenewalWindowDays($actualStartDate, $actualEndDate);
            }

            $eligibility = [
                'eligible' => $blockReason === null,
                'reason' => $blockReason,
                'days_until_expiry' => $daysUntilExpiry !== null ? (int) $daysUntilExpiry : null,
                'renewal_window_days' => $renewalWindowDays,
            ];

            $sources = collect([$contract])
                ->merge($additionalContracts)
                ->map(fn (Contract $sourceContract) => $this->buildRenewalSourcePayload($sourceContract));

            $merged = $this->mergeRenewalSources($sources);
            $renewalSurveys = $this->getRenewalSurveys($contract);
            $allSurveys = $sources
                ->flatMap(fn ($source) => $source['surveys'])
                ->unique('id')
                ->values();

            // Prepare data for quotation wizard
            // Use actual_start_date and actual_end_date (BA date based)
            $renewalData = [
                'contract_id' => $contract->id,
                'contract_number' => $contract->contract_number,
                'customer' => $contract->customer,
                'start_date' => $contract->actual_start_date,
                'end_date' => $contract->actual_end_date,
                'contract_value' => $contract->contract_value,
                'payment_terms' => $contract->payment_terms,
                'contract_terms' => $contract->contract_terms,
                'marketing_id' => $contract->marketing_id,
                'branch_id' => $contract->quotation->branch_id ?? null,
                'survey_id' => $renewalSurveys->first()?->id ?? $contract->quotation->survey_id ?? null,
                'survey_ids' => $allSurveys->pluck('id')->values(),
                'survey_number' => $renewalSurveys->first()?->survey_number ?? $contract->quotation->survey->survey_number ?? null,
                'rental_period' => $contract->quotation->rental_period ?? 12,
                'rental_unit' => $contract->quotation->rental_unit ?? 'bulan',
                'payment_method' => $contract->quotation->payment_method ?? 'After Service',
                'term_of_payment' => $contract->quotation->terms_of_payment ?? $contract->payment_terms ?? 'Tahunan',

                'notes_operation' => $contract->notes_operation,
                'notes_finance' => $contract->notes_finance,
                'notes_sales' => $contract->notes_sales, // Will trigger pop-up in renewal wizard
                'rooms' => $merged['rooms'],
                'rentals' => $merged['rentals'],
                'survey' => $renewalSurveys->first() ? $this->formatRenewalSurvey($renewalSurveys->first(), $contract) : null,
                'surveys' => $allSurveys,
                'remark_internal' => $this->mergeRenewalRemarks($sources->pluck('contract'), 'internal_remark', 'internal_notes', true),
                'remark_external' => $this->mergeRenewalRemarks($sources->pluck('contract'), 'external_remark', 'additional_notes'),
                'pic_id' => $contract->quotation->primaryPic->customer_contact_id ?? null,
                'pic_name' => $contract->quotation->primaryPic->customerContact->name ?? $contract->quotation->pic_name ?? null,
                'price_basis' => $contract->quotation->price_basis ?? 'rental',
                'eligibility' => $eligibility,
                'source_contracts' => $sources->map(fn ($source) => [
                    'id' => $source['contract']->id,
                    'contract_number' => $source['contract']->contract_number,
                    'rooms_count' => count($source['rooms']),
                    'rentals_count' => count($source['rentals']),
                ])->values(),
                'additional_contract_ids' => $additionalContracts->pluck('id')->values(),
                // #28: ruangan/rental kontrak lama yang tidak ditarik karena unitnya sudah tidak terpasang.
                'excluded_rentals' => $sources->flatMap(fn ($source) => $source['excluded_rentals'])->values(),
            ];

            return response()->json([
                'status' => 'success',
                'data' => $renewalData
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => 'Contract tidak ditemukan.'], 404);
        } catch (\Exception $e) {
            Log::error("Error fetching contract for renewal: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to fetch contract details: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Pak Hengky 23 Des 2026: SQ gabungan memuat remark semua kontrak lama. Nomor kontrak hanya
     * untuk remark internal; remark external tercetak ke customer.
     */
    private function mergeRenewalRemarks($contracts, string $contractField, string $quotationField, bool $withNumber = false): string
    {
        $remarks = $contracts
            ->mapWithKeys(fn (Contract $contract) => [
                $contract->contract_number => trim((string) ($contract->{$contractField} ?: $contract->quotation?->{$quotationField})),
            ])
            ->filter()
            ->unique();

        return $remarks
            ->map(fn ($remark, $number) => $withNumber && $contracts->count() > 1 ? "{$number}:\n{$remark}" : $remark)
            ->implode("\n");
    }

    private function loadContractForRenewal($contractId): Contract
    {
        return Contract::with([
            'customer',
            'contractRooms.room',
            'contractRooms.billingGroup',
            'contractRentals.masterRental',
            'contractRentals.room',
            'contractSurveys.survey.building',
            'quotation.survey.surveyDetails',
            'quotation.survey.building',
            'quotation.quotationSurveys.survey.surveyDetails',
            'quotation.quotationSurveys.survey.building',
            'quotation.quotationRooms',
            'quotation.primaryPic',
            'quotation.primaryPic.customerContact',
            'quotation.quotationDetails',
            'quotation.quotationDetails.masterRoom'
        ])->findOrFail($contractId);
    }

    /**
     * Ruangan + rental satu kontrak sumber, sudah disaring ke yang unitnya masih terpasang (#28).
     */
    private function buildRenewalSourcePayload(Contract $contract): array
    {
        $scope = app(RenewalOnWallScope::class);
        $activeUnitOnWalls = $scope->activeUnitsForContract($contract);
        // Bug 7 Des 2026 (MKS-AG/25-12/0001): kontrak import Catalyst tidak punya baris UoW sama
        // sekali; ruangan yang tidak pernah dilacak UoW tetap ditarik (reason 'untracked').
        $unitHistory = $scope->hasUntrackedLegacyUnits($contract) ? $scope->unitHistoryForContract($contract) : null;

        $rentalRows = $contract->contractRentals
            ->map(fn ($rental) => $this->buildRenewalRentalRow($contract, $rental, $activeUnitOnWalls))
            ->values();

        $allocation = $scope->allocate($rentalRows->map(fn ($row) => [
            'key' => $row['contract_rental_id'],
            'room_id' => $row['master_room_id'] ? (int) $row['master_room_id'] : null,
            'room_name' => $row['room_name'],
            'rental_id' => $row['rental_id'] ? (int) $row['rental_id'] : null,
            'rental_type' => $row['rental_type'],
        ])->all(), $activeUnitOnWalls, $unitHistory);

        $keptRentals = collect();
        $excludedRentals = collect();

        foreach ($rentalRows as $row) {
            $allocated = $allocation[$row['contract_rental_id']] ?? ['keep' => false, 'unit' => null, 'reason' => 'no_unit'];
            $unit = $allocated['unit'];

            if (! $allocated['keep']) {
                $excludedRentals->push([
                    'contract_id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'contract_rental_id' => $row['contract_rental_id'],
                    'room_name' => $row['room_name'],
                    'rental_name' => $row['rental_name'],
                    'quantity' => $row['quantity'],
                    'reason' => 'Unit sudah tidak terpasang (bukan Unit On Wall aktif).',
                ]);

                continue;
            }

            $row['unit_on_wall_id'] = $unit?->id;
            $row['unit_on_wall_status'] = $unit?->status;
            $row['serial_number'] = $unit?->serial_number;
            $row['source'] = $unit ? 'unit_on_wall' : ($allocated['reason'] === 'untracked' ? 'contract' : 'refill_only');
            $row['source_contract_id'] = $contract->id;
            $row['source_contract_number'] = $contract->contract_number;

            $keptRentals->push($row);
        }

        $keptRoomIds = $keptRentals->pluck('master_room_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        $keptContractRoomIds = $keptRentals->pluck('contract_room_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        $keptRoomNames = $keptRentals->pluck('room_name')
            ->map(fn ($name) => $this->normalizeRenewalText($name))
            ->filter()
            ->unique()
            ->all();

        $rooms = collect($this->buildRenewalRooms($contract, $activeUnitOnWalls))
            ->filter(function ($room) use ($keptRoomIds, $keptContractRoomIds, $keptRoomNames) {
                if ($room['unit_on_wall_id']) {
                    return true;
                }

                if ($room['contract_room_id'] && in_array((int) $room['contract_room_id'], $keptContractRoomIds, true)) {
                    return true;
                }

                if ($room['master_room_id'] && in_array((int) $room['master_room_id'], $keptRoomIds, true)) {
                    return true;
                }

                $name = $this->normalizeRenewalText($room['room_name'] ?? null);

                return $name !== null && in_array($name, $keptRoomNames, true);
            })
            ->map(function ($room) use ($contract, $keptRentals) {
                if (! $room['unit_on_wall_id']) {
                    // Ruangan ikut karena rental Refill Only-nya, atau karena ruangannya tidak
                    // pernah dilacak Unit On Wall (kontrak import Catalyst) -> 'contract'.
                    $roomName = $this->normalizeRenewalText($room['room_name'] ?? null);
                    $untracked = $keptRentals->contains(fn ($rental) => $rental['source'] === 'contract'
                        && (($room['contract_room_id'] && (int) $rental['contract_room_id'] === (int) $room['contract_room_id'])
                            || ($room['master_room_id'] && (int) $rental['master_room_id'] === (int) $room['master_room_id'])
                            || ($roomName !== null && $this->normalizeRenewalText($rental['room_name'] ?? null) === $roomName)));

                    $room['source'] = $untracked ? 'contract' : 'refill_only';
                }

                $room['source_contract_id'] = $contract->id;
                $room['source_contract_number'] = $contract->contract_number;

                return $room;
            })
            ->values();

        return [
            'contract' => $contract,
            'rooms' => $rooms->all(),
            'rentals' => $keptRentals->all(),
            'excluded_rentals' => $excludedRentals->all(),
            'surveys' => $this->getRenewalSurveys($contract)
                ->map(fn (Survey $survey) => $this->formatRenewalSurvey($survey, $contract))
                ->values()
                ->all(),
        ];
    }

    /**
     * Pak Hengky 12 Des 2026: ruangan dengan building-lantai-tipe-nama yang sama persis dari
     * kontrak berbeda jadi SATU ruangan (dicentang sekali di survey), dan semua rental kontrak
     * lain pindah ke ruangan itu, jadi harga ruangan = jumlah semua rentalnya. Rental yang sama
     * tetap baris terpisah (source_contract_number = flag kontrak lama, harga masing-masing).
     * Dalam satu kontrak ruangan kembar (mis. 2 Toilet) tetap terpisah: dipasangkan per urutan.
     */
    private function mergeRenewalSources($sources): array
    {
        $rooms = collect();
        $keptByKey = [];
        $keptByMaster = [];
        $rentals = collect();

        // Topan 15 Des 2026 (MARS-CA/26-11/0001 + 26-12/0001): ruangan gabungan memakai survey
        // kontrak TERBARU, bukan kontrak yang kebetulan dipilih duluan - dulu Office 26-12 tidak
        // tercentang di step 3 dan rental W600-nya pindah ke Office survey lama.
        $sources = collect($sources)->sortByDesc(
            fn ($source) => (int) (($source['contract'] ?? null)?->id ?? collect($source['rooms'])->max('source_contract_id'))
        )->values();

        foreach ($sources as $source) {
            $seenInSource = [];
            $remap = [];

            $sourceRooms = collect($source['rooms'])->unique(fn ($room) => $room['master_room_id']
                ? 'id:' . (int) $room['master_room_id']
                : 'name:' . $this->normalizeRenewalText($room['room_name'] ?? ''));

            foreach ($sourceRooms as $room) {
                $key = $this->renewalRoomMergeKey($room);
                $occurrence = $seenInSource[$key] = ($seenInSource[$key] ?? -1) + 1;
                $masterId = (int) ($room['master_room_id'] ?? 0);
                // Master room yang sama = ruangan fisik yang sama, walau nama/tipe di survey beda.
                $target = ($masterId ? ($keptByMaster[$masterId] ?? null) : null)
                    ?? $keptByKey[$key][$occurrence] ?? null;

                if ($target === null) {
                    $keptByKey[$key][] = $room;
                    if ($masterId) {
                        $keptByMaster[$masterId] = $room;
                    }
                    $rooms->push($room);
                } elseif (($target['source_contract_id'] ?? null) !== ($room['source_contract_id'] ?? null)) {
                    $remap[] = ['from' => $room, 'to' => $target];
                }
            }

            foreach ($source['rentals'] as $rental) {
                foreach ($remap as $pair) {
                    if ($this->renewalRentalBelongsToRoom($rental, $pair['from'])) {
                        $to = $pair['to'];
                        $rental['survey_id'] = $to['survey_id'];
                        $rental['survey_detail_id'] = $to['survey_detail_id'];
                        $rental['room_id'] = $to['room_id'];
                        $rental['master_room_id'] = $to['master_room_id'];
                        $rental['contract_room_id'] = $to['contract_room_id'];
                        $rental['room_name'] = $to['room_name'];
                        $rental['room_type'] = $to['room_type'];
                        break;
                    }
                }

                $rentals->push($rental);
            }
        }

        return ['rooms' => $rooms->values(), 'rentals' => $rentals->values()];
    }

    private function renewalRoomMergeKey(array $room): string
    {
        $specs = json_decode((string) ($room['specifications'] ?? ''), true);
        $floor = $room['room_floor'] ?? (is_array($specs) ? ($specs['floor'] ?? null) : null);

        return implode('|', [
            (int) ($room['building_id'] ?? 0),
            $this->normalizeRenewalText((string) $floor) ?? '',
            $this->normalizeRenewalText($room['room_type'] ?? null) ?? '',
            $this->normalizeRenewalText($room['room_name'] ?? null) ?? '',
        ]);
    }

    private function renewalRentalBelongsToRoom(array $rental, array $room): bool
    {
        if ($room['contract_room_id'] && $rental['contract_room_id']) {
            return (int) $rental['contract_room_id'] === (int) $room['contract_room_id'];
        }

        if ($room['master_room_id'] && $rental['master_room_id']) {
            return (int) $rental['master_room_id'] === (int) $room['master_room_id'];
        }

        $name = $this->normalizeRenewalText($room['room_name'] ?? null);

        return $name !== null && $this->normalizeRenewalText($rental['room_name'] ?? null) === $name;
    }

    private function buildRenewalRentalRow(Contract $contract, $rental, $activeUnitOnWalls): array
    {
                    // Fallback search for Room info
                    $resolvedRoomId = $rental->room_id;
                    $resolvedRoomName = $rental->room->room_name ?? '';
                    $resolvedRoomType = $rental->room->room_type ?? '';
                    // Imported contracts have no quotation at all, so every lookup through
                    // it has to survive a null - the contract's own rooms and rentals carry
                    // the renewal on their own.
                    $resolvedSurveyId = $contract->quotation?->survey_id; // Default to main survey

                    if (!$resolvedRoomId) {
                        // Try to find ANY quotation detail with same rental (first match)
                        // Ideally we should match by some other unique prop, but for renewal likely 1:1 or good enough
                        $quotDetail = $contract->quotation?->quotationDetails
                            ->where('master_rental_id', $rental->master_rental_id)
                            ->first();

                        if ($quotDetail) {
                            if ($quotDetail->masterRoom) {
                                 $resolvedRoomId = $quotDetail->room_id;
                                 $resolvedRoomName = $quotDetail->masterRoom->room_name;
                                 $resolvedRoomType = $quotDetail->masterRoom->room_type;
                                 \Log::info("Renewal: Recovered room {$resolvedRoomId} for rental {$rental->id} via MasterRoom");
                            } elseif ($quotDetail->room_name) {
                                 // Legacy fallback: Use stored room_name string if ID is missing
                                 $resolvedRoomName = $quotDetail->room_name;
                                 \Log::info("Renewal: Recovered room name '{$resolvedRoomName}' for rental {$rental->id} via string fallback");
                            } else {
                                \Log::info("Renewal: QuotDetail found for rental {$rental->id} but NO MasterRoom and NO room_name string. Dump:", $quotDetail->toArray());
                            }
                        } else {
                             \Log::info("Renewal: No QuotDetail found for rental {$rental->id} (Master Rental: {$rental->master_rental_id})");
                        }
                    }

                    // Resolve Survey ID for this Room
                    if ($resolvedRoomId) {
                        // Check if the main survey has this room
                        $mainSurveyHasRoom = $contract->quotation?->survey
                            && $contract->quotation->survey->surveyDetails
                            && $contract->quotation->survey->surveyDetails->contains('room_id', $resolvedRoomId);

                        if (!$mainSurveyHasRoom && $contract->quotation?->quotationSurveys?->isNotEmpty()) {
                            // Check additional surveys
                            foreach ($contract->quotation?->quotationSurveys ?? [] as $quotSurvey) {
                                if ($quotSurvey->survey->surveyDetails->contains('room_id', $resolvedRoomId)) {
                                    $resolvedSurveyId = $quotSurvey->survey_id;
                                    break;
                                }
                            }
                        }
                    }

                    $resolvedSurveyDetailId = null;
                    if ($resolvedSurveyId && $resolvedRoomId) {
                        $surveyForRental = Survey::with('surveyDetails')->find($resolvedSurveyId);
                        $resolvedSurveyDetailId = $surveyForRental?->surveyDetails
                            ->where('room_id', $resolvedRoomId)
                            ->first()?->id;
                    }

                    if (!$resolvedSurveyDetailId) {
                        $resolvedSurveyId = null;
                    }

                    $unitOnWall = $this->findUnitOnWallForRental(
                        $activeUnitOnWalls,
                        $rental,
                        $resolvedRoomId,
                        $resolvedRoomName
                    );

                    $resolvedRentalId = $rental->master_rental_id ?: $unitOnWall?->rental_id;
                    $resolvedRentalName = ($rental->masterRental->rental_name ?? '')
                        ?: $this->unitOnWallRentalName($unitOnWall);
                    $resolvedRoomId = $unitOnWall?->room_id ?: $resolvedRoomId;
                    $resolvedRoomName = $this->unitOnWallRoomName($unitOnWall) ?: $resolvedRoomName;
                    $resolvedRoomType = $unitOnWall?->room?->room_type ?: $resolvedRoomType;
                    $contractRoom = $resolvedRoomId
                        ? $contract->contractRooms->firstWhere('room_id', $resolvedRoomId)
                        : null;

                    if (!$contractRoom && trim((string) $resolvedRoomName) !== '') {
                        $roomName = $this->normalizeRenewalText($resolvedRoomName);
                        $contractRoom = $contract->contractRooms
                            ->first(fn ($room) => $this->normalizeRenewalText($room->room?->room_name) === $roomName);
                    }

                    $resolvedSpecifications = $resolvedSurveyDetailId
                        ? \App\Models\SurveyDetail::find($resolvedSurveyDetailId)?->specifications
                        : null;

                    return [
                        'rental_id' => $resolvedRentalId,
                        'room_id' => $resolvedSurveyDetailId ?? $resolvedRoomId,
                        'survey_detail_id' => $resolvedSurveyDetailId,
                        'master_room_id' => $resolvedRoomId,
                        'contract_room_id' => $contractRoom?->id,
                        'room_name' => $resolvedRoomName,
                        'room_type' => $resolvedRoomType,
                        'specifications' => $resolvedSpecifications ?: $this->masterRoomSpecifications($contractRoom?->room ?: \App\Models\MasterRoom::find($resolvedRoomId)),
                        'survey_id' => $resolvedSurveyId, // Add resolved survey ID
                        'contract_rental_id' => $rental->id,
                        'unit_on_wall_id' => $unitOnWall?->id,
                        'unit_on_wall_status' => $unitOnWall?->status,
                        'source' => $unitOnWall ? 'unit_on_wall' : 'contract',
                        'serial_number' => $unitOnWall?->serial_number,
                        'rental_code' => $rental->masterRental->rental_code ?? '',
                        'rental_name' => $resolvedRentalName,
                        'rental_price' => $rental->unit_price ?? $rental->masterRental->rental_price ?? 0,
                        'quantity' => $rental->quantity ?? 1,
                        'qty_free' => $rental->qty_free ?? 0,
                        'unit' => $rental->masterRental->unit ?? 'unit',
                        'notes' => $rental->notes, 
                        // Pak Hengky 23 Des 2026: default alias = Master Rental. Alias kontrak import Catalyst berisi kode rental.
                        'rental_alias' => $rental->masterRental?->alias
                            ?: ($rental->rental_alias !== $rental->masterRental?->rental_code ? $rental->rental_alias : null),
                        'rental_type' => $rental->masterRental->rental_type ?? null,
                    ];
    }

    private function getRenewalSurveys(Contract $contract)
    {
        return collect()
            ->push($contract->quotation?->survey)
            ->merge($contract->quotation?->quotationSurveys?->pluck('survey') ?? collect())
            ->merge($contract->contractSurveys?->pluck('survey') ?? collect())
            ->filter()
            ->unique('id')
            ->values();
    }

    private function formatRenewalSurvey(Survey $survey, Contract $contract): array
    {
        return [
            'id' => $survey->id,
            'survey_number' => $survey->survey_number,
            'customer_name' => $survey->customer->name ?? $contract->customer->name ?? '',
            'building_name' => $survey->building->building_name ?? '',
            'marketing_id' => $survey->marketing_id,
        ];
    }

    /**
     * Pak Hengky 28 Des 2026 (ADS-AG/26-01/0051, 5 gedung): dicari di semua survey kontrak, bukan
     * hanya survey utama. Cadangan per nama hanya di gedung yang sama (AHU 1 ada di dua gedung).
     */
    private function renewalSurveyDetailForRoom(Contract $contract, $roomId, ?\App\Models\MasterRoom $room = null): ?\App\Models\SurveyDetail
    {
        $surveys = $this->getRenewalSurveys($contract);
        $detail = $roomId ? $surveys->flatMap->surveyDetails->firstWhere('room_id', $roomId) : null;
        if ($detail || ! $room) {
            return $detail;
        }

        $roomName = strtolower(trim((string) $room->room_name));

        return $surveys
            ->filter(fn ($survey) => ! $survey->building_id || ! $room->building_id || (int) $survey->building_id === (int) $room->building_id)
            ->flatMap->surveyDetails
            ->first(fn ($detail) => strtolower(trim((string) $detail->room_name)) === $roomName);
    }

    private function buildRenewalRooms(Contract $contract, $activeUnitOnWalls)
    {
        $rooms = $contract->contractRooms->map(function ($room) use ($contract, $activeUnitOnWalls) {
                    $unitOnWall = $this->findUnitOnWallForRoom($activeUnitOnWalls, $room);
                    $quotRoom = $contract->quotation?->quotationRooms->where('room_id', $room->room_id)->first();
                    
                    // Fallback to name match if room_id match fails
                    if (!$quotRoom && $room->room) {
                        $roomName = $room->room->room_name;
                        $quotRoom = $contract->quotation?->quotationRooms
                            ->filter(function($qr) use ($roomName) {
                                return strtolower(trim($qr->room_name)) === strtolower(trim($roomName));
                            })->first();
                    }

                    $surveyDetail = $this->renewalSurveyDetailForRoom($contract, $room->room_id, $room->room);

                    return [
                        'room_id' => $surveyDetail->id ?? $room->room_id,
                        'survey_detail_id' => $surveyDetail?->id,
                        'survey_id' => $surveyDetail->survey_id ?? null,
                        'master_room_id' => $room->room_id,
                        'contract_room_id' => $room->id,
                        'unit_on_wall_id' => $unitOnWall?->id,
                        'unit_on_wall_status' => $unitOnWall?->status,
                        'source' => $unitOnWall ? 'unit_on_wall' : 'contract',
                        'serial_number' => $unitOnWall?->serial_number,
                        'room_name' => $this->unitOnWallRoomName($unitOnWall) ?: ($room->room->room_name ?? ''),
                        'room_type' => $surveyDetail->room_type ?? $unitOnWall?->room?->room_type ?? $room->room->room_type ?? null,
                        'specifications' => $surveyDetail?->specifications ?: $this->masterRoomSpecifications($room->room),
                        'billing_group_id' => $room->billing_group_id,
                        'building_id' => $room->room->building_id ?? $contract->quotation?->survey?->building_id,
                        'room_floor' => $room->room->room_floor ?? null,
                        'aroma_product_id' => $quotRoom->aroma_product_id ?? $unitOnWall?->product_id ?? null,
                        'aroma_variant' => $quotRoom->aroma_variant ?? $unitOnWall?->product?->variant ?? null,
                    ];
                });

        if ($rooms->isNotEmpty()) {
            return $rooms->values();
        }

        return $contract->contractRentals
            ->map(function ($rental) use ($contract, $activeUnitOnWalls) {
                $resolvedRoomId = $rental->room_id;
                $resolvedRoomName = $rental->room->room_name ?? '';
                $resolvedRoomType = $rental->room->room_type ?? '';

                if (!$resolvedRoomId) {
                    $quotDetail = $contract->quotation?->quotationDetails
                        ->where('master_rental_id', $rental->master_rental_id)
                        ->first();

                    if ($quotDetail) {
                        $resolvedRoomId = $quotDetail->room_id;
                        $resolvedRoomName = $quotDetail->room_name ?: $resolvedRoomName;
                        $resolvedRoomType = $quotDetail->masterRoom->room_type ?? $resolvedRoomType;
                    }
                }

                $unitOnWall = $this->findUnitOnWallForRental(
                    $activeUnitOnWalls,
                    $rental,
                    $resolvedRoomId,
                    $resolvedRoomName
                );

                $resolvedRoomId = $unitOnWall?->room_id ?: $resolvedRoomId;
                $resolvedRoomName = $this->unitOnWallRoomName($unitOnWall) ?: $resolvedRoomName;
                $resolvedRoomType = $unitOnWall?->room?->room_type ?: $resolvedRoomType;

                if (!$resolvedRoomId && trim((string) $resolvedRoomName) === '') {
                    return null;
                }

                $surveyDetail = $this->renewalSurveyDetailForRoom($contract, $resolvedRoomId);

                $quotRoom = null;
                if ($resolvedRoomId) {
                    $quotRoom = $contract->quotation?->quotationRooms->where('room_id', $resolvedRoomId)->first();
                }

                if (!$quotRoom && trim((string) $resolvedRoomName) !== '') {
                    $roomName = strtolower(trim((string) $resolvedRoomName));
                    $quotRoom = $contract->quotation?->quotationRooms
                        ->filter(fn ($qr) => strtolower(trim((string) $qr->room_name)) === $roomName)
                        ->first();
                }

                $masterRoom = $resolvedRoomId ? \App\Models\MasterRoom::find($resolvedRoomId) : null;

                return [
                    'room_id' => $surveyDetail->id ?? $resolvedRoomId,
                    'survey_detail_id' => $surveyDetail?->id,
                    'survey_id' => $surveyDetail?->survey_id,
                    'master_room_id' => $resolvedRoomId,
                    'building_id' => $masterRoom?->building_id ?? $contract->quotation?->survey?->building_id,
                    'room_floor' => $masterRoom?->room_floor,
                    'contract_room_id' => null,
                    'unit_on_wall_id' => $unitOnWall?->id,
                    'unit_on_wall_status' => $unitOnWall?->status,
                    'source' => $unitOnWall ? 'unit_on_wall' : 'contract_rental',
                    'serial_number' => $unitOnWall?->serial_number,
                    'room_name' => $resolvedRoomName,
                    'room_type' => $surveyDetail?->room_type ?? $resolvedRoomType,
                    'specifications' => $surveyDetail?->specifications ?: $this->masterRoomSpecifications($masterRoom),
                    'billing_group_id' => null,
                    'aroma_product_id' => $quotRoom?->aroma_product_id ?? $unitOnWall?->product_id ?? null,
                    'aroma_variant' => $quotRoom?->aroma_variant ?? $unitOnWall?->product?->variant ?? null,
                ];
            })
            ->filter()
            ->unique(fn ($room) => ($room['master_room_id'] ?: 'name') . '|' . strtolower(trim((string) $room['room_name'])))
            ->values();
    }

    private function masterRoomSpecifications(?\App\Models\MasterRoom $room): ?string
    {
        if (!$room) {
            return null;
        }

        return json_encode([
            'floor' => $room->room_floor,
            'intensity' => $room->room_intensity,
            'installation_type' => $room->room_installation_type,
            'qty' => $room->room_qty,
            'length' => $room->room_length,
            'width' => $room->room_width,
            'height' => $room->room_height,
            'temperature' => $room->room_temperature,
            'remark' => $room->room_remark,
        ]);
    }

    /**
     * Klien 6 Des 2026 (#28): dulu per customer dengan OR room/rental/nama, sehingga unit
     * kontrak lain milik customer yang sama ikut terhitung "on wall". Sekarang per ruangan
     * kontrak dan dibatasi ke rantai kepemilikan kontrak (RenewalOnWallScope).
     */
    private function getActiveUnitOnWallsForRenewal(Contract $contract)
    {
        return app(RenewalOnWallScope::class)->activeUnitsForContract($contract);
    }

    private function findUnitOnWallForRoom($unitOnWalls, $contractRoom)
    {
        $roomId = $contractRoom->room_id;
        $roomName = $this->normalizeRenewalText($contractRoom->room->room_name ?? null);

        return $unitOnWalls->first(fn ($unit) => $roomId && (int) $unit->room_id === (int) $roomId)
            ?? $unitOnWalls->first(fn ($unit) => $roomName && $this->normalizeRenewalText($this->unitOnWallRoomName($unit)) === $roomName);
    }

    private function findUnitOnWallForRental($unitOnWalls, $contractRental, $roomId = null, $roomName = null)
    {
        $rentalId = $contractRental->master_rental_id;
        $normalizedRoomName = $this->normalizeRenewalText($roomName);
        $rentalName = $this->normalizeRenewalText($contractRental->masterRental->rental_name ?? null);

        return $unitOnWalls->first(fn ($unit) => $roomId && $rentalId
            && (int) $unit->room_id === (int) $roomId
            && (int) $unit->rental_id === (int) $rentalId)
            ?? $unitOnWalls->first(fn ($unit) => $roomId && (int) $unit->room_id === (int) $roomId)
            ?? $unitOnWalls->first(fn ($unit) => $rentalId && (int) $unit->rental_id === (int) $rentalId)
            ?? $unitOnWalls->first(fn ($unit) => $normalizedRoomName
                && $this->normalizeRenewalText($this->unitOnWallRoomName($unit)) === $normalizedRoomName)
            ?? $unitOnWalls->first(fn ($unit) => $rentalName
                && $this->normalizeRenewalText($this->unitOnWallRentalName($unit)) === $rentalName);
    }

    private function unitOnWallRoomName($unitOnWall): ?string
    {
        if (!$unitOnWall) {
            return null;
        }

        return $unitOnWall->getRawOriginal('room_name') ?: ($unitOnWall->room->room_name ?? null);
    }

    private function unitOnWallRentalName($unitOnWall): ?string
    {
        if (!$unitOnWall) {
            return null;
        }

        return $unitOnWall->getRawOriginal('rental_name') ?: ($unitOnWall->rental->rental_name ?? null);
    }

    private function normalizeRenewalText(?string $value): ?string
    {
        $normalized = strtolower(trim((string) $value));

        return $normalized !== '' ? $normalized : null;
    }
}

