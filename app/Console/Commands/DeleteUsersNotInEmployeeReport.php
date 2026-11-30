<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 30 Nov 2026: user yang tidak ada di Excel Employee dihapus ("banyak user gelap"),
 * kecuali akun admin.
 *
 * Daftar user Excel dibaca dari laporan users:import-employee-excel --apply (CSV, tanpa password),
 * karena file Excel-nya sendiri berisi password dan sudah dihapus dari server.
 *
 * Hapus = soft delete (deleted_at) + nonaktif: akun hilang dari Master User / pilihan user dan
 * tidak bisa login, tetapi baris tetap ada sehingga SQ/kontrak lama yang memakai user itu sebagai
 * marketing (atau pembuat data) tidak rusak; namanya tetap tampil (relasi marketing withTrashed).
 * Hapus permanen sengaja tidak dilakukan: banyak FK menunjuk ke users.
 *
 * Dilewati: username di --keep (default admin), user yang dibuat SESUDAH laporan (user baru yang
 * sah dibuat lewat KGI), dan user yang sudah terhapus.
 */
class DeleteUsersNotInEmployeeReport extends Command
{
    protected $signature = 'users:delete-not-in-employee-report
        {report : CSV laporan users:import-employee-excel --apply}
        {--keep=* : Username yang tidak dihapus (default: admin)}
        {--apply : Tulis ke database (default: dry-run)}';

    protected $description = 'Soft delete user yang tidak ada di Excel Employee (dry-run default)';

    public function handle(): int
    {
        $path = $this->argument('report');
        if (! is_file($path)) {
            $this->error("File laporan tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $excelUserIds = collect(array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES)));
        $header = $excelUserIds->shift() ?? [];
        $header[0] = ltrim((string) ($header[0] ?? ''), "\u{FEFF}");
        $sectionCol = array_search('section', $header, true);
        $userIdCol = array_search('user_id', $header, true);
        if ($sectionCol === false || $userIdCol === false) {
            $this->error('Kolom section / user_id tidak ada di laporan.');

            return self::FAILURE;
        }
        $excelUserIds = $excelUserIds
            ->filter(fn ($row) => ($row[$sectionCol] ?? '') === 'user' && is_numeric($row[$userIdCol] ?? null))
            ->map(fn ($row) => (int) $row[$userIdCol])
            ->unique()
            ->values();

        if ($excelUserIds->isEmpty()) {
            $this->error('Laporan tidak berisi user - dibatalkan supaya tidak menghapus semua user.');

            return self::FAILURE;
        }

        $keep = collect($this->option('keep') ?: ['admin'])->map(fn ($u) => mb_strtolower(trim($u)))->filter();
        $reportTime = date('Y-m-d H:i:s', filemtime($path));

        $candidates = DB::table('users')
            ->whereNull('deleted_at')
            ->whereNotIn('id', $excelUserIds->all())
            ->where(fn ($q) => $q->whereNull('created_at')->orWhere('created_at', '<=', $reportTime))
            ->orderBy('id')
            ->get(['id', 'name', 'username', 'is_active', 'created_at'])
            ->reject(fn ($user) => $keep->contains(mb_strtolower((string) $user->username)));

        $this->line("User di laporan Excel: {$excelUserIds->count()} | dibuat sebelum laporan ({$reportTime}) dan tidak ada di Excel: {$candidates->count()} | dikecualikan: ".$keep->implode(', '));
        $this->table(['id', 'username', 'nama', 'aktif'], $candidates->map(fn ($u) => [$u->id, $u->username, $u->name, $u->is_active ? 'ya' : 'tidak'])->all());

        if (! $this->option('apply')) {
            $this->comment('DRY-RUN - tidak ada yang dihapus. Tambahkan --apply untuk menghapus.');

            return self::SUCCESS;
        }

        $ids = $candidates->pluck('id')->all();
        DB::transaction(function () use ($ids) {
            foreach (array_chunk($ids, 200) as $chunk) {
                DB::table('users')->whereIn('id', $chunk)->update([
                    'is_active' => false,
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);
                if (Schema::hasTable('team_members')) {
                    DB::table('team_members')->whereIn('user_id', $chunk)->delete();
                }
            }
        });

        $this->info(count($ids).' user dihapus (soft delete).');

        return self::SUCCESS;
    }
}
