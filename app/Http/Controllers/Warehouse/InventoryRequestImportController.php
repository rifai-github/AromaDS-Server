<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InventoryRequest;
use App\Models\MasterProduct;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Services\Imports\SpreadsheetImportHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Bulk import Inventory Requests from CSV/Excel.
 *
 * Each spreadsheet row is one request item. Rows with the same request_group
 * become a single Inventory Request; blank request_group values are grouped by
 * branch + required_date + reason + notes. Imported requests start as draft,
 * matching the manual create flow.
 */
class InventoryRequestImportController extends Controller
{
    private const TEMPLATE_HEADERS = [
        'request_group',
        'branch_code',
        'branch_name',
        'required_date',
        'reason',
        'notes',
        'product_sku',
        'product_name',
        'quantity',
        'item_notes',
    ];

    public function template(Request $request)
    {
        $format = $request->query('format', 'xlsx');

        $sample = [
            ['', 'JKT', '', now()->addDays(7)->format('d M Y'), 'Restock kebutuhan service', 'Import contoh', 'REF-001', '', '10', 'Aroma lavender'],
            ['', 'JKT', '', now()->addDays(7)->format('d M Y'), 'Restock kebutuhan service', 'Import contoh', '', 'Dispenser Aroma X', '2', 'Unit tambahan'],
            ['', '', 'Bandung', now()->addDays(10)->format('d M Y'), 'Kebutuhan cabang', '', 'CLN-001', '', '5', ''],
        ];

        return SpreadsheetImportHelper::downloadTemplate(
            self::TEMPLATE_HEADERS,
            $sample,
            'template-import-inventory-request',
            $format
        );
    }

