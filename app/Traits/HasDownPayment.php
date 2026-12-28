<?php

namespace App\Traits;

use App\Models\Contract;
use App\Models\Finance\InvoiceDpAllocation;
use App\Services\Finance\DownPaymentService;
use App\Services\Finance\DpServiceInvoiceGenerator;
use App\Services\Finance\InvoiceGenerationService;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fitur DP kontrak, dipakai kedua model invoices (App\Models\Invoice dan App\Models\Finance\Invoice).
 *  - dp_type 'dp': invoice DP per periode TOP kontrak Before Service.
 *  - dp_type 'ci': invoice service bulanan; nilainya dipotong DP periode yang mencakupnya.
 * Setiap perubahan nilai/status salah satunya menghitung ulang potongan seluruh kontrak.
 */
trait HasDownPayment
{
    public const DP_TYPE_DOWN_PAYMENT = 'dp';

    public const DP_TYPE_SERVICE = 'ci';

    /** Kolom yang mengubah nilai atau keberadaan DP/CI. */
    private const DP_TRIGGER_COLUMNS = [
        'invoice_status', 'subtotal', 'discount_amount', 'grand_total', 'total_paid',
        'contract_id', 'billing_group_id', 'period_invoice', 'dp_type',
    ];

    protected static function bootHasDownPayment(): void
    {
        static::saving(function ($invoice) {
            if ($invoice->dp_type === null && $invoice->isDirty(['period_invoice', 'contract_id', 'contract_number'])) {
                $invoice->markAsDownPaymentIfNeeded();
            }
            if ($invoice->isDpServiceInvoice()) {
                $invoice->outstanding = $invoice->outstandingAfterDp();
            }
        });

        static::saved(function ($invoice) {
            if ($invoice->dp_type && ($invoice->wasRecentlyCreated || $invoice->wasChanged(self::DP_TRIGGER_COLUMNS))) {
                $invoice->syncDownPayment();
            }
        });

        static::deleted(fn ($invoice) => $invoice->dp_type ? $invoice->syncDownPayment() : null);
        static::restored(fn ($invoice) => $invoice->dp_type ? $invoice->syncDownPayment() : null);
    }

    public function initializeHasDownPayment(): void
    {
        $this->mergeFillable(['dp_type']);
        $this->mergeCasts(['dp_applied' => 'decimal:2']);
    }

    /** Invoice "Period N" kontrak DP adalah invoice DP, juga yang dibuat manual. */
    private function markAsDownPaymentIfNeeded(): void
    {
        if (! preg_match('/^Period \d+$/', (string) $this->period_invoice)) {
            return;
        }

        if ($this->downPaymentContract()?->usesDownPayment()) {
            $this->dp_type = self::DP_TYPE_DOWN_PAYMENT;
        }
    }

    private function downPaymentContract(): ?Contract
    {
        return $this->contract_id
            ? Contract::find($this->contract_id)
            : ($this->contract_number ? Contract::where('contract_number', $this->contract_number)->first() : null);
    }

    public function syncDownPayment(): void
    {
        if (! $contract = $this->downPaymentContract()) {
            return;
        }

        app(DownPaymentService::class)->syncContract($contract->id);

        if ($this->isDpServiceInvoice() && ($row = static::query()->toBase()->where('id', $this->id)->first(['dp_applied', 'outstanding']))) {
            foreach (['dp_applied', 'outstanding'] as $column) {
                $this->setAttribute($column, $row->{$column});
                $this->syncOriginalAttribute($column);
            }
        }
    }

    public function isDownPaymentInvoice(): bool
    {
        return $this->dp_type === self::DP_TYPE_DOWN_PAYMENT;
    }

    public function isDpServiceInvoice(): bool
    {
        return $this->dp_type === self::DP_TYPE_SERVICE;
    }

    /** CI yang seluruh nilainya tertutup DP: tidak ditagih dan tidak dikirim ke customer. */
    public function isCoveredByDp(): bool
    {
        return $this->isDpServiceInvoice() && (float) $this->dp_applied > 0 && $this->payableAmount() <= 0;
    }

