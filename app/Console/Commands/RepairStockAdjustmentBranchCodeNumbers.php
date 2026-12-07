<?php

namespace App\Console\Commands;

use App\Models\StockAdjustment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 7 Des 2026 ("salah kode branch"): nomor Stock Adjustment dulu berawalan 3 huruf
 * pertama NAMA cabang (Planet Mars -> PLA-ADJ, BATAM -> BAT-ADJ, MEDAN -> MED-ADJ), bukan KODE
 * cabang (MARS, BTM, MDN). Generator sudah diperbaiki; command ini mengganti nomor lama ke
 * awalan kode cabang dengan urutan yang sama (PLA-ADJ/26-11/0002 -> MARS-ADJ/26-11/0002).
 *
 * Nomor adjustment ikut tertulis di inventory_movements (movement_no, reference_no, notes) dan
 * catatan serial_numbers — rollback adjustment mencari lewat teks itu, jadi semuanya ikut
 * diganti dalam satu transaksi. Default dry-run; --apply untuk menulis.
 */
class RepairStockAdjustmentBranchCodeNumbers extends Command
{
    protected $signature = 'stock-adjustments:repair-branch-code-numbers
        {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Ganti awalan nomor Stock Adjustment dari 3 huruf nama cabang ke kode cabang';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $adjustments = StockAdjustment::withTrashed()
            ->with('warehouse.branch')
            ->orderBy('id')
            ->get();

        $taken = $adjustments->pluck('adjustment_no')->filter()->flip();
        $renames = [];

        foreach ($adjustments as $adjustment) {
            $branch = $adjustment->warehouse?->branch;
            $old = (string) $adjustment->adjustment_no;
            $prefix = StockAdjustment::adjustmentNoPrefix($branch);
            $legacy = StockAdjustment::legacyAdjustmentNoPrefix($branch);

            if ($prefix === $legacy || ! str_starts_with($old, $legacy.'/')) {
                continue;
            }

            $new = $prefix.substr($old, strlen($legacy));
            if (isset($taken[$new])) {
                $this->warn("Lewati {$old}: {$new} sudah dipakai.");

                continue;
            }

            $taken[$new] = true;
            $renames[$adjustment->id] = [$old, $new];
        }

        $refCounts = ['movements' => 0, 'serials' => 0];
        foreach ($renames as $id => [$old, $new]) {
            $movements = DB::table('inventory_movements')
                ->where(fn ($q) => $q->where('reference_no', $old)->orWhere('movement_no', $old)->orWhere('notes', 'like', '%'.$old.'%'))
                ->count();
            $serials = Schema::hasTable('serial_numbers')
                ? DB::table('serial_numbers')->where('notes', 'like', '%'.$old.'%')->count()
                : 0;
            $refCounts['movements'] += $movements;
            $refCounts['serials'] += $serials;

            $this->line(sprintf('#%d %s -> %s (movement %d, SN %d)', $id, $old, $new, $movements, $serials));
        }

        $this->line(sprintf('Nomor diganti: %d | baris movement: %d | catatan SN: %d',
            count($renames), $refCounts['movements'], $refCounts['serials']));

        if (! $apply) {
            $this->warn('Dry-run. Jalankan ulang dengan --apply untuk menulis.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($renames) {
            foreach ($renames as $id => [$old, $new]) {
                // Query builder: tanpa event model / updated_at baru.
                DB::table('stock_adjustments')->where('id', $id)->update(['adjustment_no' => $new]);

                DB::table('inventory_movements')->where('reference_no', $old)->update(['reference_no' => $new]);
                DB::table('inventory_movements')->where('movement_no', $old)->update(['movement_no' => $new]);
                DB::table('inventory_movements')->where('notes', 'like', '%'.$old.'%')
                    ->update(['notes' => DB::raw('REPLACE(notes, '.DB::getPdo()->quote($old).', '.DB::getPdo()->quote($new).')')]);

                if (Schema::hasTable('serial_numbers')) {
                    DB::table('serial_numbers')->where('notes', 'like', '%'.$old.'%')
                        ->update(['notes' => DB::raw('REPLACE(notes, '.DB::getPdo()->quote($old).', '.DB::getPdo()->quote($new).')')]);
                }
            }
        });

        $this->info('Selesai: '.count($renames).' nomor Stock Adjustment diganti.');

        return self::SUCCESS;
    }
}
