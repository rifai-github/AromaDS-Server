<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Http\Traits\HasBillingTaxIdentity;
use App\Models\User;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Building;
use App\Models\Finance\Invoice;
use Carbon\Carbon;

class BillingGroup extends Model
{
    use HasBillingTaxIdentity, HasFactory, SoftDeletes;

    public const TRANSACTION_NUMBER_PATTERN = '/^ADS-BIL-\d{2}\/\d+$/';

    protected $fillable = [
        'billing_group_name',
        'transaction_number',
        'customer_id',      // Parent dari Billing Group adalah Customer
        'contract_id',      // Contract yang menggunakan billing group ini (nullable, karena bisa reuse)
        'branch_id',        // Cabang nomor invoice; kosong = otomatis (lihat invoiceBranch())
        'billing_frequency',
        'billing_start_date',
        'billing_end_date',
        'billing_amount',
        'is_active',
        'pic_name',
        'pic_phone',
        'pic_email',
        'pic_address',
        'province_id',      // Wilayah alamat penagihan (Pak Hengky 17 Des 2026), lihat ADDRESS_REGION_RULES
        'city_id',
        'district_id',
        'subdistrict_id',
        'postal_code',
        'npwp_number',
        'npwp_name',
        'npwp_address',
        'tax_type',      // NPWP, NIK, or NITKU
        'tax_number',   // Nomor NPWP/NIK/NITKU yang dipilih
        'ppn_code',
        'npwp',
        'nitku',
        'nik',
        'invoice_type',
        'payment_method',
        'virtual_account_number',
        'bank_name',
        'created_by',
        'updated_by',
    ];

    /** Wilayah alamat penagihan, isiannya sama dengan master Building. */
    public const ADDRESS_REGION_RULES = [
        'province_id' => 'nullable|exists:provinces,id',
        'city_id' => 'nullable|exists:cities,id',
        'district_id' => 'nullable|exists:districts,id',
        'subdistrict_id' => 'nullable|exists:subdistricts,id',
        'postal_code' => 'nullable|string|max:10',
    ];

