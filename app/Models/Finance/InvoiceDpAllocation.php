<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Model;

/** Potongan satu invoice CI atas satu DP (invoice DP KGI atau saldo awal Catalyst). */
class InvoiceDpAllocation extends Model
{
    protected $fillable = ['ci_invoice_id', 'dp_invoice_id', 'dp_opening_id', 'base_amount', 'amount'];

    protected $casts = ['base_amount' => 'decimal:2', 'amount' => 'decimal:2'];

    public function ciInvoice()
    {
        return $this->belongsTo(Invoice::class, 'ci_invoice_id');
    }

    public function dpInvoice()
    {
        return $this->belongsTo(Invoice::class, 'dp_invoice_id');
    }

    public function dpOpening()
    {
        return $this->belongsTo(ContractDpOpening::class, 'dp_opening_id');
    }

    public function dpNumber(): string
    {
        return (string) ($this->dpInvoice?->invoice_number ?? $this->dpOpening?->dp_number ?? '-');
    }
}
