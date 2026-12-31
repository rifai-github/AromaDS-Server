<?php

namespace App\Models;

use App\Http\Traits\AutoFilterable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class StockAdjustment extends Model
{
    use AutoFilterable, HasFactory, SoftDeletes;

    protected $fillable = [
        'adjustment_no',
        'warehouse_id',
        'reason',
        'notes',
        'adjustment_date',
        'approved_by',
        'approved_at',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'adjustment_qty' => 'integer',
        'adjustment_date' => 'date',
        'approved_at' => 'datetime',
    ];

    public const OPNAME_REASON_PREFIX = 'Adjustment from Stock Opname ';

    /** Pemisah nomor opname di reason adjustment gabungan (stock-opnames:combine-adjustment). */
    public const OPNAME_REASON_SEPARATOR = ' + ';

    /**
     * Stock opname asal adjustment ini (dibuat lewat "Create Stock Adjustment" di opname),
     * dikenali dari reason "Adjustment from Stock Opname {nomor}" + gudang yang sama.
     */
    public function sourceStockOpname(): ?StockOpname
    {
        return $this->sourceStockOpnames()->first();
    }

    /**
     * Semua opname asal. Adjustment gabungan (reason "... A + B + C") punya lebih dari satu.
     *
     * @return \Illuminate\Support\Collection<int, StockOpname>
     */
    public function sourceStockOpnames()
    {
        $reason = (string) $this->reason;
        if (! str_starts_with($reason, self::OPNAME_REASON_PREFIX)) {
            return collect();
        }

        $numbers = collect(explode(self::OPNAME_REASON_SEPARATOR, substr($reason, strlen(self::OPNAME_REASON_PREFIX))))
            ->map(fn ($number) => trim($number))
            ->filter()
            ->values();
        if ($numbers->isEmpty()) {
            return collect();
        }

        $opnames = StockOpname::query()
            ->where('warehouse_id', $this->warehouse_id)
            ->where(function ($query) use ($numbers) {
                $query->whereIn('opname_number', $numbers)
                    ->orWhereIn('opname_no', $numbers);
            })
            ->get();

        return $numbers
            ->map(fn ($number) => $opnames->first(fn ($opname) => $opname->opname_number === $number)
                ?? $opnames->first(fn ($opname) => $opname->opname_no === $number))
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Tim 7 Des 2026 (BTM-SO/26-12/0002): adjustment dari opname yang belum di-approve
     * dihapus -> opname dibuka lagi (completed -> approved) supaya "Create Stock Adjustment"
     * bisa dipakai ulang. Adjustment approved tidak boleh dihapus (lihat controller), jadi
     * stok tidak pernah ikut terhitung dua kali.
     */
    public function reopenSourceStockOpname(?int $userId = null): void
    {
        foreach ($this->sourceStockOpnames() as $opname) {
            if ($opname->status !== 'completed') {
                continue;
            }

            $hasOtherLiveAdjustment = $opname->stockAdjustmentsQuery()
                ->whereKeyNot($this->getKey())
                ->exists();
            if ($hasOtherLiveAdjustment) {
                continue;
            }

            $opname->update([
                'status' => 'approved',
                'updated_by' => $userId ?? $opname->updated_by,
            ]);
        }
    }

    // Relationships
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function masterProduct()
    {
        return $this->belongsTo(MasterProduct::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items()
    {
        return $this->hasMany(StockAdjustmentItem::class);
    }

    // Scopes
    public function scopeByWarehouse($query, $warehouseId)
    {
        return $query->where('warehouse_id', $warehouseId);
    }

    public function scopeByMasterProduct($query, $masterProductId)
    {
        return $query->where('master_product_id', $masterProductId);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeByType($query, $type)
    {
        return $query->where('adjustment_type', $type);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('adjustment_date', [$startDate, $endDate]);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'waiting for approval');
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    public function scopeByApprover($query, $approverId)
    {
        return $query->where('approved_by', $approverId);
    }

    public function scopeByCreator($query, $creatorId)
    {
        return $query->where('created_by', $creatorId);
    }

    public function scopeIncrease($query)
    {
        return $query->where('adjustment_type', 'increase');
    }

    public function scopeDecrease($query)
    {
        return $query->where('adjustment_type', 'decrease');
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        return ucfirst($this->status);
    }

    public function getAdjustmentTypeTextAttribute()
    {
        return ucfirst($this->adjustment_type);
    }

    public function getIsPendingAttribute()
    {
        return $this->status === 'pending';
    }

    public function getIsApprovedAttribute()
    {
        return $this->status === 'approved';
    }

    public function getIsRejectedAttribute()
    {
        return $this->status === 'rejected';
    }

    public function getIsIncreaseAttribute()
    {
        return $this->adjustment_type === 'increase';
    }

    public function getIsDecreaseAttribute()
    {
        return $this->adjustment_type === 'decrease';
    }

    public function getFormattedAdjustmentTotalsAttribute()
    {
        $increase = $this->items()->where('adjustment_type', 'increase')->sum('adjustment_qty');
        $decrease = $this->items()->where('adjustment_type', 'decrease')->sum('adjustment_qty');

        return [
            'increase' => number_format($increase, 0, ',', '.'),
            'decrease' => number_format($decrease, 0, ',', '.'),
        ];
    }

    // Business Logic Methods
    public function approve($userId)
    {
        $this->loadMissing(['items.masterProduct.productCategory', 'items.masterProduct.productType']);

        // Pak Hengky 30 Des 2026: kumpulkan semua kesalahan dulu, supaya bisa dibetulkan sekaligus.
        $errors = [];
        foreach ($this->items as $item) {
            try {
                $this->validateSerialNumbersForItem($item);
            } catch (ValidationException $e) {
                $errors['serial_numbers'] = array_merge($errors['serial_numbers'] ?? [], $e->errors()['serial_numbers']);
            }
        }

        $limited = [];
        foreach ($this->items->groupBy('master_product_id') as $items) {
            // Opname bisa berisi increase + decrease untuk produk yang sama (SN ditukar): yang dicek selisihnya.
            $quantity = (int) $items->sum(fn ($item) => $item->adjustment_type === 'decrease' ? $item->adjustment_qty : -$item->adjustment_qty);
            $item = $items->first();
            $error = $quantity > 0 ? $this->decreaseStockError($item->masterProduct, $quantity) : null;
            // Pak Hengky 31 Des 2026: mutasi setelah opname selesai tidak boleh menahan adjustment-nya. Produk
            // tanpa SN dikurangi sebatas stok yang tersisa (stok akhir 0, tetap tidak minus).
            if ($error && str_starts_with((string) $this->reason, self::OPNAME_REASON_PREFIX)
                && $items->count() === 1 && empty($item->serial_numbers)) {
                $limited[] = $item;
            } elseif ($error) {
                $errors['stock'][] = $error;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($limited as $item) {
            $item->update([
                'notes' => trim($item->notes." (semula {$item->adjustment_qty}, dibatasi stok karena ada barang keluar setelah opname)"),
                'adjustment_qty' => max(0, (int) WarehouseProduct::where('warehouse_id', $this->warehouse_id)
                    ->where('master_product_id', $item->master_product_id)
                    ->value('quantity')),
            ]);
        }

        $this->update([
            'status' => 'approved',
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        foreach ($this->items as $item) {
            // Update Inventory
            $warehouseProduct = WarehouseProduct::firstOrCreate(
                [
                    'warehouse_id' => $this->warehouse_id,
                    'master_product_id' => $item->master_product_id,
                ],
                [
                    'quantity' => 0,
                    'minimum_stock' => $item->masterProduct->minimum_stock ?? 0,
                    'maximum_stock' => $item->masterProduct->maximum_stock ?? 0,
                    'created_by' => $userId,
                ]
            );

            if ($item->adjustment_type === 'increase') {
                $warehouseProduct->increment('quantity', $item->adjustment_qty);
                $movementType = 'in';
            } else {
                $warehouseProduct->decrement('quantity', $item->adjustment_qty);
                $movementType = 'out';
            }

            $this->applySerialNumbersForItem($item, $userId);

            $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);
            $serialNotes = empty($serialNumbers) ? '' : ' SN: '.implode(', ', $serialNumbers);

            // Create Inventory Movement
            InventoryMovement::create([
                'warehouse_id' => $this->warehouse_id,
                'master_product_id' => $item->master_product_id,
                'movement_type' => $movementType,
                'movement_no' => $this->adjustment_no,
                'movement_date' => $this->adjustment_date ?? now(),
                'quantity' => $item->adjustment_qty,
                'reference_no' => $this->adjustment_no,
                'reference_type' => 'Stock Adjustment',
                'notes' => $this->reason.($item->notes ? ' - '.$item->notes : '').$serialNotes,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
        }
    }

    /** Pak Hengky 29 Des 2026 (MARS-ADJ/26-12/0007): decrease tidak boleh membuat stok gudang minus. */
    public function decreaseStockError(MasterProduct $product, int $quantity): ?string
    {
        $stock = (int) WarehouseProduct::where('warehouse_id', $this->warehouse_id)
            ->where('master_product_id', $product->id)
            ->lockForUpdate()
            ->value('quantity');

        return $quantity > $stock
            ? "Stok {$product->name} di gudang ini {$stock}, tidak bisa dikurangi {$quantity}."
            : null;
    }

    private function validateSerialNumbersForItem(StockAdjustmentItem $item): void
    {
        $product = $item->masterProduct;
        if (! $product?->requiresSerialNumber()) {
            return;
        }

        $quantity = (int) $item->adjustment_qty;
        $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);

        if ($quantity < 1 || count($serialNumbers) !== $quantity) {
            // Pak Hengky 8 Des 2026: sebut jumlah SN yang ada, dan SN yang discan di lebih dari satu
            // opname asal (adjustment gabungan menghitungnya sekali, jadi qty > jumlah SN).
            $duplicates = $this->serialsScannedInSeveralOpnames((int) $item->master_product_id);
            $message = "Produk {$product->name} wajib memiliki {$quantity} serial number untuk stock adjustment, baru ada ".count($serialNumbers).'.';
            if ($duplicates !== []) {
                $message .= ' SN discan di lebih dari satu opname: '.implode(', ', $duplicates).'.';
            }

            throw ValidationException::withMessages(['serial_numbers' => $message]);
        }

        if ($product->requiresUniqueSerialNumber()
            && count($serialNumbers) !== count(array_unique($serialNumbers))) {
            throw ValidationException::withMessages([
                'serial_numbers' => "Serial number untuk produk {$product->name} tidak boleh duplikat.",
            ]);
        }

        if ($item->adjustment_type === 'increase') {
            if ($product->requiresUniqueSerialNumber()) {
                // Soft-deleted serial numbers (e.g. removed via adjustment rollback)
                // are gone for good and must be re-registrable.
                $existing = SerialNumber::whereIn('serial_number', $serialNumbers)
                    ->pluck('serial_number')
                    ->unique()
                    ->values();

                if ($existing->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'serial_numbers' => "{$product->name}: serial number sudah terdaftar: ".$existing->implode(', '),
                    ]);
                }
            }

            return;
        }

        $availableCounts = $this->availableWarehouseSerialNumbersQuery($item, $serialNumbers)
            ->pluck('serial_number')
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->countBy();

        $missing = collect($serialNumbers)
            ->countBy()
            ->filter(fn ($requestedCount, $serialNumber) => ($availableCounts[$serialNumber] ?? 0) < $requestedCount)
            ->keys()
            ->values();
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'serial_numbers' => "{$product->name}: serial number tidak tersedia di warehouse ini: ".$missing->implode(', '),
            ]);
        }
    }

    private function applySerialNumbersForItem(StockAdjustmentItem $item, int $userId): void
    {
        $product = $item->masterProduct;
        if (! $product?->requiresSerialNumber()) {
            return;
        }

        $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);

        if ($item->adjustment_type === 'increase') {
            foreach ($serialNumbers as $serialNumber) {
                SerialNumber::create([
                    'serial_number' => $serialNumber,
                    'status' => 'ready',
                    'condition_status' => SerialNumber::CONDITION_NEW,
                    'location_type' => 'warehouse',
                    'location_id' => $this->warehouse_id,
                    'warehouse_id' => $this->warehouse_id,
                    'master_product_id' => $item->master_product_id,
                    'notes' => trim("Created from Stock Adjustment {$this->adjustment_no}. ".($item->notes ?? '')),
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }

            return;
        }

        collect($serialNumbers)
            ->countBy()
            ->each(function (int $count, string $requestedSerialNumber) use ($item, $userId) {
                $this->availableWarehouseSerialNumbersQuery($item, [$requestedSerialNumber])
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->limit($count)
                    ->get()
                    ->each(function (SerialNumber $serialNumber) use ($item, $userId) {
                        $notes = trim(($serialNumber->notes ? $serialNumber->notes."\n" : '')
                            ."Adjusted out via Stock Adjustment {$this->adjustment_no}. Reason: {$this->reason}"
                            .($item->notes ? " - {$item->notes}" : ''));

                        $serialNumber->update([
                            'status' => $this->decreaseSerialStatus(),
                            'location_type' => null,
                            'location_id' => null,
                            'notes' => $notes,
                            'updated_by' => $userId,
                        ]);
                    });
            });
    }

    private function availableWarehouseSerialNumbersQuery(StockAdjustmentItem $item, array $serialNumbers)
    {
        return SerialNumber::query()
            ->where('warehouse_id', $this->warehouse_id)
            ->where('master_product_id', $item->master_product_id)
            ->whereIn('serial_number', $serialNumbers)
            ->whereIn('status', ['ready', 'available'])
            ->where(function ($query) {
                $query->whereNull('location_type')
                    ->orWhere('location_type', 'warehouse');
            })
            ->whereDoesntHave('unitOnWalls', function ($query) {
                $query->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall']);
            });
    }

    /**
     * SN satu produk yang muncul di lebih dari satu opname asal adjustment ini.
     *
     * @return array<int, string>
     */
    private function serialsScannedInSeveralOpnames(int $productId): array
    {
        $opnames = $this->sourceStockOpnames();
        if ($opnames->count() < 2) {
            return [];
        }

        return StockOpnameDetail::query()
            ->whereIn('stock_opname_id', $opnames->pluck('id'))
            ->where('master_product_id', $productId)
            ->get()
            ->flatMap(fn ($detail) => collect((array) ($detail->scanned_serial_numbers ?? []))
                ->map(fn ($serial) => trim((string) $serial))->filter()->unique())
            ->countBy()
            ->filter(fn ($count) => $count > 1)
            ->keys()
            ->all();
    }

    private function normalizeSerialNumbers($serialNumbers): array
    {
        if (is_string($serialNumbers)) {
            $serialNumbers = preg_split('/[\s,;]+/', $serialNumbers) ?: [];
        }

        if (! is_array($serialNumbers)) {
            return [];
        }

        return collect($serialNumbers)
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->filter()
            ->values()
            ->all();
    }

    public function reject($userId)
    {
        $this->update([
            'status' => 'rejected',
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);
    }

    /**
     * Roll back an approved adjustment back to draft, reversing every effect
     * that approve() applied: warehouse stock, serial numbers, and the
     * InventoryMovement rows it generated.
     *
     * For increase items the created serial numbers must still be `ready` in
     * this warehouse (not consumed) — otherwise the rollback is blocked. For
     * decrease items the retired serial numbers are restored to `ready`.
     */
    public function rollback($userId)
    {
        if ($this->status !== 'approved') {
            throw ValidationException::withMessages([
                'status' => 'Hanya stock adjustment yang sudah approved yang bisa di-rollback.',
            ]);
        }

        $this->loadMissing(['items.masterProduct.productCategory', 'items.masterProduct.productType']);

        // Validate every item first so nothing is changed when any check fails.
        foreach ($this->items as $item) {
            $this->validateRollbackForItem($item);
        }

        foreach ($this->items as $item) {
            $warehouseProduct = WarehouseProduct::where('warehouse_id', $this->warehouse_id)
                ->where('master_product_id', $item->master_product_id)
                ->lockForUpdate()
                ->first();

            if ($item->adjustment_type === 'increase') {
                // Reverse the stock that approve() added.
                $warehouseProduct?->decrement('quantity', $item->adjustment_qty);
                $this->removeIncreaseSerialNumbersForItem($item);
            } else {
                // Reverse the stock that approve() removed and bring SN back.
                $warehouseProduct?->increment('quantity', $item->adjustment_qty);
                $this->restoreDecreaseSerialNumbersForItem($item, $userId);
            }
        }

        // Remove the inventory movements this adjustment created.
        InventoryMovement::where('reference_type', 'Stock Adjustment')
            ->where('reference_no', $this->adjustment_no)
            ->delete();

        $this->update([
            'status' => 'draft',
            'approved_by' => null,
            'approved_at' => null,
            'updated_by' => $userId,
        ]);
    }

    private function validateRollbackForItem(StockAdjustmentItem $item): void
    {
        $product = $item->masterProduct;
        $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);

        if ($item->adjustment_type === 'increase') {
            // Blocking stock < 0: the quantity added on approve must still be there.
            $currentQty = (int) (WarehouseProduct::where('warehouse_id', $this->warehouse_id)
                ->where('master_product_id', $item->master_product_id)
                ->value('quantity') ?? 0);

            if ($currentQty - (int) $item->adjustment_qty < 0) {
                throw ValidationException::withMessages([
                    'rollback' => "Tidak bisa rollback: stok {$product?->name} sudah terpakai sehingga rollback akan membuat stok minus.",
                ]);
            }

            if (! $product?->requiresSerialNumber()) {
                return;
            }

            // Every created SN must still be ready in this warehouse (not consumed).
            $available = $this->createdIncreaseSerialNumbersQuery($item, $serialNumbers)
                ->pluck('serial_number')
                ->map(fn ($serialNumber) => trim((string) $serialNumber))
                ->countBy();

            $missing = collect($serialNumbers)
                ->countBy()
                ->filter(fn ($requestedCount, $serialNumber) => ($available[$serialNumber] ?? 0) < $requestedCount)
                ->keys()
                ->values();

            if ($missing->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'rollback' => 'Tidak bisa rollback: serial number berikut sudah tidak ready di warehouse (kemungkinan sudah dipakai/dipindah): '.$missing->implode(', '),
                ]);
            }

            return;
        }

        // Decrease: the retired serial numbers must still exist to be restored.
        if (! $product?->requiresSerialNumber()) {
            return;
        }

        $restorable = $this->retiredDecreaseSerialNumbersQuery($item, $serialNumbers)
            ->pluck('serial_number')
            ->map(fn ($serialNumber) => trim((string) $serialNumber))
            ->countBy();

        $missing = collect($serialNumbers)
            ->countBy()
            ->filter(fn ($requestedCount, $serialNumber) => ($restorable[$serialNumber] ?? 0) < $requestedCount)
            ->keys()
            ->values();

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'rollback' => 'Tidak bisa rollback: serial number berikut tidak ditemukan dalam kondisi retired untuk dikembalikan: '.$missing->implode(', '),
            ]);
        }
    }

    private function removeIncreaseSerialNumbersForItem(StockAdjustmentItem $item): void
    {
        if (! $item->masterProduct?->requiresSerialNumber()) {
            return;
        }

        $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);

        collect($serialNumbers)
            ->countBy()
            ->each(function (int $count, string $requestedSerialNumber) use ($item) {
                $this->createdIncreaseSerialNumbersQuery($item, [$requestedSerialNumber])
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->limit($count)
                    ->get()
                    ->each(fn (SerialNumber $serialNumber) => $serialNumber->delete());
            });
    }

    private function restoreDecreaseSerialNumbersForItem(StockAdjustmentItem $item, int $userId): void
    {
        if (! $item->masterProduct?->requiresSerialNumber()) {
            return;
        }

        $serialNumbers = $this->normalizeSerialNumbers($item->serial_numbers ?? []);

        collect($serialNumbers)
            ->countBy()
            ->each(function (int $count, string $requestedSerialNumber) use ($item, $userId) {
                $this->retiredDecreaseSerialNumbersQuery($item, [$requestedSerialNumber])
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->limit($count)
                    ->get()
                    ->each(function (SerialNumber $serialNumber) use ($userId) {
                        $notes = trim(($serialNumber->notes ? $serialNumber->notes."\n" : '')
                            ."Restored to warehouse via rollback of Stock Adjustment {$this->adjustment_no}.");

                        $serialNumber->update([
                            'status' => 'ready',
                            'location_type' => 'warehouse',
                            'location_id' => $this->warehouse_id,
                            'notes' => $notes,
                            'updated_by' => $userId,
                        ]);
                    });
            });
    }

    private function createdIncreaseSerialNumbersQuery(StockAdjustmentItem $item, array $serialNumbers)
    {
        return SerialNumber::query()
            ->where('warehouse_id', $this->warehouse_id)
            ->where('master_product_id', $item->master_product_id)
            ->whereIn('serial_number', $serialNumbers)
            ->where('status', 'ready')
            ->where(function ($query) {
                $query->whereNull('location_type')
                    ->orWhere('location_type', 'warehouse');
            })
            ->where('notes', 'like', "Created from Stock Adjustment {$this->adjustment_no}%")
            ->whereDoesntHave('unitOnWalls', function ($query) {
                $query->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall']);
            });
    }

    /**
     * Jawaban klien 22 Nov 2026 (#8): selisih Stock Opname (sistem 10, fisik 9) berarti barang
     * hilang, jadi SN yang tak ditemukan saat opname berstatus HILANG (lost), bukan retired.
     * Pengurangan manual biasa tetap retired.
     */
    public function isFromStockOpname(): bool
    {
        return str_starts_with((string) $this->reason, 'Adjustment from Stock Opname');
    }

    private function decreaseSerialStatus(): string
    {
        return $this->isFromStockOpname() ? SerialNumber::STATUS_LOST : 'retired';
    }

    private function retiredDecreaseSerialNumbersQuery(StockAdjustmentItem $item, array $serialNumbers)
    {
        return SerialNumber::query()
            ->where('master_product_id', $item->master_product_id)
            ->whereIn('serial_number', $serialNumbers)
            ->whereIn('status', ['retired', SerialNumber::STATUS_LOST])
            ->where('notes', 'like', "%Adjusted out via Stock Adjustment {$this->adjustment_no}.%");
    }

    /**
     * Pak Hengky 7 Des 2026 ("salah kode branch"): awalan nomor = KODE cabang (MARS, MDN, BAL,
     * BTM — sama dengan Stock Opname MARS-SO/...), bukan 3 huruf pertama nama cabang
     * ("Planet Mars" -> PLA, "BATAM" -> BAT).
     */
    public static function adjustmentNoPrefix($branch): string
    {
        $code = strtoupper(trim((string) ($branch?->code ?? '')));
        if ($code === '') {
            return self::legacyAdjustmentNoPrefix($branch);
        }

        return $code.'-ADJ';
    }

    /** Awalan lama (sebelum 7 Des 2026): 3 huruf pertama nama cabang. */
    public static function legacyAdjustmentNoPrefix($branch): string
    {
        $name = trim((string) ($branch?->name ?? ''));

        return $name === '' ? 'ADJ' : strtoupper(substr($name, 0, 3)).'-ADJ';
    }

    // Auto-generate adjustment number
    public static function generateAdjustmentNo($warehouseId)
    {
        $warehouse = Warehouse::with('branch')->find($warehouseId);
        $prefix = self::adjustmentNoPrefix($warehouse?->branch);
        $legacyPrefix = self::legacyAdjustmentNoPrefix($warehouse?->branch);

        $yearMonth = date('y-m'); // 26-01 format

        // Urutan lanjut dari nomor lama berawalan 3 huruf nama cabang (sebelum 7 Des 2026) bila
        // nomor lama itu belum diganti, supaya urutan bulan berjalan tidak mulai dari 0001 lagi.
        $sequence = self::withTrashed()
            ->where(function ($query) use ($prefix, $legacyPrefix, $yearMonth) {
                $query->where('adjustment_no', 'like', $prefix.'/'.$yearMonth.'/%');
                if ($legacyPrefix !== $prefix) {
                    $query->orWhere('adjustment_no', 'like', $legacyPrefix.'/'.$yearMonth.'/%');
                }
            })
            ->pluck('adjustment_no')
            ->map(fn ($no) => (int) substr((string) $no, strrpos((string) $no, '/') + 1))
            ->max() + 1;

        return $prefix.'/'.$yearMonth.'/'.str_pad($sequence, 4, '0', STR_PAD_LEFT);
    }
}