    protected $casts = [
        'billing_start_date' => 'date',
        'billing_end_date' => 'date',
        'billing_amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * QA 26 Nov 2026: setiap Billing Group punya nomor transaksi ADS-BIL-MM/XXXX. Kode Catalyst
     * dipakai apa adanya (nama yang sudah berformat itu); Billing Group baru dari ERP diberi nomor
     * berikutnya: MM = bulan dibuat, XXXX = urutan tertinggi prefix itu + 1 (tanpa reset tahunan,
     * sama seperti nomor Catalyst). Salinan (pakai BG lama, switching, merge) membawa nomornya.
     */
    protected static function booted(): void
    {
        static::creating(function (self $billingGroup) {
            if (filled($billingGroup->transaction_number) || ! static::supportsTransactionNumber()) {
                return;
            }

            $name = trim((string) $billingGroup->billing_group_name);
            if (preg_match(self::TRANSACTION_NUMBER_PATTERN, $name)) {
                $billingGroup->transaction_number = $name;

                return;
            }

            // Jawaban tim 28 Nov 2026: penomoran ADS-BIL dari KGI baru dimulai 1 Jan 2027. Sampai
            // itu Catalyst masih menerbitkan nomor, jadi BG baru dari KGI belum diberi nomor agar
            // tidak bentrok dengan nomor Catalyst.
            if (now()->lt(static::transactionNumberingStartsAt())) {
                return;
            }

            $billingGroup->transaction_number = static::nextTransactionNumber();
        });
    }

    public static function transactionNumberingStartsAt(): Carbon
    {
        return Carbon::parse(config('finance.billing_group_numbering_start', '2027-01-01'))->startOfDay();
    }

    public static function supportsTransactionNumber(): bool
    {
        static $supported = null;

        if (app()->runningUnitTests()) {
            return \Illuminate\Support\Facades\Schema::hasColumn('billing_groups', 'transaction_number');
        }

        return $supported ??= \Illuminate\Support\Facades\Schema::hasColumn('billing_groups', 'transaction_number');
    }

    public static function nextTransactionNumber(?Carbon $date = null): string
    {
        $prefix = 'ADS-BIL-'.($date ?? now())->format('m').'/';

        $max = static::withTrashed()
            ->where('transaction_number', 'like', $prefix.'%')
            ->lockForUpdate()
            ->pluck('transaction_number')
            ->map(fn ($number) => (int) substr((string) $number, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public function getDisplayTransactionNumberAttribute(): string
    {
        return $this->transaction_number ?: ($this->billing_group_name ?: ('Billing Group #'.$this->id));
    }

    // Relationships
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function contract()
    {
        return $this->belongsTo(Contract::class);
    }

    public function branch()
    {
        return $this->belongsTo(\App\Models\Branch::class);
    }

    /**
     * DR 17 Des 2026 14.31: cabang nomor invoice = cabang Billing Group (pilihan tersimpan /
     * Catalyst), selain itu cabang gedung yang alamatnya jadi alamat penagihan. Null = alamat
     * penagihan bukan alamat salah satu gedungnya, pemanggil memakai cabang kontrak.
     */
    public function invoiceBranch(): ?\App\Models\Branch
    {
        if ($this->branch?->is_active) {
            return $this->branch;
        }

        $resolver = app(\App\Services\Operational\BuildingBranchResolver::class);
        if ($regionBranch = $resolver->operationalAreaBranch($this)) {
            return $regionBranch;
        }

        $address = mb_strtolower((string) $this->pic_address);
        $building = $this->buildings->first(function ($building) use ($address) {
            $buildingAddress = mb_strtolower(trim((string) $building->address));

            // Alamat isian "-" / "." bukan alamat.
            return mb_strlen($buildingAddress) > 3 && str_contains($address, $buildingAddress);
        });

        return $resolver->effectiveBranch($building);
    }

    /** Alamat penagihan untuk dicetak: wilayah yang belum tertulis di alamatnya ditambahkan di belakang. */
    public function billingAddressText(): ?string
    {
        $address = trim((string) $this->pic_address);
        if ($address === '') {
            return null;
        }

        $typed = $address;
        foreach ([$this->subdistrict?->name, $this->district?->name, $this->city?->name, $this->province?->name, $this->postal_code] as $part) {
            $name = preg_replace('/^(KOTA|KABUPATEN|KAB\.?)\s+/i', '', trim((string) $part));
            // "Jl. Raya Manyar" adalah nama jalan, bukan kecamatan Manyar.
            if ($name !== '' && ! preg_match('/(?<!\w)(?<!jl )(?<!jl\. )(?<!jln )(?<!jln\. )(?<!jalan )(?<!raya )'.preg_quote($name, '/').'(?!\w)/iu', $typed)) {
                $address .= ', '.trim((string) $part);
            }
        }

        return $address;
    }

    /**
     * Bank Payment yang dipilih di billing group. billing_groups tidak menyimpan bank_payment_id;
     * form menyimpan teks "Bank - Nama Akun (No Rekening)" di virtual_account_number dan nama
     * bank di bank_name.
     */
    public function selectedBankPayment(): ?\App\Models\BankPayment
    {
        if (! empty($this->bank_payment_id)) {
            $byId = \App\Models\BankPayment::find($this->bank_payment_id);
            if ($byId) {
                return $byId;
            }
        }

        if (preg_match('/\(([^()]+)\)\s*$/', (string) $this->virtual_account_number, $match)) {
            $byAccount = \App\Models\BankPayment::where('account_number', trim($match[1]))
                ->orderByDesc('is_active')
                ->first();
            if ($byAccount) {
                return $byAccount;
            }
        }

        $bankName = trim((string) $this->bank_name);
        if ($bankName !== '') {
            $matches = \App\Models\BankPayment::where('is_active', true)
                ->whereHas('bank', fn ($bank) => $bank->where('bank_name', $bankName)->orWhere('name', $bankName))
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        return null;
    }

    public function province()
    {
        return $this->belongsTo(\App\Models\Province::class);
    }

    public function city()
    {
        return $this->belongsTo(\App\Models\City::class);
    }

    public function district()
    {
        return $this->belongsTo(\App\Models\District::class);
    }

    public function subdistrict()
    {
        return $this->belongsTo(\App\Models\Subdistrict::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function buildings()
    {
        return $this->belongsToMany(Building::class, 'billing_group_buildings', 'billing_group_id', 'building_id')
                    ->withPivot('billing_amount', 'notes', 'is_active', 'created_by', 'updated_by', 'created_at', 'updated_at')
                    ->wherePivotNull('deleted_at')
                    ->withTimestamps();
    }

    public function billingGroupBuildings()
    {
        return $this->hasMany(BillingGroupBuilding::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeInactive($query)
    {
        return $query->where('is_active', false);
    }

    public function scopeMonthly($query)
    {
        return $query->where('billing_frequency', 'monthly');
    }

    public function scopeQuarterly($query)
    {
        return $query->where('billing_frequency', 'quarterly');
    }

    public function scopeYearly($query)
    {
        return $query->where('billing_frequency', 'yearly');
    }

    public function scopeOneTime($query)
    {
        return $query->where('billing_frequency', 'one_time');
    }

    // Accessors & Mutators
    public function getFormattedAmountAttribute()
    {
        return currency_symbol().' ' . number_format($this->billing_amount, 0, ',', '.');
    }

    public function getFrequencyBadgeAttribute()
    {
        $badges = [
            'monthly' => 'bg-blue-100 text-blue-800',
            'quarterly' => 'bg-green-100 text-green-800',
            'yearly' => 'bg-purple-100 text-purple-800',
            'one_time' => 'bg-yellow-100 text-yellow-800',
        ];

        return $badges[$this->billing_frequency] ?? 'bg-gray-100 text-gray-800';
    }

    public function getFrequencyLabelAttribute()
    {
        $labels = [
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
            'yearly' => 'Yearly',
            'one_time' => 'One Time',
        ];

        return $labels[$this->billing_frequency] ?? ucfirst($this->billing_frequency);
    }

    public function getStatusBadgeAttribute()
    {
        return $this->is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800';
    }

    public function getStatusLabelAttribute()
    {
        return $this->is_active ? 'Active' : 'Inactive';
    }

    public function getDurationAttribute()
    {
        if (!$this->billing_end_date) {
            return 'Ongoing';
        }

        return $this->billing_start_date->format('d/m/Y') . ' - ' . $this->billing_end_date->format('d/m/Y');
    }

    public function getFormattedStartDateAttribute()
    {
        return $this->billing_start_date ? $this->billing_start_date->format('d/m/Y') : '-';
    }

    public function getFormattedEndDateAttribute()
    {
        return $this->billing_end_date ? $this->billing_end_date->format('d/m/Y') : '-';
    }

    // New accessors for enhanced fields
    public function getInvoiceTypeBadgeAttribute()
    {
        $badges = [
            'hard_copy' => 'bg-blue-100 text-blue-800',
            'soft_copy' => 'bg-green-100 text-green-800',
            'both' => 'bg-purple-100 text-purple-800',
            'manual' => 'bg-yellow-100 text-yellow-800',
        ];

        return $badges[$this->invoice_type] ?? 'bg-gray-100 text-gray-800';
    }

    public function getInvoiceTypeLabelAttribute()
    {
        $labels = [
            'hard_copy' => 'Hard Copy',
            'soft_copy' => 'Soft Copy',
            'both' => 'Both',
            'manual' => 'Manual',
        ];

        return $labels[$this->invoice_type] ?? ucfirst($this->invoice_type);
    }

    public function getPaymentMethodBadgeAttribute()
    {
        $badges = [
            'va_bca' => 'bg-blue-100 text-blue-800',
            'va_mandiri' => 'bg-red-100 text-red-800',
            'transfer' => 'bg-green-100 text-green-800',
            'cash' => 'bg-yellow-100 text-yellow-800',
        ];

        return $badges[$this->payment_method] ?? 'bg-gray-100 text-gray-800';
    }

    public function getPaymentMethodLabelAttribute()
    {
        $labels = [
            'va_bca' => 'Virtual Account BCA',
            'va_mandiri' => 'Virtual Account Mandiri',
            'transfer' => 'Bank Transfer',
            'cash' => 'Cash',
        ];

        return $labels[$this->payment_method] ?? ucfirst($this->payment_method);
    }

    public function getHasPicInfoAttribute()
    {
        return !empty($this->pic_name) && !empty($this->pic_phone);
    }

    public function getHasNpwpInfoAttribute()
    {
        return !empty($this->npwp_number) && !empty($this->npwp_name);
    }

    public function getHasPaymentInfoAttribute()
    {
        return !empty($this->payment_method) && !empty($this->virtual_account_number);
    }

    public function getTotalBuildingsAttribute()
    {
        return $this->buildings()->count();
    }

    public function getTotalBuildingsAmountAttribute()
    {
        return $this->billingGroupBuildings()->sum('billing_amount');
    }
}
