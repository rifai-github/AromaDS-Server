<?php

namespace App\Console\Commands;

use App\Models\InventoryRequest;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 15 Des 2026 17.17 (urgent): semua PB / Inventory Request berstatus approved yang
 * di-approve SELAIN Pak Hengky, Pak Dicky dan Administrator langsung dibuatkan Stock Adjustment
 * supaya stok cabang masuk dulu.
 *
 * Per IRQ:
 * - item tanpa SN -> 1 Stock Adjustment increase, langsung approved (stok masuk);
 * - item wajib SN -> 1 Stock Adjustment increase DRAFT: cabang isi SN lalu approve;
 * - IRQ ditutup (completed) supaya barangnya tidak ikut dikirim/diterima lagi (stok dobel).
 * Gudang tujuan = gudang IRQ; bila kosong, gudang aktif non-pusat cabang IRQ (default dulu).
 */
class InventoryRequestApprovedToStockAdjustment extends Command
{
    protected $signature = 'inventory-requests:approved-to-stock-adjustment
        {--request=* : Nomor IRQ tertentu (default: semua yang memenuhi syarat)}
        {--apply : Tulis ke database (default dry-run)}';

    protected $description = 'IRQ approved (selain Hengky/Dicky/Administrator) dijadikan Stock Adjustment';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $excludedApprovers = User::query()
            ->where(fn ($q) => $q->where('name', 'like', '%hengky%')
                ->orWhere('name', 'like', '%dicky%')
                ->orWhere('name', 'like', '%administrator%'))
            ->pluck('id');

        $requests = InventoryRequest::query()
            ->with(['items.product.productCategory', 'items.product.productType', 'approvedBy'])
            ->where('status', InventoryRequest::STATUS_APPROVED)
            ->whereNotNull('approved_by')
            ->whereNotIn('approved_by', $excludedApprovers)
            ->when($this->option('request'), fn ($q, $numbers) => $q->whereIn('request_number', $numbers))
            ->orderBy('id')
            ->get();

        $this->info(($apply ? 'APPLY' : 'DRY RUN').": {$requests->count()} IRQ approved");

        foreach ($requests as $request) {
            $warehouse = $this->destinationWarehouse($request);
            if (! $warehouse) {
                $this->warn("{$request->request_number}: gudang tujuan tidak bisa ditentukan, dilewati");

                continue;
            }

            $items = $request->items
                ->filter(fn ($item) => $item->product && (int) ($item->approved_qty ?: $item->quantity) > 0);
            [$serialItems, $plainItems] = $items->partition(fn ($item) => $item->product->requiresSerialNumber());

            $this->line(sprintf(
                '%s (approve %s) -> %s: %d item tanpa SN (qty %d) langsung masuk, %d item wajib SN (qty %d) jadi draft',
                $request->request_number,
                $request->approvedBy?->name ?? '-',
                $warehouse->name,
                $plainItems->count(),
                $plainItems->sum(fn ($item) => $item->approved_qty ?: $item->quantity),
                $serialItems->count(),
                $serialItems->sum(fn ($item) => $item->approved_qty ?: $item->quantity)
            ));

            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($request, $warehouse, $plainItems, $serialItems) {
                $userId = (int) $request->approved_by;
                $reason = "Stok masuk dari Inventory Request {$request->request_number}";
                $created = [];

                if ($plainItems->isNotEmpty()) {
                    $adjustment = $this->createAdjustment($warehouse, $reason, $userId, $plainItems);
                    $adjustment->approve($userId);
                    $created[] = $adjustment->adjustment_no.' (approved)';
                }

                if ($serialItems->isNotEmpty()) {
                    $adjustment = $this->createAdjustment($warehouse, $reason.' - item wajib SN, isi SN lalu approve', $userId, $serialItems);
                    $created[] = $adjustment->adjustment_no.' (draft, isi SN)';
                }

                $request->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'notes' => trim(($request->notes ? $request->notes."\n" : '')
                        .'Stok masuk lewat Stock Adjustment '.implode(', ', $created).' (Pak Hengky 15 Des 2026).'),
                ]);

                $this->info('   dibuat: '.implode(', ', $created));
            });
        }

        if (! $apply) {
            $this->comment('Dry-run. Jalankan dengan --apply untuk menulis.');
        }

        return self::SUCCESS;
    }

    private function destinationWarehouse(InventoryRequest $request): ?Warehouse
    {
        if ($request->warehouse_id) {
            $warehouse = Warehouse::find($request->warehouse_id);

            return $warehouse && ! $warehouse->is_center ? $warehouse : null;
        }

        // Gudang default Jakarta = Gudang BSD-PUSAT (pusat, stoknya tak dihitung) - pakai gudang
        // cabang biasa; kalau ada lebih dari satu kandidat tanpa default, jangan menebak.
        $candidates = Warehouse::query()
            ->where('branch_id', $request->branch_id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('is_center', false)->orWhereNull('is_center'))
            ->orderByDesc('is_default')
            ->get();

        return $candidates->firstWhere('is_default', true) ?? ($candidates->count() === 1 ? $candidates->first() : null);
    }

    private function createAdjustment(Warehouse $warehouse, string $reason, int $userId, $items): StockAdjustment
    {
        $adjustment = StockAdjustment::create([
            'adjustment_no' => StockAdjustment::generateAdjustmentNo($warehouse->id),
            'warehouse_id' => $warehouse->id,
            'reason' => $reason,
            'adjustment_date' => now()->toDateString(),
            'status' => 'draft',
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        foreach ($items as $item) {
            StockAdjustmentItem::create([
                'stock_adjustment_id' => $adjustment->id,
                'master_product_id' => $item->master_product_id,
                'adjustment_qty' => (int) ($item->approved_qty ?: $item->quantity),
                'adjustment_type' => 'increase',
                'notes' => $item->notes,
                'serial_numbers' => [],
            ]);
        }

        return $adjustment;
    }
}
