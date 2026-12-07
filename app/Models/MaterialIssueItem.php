<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MaterialIssueItem extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'material_issue_id',
        'job_assign_schedule_id',
        'product_id',
        'room_name',
        'quantity',
        'convert',
        'bom_quantity',
        'unit_price',
        'total_price',
        'notes',
        'is_copied',
        'usage_status',
        'used_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'convert' => 'decimal:2',
        'bom_quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'is_copied' => 'boolean',
        'used_at' => 'datetime',
    ];

    // Relationships
    /**
     * Nama rental asal baris ini (QA 25 Nov 2026: kolom Rental di tab Material Issue, supaya
     * ketahuan komponen berasal dari rental mana saat satu ruangan punya beberapa rental).
     * Tabel ini tidak punya kolom rental; nama rental ditulis di catatan saat Material Assign
     * ("Room: X, Rental: <nama>, RentalDetailID: N"). NULL bila tidak tercatat.
     */
    public function getRentalLabelAttribute(): ?string
    {
        if (preg_match('/Rental:\s*(.+?)\s*,\s*(RentalDetailID|ComponentID)\s*:/i', (string) $this->notes, $match)) {
            return trim($match[1]) !== '' ? trim($match[1]) : null;
        }

        return null;
    }

    /**
     * Master room asal baris ini (Pak Hengky 7 Des 2026: aroma per kontrak-gedung-lantai-jenis
     * ruang-nama ruang). Ditulis Material Assign di catatan (", RoomID: N") karena tabel
     * ini hanya menyimpan room_name, yang bisa kembar di lantai berbeda. NULL untuk baris lama.
     */
    public function getRoomRefIdAttribute(): ?int
    {
        // Tanpa jangkar akhir: catatan bisa diberi akhiran lain (" | Variant changed to: X", " [Copied]").
        return preg_match('/,\s*RoomID:\s*(\d+)/', (string) $this->notes, $match) ? (int) $match[1] : null;
    }

    public static function roomRefNote(int $roomId): string
    {
        return ", RoomID: {$roomId}";
    }

    public static function withoutRoomRef(?string $notes): string
    {
        return (string) preg_replace('/,\s*RoomID:\s*\d+/', '', (string) $notes);
    }

    public function materialIssue()
    {
        return $this->belongsTo(MaterialIssue::class);
    }

    public function product()
    {
        return $this->belongsTo(MasterProduct::class, 'product_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
