<?php

namespace App\Models;

use App\Http\Traits\AutoFilterable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SerialNumber extends Model
{
    use AutoFilterable, HasFactory, SoftDeletes;

    public const CONDITION_NEW = 'new';

    public const CONDITION_SECOND_READY = 'second_ready';

    public const CONDITION_DAMAGED = 'damaged';

    public const STATUS_LOST = 'lost';

    /**
     * How each stored status is written wherever a user sees it.
     *
     * Public so the Serial Number edit form can be built from the SAME list the list and
     * detail pages display. It used to hardcode its own wording ("Ready", "In Use") while the
     * pages showed another ("In Warehouse", "In Customer"), which is why QA reported the
     * warehouse status as not editable - the option was there, just under a different name.
     *
     * 'available' and 'damaged'/'maintenance' are legacy synonyms kept for existing rows; they
     * are deliberately absent from STATUS_EDIT_LABELS so nobody writes a new one.
     */
    public const STATUS_LABELS = [
        'ready' => 'In Warehouse',
        'available' => 'In Warehouse',
        'broken' => 'Broken',
        'damaged' => 'Broken',
        'on_service' => 'On Service',
        'maintenance' => 'On Service',
        'in_use' => 'In Customer',
        self::STATUS_LOST => 'Hilang',
        'retired' => 'Retired',
        'on_hand' => 'On Hand - Teknisi',
        'on_hand_remove' => 'On Hand Remove - Teknisi',
    ];

    /**
     * The statuses a user may pick in the edit form, in workflow order.
     */
    public const STATUS_EDIT_LABELS = [
        'ready' => 'In Warehouse',
        'on_hand' => 'On Hand - Teknisi',
        'on_hand_remove' => 'On Hand Remove - Teknisi',
        'in_use' => 'In Customer',
        'on_service' => 'On Service',
        'broken' => 'Broken',
        self::STATUS_LOST => 'Hilang',
        'retired' => 'Retired',
    ];

    public const CONDITION_LABELS = [
        self::CONDITION_NEW => 'Baru',
        self::CONDITION_SECOND_READY => 'Bekas / Siap Pakai',
        self::CONDITION_DAMAGED => 'Rusak',
    ];

    protected $fillable = [
        'serial_number',
        'status',
        'condition_status',
        'location_type',
        'location_id',
        'notes',
        'warehouse_id',
        'master_product_id',
        'inventory_receiving_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'status' => 'string',
        'condition_status' => 'string',
        'location_type' => 'string',
        'location_id' => 'integer',
    ];

    // Relationships
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function masterProduct()
    {
        return $this->belongsTo(MasterProduct::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function inventoryReceiving()
    {
        return $this->belongsTo(InventoryReceiving::class);
    }

    public function unitOnWalls()
    {
        return $this->hasMany(UnitOnWall::class);
    }

    public function inventoryIssuingItems()
    {
        return $this->hasMany(InventoryIssuingItem::class);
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

    public function scopeBySerialNumber($query, $serialNumber)
    {
        return $query->where('serial_number', 'like', "%{$serialNumber}%");
    }

    public static function normalizeSerialCode(?string $serialNumber): string
    {
        return trim((string) $serialNumber);
    }

    public function scopeWhereNormalizedSerialNumber($query, string $serialNumber)
    {
        return $query->whereRaw('TRIM(serial_number) = ?', [self::normalizeSerialCode($serialNumber)]);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeByLocationType($query, $locationType)
    {
        return $query->where('location_type', $locationType);
    }

    public function scopeByLocation($query, $locationType, $locationId)
    {
        return $query->where('location_type', $locationType)->where('location_id', $locationId);
    }

    public function scopeReady($query)
    {
        return $query->where('status', 'ready');
    }

    public function scopeBroken($query)
    {
        return $query->where('status', 'broken');
    }

    public function scopeOnService($query)
    {
        return $query->where('status', 'on_service');
    }

    // Legacy support - map available to ready
    public function scopeAvailable($query)
    {
        return $query->whereIn('status', ['ready', 'available']);
    }

    public function scopeInUse($query)
    {
        return $query->where('status', 'in_use');
    }

    public function scopeDamaged($query)
    {
        return $query->whereIn('status', ['broken', 'damaged']);
    }

    public function scopeByConditionStatus($query, string $conditionStatus)
    {
        return $query->where('condition_status', $conditionStatus);
    }

    public function scopeConditionInstallable($query)
    {
        return $query->where(function ($nested) {
            $nested->whereNull('condition_status')
                ->orWhereIn('condition_status', [
                    self::CONDITION_NEW,
                    self::CONDITION_SECOND_READY,
                ]);
        });
    }

    /** Unit Rusak yang fisiknya masih di gudang (tidak terpasang, tidak dibawa teknisi). */
    public function scopeBrokenInWarehouse($query)
    {
        return $query
            ->where(fn ($q) => $q->whereNull('location_type')->orWhereNotIn('location_type', ['customer', 'technician']))
            ->whereNotIn('status', ['on_hand', 'on_hand_remove'])
            ->where(fn ($q) => $q->whereIn('status', ['broken', 'damaged', 'retired'])
                ->orWhere('condition_status', self::CONDITION_DAMAGED))
            ->whereDoesntHave('unitOnWalls', fn ($q) => $q->where('status', 'active'));
    }

    public function scopeInWarehouse($query)
    {
        return $query->where('location_type', 'warehouse');
    }

    public function scopeAtCustomer($query)
    {
        return $query->where('location_type', 'customer');
    }

    public function scopeWithTechnician($query)
    {
        return $query->where('location_type', 'technician');
    }

    public function scopeOnHand($query)
    {
        return $query->where('status', 'on_hand');
    }

    public function scopeOnHandRemove($query)
    {
        return $query->where('status', 'on_hand_remove');
    }

    // Accessors
    public function getStatusTextAttribute()
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', $this->status));
    }

    public function getEffectiveConditionStatusAttribute(): string
    {
        if (in_array($this->status, ['broken', 'damaged', 'retired'], true)) {
            return self::CONDITION_DAMAGED;
        }

        $conditionStatus = $this->condition_status;

        if ($conditionStatus === 'used') {
            return self::CONDITION_SECOND_READY;
        }

        if (array_key_exists((string) $conditionStatus, self::CONDITION_LABELS)) {
            return $conditionStatus;
        }

        return self::CONDITION_NEW;
    }

    public function getConditionLabelAttribute(): string
    {
        return self::CONDITION_LABELS[$this->effective_condition_status] ?? self::CONDITION_LABELS[self::CONDITION_NEW];
    }

    public function getCanInstallAttribute(): bool
    {
        // A unit that is gone or permanently withdrawn can never be installed, whatever its
        // last known condition was. This is checked on STATUS rather than folded into
        // effective_condition_status on purpose: a lost unit is not "Rusak", and reporting it
        // as damaged is exactly what made lost units indistinguishable from broken ones.
        if (in_array($this->status, [self::STATUS_LOST, 'retired'], true)) {
            return false;
        }

        return $this->effective_condition_status !== self::CONDITION_DAMAGED;
    }

    public function getInstallBlockReasonAttribute(): ?string
    {
        if ($this->can_install) {
            return null;
        }

        if ($this->status === self::STATUS_LOST) {
            return 'Unit berstatus Hilang sehingga tidak bisa dipasang.';
        }

        if ($this->status === 'retired') {
            return 'Unit sudah tidak dipakai (Retired) sehingga tidak bisa dipasang.';
        }

        return 'Unit dalam kondisi Rusak sehingga tidak boleh dipasang. Proses retur ke pusat diperlukan.';
    }

    public function getLocationTypeTextAttribute()
    {
        $types = [
            'warehouse' => 'Warehouse',
            'customer' => 'Customer',
            'technician' => 'Technician',
        ];

        return $types[$this->location_type] ?? $this->location_type;
    }

    /**
     * Get effective location type, deriving from relationships if location_type is null
     * This helps handle legacy data where location_type was not set
     */
    public function getEffectiveLocationTypeAttribute()
    {
        // If location_type is already set, return it
        if ($this->location_type) {
            return $this->location_type;
        }

        // Derive from relationships:
        // 1. If SN is in an active unit_on_wall (installed at customer), location is 'customer'
        // Check if relationship is already loaded first (to avoid N+1 queries)
        if ($this->relationLoaded('unitOnWalls')) {
            $activeUnitOnWall = $this->unitOnWalls->first(function ($uow) {
                return $uow->status === 'active';
            });
        } else {
            $activeUnitOnWall = $this->unitOnWalls()->where('status', 'active')->first();
        }

        if ($activeUnitOnWall) {
            return 'customer';
        }

        // 2. If SN has a warehouse_id, location is 'warehouse'
        if ($this->warehouse_id) {
            return 'warehouse';
        }

        // 3. Default to 'warehouse' if nothing else matches
        return 'warehouse';
    }

    /**
     * Get effective location type display text
     */
    public function getEffectiveLocationTypeTextAttribute()
    {
        $types = [
            'warehouse' => 'Warehouse',
            'customer' => 'Customer',
            'technician' => 'Technician',
        ];
        $effectiveType = $this->effective_location_type;

        return $types[$effectiveType] ?? ucfirst($effectiveType);
    }

    public function getIsReadyAttribute()
    {
        return in_array($this->status, ['ready', 'available']); // Legacy support
    }

    public function getIsAvailableAttribute()
    {
        return in_array($this->status, ['ready', 'available']); // Legacy support
    }

    public function getIsInUseAttribute()
    {
        return $this->status === 'in_use';
    }

    public function getIsBrokenAttribute()
    {
        return in_array($this->status, ['broken', 'damaged']); // Legacy support
    }

    public function getIsDamagedAttribute()
    {
        return in_array($this->status, ['broken', 'damaged']); // Legacy support
    }

    public function getIsOnServiceAttribute()
    {
        return in_array($this->status, ['on_service', 'maintenance']); // Legacy support
    }

    public function getIsInWarehouseAttribute()
    {
        return $this->location_type === 'warehouse';
    }

    public function getIsAtCustomerAttribute()
    {
        return $this->location_type === 'customer';
    }

    public function getIsWithTechnicianAttribute()
    {
        return $this->location_type === 'technician';
    }

    public function getIsOnHandAttribute()
    {
        return $this->status === 'on_hand';
    }

    public function getIsOnHandRemoveAttribute()
    {
        return $this->status === 'on_hand_remove';
    }

    public function getFullNameAttribute()
    {
        return $this->serial_number.' - '.($this->masterProduct->name ?? 'Unknown').' - '.($this->warehouse->name ?? 'Unknown');
    }
}
