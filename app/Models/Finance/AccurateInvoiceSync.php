<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Model;

class AccurateInvoiceSync extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCEL_REQUIRED = 'cancel_required';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'invoice_id',
        'invoice_number',
        'status',
        'accurate_id',
        'accurate_number',
        'accurate_total',
        'total_mismatch',
        'accurate_paid_amount',
        'payment_mismatch',
        'attempts',
        'last_error',
        'next_attempt_at',
        'sent_at',
        'queued_by',
    ];

    protected $casts = [
        'accurate_total' => 'decimal:2',
        'accurate_paid_amount' => 'decimal:2',
        'total_mismatch' => 'boolean',
        'payment_mismatch' => 'boolean',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Menunggu dikirim',
            self::STATUS_SENT => 'Terkirim',
            self::STATUS_FAILED => 'Gagal',
            self::STATUS_CANCEL_REQUIRED => 'Batal di ERP — hapus di Accurate',
            self::STATUS_SKIPPED => 'Tidak dikirim',
            default => ucfirst((string) $this->status),
        };
    }

    public function statusBadgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => $this->total_mismatch || $this->payment_mismatch ? 'bg-warning text-dark' : 'bg-success',
            self::STATUS_FAILED, self::STATUS_CANCEL_REQUIRED => 'bg-danger',
            self::STATUS_PENDING => 'bg-info text-dark',
            default => 'bg-secondary',
        };
    }
}
