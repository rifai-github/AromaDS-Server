<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Http\Traits\ColumnFilterTrait;
use App\Models\Contract;
use App\Models\Finance\BillingGroup;
use App\Models\Customer;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceActivity;
use App\Models\Finance\InvoiceFile;
use App\Models\Finance\InvoiceRentalDetail;
use App\Models\FinanceTaxCode;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\Accurate\AccurateInvoiceSyncService;
use App\Services\DocumentNumberService;
use App\Services\Finance\InvoiceGenerationService;
use App\Services\Finance\InvoiceTaxResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InvoiceController extends Controller
{
    use AccessControlFilterTrait, ColumnFilterTrait;

    /**
     * Each invoice in a bulk print costs a DomPDF render plus a Node.js merge,
     * so the batch is capped to keep the request inside the PHP timeout.
     */
    public const BULK_PRINT_LIMIT = 25;

    public function index(Request $request)
    {
        $query = Invoice::with(['contract.billingGroup', 'contract.quotation.survey', 'billingGroup', 'customer:id,name,address,city', 'creator:id,name', 'updater:id,name', 'jobSchedules:id,job_number,contract_number', 'accurateSync']);

        // Apply access control filter (hierarchical data)
        // Default: Jika tidak set hirarki, hanya bisa lihat data sendiri
        // Filter by created_by and also by contract.created_by
        // Training 9 Des 2026 (Admin Cabang Planet Mars hanya lihat 1 dari 3 invoice): Hirarki Data
        // tipe Branch dulu diabaikan di sini. Kini sama dengan Invoice Follow Up / Kontrak.
        $user = Auth::user();
        $this->applyContractRelatedAccessControlFilter($query, $user, 'contract', 'created_by', true);

        // Apply filters (skip if using column-specific filters)
        if ($request->filled('search') && ! $request->has('filter')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', '%'.$search.'%')
                    ->orWhere('contract_number', 'like', '%'.$search.'%')
                  // Add job number search from invoiceRentalDetails
                    ->orWhereHas('invoiceRentalDetails', function ($subQ) use ($search) {
                        $subQ->where('job_no', 'LIKE', "%{$search}%");
                    });
            });
        }

        // Apply per-column filters
        try {
            // Capture flat structure filters
            $customFilters = [];
            if ($request->has('invoice_number')) {
                $customFilters['invoice_number'] = $request->invoice_number;
            }
            if ($request->has('contract_number')) {
                $customFilters['contract_number'] = $request->contract_number;
            }
            if ($request->has('invoice_date')) {
                $customFilters['invoice_date'] = $request->invoice_date;
            }
            if ($request->has('due_date')) {
                $customFilters['due_date'] = $request->due_date;
            }
            if ($request->has('subtotal')) {
                $customFilters['subtotal'] = $request->subtotal;
            }
            if ($request->has('tax_amount')) {
                $customFilters['tax_amount'] = $request->tax_amount;
            }
            if ($request->has('grand_total')) {
                $customFilters['grand_total'] = $request->grand_total;
            }
            if ($request->has('total_paid')) {
                $customFilters['total_paid'] = $request->total_paid;
            }
            if ($request->has('outstanding')) {
                $customFilters['outstanding'] = $request->outstanding;
            }
            if ($request->has('invoice_status')) {
                $customFilters['invoice_status'] = $request->invoice_status;
            }
            if ($request->has('payment_method')) {
                $customFilters['payment_method'] = $request->payment_method;
            }
            if ($request->has('created_at')) {
                $customFilters['created_at'] = $request->created_at;
            }

            // Skip AutoFilter for manually handled columns to avoid conflicts
            if (! empty($customFilters)) {
                $request->merge([
                    '_skip_auto_filter' => array_merge(
                        $request->input('_skip_auto_filter', []),
                        array_fill_keys(array_keys($customFilters), true)
                    ),
                ]);
            }

            $this->applyColumnFilters($query, 'invoicesTable', [
                // 0 => checkbox
                1 => ['column' => 'invoice_number'],
                'invoice_number' => ['column' => 'invoice_number'],

                3 => ['column' => 'contract_number'],
                'contract_number' => ['column' => 'contract_number'],

                4 => ['relation' => 'customer', 'column' => 'name'],
                'customer.name' => ['relation' => 'customer', 'column' => 'name'],

                5 => ['column' => 'invoice_date', 'type' => 'date'],
                'invoice_date' => ['column' => 'invoice_date', 'type' => 'date'],

                6 => ['column' => 'due_date', 'type' => 'date'],
                'due_date' => ['column' => 'due_date', 'type' => 'date'],

                7 => ['column' => 'subtotal'],
                'subtotal' => ['column' => 'subtotal'],

                8 => ['column' => 'tax_amount'],
                'tax_amount' => ['column' => 'tax_amount'],

                9 => ['column' => 'total_amount'],
                'grand_total' => ['column' => 'total_amount'],

                10 => ['column' => 'total_paid'],
                'total_paid' => ['column' => 'total_paid'],

                11 => ['column' => 'outstanding'],
                'outstanding' => ['column' => 'outstanding'],

                // Filter Status = dropdown, cocok persis (LIKE 'approved' ikut menangkap tax_approved).
                // AR 16 Des 2026: "Tax Exported" bukan invoice_status, tapi penanda is_tax_exported.
                12 => ['column' => 'invoice_status', 'callback' => fn ($q, $term) => $term === 'tax_exported' ? $q->where('is_tax_exported', true) : $q->where('invoice_status', $term)],
                'invoice_status' => ['column' => 'invoice_status', 'callback' => fn ($q, $term) => $term === 'tax_exported' ? $q->where('is_tax_exported', true) : $q->where('invoice_status', $term)],

                13 => ['column' => 'payment_method'],
                'payment_method' => ['column' => 'payment_method'],

                14 => ['relation' => 'creator', 'column' => 'name'],
                'creator.name' => ['relation' => 'creator', 'column' => 'name'],

                15 => ['column' => 'created_at', 'type' => 'date'],
                'created_at' => ['column' => 'created_at', 'type' => 'date'],
            ], $customFilters);
        } catch (\Exception $e) {
            \Log::error('Error applying column filters in InvoiceController', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        if ($request->filled('status') && ! $request->has('filter')) {
            $query->where('invoice_status', $request->status);
        }

        if ($request->filled('contract') && ! $request->has('filter')) {
            $query->where('contract_number', $request->contract);
        }

        if ($request->filled('date_from') && ! $request->has('filter')) {
            $query->where('invoice_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to') && ! $request->has('filter')) {
            $query->where('invoice_date', '<=', $request->date_to);
        }

        $this->applyPrintStatusFilter($query, $request);

        if ($request->filled('payment_method') && ! $request->has('filter')) {
            $query->where('payment_method', $request->payment_method);
        }

        $invoices = $query->orderBy('created_at', 'desc')->paginateStd(25);

        // Get filter options - optimized queries
        $invoiceRegenerationContracts = collect();
        $customers = Customer::select('id', 'name')->where('is_active', true)->get();
        $taxSettings = TaxSetting::active()->orderBy('name')->get();
        $defaultVatSetting = TaxSetting::getDefaultPpnSetting();
        $financeTaxCodeRules = FinanceTaxCode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->mapWithKeys(function (FinanceTaxCode $taxCode) {
                return [
                    $taxCode->code => [
                        'code' => $taxCode->code,
                        'description' => $taxCode->description,
                        'ppn_status' => $taxCode->ppn_status,
                        'invoice_status' => $taxCode->invoice_status,
                        'faktur_pajak_status' => $taxCode->faktur_pajak_status,
                        'customer_status' => $taxCode->customer_status,
                        'applies_ppn_to_invoice' => $taxCode->appliesPpnToInvoice(),
                        'is_collected_by_seller' => $taxCode->isCollectedBySeller(),
                        'is_collected_by_customer' => $taxCode->isCollectedByCustomer(),
                        'has_zero_tax_print' => $taxCode->hasZeroTaxPrint(),
                        'print_mode' => $taxCode->printModeLabel(),
                    ],
                ];
            });
        $statuses = ['draft', 'sent', 'paid', 'overdue', 'cancelled'];
        $paymentMethods = ['virtual_account', 'bank_transfer', 'cash'];

        // Habitat 9 Des 2026 16.43: tanda invoice yang sedang ada di Tax File Export aktif.
        $taxExportLocks = \App\Models\TaxFileExport::activeExportsByInvoice();

        return view('finance.invoices.index', compact('taxExportLocks', 'invoices', 'invoiceRegenerationContracts', 'customers', 'taxSettings', 'defaultVatSetting', 'financeTaxCodeRules', 'statuses', 'paymentMethods'));
    }

    private function applyPrintStatusFilter($query, Request $request): void
    {
        if ($request->input('print_status') === 'sudah') {
            $query->where('is_printed', true);
        } elseif ($request->input('print_status') === 'belum') {
            $query->where('is_printed', false);
        }
    }

    public function create()
    {
        $contracts = Contract::select('contract_number', 'customer_id')->with('customer:id,name')->get();
        $customers = Customer::select('id', 'name')->where('is_active', true)->get();
        $taxSettings = TaxSetting::active()->orderBy('name')->get();
        $defaultVatSetting = TaxSetting::getDefaultPpnSetting();
        $financeTaxCodeRules = FinanceTaxCode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get();
        $statuses = ['draft', 'sent', 'paid', 'overdue', 'cancelled'];
        $paymentMethods = ['virtual_account', 'bank_transfer', 'cash'];

        return view('finance.invoices.create', compact('contracts', 'customers', 'taxSettings', 'defaultVatSetting', 'financeTaxCodeRules', 'statuses', 'paymentMethods'));
    }

    private function getInvoiceRegenerationContracts()
    {
        $invoiceService = app(InvoiceGenerationService::class);
        $sinceDate = now()->subMonths(12);

        // contractIdsWithRecentCompletedJobs() (one indexed query, ~0.3s on staging vs.
        // the ~5,000 active contracts it replaces) is the only filter here. It was
        // originally followed by a precise per-contract hasRecentCompletedPeriod() check
        // (correct period-boundary + rental-trigger-type matching), but that alone still
        // took ~3s+ PER CONTRACT (getCandidateInvoiceJobsQuery()'s heavily-eager-loaded
        // query, run up to ~12x for contracts with no qualifying period) — confirmed via
        // direct timing on staging, still didn't finish for 37 candidate contracts after
        // several minutes. "Has a billable-completed job in the window" is a good enough
        // signal for this manual admin picker: the exact per-period trigger/duplicate
        // check still runs correctly when the operator actually proceeds with generation
        // (checkExistingInvoice), so an occasional over-inclusive candidate here just
        // no-ops there instead of corrupting anything.
        return Contract::with(['customer:id,name', 'quotation:id,payment_method,billing_methods,existing_contract_id'])
            ->whereIn('id', $invoiceService->contractIdsWithRecentCompletedJobs($sinceDate))
            ->where(function ($query) {
                $query->where('contract_status', 'active')
                    ->orWhere('status', 'active');
            })
            ->whereDoesntHave('renewedByContract')
            ->whereDoesntHave('renewals', function ($query) {
                $query->where('status', \App\Models\ContractRenewal::STATUS_COMPLETED)
                    ->whereNotNull('new_contract_id');
            })
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Billing Group customer untuk form invoice manual, termasuk yang sudah nonaktif (kontrak
     * diterminasi tetap bisa ditagih penaltinya).
     */
    public function customerBillingGroups(Request $request)
    {
        $customerId = (int) $request->query('customer_id');

        $groups = BillingGroup::with('contract:id,contract_number,contract_status,status')
            ->where('customer_id', $customerId)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get()
            ->map(fn (BillingGroup $group) => [
                'id' => $group->id,
                'name' => $group->billing_group_name,
                'transaction_number' => $group->transaction_number,
                'contract_number' => $group->contract?->contract_number,
                'contract_status' => $group->contract?->contract_status ?: $group->contract?->status,
                'is_active' => (bool) $group->is_active,
            ])
            ->values();

        return response()->json(['success' => true, 'data' => $groups]);
    }

    public function getRegenerationContracts()
    {
        try {
            $contracts = $this->getInvoiceRegenerationContracts()
                ->map(function (Contract $contract) {
                    return [
                        'id' => $contract->id,
                        'contract_number' => $contract->contract_number,
                        'customer_name' => $contract->customer?->name ?? '-',
                        'payment_method' => $contract->quotation?->payment_method ?? $contract->quotation?->billing_methods ?? '-',
                    ];
                })
                ->values();
        } catch (\Throwable $e) {
            \Log::error('getRegenerationContracts failed: '.$e->getMessage(), ['exception' => $e]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat daftar contract: '.$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'status' => 'success',
            'data' => $contracts,
        ]);
    }

    public function regenerateMissing(Request $request)
    {
        $validated = $request->validate([
            'select_all' => 'nullable|boolean',
            'contract_ids' => 'nullable|array',
            'contract_ids.*' => 'integer|exists:contracts,id',
        ]);

        $selectAll = (bool) ($validated['select_all'] ?? false);
        $allowedContracts = $this->getInvoiceRegenerationContracts();
        $contractIds = $selectAll
            ? $allowedContracts->pluck('id')
            : collect($validated['contract_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();

        if ($contractIds->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih minimal satu contract atau gunakan Select All Contract.',
            ], 422);
        }

        $allowedIds = $allowedContracts->pluck('id')->flip();
        $contracts = $allowedContracts
            ->whereIn('id', $contractIds)
            ->values();

        $blockedIds = $contractIds->reject(fn ($id) => $allowedIds->has($id))->values();
        $invoiceService = app(InvoiceGenerationService::class);
        $summary = [
            'contracts_checked' => $contracts->count(),
            'generated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'blocked' => $blockedIds->count(),
            'existing' => 0,
        ];
        $details = [];

        foreach ($contracts as $contract) {
            try {
                // Kontrak DP: sama dengan jadwal harian, invoice DP dulu lalu CI bulanan.
                if ($contract->usesDownPayment()) {
                    $lastInvoiceId = (int) Invoice::where('contract_id', $contract->id)->max('id');
                    $invoiceService->attemptAutoInvoiceForContract($contract->id);
                    $created = Invoice::where('contract_id', $contract->id)->where('id', '>', $lastInvoiceId)->orderBy('id')->get();
                    foreach ($created as $newInvoice) {
                        $summary['generated']++;
                        $details[] = [
                            'contract_number' => $contract->contract_number,
                            'period' => $newInvoice->period_invoice,
                            'status' => 'generated',
                            'message' => $newInvoice->invoice_number,
                        ];
                    }
                    if ($created->isEmpty()) {
                        $summary['skipped']++;
                        $details[] = [
                            'contract_number' => $contract->contract_number,
                            'status' => 'skipped',
                            'message' => 'Tidak ada invoice DP atau CI baru yang perlu dibuat.',
                        ];
                    }

                    continue;
                }

                $periods = $invoiceService->getRentalPeriodsForContract($contract->id);

                if (empty($periods)) {
                    $summary['skipped']++;
                    $details[] = [
                        'contract_number' => $contract->contract_number,
                        'status' => 'skipped',
                        'message' => 'Tidak ada periode invoice yang bisa dicek.',
                    ];

                    continue;
                }

                foreach ($periods as $period) {
                    $periodName = $period['rental_period'] ?? '-';

                    if (($period['status'] ?? null) !== 'completed') {
                        $summary['skipped']++;
                        $details[] = [
                            'contract_number' => $contract->contract_number,
                            'period' => $periodName,
                            'status' => 'skipped',
                            'message' => 'Syarat invoice belum terpenuhi.',
                        ];

                        continue;
                    }

                    $result = $invoiceService->autoGenerateInvoiceForRentalPeriod(
                        $contract->id,
                        $periodName,
                        Carbon::parse($period['period_start']),
                        Carbon::parse($period['period_end'])
                    );

                    if (! empty($result['success'])) {
                        $summary['generated']++;
                        $details[] = [
                            'contract_number' => $contract->contract_number,
                            'period' => $periodName,
                            'status' => 'generated',
                            'message' => $result['invoice']->invoice_number ?? 'Invoice berhasil dibuat.',
                        ];

                        continue;
                    }

                    $existingInvoice = $this->resolveExistingInvoiceFromRegeneration($result['existing_invoice'] ?? null);
                    if ($existingInvoice) {
                        $summary['existing']++;
                    }

                    $detail = [
                        'contract_number' => $contract->contract_number,
                        'period' => $periodName,
                        'status' => 'skipped',
                        'message' => $existingInvoice
                            ? $this->formatExistingInvoiceRegenerationMessage($existingInvoice)
                            : ($result['message'] ?? 'Invoice tidak dibuat.'),
                    ];

                    if ($existingInvoice) {
                        $detail['existing_invoice'] = $this->buildExistingInvoiceRegenerationPayload($existingInvoice);
                    }

                    $summary['skipped']++;
                    $details[] = $detail;
                }
            } catch (\Throwable $e) {
                $summary['failed']++;
                $details[] = [
                    'contract_number' => $contract->contract_number,
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                ];
            }
        }

        foreach ($blockedIds as $blockedId) {
            $details[] = [
                'contract_id' => $blockedId,
                'status' => 'blocked',
                'message' => 'Contract tidak eligible: bukan active/current atau sudah punya renewal successor.',
            ];
        }

        return response()->json([
            'success' => true,
            'message' => "Scan selesai. Generated: {$summary['generated']}, skipped: {$summary['skipped']}, failed: {$summary['failed']}.",
            'summary' => $summary,
            'details' => $details,
        ]);
    }

    private function resolveExistingInvoiceFromRegeneration(mixed $existingInvoice): ?Invoice
    {
        if ($existingInvoice instanceof Invoice) {
            return $existingInvoice;
        }

        if ($existingInvoice instanceof EloquentModel && $existingInvoice->getTable() === 'invoices') {
            return Invoice::find($existingInvoice->getKey());
        }

        if (is_array($existingInvoice) && isset($existingInvoice['id'])) {
            return Invoice::find($existingInvoice['id']);
        }

        return null;
    }

    private function formatExistingInvoiceRegenerationMessage(Invoice $invoice): string
    {
        $invoiceDate = $invoice->invoice_date
            ? $invoice->invoice_date->format('d M Y')
            : '-';
        $printStatus = $invoice->is_printed ? 'Sudah print' : 'Belum print';

        return "Invoice sudah ada: {$invoice->invoice_number} ({$invoiceDate}, {$printStatus}). Jika tidak muncul di list, cek filter tanggal dan Status Print.";
    }

    private function buildExistingInvoiceRegenerationPayload(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'is_printed' => (bool) $invoice->is_printed,
            'print_status_label' => $invoice->is_printed ? 'Sudah print' : 'Belum print',
            'url' => route('finance.invoices.show', $invoice),
        ];
    }

    public function store(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'contract_number' => 'nullable|exists:contracts,contract_number',
            'invoice_number' => 'nullable|string|max:50',
            'po_number' => 'nullable|string|max:50',
            'customer_id' => 'required|exists:customers,id',
            'billing_address' => 'nullable|string',
            'period_invoice' => 'nullable|string',
            'invoice_status' => 'required|in:draft,sent,paid,overdue,cancelled',
            'invoice_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:invoice_date',
            'tax_obligation' => 'boolean',
            'tax_setting_id' => 'nullable|exists:tax_settings,id',
            'tax_code' => 'nullable|string',
            'tax_number' => 'nullable|string',
            'npwp_number' => 'nullable|string',
            'tax_address' => 'nullable|string',
            'province_name' => 'nullable|string',
            'city_name' => 'nullable|string',
            'district_name' => 'nullable|string',
            'village_name' => 'nullable|string',
            'postal_code' => 'nullable|string',
            'subtotal' => 'required|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'subtotal_after_discount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'grand_total' => 'nullable|numeric|min:0',
            'total_paid' => 'nullable|numeric|min:0',
            'outstanding' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'additional_notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            'virtual_account_number' => 'nullable|string',
            'billing_group_id' => 'nullable|integer|exists:billing_groups,id',
            'reference_number' => 'nullable|string|max:100',
            'ppn_exempt' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $customer = Customer::findOrFail($request->customer_id);
            $billingGroup = $request->filled('billing_group_id')
                ? BillingGroup::with('contract:id,contract_number')->find($request->billing_group_id)
                : null;
            if ($billingGroup && (int) $billingGroup->customer_id !== (int) $customer->id) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Billing Group yang dipilih bukan milik customer ini.',
                ], 422);
            }

            $ppnExempt = $request->boolean('ppn_exempt');
            $taxPayload = $this->buildInvoiceTaxPayload(
                $customer,
                (float) $request->subtotal,
                (float) ($request->discount_amount ?? 0),
                $request->tax_code,
                $request->invoice_date,
                $ppnExempt
            );

            // Invoice manual untuk Billing Group (mis. penalti kontrak yang diterminasi) ikut
            // memakai kontrak Billing Group itu bila kontrak tidak diisi.
            $contractNumber = $request->contract_number ?: $billingGroup?->contract?->contract_number;
            $contract = $contractNumber
                ? Contract::where('contract_number', $contractNumber)->first()
                : null;

            // Always use DocumentNumberService for branch-aware invoice numbers.
            $invoiceNumber = $request->invoice_number ?: $this->generateStandardInvoiceNumber($contract, $billingGroup);

            $invoice = Invoice::create([
                'contract_number' => $contractNumber,
                'contract_id' => $contract?->id,
                'billing_group_id' => $billingGroup?->id,
                'reference_number' => $request->reference_number,
                'ppn_exempt' => $ppnExempt,
                'invoice_number' => $invoiceNumber,
                'po_number' => $request->po_number,
                'customer_id' => $request->customer_id,
                'billing_address' => $request->billing_address ?: $billingGroup?->billingAddressText(),
                'period_invoice' => $request->period_invoice,
                'invoice_status' => $request->invoice_status,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'tax_obligation' => $taxPayload['applies_ppn'],
                'tax_setting_id' => $taxPayload['tax_setting_id'],
                'tax_code' => $taxPayload['tax_code'],
                'tax_number' => $taxPayload['tax_number'],
                'npwp_number' => $taxPayload['npwp_number'],
                'tax_address' => $taxPayload['tax_address'],
                'province_name' => $request->province_name,
                'city_name' => $request->city_name,
                'district_name' => $request->district_name,
                'village_name' => $request->village_name,
                'postal_code' => $request->postal_code,
                'subtotal' => $request->subtotal,
                'discount_amount' => $request->discount_amount ?? 0,
                'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
                'tax_amount' => $taxPayload['tax_amount'],
                'grand_total' => $taxPayload['grand_total'],
                'total_amount' => $taxPayload['grand_total'],
                'total_paid' => $request->total_paid ?? 0,
                'outstanding' => max($taxPayload['grand_total'] - ($request->total_paid ?? 0), 0),
                'internal_notes' => $request->internal_notes,
                'additional_notes' => $request->additional_notes,
                'terms_conditions' => $request->terms_conditions,
                'payment_method' => $request->payment_method ?? 'virtual_account',
                'virtual_account_number' => $request->virtual_account_number,
                'created_by' => Auth::id(),
                // The only path where a person authors the invoice. Everything
                // else defaults to 'auto', so Created By is hidden there.
                'creation_source' => 'manual',
            ]);

            // Create activity log
            InvoiceActivity::create([
                'invoice_id' => $invoice->id,
                'activity_type' => 'created',
                'notes' => 'Invoice created',
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'data' => $invoice,
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error('Invoice Store Error:', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error creating invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    public function show(Invoice $invoice)
    {
        $regenerationContext = $this->resolveInvoiceRegenerationContext($invoice);

        if ($invoice->dp_type) {
            $invoice->load(['dpAllocations.dpInvoice', 'dpAllocations.dpOpening', 'dpUsages.ciInvoice']);
        }

        $invoice->load([
            'invoiceDetails.updater',
            'invoiceRentalDetails.masterRental',
            'invoiceRentalDetails.updater',
            'invoiceRentalDetails.jobSchedule.room',
            'invoiceFiles.creator',
            'invoiceActivities.creator',
            'bankReceipts.creator',
            'contract.billingGroup',
            'customer',
            'updater',
            'invoiceFollowUps' => function ($query) {
                $query->with('creator')
                    ->orderBy('follow_up_date', 'desc')
                    ->orderBy('created_at', 'desc');
            },
        ]);

        // Aggregate Files Logic using helper
        $files = $this->getAllInvoiceAttachments($invoice);

        if (request()->ajax()) {
            return response()->json([
                'success' => true,
                'data' => $invoice,
                'files' => $files, // Return files for AJAX usage too
                'meta' => [
                    'can_regenerate' => $regenerationContext['can_regenerate'],
                    'regenerate_message' => $regenerationContext['message'] ?? null,
                ],
            ]);
        }

        // Calculate potential dates for dropdown options
        $dateOptions = [];
        if ($invoice->invoice_status === 'draft' && $invoice->contract) {
            $contract = $invoice->contract;

            // 1. First Service
            $firstServiceDate = $contract->calculateInvoiceDate('first_service');
            if ($firstServiceDate) {
                $dateOptions['first_service'] = [
                    'label' => 'First Service (periode mulai tgl '.$firstServiceDate->day.')',
                    'value' => 'first_service',
                    'date' => $firstServiceDate->format('Y-m-d'),
                ];
            }

            // 2. Contract Date
            $contractDate = $contract->calculateInvoiceDate('contract_date');
            if ($contractDate) {
                $dateOptions['contract_date'] = [
                    'label' => 'Contract Date (periode mulai tgl '.$contractDate->day.')',
                    'value' => 'contract_date',
                    'date' => $contractDate->format('Y-m-d'),
                ];
            }
        }

        // 3. Monthly Range (catatan #9): periode tampil invoice ini = 1 s.d. akhir bulan Invoice Date.
        // Invoice Date tidak diubah; label di layar ikut Invoice Date yang sedang diisi (JS).
        if ($invoice->invoice_status === 'draft') {
            $baseDate = Carbon::parse($invoice->invoice_date ?? now());
            $dateOptions['monthly'] = [
                'label' => $baseDate->copy()->startOfMonth()->format('d M Y').' - '.$baseDate->copy()->endOfMonth()->format('d M Y').' (Monthly Range)',
                'value' => 'monthly',
                'date' => null,
            ];
        }

        return view('finance.invoices.show', compact('invoice', 'files', 'dateOptions', 'regenerationContext'));
    }

    /**
     * Helper to gather all attachments for an invoice
     */
    private function getAllInvoiceAttachments(Invoice $invoice)
    {
        $allFiles = collect();

        // 1. Invoice Files (Directly attached)
        // Ensure relation is loaded
        if (! $invoice->relationLoaded('invoiceFiles')) {
            $invoice->load('invoiceFiles.creator');
        }

        // Kept aside until the source files are known: see the dedupe at the end.
        $invoiceFileRows = collect();

        foreach ($invoice->invoiceFiles as $f) {
            $invoiceFileRows->push((object) [
                'id' => 'inv-'.$f->id,
                'invoice_number' => $invoice->invoice_number,
                'file_type_label' => $f->file_type_label ?? strtoupper($f->file_type),
                'file_name' => $f->file_name,
                'file_path' => $f->file_path, // Needed for download
                // Use a secure download route instead of direct asset link
                'file_url' => route('finance.invoices.download-attachment', ['type' => 'inv', 'id' => $f->id]),
                'description' => $f->description,
                'updated_at' => $f->updated_at,
                'uploaded_by_name' => $f->creator->name ?? 'System',
                'source_badge' => '<span class="badge bg-primary">Invoice</span>',
                'is_downloadable' => true,
            ]);
        }

        // 2. Contract Files (Verified only)
        if ($invoice->contract) {
            $contractFiles = \App\Models\ContractFile::where('contract_id', $invoice->contract->id)
                ->where('verification_status', 'verified')
                ->where('is_invoice_attachment', true)
                ->with('uploader')
                ->get();

            foreach ($contractFiles as $f) {
                $allFiles->push((object) [
                    'id' => 'cont-'.$f->id,
                    'invoice_number' => $invoice->invoice_number,
                    'file_type_label' => 'CONTRACT - '.strtoupper($f->file_type),
                    'file_name' => $f->file_name,
                    'file_path' => $f->file_path, // Needed for download
                    'file_url' => route('finance.invoices.download-attachment', ['type' => 'cont', 'id' => $f->id]),
                    'description' => $f->description ?? $f->verification_notes,
                    'updated_at' => $f->verified_at ?? $f->uploaded_at,
                    'uploaded_by_name' => $f->uploader->name ?? 'System',
                    'source_badge' => '<span class="badge bg-info">Contract</span>',
                    'is_downloadable' => true,
                ]);
            }

        }

        // 3. BA Files & System CSR
        //
        // Take the jobs straight from the invoice's own rental lines: `job_no` records
        // exactly which job each line bills. Matching on the period number instead is
        // wrong — invoice periods and service periods were decoupled when billing moved
        // to a per-month cycle, so e.g. invoice "Period 11" bills job period 6.
        if (! $invoice->relationLoaded('invoiceRentalDetails')) {
            $invoice->load('invoiceRentalDetails');
        }

        $billedJobNumbers = $invoice->invoiceRentalDetails
            ->pluck('job_no')
            ->filter()
            ->unique()
            ->values();

        // Neither source is complete on its own: `job_no` points at whichever job
        // produced the rental line — the service job on a service invoice, but the
        // install job on an install-period one — while the period lookup misses any
        // invoice whose billing cycle has drifted from the service cycle. Take both
        // so nothing is dropped.
        $query = \App\Models\JobSchedule::query()->where(function ($q) use ($invoice, $billedJobNumbers) {
            $matched = false;

            if ($billedJobNumbers->isNotEmpty()) {
                $q->whereIn('job_number', $billedJobNumbers);
                $matched = true;
            }

            // Invoice CI: job yang ditagih selalu ada di baris rentalnya.
            if ($invoice->contract && ! $invoice->isDpServiceInvoice()) {
                $q->orWhere(function ($sub) use ($invoice) {
                    $sub->where('contract_number', $invoice->contract->contract_number);

                    if ($invoice->period_invoice && preg_match('/Period (\d+)/i', $invoice->period_invoice, $m)) {
                        $sub->where('period', $m[1]);
                    }
                });
                $matched = true;
            }

            if (! $matched) {
                $q->whereRaw('1 = 0');
            }
        });

        if ($billedJobNumbers->isNotEmpty() || $invoice->contract) {
            $jobSchedules = $query->with(['baFiles' => function ($q) {
                $q->where('verification_status', 'verified')->with('uploader');
            }, 'room', 'assignedTechnician', 'jobAssignSchedules.team'])->get();

            $groupedByJob = $jobSchedules->groupBy('job_number');

            foreach ($groupedByJob as $jobNumber => $schedules) {
                $mainJob = $schedules->first();
                $isCsr = in_array($mainJob->type, ['service_first', 'service']);

                // Collect all technicians and teams for this job group
                $technicians = collect();
                $teams = collect();
                foreach ($schedules as $sch) {
                    if ($sch->assignedTechnician) {
                        $technicians->push($sch->assignedTechnician->name);
                    }
                    foreach ($sch->jobAssignSchedules as $assign) {
                        if ($assign->team) {
                            $teams->push($assign->team->team_name);
                        }
                    }
                }
                $techDisplay = $technicians->merge($teams)->unique()->filter()->implode(', ');

                // 3a. Add System CSR if Job is CSR and Done
                if ($isCsr && in_array($mainJob->status, ['done_job', 'completed'])) {
                    $allFiles->push((object) [
                        'id' => 'sys-csr-'.$mainJob->id,
                        'invoice_number' => $invoice->invoice_number,
                        'file_type_label' => 'CSR - SYSTEM GENERATED',
                        'file_name' => "Print_{$jobNumber}.pdf",
                        'file_path' => null,
                        'file_url' => route('operational.job-schedules.print-csr', ['ids' => $mainJob->id, 'view_mode' => 'job']),
                        'description' => "System generated report for Job #{$jobNumber}. Teams: ".($techDisplay ?: '-'),
                        'updated_at' => $schedules->max('updated_at'),
                        'uploaded_by_name' => 'System',
                        'source_badge' => '<span class="badge bg-success">System Report</span>',
                        'is_downloadable' => true,
                    ]);
                }

                // 3b. Add uploaded BA Files
                foreach ($schedules as $sch) {
                    foreach ($sch->baFiles as $f) {
                        $allFiles->push((object) [
                            'id' => 'ba-'.$f->id,
                            'invoice_number' => $invoice->invoice_number,
                            'file_type_label' => strtoupper($isCsr ? 'CSR' : 'BA').' - '.strtoupper($f->file_type),
                            'file_name' => $f->file_name,
                            'file_path' => $f->file_path,
                            'file_url' => route('finance.invoices.download-attachment', ['type' => 'ba', 'id' => $f->id]),
                            'description' => "Job #{$jobNumber} (Room: ".($sch->room->room_name ?? 'General Area').'). Technician: '.($f->uploader->name ?? '-'),
                            'updated_at' => $f->updated_at,
                            'uploaded_by_name' => $f->uploader->name ?? 'System',
                            'source_badge' => '<span class="badge '.($isCsr ? 'bg-indigo text-white' : 'bg-warning text-dark').'">Job File</span>',
                            'is_downloadable' => true,
                        ]);
                    }
                }
            }
        }

        // Item 15 (Des 2026): a verified contract file / BA file is also copied into
        // invoice_files (ContractFileInvoiceAttachmentService, InvoiceGenerationService::
        // attachVerifiedContractFiles / attachApprovedBaFiles, JobScheduleController BA
        // hook) with the same path minus "uploads/". Listing both showed the same
        // physical file twice. The copies stay in the table; the list keeps only the
        // original-source row (Contract / Job File). A copy whose source is not listed
        // here (e.g. BA of a job outside this invoice) is still shown.
        $sourcePaths = $allFiles->pluck('file_path')
            ->filter()
            ->map(fn ($path) => $this->normalizeAttachmentPath($path))
            ->unique()
            ->all();

        $invoiceFileRows = $invoiceFileRows
            ->reject(fn ($row) => $row->file_path
                && in_array($this->normalizeAttachmentPath($row->file_path), $sourcePaths, true))
            ->unique(fn ($row) => $row->file_path ? $this->normalizeAttachmentPath($row->file_path) : $row->id);

        return $invoiceFileRows->merge($allFiles)->sortByDesc('updated_at');
    }

    /**
     * Comparable form of a stored attachment path. Copies in invoice_files are
     * written with str_replace('uploads/', '', $sourcePath), so the same rule is
     * applied to both sides.
     */
    private function normalizeAttachmentPath($path): string
    {
        $path = ltrim(str_replace('\\', '/', trim((string) $path)), '/');

        if (str_starts_with($path, 'public/')) {
            $path = substr($path, 7);
        }

        return str_replace('uploads/', '', $path);
    }

    private function getDefaultPrintAttachmentIds($files): array
    {
        $selectedIds = [];

        foreach ($files as $file) {
            $selectedIds[] = (string) ($file->id ?? '');
        }

        return $selectedIds;
    }

    private function csrPrintRelations(): array
    {
        return [
            'jobAdvice.customer',
            'jobAdvice.contract',
            // Catatan klien #6: kolom Rental lampiran CSR = alias (basis ruangan) / nama asli.
            'jobAdvice.quotation',
            'jobScheduleRooms.rentals.jobAdviceRoom.contractRental',
            'jobScheduleRooms.rentals.jobAdviceRoom.quotationDetail',
            'jobScheduleRooms.jobAdviceRoom.contractRental',
            'jobScheduleRooms.jobAdviceRoom.quotationDetail',
            'building.city',
            'building.province',
            'building.district',
            'building.subdistrict',
            'assignedTechnician',
            'jobAssignSchedules.team',
            'jobScheduleRooms.room',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.productCategory',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.productType',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productCategory',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productType',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.productCategory',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.productType',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productCategory',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productType',
        ];
    }

    /**
     * Resolve a robust path for an attachment given its stored DB path
     */
    private function resolveAttachmentPath($dbPath)
    {
        if (! $dbPath) {
            return null;
        }

        // Clean path for easier concatenation
        $basePath = ltrim($dbPath, '/');
        if (strpos($basePath, 'public/') === 0) {
            $basePath = substr($basePath, 7);
        }

        $possiblePaths = [
            storage_path('app/public/'.$basePath),
            storage_path('app/private/public/'.$basePath),
            storage_path('app/'.$basePath),
            storage_path('app/public/'.$dbPath),
            public_path('storage/'.$basePath),
            public_path('storage/'.$dbPath),
            // Contract / BA uploads live in public/uploads/... ("uploads/contracts/x.pdf",
            // "uploads/ba-files/{id}/x.pdf"); their invoice_files copies drop the
            // "uploads/" prefix ("contracts/x.pdf"), so try the path under public/ and
            // under public/uploads/ before the basename-only fallback.
            public_path($basePath),
            public_path('uploads/'.$basePath),
            public_path('uploads/'.basename($dbPath)),
            base_path('storage/app/public/'.$basePath),
        ];

        foreach ($possiblePaths as $p) {
            if (file_exists($p) && is_file($p)) {
                return $p;
            }
        }

        // Final fallback: check the exact DB string as an absolute path
        if (file_exists($dbPath) && is_file($dbPath)) {
            return $dbPath;
        }

        return null;
    }

    /**
     * Serve invoice attachments (Private/Public)
     */
    public function downloadFile(Request $request)
    {
        $type = $request->query('type');
        $id = $request->query('id');

        $fileModel = null;
        if ($type === 'inv') {
            $fileModel = \App\Models\Finance\InvoiceFile::find($id);
        } elseif ($type === 'cont') {
            $fileModel = \App\Models\ContractFile::find($id);
        } elseif ($type === 'ba') {
            $fileModel = \App\Models\JobScheduleBaFile::find($id);
        }

        if (! $fileModel) {
            abort(404, 'File record not found.');
        }

        // Robust Path Resolution (Using Helper)
        $filePath = $this->resolveAttachmentPath($fileModel->file_path);

        if (! $filePath) {
            \Log::error('Download failed - File not found: '.json_encode([
                'type' => $type,
                'id' => $id,
                'db_path' => $fileModel->file_path,
            ]));
            abort(404, 'File not found on server.');
        }

        return response()->download($filePath, $fileModel->file_name);
    }

    public function updateDeliveryInfo(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'kirim' => 'nullable|in:hard_copy,soft_copy,both,manual', // Method
            'dikirim_oleh' => 'nullable|string|max:255', // Sender Name
            'dikirim_pada' => 'nullable|date',
            'diterima_oleh' => 'nullable|string|max:255',
            'pada' => 'nullable|date',
            'catatan_pengiriman' => 'nullable|string',
        ]);

        try {
            $invoice->update([
                'kirim' => $validated['kirim'] ?? null,
                'dikirim_oleh' => $validated['dikirim_oleh'] ?? null,
                'dikirim_pada' => $validated['dikirim_pada'] ?? null,
                'diterima_oleh' => $validated['diterima_oleh'] ?? null,
                'pada' => $validated['pada'] ?? null,
                'catatan_pengiriman' => $validated['catatan_pengiriman'] ?? null,
            ]);

            $deliveryNotes = collect([
                isset($validated['kirim']) ? 'Method: '.$validated['kirim'] : null,
                isset($validated['dikirim_oleh']) ? 'Sent by: '.$validated['dikirim_oleh'] : null,
                isset($validated['dikirim_pada']) ? 'Sent at: '.$validated['dikirim_pada'] : null,
                isset($validated['diterima_oleh']) ? 'Received by: '.$validated['diterima_oleh'] : null,
                isset($validated['pada']) ? 'Received at: '.$validated['pada'] : null,
                isset($validated['catatan_pengiriman']) ? 'Notes: '.$validated['catatan_pengiriman'] : null,
            ])->filter()->implode("\n");

            $invoice->logActivity(
                'updated',
                'Delivery information updated'.($deliveryNotes ? "\n".$deliveryNotes : ''),
                Auth::id()
            );

            return response()->json([
                'success' => true,
                'message' => 'Delivery information updated successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error updating delivery information: '.$e->getMessage(),
            ], 500);
        }
    }

    public function edit(Invoice $invoice)
    {
        $contracts = Contract::select('contract_number', 'customer_id')->with('customer:id,name')->get();
        $customers = Customer::select('id', 'name')->where('is_active', true)->get();
        $taxSettings = TaxSetting::active()->get();
        $statuses = ['draft', 'sent', 'paid', 'overdue', 'cancelled'];
        $paymentMethods = ['virtual_account', 'bank_transfer', 'cash'];

        if (request()->ajax()) {
            $invoice->load(['customer', 'taxSetting']);
            $data = $invoice->toArray();
            if ($invoice->taxSetting) {
                $data['tax_setting'] = $invoice->taxSetting->toArray();
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'customers' => $customers,
                'taxSettings' => $taxSettings,
                'contracts' => $contracts,
                'statuses' => $statuses,
                'paymentMethods' => $paymentMethods,
            ]);
        }

        // For non-AJAX requests, redirect to index page
        return redirect()->route('finance.invoices.index');
    }

    public function update(Request $request, Invoice $invoice)
    {

        $validator = Validator::make($request->all(), [
            'contract_number' => 'nullable|exists:contracts,contract_number',
            'invoice_number' => 'nullable|string|max:50',
            'po_number' => 'nullable|string|max:50',
            'customer_id' => 'required|exists:customers,id',
            'billing_address' => 'nullable|string',
            'period_invoice' => 'nullable|string',
            'invoice_status' => 'required|in:draft,sent,paid,overdue,cancelled',
            'invoice_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:invoice_date',
            'tax_obligation' => 'boolean',
            'tax_setting_id' => 'nullable|exists:tax_settings,id',
            'tax_code' => 'nullable|string',
            'tax_number' => 'nullable|string',
            'npwp_number' => 'nullable|string',
            'tax_address' => 'nullable|string',
            'province_name' => 'nullable|string',
            'city_name' => 'nullable|string',
            'district_name' => 'nullable|string',
            'village_name' => 'nullable|string',
            'postal_code' => 'nullable|string',
            'subtotal' => 'required|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'subtotal_after_discount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'grand_total' => 'nullable|numeric|min:0',
            'total_paid' => 'nullable|numeric|min:0',
            'outstanding' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'additional_notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            'virtual_account_number' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        if (in_array($request->invoice_status, ['sent', 'paid', 'overdue'], true)
            && $request->invoice_status !== $invoice->invoice_status
            && ($reason = $invoice->dpCoveredBlockReason())) {
            return response()->json(['success' => false, 'message' => $reason], 422);
        }

        try {
            DB::beginTransaction();

            $customer = Customer::findOrFail($request->customer_id);
            $ppnExempt = $request->has('ppn_exempt') ? $request->boolean('ppn_exempt') : (bool) $invoice->ppn_exempt;
            $taxPayload = $this->buildInvoiceTaxPayload(
                $customer,
                (float) $request->subtotal,
                (float) ($request->discount_amount ?? 0),
                $request->tax_code,
                $request->invoice_date,
                $ppnExempt
            );

            $becomesPaid = $request->invoice_status === 'paid' && $invoice->invoice_status !== 'paid';
            $totalPaid = $becomesPaid ? max($taxPayload['grand_total'] - (float) $invoice->dp_applied, 0) : ($request->total_paid ?? 0);

            $invoice->update([
                'contract_number' => $request->contract_number,
                'invoice_number' => $request->invoice_number,
                'po_number' => $request->po_number,
                'customer_id' => $request->customer_id,
                'billing_address' => $request->billing_address,
                'period_invoice' => $request->period_invoice,
                'invoice_status' => $request->invoice_status,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'tax_obligation' => $taxPayload['applies_ppn'],
                'tax_setting_id' => $taxPayload['tax_setting_id'],
                'tax_code' => $taxPayload['tax_code'],
                'tax_number' => $taxPayload['tax_number'],
                'npwp_number' => $taxPayload['npwp_number'],
                'tax_address' => $taxPayload['tax_address'],
                'province_name' => $request->province_name,
                'city_name' => $request->city_name,
                'district_name' => $request->district_name,
                'village_name' => $request->village_name,
                'postal_code' => $request->postal_code,
                'subtotal' => $request->subtotal,
                'discount_amount' => $request->discount_amount ?? 0,
                'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
                'tax_amount' => $taxPayload['tax_amount'],
                'grand_total' => $taxPayload['grand_total'],
                'total_amount' => $taxPayload['grand_total'],
                'total_paid' => $totalPaid,
                'outstanding' => max($taxPayload['grand_total'] - $totalPaid, 0),
                'internal_notes' => $request->internal_notes,
                'additional_notes' => $request->additional_notes,
                'terms_conditions' => $request->terms_conditions,
                'payment_method' => $request->payment_method ?? 'virtual_account',
                'virtual_account_number' => $request->virtual_account_number,
                'updated_by' => Auth::id(),
            ]);

            // Create activity log
            InvoiceActivity::create([
                'invoice_id' => $invoice->id,
                'activity_type' => 'updated',
                'notes' => 'Invoice updated',
                'created_by' => Auth::id(),
            ]);

            // Mengubah status ke Paid lewat form edit sama dengan Mark as Paid: komisi otomatis
            // dihitung (dulu hanya endpoint mark-paid yang tak punya tombol di layar).
            if ($becomesPaid) {
                $this->triggerAutoCommissionCalculation($invoice->refresh());
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice updated successfully',
                'data' => $invoice->load(['customer', 'taxSetting']),
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error('Invoice Update Error:', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error updating invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    private function buildInvoiceTaxPayload(Customer $customer, float $subtotal, float $discountAmount = 0, ?string $requestedTaxCode = null, $invoiceDate = null, bool $ppnExempt = false): array
    {
        $resolver = app(InvoiceTaxResolver::class);
        $context = $resolver->resolve($customer, $requestedTaxCode, $invoiceDate);

        // Tim 30 Nov 2026: invoice manual bisa ditandai tanpa PPN (mis. penalti terminasi), dan
        // tanda itu bertahan saat invoice dihitung ulang / pajaknya dimuat ulang.
        if ($ppnExempt) {
            $context['applies_ppn'] = false;
            $context['rate'] = 0.0;
        }

        $customerTax = $context['customer_tax'];
        $financeTaxCode = $context['finance_tax_code'];
        $defaultVatSetting = $context['default_vat_setting'];

        $subtotalAfterDiscount = max(round($subtotal - $discountAmount, 2), 0);
        $taxAmount = $resolver->taxAmount($subtotalAfterDiscount, $context);
        $grandTotal = round($subtotalAfterDiscount + $taxAmount, 2);

        return [
            'tax_setting_id' => $defaultVatSetting?->id,
            'tax_code' => $context['tax_code'],
            'tax_number' => $customerTax?->tax_number ?: $customer->npwp,
            'npwp_number' => $customerTax?->tax_number ?: $customer->npwp,
            'tax_address' => $customerTax?->tax_address ?: ($customer->npwp_address ?: $customer->address),
            'subtotal_after_discount' => $subtotalAfterDiscount,
            'tax_rate' => $context['rate'] * 100,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'applies_ppn' => $context['applies_ppn'],
            'finance_tax_code' => $financeTaxCode,
            'default_vat_setting' => $defaultVatSetting,
        ];
    }

    private function calculateInvoiceSubtotal(Invoice $invoice): float
    {
        $rentalSubtotal = (float) $invoice->invoiceRentalDetails()->sum('total_price');
        $detailSubtotal = (float) $invoice->invoiceDetails()->sum('total_price');

        return round($rentalSubtotal + $detailSubtotal, 2);
    }

    /**
     * The invoice discount is the sum of its per-rental discounts.
     *
     * Invoices raised before the discount moved onto the rental lines carry the
     * old header amount with no rental discounts behind it. Those keep their
     * stored value, so opening or recalculating one never silently drops a
     * discount that was already agreed.
     */
    private function calculateInvoiceDiscount(Invoice $invoice): float
    {
        $rentalDiscount = (float) $invoice->invoiceRentalDetails()->sum('discount_amount');

        if ($rentalDiscount > 0) {
            return round($rentalDiscount, 2);
        }

        return round((float) ($invoice->discount_amount ?? 0), 2);
    }

    /**
     * Explicitly recalculate a draft invoice's financial snapshot.
     *
     * This used to run from show()/edit(), which meant merely opening an
     * invoice rewrote its tax_amount, grand_total and outstanding. It is now
     * an explicit, permission-gated action.
     */
    public function recalculate(Invoice $invoice)
    {
        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat dihitung ulang.',
            ], 403);
        }

        $this->syncDraftInvoiceFinancialSnapshot($invoice);

        return response()->json([
            'status' => 'success',
            'message' => 'Nilai invoice berhasil dihitung ulang.',
            'data' => [
                'subtotal' => $invoice->subtotal,
                'discount_amount' => $invoice->discount_amount,
                'subtotal_after_discount' => $invoice->subtotal_after_discount,
                'tax_amount' => $invoice->tax_amount,
                'grand_total' => $invoice->grand_total,
                'outstanding' => $invoice->outstanding,
                'formatted_subtotal' => number_format((float) $invoice->subtotal, 0, ',', '.'),
                'formatted_tax' => number_format((float) $invoice->tax_amount, 0, ',', '.'),
                'formatted_grand_total' => number_format((float) $invoice->grand_total, 0, ',', '.'),
                'formatted_outstanding' => number_format((float) $invoice->outstanding, 0, ',', '.'),
            ],
        ]);
    }

    /**
     * Habitat 9 Des 2026 16.26: pemungut PPN hanya memungut PPN di atas ambang tertentu.
     * Saat approve, kode 03/030 (BUMN) di bawah Rp10 juta dan 02/020 (Pemerintah) di bawah
     * Rp2 juta - nilai invoice plus PPN - berubah ke 04/040 (PPN dipungut penjual).
     */
    public const COLLECTOR_TAX_CODE_THRESHOLDS = ['03' => 10000000, '02' => 2000000];

    /** Kode pengganti bila nilai invoice + PPN di bawah ambang pemungut; null = kode tetap. */
    public static function collectorThresholdTaxCode(?string $code, float $dpp, float $rate): ?string
    {
        $code = trim((string) $code);
        $base = substr($code, 0, 2);
        $threshold = self::COLLECTOR_TAX_CODE_THRESHOLDS[$base] ?? null;
        if (! $threshold || ! in_array($code, [$base, $base.'0'], true)) {
            return null;
        }

        return round($dpp + $dpp * $rate, 2) < $threshold
            ? (strlen($code) === 3 ? '040' : '04')
            : null;
    }

    private function applyCollectorTaxCodeThreshold(Invoice $invoice): void
    {
        $code = trim((string) $invoice->tax_code);
        if ($invoice->ppn_exempt || ! isset(self::COLLECTOR_TAX_CODE_THRESHOLDS[substr($code, 0, 2)])) {
            return;
        }

        $this->syncDraftInvoiceFinancialSnapshot($invoice);
        $dpp = (float) $invoice->subtotal_after_discount;
        $rate = TaxSetting::getEffectivePpnRate($invoice->invoice_date ?: now());
        $newCode = self::collectorThresholdTaxCode($code, $dpp, $rate);
        if (! $newCode) {
            return;
        }

        $invoice->forceFill(['tax_code' => $newCode])->saveQuietly();
        $this->syncDraftInvoiceFinancialSnapshot($invoice);
        $invoice->logActivity('updated', sprintf(
            'Tax Code %s -> %s otomatis: nilai invoice + PPN %s%s di bawah %s%s.',
            $code,
            $invoice->tax_code,
            currency_symbol(),
            number_format(round($dpp + $dpp * $rate), 0, ',', '.'),
            currency_symbol(),
            number_format(self::COLLECTOR_TAX_CODE_THRESHOLDS[substr($code, 0, 2)], 0, ',', '.')
        ), Auth::id());
    }

    private function syncDraftInvoiceFinancialSnapshot(Invoice $invoice): void
    {
        if ($invoice->invoice_status !== 'draft') {
            return;
        }

        $invoice->loadMissing('customer');

        if (! $invoice->customer) {
            return;
        }

        // Invoice manual (mis. penalti) hanya punya header tanpa baris rental/detail; dulu dihitung
        // ulang jadi 0. Tanpa baris, subtotal & diskon header tetap dipakai, hanya pajaknya dihitung.
        $hasLines = $invoice->invoiceRentalDetails()->exists() || $invoice->invoiceDetails()->exists();
        $subtotal = $hasLines ? $this->calculateInvoiceSubtotal($invoice) : round((float) $invoice->subtotal, 2);
        $discount = $hasLines ? $this->calculateInvoiceDiscount($invoice) : round((float) $invoice->discount_amount, 2);
        $taxPayload = $this->buildInvoiceTaxPayload(
            $invoice->customer,
            $subtotal,
            $discount,
            $invoice->tax_code,
            $invoice->invoice_date,
            (bool) $invoice->ppn_exempt
        );

        $expectedOutstanding = max($taxPayload['grand_total'] - (float) $invoice->total_paid - (float) $invoice->dp_applied, 0);

        $shouldSync = round((float) $invoice->subtotal, 2) !== $subtotal
            || round((float) $invoice->discount_amount, 2) !== $discount
            || round((float) $invoice->subtotal_after_discount, 2) !== round($taxPayload['subtotal_after_discount'], 2)
            || round((float) $invoice->tax_amount, 2) !== round($taxPayload['tax_amount'], 2)
            || round((float) $invoice->grand_total, 2) !== round($taxPayload['grand_total'], 2)
            || (int) ($invoice->tax_setting_id ?? 0) !== (int) ($taxPayload['tax_setting_id'] ?? 0)
            || (string) ($invoice->tax_code ?? '') !== (string) ($taxPayload['tax_code'] ?? '')
            || (string) ($invoice->tax_number ?? '') !== (string) ($taxPayload['tax_number'] ?? '')
            || (string) ($invoice->npwp_number ?? '') !== (string) ($taxPayload['npwp_number'] ?? '')
            || (string) ($invoice->tax_address ?? '') !== (string) ($taxPayload['tax_address'] ?? '')
            || round((float) $invoice->outstanding, 2) !== round($expectedOutstanding, 2);

        if (! $shouldSync) {
            return;
        }

        $invoice->forceFill([
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_setting_id' => $taxPayload['tax_setting_id'],
            'tax_code' => $taxPayload['tax_code'],
            'tax_number' => $taxPayload['tax_number'],
            'npwp_number' => $taxPayload['npwp_number'],
            'tax_address' => $taxPayload['tax_address'],
            'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
            'tax_amount' => $taxPayload['tax_amount'],
            'total_amount' => $taxPayload['grand_total'],
            'grand_total' => $taxPayload['grand_total'],
            'outstanding' => $expectedOutstanding,
        ])->saveQuietly();
        if ($invoice->dp_type) {
            $invoice->syncDownPayment();
        }

        $invoice->refresh();
    }

    public function destroy(Invoice $invoice)
    {
        try {
            $invoice->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Invoice deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error deleting invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    public function dashboard()
    {
        $total_invoices = Invoice::count();
        $draft_invoices = Invoice::where('invoice_status', 'draft')->count();
        $sent_invoices = Invoice::where('invoice_status', 'sent')->count();
        $paid_invoices = Invoice::where('invoice_status', 'paid')->count();
        $overdue_invoices = Invoice::where('invoice_status', 'overdue')->count();
        $cancelled_invoices = Invoice::where('invoice_status', 'cancelled')->count();

        $netAmount = Invoice::netOfDpColumn('grand_total');
        $total_revenue = Invoice::where('invoice_status', 'paid')->sum($netAmount);
        $outstanding_amount = Invoice::whereIn('invoice_status', ['sent', 'overdue'])->sum($netAmount);

        $recent_invoices = Invoice::with(['contract'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        $invoices_by_status = [
            'draft' => $draft_invoices,
            'sent' => $sent_invoices,
            'paid' => $paid_invoices,
            'overdue' => $overdue_invoices,
            'cancelled' => $cancelled_invoices,
        ];

        return view('finance.dashboard', compact(
            'total_invoices',
            'draft_invoices',
            'sent_invoices',
            'paid_invoices',
            'overdue_invoices',
            'cancelled_invoices',
            'total_revenue',
            'outstanding_amount',
            'recent_invoices',
            'invoices_by_status'
        ));
    }

    public function generateInvoiceNumber()
    {
        return $this->generateStandardInvoiceNumber();
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:invoices,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid data provided',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Per model supaya potongan DP ikut dikembalikan (HasDownPayment).
            $count = Invoice::whereIn('id', $request->ids)->get()->each->delete()->count();

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted {$count} invoice(s)",
                'count' => $count,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error deleting invoices: '.$e->getMessage(),
            ], 500);
        }
    }

    public function send(Invoice $invoice)
    {
        // Rule 44: invoice must be approved, have tax number, and have PDF file
        $allowedStatuses = ['approved', 'tax_approved', 'paid'];
        if (! in_array($invoice->invoice_status, $allowedStatuses)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice must be in Approved or Tax Approved status before sending email.',
            ], 422);
        }

        if ($reason = $invoice->dpCoveredBlockReason()) {
            return response()->json(['status' => 'error', 'message' => $reason], 422);
        }

        // CI hanya butuh faktur bila masih ada sisa tagihan ber-PPN; selebihnya fakturnya di invoice DP.
        $needsFaktur = ! $invoice->isDpServiceInvoice() || $invoice->requiresFakturPajak();
        if ($needsFaktur && empty($invoice->faktur_pajak)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Faktur Pajak number is missing.',
            ], 422);
        }

        // Check for PDF file (Assuming type 'faktur_pajak' or similar)
        $hasPdf = ! $needsFaktur || $invoice->invoiceFiles()->where('file_name', 'like', '%.pdf')->exists();
        if (! $hasPdf) {
            return response()->json([
                'status' => 'error',
                'message' => 'Faktur Pajak PDF file is missing.',
            ], 422);
        }

        try {
            $invoice->update([
                'invoice_status' => 'sent',
                'is_emailed' => true,
                'emailed_at' => now(),
            ]);

            // Create activity log
            $invoice->invoiceActivities()->create([
                'activity_type' => 'sent',
                'notes' => 'Invoice sent to customer via email',
                'created_by' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Invoice sent successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error sending invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    public function markPaid(Invoice $invoice)
    {
        if ($reason = $invoice->dpCoveredBlockReason()) {
            return response()->json(['status' => 'error', 'message' => $reason], 422);
        }

        try {
            DB::beginTransaction();

            $oldStatus = $invoice->invoice_status;

            $invoice->update([
                'invoice_status' => 'paid',
                'total_paid' => $invoice->payableAmount(),
                'outstanding' => 0,
            ]);

            // Create activity log
            InvoiceActivity::create([
                'invoice_id' => $invoice->id,
                'activity_type' => 'paid',
                'notes' => 'Invoice marked as paid',
                'created_by' => Auth::id(),
            ]);

            // AUTO-CALCULATE COMMISSION when invoice is marked as paid (Berdasarkan BRD)
            if ($oldStatus !== 'paid') {
                $this->triggerAutoCommissionCalculation($invoice);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Invoice marked as paid successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Error marking invoice as paid: '.$e->getMessage(),
            ], 500);
        }
    }

    public function uploadFile(Request $request, Invoice $invoice)
    {
        $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx|max:10240', // 10MB
            'file_category' => 'required|in:tax_invoice,attachment',
            'description' => 'nullable|string',
        ]);

        try {
            $file = $request->file('file');
            $category = $request->file_category;

            // Upload Logic
            $originalName = $file->getClientOriginalName();
            $extension = $file->getClientOriginalExtension();
            $fileName = time().'_'.preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalName);
            $filePath = 'uploads/invoices/'.$invoice->id.'/'.$fileName;

            // Store file
            $file->storeAs('public/uploads/invoices/'.$invoice->id, $fileName);
            $publicPath = 'uploads/invoices/'.$invoice->id.'/'.$fileName;

            // Create InvoiceFile record
            $invoiceFile = new \App\Models\Finance\InvoiceFile;
            $invoiceFile->invoice_id = $invoice->id;
            $invoiceFile->file_name = $originalName;
            $invoiceFile->file_path = $publicPath;
            $invoiceFile->file_type = strtolower($extension);
            $invoiceFile->description = $request->description;
            $invoiceFile->created_by = auth()->id();
            $invoiceFile->updated_by = auth()->id();

            if ($category === 'tax_invoice') {
                // Archive only. The faktur pajak NUMBER comes from the CoreTax import,
                // so uploading the document no longer touches `invoices.faktur_pajak` —
                // writing a filename there used to lock the invoice against cancellation.
                $invoiceFile->description = $invoiceFile->description ? $invoiceFile->description.' (Faktur Pajak)' : 'Faktur Pajak';
            }

            $invoiceFile->save();

            return response()->json([
                'status' => 'success',
                'message' => 'File uploaded successfully.',
                'data' => $invoiceFile,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error uploading invoice file: '.$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload file: '.$e->getMessage(),
            ], 500);
        }
    }

    public function downloadCombined(Request $request, Invoice $invoice)
    {
        // Covers the PRINT button too — printInvoice() delegates here.
        if (! $invoice->canPrintDocuments()) {
            abort(403, $invoice->documentBlockReason().' Invoice belum bisa dicetak.');
        }

        $request->validate([
            'file_ids' => 'nullable|array',
            'file_ids.*' => 'string',
        ]);

        $hasExplicitFileSelection = $request->has('file_ids');
        $isHeaderPrint = $request->query('inline') === 'true' && ! $hasExplicitFileSelection;
        $selectedIds = $request->input('file_ids', []);

        // If no files selected (e.g. from Print button), auto-select ALL files
        if (empty($selectedIds)) {
            $allFiles = $this->getAllInvoiceAttachments($invoice);
            $selectedIds = $isHeaderPrint
                ? $this->getDefaultPrintAttachmentIds($allFiles)
                : $allFiles->pluck('id')->toArray();
        }

        // 0. Validation: Ensure invoice is ready for print/download.
        // Approved invoices can be printed even before Faktur Pajak is uploaded.
        if ($invoice->invoice_status === 'draft') {
            abort(403, 'Invoice must be approved before printing.');
        }

        try {
            $generatedTempPdfs = [];
            $mergePaths = $this->collectInvoicePrintPaths($invoice, $selectedIds, $isHeaderPrint, $generatedTempPdfs);

            // 5. Call Node.js script to merge
            $tempOutputPath = storage_path('app/temp/merged_'.$invoice->id.'_'.time().'.pdf');

            try {
                $this->mergePdfFiles($mergePaths, $tempOutputPath);
            } finally {
                $this->cleanupTempPdfs($generatedTempPdfs);
            }

            // Mark as printed
            $invoice->update([
                'is_printed' => true,
                'printed_at' => now(),
            ]);

            // If combined download with multiple files, we should also mark them?
            // User requested: "jika invoice itu sudah pernah di print dari button print di show.blade"
            // The downloadCombined is used by both button print and combined download.
            // So this covers both.

            // 6. Serve Merged PDF
            $sanitizedNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $invoice->invoice_number);
            $outputFilename = 'Invoice_Combined_'.$sanitizedNumber.'.pdf';

            return $this->streamTempPdf($tempOutputPath, $outputFilename, $request->query('inline') === 'true');

        } catch (\Exception $e) {
            \Log::error('Error generating combined PDF: '.$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate combined PDF: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Build the ordered list of PDF paths that make up one invoice's printout:
     * the invoice itself, its selected attachments, and (for the Print button)
     * the delivery receipt page. Temp files created here are appended to
     * $generatedTempPdfs so the caller can clean them up after merging.
     */
    private function collectInvoicePrintPaths(Invoice $invoice, array $selectedIds, bool $isHeaderPrint, array &$generatedTempPdfs): array
    {
        // 1. Generate Invoice PDF
        // Ensure necessary data is loaded (Matching printInvoice method)
        $invoice->load([
            'invoiceDetails',
            'invoiceRentalDetails.masterRental',
            'invoiceRentalDetails.jobSchedule.room',
            'invoiceRentalDetails.jobSchedule.building.city',
            'invoiceRentalDetails.jobSchedule.building.district',
            'invoiceRentalDetails.jobSchedule.building.subdistrict',
            'invoiceRentalDetails.jobSchedule.building.province',
            'customer.defaultBankPayment.bank',
            'billingGroup',
            'contract.billingGroup',
            'contract.branch.invoiceAuthorizedByUser',
            'contractById.branch.invoiceAuthorizedByUser',
            'bankReceipts',
            'taxSetting',
        ]);

        // Generate PDF using existing view.
        // enable_php is required for the in-template page_text() page-numbering script.
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('finance.invoices.print_template', compact('invoice'))
            ->setOption('enable_php', true);
        $invoicePdfContent = $pdf->output();

        // Training 9 Des 2026: setiap print/unduh PDF invoice (satuan maupun bulk) tercatat di Activities.
        // Enum activity_type tak punya 'printed'; 'viewed' dipakai supaya tanpa migrasi.
        $invoice->logActivity('viewed', $isHeaderPrint ? 'Invoice dicetak (Print)' : 'Invoice diunduh / dicetak (PDF)', auth()->id());

        // Save temp invoice PDF
        $tempInvoicePath = storage_path('app/temp/invoice_'.$invoice->id.'_'.uniqid().'.pdf');
        if (! file_exists(dirname($tempInvoicePath))) {
            mkdir(dirname($tempInvoicePath), 0755, true);
        }
        file_put_contents($tempInvoicePath, $invoicePdfContent);

        // 2. Prepare paths for Node.js script
        $mergePaths = [$tempInvoicePath];
        $generatedTempPdfs[] = $tempInvoicePath;

        // 3. (REMOVED) Static CSR Generation block was here.
        // Now handled dynamically in Step 4 below based on selectedIds (including sys-csr virtual IDs).

        // 4. Collect Additional Attachments
        // Item 15: the same physical file can be reachable through a source row and
        // its invoice_files copy (both now resolve), so print each file once only.
        $attachedRealPaths = [];

        foreach ($selectedIds as $id) {
            if (strpos($id, 'sys-csr-') === 0) {
                // Logic for System Generated CSR
                try {
                    $jobId = str_replace('sys-csr-', '', $id);
                    $baseJob = \App\Models\JobSchedule::find($jobId);

                    if ($baseJob && in_array($baseJob->status, ['done_job', 'completed'])) {
                        // Fetch all sibling jobs in the same group to include all rooms
                        $jobs = \App\Models\JobSchedule::with($this->csrPrintRelations())
                            ->where('job_number', $baseJob->job_number)
                            ->whereIn('status', ['done_job', 'completed'])
                            ->get();

                        // Match grouping logic from JobScheduleController.printCsr
                        $groupedJobs = $jobs->groupBy('job_number');

                        $csrPdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('operational.job-schedules.pdf-csr-invoice', [
                            'groupedJobs' => $groupedJobs,
                            'selectedRoomIds' => null,
                        ]);

                        $tempCsrPath = storage_path('app/temp/dyn_csr_'.$jobId.'_'.uniqid().'.pdf');
                        file_put_contents($tempCsrPath, $csrPdf->output());

                        $mergePaths[] = $tempCsrPath;
                        $generatedTempPdfs[] = $tempCsrPath;
                    }
                } catch (\Exception $e) {
                    \Log::warning("Failed to include Sys CSR $id in merge: ".$e->getMessage());
                }

                continue;
            }

            $parts = explode('-', $id);
            $prefix = $parts[0];
            $dbId = $parts[1] ?? 0;

            $fileModel = null;
            if ($prefix === 'inv') {
                $fileModel = \App\Models\Finance\InvoiceFile::find($dbId);
            } elseif ($prefix === 'cont') {
                $fileModel = \App\Models\ContractFile::find($dbId);
            } elseif ($prefix === 'ba') {
                $fileModel = \App\Models\JobScheduleBaFile::find($dbId);
            }

            if ($fileModel && $fileModel->file_path) {
                $filePath = $this->resolveAttachmentPath($fileModel->file_path);
                if ($filePath) {
                    $realPathKey = str_replace('\\', '/', realpath($filePath) ?: $filePath);
                    if (isset($attachedRealPaths[$realPathKey])) {
                        continue;
                    }
                    $attachedRealPaths[$realPathKey] = true;
                    $mergePaths[] = $filePath;
                }
            }
        }

        // Invoice CI yang tertutup penuh oleh DP tidak dikirim ke customer, jadi tanpa tanda terima.
        if ($isHeaderPrint && ! $invoice->isCoveredByDp()) {
            $receiptPdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('finance.invoices.delivery_receipt_pdf', compact('invoice'));
            $tempReceiptPath = storage_path('app/temp/delivery_receipt_'.$invoice->id.'_'.uniqid().'.pdf');
            file_put_contents($tempReceiptPath, $receiptPdf->output());

            $mergePaths[] = $tempReceiptPath;
            $generatedTempPdfs[] = $tempReceiptPath;
        }

        return $mergePaths;
    }

    /**
     * Merge the given PDF paths into $outputPath using the Node.js merge script.
     */
    private function mergePdfFiles(array $mergePaths, string $outputPath): void
    {
        if (! file_exists(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0755, true);
        }

        $scriptPath = base_path('app/Scripts/pdf-merge.js');

        // Escape paths for shell
        $escapedOutput = escapeshellarg($outputPath);
        $escapedInputs = array_map('escapeshellarg', $mergePaths);
        $command = "node $scriptPath $escapedOutput ".implode(' ', $escapedInputs);

        exec($command.' 2>&1', $output, $returnVar);

        if ($returnVar !== 0) {
            $errorMsg = implode("\n", $output);
            throw new \Exception("Node.js merge failed ($returnVar): ".$errorMsg);
        }

        if (! file_exists($outputPath)) {
            throw new \Exception('Merged PDF output file not created.');
        }
    }

    private function cleanupTempPdfs(array $paths): void
    {
        foreach ($paths as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Print several invoices as one merged PDF, so the user can send a whole
     * batch to the printer in a single pass instead of opening them one by one.
     * Each invoice contributes exactly what the single Print button produces.
     */
    public function printBulk(Request $request)
    {
        $request->validate([
            'invoice_ids' => 'required|array|min:1|max:'.self::BULK_PRINT_LIMIT,
            'invoice_ids.*' => 'integer',
        ], [], ['invoice_ids' => 'invoice']);

        $invoices = Invoice::whereIn('id', $request->input('invoice_ids'))
            ->orderBy('invoice_number')
            ->get();

        if ($invoices->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice tidak ditemukan.',
            ], 404);
        }

        $printable = $invoices->filter(fn (Invoice $invoice) => $invoice->invoice_status !== 'draft' && $invoice->canPrintDocuments());

        if ($printable->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada invoice terpilih yang bisa dicetak. Invoice harus sudah di-approve, dan kalau kena PPN harus sudah punya Faktur Pajak CoreTax yang aktif.',
            ], 422);
        }

        // One invoice takes several seconds (DomPDF render + Node merge), so a
        // full batch runs well past PHP's default limit.
        set_time_limit(0);

        $generatedTempPdfs = [];
        $mergePaths = [];

        try {
            foreach ($printable as $invoice) {
                // Mirror the single Print button: all attachments plus the
                // delivery receipt page.
                $attachments = $this->getAllInvoiceAttachments($invoice);
                $selectedIds = $this->getDefaultPrintAttachmentIds($attachments);

                $mergePaths = array_merge(
                    $mergePaths,
                    $this->collectInvoicePrintPaths($invoice, $selectedIds, true, $generatedTempPdfs)
                );
            }

            $tempOutputPath = storage_path('app/temp/invoices_bulk_'.uniqid().'.pdf');

            try {
                $this->mergePdfFiles($mergePaths, $tempOutputPath);
            } finally {
                $this->cleanupTempPdfs($generatedTempPdfs);
            }

            Invoice::whereIn('id', $printable->pluck('id'))->update([
                'is_printed' => true,
                'printed_at' => now(),
            ]);

            $outputFilename = 'Invoices_'.$printable->count().'_'.now()->format('Ymd_His').'.pdf';

            return $this->streamTempPdf($tempOutputPath, $outputFilename, true);

        } catch (\Exception $e) {
            $this->cleanupTempPdfs($generatedTempPdfs);
            \Log::error('Error generating bulk invoice PDF: '.$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membuat PDF gabungan: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Report which of the selected invoices can actually be printed, so the UI
     * can warn about the skipped ones before starting a slow bulk render.
     */
    public function printBulkPreview(Request $request)
    {
        $request->validate([
            'invoice_ids' => 'required|array|min:1',
            'invoice_ids.*' => 'integer',
        ]);

        $invoices = Invoice::whereIn('id', $request->input('invoice_ids'))
            ->orderBy('invoice_number')
            ->get();

        $printable = [];
        $skipped = [];

        foreach ($invoices as $invoice) {
            $entry = [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'customer_name' => $invoice->customer->name ?? null,
                'is_printed' => (bool) $invoice->is_printed,
            ];

            if ($invoice->invoice_status === 'draft') {
                $skipped[] = $entry + ['reason' => 'Masih Draft'];
            } elseif (! $invoice->canPrintDocuments()) {
                $skipped[] = $entry + ['reason' => trim($invoice->documentBlockReason()) ?: 'Belum bisa dicetak'];
            } else {
                $printable[] = $entry;
            }
        }

        return response()->json([
            'status' => 'success',
            'limit' => self::BULK_PRINT_LIMIT,
            'printable' => $printable,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Stream a generated temp PDF to the browser and delete it afterwards.
     */
    private function streamTempPdf(string $tempOutputPath, string $outputFilename, bool $inline)
    {
        return response()->stream(function () use ($tempOutputPath) {
            $stream = fopen($tempOutputPath, 'rb');
            fpassthru($stream);
            fclose($stream);
            // Unlink after streaming
            if (file_exists($tempOutputPath)) {
                unlink($tempOutputPath);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$outputFilename.'"',
        ]);
    }

    /**
     * Rule 43: Cancel Faktur Pajak
     */
    public function cancelFakturPajak(Invoice $invoice)
    {
        if (! $invoice->hasValidCoreTaxFaktur()) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice ini tidak punya Faktur Pajak CoreTax yang aktif.',
            ], 422);
        }

        if ($invoice->hasPayment()) {
            return response()->json([
                'success' => false,
                'message' => 'Faktur Pajak tidak bisa dibatalkan: invoice ini sudah ada pembayaran.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $number = $invoice->coretax_faktur_number;
            $wasTaxApproved = $invoice->invoice_status === Invoice::STATUS_TAX_APPROVED;

            $invoice->cancelCoreTaxFaktur();

            $invoice->invoiceActivities()->create([
                'activity_type' => 'cancelled',
                'notes' => 'Faktur Pajak '.$number.' dibatalkan oleh user.'
                    .($wasTaxApproved ? ' Status invoice kembali ke Approved agar bisa diekspor ulang ke CoreTax.' : ''),
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Faktur Pajak cancelled successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'success' => false,
                'message' => 'Error cancelling Faktur Pajak: '.$e->getMessage(),
            ], 500);
        }
    }

    public function approve(Invoice $invoice)
    {
        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only Draft invoices can be approved.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $this->applyCollectorTaxCodeThreshold($invoice);

            $invoice->update([
                'invoice_status' => 'approved',
            ]);

            $invoice->invoiceActivities()->create([
                'activity_type' => 'updated',
                'notes' => 'Invoice approved',
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            $this->queueAccurateSync(fn (AccurateInvoiceSyncService $sync) => $sync->enqueue($invoice, Auth::id()));

            return response()->json([
                'success' => true,
                'message' => 'Invoice approved successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'success' => false,
                'message' => 'Error approving invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Habitat 9 Des 2026 15.35: Approved bisa kembali ke Draft supaya invoice bisa diedit lalu
     * di-approve lagi. Dikunci bila masih ada Faktur Pajak aktif atau sudah ada pembayaran.
     */
    public function unapprove(Invoice $invoice)
    {
        if ($reason = $invoice->unapproveBlockReason()) {
            return response()->json(['success' => false, 'message' => $reason], 422);
        }

        DB::transaction(function () use ($invoice) {
            $invoice->update(['invoice_status' => Invoice::STATUS_DRAFT]);
            $invoice->logActivity('updated', 'Invoice di-unapprove (kembali ke Draft)', Auth::id());
        });

        $this->queueAccurateSync(fn (AccurateInvoiceSyncService $sync) => $sync->markUnapproved($invoice));

        return response()->json([
            'success' => true,
            'message' => 'Invoice kembali ke Draft.',
        ]);
    }

    /**
     * Accurate Online outbox hook. Runs after the commit and swallows every
     * error: the integration must never block or undo an approval/cancel.
     */
    private function queueAccurateSync(callable $action): void
    {
        try {
            $action(app(AccurateInvoiceSyncService::class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Accurate sync hook failed: '.$e->getMessage());
        }
    }

    public function cancel(Invoice $invoice)
    {
        // Rule 43: cancellation only if no faktur or faktur cancelled
        if (! $invoice->canCancel()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot cancel invoice. Please cancel the Faktur Pajak first.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $invoice->update([
                'invoice_status' => 'cancelled',
                'status' => 'cancelled',
            ]);

            $invoice->invoiceActivities()->create([
                'activity_type' => 'cancelled',
                'notes' => 'Invoice cancelled',
                'created_by' => Auth::id(),
            ]);

            DB::commit();

            $this->queueAccurateSync(fn (AccurateInvoiceSyncService $sync) => $sync->markCancelled($invoice));

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Invoice cancelled successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Error cancelling invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reload tax data from customer master to invoice
     * Only allowed for draft invoices without faktur pajak
     */
    public function reloadTaxData(Invoice $invoice)
    {
        // Validasi: hanya draft dan faktur pajak belum di-upload
        if ($invoice->invoice_status !== 'draft' || ! empty($invoice->faktur_pajak)) {
            return response()->json([
                'success' => false,
                'message' => 'Tax data can only be reloaded for draft invoices without tax invoice.',
            ], 422);
        }

        // Tanpa customer buildInvoiceTaxPayload() melempar TypeError (bukan Exception) -> 500.
        if (! $invoice->customer) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice ini tidak punya customer; data pajak tidak bisa dimuat ulang.',
            ], 422);
        }

        try {
            $taxPayload = $this->buildInvoiceTaxPayload(
                $invoice->customer,
                (float) $invoice->subtotal,
                (float) ($invoice->discount_amount ?? 0),
                $invoice->tax_code,
                $invoice->invoice_date,
                (bool) $invoice->ppn_exempt
            );

            // Identitas pajak diambil dari billing group invoice ini, bukan dari
            // customer-nya. Satu customer bisa punya beberapa billing group dengan
            // NPWP sama tetapi NITKU berbeda; memakai identitas customer membuat
            // invoice Billing Group 1 tercetak dengan NITKU dan alamat pajak milik
            // Billing Group 2. Nilai customer tetap dipakai sebagai cadangan untuk
            // billing group lama yang kolom pajaknya masih kosong.
            $billingGroup = $invoice->billingGroup;
            $groupTaxNumber = $billingGroup?->tax_identity_number;
            $groupTaxAddress = $billingGroup?->tax_identity_address;

            $invoice->update([
                'tax_setting_id' => $taxPayload['tax_setting_id'],
                'tax_code' => $taxPayload['tax_code'],
                'tax_number' => $groupTaxNumber ?: $taxPayload['tax_number'],
                'npwp_number' => $billingGroup?->usesNikOnly() ? null : ($groupTaxNumber ?: $taxPayload['npwp_number']),
                'tax_address' => $groupTaxAddress ?: $taxPayload['tax_address'],
                // Alamat penagihan ikut disegarkan. Tanpa ini tombol ini memperbaiki
                // identitas pajaknya saja sementara Billing Address tetap memakai
                // nilai yang ter-stempel saat invoice dibuat -- untuk billing group
                // yang pic_address-nya baru diisi, itu masih alamat customer.
                'billing_address' => $billingGroup?->billingAddressText()
                    ?: ($invoice->contract?->customer?->address ?? $invoice->billing_address),
                'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
                'tax_amount' => $taxPayload['tax_amount'],
                'grand_total' => $taxPayload['grand_total'],
                'total_amount' => $taxPayload['grand_total'],
                'outstanding' => max($taxPayload['grand_total'] - ($invoice->total_paid ?? 0), 0),
                'updated_by' => Auth::id(),
            ]);

            // UAT 24 Nov 2026: Reload Tax juga menyegarkan stempel nama Bill To dan NIK.
            $invoice->stampIdentitySnapshot(true, ['bill_to_name', 'nik_number']);
            $invoice->save();

            return response()->json([
                'success' => true,
                'message' => 'Tax data reloaded successfully from customer master.',
                'data' => [
                    'tax_code' => $invoice->tax_code,
                    'tax_number' => $invoice->tax_number,
                    'npwp_number' => $invoice->npwp_number,
                    'tax_address' => $invoice->tax_address,
                    'billing_address' => $invoice->billing_address,
                    'tax_amount' => $invoice->tax_amount,
                    'grand_total' => $invoice->grand_total,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error reloading tax data: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Print invoice template
     * Load with necessary relationships for print
     */
    public function printInvoice(Invoice $invoice)
    {
        // Berdasarkan User Request: "file pendukung yang gw upload, kenapa ga ikut ke print"
        // Kita alihkan print standar ke downloadCombined dengan parameter inline=true
        // agar lampiran otomatis digabung ke PDF saat user klik PRINT.
        return $this->downloadCombined(request()->merge(['inline' => 'true']), $invoice);
    }

    /**
     * Export Delivery Receipt PDF
     */
    public function exportDeliveryReceipt(Invoice $invoice)
    {
        // A PPN invoice may not leave the building before CoreTax issues its faktur pajak.
        if (! $invoice->canPrintDocuments()) {
            abort(403, $invoice->documentBlockReason().' Tanda terima belum bisa dibuat.');
        }

        if ($reason = $invoice->dpCoveredBlockReason()) {
            abort(403, $reason);
        }

        // Validasi: delivery info harus terisi
        if (empty($invoice->dikirim_oleh) || empty($invoice->pada)) {
            return response()->json([
                'success' => false,
                'message' => 'Delivery information (Dikirim Oleh & Diterima Pada) must be completed first.',
            ], 422);
        }

        $invoice->load(['customer', 'invoiceDetails', 'invoiceRentalDetails', 'contract']);

        // Generate PDF tanda terima
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('finance.invoices.delivery_receipt_pdf', compact('invoice'));
        $filename = 'TandaTerima_'.str_replace(['/', '\\'], '-', $invoice->invoice_number).'.pdf';

        return $pdf->download($filename);
    }

    public function bulkSend(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:invoices,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid data provided',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            [$covered, $invoices] = Invoice::whereIn('id', $request->ids)->get()->partition(fn (Invoice $invoice) => $invoice->isCoveredByDp());
            $count = 0;

            foreach ($invoices as $invoice) {
                $invoice->update(['invoice_status' => 'sent']);

                $invoice->logActivity('sent', 'Invoice sent to customer', Auth::id());

                $count++;
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully sent {$count} invoice(s)"
                    .($covered->isEmpty() ? '' : '. Dilewati karena tertutup DP: '.$covered->implode('invoice_number', ', ')),
                'count' => $count,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error sending invoices: '.$e->getMessage(),
            ], 500);
        }
    }

    public function export(Request $request)
    {
        $query = Invoice::with(['contract', 'creator']);

        // Apply same filters as index
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', '%'.$search.'%')
                    ->orWhere('po_number', 'like', '%'.$search.'%')
                    ->orWhere('contract_number', 'like', '%'.$search.'%');
            });
        }

        if ($request->filled('status')) {
            $query->where('invoice_status', $request->status);
        }

        if ($request->filled('contract')) {
            $query->where('contract_number', $request->contract);
        }

        if ($request->filled('date_from')) {
            $query->where('invoice_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('invoice_date', '<=', $request->date_to);
        }

        $invoices = $query->orderBy('created_at', 'desc')->get();

        // Generate CSV
        $filename = 'invoices_'.date('Y-m-d_H-i-s').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ];

        $callback = function () use ($invoices) {
            $file = fopen('php://output', 'w');

            // CSV headers
            fputcsv($file, [
                'Invoice Number',
                'PO Number',
                'Contract Number',
                'Company Name',
                'Invoice Date',
                'Due Date',
                'Status',
                'Subtotal',
                'Tax Amount',
                'Grand Total',
                'Total Paid',
                'Potongan DP',
                'Outstanding',
                'Payment Method',
                'Created By',
                'Created Date',
            ]);

            foreach ($invoices as $invoice) {
                fputcsv($file, [
                    $invoice->invoice_number,
                    $invoice->po_number ?? '',
                    $invoice->contract_number ?? '',
                    $invoice->customer->name ?? '',
                    $invoice->invoice_date->format('Y-m-d'),
                    $invoice->due_date->format('Y-m-d'),
                    $invoice->invoice_status,
                    $invoice->subtotal,
                    $invoice->tax_amount,
                    $invoice->grand_total,
                    $invoice->total_paid,
                    $invoice->dp_applied,
                    $invoice->outstanding,
                    $invoice->payment_method,
                    $invoice->creator->name ?? '',
                    $invoice->created_at->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Auto-generate invoice after all jobs in rental period are completed
     */
    public function autoGenerateInvoice(Request $request)
    {
        try {
            $request->validate([
                'contract_id' => 'required|exists:contracts,id',
                'rental_period' => 'required|string',
                'period_start' => 'required|date',
                'period_end' => 'required|date',
            ]);

            $contract = Contract::with(['customer', 'quotation'])->find($request->contract_id);

            if (! $contract) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Contract not found',
                ], 404);
            }

            // Check if all jobs in the rental period are completed
            $completedJobs = $this->checkAllJobsCompleted($contract->id, $request->period_start, $request->period_end);

            if (! $completedJobs) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Not all jobs in the rental period are completed yet',
                ], 422);
            }

            // Generate invoice number using the shared document numbering format.
            $invoiceNumber = $this->generateStandardInvoiceNumber($contract, $contract->billingGroup);

            // Create invoice
            // Calculate Invoice Date based on Contract Preference
            $invoiceDate = $contract->calculateInvoiceDate() ?? now();

            // Calculate Due Date based on terms
            $term = (int) ($contract->term_of_payment ?? 30);
            if ($term <= 0) {
                $term = 30;
            }
            $dueDate = $invoiceDate->copy()->addDays($term);

            // Create invoice
            $invoice = Invoice::create([
                'contract_number' => $contract->contract_number,
                'invoice_number' => $invoiceNumber,
                // PO Number = nomor PO customer di kontrak (sama dengan jalur invoice otomatis);
                // dulu diisi nomor quotation sehingga PO di invoice ini salah.
                'po_number' => $contract->po_number,
                'customer_id' => $contract->customer_id,
                'billing_address' => $contract->customer->address ?? '',
                'period_invoice' => $request->rental_period,
                'invoice_status' => 'draft',
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'subtotal' => $contract->contract_value ?? 0,
                'tax_amount' => 0,
                'total_amount' => $contract->contract_value ?? 0,
                'notes' => 'Auto-generated after all jobs completed for period: '.$request->rental_period,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            $invoice->logActivity(
                'created',
                'Invoice auto-generated after all jobs completed for period: '.$request->rental_period,
                Auth::id()
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Invoice auto-generated successfully after all jobs completed',
                'data' => $invoice->load(['contract', 'creator']),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to auto-generate invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if all jobs in rental period are completed
     */
    private function checkAllJobsCompleted($contractId, $periodStart, $periodEnd)
    {
        // This is a simplified check - in real implementation, you would check actual job completion status
        // For now, we'll assume jobs are completed if they exist in the period

        $jobsInPeriod = DB::table('job_schedules')
            ->join('job_advices', 'job_schedules.job_advice_id', '=', 'job_advices.id')
            ->where('job_advices.contract_id', $contractId)
            ->whereBetween('job_schedules.scheduled_date', [$periodStart, $periodEnd])
            ->count();

        $completedJobs = DB::table('job_schedules')
            ->join('job_advices', 'job_schedules.job_advice_id', '=', 'job_advices.id')
            ->where('job_advices.contract_id', $contractId)
            ->whereBetween('job_schedules.scheduled_date', [$periodStart, $periodEnd])
            ->where('job_schedules.status', 'completed')
            ->count();

        return $jobsInPeriod > 0 && $jobsInPeriod === $completedJobs;
    }

    /**
     * Get contracts ready for auto-invoice generation
     */
    public function getContractsReadyForInvoice()
    {
        try {
            $contracts = Contract::with(['customer', 'quotation'])
                ->where('status', 'active')
                ->where('end_date', '>=', now())
                ->get()
                ->map(function ($contract) {
                    return [
                        'id' => $contract->id,
                        'contract_number' => $contract->contract_number,
                        'customer_name' => $contract->customer->name,
                        'contract_value' => $contract->contract_value,
                        'start_date' => $contract->start_date,
                        'end_date' => $contract->end_date,
                        'rental_period' => $contract->quotation->rental_period ?? '12 months',
                    ];
                });

            return response()->json([
                'status' => 'success',
                'data' => $contracts,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get contracts ready for invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Trigger auto commission calculation when invoice is paid (Berdasarkan BRD)
     */
    private function triggerAutoCommissionCalculation(Invoice $invoice)
    {
        try {
            // Check if invoice is paid within 180 days (BRD requirement)
            $daysSinceInvoice = now()->diffInDays($invoice->invoice_date);

            if ($daysSinceInvoice > 180) {
                \Log::info("Commission calculation skipped for invoice {$invoice->invoice_number}: Payment after 180 days");

                return;
            }

            // Get contract and marketing user
            $contract = $invoice->contract;
            if (! $contract) {
                \Log::info("No contract found for invoice {$invoice->invoice_number}");

                return;
            }

            $marketingUser = $contract->marketing_id ? \App\Models\User::find($contract->marketing_id) : null;
            if (! $marketingUser) {
                \Log::info("No marketing user found for contract {$contract->contract_number}");

                return;
            }

            // Use CommissionCalculationService to calculate commission on cash receipt
            $commissionService = new \App\Services\Finance\CommissionCalculationService;
            $cashReceiptDate = now(); // Use current date as cash receipt date

            $result = $commissionService->calculateCommissionOnCashReceipt(
                $invoice,
                $cashReceiptDate->toDateString()
            );

            if ($result['success']) {
                \Log::info("Auto-calculated commission for invoice {$invoice->invoice_number}: {$result['commission']->final_amount} for user {$marketingUser->name}");
            } else {
                \Log::warning("Commission calculation for invoice {$invoice->invoice_number}: {$result['message']}");
            }

        } catch (\Exception $e) {
            \Log::error("Failed to trigger auto commission calculation for invoice {$invoice->invoice_number}: ".$e->getMessage());
            // Don't throw exception to avoid breaking the main workflow
        }
    }

    /**
     * Auto-generate invoice for rental period (Invoice Generation Enhancement)
     */
    public function autoGenerateInvoiceForRentalPeriod(Request $request)
    {
        try {
            $request->validate([
                'contract_id' => 'required|exists:contracts,id',
                'rental_period' => 'required|string',
                'period_start' => 'required|date',
                'period_end' => 'required|date',
            ]);

            $invoiceGenerationService = app(InvoiceGenerationService::class);

            $result = $invoiceGenerationService->autoGenerateInvoiceForRentalPeriod(
                $request->contract_id,
                $request->rental_period,
                Carbon::parse($request->period_start),
                Carbon::parse($request->period_end)
            );

            if ($result['success']) {
                return response()->json([
                    'status' => 'success',
                    'message' => $result['message'],
                    'data' => [
                        'invoice' => $result['invoice'],
                        'rental_period' => $result['rental_period'],
                        'period_start' => $result['period_start'],
                        'period_end' => $result['period_end'],
                    ],
                ]);
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => $result['message'],
                    'data' => $result,
                ], 422);
            }

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to auto-generate invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get rental periods for contract
     */
    public function getRentalPeriods(Request $request)
    {
        try {
            $request->validate([
                'contract_id' => 'required|exists:contracts,id',
            ]);

            $invoiceGenerationService = app(InvoiceGenerationService::class);
            $periods = $invoiceGenerationService->getRentalPeriodsForContract($request->contract_id);

            return response()->json([
                'status' => 'success',
                'data' => $periods,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get rental periods: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate invoices for multiple rental periods
     */
    public function generateInvoicesForMultiplePeriods(Request $request)
    {
        try {
            $request->validate([
                'contract_id' => 'required|exists:contracts,id',
                'rental_periods' => 'required|array',
                'rental_periods.*.rental_period' => 'required|string',
                'rental_periods.*.period_start' => 'required|date',
                'rental_periods.*.period_end' => 'required|date',
            ]);

            $invoiceGenerationService = app(InvoiceGenerationService::class);

            $result = $invoiceGenerationService->generateInvoicesForMultiplePeriods(
                $request->contract_id,
                $request->rental_periods
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Invoice generation completed',
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate invoices for multiple periods: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Invoice Date + Invoice Range dari tombol SAVE detail invoice.
     *
     * Catatan #9 (jawaban klien: "Hanya tanggal itu saja dan hanya invoice itu aja"): pilihan ini
     * hanya berlaku untuk invoice ini. contracts.invoice_date_preference (dipakai auto-generate
     * invoice) TIDAK lagi ditulis dari sini.
     * - contract_period: periode tampil = periode kontrak (override dihapus);
     * - first_service / contract_date / manual: periode dimulai tiap tanggal first service /
     *   tanggal kontrak / tanggal yang diketik user (Habitat 8 Des 2026: 3 Nov -> 3 Des s.d. 2 Jan);
     * - monthly: periode tampil = 1 s.d. akhir bulan Invoice Date.
     * Invoice Range TIDAK mengubah Invoice Date (Habitat 8 Des 2026); Invoice Date hanya berubah
     * dari isian Invoice Date. Hanya tampilan/printout; nilai sewa tidak dihitung ulang.
     */
    public function updateDatePreference(Request $request, $id)
    {
        $invoice = Invoice::findOrFail($id);

        if ($invoice->invoice_status !== Invoice::STATUS_DRAFT) {
            return response()->json(['success' => false, 'message' => 'Invoice Date dan Invoice Range hanya bisa diubah saat invoice masih draft.'], 422);
        }

        // 'end_of_month' = nilai lama dropdown untuk Monthly Range.
        if ($request->input('preference') === 'end_of_month') {
            $request->merge(['preference' => Invoice::RANGE_MODE_MONTHLY]);
        }

        $validator = Validator::make($request->all(), [
            'preference' => 'required|in:contract_period,first_service,contract_date,monthly,manual',
            'manual_date' => 'nullable|date',
            'anchor_day' => 'nullable|required_if:preference,manual|integer|between:1,31',
        ], [
            'preference.required' => 'Pilih Invoice Range.',
            'preference.in' => 'Invoice Range tidak dikenal.',
            'manual_date.date' => 'Invoice Date tidak valid.',
            'anchor_day.required_if' => 'Isi tanggal mulai periode (1-31) untuk Input Manual.',
            'anchor_day.integer' => 'Tanggal mulai periode harus angka 1-31.',
            'anchor_day.between' => 'Tanggal mulai periode harus angka 1-31.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $preference = $request->input('preference');
        $manualDate = $request->input('manual_date') ?? $request->input('custom_date');
        $contract = $invoice->contract ?: $invoice->contractById;

        $newDate = filled($manualDate) ? Carbon::parse($manualDate) : $invoice->invoice_date;
        if (! $newDate) {
            return response()->json(['success' => false, 'message' => 'Lengkapi Invoice Date.'], 422);
        }

        $anchorDay = null;
        if ($preference === Invoice::RANGE_MODE_MANUAL) {
            $anchorDay = (int) $request->input('anchor_day');
        } elseif (in_array($preference, [Invoice::RANGE_MODE_FIRST_SERVICE, Invoice::RANGE_MODE_CONTRACT_DATE], true)) {
            // Hanya membaca tanggal dari kontrak; preferensi kontrak tidak diubah.
            $anchorDate = $contract ? $contract->calculateInvoiceDate($preference, null, $invoice->invoice_date) : null;
            if (! $anchorDate) {
                return response()->json(['success' => false, 'message' => 'Tanggal '.($preference === Invoice::RANGE_MODE_FIRST_SERVICE ? 'First Service' : 'kontrak').' belum ada, periode tidak bisa ditentukan.'], 422);
            }
            $anchorDay = Carbon::parse($anchorDate)->day;
        }

        $newDate = Carbon::parse($newDate)->startOfDay();
        $oldDate = $invoice->invoice_date ? Carbon::parse($invoice->invoice_date)->startOfDay() : null;
        $dateChanged = ! $oldDate || ! $oldDate->equalTo($newDate);

        $invoice->invoice_range_mode = $preference === 'contract_period' ? null : $preference;
        $invoice->period_start_override = null;
        $invoice->period_end_override = null;

        if ($preference === Invoice::RANGE_MODE_MONTHLY) {
            $invoice->period_start_override = $newDate->copy()->startOfMonth()->toDateString();
            $invoice->period_end_override = $newDate->copy()->endOfMonth()->toDateString();
        } elseif ($anchorDay) {
            $range = $invoice->anchoredPeriodForDay($anchorDay);
            $invoice->period_start_override = $range['start']->toDateString();
            $invoice->period_end_override = $range['end']->toDateString();
        }

        if ($dateChanged) {
            $invoice->invoice_date = $newDate;

            // Due Date ikut bergeser hanya bila Invoice Date berubah.
            if ($contract) {
                $term = (int) ($contract->term_of_payment ?? 30);
                if ($term <= 0) {
                    $term = 30;
                }
                $invoice->due_date = $newDate->copy()->addDays($term);
            } elseif ($oldDate && $invoice->due_date) {
                $invoice->due_date = $newDate->copy()->addDays($oldDate->diffInDays(Carbon::parse($invoice->due_date)->startOfDay(), false));
            }
        }

        $invoice->save();

        $invoice->logActivity(
            'updated',
            'Invoice Range: '.$this->invoiceRangeModeLabel($invoice->invoice_range_mode)
                ."\nInvoice Date: ".$newDate->format('d/M/Y')
                ."\nInvoice Period: ".$invoice->periodRangeText(),
            Auth::id()
        );

        return response()->json([
            'success' => true,
            'message' => 'Invoice Date dan Invoice Range tersimpan.',
            'new_date' => $newDate->format('Y-m-d'),
            'range_mode' => $invoice->invoice_range_mode ?? 'contract_period',
            'period_text' => $invoice->periodRangeText(),
        ]);
    }

    private function invoiceRangeModeLabel(?string $mode): string
    {
        return [
            Invoice::RANGE_MODE_FIRST_SERVICE => 'First Service',
            Invoice::RANGE_MODE_CONTRACT_DATE => 'Contract Date',
            Invoice::RANGE_MODE_MONTHLY => 'Monthly Range',
            Invoice::RANGE_MODE_MANUAL => 'Input Manual',
        ][$mode] ?? 'Sesuai Periode Kontrak';
    }

    /**
     * Update rental detail price and recalculate invoice totals (AJAX)
     */
    public function updateRentalPrice(Request $request, Invoice $invoice, $rentalDetailId)
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Harga rental invoice mengikuti kontrak dan tidak dapat diedit dari invoice.',
        ], 403);
    }

    public function updateDiscount(Request $request, Invoice $invoice)
    {
        $request->validate([
            'discount_amount' => 'required|numeric|min:0',
        ]);

        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat diedit.',
            ], 403);
        }

        DB::beginTransaction();
        try {
            $subtotal = (float) $invoice->invoiceRentalDetails()->sum('total_price');
            $discountAmount = (float) $request->discount_amount;
            $taxPayload = $this->buildInvoiceTaxPayload(
                $invoice->customer,
                $subtotal,
                $discountAmount,
                $invoice->tax_code,
                $invoice->invoice_date,
                (bool) $invoice->ppn_exempt
            );

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_setting_id' => $taxPayload['tax_setting_id'],
                'tax_code' => $taxPayload['tax_code'],
                'tax_number' => $taxPayload['tax_number'],
                'npwp_number' => $taxPayload['npwp_number'],
                'tax_address' => $taxPayload['tax_address'],
                'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
                'tax_amount' => $taxPayload['tax_amount'],
                'total_amount' => $taxPayload['grand_total'],
                'grand_total' => $taxPayload['grand_total'],
                'outstanding' => max($taxPayload['grand_total'] - ($invoice->total_paid ?? 0), 0),
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Discount updated successfully',
                'subtotal' => $invoice->subtotal,
                'formatted_subtotal' => number_format($invoice->subtotal, 0, ',', '.'),
                'discount_amount' => $invoice->discount_amount,
                'formatted_discount' => number_format($invoice->discount_amount, 0, ',', '.'),
                'subtotal_after_discount' => $invoice->subtotal_after_discount,
                'formatted_subtotal_after_discount' => number_format($invoice->subtotal_after_discount, 0, ',', '.'),
                'tax_amount' => $invoice->tax_amount,
                'formatted_tax' => number_format($invoice->tax_amount, 0, ',', '.'),
                'show_tax' => $taxPayload['tax_amount'] > 0 || ($taxPayload['finance_tax_code']?->hasZeroTaxPrint() ?? false),
                'tax_label' => ($taxPayload['finance_tax_code']?->hasZeroTaxPrint() ?? false) ? 'PPN (0%)' : 'PPN',
                'show_discount' => (float) $invoice->discount_amount > 0,
                'grand_total' => $invoice->grand_total,
                'formatted_grand_total' => number_format($invoice->grand_total, 0, ',', '.'),
                'outstanding' => $invoice->outstanding,
                'formatted_outstanding' => number_format($invoice->outstanding, 0, ',', '.'),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update discount: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Set the discount on one rental line. The invoice header discount is then
     * re-derived as the sum of its lines, so the print template, tax figures
     * and every report that reads invoices.discount_amount stay correct.
     */
    public function updateRentalDiscount(Request $request, Invoice $invoice, InvoiceRentalDetail $rentalDetail)
    {
        $request->validate([
            'discount_amount' => 'required|numeric|min:0',
        ]);

        if ($rentalDetail->invoice_id !== $invoice->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Rental ini bukan milik invoice tersebut.',
            ], 404);
        }

        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat diedit.',
            ], 403);
        }

        $discountAmount = round((float) $request->discount_amount, 2);
        $lineTotal = round((float) $rentalDetail->total_price, 2);

        if ($discountAmount > $lineTotal) {
            return response()->json([
                'status' => 'error',
                'message' => 'Diskon tidak boleh melebihi total baris ini ('.currency_symbol().' '.number_format($lineTotal, 0, ',', '.').').',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $rentalDetail->update([
                'discount_amount' => $discountAmount,
                'updated_by' => Auth::id(),
            ]);

            $invoice->load('invoiceRentalDetails');

            $subtotal = $this->calculateInvoiceSubtotal($invoice);
            $totalDiscount = round((float) $invoice->invoiceRentalDetails->sum('discount_amount'), 2);

            $taxPayload = $this->buildInvoiceTaxPayload(
                $invoice->customer,
                $subtotal,
                $totalDiscount,
                $invoice->tax_code,
                $invoice->invoice_date,
                (bool) $invoice->ppn_exempt
            );

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $totalDiscount,
                'tax_setting_id' => $taxPayload['tax_setting_id'],
                'tax_code' => $taxPayload['tax_code'],
                'tax_number' => $taxPayload['tax_number'],
                'npwp_number' => $taxPayload['npwp_number'],
                'tax_address' => $taxPayload['tax_address'],
                'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
                'tax_amount' => $taxPayload['tax_amount'],
                'total_amount' => $taxPayload['grand_total'],
                'grand_total' => $taxPayload['grand_total'],
                'outstanding' => max($taxPayload['grand_total'] - ($invoice->total_paid ?? 0), 0),
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Diskon rental berhasil diperbarui.',
                'rental_detail_id' => $rentalDetail->id,
                'line_discount' => $discountAmount,
                'formatted_line_discount' => number_format($discountAmount, 0, ',', '.'),
                'line_net_total' => max($lineTotal - $discountAmount, 0),
                'formatted_line_net_total' => number_format(max($lineTotal - $discountAmount, 0), 0, ',', '.'),
                // Every line, not just the edited one: the browser may be showing
                // values that no longer match the database, and a stale figure on
                // screen reads as a discount that was never actually saved.
                'lines' => $invoice->invoiceRentalDetails->map(fn (InvoiceRentalDetail $line) => [
                    'id' => $line->id,
                    'discount_amount' => (float) $line->discount_amount,
                    'formatted_discount' => number_format((float) $line->discount_amount, 0, ',', '.'),
                    'net_total' => $line->net_total,
                    'formatted_net_total' => number_format($line->net_total, 0, ',', '.'),
                ])->values(),
                'subtotal' => $invoice->subtotal,
                'formatted_subtotal' => number_format($invoice->subtotal, 0, ',', '.'),
                'discount_amount' => $invoice->discount_amount,
                'formatted_discount' => number_format($invoice->discount_amount, 0, ',', '.'),
                'subtotal_after_discount' => $invoice->subtotal_after_discount,
                'formatted_subtotal_after_discount' => number_format($invoice->subtotal_after_discount, 0, ',', '.'),
                'tax_amount' => $invoice->tax_amount,
                'formatted_tax' => number_format($invoice->tax_amount, 0, ',', '.'),
                'show_tax' => $taxPayload['tax_amount'] > 0 || ($taxPayload['finance_tax_code']?->hasZeroTaxPrint() ?? false),
                'tax_label' => ($taxPayload['finance_tax_code']?->hasZeroTaxPrint() ?? false) ? 'PPN (0%)' : 'PPN',
                'show_discount' => (float) $invoice->discount_amount > 0,
                'grand_total' => $invoice->grand_total,
                'formatted_grand_total' => number_format($invoice->grand_total, 0, ',', '.'),
                'outstanding' => $invoice->outstanding,
                'formatted_outstanding' => number_format($invoice->outstanding, 0, ',', '.'),
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memperbarui diskon rental: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Item 10 (Des 2026): live preview of the Rental-tab discounts while the user
     * types. Computes in memory exactly what updateRentalDiscount() would store
     * (subtotal, sum of line discounts, PPN via buildInvoiceTaxPayload, grand total)
     * and returns the same totals payload, but never writes anything: the
     * discounts are only persisted by the SAVE button.
     *
     * Request: discounts[<rental_detail_id>] = amount (only the edited lines;
     * the other lines keep their stored discount).
     */
    public function previewRentalDiscounts(Request $request, Invoice $invoice)
    {
        $request->validate([
            'discounts' => 'nullable|array',
            'discounts.*' => 'nullable|numeric|min:0',
        ]);

        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat diedit.',
            ], 403);
        }

        $pending = collect($request->input('discounts', []))
            ->mapWithKeys(fn ($amount, $id) => [(int) $id => round((float) ($amount ?? 0), 2)]);

        $lines = $invoice->invoiceRentalDetails()->get();

        $unknownIds = $pending->keys()->diff($lines->pluck('id')->map(fn ($id) => (int) $id));
        if ($unknownIds->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Rental ini bukan milik invoice tersebut.',
            ], 404);
        }

        foreach ($lines as $line) {
            if (! $pending->has((int) $line->id)) {
                continue;
            }

            $amount = $pending->get((int) $line->id);
            $lineTotal = round((float) $line->total_price, 2);

            if ($amount > $lineTotal) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Diskon tidak boleh melebihi total baris ini ('.currency_symbol().' '.number_format($lineTotal, 0, ',', '.').').',
                    'rental_detail_id' => $line->id,
                ], 422);
            }

            // In memory only; the models are never saved here.
            $line->discount_amount = $amount;
        }

        $subtotal = $this->calculateInvoiceSubtotal($invoice);
        $totalDiscount = round((float) $lines->sum(fn ($line) => (float) $line->discount_amount), 2);

        $taxPayload = $this->buildInvoiceTaxPayload(
            $invoice->customer,
            $subtotal,
            $totalDiscount,
            $invoice->tax_code,
            $invoice->invoice_date,
            (bool) $invoice->ppn_exempt
        );

        $grandTotal = (float) $taxPayload['grand_total'];
        // Potongan DP saat ini; dihitung ulang setelah diskon disimpan.
        $outstanding = max($grandTotal - (float) ($invoice->total_paid ?? 0) - min((float) $invoice->dp_applied, $grandTotal), 0);
        $zeroTaxPrint = $taxPayload['finance_tax_code']?->hasZeroTaxPrint() ?? false;

        return response()->json([
            'status' => 'success',
            'preview' => true,
            'lines' => $lines->map(fn (InvoiceRentalDetail $line) => [
                'id' => $line->id,
                'discount_amount' => (float) $line->discount_amount,
                'formatted_discount' => number_format((float) $line->discount_amount, 0, ',', '.'),
                'net_total' => $line->net_total,
                'formatted_net_total' => number_format($line->net_total, 0, ',', '.'),
            ])->values(),
            'subtotal' => $subtotal,
            'formatted_subtotal' => number_format($subtotal, 0, ',', '.'),
            'discount_amount' => $totalDiscount,
            'formatted_discount' => number_format($totalDiscount, 0, ',', '.'),
            'subtotal_after_discount' => $taxPayload['subtotal_after_discount'],
            'formatted_subtotal_after_discount' => number_format($taxPayload['subtotal_after_discount'], 0, ',', '.'),
            'tax_amount' => $taxPayload['tax_amount'],
            'formatted_tax' => number_format($taxPayload['tax_amount'], 0, ',', '.'),
            'show_tax' => $taxPayload['tax_amount'] > 0 || $zeroTaxPrint,
            'tax_label' => $zeroTaxPrint ? 'PPN (0%)' : 'PPN',
            'show_discount' => $totalDiscount > 0,
            'grand_total' => $grandTotal,
            'formatted_grand_total' => number_format($grandTotal, 0, ',', '.'),
            'outstanding' => $outstanding,
            'formatted_outstanding' => number_format($outstanding, 0, ',', '.'),
        ]);
    }

    public function regenerate(Invoice $invoice)
    {
        $context = $this->resolveInvoiceRegenerationContext($invoice);

        if (! $context['can_regenerate']) {
            return response()->json([
                'success' => false,
                'message' => $context['message'] ?? 'Invoice ini tidak bisa diregenerate.',
            ], 422);
        }

        try {
            if ($context['type'] === 'billing_group') {
                $result = app(\App\Services\Finance\BillingGroupService::class)
                    ->autoGenerateInvoiceWhenJobsCompleted(
                        $context['billing_group_id'],
                        $context['billing_date'] ?? null,
                        $invoice
                    );
            } else {
                $result = $invoice->periodGenerator()
                    ->autoGenerateInvoiceForRentalPeriod(
                        $context['contract_id'],
                        $context['rental_period'],
                        $context['period_start'],
                        $context['period_end']
                    );
            }

            if (! $result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Regenerate invoice gagal.',
                    'data' => $result,
                ], 422);
            }

            $newInvoice = $result['invoice']->load(['customer', 'contract', 'billingGroup']);

            $invoice->invoiceActivities()->create([
                'activity_type' => 'updated',
                'notes' => 'Invoice regenerated to '.($newInvoice->invoice_number ?? 'new invoice'),
                'created_by' => Auth::id(),
            ]);

            $newInvoice->invoiceActivities()->create([
                'activity_type' => 'created',
                'notes' => 'Invoice regenerated from cancelled invoice '.$invoice->invoice_number,
                'created_by' => Auth::id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Invoice berhasil diregenerate menjadi '.$newInvoice->invoice_number,
                'data' => [
                    'invoice_id' => $newInvoice->id,
                    'invoice_number' => $newInvoice->invoice_number,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error regenerate invoice: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update additional notes (AJAX)
     */
    public function updateNotes(Request $request, Invoice $invoice)
    {
        $request->validate([
            'additional_notes' => 'nullable|string|max:1000',
        ]);

        // Only allow update if invoice is draft
        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat diedit.',
            ], 403);
        }

        $invoice->update([
            'additional_notes' => $request->additional_notes,
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Notes updated successfully',
        ]);
    }

    /**
     * Update invoice internal notes (AJAX)
     */
    public function updateInternalNotes(Request $request, Invoice $invoice)
    {
        // Only allow editing draft invoices
        if ($invoice->invoice_status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya invoice dengan status Draft yang dapat diedit.',
            ], 403);
        }

        $request->validate([
            'internal_notes' => 'nullable|string',
        ]);

        $invoice->update([
            'internal_notes' => $request->internal_notes,
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Internal notes updated successfully',
        ]);
    }

    private function generateStandardInvoiceNumber(?Contract $contract = null, ?BillingGroup $billingGroup = null): string
    {
        return app(DocumentNumberService::class)->generateInvoiceNumber($billingGroup, $contract?->id, Auth::user()?->branch_id);
    }

    private function resolveInvoiceRegenerationContext(Invoice $invoice): array
    {
        if ($invoice->invoice_status !== Invoice::STATUS_CANCELLED) {
            return [
                'can_regenerate' => false,
                'message' => 'Hanya invoice berstatus cancelled yang bisa diregenerate.',
            ];
        }

        // QA 25 Nov 2026: tombol Generate di detail invoice tidak berbuat apa-apa. Invoice periode
        // kontrak (dibuat InvoiceGenerationService) yang kebetulan punya billing group dikirim ke
        // jalur billing group, yang menolak "belum semua job selesai" (prod: JKT-INV/26-11/0002).
        // Invoice berperiode dibuat ulang lewat generator yang membuatnya, sama seperti tombol
        // Regenerate di daftar invoice; jalur billing group hanya untuk invoice tanpa periode.
        $isRentalPeriodInvoice = $invoice->contract && ! empty($invoice->period_invoice);

        if ($invoice->billing_group_id && ! $isRentalPeriodInvoice) {
            $invoiceDate = $invoice->invoice_date ? Carbon::parse($invoice->invoice_date) : now();
            $existingInvoice = Invoice::where('billing_group_id', $invoice->billing_group_id)
                ->where('id', '!=', $invoice->id)
                ->where('invoice_status', '!=', Invoice::STATUS_CANCELLED)
                ->whereMonth('invoice_date', $invoiceDate->month)
                ->whereYear('invoice_date', $invoiceDate->year)
                ->first();

            if ($existingInvoice) {
                return [
                    'can_regenerate' => false,
                    'message' => 'Invoice pengganti sudah ada: '.$existingInvoice->invoice_number,
                ];
            }

            return [
                'can_regenerate' => true,
                'type' => 'billing_group',
                'billing_group_id' => $invoice->billing_group_id,
                'billing_date' => $invoiceDate,
            ];
        }

        $contract = $invoice->contract;
        if (! $contract || empty($invoice->period_invoice)) {
            return [
                'can_regenerate' => false,
                'message' => 'Regenerate hanya tersedia untuk invoice otomatis yang punya billing group atau periode invoice.',
            ];
        }

        $period = collect($invoice->periodGenerator()->getRentalPeriodsForContract($contract->id))
            ->firstWhere('rental_period', $invoice->period_invoice);

        if (! $period || empty($period['period_start']) || empty($period['period_end'])) {
            return [
                'can_regenerate' => false,
                'message' => 'Periode invoice tidak bisa dipetakan ulang untuk regenerate.',
            ];
        }

        $existingInvoice = Invoice::where(function ($query) use ($contract, $invoice) {
            $query->where('contract_id', $contract->id)
                ->orWhere('contract_number', $invoice->contract_number);
        })
            ->where('id', '!=', $invoice->id)
            ->where('invoice_status', '!=', Invoice::STATUS_CANCELLED)
            ->where('period_invoice', $invoice->period_invoice)
            // Kontrak multi billing group punya satu invoice per billing group per periode.
            ->when($invoice->billing_group_id, fn ($query) => $query->where('billing_group_id', $invoice->billing_group_id))
            ->first();

        if ($existingInvoice) {
            return [
                'can_regenerate' => false,
                'message' => 'Invoice pengganti sudah ada: '.$existingInvoice->invoice_number,
            ];
        }

        return [
            'can_regenerate' => true,
            'type' => 'rental_period',
            'contract_id' => $contract->id,
            'rental_period' => $invoice->period_invoice,
            'period_start' => Carbon::parse($period['period_start']),
            'period_end' => Carbon::parse($period['period_end']),
        ];
    }
}
