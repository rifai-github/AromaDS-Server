<?php

namespace App\Console\Commands;

use App\Models\Quotation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 8 Des 2026: SQ Approved yang sudah punya revisi lebih baru (tidak dibatalkan)
 * berstatus "revised". Revisi baru sudah otomatis (Quotation::copyAsRevision); command ini
 * menandai SQ yang telanjur direvisi sebelum aturan itu ada. Dry-run kecuali --apply.
 */
class MarkRevisedQuotations extends Command
{
    protected $signature = 'quotations:mark-revised {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Tandai SQ Approved yang sudah direvisi sebagai "revised"';

    public function handle(): int
    {
        $rows = Quotation::query()
            ->where('status', 'approved')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('quotations as newer')
                    ->whereColumn('newer.quotation_number', 'quotations.quotation_number')
                    ->whereColumn('newer.revision_number', '>', 'quotations.revision_number')
                    ->whereNull('newer.deleted_at')
                    ->where(fn ($status) => $status->whereNull('newer.status')->orWhere('newer.status', '!=', 'cancelled'));
            })
            ->orderBy('id')
            ->get(['id', 'quotation_number', 'revision_number', 'is_latest_revision']);

        foreach ($rows as $row) {
            $this->line(sprintf('%s rev %d (id %d)%s', $row->quotation_number, $row->revision_number, $row->id,
                $row->is_latest_revision ? ' [masih bertanda revisi terakhir]' : ''));
        }

        $this->info("{$rows->count()} SQ approved sudah punya revisi lebih baru.");

        if (! $this->option('apply')) {
            $this->comment('Dry-run. Jalankan ulang dengan --apply untuk mengubah status ke "revised".');

            return self::SUCCESS;
        }

        $updated = DB::table('quotations')->whereIn('id', $rows->pluck('id'))
            ->where('status', 'approved')
            ->update(['status' => Quotation::STATUS_REVISED, 'updated_at' => now()]);

        $this->info("{$updated} SQ diubah ke revised.");

        return self::SUCCESS;
    }
}
