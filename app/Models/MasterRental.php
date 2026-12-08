<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\HasComprehensiveAuditTrail;

class MasterRental extends Model
{
    use HasFactory, SoftDeletes, HasComprehensiveAuditTrail, \App\Http\Traits\AutoFilterable;

    protected $fillable = [
        'rental_code',
        'rental_name',
        'alias',
        'description',
        'service_frequency_id',
        'category',
        'rental_type',
        'daily_price',
        'monthly_price',
        'lost_unit_price',
        'install_duration',
        'service_duration',
        'unit',
        'has_activation_component',
        'notes',
        'is_active',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'daily_price' => 'decimal:2',
        'monthly_price' => 'decimal:2',
        'lost_unit_price' => 'decimal:2',
        'install_duration' => 'integer',
        'service_duration' => 'integer',
        'has_activation_component' => 'boolean'
    ];

    // Relationships
    public function serviceFrequency()
    {
        return $this->belongsTo(RentalServiceFrequency::class, 'service_frequency_id');
    }

    public function rentalDetails()
    {
        return $this->hasMany(RentalDetail::class);
    }

    public function rentalPrices()
    {
        return $this->hasMany(RentalPrice::class);
    }

    public function contractRentals()
    {
        return $this->hasMany(ContractRental::class);
    }

    public function jobSchedules()
    {
        return $this->hasMany(JobSchedule::class);
    }

    public function materialIssues()
    {
        return $this->hasMany(MaterialIssue::class);
    }

    public function roomRentalUnits()
    {
        return $this->hasMany(RoomRentalUnit::class);
    }

