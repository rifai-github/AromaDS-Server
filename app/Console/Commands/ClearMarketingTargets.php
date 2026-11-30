<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kosongkan Marketing Target (permintaan tim 30 Nov 2026: 10 baris data uji Okt-Nov dihapus
 * semua supaya Marketing Target kosong saat implementasi).
 *
 * Hapus permanen, bukan soft delete: unique key (user_id, achievement_period_id, target_type)
 * tetap terpakai oleh baris soft-deleted, sehingga target baru untuk user/periode yang sama
 * akan ditolak. Semua baris disalin dulu ke file JSON sebagai cadangan.
 * commission_calculations.marketing_target_id ON DELETE SET NULL.
 */
class ClearMarketingTargets extends Command
{
    protected $signature = 'marketing-targets:clear
        {--apply : Hapus (default: hanya menampilkan)}
        {--backup= : Path file JSON cadangan (default storage/app/backups/marketing_targets_<waktu>.json)}';

    protected $description = 'Hapus permanen semua Marketing Target, dengan cadangan JSON (dry-run default)';

    public function handle(): int
    {
        if (! Schema::hasTable('marketing_targets')) {
            $this->error('Tabel marketing_targets tidak ada.');

            return self::FAILURE;
        }

        $rows = DB::table('marketing_targets')->orderBy('id')->get();
        $users = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique())->pluck('name', 'id');
        $linkedCommissions = Schema::hasTable('commission_calculations')
            ? DB::table('commission_calculations')->whereIn('marketing_target_id', $rows->pluck('id'))->count()
            : 0;

        $this->table(
            ['id', 'user', 'periode', 'tipe', 'target', 'tercapai', 'dihapus (soft)'],
            $rows->map(fn ($row) => [
                $row->id,
                $users[$row->user_id] ?? $row->user_id,
                $row->achievement_period_id,
                $row->target_type,
                number_format((float) $row->target_amount, 0, ',', '.'),
                number_format((float) $row->achieved_amount, 0, ',', '.'),
                $row->deleted_at ? 'ya' : '-',
            ])->all()
        );
        $this->line("Total {$rows->count()} baris; perhitungan komisi yang menautkan: {$linkedCommissions}.");

        if (! $this->option('apply')) {
            $this->comment('DRY-RUN - tidak ada yang dihapus. Tambahkan --apply untuk menghapus.');

            return self::SUCCESS;
        }

        if ($rows->isEmpty()) {
            $this->info('Marketing Target sudah kosong.');

            return self::SUCCESS;
        }

        $path = $this->option('backup') ?: storage_path('app/backups/marketing_targets_'.now()->format('Ymd_His').'.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($rows->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $deleted = DB::transaction(fn () => DB::table('marketing_targets')->whereIn('id', $rows->pluck('id'))->delete());

        $this->info("{$deleted} Marketing Target dihapus. Cadangan: {$path}");

        return self::SUCCESS;
    }
}
