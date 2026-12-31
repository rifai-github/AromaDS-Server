<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\AutoFilterable;

class StockOpname extends Model
{
    use HasFactory, SoftDeletes, AutoFilterable;

    protected $fillable = [
        'opname_no',
        'opname_number',
        'branch_id',
        'warehouse_id',
        'person_responsible',
        'opname_date',
        'status',
        'notes',
        'started_at',
        'completed_at',
        'completion_date',
        'completion_notes',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'opname_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'completion_date' => 'datetime'
    ];

    // Relationships
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function personResponsible()
    {
        return $this->belongsTo(User::class, 'person_responsible');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function stockOpnameDetails()
    {
        return $this->hasMany(StockOpnameDetail::class);
    }

    // Scopes
    public function scopeByBranch($query, $branchId)
    {
        return $query->where('branch_id', $branchId);
    }

    public function scopeByWarehouse($query, $warehouseId)
    {
        return $query->where('warehouse_id', $warehouseId);
    }

    public function scopeByPersonResponsible($query, $personId)
    {
        return $query->where('person_responsible', $personId);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('opname_date', [$startDate, $endDate]);
    }

    public function scopeByCreator($query, $creatorId)
    {
        return $query->where('created_by', $creatorId);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', 'in-progress');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        $statuses = [
            'draft' => 'Draft',
            'in-progress' => 'In Progress',
            'completed' => 'Completed',
            'waiting for approval' => 'Waiting for Approval',
            'approved' => 'Approved'
        ];
        return $statuses[$this->status] ?? ucfirst($this->status);
    }

    public function getFormattedOpnameDateAttribute()
    {
        return $this->opname_date ? $this->opname_date->format('d/m/Y') : '-';
    }

    public function getFormattedStartedAtAttribute()
    {
        return $this->started_at ? $this->started_at->format('d/m/Y H:i') : '-';
    }

    public function getFormattedCompletedAtAttribute()
    {
        return $this->completed_at ? $this->completed_at->format('d/m/Y H:i') : '-';
    }

    public function getFormattedCompletionDateAttribute()
    {
        return $this->completion_date ? $this->completion_date->format('d/m/Y H:i') : '-';
    }

    public function getIsDraftAttribute()
    {
        return $this->status === 'draft';
    }

    public function getIsInProgressAttribute()
    {
        return $this->status === 'in-progress';
    }

    public function getIsCompletedAttribute()
    {
        return $this->status === 'completed';
    }

    public function getIsApprovedAttribute()
    {
        return $this->status === 'approved';
    }

    public function getDurationAttribute()
    {
        if ($this->started_at && $this->completed_at) {
            return $this->started_at->diffInHours($this->completed_at);
        }
        return null;
    }

    public function getFormattedDurationAttribute()
    {
        if ($this->duration !== null) {
            return $this->duration . ' hours';
        }
        return '-';
    }

    // Business Logic Methods
    public function start()
    {
        $this->update([
            'status' => 'in-progress',
            'started_at' => now(),
            'updated_by' => auth()->id()
        ]);
    }

    public function complete($completionNotes = null)
    {
        // Complete → Waiting for Approval (bukan langsung completed)
        // Pusat akan approve dulu sebelum stock adjustment
        $this->lockSystemStock();
        $this->update([
            'status' => 'waiting for approval',
            'completed_at' => now(),
            'completion_date' => now(),
            'completion_notes' => $completionNotes,
            'updated_by' => auth()->id()
        ]);
    }

    /**
     * Pak Hengky 31 Des 2026 (JKT-SO/26-12/0001): stok sistem dikunci di posisi opname SELESAI, bukan saat
     * opname dibuat, supaya barang keluar/masuk selama penghitungan tidak terhitung dua kali.
     * Setelah Unpost, hanya produk yang dihitung ulang yang dikunci lagi (completion_date = kunci terakhir).
     */
    private function lockSystemStock(): void
    {
        $stocks = WarehouseProduct::where('warehouse_id', $this->warehouse_id)->pluck('quantity', 'master_product_id');

        $this->stockOpnameDetails()
            ->when($this->completion_date, fn ($query, $lockedAt) => $query->where('updated_at', '>', $lockedAt))
            ->get()
            ->each(function ($detail) use ($stocks) {
                $detail->system_stock = (int) ($stocks[$detail->master_product_id] ?? 0);
                $detail->variance = (int) $detail->physical_stock - $detail->system_stock;
                $detail->timestamps = false;
                $detail->save();
            });
    }

