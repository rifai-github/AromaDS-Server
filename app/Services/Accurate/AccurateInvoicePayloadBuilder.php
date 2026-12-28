<?php

namespace App\Services\Accurate;

use App\Models\Finance\Invoice;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Maps an ERP invoice to the body of Accurate's sales-invoice/save.do.
 *
 * Items must already exist in Accurate; they are referenced by number only.
 * The customer is referenced by customer_code; it must exist in Accurate unless
 * ACCURATE_AUTO_CREATE_CUSTOMER is on (see AccurateCustomerService).
 */
class AccurateInvoicePayloadBuilder
{
    public function build(Invoice $invoice): array
    {
        $invoice->loadMissing(['customer', 'invoiceRentalDetails.masterRental', 'invoiceDetails']);

        $customerNo = trim((string) ($invoice->customer->customer_code ?? ''));
        if ($customerNo === '') {
            throw AccurateException::mapping('Customer invoice ini belum punya kode customer (customer_code) untuk Accurate.');
        }

        if (! $invoice->invoice_date) {
            throw AccurateException::mapping('Tanggal invoice kosong.');
        }

        $taxable = (float) $invoice->tax_amount > 0;

        $payload = [
            'customerNo' => $customerNo,
            'transDate' => $invoice->invoice_date->format('d/m/Y'),
            'description' => $this->description($invoice),
            'taxable' => $taxable,
            'inclusiveTax' => false,
            'detailItem' => $this->lines($invoice, $taxable),
        ];

        if (config('accurate.use_erp_number', true)) {
            $payload['number'] = (string) $invoice->invoice_number;
        }

        if (filled($invoice->po_number)) {
            $payload['poNumber'] = Str::limit((string) $invoice->po_number, 50, '');
        }

        $branchName = $this->branchName($invoice);
        if ($branchName !== null) {
            $payload['branchName'] = $branchName;
        }

        // Invoices raised before discounts moved onto rental lines (and manual
        // header-only invoices) carry the discount on the header only.
        $lineDiscount = (float) $invoice->invoiceRentalDetails->sum('discount_amount');
        $headerDiscount = round((float) $invoice->discount_amount, 2);
        if ((float) $invoice->dp_applied > 0) {
            $payload['detailItem'] = $this->remainderLines($invoice, $payload['detailItem']);
        } elseif ($lineDiscount <= 0 && $headerDiscount > 0) {
            $payload['cashDiscount'] = $headerDiscount;
        }

        return $payload;
    }

    private function lines(Invoice $invoice, bool $taxable): array
    {
        $lines = [];

        foreach ($invoice->invoiceRentalDetails as $detail) {
            $itemNo = $this->rentalItemNo($detail->masterRental?->rental_code);
            if ($itemNo === null) {
                throw AccurateException::mapping(
                    'Rental "'.($detail->rental_name ?: '-').'" belum punya kode item Accurate dan ACCURATE_DEFAULT_ITEM_NO kosong.'
                );
            }

            $line = $this->priceLine(
                $itemNo,
                (string) ($detail->rental_name ?: $detail->masterRental?->rental_name ?: 'Sewa'),
                (int) $detail->quantity,
                (float) $detail->unit_price,
                (float) $detail->total_price,
                $taxable,
                $this->rentalNotes($detail)
            );

            if ((float) $detail->discount_amount > 0) {
                $line['itemCashDiscount'] = round((float) $detail->discount_amount, 2);
            }

            $lines[] = $line;
        }

        foreach ($invoice->invoiceDetails as $detail) {
            $lines[] = $this->priceLine(
                $this->defaultItemNo('Baris manual "'.($detail->description ?: '-').'"'),
                (string) ($detail->description ?: 'Lain-lain'),
                (int) $detail->quantity,
                (float) $detail->unit_price,
                (float) $detail->total_price,
                $taxable,
                null
            );
        }

        // Manual invoices (e.g. termination penalty) may have no lines at all.
        if ($lines === []) {
            $lines[] = $this->priceLine(
                $this->defaultItemNo('Invoice tanpa baris'),
                Str::limit(trim((string) ($invoice->additional_notes ?: 'Invoice '.$invoice->invoice_number)), 100, ''),
                1,
                (float) $invoice->subtotal,
                (float) $invoice->subtotal,
                $taxable,
                null
            );
        }

        return $lines;
    }

