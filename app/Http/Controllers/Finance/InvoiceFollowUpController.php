<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Http\Traits\ColumnFilterTrait;
use App\Models\Contract;
use App\Models\Finance\InvoiceFollowUp;
use App\Models\Finance\Invoice;
use App\Models\MasterOption;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class InvoiceFollowUpController extends Controller
{
    use AccessControlFilterTrait, ColumnFilterTrait;

    /** Batas jumlah invoice yang ditampilkan per pencarian. */
    private const SEARCH_LIMIT = 200;

    /**
     * Catatan #31: menu "Invoice - Follow Up" = halaman pencarian. Cari nama customer atau nomor
     * invoice; hasilnya kontrak yang masih punya invoice OUTSTANDING (lihat
     * Invoice::scopeOutstandingForFollowUp) beserta PIC kontrak, detail invoice, umur invoice, dan
     * di bawahnya form Invoice Follow Up (partial yang sama dengan tab Activities detail invoice).
     * Daftar CRUD lama pindah ke history().
     */
    public function index(Request $request)
    {
        $customerSearch = trim((string) $request->input('customer'));
        $invoiceSearch = trim((string) $request->input('invoice_number'));
        // Tim 8 Des 2026: "Umur Invoice" = tampilkan invoice yang umurnya >= N hari.
        $minAge = max(0, (int) $request->input('min_age'));
        // Training 9 Des 2026: pilih saran = satu customer/marketing persis; ketik bebas = LIKE.
        $customerId = (int) $request->input('customer_id');
        $marketingSearch = trim((string) $request->input('marketing'));
        $marketingId = (int) $request->input('marketing_id');
        $hasSearch = $customerSearch !== '' || $invoiceSearch !== '' || $minAge > 0 || $marketingSearch !== '';

        $groups = collect();
        $invoiceChoices = [];
        $truncated = false;

        if ($hasSearch) {
            $query = Invoice::query()
                ->outstandingForFollowUp()
                ->with([
                    'customer:id,name',
                    'billingGroup',
                    'contract.customer:id,name',
                    'contract.marketing:id,name',
                    'contract.customer.customerContacts',
                    'customer.customerContacts',
                    'contract.customerSigning1',
                    'contract.customerSigning2',
                    'contract.customerSigning3',
                    'contract.customerSigning4',
                    'invoiceFollowUps' => fn ($q) => $q->orderByDesc('follow_up_date')->orderByDesc('id'),
                    'invoiceFollowUps.feedbackOption',
                ]);

            if ($customerId > 0) {
                $query->where('customer_id', $customerId);
            } elseif ($customerSearch !== '') {
                $query->whereHas('customer', fn ($q) => $q->where('name', 'like', '%'.$customerSearch.'%'));
            }

            if ($marketingId > 0) {
                $query->whereHas('contract', fn ($q) => $q->where('marketing_id', $marketingId));
            } elseif ($marketingSearch !== '') {
                $query->whereHas('contract.marketing', fn ($q) => $q->where('name', 'like', '%'.$marketingSearch.'%'));
            }

            if ($invoiceSearch !== '') {
                $query->where('invoice_number', 'like', '%'.$invoiceSearch.'%');
            }

            if ($minAge > 0) {
                // Sama dengan Invoice::agingStartDate(): dari Diterima Pada, selain itu Invoice Date.
                $query->whereRaw('COALESCE(DATE(pada), invoice_date) <= ?', [now()->startOfDay()->subDays($minAge)->toDateString()]);
            }

            // Hirarki data sama dengan daftar invoice: invoice milik user yang boleh dilihat atau
            // kontraknya (pembuat/marketing), plus cabang dari Hirarki Data tipe Branch.
            $this->applyContractRelatedAccessControlFilter($query, Auth::user(), 'contract', 'created_by', true);

            $invoices = $query->orderBy('contract_number')->orderBy('invoice_date')->orderBy('id')
                ->limit(self::SEARCH_LIMIT + 1)
                ->get();

            $truncated = $invoices->count() > self::SEARCH_LIMIT;
            $invoices = $invoices->take(self::SEARCH_LIMIT);

            $groups = self::groupOutstandingInvoices($invoices, User::currentCanSeePicInfo());
            if ($marketingSearch !== '') {
                // Pencarian per marketing: kelompokkan kartu kontrak per nama marketing.
                $groups = $groups->sortBy('marketing_name', SORT_NATURAL | SORT_FLAG_CASE)->values();
            }
            $invoiceChoices = $invoices->map(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'label' => $invoice->invoice_number.' - '.($invoice->customer->name ?? '-')
                    .' - sisa '.currency_symbol().' '.number_format((float) $invoice->remaining_for_follow_up, 0, ',', '.'),
                'received_by' => $invoice->diterima_oleh,
            ])->values()->all();
        }

        // Mas Roy 8 Des 2026: pencarian kosong karena belum ada invoice outstanding sama sekali
        // (semua invoice di prod masih Draft). Bedakan "tidak cocok" dari "belum ada".
        $outstandingTotal = $this->outstandingQuery()->count();

        $feedbackOptions = InvoiceFollowUp::feedbackOptions();
        $canCreateFollowUp = (bool) (Auth::user()?->canPerform('finance.invoice-follow-ups.create')
            || Auth::user()?->canPerform('invoice-follow-ups.create'));

        return view('finance.invoice-follow-ups.search', compact(
            'customerSearch', 'invoiceSearch', 'minAge', 'hasSearch', 'customerId', 'marketingSearch', 'marketingId', 'groups', 'invoiceChoices', 'truncated', 'feedbackOptions', 'canCreateFollowUp',
            'outstandingTotal'
        ));
    }

    /**
     * Mas Roy 8 Des 2026: saran nama customer / nomor invoice saat mengetik (min. 2 huruf), hanya
     * dari invoice outstanding yang boleh dilihat user.
     */
    public function suggest(Request $request)
    {
        $term = trim((string) $request->input('q'));
        $field = in_array($request->input('field'), ['invoice_number', 'marketing'], true) ? $request->input('field') : 'customer';

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }

        $query = $this->outstandingQuery();

        if ($field === 'invoice_number') {
            $values = $query->where('invoice_number', 'like', '%'.$term.'%')
                ->orderBy('invoice_number')
                ->limit(10)
                ->pluck('invoice_number');

            return response()->json(['data' => $values->filter()->unique()->values()]);
        }

        // Training 9 Des 2026: saran berisi jumlah invoice outstanding, mis. "Artha Graha (3 invoice)".
        if ($field === 'marketing') {
            $rows = $query->whereHas('contract.marketing', fn ($q) => $q->where('name', 'like', '%'.$term.'%'))
                ->with('contract.marketing:id,name')
                ->get(['id', 'customer_id', 'contract_number']);
            $data = $rows->groupBy(fn (Invoice $invoice) => $invoice->contract?->marketing_id)
                ->map(fn (Collection $invoices) => [
                    'id' => $invoices->first()->contract->marketing->id,
                    'value' => $invoices->first()->contract->marketing->name,
                    'label' => $invoices->first()->contract->marketing->name
                        .' ('.$invoices->pluck('customer_id')->unique()->count().' customer, '.$invoices->count().' invoice)',
                ])
                ->sortBy('value', SORT_NATURAL | SORT_FLAG_CASE)
                ->take(10)
                ->values();

            return response()->json(['data' => $data]);
        }

        $counts = $query->whereNotNull('customer_id')
            ->selectRaw('customer_id, COUNT(*) AS total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');
        $data = \App\Models\Customer::query()
            ->whereIn('id', $counts->keys())
            ->where('name', 'like', '%'.$term.'%')
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name'])
            ->map(fn ($customer) => [
                'id' => $customer->id,
                'value' => $customer->name,
                'label' => $customer->name.' ('.$counts[$customer->id].' invoice)',
            ]);

        return response()->json(['data' => $data]);
    }

    /** Invoice outstanding yang boleh dilihat user (hirarki data sama dengan daftar invoice). */
    private function outstandingQuery()
    {
        $query = Invoice::query()->outstandingForFollowUp();
        $this->applyContractRelatedAccessControlFilter($query, Auth::user(), 'contract', 'created_by', true);

        return $query;
    }

    /**
     * Kelompokkan invoice outstanding per kontrak: PIC kontrak (TTD Customer 1-4, kontak customer
     * lain, PIC Billing Group; email/telepon disamarkan tanpa izin "PIC Info"), daftar invoice, dan
     * umur invoice.
     */
    public static function groupOutstandingInvoices(Collection $invoices, bool $canSeePicInfo, $today = null): Collection
    {
        return $invoices
            ->groupBy(fn (Invoice $invoice) => $invoice->contract_number ?: '__no_contract__')
            ->map(function (Collection $contractInvoices, $key) use ($canSeePicInfo, $today) {
                $first = $contractInvoices->first();
                $contract = $first->contract;

                return [
                    'contract_number' => $key === '__no_contract__' ? null : $key,
                    'contract' => $contract,
                    'customer_name' => $first->customer->name ?? $contract?->customer?->name ?? '-',
                    'marketing_name' => $contract?->marketing?->name ?? '-',
                    'pics' => self::contractPicRows($contract, $contractInvoices, $canSeePicInfo),
                    'total_remaining' => $contractInvoices->sum(fn (Invoice $invoice) => (float) $invoice->remaining_for_follow_up),
                    'invoices' => $contractInvoices->map(fn (Invoice $invoice) => [
                        'invoice' => $invoice,
                        'remaining' => (float) $invoice->remaining_for_follow_up,
                        'aging' => $invoice->agingSummary($today),
                        'last_follow_up' => $invoice->invoiceFollowUps->first(),
                    ])->values(),
                ];
            })
            ->values();
    }

    /**
     * @return array<int, array{role: string, name: string, position: ?string, email: ?string, phone: ?string}>
     */
    private static function contractPicRows(?Contract $contract, Collection $invoices, bool $canSeePicInfo): array
    {
        $mask = fn ($value) => blank($value) ? null : ($canSeePicInfo ? $value : User::PIC_INFO_HIDDEN_LABEL);
        $rows = [];

        if ($contract) {
            foreach ([1, 2, 3, 4] as $index) {
                $signer = $contract->{'customerSigning'.$index};
                if (! $signer) {
                    continue;
                }
                $rows[] = [
                    'role' => 'TTD Customer '.$index,
                    'name' => trim(($signer->salutation ? $signer->salutation.' ' : '').$signer->name),
                    'position' => $signer->position,
                    'email' => $mask($signer->email),
                    'phone' => $mask($signer->phone),
                ];
            }

        }

        // Tim 8 Des 2026: semua kontak customer ikut (TEST AT Indonesia: Bu Ellyn bukan penanda
        // tangan kontrak, jadi dulu tak muncul). PIC Service tidak dipakai untuk follow up (Pak Hengky).
        $customer = $contract?->customer ?? $invoices->first()?->customer;
        $listedSignerIds = $contract
            ? collect([1, 2, 3, 4])->map(fn ($index) => $contract->{'customer_signing_'.$index.'_id'})->filter()->all()
            : [];
        foreach ($customer?->customerContacts ?? [] as $contact) {
            if (in_array($contact->id, $listedSignerIds)) {
                continue;
            }
            $rows[] = [
                'role' => 'Kontak Customer',
                'name' => trim(($contact->salutation ? $contact->salutation.' ' : '').$contact->name),
                'position' => $contact->position,
                'email' => $mask($contact->email),
                'phone' => $mask($contact->phone),
            ];
        }

        // PIC finance dari Billing Group invoice (tanpa duplikat).
        $invoices->pluck('billingGroup')->filter()->unique('id')->each(function ($group) use (&$rows, $mask) {
            if (blank($group->pic_name) && blank($group->pic_email) && blank($group->pic_phone)) {
                return;
            }
            $rows[] = [
                'role' => 'PIC Billing Group'.(filled($group->billing_group_name ?? null) ? ' ('.$group->billing_group_name.')' : ''),
                'name' => $group->pic_name ?: '-',
                'position' => null,
                'email' => $mask($group->pic_email),
                'phone' => $mask($group->pic_phone),
            ];
        });

        return $rows;
    }

    /**
     * Daftar CRUD lama Invoice Follow Up (dulu halaman menu). Tetap bisa dibuka lewat tombol
     * "Riwayat Follow Up" di halaman pencarian.
     */
    public function history(Request $request)
    {
        $query = InvoiceFollowUp::with(['invoice:id,invoice_number,customer_id', 'invoice.customer:id,name', 'creator:id,name', 'updater:id,name', 'feedbackOption']);

        // Apply per-column filters (table id: invoiceFollowUpsTable)
        try {
            // Capture flat structure filters
            $customFilters = [];
            if ($request->has('invoice_number')) $customFilters['invoice_number'] = $request->invoice_number; // Assuming you might want to filter by invoice number directly if needed, though relation handles it
            if ($request->has('customer_name')) $customFilters['customer_name'] = $request->customer_name;
            if ($request->has('follow_up_date')) $customFilters['follow_up_date'] = $request->follow_up_date;
            if ($request->has('follow_up_type')) $customFilters['follow_up_type'] = $request->follow_up_type;
            if ($request->has('status')) $customFilters['status'] = $request->status;
            if ($request->has('created_at')) $customFilters['created_at'] = $request->created_at;

            $this->applyColumnFilters($query, 'invoiceFollowUpsTable', [
                // 0 => checkbox
                1 => ['relation' => 'invoice', 'column' => 'invoice_number'],
                'invoice__invoice_number' => ['relation' => 'invoice', 'column' => 'invoice_number'],
                
                2 => ['relation' => 'invoice.customer', 'column' => 'name'],
                'invoice__customer__name' => ['relation' => 'invoice.customer', 'column' => 'name'],
                
                3 => ['column' => 'follow_up_date', 'type' => 'date'],
                'follow_up_date' => ['column' => 'follow_up_date', 'type' => 'date'],
                
                4 => ['column' => 'follow_up_type'],
                'follow_up_type' => ['column' => 'follow_up_type'],
                
                5 => ['column' => 'status'],
                'status' => ['column' => 'status'],
                
                6 => ['column' => 'created_at', 'type' => 'date'],
                'created_at' => ['column' => 'created_at', 'type' => 'date'],
            ], $customFilters);
        } catch (\Exception $e) {
            \Log::error('Error applying column filters in InvoiceFollowUpController', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }

        // Filter by invoice
        if ($request->filled('invoice_id') && !$request->has('filter')) {
            $query->where('invoice_id', $request->invoice_id);
        }

        // Filter by follow up type
        if ($request->filled('follow_up_type') && !$request->has('filter')) {
            $query->where('follow_up_type', $request->follow_up_type);
        }

        // Filter by status
        if ($request->filled('status') && !$request->has('filter')) {
            $query->where('status', $request->status);
        }

        // Filter by date range
        if ($request->filled('start_date') && $request->filled('end_date') && !$request->has('filter')) {
            $query->whereBetween('follow_up_date', [$request->start_date, $request->end_date]);
        }

        // Search
        if ($request->filled('search') && !$request->has('filter')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->whereHas('invoice', function($invoiceQuery) use ($search) {
                    $invoiceQuery->where('invoice_number', 'like', '%' . $search . '%')
                                 ->orWhereHas('customer', function($customerQuery) use ($search) {
                                     $customerQuery->where('name', 'like', '%' . $search . '%');
                                 });
                })->orWhere('notes', 'like', '%' . $search . '%');
            });
        }

        $followUps = $query->orderBy('follow_up_date', 'desc')->paginateStd(25);

        // Get filter options - optimized queries
        $invoices = Invoice::select('id', 'invoice_number', 'customer_id')
            ->with('customer:id,name')
            ->whereIn('invoice_status', ['draft', 'sent', 'overdue', 'approved', 'tax_approved'])
            ->get()
            ->map(function ($invoice) {
                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'customer_name' => $invoice->customer->name ?? 'N/A'
                ];
            });
        $followUpTypes = ['email', 'phone', 'visit', 'letter'];
        $statuses = ['pending', 'completed', 'cancelled'];

        return view('finance.invoice-follow-ups.index', compact('followUps', 'invoices', 'followUpTypes', 'statuses'));
    }

    public function create()
    {
        $invoices = Invoice::select('id', 'invoice_number', 'customer_id')
            ->with('customer:id,name')
            ->whereIn('invoice_status', ['draft', 'sent', 'overdue', 'approved', 'tax_approved'])
            ->get()
            ->map(function ($invoice) {
                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'customer_name' => $invoice->customer->name ?? 'N/A'
                ];
            });
        $followUpTypes = ['email', 'phone', 'visit', 'letter'];
        $statuses = ['pending', 'completed', 'cancelled'];

        return view('finance.invoice-follow-ups.create', compact('invoices', 'followUpTypes', 'statuses'));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invoice_id' => 'required|exists:invoices,id',
            'follow_up_date' => 'required|date',
            'follow_up_type' => 'required|in:email,phone,visit,letter',
            'notes' => 'required|string',
            'status' => 'required|in:pending,completed,cancelled',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        try {
            $followUp = InvoiceFollowUp::create([
                'invoice_id' => $request->invoice_id,
                'follow_up_date' => $request->follow_up_date,
                'follow_up_type' => $request->follow_up_type,
                'notes' => $request->notes,
                'status' => $request->status,
                'created_by' => auth()->id(),
            ]);

            $followUp->invoice?->logActivity(
                'updated',
                'Invoice follow up created' . "\n" . $this->formatFollowUpLogNotes($followUp),
                auth()->id()
            );

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice follow up created successfully.'
                ]);
            }

            return redirect()->route('finance.invoice-follow-ups.index')
                ->with('success', 'Invoice follow up created successfully.');
        } catch (\Exception $e) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error creating invoice follow up: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->back()
                ->with('error', 'Error creating invoice follow up: ' . $e->getMessage())
                ->withInput();
        }
    }

    public function show($id)
    {
        try {
            $followUp = InvoiceFollowUp::with(['invoice.customer', 'creator', 'updater', 'feedbackOption'])
                ->findOrFail($id);

            if (request()->ajax()) {
                return response()->json([
                    'success' => true,
                    'data' => array_merge($followUp->toArray(), [
                        'history_type_label' => $followUp->history_type_label,
                        'feedback_label' => $followUp->feedback_label,
                        'target_date_label' => optional($followUp->target_date)->format('d/M/Y'),
                    ]),
                ]);
            }

            return view('finance.invoice-follow-ups.show', compact('followUp'));
        } catch (\Exception $e) {
            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error loading follow up data: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->back()->with('error', 'Error loading follow up data');
        }
    }

    public function edit($id)
    {
        $followUp = InvoiceFollowUp::with(['invoice.customer'])->findOrFail($id);
        
        if (request()->ajax()) {
            return response()->json([
                'success' => true,
                'data' => $followUp
            ]);
        }

        $invoices = Invoice::select('id', 'invoice_number', 'customer_id')
            ->with('customer:id,name')
            ->whereIn('invoice_status', ['draft', 'sent', 'overdue', 'approved', 'tax_approved'])
            ->get()
            ->map(function ($invoice) {
                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'customer_name' => $invoice->customer->name ?? 'N/A'
                ];
            });
        $followUpTypes = ['email', 'phone', 'visit', 'letter'];
        $statuses = ['pending', 'completed', 'cancelled'];

        return view('finance.invoice-follow-ups.edit', compact('followUp', 'invoices', 'followUpTypes', 'statuses'));
    }

    public function update(Request $request, $id)
    {
        $followUp = InvoiceFollowUp::findOrFail($id);


        $validator = Validator::make($request->all(), [
            'invoice_id' => 'required|exists:invoices,id',
            'follow_up_date' => 'required|date',
            // Follow up dari form baru (Catatan #30) tidak punya Tipe; dulu tak bisa di-edit.
            'follow_up_type' => 'nullable|in:email,phone,visit,letter',
            'notes' => 'required|string',
            'status' => 'required|in:pending,completed,cancelled',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        try {
            $oldNotes = $this->formatFollowUpLogNotes($followUp);

            $followUp->update([
                'invoice_id' => $request->invoice_id,
                'follow_up_date' => $request->follow_up_date,
                'follow_up_type' => $request->filled('follow_up_type') ? $request->follow_up_type : null,
                'notes' => $request->notes,
                'status' => $request->status,
                'updated_by' => auth()->id(),
            ]);

            $followUp->refresh();
            $followUp->invoice?->logActivity(
                'updated',
                "Invoice follow up updated\nBefore:\n{$oldNotes}\nAfter:\n" . $this->formatFollowUpLogNotes($followUp),
                auth()->id()
            );

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice follow up updated successfully.'
                ]);
            }

            return redirect()->route('finance.invoice-follow-ups.index')
                ->with('success', 'Invoice follow up updated successfully.');
        } catch (\Exception $e) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error updating invoice follow up: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->back()
                ->with('error', 'Error updating invoice follow up: ' . $e->getMessage())
                ->withInput();
        }
    }

    public function destroy($id)
    {
        try {
            $followUp = InvoiceFollowUp::findOrFail($id);
            $followUp->delete(); // Soft delete

            return redirect()->route('finance.invoice-follow-ups.index')
                ->with('success', 'Invoice follow up deleted successfully.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Error deleting invoice follow up: ' . $e->getMessage());
        }
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:invoice_follow_ups,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid data provided',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $count = InvoiceFollowUp::whereIn('id', $request->ids)->delete(); // Soft delete
            
            return response()->json([
                'success' => true,
                'message' => "Successfully deleted {$count} record(s)",
                'count' => $count
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error deleting records: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getInvoiceFollowUps($invoiceId)
    {
        $followUps = InvoiceFollowUp::with(['creator', 'updater'])
            ->where('invoice_id', $invoiceId)
            ->orderBy('follow_up_date', 'desc')
            ->get();

        return response()->json($followUps);
    }

    public function createForInvoice($invoiceId)
    {
        $invoice = Invoice::findOrFail($invoiceId);
        $followUpTypes = ['email', 'phone', 'visit', 'letter'];
        $statuses = ['pending', 'completed', 'cancelled'];

        return view('finance.invoice-follow-ups.create-for-invoice', compact('invoice', 'followUpTypes', 'statuses'));
    }

    /**
     * Simpan follow up untuk satu invoice.
     *
     * Catatan #30/#31: dipakai form "Invoice Follow Up" (modal tab Activities dan halaman menu
     * Invoice - Follow Up) dengan isian Tanggal Follow Up, Diterima Oleh, Feedback (Master Option
     * "Invoice Follow Up Feedback"), Aktivitas dan Target Date; balasan JSON untuk modal.
     * Form lama create-for-invoice (Tipe + Status) tetap diterima.
     */
    public function storeForInvoice(Request $request, $invoiceId)
    {
        $wantsJson = $request->expectsJson() || $request->ajax();
        $invoice = Invoice::find($invoiceId);

        if (! $invoice) {
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'Invoice tidak ditemukan.'], 404);
            }
            abort(404);
        }

        $feedbackMasterOptionId = MasterOption::where('name', InvoiceFollowUp::FEEDBACK_MASTER_OPTION)->value('id');

        $validator = Validator::make($request->all(), [
            'follow_up_date' => 'required|date',
            'received_by' => 'nullable|string|max:255',
            'feedback_option_id' => [
                'nullable',
                'integer',
                Rule::exists('option_details', 'id')->where(function ($query) use ($feedbackMasterOptionId) {
                    $query->where('master_option_id', $feedbackMasterOptionId ?? 0)->whereNull('deleted_at');
                }),
            ],
            'notes' => 'required|string',
            'target_date' => 'nullable|date|after_or_equal:follow_up_date',
            'follow_up_type' => 'nullable|in:email,phone,visit,letter',
            'status' => 'nullable|in:pending,completed,cancelled',
        ], [
            'follow_up_date.required' => 'Tanggal Follow Up wajib diisi.',
            'follow_up_date.date' => 'Tanggal Follow Up tidak valid.',
            'received_by.max' => 'Diterima Oleh maksimal 255 karakter.',
            'feedback_option_id.exists' => 'Feedback tidak ada di Master Option "Invoice Follow Up Feedback".',
            'feedback_option_id.integer' => 'Feedback tidak valid.',
            'notes.required' => 'Aktivitas wajib diisi.',
            'target_date.date' => 'Target Date tidak valid.',
            'target_date.after_or_equal' => 'Target Date tidak boleh sebelum Tanggal Follow Up.',
        ]);

        if ($validator->fails()) {
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        try {
            $values = [
                'invoice_id' => $invoice->id,
                'follow_up_date' => $request->follow_up_date,
                'follow_up_type' => $request->filled('follow_up_type') ? $request->follow_up_type : null,
                'notes' => $request->notes,
                'status' => $request->filled('status') ? $request->status : 'pending',
                'created_by' => auth()->id(),
            ];

            $isLegacyForm = $request->filled('follow_up_type');
            if (! $isLegacyForm) {
                $values['received_by'] = $request->filled('received_by') ? trim((string) $request->received_by) : null;
                $values['feedback_option_id'] = $request->filled('feedback_option_id') ? (int) $request->feedback_option_id : null;
                $values['target_date'] = $request->filled('target_date') ? $request->target_date : null;
            }

            $followUp = InvoiceFollowUp::create($values);

            // Form lama mencatat log aktivitas terpisah. Form baru tidak: baris follow up sendiri
            // sudah tampil di timeline tab Activities (dengan pembuat & waktunya), jadi log
            // tambahan hanya membuat entri ganda.
            if ($isLegacyForm) {
                $invoice->logActivity(
                    'updated',
                    'Invoice follow up created' . "\n" . $this->formatFollowUpLogNotes($followUp),
                    auth()->id()
                );
            }

            if ($wantsJson) {
                $followUp->refresh();

                return response()->json([
                    'success' => true,
                    'message' => 'Invoice Follow Up tersimpan.',
                    'data' => $followUp,
                    'timeline_item' => [
                        'title' => $followUp->isInvoiceFollowUpForm() ? 'Invoice Follow Up' : 'Follow Up - ' . $followUp->follow_up_type_label,
                        'notes' => $followUp->isInvoiceFollowUpForm() ? $followUp->timelineNotes() : $followUp->notes,
                        'performed_by' => auth()->user()->name ?? 'System',
                        'date' => optional($followUp->created_at)->format('d/M/Y'),
                        'datetime' => optional($followUp->created_at)->format('d/M/Y H:i'),
                    ],
                ]);
            }

            return redirect()->route('finance.invoices.show', $invoice->id)
                ->with('success', 'Invoice follow up created successfully.');
        } catch (\Exception $e) {
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal menyimpan follow up: ' . $e->getMessage(),
                ], 500);
            }

            return redirect()->back()
                ->with('error', 'Error creating invoice follow up: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Tim 8 Des 2026: tombol "Proses" di modal edit = follow up selesai, tercatat di Activities invoice.
     */
    public function process($id)
    {
        $created = $this->processFollowUp(InvoiceFollowUp::findOrFail($id));

        return response()->json([
            'success' => true,
            'message' => 'Follow up diproses: status Selesai.'.($created ? ' Follow up baru (Pending) dibuat.' : ''),
        ]);
    }

    /** Training 9 Des 2026: tombol Proses di header Riwayat Follow Up untuk banyak baris sekaligus. */
    public function bulkProcess(Request $request)
    {
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);

        $processed = 0;
        $created = 0;
        InvoiceFollowUp::whereIn('id', $request->ids)->where('status', '!=', 'completed')->get()
            ->each(function (InvoiceFollowUp $followUp) use (&$processed, &$created) {
                $processed++;
                $created += $this->processFollowUp($followUp) ? 1 : 0;
            });

        return response()->json([
            'success' => true,
            'message' => "{$processed} follow up diproses, {$created} follow up baru (Pending) dibuat.",
        ]);
    }

    /**
     * Training 9 Des 2026: Proses = baris ini Completed (tetap jadi riwayat) lalu otomatis dibuat
     * follow up baru berstatus Pending untuk invoice yang sama, sampai invoice Paid / lunas
     * (WA 14.16). Keduanya tercatat di Activities invoice. Mengembalikan follow up baru bila dibuat.
     */
    private function processFollowUp(InvoiceFollowUp $followUp): ?InvoiceFollowUp
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($followUp) {
            $followUp->update(['status' => 'completed', 'updated_by' => auth()->id()]);
            $invoice = $followUp->invoice;
            $invoice?->logActivity(
                'updated',
                "Invoice follow up diproses (selesai)\n".$this->formatFollowUpLogNotes($followUp->refresh()),
                auth()->id()
            );

            $stillOpen = $invoice
                && ! in_array($invoice->invoice_status, [Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true)
                && $invoice->remaining_for_follow_up > 0;
            if (! $stillOpen) {
                return null;
            }

            $next = InvoiceFollowUp::create([
                'invoice_id' => $invoice->id,
                'follow_up_date' => now()->toDateString(),
                'follow_up_type' => $followUp->follow_up_type,
                'notes' => '',
                'status' => 'pending',
                'created_by' => auth()->id(),
            ]);
            $invoice->logActivity(
                'updated',
                "Invoice follow up baru dibuat otomatis (Pending)\n".$this->formatFollowUpLogNotes($next),
                auth()->id()
            );

            return $next;
        });
    }

    private function formatFollowUpLogNotes(InvoiceFollowUp $followUp): string
    {
        return collect([
            'Date: ' . optional($followUp->follow_up_date)->format('d/M/Y'),
            'Type: ' . $followUp->follow_up_type_label,
            'Status: ' . ucfirst((string) $followUp->status),
            'Notes: ' . $followUp->notes,
        ])->filter()->implode("\n");
    }
}