    public function adjustmentReason(): string
    {
        return StockAdjustment::OPNAME_REASON_PREFIX.($this->opname_number ?: $this->opname_no);
    }

    /**
     * Stock Adjustment milik opname ini: reason "Adjustment from Stock Opname {nomor}", atau
     * adjustment gabungan "Adjustment from Stock Opname A + B + C" yang memuat nomor ini
     * (opname per kondisi Baru/Bekas/Rusak yang dijumlah - Pak Hengky 7 Des 2026).
     */
    public function stockAdjustmentsQuery()
    {
        $number = $this->opname_number ?: $this->opname_no;
        $prefix = StockAdjustment::OPNAME_REASON_PREFIX;
        $separator = StockAdjustment::OPNAME_REASON_SEPARATOR;

        return StockAdjustment::query()
            ->where('warehouse_id', $this->warehouse_id)
            ->where(function ($query) use ($number, $prefix, $separator) {
                $query->where('reason', $prefix.$number)
                    ->orWhere('reason', 'like', $prefix.$number.$separator.'%')
                    ->orWhere('reason', 'like', $prefix.'%'.$separator.$number)
                    ->orWhere('reason', 'like', $prefix.'%'.$separator.$number.$separator.'%');
            });
    }

    /**
     * "Create Stock Adjustment" boleh dipakai saat opname approved, atau saat opname sudah
     * completed tapi adjustment-nya sudah dihapus sebelum di-approve (tim 7 Des 2026,
     * BTM-SO/26-12/0002). Kalau ada adjustment yang masih hidup, atau yang pernah approved
     * (stoknya sudah masuk), tombol tidak muncul.
     */
    public function canCreateStockAdjustment(): bool
    {
        if ($this->status === 'approved') {
            return true;
        }

        if ($this->status !== 'completed') {
            return false;
        }

        $adjustments = $this->stockAdjustmentsQuery()
            ->withTrashed()
            ->get(['id', 'status', 'deleted_at']);

        return $adjustments->isNotEmpty()
            && $adjustments->every(fn ($adjustment) => $adjustment->trashed() && $adjustment->status !== 'approved');
    }

    /**
     * Tim 8 Des 2026: status "completed" terpasang begitu Stock Adjustment DIBUAT (masih Draft),
     * sehingga opname tampil Complete padahal stok belum disesuaikan. Label tampilan baru
     * "Completed" setelah adjustment-nya Approved; selama masih Draft tampil "Adjustment Draft".
     * Nilai kolom status tidak diubah (alur Get Approved / Create Adjustment / Unpost tetap).
     */
    public function getStatusLabelAttribute(): string
    {
        if ($this->status === 'completed') {
            $adjustments = $this->liveStockAdjustments();

            return $adjustments->contains(fn ($adjustment) => $adjustment->status !== 'approved')
                ? 'Adjustment Draft'
                : 'Completed';
        }

        return match ($this->status) {
            'draft', null, '' => 'Draft',
            'in-progress' => 'In Progress',
            'waiting for approval' => 'Waiting For Approval',
            'approved' => 'Approved',
            default => ucwords(str_replace('-', ' ', (string) $this->status)),
        };
    }

    /** Kelas CSS badge status di daftar opname (Adjustment Draft memakai warna "menunggu"). */
    public function getStatusBadgeClassAttribute(): string
    {
        if ($this->status_label === 'Adjustment Draft') {
            return 'status-waiting-for-approval';
        }

        return 'status-'.str_replace(' ', '-', strtolower($this->status ?: 'draft'));
    }

    public function approve()
    {
        $this->update([
            'status' => 'approved',
            'updated_by' => auth()->id()
        ]);
    }

    public function submitForApproval()
    {
        $attributes = [
            'status' => 'waiting for approval',
            'updated_by' => auth()->id()
        ];

        // Pak Hengky 8 Des 2026: Get Approved dari Draft/In Progress = Complete, jadi waktunya
        // juga dicatat (sebelumnya hanya tombol Complete yang mengisi completed_at).
        if (in_array($this->status, ['draft', 'in-progress'], true)) {
            $this->lockSystemStock();
            $attributes['started_at'] = $this->started_at ?? now();
            $attributes['completed_at'] = now();
            $attributes['completion_date'] = now();
        }

        $this->update($attributes);
    }