    public function preview(Request $request)
    {
        $request->validate(SpreadsheetImportHelper::validationRules());

        try {
            $rows = SpreadsheetImportHelper::parse($request->file('file'));
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $preview = [
            'total_rows' => count($rows),
            'new' => 0,
            'existing' => 0,
            'errors' => [],
            'preview_data' => [],
            'request_groups' => 0,
            'valid_request_groups' => 0,
            'invalid_request_groups' => 0,
        ];

        $groupSummaries = [];

        foreach ($rows as $index => $row) {
            $rowNo = $index + 2;
            $groupKey = $this->groupKey($row, $index);
            $groupSummaries[$groupKey] ??= [
                'label' => trim($row['request_group'] ?? '') ?: 'Auto group',
                'rows' => 0,
            ];
            $groupSummaries[$groupKey]['rows']++;

            if (count($preview['preview_data']) < 10) {
                $preview['preview_data'][] = [
                    'row' => $rowNo,
                    'group' => $groupSummaries[$groupKey]['label'],
                    'branch' => trim($row['branch_code'] ?? '') ?: trim($row['branch_name'] ?? '') ?: 'Default branch',
                    'product' => trim($row['product_sku'] ?? '') ?: trim($row['product_name'] ?? ''),
                    'quantity' => trim($row['quantity'] ?? ''),
                ];
            }
        }

        foreach ($this->groupRows($rows) as $group) {
            $validation = $this->validateGroup($group);
            if (empty($validation['errors'])) {
                $preview['valid_request_groups']++;

                continue;
            }

            $preview['invalid_request_groups']++;
            foreach ($validation['errors'] as $error) {
                $preview['errors'][] = "Baris {$error['row']}: {$error['error']}";
            }
        }

        $preview['request_groups'] = count($groupSummaries);
        $preview['new'] = $preview['valid_request_groups'];

        return response()->json(['status' => 'success', 'preview' => $preview]);
    }

    public function import(Request $request)
    {
        $request->validate(SpreadsheetImportHelper::validationRules());

        try {
            $rows = SpreadsheetImportHelper::parse($request->file('file'));
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $stats = [
            'total' => count($rows),
            'success' => 0,
            'failed' => 0,
            'requests_created' => 0,
            'errors' => [],
        ];

        $groups = $this->groupRows($rows);
        $userId = Auth::id();
        $documentNumberService = new DocumentNumberService;
        $validatedGroups = [];

        foreach ($groups as $group) {
            $validation = $this->validateGroup($group);

            if (! empty($validation['errors'])) {
                $stats['failed'] += count($group['rows']);
                array_push($stats['errors'], ...$validation['errors']);

                continue;
            }

            $validatedGroups[] = [
                'group' => $group,
                'validation' => $validation,
            ];
        }

        if (! empty($stats['errors'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Import dibatalkan. Perbaiki baris yang masih error sebelum mulai import.',
                'stats' => $stats,
            ], 422);
        }

        DB::beginTransaction();

        try {
            foreach ($validatedGroups as $validatedGroup) {
                $group = $validatedGroup['group'];
                $validation = $validatedGroup['validation'];
                $branch = $validation['branch'];
                $requestNumber = $documentNumberService->generate(
                    'inventory_request',
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    $branch->id
                );

                $inventoryRequest = InventoryRequest::create([
                    'request_number' => $requestNumber,
                    'warehouse_id' => null,
                    'branch_id' => $branch->id,
                    'request_date' => now(),
                    'required_date' => $validation['required_date']->format('Y-m-d'),
                    'priority' => 'medium',
                    'reason' => $validation['reason'],
                    'notes' => $validation['notes'] ?: $validation['reason'],
                    'status' => 'draft',
                    'requested_by' => $userId,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                foreach ($validation['items'] as $item) {
                    $inventoryRequest->items()->create([
                        'master_product_id' => $item['master_product_id'],
                        'quantity' => $item['quantity'],
                        'notes' => $item['notes'],
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ]);
                }

                // Tidak commit per grup: dulu commit di sini menutup transaksi luar, jadi bila
                // grup berikutnya gagal, request yang sudah dibuat tidak ikut dibatalkan.

                $stats['success'] += count($group['rows']);
                $stats['requests_created']++;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Inventory request import failed: '.$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membuat Inventory Request: '.$e->getMessage(),
                'stats' => $stats,
            ], 500);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Import selesai: {$stats['requests_created']} request dibuat, {$stats['failed']} baris gagal",
            'stats' => $stats,
        ]);
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<string, array{first_row_no:int, rows:array<int, array{row_no:int, data:array<string, string>}>}>
     */
    private const ITEM_TEMPLATE_HEADERS = ['product_sku', 'product_name', 'quantity'];

    /**
     * QA 23 Nov 2026: template import item untuk SATU Inventory Request (detail request), bukan
     * import request baru. Kolom: product_sku atau product_name, quantity.
     */
    public function itemTemplate(Request $request, InventoryRequest $inventoryRequest)
    {
        return SpreadsheetImportHelper::downloadTemplate(
            self::ITEM_TEMPLATE_HEADERS,
            [
                ['REF-001', '', '10'],
                ['', 'Dispenser Aroma X', '2'],
            ],
            'template-import-item-'.str_replace('/', '-', (string) $inventoryRequest->request_number),
            $request->query('format', 'xlsx')
        );
    }

    /**
     * Tambahkan banyak item sekaligus ke request draft. Semua baris divalidasi dulu; satu baris
     * error membatalkan seluruh import (sama seperti import request). Produk yang sudah ada di
     * request atau muncul berkali-kali di file dijumlahkan qty-nya (sama seperti Add Item).
     */
    public function importItems(Request $request, InventoryRequest $inventoryRequest)
    {
        if ($inventoryRequest->status !== 'draft') {
            return response()->json(['status' => 'error', 'message' => 'Hanya request berstatus draft yang bisa ditambah item.'], 422);
        }

        $request->validate(SpreadsheetImportHelper::validationRules());

        try {
            $matrix = SpreadsheetImportHelper::readMatrix($request->file('file'));
            if (empty($matrix)) {
                throw new \RuntimeException('File kosong atau tidak terbaca.');
            }
            $hasHeader = SpreadsheetImportHelper::rowHasAnyHeader($matrix[0], self::ITEM_TEMPLATE_HEADERS);
            $rows = $hasHeader
                ? SpreadsheetImportHelper::parse($request->file('file'))
                : $this->headerlessItemRows($matrix);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $errors = [];
        $quantities = [];
        $names = [];

        foreach ($rows as $index => $row) {
            $line = $hasHeader ? $index + 2 : $index + 1; // dengan header, baris 1 = header
            $sku = trim((string) ($row['product_sku'] ?? ''));
            $name = trim((string) ($row['product_name'] ?? ''));
            $rawQty = trim((string) ($row['quantity'] ?? ''));

            if ($sku === '' && $name === '' && $rawQty === '') {
                continue; // baris kosong
            }

            $product = $this->resolveProduct($row);
            if (! $product) {
                $errors[] = "Baris {$line}: produk ".($sku !== '' ? "SKU \"{$sku}\"" : "\"{$name}\"").' tidak ditemukan / tidak aktif.';

                continue;
            }

            if (! MasterProduct::query()->whereKey($product->id)->stockableGoods()->exists()) {
                $errors[] = "Baris {$line}: {$product->name} bukan barang gudang (paket sewa/biaya/aset) sehingga tidak bisa diminta.";

                continue;
            }

            $qty = is_numeric(str_replace(',', '.', $rawQty)) ? (float) str_replace(',', '.', $rawQty) : null;
            if ($qty === null || $qty <= 0) {
                $errors[] = "Baris {$line}: quantity \"{$rawQty}\" harus angka lebih dari 0.";

                continue;
            }

            $quantities[$product->id] = ($quantities[$product->id] ?? 0) + $qty;
            $names[$product->id] = $product->name;
        }

        if (! empty($errors)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Import dibatalkan. Perbaiki baris berikut lalu upload ulang.',
                'errors' => $errors,
            ], 422);
        }

        if (empty($quantities)) {
            return response()->json(['status' => 'error', 'message' => 'File tidak berisi item.'], 422);
        }

        DB::transaction(function () use ($inventoryRequest, $quantities) {
            foreach ($quantities as $productId => $qty) {
                $item = $inventoryRequest->items()->where('master_product_id', $productId)->first();

                if ($item) {
                    $item->update([
                        'quantity' => (float) $item->quantity + $qty,
                        'updated_by' => Auth::id(),
                    ]);
                } else {
                    $inventoryRequest->items()->create([
                        'master_product_id' => $productId,
                        'quantity' => $qty,
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => count($quantities).' produk ditambahkan ke request.',
            'products' => array_values($names),
        ]);
    }

    /**
     * Pak Hengky 1 Des 2026: file tanpa baris judul ("MAISONCHOC1000 | 1") dulu ditolak "File tidak
     * berisi item" karena baris pertama dianggap header. Tanpa header: kolom A = SKU atau nama
     * produk, kolom B = quantity. Baris kosong tetap disimpan supaya nomor baris di pesan error pas.
     *
     * @param  array<int, array<int, mixed>>  $matrix
     * @return array<int, array<string, string>>
     */
    private function headerlessItemRows(array $matrix): array
    {
        // Judul kolom dengan nama lain ("SKU | Qty"): baris 1 yang qty-nya bukan angka dilewati.
        $firstQty = trim((string) (array_values((array) $matrix[0])[1] ?? ''));
        if ($firstQty !== '' && ! is_numeric(str_replace(',', '.', $firstQty))) {
            $matrix[0] = [];
        }

        return array_map(static function ($raw) {
            $raw = array_values((array) $raw);
            $product = trim((string) ($raw[0] ?? ''));

            return [
                'product_sku' => $product,
                'product_name' => $product,
                'quantity' => trim((string) ($raw[1] ?? '')),
            ];
        }, $matrix);
    }

    private function groupRows(array $rows): array
    {
        $groups = [];

        foreach ($rows as $index => $row) {
            $key = $this->groupKey($row, $index);
            $groups[$key] ??= [
                'first_row_no' => $index + 2,
                'rows' => [],
            ];
            $groups[$key]['rows'][] = [
                'row_no' => $index + 2,
                'data' => $row,
            ];
        }

        return $groups;
    }

    private function groupKey(array $row, int $index): string
    {
        $provided = trim($row['request_group'] ?? '');
        if ($provided !== '') {
            return 'group:'.mb_strtolower($provided);
        }

        $parts = [
            trim($row['branch_code'] ?? ''),
            trim($row['branch_name'] ?? ''),
            trim($row['required_date'] ?? ''),
            trim($row['reason'] ?? ''),
            trim($row['notes'] ?? ''),
        ];

        $key = implode('|', array_map('mb_strtolower', $parts));

        return $key === '||||' ? 'row:'.$index : 'auto:'.$key;
    }

    /**
     * @param  array{first_row_no:int, rows:array<int, array{row_no:int, data:array<string, string>}>}  $group
     */
    private function validateGroup(array $group): array
    {
        $errors = [];
        $firstRow = $group['rows'][0]['data'] ?? [];
        $branch = $this->resolveBranch($firstRow);
        $requiredDate = $this->parseRequiredDate($firstRow['required_date'] ?? null);
        $reason = trim($firstRow['reason'] ?? '');
        $notes = trim($firstRow['notes'] ?? '');
        $items = [];

        if (! $branch) {
            $errors[] = [
                'row' => $group['first_row_no'],
                'error' => 'branch_code/branch_name tidak ditemukan atau tidak sesuai akses user',
            ];
        }

        if (! $requiredDate) {
            $errors[] = [
                'row' => $group['first_row_no'],
                'error' => 'required_date wajib format tanggal valid',
            ];
        } elseif ($requiredDate->lt(today())) {
            $errors[] = [
                'row' => $group['first_row_no'],
                'error' => 'required_date tidak boleh sebelum hari ini',
            ];
        }

        if ($reason === '') {
            $errors[] = [
                'row' => $group['first_row_no'],
                'error' => 'reason wajib diisi',
            ];
        }

        foreach ($group['rows'] as $entry) {
            $row = $entry['data'];
            $rowNo = $entry['row_no'];

            $rowBranch = $this->resolveBranch($row);
            if ($branch && $rowBranch && $rowBranch->id !== $branch->id) {
                $errors[] = ['row' => $rowNo, 'error' => 'branch dalam satu request_group harus sama'];
            }

            $rowDate = $this->parseRequiredDate($row['required_date'] ?? null);
            if ($requiredDate && $rowDate && ! $rowDate->isSameDay($requiredDate)) {
                $errors[] = ['row' => $rowNo, 'error' => 'required_date dalam satu request_group harus sama'];
            }

            $rowReason = trim($row['reason'] ?? '');
            if ($reason !== '' && $rowReason !== '' && $rowReason !== $reason) {
                $errors[] = ['row' => $rowNo, 'error' => 'reason dalam satu request_group harus sama'];
            }

            $product = $this->resolveProduct($row);
            if (! $product) {
                $errors[] = ['row' => $rowNo, 'error' => 'product_sku/product_name tidak ditemukan di master produk aktif'];

                continue;
            }

            $quantity = trim($row['quantity'] ?? '');
            if ($quantity === '' || ! is_numeric($quantity) || (float) $quantity <= 0) {
                $errors[] = ['row' => $rowNo, 'error' => 'quantity wajib angka lebih dari 0'];

                continue;
            }

            $productId = $product->id;
            $items[$productId] ??= [
                'master_product_id' => $productId,
                'quantity' => 0,
                'notes' => null,
            ];
            $items[$productId]['quantity'] += (float) $quantity;

            $itemNotes = trim($row['item_notes'] ?? '');
            if ($itemNotes !== '') {
                $notesList = array_filter([$items[$productId]['notes'], $itemNotes]);
                $items[$productId]['notes'] = implode("\n", array_unique($notesList));
            }
        }

        if (empty($items)) {
            $errors[] = [
                'row' => $group['first_row_no'],
                'error' => 'minimal satu item valid wajib ada',
            ];
        }

        return [
            'branch' => $branch,
            'required_date' => $requiredDate,
            'reason' => $reason,
            'notes' => $notes,
            'items' => array_values($items),
            'errors' => $errors,
        ];
    }

    private function resolveBranch(array $row): ?Branch
    {
        $branchCode = trim($row['branch_code'] ?? '');
        $branchName = trim($row['branch_name'] ?? '');
        $query = Branch::query()->where('is_active', true);

        if ($branchCode !== '') {
            $branch = (clone $query)->where('code', strtoupper($branchCode))->first();
        } elseif ($branchName !== '') {
            $branch = (clone $query)->where('name', $branchName)->first();
        } else {
            $branch = $this->primaryBranchForUser(Auth::user());
        }

        if (! $branch || ! $this->userCanUseBranch($branch)) {
            return null;
        }

        return $branch;
    }

    private function resolveProduct(array $row): ?MasterProduct
    {
        $sku = trim($row['product_sku'] ?? '');
        if ($sku !== '') {
            $product = MasterProduct::where('is_active', true)
                ->where('sku', $sku)
                ->first();

            if ($product) {
                return $product;
            }
        }

        $name = trim($row['product_name'] ?? '');
        if ($name !== '') {
            return MasterProduct::where('is_active', true)
                ->where('name', $name)
                ->first();
        }

        return null;
    }

    /**
     * Accepts the standard dashboard display format (d M Y, e.g. 29 Jun 2026)
     * as the primary format, plus dash/slash variants, ISO (Y-m-d), and Excel
     * serial dates for backward compatibility with files built before the
     * format was fixed.
     */
    private function parseRequiredDate($value): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        }

        foreach (['d M Y', 'd M y', 'd-M-y', 'd-M-Y', 'd/M/y', 'd/M/Y', 'Y-m-d', 'd-m-y', 'd-m-Y', 'd/m/y', 'd/m/Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->startOfDay();
            } catch (\Throwable) {
                continue;
            }
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function primaryBranchForUser(?User $user): ?Branch
    {
        if (! $user) {
            return null;
        }

        $assigned = $user->assignedBranches()
            ->where('branches.is_active', true)
            ->orderByDesc('branch_user.is_primary')
            ->orderBy('branches.name')
            ->first();

        if ($assigned) {
            return $assigned;
        }

        if ($user->branch_id) {
            return Branch::where('is_active', true)->find($user->branch_id);
        }

        return null;
    }

    private function userCanUseBranch(Branch $branch): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        if ((int) $user->branch_id === (int) $branch->id) {
            return true;
        }

        return $user->assignedBranches()
            ->where('branches.id', $branch->id)
            ->where('branches.is_active', true)
            ->exists();
    }
}
