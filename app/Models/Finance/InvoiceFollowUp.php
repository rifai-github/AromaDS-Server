<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\AutoFilterable;
use App\Models\MasterOption;
use App\Models\OptionDetail;
use App\Models\User;
use App\Models\Finance\Invoice;
use Carbon\Carbon;

class InvoiceFollowUp extends Model
{
    use HasFactory, SoftDeletes, AutoFilterable;

    protected $fillable = [
        'invoice_id',
        'follow_up_date',
        'follow_up_type',
        'notes',
        'status',
        // Catatan #30: form "Invoice Follow Up".
        'received_by',
        'feedback_option_id',
        'target_date',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'follow_up_date' => 'date',
        'target_date' => 'date',
    ];

    /** Master Option berisi pilihan Feedback (di-seed migration 2026_12_06_200002). */
    public const FEEDBACK_MASTER_OPTION = 'Invoice Follow Up Feedback';

    /**
     * Pilihan Feedback aktif dari Master Option "Invoice Follow Up Feedback".
     *
     * @return \Illuminate\Support\Collection<int, OptionDetail>
     */
    public static function feedbackOptions()
    {
        $masterOption = MasterOption::where('name', self::FEEDBACK_MASTER_OPTION)->first();

        return $masterOption
            ? $masterOption->optionDetails()->where('is_active', true)->orderBy('id')->get(['id', 'option_name', 'label'])
            : collect();
    }

    // Relationships
    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function feedbackOption()
    {
        return $this->belongsTo(OptionDetail::class, 'feedback_option_id');
    }

    /** Baris dari form baru (tanpa Tipe lama email/phone/visit/letter). */
    public function isInvoiceFollowUpForm(): bool
    {
        return empty($this->follow_up_type);
    }

    public function getFeedbackLabelAttribute(): ?string
    {
        if (empty($this->feedback_option_id)) {
            return null;
        }

        $option = $this->feedbackOption;

        return $option ? ($option->label ?: $option->option_name) : null;
    }

    /** Isi catatan di timeline tab Activities. */
    public function timelineNotes(): string
    {
        return collect([
            'Tanggal Follow Up: '.(optional($this->follow_up_date)->format('d/M/Y') ?? '-'),
            'Diterima Oleh: '.($this->received_by ?: '-'),
            'Feedback: '.($this->feedback_label ?: '-'),
            'Aktivitas: '.($this->notes ?: '-'),
            'Target Date: '.(optional($this->target_date)->format('d/M/Y') ?? '-'),
        ])->implode("\n");
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // Scopes
    public function scopeEmail($query)
    {
        return $query->where('follow_up_type', 'email');
    }

    public function scopePhone($query)
    {
        return $query->where('follow_up_type', 'phone');
    }

    public function scopeVisit($query)
    {
        return $query->where('follow_up_type', 'visit');
    }

    public function scopeLetter($query)
    {
        return $query->where('follow_up_type', 'letter');
    }

    public function scopeByDate($query, $date)
    {
        return $query->whereDate('follow_up_date', $date);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('follow_up_date', [$startDate, $endDate]);
    }

    // Accessors & Mutators
    public function getFollowUpTypeBadgeAttribute()
    {
        $badges = [
            'email' => 'bg-blue-100 text-blue-800',
            'phone' => 'bg-green-100 text-green-800',
            'visit' => 'bg-purple-100 text-purple-800',
            'letter' => 'bg-yellow-100 text-yellow-800',
        ];

        return $badges[$this->follow_up_type] ?? 'bg-gray-100 text-gray-800';
    }

    public function getFormattedFollowUpDateAttribute()
    {
        return $this->follow_up_date ? $this->follow_up_date->format('d/m/Y') : '-';
    }

    public function getFormattedFollowUpDateWithMonthAttribute()
    {
        return $this->follow_up_date ? $this->follow_up_date->format('d/m/Y') : '-';
    }

    /**
     * Kolom Type di Riwayat Follow Up. Mas Roy 8 Des 2026: baris dari form Invoice Follow Up
     * (tab Activities / halaman pencarian) memang tanpa Tipe lama, jadi tampil "N/A" seolah tidak
     * tersimpan. Sekarang tampil "Invoice Follow Up - <Feedback>".
     */
    public function getHistoryTypeLabelAttribute(): string
    {
        if (! $this->isInvoiceFollowUpForm()) {
            return $this->follow_up_type_label;
        }

        return 'Invoice Follow Up'.($this->feedback_label ? ' - '.$this->feedback_label : '');
    }

    public function getFollowUpTypeLabelAttribute()
    {
        $labels = [
            'email' => 'Email',
            'phone' => 'Phone Call',
            'visit' => 'Site Visit',
            'letter' => 'Letter',
        ];

        return $labels[$this->follow_up_type] ?? ucfirst((string) $this->follow_up_type);
    }

    public function getFormattedDateAttribute()
    {
        return $this->follow_up_date->format('d M Y');
    }

    public function getFormattedDateTimeAttribute()
    {
        return $this->follow_up_date->format('d M Y H:i');
    }

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($followUp) {
            $followUp->created_by = auth()->id();
        });
        
        static::updating(function ($followUp) {
            $followUp->updated_by = auth()->id();
        });
    }
}