    /**
     * Invoice CI yang DP-nya kurang: hanya sisanya yang ditagih, jadi tiap baris dikirim sebagai
     * 1 x bagian sisanya (diskon sudah ikut terhitung).
     */
    private function remainderLines(Invoice $invoice, array $lines): array
    {
        $shares = $invoice->spreadDpRemainder(array_map(
            fn (array $line) => $line['quantity'] * $line['unitPrice'] - ($line['itemCashDiscount'] ?? 0),
            $lines
        ));

        foreach ($lines as $i => $line) {
            $lines[$i] = array_merge(Arr::except($line, 'itemCashDiscount'), [
                'quantity' => 1,
                'unitPrice' => $shares[$i],
                'detailNotes' => Str::limit(trim(($line['detailNotes'] ?? '').' | Sisa setelah potongan DP', ' |'), 250, ''),
            ]);
        }

        return $lines;
    }

    /**
     * quantity x unitPrice must equal the ERP line total. Lines where it does
     * not (free quantity, prorated amounts) are sent as 1 x total so the money
     * matches, with the real quantity kept in the notes.
     */
    private function priceLine(string $itemNo, string $name, int $quantity, float $unitPrice, float $total, bool $taxable, ?string $notes): array
    {
        $quantity = max($quantity, 1);
        $total = round($total, 2);

        if (abs(round($quantity * $unitPrice, 2) - $total) > 0.009) {
            $notes = trim(($notes ? $notes.' | ' : '').'Qty '.$quantity);
            $quantity = 1;
            $unitPrice = $total;
        }

        $line = [
            'itemNo' => $itemNo,
            'detailName' => Str::limit($name, 100, ''),
            'quantity' => $quantity,
            'unitPrice' => round($unitPrice, 2),
            'useTax1' => $taxable,
        ];

        if ($notes !== null && $notes !== '') {
            $line['detailNotes'] = Str::limit($notes, 250, '');
        }

        return $line;
    }

    private function rentalItemNo(?string $rentalCode): ?string
    {
        $code = trim((string) $rentalCode);
        if (config('accurate.item_source', 'rental_code') === 'rental_code' && $code !== '') {
            return $code;
        }

        $default = trim((string) config('accurate.default_item_no'));

        return $default !== '' ? $default : null;
    }

    private function defaultItemNo(string $context): string
    {
        $default = trim((string) config('accurate.default_item_no'));
        if ($default === '') {
            throw AccurateException::mapping($context.' butuh ACCURATE_DEFAULT_ITEM_NO, tapi belum diisi.');
        }

        return $default;
    }

    private function rentalNotes($detail): ?string
    {
        $parts = array_filter([
            $detail->job_no ? 'Job '.$detail->job_no : null,
            $detail->building_name,
            $detail->room_name,
        ], fn ($part) => filled($part));

        return $parts === [] ? null : implode(' / ', $parts);
    }

    private function description(Invoice $invoice): string
    {
        $parts = array_filter([
            'ERP '.$invoice->invoice_number,
            $invoice->contract_number ? 'Kontrak '.$invoice->contract_number : null,
            $invoice->period_invoice ? 'Periode '.$invoice->period_invoice : null,
            $invoice->reference_number ? 'Ref '.$invoice->reference_number : null,
        ]);

        return Str::limit(implode(' | ', $parts), 250, '');
    }

    private function branchName(Invoice $invoice): ?string
    {
        $map = (array) config('accurate.branch_map', []);
        if ($map === [] || ! Schema::hasTable('contracts') || ! Schema::hasTable('branches')) {
            return null;
        }

        $contract = DB::table('contracts')
            ->when(
                $invoice->contract_id,
                fn ($q) => $q->where('id', $invoice->contract_id),
                fn ($q) => $q->where('contract_number', $invoice->contract_number)
            )
            ->first();

        $branchId = $contract->branch_id ?? null;
        if (! $branchId) {
            return null;
        }

        $code = DB::table('branches')->where('id', $branchId)->value('code');
        $name = $code !== null ? ($map[$code] ?? null) : null;

        return filled($name) ? (string) $name : null;
    }
}