    public function unitOnWalls()
    {
        return $this->hasMany(UnitOnWall::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function rentalComponents()
    {
        return $this->hasMany(RentalComponent::class);
    }

    public function activationComponents()
    {
        return $this->hasMany(RentalComponent::class)->where('is_activation_component', true);
    }

    public function bottomPrices()
    {
        return $this->hasMany(RentalBottomPrice::class);
    }

    public function bottomPricesByBranch($branchId)
    {
        return $this->hasMany(RentalBottomPrice::class)->where('branch_id', $branchId);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * MOM 18 Nov 2026 p3c: Rental Alias master rental diambil dari Master Option "rental_alias"
     * (diisi import Catalyst MsProductCategoryInfo.CategoryName). Disimpan di kolom `alias`.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public static function rentalAliasOptions(?string $keep = null)
    {
        $options = OptionDetail::query()
            ->whereHas('masterOption', fn ($query) => $query->where('name', 'rental_alias'))
            ->where('is_active', true)
            ->orderBy('option_name')
            ->pluck('option_name')
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique()
            ->values();

        // Nilai lama yang tak ada lagi di master option tetap bisa dipilih ulang, bukan hilang diam-diam.
        if (filled($keep) && ! $options->contains($keep)) {
            $options->prepend($keep);
        }

        return $options;
    }

    /**
     * Nama rental di DOKUMEN CETAK (print out SQ, kontrak, invoice) — aturan klien 3 Des 2026
     * (Pak Hengky): alias gunanya menyembunyikan nama rental asli (rahasia perusahaan).
     * - Basis harga 'room'   -> rental alias (fallback nama rental asli bila alias kosong).
     * - Basis harga 'rental' -> nama rental asli.
     * Di layar (UI / detail SQ) selalu nama rental asli; helper ini hanya untuk cetakan.
     * Alias yang isinya sama dengan kode rental (warisan import Catalyst) dianggap kosong.
     */
    public static function printLabel(?string $alias, ?string $rentalName, ?string $rentalCode, ?string $priceBasis, ?string $masterAlias = null): string
    {
        $alias = trim((string) $alias);
        $rentalName = trim((string) $rentalName);
        $rentalCode = trim((string) $rentalCode);

        if ($alias !== '' && $rentalCode !== '' && strcasecmp($alias, $rentalCode) === 0) {
            $alias = '';
        }
        // Habitat 8 Des 2026 (BAL-AG/27-01/0001): alias kontrak hasil import berisi kode rental;
        // pakai alias master (kolom I Category) supaya basis ruangan tetap mencetak alias.
        $masterAlias = trim((string) $masterAlias);
        if ($alias === '' && $masterAlias !== '' && strcasecmp($masterAlias, $rentalCode) !== 0) {
            $alias = $masterAlias;
        }

        if (strtolower(trim((string) $priceBasis)) === 'rental') {
            return $rentalName !== '' ? $rentalName : ($alias !== '' ? $alias : '-');
        }

        return $alias !== '' ? $alias : ($rentalName !== '' ? $rentalName : '-');
    }

    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    public function scopeByServiceFrequency($query, $frequency)
    {
        return $query->where('service_frequency', $frequency);
    }

    // Business Logic Methods
    public function isActive()
    {
        return $this->is_active;
    }

    public function activate()
    {
        $this->is_active = true;
        $this->save();
    }

    public function deactivate()
    {
        $this->is_active = false;
        $this->save();
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        return $this->is_active ? 'Active' : 'Inactive';
    }
    
    // Alias untuk rental_price -> monthly_price
    public function getRentalPriceAttribute()
    {
        return $this->monthly_price;
    }

    public function getDailyPriceFormattedAttribute()
    {
        return currency_symbol().' ' . number_format($this->daily_price, 2, ',', '.');
    }

    public function getMonthlyPriceFormattedAttribute()
    {
        return currency_symbol().' ' . number_format($this->monthly_price, 2, ',', '.');
    }

    public function getRentalTypeTextAttribute()
    {
        return match($this->rental_type) {
            'unit_refill' => 'Unit + Refill',
            'unit_only' => 'Unit Only',
            'refill_only' => 'Refill Only',
            default => 'Unknown'
        };
    }

    /**
     * Tim 2 Des 2026: Rental Type mengikuti komponennya (is_unit di Product Structure).
     * Semua komponen unit -> unit_only, semua bukan unit -> refill_only, campuran ->
     * unit_refill. Null bila belum ada komponen yang bisa dikenali.
     * Urutan pengecekan is_unit sama dengan JobSchedule (label job sudah memakai ini).
     */
    public function componentRentalType(): ?string
    {
        $this->loadMissing([
            'rentalDetails.productCategory',
            'rentalDetails.productType',
            'rentalDetails.masterProduct.productCategory',
            'rentalDetails.masterProduct.productType',
            'rentalDetails.allowedProducts.productCategory',
            'rentalDetails.allowedProducts.productType',
        ]);

        $hasUnit = false;
        $hasNonUnit = false;

        foreach ($this->rentalDetails as $detail) {
            $isUnit = self::detailIsUnit($detail);

            if ($isUnit === true) {
                $hasUnit = true;
            } elseif ($isUnit === false) {
                $hasNonUnit = true;
            }
        }

        if ($hasUnit && $hasNonUnit) {
            return 'unit_refill';
        }

        if ($hasUnit) {
            return 'unit_only';
        }

        return $hasNonUnit ? 'refill_only' : null;
    }

    /**
     * Simpan rental_type hasil componentRentalType() bila berbeda. Return true bila berubah.
     */
    public function syncRentalTypeFromComponents(): bool
    {
        $this->unsetRelation('rentalDetails');
        $derived = $this->componentRentalType();

        if ($derived === null || $derived === $this->rental_type) {
            return false;
        }

        $this->rental_type = $derived;
        $this->save();

        return true;
    }

    public static function detailIsUnit($detail): ?bool
    {
        foreach ([$detail->productCategory, $detail->productType] as $source) {
            if ($source && $source->is_unit !== null) {
                return (bool) $source->is_unit;
            }
        }

        foreach (array_filter([$detail->masterProduct, $detail->effectiveAllowedProducts()->first()]) as $product) {
            foreach ([$product->productCategory, $product->productType] as $source) {
                if ($source && $source->is_unit !== null) {
                    return (bool) $source->is_unit;
                }
            }
        }

        return null;
    }

    public function getHasActivationComponentTextAttribute()
    {
        return $this->has_activation_component ? 'Yes' : 'No';
    }

    public function getComponentCountAttribute()
    {
        return $this->rentalComponents()->count();
    }

    public function getActivationComponentCountAttribute()
    {
        return $this->activationComponents()->count();
    }

    public function hasActivationComponent()
    {
        return $this->activationComponents()->exists();
    }

    public function getBottomPriceForBranch($branchId)
    {
        return $this->bottomPricesByBranch($branchId)->first();
    }

    public function getTotalComponentReplacementPrice()
    {
        return $this->rentalComponents()->sum('replacement_price');
    }

    public function getFormattedTotalComponentReplacementPriceAttribute()
    {
        return currency_symbol().' ' . number_format($this->getTotalComponentReplacementPrice(), 0, ',', '.');
    }
}
