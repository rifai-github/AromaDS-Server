<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\Finance\ContractDpOpening;
use App\Models\Finance\Invoice;
use App\Services\Finance\DownPaymentService;
use App\Services\System\CatalystSourceConnectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saldo awal DP dari Catalyst (cut-off 31 Des 2026): satu baris contract_dp_openings per invoice DP
 * Catalyst (FINDPCustList berstatus P) milik kontrak Before Service di KGI, beserta yang sudah dipotong
 * invoice Catalyst sebelum tanggal go-live DP dan yang sudah dibayar. Bukan baris invoices, jadi tidak
 * terkirim ke customer, tidak diexport pajak, dan tidak masuk Accurate.
 *
 * Default dry-run; --apply menulis. Aman diulang: baris dicocokkan per nomor DP. DP yang periodenya
 * masih punya invoice DP KGI (belum cancelled) dilewati supaya tidak dobel. Catalyst hanya dibaca.
 */
class ImportCatalystDpOpenings extends Command
{
    protected $signature = 'dp:import-catalyst-openings
        {--apply : Tulis ke database}
        {--contract= : Hanya satu nomor kontrak}';

    protected $description = 'Ambil saldo awal DP kontrak dari Catalyst (default dry-run)';

    public function handle(CatalystSourceConnectionService $source, DownPaymentService $downPayments): int
    {
        $contracts = Contract::with('quotation')
            ->whereHas('quotation', fn ($query) => $query->whereRaw("LOWER(COALESCE(payment_method, billing_methods, '')) LIKE '%before%'"))
            ->when($this->option('contract'), fn ($query, $number) => $query->where('contract_number', $number))
            ->withSum('contractRentals as price_per_top', 'total_price')
            ->get()
            ->keyBy('contract_number');

        $rows = $this->catalystRows($source, $contracts->keys()->all());
        $kgiInvoices = Invoice::whereIn('contract_id', $contracts->pluck('id'))
            ->where('dp_type', Invoice::DP_TYPE_DOWN_PAYMENT)
            ->where('invoice_status', '!=', Invoice::STATUS_CANCELLED)
            ->get(['id', 'contract_id', 'invoice_number', 'invoice_status', 'period_invoice'])
            ->groupBy(fn (Invoice $invoice) => $invoice->contract_id.'|'.$invoice->period_invoice);

        $conflicts = $invalid = $priceDiffers = [];
        $accepted = collect();
        foreach ($rows as $row) {
            $contract = $contracts[$row->contract_number];
            if ($row->period < 1 || $row->base <= 0 || $row->used > $row->base + 1) {
                $invalid[] = [$row->number, $row->contract_number, $row->period, $this->money($row->base), $this->money($row->used)];

                continue;
            }
            if ($existing = $kgiInvoices->get($contract->id.'|Period '.$row->period)) {
                $conflicts[] = [$row->number, $row->contract_number, $row->period, $existing->map(fn ($invoice) => "{$invoice->invoice_number} ({$invoice->invoice_status})")->implode(', ')];

                continue;
            }
            if (abs($row->base - (float) $contract->price_per_top) > 5) {
                $priceDiffers[] = [$row->number, $row->contract_number, $row->period, $this->money($row->base), $this->money((float) $contract->price_per_top)];
            }
            $accepted->push([
                'contract_id' => $contract->id,
                'dp_number' => $row->number,
                'period_number' => $row->period,
                'dp_date' => $row->date,
                'base_total' => $row->base,
                'base_used' => $row->used,
                'grand_total' => $row->total,
                'paid_total' => $row->paid,
            ]);
        }

        $this->section('DP Catalyst dilewati: datanya tidak wajar', ['Nomor DP', 'Kontrak', 'Periode', 'Nilai DP', 'Terpakai'], $invalid);
        $this->section('DP Catalyst dilewati: periodenya sudah punya invoice DP di KGI. Batalkan invoice KGI-nya bila DP Catalyst yang benar, lalu jalankan lagi', ['Nomor DP', 'Kontrak', 'Periode', 'Invoice KGI'], $conflicts);
        $this->section('Perlu dicek: nilai DP Catalyst beda dengan harga per TOP kontrak di KGI (tetap diambil)', ['Nomor DP', 'Kontrak', 'Periode', 'Nilai DP', 'Harga per TOP'], $priceDiffers);

        $stored = ContractDpOpening::whereIn('contract_id', $contracts->pluck('id'))->get()->keyBy('dp_number');
        $missing = $stored->keys()->diff($rows->pluck('number'));
        if ($missing->isNotEmpty()) {
            $this->warn('Ada di saldo awal KGI tapi tidak lagi berstatus P di Catalyst (tidak diubah): '.$missing->implode(', '));
        }

        $changed = $accepted->filter(function (array $values) use ($stored) {
            $opening = $stored[$values['dp_number']] ?? new ContractDpOpening;

            return $opening->fill($values)->isDirty();
        });

        $this->table(['', 'Jumlah DP', 'Kontrak', 'Nilai DP', 'Terpakai', 'Sisa (sebelum PPN)'], [[
            'Saldo awal',
            $accepted->count(),
            $accepted->unique('contract_id')->count(),
            $this->money($accepted->sum('base_total')),
            $this->money($accepted->sum('base_used')),
            $this->money($accepted->sum(fn ($row) => max($row['base_total'] - $row['base_used'], 0))),
        ]]);
        $this->info("Baru atau berubah: {$changed->count()} DP. Terpakai = invoice Catalyst sebelum ".DownPaymentService::startDate()->toDateString().'.');

        if (! $this->option('apply')) {
            $this->warn('Dry-run: tidak ada yang ditulis. Tambahkan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changed, $downPayments) {
            foreach ($changed as $values) {
                ContractDpOpening::updateOrCreate(['dp_number' => $values['dp_number']], $values);
            }
            $changed->pluck('contract_id')->unique()->each(fn ($contractId) => $downPayments->syncContract((int) $contractId));
        });
        $this->info("Tersimpan: {$changed->count()} DP.");

        return self::SUCCESS;
    }