    public function getIsWaitingForApprovalAttribute()
    {
        return $this->status === 'waiting for approval';
    }

    /**
     * Stock Adjustment hasil opname ini yang masih ada (belum dihapus), apa pun statusnya.
     */
    public function liveStockAdjustments()
    {
        return $this->stockAdjustmentsQuery()
            ->orderBy('id')
            ->get(['id', 'adjustment_no', 'status']);
    }

    /**
     * "Get Approved" hanya untuk opname yang belum diajukan. Status completed berarti Stock
     * Adjustment sudah dibuat; kalau masih bisa diajukan, opname balik ke Approved padahal
     * adjustment-nya masih ada (tim 8 Des 2026, BAL-SO/26-12/0002-0004). Completed lama tanpa
     * adjustment sama sekali tetap boleh diajukan.
     */
    public function canSubmitForApproval(): bool
    {
        if (in_array($this->status, ['draft', 'in-progress'], true)) {
            return true;
        }

        return $this->status === 'completed'
            && ! $this->stockAdjustmentsQuery()->withTrashed()->exists();
    }

    /**
     * Opname yang sudah punya Stock Adjustment (apa pun statusnya) tidak boleh dihapus; hapus
     * dulu adjustment Draft-nya (tim 8 Des 2026: BAL-SO/26-12/0001 terhapus, BAL-ADJ/26-12/0001
     * tertinggal). Null = boleh dihapus.
     */
    public function deleteBlockedReason(): ?string
    {
        $adjustments = $this->liveStockAdjustments();
        if ($adjustments->isEmpty()) {
            return null;
        }

        $number = $this->opname_number ?: $this->opname_no;

        $approved = $adjustments->contains(fn ($adjustment) => $adjustment->status === 'approved');

        return "Opname {$number} sudah punya Stock Adjustment ".$adjustments->pluck('adjustment_no')->implode(', ').'. '
            .($approved
                ? 'Adjustment-nya sudah Approved (stok sudah masuk), jadi opname tidak bisa dihapus.'
                : 'Hapus dulu adjustment Draft-nya, baru opname bisa dihapus.');
    }

    /**
     * Pak Hengky 7 Des 2026 (MKS-SO/26-12/0003): Unpost ditolak selama Stock Adjustment hasil
     * opname ini masih ada - hapus dulu adjustment-nya. Null = boleh Unpost.
     */
    public function unpostBlockedReason(): ?string
    {
        $adjustments = $this->liveStockAdjustments();
        if ($adjustments->isEmpty()) {
            return null;
        }

        $numbers = $adjustments->pluck('adjustment_no')->implode(', ');
        $approved = $adjustments->contains(fn ($adjustment) => $adjustment->status === 'approved');

        return "Opname ini sudah punya Stock Adjustment {$numbers}. "
            .($approved
                ? 'Kembalikan adjustment-nya ke Draft lalu hapus, baru Unpost opname.'
                : 'Hapus dulu adjustment-nya, baru Unpost opname.');
    }

    /**
     * Unpost mengembalikan opname ke In-Progress (penghitungan bisa dilanjutkan dan di-Complete
     * ulang), bukan ke Draft yang memaksa Start Opname lagi (Pak Hengky 7 Des 2026).
     */
    public function unpost()
    {
        $this->update([
            'status' => 'in-progress',
            'completed_at' => null, // completion_date tetap: dipakai lockSystemStock()
            'updated_by' => auth()->id()
        ]);
    }

    public function getTotalItems()
    {
        return $this->stockOpnameDetails()->count();
    }

    public function getVarianceItems()
    {
        return $this->stockOpnameDetails()->where('qty_variance', '!=', 0)->count();
    }

    // Auto-generate opname number
    public static function generateOpnameNumber($branchId)
    {
        $documentService = app(\App\Services\DocumentNumberService::class);
        $branch = Branch::find($branchId);
        $branchCode = $branch ? $branch->code : null;

        return $documentService->generate(
            'stock_opname',
            $branchCode,
            null, // building
            null, // contract
            null, // quotation
            null, // survey
            null  // warehouse (optional, since we already pass branch code)
        );
    }
}