    /** Nilai yang harus dibayar customer: total invoice dikurangi potongan DP. */
    public function payableAmount(): float
    {
        return max(round((float) $this->grand_total - (float) $this->dp_applied, 2), 0);
    }

    /**
     * CI tanpa sisa tagihan: pajak dan Accurate-nya sudah lewat invoice DP. CI yang DP-nya kurang
     * tetap butuh faktur pajak dan masuk Accurate, sebesar sisanya (Pak Hengky 28 Des 2026).
     */
    public function isSettledByDp(): bool
    {
        return $this->isDpServiceInvoice() && $this->payableAmount() <= 0;
    }

    /** PPN dari nilai yang harus dibayar customer. */
    public function payableTaxAmount(): float
    {
        return (float) $this->dp_applied > 0
            ? round((float) $this->tax_amount * $this->payableAmount() / (float) $this->grand_total, 2)
            : (float) $this->tax_amount;
    }

    /**
     * Bagi sisa tagihan CI (sebelum PPN) ke baris-barisnya sesuai porsi; jumlahnya persis sisa itu.
     *
     * @param  array<int, float>  $netAmounts  nilai tiap baris setelah diskon
     * @return array<int, float>
     */
    public function spreadDpRemainder(array $netAmounts): array
    {
        $remainder = round($this->payableAmount() - $this->payableTaxAmount(), 2);
        $total = array_sum($netAmounts);
        $running = $spread = 0.0;

        return array_map(function ($net) use ($remainder, $total, &$running, &$spread) {
            $running += $net;
            $share = round(($total > 0 ? round($remainder * $running / $total, 2) : 0) - $spread, 2);
            $spread += $share;

            return $share;
        }, $netAmounts);
    }

    /** Alasan CI yang tertutup penuh tidak boleh dikirim atau ditandai Paid. */
    public function dpCoveredBlockReason(): ?string
    {
        return $this->isCoveredByDp()
            ? "Invoice {$this->invoice_number} sudah tertutup penuh oleh DP: tidak ada tagihan, jadi tidak dikirim ke customer dan tidak ditandai Paid."
            : null;
    }

    /** Generator yang membuat invoice ini: "Bulan n" (CI) atau "Period n". */
    public function periodGenerator(): InvoiceGenerationService
    {
        return app($this->isDpServiceInvoice() ? DpServiceInvoiceGenerator::class : InvoiceGenerationService::class);
    }

    /** Sisa tagihan CI: total dikurangi pembayaran dan potongan DP. */
    public function outstandingAfterDp(): float
    {
        return max(round($this->payableAmount() - (float) $this->total_paid, 2), 0);
    }

    /** Potongan DP di invoice CI ini. */
    public function dpAllocations()
    {
        return $this->hasMany(InvoiceDpAllocation::class, 'ci_invoice_id');
    }

    /** Potongan yang sudah diambil invoice CI dari invoice DP ini. */
    public function dpUsages()
    {
        return $this->hasMany(InvoiceDpAllocation::class, 'dp_invoice_id');
    }

    /** Kolom nilai untuk SUM: CI hanya dihitung sisanya, supaya nilai DP tidak terhitung dua kali. */
    public static function netOfDpColumn(string $column): Expression|string
    {
        return Schema::hasColumn('invoices', 'dp_applied') ? DB::raw("{$column} - dp_applied") : $column;
    }

    /** Tanpa CI yang lunas oleh DP: fakturnya sudah di invoice DP. Lihat isSettledByDp(). */
    public function scopeWithoutSettledByDp($query)
    {
        if (! Schema::hasColumn('invoices', 'dp_type')) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull('invoices.dp_type')->orWhere('invoices.dp_type', '!=', self::DP_TYPE_SERVICE)
            ->orWhereColumn('invoices.grand_total', '>', 'invoices.dp_applied'));
    }
}