    /** @return Collection<int, object{number: string, contract_number: string, period: int, date: string, base: float, total: float, used: float, paid: float}> */
    private function catalystRows(CatalystSourceConnectionService $source, array $contractNumbers): Collection
    {
        $catalyst = DB::connection($source->connectionName());
        $rows = collect();

        // SQL Server membatasi 2.100 parameter per kueri.
        foreach (array_chunk($contractNumbers, 1000) as $numbers) {
            $dps = $catalyst->table('FINDPCustList')
                ->where('Status', 'P')
                ->whereIn('SONo', $numbers)
                ->orderBy('SONo')
                ->orderBy('TransNmbr')
                ->get(['TransNmbr', 'SONo', 'TransDate', 'DPPeriod', 'BaseForex', 'TotalForex']);

            foreach ($dps->chunk(1000) as $chunk) {
                $dpNumbers = $chunk->pluck('TransNmbr')->all();
                $used = $catalyst->table('FINCustInvDP as d')
                    ->join('FINCustInvHd as h', 'h.TransNmbr', '=', 'd.TransNmbr')
                    ->where('h.Status', 'P')
                    ->where('h.TransDate', '<', DownPaymentService::startDate()->toDateString())
                    ->whereIn('d.DPNo', $dpNumbers)
                    ->groupBy('d.DPNo')
                    ->selectRaw('d.DPNo as dp_number, SUM(d.BaseToPaidForex) as amount')
                    ->pluck('amount', 'dp_number');
                $paid = $catalyst->table('FINReceiptInvDP as d')
                    ->join('FINReceiptHd as h', 'h.TransNmbr', '=', 'd.TransNmbr')
                    ->where('h.Status', 'P')
                    ->whereIn('d.ReffNmbr', $dpNumbers)
                    ->groupBy('d.ReffNmbr')
                    ->selectRaw('d.ReffNmbr as dp_number, SUM(d.TotalToPaid) as amount')
                    ->pluck('amount', 'dp_number');

                foreach ($chunk as $dp) {
                    $rows->push((object) [
                        'number' => $dp->TransNmbr,
                        'contract_number' => $dp->SONo,
                        'period' => (int) $dp->DPPeriod,
                        'date' => substr((string) $dp->TransDate, 0, 10),
                        'base' => round((float) $dp->BaseForex, 2),
                        'total' => round((float) $dp->TotalForex, 2),
                        'used' => round((float) ($used[$dp->TransNmbr] ?? 0), 2),
                        'paid' => round((float) ($paid[$dp->TransNmbr] ?? 0), 2),
                    ]);
                }
            }
        }

        return $rows;
    }

    private function section(string $title, array $headers, array $rows): void
    {
        if ($rows) {
            $this->warn($title.' ('.count($rows).'):');
            $this->table($headers, $rows);
        }
    }

    private function money(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
