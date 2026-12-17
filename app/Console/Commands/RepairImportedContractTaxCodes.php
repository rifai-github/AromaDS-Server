<?php

namespace App\Console\Commands;

use App\Http\Controllers\Finance\InvoiceController;
use App\Models\Finance\Invoice;
use App\Services\Finance\InvoiceTaxResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 17 Des 2026: Kode PPN customer import Catalyst 3 digit ("070") tidak dikenali,
 * sehingga invoice draft kontrak import memakai 01. Hitung ulang dari Kode PPN customer, hanya
 * untuk kontrak yang Kode PPN-nya belum dipilih dan invoice yang belum masuk CoreTax.
 */
class RepairImportedContractTaxCodes extends Command
{
    protected $signature = 'invoices:repair-imported-tax-code
        {--apply : Tulis perubahan (default hanya laporan)}
        {--show=30 : Jumlah baris yang ditampilkan}';

    protected $description = 'Perbaiki Kode PPN 01 di invoice draft kontrak import sesuai Kode PPN customer';

    public function handle(InvoiceTaxResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $perCode = [];

        Invoice::query()
            ->with('customer')
            ->where('invoice_status', 'draft')
            ->where('tax_code', InvoiceTaxResolver::DEFAULT_TAX_CODE)
            ->where(fn ($q) => $q->whereNull('coretax_faktur_number')->orWhere('coretax_faktur_number', ''))
            ->where(fn ($q) => $q->whereNull('is_tax_exported')->orWhere('is_tax_exported', false))
            ->whereIn('contract_id', DB::table('contracts')->select('id')
                ->where(fn ($q) => $q->whereNull('ppn_code')->orWhere('ppn_code', '')))
            ->chunkById(200, function ($invoices) use ($resolver, $apply, &$rows, &$perCode) {
                foreach ($invoices as $invoice) {
                    $code = $resolver->resolve($invoice->customer, null, $invoice->invoice_date)['tax_code'];
                    if ($code === $invoice->tax_code) {
                        continue;
                    }

                    $before = (float) $invoice->tax_amount;
                    if ($apply) {
                        DB::transaction(function () use ($invoice, $code) {
                            $invoice->forceFill(['tax_code' => $code])->save();
                            app(InvoiceController::class)->recalculate($invoice);
                        });
                    }

                    $perCode[$code] = ($perCode[$code] ?? 0) + 1;
                    $rows[] = [
                        $invoice->invoice_number ?: '#'.$invoice->id,
                        $invoice->contract_number,
                        '01 -> '.$code,
                        number_format($before, 0, ',', '.'),
                        $apply ? number_format((float) $invoice->tax_amount, 0, ',', '.') : '-',
                    ];
                }
            });

        $this->table(['Invoice', 'Kontrak', 'Kode PPN', 'PPN lama', 'PPN baru'], array_slice($rows, 0, (int) $this->option('show')));
        $this->line(count($rows).' invoice draft. '.collect($perCode)->map(fn ($n, $code) => "{$code}: {$n}")->implode(', '));
        if (! $apply) {
            $this->warn('Dry-run: belum ada yang ditulis. Jalankan ulang dengan --apply untuk menyimpan.');
        }

        return self::SUCCESS;
    }
}
