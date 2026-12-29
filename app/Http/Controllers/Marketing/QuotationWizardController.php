<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Models\Survey;
use App\Models\Quotation;
use App\Models\QuotationDetail;
use App\Models\QuotationRoom;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\User;
use App\Models\MasterOption;
use App\Models\TaxSetting;
use App\Models\MasterRental;
use App\Models\MasterProduct;
use App\Models\Branch;
use App\Models\Contract;
use App\Services\Marketing\QuotationApprovalAuthorizer;
use App\Services\Marketing\QuotationApprovalRecorder;
use App\Services\Marketing\QuotationBottomPriceEvaluator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QuotationWizardController extends Controller
{
    use AccessControlFilterTrait;

    private function applyBottomPriceFinalStatus(Quotation $quotation): array
    {
        $result = app(QuotationBottomPriceEvaluator::class)->evaluate($quotation);

        if ($result['requires_approval']) {
            $quotation->update([
                'status' => 'waiting_for_approval',
                'approved_by' => null,
                'date_approved' => null,
                'updated_by' => auth()->id(),
            ]);

            app(QuotationApprovalRecorder::class)->openPending($quotation, $result, auth()->id());

            $levelName = $result['required_level']['level_name'] ?? null;

            return [
                'status' => 'waiting_for_approval',
                'message' => $levelName
                    ? 'Quotation has been submitted for '.$levelName.' approval'
                    : 'Quotation has been submitted for approval',
                'bottom_price_validation' => $result,
            ];
        }

        $quotation->update([
            'status' => 'approved',
            'approved_by' => null,
            'date_approved' => now(),
            'updated_by' => auth()->id(),
        ]);

        return [
            'status' => 'approved',
            'message' => 'Quotation auto-approved because all rental prices meet bottom price.',
            'bottom_price_validation' => $result,
        ];
    }

    /**
     * Explains which rung of the approval ladder the quotation needs, so the
     * user knows who to escalate to instead of just being told "no".
     */
    private function insufficientApprovalMessage(array $evaluation, string $action = 'menyetujui'): string
    {
        $levelName = $evaluation['required_level']['level_name'] ?? null;

        if ($levelName) {
            return 'Quotation ini membutuhkan approval level '.$levelName.'. Level Anda belum mencukupi untuk '.$action.' Quotation ini.';
        }

        if (! empty($evaluation['requires_approval'])) {
            return 'Tidak ada level approval yang berwenang atas diskon sebesar ini. Hubungi admin untuk mengatur Master Price Slab (Marketing).';
        }

        return 'Anda tidak memiliki izin untuk '.$action.' Quotation.';
    }

    private function surveySelectionDuplicateKey(Survey $survey): string
    {
        $surveyNumber = strtolower(trim((string) $survey->survey_number));

        return $surveyNumber !== '' ? $surveyNumber : 'survey-id:' . $survey->id;
    }

    private function accessibleSurveyQuery($user = null)
    {
        $query = Survey::query();

        // QA 3 Des 2026: marketing se-cabang (Hirarki Cabang) bisa dipilih di Step 1, jadi
        // survey mereka juga harus bisa dipilih. Cabang gedung survey tidak bisa diandalkan
        // (di prod semua buildings.branch_id masih kosong), maka survey diikutkan lewat
        // marketing_id yang ada di dropdown Marketing.
        $user ??= Auth::user();
        $pickerUserIds = $user ? $this->accessibleUserIdsForUserPicker($user) : [];

        return $this->applyAccessControlFilter(
            $query,
            $user,
            'created_by',
            'marketing_id',
            $this->explicitBranchAccessField('building.branch_id', $user),
            fn ($q) => $q->orWhereIn('surveys.marketing_id', $pickerUserIds),
            null
        );
    }

    private function accessibleApprovedSurveyQuery($user = null)
    {
        return $this->accessibleSurveyQuery($user)->where('status', 'approved');
    }

    private function selectedSurveyCustomerValidationError($surveyIds, string $field = 'survey_tags'): ?array
    {
        $surveyIds = collect($surveyIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($surveyIds->count() <= 1) {
            return null;
        }

        $surveys = Survey::with('customer:id,name')
            ->whereIn('id', $surveyIds->all())
            ->get(['id', 'survey_number', 'customer_id']);

        $customerGroups = $surveys
            ->groupBy(fn (Survey $survey) => $survey->customer_id ?: 'no-customer')
            ->filter(fn ($group) => $group->isNotEmpty());

        if ($customerGroups->count() <= 1) {
            return null;
        }

        $details = $customerGroups->map(function ($group, $customerId) {
            $customerName = $group->first()->customer?->name ?? 'Unknown Customer';
            $surveyNumbers = $group->pluck('survey_number')->filter()->join(', ');

            return "Customer {$customerId} ({$customerName}): {$surveyNumbers}";
        })->values()->all();

        return [
            'success' => false,
            'message' => 'Survey yang dipilih berasal dari customer record yang berbeda. Pilih survey dari customer yang sama, atau rapikan/merge data customer terlebih dahulu.',
            'errors' => [
                $field => $details,
            ],
        ];
    }

    private function userCanAccessMarketingId($marketingId, $user = null): bool
    {
        if (!$marketingId) {
            return false;
        }

        $user ??= Auth::user();

        if ($this->hasUnrestrictedAccessControlData($user)) {
            return true;
        }

        // Sama dengan isi dropdown Marketing (termasuk Hirarki Cabang).
        return in_array((int) $marketingId, $this->accessibleUserIdsForUserPicker($user), true);
    }

    private function aromaResolver(): \App\Services\Marketing\AromaProductResolver
    {
        return app(\App\Services\Marketing\AromaProductResolver::class);
    }

    private function isSelectableAromaProduct(?MasterProduct $product): bool
    {
        return $this->aromaResolver()->isSelectableAromaProduct($product);
    }

    private function resolveCanonicalAromaProductId($productId): ?int
    {
        if (!$productId) {
            return null;
        }

        if (is_string($productId) && str_starts_with($productId, 'brandline:')) {
            return $this->resolveCanonicalAromaProductIdFromBrandLine((int) substr($productId, strlen('brandline:')));
        }

        if (is_string($productId) && str_starts_with($productId, 'brandvariant:')) {
            return $this->resolveCanonicalAromaProductIdFromBrandVariant((int) substr($productId, strlen('brandvariant:')));
        }

        $product = MasterProduct::with(['productCategory', 'productType', 'packagingSize'])->find($productId);
        if (!$product) {
            return null;
        }

        if ($this->isSelectableAromaProduct($product)) {
            return (int) $product->id;
        }

        $variantName = trim((string) $product->variant_name);
        $brandLine = trim(strtolower((string) $product->brand_line));
        if ($variantName === '') {
            return null;
        }

        return MasterProduct::with(['productCategory', 'productType', 'packagingSize'])
            ->where('is_active', true)
            ->where('variant_name', $variantName)
            ->when($brandLine !== '', fn ($query) => $query->whereRaw('LOWER(TRIM(brand_line)) = ?', [$brandLine]))
            ->get()
            ->filter(fn ($candidate) => $this->isSelectableAromaProduct($candidate))
            ->sortBy(function ($candidate) {
                $categoryName = strtolower($candidate->productCategory?->name ?? '');
                $packageName = strtolower($candidate->packagingSize?->name ?? '');

                return [
                    str_contains($categoryName, 'refill') ? 0 : 1,
                    $packageName === '100ml' ? 0 : 1,
                    $candidate->id,
                ];
            })
            ->first()?->id;
    }

    private function resolveCanonicalAromaProductIdFromBrandVariant(int $brandVariantId): ?int
    {
        return $this->aromaResolver()->resolveFromBrandVariant($brandVariantId)?->id;
    }

    /**
     * Resolve a brand-line option_details id (from the Survey "Pilih Aroma/Variant" dropdown,
     * which now lists brand lines sourced from product_brand_variants) to a concrete, saveable
     * MasterProduct id. Prefers products already linked via brand_variant_id; falls back to the
     * legacy brand_line string match for master_products rows not yet backfilled with a FK.
     */
    private function resolveCanonicalAromaProductIdFromBrandLine(int $brandLineId): ?int
    {
        $variantIds = \App\Models\BrandVariant::active()
            ->where('brand_line_id', $brandLineId)
            ->pluck('id');

        if ($variantIds->isEmpty()) {
            return null;
        }

        $product = MasterProduct::with(['productCategory', 'productType', 'packagingSize'])
            ->where('is_active', true)
            ->whereIn('brand_variant_id', $variantIds)
            ->get()
            ->filter(fn ($candidate) => $this->isSelectableAromaProduct($candidate))
            ->sortBy(function ($candidate) {
                $categoryName = strtolower($candidate->productCategory?->name ?? '');
                $packageName = strtolower($candidate->packagingSize?->name ?? '');

                return [
                    str_contains($categoryName, 'refill') ? 0 : 1,
                    $packageName === '100ml' ? 0 : 1,
                    $candidate->id,
                ];
            })
            ->first();

        if ($product) {
            return (int) $product->id;
        }

        $brandLineName = trim((string) (\App\Models\OptionDetail::find($brandLineId)?->option_name));
        if ($brandLineName === '') {
            return null;
        }

        return MasterProduct::with(['productCategory', 'productType', 'packagingSize'])
            ->where('is_active', true)
            ->whereRaw('LOWER(TRIM(brand_line)) = ?', [strtolower($brandLineName)])
            ->get()
            ->filter(fn ($candidate) => $this->isSelectableAromaProduct($candidate))
            ->sortBy(function ($candidate) {
                $categoryName = strtolower($candidate->productCategory?->name ?? '');
                $packageName = strtolower($candidate->packagingSize?->name ?? '');

                return [
                    str_contains($categoryName, 'refill') ? 0 : 1,
                    $packageName === '100ml' ? 0 : 1,
                    $candidate->id,
                ];
            })
            ->first()?->id;
    }

    private function sanitizeRenewalRoomName($value): string
    {
        return trim((string) preg_replace('/\s*Aroma\s*Lama\s*:.*$/iu', '', (string) ($value ?? '')));
    }

    private function masterRoomSpecifications(?\App\Models\MasterRoom $room): string
    {
        if (!$room) {
            return '';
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

    private function normalizeSpecifications($specifications): string
    {
        if (is_array($specifications)) {
            return json_encode($specifications);
        }

        if (is_string($specifications) && trim($specifications) !== '') {
            $decodedSpecs = json_decode($specifications, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decodedSpecs)) {
                return json_encode($decodedSpecs);
            }
        }

        return '';
    }

    private function resolveContractRoomFromItem(array $item, $contractId = null): ?\App\Models\ContractRoom
    {
        $contractRoomId = !empty($item['contract_room_id']) ? (int) $item['contract_room_id'] : null;
        if ($contractRoomId) {
            // Klien 6 Des 2026 (#25): SQ renewal gabungan - ruangan boleh dari kontrak sumber mana pun.
            $contractIds = array_values(array_filter(array_map('intval', (array) $contractId)));

            return \App\Models\ContractRoom::with('room')
                ->when(! empty($contractIds), fn ($query) => $query->whereIn('contract_id', $contractIds))
                ->find($contractRoomId);
        }

        return null;
    }

    private function resolveQuotationRoomSelection(array $roomData): array
    {
        $roomName = $this->sanitizeRenewalRoomName($roomData['room_name'] ?? '');
        $masterRoomId = !empty($roomData['master_room_id']) ? (int) $roomData['master_room_id'] : null;
        $surveyId = $roomData['survey_id'] ?? null;
        $roomId = $roomData['survey_detail_id'] ?? $roomData['room_id'] ?? null;

        if ($surveyId && $roomId) {
            $surveyForRoom = Survey::find($surveyId);
            if ($surveyForRoom) {
                $roomDetail = $surveyForRoom->surveyDetails()->where('id', $roomId)->first();
                if ($roomDetail) {
                    $roomName = $roomDetail->room_name;

                    // DR 16 Des 2026 (PKU-SQ/26-12/0001): TOILET PRIA/CORRIDOR lantai 5 & 7 senama; cari per nama
                    // membuat ruangan lantai 5 ikut menunjuk master room lantai 7, lalu hilang dari ruangan kontrak.
                    if ($roomDetail->room_id && \App\Models\MasterRoom::whereKey($roomDetail->room_id)->exists()) {
                        return [(int) $roomDetail->room_id, $roomName];
                    }

                    if ($surveyForRoom->building_id) {
                        $masterRoom = \App\Models\MasterRoom::where('building_id', $surveyForRoom->building_id)
                            ->where('room_name', $roomDetail->room_name)
                            ->first();

                        if (!$masterRoom) {
                            $masterRoom = \App\Models\MasterRoom::create([
                                'room_name' => $roomDetail->room_name,
                                'room_code' => strtoupper(substr($roomDetail->room_name, 0, 3)) . '-' . $roomDetail->id,
                                'building_id' => $surveyForRoom->building_id,
                                'room_type' => $roomDetail->room_type,
                                'room_area' => $roomDetail->room_area,
                                'created_by' => auth()->id(),
                                'updated_by' => auth()->id(),
                            ]);
                        }

                        return [$masterRoom->id, $roomName];
                    }

                    \Log::error('Cannot create/find MasterRoom: Survey has no building_id', [
                        'survey_id' => $surveyForRoom->id,
                        'survey_detail_id' => $roomDetail->id,
                        'room_name' => $roomDetail->room_name,
                    ]);
                }
            }
        }

        if ($masterRoomId) {
            $masterRoom = \App\Models\MasterRoom::find($masterRoomId);
            if ($masterRoom) {
                return [$masterRoom->id, $masterRoom->room_name ?: $roomName];
            }
        }

        if ($surveyId && $roomName !== '') {
            $surveyForRoom = Survey::find($surveyId);
            if ($surveyForRoom?->building_id) {
                $masterRoom = \App\Models\MasterRoom::where('building_id', $surveyForRoom->building_id)
                    ->where('room_name', $roomName)
                    ->first();

                if (!$masterRoom) {
                    $masterRoom = \App\Models\MasterRoom::create([
                        'room_name' => $roomName,
                        'room_code' => strtoupper(substr($roomName, 0, 3)) . '-' . uniqid(),
                        'building_id' => $surveyForRoom->building_id,
                        'room_type' => $roomData['room_type'] ?? null,
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                }

                return [$masterRoom->id, $roomName];
            }
        }

        return [null, $roomName !== '' ? $roomName : 'Unknown Room'];
    }

    /**
     * Store quotation data
     */
    public function getProducts(Request $request)
    {
        try {
            $query = $request->get('q', '');
            $productId = $request->get('product_id');
            $branchId = $request->get('branch_id'); // Get branch_id from request
            $surveyId = $request->get('survey_id'); // Get survey_id from request
            
            // If no branch_id provided, try to get from survey/building location
            if (!$branchId && $surveyId) {
                if (!$this->accessibleSurveyQuery()->whereKey($surveyId)->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Survey is outside your accessible data scope.'
                    ], 403);
                }

                $branchId = $this->getBranchIdFromSurvey($surveyId);
            }
            
            // If still no branch_id, try to get from authenticated user
            if (!$branchId && auth()->check()) {
                $branchId = auth()->user()->branch_id;
            }
            
            // 1. Check if Customer is Corporate (Has entries in MasterCorporate)
            $corporateRentals = collect();
            $isCorporateCustomer = false;
            
            if ($surveyId) {
                $survey = Survey::find($surveyId);
                if ($survey && $survey->customer_id) {
                    $corporateRentals = \App\Models\MasterCorporate::where('customer_id', $survey->customer_id)
                        ->where('status', \App\Models\MasterCorporate::STATUS_APPROVED)
                        ->pluck('master_rental_id');
                    
                    if ($corporateRentals->isNotEmpty()) {
                        $isCorporateCustomer = true;
                    }
                }
            }

            $productsQuery = MasterRental::active();

            if ($productId) {
                $productsQuery->where('id', $productId);
            } else {
                $productsQuery->where(function($q) use ($query) {
                    $q->where('rental_name', 'like', "%{$query}%")
                      ->orWhere('rental_code', 'like', "%{$query}%")
                      ->orWhere('alias', 'like', "%{$query}%");
                });
            }

            // If Corporate Customer, filter by corporate rentals ONLY
            if ($isCorporateCustomer) {
                $productsQuery->whereIn('id', $corporateRentals);
            }

            $products = $productsQuery->with('serviceFrequency:id,frequency_months')
                ->select('id', 'rental_code', 'rental_name', 'alias', 'daily_price', 'monthly_price', 'unit', 'service_frequency_id')
                ->orderBy('rental_name')
                // QA 25 Nov 2026: tanpa kata kunci hanya 50 rental pertama (abjad) yang muncul,
                // jadi rental yang dipilih lewat pencarian hilang saat dropdown dibuka ulang.
                // Seluruh katalog (±340 rental) cukup kecil untuk dikirim sekaligus.
                ->limit(500)
                ->get();

            $formattedProducts = $products->map(function($product) use ($branchId, $surveyId, $isCorporateCustomer) {
                $dailyPrice = $product->daily_price;
                $monthlyPrice = $product->monthly_price;
                $isCorporatePrice = false;
                
                // 1. Check Master Corporate Price (Highest Priority)
                if ($isCorporateCustomer && $surveyId) {
                     // We already know it's a corporate customer, and this product is in the list
                     // So we just fetch the price
                     $survey = Survey::find($surveyId); // Optimizable, but safe
                     $corporatePrice = \App\Models\MasterCorporate::where('customer_id', $survey->customer_id)
                            ->where('master_rental_id', $product->id)
                            ->where('status', \App\Models\MasterCorporate::STATUS_APPROVED)
                            ->latest()
                            ->first();

                    if ($corporatePrice) {
                        $monthlyPrice = $corporatePrice->price;
                        $isCorporatePrice = true;
                    }
                }
                
                // 2. Check Branch Price (If not corporate price)
                if (!$isCorporatePrice && $branchId) {
                    $branchPrice = \App\Models\RentalPrice::where('master_rental_id', $product->id)
                        ->where('branch_id', $branchId)
                        ->first();
                    
                    if ($branchPrice) {
                        // Use branch pricing if available
                        $dailyPrice = $branchPrice->daily_price > 0 ? $branchPrice->daily_price : $dailyPrice;
                        $monthlyPrice = $branchPrice->monthly_price > 0 ? $branchPrice->monthly_price : $monthlyPrice;
                    }
                }
                
                // Service frequency (months) drives the rental-period compatibility
                // check in the wizard UI. 0/1 means no multi-month constraint.
                $frequencyMonths = (int) ($product->serviceFrequency?->frequency_months ?? 0);

                return [
                    'id' => $product->id,
                    'text' => $product->rental_name . ' (' . $product->rental_code . ')',
                    'name' => $product->rental_name,
                    // MOM 18 Nov 2026 p3c: Rental Alias default step 4 = alias di master rental.
                    'alias' => $product->alias,
                    'code' => $product->rental_code,
                    'daily_price' => $dailyPrice,
                    'monthly_price' => $monthlyPrice,
                    'unit' => $product->unit,
                    'is_corporate_price' => $isCorporatePrice,
                    'frequency_months' => $frequencyMonths,
                ];
            });

            return response()->json($formattedProducts);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching products: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get branch_id from survey/building location
     * Match building's city/province with branch location
     */
    private function getBranchIdFromSurvey($surveyId)
    {
        try {
            return Cache::remember("quotation-wizard:branch-from-survey:{$surveyId}", now()->addMinutes(10), function () use ($surveyId) {
                $survey = Survey::with(['building.city:id,name', 'building.province:id,name'])
                    ->select('id', 'building_id')
                    ->find($surveyId);

                if (!$survey || !$survey->building) {
                    return null;
                }

                $building = $survey->building;
                $cityId = $building->city_id;
                $provinceId = $building->province_id;

                if ($cityId) {
                    $branch = \App\Models\Branch::where('city_id', $cityId)
                        ->where('is_active', true)
                        ->first(['id']);

                    if ($branch) {
                        return $branch->id;
                    }
                }

                if ($provinceId) {
                    $branch = \App\Models\Branch::where('province_id', $provinceId)
                        ->where('is_active', true)
                        ->first(['id']);

                    if ($branch) {
                        return $branch->id;
                    }
                }

                $provinceName = strtolower($building->province->name ?? '');
                if (str_contains($provinceName, 'jakarta')) {
                    $jktBranch = \App\Models\Branch::whereIn('code', ['JKT', 'HQ', 'JAKARTA'])
                        ->where('is_active', true)
                        ->first(['id']);

                    if ($jktBranch) {
                        return $jktBranch->id;
                    }
                }

                return null;
            });
        } catch (\Exception $e) {
            \Log::warning('Error getting branch_id from survey: ' . $e->getMessage());
            return null;
        }
    }



    /**
     * Get tax settings for dropdown
     */
    public function getTaxSettings()
    {
        try {
            $taxSettings = TaxSetting::where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'tax_rate', 'tax_code']);

            return response()->json($taxSettings);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch tax settings'], 500);
        }
    }

    /**
     * Get PIC contacts for dropdown
     */
    public function getPicContacts()
    {
        try {
            $internalPics = collect();
            $selectedSurveys = request()->get('survey_ids', []);
            $customerContacts = collect();
            $customerIds = collect();

            if (!empty($selectedSurveys)) {
                $customerIds = Survey::whereIn('id', $selectedSurveys)
                    ->pluck('customer_id');
            } elseif (request()->filled('existing_contract_id')) {
                $renewalContract = Contract::findRenewalSource(request()->get('existing_contract_id'));
                $customerIds = collect([$renewalContract?->customer_id]);
            }

            $customerIds = $customerIds
                ->filter()
                ->unique()
                ->sort()
                ->values();

            if ($customerIds->isNotEmpty()) {
                // Tanpa cache: PIC yang baru ditambah di step 6 harus langsung ikut di daftar.
                $customerContacts = (function () use ($customerIds) {
                    $legacyContacts = CustomerContact::with('customer')
                        ->whereIn('customer_id', $customerIds->all())
                        ->where('is_active', true)
                        ->get();

                    $multiPicContacts = CustomerContact::whereHas('customers', function ($q) use ($customerIds) {
                            $q->whereIn('customers.id', $customerIds->all());
                        })
                        ->where('is_active', true)
                        ->get();

                    return $legacyContacts->merge($multiPicContacts)->unique('id')->values();
                })();
            }

            // Role "PIC Info" (jawaban klien 26 Nov 2026): email & telepon PIC tidak dikirim ke user
            // tanpa izin; nama/jabatan tetap ada untuk dipilih. Saat disimpan, email & telepon
            // diisi server dari kontak yang dipilih (picContactForSave()).
            if (! \App\Models\User::currentCanSeePicInfo()) {
                $customerContacts = collect($customerContacts)->map(function ($contact) {
                    $row = $contact instanceof \Illuminate\Database\Eloquent\Model ? $contact->toArray() : (array) $contact;
                    unset($row['email'], $row['phone'], $row['email_verification_token']);
                    if (isset($row['customer']) && is_array($row['customer'])) {
                        unset($row['customer']['email'], $row['customer']['phone']);
                    }

                    return $row;
                })->values();
            }

            return response()->json([
                'internal_pics' => $internalPics,
                'customer_contacts' => $customerContacts,
                'customer_ids' => $customerIds->values(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error in getPicContacts: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch PIC contacts: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Email & telepon PIC yang disimpan ke quotation. User tanpa izin "PIC Info" tidak menerima
     * email/telepon kontak di wizard (getPicContacts() menyamarkannya), jadi pic_email/pic_phone
     * datang kosong. Jangan timpa data dengan kosong: pakai nilai lama bila PIC tidak berganti,
     * atau ambil dari kontak customer yang dipilih (nama sama).
     */
    private function picContactForSave(Request $request, $customerId, ?Quotation $existing = null): array
    {
        if (\App\Models\User::currentCanSeePicInfo()) {
            return [
                'pic_email' => $request->get('pic_email'),
                'pic_phone' => $request->get('pic_phone'),
            ];
        }

        $picName = trim((string) $request->get('pic_quotation'));

        if ($existing && trim((string) $existing->pic_name) === $picName) {
            return [
                'pic_email' => $existing->pic_email,
                'pic_phone' => $existing->pic_phone,
            ];
        }

        $contact = null;
        if ($picName !== '' && $customerId) {
            $contact = CustomerContact::query()
                ->where('name', $picName)
                ->where('is_active', true)
                ->where(function ($q) use ($customerId) {
                    $q->where('customer_id', $customerId)
                        ->orWhereHas('customers', fn ($c) => $c->where('customers.id', $customerId));
                })
                ->orderBy('id')
                ->first();
        }

        return [
            'pic_email' => $contact?->email,
            'pic_phone' => $contact?->phone,
        ];
    }

    public function store(Request $request)
    {
        try {
            // Debug: Log all request data
            
            // Validate the request
            $surveyTagsRule = $this->surveyTagsValidationRule($request);
            $validator = Validator::make($request->all(), [
                'marketing_id' => 'required|exists:users,id',
                'branch_id' => 'nullable|exists:branches,id',
                'quotation_date' => 'required|date',
                'quotation_type' => 'required|in:new,renewal',
                'survey_tags' => $surveyTagsRule,
                'survey_tags.*' => 'exists:surveys,id',
                'rental_period' => 'required|numeric|min:1',
                'rental_unit' => 'required|in:hari,bulan',
                'payment_method' => 'required|in:Before Service,After Service',
                'term_of_payment' => 'required|string',
                'price_basis' => 'required|in:room,rental',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            if (!$this->userCanAccessMarketingId($request->get('marketing_id'))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Marketing user is outside your accessible data scope.'
                ], 403);
            }

            $surveyIds = collect($request->get('survey_tags', []))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($surveyIds->isNotEmpty()) {
                $accessibleSurveyCount = $this->accessibleApprovedSurveyQuery()
                    ->whereIn('id', $surveyIds->all())
                    ->count();

                if ($accessibleSurveyCount !== $surveyIds->count()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'One or more selected surveys are outside your accessible data scope.'
                    ], 403);
                }

                if ($surveyCustomerError = $this->selectedSurveyCustomerValidationError($surveyIds, 'survey_tags')) {
                    return response()->json($surveyCustomerError, 422);
                }
            }

            $this->ensureRenewalSourceCanProceed(
                $request->get('quotation_type'),
                $request->get('existing_contract_id')
            );
            $this->ensureRenewalSourceMatchesSelection($request);
            $this->ensureAdditionalRenewalSourcesCanProceed($request);

            // Get action parameter
            $action = $request->get('action', 'draft');
            $quotationDate = \Carbon\Carbon::parse($request->get('quotation_date'))->toDateString();
            $topMonths = $this->resolveTopMonthsFromRequest($request);
            
            // MOM10: Generate quotation number using DocumentNumberService
            // Get branch code from selected branch_id or from survey's building location
            $documentNumberService = new \App\Services\DocumentNumberService();
            $firstSurveyId = $request->get('survey_tags')[0] ?? null;
            
            // Get branch code from selected branch
            $branchCode = null;
            $branchId = $request->get('branch_id');
            if ($branchId) {
                $branch = Branch::find($branchId);
                $branchCode = $branch ? $branch->code : null;
            }
            
            $quotationNumber = $documentNumberService->generate(
                'quotation',
                $branchCode, // Use selected branch code
                null,
                null,
                null,
                $firstSurveyId, // Fallback: get branch from survey if branch_id not provided
                null
            );
            
            // Get survey data for the first survey (for customer info)
            $survey = null;
            $prospectId = null;
            $renewalCustomerId = null;
            $renewalCompanyName = null;
            
            if ($firstSurveyId) {
                $survey = Survey::with(['customer'])->find($firstSurveyId);
                
                // Get prospect_id from survey
                if ($survey && $survey->prospect_id) {
                    $prospectId = $survey->prospect_id;
                } else {
                    // If survey doesn't have prospect_id, try to create one from customer data
                    if ($survey && $survey->customer_id) {
                        // Check if prospect already exists for this customer
                        $existingProspect = \App\Models\Prospect::where('customer_id', $survey->customer_id)->first();
                        
                        if ($existingProspect) {
                            $prospectId = $existingProspect->id;
                        } else {
                            // Create new prospect from customer data
                            $customer = $survey->customer;
                            if ($customer) {
                                $prospect = \App\Models\Prospect::create([
                                    'company_name' => $customer->name,
                                    'contact_person' => $customer->name, // Use customer name as contact person
                                    'contact_email' => $customer->email,
                                    'contact_phone' => $customer->phone,
                                    'company_address' => $customer->address,
                                    'customer_id' => $customer->id,
                                    'status' => 'qualified',
                                    'assigned_to' => $survey->marketing_id
                                ]);
                                $prospectId = $prospect->id;
                                
                                // Update survey with prospect_id
                                // $survey->update(['prospect_id' => $prospectId]);
                            }
                        }
                    }
                }
                
                // Validate that we have a valid prospect_id
                if (!$prospectId) {
                    throw new \Exception('Unable to create quotation: Survey must be associated with a valid prospect. Please ensure the survey has prospect information.');
                }
            } elseif ($request->get('quotation_type') === 'renewal') {
                [$renewalCustomerId, $prospectId, $renewalCompanyName] = $this->resolveRenewalCustomerContext(
                    Contract::findRenewalSource($request->get('existing_contract_id'))?->load('customer'),
                    $request->get('marketing_id')
                );
            }
            
            // Create quotation
            $quotation = Quotation::create([
                'quotation_number' => $quotationNumber,
                'prospect_id' => $prospectId,
                'customer_id' => $survey ? $survey->customer_id : $renewalCustomerId,
                'survey_id' => $firstSurveyId,
                'quotation_date' => $quotationDate,
                'valid_until' => \Carbon\Carbon::parse($quotationDate)->addDays(30)->toDateString(), // 30 days validity
                'company_name' => $survey && $survey->customer ? $survey->customer->name : ($survey && $survey->prospect ? $survey->prospect->company_name : ($renewalCompanyName ?? 'Unknown Company')),
                'pic_name' => $request->get('pic_quotation') ?? 'Unknown PIC',
                ...$this->picContactForSave($request, $survey ? $survey->customer_id : $renewalCustomerId),
                'billing_methods' => $request->get('payment_method'),
                'payment_method' => $request->get('payment_method'),
                'status' => 'draft',
                'rental_period' => $request->get('rental_period'),
                'rental_unit' => $request->get('rental_unit'),
                'terms_of_payment' => $request->get('term_of_payment'),
                'top_months' => $topMonths,
                'marketing_id' => $request->get('marketing_id'),
                'internal_notes' => $request->get('remark_internal'),
                'additional_notes' => $request->get('remark_external'),
                'quotation_type' => $request->get('quotation_type'),
                'existing_contract_id' => $request->get('existing_contract_id'),
                'branch_id' => $request->get('branch_id'), // Multi-branch support
                'price_basis' => $request->get('price_basis'),
                'total_amount' => $this->parseNumericValue($request->get('sub_total', '0')),
                'tax_amount' => $this->calculateTaxAmount($request->get('sub_total', '0'), $request->get('tax_id')),
                'grand_total' => $this->parseNumericValue($request->get('total_penawaran', '0')),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id()
            ]);
            
            // Klien 6 Des 2026 (#25): semua kontrak sumber SQ renewal (utama + gabungan).
            $quotation->syncRenewalSources($this->additionalRenewalSourceIds($request), auth()->id());

            // Attach surveys to quotation
            $surveyIds = $request->get('survey_tags', []);
            foreach ($surveyIds as $index => $surveyId) {
                $quotation->surveys()->attach($surveyId, [
                    'added_at' => now(),
                    'added_by' => auth()->id(),
                    'sort_order' => $index + 1
                ]);
            }
            
            // Create quotation details from rental items
            // Structure: rental_items[uniqueId][field] where uniqueId is like "surveyId-timestamp"
            $rentalItems = $this->rentalItemsWithSelectedRooms($request);
            foreach ($rentalItems as $uniqueId => $item) {
                // Extract survey_id from item (it's stored in the item data)
                [$surveyId, $surveyDetailId] = $this->resolveQuotationDetailSurveyAndRoom(
                    $item,
                    $request->get('survey_tags', [])
                );
                
                // Get survey info for room details
                $survey = $surveyId ? Survey::with('surveyDetails')->find($surveyId) : null;
                $room = null;
                $roomName = $this->sanitizeRenewalRoomName($item['room_name'] ?? 'Unknown Room');
                $specifications = $item['specifications'] ?? '';
                $contractRoom = $this->resolveContractRoomFromItem($item, $this->renewalSourceIdsFromRequest($request));
                
                // Try to get room details from survey if room_id is provided
                // room_id should be survey_detail.id
                if ($survey && isset($item['room_id'])) {
                    $room = $survey->surveyDetails()->where('id', $item['room_id'])->first();
                    
                    // If room found, use its data (prioritize survey detail data)
                    if ($room) {
                        $roomName = $room->room_name;
                        // Use specifications from survey detail if available, otherwise use from form
                        $specifications = $room->specifications ?? $specifications;
                    } else {
                        // If room not found by ID, try to find by room_name
                        if (!empty($item['room_name']) && $item['room_name'] !== 'Unknown Room') {
                            $room = $survey->surveyDetails()->where('room_name', $item['room_name'])->first();
                            if ($room) {
                                $roomName = $room->room_name;
                                $specifications = $room->specifications ?? $specifications;
                            }
                        }
                    }
                }

                if (!$room && $contractRoom?->room) {
                    $roomName = $contractRoom->room->room_name;
                    $specifications = $specifications ?: $this->masterRoomSpecifications($contractRoom->room);
                }
                
                // If specifications is JSON string from form, ensure it's valid JSON
                $specifications = $this->normalizeSpecifications($specifications);
                
                // Enforce Corporate Price Validation
                if ($survey && $survey->customer_id && !empty($item['product_id'])) {
                    $corporatePrice = \App\Models\MasterCorporate::where('customer_id', $survey->customer_id)
                        ->where('master_rental_id', $item['product_id'])
                        ->where('status', \App\Models\MasterCorporate::STATUS_APPROVED)
                        ->latest()
                        ->first();

                    if ($corporatePrice) {
                        $item['price'] = $corporatePrice->price; 
                    }
                }

                [$quantity, $qtyFree] = $this->normalizeRentalItemQuantities($item);
                $unitPrice = $quantity > 0 ? ($item['price'] ?? 0) : 0;

                // Create quotation detail
                $quotation->quotationDetails()->create([
                    'survey_id' => $surveyId,
                    'room_id' => $surveyDetailId,
                    'master_rental_id' => $item['product_id'] ?? null, // Map product_id to master_rental_id
                    'rental_alias' => $item['rental_alias'] ?? null, // Rental alias per item
                    'old_contract_number' => $this->sourceContractNumber($request, $item, $contractRoom),
                    'remark' => $item['remark'] ?? null, // Remark per rental item
                    'room_name' => $roomName,
                    'quantity' => $quantity,
                    'qty_free' => $qtyFree,
                    'unit_price' => $unitPrice,
                    'total_price' => $quantity * $unitPrice,
                    'specifications' => $specifications,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id()
                ]);
            }
            
            // Save room selections with aroma data
            if ($request->has('room_selections_data')) {
                
                foreach ($request->room_selections_data as $roomData) {
                    [$masterRoomId, $roomName] = $this->resolveQuotationRoomSelection($roomData);
                    
                    // Only create QuotationRoom if we have a valid MasterRoom ID
                    if ($masterRoomId) {
                        $canonicalAromaProductId = $this->resolveCanonicalAromaProductId($roomData['aroma_product_id'] ?? null);
                        QuotationRoom::create([
                            'quotation_id' => $quotation->id,
                            'room_id' => $masterRoomId, // MasterRoom ID, not survey_detail_id
                            'room_name' => $roomName, // Use room_name from survey detail, not from master room
                            'aroma_product_id' => $canonicalAromaProductId,
                            'aroma_variant' => $roomData['aroma_variant'] ?? null,
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id()
                        ]);
                        
                    } else {
                        \Log::error("Cannot create QuotationRoom: MasterRoom not found for room_data: " . json_encode($roomData));
                    }
                }
            } else {
                \Log::warning('No room_selections_data found in request');
            }

            $finalizeDecision = null;
            if ($action === 'finalize') {
                try {
                    $quotation->ensureServiceFrequencyPeriodCompatible();
                    $finalizeDecision = $this->applyBottomPriceFinalStatus($quotation);
                } catch (ValidationException $e) {
                    $quotation->update([
                        'status' => 'draft',
                        'updated_by' => auth()->id(),
                    ]);

                    throw $e;
                }
            }
            
            // Determine status and message based on action
            $status = $finalizeDecision['status'] ?? 'draft';
            $message = $finalizeDecision['message'] ?? 'Quotation saved as draft';
            
            // Log the quotation creation
            
                // Check if request is AJAX
                if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'message' => $message,
                        'status' => $status,
                        'action' => $action,
                        'bottom_price_validation' => $finalizeDecision['bottom_price_validation'] ?? null,
                        'data' => $request->all(),
                        'quotation_id' => $quotation->id,
                        'redirect_url' => route('marketing.quotations.show', $quotation->id)
                    ]);
                } else {
                    // Redirect for non-AJAX requests
                    return redirect()->route('marketing.quotations.show', $quotation->id)
                        ->with('success', $message);
                }

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Quotation creation error: ' . $e->getMessage());
            \Log::error('Stack trace: ' . $e->getTraceAsString());
            
            return response()->json([
                'success' => false,
                'message' => 'Error creating quotation: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update quotation data
     */
    public function update(Request $request, $id)
    {
        try {
            // Debug: Log all request data
            
            $quotation = Quotation::findOrFail($id);

            // Validate the request
            $surveyTagsRule = $this->surveyTagsValidationRule($request);
            $validator = Validator::make($request->all(), [
                'marketing_id' => 'required|exists:users,id',
                'branch_id' => 'nullable|exists:branches,id',
                'quotation_date' => 'required|date',
                'quotation_type' => 'required|in:new,renewal',
                'survey_tags' => $surveyTagsRule,
                'survey_tags.*' => 'exists:surveys,id',
                'rental_period' => 'required|numeric|min:1',
                'rental_unit' => 'required|in:hari,bulan',
                'payment_method' => 'required|in:Before Service,After Service',
                'term_of_payment' => 'required|string',
                'price_basis' => 'required|in:room,rental',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            if ($surveyCustomerError = $this->selectedSurveyCustomerValidationError($request->get('survey_tags', []), 'survey_tags')) {
                return response()->json($surveyCustomerError, 422);
            }

            // Tim 8 Des 2026 (LPG-SQ/26-12/0001 revisi 1): SQ yang sedang diedit (dan revisinya)
            // bukan "SQ renewal lain"; tanpa pengecualian ini edit SQ renewal selalu ditolak.
            $this->ensureRenewalSourceCanProceed(
                $request->get('quotation_type'),
                $request->get('existing_contract_id'),
                $quotation->id
            );
            $this->ensureRenewalSourceMatchesSelection($request);
            $this->ensureAdditionalRenewalSourcesCanProceed($request);

            // Get action parameter
            $action = $request->get('action', 'draft');
            $quotationDate = \Carbon\Carbon::parse($request->get('quotation_date'))->toDateString();
            $topMonths = $this->resolveTopMonthsFromRequest($request);

            DB::beginTransaction();

            try {
                // Get survey data for the first survey (for customer info)
                $firstSurveyId = $request->get('survey_tags')[0] ?? null;
                $survey = null;
                $prospectId = null;
                $renewalCustomerId = null;
                $renewalCompanyName = null;
                
                if ($firstSurveyId) {
                    $survey = Survey::with(['customer'])->find($firstSurveyId);
                    
                    // Logic to find/create prospect (same as store)
                    if ($survey && $survey->prospect_id) {
                        $prospectId = $survey->prospect_id;
                    } else {
                        if ($survey && $survey->customer_id) {
                            $existingProspect = \App\Models\Prospect::where('customer_id', $survey->customer_id)->first();
                            if ($existingProspect) {
                                $prospectId = $existingProspect->id;
                            } else {
                                $customer = $survey->customer;
                                if ($customer) {
                                    $prospect = \App\Models\Prospect::create([
                                        'company_name' => $customer->name,
                                        'contact_person' => $customer->name,
                                        'contact_email' => $customer->email,
                                        'contact_phone' => $customer->phone,
                                        'company_address' => $customer->address,
                                        'customer_id' => $customer->id,
                                        'status' => 'qualified',
                                        'assigned_to' => $survey->marketing_id
                                    ]);
                                    $prospectId = $prospect->id;
                                }
                            }
                        }
                    }
                } elseif ($request->get('quotation_type') === 'renewal') {
                    [$renewalCustomerId, $prospectId, $renewalCompanyName] = $this->resolveRenewalCustomerContext(
                        Contract::findRenewalSource($request->get('existing_contract_id'))?->load('customer'),
                        $request->get('marketing_id')
                    );
                }
                
                // Update Quotation
                $quotation->update([
                    'prospect_id' => $prospectId,
                    'customer_id' => $survey ? $survey->customer_id : $renewalCustomerId,
                    'survey_id' => $firstSurveyId, // Primary survey
                    'quotation_date' => $quotationDate,
                    'valid_until' => \Carbon\Carbon::parse($quotationDate)->addDays(30)->toDateString(),
                    'company_name' => $survey && $survey->customer ? $survey->customer->name : ($survey && $survey->prospect ? $survey->prospect->company_name : ($renewalCompanyName ?? 'Unknown Company')),
                    'pic_name' => $request->get('pic_quotation') ?? 'Unknown PIC',
                    ...$this->picContactForSave($request, $survey ? $survey->customer_id : $renewalCustomerId, $quotation),
                    'billing_methods' => $request->get('payment_method'),
                    'payment_method' => $request->get('payment_method'),
                    'status' => 'draft',
                    'rental_period' => $request->get('rental_period'),
                    'rental_unit' => $request->get('rental_unit'),
                    'terms_of_payment' => $request->get('term_of_payment'),
                    'top_months' => $topMonths,
                    'marketing_id' => $request->get('marketing_id'),
                    'internal_notes' => $request->get('remark_internal'),
                    'additional_notes' => $request->get('remark_external'),
                    'quotation_type' => $request->get('quotation_type'),
                    'existing_contract_id' => $request->get('existing_contract_id'),
                    'branch_id' => $request->get('branch_id'),
                    'price_basis' => $request->get('price_basis'),
                    'total_amount' => $this->parseNumericValue($request->get('sub_total', '0')),
                    'tax_amount' => $this->calculateTaxAmount($request->get('sub_total', '0'), $request->get('tax_id')),
                    'grand_total' => $this->parseNumericValue($request->get('total_penawaran', '0')),
                    'updated_by' => auth()->id()
                ]);

                // Klien 6 Des 2026 (#25): semua kontrak sumber SQ renewal (utama + gabungan).
                $quotation->syncRenewalSources($this->additionalRenewalSourceIds($request), auth()->id());

                // Sync Surveys
                $surveyIds = $request->get('survey_tags', []);
                $syncData = [];
                foreach ($surveyIds as $index => $sId) {
                    $syncData[$sId] = [
                        'added_at' => now(),
                        'added_by' => auth()->id(),
                        'sort_order' => $index + 1
                    ];
                }
                $quotation->surveys()->sync($syncData);

                // Recreate Details
                // First delete existing
                $quotation->quotationDetails()->delete();

                $rentalItems = $this->rentalItemsWithSelectedRooms($request);
                foreach ($rentalItems as $uniqueId => $item) {
                     [$surveyId, $surveyDetailId] = $this->resolveQuotationDetailSurveyAndRoom(
                         $item,
                         $request->get('survey_tags', [])
                     );
                     $surveyForDetail = $surveyId ? Survey::with('surveyDetails')->find($surveyId) : null;
                     $roomName = $this->sanitizeRenewalRoomName($item['room_name'] ?? 'Unknown Room');
                     $specifications = $item['specifications'] ?? '';
                     $contractRoom = $this->resolveContractRoomFromItem($item, $this->renewalSourceIdsFromRequest($request));
                     $roomId = $surveyDetailId;

                     // Resolve Room Name & Specs
                     if ($surveyForDetail && $roomId) {
                         $roomDetail = $surveyForDetail->surveyDetails()->where('id', $roomId)->first();
                         if ($roomDetail) {
                             $roomName = $roomDetail->room_name;
                             $specifications = $roomDetail->specifications ?? $specifications;
                         }
                     }

                     if ((!$surveyForDetail || !$roomId) && $contractRoom?->room) {
                         $roomName = $contractRoom->room->room_name;
                         $specifications = $specifications ?: $this->masterRoomSpecifications($contractRoom->room);
                     }

                     // Decode JSON specs if needed
                     $specifications = $this->normalizeSpecifications($specifications);


                     // Enforce Corporate Price Validation
                     if ($surveyForDetail && $surveyForDetail->customer_id && !empty($item['product_id'])) {
                        $corporatePrice = \App\Models\MasterCorporate::where('customer_id', $surveyForDetail->customer_id)
                            ->where('master_rental_id', $item['product_id'])
                            ->where('status', \App\Models\MasterCorporate::STATUS_APPROVED)
                            ->latest()
                            ->first();

                        if ($corporatePrice) {
                            $item['price'] = $corporatePrice->price;
                        }
                     }

                     [$quantity, $qtyFree] = $this->normalizeRentalItemQuantities($item);
                     $unitPrice = $quantity > 0 ? ($item['price'] ?? 0) : 0;

                     $quotation->quotationDetails()->create([
                        'master_rental_id' => $item['product_id'] ?? null,
                        'rental_alias' => $item['rental_alias'] ?? null,
                        'old_contract_number' => $this->sourceContractNumber($request, $item, $contractRoom),
                        'remark' => $item['remark'] ?? null,
                        'room_name' => $roomName,
                        'survey_id' => $surveyId, // NEW COLUMN - Important for Sync!
                        'room_id' => $roomId,     // NEW COLUMN - Important for Sync!
                        'quantity' => $quantity,
                        'qty_free' => $qtyFree,
                        'unit_price' => $unitPrice,
                        'total_price' => $quantity * $unitPrice,
                        'specifications' => $specifications,
                        'created_by' => $quotation->created_by, // Preserve creator logic? Or auth?
                        'updated_by' => auth()->id()
                     ]);
                }

                // Recreate Rooms (Complex logic for MasterRoom creation kept)
                $quotation->quotationRooms()->delete();

                if ($request->has('room_selections_data')) {
                    foreach ($request->room_selections_data as $roomData) {
                        [$masterRoomId, $roomName] = $this->resolveQuotationRoomSelection($roomData);

                        if ($masterRoomId) {
                            $canonicalAromaProductId = $this->resolveCanonicalAromaProductId($roomData['aroma_product_id'] ?? null);
                            QuotationRoom::create([
                                'quotation_id' => $quotation->id,
                                'room_id' => $masterRoomId,
                                'room_name' => $roomName,
                                'aroma_product_id' => $canonicalAromaProductId,
                                'aroma_variant' => $roomData['aroma_variant'] ?? null,
                                'created_by' => auth()->id(),
                                'updated_by' => auth()->id()
                            ]);
                        }
                    }
                }

                $finalizeDecision = null;
                if ($action === 'finalize') {
                    $quotation->ensureServiceFrequencyPeriodCompatible();
                    $finalizeDecision = $this->applyBottomPriceFinalStatus($quotation);
                }

                DB::commit();

                // Response
                $status = $finalizeDecision['status'] ?? 'draft';
                $message = $finalizeDecision['message'] ?? 'Quotation draft updated';

                if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'message' => $message,
                        'status' => $status,
                        'bottom_price_validation' => $finalizeDecision['bottom_price_validation'] ?? null,
                        'redirect_url' => route('marketing.quotations.show', $quotation->id)
                    ]);
                } else {
                    return redirect()->route('marketing.quotations.show', $quotation->id)->with('success', $message);
                }

            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException $e) {
             return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Quotation update error: ' . $e->getMessage());
             return response()->json([
                'success' => false,
                'message' => 'Error updating quotation: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Generate quotation number (DEPRECATED - Use DocumentNumberService instead)
     * @deprecated Use DocumentNumberService::generate('quotation', ...) instead
     */
    private function generateQuotationNumber()
    {
        // MOM10: This method is deprecated, but kept for backward compatibility
        // New code should use DocumentNumberService
        $documentNumberService = new \App\Services\DocumentNumberService();
        return $documentNumberService->generate('quotation');
    }
    
    /**
     * Calculate tax amount
     */
    private function calculateTaxAmount($subTotal, $taxId)
    {
        if (!$taxId) {
            return 0;
        }
        
        $taxSetting = TaxSetting::find($taxId);
        if (!$taxSetting) {
            return 0;
        }
        
        $subTotalNumeric = $this->parseNumericValue($subTotal);
        return ($subTotalNumeric * $taxSetting->tax_rate) / 100;
    }
    
    /**
     * Parse numeric value from Indonesian format
     */
    private function parseNumericValue($value)
    {
        if (empty($value)) {
            return 0;
        }
        
        // Remove all non-numeric characters except decimal point
        $cleaned = preg_replace('/[^0-9.,]/', '', $value);
        
        // Handle Indonesian number format (1.000.000,50)
        if (strpos($cleaned, ',') !== false && strpos($cleaned, '.') !== false) {
            // Has both comma and dot - comma is decimal separator
            $cleaned = str_replace('.', '', $cleaned);
            $cleaned = str_replace(',', '.', $cleaned);
        } elseif (strpos($cleaned, ',') !== false) {
            // Only comma - could be decimal separator or thousand separator
            if (substr_count($cleaned, ',') === 1 && strlen($cleaned) - strpos($cleaned, ',') <= 3) {
                // Likely decimal separator
                $cleaned = str_replace(',', '.', $cleaned);
            } else {
                // Likely thousand separator
                $cleaned = str_replace(',', '', $cleaned);
            }
        } else {
            // Only dots - remove them (thousand separators)
            $cleaned = str_replace('.', '', $cleaned);
        }
        
        return (float) $cleaned;
    }

    private function normalizeRentalItemQuantities(array $item): array
    {
        $quantity = max(0, (float) ($item['quantity'] ?? 0));
        $qtyFree = max(0, (float) ($item['qty_free'] ?? 0));

        if ($quantity <= 0 && $qtyFree <= 0) {
            $quantity = 1;
        }

        return [$quantity, $qtyFree];
    }

    private function ensureRenewalSourceCanProceed(?string $quotationType, ?int $existingContractId, ?int $exceptQuotationId = null): void
    {
        if ($quotationType !== 'renewal') {
            return;
        }

        if (!$existingContractId) {
            throw ValidationException::withMessages([
                'existing_contract_id' => 'Contract lama wajib dipilih untuk quotation renewal.',
            ]);
        }

        $contract = Contract::findRenewalSource($existingContractId);
        if (!$contract) {
            throw ValidationException::withMessages([
                'existing_contract_id' => 'Contract lama tidak ditemukan.',
            ]);
        }

        // Quotation renewal may be prepared while operational jobs are still active,
        // but a source contract cannot have more than one live renewal quotation.
        $blockReason = $contract->getRenewalAlreadyInProgressBlockReason(null, $exceptQuotationId);
        if ($blockReason) {
            throw ValidationException::withMessages([
                'existing_contract_id' => $blockReason,
            ]);
        }

        // Klien 6 Des 2026 (#26a): SQ Renewal baru tidak boleh dibuat selama Change Rental
        // kontrak ini masih berjalan. Hanya saat membuat (tanpa SQ pengecualian).
        if ($exceptQuotationId === null
            && ($changeRentalReason = $contract->getChangeRentalInProgressBlockReason())) {
            throw ValidationException::withMessages([
                'existing_contract_id' => $changeRentalReason,
            ]);
        }
    }

    /**
     * Klien 6 Des 2026 (#25): kontrak lama TAMBAHAN yang digabung ke SQ renewal ini
     * (selain existing_contract_id).
     *
     * @return int[]
     */
    private function additionalRenewalSourceIds(Request $request): array
    {
        if ($request->get('quotation_type') !== 'renewal' || !$request->filled('existing_contract_id')) {
            return [];
        }

        $primaryId = (int) $request->get('existing_contract_id');

        return collect((array) $request->input('additional_renewal_contract_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== $primaryId)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Semua kontrak sumber renewal di request: utama dulu, lalu gabungan.
     *
     * @return int[]
     */
    private function renewalSourceIdsFromRequest(Request $request): array
    {
        if (!$request->filled('existing_contract_id')) {
            return [];
        }

        return array_values(array_unique(array_merge(
            [(int) $request->get('existing_contract_id')],
            $this->additionalRenewalSourceIds($request)
        )));
    }

    /**
     * Nomor kontrak lama per baris rental (Pak Hengky 23 Des 2026, JKT-SQ/26-12/0120): SQ gabungan
     * punya beberapa kontrak sumber, jadi existing_contract_id saja tidak cukup.
     */
    private function sourceContractNumber(Request $request, array $item, ?\App\Models\ContractRoom $contractRoom): ?string
    {
        $numbers = DB::table('contracts')
            ->whereIn('id', $this->renewalSourceIdsFromRequest($request))
            ->pluck('contract_number', 'id');
        $sent = trim((string) ($item['source_contract_number'] ?? ''));

        return $numbers->contains($sent) ? $sent : $numbers->get($contractRoom?->contract_id);
    }

    /**
     * Setiap kontrak gabungan menjalani pemeriksaan yang sama dengan kontrak utama
     * (ensureRenewalSourceCanProceed) dan harus milik customer yang sama.
     */
    private function ensureAdditionalRenewalSourcesCanProceed(Request $request): void
    {
        $additionalIds = $this->additionalRenewalSourceIds($request);
        if (empty($additionalIds)) {
            return;
        }

        $exceptQuotationId = $request->route('id') ? (int) $request->route('id') : null;
        $primary = Contract::findRenewalSource($request->get('existing_contract_id'));

        foreach ($additionalIds as $additionalId) {
            $this->ensureRenewalSourceCanProceed('renewal', $additionalId, $exceptQuotationId);

            $additional = Contract::findRenewalSource($additionalId);
            if ($primary && $additional && (int) $additional->customer_id !== (int) $primary->customer_id) {
                throw ValidationException::withMessages([
                    'additional_renewal_contract_ids' => "Contract {$additional->contract_number} milik customer lain. Kontrak yang digabung dalam satu SQ Renewal harus milik customer yang sama.",
                ]);
            }
        }
    }

    private function ensureRenewalSourceMatchesSelection(Request $request): void
    {
        if ($request->get('quotation_type') !== 'renewal' || !$request->filled('existing_contract_id')) {
            return;
        }

        $contract = Contract::findRenewalSource($request->get('existing_contract_id'));
        if (!$contract) {
            return;
        }

        // Pak Hengky 13 Des 2026: di SQ Renewal yang tidak boleh berubah hanya Customer.
        // Cabang boleh beda dari kontrak lama (Pak Hengky 28 Des 2026, ADS-AG/25-12/0039 Jakarta -> Palembang).
        $surveyIds = collect((array) $request->get('survey_tags', []))->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id);
        if ($contract->customer_id && $surveyIds->isNotEmpty()
            && \App\Models\Survey::whereIn('id', $surveyIds)->whereNotNull('customer_id')
                ->where('customer_id', '!=', $contract->customer_id)->exists()) {
            throw ValidationException::withMessages([
                'survey_tags' => 'Survey SQ Renewal harus milik customer contract lama.',
            ]);
        }
    }

    private function surveyTagsValidationRule(Request $request): string
    {
        if ($this->allowsRenewalWithoutSurvey($request)) {
            return 'nullable|array';
        }

        return 'required|array|min:1';
    }

    private function allowsRenewalWithoutSurvey(Request $request): bool
    {
        if ($request->get('quotation_type') !== 'renewal' || !$request->filled('existing_contract_id')) {
            return false;
        }

        return count($request->get('room_selections_data', [])) > 0
            || count($request->get('rental_items', [])) > 0;
    }

    private function resolveRenewalCustomerContext(?Contract $contract, $marketingId): array
    {
        if (!$contract || !$contract->customer) {
            return [null, null, null];
        }

        $customer = $contract->customer;
        $prospect = \App\Models\Prospect::where('customer_id', $customer->id)->first();

        if (!$prospect) {
            $prospect = \App\Models\Prospect::create([
                'company_name' => $customer->name,
                'contact_person' => $customer->name,
                'contact_email' => $customer->email,
                'contact_phone' => $customer->phone,
                'company_address' => $customer->address,
                'customer_id' => $customer->id,
                'status' => 'qualified',
                'assigned_to' => $marketingId,
            ]);
        }

        return [$customer->id, $prospect->id, $customer->name];
    }

    /**
     * DR 29 Des 2026 (MKS-SQ/26-12/0027 rev 1): ruangan yang tidak ada di survey terpilih dikirim layar
     * sebagai "custom_..." bernama "LOBBY GATE 1 - Custom Room". Rental lalu tersimpan dengan room_id 0,
     * sehingga lepas dari ruangannya di Job Advice dan kontrak. Ruangan aslinya ada di room_selections_data.
     */
    private function rentalItemsWithSelectedRooms(Request $request): array
    {
        $selections = collect($request->get('room_selections_data', []))
            ->filter(fn ($room) => str_starts_with((string) ($room['room_id'] ?? ''), 'custom_'))
            ->keyBy('room_id');

        return collect($request->get('rental_items', []))
            ->map(function (array $item) use ($selections) {
                $selection = $selections->get((string) ($item['room_id'] ?? ''));
                if (! $selection) {
                    return $item;
                }

                $surveyDetailId = ! empty($selection['master_room_id'])
                    ? \App\Models\SurveyDetail::where('survey_id', $item['survey_id'] ?? null)
                        ->where('room_id', $selection['master_room_id'])
                        ->value('id')
                    : null;

                return array_merge($item, [
                    'room_id' => $surveyDetailId,
                    'room_name' => $selection['room_name'] ?: ($item['room_name'] ?? null),
                ]);
            })
            ->all();
    }

    private function resolveQuotationDetailSurveyAndRoom(array $item, array $surveyIds = []): array
    {
        $surveyId = isset($item['survey_id']) && $item['survey_id'] !== 'custom' && $item['survey_id'] !== 'null'
            ? (int) $item['survey_id']
            : null;
        $roomId = isset($item['room_id']) && $item['room_id'] !== 'custom' && $item['room_id'] !== 'null'
            ? (int) $item['room_id']
            : null;

        if ($surveyId && $roomId) {
            $exists = \App\Models\SurveyDetail::where('id', $roomId)
                ->where('survey_id', $surveyId)
                ->exists();

            if ($exists) {
                return [$surveyId, $roomId];
            }
        }

        $roomName = trim((string) ($item['room_name'] ?? ''));
        $candidateSurveyIds = collect([$surveyId])
            ->merge($surveyIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($roomName !== '' && $candidateSurveyIds->isNotEmpty()) {
            $surveyDetail = \App\Models\SurveyDetail::whereIn('survey_id', $candidateSurveyIds)
                ->whereRaw('LOWER(TRIM(room_name)) = ?', [mb_strtolower($roomName)])
                ->orderByRaw($surveyId ? 'CASE WHEN survey_id = ? THEN 0 ELSE 1 END' : 'survey_id ASC', $surveyId ? [$surveyId] : [])
                ->first();

            if ($surveyDetail) {
                return [(int) $surveyDetail->survey_id, (int) $surveyDetail->id];
            }
        }

        return [$surveyId, $roomId];
    }
    

    
    /**
     * Approve quotation (Manager/Admin only)
     */
    public function approveQuotation(Request $request, $id)
    {
        try {
            $quotation = Quotation::findOrFail($id);
            
            // Approval authority is tiered by how far below bottom price the quotation sits
            $user = auth()->user();
            $authorizer = app(QuotationApprovalAuthorizer::class);
            $evaluation = $authorizer->evaluate($quotation);

            if (!$authorizer->canApprove($user, $quotation, $evaluation)) {
                return response()->json([
                    'success' => false,
                    'message' => $this->insufficientApprovalMessage($evaluation)
                ], 403);
            }

            // Check if quotation is in waiting for approval status
            if ($quotation->status !== 'waiting_for_approval') {
                return response()->json([
                    'success' => false,
                    'message' => 'Quotation is not in waiting for approval status'
                ], 400);
            }
            
            // Validate quotation has details before approval
            $detailsCount = QuotationDetail::where('quotation_id', $quotation->id)->count();
            if ($detailsCount === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot approve quotation without any quotation details. Please add rental items first.'
                ], 400);
            }

            $this->ensureRenewalSourceCanProceed(
                $quotation->quotation_type,
                $quotation->existing_contract_id,
                $quotation->id
            );

            // Klien 6 Des 2026 (#25): kontrak gabungan diperiksa sama seperti kontrak utama.
            if ($quotation->quotation_type === 'renewal') {
                foreach ($quotation->additionalRenewalSourceContractIds() as $additionalContractId) {
                    $this->ensureRenewalSourceCanProceed('renewal', $additionalContractId, $quotation->id);
                }
            }

            $quotation->ensureServiceFrequencyPeriodCompatible();
            
            // Update quotation status
            $quotation->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'date_approved' => now(),
                'updated_by' => $user->id
            ]);

            app(QuotationApprovalRecorder::class)->markApproved($quotation, $user->id);


            return response()->json([
                'success' => true,
                'message' => 'Quotation has been approved successfully'
            ]);
            
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Quotation approval error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error approving quotation: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Reject quotation (Manager/Admin only)
     */
    public function rejectQuotation(Request $request, $id)
    {
        try {
            $quotation = Quotation::findOrFail($id);
            
            // Rejecting takes the same authority as approving
            $user = auth()->user();
            $authorizer = app(QuotationApprovalAuthorizer::class);
            $evaluation = $authorizer->evaluate($quotation);

            if (!$authorizer->canApprove($user, $quotation, $evaluation)) {
                return response()->json([
                    'success' => false,
                    'message' => $this->insufficientApprovalMessage($evaluation, 'menolak')
                ], 403);
            }

            // Check if quotation is in waiting for approval status
            if ($quotation->status !== 'waiting_for_approval') {
                return response()->json([
                    'success' => false,
                    'message' => 'Quotation is not in waiting for approval status'
                ], 400);
            }
            
            $rejectionReason = $request->get('rejection_reason', 'No reason provided');
            
            // Update quotation status
            $quotation->update([
                'status' => 'rejected',
                'approved_by' => $user->id,
                'date_approved' => now(),
                'updated_by' => $user->id,
                'rejection_reason' => $rejectionReason
            ]);

            app(QuotationApprovalRecorder::class)->markRejected($quotation, $user->id, $rejectionReason);

            return response()->json([
                'success' => true,
                'message' => 'Quotation has been rejected'
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Quotation rejection error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error rejecting quotation: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show the quotation wizard form for editing.
     */
    public function edit($id)
    {
        $quotation = Quotation::with([
            'prospect',
            'survey',
            'marketing',
            'quotationDetails.masterRental',
            'quotationRooms',
            'surveys',
        ])->findOrFail($id);

        extract($this->getQuotationWizardViewData());

        if (!$quotation->relationLoaded('quotationDetails')) {
            $quotation->load('quotationDetails.masterRental');
        }

        // Role "PIC Info": data quotation di-embed sebagai JSON di halaman wizard; jangan ikutkan
        // email/telepon PIC (dan fallback prospect/survey) untuk user tanpa izin.
        if (! \App\Models\User::currentCanSeePicInfo()) {
            $quotation->makeHidden(['pic_email', 'pic_phone']);
            $quotation->prospect?->makeHidden(['contact_email', 'contact_phone']);
            $quotation->survey?->makeHidden(['email', 'phone_1', 'phone_2']);
            $quotation->surveys?->each->makeHidden(['email', 'phone_1', 'phone_2']);
        }

        return view('marketing.quotations.wizard.create', compact(
            'quotation',
            'termOfPaymentOptions', 'marketingUsers',
            'roomTypes', 'floors', 'intensities', 'installationTypes', 'rentalAliases', 'picPositions'
        ));
    }



    /**
     * Show the quotation wizard form
     */
    public function create()
    {
        extract($this->getQuotationWizardViewData());

        return view('marketing.quotations.wizard.create', compact(
            'termOfPaymentOptions', 'marketingUsers',
            'roomTypes', 'floors', 'intensities', 'installationTypes', 'rentalAliases', 'picPositions'
        ));
    }



    /**
     * Save quotation wizard
     */
    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'marketing_id' => 'required|exists:users,id',
            'quotation_type' => 'required|in:New,Renewal',
            'rental_period' => 'required|integer|min:1',
            'rental_unit' => 'required|in:Hari,Bulan',
            'payment_method' => 'required|in:Before Service,After Service',
            'term_of_payment' => 'required|string',
            'survey_ids' => 'required|array|min:1',
            'survey_ids.*' => 'exists:surveys,id',
            'room_selections' => 'required|array',
            'rental_items' => 'required|array',
            'internal_remark' => 'nullable|string',
            'external_remark' => 'nullable|string',
            'tax_setting_id' => 'required|exists:tax_settings,id',
            'pic_quotation' => 'required|string|max:255',
            'price_basis' => 'required|in:room,rental',
            'quotation_id' => 'nullable|exists:quotations,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        if (!$this->userCanAccessMarketingId($request->get('marketing_id'))) {
            return response()->json([
                'success' => false,
                'message' => 'Marketing user is outside your accessible data scope.'
            ], 403);
        }

        $surveyIds = collect($request->get('survey_ids', []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $accessibleSurveyCount = $this->accessibleApprovedSurveyQuery()
            ->whereIn('id', $surveyIds->all())
            ->count();

        if ($accessibleSurveyCount !== $surveyIds->count()) {
            return response()->json([
                'success' => false,
                'message' => 'One or more selected surveys are outside your accessible data scope.'
            ], 403);
        }

        if ($surveyCustomerError = $this->selectedSurveyCustomerValidationError($surveyIds, 'survey_ids')) {
            return response()->json($surveyCustomerError, 422);
        }

        try {
            DB::beginTransaction();

            $firstSurveyId = $request->survey_ids[0] ?? null;
            $prospectId = null;
            $customerId = null;

            // Ensure Prospect/Customer exists based on Survey
            if ($firstSurveyId) {
                $survey = Survey::with(['prospect', 'customer'])->find($firstSurveyId);
                
                if ($survey && $survey->prospect_id) {
                    $prospectId = $survey->prospect_id;
                    $customerId = $survey->customer_id;
                } else if ($survey && $survey->customer_id) {
                    $existingProspect = \App\Models\Prospect::where('customer_id', $survey->customer_id)->first();
                    if ($existingProspect) {
                        $prospectId = $existingProspect->id;
                    } else {
                        // Create new prospect
                        $customer = $survey->customer;
                        if ($customer) {
                            $prospect = \App\Models\Prospect::create([
                                'company_name' => $customer->name,
                                'contact_person' => $customer->name,
                                'contact_email' => $customer->email,
                                'contact_phone' => $customer->phone,
                                'company_address' => $customer->address,
                                'customer_id' => $customer->id,
                                'status' => 'qualified',
                                'assigned_to' => $survey->marketing_id
                            ]);
                            $prospectId = $prospect->id;
                            $survey->update(['prospect_id' => $prospectId]);
                        }
                    }
                    $customerId = $survey->customer_id;
                }

                if (!$prospectId) {
                    throw new \Exception('Unable to process quotation: Survey must be associated with a valid prospect.');
                }
            }

            // CREATE or UPDATE Quotation
            if ($request->filled('quotation_id')) {
                // Update existing quotation
                $quotation = Quotation::findOrFail($request->quotation_id);
                $quotation->update([
                    'prospect_id' => $prospectId ?? $quotation->prospect_id,
                    'customer_id' => $customerId ?? $quotation->customer_id,
                    'survey_id' => $firstSurveyId,
                    'marketing_id' => $request->marketing_id,
                    'quotation_type' => $request->quotation_type,
                    'rental_period' => $request->rental_period,
                    'rental_unit' => $request->rental_unit,
                    'payment_method' => $request->payment_method,
                    'term_of_payment' => $request->term_of_payment,
                    'internal_remark' => $request->internal_remark,
                    'external_remark' => $request->external_remark,
                    'tax_setting_id' => $request->tax_setting_id,
                    'pic_name' => $request->pic_quotation,
                    ...$this->picContactForSave($request, $customerId ?? $quotation->customer_id, $quotation),
                    'price_basis' => $request->price_basis,
                    'updated_by' => Auth::id()
                ]);

                // Delete existing details (will be re-created below)
                $quotation->quotationDetails()->delete();
            } else {
                // Create new quotation
                $documentNumberService = new \App\Services\DocumentNumberService();
                $quotationNumber = $documentNumberService->generate(
                    'quotation', null, null, null, null, $firstSurveyId, null
                );
    
                $quotation = Quotation::create([
                    'quotation_number' => $quotationNumber,
                    'prospect_id' => $prospectId,
                    'customer_id' => $customerId,
                    'survey_id' => $firstSurveyId,
                    'marketing_id' => $request->marketing_id,
                    'quotation_type' => $request->quotation_type,
                    'rental_period' => $request->rental_period,
                    'rental_unit' => $request->rental_unit,
                    'payment_method' => $request->payment_method,
                    'term_of_payment' => $request->term_of_payment,
                    'internal_remark' => $request->internal_remark,
                    'external_remark' => $request->external_remark,
                    'tax_setting_id' => $request->tax_setting_id,
                    'pic_name' => $request->pic_quotation,
                    ...$this->picContactForSave($request, $customerId),
                    'price_basis' => $request->price_basis,
                    'status' => 'draft',
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id()
                ]);
            }

            // Create quotation details from rental items
            // Assuming rental_items is an array of objects directly from frontend (Object.keys iteration)
            if ($request->has('rental_items')) {
                foreach ($request->rental_items as $item) {
                    $contractRoom = $this->resolveContractRoomFromItem($item, $this->renewalSourceIdsFromRequest($request));
                    $fallbackRoomName = !empty($item['room_id']) ? 'Room ' . $item['room_id'] : 'General';
                    $roomName = $this->sanitizeRenewalRoomName($item['room_name'] ?? $fallbackRoomName);
                    $specifications = $this->normalizeSpecifications($item['specifications'] ?? '');

                    if ($contractRoom?->room) {
                        $roomName = $contractRoom->room->room_name;
                        $specifications = $specifications ?: $this->masterRoomSpecifications($contractRoom->room);
                    }

                    [$quantity, $qtyFree] = $this->normalizeRentalItemQuantities($item);
                    $unitPrice = $quantity > 0 ? ($item['price'] ?? 0) : 0;

                     QuotationDetail::create([
                        'quotation_id' => $quotation->id,
                        'survey_id' => $item['survey_id'],
                        'room_id' => isset($item['room_id']) && $item['room_id'] !== 'null' ? $item['room_id'] : null,
                        'master_rental_id' => $item['product_id'],
                        'rental_alias' => $item['rental_alias'] ?? null,
                        'old_contract_number' => $this->sourceContractNumber($request, $item, $contractRoom),
                        'remark' => $item['remark'] ?? null,
                        'room_name' => $roomName,
                        'quantity' => $quantity,
                        'qty_free' => $qtyFree,
                        'unit_price' => $unitPrice,
                        'total_price' => $unitPrice * $quantity,
                        'specifications' => $specifications,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id()
                    ]);
                }
            }

            // Save room selections with aroma data
            if ($request->has('room_selections_data')) {
                
                foreach ($request->room_selections_data as $roomData) {
                    [$masterRoomId, $roomName] = $this->resolveQuotationRoomSelection($roomData);
                    
                    // Only create QuotationRoom if we have a valid MasterRoom ID
                    if ($masterRoomId) {
                        $canonicalAromaProductId = $this->resolveCanonicalAromaProductId($roomData['aroma_product_id'] ?? null);
                        QuotationRoom::create([
                            'quotation_id' => $quotation->id,
                            'room_id' => $masterRoomId, // MasterRoom ID, not survey_detail_id
                            'room_name' => $roomName, // Use room_name from survey detail, not from master room
                            'aroma_product_id' => $canonicalAromaProductId,
                            'aroma_variant' => $roomData['aroma_variant'] ?? null,
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id()
                        ]);
                        
                    } else {
                        \Log::error("Cannot create QuotationRoom: MasterRoom not found for room_data: " . json_encode($roomData));
                    }
                }
            } else {
                \Log::warning('No room_selections_data found in request');
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Quotation created successfully',
                'quotation_id' => $quotation->id
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Failed to create quotation: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get surveys by marketing
     */
    public function getSurveysByCustomer(Request $request)
    {
        $marketingId = $request->get('marketing_id');
        $customerId = $request->get('customer_id');
        $user = auth()->user();

        if (!$customerId && $marketingId && !$this->userCanAccessMarketingId($marketingId, $user)) {
            return response()->json([]);
        }

        // Only the columns the survey dropdown actually renders — loading full survey
        // models (plus surveyDetails) blew past the PHP memory limit once the approved
        // survey count grew into the thousands.
        $query = $this->accessibleApprovedSurveyQuery($user)
            ->select(['id', 'survey_number', 'customer_id', 'building_id', 'created_at'])
            ->with([
                'customer:id,name,company_type',
                'building:id,name,nama_gedung',
            ]);

        if ($customerId) {
            $query->where('customer_id', $customerId);
        } elseif ($marketingId && (int) $marketingId !== (int) $user->id) {
            $query->where('marketing_id', $marketingId);
        }

        $surveys = $query->latest('created_at')
            ->get()
            ->unique(fn (Survey $survey) => $this->surveySelectionDuplicateKey($survey))
            ->values();

        return response()->json($surveys);
    }

    /**
     * UAT 18 Nov: pencarian survey untuk select2 AJAX di Step 2.
     *
     * getSurveysByCustomer() mengirim SEMUA survey approved (bisa ~14,6rb) lalu
     * dirender jadi <option> di browser - Step 2 jadi sangat lambat. Endpoint ini
     * memakai filter yang sama (akses, marketing, customer renewal, status approved,
     * dedup nomor survey) tapi hanya mengirim satu halaman hasil per pencarian.
     *
     * Parameter:
     * - term, page, limit (maks 50)    : pencarian + paginasi select2
     * - marketing_id, customer_id       : sama persis dengan getSurveysByCustomer
     * - selected_customer_id            : customer survey yang sudah dipilih;
     *                                     1 quotation = 1 customer, jadi hanya
     *                                     survey customer itu yang ditawarkan
     *                                     (dulu option customer lain dihapus dari
     *                                     DOM berdasarkan NAMA customer - salah)
     * - ids[]                           : muat survey terpilih berdasarkan id
     *                                     (edit, renewal, kembali dari step lain)
     */
    public function searchSurveys(Request $request)
    {
        $user = auth()->user();
        $marketingId = $request->get('marketing_id');
        $customerId = $request->get('customer_id');
        $selectedCustomerId = $request->get('selected_customer_id');
        $term = trim((string) $request->get('term', ''));
        $page = max((int) $request->get('page', 1), 1);
        $limit = min(max((int) $request->get('limit', 30), 1), 50);
        $emptyResponse = ['results' => [], 'pagination' => ['more' => false]];

        $ids = collect((array) $request->input('ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $baseQuery = function () use ($user, $customerId, $marketingId, $selectedCustomerId) {
            $query = $this->accessibleApprovedSurveyQuery($user);

            if ($customerId) {
                $query->where('customer_id', $customerId);
            } elseif ($marketingId && (int) $marketingId !== (int) $user->id) {
                $query->where('marketing_id', $marketingId);
            }

            if ($selectedCustomerId) {
                $query->where('customer_id', $selectedCustomerId);
            }

            return $query;
        };

        if ($ids->isNotEmpty()) {
            // Survey yang SUDAH tertaut ke quotation tetap harus bisa dipulihkan
            // walau tidak lagi muncul di hasil pencarian - cukup lolos hak akses.
            // within_context=1 (marketing/customer di Step 1 berubah): hanya survey
            // yang masih masuk filter konteks baru yang dipertahankan, sama seperti
            // dulu saat daftar option dimuat ulang.
            if ($request->boolean('within_context')
                && !$customerId && $marketingId && !$this->userCanAccessMarketingId($marketingId, $user)) {
                return response()->json($emptyResponse);
            }

            $idQuery = $request->boolean('within_context') ? $baseQuery() : $this->accessibleSurveyQuery($user);
            $surveys = $idQuery
                ->select(['id', 'survey_number', 'customer_id', 'building_id', 'created_at'])
                ->with(['customer:id,name,company_type', 'building:id,name,nama_gedung'])
                ->whereIn('id', $ids->all())
                ->get()
                ->sortBy(fn (Survey $survey) => $ids->search($survey->id))
                ->values();

            return response()->json([
                'results' => $surveys->map(fn (Survey $survey) => $this->surveySearchResult($survey))->all(),
                'pagination' => ['more' => false],
            ]);
        }

        if (!$customerId && $marketingId && !$this->userCanAccessMarketingId($marketingId, $user)) {
            return response()->json($emptyResponse);
        }

        // Dedup per nomor survey dihitung dari himpunan TANPA kata kunci (survey
        // terbaru per nomor menang, sama seperti getSurveysByCustomer), supaya hasil
        // pencarian tidak memunculkan duplikat lama. Hanya id + nomor yang dibaca
        // (cursor), jadi tetap ringan meski ada belasan ribu survey.
        $keptIds = [];
        $seenKeys = [];
        foreach ($baseQuery()->toBase()->select(['id', 'survey_number'])->orderByDesc('created_at')->orderByDesc('id')->cursor() as $row) {
            $surveyNumber = strtolower(trim((string) $row->survey_number));
            $key = $surveyNumber !== '' ? $surveyNumber : 'survey-id:' . $row->id;

            if (!isset($seenKeys[$key])) {
                $seenKeys[$key] = true;
                $keptIds[] = (int) $row->id;
            }
        }

        if ($term !== '') {
            $like = '%' . $term . '%';
            $matchingIds = [];
            $matchQuery = $baseQuery()->where(function ($q) use ($like) {
                $q->where('survey_number', 'like', $like)
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $like))
                    ->orWhereHas('building', function ($bq) use ($like) {
                        $bq->where('name', 'like', $like)->orWhere('nama_gedung', 'like', $like);
                    });
            });

            foreach ($matchQuery->toBase()->select(['id'])->cursor() as $row) {
                $matchingIds[(int) $row->id] = true;
            }

            $keptIds = array_values(array_filter($keptIds, fn ($id) => isset($matchingIds[$id])));
        }

        $pageIds = array_slice($keptIds, ($page - 1) * $limit, $limit);

        if (empty($pageIds)) {
            return response()->json($emptyResponse);
        }

        $order = array_flip($pageIds);
        $surveys = Survey::query()
            ->select(['id', 'survey_number', 'customer_id', 'building_id', 'created_at'])
            ->with(['customer:id,name,company_type', 'building:id,name,nama_gedung'])
            ->whereIn('id', $pageIds)
            ->get()
            ->sortBy(fn (Survey $survey) => $order[$survey->id] ?? PHP_INT_MAX)
            ->values();

        return response()->json([
            'results' => $surveys->map(fn (Survey $survey) => $this->surveySearchResult($survey))->all(),
            'pagination' => ['more' => count($keptIds) > $page * $limit],
        ]);
    }

    private function surveySearchResult(Survey $survey): array
    {
        $customerName = $survey->customer?->name ?: 'Unknown Customer';
        $buildingName = $survey->building ? ($survey->building->name ?: $survey->building->nama_gedung) : null;
        $buildingName = $buildingName ?: 'Unknown Building';

        return [
            'id' => $survey->id,
            // Label sama dengan option lama: "NO SURVEY - Customer - Gedung"
            'text' => "{$survey->survey_number} - {$customerName} - {$buildingName}",
            'survey_number' => $survey->survey_number,
            'customer_id' => $survey->customer_id,
            'customer_name' => $customerName,
            'company_type' => $survey->customer?->company_type ? strtoupper((string) $survey->customer->company_type) : '-',
            'building_name' => $buildingName,
        ];
    }

    /**
     * Get rooms by survey
     */
    public function getRoomsBySurvey(Request $request)
    {
        $surveyId = $request->get('survey_id');
        
        if (!$surveyId) {
            return response()->json([]);
        }

        $survey = $this->accessibleApprovedSurveyQuery()
            ->with(['surveyDetails'])
            ->find($surveyId);
        
        if (!$survey) {
            return response()->json([]);
        }

        return response()->json($survey->surveyDetails);
    }

    /**
     * Get survey rooms for multiple surveys
     */
    public function getSurveyRooms(Request $request)
    {
        $surveyIds = $request->get('survey_ids', []);
        
        if (empty($surveyIds)) {
            return response()->json([]);
        }

        $surveys = $this->accessibleApprovedSurveyQuery()
            ->with(['customer', 'building', 'surveyDetails'])
            ->whereIn('id', $surveyIds)
            ->get();

        $result = [];
        
        foreach ($surveys as $survey) {
            
            $rooms = [];
            
            foreach ($survey->surveyDetails as $detail) {
                $rooms[] = [
                    'id' => $detail->id,
                    'room_id' => $detail->room_id,
                    'room_name' => $detail->room_name,
                    'room_type' => $detail->room_type ?? '-',
                    'room_area' => $detail->room_area ?? 0,
                    'quantity_needed' => $detail->quantity_needed ?? 1,
                    'specifications' => $detail->specifications ?? '-',
                    'survey_id' => $survey->id
                ];
            }
            
            $result[] = [
                'id' => $survey->id,
                'survey_number' => $survey->survey_number,
                'customer_name' => $survey->customer->name ?? 'Unknown Customer',
                'customer_address' => $survey->customer->address ?? '-',
                'building_name' => $survey->building->building_name ?? '-',
                'building_address' => $this->getBuildingFullAddress($survey->building),
                'rooms' => $rooms
            ];
        }
        

        return response()->json($result);
    }

    /**
     * Get aroma products for room selection
     */
    public function getAromaProducts(Request $request)
    {
        try {
            // Brand variants are the single source of truth for this dropdown.
            $aromaProducts = \App\Models\BrandVariant::active()
                ->with('brandLine')
                ->get()
                ->filter(fn ($variant) => $variant->brandLine !== null)
                ->map(function ($variant) {
                    $brandLineName = trim((string) $variant->brandLine->option_name);
                    $variantName = trim((string) $variant->name);
                    $displayName = trim($brandLineName . ' - ' . $variantName, ' -');

                    return [
                        'id' => 'brandvariant:' . $variant->id,
                        'name' => $variantName,
                        'variant' => $variantName,
                        'variant_name' => $variantName,
                        'display_name' => $displayName,
                        'brand_line' => $brandLineName,
                        'packaging_size' => '',
                        'product_type' => 'Aroma/Variant',
                    ];
                })
                ->sortBy('display_name')
                ->values();

            return response()->json($aromaProducts);

        } catch (\Exception $e) {
            \Log::error('Error loading aroma products:', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to load aroma products'], 500);
        }
    }

    /**
     * Get default aroma from master rental
     */
    public function getRentalAroma(Request $request, $rentalId)
    {
        try {
            $rental = MasterRental::with([
                'rentalComponents.allowedProducts' => function($query) {
                    $query->wherePivot('is_active', true)
                          ->wherePivot('is_preferred', true)
                          ->with('productType');
                }
            ])->findOrFail($rentalId);

            // Find aroma component
            $aromaComponent = $rental->rentalComponents()
                ->where('is_active', true)
                ->where(function($q) {
                    $q->where('component_name', 'LIKE', '%aroma%')
                      ->orWhere('component_name', 'LIKE', '%refill%')
                      ->orWhere('component_name', 'LIKE', '%fragrance%');
                })
                ->first();

            if ($aromaComponent) {
                // Get preferred product first, or first allowed product
                $aromaProduct = $aromaComponent->preferredProducts()->first();
                
                if (!$aromaProduct) {
                    $aromaProduct = $aromaComponent->allowedProducts()
                        ->wherePivot('is_active', true)
                        ->first();
                }

                if ($aromaProduct) {
                    return response()->json([
                        'id' => $aromaProduct->id,
                        'name' => $aromaProduct->name,
                        'variant' => $aromaProduct->variant_name ?? '',
                        'display_name' => $aromaProduct->variant_name 
                            ? "{$aromaProduct->name} - {$aromaProduct->variant_name}" 
                            : $aromaProduct->name
                    ]);
                }
            }

            return response()->json(null); // No default aroma found
            
        } catch (\Exception $e) {
            \Log::error('Error loading rental aroma:', ['error' => $e->getMessage()]);
            return response()->json(null);
        }
    }

    /**
     * Get branches for a specific user (marketing)
     * Returns user's assigned branches from branch_user pivot table
     */
    public function getUserBranches(Request $request)
    {
        try {
            $userId = $request->get('user_id');
            
            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'User ID is required',
                    'branches' => []
                ], 400);
            }
            
            $user = User::with('assignedBranches')->find($userId);
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found',
                    'branches' => []
                ], 404);
            }
            
            // Get user's assigned branches
            $branches = $user->assignedBranches()->where('is_active', true)->get();
            
            // If user has no assigned branches, fallback to user's primary branch
            if ($branches->isEmpty() && $user->branch_id) {
                $branches = Branch::where('id', $user->branch_id)->where('is_active', true)->get();
            }
            
            // Get primary branch ID
            $primaryBranchId = null;
            $primaryBranch = $user->assignedBranches()->wherePivot('is_primary', true)->first();
            if ($primaryBranch) {
                $primaryBranchId = $primaryBranch->id;
            } elseif ($user->branch_id) {
                $primaryBranchId = $user->branch_id;
            }
            
            return response()->json([
                'success' => true,
                'branches' => $branches,
                'primary_branch_id' => $primaryBranchId,
                'is_single' => $branches->count() <= 1
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error getting user branches:', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error getting user branches: ' . $e->getMessage(),
                'branches' => []
            ], 500);
        }
    }

    /**
     * Get full building address combining alamat_1 and alamat_2
     */
    private function getBuildingFullAddress($building)
    {
        if (!$building) {
            return '-';
        }
        
        $address1 = $building->alamat_1 ?? $building->address ?? '';
        $address2 = $building->alamat_2 ?? '';
        
        $fullAddress = $address1;
        if (!empty($address2)) {
            $fullAddress .= '. ' . $address2;
        }
        
        return $fullAddress ?: '-';
    }
    private function getQuotationWizardViewData(): array
    {
        $user = Auth::user();

        // NOTE: the survey dropdown, branch list and tax settings are loaded on demand
        // by the wizard (see getSurveysByCustomer / get-user-branches), so they are
        // deliberately NOT preloaded here — eager-loading every approved survey used to
        // exhaust PHP's memory limit while serialising it into the cache.
        $termOfPaymentOptions = $this->getTermOfPaymentOptions();

        // Tidak di-cache: perubahan Hirarki Data harus langsung terlihat (dulu tertunda 10 menit).
        $marketingUsers = $this->applyAccessibleUserFilter(User::where('is_active', true), $user)
            ->orderBy('name')
            ->get(['id', 'name', 'salutation']);

        $roomTypes = Cache::remember('quotation-wizard:room-types', now()->addMinutes(10), function () {
            return MasterOption::where('name', 'Room Type')->first()?->optionDetails ?? collect();
        });

        $floors = Cache::remember('quotation-wizard:floors', now()->addMinutes(10), function () {
            return MasterOption::where('name', 'Floor')->first()?->optionDetails ?? collect();
        });

        $intensities = Cache::remember('quotation-wizard:intensities', now()->addMinutes(10), function () {
            return MasterOption::where('name', 'Scent Intensity')->first()?->optionDetails ?? collect();
        });

        $installationTypes = Cache::remember('quotation-wizard:installation-types', now()->addMinutes(10), function () {
            return MasterOption::where('name', 'Installation Type')->first()?->optionDetails ?? collect();
        });

        $rentalAliases = Cache::remember('quotation-wizard:rental-aliases', now()->addMinutes(10), function () {
            return MasterOption::where('name', 'rental_alias')->first()?->optionDetails()->where('is_active', true)->get() ?? collect();
        });

        // DR 11 Des 2026: tombol Tambah PIC di step 6 - jabatan dari master option Contact Title.
        $picPositions = (MasterOption::where('name', 'Contact Title')->first()
            ?? MasterOption::where('name', 'Position')->first())
            ?->optionDetails()->where('is_active', true)->orderBy('option_name')->pluck('option_name') ?? collect();

        return compact(
            'termOfPaymentOptions',
            'marketingUsers',
            'roomTypes',
            'floors',
            'intensities',
            'installationTypes',
            'rentalAliases',
            'picPositions'
        );
    }

    private function getTermOfPaymentOptions()
    {
        return Cache::remember('quotation-wizard:term-of-payment-options', now()->addMinutes(10), function () {
            $masterOption = MasterOption::where('name', 'Term of Payment')
                ->where('is_active', true)
                ->first();

            $options = $masterOption
                ? $masterOption->optionDetails()
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->get()
                    ->map(function ($detail) {
                        $isAdvance = $detail->code === 'advance';
                        $metadata = $this->decodeTermOfPaymentMetadata($detail->option_description);
                        $billingMode = $isAdvance
                            ? 'advance'
                            : ($metadata['billing_mode'] ?? ($detail->code === 'installments' ? 'per_contract_period' : 'fixed_interval'));
                        $months = $billingMode === 'fixed_interval' ? (int) ($metadata['months'] ?? $detail->code) : null;

                        return [
                            'value' => $detail->option_name,
                            'label' => $detail->label ?: Quotation::formatTermsOfPaymentLabel($detail->option_name),
                            'months' => $isAdvance ? null : $months,
                            'is_advance' => $isAdvance,
                            'billing_mode' => $billingMode,
                            'payment_count' => $billingMode === 'per_contract_period' ? (int) ($metadata['payment_count'] ?? 0) : null,
                        ];
                    })
                    ->values()
                : collect();

            return $options->isNotEmpty() ? $options : collect($this->defaultTermOfPaymentOptions());
        });
    }

    private function defaultTermOfPaymentOptions(): array
    {
        return [
            $this->fixedIntervalTopOption('1 bulan 1x', 1),
            $this->fixedIntervalTopOption('2 bulan 1x', 2),
            $this->fixedIntervalTopOption('3 bulan 1x', 3),
            $this->fixedIntervalTopOption('4 bulan 1x', 4),
            $this->fixedIntervalTopOption('5 bulan 1x', 5),
            $this->fixedIntervalTopOption('6 bulan 1x', 6),
            ['value' => 'Tahunan', 'label' => '1x Advance', 'months' => null, 'is_advance' => true, 'billing_mode' => 'advance', 'payment_count' => null],
            $this->perContractPeriodTopOption(2),
            $this->perContractPeriodTopOption(3),
            $this->perContractPeriodTopOption(4),
            $this->perContractPeriodTopOption(5),
            $this->perContractPeriodTopOption(6),
            $this->perContractPeriodTopOption(8),
            $this->fixedIntervalTopOption('7 bulan 1x', 7),
            $this->fixedIntervalTopOption('8 bulan 1x', 8),
            $this->fixedIntervalTopOption('9 bulan 1x', 9),
            $this->fixedIntervalTopOption('10 bulan 1x', 10),
            $this->fixedIntervalTopOption('11 bulan 1x', 11),
            $this->fixedIntervalTopOption('13 bulan 1x', 13),
            $this->fixedIntervalTopOption('14 bulan 1x', 14),
            $this->fixedIntervalTopOption('15 bulan 1x', 15),
            $this->fixedIntervalTopOption('16 bulan 1x', 16),
            $this->fixedIntervalTopOption('17 bulan 1x', 17),
            $this->fixedIntervalTopOption('18 bulan 1x', 18),
            $this->fixedIntervalTopOption('19 bulan 1x', 19),
            $this->fixedIntervalTopOption('20 bulan 1x', 20),
            $this->fixedIntervalTopOption('21 bulan 1x', 21),
            $this->fixedIntervalTopOption('22 bulan 1x', 22),
            $this->fixedIntervalTopOption('23 bulan 1x', 23),
            $this->fixedIntervalTopOption('2 tahunan', 24),
            $this->fixedIntervalTopOption('3 tahunan', 36),
        ];
    }

    private function fixedIntervalTopOption(string $value, int $months): array
    {
        return [
            'value' => $value,
            'label' => $value,
            'months' => $months,
            'is_advance' => false,
            'billing_mode' => 'fixed_interval',
            'payment_count' => null,
        ];
    }

    private function perContractPeriodTopOption(int $paymentCount): array
    {
        return [
            'value' => "{$paymentCount}x per periode contract",
            'label' => "{$paymentCount}x dalam Periode Contract",
            'months' => null,
            'is_advance' => false,
            'billing_mode' => 'per_contract_period',
            'payment_count' => $paymentCount,
        ];
    }

    private function decodeTermOfPaymentMetadata(?string $description): array
    {
        if (! $description) {
            return [];
        }

        $decoded = json_decode($description, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function resolveTopMonthsFromRequest(Request $request): ?int
    {
        $termOfPayment = trim((string) $request->get('term_of_payment', ''));
        $rentalMonths = $this->resolveRentalPeriodMonths($request->get('rental_period'), $request->get('rental_unit'));

        if ($termOfPayment === '' || $rentalMonths <= 0) {
            return null;
        }

        $selectedOption = $this->getTermOfPaymentOptions()
            ->first(fn ($option) => ($option['value'] ?? null) === $termOfPayment);

        if ($selectedOption && ! empty($selectedOption['is_advance'])) {
            return null;
        }

        if (($selectedOption['billing_mode'] ?? null) === 'per_contract_period') {
            $paymentCount = (int) ($selectedOption['payment_count'] ?? 0);

            if ($paymentCount <= 0 || $rentalMonths % $paymentCount !== 0) {
                throw ValidationException::withMessages([
                    'term_of_payment' => "Term of Payment {$termOfPayment} tidak cocok untuk periode {$rentalMonths} bulan. Periode kontrak harus habis dibagi {$paymentCount}x.",
                ]);
            }

            return (int) ($rentalMonths / $paymentCount);
        }

        $topMonths = (int) ($selectedOption['months'] ?? 0);

        if ($topMonths <= 0) {
            $topMonths = $this->parseFixedTopMonths($termOfPayment);
        }

        if ($topMonths > 0 && $rentalMonths % $topMonths !== 0) {
            throw ValidationException::withMessages([
                'term_of_payment' => "Term of Payment {$termOfPayment} tidak cocok untuk periode {$rentalMonths} bulan.",
            ]);
        }

        return $topMonths > 0 ? $topMonths : null;
    }

    private function resolveRentalPeriodMonths($rentalPeriod, ?string $rentalUnit): int
    {
        $period = (int) $rentalPeriod;

        if ($period <= 0) {
            return 0;
        }

        if ($rentalUnit === 'hari') {
            return $period < 30 ? 1 : (int) ceil($period / 30);
        }

        return $period;
    }

    private function parseFixedTopMonths(string $termOfPayment): int
    {
        if (preg_match('/(\d+)\s*(bulan|month)/i', $termOfPayment, $matches)) {
            return (int) $matches[1];
        }

        if (preg_match('/(\d+)\s*(tahun|year|tahunan)/i', $termOfPayment, $matches)) {
            return (int) $matches[1] * 12;
        }

        return 0;
    }

}
