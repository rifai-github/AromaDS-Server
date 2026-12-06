<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mengisi contracts.date_approved yang kosong dari log Laravel.
 *
 * Sampai 7 Des 2026 kolom date_approved tidak ada di $fillable model Contract, jadi Approve
 * Contract (ContractController::approveContract) menyimpan approved_by tetapi tanggal approve-nya
 * dibuang diam-diam. Akibatnya CA tidak pernah terhitung di report Benchmark 1. Jejak waktunya
 * masih ada di log: "Contract {nomor} approved by user {id}". Bila satu kontrak di-approve lebih
 * dari sekali (unpost lalu approve lagi), yang dipakai approval terakhir.
 *
 * Hanya mengisi kontrak yang date_approved-nya masih kosong; kolom lain (termasuk updated_at)
 * tidak disentuh. Tanpa --apply hanya menampilkan rencana.
 */
class BackfillContractDateApprovedFromLog extends Command
{
    protected $signature = 'contracts:backfill-date-approved-from-log
        {--log=* : Path file log (default storage/logs/laravel.log); boleh diulang}
        {--apply : Tulis ke database (tanpa ini hanya dry-run)}';

    protected $description = 'Isi contracts.date_approved yang kosong dari baris log "Contract X approved by user N"';

    private const PATTERN = '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\][^:]*: Contract (\S+) approved by user (\d+)/';

    public function handle(): int
    {
        $paths = $this->option('log') ?: [storage_path('logs/laravel.log')];

        $approvals = [];
        foreach ($paths as $path) {
            if (! is_readable($path)) {
                $this->error("Log tidak bisa dibaca: {$path}");

                return self::FAILURE;
            }

            $handle = fopen($path, 'r');
            while (($line = fgets($handle)) !== false) {
                if (! str_contains($line, ' approved by user ') || ! preg_match(self::PATTERN, $line, $m)) {
                    continue;
                }
                // Approval terakhir per nomor kontrak yang dipakai.
                if (! isset($approvals[$m[2]]) || $approvals[$m[2]]['at'] < $m[1]) {
                    $approvals[$m[2]] = ['at' => $m[1], 'user_id' => (int) $m[3]];
                }
            }
            fclose($handle);
        }

        if ($approvals === []) {
            $this->info('Tidak ada baris approve kontrak di log.');

            return self::SUCCESS;
        }

        $contracts = DB::table('contracts')
            ->whereIn('contract_number', array_keys($approvals))
            ->whereNull('deleted_at')
            ->whereNull('date_approved')
            ->get(['id', 'contract_number', 'contract_status', 'approved_by']);

        $rows = [];
        foreach ($contracts as $contract) {
            $approval = $approvals[$contract->contract_number];
            $rows[] = [
                $contract->id,
                $contract->contract_number,
                $contract->contract_status,
                $contract->approved_by,
                $approval['user_id'],
                $approval['at'],
            ];
        }

        $this->info(count($approvals).' kontrak ditemukan di log; '.count($rows).' masih tanpa date_approved.');
        if ($rows !== []) {
            $this->table(['ID', 'Nomor', 'Status', 'approved_by', 'User di log', 'date_approved baru'], $rows);
        }

        if (! $this->option('apply')) {
            $this->warn('Dry-run: tidak ada yang ditulis. Jalankan ulang dengan --apply.');

            return self::SUCCESS;
        }

        $updated = 0;
        foreach ($rows as [$id, , , , , $at]) {
            $updated += DB::table('contracts')->where('id', $id)->whereNull('date_approved')->update(['date_approved' => $at]);
        }
        $this->info("{$updated} kontrak diisi date_approved.");

        return self::SUCCESS;
    }
}
