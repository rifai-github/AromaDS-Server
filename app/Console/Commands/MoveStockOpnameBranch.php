<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\StockOpname;
use App\Models\StockOpnameDetail;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 16 Des 2026: JKT-SO/26-12/0001 seharusnya Palembang dan JKT-SO/26-12/0002 Lampung
 * (dibuat oleh admin Jakarta di Gudang Jakarta). Opname yang belum selesai dipindah ke cabang +
 * gudang aktifnya: nomor mengikuti kode cabang baru, Stock Sistem diambil ulang dari gudang tujuan
 * (produk gudang tujuan yang belum ada di daftar ikut ditambah), Stock Fisik & SN hasil scan tetap.
 *
 * Default dry-run; --apply untuk menulis.
 */
class MoveStockOpnameBranch extends Command
{
    protected $signature = 'stock-opnames:move-branch
        {opname : Nomor opname, mis. JKT-SO/26-12/0001}
        {branch : Kode cabang tujuan, mis. PLB}
        {--warehouse= : ID gudang tujuan bila cabang punya lebih dari satu gudang aktif}
        {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Pindahkan Stock Opname yang belum selesai ke cabang/gudang lain';

    public function handle(): int
    {
        $opname = StockOpname::where('opname_number', $this->argument('opname'))
            ->orWhere('opname_no', $this->argument('opname'))
            ->first();
        $branch = Branch::where('code', $this->argument('branch'))->first();
        if (! $opname || ! $branch) {
            $this->error('Opname atau kode cabang tidak ditemukan.');

            return self::FAILURE;
        }
        if (! in_array($opname->status, ['draft', 'in-progress'], true)) {
            $this->error("Status opname {$opname->status}: hanya draft/in-progress yang bisa dipindah.");

            return self::FAILURE;
        }

        $warehouses = Warehouse::where('branch_id', $branch->id)->where('is_active', true)
            ->when($this->option('warehouse'), fn ($q, $id) => $q->whereKey($id))
            ->get();
        if ($warehouses->count() !== 1) {
            $this->error("Gudang aktif cabang {$branch->code}: {$warehouses->count()}. Pilih dengan --warehouse=ID.");

            return self::FAILURE;
        }
        $warehouse = $warehouses->first();

        $details = $opname->stockOpnameDetails()->get();
        $stock = WarehouseProduct::where('warehouse_id', $warehouse->id)->pluck('quantity', 'master_product_id');
        $missing = $stock->keys()->diff($details->pluck('master_product_id'));
        $changed = $details->filter(fn ($d) => (int) $d->system_stock !== (int) ($stock[$d->master_product_id] ?? 0));

        $this->info("{$opname->opname_number} ({$opname->status}) -> cabang {$branch->code} / {$warehouse->name}");
        $this->line("Baris: {$details->count()}, Stock Sistem berubah: {$changed->count()}, produk gudang tujuan ditambah: {$missing->count()}");
        $this->line('Stock Fisik terisi: '.$details->whereNotNull('physical_stock')->count().' (tidak diubah)');

        if (! $this->option('apply')) {
            $this->warn('Dry-run. Jalankan lagi dengan --apply untuk menulis.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($opname, $branch, $warehouse, $details, $stock, $missing) {
            $oldNumber = $opname->opname_number;
            $newNumber = StockOpname::generateOpnameNumber($branch->id);

            foreach ($details as $detail) {
                $system = (int) ($stock[$detail->master_product_id] ?? 0);
                $detail->update([
                    'system_stock' => $system,
                    'variance' => (int) ($detail->physical_stock ?? 0) - $system,
                ]);
            }
            foreach ($missing as $productId) {
                $system = (int) $stock[$productId];
                StockOpnameDetail::create([
                    'stock_opname_id' => $opname->id,
                    'master_product_id' => $productId,
                    'system_stock' => $system,
                    'physical_stock' => null,
                    'variance' => -$system,
                ]);
            }

            $opname->update([
                'opname_no' => $newNumber,
                'opname_number' => $newNumber,
                'branch_id' => $branch->id,
                'warehouse_id' => $warehouse->id,
                'notes' => trim("Dipindah dari {$oldNumber} (".now()->format('d M Y').'). '.$opname->notes),
            ]);

            $this->info("Selesai: {$oldNumber} -> {$newNumber}");
        });

        return self::SUCCESS;
    }
}
