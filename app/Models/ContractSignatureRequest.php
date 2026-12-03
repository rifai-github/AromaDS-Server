<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu link tanda tangan digital kontrak untuk satu penandatangan (internal / customer).
 * Baris-baris dengan `batch` yang sama menandatangani snapshot PDF yang sama.
 *
 * @see \App\Services\Marketing\ContractSignatureService
 */
class ContractSignatureRequest extends Model
{
    public const ROLE_INTERNAL = 'internal';

    public const ROLE_CUSTOMER = 'customer';

    protected $fillable = [
        'contract_id',
        'batch',
        'signer_role',
        'signer_name',
        'signer_position',
        'signer_user_id',
        'signer_contact_id',
        'token',
        'html_path',
        'document_path',
        'document_hash',
        'expires_at',
        'signed_at',
        'signed_name',
        'signature_path',
        'signature_method',
        'signer_ip',
        'signer_user_agent',
        'final_document_path',
        'revoked_at',
        'created_by',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'signed_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = [
        'token',
    ];

    public function contract()
    {
        return $this->belongsTo(Contract::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Peran penandatangan customer per slot kontrak (customer_signing_1..4_id). Slot 1 tetap
     * 'customer' supaya batch lama (sebelum 3 Des 2026, hanya 1 customer) tetap terbaca.
     */
    public static function customerRole(int $slot): string
    {
        return $slot <= 1 ? self::ROLE_CUSTOMER : self::ROLE_CUSTOMER.'_'.$slot;
    }

    public static function isCustomerRole(?string $role): bool
    {
        return $role === self::ROLE_CUSTOMER || (is_string($role) && str_starts_with($role, self::ROLE_CUSTOMER.'_'));
    }

    public function customerSlot(): ?int
    {
        if (! self::isCustomerRole($this->signer_role)) {
            return null;
        }

        return $this->signer_role === self::ROLE_CUSTOMER ? 1 : (int) substr($this->signer_role, strlen(self::ROLE_CUSTOMER) + 1);
    }

    public function roleLabel(): string
    {
        if ($this->signer_role === self::ROLE_INTERNAL) {
            return 'Pihak Pink';
        }

        $slot = $this->customerSlot();

        return $slot && $slot > 1 ? 'Pihak Customer (Penandatangan '.$slot.')' : 'Pihak Customer';
    }

    public function publicUrl(): string
    {
        return route('contract-signatures.public.show', $this->token);
    }
}
