<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Model;

class AccurateReceipt extends Model
{
    protected $fillable = [
        'accurate_receipt_id',
        'receipt_number',
        'trans_date',
        'customer_no',
        'invoice_number',
        'invoice_id',
        'amount',
    ];

    protected $casts = [
        'trans_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
