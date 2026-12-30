<?php

namespace App\Services\Imports\Catalyst;

use App\Models\Branch;
use App\Services\Location\CityPostalCodeResolver;
use App\Services\Warehouse\BranchWarehouseProvisioner;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CatalystMasterDataImporter
{
    private const SOURCE_SYSTEM = 'catalyst';

    private array $stepDependencies = [
        'users' => ['branches', 'departments'],
        'warehouse_product_links' => ['warehouses', 'master_products'],
        'master_rentals' => ['master_products'],
        'rental_components' => ['master_rentals'],
        'rental_details' => ['master_rentals'],
        'bank_payments' => ['banks'],
        'customers' => ['bank_payments'],
        'customer_contacts' => ['customers'],
        'customer_tax_settings' => ['customers'],
        'company_virtual_accounts' => ['customers', 'contracts'],
        'building_customers' => ['customers', 'buildings'],
        'surveys' => ['customers', 'users', 'buildings'],
        'survey_details' => ['surveys'],
        'quotations' => ['customers', 'surveys', 'users', 'branches'],
        'quotation_surveys' => ['quotations', 'surveys'],
        'quotation_rooms' => ['quotations', 'survey_details'],
        'quotation_rentals' => ['quotations', 'quotation_rooms', 'master_rentals'],
        'quotation_details' => ['quotations', 'survey_details', 'master_rentals'],
        'contracts' => ['customers', 'quotations', 'users'],
        'quotation_existing_contracts' => ['quotations', 'contracts'],
        'contract_surveys' => ['contracts', 'quotation_surveys'],
        'contract_signings' => ['contracts', 'customer_contacts'],
        'billing_groups' => ['contracts', 'customers', 'bank_payments'],
        'contract_buildings' => ['billing_groups', 'buildings'],
        'contract_rooms' => ['contracts', 'buildings'],
        'contract_rentals' => ['contracts', 'master_rentals'],
        'job_advices' => ['contracts', 'quotations'],
        'job_advice_rooms' => ['job_advices', 'contract_rooms', 'contract_rentals', 'quotation_rooms', 'quotation_rentals'],
    ];

    /**
     * Step yang sengaja DIMATIKAN, bukan dihapus.
     *
     * Product Structure, Produk, dan Rental sekarang bersumber dari
     * "Master Product.xlsx" milik klien (sudah di-seed ke aroma_fresh_bootstrap.sql),
     * bukan lagi dari source Catalyst. Kalau step ini tetap jalan, dia akan
     * menimpa data Excel tersebut dengan data Catalyst.
     *
     * Implementasinya di resolveSteps(), jadi berlaku untuk SEMUA jalur:
     * CLI `--step=`, Full Migration, maupun bootstrap-fresh.
     *
     * Untuk menghidupkan lagi: cukup kosongkan array ini. Kode step-nya
     * (product_categories(), master_rentals(), dst) sengaja dibiarkan utuh.
     */
    public const DISABLED_STEPS = [
        'product_categories',
        'product_types',
        'master_products',
        'warehouse_product_links',
        'master_rentals',
        'rental_components',
        'rental_details',
        // Pak Hengky 30 Nov 2026: kontak customer bersumber dari Contact-261130.xlsx
        // (customer-contacts:import-excel). Step ini akan membuat ulang kontak Catalyst di
        // samping kontak Excel. contract_signings tetap jalan: penandatangan dicocokkan ke
        // kontak yang sudah ada lewat customer + nama.
        'customer_contacts',
    ];

    private array $steps = [
        'product_categories',
        'product_types',
        'banks',
        // Pak Hengky 27 Nov 2026: rekening (MsPayType) WAJIB sebelum customers/contracts/billing_groups.
        'bank_payments',       // depends on: banks
        'branches',
        'departments',
        // UAT 19 Nov 2026: detail Master Option (Position, Product Units, rental_alias, Room Type,
        // Termination Reason, Floor) dari tabel Ms* Catalyst. Tanpa dependency; ditaruh sebelum
        // users supaya pilihan Position sudah ada saat employee diimport.
        'master_option_details',
        'users',               // depends on: branches, departments
        'customer_categories',
        'customer_types',
        'warehouse_types',
        'warehouses',
        'master_products',
        'warehouse_product_links',
        'master_rentals',
        'rental_components',
        'rental_details',
        // Bukan bagian dari blok rental yang dimatikan: step ini HANYA mengisi kolom
        // kadens service yang tidak punya sumber di Master Product.xlsx. Lihat
        // rental_service_frequency_links().
        'rental_service_frequency_links',
        'customers',
        'customer_contacts',
        'customer_tax_settings',
        'buildings',
        'building_customers',
        // ── Transactional data ────────────────────────────────────────────
        'surveys',             // depends on: customers, users, branches, buildings
        'survey_details',      // depends on: surveys
        'quotations',          // depends on: customers, users, branches
        'quotation_surveys',   // depends on: quotations, surveys
        'quotation_rooms',     // depends on: quotations, buildings
        'quotation_rentals',   // depends on: quotations, quotation_rooms, master_rentals
        'quotation_details',   // depends on: quotations, surveys, survey_details, master_rentals
        'contracts',           // depends on: customers, quotations, users
        // Wajib SETELAH contracts: quotations jalan lebih dulu, jadi saat itu peta
        // MKTContractHd->contracts masih kosong dan existing_contract_id tidak bisa diisi.
        'quotation_existing_contracts', // depends on: quotations, contracts
        'contract_surveys',    // depends on: contracts, surveys
        // Pak Hengky 27 Nov 2026: TTD Customer kontrak dari MsContractSigning.
        'contract_signings',   // depends on: contracts, customer_contacts
        // Wajib SETELAH contracts dan SEBELUM billing_groups: MsVirtualAccount.ContractNo
        // baru bisa dipetakan kalau contracts sudah ada, dan billing_groups menyalin
        // contracts.virtual_account saat dibuat.
        'company_virtual_accounts', // depends on: customers, contracts
        'billing_groups',      // depends on: contracts, customers, buildings
        'contract_buildings',  // depends on: billing_groups, buildings
        'contract_rooms',      // depends on: contracts, buildings
        'contract_rentals',    // depends on: contracts, master_rentals
        'job_advices',         // depends on: contracts, quotations
        'job_advice_rooms',    // depends on: job_advices and contract/quotation rooms + rentals
    ];

    /**
     * UAT 19 Nov 2026 (Database Mapping): "semua database di Catalyst, ambil yang FgActive-nya Y,
     * abaikan jika N" - KECUALI employee (step users / MsEmployee wajib ditarik semua).
     *
     * Daftar ini eksplisit, bukan "semua step": hanya step yang tabel sumbernya terbukti punya
     * kolom FgActive (mapper-nya membaca $row['FgActive']). Menambahkan step yang tabelnya tidak
     * punya kolom itu akan bikin query SQL Server gagal ("Invalid column name").
     * Step produk/rental yang dimatikan (DISABLED_STEPS) sengaja tidak ikut.
     * Matikan sementara lewat config catalyst-import.active_only = false.
     */
    public const ACTIVE_ONLY_STEPS = [
        'banks',
        'bank_payments',
        'branches',
        'departments',
        'customer_categories',
        'customer_types',
        'warehouse_types',
        'warehouses',
        'customers',
        // 'customer_contacts' (MsCustContact punya FgActive) dimatikan 30 Nov 2026, lihat DISABLED_STEPS.
        'customer_tax_settings',
        'company_virtual_accounts',
        'buildings',
        'building_customers',
    ];

    /**
     * UAT 19 Nov 2026: sumber detail Master Option. Master option dicari berdasarkan NAMA
     * (id di DB bootstrap vs DB lama bisa beda). Kolom nama dicoba berurutan; untuk MsUnit
     * dan MsFloor nama kolomnya belum terkonfirmasi, jadi beberapa kandidat dicoba.
     */
    public const MASTER_OPTION_DETAIL_SOURCES = [
        ['master_option' => 'Position', 'table' => 'MsJobTitle', 'columns' => ['JobTtlName']],
        ['master_option' => 'Product Units', 'table' => 'MsUnit', 'columns' => ['UnitName', 'Unit', 'UnitDesc', 'Description', 'UnitCode']],
        ['master_option' => 'rental_alias', 'table' => 'MsProductCategoryInfo', 'columns' => ['CategoryName']],
        ['master_option' => 'Room Type', 'table' => 'MsRoom', 'columns' => ['RoomName']],
        ['master_option' => 'Termination Reason', 'table' => 'MsReasonTerminate', 'columns' => ['ReasonName']],
        ['master_option' => 'Floor', 'table' => 'MsFloor', 'columns' => ['FloorName', 'Floor', 'FloorDesc', 'Description', 'FloorCode']],
    ];

    private bool $apply = false;
    private ?CatalystMasterOptionWriter $masterOptionWriter = null;
    /** @var array<int, array<string, int|null>> city_id -> [nama kecamatan ternormalisasi => districts.id] */
    private array $districtIdByCityLookup = [];
    private array $bankPaymentIdByBankId = [];
    private array $loggedOnceKeys = [];
    private array $activeSteps = [];
    private int $batchId;
    private int $chunkSize;
    private int $heartbeatEvery;
    private int $tempIdCounter = -1;
    private array $tableColumns = [];
    private array $runtimeMap = [];
    private array $sourceCityLookup = [];
    private array $sourceAreaLookup = [];
    private array $sourceCustomerTypeLookup = [];
    private array $sourceCustomerAddressLookup = [];
    private ?array $sourceQuotationHeadersByNumber = null;
    private ?array $sourceQuotationRentalRowsCache = null;
    private ?array $sourceQuotationPrimaryBuildingByNumber = null;
    private ?array $sourceQuotationOldContractByNumber = null;
    private ?array $sourceBillingGroupsByCode = null;
    /** @var array<string, array<string, mixed>>|null cache sourceContractHeadersByNumber() */
    private ?array $sourceContractHeadersByNumber = null;
    /** @var array<string, array<string, mixed>>|null MsCustContact Type Finance per CustCode */
    private ?array $sourceFinanceContactsByCustomer = null;
    /** @var array<string, array<string, mixed>>|null MsCustomer Phone/Email per CustCode */
    private ?array $sourceCustomerContactInfo = null;
    /** @var array{room: array<string, string>, floor: array<string, string>}|null MsRoom / MsFloor */
    private ?array $catalystRoomAndFloorNames = null;
    /** @var array<string, array<string, string>> master option -> [lower(nama) => option_name] */
    private array $masterOptionSpellingCache = [];
    /** @var array<int, true> master_rooms yang sudah diperiksa repairImportedRoomLabels() */
    private array $checkedRoomLabelIds = [];
    /** @var array<string, string>|null nomor SQ -> price_basis dari kontraknya */
    private ?array $sourceQuotationPriceBasisCache = null;
    /** @var array<string, true>|null cache eligibleContractNumbers() */
    private ?array $eligibleContractNumbersCache = null;
    /** @var array<string, true>|null semua nomor MKTContractHd */
    private ?array $allCatalystContractNumbersCache = null;
    private array $targetCityLookup = [];
    /** @var array<string, int|null> cache resolveMasterRentalId(): rental_code -> master_rentals.id */
    private array $masterRentalIdByCodeCache = [];
    private array $targetRentalServiceFrequencyLookup = [];
    private array $targetProductCategoryLookup = [];
    private array $targetProductTypeLookup = [];
    private array $targetProductTypeCategoryLookup = [];
    private array $targetMasterProductCategoryLookup = [];
    private array $targetMasterProductTypeLookup = [];
    private array $targetMasterProductIdsByTypeLookup = [];
    private array $targetMasterProductIdsByCategoryLookup = [];
    private array $sourceMarketingRentalProductCodes = [];
    private array $postalAdministrativeAreaLookup = [];

    private ?CityPostalCodeResolver $cityPostalCodeResolver = null;
    private array $targetRowCache = [];
    private $progressCallback = null;
    private ?int $actorUserId = null;
    private ?int $defaultImportCompanyId = null;

    public function run(array $requestedSteps = [], bool $apply = false, ?string $batchName = null, bool $exactSteps = false, ?callable $progressCallback = null, array $excludeSteps = []): array
    {
        if (!extension_loaded('sqlsrv') && !extension_loaded('pdo_sqlsrv')) {
            throw new RuntimeException('PHP extension sqlsrv / pdo_sqlsrv belum aktif di CLI.');
        }

        $this->apply = $apply;
        $this->chunkSize = max(1, (int) config('catalyst-import.chunk_size', 250));
        $this->heartbeatEvery = max(250, $this->chunkSize);
        $this->progressCallback = $progressCallback;

        $steps = $this->resolveSteps($requestedSteps, ! $exactSteps, $excludeSteps);
        $this->activeSteps = $steps;
        $this->source()->getPdo();
        $this->ensureImportMapIndexes();
        $this->loadSourceLookups();
        $this->loadTargetCityLookup();
        $this->loadTargetRentalLookups();

        $this->batchId = DB::table('source_import_batches')->insertGetId([
            'source_system' => self::SOURCE_SYSTEM,
            'source_database' => (string) config('catalyst-import.source.database'),
            'batch_name' => $batchName ?: 'Catalyst Master Data Import',
            'mode' => $apply ? 'apply' : 'dry-run',
            'status' => 'running',
            'steps' => json_encode($steps),
            'options' => json_encode(['chunk_size' => $this->chunkSize, 'exact_steps' => $exactSteps]),
            'started_at' => now(),
            'created_by' => $this->actorId(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->warmRuntimeMap();

        $summary = [
            'mode' => $apply ? 'apply' : 'dry-run',
            'steps' => [],
            'totals' => $this->blankStats(),
        ];

        try {
            foreach ($steps as $step) {
                $stepSummary = $this->{$step}();
                $summary['steps'][$step] = $stepSummary;
                $summary['totals'] = $this->mergeStats($summary['totals'], $stepSummary['stats']);
                $this->notifyProgress($step, $stepSummary);
            }

            DB::table('source_import_batches')->where('id', $this->batchId)->update([
                'status' => 'completed',
                'summary' => json_encode($summary),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

            return ['batch_id' => $this->batchId, 'summary' => $summary];
        } catch (Throwable $e) {
            $this->log('batch', 'error', 'Import batch failed unexpectedly.', ['exception' => $e->getMessage()]);

            DB::table('source_import_batches')->where('id', $this->batchId)->update([
                'status' => 'failed',
                'summary' => json_encode($summary),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

            throw $e;
        }
    }

    protected function product_categories(): array
    {
        return $this->runStep('product_categories', 'MsProductCategoryInfo', 'CategoryCode', function (array $row) {
            $sourceKey = $this->makeKey($row['CategoryCode'] ?? null);
            $name = $this->cleanString($row['CategoryName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source category code or name is empty.');
            }

            return $this->syncRecord('product_categories', 'MsProductCategoryInfo', $sourceKey, 'product_categories', [
                'name' => $name,
            ], [
                'code' => $sourceKey,
                'description' => $this->buildSourceDescription(['CategoryCode' => $sourceKey]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function product_types(): array
    {
        return $this->runStep('product_types', 'MsProductType', 'ProductTypeCode', function (array $row) {
            $sourceKey = $this->makeKey($row['ProductTypeCode'] ?? null);
            $name = $this->cleanString($row['ProductTypeName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source product type code or name is empty.');
            }

            return $this->syncRecord('product_types', 'MsProductType', $sourceKey, 'product_types', [
                'sku_prefix' => $sourceKey,
            ], [
                'product_category_id' => $this->resolveCatalystProductCategoryIdForType($sourceKey, $row),
                'source_category' => $this->cleanString($row['ProductCategory'] ?? null),
                'name' => $name,
                'description' => $this->buildSourceDescription([
                    'SourceCode' => $sourceKey,
                    'ProductCategory' => $this->cleanString($row['ProductCategory'] ?? null),
                ]),
                'unit' => 'UNIT',
                'has_serial_number' => $this->yesNoToBool($row['SNScanRequired'] ?? null, false),
                'is_unit' => in_array($this->cleanString($row['ProductCategory'] ?? null), ['Rental', 'Fixed Asset'], true),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function banks(): array
    {
        return $this->runStep('banks', 'MsBank', 'BankCode', function (array $row) {
            $sourceKey = $this->makeKey($row['BankCode'] ?? null);
            $name = $this->cleanString($row['BankName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source bank code or name is empty.');
            }

            return $this->syncRecord('banks', 'MsBank', $sourceKey, 'banks', [
                'bank_code' => $sourceKey,
            ], [
                'bank_name' => $name,
                'name' => $name,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    /**
     * Pak Hengky 27 Nov 2026: "bank payment harus diimport sebelum kontrak, kalau tidak datanya
     * crash - berhubungan dengan detail billing group". Rekening perusahaan (MsPayType, FgMode B)
     * dulu hanya bisa masuk lewat catalyst:import-bank-payments-export yang butuh dua file CSV
     * export dan tidak pernah ikut Full Migration, sehingga MKTContractHd.BankPayment (VABCA di
     * 6.845 kontrak posted) tidak punya padanan dan Bank Payment di billing group selalu kosong.
     *
     * Step ini membaca MsPayType langsung dari Catalyst dan jalan tepat setelah `banks`, jadi
     * customers (default bank payment), company_virtual_accounts, dan billing_groups selalu
     * menemukan rekeningnya. Kode bank dipetakan ke master bank KGI lewat peta MsBank; PayType
     * yang kolom Bank-nya kosong (PMBCA, PMBDG, ...) dicoba dari nama bank di PayName.
     * Kas, giro, DP, dan akun non-bank (FgMode selain B) bukan rekening, jadi dilewati.
     */
    /**
     * PayCode -> PayName MsPayType (FgMode B), untuk bank-payments:backfill-payment-type-name.
     *
     * @return array<string, string>
     */
    public function sourcePaymentTypeNames(): array
    {
        $names = [];
        foreach ($this->source()->table('MsPayType')->get() as $row) {
            $row = (array) $row;
            $code = $this->makeKey($row['PayCode'] ?? null);
            $name = $this->cleanString($row['PayName'] ?? null);
            if ($code && $name && Str::upper($this->cleanString($row['FgMode'] ?? null) ?? '') === 'B') {
                $names[$code] = $name;
            }
        }

        return $names;
    }

    protected function bank_payments(): array
    {
        if (!Schema::hasTable('bank_payments')) {
            return ['stats' => $this->blankStats()];
        }

        return $this->runStep('bank_payments', 'MsPayType', 'PayCode', function (array $row) {
            $payCode = $this->makeKey($row['PayCode'] ?? null);
            if (!$payCode) {
                return $this->skippedRow('MsPayType tanpa PayCode.');
            }

            if (Str::upper($this->cleanString($row['FgMode'] ?? null) ?? '') !== 'B') {
                return ['action' => 'skipped'];
            }

            $bankId = $this->resolveBankIdForPayType($row);
            if (!$bankId) {
                return $this->skippedRow('PayType "' . $payCode . '" tidak menunjuk bank yang ada di master bank.', $payCode);
            }

            // NoRekening kosong tapi nomornya ada di ujung PayName ("BANK DANAMON 0066585829").
            $accountNumber = $this->normalizeBankAccountNumber($row['NoRekening'] ?? null)
                ?: (preg_match('/(\d[\d.\-]{5,})\s*$/', (string) $this->cleanString($row['PayName'] ?? null), $nameMatch) ? $nameMatch[1] : null);
            if (!$accountNumber) {
                return $this->skippedRow('PayType "' . $payCode . '" tidak punya nomor rekening.', $payCode);
            }

            $payload = [
                'account_name' => $this->cleanString($row['NamaRekening'] ?? null)
                    ?: $this->cleanString($row['PayName'] ?? null)
                    ?: $payCode,
                // Tim 30 Nov 2026: PayName ("BCA VA 3727777116") membedakan rekening dengan
                // NamaRekening sama di dropdown Bank Payment.
                'payment_type_name' => $this->cleanString($row['PayName'] ?? null),
                'branch_name' => $this->cleanString($row['BankBranch'] ?? null),
                'address' => $this->cleanString($row['BankAddr'] ?? null),
                'phone' => $this->normalizePhoneLike($row['BankPhone'] ?? null),
                'fax' => $this->normalizePhoneLike($row['BankFax'] ?? null),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ];

            // Sama dengan catalyst:import-bank-payments-export: PayCode ber-"VA" = rekening VA.
            // Hanya dinyalakan, tidak pernah dimatikan, supaya setelan Master Bank Payment tetap.
            if (Str::contains(Str::upper($payCode), 'VA')) {
                $payload['is_default_va'] = true;
            }

            return $this->syncRecord('bank_payments', 'MsPayType', $payCode, 'bank_payments', [
                'bank_id' => $bankId,
                'account_number' => $accountNumber,
            ], $payload, $row);
        });
    }

    /** Kata kunci nama bank di MsPayType.PayName -> kode MsBank, untuk PayType yang kolom Bank-nya kosong. */
    private const PAY_TYPE_BANK_KEYWORDS = [
        'BCA' => 'BC001',
        'PERMATA' => 'BP001',
        'MANDIRI' => 'BM001',
        'BNI' => 'BN001',
        'BRI' => 'BR001',
        'OCBC' => 'BO001',
        'CIMB' => 'BC003',
        'DANAMON' => 'BD001',
        'PANIN' => 'PB001',
        'SINARMAS' => 'BS001',
        'RIAU' => 'BR002',
        'BTN' => 'BTN01',
    ];

    protected function resolveBankIdForPayType(array $row): ?int
    {
        $bankCode = $this->makeKey($row['Bank'] ?? null);

        if (!$bankCode) {
            $payName = ' ' . Str::upper($this->cleanString($row['PayName'] ?? null) ?? '') . ' ';
            foreach (self::PAY_TYPE_BANK_KEYWORDS as $keyword => $code) {
                if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/', $payName)) {
                    $bankCode = $code;
                    break;
                }
            }
        }

        if (!$bankCode) {
            return null;
        }

        $bankId = $this->findMappedTargetId('MsBank', $bankCode, 'banks')
            ?: DB::table('banks')->where('bank_code', $bankCode)->value('id');

        return $bankId ? (int) $bankId : null;
    }

    /**
     * "A/C : 070.128.4496" -> "070.128.4496", "1181 003 868" -> "1181003868",
     * "Bank Mandiri Batam 10900040471" -> "10900040471". Titik/strip dibiarkan seperti di Catalyst.
     */
    protected function normalizeBankAccountNumber($value): ?string
    {
        $value = $this->cleanString($value);
        if ($value === null) {
            return null;
        }

        if (preg_match('/([0-9][0-9.\-\s]*[0-9])\s*$/', $value, $match)) {
            $value = $match[1];
        }

        $value = preg_replace('/\s+/', '', $value);

        return $value === '' || !preg_match('/\d/', $value) ? null : $value;
    }

    /**
     * Rekening yang ditunjuk MKTContractHd.BankPayment, dalam bentuk yang dipakai form
     * billing group (lihat ContractWizardController & editbg): bank_name, virtual_account_number
     * "Bank - Nama Rekening (No Rekening)", dan payment_method va_bca / va_mandiri / transfer.
     *
     * @return array{bank_name: string|null, virtual_account_number: string, payment_method: string}|null
     */
    protected function billingGroupBankPaymentFields(?string $payCode): ?array
    {
        $payCode = $this->makeKey($payCode);
        if (!$payCode) {
            return null;
        }

        $bankPaymentId = $this->findMappedTargetId('MsPayType', $payCode, 'bank_payments');
        if (!$bankPaymentId) {
            $this->logOnce('billing_groups', 'warning', 'billing-bank-payment-missing:' . $payCode, sprintf(
                'BankPayment "%s" di MKTContractHd belum punya rekening di bank_payments - jalankan step bank_payments sebelum billing_groups.',
                $payCode
            ));

            return null;
        }

        $bankPayment = $this->cachedTargetRecord('bank_payments', (int) $bankPaymentId);
        if (!$bankPayment) {
            return null;
        }

        $bank = $this->cachedTargetRecord('banks', (int) ($bankPayment->bank_id ?? 0));
        $bankName = $this->cleanString($bank->name ?? null) ?: $this->cleanString($bank->bank_name ?? null);

        $paymentMethod = 'transfer';
        if (!empty($bankPayment->is_default_va)) {
            $paymentMethod = Str::contains(Str::lower((string) $bankName), 'mandiri') ? 'va_mandiri' : 'va_bca';
        }

        return [
            'bank_name' => $bankName,
            'virtual_account_number' => ($bankName ? $bankName . ' - ' : '')
                . ($bankPayment->account_name ?? '') . ' (' . ($bankPayment->account_number ?? '') . ')',
            'payment_method' => $paymentMethod,
        ];
    }

    /**
     * Header MKTContractHd per nomor kontrak (kolom yang dibaca step turunan kontrak).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function sourceContractHeadersByNumber(): array
    {
        if ($this->sourceContractHeadersByNumber !== null) {
            return $this->sourceContractHeadersByNumber;
        }

        $lookup = [];
        foreach ($this->source()->table('MKTContractHd')->whereNotNull('TransNmbr')->get() as $row) {
            $row = (array) $row;
            unset($row['QRCodeData']);
            $key = $this->makeKey($row['TransNmbr'] ?? null);
            if ($key && !isset($lookup[$key])) {
                $lookup[$key] = $row;
            }
        }

        return $this->sourceContractHeadersByNumber = $lookup;
    }

    protected function branches(): array
    {
        $summary = $this->runStep('branches', 'MsBranch', 'BranchCode', function (array $row) {
            $sourceKey = $this->makeKey($row['BranchCode'] ?? null);
            $name = $this->cleanString($row['BranchName'] ?? null);
            $city = $this->resolveSourceCity($row['City'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source branch code or name is empty.');
            }

            $payload = [
                'name' => $name,
                'address_type' => 'office',
                'address_1' => $this->cleanString($row['Address'] ?? null),
                'phone_1' => $this->cleanString($row['Telephone'] ?? null),
                'fax' => $this->cleanString($row['Fax'] ?? null),
                'postal_code' => null,
                'city_id' => $city['target_city_id'] ?? null,
                'province_id' => $city['target_province_id'] ?? null,
                'has_warehouse' => !blank($this->cleanString($row['WarehouseRR'] ?? null)),
                'is_taxable' => false,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                'description' => $this->buildSourceDescription([
                    'CityCode' => $this->cleanString($row['City'] ?? null),
                    'CityName' => $city['name'] ?? null,
                    'WarehouseRR' => $this->cleanString($row['WarehouseRR'] ?? null),
                ]),
            ];

            return $this->syncRecord('branches', 'MsBranch', $sourceKey, 'branches', [
                'code' => $sourceKey,
            ], $this->keepKgiManagedBranchFields($sourceKey, $payload), $row);
        });

        $summary['warehouses_provisioned'] = $this->provisionWarehousesFromBranches();

        return $summary;
    }

    /**
     * Kolom Master Branch yang dikelola di KGI setelah go-live (alamat, provinsi/kota, kode pos,
     * telepon, status gudang/pajak/aktif). Import 27 Nov 2026 04:53 menimpa provinsi/kota yang
     * sudah dibetulkan Pak Hengky 13-16 Nov dengan DKI Jakarta / Jakarta Barat untuk 11 cabang.
     */
    private const KGI_MANAGED_BRANCH_FIELDS = [
        'name', 'address_type', 'address_1', 'phone_1', 'fax', 'postal_code', 'city_id', 'province_id',
        'has_warehouse', 'is_taxable', 'is_active',
    ];

    /**
     * Cabang yang sudah ada di KGI hanya diisi kolom KGI-managed yang masih KOSONG; nilai yang
     * sudah ada tidak ditimpa Catalyst. Cabang baru tetap mendapat data Catalyst lengkap.
     */
    private function keepKgiManagedBranchFields(string $sourceKey, array $payload): array
    {
        $targetId = $this->findMappedTargetId('MsBranch', $sourceKey, 'branches');
        $existing = $targetId && $targetId > 0
            ? DB::table('branches')->where('id', $targetId)->first()
            : DB::table('branches')->where('code', $sourceKey)->first();

        if (! $existing) {
            return $payload;
        }

        foreach (self::KGI_MANAGED_BRANCH_FIELDS as $field) {
            if (array_key_exists($field, $payload) && property_exists($existing, $field) && ! blank($existing->{$field})) {
                unset($payload[$field]);
            }
        }

        return $payload;
    }

    /**
     * Isi master warehouse dari master branch, langsung setelah step branches.
     *
     * Warehouse Catalyst tidak lagi ikut alur bootstrap / Full Migration -
     * gudang digenerate dari data branch, satu per branch. Branch yang sudah
     * punya warehouse dilewati, jadi gudang yang ditambahkan manual tidak
     * pernah tersentuh dan step ini aman diulang.
     *
     * Sengaja dilewati kalau step 'warehouses' Catalyst ikut dijalankan di batch
     * yang sama: sumber gudangnya sudah ada, tidak perlu digenerate dari branch.
     * Branch non-aktif tidak ikut - untuk itu jalankan manual:
     *   php artisan warehouses:sync-from-branches --apply --include-inactive
     */
    private function provisionWarehousesFromBranches(): int
    {
        if (!$this->apply || in_array('warehouses', $this->activeSteps, true)) {
            return 0;
        }

        $provisioner = app(BranchWarehouseProvisioner::class);
        $created = 0;

        Branch::query()
            ->where('is_active', true)
            ->whereDoesntHave('warehouses')
            ->orderBy('code')
            ->each(function (Branch $branch) use ($provisioner, &$created) {
                if ($provisioner->provisionForBranch($branch, $this->actorId())) {
                    $created++;
                }
            });

        if ($created > 0) {
            $this->log('branches', 'info', "Generated {$created} default warehouse(s) from the branch master.", [
                'target_table' => 'warehouses',
            ]);
        }

        return $created;
    }

    protected function departments(): array
    {
        return $this->runStep('departments', 'MsDepartment', 'DeptCode', function (array $row) {
            $sourceKey = $this->makeKey($row['DeptCode'] ?? null);
            $name = $this->cleanString($row['DeptName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source department code or name is empty.');
            }

            return $this->syncRecord('departments', 'MsDepartment', $sourceKey, 'departments', [
                'name' => $name,
            ], [
                'sub_department' => $this->cleanString($row['DeptGroup'] ?? null),
                'description' => $this->buildSourceDescription([
                    'DeptCode' => $sourceKey,
                    'DeptLevel' => $row['DeptLevel'] ?? null,
                ]),
                'system_reserved' => false,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function customer_categories(): array
    {
        return $this->runStep('customer_categories', 'MsCustGroup', 'CustGroupCode', function (array $row) {
            $sourceKey = $this->makeKey($row['CustGroupCode'] ?? null);
            $name = $this->cleanString($row['CustGroupName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source customer category code or name is empty.');
            }

            return $this->syncRecord('customer_categories', 'MsCustGroup', $sourceKey, 'customer_categories', [
                'name' => $name,
            ], [
                'description' => $this->buildSourceDescription([
                    'CustGroupCode' => $sourceKey,
                    'CustGroupType' => $this->cleanString($row['CustGroupType'] ?? null),
                    'FgPKP' => $this->cleanString($row['FgPKP'] ?? null),
                ]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function customer_types(): array
    {
        return $this->runStep('customer_types', 'MsCustType', 'CustTypeCode', function (array $row) {
            $sourceKey = $this->makeKey($row['CustTypeCode'] ?? null);
            $name = $this->cleanString($row['CustTypeName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source customer type code or name is empty.');
            }

            return $this->syncRecord('customer_types', 'MsCustType', $sourceKey, 'customer_types', [
                'name' => $name,
            ], [
                'description' => $this->buildSourceDescription(['CustTypeCode' => $sourceKey]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function warehouse_types(): array
    {
        $rows = $this->applyActiveOnlyScope('warehouse_types', $this->source()->table('MsWarehouse'))
            ->select('WrhsType', DB::raw('MAX(FgActive) as FgActive'))
            ->whereNotNull('WrhsType')
            ->groupBy('WrhsType')
            ->orderBy('WrhsType')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        return $this->runRows('warehouse_types', 'MsWarehouse', $rows, function (array $row) {
            $name = $this->cleanString($row['WrhsType'] ?? null);

            if (!$name) {
                return $this->failedRow('Source warehouse type is empty.');
            }

            $sourceKey = $this->makeKey($name);

            return $this->syncRecord('warehouse_types', 'MsWarehouse', $sourceKey, 'warehouse_types', [
                'code' => $this->warehouseTypeCode($name),
            ], [
                'name' => $name,
                'description' => $this->buildSourceDescription(['WrhsType' => $name]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function warehouses(): array
    {
        return $this->runStep('warehouses', 'MsWarehouse', 'WrhsCode', function (array $row) {
            $sourceKey = $this->makeKey($row['WrhsCode'] ?? null);
            $name = $this->cleanString($row['WrhsName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Source warehouse code or name is empty.');
            }

            $branchId = $this->findMappedTargetId('MsBranch', $this->makeKey($row['Branch'] ?? null), 'branches');
            $typeId = $this->findMappedTargetId('MsWarehouse', $this->makeKey($row['WrhsType'] ?? null), 'warehouse_types');

            if (!$branchId || !$typeId) {
                return $this->skippedRow('Warehouse branch or type could not be resolved.', $sourceKey);
            }

            return $this->syncRecord('warehouses', 'MsWarehouse', $sourceKey, 'warehouses', [
                'warehouse_code' => $sourceKey,
            ], [
                'name' => $name,
                'branch_id' => $branchId,
                'warehouse_type_id' => $typeId,
                'address' => null,
                'phone' => null,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                'is_center' => false,
            ], $row);
        });
    }

    protected function master_products(): array
    {
        return $this->runStep('master_products', 'MsProduct', 'ProductCode', function (array $row) {
            $sourceKey = $this->makeKey($row['ProductCode'] ?? null);
            $name = $this->cleanString($row['ProductName'] ?? null);
            $productTypeId = $this->findMappedTargetId('MsProductType', $this->makeKey($row['ProductType'] ?? null), 'product_types');
            $productCategoryId = $this->resolveCatalystProductCategoryIdForProduct($row, $productTypeId);

            if (!$sourceKey || !$name || !$productTypeId) {
                return $this->failedRow('Product code, name, or type mapping is missing.');
            }

            return $this->syncRecord('master_products', 'MsProduct', $sourceKey, 'master_products', [
                'sku' => $sourceKey,
            ], [
                'product_type_id' => $productTypeId,
                'product_category_id' => $productCategoryId,
                'name' => $name,
                'part_no' => $this->cleanString($row['PartNo'] ?? null),
                'description' => $this->combineLines($row['Specification'] ?? null, $row['Specification2'] ?? null),
                'description_2' => $this->cleanString($row['Specification2'] ?? null),
                'unit' => $this->cleanString($row['Unit'] ?? null) ?: 'UNIT',
                'unit_order' => $this->cleanString($row['UnitOrder'] ?? null),
                'net_weight' => $row['NetWeight'] ?? null,
                'gross_weight' => $row['GrossWeight'] ?? null,
                'lifetime' => $row['LifeTime'] ?? null,
                'minimum_stock' => 0,
                'maximum_stock' => 0,
                'bom_quantity' => $row['QtyBuffer'] ?? 0,
                'is_trading' => $this->yesNoToBool($row['FgTrading'] ?? null, false),
                'is_stock_substitute' => $this->yesNoToBool($row['FgStockSubstitute'] ?? null, false),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function warehouse_product_links(): array
    {
        return $this->runStep('warehouse_product_links', 'MsProduct', 'ProductCode', function (array $row) {
            $productKey = $this->makeKey($row['ProductCode'] ?? null);
            $warehouseKey = $this->makeKey($row['Warehouse'] ?? null);
            $sourceKey = $this->makeKey([$productKey, $warehouseKey]);

            if (!$productKey || !$warehouseKey) {
                return $this->skippedRow('Product warehouse source code is empty.', $sourceKey ?: $productKey);
            }

            $masterProductId = $this->findMappedTargetId('MsProduct', $productKey, 'master_products');
            $warehouseId = $this->findMappedTargetId('MsWarehouse', $warehouseKey, 'warehouses');

            if (!$masterProductId || !$warehouseId) {
                return $this->skippedRow('Product warehouse relation could not resolve its product or warehouse target.', $sourceKey);
            }

            return $this->syncRecord('warehouse_product_links', 'MsProduct', $sourceKey, 'warehouse_products', [
                'warehouse_id' => $warehouseId,
                'master_product_id' => $masterProductId,
            ], [
                // Presence marker only; actual stock remains managed per warehouse movement.
                'quantity' => 0,
                'minimum_stock' => 0,
                'maximum_stock' => 0,
                'deleted_at' => null,
            ], $row);
        }, fn ($query) => $query->whereNotNull('Warehouse')->where('Warehouse', '!=', ''));
    }

    protected function master_rentals(): array
    {
        $sourceCodes = $this->sourceMarketingRentalProductCodes();

        $rows = $this->source()->table('MsProduct')
            ->when(!empty($sourceCodes), function ($query) use ($sourceCodes) {
                $query->where(function ($inner) use ($sourceCodes) {
                    $inner->where('ProductType', 'RNT')
                        ->orWhereIn('ProductCode', $sourceCodes);
                });
            }, function ($query) {
                $query->where('ProductType', 'RNT');
            })
            ->orderBy('ProductCode')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        return $this->runRows('master_rentals', 'MsProduct', $rows, function (array $row) {
            $sourceKey = $this->makeKey($row['ProductCode'] ?? null);
            $name = $this->cleanString($row['ProductName'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Rental source product code or name is empty.');
            }

            return $this->syncRecord('master_rentals', 'MsProduct', $sourceKey, 'master_rentals', [
                'rental_code' => $sourceKey,
            ], [
                'rental_name' => $name,
                'description' => $this->combineLines($row['Specification'] ?? null, $row['Specification2'] ?? null),
                'service_frequency' => $this->cleanString($row['FrequencyService'] ?? null),
                'service_frequency_id' => $this->resolveRentalServiceFrequencyId($row['FrequencyService'] ?? null),
                'category' => $this->cleanString($row['ProductCategory'] ?? null)
                    ?: $this->cleanString($row['CategoryInfo'] ?? null)
                    ?: 'Rental',
                'daily_price' => 0,
                'monthly_price' => 0,
                'unit' => $this->cleanString($row['UnitOrder'] ?? null) ?: $this->cleanString($row['Unit'] ?? null) ?: 'UNIT',
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function rental_components(): array
    {
        return $this->runStep('rental_components', 'MsRentalBOM', 'ProductRental', function (array $row) {
            $rentalKey = $this->makeKey($row['ProductRental'] ?? null);
            $component = $this->cleanString($row['MaterialType'] ?? null);
            $sourceKey = $this->makeKey([$rentalKey, $component]);
            $masterRentalId = $this->findMappedTargetId('MsProduct', $rentalKey, 'master_rentals');

            if (!$rentalKey || !$component || !$masterRentalId) {
                return $this->skippedRow('Rental component could not resolve its rental or material type.', $sourceKey);
            }

            return $this->syncRecord('rental_components', 'MsRentalBOM', $sourceKey, 'rental_components', [
                'master_rental_id' => $masterRentalId,
                'component_name' => $component,
            ], [
                'description' => $this->buildSourceDescription([
                    'Material' => $this->cleanString($row['Material'] ?? null),
                    'TopLevel' => $row['TopLevel'] ?? null,
                ]),
                'quantity' => (int) round((float) ($row['Qty'] ?? 0)),
                'unit' => 'UNIT',
                'replacement_frequency_months' => (int) ($row['XFreqService'] ?? 0),
                'replacement_price' => 0,
                'is_activation_component' => false,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                'sort_order' => 0,
            ], $row);
        });
    }

    protected function rental_details(): array
    {
        return $this->runStep('rental_details', 'MsRentalBOM', 'ProductRental', function (array $row) {
            $rentalKey = $this->makeKey($row['ProductRental'] ?? null);
            $component = $this->cleanString($row['MaterialType'] ?? null);
            $materialKey = $this->makeKey($row['Material'] ?? null);
            $bomQty = (float) ($row['Qty'] ?? 1);
            $frequencyMultiplier = $this->resolveRentalDetailFrequencyMultiplier($row['XFreqService'] ?? null);
            // Group repeated source rows for the same rental/component into one detail row.
            $sourceKey = $this->makeKey([$rentalKey, $component, $frequencyMultiplier, number_format($bomQty, 4, '.', '')]);
            $masterRentalId = $this->findMappedTargetId('MsProduct', $rentalKey, 'master_rentals');

            if (!$rentalKey || !$component || !$masterRentalId) {
                return $this->skippedRow('Rental detail could not resolve its rental or component type.', $sourceKey);
            }

            if (in_array(Str::upper($component), ['#N/A', 'N/A', 'NA'], true)) {
                return $this->skippedRow('Rental detail component type is a placeholder value in the source data.', $sourceKey);
            }

            if (!$this->yesNoToBool($row['FgActive'] ?? null, true)) {
                return $this->skippedRow('Inactive rental detail source row skipped.', $sourceKey);
            }

            $masterProductId = $this->resolveRentalDetailProductId($materialKey, $rentalKey, $component);
            $productCategoryId = $this->resolveRentalDetailCategoryId($component, $masterProductId);
            $productTypeId = $this->resolveRentalDetailProductTypeId($component);
            $selectedProductIds = $this->resolveRentalDetailSelectedProductIds(
                $rentalKey,
                $component,
                $masterProductId,
                $productTypeId,
                $productCategoryId
            );
            $itemType = $masterProductId
                ? 'product'
                : ($productTypeId ? 'product_type' : ($productCategoryId ? 'product_category' : 'product'));
            $itemId = $masterProductId ?: ($productTypeId ?: $productCategoryId);

            if (!$masterProductId && !$productCategoryId && !$productTypeId) {
                $this->log('rental_details', 'warning', sprintf(
                    'Rental detail component "%s" (material "%s") on rental %s could not resolve a product, category, or type - will show blank in the UI.',
                    $component,
                    $this->cleanString($row['Material'] ?? null) ?? '(empty)',
                    $rentalKey
                ), [
                    'source_table' => 'MsRentalBOM',
                    'source_key' => $sourceKey,
                ]);
            }

            // product_category_id/product_type_id are the "match" key used to dedupe
            // against an existing detail row. When neither resolved, that key
            // degenerates to just (rental, frequency, qty) - too coarse, and would
            // silently merge unrelated BOM components (e.g. two different
            // "permanent, replace never" parts) into a single row. Only trust the
            // fallback match when we actually resolved a category or type.
            $allowFallbackMatch = $productCategoryId !== null || $productTypeId !== null;

            $result = $this->syncRecord('rental_details', 'MsRentalBOM', $sourceKey, 'rental_details', [
                'master_rental_id' => $masterRentalId,
                'product_category_id' => $productCategoryId,
                'product_type_id' => $productTypeId,
                'service_frequency_multiplier' => $frequencyMultiplier,
                'bom_rental_qty' => $bomQty,
            ], [
                'master_product_id' => $masterProductId,
                'item_type' => $itemType,
                'item_id' => $itemId,
                'quantity' => $bomQty,
                'bom_rental_qty' => $bomQty,
                'auto_expand' => !$masterProductId && (bool) ($productTypeId || $productCategoryId),
                'unit' => 'UNIT',
            ], $row, $allowFallbackMatch);

            if ($this->apply && ($result['target_id'] ?? 0) > 0) {
                $this->syncRentalDetailMaterials((int) $result['target_id'], $selectedProductIds);
            }

            return $result;
        });
    }

    protected function customers(): array
    {
        return $this->runStep('customers', 'MsCustomer', 'CustCode', function (array $row) {
            $sourceKey = $this->makeKey($row['CustCode'] ?? null);
            // Pak Hengky 27 Nov 2026: nama customer KGI = MsCustomer.FPCustKode - walau namanya
            // "Kode", isinya NAMA customer untuk faktur pajak (mis. "PT. HAIRNERDS STUDIO
            // INDONESIA"); label alias = CustName (nama dagang, "Hairnerd Studio"). Spasi/baris
            // baru dirapikan; FPCustKode kosong -> nama = CustName. (Filter TEST kontrak tetap
            // membaca CustName Catalyst.)
            $alias = $this->normalizeCustomerName($row['CustName'] ?? null);
            $name = $this->normalizeCustomerName($row['FPCustKode'] ?? null) ?: $alias;
            $categoryId = $this->findMappedTargetId('MsCustGroup', $this->makeKey($row['CustGroup'] ?? null), 'customer_categories');
            $companyTypeName = $this->sourceCustomerTypeLookup[$this->makeKey($row['CustType'] ?? null)] ?? null;
            $fallbackAddress = $this->sourceCustomerAddressLookup[$sourceKey] ?? [];
            $city = $this->resolveSourceCity($row['City'] ?? null);
            if (($city['target_city_id'] ?? null) === null && !empty($fallbackAddress['city_code'])) {
                $city = $this->resolveSourceCity($fallbackAddress['city_code']);
            }
            $postalCode = $this->cleanString($row['ZipCode'] ?? null) ?: ($fallbackAddress['postal_code'] ?? null);
            $city = $this->disambiguateCityByPostalCode($city, $postalCode);
            $resolvedAddress = $this->customerAddressFromSource($row, $fallbackAddress);
            $location = ($city['target_city_id'] ?? null)
                ? $this->cityPostalCodeResolver()->locate((int) $city['target_city_id'], $postalCode)
                : $this->resolveAdministrativeAreaByPostalCode(
                    $postalCode,
                    $city['name'] ?? null,
                    $city['target_province_id'] ?? null
                );
            $customerGroupName = $categoryId
                ? DB::table('customer_categories')->where('id', $categoryId)->value('name')
                : null;

            if (!$sourceKey || !$name) {
                return $this->failedRow('Customer code or name is empty.');
            }

            // MsCustomer.PaymentTo = kode MsPayType (step bank_payments). Hanya diisi bila
            // rekeningnya ketemu, supaya pilihan yang sudah diset di KGI tidak dikosongkan.
            $defaultBankPaymentId = $this->findMappedTargetId('MsPayType', $this->makeKey($row['PaymentTo'] ?? null), 'bank_payments');
            $extraPayload = $defaultBankPaymentId ? ['default_bank_payment_id' => (int) $defaultBankPaymentId] : [];

            return $this->syncRecord('customers', 'MsCustomer', $sourceKey, 'customers', [
                'customer_code' => $sourceKey,
            ], $extraPayload + [
                'name' => $name,
                'label_alias' => $alias,
                'status' => 'customer',
                'customer_type' => 'company',
                'company_type' => $this->resolveCompanyType($companyTypeName),
                'tax_code' => $this->cleanString($row['NPWP'] ?? null),
                'ppn_code' => $this->cleanString($row['KodePPn'] ?? null),
                'customer_group' => $customerGroupName,
                'npwp' => $this->cleanString($row['NPWP'] ?? null),
                'nib' => $this->cleanString($row['NoNIB'] ?? null),
                'nib_number' => $this->cleanString($row['NoNIB'] ?? null),
                'is_pkp' => $this->yesNoToBool($row['FgPPN'] ?? null, false),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                // UAT 19 Nov 2026: kolom target NOT NULL DEFAULT 0 - GracePeriod NULL di Catalyst
                // dulu bikin insert gagal / update menimpa jadi NULL.
                'grace_period_days' => max(0, (int) ($row['GracePeriod'] ?? 0)),
                'default_payment' => 'credit',
                'member_since' => $this->toDate($row['UserDate'] ?? null),
                'email' => $this->cleanString($row['Email'] ?? null),
                'phone' => $this->normalizePhoneLike($row['Phone'] ?? null) ?: ($fallbackAddress['phone'] ?? null),
                'address' => $resolvedAddress,
                'city' => $city['name'] ?? null,
                // DR 30 Nov 2026 (ADS-SMGY0009): kota customer tak pernah diisi - hanya nama kota &
                // provinsi yang ditulis, jadi kolom City di detail customer kosong.
                'city_id' => $city['target_city_id'] ?? null,
                'postal_code' => $postalCode,
                'customer_category_id' => $categoryId,
                'province_id' => $city['target_province_id'] ?? null,
                'district_id' => $location['district_id'] ?? null,
                'subdistrict_id' => $location['subdistrict_id'] ?? null,
                'description' => $this->buildSourceDescription([
                    'CustGroup' => $this->cleanString($row['CustGroup'] ?? null),
                    'CustType' => $this->cleanString($row['CustType'] ?? null),
                    'PaymentTo' => $this->cleanString($row['PaymentTo'] ?? null),
                    'Term' => $this->cleanString($row['Term'] ?? null),
                    'Branch' => $this->cleanString($row['Branch'] ?? null),
                    'FallbackDeliveryCode' => $fallbackAddress['delivery_code'] ?? null,
                    'FallbackDeliveryType' => $fallbackAddress['delivery_type'] ?? null,
                ]),
            ], $row);
        });
    }

    /** Trim + rapatkan spasi/baris baru di dalam nama ("Hairnerd Studio
" -> "Hairnerd Studio"). */
    protected function normalizeCustomerName($value): ?string
    {
        return $this->cleanString(preg_replace('/\s+/u', ' ', (string) ($value ?? '')));
    }

    protected function customer_contacts(): array
    {
        $rows = $this->applyActiveOnlyScope('customer_contacts', $this->source()->table('MsCustContact'))
            ->orderBy('CustCode')
            ->orderBy('ItemNo')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $this->ensureSalutationOptionDetails();

        return $this->runRows('customer_contacts', 'MsCustContact', $rows, function (array $row) {
            $customerKey = $this->makeKey($row['CustCode'] ?? null);
            $customerId = $this->findMappedTargetId('MsCustomer', $customerKey, 'customers');
            $name = $this->cleanString($row['ContactName'] ?? null);
            $position = $this->cleanString($row['ContactTitle'] ?? null) ?: $this->cleanString($row['Type'] ?? null);
            $phone = $this->normalizePhoneLike($row['Handphone'] ?? null) ?: $this->normalizePhoneLike($row['Phone'] ?? null);
            $email = $this->normalizeEmailLike($row['Email'] ?? null);
            $itemNo = (int) ($row['ItemNo'] ?? 0);

            if (!$customerId) {
                return $this->skippedRow('Customer contact could not resolve its customer.', $customerKey);
            }

            if (!$name && !$phone && !$email) {
                return $this->skippedRow('Customer has no contact information in source.', $customerKey);
            }

            $name = $name ?: 'Primary Contact';
            $sourceKey = $this->makeKey([$customerKey, $itemNo ?: null, $name]);

            $result = $this->syncRecord('customer_contacts', 'MsCustContact', $sourceKey, 'customer_contacts', [
                'customer_id' => $customerId,
                'name' => $name,
            ], [
                // UAT 19 Nov 2026: Mr -> Bapak, Mrs/Miss -> Ibu (lihat CatalystSalutation).
                'salutation' => CatalystSalutation::normalize($row['ContactType'] ?? null),
                'position' => $position,
                'email' => $email,
                'phone' => $phone,
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);

            if ($this->apply && ($result['target_id'] ?? 0) > 0 && Schema::hasTable('customer_customer_contact')) {
                DB::table('customer_customer_contact')->updateOrInsert(
                    [
                        'customer_id' => $customerId,
                        'customer_contact_id' => $result['target_id'],
                    ],
                    [
                        'is_primary' => $itemNo === 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );

                if ($itemNo === 1 && Schema::hasColumn('customers', 'assigned_to')) {
                    DB::table('customers')
                        ->where('id', $customerId)
                        ->update($this->filterPayload('customers', [
                            'assigned_to' => $result['target_id'],
                            'updated_at' => now(),
                        ]));
                }
            }

            return $result;
        });
    }

    protected function normalizeNitkuBranchCode($value): ?string
    {
        $digits = preg_replace('/\\D/', '', (string) $this->cleanString($value));

        if ($digits === '') {
            return null;
        }

        return str_pad(substr($digits, -6), 6, '0', STR_PAD_LEFT);
    }

    protected function customer_tax_settings(): array
    {
        return $this->runStep('customer_tax_settings', 'MsCustTaxAddress', 'CustCode', function (array $row) {
            $customerKey = $this->makeKey($row['CustCode'] ?? null);
            $customerId = $this->findMappedTargetId('MsCustomer', $customerKey, 'customers');
            $sourceKey = $this->makeKey([$customerKey, $row['ItemNo'] ?? null, $row['CustTaxAddress'] ?? null]);
            $taxNumber = $this->cleanString($row['CustTaxNPWP'] ?? null);
            $fullNitku = $this->cleanString($row['NITKU'] ?? null);
            $nitkuBranchCode = $this->normalizeNitkuBranchCode($fullNitku);

            // Pak Hengky 30 Des 2026 (SBY-AG/26-07/0039): Catalyst menyimpan NPWP dan NIK dalam satu
            // baris, di ERP satu record = satu nomor. NPWP kosong/nol = yang dipakai NIK-nya.
            $npwpNumber = $taxNumber;
            $nik = $this->validNik($row['CustTaxNIK'] ?? null);
            $nikOnly = $nik !== null && trim((string) preg_replace('/\D/', '', (string) $taxNumber), '0') === '';
            if ($nikOnly) {
                $taxNumber = $nik;
                $nitkuBranchCode = '000000';
            }

            if (!$customerId || !$sourceKey) {
                return $this->skippedRow('Customer tax setting could not resolve its customer.', $sourceKey);
            }

            if (!$taxNumber) {
                return $this->skippedRow('Customer tax setting has no tax number.', $sourceKey);
            }

            $customerName = DB::table('customers')->where('id', $customerId)->value('name');
            $customerPpnCode = DB::table('customers')->where('id', $customerId)->value('ppn_code');

            $result = $this->syncRecord('customer_tax_settings', 'MsCustTaxAddress', $sourceKey, 'customer_tax_settings', [
                'customer_id' => $customerId,
                'tax_number' => $taxNumber,
                'tax_address' => $this->cleanString($row['CustTaxAddress'] ?? null),
            ], [
                'label' => ((int) ($row['ItemNo'] ?? 1)) === 1 ? 'Primary Tax' : 'Tax Address ' . (int) ($row['ItemNo'] ?? 1),
                'nitku' => $nitkuBranchCode,
                'tax_name' => $nikOnly ? 'NIK' : $customerName,
                'tax_type' => $nikOnly ? null : 'npwp',
                'ppn_code' => $customerPpnCode,
                'effective_date' => $this->toDate($row['ExpectedPeriod'] ?? null),
                'description' => $this->buildSourceDescription([
                    'ItemNo' => $row['ItemNo'] ?? null,
                    'CustTaxNIK' => $this->cleanString($row['CustTaxNIK'] ?? null),
                    'NITKU' => $fullNitku,
                    'NPWPcortex' => $this->cleanString($row['NPWPcortex'] ?? null),
                ]),
                'status' => $this->yesNoToBool($row['FgActive'] ?? null, true) ? 'active' : 'inactive',
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);

            if ($nik !== null && $nik !== preg_replace('/\D/', '', $taxNumber)) {
                $this->syncRecord('customer_tax_settings', 'MsCustTaxAddress', $sourceKey . '||NIK', 'customer_tax_settings', [
                    'customer_id' => $customerId,
                    'tax_number' => $nik,
                ], [
                    'label' => 'NIK',
                    'nitku' => '000000',
                    'tax_name' => 'NIK',
                    'tax_type' => null,
                    'tax_address' => $this->cleanString($row['CustTaxAddress'] ?? null),
                    'ppn_code' => $customerPpnCode,
                    'effective_date' => $this->toDate($row['ExpectedPeriod'] ?? null),
                    'status' => $this->yesNoToBool($row['FgActive'] ?? null, true) ? 'active' : 'inactive',
                    'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                ], $row);
            }

            if ($this->apply && ($result['target_id'] ?? 0) > 0) {
                DB::table('customers')->where('id', $customerId)->update($this->filterPayload('customers', array_filter([
                    'npwp' => $npwpNumber,
                    'npwp_address' => $this->cleanString($row['CustTaxAddress'] ?? null),
                    'npwp_registration_date' => $this->toDate($row['ExpectedPeriod'] ?? null),
                    'nik' => $this->cleanString($row['CustTaxNIK'] ?? null),
                    'nitku' => $fullNitku,
                    'updated_at' => now(),
                ], fn ($value) => $value !== null)));
            }

            return $result;
        });
    }

    protected function company_virtual_accounts(): array
    {
        if (!Schema::hasTable('company_virtual_accounts')) {
            return ['stats' => $this->blankStats()];
        }

        $summary = $this->runStep('company_virtual_accounts', 'MsVirtualAccount', 'VirtualAccount', function (array $row) {
            $accountNumber = $this->cleanString($row['VirtualAccount'] ?? null);
            $customerKey = $this->makeKey($row['Customer'] ?? null);
            $customerId = $customerKey ? $this->findMappedTargetId('MsCustomer', $customerKey, 'customers') : null;
            $bankCode = $this->cleanString($row['Bank'] ?? null);
            $bankId = $this->findMappedTargetId('MsBank', $this->makeKey($bankCode), 'banks');
            $companyId = $this->resolveDefaultImportCompanyId();
            $sourceKey = $this->makeKey($accountNumber);

            if (!$accountNumber || !$companyId) {
                return $this->skippedRow('Virtual account could not resolve account number or company.', $sourceKey);
            }

            // Catalyst hanya mengenal bank (MsBank), sedangkan kolomnya adalah FK ke
            // bank_payments (rekening). Menulis banks.id ke sini bikin baris warisan
            // menunjuk rekening milik bank lain begitu id-nya kebetulan ada.
            //
            // Kalau banknya belum punya rekening, kolomnya ditinggal NULL - bukan
            // barisnya yang dibuang. Nomor VA itu milik customer, rekening penampung
            // cuma pelengkap, dan justru karena itu migrasi 2026_09_15 bikin kolom ini
            // nullable ("baris warisan yang tidak bisa dipetakan tetap tersimpan").
            // Membuang barisnya bikin SELURUH VA Catalyst hilang begitu bank BC001
            // belum didaftarkan di bank_payments - persis yang terjadi di DB hasil
            // bootstrap baru.
            //
            // UAT 19 Nov 2026: kalau baris VA membawa referensi rekening (PayCode / PaymentTo -
            // nama kolomnya belum terkonfirmasi, jadi dibaca defensif), rekening MsPayType itu
            // yang dipakai. Baru kalau tidak ada, fallback ke rekening pertama milik banknya.
            $bankPaymentId = $this->resolveBankPaymentIdForVirtualAccountRow($row, $bankId)
                ?? ($bankId ? $this->resolveBankPaymentIdForBank($bankId) : null);

            if (!$bankPaymentId) {
                $this->logOnce('company_virtual_accounts', 'warning', 'va-no-bank-payment:'.($bankCode ?: '?'), sprintf(
                    'Bank "%s" belum punya rekening di bank_payments%s. Nomor VA tetap diimport, kolom bank_payment_id dibiarkan kosong - daftarkan rekeningnya lalu jalankan ulang step ini untuk melengkapi.',
                    $bankCode ?: '(kosong)',
                    $bankId ? " (banks.id {$bankId})" : ' (bank tidak ada di peta MsBank)'
                ), [
                    'source_table' => 'MsVirtualAccount',
                    'source_key' => $sourceKey,
                    'target_table' => 'company_virtual_accounts',
                    'bank_code' => $bankCode,
                    'bank_id' => $bankId,
                ]);
            }

            if (!$customerId) {
                $this->log('company_virtual_accounts', 'warning', sprintf(
                    'Virtual account "%s" tidak menemukan customer "%s" di peta MsCustomer - baris tetap diimport tanpa tautan customer.',
                    $accountNumber,
                    $customerKey ?: '(kosong)'
                ), [
                    'source_table' => 'MsVirtualAccount',
                    'source_key' => $sourceKey,
                    'target_table' => 'company_virtual_accounts',
                    'customer_code' => $customerKey,
                ]);
            }

            $result = $this->syncRecord('company_virtual_accounts', 'MsVirtualAccount', $sourceKey, 'company_virtual_accounts', [
                'account_number' => $accountNumber,
            ], [
                'company_id' => $companyId,
                'customer_id' => $customerId,
                'bank_payment_id' => $bankPaymentId,
                'account_name' => $customerId ? DB::table('customers')->where('id', $customerId)->value('name') : null,
                'description' => $this->buildSourceDescription([
                    'BankCode' => $bankCode,
                    'BranchCode' => $this->cleanString($row['BranchCode'] ?? null),
                    'ContractNo' => $this->cleanString($row['ContractNo'] ?? null),
                ]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
                'notes' => $this->buildSourceDescription([
                    'CustomerCode' => $customerKey,
                    'FgGetVA' => $this->cleanString($row['FgGetVA'] ?? null),
                ]),
            ], $row);

            $this->stampVirtualAccountOnContract($row, $accountNumber, $customerId, $sourceKey);

            return $result;
        });

        $summary['virtual_accounts_generated'] = $this->generateMissingCustomerVirtualAccounts();

        return $summary;
    }

    /**
     * Pak Hengky 30 Nov 2026: setelah VA Catalyst masuk, customer yang belum punya VA dibuatkan
     * VA di Bank Payment Default VA (prefix + Range Start..Range End). Hanya saat apply.
     */
    private function generateMissingCustomerVirtualAccounts(): int
    {
        if (! $this->apply) {
            return 0;
        }

        $result = app(\App\Services\Finance\CustomerVirtualAccountProvisioner::class)->provision(true, $this->actorId());
        $created = count($result['created']);

        if ($created > 0) {
            $this->log('company_virtual_accounts', 'info', "Generated {$created} VA untuk customer yang belum punya VA.", [
                'target_table' => 'company_virtual_accounts',
            ]);
        }
        if ($result['error']) {
            $this->log('company_virtual_accounts', 'warning', 'VA otomatis berhenti: '.$result['error'], [
                'target_table' => 'company_virtual_accounts',
            ]);
        }

        return $created;
    }

    /**
     * Turunkan nomor VA ke kontrak yang menunjuknya.
     *
     * MsVirtualAccount.ContractNo memang sering NULL (VA dipegang per customer, bukan
     * per kontrak), jadi ini hanya berjalan untuk baris yang benar-benar mengisinya.
     * Kolom contracts.virtual_account cuma diisi kalau masih kosong: nilai yang sudah
     * ada bisa berasal dari VA yang digenerate sistem, dan import tidak boleh menimpanya.
     */
    protected function stampVirtualAccountOnContract(array $row, string $accountNumber, ?int $customerId, ?string $sourceKey): void
    {
        $contractNo = $this->cleanString($row['ContractNo'] ?? null);

        if (!$contractNo || !$this->apply) {
            return;
        }

        $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($contractNo), 'contracts');

        if (!$contractId) {
            return;
        }

        $contract = DB::table('contracts')->where('id', $contractId)->first();

        if (!$contract || filled($contract->virtual_account ?? null)) {
            return;
        }

        // Kontrak milik customer lain berarti ContractNo-nya nyasar; jangan ditempel.
        if ($customerId && ($contract->customer_id ?? null) && (int) $contract->customer_id !== (int) $customerId) {
            $this->log('company_virtual_accounts', 'warning', sprintf(
                'Virtual account "%s" menunjuk kontrak %s milik customer lain - tautan kontrak dilewati.',
                $accountNumber,
                $contractNo
            ), [
                'source_table' => 'MsVirtualAccount',
                'source_key' => $sourceKey,
                'target_table' => 'contracts',
                'target_id' => $contractId,
            ]);

            return;
        }

        DB::table('contracts')->where('id', $contractId)->update([
            'virtual_account' => $accountNumber,
            'updated_at' => now(),
        ]);
    }

    protected function buildings(): array
    {
        return $this->runStep('buildings', 'MsBuilding', 'BuildingCode', function (array $row) {
            $sourceKey = $this->makeKey($row['BuildingCode'] ?? null);
            $name = $this->cleanString($row['BuildingName'] ?? null);
            $area = $this->resolveSourceArea($row['AreaService'] ?? null);
            $city = $this->resolveSourceCity($row['City'] ?? null, $area['city_name'] ?? null);
            $address = $this->cleanString($row['Address'] ?? null) ?: $name;
            $phone = $this->normalizePhoneLike($row['Phone'] ?? null);
            $fax = $this->normalizePhoneLike($row['Fax'] ?? null);

            if (!$sourceKey || !$name) {
                return $this->failedRow('Building code or name is empty.');
            }

            if (!$city['target_city_id'] && ($city['name'] || $area['city_name'])) {
                $this->log('buildings', 'warning', sprintf(
                    'Building "%s" (%s): city "%s" has no match in local cities table.',
                    $name,
                    $sourceKey,
                    $city['name'] ?? $area['city_name']
                ), [
                    'source_table' => 'MsBuilding',
                    'source_key' => $sourceKey,
                ]);
            }

            $zipCode = $this->cleanString($row['ZipCode'] ?? null);
            $city = $this->disambiguateCityByPostalCode($city, $zipCode);
            $district = $this->resolveBuildingDistrict(
                $area['name'] ?? null,
                $city['target_city_id'] ?? null,
                $zipCode,
                $city['name'] ?? $area['city_name'] ?? null,
                $city['target_province_id'] ?? null
            );

            return $this->syncRecord('buildings', 'MsBuilding', $sourceKey, 'buildings', [
                'nama_gedung' => $name,
                'alamat_1' => $address,
            ], array_merge([
                'name' => $name,
                'address' => $address,
                'postal_code' => $this->cleanString($row['ZipCode'] ?? null),
                'kode_pos' => $this->cleanString($row['ZipCode'] ?? null),
                'city_id' => $city['target_city_id'] ?? null,
                'province_id' => $city['target_province_id'] ?? null,
                'phone_1' => $phone,
                'fax' => $fax,
                'description' => $this->buildSourceDescription([
                    'BuildingCode' => $sourceKey,
                    'Branch' => $this->cleanString($row['Branch'] ?? null),
                    'AreaServiceCode' => $this->cleanString($row['AreaService'] ?? null),
                    'AreaServiceName' => $area['name'] ?? null,
                ]),
                'notes' => $this->buildSourceDescription([
                    'CityName' => $city['name'] ?? null,
                    'AreaCity' => $area['city_name'] ?? null,
                ]),
                'status_update' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], array_filter($district, fn ($value) => $value !== null)), $row);
        });
    }

    protected function building_customers(): array
    {
        return $this->runStep('building_customers', 'MsCustomerBuilding', 'CustCode', function (array $row) {
            $customerKey = $this->makeKey($row['CustCode'] ?? null);
            $buildingKey = $this->makeKey($row['BuildingCode'] ?? null);
            $sourceKey = $this->makeKey([$customerKey, $buildingKey]);
            $customerId = $this->findMappedTargetId('MsCustomer', $customerKey, 'customers');
            $buildingId = $this->findMappedTargetId('MsBuilding', $buildingKey, 'buildings');

            if (!$customerId || !$buildingId) {
                return $this->skippedRow('Building customer relation has unresolved customer or building.', $sourceKey);
            }

            return $this->syncRecord('building_customers', 'MsCustomerBuilding', $sourceKey, 'building_customers', [
                'building_id' => $buildingId,
                'customer_id' => $customerId,
            ], [
                'unit_number' => null,
                'floor' => null,
                'notes' => $this->buildSourceDescription(['SourceBuildingCode' => $buildingKey]),
                'is_active' => $this->yesNoToBool($row['FgActive'] ?? null, true),
            ], $row);
        });
    }

    protected function runStep(string $step, string $sourceTable, string $orderBy, callable $mapper, ?callable $scope = null): array
    {
        $query = $this->source()->table($sourceTable)->orderBy($orderBy);
        $query = $this->applyActiveOnlyScope($step, $query);
        if ($scope) {
            $query = $scope($query) ?? $query;
        }

        return $this->runRows($step, $sourceTable, $query->get()->map(fn ($row) => (array) $row)->all(), $mapper);
    }

    /**
     * Filter FgActive untuk step di ACTIVE_ONLY_STEPS (UAT 19 Nov 2026).
     *
     * Yang dibuang hanya FgActive = 'N'; NULL / kosong tetap ikut, sama dengan arti
     * yesNoToBool($row['FgActive'], true) yang dipakai mapper selama ini dan dengan filter
     * pivot MsBranchUser/MsDeptUser di export users (ISNULL(FgActive, 'Y') <> 'N').
     */
    protected function applyActiveOnlyScope(string $step, $query)
    {
        if (!in_array($step, self::ACTIVE_ONLY_STEPS, true) || !config('catalyst-import.active_only', true)) {
            return $query;
        }

        $inUse = $step === 'buildings' ? $this->inactiveBuildingCodesInUse() : [];

        return $query->where(function ($inner) use ($inUse) {
            $inner->whereNull('FgActive')->orWhere('FgActive', '<>', 'N');
            if ($inUse) {
                $inner->orWhereIn('BuildingCode', $inUse);
            }
        });
    }

    /**
     * Pak Hengky 29 Des 2026 (MKS-AG/24-11/0004-1): gedung dinonaktifkan supaya tidak dipakai di
     * kontrak baru, tetapi kontrak yang masih jalan tetap butuh gedung itu untuk ruangannya.
     *
     * @return array<int, string>
     */
    protected function inactiveBuildingCodesInUse(): array
    {
        return $this->source()->table('MKTContractDt')
            ->join('MsBuilding', 'MsBuilding.BuildingCode', '=', 'MKTContractDt.Building')
            ->where('MsBuilding.FgActive', 'N')
            ->distinct()
            ->get(['MKTContractDt.TransNmbr', 'MsBuilding.BuildingCode'])
            ->filter(fn ($row) => $this->contractPassesClientFilter($row->TransNmbr))
            ->pluck('BuildingCode')
            ->unique()
            ->values()
            ->all();
    }

    protected function runRows(string $step, string $sourceTable, array $rows, callable $mapper): array
    {
        $stats = $this->blankStats();
        $totalRows = count($rows);

        foreach ($rows as $row) {
            $stats['processed']++;

            try {
                $result = $mapper($row);
            } catch (Throwable $e) {
                $result = $this->failedRow($e->getMessage());
            }

            $action = $result['action'] ?? 'skipped';
            $stats[$action] = ($stats[$action] ?? 0) + 1;

            if (in_array($action, ['failed', 'skipped'], true) && !empty($result['message'])) {
                $this->log($step, 'warning', $result['message'] ?? 'Import row failed.', [
                    'source_table' => $sourceTable,
                    'source_key' => $result['source_key'] ?? null,
                    'row' => $row,
                ]);
            }

            if ($stats['processed'] % $this->heartbeatEvery === 0) {
                $this->heartbeat($step, $stats, $totalRows);
            }
        }

        $this->heartbeat($step, $stats, $totalRows, true);

        return ['stats' => $stats];
    }

    protected function syncRecord(string $step, string $sourceTable, string $sourceKey, string $targetTable, array $match, array $payload, array $row, bool $allowFallbackMatch = true): array
    {
        $payload = $this->filterPayload($targetTable, array_merge($match, $payload));
        $match = Arr::only($payload, array_keys($match));

        if ($payload === [] || $match === []) {
            return $this->failedRow('Target payload or match columns are empty after filtering.', $sourceKey);
        }

        $existing = null;
        $targetId = $this->findMappedTargetId($sourceTable, $sourceKey, $targetTable);

        if ($targetId && $targetId > 0) {
            $existing = DB::table($targetTable)->where('id', $targetId)->first();
        }

        // Some callers pass a "match" that is only meaningful when its values are
        // non-null (e.g. a resolved category/type). When every value collapsed to
        // null, the fallback lookup below would match ANY other row with the same
        // all-null combination - silently merging unrelated source rows into one
        // target record. Skip the fallback in that case; sourceKey-based mapping
        // is still reliable, so we simply insert a fresh row instead.
        if (!$existing && $allowFallbackMatch) {
            $existing = $this->findTargetRecord($targetTable, $match);
            $targetId = $existing->id ?? null;
        }

        if (!$existing) {
            $targetId = $this->apply ? $this->insertTargetRecord($targetTable, $payload) : $this->nextTempId();
            $this->rememberMap($sourceTable, $sourceKey, $targetTable, $targetId, $row);
            return ['action' => 'inserted', 'target_id' => $targetId];
        }

        if (!$this->payloadDiffers((array) $existing, $payload)) {
            $this->rememberMap($sourceTable, $sourceKey, $targetTable, (int) $existing->id, $row);
            return ['action' => 'skipped', 'target_id' => (int) $existing->id];
        }

        if ($this->apply) {
            $update = Arr::except($payload, ['created_at', 'created_by']);
            if (in_array('updated_at', $this->columns($targetTable), true)) {
                $update['updated_at'] = now();
            }
            if (in_array('updated_by', $this->columns($targetTable), true)) {
                $update['updated_by'] = $this->actorId();
            }
            DB::table($targetTable)->where('id', $existing->id)->update($update);
        }

        $this->rememberMap($sourceTable, $sourceKey, $targetTable, (int) $existing->id, $row);
        return ['action' => 'updated', 'target_id' => (int) $existing->id];
    }

    protected function insertTargetRecord(string $targetTable, array $payload): int
    {
        $columns = $this->columns($targetTable);
        if (in_array('created_at', $columns, true) && !array_key_exists('created_at', $payload)) {
            $payload['created_at'] = now();
        }
        if (in_array('updated_at', $columns, true) && !array_key_exists('updated_at', $payload)) {
            $payload['updated_at'] = now();
        }
        if (in_array('created_by', $columns, true) && !array_key_exists('created_by', $payload)) {
            $payload['created_by'] = $this->actorId();
        }
        if (in_array('updated_by', $columns, true) && !array_key_exists('updated_by', $payload)) {
            $payload['updated_by'] = $this->actorId();
        }

        return (int) DB::table($targetTable)->insertGetId($payload);
    }

    protected function findMappedTargetId(string $sourceTable, ?string $sourceKey, string $targetTable): ?int
    {
        if (!$sourceKey) {
            return null;
        }

        $runtime = $this->runtimeMap[$sourceTable][$targetTable][$sourceKey] ?? null;
        if ($runtime !== null) {
            return $runtime;
        }

        return DB::table('source_import_maps')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', $sourceTable)
            ->where('source_key', $sourceKey)
            ->where('target_table', $targetTable)
            ->value('target_id');
    }

    /**
     * Resolve ProductCode Catalyst -> master_rentals.id.
     *
     * Peta MsProduct->master_rentals hanya ditulis step `master_rentals`, dan step itu ada di
     * DISABLED_STEPS sejak rental berasal dari Master Product.xlsx (24 Agu 2026). Tanpa fallback,
     * SETIAP baris quotation_rentals / quotation_details / contract_rentals gagal dengan
     * "Master rental missing" - SQ dan kontrak hasil import jadi tidak punya rental sama sekali.
     *
     * Fallback ke master_rentals.rental_code setara persis dengan peta yang hilang: step
     * master_rentals dulu memakai makeKey(ProductCode) sebagai kunci peta SEKALIGUS sebagai
     * rental_code (lihat master_rentals()). Peta tetap dicoba lebih dulu supaya perilaku tidak
     * berubah kalau suatu saat step itu dihidupkan lagi.
     */
    protected function resolveMasterRentalId($productCode): ?int
    {
        $key = $this->makeKey($productCode);

        if (!$key) {
            return null;
        }

        $mapped = $this->findMappedTargetId('MsProduct', $key, 'master_rentals');
        if ($mapped) {
            return (int) $mapped;
        }

        if (array_key_exists($key, $this->masterRentalIdByCodeCache)) {
            return $this->masterRentalIdByCodeCache[$key];
        }

        $id = DB::table('master_rentals')->where('rental_code', $key)->value('id');

        return $this->masterRentalIdByCodeCache[$key] = $id ? (int) $id : null;
    }

    /**
     * Kode branch ADS dari kolom Branch milik dokumen Catalyst (mis. MKTQuotationHd.Branch).
     *
     * Dipakai untuk menomori dokumen turunan yang tidak punya nomor sendiri di Catalyst.
     * Lebih tepercaya daripada menebak lewat lokasi gedung, karena branches.city_id di sini
     * sebagian besar menunjuk "Jakarta Barat" mengikuti data MsBranch.City milik klien.
     */
    protected function resolveSourceBranchCode($branchKey): ?string
    {
        $key = $this->makeKey($branchKey);

        if (!$key) {
            return null;
        }

        $branchId = $this->findMappedTargetId('MsBranch', $key, 'branches');

        if (!$branchId) {
            return null;
        }

        return $this->cleanString($this->cachedTargetRecord('branches', $branchId)->code ?? null);
    }

    protected function ensureImportMapIndexes(): void
    {
        if (!Schema::hasTable('source_import_maps')) {
            return;
        }

        $requiredIndexes = [
            'source_import_maps_source_target_unique',
            'source_import_maps_target_table_target_id_index',
        ];

        $existingIndexes = collect(DB::select('SHOW INDEX FROM source_import_maps'))
            ->pluck('Key_name')
            ->unique()
            ->values()
            ->all();

        foreach ($requiredIndexes as $indexName) {
            if (!in_array($indexName, $existingIndexes, true)) {
                throw new RuntimeException(
                    'source_import_maps belum punya index lookup yang dibutuhkan. ' .
                    'Jalankan php artisan migrate untuk apply migration terbaru, lalu ulangi import.'
                );
            }
        }
    }

    protected function warmRuntimeMap(): void
    {
        if (!Schema::hasTable('source_import_maps')) {
            return;
        }

        DB::table('source_import_maps')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->select('id', 'source_table', 'source_key', 'target_table', 'target_id')
            ->orderBy('id')
            ->chunkById(5000, function ($rows): void {
                foreach ($rows as $row) {
                    $this->runtimeMap[$row->source_table][$row->target_table][$row->source_key] = (int) $row->target_id;
                }
            });
    }

    protected function heartbeat(string $step, array $stats, int $totalRows, bool $final = false): void
    {
        DB::table('source_import_batches')->where('id', $this->batchId)->update([
            'updated_at' => now(),
        ]);

        if (!$final && is_callable($this->progressCallback)) {
            ($this->progressCallback)($step, [
                'partial' => true,
                'total' => $totalRows,
                'stats' => $stats,
            ]);
        }
    }

    protected function rememberMap(string $sourceTable, string $sourceKey, string $targetTable, int $targetId, array $row): void
    {
        $this->runtimeMap[$sourceTable][$targetTable][$sourceKey] = $targetId;

        if (!$this->apply || $targetId < 1) {
            return;
        }

        DB::table('source_import_maps')->updateOrInsert(
            [
                'source_system' => self::SOURCE_SYSTEM,
                'source_table' => $sourceTable,
                'source_key' => $sourceKey,
                'target_table' => $targetTable,
            ],
            [
                'target_id' => $targetId,
                'source_hash' => sha1(json_encode($row)),
                'last_batch_id' => $this->batchId,
                'last_imported_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    protected function findTargetRecord(string $targetTable, array $match): ?object
    {
        $query = DB::table($targetTable);
        foreach ($match as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
        return $query->first();
    }

    protected function filterPayload(string $targetTable, array $payload): array
    {
        $allowed = array_flip($this->columns($targetTable));
        return array_filter(
            Arr::where($payload, fn ($value, $key) => isset($allowed[$key])),
            fn ($value) => !($value === '' || $value === [])
        );
    }

    protected function columns(string $targetTable): array
    {
        return $this->tableColumns[$targetTable] ??= Schema::getColumnListing($targetTable);
    }

    protected function payloadDiffers(array $existing, array $payload): bool
    {
        foreach ($payload as $column => $value) {
            if ($this->normalizeCompare($existing[$column] ?? null) !== $this->normalizeCompare($value)) {
                return true;
            }
        }
        return false;
    }

    /** Koneksi baca ke database Catalyst (dipakai perintah repair yang membaca sumber langsung). */
    public function sourceConnection()
    {
        return $this->source();
    }

    /** Header MKTQuotationHd (revisi terakhir) untuk nomor SQ, dipakai perintah repair. */
    public function sourceQuotationHeaderFor(?string $quotationNumber): ?array
    {
        $header = $this->findSourceQuotationHeader($quotationNumber);

        return $header ? (array) $header : null;
    }

    /** Header MKTContractHd untuk nomor kontrak, dipakai perintah repair. */
    public function sourceContractHeaderFor(?string $contractNumber): ?array
    {
        $key = $this->makeKey(trim((string) $contractNumber));

        return $key ? ($this->sourceContractHeadersByNumber()[$key] ?? null) : null;
    }

    protected function source()
    {
        $name = config('catalyst-import.connection_name', 'catalyst_import');

        if (!config("database.connections.$name")) {
            $connection = [
                'driver' => config('catalyst-import.source.driver', 'sqlsrv'),
                'host' => config('catalyst-import.source.host'),
                'port' => config('catalyst-import.source.port'),
                'database' => config('catalyst-import.source.database'),
                'charset' => config('catalyst-import.source.charset', 'utf8'),
                'prefix' => config('catalyst-import.source.prefix', ''),
                'prefix_indexes' => true,
                'encrypt' => config('catalyst-import.source.encrypt', false),
                'trust_server_certificate' => config('catalyst-import.source.trust_server_certificate', true),
                'trusted_connection' => config('catalyst-import.source.trusted_connection', false),
            ];

            $username = config('catalyst-import.source.username');
            $password = config('catalyst-import.source.password');

            if (!blank($username)) {
                $connection['username'] = $username;
            }

            if (!blank($password)) {
                $connection['password'] = $password;
            }

            config([
                "database.connections.$name" => $connection,
            ]);
        }

        return DB::connection($name);
    }

    /**
     * Alamat customer = MsCustomer.Address1/Address2; alamat MsCustAddress (pengiriman/invoice)
     * HANYA dipakai bila keduanya kosong. DR 30 Nov 2026: keduanya dulu digabung sehingga alamat
     * tampil dobel ("Jl. Braga No.10, Braga Jl. Braga No.10").
     */
    protected function customerAddressFromSource(array $row, array $fallbackAddress): ?string
    {
        return $this->combineLines($row['Address1'] ?? null, $row['Address2'] ?? null)
            ?? $this->combineLines($fallbackAddress['address_1'] ?? null, $fallbackAddress['address_2'] ?? null);
    }

    /**
     * Perbaiki customer yang SUDAH diimport (tanpa import ulang): alamat yang masih persis hasil
     * penggabungan lama diganti alamat MsCustomer saja, dan city_id yang kosong diisi dari
     * MsCustomer.City (atau kota alamat MsCustAddress). Alamat yang sudah diubah user di KGI dan
     * city_id yang sudah terisi tidak disentuh.
     *
     * @return array<string, int>
     */
    public function repairImportedCustomerAddressAndCity(bool $apply): array
    {
        $this->loadSourceLookups();
        $this->loadTargetCityLookup();
        $stats = ['source_rows' => 0, 'mapped' => 0, 'address_fixed' => 0, 'address_edited_in_kgi' => 0, 'city_filled' => 0, 'city_unresolved' => 0];

        foreach ($this->source()->table('MsCustomer')->whereNotNull('CustCode')->get() as $sourceRow) {
            $row = (array) $sourceRow;
            $stats['source_rows']++;
            $sourceKey = $this->makeKey($row['CustCode'] ?? null);
            $customerId = $this->findMappedTargetId('MsCustomer', $sourceKey, 'customers');
            $customer = $customerId ? DB::table('customers')->where('id', $customerId)->first(['id', 'address', 'city_id', 'city']) : null;
            if (! $customer) {
                continue;
            }
            $stats['mapped']++;

            $fallbackAddress = $this->sourceCustomerAddressLookup[$sourceKey] ?? [];
            $update = [];

            $oldCombined = $this->combineLines(
                $row['Address1'] ?? null,
                $row['Address2'] ?? null,
                $fallbackAddress['address_1'] ?? null,
                $fallbackAddress['address_2'] ?? null,
            );
            $correct = $this->customerAddressFromSource($row, $fallbackAddress);
            if ((string) $customer->address !== (string) $correct) {
                if ((string) $customer->address === (string) $oldCombined) {
                    $update['address'] = $correct;
                    $stats['address_fixed']++;
                } else {
                    $stats['address_edited_in_kgi']++;
                }
            }

            if (! $customer->city_id) {
                $city = $this->resolveSourceCity($row['City'] ?? null);
                if (($city['target_city_id'] ?? null) === null && ! empty($fallbackAddress['city_code'])) {
                    $city = $this->resolveSourceCity($fallbackAddress['city_code']);
                }
                if ($city['target_city_id'] ?? null) {
                    $update['city_id'] = $city['target_city_id'];
                    if (blank($customer->city) && filled($city['name'] ?? null)) {
                        $update['city'] = $city['name'];
                    }
                    $stats['city_filled']++;
                } else {
                    $stats['city_unresolved']++;
                }
            }

            if ($update && $apply) {
                DB::table('customers')->where('id', $customer->id)->update($update);
            }
        }

        return $stats;
    }

    protected function loadSourceLookups(): void
    {
        $this->sourceCityLookup = $this->source()->table('MsCity')
            ->get()
            ->mapWithKeys(fn ($row) => [$this->makeKey($row->CityCode ?? null) => ['name' => $this->cleanString($row->CityName ?? null)]])
            ->all();

        $this->sourceAreaLookup = $this->source()->table('V_MsAreaService')
            ->get()
            ->mapWithKeys(fn ($row) => [$this->makeKey($row->AreaService ?? null) => [
                'name' => $this->cleanString($row->AreaServiceName ?? null),
                'city_name' => $this->cleanString($row->CityName ?? null),
            ]])
            ->all();

        $this->sourceCustomerTypeLookup = $this->source()->table('MsCustType')
            ->get()
            ->mapWithKeys(fn ($row) => [$this->makeKey($row->CustTypeCode ?? null) => $this->cleanString($row->CustTypeName ?? null)])
            ->all();

        $this->sourceCustomerAddressLookup = [];
        $addressRows = $this->source()->table('MsCustAddress')
            ->orderBy('CustCode')
            ->orderBy('DeliveryCode')
            ->get([
                'CustCode',
                'DeliveryCode',
                'DeliveryName',
                'DeliveryType',
                'DeliveryAddr1',
                'DeliveryAddr2',
                'City',
                'ZipCode',
                'PhoneNo',
                'Fax',
                'ContactPerson',
                'FgActive',
            ]);

        foreach ($addressRows as $row) {
            $customerKey = $this->makeKey($row->CustCode ?? null);
            if (!$customerKey) {
                continue;
            }

            $candidate = [
                'delivery_code' => $this->cleanString($row->DeliveryCode ?? null),
                'delivery_name' => $this->cleanString($row->DeliveryName ?? null),
                'delivery_type' => $this->cleanString($row->DeliveryType ?? null),
                'address_1' => $this->cleanString($row->DeliveryAddr1 ?? null),
                'address_2' => $this->cleanString($row->DeliveryAddr2 ?? null),
                'city_code' => $this->cleanString($row->City ?? null),
                'postal_code' => $this->cleanString($row->ZipCode ?? null),
                'phone' => $this->normalizePhoneLike($row->PhoneNo ?? null),
                'fax' => $this->normalizePhoneLike($row->Fax ?? null),
                'contact_person' => $this->cleanString($row->ContactPerson ?? null),
                'is_active' => $this->yesNoToBool($row->FgActive ?? null, true),
            ];

            if (!isset($this->sourceCustomerAddressLookup[$customerKey])) {
                $this->sourceCustomerAddressLookup[$customerKey] = $candidate;
                continue;
            }

            if ($this->scoreSourceCustomerAddress($candidate) > $this->scoreSourceCustomerAddress($this->sourceCustomerAddressLookup[$customerKey])) {
                $this->sourceCustomerAddressLookup[$customerKey] = $candidate;
            }
        }
    }

    protected function loadTargetCityLookup(): void
    {
        if (!Schema::hasTable('cities')) {
            return;
        }

        // City and Province both use SoftDeletes - exclude soft-deleted rows
        // (join the province on deleted_at IS NULL too) so we never map a
        // building to an id that Building::city()/province() (plain Eloquent
        // belongsTo) will refuse to resolve.
        $rows = DB::table('cities')
            ->leftJoin('provinces', function ($join) {
                $join->on('provinces.id', '=', 'cities.province_id')
                    ->whereNull('provinces.deleted_at');
            })
            ->whereNull('cities.deleted_at')
            ->select('cities.id', 'cities.name', 'cities.province_id', 'provinces.id as joined_province_id', 'provinces.name as province_name')
            ->get();

        foreach ($rows as $row) {
            $target = [
                'id' => (int) $row->id,
                'province_id' => $row->joined_province_id ? (int) $row->joined_province_id : null,
                'province_name' => $this->cleanString($row->province_name),
            ];

            foreach ($this->cityLookupKeys($row->name) as $key) {
                if ($key && !isset($this->targetCityLookup[$key])) {
                    $this->targetCityLookup[$key] = $target;
                }
            }
        }
    }

    /**
     * Local city names sometimes carry a bracketed alias, e.g. "SURAKARTA (SOLO)"
     * or "BULUNGAN (BULONGAN)". Catalyst's MsCity/AreaService names are plain
     * ("Surakarta"), so register the full name, the part before the bracket, and
     * the alias inside the bracket as separate lookup keys.
     */
    protected function cityLookupKeys(string $name): array
    {
        $keys = [$this->normalizePlace($name)];

        if (preg_match('/^(.*?)\(([^)]+)\)\s*$/', trim($name), $matches)) {
            $keys[] = $this->normalizePlace($matches[1]);
            $keys[] = $this->normalizePlace($matches[2]);
        }

        return array_values(array_filter(array_unique($keys)));
    }

    protected function loadTargetRentalLookups(): void
    {
        if (Schema::hasTable('rental_service_frequencies')) {
            $rows = DB::table('rental_service_frequencies')
                ->whereNull('deleted_at')
                ->get(['id', 'code', 'name', 'frequency_months', 'frequency_times_per_month']);

            foreach ($rows as $row) {
                $months = (int) ($row->frequency_months ?? 0);
                $times = (int) ($row->frequency_times_per_month ?? 0);

                if ($months > 0 && $times > 0) {
                    $this->targetRentalServiceFrequencyLookup[$months . 'x' . $times] = (int) $row->id;
                }

                $code = $this->makeKey($row->code ?? null);
                if ($code) {
                    $this->targetRentalServiceFrequencyLookup['code:' . Str::upper($code)] = (int) $row->id;
                }

                $name = $this->normalizeLookupKey($row->name ?? null);
                if ($name) {
                    $this->targetRentalServiceFrequencyLookup['name:' . $name] = (int) $row->id;
                }
            }
        }

        if (Schema::hasTable('product_categories')) {
            $rows = DB::table('product_categories')
                ->whereNull('deleted_at')
                ->get(['id', 'code', 'name', 'sku_prefix']);

            foreach ($rows as $row) {
                foreach (array_filter([
                    $this->normalizeLookupKey($row->name ?? null),
                    $this->normalizeLookupKey($row->code ?? null),
                    $this->normalizeLookupKey($row->sku_prefix ?? null),
                ]) as $key) {
                    $this->targetProductCategoryLookup[$key] ??= (int) $row->id;
                }
            }
        }

        if (Schema::hasTable('product_types')) {
            $rows = DB::table('product_types')
                ->whereNull('deleted_at')
                ->get(['id', 'sku_prefix', 'name', 'product_category_id']);

            foreach ($rows as $row) {
                foreach (array_filter([
                    $this->normalizeLookupKey($row->name ?? null),
                    $this->normalizeLookupKey($row->sku_prefix ?? null),
                ]) as $key) {
                $this->targetProductTypeLookup[$key] ??= (int) $row->id;
            }

            $this->targetProductTypeCategoryLookup[(int) $row->id] = $row->product_category_id ? (int) $row->product_category_id : null;
        }
        }

        if (Schema::hasTable('master_products')) {
            DB::table('master_products')
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->select('id', 'product_category_id', 'product_type_id')
                ->orderBy('id')
                ->chunkById(5000, function ($rows): void {
                    foreach ($rows as $row) {
                        $this->targetMasterProductCategoryLookup[(int) $row->id] = $row->product_category_id ? (int) $row->product_category_id : null;
                        $this->targetMasterProductTypeLookup[(int) $row->id] = $row->product_type_id ? (int) $row->product_type_id : null;

                        if ($row->product_type_id) {
                            $this->targetMasterProductIdsByTypeLookup[(int) $row->product_type_id][] = (int) $row->id;
                        }

                        if ($row->product_category_id) {
                            $this->targetMasterProductIdsByCategoryLookup[(int) $row->product_category_id][] = (int) $row->id;
                        }
                    }
                });
        }
    }

    protected function sourceMarketingRentalProductCodes(): array
    {
        if ($this->sourceMarketingRentalProductCodes !== []) {
            return $this->sourceMarketingRentalProductCodes;
        }

        $quotationCodes = $this->source()->table('MKTQuotationRental')
            ->whereNotNull('Product')
            ->pluck('Product')
            ->map(fn ($value) => $this->cleanString($value))
            ->filter()
            ->all();

        $contractCodes = $this->source()->table('MKTContractDt')
            ->whereNotNull('Product')
            ->pluck('Product')
            ->map(fn ($value) => $this->cleanString($value))
            ->filter()
            ->all();

        $this->sourceMarketingRentalProductCodes = array_values(array_unique([
            ...$quotationCodes,
            ...$contractCodes,
        ]));

        return $this->sourceMarketingRentalProductCodes;
    }

    protected function resolveSourceCity($code, ?string $fallbackName = null): array
    {
        $key = $this->makeKey($code);
        $name = $this->sourceCityLookup[$key]['name'] ?? null;
        $target = $name ? ($this->targetCityLookup[$this->normalizePlace($name)] ?? null) : null;

        // MsCity has no usable match (missing/unmapped code, or the name doesn't
        // exist in our local cities table). Fall back to the servicing area's
        // city name (V_MsAreaService), which is populated more reliably in
        // source data than MsBuilding.City in some Catalyst tenants.
        if (!$target && $fallbackName) {
            $fallbackTarget = $this->targetCityLookup[$this->normalizePlace($fallbackName)] ?? null;
            if ($fallbackTarget) {
                $target = $fallbackTarget;
                $name = $name ?: $fallbackName;
            }
        }

        return [
            'code' => $key,
            'name' => $name,
            'target_city_id' => $target['id'] ?? null,
            'target_province_id' => $target['province_id'] ?? null,
        ];
    }

    protected function cityPostalCodeResolver(): CityPostalCodeResolver
    {
        return $this->cityPostalCodeResolver ??= new CityPostalCodeResolver();
    }

    /**
     * Tim 30 Nov 2026: nama kota Catalyst tidak membedakan Kota/Kabupaten dan lookup nama selalu
     * jatuh ke Kabupaten. Kode pos alamat yang memutuskan (lihat CityPostalCodeResolver); tanpa
     * kode pos yang cocok, hasil lookup nama tetap dipakai.
     */
    protected function disambiguateCityByPostalCode(array $city, ?string $postalCode): array
    {
        $cityId = $city['target_city_id'] ?? null;
        if (! $cityId) {
            return $city;
        }

        $resolved = $this->cityPostalCodeResolver()->resolve((int) $cityId, $postalCode);
        if ($resolved !== (int) $cityId) {
            $city['target_city_id'] = $resolved;
            $city['target_province_id'] = $this->cityPostalCodeResolver()->provinceOf($resolved) ?? ($city['target_province_id'] ?? null);
        }

        return $city;
    }

    protected function resolveSourceArea($code): array
    {
        return $this->sourceAreaLookup[$this->makeKey($code)] ?? ['name' => null, 'city_name' => null];
    }

    protected function scoreSourceCustomerAddress(array $address): int
    {
        $score = 0;

        if (($address['is_active'] ?? false) === true) {
            $score += 50;
        }

        $deliveryType = Str::lower($this->cleanString($address['delivery_type'] ?? null) ?? '');
        $deliveryName = Str::lower($this->cleanString($address['delivery_name'] ?? null) ?? '');

        if (Str::contains($deliveryType, 'invoice') || Str::contains($deliveryName, 'invoice')) {
            $score += 25;
        }

        if (($address['delivery_code'] ?? null) === '01') {
            $score += 10;
        }

        foreach (['address_1', 'postal_code', 'city_code', 'phone'] as $column) {
            if (!empty($address[$column])) {
                $score += 2;
            }
        }

        return $score;
    }

    protected function resolveAdministrativeAreaByPostalCode(?string $postalCode, ?string $cityName = null, ?int $provinceId = null): array
    {
        $postalCode = $this->cleanString($postalCode);
        $cityName = $this->normalizePlace($cityName);
        $cacheKey = implode('|', [$postalCode, $cityName, $provinceId]);

        if (isset($this->postalAdministrativeAreaLookup[$cacheKey])) {
            return $this->postalAdministrativeAreaLookup[$cacheKey];
        }

        if (!$postalCode || !Schema::hasTable('subdistricts') || !Schema::hasTable('districts') || !Schema::hasTable('cities')) {
            return $this->postalAdministrativeAreaLookup[$cacheKey] = [];
        }

        $candidates = DB::table('subdistricts')
            ->join('districts', 'districts.id', '=', 'subdistricts.district_id')
            ->join('cities', 'cities.id', '=', 'districts.city_id')
            ->where('subdistricts.postal_code', $postalCode)
            ->when($provinceId, fn ($query) => $query->where('cities.province_id', $provinceId))
            ->get([
                'subdistricts.id as subdistrict_id',
                'districts.id as district_id',
                'cities.id as city_id',
                'cities.name as city_name',
                'cities.province_id',
            ]);

        if ($candidates->isEmpty()) {
            return $this->postalAdministrativeAreaLookup[$cacheKey] = [];
        }

        if ($cityName) {
            $filtered = $candidates->filter(fn ($row) => $this->normalizePlace($row->city_name ?? null) === $cityName)->values();
            if ($filtered->count() === 1) {
                $row = $filtered->first();
                return $this->postalAdministrativeAreaLookup[$cacheKey] = [
                    'city_id' => (int) $row->city_id,
                    'district_id' => (int) $row->district_id,
                    'subdistrict_id' => (int) $row->subdistrict_id,
                ];
            }
            if ($filtered->isNotEmpty()) {
                $candidates = $filtered;
            }
        }

        if ($candidates->count() === 1) {
            $row = $candidates->first();
            return $this->postalAdministrativeAreaLookup[$cacheKey] = [
                'city_id' => (int) $row->city_id,
                'district_id' => (int) $row->district_id,
                'subdistrict_id' => (int) $row->subdistrict_id,
            ];
        }

        return $this->postalAdministrativeAreaLookup[$cacheKey] = [];
    }

    /**
     * UAT 19 Nov 2026 (Database Mapping #14): AreaServiceName Catalyst = kecamatan. Dulu cuma
     * ditulis ke description, buildings.district_id tidak pernah diisi.
     *
     * Urutan: cocokkan nama kecamatan di dalam city_id yang sudah ter-resolve (tanpa awalan
     * "Kec."/"Kecamatan", abaikan huruf besar/spasi); kalau tidak ketemu, pakai resolver kode
     * pos yang sama dengan customers. Subdistrict hanya diisi dari resolver kode pos, dan
     * hanya kalau kecamatannya konsisten. Nilai null tidak dikirim (lihat pemanggil) supaya
     * kecamatan yang diisi manual tidak tertimpa kosong saat import diulang.
     *
     * @return array{district_id: int|null, subdistrict_id: int|null}
     */
    protected function resolveBuildingDistrict(?string $areaName, ?int $cityId, ?string $postalCode, ?string $cityName = null, ?int $provinceId = null): array
    {
        $districtId = $cityId ? $this->resolveDistrictIdByName($areaName, $cityId) : null;
        $location = $this->resolveAdministrativeAreaByPostalCode($postalCode, $cityName, $provinceId);

        if ($districtId) {
            $subdistrictId = (int) ($location['district_id'] ?? 0) === $districtId
                ? ($location['subdistrict_id'] ?? null)
                : null;

            return ['district_id' => $districtId, 'subdistrict_id' => $subdistrictId];
        }

        // Hasil kode pos yang jatuh di kota lain dibuang - lebih baik kosong daripada salah kota.
        if (!empty($location['district_id']) && (!$cityId || (int) ($location['city_id'] ?? 0) === $cityId)) {
            return [
                'district_id' => (int) $location['district_id'],
                'subdistrict_id' => isset($location['subdistrict_id']) ? (int) $location['subdistrict_id'] : null,
            ];
        }

        return ['district_id' => null, 'subdistrict_id' => null];
    }

    protected function resolveDistrictIdByName(?string $areaName, int $cityId): ?int
    {
        $key = $this->normalizeDistrictName($areaName);
        if ($key === null || !Schema::hasTable('districts')) {
            return null;
        }

        if (!isset($this->districtIdByCityLookup[$cityId])) {
            $lookup = [];
            $query = DB::table('districts')->where('city_id', $cityId);
            if (Schema::hasColumn('districts', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            foreach ($query->get(['id', 'name']) as $district) {
                $districtKey = $this->normalizeDistrictName($district->name ?? null);
                if ($districtKey === null) {
                    continue;
                }

                // Nama kembar dalam satu kota = ambigu; ditandai null supaya tidak ditebak.
                $lookup[$districtKey] = array_key_exists($districtKey, $lookup) ? null : (int) $district->id;
            }

            $this->districtIdByCityLookup[$cityId] = $lookup;
        }

        return $this->districtIdByCityLookup[$cityId][$key] ?? null;
    }

    protected function normalizeDistrictName(?string $value): ?string
    {
        $value = Str::ascii(Str::lower($this->cleanString($value) ?? ''));
        $value = preg_replace('/^\s*(kecamatan|kec)\b\.?/', ' ', $value);
        $value = preg_replace('/[^a-z0-9]+/', '', (string) $value);

        return $value === '' ? null : $value;
    }

    protected function resolveDefaultImportCompanyId(): ?int
    {
        if ($this->defaultImportCompanyId !== null) {
            return $this->defaultImportCompanyId;
        }

        $preferred = DB::table('companies')->where('id', 7)->value('id');
        if ($preferred) {
            return $this->defaultImportCompanyId = (int) $preferred;
        }

        $firstActive = DB::table('companies')
            ->where(function ($query) {
                if (Schema::hasColumn('companies', 'is_active')) {
                    $query->where('is_active', true);
                }

                if (Schema::hasColumn('companies', 'status')) {
                    $query->orWhere('status', 'active');
                }
            })
            ->orderBy('id')
            ->value('id');

        return $this->defaultImportCompanyId = $firstActive ? (int) $firstActive : null;
    }

    protected function resolveRentalServiceFrequencyId($value): ?int
    {
        $value = $this->cleanString($value);
        if (!$value) {
            return null;
        }

        $upper = Str::upper($value);

        $parsed = match ($upper) {
            '1XM' => [1, 1],
            '2XM' => [1, 2],
            '3XM' => [1, 3],
            '2B1X', '2B1X ' => [2, 1],
            default => null,
        };

        if ($parsed) {
            return $this->targetRentalServiceFrequencyLookup[$parsed[0] . 'x' . $parsed[1]] ?? null;
        }

        return $this->targetRentalServiceFrequencyLookup['code:' . $upper]
            ?? $this->targetRentalServiceFrequencyLookup['name:' . $this->normalizeLookupKey($value)]
            ?? null;
    }

    protected function resolveCatalystProductCategoryIdForProduct(array $row, ?int $productTypeId): ?int
    {
        $categoryInfoId = $this->findMappedTargetId('MsProductCategoryInfo', $this->makeKey($row['CategoryInfo'] ?? null), 'product_categories');
        if ($categoryInfoId) {
            return $categoryInfoId;
        }

        if ($productTypeId && array_key_exists($productTypeId, $this->targetProductTypeCategoryLookup)) {
            return $this->targetProductTypeCategoryLookup[$productTypeId];
        }

        return $this->resolveCatalystProductCategoryIdForType($this->makeKey($row['ProductType'] ?? null), [
            'ProductTypeName' => $row['ProductType'] ?? null,
            'ProductCategory' => $row['ProductCategory'] ?? null,
        ]);
    }

    protected function resolveCatalystProductCategoryIdForType(?string $sourceCode, array $row): ?int
    {
        $sourceCode = Str::upper($this->cleanString($sourceCode) ?? '');
        $typeName = Str::upper($this->cleanString($row['ProductTypeName'] ?? null) ?? '');
        $sourceCategory = Str::upper($this->cleanString($row['ProductCategory'] ?? null) ?? '');

        $candidates = match (true) {
            in_array($sourceCode, ['REF', 'REFD'], true) || Str::contains($typeName, 'REFILL') => ['aroma refill', 'refill'],
            in_array($sourceCode, ['HSR'], true) || Str::contains($typeName, 'HAND SANITIZER REFILL') => ['hs refill', 'refill'],
            in_array($sourceCode, ['DIS'], true) || Str::contains($typeName, 'DIFFUSER') => ['diffuser', 'ads diffuser', 'ads'],
            in_array($sourceCode, ['DSP'], true) || Str::contains($typeName, 'DISPENSER') => ['dispenser'],
            in_array($sourceCode, ['PART', 'SP'], true) || Str::contains($typeName, 'PART') => ['spare part', 'pump'],
            in_array($sourceCode, ['BTR'], true) || Str::contains($typeName, 'BATTERY') => ['battery set'],
            in_array($sourceCode, ['AF', 'JAF'], true) || Str::contains($typeName, 'FILTER') => ['aroma filter', 'air filter'],
            in_array($sourceCode, ['TRM', 'THM'], true) || Str::contains($typeName, 'THERMAL') => ['ads thermal', 'thermal251219'],
            in_array($sourceCode, ['RNT', 'RNNQR'], true) || $sourceCategory === 'RENTAL' => ['aroma delivery sys svc'],
            in_array($sourceCode, ['FA'], true) || Str::contains($typeName, 'FIXED ASSET') => ['equipment'],
            in_array($sourceCode, ['AK', 'BATK', 'BSS', 'CON', 'PK', 'PNLTY', 'PPP', 'PRL', 'PRM'], true) || $sourceCategory === 'OTHER' => ['uncategorized'],
            default => [],
        };

        foreach ($candidates as $candidate) {
            $key = $this->normalizeLookupKey($candidate);
            if ($key && isset($this->targetProductCategoryLookup[$key])) {
                return $this->targetProductCategoryLookup[$key];
            }
        }

        return null;
    }

    protected function resolveRentalDetailFrequencyMultiplier($value): int
    {
        $value = (int) ($value ?? 0);
        return $value > 0 ? $value : 1;
    }

    protected function resolveRentalDetailProductId(?string $materialKey, ?string $rentalKey, ?string $component): ?int
    {
        if ($materialKey) {
            $mapped = $this->findMappedTargetId('MsProduct', $materialKey, 'master_products');
            if ($mapped) {
                return $mapped;
            }
        }

        $componentKey = Str::upper($this->cleanString($component) ?? '');
        if (Str::contains($componentKey, ['DIFFUSER', 'DISPENSER']) && $rentalKey) {
            return $this->findMappedTargetId('MsProduct', $rentalKey, 'master_products');
        }

        return null;
    }

    protected function resolveRentalDetailCategoryId(?string $component, ?int $masterProductId): ?int
    {
        // targetMasterProductCategoryLookup carries every product id as a key, with a
        // null value for products that have no category of their own - array_key_exists
        // is true either way, so only short-circuit when the product actually has one.
        // Otherwise fall through to guessing a category from the BOM's Material Type text.
        if ($masterProductId) {
            $ownCategoryId = $this->targetMasterProductCategoryLookup[$masterProductId] ?? null;
            if ($ownCategoryId) {
                return $ownCategoryId;
            }
        }

        $component = Str::upper($this->cleanString($component) ?? '');
        if ($component === '') {
            return null;
        }

        $candidates = match (true) {
            Str::contains($component, 'DIFFUSER') => ['diffuser', 'ads diffuser', 'ads'],
            Str::contains($component, 'DISPENSER') => ['dispenser'],
            Str::contains($component, 'REFILL') => ['refill', 'aroma refill', 'hs refill'],
            Str::contains($component, 'BATTERY') || $component === 'BIN' => ['battery set', 'battery'],
            Str::contains($component, 'PART') => ['spare part', 'part'],
            Str::contains($component, 'CLEAN') => ['cleaner'],
            Str::contains($component, ['FILTER', 'THERMAL']) => ['aroma filter', 'air filter', 'ads thermal', 'thermal251219'],
            default => [$component],
        };

        foreach ($candidates as $candidate) {
            $key = $this->normalizeLookupKey($candidate);
            if ($key && isset($this->targetProductCategoryLookup[$key])) {
                return $this->targetProductCategoryLookup[$key];
            }
        }

        return null;
    }

    protected function resolveRentalDetailProductTypeId(?string $component): ?int
    {
        $component = Str::upper($this->cleanString($component) ?? '');
        if ($component === '') {
            return null;
        }

        $candidates = match (true) {
            Str::contains($component, 'DIFFUSER') => ['diffuser', 'diff'],
            Str::contains($component, 'DISPENSER') => ['dispenser', 'dsp', 'hsd'],
            Str::contains($component, 'REFILL') => ['refill', 'ref', 'ar', 'hsr'],
            Str::contains($component, 'BATTERY') || $component === 'BIN' => ['battery', 'btr'],
            Str::contains($component, 'PART') => ['part'],
            Str::contains($component, 'CLEAN') => ['cleaner', 'clean'],
            default => [$component],
        };

        foreach ($candidates as $candidate) {
            $key = $this->normalizeLookupKey($candidate);
            if ($key && isset($this->targetProductTypeLookup[$key])) {
                return $this->targetProductTypeLookup[$key];
            }
        }

        return null;
    }

    protected function resolveRentalDetailSelectedProductIds(
        ?string $rentalKey,
        ?string $component,
        ?int $masterProductId,
        ?int $productTypeId,
        ?int $productCategoryId
    ): array
    {
        $productId = $this->resolveRentalDetailDefaultProductId(
            $rentalKey,
            $component,
            $masterProductId,
            $productTypeId,
            $productCategoryId
        );

        return $productId ? [$productId] : [];
    }

    protected function resolveRentalDetailDefaultProductId(
        ?string $rentalKey,
        ?string $component,
        ?int $masterProductId,
        ?int $productTypeId,
        ?int $productCategoryId
    ): ?int
    {
        if ($masterProductId) {
            return $masterProductId;
        }

        $component = Str::upper($this->cleanString($component) ?? '');
        $rentalProductId = $rentalKey ? $this->findMappedTargetId('MsProduct', $rentalKey, 'master_products') : null;

        if (
            $rentalProductId
            && Str::contains($component, ['DIFFUSER', 'DISPENSER', 'REFILL'])
            && $this->matchesRentalDetailProductContext($rentalProductId, $productTypeId, $productCategoryId)
        ) {
            return $rentalProductId;
        }

        $candidates = [];

        if ($productTypeId) {
            $candidates = $this->targetMasterProductIdsByTypeLookup[$productTypeId] ?? [];
        }

        if ($candidates === [] && $productCategoryId) {
            $candidates = $this->targetMasterProductIdsByCategoryLookup[$productCategoryId] ?? [];
        }

        $candidates = array_values(array_unique(array_filter(array_map('intval', $candidates))));

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    protected function matchesRentalDetailProductContext(int $productId, ?int $productTypeId, ?int $productCategoryId): bool
    {
        if ($productTypeId && ($this->targetMasterProductTypeLookup[$productId] ?? null) !== $productTypeId) {
            return false;
        }

        if ($productCategoryId && ($this->targetMasterProductCategoryLookup[$productId] ?? null) !== $productCategoryId) {
            return false;
        }

        return true;
    }

    protected function syncRentalDetailMaterials(int $detailId, array $productIds): void
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        DB::table('rental_detail_materials')
            ->where('rental_detail_id', $detailId)
            ->delete();

        foreach ($productIds as $index => $productId) {
            DB::table('rental_detail_materials')->updateOrInsert(
                [
                    'rental_detail_id' => $detailId,
                    'master_product_id' => $productId,
                ],
                [
                    'is_selected' => true,
                    'sort_order' => $index,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }
    }

    protected function resolveCompanyType(?string $value): string
    {
        $value = Str::lower($this->cleanString($value) ?? '');
        return str_contains($value, 'pt') ? 'pt'
            : (str_contains($value, 'cv') ? 'cv'
            : (str_contains($value, 'ud') ? 'ud' : 'other'));
    }

    protected function resolveSteps(array $requestedSteps, bool $includeDependencies = true, array $excludeSteps = []): array
    {
        // Kalau SEMUA yang diminta ternyata step yang dimatikan, tolak terang-terangan.
        // Tanpa ini, permintaan seperti --step=warehouse_product_links akan lolos diam-diam
        // menjalankan dependency-nya (warehouses) - jalan, tapi bukan yang diminta.
        if ($requestedSteps !== [] && array_diff($requestedSteps, self::DISABLED_STEPS) === []) {
            throw new RuntimeException($this->noValidStepsMessage($requestedSteps));
        }

        // Step yang dimatikan dibuang di semua jalur, termasuk kalau dia ikut
        // terbawa sebagai dependency step lain.
        $excludeSteps = array_values(array_unique(array_merge($excludeSteps, self::DISABLED_STEPS)));

        if ($requestedSteps === []) {
            return array_values(array_diff($this->steps, $excludeSteps));
        }

        if (! $includeDependencies) {
            $steps = array_values(array_diff(array_intersect($this->steps, $requestedSteps), $excludeSteps));
            if ($steps === []) {
                throw new RuntimeException($this->noValidStepsMessage($requestedSteps));
            }

            return $steps;
        }

        $resolved = [];
        foreach ($requestedSteps as $step) {
            $this->collectStepDependencies($step, $resolved);
        }

        $steps = array_values(array_diff(array_intersect($this->steps, $resolved), $excludeSteps));
        if ($steps === []) {
            throw new RuntimeException($this->noValidStepsMessage($requestedSteps));
        }

        return $steps;
    }

    /**
     * Pesan error yang menjelaskan kalau yang diminta ternyata step yang dimatikan,
     * supaya tidak membingungkan seperti "No valid import steps were requested."
     */
    protected function noValidStepsMessage(array $requestedSteps): string
    {
        $blocked = array_values(array_intersect($requestedSteps, self::DISABLED_STEPS));

        if ($blocked !== []) {
            return 'Step berikut sengaja dimatikan karena Product Structure, Produk, dan Rental '
                . 'sekarang bersumber dari Master Product.xlsx dan kontak customer dari Contact-261130.xlsx, bukan Catalyst: '
                . implode(', ', $blocked) . '. '
                . 'Lihat CatalystMasterDataImporter::DISABLED_STEPS kalau memang perlu dihidupkan lagi.';
        }

        return 'No valid import steps were requested.';
    }

    protected function collectStepDependencies(string $step, array &$resolved): void
    {
        if (!in_array($step, $this->steps, true)) {
            return;
        }

        foreach ($this->stepDependencies[$step] ?? [] as $dependency) {
            $this->collectStepDependencies($dependency, $resolved);
        }

        if (!in_array($step, $resolved, true)) {
            $resolved[] = $step;
        }
    }

    /**
     * Log yang cuma ditulis sekali per kunci, untuk peringatan yang berlaku
     * bagi ribuan baris sekaligus (mis. satu bank yang belum punya rekening).
     */
    protected function logOnce(string $step, string $level, string $key, string $message, array $context = []): void
    {
        if (isset($this->loggedOnceKeys[$key])) {
            return;
        }

        $this->loggedOnceKeys[$key] = true;
        $this->log($step, $level, $message, $context);
    }

    protected function blankStats(): array
    {
        return ['processed' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
    }

    protected function mergeStats(array $carry, array $stats): array
    {
        foreach ($stats as $key => $value) {
            $carry[$key] = ($carry[$key] ?? 0) + $value;
        }
        return $carry;
    }

    protected function notifyProgress(string $step, array $summary): void
    {
        if (is_callable($this->progressCallback)) {
            ($this->progressCallback)($step, $summary);
        }
    }

    protected function log(string $step, string $level, string $message, array $context = []): void
    {
        $encodedContext = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($encodedContext === false) {
            $encodedContext = json_encode([
                'context_encoding_error' => json_last_error_msg(),
                'context_preview' => Str::limit(print_r($context, true), 5000, ''),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        DB::table('source_import_logs')->insert([
            'batch_id' => $this->batchId,
            'source_system' => self::SOURCE_SYSTEM,
            'step' => $step,
            'level' => $level,
            'source_table' => $context['source_table'] ?? null,
            'source_key' => $context['source_key'] ?? null,
            'target_table' => $context['target_table'] ?? null,
            'target_id' => $context['target_id'] ?? null,
            'message' => $message,
            'context' => $encodedContext,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function failedRow(string $message, ?string $sourceKey = null): array
    {
        return ['action' => 'failed', 'message' => $message, 'source_key' => $sourceKey];
    }

    protected function skippedRow(string $message, ?string $sourceKey = null): array
    {
        return ['action' => 'skipped', 'message' => $message, 'source_key' => $sourceKey];
    }

    /**
     * Rekening (bank_payments) yang mewakili sebuah bank. Satu bank bisa punya beberapa
     * rekening, jadi yang ditandai default VA dipakai lebih dulu, lalu yang aktif.
     */
    protected function resolveBankPaymentIdForBank(int $bankId): ?int
    {
        if (array_key_exists($bankId, $this->bankPaymentIdByBankId)) {
            return $this->bankPaymentIdByBankId[$bankId];
        }

        $bankPaymentId = DB::table('bank_payments')
            ->where('bank_id', $bankId)
            ->whereNull('deleted_at')
            ->orderByDesc('is_default_va')
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->value('id');

        return $this->bankPaymentIdByBankId[$bankId] = $bankPaymentId ? (int) $bankPaymentId : null;
    }

    /**
     * Rekening spesifik yang ditunjuk baris MsVirtualAccount lewat kode MsPayType
     * (peta MsPayType -> bank_payments ditulis catalyst:import-bank-payments-export).
     * Rekening milik bank lain diabaikan supaya VA tidak nyasar ke bank yang salah.
     */
    protected function resolveBankPaymentIdForVirtualAccountRow(array $row, ?int $bankId): ?int
    {
        $payCode = $this->cleanString($this->sourceValue($row, 'PayCode', 'PaymentTo', 'PayType', 'PayTypeCode'));
        if (!$payCode) {
            return null;
        }

        $bankPaymentId = $this->findMappedTargetId('MsPayType', $payCode, 'bank_payments');
        if (!$bankPaymentId) {
            return null;
        }

        $bankPayment = DB::table('bank_payments')->where('id', $bankPaymentId)->whereNull('deleted_at')->first();
        if (!$bankPayment || ($bankId && (int) $bankPayment->bank_id !== $bankId)) {
            return null;
        }

        return (int) $bankPayment->id;
    }

    protected function cleanString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        return $value === '' || in_array(Str::lower($value), ['null', '\\n'], true) ? null : $value;
    }

    protected function normalizeEmailLike($value): ?string
    {
        $value = $this->cleanString($value);

        if ($value === null || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return Str::lower($value);
    }

    protected function normalizeDocumentNumber($value): ?string
    {
        $value = $this->cleanString($value);

        if ($value === null) {
            return null;
        }

        $value = preg_replace('#/+#', '/', $value);
        $value = preg_replace('/\s+/', ' ', (string) $value);
        $value = trim((string) $value);

        return $value === '' ? null : Str::upper($value);
    }

    protected function normalizePhoneLike($value): ?string
    {
        $value = $this->cleanString($value);

        if ($value === null || Str::contains($value, '@')) {
            return null;
        }

        $value = preg_replace('/\b(hours?|jam)\b\s*:?.*$/i', '', $value);
        $value = preg_replace('/[^0-9+\-\s()\/]/', ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        $value = trim((string) $value);

        // "-", ".", "0", "(it)": placeholder Catalyst, bukan nomor telepon.
        if (preg_match_all('/\d/', $value) < 5) {
            return null;
        }

        return Str::limit($value, 20, '');
    }

    /**
     * Isian placeholder Catalyst ("-", ".", "0", "/N", "N/A", ",", "..") -> NULL; selain itu trim.
     */
    protected function cleanPlaceholder($value): ?string
    {
        $value = $this->cleanString(preg_replace('/\s+/u', ' ', (string) ($value ?? '')));
        if ($value === null) {
            return null;
        }

        if (preg_match('/^[\s\-\.,\/0]*$/', $value) || in_array(Str::upper($value), ['N/A', 'NA', '/N', 'NONE', 'NULL', 'TIDAK ADA', '(IT)'], true)) {
            return null;
        }

        return $value;
    }

    /** Email billing (boleh beberapa alamat, "a@x.com, b@y.com"); tanpa "@" = placeholder -> NULL. */
    protected function cleanEmailList($value): ?string
    {
        $value = $this->cleanPlaceholder($value);

        return $value !== null && str_contains($value, '@') ? $value : null;
    }

    protected function yesNoToBool($value, bool $default = false): bool
    {
        $value = Str::upper($this->cleanString($value) ?? '');
        return $value === '' ? $default : in_array($value, ['Y', 'YES', '1', 'TRUE'], true);
    }

    protected function toDate($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    protected function combineLines(...$values): ?string
    {
        $values = array_values(array_filter(array_map(fn ($value) => $this->cleanString($value), $values)));
        return $values ? implode(PHP_EOL, $values) : null;
    }

    protected function buildSourceDescription(array $pairs): ?string
    {
        $lines = [];
        foreach ($pairs as $label => $value) {
            $value = $this->cleanString($value);
            if ($value !== null) {
                $lines[] = $label . ': ' . $value;
            }
        }
        return $lines ? implode(PHP_EOL, $lines) : null;
    }

    protected function surveyBuildingDisplayName($building): ?string
    {
        return $this->cleanString($building->nama_gedung ?? null)
            ?: $this->cleanString($building->name ?? null);
    }

    protected function surveyBuildingAddress($building): ?string
    {
        return $this->cleanString($building->alamat_1 ?? null)
            ?: $this->cleanString($building->address ?? null);
    }

    protected function surveyBuildingPostalCode($building): ?string
    {
        return $this->cleanString($building->postal_code ?? null)
            ?: $this->cleanString($building->kode_pos ?? null);
    }

    protected function surveyBuildingCity($building): ?string
    {
        return $this->cleanString($building->city ?? null)
            ?: $this->extractLabelValue($building->notes ?? null, 'CityName')
            ?: $this->extractLabelValue($building->notes ?? null, 'AreaCity');
    }

    protected function extractLabelValue($text, string $label): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (str_starts_with($line, $label . ':')) {
                return $this->cleanString(trim(substr($line, strlen($label) + 1)));
            }
        }

        return null;
    }

    /**
     * Ambil nilai kolom sumber tanpa peduli besar-kecil hurufnya.
     *
     * Baris sumber diambil dengan SELECT * lalu di-cast jadi array, sehingga kuncinya
     * memakai ejaan kolom PERSIS seperti di SQL Server — dan kunci array PHP itu
     * case-sensitive. SQL Server sendiri case-insensitive, jadi `->select('SqNo')`
     * tetap mengembalikan data dan salah ejaan seperti ini tidak pernah kelihatan
     * saat dicek manual; yang terjadi hanyalah nilainya diam-diam jadi null.
     *
     * Nyata terjadi: kolomnya bernama `SQNo`, dibaca sebagai `SqNo`, dan akibatnya
     * 10.831 dari 10.873 kontrak hasil import tidak punya tautan ke SQ-nya.
     */
    protected function sourceValue(array $row, string ...$keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }

        $lowerKeys = null;

        foreach ($keys as $key) {
            $lowerKeys ??= array_change_key_case($row, CASE_LOWER);
            $lower = strtolower($key);

            if (array_key_exists($lower, $lowerKeys)) {
                return $lowerKeys[$lower];
            }
        }

        return null;
    }

    protected function makeKey($value): ?string
    {
        if (is_array($value)) {
            $value = implode('||', array_map(fn ($item) => $this->cleanString($item) ?? '', $value));
        }

        return $this->cleanString($value);
    }

    protected function normalizeCompare($value): ?string
    {
        if ($value instanceof Carbon) {
            return $value->toDateTimeString();
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_numeric($value)) {
            return number_format((float) $value, 6, '.', '');
        }

        return $this->cleanString($value);
    }

    protected function normalizePlace(?string $value): ?string
    {
        $value = Str::ascii(Str::lower($this->cleanString($value) ?? ''));
        $value = preg_replace('/\b(kota|kabupaten|kab|city)\b/', ' ', $value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    protected function normalizeLookupKey($value): ?string
    {
        $value = Str::ascii(Str::lower($this->cleanString($value) ?? ''));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    protected function actorId(): ?int
    {
        if ($this->actorUserId !== null) {
            return $this->actorUserId;
        }

        $authenticated = auth()->id();
        if ($authenticated) {
            return $this->actorUserId = (int) $authenticated;
        }

        $firstUserId = DB::table('users')->orderBy('id')->value('id');
        return $this->actorUserId = $firstUserId ? (int) $firstUserId : null;
    }

    protected function quotationSurveySourceKey(string $quotationNumber, string $buildingCode): ?string
    {
        return $this->makeKey([$quotationNumber, $buildingCode]);
    }

    protected function findSourceQuotationHeader(?string $quotationNumber): ?object
    {
        $quotationNumber = $this->normalizeDocumentNumber($quotationNumber);

        if (!$quotationNumber) {
            return null;
        }

        return $this->sourceQuotationHeadersByNumber()[$quotationNumber] ?? null;
    }

    protected function quotationRoomSourceKey(string $quotationNumber, ?string $buildingCode, ?string $floorCode, ?string $roomCode, ?string $roomName): ?string
    {
        return $this->makeKey([$quotationNumber, $buildingCode, $floorCode, $roomCode, $roomName]);
    }

    protected function contractRoomSourceKey(string $contractNumber, ?string $buildingCode, ?string $floorCode, ?string $roomCode, ?string $roomName): ?string
    {
        return $this->makeKey([$contractNumber, $buildingCode, $floorCode, $roomCode, $roomName]);
    }

    protected function sourceQuotationHeadersByNumber(): array
    {
        if ($this->sourceQuotationHeadersByNumber !== null) {
            return $this->sourceQuotationHeadersByNumber;
        }

        // Pak Hengky 27 Nov 2026 (ADS-AG/26-07/0096 tampil "Expired"): satu SQ bisa punya beberapa
        // baris revisi (18.186 baris / 16.586 nomor). Dulu yang dipakai baris PERTAMA = Revisi 0,
        // yang sudah dinonaktifkan (FgActive N) begitu SQ direvisi -> status SQ jadi "expired" dan
        // nilainya nilai revisi lama (43,2 jt, bukan 64,8 jt). Kini revisi tertinggi yang dipakai.
        $lookup = [];
        $rows = $this->source()->table('MKTQuotationHd')->whereNotNull('TransNmbr')->get();
        foreach ($rows as $row) {
            $number = $this->normalizeDocumentNumber($row->TransNmbr ?? null);
            if (!$number) {
                continue;
            }

            if (!isset($lookup[$number]) || (int) ($row->Revisi ?? 0) > (int) ($lookup[$number]->Revisi ?? 0)) {
                $lookup[$number] = $row;
            }
        }

        return $this->sourceQuotationHeadersByNumber = $lookup;
    }

    /**
     * Free-of-charge quantity on a Catalyst rental row (MKTContractDt.QtyFree and
     * its quotation counterpart). Such a row can carry Qty = 0 with QtyFree = 1 -
     * a unit that is installed but not billed - so dropping this column made the
     * room look like it had no unit at all.
     *
     * Read case-insensitively: Catalyst spells its column names inconsistently
     * (the SqNo/SQNo case mismatch already cost every contract its quotation
     * link), and a wrong spelling here fails silently as a 0.
     */
    /**
     * Nomor kontrak Catalyst yang boleh diimport (jawaban klien no. 3 & 14, 26 Nov 2026):
     *  - Status = 'P' (posted; D = deleted, T = terminate, G/H tidak diimport);
     *  - masih berjalan: TransDate + ContractPeriod bulan - 1 hari >= contract_active_until_min;
     *  - belum di-renew: tidak muncul sebagai OldContractNo di MKTContractDt kontrak berstatus P/T;
     *  - customer-nya bukan TEST.
     * Query-nya sama dengan yang dikirim klien, ditambah `OldContractNo IS NOT NULL` supaya
     * NOT IN tidak mengosongkan seluruh hasil bila ada baris NULL.
     *
     * NULL = filter dimatikan (config catalyst-import.contract_filter), semua kontrak lolos.
     *
     * @return array<string, true>|null kunci makeKey(nomor kontrak)
     */
    protected function eligibleContractNumbers(): ?array
    {
        if (! config('catalyst-import.contract_filter', true)) {
            return null;
        }

        if ($this->eligibleContractNumbersCache !== null) {
            return $this->eligibleContractNumbersCache;
        }

        $rows = $this->source()->select(
            "SELECT H.TransNmbr AS contract_no
               FROM MKTContractHd H
               LEFT JOIN MsCustomer C ON C.CustCode = H.Customer
              WHERE H.Status = 'P'
                AND DATEADD(DAY, -1, DATEADD(MONTH, H.ContractPeriod, H.TransDate)) >= ?
                AND H.TransNmbr NOT IN (
                    SELECT DISTINCT G.OldContractNo
                      FROM MKTContractDt G
                      LEFT JOIN MKTContractHd X ON G.TransNmbr = X.TransNmbr
                     WHERE X.Status IN ('P', 'T')
                       AND G.OldContractNo IS NOT NULL
                )
                AND ISNULL(C.CustName, '') NOT LIKE '%test%'",
            [(string) config('catalyst-import.contract_active_until_min', '2026-12-01')]
        );

        $eligible = [];
        foreach ($rows as $row) {
            $key = $this->makeKey($row->contract_no ?? null);
            if ($key) {
                $eligible[$key] = true;
            }
        }

        return $this->eligibleContractNumbersCache = $eligible;
    }

    /**
     * Baris turunan kontrak (ruangan, rental, billing group, Job Advice) ikut dilewati bila
     * kontraknya tidak lolos filter klien. Dilewati tanpa pesan supaya log import tidak
     * kebanjiran ribuan baris kontrak lama yang memang sengaja tidak dibawa.
     */
    protected function contractPassesClientFilter(?string $contractNo): bool
    {
        $eligible = $this->eligibleContractNumbers();
        if ($eligible === null) {
            return true;
        }

        $key = $this->makeKey($contractNo);

        return $key !== null && $key !== '' && isset($eligible[$key]);
    }

    /**
     * Satukan baris MKTContractDt yang menunjuk rental yang sama di ruangan yang sama.
     *
     * Klien (no. 2, 26 Nov 2026): baris ganda dijumlahkan Qty-nya (ADS-AG/26-10/0074 ruang
     * Living Room, L1000500: 1 + 1 = 2). Sebelumnya tiap baris diimport sendiri-sendiri dengan
     * kunci "kontrak||urutan baris"; karena contract_rentals dicocokkan per
     * (kontrak, rental, ruangan), baris kedua MENIMPA qty baris pertama (audit 25 Nov:
     * 116 kontrak aktif kurang unit). Kunci barunya stabil (tidak bergeser bila Catalyst
     * menambah baris) dan sama dengan identitas ruangan di contract_rooms + kode rental.
     *
     * Ikut disaring di sini: record berawalan "-" (tidak terpakai) dan kontrak di luar filter klien.
     *
     * @param  array<int, array<string, mixed>>  $sourceRows
     * @return array<int, array<string, mixed>> baris pertama tiap grup, dengan Qty/QtyFree dijumlah,
     *                                          plus `__group_key` dan `__total_price` (Σ Qty × harga)
     */
    protected function groupContractRentalRows(array $sourceRows): array
    {
        $grouped = [];

        foreach ($sourceRows as $row) {
            $contractNo = $this->cleanString($row['TransNmbr'] ?? null);
            $product = $this->cleanString($row['Product'] ?? null);

            if (! $contractNo || ! $product || $this->isUnusedCatalystDetailRow($contractNo) || ! $this->contractPassesClientFilter($contractNo)) {
                continue;
            }

            $groupKey = implode('||', [
                $contractNo,
                trim((string) ($row['Building'] ?? '')),
                trim((string) ($row['FloorCode'] ?? '')),
                trim((string) ($row['RoomCode'] ?? '')),
                trim((string) ($row['Room'] ?? '')),
                $product,
            ]);
            $identity = mb_strtoupper($groupKey);

            $qty = (float) ($row['Qty'] ?? 0);
            $qtyFree = $this->sourceQtyFree($row);
            $lineTotal = $qty * (float) ($row['PriceForex'] ?? 0);

            $oldContract = $this->cleanString($row['OldContractNo'] ?? null);

            if (! isset($grouped[$identity])) {
                $row['__group_key'] = $groupKey;
                $row['__total_price'] = $lineTotal;
                $row['__old_contract_numbers'] = $oldContract ? [$oldContract] : [];
                $row['Qty'] = $qty;
                $row = $this->withSourceQtyFree($row, $qtyFree);
                $grouped[$identity] = $row;

                continue;
            }

            $merged = $grouped[$identity];
            if ($oldContract && ! in_array($oldContract, $merged['__old_contract_numbers'] ?? [], true)) {
                $merged['__old_contract_numbers'][] = $oldContract;
            }
            $merged['Qty'] = (float) $merged['Qty'] + $qty;
            $merged['__total_price'] = (float) $merged['__total_price'] + $lineTotal;
            $merged = $this->withSourceQtyFree($merged, $this->sourceQtyFree($merged) + $qtyFree);

            // Harga satuan baris pertama bisa 0 (baris free); pakai harga baris yang berisi.
            if ((float) ($merged['PriceForex'] ?? 0) <= 0 && (float) ($row['PriceForex'] ?? 0) > 0) {
                $merged['PriceForex'] = $row['PriceForex'];
            }

            $grouped[$identity] = $merged;
        }

        // Dijumlah dulu, baru disaring: dua baris (1 + 0) di ruangan yang sama tetap 1 unit.
        return array_values(array_filter($grouped, fn (array $row) => $this->sourceRowHasQuantity($row)));
    }

    /**
     * Tulis nilai QtyFree ke kolom yang dikenali sourceQtyFree() (ejaan kolom di sumber bisa beda).
     */
    protected function withSourceQtyFree(array $row, int $qtyFree): array
    {
        foreach (array_keys($row) as $column) {
            if (is_string($column) && preg_match('/^qty[ _]?free$/i', $column)) {
                $row[$column] = $qtyFree;

                return $row;
            }
        }

        $row['QtyFree'] = $qtyFree;

        return $row;
    }

    /**
     * True bila nomor ini memang kontrak Catalyst (ada di MKTContractHd) tetapi tidak lolos
     * filter klien. Nomor yang bukan kontrak (mis. nomor SQ di MKTContractJobOut) tidak
     * disentuh, supaya Job Advice berbasis quotation tetap jalan.
     */
    protected function isKnownCatalystContractOutsideFilter(string $documentNumber): bool
    {
        if ($this->eligibleContractNumbers() === null) {
            return false;
        }

        if ($this->allCatalystContractNumbersCache === null) {
            $this->allCatalystContractNumbersCache = [];
            foreach ($this->source()->table('MKTContractHd')->whereNotNull('TransNmbr')->pluck('TransNmbr') as $number) {
                $key = $this->makeKey($number);
                if ($key) {
                    $this->allCatalystContractNumbersCache[$key] = true;
                }
            }
        }

        $key = $this->makeKey($documentNumber);

        return $key && isset($this->allCatalystContractNumbersCache[$key]) && ! $this->contractPassesClientFilter($documentNumber);
    }

    /**
     * MKTContractHd.PrintInvoice_By -> contracts/quotations.price_basis (Quotation::PRICE_BASIS_LABELS).
     * Per 27 Nov 2026: "Room" di 7.456 kontrak posted, "Rental" di 3.
     */
    protected function normalizeCatalystPriceBasis($value): ?string
    {
        $value = Str::lower($this->cleanString($value) ?? '');

        return match (true) {
            Str::startsWith($value, 'room'), $value === 'ruangan' => 'room',
            Str::startsWith($value, 'rental') => 'rental',
            default => null,
        };
    }

    /**
     * Basis harga SQ = basis harga kontrak yang lahir dari SQ itu: SOContractNo dulu, lalu kontrak
     * yang SQNo-nya menunjuk SQ ini (kontrak posted didahulukan).
     */
    protected function sourceQuotationPriceBasis(string $quotationNumber, ?string $soContractNo): ?string
    {
        $headers = $this->sourceContractHeadersByNumber();

        if ($soContractNo && isset($headers[$this->makeKey($soContractNo)])) {
            $basis = $this->normalizeCatalystPriceBasis($headers[$this->makeKey($soContractNo)]['PrintInvoice_By'] ?? null);
            if ($basis) {
                return $basis;
            }
        }

        if ($this->sourceQuotationPriceBasisCache === null) {
            $this->sourceQuotationPriceBasisCache = [];
            foreach ($headers as $header) {
                $sq = $this->normalizeDocumentNumber($this->sourceValue($header, 'SQNo', 'SqNo'));
                $basis = $this->normalizeCatalystPriceBasis($header['PrintInvoice_By'] ?? null);
                if (!$sq || !$basis) {
                    continue;
                }

                $posted = Str::upper(trim((string) ($header['Status'] ?? ''))) === 'P';
                if (!isset($this->sourceQuotationPriceBasisCache[$sq]) || $posted) {
                    $this->sourceQuotationPriceBasisCache[$sq] = $basis;
                }
            }
        }

        return $this->sourceQuotationPriceBasisCache[$this->normalizeDocumentNumber($quotationNumber)] ?? null;
    }

    /**
     * True bila SQ ini sudah menjadi kontrak Catalyst (SOContractNo) dan kontrak itu tidak lolos
     * filter klien. SQ yang belum jadi kontrak (trial, masih berjalan) tidak terpengaruh.
     */
    protected function quotationContractOutsideFilter(?string $quotationNumber): bool
    {
        $header = $this->findSourceQuotationHeader($quotationNumber);
        $soContractNo = $header ? $this->cleanString($this->sourceValue((array) $header, 'SOContractNo', 'SoContractNo')) : null;

        return $soContractNo !== null && $this->isKnownCatalystContractOutsideFilter($soContractNo);
    }

    /**
     * Jawaban tim 28 Nov 2026 ("SQ saja yang diimport, JA tidak usah"): Job Advice Catalyst yang
     * menunjuk SQ yang TIDAK menjadi kontrak valid (belum/tidak pernah jadi kontrak, atau kontraknya
     * tidak lolos filter klien) tidak diimport. SQ-nya sendiri tetap diimport.
     */
    protected function quotationWithoutValidContract(?string $quotationNumber): bool
    {
        $header = $this->findSourceQuotationHeader($quotationNumber);
        $soContractNo = $header ? $this->cleanString($this->sourceValue((array) $header, 'SOContractNo', 'SoContractNo')) : null;

        return $soContractNo === null || $this->isKnownCatalystContractOutsideFilter($soContractNo);
    }

    /**
     * Klien (no. 7): TransNmbr berawalan "-" di MKTContractDt adalah record tidak terpakai.
     */
    protected function isUnusedCatalystDetailRow(?string $transNmbr): bool
    {
        return str_starts_with(ltrim((string) $transNmbr), '-');
    }

    /**
     * Pak Hengky 27 Nov 2026: baris rental dengan QTY + QTY free < 1 tidak diimport - baris itu
     * (unit lama yang diganti saat renewal: Qty 0, QtyInstall 1; 767 baris di kontrak posted)
     * mengotori job schedule. Kontrak memakai Qty, SQ memakai QtyTotal (cadangan QtyContract).
     */
    protected function sourceRowHasQuantity(array $row, bool $quotation = false): bool
    {
        $qty = $quotation
            ? (float) ($row['QtyTotal'] ?? $row['QtyContract'] ?? 1)
            : (float) ($row['Qty'] ?? 0);

        return $qty + $this->sourceQtyFree($row) >= 1;
    }

    protected function sourceQtyFree(array $row): int
    {
        foreach ($row as $column => $value) {
            if (is_string($column) && preg_match('/^qty[ _]?free$/i', $column)) {
                return (int) max(0, round((float) $value));
            }
        }

        return 0;
    }

    protected function sourceQuotationRentalRows(): array
    {
        if ($this->sourceQuotationRentalRowsCache !== null) {
            return $this->sourceQuotationRentalRowsCache;
        }

        // Hanya baris revisi terakhir tiap SQ (lihat sourceQuotationHeadersByNumber()). Tanpa ini
        // ruangan & rental SEMUA revisi ikut masuk ke satu SQ (ADS-SQ/26-07/1544: 20 baris dari
        // revisi 0-2, padahal revisi 2 hanya 9).
        $rows = $this->source()
            ->table('MKTQuotationRental')
            ->whereNotNull('TransNmbr')
            ->get()
            ->all();

        $latestRevision = [];
        foreach ($rows as $row) {
            $number = $this->normalizeDocumentNumber($row->TransNmbr ?? null);
            if ($number) {
                $latestRevision[$number] = max($latestRevision[$number] ?? 0, (int) ($row->Revisi ?? 0));
            }
        }

        return $this->sourceQuotationRentalRowsCache = array_values(array_filter(
            $rows,
            fn ($row) => (int) ($row->Revisi ?? 0) === ($latestRevision[$this->normalizeDocumentNumber($row->TransNmbr ?? null)] ?? 0)
        ));
    }

    protected function sourceQuotationPrimaryBuildingByNumber(): array
    {
        if ($this->sourceQuotationPrimaryBuildingByNumber !== null) {
            return $this->sourceQuotationPrimaryBuildingByNumber;
        }

        $lookup = [];
        foreach ($this->sourceQuotationRentalRows() as $row) {
            $number = $this->normalizeDocumentNumber($row->TransNmbr ?? null);
            $building = $this->cleanString($row->Building ?? null);

            if ($number && $building && !isset($lookup[$number])) {
                $lookup[$number] = $building;
            }
        }

        return $this->sourceQuotationPrimaryBuildingByNumber = $lookup;
    }

    protected function sourceQuotationOldContractByNumber(): array
    {
        if ($this->sourceQuotationOldContractByNumber !== null) {
            return $this->sourceQuotationOldContractByNumber;
        }

        $lookup = [];
        foreach ($this->sourceQuotationRentalRows() as $row) {
            $number = $this->normalizeDocumentNumber($row->TransNmbr ?? null);
            $oldContract = $this->cleanString($row->OldContractNo ?? null);

            if (!$number || !$oldContract) {
                continue;
            }

            if (!isset($lookup[$number]) || strcasecmp($oldContract, $lookup[$number]) < 0) {
                $lookup[$number] = $oldContract;
            }
        }

        return $this->sourceQuotationOldContractByNumber = $lookup;
    }

    protected function sourceBillingGroupsByCode(): array
    {
        if ($this->sourceBillingGroupsByCode !== null) {
            return $this->sourceBillingGroupsByCode;
        }

        $lookup = [];
        foreach ($this->source()->table('MsBillingGroup')->whereNotNull('BillingCode')->get() as $row) {
            $code = $this->cleanString($row->BillingCode ?? null);
            $key = $this->makeKey($code);

            if ($key && !isset($lookup[$key])) {
                $lookup[$key] = $row;
            }
        }

        return $this->sourceBillingGroupsByCode = $lookup;
    }

    /** @return array<string, int> Kode Billing Group Catalyst (huruf besar) => branches.id */
    public function billingGroupBranchIds(): array
    {
        $ids = [];
        foreach ($this->sourceBillingGroupsByCode() as $row) {
            $branchId = $this->findMappedTargetId('MsBranch', $this->makeKey($row->Branch ?? null), 'branches');
            if ($branchId) {
                $ids[mb_strtoupper(trim((string) $row->BillingCode))] = (int) $branchId;
            }
        }

        return $ids;
    }

    /**
     * Kontak Finance per customer dari MsCustContact (Type "Finance", aktif, ItemNo terkecil),
     * cadangan PIC billing group bila MsBillingGroup kosong.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function sourceFinanceContactsByCustomer(): array
    {
        if ($this->sourceFinanceContactsByCustomer !== null) {
            return $this->sourceFinanceContactsByCustomer;
        }

        $lookup = [];
        foreach ($this->optionalSourceRows('billing_groups', 'MsCustContact') as $row) {
            $customerKey = mb_strtoupper((string) $this->makeKey($row['CustCode'] ?? null));
            if ($customerKey === '' || !$this->yesNoToBool($row['FgActive'] ?? null, true)
                || Str::lower($this->cleanString($row['Type'] ?? null) ?? '') !== 'finance') {
                continue;
            }

            if (!isset($lookup[$customerKey]) || (int) ($row['ItemNo'] ?? 0) < (int) ($lookup[$customerKey]['ItemNo'] ?? 0)) {
                $lookup[$customerKey] = $row;
            }
        }

        return $this->sourceFinanceContactsByCustomer = $lookup;
    }

    /**
     * Telepon & email MsCustomer per CustCode (cadangan terakhir PIC billing group).
     *
     * @return array<string, array{Phone: mixed, Email: mixed}>
     */
    protected function sourceCustomerContactInfo(): array
    {
        if ($this->sourceCustomerContactInfo !== null) {
            return $this->sourceCustomerContactInfo;
        }

        $lookup = [];
        try {
            foreach ($this->source()->table('MsCustomer')->get(['CustCode', 'Phone', 'Email']) as $row) {
                $key = mb_strtoupper((string) $this->makeKey($row->CustCode ?? null));
                if ($key !== '') {
                    $lookup[$key] = ['Phone' => $row->Phone ?? null, 'Email' => $row->Email ?? null];
                }
            }
        } catch (Throwable $e) {
            $this->logOnce('billing_groups', 'warning', 'optional-source:MsCustomer-contact', 'MsCustomer tidak bisa dibaca untuk cadangan PIC billing group - dilewati.');
        }

        return $this->sourceCustomerContactInfo = $lookup;
    }

    protected function cachedTargetRecord(string $table, ?int $id): ?object
    {
        if (!$id) {
            return null;
        }

        if (array_key_exists($id, $this->targetRowCache[$table] ?? [])) {
            return $this->targetRowCache[$table][$id];
        }

        $record = DB::table($table)->where('id', $id)->first();
        $this->targetRowCache[$table][$id] = $record;

        return $record;
    }

    protected function normalizeQuotationType($value): string
    {
        $value = Str::lower($this->cleanString($value) ?? '');
        return Str::contains($value, 'renew') ? 'renewal' : 'new';
    }

    protected function normalizeContractType($value): string
    {
        $value = Str::lower($this->cleanString($value) ?? '');
        return Str::contains($value, 'renew') ? 'renewal' : 'new';
    }

    protected function normalizeContractPaymentTerms($value): string
    {
        $term = Str::lower($this->cleanString($value) ?? '');

        if ($term === '') {
            return 'cash';
        }

        if (preg_match('/90/', $term)) {
            return 'credit_90';
        }

        if (preg_match('/60/', $term)) {
            return 'credit_60';
        }

        if (preg_match('/30|1\\s*bulan|monthly/', $term)) {
            return 'credit_30';
        }

        if (preg_match('/14h|advance|1x|2x|3x|cash|cod|0/', $term)) {
            return 'cash';
        }

        return 'cash';
    }

    /**
     * Mapping kode TermOfPayment Catalyst -> Term of Payment ADS.
     *
     * Sumber: master `TermOfPayment` Catalyst (kolom TermOfPaymentCode /
     * TermOfPaymentName / XPeriod / DP) + kolom mapping yang dikonfirmasi klien.
     * Tanpa mapping ini quotation hasil import menyimpan kode mentah ("00",
     * "3xM", "QUA") di `terms_of_payment`, yang tidak cocok dengan dropdown
     * Term of Payment ADS dan tidak bisa dibaca Contract::getTopIntervalMonths().
     *
     * - `top`     -> nilai `option_name` di master option "Term of Payment"
     *                (lihat database/seeders/TermOfPaymentOptionsSeeder.php)
     * - `timing`  -> kolom DP Catalyst; dipakai untuk quotations.payment_method
     *                (dibaca InvoiceGenerationService::getInvoiceTiming())
     * - `mode`/`months`/`payment_count` -> untuk menurunkan quotations.top_months
     */
    public const CATALYST_TERM_OF_PAYMENT_MAP = [
        // DP = N -> After Service, XPeriod = interval bulan
        '00'  => ['top' => '1 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 1],
        'COD' => ['top' => '1 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 1],
        '3XM' => ['top' => '3 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 3],
        'QUA' => ['top' => '3 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 3],
        'Q2Y' => ['top' => '3 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 3],
        'Q3Y' => ['top' => '3 bulan 1x', 'timing' => 'After Service',  'mode' => 'fixed_interval', 'months' => 3],

        // DP = Y -> Before Service, "N x In Advance" = N pembayaran per periode kontrak
        '1X'  => ['top' => 'Tahunan',                  'timing' => 'Before Service', 'mode' => 'advance'],
        '2X'  => ['top' => '2x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 2],
        '3X'  => ['top' => '3x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 3],
        '4X'  => ['top' => '4x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 4],
        '5XA' => ['top' => '5x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 5],
        '6X'  => ['top' => '6x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 6],
        '8X'  => ['top' => '8x per periode contract',  'timing' => 'Before Service', 'mode' => 'per_contract_period', 'payment_count' => 8],
    ];

    /**
     * Terjemahkan kode TermOfPayment Catalyst ke bentuk ADS.
     *
     * Kode yang tidak ada di tabel mapping di-parse secara generik
     * ("5x" -> 5x per periode contract, "6M"/"6 bulan" -> 6 bulan 1x) supaya
     * kode baru di Catalyst tidak diam-diam masuk sebagai teks mentah.
     * Kalau tetap tidak terbaca, kembalikan null -> pemanggil menyimpan apa
     * adanya dan barisnya bisa ditelusuri lewat audit import.
     */
    public function mapCatalystTermOfPayment($value): ?array
    {
        $code = Str::upper($this->cleanString($value) ?? '');

        if ($code === '') {
            return null;
        }

        if (isset(static::CATALYST_TERM_OF_PAYMENT_MAP[$code])) {
            return static::CATALYST_TERM_OF_PAYMENT_MAP[$code] + [
                'months' => null,
                'payment_count' => null,
                'source_code' => $code,
            ];
        }

        // "12M", "6 BULAN", "3 MONTH" -> fixed interval N bulan.
        if (preg_match('/^(\d+)\s*(M|MO|MONTHS?|BLN|BULAN)$/', $code, $m)) {
            $months = max(1, (int) $m[1]);

            return [
                'top' => "{$months} bulan 1x",
                'timing' => 'After Service',
                'mode' => 'fixed_interval',
                'months' => $months,
                'payment_count' => null,
                'source_code' => $code,
            ];
        }

        // "2X", "5XA", "8XB" -> N pembayaran per periode kontrak (dibayar di muka).
        if (preg_match('/^(\d+)\s*X[A-Z]*$/', $code, $m)) {
            $count = max(1, (int) $m[1]);

            if ($count === 1) {
                return [
                    'top' => 'Tahunan',
                    'timing' => 'Before Service',
                    'mode' => 'advance',
                    'months' => null,
                    'payment_count' => null,
                    'source_code' => $code,
                ];
            }

            return [
                'top' => "{$count}x per periode contract",
                'timing' => 'Before Service',
                'mode' => 'per_contract_period',
                'months' => null,
                'payment_count' => $count,
                'source_code' => $code,
            ];
        }

        return null;
    }

    /**
     * Turunkan quotations.top_months dari hasil mapping + panjang kontrak.
     *
     * Mengikuti QuotationWizardController::resolveTopMonthsFromRequest():
     * advance -> null, fixed interval -> jumlah bulannya, per periode kontrak ->
     * durasi / jumlah pembayaran (null kalau tidak habis dibagi).
     */
    public function catalystTopMonths(?array $term, int $periodMonths): ?int
    {
        if (!$term) {
            return null;
        }

        if (($term['mode'] ?? null) === 'fixed_interval') {
            $months = (int) ($term['months'] ?? 0);

            return $months > 0 ? $months : null;
        }

        if (($term['mode'] ?? null) === 'per_contract_period') {
            $count = (int) ($term['payment_count'] ?? 0);

            if ($count > 0 && $periodMonths > 0 && $periodMonths % $count === 0) {
                return (int) ($periodMonths / $count);
            }
        }

        return null;
    }

    /**
     * Pak Hengky 27 Nov 2026: harga rental Catalyst (PriceForex) adalah harga PER TAHUN per unit,
     * sedangkan KGI menyimpan harga PER TOP (InvoiceGenerationService menagih unit_price apa adanya
     * tiap invoice). Contoh ADS-AG/26-07/0096: 10.800.000 / tahun, TOP 1 bulan -> 900.000.
     *
     * Bukti "per tahun" (Catalyst, 27 Nov 2026, semua kontrak lolos filter): MKTContractHd.BaseForex
     * = SUM(MKTContractDt.AmountForex) x ContractPeriod / 12 tanpa kecuali - kontrak 24 bulan 2x,
     * 6 bulan 0,5x, 1 bulan 1/12. Jadi pembaginya 12, BUKAN panjang kontrak:
     *   harga per TOP = PriceForex x bulan per TOP / 12
     * Bulan per TOP: fixed interval -> N bulan ("00" = 1, "3XM" = 3); advance ("1x") -> seluruh
     * periode kontrak (sekali bayar); "Nx per periode" -> periode / N. Kode tak dikenal -> 1 bulan,
     * sama dengan default Contract::getTopIntervalMonthsAttribute().
     * ⚠ TOP > 1 bulan (mis. 3 bulan -> x 3/12) masih menunggu konfirmasi klien.
     */
    public function catalystPricePerTop(float $annualPrice, $termCode, int $periodMonths): float
    {
        return round($annualPrice * $this->catalystTopPriceFactor($termCode, $periodMonths), 2);
    }

    /**
     * Pak Hengky 1 Des 2026: nilai header Catalyst (BaseForex/DiscForex/PPnForex/TotalForex SQ &
     * kontrak) adalah nilai SELURUH periode kontrak = SUM(harga per tahun) x periode / 12. KGI
     * menampilkan nilai per TOP, jadi:  nilai per TOP = nilai periode x bulan per TOP / periode
     * (= catalystTopPriceFactor() x 12 / periode). Contoh SBY-AG/26-07/0065: 4.560.000, 12 bulan,
     * 2x per periode (6 bulan) -> 2.280.000 = jumlah Total baris Room & Rental.
     */
    public function catalystHeaderAmountPerTop($periodAmount, $termCode, int $periodMonths): float
    {
        $periodMonths = max(1, $periodMonths);

        return round((float) $periodAmount * $this->catalystTopPriceFactor($termCode, $periodMonths) * 12 / $periodMonths, 2);
    }

    public function catalystTopPriceFactor($termCode, int $periodMonths): float
    {
        $periodMonths = max(1, $periodMonths);
        $term = $this->mapCatalystTermOfPayment($termCode);

        $topMonths = match ($term['mode'] ?? null) {
            'fixed_interval' => max(1, (int) ($term['months'] ?? 1)),
            'advance' => $periodMonths,
            'per_contract_period' => $periodMonths / max(1, (int) ($term['payment_count'] ?? 1)),
            default => 1,
        };

        return $topMonths / 12;
    }

    /** Master room ini sudah dipetakan ke ruangan Catalyst dengan kunci (lantai/RoomCode/nama) lain. */
    private function masterRoomClaimedByOtherCatalystRoom(int $masterRoomId, string $sourceKey): bool
    {
        foreach ($this->runtimeMap['CATALYST_ROOM']['master_rooms'] ?? [] as $key => $id) {
            if ((int) $id === $masterRoomId && $key !== $sourceKey) {
                return true;
            }
        }

        return DB::table('source_import_maps')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', 'CATALYST_ROOM')
            ->where('target_table', 'master_rooms')
            ->where('target_id', $masterRoomId)
            ->where('source_key', '!=', $sourceKey)
            ->exists();
    }

    protected function ensureMasterRoomId(
        ?int $buildingId,
        ?int $customerId,
        ?string $roomName,
        ?string $floorCode = null,
        ?string $roomCode = null,
        ?array $dimensions = null
    ): ?int {
        $roomName = $this->cleanString($roomName);
        if (!$buildingId || !$roomName) {
            return null;
        }

        // Pak Hengky 27 Nov 2026: kolom Room Type & Floor di tab Room & Rental salah - room_type
        // dulu selalu 'service' dan floor diisi KODE lantai ("010"). Sekarang nama dari MsRoom /
        // MsFloor, memakai ejaan detail Master Option "Room Type" / "Floor" (dropdown survey &
        // master room menyimpan option_name).
        $roomType = $this->catalystRoomTypeName($roomCode);
        $floorName = $this->catalystFloorName($floorCode) ?: $this->cleanString($floorCode);

        $sourceKey = $this->makeKey([$buildingId, $floorCode, $roomCode, $roomName]);
        $mappedId = $this->findMappedTargetId('CATALYST_ROOM', $sourceKey, 'master_rooms');
        if ($mappedId) {
            $this->repairImportedRoomLabels((int) $mappedId, $roomType, $floorName, $floorCode);

            return $mappedId;
        }

        $query = DB::table('master_rooms')
            ->where('building_id', $buildingId)
            ->where('room_name', $roomName);

        if (in_array('room_floor', $this->columns('master_rooms'), true) && $this->cleanString($floorCode)) {
            $floorValues = array_values(array_unique(array_filter([$this->cleanString($floorCode), $floorName])));
            $query->where(function ($sub) use ($floorValues) {
                $sub->whereIn('room_floor', $floorValues)->orWhereNull('room_floor');
            });
        }

        // 16 Des 2026 (BAL-AG/25-01/0008): RESTROOM senama selantai beda RoomCode (021 Female / 022 Male)
        // dulu jatuh ke master room yang sama. Room milik ruangan Catalyst lain tidak dipakai ulang.
        $cleanRoomCode = $this->cleanString($roomCode);
        $existing = $query->orderBy('id')->get()
            ->reject(fn ($room) => $this->masterRoomClaimedByOtherCatalystRoom((int) $room->id, $sourceKey))
            ->sortByDesc(fn ($room) => $cleanRoomCode && $this->cleanString($room->room_code ?? null) === $cleanRoomCode)
            ->first();
        if ($existing) {
            $this->repairImportedRoomLabels((int) $existing->id, $roomType, $floorName, $floorCode);
            $this->rememberMap('CATALYST_ROOM', $sourceKey, 'master_rooms', (int) $existing->id, [
                'building_id' => $buildingId,
                'room_name' => $roomName,
                'floor_code' => $floorCode,
                'room_code' => $roomCode,
            ]);
            return (int) $existing->id;
        }

        $payload = [
            'building_id' => $buildingId,
            'customer_id' => $customerId,
            'room_code' => $this->cleanString($roomCode) ?: $this->fallbackRoomCode($roomName, $floorCode),
            'room_name' => $roomName,
            'room_type' => $roomType,
            'floor' => $floorName,
            'room_floor' => $floorName,
            'room_remark' => $this->buildSourceDescription([
                'SourceRoomCode' => $roomCode,
            ]),
            'room_length' => $dimensions['length'] ?? null,
            'room_width' => $dimensions['width'] ?? null,
            'room_height' => $dimensions['height'] ?? null,
            'room_qty' => 1,
            'is_active' => true,
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ];

        $payload = $this->filterPayload('master_rooms', $payload);
        if ($payload === []) {
            return null;
        }

        $id = $this->apply ? $this->insertTargetRecord('master_rooms', $payload) : $this->nextTempId();
        $this->rememberMap('CATALYST_ROOM', $sourceKey, 'master_rooms', $id, [
            'building_id' => $buildingId,
            'room_name' => $roomName,
            'floor_code' => $floorCode,
            'room_code' => $roomCode,
        ]);

        return $id > 0 ? $id : null;
    }

    /** MsRoom.RoomName untuk RoomCode, dieja seperti detail Master Option "Room Type". */
    protected function catalystRoomTypeName(?string $roomCode): ?string
    {
        $this->catalystRoomAndFloorNames ??= $this->loadCatalystRoomAndFloorNames();
        $name = $this->catalystRoomAndFloorNames['room'][mb_strtoupper((string) $this->cleanString($roomCode))] ?? null;

        return $name ? $this->masterOptionSpelling('Room Type', $name) : null;
    }

    /** MsFloor.FloorName untuk FloorCode, dieja seperti detail Master Option "Floor". */
    protected function catalystFloorName(?string $floorCode): ?string
    {
        $this->catalystRoomAndFloorNames ??= $this->loadCatalystRoomAndFloorNames();
        $name = $this->catalystRoomAndFloorNames['floor'][mb_strtoupper((string) $this->cleanString($floorCode))] ?? null;

        return $name ? $this->masterOptionSpelling('Floor', $name) : null;
    }

    /**
     * @return array{room: array<string, string>, floor: array<string, string>}
     */
    protected function loadCatalystRoomAndFloorNames(): array
    {
        $names = ['room' => [], 'floor' => []];
        foreach (['room' => ['MsRoom', 'RoomCode', 'RoomName'], 'floor' => ['MsFloor', 'FloorCode', 'FloorName']] as $kind => [$table, $codeColumn, $nameColumn]) {
            foreach ($this->optionalSourceRows('rooms', $table) as $row) {
                $code = $this->cleanString($row[$codeColumn] ?? null);
                $name = $this->cleanString(preg_replace('/\s+/u', ' ', (string) ($row[$nameColumn] ?? '')));
                // Kode "-" / "000" bernama "-" = placeholder Catalyst, bukan ruangan/lantai.
                if ($code === null || $name === null || trim($name, " -") === '') {
                    continue;
                }

                $names[$kind][mb_strtoupper($code)] = $name;
            }
        }

        return $names;
    }

    /** Ejaan detail Master Option yang namanya sama (tak peka huruf); kalau tidak ada, nama Catalyst. */
    protected function masterOptionSpelling(string $masterOption, string $name): string
    {
        if (!isset($this->masterOptionSpellingCache[$masterOption])) {
            $this->masterOptionSpellingCache[$masterOption] = [];
            $masterId = Schema::hasTable('option_details') ? $this->masterOptionWriter()->masterOptionId($masterOption) : null;
            if ($masterId) {
                $query = DB::table('option_details')->where('master_option_id', $masterId);
                if (in_array('deleted_at', $this->columns('option_details'), true)) {
                    $query->whereNull('deleted_at');
                }
                foreach ($query->orderBy('id')->pluck('option_name') as $optionName) {
                    $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $optionName)));
                    $this->masterOptionSpellingCache[$masterOption][$key] ??= trim((string) $optionName);
                }
            }
        }

        return $this->masterOptionSpellingCache[$masterOption][mb_strtolower($name)] ?? $name;
    }

    /**
     * Ruangan hasil import lama masih berisi room_type 'service' dan kode lantai; dibetulkan saat
     * ditemui lagi. Isian manual (room_type lain / lantai lain) tidak disentuh.
     */
    protected function repairImportedRoomLabels(int $roomId, ?string $roomType, ?string $floorName, ?string $floorCode): void
    {
        // Satu ruangan ditemui berkali-kali (survey, SQ, kontrak); cukup diperiksa sekali per run.
        if (!$this->apply || $roomId < 1 || isset($this->checkedRoomLabelIds[$roomId])) {
            return;
        }
        $this->checkedRoomLabelIds[$roomId] = true;

        $room = DB::table('master_rooms')->where('id', $roomId)->first();
        if (!$room) {
            return;
        }

        $update = [];
        if ($roomType && in_array(Str::lower((string) ($room->room_type ?? '')), ['', 'service'], true)) {
            $update['room_type'] = $roomType;
        }

        $floorCode = $this->cleanString($floorCode);
        if ($floorName && $floorCode && $floorName !== $floorCode) {
            foreach (['room_floor', 'floor'] as $column) {
                $current = $this->cleanString($room->{$column} ?? null);
                if ($current === null || $current === $floorCode) {
                    $update[$column] = $floorName;
                }
            }
        }

        if ($update !== []) {
            DB::table('master_rooms')->where('id', $roomId)->update($this->filterPayload('master_rooms', $update + ['updated_at' => now()]));
        }
    }

    protected function fallbackRoomCode(?string $roomName, ?string $floorCode = null): string
    {
        $base = strtoupper((string) Str::slug($roomName ?: 'ROOM', ''));
        if ($base === '') {
            $base = 'ROOM';
        }

        $floor = strtoupper($this->cleanString($floorCode) ?? 'GEN');
        return Str::limit($floor . '-' . Str::limit($base, 20, ''), 30, '');
    }

    protected function resolveQuotationExistingContractId(string $quotationNumber): ?int
    {
        $legacyContract = $this->sourceQuotationOldContractByNumber()[$quotationNumber] ?? null;

        if (!$legacyContract) {
            return null;
        }

        return $this->findMappedTargetId('MKTContractHd', $this->makeKey($legacyContract), 'contracts');
    }

    protected function resolveContractQuotationId(?string $sqNo, string $contractNo, ?int $customerId, ?string $contractDate = null): ?int
    {
        $candidates = [];

        foreach ([$sqNo, $contractNo] as $value) {
            $normalized = $this->normalizeDocumentNumber($value);
            if ($normalized) {
                $candidates[] = $normalized;
                $candidates[] = preg_replace('/X$/', '', $normalized);
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates)));

        foreach ($candidates as $candidate) {
            $mappedId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($candidate), 'quotations');
            if ($mappedId) {
                return $mappedId;
            }
        }

        foreach ($candidates as $candidate) {
            $query = DB::table('quotations')->where('quotation_number', $candidate);
            if ($customerId) {
                $query->where('customer_id', $customerId);
            }
            if ($contractDate) {
                $query->whereDate('quotation_date', $contractDate);
            }

            $quotationId = $query->value('id');
            if ($quotationId) {
                return (int) $quotationId;
            }
        }

        foreach ($candidates as $candidate) {
            $query = DB::table('quotations')->where('quotation_number', $candidate);
            if ($customerId) {
                $query->where('customer_id', $customerId);
            }

            $quotationId = $query->value('id');
            if ($quotationId) {
                return (int) $quotationId;
            }
        }

        return null;
    }

    /** NIK 16 digit yang bukan nol semua; selain itu null. */
    protected function validNik($value): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $value);

        return strlen($digits) === 16 && trim($digits, '0') !== '' ? $digits : null;
    }

    protected function resolveBillingGroupTaxPayload(?int $customerId, ?string $npwpNumber, ?object $legacyBillingGroup = null, $nik = null): array
    {
        $npwpNumber = $this->cleanString($npwpNumber);

        // Kontrak yang MKTContractDt-nya hanya berisi NIK memakai NIK, bukan NPWP customer.
        $nik = $this->validNik($nik);
        if ($nik !== null && trim((string) preg_replace('/\D/', '', (string) $npwpNumber), '0') === '') {
            return [
                'tax_type' => 'NIK',
                'tax_number' => $nik,
                'npwp' => null,
                'nik' => $nik,
                'nitku' => null,
                'npwp_number' => null,
                'npwp_address' => DB::table('customer_tax_settings')->where('customer_id', $customerId)->where('tax_number', $nik)
                    ->whereNull('deleted_at')->value('tax_address') ?? $this->cleanString($legacyBillingGroup->Address ?? null),
            ];
        }

        $taxRow = null;
        if ($customerId && Schema::hasTable('customer_tax_settings')) {
            $query = DB::table('customer_tax_settings')
                ->where('customer_id', $customerId)
                ->whereNull('deleted_at');

            if ($npwpNumber && in_array('tax_number', $this->columns('customer_tax_settings'), true)) {
                $query->where('tax_number', $npwpNumber);
            }

            $taxRow = $query->orderBy('id')->first()
                ?: DB::table('customer_tax_settings')
                    ->where('customer_id', $customerId)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->first();
        }

        $taxType = null;
        $taxNumber = null;

        if ($taxRow) {
            if (!blank($taxRow->tax_number ?? null)) {
                $taxType = 'NPWP';
                $taxNumber = $this->cleanString($taxRow->tax_number ?? null);
            } elseif (!blank($taxRow->nik ?? null)) {
                $taxType = 'NIK';
                $taxNumber = $this->cleanString($taxRow->nik ?? null);
            } elseif (!blank($taxRow->nitku ?? null)) {
                $taxType = 'NITKU';
                $taxNumber = $this->cleanString($taxRow->nitku ?? null);
            }
        }

        return [
            'tax_type' => $taxType,
            'tax_number' => $taxNumber,
            'npwp' => $taxRow->tax_number ?? $npwpNumber,
            'nik' => $taxRow->nik ?? null,
            'nitku' => $taxRow->nitku ?? null,
            'npwp_number' => $taxRow->tax_number ?? $npwpNumber,
            'npwp_address' => $taxRow->tax_address ?? $this->cleanString($legacyBillingGroup->Address ?? null),
        ];
    }

    protected function warehouseTypeCode(string $name): string
    {
        return match (Str::lower($name)) {
            'owner' => 'OWNER',
            'supplier' => 'SUPPLIER',
            'deposit out' => 'DEP_OUT',
            default => Str::upper(Str::limit(Str::slug($name, '_'), 20, '')),
        };
    }

    protected function nextTempId(): int
    {
        return $this->tempIdCounter--;
    }

    // =========================================================================
    // STEP: users
    // Source : MsEmployee (HR data) JOIN SAUsers (login credentials)
    // Target : users
    // Depends: branches, departments (must already be imported)
    // =========================================================================

    /**
     * Satu baris SAUsers per EmpNumb: aktif (FgActive bukan 'N') dulu, lalu CreateDate terbaru,
     * lalu UserId terkecil - urutan yang sama dengan OUTER APPLY TOP 1 di export_catalyst_users.ps1.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    protected function pickPreferredSaUsers(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $key = $this->makeKey($row['EmpNumb'] ?? null);
            if ($key) {
                $grouped[$key][] = $row;
            }
        }

        $picked = [];
        foreach ($grouped as $key => $candidates) {
            usort($candidates, function (array $a, array $b): int {
                $activeA = $this->yesNoToBool($a['FgActive'] ?? null, true) ? 0 : 1;
                $activeB = $this->yesNoToBool($b['FgActive'] ?? null, true) ? 0 : 1;
                if ($activeA !== $activeB) {
                    return $activeA <=> $activeB;
                }

                $dateA = $this->toDateTimeSortKey($a['CreateDate'] ?? null);
                $dateB = $this->toDateTimeSortKey($b['CreateDate'] ?? null);
                if ($dateA !== $dateB) {
                    return $dateB <=> $dateA;
                }

                return strcmp((string) ($a['UserId'] ?? ''), (string) ($b['UserId'] ?? ''));
            });

            $picked[$key] = $candidates[0];
        }

        return $picked;
    }

    protected function toDateTimeSortKey($value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $value = $this->cleanString($value);
        if (!$value) {
            return '';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Baca tabel sumber yang keberadaannya / skemanya belum terkonfirmasi. Gagal baca dicatat
     * sekali sebagai warning lalu dianggap kosong, supaya satu tabel opsional tidak menggagalkan
     * seluruh step.
     *
     * @return list<array<string, mixed>>
     */
    protected function optionalSourceRows(string $step, string $table): array
    {
        try {
            return $this->source()->table($table)->get()->map(fn ($row) => (array) $row)->all();
        } catch (Throwable $e) {
            $this->logOnce($step, 'warning', 'optional-source:'.$table, sprintf(
                'Tabel Catalyst %s tidak bisa dibaca (%s) - dilewati.',
                $table,
                Str::limit($e->getMessage(), 200)
            ), ['source_table' => $table]);

            return [];
        }
    }

    protected function masterOptionWriter(): CatalystMasterOptionWriter
    {
        return $this->masterOptionWriter ??= new CatalystMasterOptionWriter();
    }

    // =========================================================================
    // STEP: master_option_details (UAT 19 Nov 2026)
    // Source : MsJobTitle, MsUnit, MsProductCategoryInfo, MsRoom, MsReasonTerminate, MsFloor
    // Target : option_details (master option dicari berdasarkan nama)
    // Detail yang sudah ada tidak pernah diubah/dihapus; baris FgActive = 'N' dilewati.
    // MsProductCategoryInfo juga sumber step product_categories yang DIMATIKAN - di sini
    // hanya CategoryName-nya yang dibaca sebagai alias rental, step produk tetap mati.
    // =========================================================================

    protected function master_option_details(): array
    {
        $stats = $this->blankStats();

        foreach (self::MASTER_OPTION_DETAIL_SOURCES as $source) {
            $masterOption = $source['master_option'];
            $table = $source['table'];

            if (!$this->masterOptionWriter()->masterOptionId($masterOption)) {
                $this->log('master_option_details', 'warning', sprintf(
                    'Master option "%s" tidak ada di database target - detail dari %s dilewati.',
                    $masterOption,
                    $table
                ), ['source_table' => $table, 'target_table' => 'option_details']);

                continue;
            }

            $rows = $this->optionalSourceRows('master_option_details', $table);
            $nameColumn = $this->detectNameColumn($rows, $source['columns']);

            if ($rows !== [] && $nameColumn === null) {
                $this->log('master_option_details', 'warning', sprintf(
                    'Tabel %s tidak punya kolom nama yang dikenal (%s) - detail "%s" dilewati.',
                    $table,
                    implode(', ', $source['columns']),
                    $masterOption
                ), ['source_table' => $table, 'columns' => array_keys($rows[0])]);

                continue;
            }

            $summary = $this->runRows('master_option_details', $table, $rows, function (array $row) use ($masterOption, $table, $nameColumn) {
                $name = $this->cleanString($this->sourceValue($row, $nameColumn));

                if (!$name) {
                    return ['action' => 'skipped'];
                }

                // Hormati FgActive kalau tabelnya punya kolom itu (MsUnit/MsFloor dll belum pasti).
                $fgActive = $this->sourceValue($row, 'FgActive');
                if ($fgActive !== null && !$this->yesNoToBool($fgActive, true)) {
                    return ['action' => 'skipped'];
                }

                $result = $this->masterOptionWriter()->upsert($masterOption, $name, $this->apply, $this->actorId());

                if (($result['id'] ?? null) && $result['id'] > 0) {
                    $this->rememberMap($table, Str::lower($name), 'option_details', (int) $result['id'], $row);
                }

                return ['action' => $result['action'] === 'inserted' ? 'inserted' : 'skipped', 'target_id' => $result['id'] ?? null];
            });

            $stats = $this->mergeStats($stats, $summary['stats']);
        }

        return ['stats' => $stats];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $candidates
     */
    protected function detectNameColumn(array $rows, array $candidates): ?string
    {
        if ($rows === []) {
            return null;
        }

        $columns = array_change_key_case(array_flip(array_keys($rows[0])), CASE_LOWER);
        foreach ($candidates as $candidate) {
            if (isset($columns[Str::lower($candidate)])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * UAT 19 Nov 2026: master option Salutation wajib punya "Bapak" dan "Ibu" sebelum kontak
     * hasil import (yang sapaannya sudah dinormalisasi) dipakai di dropdown.
     */
    protected function ensureSalutationOptionDetails(): void
    {
        foreach (CatalystSalutation::DETAILS as $detail) {
            $result = $this->masterOptionWriter()->upsert(CatalystSalutation::MASTER_OPTION, $detail, $this->apply, $this->actorId());

            if ($result['action'] === 'missing_master') {
                $this->logOnce('customer_contacts', 'warning', 'salutation-master-missing', 'Master option "Salutation" tidak ada - detail Bapak/Ibu tidak bisa dipastikan.');

                return;
            }
        }
    }

    protected function newImportedUserPassword(): string
    {
        return Hash::make(Str::random(64));
    }

    protected function users(): array
    {
        // Pre-load SAUsers keyed by EmpNumb for quick lookup
        $saUsers = $this->source()->table('SAUsers')
            ->whereNotNull('EmpNumb')
            ->where('EmpNumb', '!=', '')
            ->get();

        // UAT 19 Nov 2026: keyBy() menyimpan baris TERAKHIR, jadi employee yang punya beberapa
        // akun SAUsers bisa terpetakan ke akun nonaktif (username salah + user ikut nonaktif).
        // Sekarang dipilih sama seperti export PS1: aktif dulu, lalu CreateDate terbaru, lalu UserId.
        $saUsersMap = $this->pickPreferredSaUsers($saUsers->map(fn ($row) => (array) $row)->all());

        // UAT 19 Nov 2026: data pribadi dari MsEmployeeDt + MsEmpStatus. Kedua tabel (dan nama
        // kolomnya) belum terkonfirmasi, jadi dibaca defensif - kalau gagal, import user tetap jalan.
        $employeeDetailMap = [];
        foreach ($this->optionalSourceRows('users', 'MsEmployeeDt') as $detailRow) {
            $detailKey = $this->makeKey($this->sourceValue($detailRow, 'EmpNumb', 'EmpNo', 'EmployeeNo'));
            if ($detailKey && !isset($employeeDetailMap[$detailKey])) {
                $employeeDetailMap[$detailKey] = $detailRow;
            }
        }
        $empStatusNames = CatalystEmployeeProfileMapper::empStatusLookup($this->optionalSourceRows('users', 'MsEmpStatus'));
        $profileMapper = new CatalystEmployeeProfileMapper();

        $branchAssignmentsByUserId = [];
        foreach ($this->source()->table('MsBranchUser')->get() as $row) {
            $userIdKey = $this->makeKey($row->UserId ?? null);
            $branchCode = $this->makeKey($row->BranchCode ?? null);

            if (!$userIdKey || !$branchCode || !$this->yesNoToBool($row->FgActive ?? null, true)) {
                continue;
            }

            $branchAssignmentsByUserId[$userIdKey][] = $branchCode;
        }

        $departmentAssignmentsByUserId = [];
        foreach ($this->source()->table('MsDeptUser')->get() as $row) {
            $userIdKey = $this->makeKey($row->UserId ?? null);
            $departmentCode = $this->makeKey($row->Department ?? null);

            if (!$userIdKey || !$departmentCode || !$this->yesNoToBool($row->FgActive ?? null, true)) {
                continue;
            }

            $departmentAssignmentsByUserId[$userIdKey][] = $departmentCode;
        }

        // Pak Hengky 27 Nov 2026 (ADS-AG/26-07/0096): Department di Marketing Information kontrak
        // kosong. Halaman itu membaca users.department_name, yang dulu sengaja dikosongkan bila
        // department_id terpetakan. Nama departemen kini selalu ditulis (DeptName MsDepartment).
        $departmentNames = [];
        foreach ($this->optionalSourceRows('users', 'MsDepartment') as $departmentRow) {
            $departmentKey = $this->makeKey($departmentRow['DeptCode'] ?? null);
            $departmentName = $this->cleanString($departmentRow['DeptName'] ?? null);
            if ($departmentKey && $departmentName) {
                $departmentNames[$departmentKey] = $departmentName;
            }
        }

        // Pre-load MsJobTitle keyed by JobTtlCode
        $jobTitleMap = $this->source()->table('MsJobTitle')
            ->get()
            ->keyBy(fn ($row) => $this->makeKey($row->JobTtlCode ?? ''))
            ->map(fn ($row) => (array) $row)
            ->all();

        // Pre-load existing usernames from target DB to ensure uniqueness
        $usedUsernames = DB::table('users')
            ->whereNull('deleted_at')
            ->pluck('username')
            ->filter()
            ->flip()
            ->all();

        // Pre-load existing emails to avoid duplicates
        $usedEmails = DB::table('users')
            ->whereNull('deleted_at')
            ->pluck('email')
            ->filter()
            ->map(fn ($e) => strtolower($e))
            ->flip()
            ->all();

        return $this->runStep('users', 'MsEmployee', 'EmpNumb', function (array $row) use (
            $saUsersMap,
            $branchAssignmentsByUserId,
            $departmentAssignmentsByUserId,
            $departmentNames,
            $jobTitleMap,
            $employeeDetailMap,
            $empStatusNames,
            $profileMapper,
            &$usedUsernames,
            &$usedEmails,
        ) {
            $empNumb = $this->cleanString($row['EmpNumb'] ?? null);
            $name    = $this->cleanString($row['EmpName'] ?? null);

            if (!$empNumb || !$name) {
                return $this->failedRow('Employee number or name is empty.');
            }

            $sourceKey = $this->makeKey($empNumb);
            $saUser    = $saUsersMap[$sourceKey] ?? null;
            $loginUserIdKey = $this->makeKey($saUser['UserId'] ?? null);
            $existingTargetId = $this->findMappedTargetId('MsEmployee', $sourceKey, 'users');
            $existingTargetUser = $existingTargetId
                ? DB::table('users')->where('id', $existingTargetId)->first()
                : DB::table('users')->where('nik', $empNumb)->first();

            // --- Foreign key resolution ---
            $assignedDepartmentCodes = $loginUserIdKey
                ? array_values(array_unique(array_filter($departmentAssignmentsByUserId[$loginUserIdKey] ?? [])))
                : [];
            $deptCode = $this->makeKey($row['Department'] ?? null);
            if (!$deptCode && $assignedDepartmentCodes !== []) {
                $deptCode = $assignedDepartmentCodes[0];
            }
            $departmentId = $deptCode
                ? $this->findMappedTargetId('MsDepartment', $deptCode, 'departments')
                : null;
            $departmentName = ($deptCode ? ($departmentNames[$deptCode] ?? null) : null)
                ?: ($departmentId ? $this->cleanString($this->cachedTargetRecord('departments', (int) $departmentId)->name ?? null) : null)
                ?: ($departmentId ? null : $this->cleanString($row['Department'] ?? null));

            $assignedBranchCodes = $loginUserIdKey
                ? array_values(array_unique(array_filter($branchAssignmentsByUserId[$loginUserIdKey] ?? [])))
                : [];
            $branchCode = $this->makeKey($row['Branch'] ?? null)
                ?: $this->makeKey($saUser['BranchCode'] ?? null);
            if (!$branchCode && $assignedBranchCodes !== []) {
                $branchCode = $assignedBranchCodes[0];
            }
            $branchId   = $branchCode
                ? $this->findMappedTargetId('MsBranch', $branchCode, 'branches')
                : null;

            // --- Position name via MsJobTitle lookup ---
            $jobTitleCode = $this->makeKey($row['JobTitle'] ?? null);
            $positionName = isset($jobTitleMap[$jobTitleCode])
                ? $this->cleanString($jobTitleMap[$jobTitleCode]['JobTtlName'] ?? null)
                : $this->cleanString($row['JobTitle'] ?? null);

            // --- Username (from SAUsers, fallback derived from name) ---
            $baseUsername = $saUser
                ? $this->cleanString($saUser['UserName'] ?? null)
                : null;

            if (!$baseUsername) {
                $baseUsername = strtolower(preg_replace('/[^a-z0-9._]/i', '', str_replace(' ', '.', $name)));
            }
            $baseUsername = strtolower($baseUsername ?: 'emp' . $empNumb);

            // Ensure username is unique in this batch + existing records
            $currentUsername = strtolower($this->cleanString($existingTargetUser->username ?? null) ?? '');
            $username = $currentUsername !== '' ? $currentUsername : $baseUsername;
            if ($username === '') {
                $username = 'emp' . strtolower($empNumb);
            }

            $suffix = 1;
            while (true) {
                $ownerId = DB::table('users')->where('username', $username)->value('id');
                if (!$ownerId || (int) $ownerId === (int) ($existingTargetUser->id ?? 0)) {
                    break;
                }

                if ($currentUsername !== '' && $username === $currentUsername) {
                    $username = $baseUsername;
                } else {
                    $username = $baseUsername . $suffix;
                    $suffix++;
                }
            }
            $usedUsernames[$username] = true;

            // --- Email (validate; kosong bila tidak valid) ---
            // Pak Hengky 30 Nov 2026: email kosong tetap kosong (dulu diisi placeholder
            // emp<nik>@pinkads.internal); login memakai username.
            $email = $this->cleanString($row['Email'] ?? null);
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = null;
            }
            // Ensure email uniqueness
            $currentEmail = strtolower($this->cleanString($existingTargetUser->email ?? null) ?? '');
            if ($email !== null) {
                $emailOwnerId = DB::table('users')->where('email', $email)->value('id');
                if ($emailOwnerId && (int) $emailOwnerId !== (int) ($existingTargetUser->id ?? 0)) {
                    $email = ($currentEmail !== '' && ! str_ends_with($currentEmail, '@pinkads.internal')) ? $currentEmail : null;
                }
            }
            // Email asli yang sudah diisi di KGI (mis. dari Excel Employee) tidak dikosongkan Catalyst.
            if ($email === null && $currentEmail !== '' && ! str_ends_with($currentEmail, '@pinkads.internal')) {
                $email = $currentEmail;
            }
            if ($email !== null) {
                $usedEmails[strtolower($email)] = true;
            }

            // --- Active status (both MsEmployee AND SAUsers must be active) ---
            $isActive = $this->yesNoToBool($row['FgActive'] ?? null, true)
                && ($saUser ? $this->yesNoToBool($saUser['FgActive'] ?? null, true) : true);

            // --- BPJS: only include if FgJamsosTek = Y, skip sentinel date 1900-01-01 ---
            $hasBpjs  = $this->yesNoToBool($row['FgJamsosTek'] ?? null, false);
            $bpjsDate = $hasBpjs ? $this->toDate($row['JamSosTekDate'] ?? null) : null;
            if ($bpjsDate && $bpjsDate < '1950-01-01') {
                $bpjsDate = null; // sentinel date
            }

            $userPayload = [
                'name'             => $name,
                'username'         => $username,
                'email'            => $email,
                'join_date'        => $this->toDate($row['HireDate'] ?? null),
                // Marketing Phone di kontrak membaca handphone_1. Kosong di Catalyst = nilai di KGI
                // tidak ditimpa (lihat array_filter di bawah) - user ini tabel yang dipertahankan.
                'phone'            => $this->normalizePhoneLike($row['ResPhone'] ?? null),
                'handphone_1'      => $this->normalizePhoneLike($row['HandPhone'] ?? null)
                    ?: $this->normalizePhoneLike($row['ResPhone'] ?? null)
                    ?: $this->normalizePhoneLike($row['OriPhone'] ?? null),
                'address_1'        => $this->cleanString($row['ResAddr'] ?? null),
                'address_2'        => $this->cleanString($row['OriAddr'] ?? null),
                'identity_number'  => $this->cleanString($row['IDCard'] ?? null),
                'npwp_number'      => $this->cleanString($row['NPWPNo'] ?? null),
                'bpjs_number'      => $hasBpjs ? $this->cleanString($row['JamSosTekNo'] ?? null) : null,
                'bpjs_date'        => $bpjsDate,
                'position_name'    => $positionName,
                'department_id'    => $departmentId,
                'department_name'  => $departmentName,
                'branch_id'        => $branchId,
                'branch_name'      => $branchId ? null : $this->cleanString($row['Branch'] ?? null),
                'is_active'        => $isActive,
                'data_restriction' => 'none',
                'description'      => $this->buildSourceDescription([
                    'EmpNumb'    => $empNumb,
                    'Department' => $this->cleanString($row['Department'] ?? null),
                    'Branch'     => $this->cleanString($row['Branch'] ?? null),
                    'JobTitle'   => $this->cleanString($row['JobTitle'] ?? null),
                    'LoginUserId' => $this->cleanString($saUser['UserId'] ?? null),
                ]),
            ];

            // Profil (teks option_name Master Option). Hanya field yang berhasil dipetakan yang
            // dikirim, jadi nilai lama di users tidak pernah tertimpa kosong. Kolom MsEmployee
            // menang atas MsEmployeeDt kalau keduanya terisi.
            $profileRow = $row;
            foreach ($employeeDetailMap[$sourceKey] ?? [] as $detailColumn => $detailValue) {
                if (blank($profileRow[$detailColumn] ?? null)) {
                    $profileRow[$detailColumn] = $detailValue;
                }
            }
            foreach ($profileMapper->map($profileRow, $empStatusNames) as $profileField => $profileValue) {
                $userPayload[$profileField] = $profileValue;
            }

            foreach (['phone', 'handphone_1', 'department_name'] as $keepWhenBlank) {
                if (($userPayload[$keepWhenBlank] ?? null) === null) {
                    unset($userPayload[$keepWhenBlank]);
                }
            }

            if ($this->apply && !$existingTargetUser) {
                $userPayload['password'] = $this->newImportedUserPassword();
            }

            $result = $this->syncRecord('users', 'MsEmployee', $sourceKey, 'users', [
                'nik' => $empNumb,
            ], $userPayload, $row);

            if ($this->apply && ($result['target_id'] ?? 0) > 0 && Schema::hasTable('branch_user')) {
                $branchIds = collect($assignedBranchCodes)
                    ->prepend($branchCode)
                    ->filter()
                    ->unique()
                    ->map(fn ($code) => $this->findMappedTargetId('MsBranch', $code, 'branches'))
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->values();

                if ($branchIds->isNotEmpty()) {
                    $syncData = [];
                    foreach ($branchIds as $id) {
                        $syncData[$id] = [
                            'is_primary' => $branchId === $id,
                            'updated_by' => $this->actorId(),
                            'created_by' => $this->actorId(),
                        ];
                    }

                    DB::table('branch_user')
                        ->where('user_id', $result['target_id'])
                        ->whereNotIn('branch_id', $branchIds->all())
                        ->delete();

                    foreach ($syncData as $id => $pivotPayload) {
                        DB::table('branch_user')->updateOrInsert(
                            [
                                'user_id' => $result['target_id'],
                                'branch_id' => $id,
                            ],
                            array_merge($pivotPayload, [
                                'created_at' => now(),
                                'updated_at' => now(),
                            ])
                        );
                    }
                }
            }

            return $result;
        });
    }

    // ── Transaksional: Surveys ──────────────────────────────────────────────
    
    protected function surveys(): array
    {
        $rentals = array_filter(
            $this->sourceQuotationRentalRows(),
            fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Building ?? null)
        );

        $grouped = [];
        foreach ($rentals as $r) {
            $sq = $this->normalizeDocumentNumber($r->TransNmbr ?? null) ?? '';
            $bd = trim($r->Building ?? '');
            if ($sq && $bd && !isset($grouped["{$sq}||{$bd}"])) {
                $payload = (array) $r;
                $payload['TransNmbr'] = $sq;
                $grouped["{$sq}||{$bd}"] = $payload;
            }
        }

        return $this->runRows('surveys', 'MKTQuotationRental_survey', array_values($grouped), function(array $row) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null) ?? '';
            $buildingCode = trim($row['Building'] ?? '');
            $key = $this->quotationSurveySourceKey($sqNo, $buildingCode);

            $hd = $this->findSourceQuotationHeader($sqNo);
            if (!$hd) {
                return $this->skippedRow('Legacy quotation header not found for ' . $sqNo, $key);
            }

            $custCode = $this->cleanString($hd->Customer ?? null);
            $customerId = $this->findMappedTargetId('MsCustomer', $this->makeKey($custCode), 'customers');
            if (!$customerId) {
                return $this->failedRow('Customer mapping missing for ' . ($custCode ?? 'empty'));
            }

            $salesCode = $this->cleanString($hd->Sales ?? null);
            $marketingId = $salesCode ? $this->findMappedTargetId('MsEmployee', $this->makeKey($salesCode), 'users') : null;

            $buildingId = $this->findMappedTargetId('MsBuilding', $this->makeKey($buildingCode), 'buildings');
            if (!$buildingId) {
                return $this->failedRow('Building mapping missing for ' . $buildingCode);
            }

            $building = $this->cachedTargetRecord('buildings', $buildingId);
            $customer = $this->cachedTargetRecord('customers', $customerId);

            $fgActive = $this->yesNoToBool($hd->FgActive ?? 'Y', true);
            $status = $fgActive ? 'approved' : 'cancelled';

            $existingId = $this->findMappedTargetId('MKTQuotationRental_survey', $key, 'surveys');
            if ($existingId) {
                $surveyNumber = \Illuminate\Support\Facades\DB::table('surveys')->where('id', $existingId)->value('survey_number');
            } else {
                // Warisi branch dari SQ-nya, jangan tebak dari lokasi gedung. 14 dari 20
                // branches.city_id menunjuk "Jakarta Barat" karena MsBranch.City di Catalyst
                // memang diisi begitu (data klien, bukan bug import) - akibatnya hampir semua
                // survei jatuh ke default JKT, menumpuk di satu prefix sampai tembus 9999.
                // Kolom Branch di header SQ justru benar: BAL-SQ/... -> BAL.
                $surveyNumber = app(\App\Services\DocumentNumberService::class)
                    ->generate('survey', $this->resolveSourceBranchCode($hd->Branch ?? null), $buildingId);
            }

            $payload = [
                'customer_id' => $customerId,
                'building_id' => $buildingId,
                'survey_date' => $this->toDate($hd->TransDate ?? null),
                'survey_location' => $this->surveyBuildingDisplayName($building) ?: $buildingCode,
                'contact_person' => $this->cleanString($hd->ContactName ?? null),
                'position' => $this->cleanString($hd->ContactTitle ?? null),
                'phone_1' => $this->normalizePhoneLike($hd->ContactPhone ?? null),
                'marketing_id' => $marketingId,
                'surveyor_id' => $marketingId ?: $this->actorId(),
                'status' => $status,
                'recommendations' => $this->cleanString($hd->Remark ?? null),
                'company_name' => $this->cleanString($customer->name ?? null),
                'customer_type' => $this->cleanString($customer->company_type ?? $customer->customer_type ?? null),
                'building_name' => $this->surveyBuildingDisplayName($building),
                'address_1' => $this->surveyBuildingAddress($building),
                'city' => $this->surveyBuildingCity($building),
                'postal_code' => $this->surveyBuildingPostalCode($building),
                'building_location_detail' => $this->buildSourceDescription([
                    'LegacyQuotation' => $sqNo,
                    'LegacyBuildingCode' => $buildingCode,
                ]),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ];

            // allowFallbackMatch = false: identitas survei adalah source key (SQ||gedung),
            // BUKAN nomornya. Dengan fallback aktif, satu nomor tabrakan tidak membuat baris
            // baru melainkan menimpa survei milik pasangan SQ/gedung lain - itu yang membuat
            // 273 pasangan menyatu ke satu baris. Pengaman ini menutup jalur tersebut untuk
            // selamanya, terlepas dari apakah penomorannya sedang sehat atau tidak.
            return $this->syncRecord('surveys', 'MKTQuotationRental_survey', $key, 'surveys', [
                'survey_number' => $surveyNumber,
            ], $payload, $row, false);
        });
    }

    protected function survey_details(): array
    {
        $rows = array_filter(
            $this->sourceQuotationRentalRows(),
            fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Building ?? null)
        );

        $grouped = [];
        foreach ($rows as $r) {
            $sourceKey = $this->quotationRoomSourceKey(
                $this->normalizeDocumentNumber($r->TransNmbr ?? null) ?? '',
                trim($r->Building ?? ''),
                trim($r->FloorCode ?? ''),
                trim($r->RoomCode ?? ''),
                trim($r->Room ?? '')
            );

            if ($sourceKey && !isset($grouped[$sourceKey]) && $this->sourceRowHasQuantity((array) $r, true)) {
                $payload = (array) $r;
                $payload['TransNmbr'] = $this->normalizeDocumentNumber($r->TransNmbr ?? null);
                $grouped[$sourceKey] = $payload;
            }
        }

        return $this->runRows('survey_details', 'MKTQuotationRental_room', array_values($grouped), function(array $row) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null) ?? '';
            $buildingCode = trim($row['Building'] ?? '');
            $surveyId = $this->findMappedTargetId('MKTQuotationRental_survey', $this->quotationSurveySourceKey($sqNo, $buildingCode), 'surveys');
            if (!$surveyId) {
                return $this->skippedRow('Survey missing', $this->quotationRoomSourceKey(
                    $sqNo,
                    $buildingCode,
                    $row['FloorCode'] ?? null,
                    $row['RoomCode'] ?? null,
                    $row['Room'] ?? null
                ));
            }

            $survey = $this->cachedTargetRecord('surveys', $surveyId);
            $roomName = $this->cleanString($row['Room'] ?? null) ?: 'General';
            $roomId = $this->ensureMasterRoomId(
                $survey->building_id ?? null,
                $survey->customer_id ?? null,
                $roomName,
                $this->cleanString($row['FloorCode'] ?? null),
                $this->cleanString($row['RoomCode'] ?? null),
                [
                    'length' => (float) ($row['Panjang'] ?? 0),
                    'width' => (float) ($row['Lebar'] ?? 0),
                    'height' => (float) ($row['Tinggi'] ?? 0),
                ]
            );

            return $this->syncRecord('survey_details', 'MKTQuotationRental_room', $this->quotationRoomSourceKey(
                $sqNo,
                $buildingCode,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                $row['Room'] ?? null
            ), 'survey_details', [
                'survey_id' => $surveyId,
                'room_name' => $roomName,
                // 14 Des 2026 (BLP-SQ/26-11/0127): LOUNGE Lt 1 & Lt 2 bernama sama; tanpa room_id
                // fallback-match menyatukan keduanya ke satu survey_detail, baris SQ-nya saling timpa.
                'room_id' => $roomId,
            ], [
                'room_type' => $this->catalystRoomTypeName($this->cleanString($row['RoomCode'] ?? null)) ?? 'service',
                'quantity_needed' => 1,
                'room_area' => max(0, (float) ($row['Panjang'] ?? 0) * (float) ($row['Lebar'] ?? 0)),
                'specifications' => json_encode([
                    'legacy_floor_code' => $this->cleanString($row['FloorCode'] ?? null),
                    'legacy_room_code' => $this->cleanString($row['RoomCode'] ?? null),
                    'length' => (float) ($row['Panjang'] ?? 0),
                    'width' => (float) ($row['Lebar'] ?? 0),
                    'height' => (float) ($row['Tinggi'] ?? 0),
                ]),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    protected function quotations(): array
    {
        $headers = array_map(fn ($row) => (array) $row, array_values($this->sourceQuotationHeadersByNumber()));
        $primaryBuildings = $this->sourceQuotationPrimaryBuildingByNumber();

        return $this->runRows('quotations', 'MKTQuotationHd', $headers, function(array $row) use ($primaryBuildings) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null) ?? '';
            $custCode = $this->cleanString($row['Customer'] ?? null);
            if (!$sqNo || !$custCode) {
                return $this->skippedRow('TransNmbr/Customer missing.', $this->makeKey($row['TransNmbr'] ?? null));
            }
            $customerId = $this->findMappedTargetId('MsCustomer', $this->makeKey($custCode), 'customers');
            if (!$customerId) {
                return $this->failedRow('Customer missing');
            }

            $salesCode = $this->cleanString($row['Sales'] ?? null);
            $marketingId = $salesCode ? $this->findMappedTargetId('MsEmployee', $this->makeKey($salesCode), 'users') : null;
            $branchId = $this->findMappedTargetId('MsBranch', $this->makeKey($row['Branch'] ?? ''), 'branches');
            $customer = $this->cachedTargetRecord('customers', $customerId);
            $primaryBuildingCode = $primaryBuildings[$sqNo] ?? null;
            $primarySurveyId = $primaryBuildingCode
                ? $this->findMappedTargetId('MKTQuotationRental_survey', $this->quotationSurveySourceKey($sqNo, $this->cleanString($primaryBuildingCode) ?? ''), 'surveys')
                : null;

            $statusRaw = trim($row['Status'] ?? 'O');
            $fgActive = $this->yesNoToBool($row['FgActive'] ?? 'Y', true);
            $doneContract = $this->yesNoToBool($row['DoneContractPrice'] ?? 'N', false);
            // Kolom sumbernya `SOContractNo` (lihat sourceValue()). Salah ejaan di sini
            // membuat nilainya selalu kosong, sehingga status 'contract' tak pernah tercapai.
            $soContractNo = trim((string) $this->sourceValue($row, 'SOContractNo', 'SoContractNo'));

            // SQ yang sudah jadi kontrak: SOContractNo terisi / FgDoneSOContract = Y (10.300 SQ).
            // DoneContractPrice hampir selalu N/NULL, jadi syarat lama nyaris tak pernah terpenuhi.
            $doneSoContract = $this->yesNoToBool($this->sourceValue($row, 'FgDoneSOContract'), false);

            $status = 'draft';
            if ($statusRaw === 'P' && ($soContractNo !== '' || $doneSoContract || $doneContract)) $status = 'contract';
            elseif ($statusRaw === 'P' && $fgActive) $status = 'approved';
            elseif ($statusRaw === 'X' || !$fgActive) $status = 'expired';

            $transDate = $this->toDate($row['TransDate'] ?? null);
            $validUntil = $transDate ? date('Y-m-d', strtotime($transDate . ' +30 days')) : null;

            $periodMonths = max(1, (int) ($row['ContractPeriod'] ?? 12));
            $term = $this->mapCatalystTermOfPayment($row['Term'] ?? null);

            // MKTQuotationHd tidak punya kolom basis harga; nilainya ada di kontrak hasil SQ ini
            // (MKTContractHd.PrintInvoice_By). SQ yang belum jadi kontrak memakai default DB.
            $priceBasis = $this->sourceQuotationPriceBasis($sqNo, $this->cleanString($this->sourceValue($row, 'SOContractNo', 'SoContractNo')));
            $extraPayload = $priceBasis ? ['price_basis' => $priceBasis] : [];

            return $this->syncRecord('quotations', 'MKTQuotationHd', $this->makeKey($sqNo), 'quotations', [
                'quotation_number' => $sqNo,
            ], $extraPayload + [
                'customer_id' => $customerId,
                'prospect_id' => $customerId,
                'survey_id' => $primarySurveyId ?: $this->findMappedTargetId('MKTQuotationRental_survey', $this->quotationSurveySourceKey($sqNo, $this->cleanString($row['BillTo'] ?? null) ?? ''), 'surveys'),
                'company_name' => $this->cleanString($customer->name ?? null),
                'quotation_date' => $transDate,
                'valid_until' => $validUntil,
                'pic_name' => $this->cleanString($row['ContactName'] ?? null),
                'branch_id' => $branchId,
                'marketing_id' => $marketingId,
                // Kolom rental_period hanya menyimpan angkanya; satuannya ada di
                // rental_unit dan ditempel saat render ("6" + "Bulan"). Menaruh
                // "6 bulan" di sini bikin list SQ menampilkan "6 bulan Bulan".
                'rental_period' => (string) $periodMonths,
                'rental_unit' => 'bulan',
                // Pak Hengky 1 Des 2026: total header SQ per TOP (standar KGI), sama dengan harga
                // baris rental. BaseForex/DiscForex/PPnForex/TotalForex Catalyst per periode kontrak.
                'total_amount' => $this->catalystHeaderAmountPerTop($row['BaseForex'] ?? 0, $row['Term'] ?? null, $periodMonths),
                'discount_amount' => $this->catalystHeaderAmountPerTop($row['DiscForex'] ?? 0, $row['Term'] ?? null, $periodMonths),
                // Kolom sumbernya `PPnForex` (lihat sourceValue()). Salah ejaan di sini
                // membuat SELURUH quotation hasil import bernilai pajak 0.
                'tax_amount' => $this->catalystHeaderAmountPerTop($this->sourceValue($row, 'PPnForex', 'PPNForex', 'PpnForex') ?? 0, $row['Term'] ?? null, $periodMonths),
                'grand_total' => $this->catalystHeaderAmountPerTop($row['TotalForex'] ?? 0, $row['Term'] ?? null, $periodMonths),
                'terms_of_payment' => $term['top'] ?? $this->cleanString($row['Term'] ?? null),
                'top_months' => $this->catalystTopMonths($term, $periodMonths),
                'payment_method' => $term['timing'] ?? null,
                'billing_methods' => $term['timing'] ?? null,
                'additional_notes' => $this->cleanString($row['Remark'] ?? null),
                'internal_notes' => $this->cleanString($row['RemarkInternal'] ?? null),
                'quotation_type' => $this->normalizeQuotationType($row['SalesType'] ?? null),
                'existing_contract_id' => $this->resolveQuotationExistingContractId($sqNo),
                'is_latest_revision' => true,
                'status' => $status,
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    /** Harga per TOP baris rental SQ: Term & ContractPeriod header SQ (revisi terakhir). */
    protected function sourceQuotationPricePerTop(?string $quotationNumber, float $annualPrice): float
    {
        $header = (array) ($this->findSourceQuotationHeader($quotationNumber) ?? []);

        return $this->catalystPricePerTop($annualPrice, $header['Term'] ?? null, (int) ($header['ContractPeriod'] ?? 12));
    }

    protected $quotationSurveyCounter = [];

    protected function quotation_surveys(): array
    {
        // Link all split surveys back to their origin quotation
        $rentals = array_filter(
            $this->sourceQuotationRentalRows(),
            fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Building ?? null)
        );

        $grouped = [];
        foreach ($rentals as $r) {
            $sq = $this->normalizeDocumentNumber($r->TransNmbr ?? null) ?? '';
            $bd = trim($r->Building ?? '');
            if ($sq && $bd && !isset($grouped["{$sq}||{$bd}"])) {
                $payload = (array) $r;
                $payload['TransNmbr'] = $sq;
                $grouped["{$sq}||{$bd}"] = $payload;
            }
        }

        $this->quotationSurveyCounter = [];

        return $this->runRows('quotation_surveys', 'MKTQuotationRental_qs', array_values($grouped), function(array $row) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null) ?? '';
            $bd = trim($row['Building'] ?? '');
            $key = $this->quotationSurveySourceKey($sqNo, $bd);

            $quotationId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($sqNo), 'quotations');
            $surveyId = $this->findMappedTargetId('MKTQuotationRental_survey', $key, 'surveys');

            if (!$quotationId || !$surveyId) {
                return $this->skippedRow('Q/S ID missing', $key);
            }

            $this->quotationSurveyCounter[$quotationId] = ($this->quotationSurveyCounter[$quotationId] ?? 0) + 1;

            if ($this->quotationSurveyCounter[$quotationId] === 1 && $this->apply) {
                DB::table('quotations')->where('id', $quotationId)->update(['survey_id' => $surveyId]);
            }

            $exists = DB::table('quotation_surveys')->where('quotation_id', $quotationId)->where('survey_id', $surveyId)->exists();
            if (!$exists && $this->apply) {
                DB::table('quotation_surveys')->insert([
                    'quotation_id' => $quotationId,
                    'survey_id' => $surveyId,
                    'added_at' => now(),
                    'added_by' => $this->actorId(),
                    'sort_order' => $this->quotationSurveyCounter[$quotationId] - 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return ['action' => $exists ? 'skipped' : 'inserted'];
        });
    }

    protected function quotation_rooms(): array
    {
        $rentals = array_filter(
            $this->sourceQuotationRentalRows(),
            fn ($row) => !blank($row->TransNmbr ?? null)
        );

        $grouped = [];
        foreach ($rentals as $r) {
            $sq = $this->normalizeDocumentNumber($r->TransNmbr ?? null) ?? '';
            $bd = trim($r->Building ?? '');
            $key = implode('||', [$sq, $bd, trim($r->FloorCode ?? ''), trim($r->RoomCode ?? ''), trim($r->Room ?? '')]);
            if ($sq && !isset($grouped[$key]) && $this->sourceRowHasQuantity((array) $r, true)) {
                $payload = (array) $r;
                $payload['TransNmbr'] = $sq;
                $grouped[$key] = [
                    'key' => $key,
                    'row' => $payload
                ];
            }
        }

        return $this->runRows('quotation_rooms', 'MKTQuotationRental_qr_room', array_values($grouped), function(array $item) {
            $key = $item['key'];
            $row = $item['row'];
            $parts = explode('||', $key);
            $quotationId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($parts[0]), 'quotations');
            if (!$quotationId) {
                return $this->skippedRow('Qid missing', $this->makeKey($key));
            }

            $buildingId = $this->findMappedTargetId('MsBuilding', $this->makeKey($parts[1]), 'buildings');
            $surveyId = $this->findMappedTargetId('MKTQuotationRental_survey', $this->quotationSurveySourceKey($parts[0], $parts[1]), 'surveys');
            $survey = $this->cachedTargetRecord('surveys', $surveyId);
            $roomName = $this->cleanString($row['Room'] ?? null) ?: 'General';
            $masterRoomId = $this->ensureMasterRoomId(
                $buildingId,
                $survey->customer_id ?? null,
                $roomName,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                [
                    'length' => (float) ($row['Panjang'] ?? 0),
                    'width' => (float) ($row['Lebar'] ?? 0),
                    'height' => (float) ($row['Tinggi'] ?? 0),
                ]
            );

            return $this->syncRecord('quotation_rooms', 'MKTQuotationRental_qr_room', $this->makeKey($key), 'quotation_rooms', [
                'quotation_id' => $quotationId,
                'room_id' => $masterRoomId,
            ], [
                'room_name' => $roomName,
                'room_specifications' => $this->buildSourceDescription([
                    'LegacyBuildingCode' => $parts[1] ?? null,
                    'LegacyFloorCode' => $row['FloorCode'] ?? null,
                    'LegacyRoomCode' => $row['RoomCode'] ?? null,
                ]),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    protected function quotation_rentals(): array
    {
        $rows = array_map(
            fn ($row) => (array) $row,
            array_values(array_filter(
                $this->sourceQuotationRentalRows(),
                fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Product ?? null)
            ))
        );
        // Decorate with index because we need a unique index for row mapping
        foreach ($rows as $index => &$row) {
            $row['__index'] = $index;
        }

        return $this->runRows('quotation_rentals', 'MKTQuotationRental_qr', $rows, function(array $row) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null);
            $product = $this->cleanString($row['Product'] ?? null);
            $sourceKey = $this->makeKey("{$sqNo}||" . ($row['__index'] ?? ''));
            
            // Disaring di mapper (bukan sebelum __index dibuat) supaya kunci peta baris lain tetap.
            if (!$this->sourceRowHasQuantity($row, true)) {
                return ['action' => 'skipped'];
            }

            $quotationId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($sqNo), 'quotations');
            if (!$quotationId) {
                return $this->skippedRow('Q missing', $sourceKey);
            }

            $roomKey = implode('||', [$sqNo, trim($row['Building']??''), trim($row['FloorCode']??''), trim($row['RoomCode']??''), trim($row['Room']??'')]);
            $quotationRoomId = $this->findMappedTargetId('MKTQuotationRental_qr_room', $this->makeKey($roomKey), 'quotation_rooms');
            if (!$quotationRoomId) {
                return $this->failedRow('Quotation room missing');
            }

            $rentalId = $this->resolveMasterRentalId($product);
            if (!$rentalId) {
                return $this->failedRow('Master rental missing for ' . ($product ?? 'empty'));
            }

            $qty = (float) ($row['QtyTotal'] ?? $row['QtyContract'] ?? 1);
            $qtyFree = $this->sourceQtyFree($row);
            $annualPrice = (float) ($row['PriceForex'] ?? 0);
            $price = $this->sourceQuotationPricePerTop($sqNo, $annualPrice);

            $index = $row['__index'];

            return $this->syncRecord('quotation_rentals', 'MKTQuotationRental_qr', $sourceKey, 'quotation_rentals', [
                'quotation_id' => $quotationId,
                'quotation_room_id' => $quotationRoomId,
                'master_rental_id' => $rentalId,
            ], [
                'quantity' => $qty,
                'qty_free' => $qtyFree,
                'unit_price' => $price,
                'total_price' => $qty * $price,
                'aroma_name' => $product ?? '',
                'rental_specifications' => $this->buildSourceDescription([
                    'LegacyBuildingCode' => $row['Building'] ?? null,
                    'LegacyFloorCode' => $row['FloorCode'] ?? null,
                    'LegacyRoomCode' => $row['RoomCode'] ?? null,
                    'LegacyFrequency' => $row['FrequencyService'] ?? null,
                    'CatalystPricePerYear' => $annualPrice,
                ]),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    protected function quotation_details(): array
    {
        $rows = array_map(
            fn ($row) => (array) $row,
            array_values(array_filter(
                $this->sourceQuotationRentalRows(),
                fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Product ?? null)
            ))
        );

        foreach ($rows as $index => &$row) {
            $row['__index'] = $index;
        }

        return $this->runRows('quotation_details', 'MKTQuotationRental_detail', $rows, function(array $row) {
            $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null);
            $sourceKey = $this->makeKey([
                $sqNo,
                $row['Building'] ?? null,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                $row['Room'] ?? null,
                $row['Product'] ?? null,
                $row['__index'] ?? null,
            ]);
            if (!$this->sourceRowHasQuantity($row, true)) {
                return ['action' => 'skipped'];
            }

            $quotationId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($sqNo), 'quotations');
            if (!$quotationId) {
                return $this->skippedRow('Q missing', $sourceKey);
            }

            $surveyId = $this->findMappedTargetId(
                'MKTQuotationRental_survey',
                $this->quotationSurveySourceKey($sqNo, $this->cleanString($row['Building'] ?? null) ?? ''),
                'surveys'
            );
            if (!$surveyId) {
                return $this->skippedRow('Survey missing', $sourceKey);
            }

            $surveyDetailId = $this->findMappedTargetId(
                'MKTQuotationRental_room',
                $this->quotationRoomSourceKey(
                    $sqNo,
                    $row['Building'] ?? null,
                    $row['FloorCode'] ?? null,
                    $row['RoomCode'] ?? null,
                    $row['Room'] ?? null
                ),
                'survey_details'
            );
            if (!$surveyDetailId) {
                return $this->failedRow('Survey detail missing');
            }

            $rentalId = $this->resolveMasterRentalId($row['Product'] ?? null);
            if (!$rentalId) {
                return $this->failedRow('Master rental missing');
            }

            $qty = (float) ($row['QtyTotal'] ?? $row['QtyContract'] ?? 1);
            $qtyFree = $this->sourceQtyFree($row);
            $price = $this->sourceQuotationPricePerTop($sqNo, (float) ($row['PriceForex'] ?? 0));

            return $this->syncRecord('quotation_details', 'MKTQuotationRental_detail', $this->makeKey([
                $sqNo,
                $row['Building'] ?? null,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                $row['Room'] ?? null,
                $row['Product'] ?? null,
                $row['__index'] ?? null,
            ]), 'quotation_details', [
                'quotation_id' => $quotationId,
                'survey_id' => $surveyId,
                'room_id' => $surveyDetailId,
                'master_rental_id' => $rentalId,
            ], [
                'rental_alias' => $this->cleanString($row['Product'] ?? null),
                'room_name' => $this->cleanString($row['Room'] ?? null) ?: 'General',
                'quantity' => $qty,
                'qty_free' => $qtyFree,
                'unit_price' => $price,
                'total_price' => $qty * $price,
                'specifications' => json_encode([
                    'legacy_floor_code' => $this->cleanString($row['FloorCode'] ?? null),
                    'legacy_room_code' => $this->cleanString($row['RoomCode'] ?? null),
                    'legacy_building_code' => $this->cleanString($row['Building'] ?? null),
                ]),
                'old_contract_number' => $this->quotationRowOldContractNumber($row),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    /** @var array{room: array<string, list<string>>}|null */
    private ?array $quotationOldContractFallbacks = null;

    /**
     * Nomor kontrak lama untuk satu baris MKTQuotationRental. Catalyst menulis OldContractNo hanya
     * di baris rental LAMA (qty 0, diganti) - baris rental baru yang masuk KGI kosong (tim 30 Nov
     * 2026, BDG-SQ/26-01/0008: A304 -> L2K). Urutan: nomor baris itu sendiri, lalu nomor di
     * ruangan yang sama (nama ruang dibandingkan tanpa spasi/tanda baca: "H & M" = "H - M").
     * Tidak diambil dari tingkat SQ: ruangan yang memang baru di SQ renewal harus tetap kosong.
     */
    protected function quotationRowOldContractNumber(array $row): ?string
    {
        $own = $this->cleanString($row['OldContractNo'] ?? null);
        if ($own) {
            return $own;
        }

        if ($this->quotationOldContractFallbacks === null) {
            $this->quotationOldContractFallbacks = ['room' => []];
            foreach ($this->sourceQuotationRentalRows() as $source) {
                $old = $this->cleanString($source->OldContractNo ?? null);
                if (! $old) {
                    continue;
                }
                $sqNo = $this->normalizeDocumentNumber($source->TransNmbr ?? null);
                $this->quotationOldContractFallbacks['room'][$this->quotationOldContractRoomKey($sqNo, (array) $source)][] = $old;
            }
        }

        $sqNo = $this->normalizeDocumentNumber($row['TransNmbr'] ?? null);

        return $this->joinOldContractNumbers($this->quotationOldContractFallbacks['room'][$this->quotationOldContractRoomKey($sqNo, $row)] ?? []);
    }

    private function quotationOldContractRoomKey(?string $sqNo, array $row): string
    {
        return implode('||', [
            $sqNo,
            mb_strtoupper(trim((string) ($row['Building'] ?? ''))),
            preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) ($row['Room'] ?? ''))),
        ]);
    }

    /** Nomor kontrak lama per baris rental; satu baris gabungan bisa berasal dari >1 kontrak lama. */
    protected function joinOldContractNumbers(array $numbers): ?string
    {
        $numbers = array_values(array_unique(array_filter(array_map(fn ($n) => $this->cleanString($n), $numbers))));
        sort($numbers);

        return $numbers ? mb_substr(implode(', ', $numbers), 0, 255) : null;
    }

    /**
     * Isi quotation_details.old_contract_number & contract_rentals.old_contract_number untuk data
     * yang SUDAH diimport, tanpa mengulang import (tim 30 Nov 2026, poin 4 & 5 old contract).
     * Memakai kunci peta yang sama dengan step quotation_details / contract_rentals dan hanya
     * menulis kolom old_contract_number.
     *
     * @return array{quotation_details: array<string,int>, contract_rentals: array<string,int>}
     */
    public function backfillRentalOldContractNumbers(bool $apply): array
    {
        $stats = [
            'quotation_details' => ['with_old' => 0, 'updated' => 0, 'unchanged' => 0, 'unmapped' => 0],
            'contract_rentals' => ['with_old' => 0, 'updated' => 0, 'unchanged' => 0, 'unmapped' => 0],
        ];

        $write = function (string $table, ?int $targetId, ?string $value, string $bucket) use ($apply, &$stats) {
            $stats[$bucket]['with_old']++;
            if (! $targetId) {
                $stats[$bucket]['unmapped']++;

                return;
            }
            $current = DB::table($table)->where('id', $targetId)->value('old_contract_number');
            if ((string) $current === (string) $value) {
                $stats[$bucket]['unchanged']++;

                return;
            }
            if ($apply) {
                DB::table($table)->where('id', $targetId)->update(['old_contract_number' => $value]);
            }
            $stats[$bucket]['updated']++;
        };

        $rows = array_map(
            fn ($row) => (array) $row,
            array_values(array_filter(
                $this->sourceQuotationRentalRows(),
                fn ($row) => !blank($row->TransNmbr ?? null) && !blank($row->Product ?? null)
            ))
        );
        // Kunci peta quotation_details diakhiri nomor urut baris sumber, padahal MKTQuotationRental
        // dibaca tanpa ORDER BY sehingga urutannya bisa berubah antar run (BDG-SQ/26-01/0008 tidak
        // ketemu). Dicocokkan per SQ + gedung + lantai + ruang + nama ruang + produk saja; semua
        // baris KGI dengan kombinasi itu mendapat gabungan nomor kontrak lamanya.
        $targetsByPrefix = [];
        DB::table('source_import_maps')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', 'MKTQuotationRental_detail')
            ->where('target_table', 'quotation_details')
            ->orderBy('id')
            ->get(['source_key', 'target_id'])
            ->each(function ($map) use (&$targetsByPrefix) {
                $position = strrpos((string) $map->source_key, '||');
                if ($position !== false && $map->target_id) {
                    $targetsByPrefix[mb_strtoupper(substr($map->source_key, 0, $position))][] = (int) $map->target_id;
                }
            });

        $oldByPrefix = [];
        foreach ($rows as $row) {
            $old = $this->quotationRowOldContractNumber($row);
            if (! $old) {
                continue;
            }
            $prefix = mb_strtoupper((string) $this->makeKey([
                $this->normalizeDocumentNumber($row['TransNmbr'] ?? null),
                $row['Building'] ?? null,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                $row['Room'] ?? null,
                $row['Product'] ?? null,
            ]));
            $oldByPrefix[$prefix][] = $old;
        }
        foreach ($oldByPrefix as $prefix => $numbers) {
            $value = $this->joinOldContractNumbers($numbers);
            $targets = array_unique($targetsByPrefix[$prefix] ?? []);
            if (! $targets) {
                $write('quotation_details', null, $value, 'quotation_details');

                continue;
            }
            foreach ($targets as $targetId) {
                $write('quotation_details', $targetId, $value, 'quotation_details');
            }
        }

        $sourceRows = $this->source()->table('MKTContractDt')->whereNotNull('TransNmbr')->whereNotNull('Product')->get()->map(fn ($r) => (array) $r)->all();
        foreach ($this->groupContractRentalRows($sourceRows) as $row) {
            $old = $this->joinOldContractNumbers($row['__old_contract_numbers'] ?? []);
            if (! $old) {
                continue;
            }
            $write('contract_rentals', $this->findMappedTargetId('MKTContractDt_rental', $this->makeKey($row['__group_key']), 'contract_rentals'), $old, 'contract_rentals');
        }

        return $stats;
    }

    protected function contracts(): array
    {
        $headers = $this->source()->table('MKTContractHd')->whereNotNull('TransNmbr')->get()->map(fn ($row) => (array) $row)->all();
        return $this->runRows('contracts', 'MKTContractHd', $headers, function(array $row) {
            $no = trim($row['TransNmbr'] ?? '');
            if (! $this->contractPassesClientFilter($no)) {
                return ['action' => 'skipped'];
            }

            $custCode = $this->cleanString($row['Customer'] ?? null);
            $customerId = $this->findMappedTargetId('MsCustomer', $this->makeKey($custCode), 'customers');
            if (!$customerId) return $this->failedRow('Customer missing');

            // Kolom sumbernya bernama `SQNo`; membacanya sebagai `SqNo` selalu
            // menghasilkan null dan memutus tautan kontrak -> SQ (lihat sourceValue()).
            $sqNo = $this->cleanString($this->sourceValue($row, 'SQNo', 'SqNo'));
            $contractDate = $this->toDate($row['TransDate'] ?? null);
            $quotationId = $this->resolveContractQuotationId($sqNo, $no, $customerId, $contractDate);
            // Klien (no. 8): Sales = sales awal (bisa sudah resign), Sales2 = sales pengganti
            // yang aktif. Sales2 dipakai bila terisi, kalau kosong kembali ke Sales.
            $salesCode = $this->cleanString($row['Sales2'] ?? null) ?: $this->cleanString($row['Sales'] ?? null);
            $marketingId = $salesCode ? $this->findMappedTargetId('MsEmployee', $this->makeKey($salesCode), 'users') : null;

            $statusRaw = strtoupper(trim($row['Status'] ?? 'P'));
            $fgTerminate = strtoupper(trim($row['FgTerminate'] ?? '')) === 'Y';
            
            $periodMonths = (int) ($row['ContractPeriod'] ?? 12);
            $startDate = $this->toDate($row['StartDate'] ?? $contractDate);
            $endDate = $this->toDate($row['EndDate'] ?? null);
            if (!$endDate && $startDate) {
                $endDate = \Carbon\Carbon::parse($startDate)->addMonths($periodMonths)->subDay()->toDateString();
            }

            // Pak Hengky 27 Nov 2026: basis harga Catalyst bisa per ruangan - kolomnya
            // MKTContractHd.PrintInvoice_By ("Room" / "Rental").
            $priceBasis = $this->normalizeCatalystPriceBasis($row['PrintInvoice_By'] ?? null);
            $extraPayload = $priceBasis ? ['price_basis' => $priceBasis] : [];

            return $this->syncRecord('contracts', 'MKTContractHd', $this->makeKey($no), 'contracts', [
                'contract_number' => $no,
            ], $extraPayload + [
                'customer_id' => $customerId,
                'quotation_id' => $quotationId,
                'marketing_id' => $marketingId,
                'contract_date' => $contractDate,
                'start_date' => $startDate,
                'end_date' => $endDate,
                // Pak Hengky 1 Des 2026: Contract Value/Net per TOP (standar KGI). BaseForex per periode.
                'contract_value' => $this->catalystHeaderAmountPerTop($row['BaseForex'] ?? 0, $row['Terms'] ?? null, $periodMonths),
                'net_value' => $this->catalystHeaderAmountPerTop($row['BaseForex'] ?? 0, $row['Terms'] ?? null, $periodMonths),
                // Pakai nilai TOP ADS, bukan kode mentah Catalyst - accessor
                // Contract::getTopIntervalMonthsAttribute() mem-parse string ini
                // untuk menentukan interval invoice.
                'term_of_payment' => $this->mapCatalystTermOfPayment($row['Terms'] ?? null)['top']
                    ?? $this->cleanString($row['Terms'] ?? null),
                'payment_terms' => $this->normalizeContractPaymentTerms($row['Terms'] ?? null),
                'npwp_number' => $this->cleanString($row['NPWP'] ?? null),
                // Klien (no. 11): nomor PO customer, dicetak di invoice.
                'po_number' => $this->cleanString($row['CustPONo'] ?? null),
                // --- tab Additional Info ---
                //
                // Diperiksa langsung di sumber (MKTContractHd, 71 kolom, 10.984 baris,
                // 22 Sep 2026) sesudah QA melapor "additional info kok gak ada? di
                // catalys ada". Yang benar-benar ADA cuma tiga ini:
                //   EmpSign      -> 10.984 baris terisi (kode pegawai, dipetakan ke users)
                //   ContractNote ->    758 baris terisi -> Catatan Tambahan
                //   InternalMemo ->  2.467 baris terisi -> Catatan Internal
                //
                // Sisanya JANGAN dicari lagi di tabel ini:
                //   - TTD Customer 1-3: kolomnya ada (ContactName1/2/3) tapi NOL baris
                //     terisi. TTD Customer 1 sebenarnya ada di MKTContractHd.CustContractSign
                //     -> MsContractSigning, diimport step contract_signings (27 Nov 2026).
                //   - TTD Customer 4, Tanggal Install, Tanggal Service Pertama, dan
                //     PIC Service (Email): tidak punya kolom sama sekali di MKTContractHd.
                //   - Kode PPN: bukan milik kontrak di Catalyst, adanya di MsCustomer
                //     (KodePPn) dan sudah masuk ke customers.ppn_code lewat step customers.
                //     Menurunkannya ke kontrak mengubah perhitungan pajak invoice, jadi
                //     ditinggalkan sampai klien memutuskan.
                'internal_signing_id' => $this->findMappedTargetId('MsEmployee', $this->makeKey($row['EmpSign'] ?? null), 'users'),
                'external_remark' => $this->cleanString($row['ContractNote'] ?? null),
                'internal_remark' => $this->cleanString($row['InternalMemo'] ?? null),
                'status' => $fgTerminate ? 'terminated' : ($statusRaw === 'X' ? 'inactive' : 'active'),
                'contract_status' => $fgTerminate ? 'terminated' : ($statusRaw === 'X' ? 'inactive' : 'active'),
                'contract_type' => $this->normalizeContractType($row['ContractType'] ?? null),
                'is_approved' => true,
                'is_posted' => $statusRaw === 'P',
                'is_contract' => true,
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    /**
     * Isi quotations.existing_contract_id setelah peta kontrak tersedia.
     *
     * Step `quotations` berjalan SEBELUM `contracts`, jadi saat baris quotation ditulis,
     * resolveQuotationExistingContractId() selalu mengembalikan NULL pada import dari nol -
     * peta MKTContractHd->contracts belum terisi. Akibatnya di halaman SQ renewal, baris
     * "Nomor Contract" hilang dan rental warisan dari kontrak lama tidak bisa ditarik.
     *
     * Pass ini mengerjakan resolusi yang sama sekali lagi, kali ini setelah `contracts` jalan.
     */
    /**
     * Isi master_rentals.service_frequency_id dari MsProduct.FrequencyService.
     *
     * Ini SATU-SATUNYA pengecualian sempit atas DISABLED_STEPS, dan sengaja dibuat
     * sebagai step tersendiri supaya step `master_rentals` tetap mati. Alasannya:
     * "Master Product.xlsx" — sumber resmi rental sejak 24 Agu 2026 — hanya memuat
     * kolom A-F, dan kadens service TIDAK ada di antaranya. Jadi kolom ini bukan data
     * Excel yang bisa tertimpa; dia memang tidak punya sumber selain Catalyst.
     *
     * Tanpa isi kolom ini, calculateTotalServicePeriodsForRental() selalu 0 dan tidak
     * ada kontrak mana pun yang bisa menghasilkan job service/check lanjutan (dilaporkan
     * QA 15/16 Sep dan 21 Sep 2026).
     *
     * Migrasi 2026_09_22_000001 sudah menebak kadens dari NAMA rental, tapi hanya 230
     * dari 337 nama menyebutkannya. Catalyst punya jawabannya untuk semuanya: per 22 Sep
     * 2026 kolom FrequencyService terisi di SELURUH 357 baris RNT (1XM 345, 2B1x 7,
     * 2XM 4, 3XM 1), dan 325 dari 337 rental_code lokal cocok dengan ProductCode-nya —
     * menutup 97 rental yang namanya tidak menyebut kadens.
     *
     * Pembatasan yang dijaga ketat:
     *  - hanya menyentuh baris yang service_frequency_id-nya masih NULL, jadi pilihan
     *    manusia lewat UI Master Rental maupun hasil migrasi tidak pernah ditimpa;
     *  - hanya dua kolom kadens itu, tidak satu pun kolom rental lainnya;
     *  - rental_code yang tidak ada di Catalyst dilewati, bukan dikarang.
     *
     * ⚠️ JANGAN dibalik jadi "Catalyst menang". Kedua sumber dibandingkan untuk 325
     * rental yang kodenya cocok (22 Sep 2026): 226 sepakat, 97 hanya diketahui Catalyst,
     * dan cuma 2 yang berbeda — pada dua-duanya NAMA-nya yang benar:
     *   ADS5000S-6-10  nama "6 SVC / YR" (tiap 2 bulan) vs Catalyst 2XM (2x sebulan)
     *   VG880-2        nama "Ganti Prefilter 2Bln 1x"   vs Catalyst 1XM (bulanan)
     * `1XM` mengisi 345 dari 357 baris sumber, jadi itu jelas nilai default Catalyst dan
     * bukan kadens yang benar-benar dicatat. Karena itu nama rental yang menyebut kadens
     * secara eksplisit dibiarkan menang, dan Catalyst dipakai untuk menutup kekosongan.
     * Cakupan akhirnya: 230 dari nama + 97 dari Catalyst = 327 dari 337.
     */
    protected function rental_service_frequency_links(): array
    {
        if (! Schema::hasTable('master_rentals') || ! Schema::hasTable('rental_service_frequencies')) {
            return ['stats' => $this->blankStats()];
        }

        // Kolomnya diperiksa dulu: kalau source Catalyst tidak punya FrequencyService,
        // query-nya akan melempar dan menggagalkan SELURUH import, bukan cuma step ini.
        $hasSourceColumn = $this->source()->selectOne(
            'SELECT 1 AS ok FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['MsProduct', 'FrequencyService']
        );

        if (! $hasSourceColumn) {
            $this->logOnce('rental_service_frequency_links', 'warning', 'no-frequency-column',
                'MsProduct tidak punya kolom FrequencyService - step dilewati, kadens tetap mengandalkan tebakan dari nama rental.', [
                    'source_table' => 'MsProduct',
                ]);

            return ['stats' => $this->blankStats()];
        }

        // Katalog kosong = migrasi 2026_09_22_000001 belum jalan. Tanpa penjaga ini
        // setiap baris gagal dengan pesan yang sama dan penyebab sebenarnya tenggelam
        // di antara ratusan baris error.
        if (DB::table('rental_service_frequencies')->whereNull('deleted_at')->count() === 0) {
            $this->logOnce('rental_service_frequency_links', 'warning', 'empty-frequency-catalog',
                'Katalog rental_service_frequencies masih kosong, jadi tidak ada tujuan pemetaan. '
                . 'Jalankan `php artisan migrate` (migrasi 2026_09_22_000001 mengisi katalognya) lalu ulangi step ini.', [
                    'target_table' => 'rental_service_frequencies',
                ]);

            return ['stats' => $this->blankStats()];
        }

        $rows = $this->source()->table('MsProduct')
            ->where('ProductType', 'RNT')
            ->whereNotNull('ProductCode')
            ->orderBy('ProductCode')
            ->get(['ProductCode', 'FrequencyService'])
            ->map(fn ($row) => (array) $row)
            ->all();

        return $this->runRows('rental_service_frequency_links', 'MsProduct', $rows, function (array $row) {
            $code = $this->makeKey($row['ProductCode'] ?? null);
            $frequency = $this->cleanString($row['FrequencyService'] ?? null);

            if (! $code) {
                return $this->skippedRow('Baris rental tanpa ProductCode.');
            }

            if (! $frequency) {
                return $this->skippedRow('FrequencyService kosong di sumber.', $code);
            }

            // rental_code hasil seed Excel bisa menyisakan spasi, jadi dibandingkan
            // setelah di-TRIM di kedua sisi.
            $rental = DB::table('master_rentals')
                ->whereRaw('TRIM(rental_code) = ?', [$code])
                ->whereNull('deleted_at')
                ->select('id', 'service_frequency_id')
                ->first();

            if (! $rental) {
                return $this->skippedRow('rental_code tidak ada di master_rentals (rental bersumber Excel).', $code);
            }

            if ($rental->service_frequency_id) {
                return ['action' => 'skipped'];
            }

            $frequencyId = $this->resolveRentalServiceFrequencyId($frequency);

            if (! $frequencyId) {
                return $this->failedRow(
                    'Kadens "' . $frequency . '" belum ada padanannya di katalog rental_service_frequencies.',
                    $code
                );
            }

            if ($this->apply) {
                DB::table('master_rentals')->where('id', $rental->id)->update($this->filterPayload('master_rentals', [
                    'service_frequency_id' => $frequencyId,
                    // Kolom teksnya ikut diisi kode aslinya supaya asal-usulnya terlihat,
                    // sama seperti yang ditulis step master_rentals sebelum dimatikan.
                    'service_frequency' => $frequency,
                    'updated_at' => now(),
                ]));
            }

            return ['action' => 'updated'];
        });
    }

    protected function quotation_existing_contracts(): array
    {
        $rows = [];
        foreach ($this->sourceQuotationOldContractByNumber() as $sqNo => $legacyContract) {
            $rows[] = ['TransNmbr' => $sqNo, 'OldContractNo' => $legacyContract];
        }

        return $this->runRows('quotation_existing_contracts', 'MKTQuotationHd', $rows, function (array $row) {
            $sqNo = $this->makeKey($row['TransNmbr'] ?? null);

            $quotationId = $this->findMappedTargetId('MKTQuotationHd', $sqNo, 'quotations');
            if (!$quotationId) {
                return $this->skippedRow('Q missing', $sqNo);
            }

            $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($row['OldContractNo'] ?? null), 'contracts');
            if (!$contractId) {
                // Kontrak lama SQ renewal memang sudah ter-renew, jadi wajar tidak lolos filter klien.
                if ($this->isKnownCatalystContractOutsideFilter((string) ($row['OldContractNo'] ?? ''))) {
                    return ['action' => 'skipped'];
                }

                return $this->failedRow('Old contract missing for ' . ($row['OldContractNo'] ?? 'empty'), $sqNo);
            }

            $current = DB::table('quotations')->where('id', $quotationId)->value('existing_contract_id');
            if ((int) $current === (int) $contractId) {
                return ['action' => 'skipped'];
            }

            if ($this->apply) {
                DB::table('quotations')->where('id', $quotationId)->update([
                    'existing_contract_id' => $contractId,
                    'updated_at' => now(),
                ]);
            }

            return ['action' => 'updated'];
        });
    }

    protected function contract_surveys(): array
    {
        $contracts = DB::table('contracts')->whereNotNull('quotation_id')->get();
        $items = [];

        foreach ($contracts as $c) {
            $qs = DB::table('quotation_surveys')->where('quotation_id', $c->quotation_id)->get();
            foreach ($qs as $survey) {
                $items[] = [
                    'contract_id' => $c->id,
                    'contract_number' => $c->contract_number,
                    'survey_id' => $survey->survey_id,
                ];
            }
        }

        return $this->runRows('contract_surveys', 'contract_surveys_v', $items, function(array $item) {
            $key = "{$item['contract_number']}||{$item['survey_id']}";
            
            $exists = DB::table('contract_surveys')
                ->where('contract_id', $item['contract_id'])
                ->where('survey_id', $item['survey_id'])
                ->exists();

            if (!$exists && $this->apply) {
                DB::table('contract_surveys')->insert([
                    'contract_id' => $item['contract_id'],
                    'survey_id' => $item['survey_id'],
                    'added_at' => now(),
                    'added_by' => $this->actorId(),
                    'sort_order' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return ['action' => $exists ? 'skipped' : 'inserted'];
        });
    }

    /**
     * TTD Customer di Additional Info kontrak (Pak Hengky 27 Nov 2026: "tidak terimport sama sekali";
     * jawaban klien no. 17: MsContractSigning PERLU diimport).
     *
     * Di Catalyst penandatangan kontrak bukan kolom MKTContractHd (ContactName1-3 kosong semua),
     * melainkan MKTContractHd.CustContractSign = MsContractSigning.CSCode milik customer kontrak
     * (PK MsContractSigning = CustCode + CSCode; per 27 Nov 2026 seluruh 7.459 kontrak posted
     * terisi dan semuanya ketemu pasangannya). Di KGI TTD Customer 1 adalah customer_contacts.id,
     * jadi penandatangan dicari/dibuat sebagai kontak customer (nama, jabatan = Title, HP, email)
     * lalu dipasang ke contracts.customer_signing_1_id.
     *
     * MsContractSigning (10.182 baris) dibaca per potongan berurutan PK - query gabungan sebelumnya
     * timeout - dan hanya baris milik customer kontrak yang lolos filter yang disimpan di memori.
     */
    protected function contract_signings(): array
    {
        $contracts = [];
        $neededCustomers = [];
        foreach ($this->sourceContractHeadersByNumber() as $contractKey => $header) {
            $signCode = $this->makeKey($header['CustContractSign'] ?? null);
            $custCode = $this->makeKey($header['Customer'] ?? null);
            if (!$signCode || !$custCode || !$this->contractPassesClientFilter($contractKey)) {
                continue;
            }

            $contracts[] = ['contract_no' => $contractKey, 'cust_code' => $custCode, 'sign_code' => $signCode];
            $neededCustomers[mb_strtoupper($custCode)] = true;
        }

        $signers = [];
        if ($contracts !== []) {
            $this->source()->table('MsContractSigning')
                ->orderBy('CustCode')
                ->orderBy('CSCode')
                ->chunk(2000, function ($rows) use (&$signers, $neededCustomers): void {
                    foreach ($rows as $row) {
                        $row = (array) $row;
                        $custCode = $this->makeKey($row['CustCode'] ?? null);
                        $signCode = $this->makeKey($row['CSCode'] ?? null);
                        if ($custCode && $signCode && isset($neededCustomers[mb_strtoupper($custCode)])) {
                            $signers[mb_strtoupper($custCode . '||' . $signCode)] = $row;
                        }
                    }
                });
        }

        return $this->runRows('contract_signings', 'MsContractSigning', $contracts, function (array $item) use ($signers) {
            $sourceKey = $this->makeKey([$item['cust_code'], $item['sign_code']]);
            $contractId = $this->findMappedTargetId('MKTContractHd', $item['contract_no'], 'contracts');
            if (!$contractId) {
                return $this->skippedRow('Kontrak belum diimport.', $item['contract_no']);
            }

            $signer = $signers[mb_strtoupper($sourceKey)] ?? null;
            $name = $signer ? $this->cleanString(preg_replace('/\s+/u', ' ', (string) ($signer['CSName'] ?? ''))) : null;
            if (!$name) {
                return $this->skippedRow('Penandatangan ' . $sourceKey . ' tidak ada di MsContractSigning.', $item['contract_no']);
            }

            $contract = $this->cachedTargetRecord('contracts', (int) $contractId);
            $customerId = (int) ($contract->customer_id ?? 0);
            if (!$customerId) {
                return $this->skippedRow('Kontrak tanpa customer.', $item['contract_no']);
            }

            $contactId = $this->findMappedTargetId('MsContractSigning', $sourceKey, 'customer_contacts');
            if (!$contactId) {
                // Penandatangan sering sudah ada sebagai kontak (MsCustContact) - pakai yang itu.
                $existing = DB::table('customer_contacts')
                    ->where('customer_id', $customerId)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->when(in_array('deleted_at', $this->columns('customer_contacts'), true), fn ($query) => $query->whereNull('deleted_at'))
                    ->orderBy('id')
                    ->first();
                $contactId = $existing->id ?? null;
            }

            $contactPayload = array_filter([
                'position' => $this->cleanString($signer['Title'] ?? null),
                'phone' => $this->normalizePhoneLike($signer['Phone'] ?? null),
                'email' => $this->normalizeEmailLike($signer['Email'] ?? null),
            ], fn ($value) => $value !== null);

            if (!$contactId) {
                $contactId = $this->apply
                    ? $this->insertTargetRecord('customer_contacts', $this->filterPayload('customer_contacts', [
                        'customer_id' => $customerId,
                        'name' => $name,
                        'is_active' => $this->yesNoToBool($signer['FgActive'] ?? null, true),
                    ] + $contactPayload))
                    : $this->nextTempId();
            } elseif ($this->apply) {
                // Kontak yang sudah ada hanya dilengkapi, tidak ditimpa.
                $current = DB::table('customer_contacts')->where('id', $contactId)->first();
                $fill = array_filter($contactPayload, fn ($value, $column) => blank($current->{$column} ?? null), ARRAY_FILTER_USE_BOTH);
                if ($fill !== []) {
                    DB::table('customer_contacts')->where('id', $contactId)->update($this->filterPayload('customer_contacts', $fill + ['updated_at' => now()]));
                }
            }

            $this->rememberMap('MsContractSigning', $sourceKey, 'customer_contacts', (int) $contactId, $signer);

            if ($this->apply && $contactId > 0 && Schema::hasTable('customer_customer_contact')
                && !DB::table('customer_customer_contact')->where('customer_id', $customerId)->where('customer_contact_id', $contactId)->exists()) {
                DB::table('customer_customer_contact')->insert([
                    'customer_id' => $customerId,
                    'customer_contact_id' => $contactId,
                    'is_primary' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ((int) ($contract->customer_signing_1_id ?? 0) === (int) $contactId) {
                return ['action' => 'skipped'];
            }

            if ($this->apply && $contactId > 0) {
                DB::table('contracts')->where('id', $contractId)->update([
                    'customer_signing_1_id' => $contactId,
                    'updated_at' => now(),
                ]);
            }

            return ['action' => 'updated'];
        });
    }

    protected function billing_groups(): array
    {
        $rows = $this->source()->table('MKTContractDt')
            ->whereNotNull('TransNmbr')
            ->whereNotNull('BillingGroup')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $contractNo = $this->cleanString($row->TransNmbr ?? null);
            $billingCode = $this->cleanString($row->BillingGroup ?? null);
            $groupKey = $this->makeKey([$contractNo, $billingCode]);
            if (!$groupKey || $this->isUnusedCatalystDetailRow($contractNo) || ! $this->contractPassesClientFilter($contractNo)) {
                continue;
            }

            $amount = (float) ($row->AmountForex ?? 0);
            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'row' => (array) $row,
                    'amount' => $amount,
                    'has_quantity' => false,
                ];
            } else {
                $grouped[$groupKey]['amount'] += $amount;
            }
            $grouped[$groupKey]['has_quantity'] = $grouped[$groupKey]['has_quantity'] || $this->sourceRowHasQuantity((array) $row);
        }

        // Billing group yang seluruh barisnya QTY + QTY free < 1 tidak punya unit untuk ditagih.
        $grouped = array_filter($grouped, fn (array $item) => $item['has_quantity']);

        $legacyBillingGroups = $this->sourceBillingGroupsByCode();

        return $this->runRows('billing_groups', 'MKTContractDt_billing', array_values($grouped), function(array $item) use ($legacyBillingGroups) {
            $row = $item['row'];
            $contractNo = $this->cleanString($row['TransNmbr'] ?? null);
            $billingCode = $this->cleanString($row['BillingGroup'] ?? null);

            $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($contractNo), 'contracts');
            if (!$contractId) {
                return $this->failedRow('Contract missing for billing group');
            }

            $contract = DB::table('contracts')->where('id', $contractId)->first();
            $legacyBilling = $billingCode ? ($legacyBillingGroups[$this->makeKey($billingCode)] ?? null) : null;
            $customer = $contract?->customer_id ? DB::table('customers')->where('id', $contract->customer_id)->first() : null;
            $taxPayload = $this->resolveBillingGroupTaxPayload($contract->customer_id ?? null, $row['NPWP'] ?? null, $legacyBilling, $row['NIK'] ?? null);
            $sourceHeader = $this->sourceContractHeadersByNumber()[$this->makeKey($contractNo)] ?? [];
            $bankFields = $this->billingGroupBankPaymentFields($sourceHeader['BankPayment'] ?? null);
            $billingCustomerCode = $this->makeKey($legacyBilling->CustCode ?? null) ?: $this->makeKey($sourceHeader['Customer'] ?? null);
            $financeContact = $this->sourceFinanceContactsByCustomer()[mb_strtoupper((string) $billingCustomerCode)] ?? [];
            $sourceCustomer = $this->sourceCustomerContactInfo()[mb_strtoupper((string) $billingCustomerCode)] ?? [];

            return $this->syncRecord('billing_groups', 'MKTContractDt_billing', $this->makeKey([$contractNo, $billingCode]), 'billing_groups', [
                'contract_id' => $contractId,
                'billing_group_name' => $billingCode ?: ('Billing Group ' . $contractNo),
            ], array_filter([
                'customer_id' => $contract->customer_id ?? null,
                'billing_group_name' => $billingCode ?: ('Billing Group ' . $contractNo),
                // QA 26 Nov 2026: nomor transaksi BG = kode Catalyst (ADS-BIL-MM/XXXX).
                'transaction_number' => $billingCode && preg_match(\App\Models\Finance\BillingGroup::TRANSACTION_NUMBER_PATTERN, $billingCode) ? $billingCode : null,
                'billing_frequency' => 'monthly',
                'billing_start_date' => $contract->start_date ?? null,
                'billing_end_date' => $contract->end_date ?? null,
                // Jawaban tim 28 Nov 2026: tagihan billing group per TOP. AmountForex Catalyst per tahun
                // (lihat catalystPricePerTop()), jadi dikali faktor TOP kontrak.
                'billing_amount' => round((float) ($item['amount'] ?? 0) * $this->catalystTopPriceFactor($sourceHeader['Terms'] ?? null, (int) ($sourceHeader['ContractPeriod'] ?? 12)), 2),
                'is_active' => true,
                // Temuan 27 Nov (BG 21013/21014 ADS-AG/26-07/0096): MsBillingGroup.Attn/Telp/Phone/
                // EmailBilling memang kosong di Catalyst untuk BG ini, dan banyak BG lain berisi
                // placeholder ("-", ".", "/N"). Placeholder -> NULL; Telp kosong ('' bukan NULL) kini
                // jatuh ke Phone; yang masih kosong dilengkapi kontak Finance customer (MsCustContact
                // Type Finance) lalu telepon/email MsCustomer.
                'pic_name' => $this->cleanPlaceholder($legacyBilling->Attn ?? null)
                    ?? $this->cleanPlaceholder($financeContact['ContactName'] ?? null),
                'pic_phone' => $this->normalizePhoneLike($legacyBilling->Telp ?? null)
                    ?? $this->normalizePhoneLike($legacyBilling->Phone ?? null)
                    ?? $this->normalizePhoneLike($financeContact['Handphone'] ?? null)
                    ?? $this->normalizePhoneLike($financeContact['Phone'] ?? null)
                    ?? $this->normalizePhoneLike($sourceCustomer['Phone'] ?? null),
                'pic_email' => $this->cleanEmailList($legacyBilling->EmailBilling ?? null)
                    ?? $this->cleanEmailList($financeContact['Email'] ?? null)
                    ?? $this->cleanEmailList($sourceCustomer['Email'] ?? null),
                'pic_address' => $this->cleanPlaceholder($legacyBilling->Address ?? null),
                'npwp_name' => $this->cleanString($customer->name ?? null),
                // Pak Hengky 27 Nov 2026: default jenis invoice BG hasil import = Hard Copy. Hanya
                // untuk BG baru; pilihan di BG yang sudah ada (import ulang) tidak ditimpa ('' dibuang
                // array_filter di bawah, jadi kolomnya tidak ikut di-update).
                'invoice_type' => $this->findMappedTargetId('MKTContractDt_billing', $this->makeKey([$contractNo, $billingCode]), 'billing_groups')
                    ? ''
                    : 'hard_copy',
                // DR 17 Des 2026: cabang nomor invoice. Hanya BG baru, pilihan manual tidak ditimpa.
                'branch_id' => $this->findMappedTargetId('MKTContractDt_billing', $this->makeKey([$contractNo, $billingCode]), 'billing_groups')
                    ? ''
                    : ($this->findMappedTargetId('MsBranch', $this->makeKey($legacyBilling->Branch ?? null), 'branches') ?? ''),
                // Pak Hengky 27 Nov 2026: Bank Payment kontrak (MKTContractHd.BankPayment ->
                // MsPayType -> bank_payments, step bank_payments) tampil di detail billing group.
                'payment_method' => $bankFields['payment_method'] ?? null,
                'virtual_account_number' => $bankFields['virtual_account_number'] ?? $this->cleanString($contract->virtual_account ?? null),
                'bank_name' => $bankFields['bank_name'] ?? null,
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ] + $taxPayload, fn ($value) => !($value === '' || $value === [])), $row);
        });
    }

    protected function contract_buildings(): array
    {
        $rows = $this->source()->table('MKTContractDt')
            ->whereNotNull('TransNmbr')
            ->whereNotNull('Building')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            if ($this->isUnusedCatalystDetailRow($row->TransNmbr ?? null) || ! $this->contractPassesClientFilter($row->TransNmbr ?? null)) {
                continue;
            }

            $key = $this->makeKey([$row->TransNmbr ?? null, $row->BillingGroup ?? null, $row->Building ?? null]);
            if ($key && !isset($grouped[$key]) && $this->sourceRowHasQuantity((array) $row)) {
                $grouped[$key] = (array) $row;
            }
        }

        return $this->runRows('contract_buildings', 'MKTContractDt_building', array_values($grouped), function(array $row) {
            $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($row['TransNmbr'] ?? null), 'contracts');
            $buildingId = $this->findMappedTargetId('MsBuilding', $this->makeKey($row['Building'] ?? null), 'buildings');
            $billingGroupId = $this->findMappedTargetId('MKTContractDt_billing', $this->makeKey([$row['TransNmbr'] ?? null, $row['BillingGroup'] ?? null]), 'billing_groups');

            if (!$contractId || !$buildingId || !$billingGroupId) {
                return $this->failedRow('Contract/building/billing group mapping missing');
            }

            $exists = DB::table('billing_group_buildings')
                ->where('billing_group_id', $billingGroupId)
                ->where('building_id', $buildingId)
                ->exists();

            if (!$exists && $this->apply) {
                DB::table('billing_group_buildings')->insert([
                    'billing_group_id' => $billingGroupId,
                    'building_id' => $buildingId,
                    'billing_amount' => round((float) ($row['AmountForex'] ?? 0) * $this->catalystTopPriceFactor(
                        ($this->sourceContractHeadersByNumber()[$this->makeKey($row['TransNmbr'] ?? null)] ?? [])['Terms'] ?? null,
                        (int) (($this->sourceContractHeadersByNumber()[$this->makeKey($row['TransNmbr'] ?? null)] ?? [])['ContractPeriod'] ?? 12)
                    ), 2),
                    'is_active' => true,
                    'created_by' => $this->actorId(),
                    'updated_by' => $this->actorId(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $legacyExists = DB::table('contract_buildings')
                ->where('billing_id', $billingGroupId)
                ->where('building_id', $buildingId)
                ->exists();

            if (!$legacyExists && $this->apply) {
                DB::table('contract_buildings')->insert([
                    'billing_id' => $billingGroupId,
                    'building_id' => $buildingId,
                ]);
            }

            return ['action' => ($exists || $legacyExists) ? 'updated' : 'inserted'];
        });
    }

    protected function contract_rooms(): array
    {
        $rows = $this->source()->table('MKTContractDt')->whereNotNull('TransNmbr')->get();

        $grouped = [];
        foreach ($rows as $r) {
            $cn = trim($r->TransNmbr ?? '');
            if ($this->isUnusedCatalystDetailRow($cn) || ! $this->contractPassesClientFilter($cn)) {
                continue;
            }

            $key = implode('||', [$cn, trim($r->Building ?? ''), trim($r->FloorCode ?? ''), trim($r->RoomCode ?? ''), trim($r->Room ?? '')]);
            // Ruangan yang hanya berisi baris QTY + QTY free < 1 tidak diimport.
            if ($cn && !isset($grouped[$key]) && $this->sourceRowHasQuantity((array) $r)) {
                $grouped[$key] = [
                    'key' => $key,
                    'row' => (array) $r
                ];
            }
        }

        return $this->runRows('contract_rooms', 'MKTContractDt_room', array_values($grouped), function(array $item) {
            $key = $item['key'];
            $parts = explode('||', $key);
            
            $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($parts[0]), 'contracts');
            if (!$contractId) {
                return $this->failedRow('Contract Missing');
            }

            $row = $item['row'];
            $contract = DB::table('contracts')->where('id', $contractId)->first();
            $buildingId = $this->findMappedTargetId('MsBuilding', $this->makeKey($parts[1] ?? null), 'buildings');
            $masterRoomId = $this->ensureMasterRoomId(
                $buildingId,
                $contract->customer_id ?? null,
                $row['Room'] ?? null,
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null
            );
            $billingGroupId = $this->findMappedTargetId('MKTContractDt_billing', $this->makeKey([$parts[0] ?? null, $row['BillingGroup'] ?? null]), 'billing_groups');

            return $this->syncRecord('contract_rooms', 'MKTContractDt_room', $this->makeKey($key), 'contract_rooms', [
                'contract_id' => $contractId,
                'room_id' => $masterRoomId,
            ], [
                'billing_group_id' => $billingGroupId,
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $item['row']);
        });
    }

    protected function contract_rentals(): array
    {
        $sourceRows = $this->source()->table('MKTContractDt')->whereNotNull('TransNmbr')->whereNotNull('Product')->get()->map(fn($r)=>(array)$r)->all();

        $rows = $this->groupContractRentalRows($sourceRows);

        return $this->runRows('contract_rentals', 'MKTContractDt_rental', $rows, function(array $row) {
            $contractNo = $this->cleanString($row['TransNmbr'] ?? null);
            $product = $this->cleanString($row['Product'] ?? null);
            
            $contractId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($contractNo), 'contracts');
            if (!$contractId) {
                return $this->failedRow('C Missing');
            }

            $rentalId = $this->resolveMasterRentalId($product);
            if (!$rentalId) {
                return $this->failedRow('Master rental missing');
            }

            $qty = (float) ($row['Qty'] ?? 0);
            $qtyFree = $this->sourceQtyFree($row);
            // PriceForex Catalyst = harga per tahun -> harga per TOP (lihat catalystPricePerTop()).
            $header = $this->sourceContractHeadersByNumber()[$this->makeKey($contractNo)] ?? [];
            $factor = $this->catalystTopPriceFactor($header['Terms'] ?? null, (int) ($header['ContractPeriod'] ?? 12));
            $price = round((float) ($row['PriceForex'] ?? 0) * $factor, 2);
            $totalPrice = round((float) ($row['__total_price'] ?? ($qty * (float) ($row['PriceForex'] ?? 0))) * $factor, 2);
            $roomId = $this->findMappedTargetId('CATALYST_ROOM', $this->makeKey([
                $this->findMappedTargetId('MsBuilding', $this->makeKey($row['Building'] ?? null), 'buildings'),
                $row['FloorCode'] ?? null,
                $row['RoomCode'] ?? null,
                $row['Room'] ?? null,
            ]), 'master_rooms');

            return $this->syncRecord('contract_rentals', 'MKTContractDt_rental', $this->makeKey($row['__group_key']), 'contract_rentals', [
                'contract_id' => $contractId,
                'master_rental_id' => $rentalId,
                'room_id' => $roomId,
            ], [
                'rental_alias' => $product,
                'quantity' => $qty,
                'qty_free' => $qtyFree,
                'unit_price' => $price,
                'total_price' => $totalPrice,
                'old_contract_number' => $this->joinOldContractNumbers($row['__old_contract_numbers'] ?? []),
                'created_by' => $this->actorId(),
                'updated_by' => $this->actorId(),
            ], $row);
        });
    }

    protected function job_advices(): array
    {
        $rows = $this->source()->table('MKTContractJobOut')
            ->whereNotNull('ContractNo')
            ->orderBy('ContractNo')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $grouped = [];
        foreach ($rows as $row) {
            $contractNo = $this->normalizeDocumentNumber($row['ContractNo'] ?? null);
            // Job Advice kontrak lama yang sengaja tidak diimport (filter klien) ikut dilewati.
            if ($contractNo && $this->isKnownCatalystContractOutsideFilter($contractNo)) {
                continue;
            }

            if ($contractNo && !isset($grouped[$contractNo])) {
                $row['ContractNo'] = $contractNo;
                $grouped[$contractNo] = $row;
            }
        }

        return $this->runRows('job_advices', 'MKTContractJobOut', array_values($grouped), function (array $row) {
            $contractNo = $this->normalizeDocumentNumber($row['ContractNo'] ?? null);
            $sourceKey = $this->makeKey($contractNo);
            if (!$contractNo || !$sourceKey) {
                return $this->skippedRow('ContractNo missing.', $sourceKey);
            }

            $source = $this->resolveCatalystJobAdviceSource($contractNo);
            if (!$source) {
                return $this->failedRow('Contract or quotation mapping missing for Job Advice.', $sourceKey);
            }

            // JobOut yang menunjuk SQ (bukan kontrak) ikut dilewati bila kontrak hasil SQ itu
            // sendiri tidak lolos filter klien (deleted/terminate/berakhir/ter-renew) - kalau tidak,
            // kontrak yang sengaja tidak diimport tetap muncul lewat JA berbasis quotation.
            if ($source['type'] === 'quotation' && $this->quotationWithoutValidContract($source['document_number'])) {
                return ['action' => 'skipped'];
            }

            $target = $this->cachedTargetRecord($source['target_table'], $source['target_id']);
            if (!$target) {
                return $this->failedRow('Target ' . $source['type'] . ' missing for Job Advice.', $sourceKey);
            }

            $payload = $source['type'] === 'contract'
                ? $this->buildCatalystJobAdvicePayload($target, $contractNo, $source['document_number'])
                : $this->buildCatalystQuotationJobAdvicePayload($target, $contractNo, $source['document_number']);

            return $this->syncRecord('job_advices', 'MKTContractJobOut', $sourceKey, 'job_advices', [
                'job_advice_number' => $this->catalystJobAdviceNumber($contractNo),
            ], $payload, $row);
        });
    }

    protected function job_advice_rooms(): array
    {
        $contractRows = $this->source()->table('MKTContractJobOut')
            ->whereNotNull('ContractNo')
            ->orderBy('ContractNo')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $contractNumbers = [];
        foreach ($contractRows as $row) {
            $contractNo = $this->normalizeDocumentNumber($row['ContractNo'] ?? null);
            if ($contractNo && ! $this->isKnownCatalystContractOutsideFilter($contractNo)) {
                $contractNumbers[$contractNo] = $contractNo;
            }
        }

        $rows = [];
        foreach (array_values($contractNumbers) as $contractNo) {
            $source = $this->resolveCatalystJobAdviceSource($contractNo);
            if ($source && $source['type'] === 'quotation' && $this->quotationWithoutValidContract($source['document_number'])) {
                continue;
            }

            $jobAdviceId = $this->findMappedTargetId('MKTContractJobOut', $this->makeKey($contractNo), 'job_advices');

            if (!$source || !$jobAdviceId) {
                $rows[] = [
                    '__contract_no' => $contractNo,
                    '__skip_reason' => 'Contract/quotation or Job Advice mapping missing.',
                ];
                continue;
            }

            $isContract = $source['type'] === 'contract';
            $rentalTable = $isContract ? 'contract_rentals' : 'quotation_rentals';
            $parentColumn = $isContract ? 'contract_id' : 'quotation_id';
            $rentals = DB::table($rentalTable)
                ->where($parentColumn, $source['target_id'])
                ->orderBy('id')
                ->get();

            if ($rentals->isEmpty()) {
                $rows[] = [
                    '__contract_no' => $contractNo,
                    '__job_advice_id' => $jobAdviceId,
                    '__skip_reason' => 'No ' . $source['type'] . ' rentals found for Job Advice room import.',
                ];
                continue;
            }

            foreach ($rentals as $rental) {
                $rows[] = [
                    '__contract_no' => $contractNo,
                    '__source_type' => $source['type'],
                    '__job_advice_id' => $jobAdviceId,
                    '__rental' => $rental,
                ];
            }
        }

        return $this->runRows('job_advice_rooms', 'MKTContractJobOut_room', $rows, function (array $row) {
            $contractNo = $this->normalizeDocumentNumber($row['__contract_no'] ?? null);
            $sourceType = $row['__source_type'] ?? null;
            $rental = $row['__rental'] ?? null;
            // Preserve the source key shape used by the original contract-only importer.
            // A Job Advice resolves to only one source type, so the type is not needed for uniqueness.
            $sourceKey = $this->makeKey([$contractNo, $rental->id ?? null]);

            if (!empty($row['__skip_reason'])) {
                return $this->skippedRow($row['__skip_reason'], $sourceKey);
            }

            $jobAdviceId = (int) ($row['__job_advice_id'] ?? 0);
            if (!$jobAdviceId || !$rental || !in_array($sourceType, ['contract', 'quotation'], true)) {
                return $this->failedRow('Job Advice or source rental missing for room import.', $sourceKey);
            }

            if ($sourceType === 'contract') {
                $contractRoom = $this->findContractRoomForRental($rental);
                $match = [
                    'job_advice_id' => $jobAdviceId,
                    'contract_rental_id' => (int) $rental->id,
                ];
                $payload = $this->buildCatalystJobAdviceRoomPayload($rental, $contractRoom);
            } else {
                $quotationRoom = $this->findQuotationRoomForRental($rental);
                $match = [
                    'job_advice_id' => $jobAdviceId,
                    'quotation_rental_id' => (int) $rental->id,
                ];
                $payload = $this->buildCatalystQuotationJobAdviceRoomPayload($rental, $quotationRoom);
            }

            return $this->syncRecord('job_advice_rooms', 'MKTContractJobOut_room', $sourceKey, 'job_advice_rooms', $match, $payload, [
                'contract_no' => $contractNo,
                'source_type' => $sourceType,
                'source_rental_id' => (int) $rental->id,
            ]);
        });
    }

    protected function catalystJobAdviceDocumentCandidates(string $documentNumber): array
    {
        $original = $this->normalizeDocumentNumber($documentNumber);
        if (!$original) {
            return [];
        }

        $candidates = [$original];
        $withoutTrailingDots = rtrim($original, ". \t\n\r\0\x0B");
        if ($withoutTrailingDots !== '') {
            $candidates[] = $withoutTrailingDots;
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            $withoutRevision = preg_replace('/\s*-\d+$/', '', $candidate);
            if ($withoutRevision !== null && $withoutRevision !== '') {
                $candidates[] = rtrim($withoutRevision);
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    protected function resolveCatalystJobAdviceSource(string $documentNumber): ?array
    {
        $candidates = $this->catalystJobAdviceDocumentCandidates($documentNumber);

        foreach ($candidates as $candidate) {
            $targetId = $this->findMappedTargetId('MKTContractHd', $this->makeKey($candidate), 'contracts');
            if ($targetId) {
                return [
                    'type' => 'contract',
                    'target_table' => 'contracts',
                    'target_id' => $targetId,
                    'document_number' => $candidate,
                ];
            }
        }

        foreach ($candidates as $candidate) {
            $targetId = $this->findMappedTargetId('MKTQuotationHd', $this->makeKey($candidate), 'quotations');
            if ($targetId) {
                return [
                    'type' => 'quotation',
                    'target_table' => 'quotations',
                    'target_id' => $targetId,
                    'document_number' => $candidate,
                ];
            }
        }

        return null;
    }

    protected function catalystJobAdviceNumber(string $contractNo): string
    {
        return Str::limit('JA-CATALYST-' . $contractNo, 100, '');
    }

    protected function buildCatalystJobAdvicePayload(object $contract, string $contractNo, ?string $resolvedDocumentNumber = null): array
    {
        $customer = $this->cachedTargetRecord('customers', $contract->customer_id ?? null);
        $actorId = $contract->marketing_id ?? $this->actorId();
        $expectedDate = $contract->start_date ?? $contract->contract_date ?? null;

        return [
            'type' => 'install',
            'reference_number' => $contract->contract_number ?? $contractNo,
            'company_name' => $this->cleanString($customer->name ?? null),
            'contract_id' => $contract->id ?? null,
            'quotation_id' => $contract->quotation_id ?? null,
            'customer_id' => $contract->customer_id ?? null,
            'request_by' => $actorId,
            'submitted_by' => $actorId,
            'submitted_at' => now(),
            'expected_date' => $expectedDate,
            'first_service_date' => $contract->first_service_date ?? null,
            'status' => 'approved',
            'date_approval' => now(),
            'approved_by' => $actorId,
            'with_invoicing' => false,
            'with_materials' => true,
            'notes' => $this->buildSourceDescription([
                'ImportedFrom' => 'Catalyst MKTContractJobOut',
                'ContractNo' => $contractNo,
                'ResolvedDocumentNumber' => $resolvedDocumentNumber ?: $contractNo,
                'ResolvedSourceType' => 'contract',
            ]),
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ];
    }

    protected function buildCatalystQuotationJobAdvicePayload(object $quotation, string $sourceDocumentNumber, ?string $resolvedDocumentNumber = null): array
    {
        $customer = $this->cachedTargetRecord('customers', $quotation->customer_id ?? null);
        $actorId = $quotation->marketing_id ?? $this->actorId();

        return [
            'type' => 'install',
            'reference_number' => $quotation->quotation_number ?? ($resolvedDocumentNumber ?: $sourceDocumentNumber),
            'company_name' => $this->cleanString($quotation->company_name ?? null)
                ?: $this->cleanString($customer->name ?? null),
            'contract_id' => null,
            'quotation_id' => $quotation->id ?? null,
            'customer_id' => $quotation->customer_id ?? null,
            'request_by' => $actorId,
            'submitted_by' => $actorId,
            'submitted_at' => now(),
            'expected_date' => $quotation->quotation_date ?? null,
            'first_service_date' => null,
            'status' => 'approved',
            'date_approval' => now(),
            'approved_by' => $actorId,
            'with_invoicing' => false,
            'with_materials' => true,
            'notes' => $this->buildSourceDescription([
                'ImportedFrom' => 'Catalyst MKTContractJobOut',
                'ContractNo' => $sourceDocumentNumber,
                'ResolvedDocumentNumber' => $resolvedDocumentNumber ?: $sourceDocumentNumber,
                'ResolvedSourceType' => 'quotation',
            ]),
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ];
    }

    protected function buildCatalystJobAdviceRoomPayload(object $contractRental, ?object $contractRoom): array
    {
        $masterRental = $this->cachedTargetRecord('master_rentals', $contractRental->master_rental_id ?? null);
        $masterRoom = $contractRoom?->room_id ? $this->cachedTargetRecord('master_rooms', (int) $contractRoom->room_id) : null;
        $quantity = (int) max(1, ceil((float) ($contractRental->quantity ?? 0)));
        $qtyFree = (int) max(0, ceil((float) ($contractRental->qty_free ?? 0)));

        return [
            'contract_room_id' => $contractRoom->id ?? null,
            'rental_product_id' => $contractRental->master_rental_id ?? null,
            'room_name' => $this->cleanString($masterRoom->room_name ?? null) ?: 'General',
            'rental_name' => $this->cleanString($contractRental->rental_alias ?? null)
                ?: $this->cleanString($masterRental->rental_name ?? null)
                ?: 'Rental',
            'quantity' => $quantity,
            'qty_free' => $qtyFree,
            'rental_specification_ml' => null,
            'rental_has_installation' => true,
            'rental_has_service' => true,
            'status' => 'pending',
            'is_trial' => false,
            'unit_already_installed' => false,
            'notes' => $this->buildSourceDescription([
                'ImportedFrom' => 'Catalyst MKTContractJobOut',
                'ContractRentalId' => $contractRental->id ?? null,
            ]),
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ];
    }

    protected function buildCatalystQuotationJobAdviceRoomPayload(object $quotationRental, ?object $quotationRoom): array
    {
        $masterRental = $this->cachedTargetRecord('master_rentals', $quotationRental->master_rental_id ?? null);
        $masterRoom = $quotationRoom?->room_id ? $this->cachedTargetRecord('master_rooms', (int) $quotationRoom->room_id) : null;
        $quantity = (int) max(1, ceil((float) ($quotationRental->quantity ?? 0)));
        $qtyFree = (int) max(0, ceil((float) ($quotationRental->qty_free ?? 0)));

        return [
            'contract_room_id' => null,
            'quotation_room_id' => $quotationRoom->id ?? null,
            'contract_rental_id' => null,
            'quotation_rental_id' => $quotationRental->id ?? null,
            'rental_product_id' => $quotationRental->master_rental_id ?? null,
            'room_name' => $this->cleanString($quotationRoom->room_name ?? null)
                ?: $this->cleanString($masterRoom->room_name ?? null)
                ?: 'General',
            'rental_name' => $this->cleanString($quotationRental->aroma_name ?? null)
                ?: $this->cleanString($masterRental->rental_name ?? null)
                ?: 'Rental',
            'quantity' => $quantity,
            'qty_free' => $qtyFree,
            'rental_specification_ml' => null,
            'rental_has_installation' => true,
            'rental_has_service' => true,
            'status' => 'pending',
            'is_trial' => false,
            'unit_already_installed' => false,
            'notes' => $this->buildSourceDescription([
                'ImportedFrom' => 'Catalyst MKTContractJobOut',
                'QuotationRentalId' => $quotationRental->id ?? null,
            ]),
            'created_by' => $this->actorId(),
            'updated_by' => $this->actorId(),
        ];
    }

    protected function findContractRoomForRental(object $contractRental): ?object
    {
        $query = DB::table('contract_rooms')
            ->where('contract_id', $contractRental->contract_id);

        if (!empty($contractRental->room_id)) {
            $query->where('room_id', $contractRental->room_id);
        }

        $room = $query->orderBy('id')->first();
        if ($room) {
            return $room;
        }

        return DB::table('contract_rooms')
            ->where('contract_id', $contractRental->contract_id)
            ->orderBy('id')
            ->first();
    }

    protected function findQuotationRoomForRental(object $quotationRental): ?object
    {
        if (!empty($quotationRental->quotation_room_id)) {
            $room = DB::table('quotation_rooms')
                ->where('id', $quotationRental->quotation_room_id)
                ->where('quotation_id', $quotationRental->quotation_id)
                ->first();
            if ($room) {
                return $room;
            }
        }

        return DB::table('quotation_rooms')
            ->where('quotation_id', $quotationRental->quotation_id)
            ->orderBy('id')
            ->first();
    }
}
