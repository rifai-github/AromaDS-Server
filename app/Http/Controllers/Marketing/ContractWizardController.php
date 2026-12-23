<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Models\Quotation;
use App\Models\Contract;
use App\Models\ContractBuilding;
use App\Models\ContractRental;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerTax;
use App\Models\FinanceTaxCode;
use App\Models\TaxSetting;
use App\Models\User;
use App\Models\TaxCode;
use App\Models\Building;
use App\Models\BankPayment;
use App\Models\MasterOption;
use App\Services\DocumentNumberService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ContractWizardController extends Controller
{
    use AccessControlFilterTrait;

    /**
     * Build a normalized quotation payload for the wizard.
     */
    private function buildQuotationWizardPayload(Quotation $quotation): array
    {
        $quotation->loadMissing([
            'customer.customerTaxSettings',
            'quotationSurveys.survey.building.province',
            'quotationSurveys.survey.building.city',
            'quotationSurveys.survey.building.district',
            'quotationSurveys.survey.building.subdistrict',
            'quotationRooms.room.building.province',
            'quotationRooms.room.building.city',
            'quotationRooms.room.building.district',
            'quotationRooms.room.building.subdistrict',
            'quotationDetails.room.room.building',
        ]);

        if ($quotation->customer) {
            $this->attachCustomerTaxSettingsFallback($quotation->customer);
            $quotation->setRelation('customer', $quotation->customer);
        }

        $quotationBuildings = $this->resolveQuotationBuildings($quotation);
        $quotationRoomLocations = $this->resolveQuotationRoomLocations($quotation, $quotationBuildings);

        return [
            'success' => true,
            'quotation' => $quotation,
            'customer' => $quotation->customer,
            'marketing' => $quotation->marketing,
            'quotationDetails' => $quotation->quotationDetails->values(),
            'quotationBuildings' => $quotationBuildings,
            'quotation_buildings' => $quotationBuildings,
            'quotationRoomLocations' => $quotationRoomLocations,
            'quotation_room_locations' => $quotationRoomLocations,
        ];
    }

    /**
     * Building / lantai / ruangan yang dipakai quotation ini, untuk ditampilkan di Step 2.
     *
     * Sumber utama adalah quotationRooms (room_id -> MasterRoom, yang membawa building
     * dan room_floor). Quotation lama / renewal kadang tidak punya baris QuotationRoom,
     * jadi fallback-nya lewat quotationDetails.room (SurveyDetail) -> room (MasterRoom).
     */
    private function resolveQuotationRoomLocations(Quotation $quotation, array $quotationBuildings = []): array
    {
        $rows = collect();

        foreach ($quotation->quotationRooms as $quotationRoom) {
            $masterRoom = $quotationRoom->room;

            $rows->push([
                'building' => $masterRoom?->building?->building_name,
                'floor' => $masterRoom?->room_floor,
                // QA 23 Nov: nama ruangan ikut Master Room terbaru; salinan quotation cadangan.
                'room' => $masterRoom?->room_name ?: $quotationRoom->room_name,
            ]);
        }

        if ($rows->isEmpty()) {
            $fallbackBuilding = count($quotationBuildings) === 1
                ? ($quotationBuildings[0]['name'] ?? null)
                : null;

            foreach ($quotation->quotationDetails as $detail) {
                $masterRoom = $detail->room?->room;

                $rows->push([
                    'building' => $masterRoom?->building?->building_name ?: $fallbackBuilding,
                    'floor' => $masterRoom?->room_floor,
                    'room' => $detail->room_name ?: $masterRoom?->room_name,
                ]);
            }
        }

        return $rows
            ->map(fn (array $row) => [
                'building' => trim((string) ($row['building'] ?? '')),
                'floor' => trim((string) ($row['floor'] ?? '')),
                'room' => trim((string) ($row['room'] ?? '')),
            ])
            ->filter(fn (array $row) => $row['building'] !== '' || $row['room'] !== '')
            ->unique(fn (array $row) => mb_strtolower($row['building'].'|'.$row['floor'].'|'.$row['room']))
            ->sortBy([
                fn (array $a, array $b) => strnatcasecmp($a['building'], $b['building']),
                fn (array $a, array $b) => strnatcasecmp($a['floor'], $b['floor']),
                fn (array $a, array $b) => strnatcasecmp($a['room'], $b['room']),
            ])
            ->values()
            ->all();
    }

    private function resolveQuotationBuildings(Quotation $quotation): array
    {
        $buildings = collect();

        foreach ($quotation->quotationSurveys as $quotationSurvey) {
            if ($quotationSurvey->survey?->building) {
                $buildings->push($quotationSurvey->survey->building);
            }
        }

        foreach ($quotation->quotationRooms as $quotationRoom) {
            if ($quotationRoom->room?->building) {
                $buildings->push($quotationRoom->room->building);
            }
        }

        return $buildings
            ->filter(fn ($building) => $building && $building->id && (bool) $building->status_update)
            ->unique('id')
            ->sortBy(fn ($building) => $building->building_name)
            ->values()
            ->map(fn ($building) => [
                'id' => $building->id,
                'nama_gedung' => $building->building_name,
                'name' => $building->building_name,
                'alamat_1' => $building->building_address,
                'address' => $building->building_address,
                'alamat_2' => $building->alamat_2,
                'province' => $building->province?->name,
                'city' => $building->city?->name,
                'district' => $building->district?->name,
                'subdistrict' => $building->subdistrict?->name,
                'kode_pos' => $building->building_postal_code,
                'postal_code' => $building->building_postal_code,
                'phone_1' => $building->phone_1,
                'phone_2' => $building->phone_2,
                'email' => $building->email,
                'total_floors' => $building->total_floors,
                'total_area' => $building->total_area,
            ])
            ->all();
    }

    private function attachCustomerTaxSettingsFallback(Customer $customer): void
    {
        $customer->loadMissing('customerTaxSettings');

        if ($customer->customerTaxSettings->isNotEmpty()) {
            return;
        }

        $normalizedName = trim((string) $customer->name);
        if ($normalizedName === '') {
            return;
        }

        $fallbackTaxes = CustomerTax::query()
            ->where(function ($query) {
                $query->where('is_active', true)
                    ->orWhere('status', 'active');
            })
            ->whereHas('customer', function ($query) use ($customer, $normalizedName) {
                $query->where('id', '!=', $customer->id)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($normalizedName)]);
            })
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get();

        if ($fallbackTaxes->isNotEmpty()) {
            $customer->setRelation('customerTaxSettings', $fallbackTaxes);
        }
    }

    /**
     * SQ yang boleh dipilih di Step 1 "Select Quotation": approved, revisi terakhir, belum berkontrak,
     * dan terlihat oleh user menurut Hirarki Data.
     *
     * Prod 7 Des 2026 (ratna01, Marketing Admin, Hirarki Data Cabang: Bali): pilihan SQ kosong karena
     * user tanpa izin approve kontrak dulu hanya melihat SQ dengan marketing_id = dirinya. Kini sama
     * dengan list Quotation: Hirarki Cabang = semua SQ cabang itu (quotations.branch_id) siapa pun
     * marketingnya; hirarki/peer = SQ diri sendiri + bawahan/peer; tanpa hirarki = SQ sendiri.
     * Admin/Management/Hirarki Perusahaan, dan pemegang izin approve kontrak, tetap tanpa batas.
     */
    private function contractableQuotationsQuery(User $user)
    {
        $query = Quotation::query()
            ->usable()
            ->where('status', 'approved')
            ->whereDoesntHave('contracts');

        if (! $user->hasPermission('marketing.contracts.approve')) {
            $this->applyAccessControlFilter(
                $query,
                $user,
                'created_by',
                'marketing_id',
                $this->explicitBranchAccessField('branch_id', $user),
                null,
                null
            );
        }

        return $query;
    }

    /**
     * Show the contract wizard form
     */
    public function create()
    {
        $user = Auth::user();

        $quotations = $this->contractableQuotationsQuery($user)
            ->with(['customer.customerTaxSettings', 'marketing'])
            ->get();


        // Get users for signing
        $users = User::where('is_active', true)
            ->get(['id', 'name', 'position_name']);

        // Get customer contacts
        $customerContacts = CustomerContact::with(['customer'])
            ->where('is_active', true)
            ->get();

        // Get salutation options from master option ID 13
        $salutationOption = MasterOption::with(['optionDetails' => function($query) {
            $query->where('is_active', true)->orderBy('option_name');
        }])->find(13);
        $salutations = $salutationOption ? $salutationOption->optionDetails : collect();
        
        // Get position options from master data
        $positionOption = MasterOption::where('name', 'Contact Title')->first() // jabatan kontak customer (30 Nov 2026)
            ?? MasterOption::where('name', 'Position')->first();
        if ($positionOption) {
            $positions = $positionOption->optionDetails()
                ->where('is_active', true)
                ->orderBy('option_name')
                ->get();
        } else {
            $positions = collect();
        }

        $defaultVatSetting = TaxSetting::getDefaultPpnSetting();
        $financeTaxCodes = FinanceTaxCode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get();
        $financeTaxCodeRules = $financeTaxCodes->mapWithKeys(function (FinanceTaxCode $taxCode) {
            return [
                $taxCode->code => [
                    'code' => $taxCode->code,
                    'description' => $taxCode->description,
                    'ppn_status' => $taxCode->ppn_status,
                    'customer_status' => $taxCode->customer_status,
                    'zero_tax' => $taxCode->hasZeroTaxPrint(),
                ],
            ];
        });

        return view('marketing.contracts.wizard.create', compact(
            'quotations',
            'users',
            'customerContacts',
            'positions',
            'salutations',
            'defaultVatSetting',
            'financeTaxCodes',
            'financeTaxCodeRules'
        ));
    }

    /**
     * Save contract wizard
     */
    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'quotation_id' => 'required|exists:quotations,id',
            'ppn_code' => ['nullable', 'string', Rule::exists('finance_tax_codes', 'code')],
            'contract_date' => 'required|date',
            'install_date' => 'required|date',
            'first_service' => 'required|date',
            'pic_service_email' => 'nullable|email',
            'remark_internal' => 'nullable|string',
            'remark_external' => 'nullable|string',
            'ads_signing' => 'required|exists:users,id',
            'company_signing_1' => 'required|exists:customer_contacts,id',
            'company_signing_2' => 'nullable|exists:customer_contacts,id',
            'company_signing_3' => 'nullable|exists:customer_contacts,id',
            'company_signing_4' => 'nullable|exists:customer_contacts,id',
            'billing_addresses' => 'nullable|array',
            'billing_addresses.*.billing_group_id' => 'nullable|exists:billing_groups,id', // For reuse existing billing group
            'billing_addresses.*.pic_address' => 'nullable|string|max:1000',
            'billing_addresses.*.branch_id' => 'nullable|exists:branches,id',
            ...collect(\App\Models\Finance\BillingGroup::ADDRESS_REGION_RULES)->mapWithKeys(fn ($rule, $field) => ["billing_addresses.*.$field" => $rule])->all(),
            'billing_addresses.*.buildings' => 'nullable|array',
            'billing_addresses.*.buildings.*' => 'nullable|exists:buildings,id',
            'source_contract_ids' => 'nullable|array',
            'source_contract_ids.*' => 'exists:contracts,id'
        ]);

        if ($validator->fails()) {
            \Log::info('Validation failed', [
                'errors' => $validator->errors(),
                'request_data' => $request->all()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        // Klien 6 Des 2026 (#25): gabung kontrak lama sekarang dipilih di SQ Renewal (Existing
        // Contract + Gabung Contract Lain). Jalur "Merge with Existing Contracts" di wizard ini
        // dulu langsung men-terminate kontrak lama & membatalkan job-nya saat DRAFT dibuat,
        // walau kontrak barunya kemudian ditolak - jadi ditutup.
        if (collect((array) $request->input('source_contract_ids', []))->filter(fn ($id) => filled($id))->isNotEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Gabung kontrak lama sekarang dipilih di SQ Renewal (Existing Contract + Gabung Contract Lain). Kontrak lama dibatalkan saat contract renewal disetujui.',
            ], 422);
        }

        // Klien 6 Des 2026 (#27): contract dari SQ Renewal melewati step Billing Group dan
        // tidak mengambil Billing Group kontrak lama; BG ditambah nanti lewat tab Billing Group.
        $isRenewalQuotation = Quotation::whereKey($request->quotation_id)->value('quotation_type') === 'renewal';
        if ($isRenewalQuotation) {
            $request->merge(['billing_addresses' => []]);
        }

        // Pak Hengky 13 Des 2026: kontrak renewal wajib input ulang Kode PPN (tidak diisi dari customer).
        if ($isRenewalQuotation && ! filled($request->input('ppn_code'))) {
            return response()->json([
                'success' => false,
                'message' => 'Kode PPN wajib diisi untuk contract renewal.',
                'errors' => ['ppn_code' => ['Kode PPN wajib diisi untuk contract renewal.']],
            ], 422);
        }

        $billingAddresses = $request->input('billing_addresses', []);
        if (!$isRenewalQuotation && (empty($billingAddresses) || !is_array($billingAddresses))) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal satu billing group wajib dibuat dan setiap billing group wajib memiliki building.',
            ], 422);
        }

        foreach ($billingAddresses as $index => $billingAddress) {
            $hasReusableBillingGroup = !empty($billingAddress['billing_group_id']);
            $selectedBuildings = collect($billingAddress['buildings'] ?? [])
                ->filter(fn ($buildingId) => filled($buildingId))
                ->values();
            $hasSelectedBuildings = $selectedBuildings->isNotEmpty();

            if (!$hasReusableBillingGroup && !$hasSelectedBuildings) {
                return response()->json([
                    'success' => false,
                    'message' => 'Billing Group ' . ($index + 1) . ' wajib memiliki minimal satu building.',
                ], 422);
            }
        }

        try {
            DB::beginTransaction();

            // MOM10: Generate contract number - MOVED below after fetching quotation
            // We need the quotation data to determine the branch code correctly

            // Get quotation data with quotationRooms (ordered by id to ensure consistent order)
            // Only get active quotation rooms (not soft deleted)
            $quotation = Quotation::with([
                'customer', 
                'branch', // Load branch for document numbering
                'quotationDetails', 
                'quotationRooms' => function($query) {
                    $query->orderBy('id', 'asc');
                },
                'quotationRooms.room',
                'quotationSurveys.survey' // Load all surveys for logging
            ])->find($request->quotation_id);

            if (!$quotation) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Quotation tidak ditemukan.',
                ], 404);
            }

            if (!$quotation->canCreateContract()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Quotation ini sudah memiliki contract atau belum memenuhi syarat untuk dibuatkan contract.',
                ], 422);
            }

            if ($quotation && $quotation->quotation_type === 'renewal' && $quotation->existing_contract_id) {
                $oldContract = Contract::findRenewalSource($quotation->existing_contract_id);
                $blockReason = $oldContract?->getRenewalBlockReason(null, $quotation->id);
                $sourceContractIds = collect($request->input('source_contract_ids', []))
                    ->filter(fn ($id) => filled($id))
                    ->map(fn ($id) => (int) $id);

                if ($sourceContractIds->contains((int) $quotation->existing_contract_id)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Contract lama renewal tidak boleh dipilih sebagai kontrak merge.',
                    ], 422);
                }

                if (!$oldContract) {
                    \Log::warning('Renewal source contract lookup failed during contract draft creation', [
                        'quotation_id' => $quotation->id,
                        'quotation_number' => $quotation->quotation_number,
                        'existing_contract_id' => $quotation->existing_contract_id,
                    ]);
                }

                if ($blockReason) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => $blockReason,
                    ], 422);
                }

                // Klien 6 Des 2026 (#25): kontrak lama lain yang digabung di SQ ini diperiksa sama.
                foreach ($quotation->additionalRenewalSourceContractIds() as $additionalSourceId) {
                    $additionalSource = Contract::findRenewalSource($additionalSourceId);
                    $additionalBlockReason = $additionalSource
                        ? $additionalSource->getRenewalBlockReason(null, $quotation->id)
                        : "Contract lama gabungan (ID {$additionalSourceId}) tidak ditemukan.";

                    if ($additionalBlockReason) {
                        DB::rollBack();

                        return response()->json([
                            'success' => false,
                            'message' => $additionalBlockReason,
                        ], 422);
                    }
                }
            }

            // Log all surveys for debugging
            if ($quotation->quotationSurveys->isNotEmpty()) {
                \Log::info("Creating contract from quotation with multiple surveys (Wizard)", [
                    'quotation_id' => $quotation->id,
                    'surveys_count' => $quotation->quotationSurveys->count(),
                    'survey_numbers' => $quotation->quotationSurveys->map(function($qs) {
                        return $qs->survey->survey_number ?? 'N/A';
                    })->toArray()
                ]);
            }
            
            // Log quotation rooms for debugging
            \Log::info("Quotation rooms for contract creation", [
                'quotation_id' => $quotation->id,
                'quotation_rooms_count' => $quotation->quotationRooms->count(),
                'quotation_rooms' => $quotation->quotationRooms->map(function($qr) {
                    return [
                        'id' => $qr->id,
                        'room_id' => $qr->room_id,
                        'room_name' => $qr->room_name,
                        'master_room_id' => $qr->room_id,
                        'master_room_name' => $qr->room ? $qr->room->room_name : 'N/A'
                    ];
                })->toArray()
            ]);

            // Create contract
            // Calculate end_date based on rental_period from quotation, NOT from TOP
            $startDate = \Carbon\Carbon::parse($request->contract_date);
            $endDate = $this->calculateEndDateFromRentalPeriod($startDate, $quotation->rental_period);
            
            // MOM10: Generate contract number using DocumentNumberService
            // Get branch code from quotation (inheritance)
            $documentNumberService = new DocumentNumberService();
            
            // Get branch code from quotation
            $branchCode = null;
            if ($quotation->branch) {
                $branchCode = $quotation->branch->code ?? $quotation->branch->branch_code;
            }
            
            $contractNumber = $documentNumberService->generate(
                'contract',
                $branchCode, // Will get from quotation branch
                null, 
                null,
                $quotation->id, // Get branch from quotation
                null,
                null
            );
            
            // Log request data for debugging
            \Log::info('Creating contract with step 3 data', [
                // 'ppn_code' => $request->ppn_code, // Removed from Step 3 / Contract level
                'install_date' => $request->install_date,
                'first_service' => $request->first_service,
                'pic_service_email' => $request->pic_service_email,
                'remark_internal' => $request->remark_internal,
                'remark_external' => $request->remark_external,
                'ads_signing' => $request->ads_signing,
                'company_signing_1' => $request->company_signing_1,
                'company_signing_2' => $request->company_signing_2,
                'company_signing_3' => $request->company_signing_3,
                'company_signing_4' => $request->company_signing_4,
            ]);

            // Get customer from quotation
            $customer = $quotation->customer;
            $customerId = $customer->id;

            // Generate or Retrieve Virtual Account
            // Tim 3 Des 2026: VA awal di bank Billing Group pertama, bukan selalu bank default.
            $billingBankPaymentId = collect($request->billing_addresses ?? [])
                ->pluck('bank_payment')
                ->filter()
                ->first();
            $virtualAccountNumber = $this->getOrCreateVirtualAccount($customerId, $billingBankPaymentId ? (int) $billingBankPaymentId : null);
            
            // Auto-detect is_contract (Target Marketing)
            $isContractTarget = false;
            $period = strtolower(trim($quotation->rental_period ?? ''));
            if (preg_match('/(\d+)\s*(bulan|month|months)/i', $period, $matches)) {
                $isContractTarget = (int)$matches[1] >= 12;
            } elseif (preg_match('/(\d+)\s*(tahun|year|years)/i', $period, $matches)) {
                $isContractTarget = (int)$matches[1] >= 1;
            } elseif (preg_match('/^(\d+)$/', $period, $matches)) {
                // Number only - assume months
                $isContractTarget = (int)$matches[1] >= 12;
            } elseif ($startDate && $endDate) {
                $start = \Carbon\Carbon::parse($startDate);
                $end = \Carbon\Carbon::parse($endDate);
                $isContractTarget = $start->diffInDays($end) >= 360;
            }

            $contract = Contract::create([
                'contract_number' => $contractNumber,
                'quotation_id' => $request->quotation_id,
                'customer_id' => $quotation->customer_id,
                'marketing_id' => $quotation->marketing_id, // Add marketing_id from quotation
                'ppn_code' => $request->ppn_code,
                'contract_date' => $request->contract_date,
                'start_date' => $request->contract_date, // Use contract_date as start_date
                'end_date' => $endDate, // Based on rental_period, NOT TOP
                'contract_value' => $quotation->grand_total ?? 0, // Use quotation grand total as contract value
                'term_of_payment' => $quotation->terms_of_payment ?? $quotation->term_of_payment,
                'install_date' => $request->install_date,
                'first_service_date' => $request->first_service,
                'pic_service_email' => $request->pic_service_email,
                'virtual_account' => $virtualAccountNumber, // Add Virtual Account
                'internal_remark' => $request->remark_internal,
                'notes' => $request->remark_internal,
                'external_remark' => $request->remark_external,
                'internal_signing_id' => $request->ads_signing,
                'customer_signing_1_id' => $request->company_signing_1,
                'customer_signing_2_id' => $request->company_signing_2,
                'customer_signing_3_id' => $request->company_signing_3,
                'customer_signing_4_id' => $request->company_signing_4,
                'status' => 'draft',
                'is_contract' => $isContractTarget,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id()
            ]);
            
            // Log created contract data for verification
            \Log::info('Contract created successfully', [
                'contract_id' => $contract->id,
                'contract_number' => $contract->contract_number,
                'ppn_code' => $contract->ppn_code,
                'install_date' => $contract->install_date,
                'first_service_date' => $contract->first_service_date,
                'pic_service_email' => $contract->pic_service_email,
            ]);

            // Validate: No duplicate buildings across billing groups in this contract
            $allBuildings = [];
            foreach ($request->billing_addresses as $billingAddress) {
                // Skip if reusing existing billing group (buildings already assigned)
                if (isset($billingAddress['billing_group_id']) && $billingAddress['billing_group_id']) {
                    // Get buildings from existing billing group
                    $existingBillingGroup = \App\Models\Finance\BillingGroup::find($billingAddress['billing_group_id']);
                    if ($existingBillingGroup) {
                        $existingBuildings = $existingBillingGroup->buildings()->pluck('buildings.id')->toArray();
                        foreach ($existingBuildings as $buildingId) {
                            if (in_array($buildingId, $allBuildings)) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'Building dengan ID ' . $buildingId . ' dari billing group yang dipilih sudah ada di billing group lain dalam contract yang sama.'
                                ], 422);
                            }
                            $allBuildings[] = $buildingId;
                        }
                    }
                } else {
                    // New billing group - check buildings from request
                    if (isset($billingAddress['buildings']) && is_array($billingAddress['buildings'])) {
                        foreach ($billingAddress['buildings'] as $buildingId) {
                            if (in_array($buildingId, $allBuildings)) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'Building dengan ID ' . $buildingId . ' tidak boleh ada di lebih dari satu billing group dalam contract yang sama.'
                                ], 422);
                            }
                            $allBuildings[] = $buildingId;
                        }
                    }
                }
            }

            // Customer ID is already set above
            // $customer = $quotation->customer;
            // $customerId = $customer->id;

            // Create or reuse billing groups for each billing address
            $billingGroups = [];
            foreach ($request->billing_addresses as $index => $billingAddress) {
                // Check if reusing existing billing group
                if (isset($billingAddress['billing_group_id']) && $billingAddress['billing_group_id']) {
                    // Reuse existing billing group (must be from same customer)
                    $existingBillingGroup = \App\Models\Finance\BillingGroup::find($billingAddress['billing_group_id']);
                    
                    if (!$existingBillingGroup) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Billing group tidak ditemukan'
                        ], 422);
                    }
                    
                    // Validate: Billing group must belong to same customer
                    if ($existingBillingGroup->customer_id != $customerId) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Billing group hanya bisa digunakan untuk customer yang sama'
                        ], 422);
                    }
                    
                    // Link existing billing group to this contract
                    $existingBillingGroup->update([
                        'contract_id' => $contract->id,
                        'updated_by' => Auth::id()
                    ]);
                    
                    $billingGroups[] = $existingBillingGroup;
                } else {
                    // Create new billing group
                    // Get tax data directly from individual fields (NEW: NPWP+NITKU paired dropdown)
                    // Log the raw data for debugging
                    \Log::info("Billing Address {$index} tax data:", [
                        'npwp_raw' => $billingAddress['npwp'] ?? 'null',
                        'nitku_raw' => $billingAddress['nitku'] ?? 'null',
                        'tax_id_raw' => $billingAddress['tax_id'] ?? 'null'
                    ]);

                    $npwp = $billingAddress['npwp'] ?? null;
                    $nitku = $billingAddress['nitku'] ?? null;
                    
                    // Sanitize inputs: if they contain the full label "NPWP: ...", extract just the number
                    if ($npwp && strpos($npwp, 'NPWP:') !== false) {
                        preg_match('/NPWP:\s*([\d\.\-]+)/', $npwp, $matches);
                        $npwp = $matches[1] ?? $npwp;
                        // Determine if it was actually just the label passed as value
                        // If it's too long, just take the first 20 chars of what's left
                         if (strlen($npwp) > 25) $npwp = substr($npwp, 0, 25);
                    }
                    if ($nitku && strpos($nitku, 'NITKU:') !== false) {
                         preg_match('/NITKU:\s*(\d+)/', $nitku, $matches);
                         $nitku = $matches[1] ?? $nitku;
                         if (strlen($nitku) > 25) $nitku = substr($nitku, 0, 25);
                    }

                    $nik = $billingAddress['nik'] ?? null;
                    $taxAddress = $billingAddress['tax_address'] ?? null;
                    
                    // Build combined tax_type and tax_number for BillingGroup storage
                    $taxTypes = [];
                    $taxNumbers = [];
                    
                    if ($npwp) {
                        $taxTypes[] = 'NPWP';
                        $taxNumbers[] = $npwp;
                    }
                    if ($nitku) {
                        $taxTypes[] = 'NITKU';
                        $taxNumbers[] = $nitku;
                    }
                    if ($nik) {
                        $taxTypes[] = 'NIK';
                        $taxNumbers[] = $nik;
                    }
                    
                    $taxType = !empty($taxTypes) ? implode(', ', $taxTypes) : null;
                    $taxNumber = !empty($taxNumbers) ? implode(', ', $taxNumbers) : null;
                    
                    // Get PIC Finance (customer contact, bukan finance user internal)
                    $picFinanceContact = null;
                    $picName = null;
                    $picEmail = null;
                    $picPhone = null;
                    if (isset($billingAddress['pic_finance']) && $billingAddress['pic_finance']) {
                        $picFinanceContact = \App\Models\CustomerContact::find($billingAddress['pic_finance']);
                        if ($picFinanceContact) {
                            $picName = $picFinanceContact->name;
                            $picEmail = $picFinanceContact->email;
                            // Dulu telepon PIC tidak disimpan, jadi form Edit Billing Group kosong.
                            $picPhone = $picFinanceContact->phone;
                        }
                    }
                    
                    // Get Bank Payment details
                    $bankName = null;
                    $accountName = null;
                    $accountNumber = null;
                    $virtualAccountNumber = null;
                    if (isset($billingAddress['bank_payment']) && $billingAddress['bank_payment']) {
                        $bankPayment = \App\Models\Finance\BankPayment::with('bank')->find($billingAddress['bank_payment']);
                        if ($bankPayment) {
                            $bankName = $bankPayment->bank->bank_name ?? null;
                            $accountName = $bankPayment->account_name;
                            $accountNumber = $bankPayment->account_number;
                            // Format: "Bank Name - Account Name (Account Number)"
                            $virtualAccountNumber = ($bankName ? $bankName . ' - ' : '') . $accountName . ' (' . $accountNumber . ')';
                        }
                    }
                    
                    // Get invoice type (invoice_receipt)
                    // Pak Hengky 27 Nov 2026: default Invoice Type = Hard Copy (dulu Soft Copy). '?:' juga
                    // menangkap opsi kosong "Pilih..." yang dulu lolos '??' dan tersimpan sebagai string kosong.
                    $invoiceType = ($billingAddress['invoice_receipt'] ?? null) ?: 'hard_copy';
                    
                    // Get mandatory tax (wajib pungut)
                    $mandatoryTax = $billingAddress['mandatory_tax'] ?? 'no';
                    
                    // Get billing email from first building
                    $billingEmail = null;
                    // Pak Hengky 17 Des 2026: alamat kirim invoice bisa beda kota dengan gedung pemasangan.
                    $billingAddressText = trim((string) ($billingAddress['pic_address'] ?? '')) ?: null;
                    if (isset($billingAddress['buildings']) && is_array($billingAddress['buildings']) && count($billingAddress['buildings']) > 0) {
                        $firstBuilding = \App\Models\Building::find($billingAddress['buildings'][0]);
                        if ($firstBuilding) {
                            $billingEmail = $firstBuilding->email;
                            // DR 10 Des 2026 10.32 (MKS-CA/26-12/0003): Alamat Penagihan = alamat gedung
                            // yang ditagih. Dulu kosong sehingga jatuh ke alamat customer (= alamat pajak).
                            // Wilayah dan branch manualnya ikut gedung itu juga.
                            if ($billingAddressText === null) {
                                $billingAddressText = trim((string) $firstBuilding->address) ?: null;
                                $billingAddress = array_merge($billingAddress, $firstBuilding->only(['province_id', 'city_id', 'district_id', 'subdistrict_id']), [
                                    'postal_code' => $firstBuilding->kode_pos ?: $firstBuilding->postal_code,
                                    'branch_id' => ($billingAddress['branch_id'] ?? null) ?: $firstBuilding->branch_id,
                                ]);
                            }
                        }
                    }
                    
                    $billingGroup = \App\Models\Finance\BillingGroup::create([
                        'billing_group_name' => "Billing Group " . ($index + 1),
                        'customer_id' => $customerId, // Parent adalah customer_id
                        'contract_id' => $contract->id, // Contract yang menggunakan billing group ini
                        'billing_frequency' => 'monthly',
                        'billing_start_date' => $contract->start_date,
                        'billing_end_date' => $contract->end_date,
                        'billing_amount' => $contract->contract_value / count($request->billing_addresses),
                        'tax_type' => $taxType,
                        'tax_number' => $taxNumber,
                        'npwp' => $npwp,
                        'nitku' => $nitku,
                        'nik' => $nik,
                        'npwp_address' => $taxAddress, // NEW: Save the tax address
                        'pic_address' => $billingAddressText,
                        'branch_id' => $billingAddress['branch_id'] ?? null,
                        ...\Illuminate\Support\Arr::only($billingAddress, array_keys(\App\Models\Finance\BillingGroup::ADDRESS_REGION_RULES)),
                        'pic_name' => $picName,
                        'pic_email' => $picEmail ?? $billingEmail,
                        'pic_phone' => $picPhone,
                        'bank_name' => $bankName,
                        'virtual_account_number' => $virtualAccountNumber,
                        'invoice_type' => $invoiceType,
                        'is_active' => true,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id()
                    ]);
                    $billingGroups[] = $billingGroup;
                }
            }

            // Tim 2 Des 2026: VA kontrak = VA customer di bank Billing Group, bukan VA terbaru.
            $contract->syncVirtualAccountToBillingBank();

            // Create contract buildings (only for new billing groups, not reused ones)
            foreach ($request->billing_addresses as $index => $billingAddress) {
                $billingGroup = $billingGroups[$index];
                
                // Only add buildings if this is a new billing group (not reused)
                if (!isset($billingAddress['billing_group_id']) || !$billingAddress['billing_group_id']) {
                    if (isset($billingAddress['buildings']) && is_array($billingAddress['buildings'])) {
                        foreach ($billingAddress['buildings'] as $buildingId) {
                            // Save to contract_buildings (for backward compatibility)
                            ContractBuilding::create([
                                'billing_id' => $billingGroup->id,
                                'building_id' => $buildingId,
                                'created_by' => Auth::id(),
                                'updated_by' => Auth::id()
                            ]);
                            
                            // Also save to billing_group_buildings (pivot table for BillingGroup->buildings relationship)
                            \App\Models\Finance\BillingGroupBuilding::create([
                                'billing_group_id' => $billingGroup->id,
                                'building_id' => $buildingId,
                                'is_active' => true,
                                'created_by' => Auth::id(),
                                'updated_by' => Auth::id()
                            ]);
                        }
                    }
                }
            }

            // Copy all surveys from quotation to contract
            $quotation->load('quotationSurveys.survey');
            if ($quotation->quotationSurveys->isNotEmpty()) {
                foreach ($quotation->quotationSurveys as $quotationSurvey) {
                    \App\Models\ContractSurvey::create([
                        'contract_id' => $contract->id,
                        'survey_id' => $quotationSurvey->survey_id,
                        'added_at' => now(),
                        'added_by' => Auth::id(),
                        'sort_order' => $quotationSurvey->sort_order ?? 0
                    ]);
                }
                \Log::info("Copied surveys from quotation to contract (Wizard)", [
                    'contract_id' => $contract->id,
                    'quotation_id' => $quotation->id,
                    'surveys_count' => $quotation->quotationSurveys->count()
                ]);
            } elseif ($quotation->survey_id) {
                // Fallback: if no quotationSurveys, use singular survey_id
                \App\Models\ContractSurvey::create([
                    'contract_id' => $contract->id,
                    'survey_id' => $quotation->survey_id,
                    'added_at' => now(),
                    'added_by' => Auth::id(),
                    'sort_order' => 0
                ]);
            }

            // Create contract rentals from quotation details
            
            // Get only active quotation rooms (not soft deleted and with valid room_id)
            $activeQuotationRooms = $quotation->quotationRooms->filter(function($qr) {
                return $qr->room_id !== null; // Only include rooms with valid room_id
            });
            
            foreach ($quotation->quotationDetails as $detail) {
                // QuotationDetail.room_id -> SurveyDetail.id
                // SurveyDetail.room_id -> MasterRoom.id
                $masterRoomId = null;
                if ($detail->room) {
                    $masterRoomId = $detail->room->room_id; // SurveyDetail->room_id is MasterRoom.id
                }
                
                // Fallback: If room_id is still null, try to match by room_name from quotation rooms
                if (!$masterRoomId && $detail->room_name) {
                    $matchingRoom = $activeQuotationRooms->where('room_name', $detail->room_name)->first();
                    if ($matchingRoom) {
                        $masterRoomId = $matchingRoom->room_id;
                    }
                }
                
                ContractRental::create([
                    'contract_id' => $contract->id,
                    'master_rental_id' => $detail->master_rental_id,
                    'rental_alias' => $detail->rental_alias,
                    'old_contract_number' => $detail->old_contract_number,
                    'room_id' => $masterRoomId,
                    'quantity' => $detail->quantity,
                    'qty_free' => $detail->qty_free ?? 0,
                    'unit_price' => $detail->unit_price,
                    'total_price' => $detail->total_price,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id()
                ]);
            }

            // Create contract rooms from quotation rooms (NOT from survey details)
            // Contract rooms harus mengikuti quotation rooms yang dipilih di wizard
            // Pastikan tidak ada duplikasi room dengan menggunakan array untuk tracking
            $addedRoomIds = [];
            
            \Log::info("Creating contract rooms from quotation rooms", [
                'quotation_id' => $quotation->id,
                'total_quotation_rooms' => $quotation->quotationRooms->count(),
                'active_quotation_rooms' => $activeQuotationRooms->count(),
                'active_rooms' => $activeQuotationRooms->map(function($qr) {
                    return [
                        'id' => $qr->id,
                        'room_id' => $qr->room_id,
                        'room_name' => $qr->room_name,
                        'master_room_name' => $qr->room ? $qr->room->room_name : 'N/A'
                    ];
                })->toArray()
            ]);
            
            if ($activeQuotationRooms && $activeQuotationRooms->count() > 0) {
                foreach ($activeQuotationRooms as $quotationRoom) {
                    // QuotationRoom sudah memiliki room_id yang mengarah ke MasterRoom
                    // Pastikan room_id valid dan belum ditambahkan
                    if ($quotationRoom->room_id && !in_array($quotationRoom->room_id, $addedRoomIds)) {
                        // Check if MasterRoom exists
                        $masterRoom = \App\Models\MasterRoom::find($quotationRoom->room_id);
                        
                        // QA 23 Nov: quotation_rooms.room_id dipercaya walau nama Master Room sudah
                        // di-rename sesudah quotation dibuat. Dulu nama yang berbeda membuat room asli
                        // ditolak lalu sistem membuat MasterRoom BARU bernama lama (tanpa customer),
                        // sehingga kontrak/JA menampilkan nama lama dan Master Room jadi dobel.
                        if ($masterRoom && $masterRoom->room_name !== $quotationRoom->room_name) {
                            \Log::info("MasterRoom ID {$masterRoom->id} sudah di-rename ('{$quotationRoom->room_name}' -> '{$masterRoom->room_name}'); tetap dipakai untuk kontrak.");
                        }

                        if ($masterRoom) {
                            // Check if contract room already exists for this room_id
                            $existingContractRoom = \App\Models\ContractRoom::where('contract_id', $contract->id)
                                ->where('room_id', $masterRoom->id)
                                ->first();
                            
                            if (!$existingContractRoom) {
                                // Create contract room using MasterRoom from quotation
                                \App\Models\ContractRoom::create([
                                    'contract_id' => $contract->id,
                                    'room_id' => $masterRoom->id,
                                    'created_by' => Auth::id(),
                                    'updated_by' => Auth::id()
                                ]);
                                
                                $addedRoomIds[] = $masterRoom->id;
                                
                                \Log::info("Created contract room from quotation room: {$quotationRoom->room_name} (Room ID: {$masterRoom->id}, MasterRoom Name: {$masterRoom->room_name})");
                            } else {
                                \Log::info("Contract room already exists for room: {$quotationRoom->room_name} (Room ID: {$masterRoom->id})");
                            }
                        } else {
                            \Log::warning("MasterRoom not found for quotation room ID: {$quotationRoom->room_id}, Room Name: {$quotationRoom->room_name}");
                            
                            // MOM11: Fallback - Try to find or create by room_name
                            if ($quotation->survey_id) {
                                $survey = \App\Models\Survey::with('building')->find($quotation->survey_id);
                                if ($survey && $survey->building_id) {
                                    $masterRoom = \App\Models\MasterRoom::where('building_id', $survey->building_id)
                                        ->where('room_name', $quotationRoom->room_name)
                                        ->first();
                                    
                                    // If not found, auto-create master_room
                                    if (!$masterRoom) {
                                        $masterRoom = \App\Models\MasterRoom::create([
                                            'room_name' => $quotationRoom->room_name,
                                            'room_code' => strtoupper(substr($quotationRoom->room_name, 0, 3)) . '-' . $quotationRoom->id,
                                            'building_id' => $survey->building_id,
                                            // QA 23 Nov: room auto-create dulu tanpa customer (kolom Customer "-").
                                            'customer_id' => $quotation->customer_id,
                                            'created_by' => Auth::id(),
                                            'updated_by' => Auth::id()
                                        ]);
                                        
                                        \Log::info("Auto-created MasterRoom from quotation_room", [
                                            'quotation_room_id' => $quotationRoom->id,
                                            'room_name' => $quotationRoom->room_name,
                                            'master_room_id' => $masterRoom->id,
                                            'building_id' => $survey->building_id
                                        ]);
                                    }
                                    
                                    if ($masterRoom && !in_array($masterRoom->id, $addedRoomIds)) {
                                        // Check if contract room already exists
                                        $existingContractRoom = \App\Models\ContractRoom::where('contract_id', $contract->id)
                                            ->where('room_id', $masterRoom->id)
                                            ->first();
                                        
                                        if (!$existingContractRoom) {
                                            \App\Models\ContractRoom::create([
                                                'contract_id' => $contract->id,
                                                'room_id' => $masterRoom->id,
                                                'created_by' => Auth::id(),
                                                'updated_by' => Auth::id()
                                            ]);
                                            
                                            $addedRoomIds[] = $masterRoom->id;
                                            
                                            \Log::info("Created contract room from fallback: {$quotationRoom->room_name} (Room ID: {$masterRoom->id})");
                                        }
                                    }
                                }
                            }
                        }
                    } else {
                        if (!$quotationRoom->room_id) {
                            \Log::warning("QuotationRoom has no room_id: QuotationRoom ID: {$quotationRoom->id}, Room Name: {$quotationRoom->room_name}");
                        } else {
                            \Log::info("Room ID {$quotationRoom->room_id} already added to contract, skipping duplicate");
                        }
                    }
                }
            } else {
                \Log::warning("No quotation rooms found for quotation ID: {$quotation->id}");
            }

            // Update quotation status to 'contract' after successful contract creation
            $quotation->update([
                'status' => 'contract',
                'updated_by' => Auth::id()
            ]);

            // Klien 6 Des 2026 (#25): Merge kontrak lama tidak lagi dijalankan di sini (saat DRAFT).
            // Sumber gabungan datang dari SQ Renewal (quotation_renewal_sources) dan kontrak lama
            // baru dibatalkan saat contract ini di-approve/post (ContractController).

            // === AUTO-CANCEL JOB REMOVE FREE ===
            // Jika quotation ini sebelumnya ada trial (Install Free), 
            // maka job 'remove_free' yang mungkin sudah terjadwal harus dibatalkan
            // karena unit sekarang sudah resmi menjadi kontrak (tetap di lokasi).
            try {
                // QA 26 Nov 2026: hanya Remove Free ruangan yang masuk kontrak yang dibatalkan.
                $cancelledRemoveFree = app(\App\Services\Operational\InstallFreeContractRoomScope::class)->cancelPendingRemoveFreeForContract(
                    $contract,
                    ['scheduled', 'new_job', 'assign_team', 'material_assign', 'material_ready'],
                    "Auto-cancelled because quotation turned into Contract: {$contractNumber}"
                );
                \Log::info("Auto-cancelled {$cancelledRemoveFree} Remove Free job(s) for Quotation: {$quotation->quotation_number}");
                // QA 27 Nov 2026 (ADS-IF/26-11/0002 Ruang-4): job lanjutan trial yang belum selesai untuk
                // ruangan yang kini masuk kontrak tidak terpakai lagi (dipasang lewat JA Install kontrak).
                $removedTrialFollowUps = app(\App\Services\Operational\OrphanedJobScheduleCleaner::class)->removeTrialFollowUpsTakenOverByContract(
                    $contract,
                    "Ruangan trial masuk Contract {$contractNumber}"
                );
                if (! empty($removedTrialFollowUps)) {
                    \Log::info("Removed trial follow-up job(s) taken over by Contract {$contractNumber}: ".implode(', ', $removedTrialFollowUps));
                }
            } catch (\Exception $e) {
                \Log::error("Error auto-cancelling remove free jobs in Wizard: " . $e->getMessage());
                // Jangan gagalkan pembuatan kontrak jika ini gagal
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Contract created successfully',
                'contract_id' => $contract->id,
                'redirect_url' => route('marketing.contracts.show', $contract->id)
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Failed to create contract: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get quotation details
     */
    public function getQuotationDetails(Request $request)
    {
        $quotationId = $request->get('quotation_id');
        
        if (!$quotationId) {
            return response()->json([
                'success' => false,
                'message' => 'Quotation ID is required'
            ]);
        }

        $quotation = Quotation::with([
            'customer.customerContacts',
            'customer.customerTaxSettings',
            'quotationDetails.masterRental',
            'marketing',
            'approver',
            'creator'
        ])->find($quotationId);

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'message' => 'Quotation not found'
            ]);
        }

        if (!$quotation->canCreateContract()) {
            return response()->json([
                'success' => false,
                'message' => 'Quotation ini sudah memiliki contract atau belum memenuhi syarat untuk dibuatkan contract.'
            ], 422);
        }

        return response()->json($this->buildQuotationWizardPayload($quotation));
    }

    /**
     * Get bank payments for contract wizard without depending on company menu permission.
     */
    public function getBankPayments(Request $request)
    {
        $bankPayments = BankPayment::with('bank')
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'bankPayments' => $bankPayments,
        ]);
    }

    /**
     * Get reusable billing groups by customer (for reuse in new contract)
     */
    public function getReusableBillingGroups(Request $request)
    {
        $customerId = $request->get('customer_id');
        
        if (!$customerId) {
            return response()->json([]);
        }

        // Get billing groups from same customer that can be reused
        $billingGroups = \App\Models\Finance\BillingGroup::where('customer_id', $customerId)
            ->where('is_active', true)
            ->with(['buildings' => function($query) {
                $query->select('buildings.id', 'buildings.nama_gedung', 'buildings.name', 'buildings.alamat_1', 'buildings.address');
            }])
            ->get(['id', 'billing_group_name', 'customer_id', 'billing_frequency', 'billing_start_date', 'billing_end_date']);

        // Format response
        $formattedGroups = $billingGroups->map(function($bg) {
            return [
                'id' => $bg->id,
                'billing_group_name' => $bg->billing_group_name,
                'customer_id' => $bg->customer_id,
                'billing_frequency' => $bg->billing_frequency,
                'billing_start_date' => $bg->billing_start_date,
                'billing_end_date' => $bg->billing_end_date,
                'buildings' => $bg->buildings->map(function($building) {
                    return [
                        'id' => $building->id,
                        'name' => $building->nama_gedung || $building->name,
                        'address' => $building->alamat_1 || $building->address
                    ];
                })
            ];
        });

        return response()->json($formattedGroups);
    }

    /**
     * Get buildings by customer
     */
    public function getBuildingsByCustomer(Request $request)
    {
        $customerId = $request->get('customer_id');
        
        if (!$customerId) {
            return response()->json([]);
        }

        $buildings = Building::whereHas('customers', function($query) use ($customerId) {
                $query->where('customers.id', $customerId);
            })
            ->where('status_update', true)
            ->get(['id', 'name', 'address']);

        return response()->json($buildings);
    }

    
    private function generateContractNumber()
    {
        
        $documentNumberService = new DocumentNumberService();
        return $documentNumberService->generate('contract');
    }

    
    private function calculateEndDateFromTOP($startDate, $termOfPayment)
    {
        $start = \Carbon\Carbon::parse($startDate);
        
        // Normalize term of payment string
        $top = strtolower(trim($termOfPayment ?? ''));
        
        // Map TOP to months
        $topMapping = [
            'bulanan' => 1,
            'monthly' => 1,
            '1 bulan' => 1,
            'triwulan' => 3,
            'quarterly' => 3,
            '3 bulan' => 3,
            'semesteran' => 6,
            'semester' => 6,
            'semi-annual' => 6,
            '6 bulan' => 6,
            'tahunan' => 12,
            'annual' => 12,
            'yearly' => 12,
            '12 bulan' => 12,
            '1 tahun' => 12,
        ];
        
        // Find matching TOP
        foreach ($topMapping as $key => $months) {
            if (stripos($top, $key) !== false) {
                \Log::info("Contract period calculated: {$months} months (from TOP: {$termOfPayment})");
                return $start->addMonths($months)->toDateString();
            }
        }
        
        // Default to 12 months if can't parse
        \Log::warning("Could not parse term_of_payment: {$termOfPayment}, defaulting to 12 months");
        return $start->addMonths(12)->toDateString();
    }
    
    /**
     * Calculate end date based on rental period from quotation
     * Format: "3 bulan", "6 hari", "12 bulan", etc.
     */
    private function calculateEndDateFromRentalPeriod($startDate, $rentalPeriod)
    {
        $start = \Carbon\Carbon::parse($startDate);
        
        if (empty($rentalPeriod)) {
            \Log::warning("Empty rental_period, defaulting to 12 months");
            return $start->copy()->addMonths(12)->subDay()->toDateString();
        }
        
        // Normalize rental period string
        $period = strtolower(trim($rentalPeriod));
        
        // Parse format like "3 bulan", "6 hari", "12 bulan"
        // Support both Indonesian and English
        if (preg_match('/(\d+)\s*(bulan|month|months|hari|day|days|tahun|year|years)/i', $period, $matches)) {
            $number = (int) $matches[1];
            $unit = strtolower(trim($matches[2]));
            
            if (in_array($unit, ['hari', 'day', 'days'])) {
                \Log::info("Contract period calculated: {$number} days (from rental_period: {$rentalPeriod})");
                return $start->copy()->addDays($number)->subDay()->toDateString();
            } elseif (in_array($unit, ['bulan', 'month', 'months'])) {
                \Log::info("Contract period calculated: {$number} months (from rental_period: {$rentalPeriod})");
                return $start->copy()->addMonths($number)->subDay()->toDateString();
            } elseif (in_array($unit, ['tahun', 'year', 'years'])) {
                \Log::info("Contract period calculated: {$number} years (from rental_period: {$rentalPeriod})");
                return $start->copy()->addYears($number)->subDay()->toDateString();
            }
        }
        
        // If parsing failed, try to parse as number only (assume months)
        if (preg_match('/^(\d+)$/', $period, $matches)) {
            $number = (int) $matches[1];
            \Log::info("Contract period calculated: {$number} months (assuming months from number only: {$rentalPeriod})");
            return $start->copy()->addMonths($number)->subDay()->toDateString();
        }
        
        // Default to 12 months if can't parse
        \Log::warning("Could not parse rental_period: {$rentalPeriod}, defaulting to 12 months");
        return $start->copy()->addMonths(12)->subDay()->toDateString();
    }
    
    /**
     * Calculate end date based on rental period (OLD METHOD - kept for backward compatibility)
     */
    private function calculateEndDate($startDate, $rentalPeriod)
    {
        return $this->calculateEndDateFromRentalPeriod($startDate, $rentalPeriod);
    }

    /**
     * Save client contact from contract wizard modal
     */
    public function saveClientContact(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|exists:customers,id',
            'name' => 'required|string|max:255',
            'position' => 'nullable|string|max:100',
            'salutation' => 'nullable|string|max:50',
            'email' => 'required|email|max:255',
            'email_alt' => 'nullable|email|max:255',
            'phone_1' => 'required|string|max:50',
            'phone_2' => 'nullable|string|max:50',
            'employee_status' => 'nullable|string|in:active,leave,resigned',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed: ' . $validator->errors()->first(),
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $contact = CustomerContact::create([
                'customer_id' => $request->customer_id,
                'name' => $request->name,
                'position' => $request->position,
                'salutation' => $request->salutation,
                'email' => $request->email,
                'phone' => $request->phone_1, // Map phone_1 to phone field
                'is_active' => $request->employee_status !== 'resigned',
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Client contact saved successfully',
                'contact' => [
                    'id' => $contact->id,
                    'name' => $contact->name,
                    'position' => $contact->position,
                    'email' => $contact->email,
                    'phone' => $contact->phone,
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Error saving client contact: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to save client contact: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get existing Virtual Account for customer or create a new one automatically.
     * 
     * @param int $customerId
     * @return string|null
     */
    private function getOrCreateVirtualAccount($customerId, ?int $billingBankPaymentId = null)
    {
        // Tim 3 Des 2026 (MARS-CA/26-12/0003): customer tanpa VA di bank Billing Group dulu
        // dibuatkan VA di bank default (BCA) walau Billing Group memakai BII; saat kontrak aktif
        // VA BII dibuat lagi, jadi customer punya 2 VA dan kontrak memakai yang salah. Kini VA
        // dicari / dibuat di Bank Payment Billing Group bila bank itu punya nomor VA (prefix).
        $billingBank = $billingBankPaymentId
            ? \App\Models\BankPayment::with('bank')->where('is_active', true)->find($billingBankPaymentId)
            : null;
        if ($billingBank) {
            $billingBankKey = strtolower(trim((string) ($billingBank->bank?->bank_name ?? '')));
            $existingAtBank = \App\Models\CompanyVirtualAccount::where('customer_id', $customerId)
                ->where('is_active', true)
                ->with('bankPayment.bank')
                ->orderByDesc('id')
                ->get()
                ->first(fn ($va) => (int) $va->bank_payment_id === (int) $billingBank->id
                    || ($billingBankKey !== '' && strtolower(trim((string) ($va->bankPayment?->bank?->bank_name ?? ''))) === $billingBankKey));
            if ($existingAtBank) {
                return $existingAtBank->account_number;
            }
        }

        // 1. Check if customer already has a Virtual Account
        $existingVA = \App\Models\CompanyVirtualAccount::where('customer_id', $customerId)
            ->where('is_active', true)
            ->orderBy('created_at', 'desc')
            ->first();

        if ($existingVA && ! ($billingBank && filled($billingBank->bank_va_number))) {
            \Log::info("Using existing Virtual Account for customer {$customerId}: {$existingVA->account_number}");
            return $existingVA->account_number;
        }

        // 2. If not found, generate new one from the Billing Group bank (when it issues VAs),
        //    else the Default Bank Payment
        $defaultBank = ($billingBank && filled($billingBank->bank_va_number))
            ? $billingBank
            : \App\Models\BankPayment::where('is_default_va', true)
                ->where('is_active', true)
                ->first();

        if (!$defaultBank) {
            \Log::warning("No default Bank Payment found for VA generation. Customer {$customerId} will have null VA.");
            return null;
        }

        // Lock the row to prevent race conditions
        // Note: For high concurrency, use DB::transaction and lockForUpdate
        // Since we are already inside a transaction in save(), we can lock the row.
        $defaultBank = \App\Models\BankPayment::where('id', $defaultBank->id)->lockForUpdate()->first();

        // Tim 30 Nov 2026: nomor = prefix + nomor urut di Range Start..Range End, sama dengan
        // VA manual dan VA otomatis setelah import. Dulu current_number + 1 dipad sepanjang
        // VA Length, sehingga VA Length 11 (sudah termasuk prefix) menghasilkan 16 digit.
        $customerForVa = Customer::find($customerId);
        $fullVANumber = \App\Models\CompanyVirtualAccount::generateAccountNumberForBank($defaultBank, $customerForVa?->company_id ?: 7);

        \Log::info("Generating NEW Virtual Account for customer {$customerId}: {$fullVANumber}");

        // Create Company Virtual Account Record
        // We use 'customer_id' as provided.
        // account_name uses customer name or alias.
        $customer = Customer::find($customerId);
        
        \App\Models\CompanyVirtualAccount::create([
            'customer_id' => $customerId,
            'bank_payment_id' => $defaultBank->id,
            'account_number' => $fullVANumber,
            'account_name' => $customer ? $customer->name : 'Unknown Customer',
            'description' => 'Auto-generated from Contract Creation',
            'is_active' => true,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id()
        ]);

        return $fullVANumber;
    }
}
