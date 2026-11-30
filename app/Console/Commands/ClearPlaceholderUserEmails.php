<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 30 Nov 2026: email user yang di Excel kosong harus tetap kosong. Import mengisi
 * placeholder emp<nik>@pinkads.internal karena kolom email dulu wajib diisi. Perintah ini
 * mengosongkan placeholder tersebut (jalankan SESUDAH migrasi make_users_email_nullable).
 */
class ClearPlaceholderUserEmails extends Command
{
    protected $signature = 'users:clear-placeholder-emails {--apply : Tulis ke database (default: dry-run)}';

    protected $description = 'Kosongkan email placeholder @pinkads.internal (dry-run default)';

    public function handle(): int
    {
        $query = DB::table('users')->where('email', 'like', '%@pinkads.internal');
        $total = (clone $query)->count();
        $active = (clone $query)->whereNull('deleted_at')->count();

        $this->line("Email placeholder @pinkads.internal: {$total} (user belum dihapus: {$active}).");

        if (! $this->option('apply')) {
            $this->comment('DRY-RUN - tidak ada yang diubah. Tambahkan --apply untuk mengosongkan.');

            return self::SUCCESS;
        }

        $updated = $query->update(['email' => null, 'updated_at' => now()]);
        $this->info("{$updated} email dikosongkan.");

        return self::SUCCESS;
    }
}
