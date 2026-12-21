<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Http\Traits\ColumnFilterTrait;
use App\Models\Contract;
use App\Models\ContractRemark;
use App\Models\ContractRental;
use App\Models\ContractRenewal;
use App\Models\ContractRevision;
use App\Models\ContractSwitching;
use App\Models\Customer;
use App\Models\FinanceTaxCode;
use App\Models\Finance\BillingGroup;
use App\Models\Finance\BillingGroupBuilding;
use App\Models\MasterOption;
use App\Models\Quotation;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Services\ContractMergeService;
use App\Services\Operational\ContractOnWallCsrService;
use App\Services\Operational\OrphanedJobScheduleCleaner;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ContractController extends Controller
{
    use AccessControlFilterTrait, ColumnFilterTrait;

    public function index(Request $request)
    {
        $query = Contract::with([
            'customer',
            'customer.defaultBankPayment.bank',
            'quotation.prospect',
            'quotation.survey.surveyor',
            'quotation.marketing',
            'quotation.approver',
            'quotation.existingContract',
            'quotation.branch',
            'creator',
            'updater',
            'marketing',
            'renewals.newContract',
            'renewedByContract',
            'mergedSources.quotation.branch',
        ]);

        // Apply access control filter (hierarchical data)
        // Default: Jika tidak set hirarki, hanya bisa lihat data sendiri
        // Kontrak tak punya branch_id; Hirarki Data Branch berlaku lewat cabang quotation-nya.
        $query = $this->applyAccessControlFilter($query, null, 'created_by', 'marketing_id', $this->explicitBranchAccessField('quotation.branch_id'), null, null);

        // Handle column filters manually for status and updated_at
        $filters = $request->input('filter', []);
        $hasStatusFilter = false;
        $statusFilterValue = null;
        $hasUpdatedAtFilter = false;
        $updatedAtFilterValue = null;

        // Check for status filter (map to contract_status column)
        foreach (['status', 'contract_status', 'contract__status'] as $filterKey) {
            if (isset($filters[$filterKey]) && ! empty(trim($filters[$filterKey]))) {
                $statusFilterValue = trim($filters[$filterKey]);
                $hasStatusFilter = true;
                unset($filters[$filterKey]);
                \Log::info('ContractController: Found status filter', [
                    'key' => $filterKey,
                    'value' => $statusFilterValue,
                ]);
                break;
            }
        }

        // Check for updated_at filter (supports all possible formats)
        foreach (['updated_at', 'updated__at', 'contracts.updated_at', 'contracts__updated_at'] as $filterKey) {
            if (isset($filters[$filterKey]) && ! empty(trim($filters[$filterKey]))) {
                $updatedAtFilterValue = trim($filters[$filterKey]);
                $hasUpdatedAtFilter = true;
                unset($filters[$filterKey]);
                \Log::info('ContractController: Found updated_at filter', [
                    'key' => $filterKey,
                    'value' => $updatedAtFilterValue,
                ]);
                break;
            }
        }

        // Handle status filter (map to contract_status column)
        if ($hasStatusFilter && ! empty($statusFilterValue)) {
            Contract::applyListStatusFilter($query, $statusFilterValue);
        }

        // Handle updated_at filter
        if ($hasUpdatedAtFilter && ! empty($updatedAtFilterValue)) {
            $term = trim($updatedAtFilterValue);
            // Filter by updated_at column directly on contracts table
            // Search in multiple date formats to handle "nov" (November) search
            $query->where(function ($q) use ($term) {
                $q->whereRaw("DATE_FORMAT(contracts.updated_at, '%d %M %Y') LIKE ?", ["%{$term}%"])
                    ->orWhereRaw("DATE_FORMAT(contracts.updated_at, '%M %Y') LIKE ?", ["%{$term}%"])
                    ->orWhereRaw("DATE_FORMAT(contracts.updated_at, '%M') LIKE ?", ["%{$term}%"])
                    ->orWhereRaw("DATE_FORMAT(contracts.updated_at, '%Y-%m-%d') LIKE ?", ["%{$term}%"]);
            });
        }

        // Temporarily replace filter input to exclude manually handled filters
        $originalFilters = $request->input('filter', []);
        if ($hasStatusFilter || $hasUpdatedAtFilter) {
            $request->merge(['filter' => $filters]);
            \Log::info('ContractController: Removed manual filters from request', [
                'remaining_filters' => $filters,
                'had_status' => $hasStatusFilter,
                'had_updated_at' => $hasUpdatedAtFilter,
            ]);
        }

        // Apply other column filters (excluding manually handled ones)
        $columnMap = [
            // 'status' and 'updated_at' are handled manually above
        ];
        $this->applyColumnFilters($query, null, $columnMap);

        // Restore original filters after processing
        if ($hasStatusFilter || $hasUpdatedAtFilter) {
            $request->merge(['filter' => $originalFilters]);
        }

        // Filtering (legacy filters - only apply if not using column filters)
        if ($request->filled('status') && ! $hasStatusFilter) {
            $query->where('contract_status', $request->status);
        }

        if ($request->filled('customer_id')) {
            $query->where('contracts.customer_id', $request->customer_id);
        }

        if ($request->filled('quotation_id')) {
            $query->where('contracts.quotation_id', $request->quotation_id);
        }

        if ($request->filled('marketing_id')) {
            $query->where('contracts.marketing_id', $request->marketing_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('contract_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('contract_date', '<=', $request->date_to);
        }

        if ($request->filled('company')) {
            $query->whereHas('customer', function ($q) use ($request) {
                $q->where('company_name', 'like', '%'.$request->company.'%');
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('contract_number', 'like', '%'.$search.'%')
                    ->orWhereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->where('name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('quotation.prospect', function ($prospectQuery) use ($search) {
                        $prospectQuery->where('company_name', 'like', '%'.$search.'%')
                            ->orWhere('pic_name', 'like', '%'.$search.'%');
                    });
            });
        }

        // Pak Hengky 21 Des 2026: kotak search - gedung, kontrak lama, catatan kontrak/penawaran.
        $searchTerm = trim((string) $request->input('q', ''));
        if ($searchTerm !== '') {
            $like = "%{$searchTerm}%";
            $query->where(function ($search) use ($like) {
                foreach (['notes', 'notes_operation', 'notes_finance', 'notes_sales', 'internal_remark', 'external_remark'] as $column) {
                    $search->orWhere("contracts.{$column}", 'like', $like);
                }
                $search->orWhereHas('contractRentals', fn ($rental) => $rental->where('old_contract_number', 'like', $like))
                    ->orWhereHas('contractRooms.room.building', fn ($building) => $building->where('nama_gedung', 'like', $like)->orWhere('name', 'like', $like))
                    ->orWhereHas('quotation', fn ($quotation) => $quotation->oldContractLike($like)
                        ->orWhere('internal_notes', 'like', $like)
                        ->orWhere('additional_notes', 'like', $like));
            });
        }

        // Auto-filters are applied via AutoFilterable trait - no manual code needed!

        // --- Custom Sorting for Fallback Columns ---
        // Handle sorting for Company Name (Customer Name or Prospect Company Name)
        if ($request->input('sort') === 'customer.name') {
            $direction = $request->input('direction', 'asc');
            $query->leftJoin('customers', 'contracts.customer_id', '=', 'customers.id')
                ->leftJoin('quotations', 'contracts.quotation_id', '=', 'quotations.id')
                ->leftJoin('prospects', 'quotations.prospect_id', '=', 'prospects.id')
                ->select('contracts.*')
                ->orderByRaw("COALESCE(customers.name, prospects.company_name) $direction");

            // Clear sort param so AutoFilterable trait doesn't override or double-sort
            $request->merge(['sort' => null]);
        }

        // Handle sorting for Email (Customer Email or Prospect Email)
        if ($request->input('sort') === 'customer.email') {
            $direction = $request->input('direction', 'asc');
            // Check if joins already exist to avoid duplicate join errors (basic check)
            // Note: In Laravel query builder, re-joining same table name often aliases or errors.
            // For safety here, we'll repeat the joins as they are idempotent if identical in some versions,
            // but to be safe we should check. However, for now assuming linear flow.
            // A safer way is to use 'leftJoin' which usually handles it or just check binding.

            // To be safe and clean, we reuse the same logic
            if (! $request->has('company_sort_applied')) { // logic flag
                $query->leftJoin('customers', 'contracts.customer_id', '=', 'customers.id')
                    ->leftJoin('quotations', 'contracts.quotation_id', '=', 'quotations.id')
                    ->leftJoin('prospects', 'quotations.prospect_id', '=', 'prospects.id');
            }

            $query->select('contracts.*')
                ->orderByRaw("COALESCE(customers.email, prospects.contact_email) $direction");

            $request->merge(['sort' => null]);
        }

        // Tim 8 Des 2026: sort header kolom lain dulu diabaikan (hanya Customer Name/Email).
        if ($request->filled('sort')) {
            if ($request->input('sort') === 'status') {
                $request->merge(['sort' => 'contract_status']);
            }
            $query->filter([]);
        }

        // Apply default sort ONLY if no manual sort is present (and we haven't handled it above)
        // Note: we cleared 'sort' above if we handled it, so this check works for both cases.
        if (! $request->has('sort') && ! $request->has('direction')) {
            $query->orderBy('contract_date', 'desc')
                ->orderBy('created_at', 'desc');
        }

        $contracts = $query->paginateStd(25);

        // Return JSON for AJAX requests
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => $contracts,
            ]);
        }

        // Batch-load the first BA date per contract in one query instead of letting
        // Contract::getActualStartDateAttribute() run its own query per row (the
        // index view reads actual_start_date/actual_end_date for every listed contract).
        $contractIds = $contracts->pluck('id');
        if ($contractIds->isNotEmpty()) {
            $firstBaDates = DB::table('job_schedules')
                ->join('job_advices', 'job_advices.id', '=', 'job_schedules.job_advice_id')
                ->whereIn('job_advices.contract_id', $contractIds)
                ->whereNotNull('job_schedules.ba_date')
                ->whereIn('job_schedules.type', Contract::START_DATE_JOB_TYPES)
                ->whereNull('job_schedules.deleted_at')
                ->whereNull('job_advices.deleted_at')
                ->selectRaw('job_advices.contract_id, MIN(job_schedules.ba_date) as first_ba_date')
                ->groupBy('job_advices.contract_id')
                ->pluck('first_ba_date', 'contract_id');

            foreach ($contracts as $contract) {
                $contract->primeActualStartDate($firstBaDates[$contract->id] ?? null);
            }
        }

        $marketingStaff = User::where('department_name', 'Marketing')->get();

        $statuses = MasterOption::where('name', 'Contract Status')->first()?->optionDetails ?? collect();
        $types = MasterOption::where('name', 'Contract Type')->first()?->optionDetails ?? collect();

        return view('marketing.contracts.index', compact('contracts', 'marketingStaff', 'statuses', 'types'));
    }

    public function create()
    {
        $contractNumber = 'CT-'.date('Ymd').'-'.str_pad(Contract::count() + 1, 4, '0', STR_PAD_LEFT);
        $customers = Customer::all();
        $quotations = Quotation::all();
        $marketingStaff = User::all();
        $statuses = MasterOption::where('name', 'Contract Status')->first()?->optionDetails ?? collect();
        $types = MasterOption::where('name', 'Contract Type')->first()?->optionDetails ?? collect();
        $paymentTerms = MasterOption::where('name', 'Payment Terms')->first()?->optionDetails ?? collect();
        $provinces = collect(); // Empty collection for now

        return view('marketing.contracts.create', compact('contractNumber', 'customers', 'quotations', 'marketingStaff', 'statuses', 'types', 'paymentTerms', 'provinces'));
    }

    /**
     * Get latest Survey Quotation (SQ) data for auto-population
     */
    public function getLatestSQ(Request $request)
    {
        try {
            $quotationId = $request->quotation_id;

            if (! $quotationId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Quotation ID is required',
                ], 400);
            }

            $quotation = Quotation::with([
                'prospect',
                'survey',
                'marketing',
                'quotationRooms.rental',
                'quotationRentals.rental',
            ])->find($quotationId);

            if (! $quotation) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Quotation not found',
                ], 404);
            }

            // Auto-populate contract data from quotation
            $contractData = [
                'customer_name' => $quotation->prospect->company_name ?? $quotation->company_name,
                'customer_address' => $quotation->prospect->company_address ?? '',
                'pic_name' => $quotation->pic_name,
                'pic_phone' => $quotation->prospect->contact_phone ?? '',
                'pic_email' => $quotation->prospect->contact_email ?? '',
                'contract_value' => $quotation->grand_total,
                'payment_terms' => $quotation->terms_of_payment,
                'contract_terms' => $quotation->terms_conditions,
                'rental_period' => $quotation->rental_period,
                'marketing_id' => $quotation->marketing_id,
                'quotation_data' => [
                    'quotation_number' => $quotation->quotation_number,
                    'quotation_date' => $quotation->quotation_date,
                    'valid_until' => $quotation->valid_until,
                    'total_amount' => $quotation->total_amount,
                    'discount_amount' => $quotation->discount_amount,
                    'tax_amount' => $quotation->tax_amount,
                    'grand_total' => $quotation->grand_total,
                    'internal_notes' => $quotation->internal_notes,
                    'additional_notes' => $quotation->additional_notes,
                ],
                'rooms_data' => $quotation->quotationRooms->map(function ($room) {
                    return [
                        'room_name' => $room->room_name,
                        'room_type' => $room->room_type,
                        'room_area' => $room->room_area,
                        'quantity_needed' => $room->quantity_needed,
                        'rental_name' => $room->rental->rental_name ?? '',
                        'rental_price' => $room->rental->rental_price ?? 0,
                    ];
                }),
                'rentals_data' => $quotation->quotationRentals->map(function ($rental) {
                    return [
                        'rental_name' => $rental->rental->rental_name ?? '',
                        'rental_price' => $rental->rental->rental_price ?? 0,
                        'quantity' => $rental->quantity,
                        'qty_free' => $rental->qty_free ?? 0,
                        'total_price' => $rental->total_price,
                    ];
                }),
            ];

            return response()->json([
                'status' => 'success',
                'data' => $contractData,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get quotation data: '.$e->getMessage(),
            ], 500);
        }
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contract_number' => 'required|string|max:50|unique:contracts',
            'quotation_number' => 'nullable|string|max:50',
            'company_name' => 'required|string|max:255',
            'contract_type' => 'required|in:rental,service,maintenance',
            'contract_date' => 'required|date',
            'contract_status' => 'required|in:draft,active,completed,terminated,cancelled',
            'locked_status' => 'boolean',
            'terms_of_payment' => 'nullable|string|max:255',
            'contract_terms' => 'nullable|string',
            'marketing_id' => 'required|exists:users,id',
            'rental_period' => 'nullable|string|max:100',
            'return_contract' => 'boolean',
            'approved_by' => 'nullable|exists:users,id',
            'staff_signature' => 'nullable|string|max:255',
            'customer_signature' => 'nullable|string|max:255',
            'expected_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'tax_code' => 'nullable|string|max:50',
            'install_date' => 'nullable|date',
            'first_service_date' => 'nullable|date',
            'pic_service_email' => 'nullable|email|max:255',
            'internal_notes' => 'nullable|string',
            'additional_notes' => 'nullable|string',
            'contract_back' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Auto-inherit marketing staff from quotation for data consistency
        $quotation = null;
        $marketingId = $request->marketing_id;
        if ($request->quotation_id) {
            $quotation = Quotation::with('prospect')->find($request->quotation_id);
            if ($quotation && $quotation->prospect) {
                $marketingId = $quotation->prospect->assigned_to;
            }
        }

        // Auto-detect is_contract (Target Marketing)
        $isContractTarget = false;
        $rentalPeriod = $request->rental_period;
        if ($rentalPeriod) {
            $period = strtolower(trim($rentalPeriod));
            if (preg_match('/(\d+)\s*(bulan|month|months)/i', $period, $matches)) {
                $isContractTarget = (int) $matches[1] >= 12;
            } elseif (preg_match('/(\d+)\s*(tahun|year|years)/i', $period, $matches)) {
                $isContractTarget = (int) $matches[1] >= 1;
            } elseif (preg_match('/^(\d+)$/', $period, $matches)) {
                // Number only - assume months
                $isContractTarget = (int) $matches[1] >= 12;
            } elseif ($request->start_date && $request->end_date) {
                $start = Carbon::parse($request->start_date);
                $end = Carbon::parse($request->end_date);
                $isContractTarget = $start->diffInDays($end) >= 360;
            }
        }

        $contract = Contract::create([
            'contract_number' => $request->contract_number,
            'quotation_number' => $request->quotation_number,
            'company_name' => $request->company_name,
            'contract_type' => $request->contract_type,
            'contract_date' => $request->contract_date,
            'contract_status' => $request->contract_status,
            'locked_status' => $request->locked_status ?? false,
            'terms_of_payment' => $request->terms_of_payment,
            'contract_terms' => $request->contract_terms,
            'marketing_id' => $marketingId, // Auto-inherit from quotation/prospect
            'return_contract' => $request->return_contract ?? false,
            'approved_by' => $request->approved_by,
            'staff_signature' => $request->staff_signature,
            'customer_signature' => $request->customer_signature,
            'expected_date' => $request->expected_date,
            'start_date' => $request->start_date,
            'tax_code' => $request->tax_code,
            'install_date' => $request->install_date,
            'first_service_date' => $request->first_service_date,
            'pic_service_email' => $request->pic_service_email,
            'notes' => $request->internal_notes,
            'additional_notes' => $request->additional_notes,
            'contract_back' => $request->contract_back ?? false,
            'is_contract' => $isContractTarget,
            'created_by' => Auth::id(),
        ]);

        if ($quotation) {

            $freeTrials = $quotation->freeTrials()
                ->whereIn('status', ['active', 'completed'])
                ->get();

            if ($freeTrials->count() > 0) {
                // Cari JobSchedule type 'remove' atau 'removal' yang belum cancelled
                foreach ($freeTrials as $trial) {
                    $removeJobs = \App\Models\JobSchedule::whereHas('jobAdvice', function ($q) use ($trial) {
                        $q->where('reference_number', 'like', '%'.$trial->trial_number.'%')
                            ->whereIn('type', ['remove', 'removal']);
                    })
                        ->whereNotIn('status', ['cancelled', 'completed'])
                        ->get();

                    foreach ($removeJobs as $job) {
                        $job->update([
                            'status' => 'cancelled',
                            'notes' => ($job->notes ? $job->notes."\n\n" : '').
                                      '[AUTO-CANCELLED by SYSTEM] '.
                                      "Trial lanjut ke Contract {$contract->contract_number}. ".
                                      'Job remove dibatalkan otomatis.',
                            'updated_by' => Auth::id(),
                        ]);

                        \Log::info("Auto-cancelled job remove: {$job->job_number} due to contract creation: {$contract->contract_number}");
                    }
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Contract created successfully',
            'data' => $contract->load(['customer', 'quotation', 'creator']),
        ]);
    }

    public function show(Contract $contract)
    {
        if (
            ! $contract->contractRooms()->exists() ||
            ! $contract->contractRentals()->exists() ||
            ! $contract->billingGroups()->exists()
        ) {
            if (ContractSwitching::syncNewContractStructureIfMissing($contract, Auth::id())) {
                $contract->refresh();
            }
        }

        $contract->load([
            'marketing',
            'customer.customerContacts', // Load customer contacts for Additional Info
            'quotation.prospect',
            'quotation.survey.surveyor',
            'quotation.survey.building.city', // Load survey building with city
            'quotation.marketing',
            'quotation.approver',
            'quotation.quotationDetails.survey',
            'quotation.quotationDetails.room.survey',
            'quotation.quotationSurveys.survey', // Load multiple surveys from quotation
            'quotation.existingContract', // Old contract for renewal tracking
            'creator',
            'updater',
            'contractRooms.contract.quotation.survey.building.city', // Load building with city through survey
            'contractRooms.room',
            'contractRentals.masterRental',
            'billingGroups.buildings.province',
            'billingGroups.buildings.city',
            'billingGroups.buildings.district',
            'billingGroups.buildings.subdistrict',
            'billingGroups.creator',
            'billingGroups.updater',
            'contractFiles',
            'invoices',
            // Multiple Survey Enhancement relationships
            'contractSurveys.survey.building.city',
            'contractSurveys.survey.surveyor',
            'contractSurveys.addedBy',
            // Additional Info relationships
            'customerSigning1',
            'customerSigning2',
            'customerSigning3',
            'customerSigning4',
            'internalSigning',
            // Renewal tracking
            'renewals.newContract',
            'renewedByContract',
            'mergedSources.quotation.branch',
            'mergedSources.quotation.quotationSurveys.survey',
            'mergedSources.quotation.survey',
            'mergedSources.contractSurveys.survey',
        ]);

        // For job schedule creation, we need building and rental data
        $building = null;
        $rentals = [];

        if ($contract->contractRooms && $contract->contractRooms->count() > 0) {
            // Get the first building from contract rooms
            $firstRoom = $contract->contractRooms->first();
            if ($firstRoom && $firstRoom->building) {
                $building = $firstRoom->building;
            }

        }

        if ($contract->contractRentals && $contract->contractRentals->count() > 0) {
            $rentals = $contract->contractRentals->map(function ($rental) {
                if ($rental->masterRental) {
                    return [
                        'id' => $rental->masterRental->id,
                        'rental_name' => $rental->masterRental->rental_name,
                        'rental_code' => $rental->masterRental->rental_code,
                    ];
                }

                return null;
            })->filter()->unique('id')->values()->toArray();
        }

        // Return JSON for AJAX requests
        if (request()->ajax()) {
            return response()->json([
                'status' => 'success',
                'data' => $contract,
                'building' => $building,
                'rentals' => $rentals,
                // Contract Signing Enhancement data
                'digital_signature_status' => $contract->digital_signature_status,
                'npwp_status' => $contract->npwp_status,
                'can_be_signed' => $contract->canBeSigned(),
                'can_generate_schedule' => $contract->canGenerateSchedule(),
                'is_ready_for_posting' => $contract->isReadyForPosting(),
                'has_digital_signature' => $contract->hasDigitalSignature(),
                'is_npwp_verified' => $contract->isNPWPVerified(),
                'schedule_generated' => $contract->schedule_generated,
            ]);
        }

        // Fetch file types from MasterOption
        $fileTypes = \App\Models\MasterOption::where('name', 'Contract File Type')
            ->with(['optionDetails' => function ($query) {
                $query->where('is_active', true);
            }])
            ->first();

        $fileTypes = $fileTypes ? $fileTypes->optionDetails : collect();

        // Habitat 8 Des 2026: kontrak import Catalyst tak punya ppn_code. Tampilkan kode yang
        // benar-benar dipakai invoice (Customer Tax -> customer -> '01', InvoiceTaxResolver).
        $effectivePpnCode = $contract->ppn_code
            ?: app(\App\Services\Finance\InvoiceTaxResolver::class)->resolve($contract->customer)['tax_code'];

        // Pilihan Kode PPN diambil dari master Kode Pajak. Kode yang sudah dipakai
        // kontrak ini tetap ikut walau sudah dinonaktifkan, supaya nilainya tidak hilang saat edit.
        $financeTaxCodes = FinanceTaxCode::query()
            ->where(function ($query) use ($effectivePpnCode) {
                $query->where('is_active', true);

                if ($effectivePpnCode) {
                    $query->orWhere('code', $effectivePpnCode);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get();

        // Return view for regular requests
        return view('marketing.contracts.show', compact('contract', 'fileTypes', 'financeTaxCodes', 'effectivePpnCode'));
    }

    public function edit(Contract $contract)
    {
        $contract->load(['marketing', 'customer', 'quotation.survey.surveyor', 'creator', 'contractRooms', 'contractRentals.masterRental', 'billingGroups', 'contractFiles', 'invoices']);

        // Role "PIC Info" (jawaban klien 26 Nov 2026): email & telepon PIC tidak dikirim ke user tanpa izin.
        if (! \App\Models\User::currentCanSeePicInfo()) {
            $contract->makeHidden(['pic_service_email']);
            $contract->customer?->makeHidden(['email', 'phone']);
            $contract->quotation?->makeHidden(['pic_email', 'pic_phone']);
            $contract->quotation?->survey?->makeHidden(['email', 'phone_1', 'phone_2']);
            $contract->billingGroups->each->makeHidden(['pic_email', 'pic_phone']);
        }

        return response()->json($contract);
    }

    /**
     * Update Additional Info (from contract wizard step 3)
     */
    public function updateAdditionalInfo(Request $request, Contract $contract)
    {
        // Kontrak yang sudah di-post masih boleh dikoreksi, tetapi terbatas pada data
        // administratif: PIC service, TTD internal/ADS + customer, dan kedua catatan.
        // Kode PPN, Tanggal Install, dan Tanggal Service Pertama tetap terkunci karena
        // sudah dipakai perhitungan pajak, komisi, dan penjadwalan service.
        $isPosted = $contract->contract_status === 'active';

        // Kontrak yang di-approve tanpa Tanggal Install belum dipakai pajak/komisi, jadi
        // kolom itu boleh diisi sekali; begitu terisi ikut terkunci seperti biasa. Mengisinya
        // memicu perhitungan komisi otomatis (is_installed).
        $installDateOpen = $isPosted && ! $contract->install_date;

        $rules = [
            'customer_signing_1_id' => 'required|exists:customer_contacts,id',
            'customer_signing_2_id' => 'nullable|exists:customer_contacts,id',
            'customer_signing_3_id' => 'nullable|exists:customer_contacts,id',
            'customer_signing_4_id' => 'nullable|exists:customer_contacts,id',
            'internal_signing_id' => 'required|exists:users,id',
            'pic_service_email' => 'nullable|email|max:255',
            'external_remark' => 'nullable|string',
            'internal_remark' => 'nullable|string',
        ];

        if (! $isPosted) {
            $rules['ppn_code'] = ['nullable', 'string', Rule::exists('finance_tax_codes', 'code')];
            $rules['install_date'] = 'required|date';
            $rules['first_service_date'] = 'required|date';
        } elseif ($installDateOpen) {
            $rules['install_date'] = 'nullable|date';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Check if is_installed is being set to true for the first time
            $wasInstalled = $contract->is_installed;
            $installDateChanged = $contract->install_date != $request->install_date;

            $payload = [
                'customer_signing_1_id' => $request->customer_signing_1_id,
                'customer_signing_2_id' => $request->customer_signing_2_id,
                'customer_signing_3_id' => $request->customer_signing_3_id,
                'customer_signing_4_id' => $request->customer_signing_4_id,
                'internal_signing_id' => $request->internal_signing_id,
                'external_remark' => $request->external_remark,
                'internal_remark' => $request->internal_remark,
                'updated_by' => Auth::id(),
            ];

            // UAT 19 Nov: form untuk user tanpa izin PIC Info tidak mengirim field ini, jadi
            // nilainya tidak boleh ikut terhapus saat ia menyimpan Additional Info.
            if ($request->exists('pic_service_email')) {
                $payload['pic_service_email'] = $request->pic_service_email;
            }

            if (! $isPosted) {
                $payload['ppn_code'] = $request->ppn_code;
                $payload['install_date'] = $request->install_date;
                $payload['first_service_date'] = $request->first_service_date;
            } elseif ($installDateOpen) {
                $payload['install_date'] = $request->install_date;
            }

            $contract->update($payload);

            // If install_date is set and contract is not yet marked as installed, mark as installed
            if ($request->install_date && (! $wasInstalled || $installDateChanged)) {
                $contract->refresh();
                $contract->update([
                    'is_installed' => true,
                    'installed_date' => $request->install_date,
                ]);
            }

            // Alasan komisi otomatis tidak terbentuk ditampilkan ke user (commission_warning).
            // Komisi otomatis hanya untuk kontrak yang sudah Active. Kontrak draft baru dihitung
            // saat di-approve (approveContract). Kontrak Active yang Tanggal Install-nya sudah
            // terisi sejak wizard tapi belum punya komisi ikut terhitung saat disimpan ulang.
            $commissionWarning = $this->calculateInstallCommission($contract->refresh());

            return response()->json([
                'success' => true,
                'message' => 'Additional Info updated successfully',
                'commission_warning' => $commissionWarning,
            ]);
        } catch (\Exception $e) {
            Log::error('Error updating additional info: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update additional info: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Hitung komisi otomatis (new/renewal) untuk kontrak Active yang sudah punya Tanggal Install.
     *
     * Wizard kontrak mengisi Tanggal Install sejak kontrak dibuat (masih draft), jadi pemicunya
     * tidak boleh hanya "Tanggal Install baru diisi" - kontrak yang di-approve dengan tanggal yang
     * sudah ada dulu tidak pernah dihitung. Aman dipanggil berulang: service menolak komisi
     * otomatis kedua (already_calculated).
     *
     * @return string|null alasan komisi tidak terbentuk, untuk ditampilkan ke user
     */
    protected function calculateInstallCommission(Contract $contract): ?string
    {
        if ($contract->contract_status !== 'active' || ! $contract->install_date) {
            return null;
        }

        try {
            if (! $contract->is_installed) {
                $contract->update([
                    'is_installed' => true,
                    'installed_date' => $contract->installed_date ?? $contract->install_date,
                ]);
            }

            $result = (new \App\Services\Finance\CommissionCalculationService)->calculateCommissionForContract($contract);

            if ($result['success']) {
                Log::info("Commission calculated for contract {$contract->contract_number} after installation: {$result['amount']}");

                return null;
            }

            Log::warning("Commission calculation skipped for contract {$contract->contract_number}: {$result['message']}");

            return empty($result['already_calculated']) ? $result['message'] : null;
        } catch (\Throwable $e) {
            // Gagal hitung komisi tidak boleh menggagalkan simpan/approve kontrak
            Log::error("Failed to calculate commission for contract {$contract->contract_number}: ".$e->getMessage());

            return $e->getMessage();
        }
    }

    public function update(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'contract_number' => 'required|string|max:50|unique:contracts,contract_number,'.$contract->id,
            'quotation_number' => 'nullable|string|max:50',
            'company_name' => 'required|string|max:255',
            'contract_type' => 'required|in:rental,service,maintenance',
            'contract_date' => 'required|date',
            'contract_status' => 'required|in:draft,active,completed,terminated,cancelled',
            'locked_status' => 'boolean',
            'terms_of_payment' => 'nullable|string|max:255',
            'contract_terms' => 'nullable|string',
            'marketing_id' => 'required|exists:users,id',
            'rental_period' => 'nullable|string|max:100',
            'return_contract' => 'boolean',
            'approved_by' => 'nullable|exists:users,id',
            'staff_signature' => 'nullable|string|max:255',
            'customer_signature' => 'nullable|string|max:255',
            'expected_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            // 'ppn_code' => 'nullable|string|max:50', // Moved to Billing Group
            'tax_code' => 'nullable|string|max:50',
            'install_date' => 'nullable|date',
            'first_service_date' => 'nullable|date',
            'pic_service_email' => 'nullable|email|max:255',
            'internal_notes' => 'nullable|string',
            'additional_notes' => 'nullable|string',
            'contract_back' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check if net_value is being updated
        $netValueChanged = $contract->net_value != ($request->net_value ?? $contract->net_value);
        $oldNetValue = $contract->net_value;

        $contract->update([
            'contract_number' => $request->contract_number,
            'quotation_number' => $request->quotation_number,
            'company_name' => $request->company_name,
            'contract_type' => $request->contract_type,
            'contract_date' => $request->contract_date,
            'contract_status' => $request->contract_status,
            'locked_status' => $request->locked_status ?? false,
            'terms_of_payment' => $request->terms_of_payment,
            'contract_terms' => $request->contract_terms,
            'marketing_id' => $request->marketing_id,
            'rental_period' => $request->rental_period,
            'return_contract' => $request->return_contract ?? false,
            'approved_by' => $request->approved_by,
            'staff_signature' => $request->staff_signature,
            'customer_signature' => $request->customer_signature,
            'start_date' => $request->start_date,
            // 'ppn_code' => $request->ppn_code, // Moved to Billing Group
            'tax_code' => $request->tax_code,
            'install_date' => $request->install_date,
            'first_service_date' => $request->first_service_date,
            // Role "PIC Info": user tanpa izin tidak melihat field ini, jadi jangan timpa nilainya.
            'pic_service_email' => \App\Models\User::currentCanSeePicInfo() ? $request->pic_service_email : $contract->pic_service_email,
            'notes' => $request->internal_notes,
            'additional_notes' => $request->additional_notes,
            'contract_back' => $request->contract_back ?? false,
            'net_value' => $request->net_value ?? $contract->net_value,
            'is_installed' => $request->is_installed ?? $contract->is_installed,
            'installed_date' => $request->installed_date ?? $contract->installed_date,
        ]);

        // If net_value changed and contract is installed, recalculate commission
        if ($netValueChanged && $contract->is_installed) {
            try {
                $commissionService = new \App\Services\Finance\CommissionCalculationService;
                $result = $commissionService->recalculateCommissionForContract($contract);

                if ($result['success']) {
                    Log::info("Commission recalculated for contract {$contract->contract_number} after net_value update: {$result['amount']}");
                } else {
                    Log::warning("Commission recalculation skipped for contract {$contract->contract_number}: {$result['message']}");
                }
            } catch (\Exception $e) {
                Log::error("Failed to recalculate commission for contract {$contract->contract_number}: ".$e->getMessage());
                // Don't fail the update if commission calculation fails
            }
        }

        // If is_installed is set to true for the first time, trigger commission calculation
        if ($request->is_installed && ! $contract->is_installed && $request->installed_date) {
            try {
                $commissionService = new \App\Services\Finance\CommissionCalculationService;
                $result = $commissionService->calculateCommissionForContract($contract);

                if ($result['success']) {
                    Log::info("Commission calculated for contract {$contract->contract_number} after installation: {$result['amount']}");
                } else {
                    Log::warning("Commission calculation skipped for contract {$contract->contract_number}: {$result['message']}");
                }
            } catch (\Exception $e) {
                Log::error("Failed to calculate commission for contract {$contract->contract_number}: ".$e->getMessage());
                // Don't fail the update if commission calculation fails
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Contract updated successfully',
            'data' => $contract->load(['customer', 'quotation', 'createdBy']),
        ]);
    }

    public function destroy(Contract $contract)
    {
        if ($contract->contract_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => "Contract tidak dapat dihapus pada status \"{$contract->contract_status}\". Lakukan Unpost terlebih dahulu untuk mengembalikan Contract ke status Draft sebelum menghapus.",
            ], 422);
        }

        DB::transaction(function () use ($contract) {
            $quotation = $contract->quotation;

            // QA 27 Nov 2026 (BLP-CA/26-11/0005): Job Check yang dibuat saat kontrak disetujui
            // menempel ke JA trial, jadi tidak ikut hilang bersama JA kontrak. Hapus yang belum dimulai.
            app(OrphanedJobScheduleCleaner::class)->cleanupForContract($contract, "Contract {$contract->contract_number} dihapus");

            $contract->delete();

            if ($quotation && $quotation->status === 'contract') {
                $quotation->update([
                    'status' => 'approved',
                    'updated_by' => Auth::id(),
                ]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Contract deleted successfully',
        ]);
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:contracts,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid data provided',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $contracts = Contract::whereIn('id', $request->ids)->get();

            $nonDraft = $contracts->filter(fn ($c) => $c->contract_status !== 'draft');
            if ($nonDraft->isNotEmpty()) {
                $numbers = $nonDraft->pluck('contract_number')->implode(', ');

                return response()->json([
                    'success' => false,
                    'message' => "Contract berikut tidak berstatus Draft dan tidak dapat dihapus: {$numbers}. Unpost terlebih dahulu.",
                ], 422);
            }

            $count = DB::transaction(function () use ($contracts) {
                foreach ($contracts as $contract) {
                    $quotation = $contract->quotation;
                    // QA 27 Nov 2026: job lanjutan kontrak di JA trial ikut dibersihkan (lihat destroy()).
                    app(OrphanedJobScheduleCleaner::class)->cleanupForContract($contract, "Contract {$contract->contract_number} dihapus");
                    $contract->delete();

                    if ($quotation && $quotation->status === 'contract') {
                        $quotation->update([
                            'status' => 'approved',
                            'updated_by' => Auth::id(),
                        ]);
                    }
                }

                return $contracts->count();
            });

            return response()->json([
                'success' => true,
                'message' => "{$count} data berhasil dihapus.",
                'count' => $count,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data gagal dihapus: '.$e->getMessage(),
            ], 500);
        }
    }

    public function dashboard()
    {
        $totalContracts = Contract::count();
        $activeContracts = Contract::count(); // Remove status filter for now
        $expiredContracts = Contract::where('end_date', '<', now())->count();
        $pendingContracts = Contract::count(); // Remove status filter for now

        $recentContracts = Contract::with(['customer', 'creator'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        $monthlyContracts = Contract::selectRaw('MONTH(created_at) as month, COUNT(*) as count')
            ->whereYear('created_at', date('Y'))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $contractValues = Contract::selectRaw('contract_type, SUM(total_value) as total_value')
            ->groupBy('contract_type')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_contracts' => $totalContracts,
                'active_contracts' => $activeContracts,
                'expired_contracts' => $expiredContracts,
                'pending_contracts' => $pendingContracts,
                'recent_contracts' => $recentContracts,
                'monthly_contracts' => $monthlyContracts,
                'contract_values' => $contractValues,
            ],
        ]);
    }

    /**
     * Download contract as PDF
     */
    public function download(Contract $contract)
    {
        // Check if user has permission to download contracts (permission-based)
        $user = Auth::user();
        $hasDownloadPermission = $user->hasPermission('contracts.download')
                              || $user->hasPermission('marketing.contracts.download')
                              || $user->hasPermission('marketing.contracts.view')
                              || $user->canApprove('contracts');

        if (! $hasDownloadPermission) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk download contract.',
            ], 403);
        }

        try {
            $contract->load([
                'customer',
                'quotation.prospect',
                'quotation.survey',
                'marketing',
                'creator',
                'contractRooms.room.building',
                'contractRentals.masterRental',
                'customerSigning1',
                'internalSigning',
                // Catatan klien #19: halaman 1 per Billing Group (NPWP, alamat penagihan, gedung).
                'billingGroups.buildings',
            ]);

            // Generate PDF using DomPDF
            $pdf = Pdf::loadView('marketing.contracts.pdf', compact('contract'));

            // Set PDF options
            $pdf->setPaper('A4', 'portrait');
            $pdf->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'defaultFont' => 'Arial',
            ]);

            // Generate filename - sanitize to remove invalid characters
            $contractNumber = $contract->contract_number ?? 'Unknown';
            // Remove invalid filename characters: / \ : * ? " < > | and any whitespace
            // Also replace any path separators
            $sanitizedContractNumber = str_replace(['/', '\\'], '_', $contractNumber);
            $sanitizedContractNumber = preg_replace('/[:\*\?"<>\|\s]+/', '_', $sanitizedContractNumber);
            // Remove multiple consecutive underscores and trim underscores from start/end
            $sanitizedContractNumber = preg_replace('/_+/', '_', $sanitizedContractNumber);
            $sanitizedContractNumber = trim($sanitizedContractNumber, '_');
            // If empty after sanitization, use fallback
            if (empty($sanitizedContractNumber)) {
                $sanitizedContractNumber = 'Unknown';
            }
            $filename = 'Contract_'.$sanitizedContractNumber.'_'.now()->format('Y-m-d').'.pdf';

            // Final sanitization: ensure no path separators in filename
            $filename = str_replace(['/', '\\'], '_', $filename);
            $filename = preg_replace('/[:\*\?"<>\|\s]+/', '_', $filename);
            $filename = preg_replace('/_+/', '_', $filename);
            $filename = trim($filename, '_');

            // Use response()->streamDownload() to avoid filename issues
            return response()->streamDownload(function () use ($pdf) {
                echo $pdf->output();
            }, $filename, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate contract download: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Print contract as PDF (inline view)
     */
    public function print(Contract $contract)
    {
        // Check if user has permission to print contracts (permission-based)
        $user = Auth::user();
        $hasPrintPermission = $user->hasPermission('contracts.print')
                           || $user->hasPermission('marketing.contracts.print')
                           || $user->hasPermission('marketing.contracts.view')
                           || $user->canApprove('contracts');

        if (! $hasPrintPermission) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk print contract.',
            ], 403);
        }

        try {
            $contract->load([
                'customer',
                'quotation.prospect',
                'quotation.survey',
                'marketing',
                'creator',
                'contractRooms.room.building',
                'contractRentals.masterRental',
                'customerSigning1',
                'internalSigning',
                // Catatan klien #19: halaman 1 per Billing Group (NPWP, alamat penagihan, gedung).
                'billingGroups.buildings',
            ]);

            // Generate PDF using DomPDF
            $pdf = Pdf::loadView('marketing.contracts.pdf', compact('contract'));

            // Set PDF options for printing
            $pdf->setPaper('A4', 'portrait');
            $pdf->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'defaultFont' => 'Arial',
            ]);

            // Generate filename - sanitize to remove invalid characters
            $contractNumber = $contract->contract_number ?? 'Unknown';
            // Remove invalid filename characters: / \ : * ? " < > | and any whitespace
            // Also replace any path separators
            $sanitizedContractNumber = str_replace(['/', '\\'], '_', $contractNumber);
            $sanitizedContractNumber = preg_replace('/[:\*\?"<>\|\s]+/', '_', $sanitizedContractNumber);
            // Remove multiple consecutive underscores and trim underscores from start/end
            $sanitizedContractNumber = preg_replace('/_+/', '_', $sanitizedContractNumber);
            $sanitizedContractNumber = trim($sanitizedContractNumber, '_');
            // If empty after sanitization, use fallback
            if (empty($sanitizedContractNumber)) {
                $sanitizedContractNumber = 'Unknown';
            }
            $filename = 'Contract_'.$sanitizedContractNumber.'_'.now()->format('Y-m-d').'.pdf';

            // Final sanitization: ensure no path separators in filename
            $filename = str_replace(['/', '\\'], '_', $filename);
            $filename = preg_replace('/[:\*\?"<>\|\s]+/', '_', $filename);
            $filename = preg_replace('/_+/', '_', $filename);
            $filename = trim($filename, '_');

            // Return PDF inline for printing (using stream() instead of streamDownload())
            // This will display PDF in browser instead of downloading
            return response()->make($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'Cache-Control' => 'public, max-age=0',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate contract print: '.$e->getMessage(),
            ], 500);
        }
    }

    private function generateContractNumber()
    {
        $prefix = 'CT';
        $year = date('Y');
        $month = date('m');

        $lastContract = Contract::where('contract_number', 'like', $prefix.$year.$month.'%')
            ->orderBy('contract_number', 'desc')
            ->first();

        if ($lastContract) {
            $lastNumber = intval(substr($lastContract->contract_number, -4));
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return $prefix.$year.$month.str_pad($newNumber, 4, '0', STR_PAD_LEFT);
    }

    public function lock(Contract $contract)
    {
        $contract->update(['locked' => true]);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract locked successfully',
        ]);
    }

    public function unlock(Contract $contract)
    {
        $contract->update(['locked' => false]);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract unlocked successfully',
        ]);
    }

    public function unapprove(Contract $contract)
    {
        $contract->update(['status' => 'pending']);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract unapproved successfully',
        ]);
    }

    /**
     * Get contracts for dropdown (no authentication required)
     */
    public function getForDropdown(Request $request)
    {
        try {
            // Build query with optional filters
            $query = Contract::with('customer')
                ->select('id', 'contract_number', 'customer_id', 'marketing_id', 'created_by', 'status', 'contract_status');

            // Apply filters if provided
            if ($request->filled('marketing_id')) {
                $marketingId = $request->marketing_id;
                $query->where(function ($q) use ($marketingId) {
                    $q->where('marketing_id', $marketingId)
                        ->orWhere('created_by', $marketingId);
                });
            }

            if ($request->filled('status')) {
                $status = $request->status;
                $query->where(function ($q) use ($status) {
                    $q->where('status', $status)
                        ->orWhere('contract_status', $status);
                });
            }

            $allContracts = $query->get();
            $excludedForRenewalCount = 0;
            $excludedForRenewalQuotationCount = 0;

            // Klien 6 Des 2026 (#26b): JA Change Rental tidak ditawarkan untuk kontrak yang
            // sudah punya SQ Renewal aktif (termasuk Draft) - sama dengan
            // Contract::hasActiveRenewalQuotation(). Satu query untuk seluruh daftar.
            $jobAdviceType = str_replace(' ', '_', strtolower(trim((string) $request->input('job_advice_type', ''))));
            $renewalQuotationContractIds = $request->boolean('for_job_advice') && $jobAdviceType === 'change_rental'
                ? Contract::idsWithActiveRenewalQuotation($allContracts->pluck('id'))
                : [];

            $contracts = $allContracts
                ->filter(function ($contract) use ($request, &$excludedForRenewalCount, &$excludedForRenewalQuotationCount, $renewalQuotationContractIds) {
                    if (! $request->boolean('for_job_advice')) {
                        return true;
                    }

                    if ($contract->hasRenewalSuccessor()) {
                        $excludedForRenewalCount++;

                        return false;
                    }

                    if (in_array((int) $contract->id, $renewalQuotationContractIds, true)) {
                        $excludedForRenewalQuotationCount++;

                        return false;
                    }

                    return true;
                })
                ->values()
                ->map(function ($contract) {
                    return [
                        'id' => $contract->id,
                        'contract_number' => $contract->contract_number,
                        'customer_id' => $contract->customer_id,
                        'customer_name' => $contract->customer ? $contract->customer->name : 'N/A',
                        'marketing_id' => $contract->marketing_id,
                        'created_by' => $contract->created_by,
                        'status' => $contract->status,
                        'contract_status' => $contract->contract_status,
                    ];
                });

            return response()->json([
                'status' => 'success',
                'data' => $contracts,
                'meta' => [
                    'total_matching_filters' => $allContracts->count(),
                    'excluded_for_renewal_count' => $excludedForRenewalCount,
                    'excluded_for_renewal_quotation_count' => $excludedForRenewalQuotationCount,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    public function getOnWallUnitsForJobAdvice(Request $request)
    {
        try {
            $marketingId = $request->filled('marketing_id') ? (int) $request->marketing_id : null;
            $search = trim((string) $request->get('q', ''));

            $units = UnitOnWall::with(['customer', 'building', 'room.building', 'rental', 'serialNumber'])
                ->whereIn('status', $this->activeUnitOnWallStatusesForJobAdvice())
                ->when($search !== '', function ($query) use ($search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('serial_number', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%")
                            ->orWhere('room_name', 'like', "%{$search}%")
                            ->orWhereHas('customer', fn ($customerQuery) => $customerQuery->where('name', 'like', "%{$search}%"))
                            ->orWhereHas('room', fn ($roomQuery) => $roomQuery->where('room_name', 'like', "%{$search}%"));
                    });
                })
                ->latest('id')
                ->limit(100)
                ->get();

            $data = $units
                ->map(function (UnitOnWall $unit) use ($marketingId) {
                    $match = $this->resolveContractForUnitOnWall($unit, $marketingId);

                    if (! $match) {
                        return null;
                    }

                    /** @var Contract $contract */
                    $contract = $match['contract'];
                    $contractRoom = $match['contract_room'];
                    $roomName = $unit->room?->room_name ?: $unit->room_name;
                    $buildingName = $unit->building?->building_name
                        ?? $unit->room?->building?->building_name
                        ?? null;

                    return [
                        'id' => $unit->id,
                        'serial_number' => $unit->serial_number ?: $unit->serialNumber?->serial_number,
                        'status' => $unit->status,
                        'customer_id' => $unit->customer_id,
                        'customer_name' => $unit->customer?->name ?: $unit->company_name,
                        'building_id' => $unit->building_id ?: $unit->room?->building_id,
                        'building_name' => $buildingName,
                        'room_id' => $unit->room_id,
                        'room_name' => $roomName,
                        'rental_name' => $unit->rental?->rental_name ?: $unit->rental_name,
                        // Dipakai form JA Extra untuk memilih rental unit ini di room yang punya >1 rental.
                        'rental_id' => $unit->rental_id,
                        'contract_id' => $contract->id,
                        'contract_number' => $contract->contract_number,
                        'contract_room_id' => $contractRoom?->id,
                        'marketing_id' => $contract->marketing_id ?: $contract->created_by,
                    ];
                })
                ->filter()
                ->values();

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to load Unit On Wall contract candidates for Job Advice Extra: '.$e->getMessage(), [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    /**
     * Get contract details for Job Advice (including contractRooms and contractRentals)
     * Only returns available rooms that haven't been used in previous Job Advices
     */
    public function getForJobAdvice($id)
    {
        try {
            $contract = Contract::with([
                'customer',
                'contractRooms.room.building',
                'contractRentals.masterRental',
                'quotation.quotationDetails',
            ])->findOrFail($id);

            if ($contract->hasRenewalSuccessor()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Contract {$contract->contract_number} sudah direnewal/current contract, sehingga tidak bisa dipakai untuk Job Advice baru.",
                ], 422);
            }

            // Get current job_advice_id if editing (passed via query param)
            $currentJobAdviceId = request('job_advice_id');

            // Fix Issue 2: Get contract_room_ids that are already used in any Job Advice (not cancelled)
            // This prevents the same room from being added to multiple JAs
            $usedContractRoomIds = \App\Models\JobAdviceRoom::whereHas('jobAdvice', function ($q) use ($id, $currentJobAdviceId) {
                $q->where('contract_id', $id)
                    ->whereNotIn('status', ['cancelled']);

                // If editing existing JA, exclude its own rooms from the "used" list
                if ($currentJobAdviceId) {
                    $q->where('job_advice_id', '!=', $currentJobAdviceId);
                }
            })
                ->whereNotNull('contract_room_id')
                ->pluck('contract_room_id')
                ->toArray();

            // JA hasil migrasi Catalyst hanya mencatat install lama — statusnya
            // 'approved' tapi tidak pernah menghasilkan job schedule atau unit-on-wall.
            // Kalau ikut memblokir, kontrak migrasi tidak bisa dibuatkan JA Install
            // maupun Service selamanya. Room-nya tetap ditandai "sudah dipakai" di UI
            // (lihat $usedContractRoomIds) supaya user sadar ada riwayatnya.
            $migratedContractRoomIds = \App\Models\JobAdviceRoom::whereHas('jobAdvice', function ($q) use ($id) {
                $q->where('contract_id', $id)
                    ->whereNotIn('status', ['cancelled'])
                    ->migrated();
            })
                ->whereNotNull('contract_room_id')
                ->pluck('contract_room_id')
                ->toArray();

            $blockingContractRoomIds = array_values(array_diff($usedContractRoomIds, $migratedContractRoomIds));

            // Hengky 10 Des 2026 14.08 (JKT-CA/26-12/0007 renewal ADS-AG/25-12/0127): kontrak renewal
            // tidak punya JA migrasi / Install sendiri - bukti terpasangnya ada di kontrak lama. Ruangan
            // yang terpasang di kontrak pendahulu (rantai renewal) dianggap terpasang juga.
            $predecessorContractIds = array_values(array_diff(Contract::renewalLineageIds((int) $id), [(int) $id]));
            $inheritedInstalledRoomIds = [];
            if ($predecessorContractIds) {
                $predecessorContractRoomIds = \App\Models\JobAdviceRoom::whereHas('jobAdvice', function ($q) use ($predecessorContractIds) {
                    $q->whereIn('contract_id', $predecessorContractIds)
                        ->whereNotIn('status', ['cancelled'])
                        ->where(function ($evidence) {
                            $evidence->migrated()
                                ->orWhereHas('jobSchedules', fn ($js) => $js->whereIn('type', ['install', 'installation'])
                                    ->whereIn('status', ['completed', 'done_job']));
                        });
                })
                    ->whereNotNull('contract_room_id')
                    ->pluck('contract_room_id');
                $inheritedInstalledRoomIds = \App\Models\ContractRoom::whereIn('id', $predecessorContractRoomIds)
                    ->whereNotNull('room_id')
                    ->pluck('room_id')
                    ->map(fn ($roomId) => (int) $roomId)
                    ->all();
            }

            // Format contract rooms for Job Advice selection modal
            // Filter out rooms that don't exist (broken references) AND rooms that are already used
            // MOM: For Extra, Change, Complain, Remove types, we load ALL rooms (even if used)
            // Change Rental always targets a room that is already installed via an earlier JA,
            // so it must be on this list too — otherwise no room is ever selectable for it.
            $type = request('type');
            $typeLower = strtolower((string) $type);
            $shouldIncludeUsedRooms = $type && in_array(strtolower($type), ['extra', 'change', 'complain', 'remove', 'change_unit', 'change unit', 'change_rental', 'change rental', 'removal', 'service']);
            $isServiceJobAdvice = $typeLower === 'service';
            // Tim 30 Nov 2026: Change Rental hanya untuk room yang unitnya sudah terpasang (on wall /
            // install selesai), sama seperti syarat Service. Room yang belum terpasang disembunyikan.
            $isChangeRentalJobAdvice = in_array($typeLower, ['change_rental', 'change rental'], true);
            // Tim 2 Des 2026: Remove juga hanya untuk room yang unitnya masih terpasang (on wall),
            // bukan semua room kontrak - sama seperti Change Rental.
            $isRemoveJobAdvice = in_array($typeLower, ['remove', 'removal'], true);
            // Tim 3 Des 2026: Extra kini memilih ruangan di detail JA (bukan lewat picker Unit On
            // Wall di form). Syaratnya tetap sama: hanya room yang unitnya sudah terpasang.
            $isExtraJobAdvice = $typeLower === 'extra';

            $contractRooms = $contract->contractRooms
                ->filter(function ($contractRoom) use ($contract, $blockingContractRoomIds, $migratedContractRoomIds, $inheritedInstalledRoomIds, $shouldIncludeUsedRooms, $isServiceJobAdvice, $isChangeRentalJobAdvice, $isRemoveJobAdvice, $isExtraJobAdvice, $id) {
                    // Only include rooms that exist
                    // If shouldIncludeUsedRooms is true, we ignore the used filtering
                    if ($contractRoom->room === null) {
                        return false;
                    }

                    if (! $shouldIncludeUsedRooms && in_array($contractRoom->id, $blockingContractRoomIds)) {
                        return false;
                    }

                    if ($isServiceJobAdvice || $isChangeRentalJobAdvice || $isRemoveJobAdvice || $isExtraJobAdvice) {
                        // JA migrasi = bukti install lama dari Catalyst. Migrasi tidak
                        // membawa job schedule maupun unit-on-wall, jadi tanpa ini tidak
                        // ada satu pun room kontrak lama yang lolos syarat Service.
                        $hasMigratedInstall = in_array($contractRoom->id, $migratedContractRoomIds)
                            || in_array((int) $contractRoom->room_id, $inheritedInstalledRoomIds, true);

                        $hasActiveUnit = $hasMigratedInstall
                            || $this->contractRoomHasActiveUnitOnWall($contract, $contractRoom);

                        $hasCompletedInstall = $hasActiveUnit || \App\Models\JobSchedule::whereIn('type', ['install', 'installation'])
                            ->whereIn('status', ['completed', 'done_job'])
                            ->where(function ($query) use ($id, $contractRoom) {
                                $query->where(function ($q) use ($id, $contractRoom) {
                                    $q->whereHas('jobAdvice', function ($jaQuery) use ($id) {
                                        $jaQuery->where('contract_id', $id);
                                    })
                                        ->whereHas('jobAdvice.rooms', function ($roomQuery) use ($contractRoom) {
                                            $roomQuery->where('contract_room_id', $contractRoom->id);
                                        });
                                })
                                    ->orWhere('room_id', $contractRoom->room_id);
                            })
                            ->exists();

                        if (! $hasActiveUnit && ! $hasCompletedInstall) {
                            return false;
                        }

                        // Install selesai tapi unitnya sudah tidak on wall lagi (sudah di-remove):
                        // tidak ada yang bisa di-remove dari room ini. Room tanpa catatan Unit On
                        // Wall sama sekali (data lama) tetap lolos lewat install yang selesai.
                        if ($isRemoveJobAdvice && ! $hasActiveUnit
                            && $this->contractRoomUnitOnWallQuery($contract, $contractRoom)->exists()) {
                            return false;
                        }
                    }

                    return true;
                })
                ->map(function ($contractRoom, $index) use ($contract, $usedContractRoomIds) {
                    // Fix Issue 1: Get ALL rentals matching this room
                    // We need the ID for unique tracking of units
                    $rentalsForRoom = $contract->contractRentals->where('room_id', $contractRoom->room_id);

                    // Fallback to room_name bridge if room_id is empty (legacy data)
                    if ($rentalsForRoom->isEmpty()) {
                        $roomName = $contractRoom->room?->room_name;
                        if ($roomName) {
                            $rentalsForRoom = $contract->contractRentals->where('rental_alias', $roomName);
                        }
                    }

                    // Format rentals for frontend selection
                    $rentalsArray = $rentalsForRoom->map(function ($rental) {
                        return [
                            'id' => $rental->id, // This is contract_rental_id
                            'master_rental_id' => $rental->master_rental_id,
                            'rental_name' => $rental->masterRental?->rental_name ?? ($rental->rental_alias ?: 'Unknown Rental'),
                            'quantity' => $rental->quantity ?? 0,
                            'qty_free' => $rental->qty_free ?? 0,
                        ];
                    })->values()->toArray();

                    // Check if this room is used in another JA
                    $isUsedInOtherJa = in_array($contractRoom->id, $usedContractRoomIds);

                    // Get which JA uses this room (for display)
                    $usedByJa = null;
                    if ($isUsedInOtherJa) {
                        $jaRoom = \App\Models\JobAdviceRoom::where('contract_room_id', $contractRoom->id)
                            ->whereHas('jobAdvice', function ($q) {
                                $q->whereNotIn('status', ['cancelled']);
                            })
                            ->with('jobAdvice:id,job_advice_number,status')
                            ->first();
                        if ($jaRoom && $jaRoom->jobAdvice) {
                            $usedByJa = [
                                'job_advice_number' => $jaRoom->jobAdvice->job_advice_number,
                                'status' => $jaRoom->jobAdvice->status,
                            ];
                        }
                    }

                    return [
                        'id' => $contractRoom->id,
                        'room_id' => $contractRoom->room_id,
                        // First rental for backward compatibility
                        'contract_rental_id' => $rentalsForRoom->first()?->id,
                        'rental_product_id' => $rentalsForRoom->first()?->master_rental_id,
                        // New: All rentals for this room
                        'rentals' => $rentalsArray,
                        'rental_count' => count($rentalsArray),
                        'room' => [
                            'id' => $contractRoom->room->id,
                            'room_name' => $contractRoom->room->room_name,
                            'room_type' => $contractRoom->room->room_type ?? 'N/A',
                            'room_floor' => $contractRoom->room->room_floor ?? 'N/A',
                            'building' => [
                                'id' => $contractRoom->room->building?->id,
                                'nama_gedung' => $contractRoom->room->building?->building_name ?? 'N/A',
                                'name' => $contractRoom->room->building?->building_name ?? 'N/A',
                            ],
                        ],
                        'has_active_unit' => $this->contractRoomHasActiveUnitOnWall($contract, $contractRoom),
                        'active_sn' => $this->getContractRoomActiveSerialNumber($contract, $contractRoom),
                        // Fix Issue 2: Mark if used in another JA
                        'is_used_in_other_ja' => $isUsedInOtherJa,
                        'used_by_ja' => $usedByJa,
                    ];
                })
                ->values();

            // Check for broken rooms (rooms that don't exist, not rooms that are used)
            $totalContractRooms = $contract->contractRooms->count();
            $validRooms = $contract->contractRooms->filter(function ($contractRoom) {
                return $contractRoom->room !== null; // Only count rooms that exist
            })->count();
            $brokenRooms = $totalContractRooms - $validRooms;
            $availableRooms = $contractRooms->count();

            $message = null;
            if ($brokenRooms > 0) {
                $message = "⚠️ Perhatian: Contract ini memiliki {$brokenRooms} ruangan yang tidak valid (data room tidak ditemukan). Silakan hubungi admin untuk memperbaiki data.";
                \Log::warning("Contract {$contract->contract_number} has {$brokenRooms} broken room references", [
                    'contract_id' => $id,
                    'total_rooms' => $totalContractRooms,
                    'valid_rooms' => $validRooms,
                ]);
            }

            return response()->json([
                'status' => 'success',
                'contract_id' => $contract->id,
                'contract_number' => $contract->contract_number,
                'customer_name' => $contract->customer?->name,
                'notes_operation' => $contract->notes_operation, // Exposed for Job Advice notification
                'notes_finance' => $contract->notes_finance,     // Exposed for reference
                'notes_sales' => $contract->notes_sales,         // Exposed for reference
                'contract_rooms' => $contractRooms->values(),    // Primary key expected by JS
                'data' => [
                    'contract_rooms' => $contractRooms->values(), // Fallback nested key
                ],
                'rentals' => $contract->contractRentals, // Also return rentals for reference if needed
                'quotation_details' => $contract->quotation->quotationDetails ?? [],
                'total_rooms' => $availableRooms, // Available rooms (not used yet)
                'total_contract_rooms' => $totalContractRooms,
                'valid_rooms' => $validRooms, // Rooms that exist (not broken)
                'broken_rooms' => $brokenRooms,
                'used_rooms' => count($usedContractRoomIds), // Number of rooms already used
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            \Log::error('Contract getForJobAdvice error: '.$e->getMessage(), [
                'contract_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'contract_rooms' => [],
            ], 500);
        }
    }

    private function contractRoomHasActiveUnitOnWall(Contract $contract, $contractRoom): bool
    {
        return $this->getContractRoomActiveUnitOnWallQuery($contract, $contractRoom)->exists();
    }

    private function getContractRoomActiveSerialNumber(Contract $contract, $contractRoom): ?string
    {
        return $this->getContractRoomActiveUnitOnWallQuery($contract, $contractRoom)->value('serial_number');
    }

    private function getContractRoomActiveUnitOnWallQuery(Contract $contract, $contractRoom)
    {
        return $this->contractRoomUnitOnWallQuery($contract, $contractRoom)
            ->whereIn('status', $this->activeUnitOnWallStatusesForJobAdvice());
    }

    /** Unit On Wall room kontrak ini dengan status apa pun (aktif maupun sudah di-remove). */
    private function contractRoomUnitOnWallQuery(Contract $contract, $contractRoom)
    {
        $room = $contractRoom->room;
        $roomName = trim((string) ($room->room_name ?? ''));
        $normalizedRoomName = mb_strtolower(preg_replace('/\s+/', ' ', $roomName));
        $buildingId = $room->building_id ?? null;

        return \App\Models\UnitOnWall::query()
            ->where('customer_id', $contract->customer_id)
            ->where(function ($query) use ($contractRoom, $buildingId, $normalizedRoomName) {
                if ($contractRoom->room_id) {
                    $query->where('room_id', $contractRoom->room_id);
                }

                if ($buildingId && $normalizedRoomName !== '') {
                    $query->orWhere(function ($roomQuery) use ($buildingId, $normalizedRoomName) {
                        $roomQuery->where('building_id', $buildingId)
                            ->whereRaw('LOWER(TRIM(room_name)) = ?', [$normalizedRoomName]);
                    });
                }
            });
    }

    private function resolveContractForUnitOnWall(UnitOnWall $unit, ?int $marketingId = null): ?array
    {
        if (! $unit->customer_id) {
            return null;
        }

        // Preferred path: the contract the unit was actually installed under, stored at
        // install time. Guessing from customer + room is wrong whenever one room holds
        // units from several contracts - it always lands on the newest contract.
        if ($unit->contract_id) {
            return $this->resolveStoredContractForUnitOnWall($unit, $marketingId);
        }

        $roomId = $unit->room_id;
        $roomName = trim((string) ($unit->room?->room_name ?: $unit->room_name));
        $normalizedRoomName = mb_strtolower(preg_replace('/\s+/', ' ', $roomName));
        $buildingId = $unit->building_id ?: $unit->room?->building_id;

        if (! $roomId && ($normalizedRoomName === '' || ! $buildingId)) {
            return null;
        }

        $contracts = Contract::with(['customer', 'contractRooms.room'])
            ->where('customer_id', $unit->customer_id)
            ->where(function ($query) {
                $query->where('status', 'active')
                    ->orWhere('contract_status', 'active');
            })
            ->when($marketingId, function ($query) use ($marketingId) {
                $query->where(function ($q) use ($marketingId) {
                    $q->where('marketing_id', $marketingId)
                        ->orWhere('created_by', $marketingId);
                });
            })
            ->whereHas('contractRooms', function ($query) use ($roomId, $buildingId, $normalizedRoomName) {
                $query->where(function ($roomQuery) use ($roomId, $buildingId, $normalizedRoomName) {
                    if ($roomId) {
                        $roomQuery->where('room_id', $roomId);
                    }

                    if ($buildingId && $normalizedRoomName !== '') {
                        $roomQuery->orWhereHas('room', function ($masterRoomQuery) use ($buildingId, $normalizedRoomName) {
                            $masterRoomQuery->where('building_id', $buildingId)
                                ->whereRaw('LOWER(TRIM(room_name)) = ?', [$normalizedRoomName]);
                        });
                    }
                });
            })
            ->latest('id')
            ->limit(10)
            ->get();

        foreach ($contracts as $contract) {
            // A contract already renewed into a successor must not be offered for a new
            // Job Advice - getForJobAdvice() rejects it anyway.
            if ($contract->hasRenewalSuccessor()) {
                continue;
            }

            $contractRoom = $this->matchContractRoomForUnitOnWall($contract, $roomId, $buildingId, $normalizedRoomName);

            if ($contractRoom) {
                return [
                    'contract' => $contract,
                    'contract_room' => $contractRoom,
                ];
            }
        }

        return null;
    }

    /**
     * Resolve the contract straight from the linkage stored on the unit at install time.
     * Follows the renewal chain so a renewed unit points at the contract that is live now.
     */
    private function resolveStoredContractForUnitOnWall(UnitOnWall $unit, ?int $marketingId = null): ?array
    {
        $contract = Contract::with(['customer', 'contractRooms.room'])->find($unit->contract_id);

        if (! $contract) {
            return null;
        }

        $contract = $this->followContractRenewalChain($contract);

        if ($this->isTerminatedContract($contract)) {
            return null;
        }

        if ($marketingId
            && (int) $contract->marketing_id !== $marketingId
            && (int) $contract->created_by !== $marketingId) {
            return null;
        }

        $contractRoom = null;

        if ($unit->contract_room_id) {
            $contractRoom = $contract->contractRooms->firstWhere('id', $unit->contract_room_id);
        }

        if (! $contractRoom) {
            // Either the unit predates contract_room_id, or the renewal chain moved us to a
            // different contract - re-match the room on whichever contract we ended up on.
            $roomName = trim((string) ($unit->room?->room_name ?: $unit->room_name));
            $normalizedRoomName = mb_strtolower(preg_replace('/\s+/', ' ', $roomName));
            $buildingId = $unit->building_id ?: $unit->room?->building_id;

            $contractRoom = $this->matchContractRoomForUnitOnWall($contract, $unit->room_id, $buildingId, $normalizedRoomName);
        }

        return [
            'contract' => $contract,
            'contract_room' => $contractRoom,
        ];
    }

    private function matchContractRoomForUnitOnWall(Contract $contract, $roomId, $buildingId, string $normalizedRoomName)
    {
        return $contract->contractRooms->first(function ($contractRoom) use ($roomId, $buildingId, $normalizedRoomName) {
            if ($roomId && (int) $contractRoom->room_id === (int) $roomId) {
                return true;
            }

            $contractRoomName = trim((string) ($contractRoom->room?->room_name ?? ''));
            $contractRoomName = mb_strtolower(preg_replace('/\s+/', ' ', $contractRoomName));

            return $buildingId
                && $normalizedRoomName !== ''
                && (int) ($contractRoom->room?->building_id ?? 0) === (int) $buildingId
                && $contractRoomName === $normalizedRoomName;
        });
    }

    private function followContractRenewalChain(Contract $contract, int $maxHops = 5): Contract
    {
        $seen = [$contract->id => true];

        for ($hop = 0; $hop < $maxHops; $hop++) {
            $successor = $contract->renewedByContract()->first();

            if (! $successor) {
                $successorId = $contract->renewals()
                    ->where('status', \App\Models\ContractRenewal::STATUS_COMPLETED)
                    ->whereNotNull('new_contract_id')
                    ->latest('id')
                    ->value('new_contract_id');

                $successor = $successorId
                    ? Contract::with(['customer', 'contractRooms.room'])->find($successorId)
                    : null;
            }

            if (! $successor || isset($seen[$successor->id])) {
                break;
            }

            $seen[$successor->id] = true;
            $successor->loadMissing(['customer', 'contractRooms.room']);
            $contract = $successor;
        }

        return $contract;
    }

    private function isTerminatedContract(Contract $contract): bool
    {
        $statuses = [
            mb_strtolower(trim((string) $contract->status)),
            mb_strtolower(trim((string) $contract->contract_status)),
        ];

        return (bool) array_intersect($statuses, ['terminated', 'cancelled', 'canceled', 'expired']);
    }

    private function activeUnitOnWallStatusesForJobAdvice(): array
    {
        return ['active', 'installed', 'on_wall', 'on wall', 'onwall'];
    }

    // New methods for enhanced contract management

    /**
     * Get contract remarks by type
     */
    public function getRemarks(Request $request, Contract $contract)
    {
        $query = $contract->contractRemarks()
            ->where('is_active', true)
            ->with(['creator', 'updater'])
            ->orderBy('created_at', 'desc');

        // Optional filter by type
        if ($request->filled('type')) {
            $query->where('remark_type', $request->type);
        }

        $remarks = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $remarks,
        ]);
    }

    /**
     * Store contract remark
     */
    public function storeRemark(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'remark_type' => 'required|in:contract,operation,finance,marketing',
            'remark_content' => 'required|string',
            'is_editable_after_approval' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $remark = $contract->contractRemarks()->create([
            'remark_type' => $request->remark_type,
            'remark_content' => $request->remark_content,
            'is_editable_after_approval' => $request->is_editable_after_approval ?? true,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Remark added successfully',
            'data' => $remark->load(['creator', 'updater']),
        ]);
    }

    /**
     * Update contract remark
     */
    public function updateRemark(Request $request, Contract $contract, ContractRemark $remark)
    {
        $validator = Validator::make($request->all(), [
            'remark_content' => 'required|string',
            'is_editable_after_approval' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $remark->update([
            'remark_content' => $request->remark_content,
            'is_editable_after_approval' => $request->is_editable_after_approval ?? $remark->is_editable_after_approval,
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Remark updated successfully',
            'data' => $remark->load(['creator', 'updater']),
        ]);
    }

    /**
     * Delete contract remark
     */
    public function deleteRemark(Contract $contract, ContractRemark $remark)
    {
        $remark->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Remark deleted successfully',
        ]);
    }

    /**
     * Destroy contract remark (alias for deleteRemark for route compatibility)
     */
    public function destroyRemark(Contract $contract, ContractRemark $remark)
    {
        return $this->deleteRemark($contract, $remark);
    }

    /**
     * Get contract revisions
     */
    public function getRevisions(Contract $contract)
    {
        $revisions = $contract->contractRevisions()
            ->with(['requester', 'approver', 'creator'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $revisions,
        ]);
    }

    /**
     * Create contract revision
     */
    public function createRevision(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'revision_reason' => 'required|string',
            'changed_fields' => 'required|array',
            'old_values' => 'required|array',
            'new_values' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $revisionNumber = 'REV-'.$contract->contract_number.'-'.str_pad($contract->contractRevisions()->count() + 1, 3, '0', STR_PAD_LEFT);

        $revision = $contract->contractRevisions()->create([
            'revision_number' => $revisionNumber,
            'revision_reason' => $request->revision_reason,
            'changed_fields' => $request->changed_fields,
            'old_values' => $request->old_values,
            'new_values' => $request->new_values,
            'status' => 'pending_approval',
            'requested_by' => Auth::id(),
            'requested_at' => now(),
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Revision request created successfully',
            'data' => $revision->load(['requester', 'approver']),
        ]);
    }

    /**
     * Approve contract revision
     */
    public function approveRevision(Request $request, Contract $contract, ContractRevision $revision)
    {
        $validator = Validator::make($request->all(), [
            'approval_notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $revision->update([
            'status' => 'approved',
            'approval_notes' => $request->approval_notes,
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'updated_by' => Auth::id(),
        ]);

        // Apply changes to contract
        foreach ($revision->changed_fields as $field) {
            if (isset($revision->new_values[$field])) {
                $contract->update([$field => $revision->new_values[$field]]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Revision approved and applied successfully',
            'data' => $revision->load(['requester', 'approver']),
        ]);
    }

    /**
     * Reject contract revision
     */
    public function rejectRevision(Request $request, Contract $contract, ContractRevision $revision)
    {
        $validator = Validator::make($request->all(), [
            'approval_notes' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $revision->update([
            'status' => 'rejected',
            'approval_notes' => $request->approval_notes,
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Revision rejected successfully',
            'data' => $revision->load(['requester', 'approver']),
        ]);
    }

    /**
     * Approve contract (change status from waiting_for_approval to active)
     * Only allowed for managers and admin roles
     */
    public function approveContract(Request $request, Contract $contract)
    {
        try {
            // Check permission using canApprove (checks permission checkbox first)
            $user = Auth::user();

            if (! $user->canApprove('contracts')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Anda tidak memiliki akses untuk approve Contract. Pastikan role Anda memiliki permission "Approve" untuk Contracts.',
                ], 403);
            }

            // Check if contract is in waiting_for_approval status
            if ($contract->contract_status !== 'waiting_for_approval') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only contracts with "Waiting for Approval" status can be approved. Current status: '.$contract->contract_status,
                ], 400);
            }

            $renewalBlockReason = $this->getRenewalActivationBlockReason($contract);
            if ($renewalBlockReason) {
                return response()->json([
                    'status' => 'error',
                    'message' => $renewalBlockReason,
                ], 422);
            }

            // Update contract status to active and set approval info
            $contract->update([
                'contract_status' => 'active',
                'approved_by' => Auth::id(),
                'date_approved' => now(),
                'updated_by' => Auth::id(),
            ]);

            // Auto-create Virtual Account for customer if not exists
            $this->createVirtualAccountForContract($contract);
            $this->completeRenewalSourceContractLink($contract);
            $createdOnWallCsrCount = app(ContractOnWallCsrService::class)
                ->createForContract($contract->refresh(), Auth::id(), 'approved');

            if ($createdOnWallCsrCount > 0) {
                app(\App\Services\Finance\InvoiceGenerationService::class)
                    ->attemptAutoInvoiceForContract($contract->id);
            }

            // Tanggal Install sudah diisi wizard sejak draft; komisi new/renewal terbit saat aktif.
            $commissionWarning = $this->calculateInstallCommission($contract->refresh());

            // Log the action
            Log::info("Contract {$contract->contract_number} approved by user ".Auth::id(), [
                'created_on_wall_csr_count' => $createdOnWallCsrCount,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => $createdOnWallCsrCount > 0
                    ? "Contract approved successfully. {$createdOnWallCsrCount} first CSR job(s) created for active Unit On Wall room(s)."
                    : 'Contract approved successfully',
                'data' => [
                    'contract_id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'contract_status' => $contract->contract_status,
                    'approved_by' => $contract->approved_by,
                    'date_approved' => $contract->date_approved,
                    'created_on_wall_csr_count' => $createdOnWallCsrCount,
                ],
                'commission_warning' => $commissionWarning,
            ]);
        } catch (\Exception $e) {
            Log::error("Error approving contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve contract: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Unpost contract (revert status from waiting_for_approval or active to draft)
     */
    public function unpost(Request $request, Contract $contract)
    {
        try {
            // Check if contract is in valid status for unposting
            if (! in_array($contract->contract_status, ['waiting_for_approval', 'active'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only contracts with "Waiting for Approval" or "Active" status can be unposted. Current status: '.$contract->contract_status,
                ], 400);
            }

            // Digital Sign (jawaban klien 23 Nov 2026): kontrak yang sudah ditandatangani = final.
            if (\Illuminate\Support\Facades\Schema::hasTable('contract_signature_requests')
                && app(\App\Services\Marketing\ContractSignatureService::class)->hasAnySignature($contract)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Gagal unpost: kontrak ini sudah ditandatangani secara digital sehingga tidak bisa diubah.',
                ], 400);
            }

            // Check for existing Job Advices that are NOT cancelled
            // We use jobAdvices relationship and filter where status is NOT cancelled
            // Note: soft deleted records are already excluded by default
            $activeJobAdvicesCount = $contract->jobAdvices()
                ->where('status', '!=', 'cancelled')
                ->count();

            if ($activeJobAdvicesCount > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Gagal unpost: Contract ini memiliki {$activeJobAdvicesCount} Job Advice yang aktif. Harap hapus atau batalkan Job Advice terkait terlebih dahulu sebelum melakukan Unpost.",
                ], 400);
            }

            // QA 27 Nov 2026 (BLP-CA/26-11/0005): Job Check Unit Only yang dibuat saat kontrak
            // disetujui menempel ke JA trial (contract_id NULL), jadi lolos dari cek JA di atas dan
            // tertinggal. Kontrak kembali draft = job yang belum dimulai ikut dihapus; approve ulang
            // membuatnya lagi. Job yang sudah berjalan dibiarkan dan dilaporkan.
            $cleanup = DB::transaction(function () use ($contract) {
                $contract->update([
                    'contract_status' => 'draft',
                    'updated_by' => Auth::id(),
                ]);

                return app(OrphanedJobScheduleCleaner::class)
                    ->cleanupForContract($contract, "Contract {$contract->contract_number} di-unpost ke Draft");
            });

            Log::info("Contract {$contract->contract_number} unposted back to draft by user ".Auth::id());

            $message = 'Contract has been successfully unposted and reverted to draft.';
            if (! empty($cleanup['removed'])) {
                $message .= ' '.count($cleanup['removed']).' Job Schedule yang belum dimulai ikut dihapus.';
            }
            if (! empty($cleanup['kept'])) {
                $message .= ' '.count($cleanup['kept']).' Job Schedule yang sudah berjalan tidak diubah.';
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
            ]);

        } catch (\Exception $e) {
            Log::error("Error unposting contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to unpost contract: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reject contract (change status from waiting_for_approval to rejected)
     * Only allowed for managers and admin roles
     */
    public function reject(Request $request, Contract $contract)
    {
        try {
            // Check permission using canApprove (checks permission checkbox first)
            $user = Auth::user();

            if (! $user->canApprove('contracts')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Anda tidak memiliki akses untuk reject Contract. Pastikan role Anda memiliki permission "Approve" untuk Contracts.',
                ], 403);
            }

            // Check if contract is in waiting_for_approval status
            if ($contract->contract_status !== 'waiting_for_approval') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only contracts with "Waiting for Approval" status can be rejected. Current status: '.$contract->contract_status,
                ], 400);
            }

            // Update status to rejected
            $contract->update([
                'contract_status' => 'rejected',
                'updated_by' => Auth::id(),
            ]);

            Log::info("Contract {$contract->contract_number} rejected by user ".Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'Contract has been rejected.',
            ]);

        } catch (\Exception $e) {
            Log::error("Error rejecting contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject contract: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Post contract (activate after signing and verification)
     */
    public function postContract(Request $request, Contract $contract)
    {
        if (! $contract->isReadyForPosting()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Contract is not ready for posting. Please ensure it is approved, signed, and NPWP verified.',
            ], 422);
        }

        $renewalBlockReason = $this->getRenewalActivationBlockReason($contract);
        if ($renewalBlockReason) {
            return response()->json([
                'status' => 'error',
                'message' => $renewalBlockReason,
            ], 422);
        }

        try {
            $contract->post(Auth::id());
            $contract->updateContractStatus('active');

            // Auto-create Virtual Account for customer if not exists
            $this->createVirtualAccountForContract($contract);
            $this->completeRenewalSourceContractLink($contract);
            $createdOnWallCsrCount = app(ContractOnWallCsrService::class)
                ->createForContract($contract->refresh(), Auth::id(), 'posted');

            if ($createdOnWallCsrCount > 0) {
                app(\App\Services\Finance\InvoiceGenerationService::class)
                    ->attemptAutoInvoiceForContract($contract->id);
            }

            // Auto-generate schedule if applicable
            if ($contract->canGenerateSchedule()) {
                $contract->generateScheduleAutomatically();
            }

            $commissionWarning = $this->calculateInstallCommission($contract->refresh());

            return response()->json([
                'status' => 'success',
                'message' => $createdOnWallCsrCount > 0
                    ? "Contract posted successfully. {$createdOnWallCsrCount} first CSR job(s) created for active Unit On Wall room(s)."
                    : 'Contract posted successfully',
                'data' => [
                    'contract' => $contract,
                    'posted_at' => $contract->posted_at,
                    'schedule_generated' => $contract->schedule_generated,
                    'created_on_wall_csr_count' => $createdOnWallCsrCount,
                ],
                'commission_warning' => $commissionWarning,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to post contract: '.$e->getMessage(),
            ], 500);
        }
    }

    private function getRenewalActivationBlockReason(Contract $contract): ?string
    {
        // Pak Hengky 13 Des 2026: kontrak renewal tidak membawa Billing Group lama, jadi wajib
        // diisi ulang (tab Billing Group) sebelum approve.
        if ($contract->quotation?->quotation_type === 'renewal' && ! $contract->billingGroups()->exists()) {
            return 'Billing Group contract renewal belum diisi. Tambahkan dulu di tab Billing Group sebelum approve.';
        }

        // Klien 6 Des 2026 (#25): semua kontrak lama SQ renewal (utama + gabungan) diperiksa.
        return app(\App\Services\Operational\RenewalContractLifecycleService::class)
            ->activationBlockReason($contract);
    }

    private function completeRenewalSourceContractLink(Contract $contract): void
    {
        // Klien 6 Des 2026: semua kontrak lama (utama + gabungan) diselesaikan dan job-nya yang
        // belum final di-Cancel di sini. RV pengurangan & CSR ruangan on-wall dibuat saat JA
        // renewal di-approve (atau di sini bila JA renewal sudah approved lebih dulu).
        app(\App\Services\Operational\RenewalContractLifecycleService::class)
            ->completeSourceContracts($contract);
    }

    /**
     * Generate QR code for contract
     */
    public function generateQrCode(Contract $contract)
    {
        $qrCode = $contract->generateQrCode();

        return response()->json([
            'status' => 'success',
            'message' => 'QR code generated successfully',
            'data' => [
                'qr_code' => $qrCode,
            ],
        ]);
    }

    /**
     * Update editable fields after approval
     */
    public function updateEditableFields(Request $request, Contract $contract)
    {
        // Allow editing if approved OR if we are updating contract_date and status is draft
        $isDraftDateUpdate = $contract->contract_status === 'draft' && $request->has('contract_date');

        if (! $contract->is_approved && ! $isDraftDateUpdate) {
            return response()->json([
                'status' => 'error',
                'message' => 'Contract must be approved to edit these fields',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'signatory_name' => 'nullable|string|max:255',
            'signatory_position' => 'nullable|string|max:255',
            'signatory_npwp' => 'nullable|string|max:255',
            'signatory_address' => 'nullable|string',
            'marketing_name' => 'nullable|string|max:255',
            'marketing_phone' => 'nullable|string|max:255',
            'marketing_email' => 'nullable|email|max:255',
            'contract_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Validate contract_date vs quotation_date
        if ($request->has('contract_date') && $contract->quotation) {
            $contractDate = \Carbon\Carbon::parse($request->contract_date)->startOfDay();
            $quotationDate = \Carbon\Carbon::parse($contract->quotation->quotation_date)->startOfDay();

            if ($contractDate->lt($quotationDate)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tanggal Kontrak ('.$contractDate->format('d/m/Y').') tidak boleh sebelum Tanggal Quotation ('.$quotationDate->format('d/m/Y').')',
                ], 422);
            }
        }

        $editableFields = [
            'signatory_name', 'signatory_position', 'signatory_npwp', 'signatory_address',
            'marketing_name', 'marketing_phone', 'marketing_email',
            'contract_date',
        ];

        $updateData = [];
        foreach ($editableFields as $field) {
            if ($request->has($field)) {
                $updateData[$field] = $request->$field;
            }
        }

        if (! empty($updateData)) {
            $updateData['updated_by'] = Auth::id();
            $contract->update($updateData);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Editable fields updated successfully',
            'data' => $contract,
        ]);
    }

    /**
     * Add digital signature to contract
     */
    public function addDigitalSignature(Request $request, Contract $contract)
    {
        if (! $contract->canBeSigned()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Contract cannot be signed at this time',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'signature_data' => 'required|string',
            'signature_file' => 'nullable|file|mimes:png,jpg,jpeg|max:2048',
            'position' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $signatureData = $request->signature_data;
        $signedBy = Auth::user()->name;
        $position = $request->position ?? Auth::user()->position ?? 'Staff';

        // Handle signature file upload if provided
        $signatureFile = null;
        if ($request->hasFile('signature_file')) {
            $signatureFile = $request->file('signature_file')->store('contracts/signatures', 'public');
        }

        // Add digital signature
        $contract->addDigitalSignature($signatureData, $signedBy, $position);

        // Update signature file if provided
        if ($signatureFile) {
            $contract->update(['digital_signature_file' => $signatureFile]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Digital signature added successfully',
            'data' => [
                'contract' => $contract,
                'signature_status' => $contract->digital_signature_status,
                'signed_at' => $contract->signature_at,
                'signed_by' => $contract->signed_by,
            ],
        ]);
    }

    /**
     * Verify NPWP for contract
     */
    public function verifyNPWP(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'npwp_number' => 'required|string|max:20',
            'verification_data' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $npwpNumber = $request->npwp_number;
        $verificationData = $request->verification_data ?? [];

        // Simulate NPWP verification (in real implementation, integrate with NPWP API)
        $isValid = $this->validateNPWPNumber($npwpNumber);

        if ($isValid) {
            $contract->verifyNPWP($npwpNumber, $verificationData);

            return response()->json([
                'status' => 'success',
                'message' => 'NPWP verified successfully',
                'data' => [
                    'contract' => $contract,
                    'npwp_status' => $contract->npwp_status,
                    'npwp_verified_at' => $contract->npwp_verified_at,
                ],
            ]);
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid NPWP number',
            ], 422);
        }
    }

    /**
     * Generate schedule automatically for contract
     */
    public function generateSchedule(Contract $contract)
    {
        if (! $contract->canGenerateSchedule()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Schedule cannot be generated at this time',
            ], 422);
        }

        try {
            $contract->generateScheduleAutomatically();

            return response()->json([
                'status' => 'success',
                'message' => 'Schedule generated successfully',
                'data' => [
                    'contract' => $contract,
                    'schedule_data' => $contract->schedule_data,
                    'generated_at' => $contract->schedule_generated_at,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate schedule: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update contract status
     */
    public function updateStatus(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:draft,pending_signature,signed,active,completed,cancelled',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $contract->updateContractStatus($request->status);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract status updated successfully',
            'data' => [
                'contract' => $contract,
                'status_badge' => $contract->contract_status_badge,
                'status_text' => $contract->contract_status_text,
            ],
        ]);
    }

    /**
     * Get contract signing status
     */
    public function getSigningStatus(Contract $contract)
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'contract_status' => $contract->contract_status,
                'digital_signature_status' => $contract->digital_signature_status,
                'npwp_status' => $contract->npwp_status,
                'can_be_signed' => $contract->canBeSigned(),
                'can_generate_schedule' => $contract->canGenerateSchedule(),
                'is_ready_for_posting' => $contract->isReadyForPosting(),
                'has_digital_signature' => $contract->hasDigitalSignature(),
                'is_npwp_verified' => $contract->isNPWPVerified(),
                'schedule_generated' => $contract->schedule_generated,
            ],
        ]);
    }

    /**
     * Validate NPWP number (simplified validation)
     */
    private function validateNPWPNumber($npwpNumber)
    {
        // Remove any non-numeric characters
        $npwpNumber = preg_replace('/[^0-9]/', '', $npwpNumber);

        // Check if NPWP number has correct length (15 digits)
        if (strlen($npwpNumber) !== 15) {
            return false;
        }

        // Basic NPWP validation (in real implementation, use NPWP API)
        return true;
    }

    /**
     * Finalize Contract (change status from draft to waiting_for_approval)
     * Marketing Staff submits contract for manager approval
     */
    // Save Draft (placeholder/compatibility method)
    public function saveDraft(Request $request, Contract $contract)
    {
        // For now, it just returns success as requested by the frontend flow
        // The contract remains in draft status as it already is
        return response()->json([
            'status' => 'success',
            'message' => 'Draft berhasil disimpan',
            'data' => $contract,
        ]);
    }

    public function finalize(Request $request, Contract $contract)
    {
        try {
            // Check if contract is in draft status
            if ($contract->contract_status !== 'draft') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only draft contracts can be finalized. Current status: '.$contract->contract_status,
                ], 400);
            }

            $missingBillingGroupBuildings = $this->getBuildingsMissingBillingGroup($contract);

            if ($missingBillingGroupBuildings->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Contract belum bisa difinalize. Building berikut belum memiliki billing group: '.
                        $missingBillingGroupBuildings->pluck('name')->implode(', '),
                    'data' => [
                        'missing_buildings' => $missingBillingGroupBuildings->values(),
                    ],
                ], 422);
            }

            // Update contract status to waiting_for_approval (requires manager approval)
            $contract->update([
                'contract_status' => 'waiting_for_approval',
                'updated_by' => Auth::id(),
            ]);

            // Log the action
            Log::info("Contract {$contract->contract_number} submitted for approval by user ".Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'Contract submitted for approval successfully. Waiting for manager approval.',
                'data' => [
                    'contract_id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'contract_status' => $contract->contract_status,
                ],
            ]);

        } catch (\Exception $e) {
            Log::error("Error finalizing contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to finalize contract: '.$e->getMessage(),
            ], 500);
        }
    }

    private function getBuildingsMissingBillingGroup(Contract $contract)
    {
        $contract->loadMissing([
            'contractRooms.room.building',
            'contractSurveys.survey.building',
        ]);

        $contractBuildings = collect();

        foreach ($contract->contractRooms as $contractRoom) {
            $building = $contractRoom->room?->building ?? $contractRoom->building;
            if ($building) {
                $contractBuildings->push($building);
            }
        }

        foreach ($contract->contractSurveys as $contractSurvey) {
            $building = $contractSurvey->survey?->building;
            if ($building) {
                $contractBuildings->push($building);
            }
        }

        $contractBuildings = $contractBuildings->unique('id')->values();

        if ($contractBuildings->isEmpty()) {
            return collect();
        }

        $billingGroupIds = BillingGroup::where('contract_id', $contract->id)
            ->where('is_active', true)
            ->pluck('id');

        if ($billingGroupIds->isEmpty()) {
            return $contractBuildings->map(fn ($building) => [
                'id' => $building->id,
                'name' => $building->building_name ?? 'Building #'.$building->id,
            ]);
        }

        $assignedBuildingIds = BillingGroupBuilding::whereIn('billing_group_id', $billingGroupIds)
            ->where('is_active', true)
            ->distinct()
            ->pluck('building_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $contractBuildings
            ->reject(fn ($building) => in_array((int) $building->id, $assignedBuildingIds, true))
            ->map(fn ($building) => [
                'id' => $building->id,
                'name' => $building->building_name ?? 'Building #'.$building->id,
            ])
            ->values();
    }

    public function updateNotes(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'notes_operation' => 'nullable|string',
            'notes_finance' => 'nullable|string',
            'notes_sales' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $user = Auth::user();
            $canEditOperation = $user->hasRoleStartingWith('Operational') || $user->hasRoleStartingWith('Marketing') || $user->hasManagementBypassRole() || $user->hasRole('Admin');
            $canEditFinance = $user->hasRoleStartingWith('Finance') || $user->hasRoleStartingWith('Marketing') || $user->hasManagementBypassRole() || $user->hasRole('Admin');
            $canEditSales = $user->hasRoleStartingWith('Marketing') || $user->hasManagementBypassRole() || $user->hasRole('Admin');

            $updateData = ['updated_by' => Auth::id()];
            if ($canEditOperation) {
                $updateData['notes_operation'] = $request->notes_operation;
            }
            if ($canEditFinance) {
                $updateData['notes_finance'] = $request->notes_finance;
            }
            if ($canEditSales) {
                $updateData['notes_sales'] = $request->notes_sales;
            }

            $contract->update($updateData);

            return response()->json([
                'status' => 'success',
                'message' => 'Contract notes updated successfully',
                'data' => $contract->fresh(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update contract notes: '.$e->getMessage(),
            ], 500);
        }
    }

    public function uploadFile(Request $request, Contract $contract)
    {
        // Fetch allowed file types from MasterOption
        $allowedTypes = \App\Models\MasterOption::where('name', 'Contract File Type')
            ->first()
            ?->optionDetails
            ->pluck('code')
            ->toArray() ?? [];

        // Fallback to default types if MasterOption not found or empty
        if (empty($allowedTypes)) {
            $allowedTypes = ['contract_scan', 'tax_scan', 'npwp_scan', 'invoice', 'payment_proof', \App\Models\ContractFile::TYPE_CONTRACT_BALIK, 'other'];
        }

        // Check permission for uploading files
        // Extended: Allow anyone who can view contracts or has marketing role to upload files
        // Only approval/delete remains restricted
        $user = Auth::user();
        if (! $user->hasPermission('marketing.contract_files.create') &&
            ! $user->hasPermission('marketing.contracts.view') &&
            ! $user->hasRole('Marketing')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk upload file kontrak.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240', // Max 10MB
            'file_type' => 'required|string|in:'.implode(',', $allowedTypes),
            // Tim 30 Nov 2026: pelengkap invoice bisa dicentang sejak upload.
            'is_invoice_attachment' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $file = $request->file('file');

            // IMPORTANT: Get file properties BEFORE moving the file
            // Once file is moved, the temporary file no longer exists
            $originalName = $file->getClientOriginalName();
            $fileSize = $file->getSize();
            $mimeType = $file->getMimeType();

            // Create directory if not exists
            $uploadPath = public_path('uploads/contracts');
            if (! file_exists($uploadPath)) {
                mkdir($uploadPath, 0755, true);
            }

            // Generate unique filename
            $filename = time().'_'.$originalName;

            // Move file to public/uploads/contracts
            $file->move($uploadPath, $filename);

            // Create ContractFile record
            $contractFile = \App\Models\ContractFile::create([
                'contract_id' => $contract->id,
                'file_type' => $request->file_type,
                'file_name' => $originalName,
                'file_path' => 'uploads/contracts/'.$filename,
                'file_size' => $fileSize,
                'mime_type' => $mimeType,
                'uploaded_by' => Auth::id(),
                'uploaded_at' => now(),
                'verification_status' => 'pending',
                'is_invoice_attachment' => $request->filled('is_invoice_attachment')
                    ? $request->boolean('is_invoice_attachment')
                    : null,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'File uploaded successfully. Waiting for verification.',
                'data' => $contractFile->load(['uploader', 'verifier']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload file: '.$e->getMessage(),
            ], 500);
        }
    }

    public function verifyFile(Request $request, Contract $contract, $fileId)
    {
        $validator = Validator::make($request->all(), [
            'verification_notes' => 'nullable|string',
            // Spec Report 24 Nov 2026 poin 1: Ya/Tidak jadi pelengkap invoice.
            'is_invoice_attachment' => 'required|boolean',
        ], [
            'is_invoice_attachment.required' => 'Pilih apakah file ini menjadi pelengkap invoice (Ya/Tidak).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $contractFile = \App\Models\ContractFile::where('contract_id', $contract->id)
                ->where('id', $fileId)
                ->firstOrFail();

            // Check permission
            if (! Auth::user()->hasPermission('marketing.contract_files.approve') && ! Auth::user()->canApprove('contract_files')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Anda tidak memiliki akses untuk memverifikasi file.',
                ], 403);
            }

            $contractFile->verify(
                Auth::id(),
                $request->verification_notes ?? 'File verified'
            );

            // Pelengkap invoice = Ya: salin ke lampiran invoice kontrak yang sudah ada.
            app(\App\Services\Marketing\ContractFileInvoiceAttachmentService::class)
                ->setAttachment($contractFile->fresh(), $request->boolean('is_invoice_attachment'));

            return response()->json([
                'status' => 'success',
                'message' => 'File verified successfully',
                'data' => $contractFile->fresh()->load(['uploader', 'verifier']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to verify file: '.$e->getMessage(),
            ], 500);
        }
    }

    public function rejectFile(Request $request, Contract $contract, $fileId)
    {
        $validator = Validator::make($request->all(), [
            'verification_notes' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $contractFile = \App\Models\ContractFile::where('contract_id', $contract->id)
                ->where('id', $fileId)
                ->firstOrFail();

            // Check permission
            if (! Auth::user()->hasPermission('marketing.contract_files.approve') && ! Auth::user()->canApprove('contract_files')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Anda tidak memiliki akses untuk reject file.',
                ], 403);
            }

            $contractFile->reject(
                Auth::id(),
                $request->verification_notes
            );

            return response()->json([
                'status' => 'success',
                'message' => 'File rejected successfully',
                'data' => $contractFile->fresh()->load(['uploader', 'verifier']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject file: '.$e->getMessage(),
            ], 500);
        }
    }

    public function deleteFile(Contract $contract, $fileId)
    {
        // Check if user has permission to delete files (using permission checkbox)
        $user = Auth::user();

        // Check for delete permission or approve permission (managers can delete)
        // Standardized to marketing.contract_files.delete
        $hasPermission = $user->hasPermission('marketing.contract_files.delete')
                      || $user->hasPermission('marketing.contracts.delete') // Legacy/Fallback
                      || $user->canApprove('contract_files'); // Approvers usually can delete too

        if (! $hasPermission) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk menghapus file. Pastikan role Anda memiliki permission "Delete" Contract Files.',
            ], 403);
        }

        try {
            $contractFile = \App\Models\ContractFile::where('contract_id', $contract->id)
                ->where('id', $fileId)
                ->firstOrFail();

            // Cleanup linked invoice files to prevent broken links
            $cleanPath = str_replace('uploads/', '', $contractFile->file_path);
            \App\Models\InvoiceFile::where('file_path', $cleanPath)->delete();

            $contractFile->deleteFile();

            Log::info("Contract file {$fileId} deleted from contract {$contract->contract_number} by user ".Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'File deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete file: '.$e->getMessage(),
            ], 500);
        }
    }

    public function getFiles(Contract $contract, Request $request)
    {
        try {
            $query = $contract->contractFiles()->with(['uploader', 'verifier']);

            // Filter by verification status
            if ($request->filled('status')) {
                if ($request->status === 'pending') {
                    $query->pending();
                } elseif ($request->status === 'verified') {
                    $query->verified();
                } elseif ($request->status === 'rejected') {
                    $query->rejected();
                }
            }

            $files = $query->latest()->get();

            return response()->json([
                'status' => 'success',
                'data' => $files,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get files: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Auto-create Virtual Account for customer when contract becomes active
     */
    public function createVirtualAccountForContract(Contract $contract)
    {
        try {
            // Load customer relationship
            $contract->load('customer');

            if (! $contract->customer) {
                Log::warning("Contract {$contract->contract_number} has no customer, skipping VA creation");

                return;
            }

            $customer = $contract->customer;

            // Check if a *usable* VA already exists for this customer.
            // Legacy Catalyst imports stuffed free text like "Bank Name - Holder (12345)"
            // into account_number, which matches an account_name filter but is not a
            // real generated VA (real ones are digits-only) — filtering to ctype_digit
            // stops that legacy junk from permanently blocking auto-generation of a
            // proper VA number for the customer.
            //
            // Matching is customer_id-exact, or account_name-exact as a fallback for
            // legacy rows that predate customer_id being recorded (importer always set
            // account_name to the customer's full name verbatim). Do NOT use a `LIKE
            // %name%` substring match here: two different customers whose names share a
            // substring (e.g. "Agustina" vs "Agustina Rahayu") would false-positive
            // against each other's VA and silently block generation for one of them.
            // QA 23 Nov: VA otomatis mengikuti Bank Payment billing group kontrak. Dulu kolom
            // billing_groups.bank_payment_id dibaca padahal tak ada, jadi selalu jatuh ke bank
            // default (BCA) walau billing group memakai mis. PSI BII.
            $bankPayment = $this->resolveBillingGroupBankPayment($contract);

            // If not found, try to get default bank payment
            if (! $bankPayment) {
                $bankPayment = \App\Models\BankPayment::where('is_default_va', true)
                    ->where('is_active', true)
                    ->first();
            }

            // If still not found, get first active bank payment
            if (! $bankPayment) {
                $bankPayment = \App\Models\BankPayment::where('is_active', true)->first();
            }

            if (! $bankPayment) {
                Log::warning("No bank payment found for contract {$contract->contract_number}, skipping VA creation");

                return;
            }

            // Check if a *usable* VA already exists for this customer AT THIS BANK.
            // Legacy Catalyst imports stuffed free text like "Bank Name - Holder (12345)"
            // into account_number, which matches an account_name filter but is not a
            // real generated VA (real ones are digits-only) — filtering to ctype_digit
            // stops that legacy junk from permanently blocking auto-generation of a
            // proper VA number for the customer.
            //
            // Matching is customer_id-exact, or account_name-exact as a fallback for
            // legacy rows that predate customer_id being recorded (importer always set
            // account_name to the customer's full name verbatim). Do NOT use a `LIKE
            // %name%` substring match here: two different customers whose names share a
            // substring (e.g. "Agustina" vs "Agustina Rahayu") would false-positive
            // against each other's VA and silently block generation for one of them.
            // VA di bank lain tidak menghalangi (customer bisa punya VA per bank).
            $existingVA = \App\Models\CompanyVirtualAccount::where(function ($query) use ($customer) {
                $query->where('customer_id', $customer->id)
                    ->orWhere('account_name', $customer->name);
            })
                ->get()
                ->first(fn ($va) => filled($va->account_number) && ctype_digit($va->account_number)
                    && (empty($va->bank_payment_id) || (int) $va->bank_payment_id === (int) $bankPayment->id));

            if ($existingVA) {
                // Rows matched only via the name/description fallback (pre-dating the
                // customer_id fix) are otherwise invisible to Contract::collectCustomerVirtualAccounts(),
                // which looks up by customer_id only — self-heal them here instead of
                // requiring a separate backfill pass.
                if (empty($existingVA->customer_id)) {
                    $existingVA->update(['customer_id' => $customer->id]);
                }

                Log::info("Virtual Account already exists for customer {$customer->name} (ID: {$customer->id}, VA ID: {$existingVA->id})");

                // Tim 3 Des 2026 (MARS-CA/26-12/0003): VA kontrak dulu tetap VA bank lain.
                $contract->syncVirtualAccountToBillingBank();

                return;
            }

            // Get company (default to company_id = 7 or customer's company if exists)
            $companyId = 7; // Default company ID
            if ($customer->company_id) {
                $companyId = $customer->company_id;
            }

            // Nomor = prefix VA Bank Payment + suffix berurutan (aturan sama dgn VA manual);
            // bank tanpa prefix tetap memakai kode perusahaan (88997...).
            $accountNumber = \App\Models\CompanyVirtualAccount::generateAccountNumberForBank($bankPayment, $companyId);

            // Create Virtual Account
            $virtualAccount = \App\Models\CompanyVirtualAccount::create([
                'company_id' => $companyId,
                'customer_id' => $customer->id,
                'bank_payment_id' => $bankPayment->id,
                'account_number' => $accountNumber,
                'account_name' => $customer->name,
                'description' => "Auto-generated for customer: {$customer->name} (Contract: {$contract->contract_number})",
                'is_active' => true,
                'notes' => "Auto-created when contract {$contract->contract_number} became active",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            Log::info("Virtual Account created automatically for customer {$customer->name} (VA ID: {$virtualAccount->id}, Account Number: {$accountNumber})");

            // Tim 3 Des 2026 (MARS-CA/26-12/0003): VA baru di bank Billing Group dulu dibuat tapi
            // contracts.virtual_account (dipakai cetak kontrak & invoice) tetap VA bank default.
            $contract->syncVirtualAccountToBillingBank();

            return $virtualAccount;
        } catch (\Exception $e) {
            Log::error("Failed to create Virtual Account for contract {$contract->contract_number}: ".$e->getMessage());

            // Don't throw exception, just log the error
            return null;
        }
    }

    /**
     * Bank Payment yang dipilih di billing group kontrak. billing_groups tidak menyimpan
     * bank_payment_id; form menyimpan teks "Bank - Nama Akun (No Rekening)" di
     * virtual_account_number dan nama bank di bank_name.
     */
    private function resolveBillingGroupBankPayment(Contract $contract): ?\App\Models\BankPayment
    {
        $groups = collect();
        if (method_exists($contract, 'billingGroups')) {
            $groups = $contract->billingGroups()->orderBy('id')->get();
        }
        if ($groups->isEmpty() && $contract->billingGroup) {
            $groups = collect([$contract->billingGroup]);
        }

        foreach ($groups as $group) {
            if (! empty($group->bank_payment_id)) {
                $byId = \App\Models\BankPayment::find($group->bank_payment_id);
                if ($byId) {
                    return $byId;
                }
            }

            $text = (string) ($group->virtual_account_number ?? '');
            if (preg_match('/\(([^()]+)\)\s*$/', $text, $match)) {
                $accountNumber = trim($match[1]);
                $byAccount = \App\Models\BankPayment::where('account_number', $accountNumber)
                    ->orderByDesc('is_active')
                    ->first();
                if ($byAccount) {
                    return $byAccount;
                }
            }

            $bankName = trim((string) ($group->bank_name ?? ''));
            if ($bankName !== '') {
                $matches = \App\Models\BankPayment::where('is_active', true)
                    ->whereHas('bank', fn ($bank) => $bank->where('bank_name', $bankName)->orWhere('name', $bankName))
                    ->get();
                if ($matches->count() === 1) {
                    return $matches->first();
                }
            }
        }

        return null;
    }

    // ================================================
    // Contract Room Management Methods
    // ================================================

    /**
     * Get buildings available for room management (from contract surveys)
     */
    public function getBuildingsForRooms(Contract $contract)
    {
        try {
            $buildings = collect();

            // Get buildings from contract surveys
            $contractSurveys = $contract->contractSurveys()->with('survey.building')->get();

            foreach ($contractSurveys as $contractSurvey) {
                if ($contractSurvey->survey && $contractSurvey->survey->building) {
                    $building = $contractSurvey->survey->building;
                    if (! $buildings->contains('id', $building->id)) {
                        $buildings->push([
                            'id' => $building->id,
                            'nama_gedung' => $building->building_name,
                            'name' => $building->name,
                        ]);
                    }
                }
            }

            // Also get buildings from existing contract rooms
            $contractRooms = $contract->contractRooms()->with('room.building')->get();
            foreach ($contractRooms as $contractRoom) {
                if ($contractRoom->room && $contractRoom->room->building) {
                    $building = $contractRoom->room->building;
                    if (! $buildings->contains('id', $building->id)) {
                        $buildings->push([
                            'id' => $building->id,
                            'nama_gedung' => $building->building_name,
                            'name' => $building->name,
                        ]);
                    }
                }
            }

            return response()->json([
                'success' => true,
                'buildings' => $buildings->values(),
            ]);
        } catch (\Exception $e) {
            Log::error("Error getting buildings for contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to get buildings: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get single contract room details for editing
     */
    public function getContractRoom($contractRoomId)
    {
        try {
            $contractRoom = \App\Models\ContractRoom::with(['room.building', 'contract'])
                ->findOrFail($contractRoomId);

            return response()->json([
                'success' => true,
                'data' => $contractRoom,
            ]);
        } catch (\Exception $e) {
            Log::error("Error getting contract room {$contractRoomId}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to get room: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Add a new room to contract
     */
    public function addRoom(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'room_id' => 'required|exists:master_rooms,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check if contract is in draft status
        if ($contract->contract_status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Rooms can only be added to draft contracts',
            ], 400);
        }

        try {
            // Check if room already exists in contract
            $existingRoom = \App\Models\ContractRoom::where('contract_id', $contract->id)
                ->where('room_id', $request->room_id)
                ->first();

            if ($existingRoom) {
                return response()->json([
                    'success' => false,
                    'message' => 'This room is already added to the contract',
                ], 400);
            }

            $contractRoom = \App\Models\ContractRoom::create([
                'contract_id' => $contract->id,
                'room_id' => $request->room_id,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            Log::info("Room {$request->room_id} added to contract {$contract->contract_number} by user ".Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Room added successfully',
                'data' => $contractRoom->load(['room.building']),
            ]);
        } catch (\Exception $e) {
            Log::error("Error adding room to contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to add room: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update contract room
     */
    public function updateRoom(Request $request, Contract $contract, $contractRoomId)
    {
        $validator = Validator::make($request->all(), [
            'room_id' => 'required|exists:master_rooms,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check if contract is in draft status
        if ($contract->contract_status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Rooms can only be updated in draft contracts',
            ], 400);
        }

        try {
            $contractRoom = \App\Models\ContractRoom::where('contract_id', $contract->id)
                ->where('id', $contractRoomId)
                ->firstOrFail();

            // Check if new room is not a duplicate
            if ($request->room_id != $contractRoom->room_id) {
                $duplicate = \App\Models\ContractRoom::where('contract_id', $contract->id)
                    ->where('room_id', $request->room_id)
                    ->where('id', '!=', $contractRoomId)
                    ->first();

                if ($duplicate) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This room is already added to the contract',
                    ], 400);
                }
            }

            $contractRoom->update([
                'room_id' => $request->room_id,
                'updated_by' => Auth::id(),
            ]);

            Log::info("Contract room {$contractRoomId} updated in contract {$contract->contract_number} by user ".Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Room updated successfully',
                'data' => $contractRoom->fresh()->load(['room.building']),
            ]);
        } catch (\Exception $e) {
            Log::error("Error updating contract room {$contractRoomId}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update room: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete contract room
     */
    public function deleteRoom($contractRoomId)
    {
        try {
            $contractRoom = \App\Models\ContractRoom::with('contract')->findOrFail($contractRoomId);

            // Check if contract is in draft status
            if ($contractRoom->contract->contract_status !== 'draft') {
                return response()->json([
                    'success' => false,
                    'message' => 'Rooms can only be deleted from draft contracts',
                ], 400);
            }

            $contractNumber = $contractRoom->contract->contract_number;
            $roomId = $contractRoom->room_id;
            $contractRoom->delete();

            Log::info("Contract room (room_id: {$roomId}) deleted from contract {$contractNumber} by user ".Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Room deleted successfully',
            ]);
        } catch (\Exception $e) {
            Log::error("Error deleting contract room {$contractRoomId}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete room: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk approve contract files
     * Only allowed for admin, manager, supervisor, and similar roles
     */
    public function bulkApproveFiles(Request $request, Contract $contract)
    {
        $validator = Validator::make($request->all(), [
            'file_ids' => 'required|array|min:1',
            'file_ids.*' => 'required|integer|exists:contract_files,id',
            'is_invoice_attachment' => 'required|boolean',
        ], [
            'is_invoice_attachment.required' => 'Pilih apakah file menjadi pelengkap invoice (Ya/Tidak).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check if user has permission to approve files
        if (! Auth::user()->canApprove('contract_files')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki izin untuk menyetujui file kontrak. Hubungi admin untuk mendapatkan permission contract_files.approve.',
            ], 403);
        }

        try {
            $approvedCount = 0;
            $errors = [];

            foreach ($request->file_ids as $fileId) {
                $contractFile = \App\Models\ContractFile::where('contract_id', $contract->id)
                    ->where('id', $fileId)
                    ->first();

                if (! $contractFile) {
                    $errors[] = "File ID {$fileId} not found in this contract";

                    continue;
                }

                if ($contractFile->verification_status === 'verified') {
                    continue; // Already verified, skip
                }

                // Approve the file
                $contractFile->verify(
                    Auth::id(),
                    'Bulk approved'
                );
                app(\App\Services\Marketing\ContractFileInvoiceAttachmentService::class)
                    ->setAttachment($contractFile->fresh(), $request->boolean('is_invoice_attachment'));
                $approvedCount++;
            }

            $message = "{$approvedCount} file(s) approved successfully.";
            if (! empty($errors)) {
                $message .= ' Errors: '.implode(', ', $errors);
            }

            Log::info("Bulk file approval for contract {$contract->contract_number}: {$approvedCount} files approved by user ".Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'approved_count' => $approvedCount,
                'errors' => $errors,
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to bulk approve files for contract {$contract->id}: ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve files: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Spec Report 24 Nov 2026 poin 1: ubah Ya/Tidak pelengkap invoice untuk file yang sudah verified.
     */
    public function updateFileInvoiceAttachment(Request $request, Contract $contract, $fileId)
    {
        $validator = Validator::make($request->all(), [
            'is_invoice_attachment' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $contractFile = \App\Models\ContractFile::where('contract_id', $contract->id)
            ->where('id', $fileId)
            ->firstOrFail();

        // Tim 30 Nov 2026: centang pelengkap invoice tersedia sejak upload. File pending boleh
        // diatur oleh pengunggahnya (baru ikut invoice setelah diverifikasi); file verified tetap
        // hanya oleh approver file kontrak. File rejected tidak bisa.
        $isApprover = Auth::user()->hasPermission('marketing.contract_files.approve') || Auth::user()->canApprove('contract_files');
        $isPendingUploader = $contractFile->verification_status === 'pending'
            && (int) $contractFile->uploaded_by === (int) Auth::id();

        if (! $isApprover && ! $isPendingUploader) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses untuk mengubah pelengkap invoice.',
            ], 403);
        }

        if (! in_array($contractFile->verification_status, ['pending', 'verified'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pelengkap invoice tidak bisa diatur untuk file yang ditolak.',
            ], 422);
        }

        $attach = $request->boolean('is_invoice_attachment');
        app(\App\Services\Marketing\ContractFileInvoiceAttachmentService::class)->setAttachment($contractFile, $attach);

        return response()->json([
            'status' => 'success',
            'message' => $attach
                ? 'File dijadikan pelengkap invoice.'
                : 'File tidak lagi menjadi pelengkap invoice.',
        ]);
    }

    /**
     * Toggle BA Files Supported status for a contract
     */
    public function toggleBaFilesSupported(Request $request, Contract $contract)
    {
        try {
            $value = $request->input('ba_files_supported');
            $baFilesSupported = filter_var($value, FILTER_VALIDATE_BOOLEAN);

            $contract->update([
                'ba_files_supported' => $baFilesSupported,
                'updated_by' => Auth::id(),
            ]);

            // NEW: If BA files requirement is turned OFF, try to auto-generate invoices
            if (! $baFilesSupported) {
                try {
                    $invoiceService = app(\App\Services\Finance\InvoiceGenerationService::class);
                    $invoiceService->attemptAutoInvoiceForContract($contract->id);
                } catch (\Exception $e) {
                    Log::error("Failed to trigger auto-invoice after disabling ba_files_supported for contract {$contract->contract_number}: ".$e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Status BA Files Supported berhasil diperbarui.',
                'ba_files_supported' => $contract->ba_files_supported,
            ]);
        } catch (\Exception $e) {
            Log::error('ContractController@toggleBaFilesSupported error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui status: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Customer PO Number boleh diisi/diubah kapan pun, termasuk setelah kontrak di-post
     * (UAT 19 Nov). Invoice menyalin PO saat dibuat, jadi invoice yang belum lunas/batal dan
     * masih memakai PO lama (atau kosong) ikut diperbarui supaya cetakannya benar.
     */
    /**
     * MOM 19 Nov 2026 p6: Suspend room kontrak mulai tanggal tertentu. Room yang di-suspend
     * terkunci: job-nya tidak bisa dikerjakan di aplikasi teknisi maupun web.
     */
    public function suspendRooms(Request $request, Contract $contract)
    {
        $validated = $request->validate([
            'contract_room_ids' => 'required|array|min:1',
            'contract_room_ids.*' => 'integer',
            'suspend_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $count = app(\App\Services\Operational\ContractRoomSuspensionService::class)->suspend(
                $contract,
                $validated['contract_room_ids'],
                $validated['suspend_date'],
                Auth::id(),
                $validated['notes'] ?? null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $count
                ? "{$count} room di-suspend mulai ".\App\Services\Operational\ContractRoomSuspensionService::formatDate($validated['suspend_date']).'.'
                : 'Room yang dipilih sudah dalam status suspend.',
            'count' => $count,
        ]);
    }

    public function unsuspendRooms(Request $request, Contract $contract)
    {
        $validated = $request->validate([
            'contract_room_ids' => 'required|array|min:1',
            'contract_room_ids.*' => 'integer',
            // 3 Des 2026: job room mulai tanggal ini jalan lagi; job di periode suspend tetap terkunci.
            'unsuspend_date' => 'nullable|date',
        ]);

        $unsuspendDate = \Illuminate\Support\Carbon::parse($validated['unsuspend_date'] ?? now())->toDateString();

        try {
            $count = app(\App\Services\Operational\ContractRoomSuspensionService::class)
                ->unsuspend($contract, $validated['contract_room_ids'], Auth::id(), $unsuspendDate);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $label = \App\Services\Operational\ContractRoomSuspensionService::formatDate($unsuspendDate);

        return response()->json([
            'success' => true,
            'message' => $count
                ? "{$count} room di-unsuspend mulai {$label}; job mulai tanggal itu bisa dikerjakan lagi, job di periode suspend tetap suspend."
                : 'Room yang dipilih tidak sedang di-suspend.',
            'count' => $count,
        ]);
    }

    /**
     * MOM 19 Nov 2026 p4: Basis SQ (rental / ruangan) di Contract Information, boleh diubah walau
     * kontrak sudah aktif karena memengaruhi printout.
     */
    public function updatePriceBasis(Request $request, Contract $contract)
    {
        $validated = $request->validate([
            'price_basis' => 'required|in:rental,room',
        ]);

        $contract->update([
            'price_basis' => $validated['price_basis'],
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Basis Harga disimpan: '.($validated['price_basis'] === 'room' ? 'Basis Ruangan' : 'Basis Rental').'.',
            'price_basis' => $validated['price_basis'],
        ]);
    }

    public function updatePoNumber(Request $request, Contract $contract)
    {
        $validated = $request->validate([
            'po_number' => 'nullable|string|max:255',
        ]);

        $newPo = trim((string) ($validated['po_number'] ?? '')) ?: null;
        $oldPo = $contract->po_number;

        try {
            $updatedInvoices = DB::transaction(function () use ($contract, $newPo, $oldPo) {
                $contract->update([
                    'po_number' => $newPo,
                    'updated_by' => Auth::id(),
                ]);

                return DB::table('invoices')
                    ->where('contract_id', $contract->id)
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', ['paid', 'cancelled'])
                    ->whereNotIn('invoice_status', ['paid', 'cancelled', 'Paid', 'Cancelled'])
                    ->where(function ($q) use ($oldPo) {
                        $q->whereNull('po_number')->orWhere('po_number', '');
                        if ($oldPo !== null && $oldPo !== '') {
                            $q->orWhere('po_number', $oldPo);
                        }
                    })
                    ->update(['po_number' => $newPo, 'updated_at' => now()]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Customer PO Number disimpan.'.($updatedInvoices ? " {$updatedInvoices} invoice yang belum lunas ikut diperbarui." : ''),
                'po_number' => $newPo,
            ]);
        } catch (\Exception $e) {
            Log::error('ContractController@updatePoNumber error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan Customer PO Number: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Toggle Hold Invoice status for a contract
     */
    public function toggleHoldInvoice(Request $request, Contract $contract)
    {
        try {
            $value = $request->input('hold_invoice');
            $holdInvoice = filter_var($value, FILTER_VALIDATE_BOOLEAN);

            $contract->update([
                'hold_invoice' => $holdInvoice,
                'updated_by' => Auth::id(),
            ]);

            // NEW: If hold_invoice is turned OFF, try to auto-generate invoices
            if (! $holdInvoice) {
                try {
                    $invoiceService = app(\App\Services\Finance\InvoiceGenerationService::class);
                    $invoiceService->attemptAutoInvoiceForContract($contract->id);
                } catch (\Exception $e) {
                    Log::error("Failed to trigger auto-invoice after disabling hold_invoice for contract {$contract->contract_number}: ".$e->getMessage());
                }
            }

            $statusMessage = $contract->hold_invoice ? 'Status Hold Invoice aktif. Invoice tidak akan dibuat secara otomatis.' : 'Status Hold Invoice dinonaktifkan. Invoice akan dibuat secara normal.';

            return response()->json([
                'success' => true,
                'message' => $statusMessage,
                'hold_invoice' => $contract->hold_invoice,
            ]);
        } catch (\Exception $e) {
            Log::error('ContractController@toggleHoldInvoice error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui status: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Toggle Target Contract (YES/NO) status for a contract
     */
    public function toggleContractTarget(Request $request, Contract $contract)
    {
        try {
            // Check permission
            if (! Auth::user()->hasPermission('marketing.contracts.target.update') && ! Auth::user()->hasPermission('marketing.contracts.target.create')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki ijin untuk mengubah Target Kontrak.',
                ], 403);
            }

            $value = $request->input('is_contract');
            $isContract = filter_var($value, FILTER_VALIDATE_BOOLEAN);

            if (! $isContract && $contract->contract_status === 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'Contract yang sudah Active tidak bisa diubah menjadi NO. Unpost atau ubah status contract terlebih dahulu sebelum menonaktifkan Contract.',
                ], 422);
            }

            $contract->update([
                'is_contract' => $isContract,
                'updated_by' => Auth::id(),
            ]);

            $statusMessage = $contract->is_contract ? 'Status Contract (Target Marketing) diaktifkan (YES).' : 'Status Contract dinonaktifkan (NO).';

            return response()->json([
                'success' => true,
                'message' => $statusMessage,
                'is_contract' => $contract->is_contract,
            ]);
        } catch (\Exception $e) {
            Log::error('ContractController@toggleContractTarget error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui status: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update Achiever (Commission Recipient) for a contract
     * Only allowed when contract is active
     */
    public function updateAchiever(Request $request, Contract $contract)
    {
        try {
            // Check if contract is active
            if ($contract->contract_status !== 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya kontrak dengan status Active yang dapat diubah achiever-nya.',
                ], 400);
            }

            $validator = Validator::make($request->all(), [
                'commission_recipient_id' => 'required|exists:users,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Get user to verify they are active
            $user = User::find($request->commission_recipient_id);
            if (! $user || ! $user->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'User yang dipilih tidak aktif',
                ], 400);
            }

            $contract->update([
                'commission_recipient_id' => $request->commission_recipient_id,
                'updated_by' => Auth::id(),
            ]);

            Log::info("Contract {$contract->contract_number} achiever updated to user {$request->commission_recipient_id} by user ".Auth::id());

            return response()->json([
                'success' => true,
                'message' => 'Achiever berhasil diperbarui.',
                'data' => [
                    'commission_recipient_id' => $contract->commission_recipient_id,
                    'commission_recipient_name' => $user->name,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('ContractController@updateAchiever error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui achiever: '.$e->getMessage(),
            ], 500);
        }
    }

    public function updateNetValue(Request $request, $id)
    {
        $contract = Contract::findOrFail($id);

        // Check permission (Support new granular permissions and legacy one)
        if (! Auth::user()->hasPermission('marketing.contract-net.edit') &&
            ! Auth::user()->hasPermission('marketing.contract-net.approve') &&
            ! Auth::user()->hasPermission('contractNet_approved')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki ijin untuk mengubah Contract Net',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'net_value' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Nilai Contract Net harus berupa angka positif',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $netValueChanged = (float) $contract->net_value !== (float) $request->net_value || $contract->net_value === null;

            $contract->update([
                'net_value' => $request->net_value,
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            // Field Contract Net di Detail Kontrak memakai endpoint ini, bukan update() — dulu
            // komisi yang sudah terbentuk (status calculated) tidak pernah dihitung ulang dari sini.
            $commissionMessage = null;
            if ($netValueChanged) {
                try {
                    $result = (new \App\Services\Finance\CommissionCalculationService)->applyNetValueChange($contract->fresh());
                    if ($result !== null) {
                        $commissionMessage = $result['success']
                            ? 'Komisi dihitung ulang: '.currency_symbol().' '.number_format((float) $result['amount'], 0, ',', '.')
                            : 'Komisi tidak dihitung ulang: '.$result['message'];
                    }
                } catch (\Exception $e) {
                    Log::error("Failed to recalculate commission for contract {$contract->contract_number}: ".$e->getMessage());
                    $commissionMessage = 'Komisi gagal dihitung ulang: '.$e->getMessage();
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Contract Net berhasil diperbarui',
                'formatted_value' => currency_symbol().' '.number_format($request->net_value, 0, ',', '.'),
                'commission_message' => $commissionMessage,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: '.$e->getMessage(),
            ], 500);
        }
    }

    // ===========================
    // CONTRACT MERGE METHODS
    // ===========================

    /**
     * Get contracts yang bisa di-merge untuk customer tertentu.
     * Digunakan oleh merge wizard untuk populate list pilihan.
     */
    public function getMergeCandidates(Request $request)
    {
        try {
            $customerId = $request->input('customer_id');
            $excludeId = $request->input('exclude_contract_id');
            $quotationId = $request->input('quotation_id');

            if (! $customerId) {
                return response()->json([
                    'success' => false,
                    'message' => 'customer_id wajib diisi',
                ], 422);
            }

            // Status yang eligible untuk di-merge
            $mergableStatuses = ['active', 'approved', 'signed'];
            $excludedContractIds = collect([$excludeId])->filter()->map(fn ($id) => (int) $id);

            if ($quotationId) {
                $quotation = Quotation::query()
                    ->select('id', 'quotation_type', 'existing_contract_id')
                    ->find($quotationId);

                if ($quotation?->quotation_type === 'renewal' && $quotation->existing_contract_id) {
                    $excludedContractIds->push((int) $quotation->existing_contract_id);
                }
            }

            $query = Contract::with(['contractRooms.room', 'contractRentals.masterRental'])
                ->where('customer_id', $customerId)
                ->whereIn('contract_status', $mergableStatuses)
                // Exclude contract yang sudah hasil dari merge
                ->where(function ($q) {
                    $q->whereNull('contract_type')
                        ->orWhereNotIn('contract_type', ['merge']);
                });

            $excludedContractIds = $excludedContractIds->unique()->values();
            if ($excludedContractIds->isNotEmpty()) {
                $query->whereNotIn('id', $excludedContractIds->all());
            }

            $contracts = $query->orderByDesc('created_at')->get();

            $data = $contracts->map(function ($c) {
                return [
                    'id' => $c->id,
                    'contract_number' => $c->contract_number,
                    'contract_status' => $c->contract_status,
                    'end_date' => $c->end_date ? \Carbon\Carbon::parse($c->end_date)->format('d/m/Y') : '-',
                    'rooms_count' => $c->contractRooms->count(),
                    'rentals_count' => $c->contractRentals->count(),
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('getMergeCandidates error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal memuat candidates: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Preview data yang akan di-merge sebelum eksekusi.
     * Returns: summary detail dari semua source contracts.
     */
    public function previewMerge(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'source_contract_ids' => 'required|array|min:1',
                'source_contract_ids.*' => 'exists:contracts,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $service = app(ContractMergeService::class);
            $preview = $service->preview($request->source_contract_ids);

            return response()->json([
                'success' => true,
                'data' => $preview,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Eksekusi merge: contract baru + source contracts dimasukkan ke merge.
     * Contract lama di-terminate dengan status term-renew.
     * Dipanggil setelah contract baru berhasil dibuat via wizard.
     */
    public function executeMerge(Request $request, Contract $contract)
    {
        try {
            $validator = Validator::make($request->all(), [
                'source_contract_ids' => 'required|array|min:1',
                'source_contract_ids.*' => 'exists:contracts,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $service = app(ContractMergeService::class);
            $result = $service->execute($contract, $request->source_contract_ids);

            DB::commit();

            Log::info('Contract merge executed', [
                'new_contract_id' => $contract->id,
                'source_ids' => $request->source_contract_ids,
                'result' => $result,
            ]);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'stats' => $result['stats'],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('executeMerge error: '.$e->getMessage(), [
                'contract_id' => $contract->id,
                'source_ids' => $request->source_contract_ids ?? [],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan merge: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Tampilkan Pure Merge Wizard — dedicated page untuk merge tanpa quotation baru.
     * Jalur B: user klik "Merge Contracts" dari halaman list contract.
     */
    public function mergeWizard(Request $request)
    {
        // Hanya tampilkan customer yang memiliki minimal 1 contract eligible untuk merge
        $mergableStatuses = ['active', 'approved', 'signed'];

        $customerIds = Contract::whereIn('contract_status', $mergableStatuses)
            ->where(function ($q) {
                $q->whereNull('contract_type')
                    ->orWhereNotIn('contract_type', ['merge']);
            })
            ->pluck('customer_id')
            ->unique();

        $customers = Customer::whereIn('id', $customerIds)
            ->orderBy('name')
            ->get(['id', 'name']);

        $branches = \App\Models\Branch::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        return view('marketing.contracts.merge-wizard', compact('customers', 'branches'));
    }

    /**
     * Simpan hasil Pure Merge Wizard.
     * Membuat contract baru bertipe 'merge' tanpa quotation,
     * lalu eksekusi merge dari source contracts.
     */
    public function saveMergeWizard(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'customer_id' => 'required|exists:customers,id',
                'source_contract_ids' => 'required|array|min:1',
                'source_contract_ids.*' => 'exists:contracts,id',
                'branch_id' => 'required|exists:branches,id',
                'contract_date' => 'required|date',
                'start_date' => 'required|date',
                'end_date' => 'required|date|after:start_date',
                'marketing_id' => 'required|exists:users,id',
                'notes' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            // Generate contract number mengikuti pola standar: [BRANCH]-CA/[YY]-[MM]/[NNNN]
            $documentNumberService = app(\App\Services\DocumentNumberService::class);
            $contractNumber = $documentNumberService->generate(
                'contract',
                null,        // branchCode: null, ambil dari branchId
                null,        // buildingId
                null,        // contractId
                null,        // quotationId
                null,        // surveyId
                null,        // warehouseId
                (int) $request->branch_id // branchId langsung
            );

            $mergeValue = $this->calculateMergeContractValue($request->source_contract_ids);

            // Buat contract baru bertipe merge
            $newContract = Contract::create([
                'contract_number' => $contractNumber,
                'customer_id' => $request->customer_id,
                'branch_id' => $request->branch_id,
                'contract_type' => 'merge',
                'contract_date' => $request->contract_date,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'contract_value' => $mergeValue['contract_value'],
                'net_value' => $mergeValue['net_value'],
                'marketing_id' => $request->marketing_id,
                'contract_status' => 'active',
                'is_contract' => true,
                'notes' => $request->notes,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            // Eksekusi merge
            $service = app(ContractMergeService::class);
            $result = $service->execute($newContract, $request->source_contract_ids);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Contract merge berhasil dibuat.',
                'contract_id' => $newContract->id,
                'contract_number' => $newContract->contract_number,
                'redirect_url' => route('marketing.contracts.show', $newContract->id),
                'stats' => $result['stats'],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('saveMergeWizard error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat merge contract: '.$e->getMessage(),
            ], 500);
        }
    }

    private function calculateMergeContractValue(array $sourceContractIds): array
    {
        $sourceContracts = Contract::whereIn('id', $sourceContractIds)
            ->get(['id', 'contract_value', 'net_value']);

        $contractValue = (float) $sourceContracts->sum(fn ($contract) => (float) ($contract->contract_value ?? 0));

        if ($contractValue <= 0) {
            $contractValue = (float) ContractRental::whereIn('contract_id', $sourceContracts->pluck('id'))
                ->sum('total_price');
        }

        $netValue = (float) $sourceContracts->sum(function ($contract) {
            return (float) ($contract->net_value ?? $contract->contract_value ?? 0);
        });

        if ($netValue <= 0) {
            $netValue = $contractValue;
        }

        return [
            'contract_value' => $contractValue,
            'net_value' => $netValue,
        ];
    }
}
