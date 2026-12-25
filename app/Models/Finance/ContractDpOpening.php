<?php

namespace App\Models\Finance;

use App\Models\Contract;
use Illuminate\Database\Eloquent\Model;

/** Saldo awal DP yang ditagih di Catalyst sebelum go-live (diisi command dp:import-catalyst-openings). */
class ContractDpOpening extends Model
{
    protected $fillable = [
        'contract_id', 'dp_number', 'period_number', 'dp_date',
        'base_total', 'base_used', 'grand_total', 'paid_total',
    ];

    protected $casts = [
        'dp_date' => 'date',
        'period_number' => 'integer',
        'base_total' => 'decimal:2',
        'base_used' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'paid_total' => 'decimal:2',
    ];

    public function contract()
    {
        return $this->belongsTo(Contract::class);
    }
}
