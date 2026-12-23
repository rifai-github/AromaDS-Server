<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\AutoFilterable;

class BankPayment extends Model
{
    use HasFactory, SoftDeletes, AutoFilterable;

    protected $fillable = [
        'bank_id',
        'account_name',
        'payment_type_name',
        'account_number',
        'branch_name',
        'address',
        'phone',
        'fax',
        'is_default_va',
        'bank_va_number',
        'start_number',
        'end_number',
        'length',
        'current_number',
        'is_active',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default_va' => 'boolean',
    ];

    protected $appends = ['option_label', 'va_suffix_length'];

    /**
     * Tim 30 Nov 2026: VA Length = total digit nomor VA TERMASUK prefix (prefix 00007 + 300001 =
     * 11 digit). Panjang nomor urut = VA Length - panjang prefix. Setting lama yang VA Length-nya
     * tidak lebih panjang dari prefix tetap dibaca sebagai panjang nomor urut. 0 = bebas.
     */
    public function getVaSuffixLengthAttribute(): int
    {
        $length = (int) ($this->attributes['length'] ?? 0);
        if ($length <= 0) {
            return 0;
        }

        $prefixLength = strlen(preg_replace('/\D/', '', (string) ($this->attributes['bank_va_number'] ?? '')));

        return $length > $prefixLength ? $length - $prefixLength : $length;
    }

    /**
     * Tim 30 Nov 2026: label dropdown yang membedakan rekening dengan nama pemilik sama, mis.
     * "BCA VA 3727777116 - PT PINK SERVICES INDONESIA" (tanpa nama bank; tampilan menambahkannya).
     */
    public function getOptionLabelAttribute(): string
    {
        $typeName = trim((string) ($this->attributes['payment_type_name'] ?? ''));
        $accountName = trim((string) ($this->attributes['account_name'] ?? ''));

        return $typeName !== '' && $typeName !== $accountName
            ? $typeName.($accountName !== '' ? ' - '.$accountName : '')
            : $accountName;
    }

    // Relationships
    public function bank()
    {
        return $this->belongsTo(\App\Models\Bank::class, 'bank_id');
    }


    public function virtualAccounts()
    {
        return $this->hasMany(VirtualAccount::class);
    }

    public function virtualAccountImports()
    {
        return $this->hasMany(VirtualAccountImport::class);
    }

    public function virtualAccountExports()
    {
        return $this->hasMany(VirtualAccountExport::class);
    }

    public function virtualAccountImportTransactions()
    {
        return $this->hasMany(VirtualAccountImportTransaction::class, 'bank_id', 'bank_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeByBank($query, $bankId)
    {
        return $query->where('bank_id', $bankId);
    }


    public function scopeDefaultVa($query)
    {
        return $query->where('is_default_va', true);
    }

    // Additional helper methods for better functionality
    public function getFormattedAccountNumber()
    {
        return $this->account_number ? preg_replace('/(.{4})/', '$1 ', $this->account_number) : '-';
    }

    public function getFullBankInfo()
    {
        return $this->bank ? "{$this->bank->name} - {$this->account_name}" : '-';
    }

    /** Baris rekening di "Payment to" print kontrak & invoice, urutan seperti Catalyst. */
    public function printLines(): array
    {
        return array_values(array_filter([
            $this->payment_type_name ?: ($this->bank?->bank_name ?: $this->bank?->name),
            $this->branch_name,
            $this->account_number,
            $this->address,
        ], 'filled'));
    }

    public function isDefaultVa()
    {
        return $this->is_default_va;
    }

    public function isActive()
    {
        return $this->is_active;
    }
}
