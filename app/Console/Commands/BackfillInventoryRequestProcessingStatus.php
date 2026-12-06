<?php

namespace App\Console\Commands;

use App\Models\InventoryRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Catatan klien #3 (Des 2026): status Processing dimulai saat gudang di-assign.
 *
 * Request yang di-assign gudangnya sebelum status ini ada masih tersimpan `approved` + warehouse_id.
 * Aplikasi sudah memperlakukannya sebagai Processing (InventoryRequest::isReadyToIssue), jadi
 * command ini opsional: hanya merapikan label & filter status. Default dry-run; idempotent.
 */
class BackfillInventoryRequestProcessingStatus extends Command
{
    protected $signature = 'inventory-requests:backfill-processing
        {--request-number=* : Batasi ke nomor request tertentu}
        {--apply : Simpan perubahan. Tanpa opsi ini hanya dry-run}';

    protected $description = 'Ubah Inventory Request approved yang sudah punya gudang menjadi processing (default dry-run)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->warn('DRY RUN. Tidak ada perubahan database. Jalankan ulang dengan --apply untuk menyimpan.');
        }

        $requests = $this->candidates()
            ->orderBy('id')
            ->get(['id', 'request_number', 'warehouse_id', 'status', 'approved_at']);

        if ($requests->isEmpty()) {
            $this->info('Tidak ada Inventory Request approved yang sudah punya gudang. Tidak ada yang perlu diubah.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Request No', 'Warehouse ID', 'Status', 'Approved At', 'Aksi'],
            $requests->map(fn ($r) => [
                $r->id,
                $r->request_number,
                $r->warehouse_id,
                $r->status,
                optional($r->approved_at)->format('Y-m-d H:i'),
                $apply ? 'approved → processing' : 'akan diubah ke processing',
            ])->all()
        );

        if (! $apply) {
            $this->info($requests->count().' request akan diubah ke processing.');

            return self::SUCCESS;
        }

        // Kondisi status & warehouse diulang di UPDATE supaya aman bila ada yang berubah di tengah jalan.
        $updated = DB::transaction(fn () => $this->candidates()
            ->whereIn('id', $requests->pluck('id'))
            ->update([
                'status' => InventoryRequest::STATUS_PROCESSING,
                'updated_at' => now(),
            ]));

        $this->info($updated.' request diubah ke processing.');

        return self::SUCCESS;
    }

    private function candidates()
    {
        $numbers = array_filter((array) $this->option('request-number'));

        return InventoryRequest::query()
            ->where('status', InventoryRequest::STATUS_APPROVED)
            ->whereNotNull('warehouse_id')
            ->when($numbers, fn ($q) => $q->whereIn('request_number', $numbers));
    }
}
