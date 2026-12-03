<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\ContractSwitching;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA 3 Des 2026: kontrak baru hasil Contract Switching bernomor CT-YYYYMMDD-NNNN (bukan format
 * standar {CABANG}-CA/yy-mm/NNNN) dan kolom tanggalnya mundur sehari (disalin lewat toArray()
 * yang menulis tanggal dalam UTC). Kode sudah diperbaiki di ContractSwitching::execute(); command
 * ini merapikan kontrak yang terlanjur dibuat.
 *
 * Per kontrak baru:
 *  - nomor diganti ke format standar (cabang dari nomor kontrak lama, bulan dari tanggal eksekusi),
 *    termasuk kolom contract_number di tabel lain (job_schedules, invoices, ...). audit_logs tidak
 *    diubah (riwayat);
 *  - contract_date = tanggal eksekusi switching;
 *  - kolom tanggal lain yang tepat 1 hari (date) / 7 jam (datetime) lebih awal dari kontrak lama
 *    dikembalikan ke nilai kontrak lama.
 *
 * Default dry-run. --apply untuk menulis.
 */
class RepairContractSwitchingNumbers extends Command
{
    protected $signature = 'contracts:repair-switching-numbers {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Rapikan nomor & tanggal kontrak baru hasil Contract Switching (CT-YYYYMMDD-NNNN)';

    private const SKIP_TABLES = ['audit_logs', 'contracts'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $switchings = ContractSwitching::query()->whereNotNull('new_contract_id')->orderBy('id')->get();
        $fixed = 0;

        foreach ($switchings as $switching) {
            $new = Contract::withTrashed()->find($switching->new_contract_id);
            $old = Contract::withTrashed()->find($switching->old_contract_id);
            if (! $new || ! $old) {
                continue;
            }

            $numberIsStandard = ContractSwitching::branchCodeFromContractNumber($new->contract_number) !== null;
            $dateChanges = $this->dateChanges($switching, $old, $new);

            if ($numberIsStandard && $dateChanges === []) {
                continue;
            }

            $fixed++;
            $this->line("Switching {$switching->switching_number}: kontrak {$new->id} {$new->contract_number} (lama {$old->contract_number})");

            DB::beginTransaction();
            try {
                $newNumber = $new->contract_number;
                if (! $numberIsStandard) {
                    $documentDate = $switching->executed_at ?? $new->created_at ?? now();
                    $newNumber = $switching->generateNewContractNumber($old, $documentDate);
                    $this->line("  nomor: {$new->contract_number} → {$newNumber}");
                    foreach ($this->contractNumberReferences($new->contract_number) as $table => $count) {
                        $this->line("  {$table}.contract_number: {$count} baris");
                    }
                }
                foreach ($dateChanges as $key => [$from, $to]) {
                    $this->line("  {$key}: {$from} → {$to}");
                }

                if (! $apply) {
                    DB::rollBack();

                    continue;
                }

                if ($newNumber !== $new->contract_number) {
                    foreach (array_keys($this->contractNumberReferences($new->contract_number)) as $table) {
                        DB::table($table)->where('contract_number', $new->contract_number)->update(['contract_number' => $newNumber]);
                    }
                }

                DB::table('contracts')->where('id', $new->id)->update(array_merge(
                    ['contract_number' => $newNumber],
                    array_map(fn ($change) => $change[1], $dateChanges)
                ));

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                $this->error("  gagal: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        if ($fixed === 0) {
            $this->info('Tidak ada kontrak switching yang perlu dirapikan.');
        } else {
            $this->info($apply ? "{$fixed} kontrak dirapikan." : "{$fixed} kontrak akan dirapikan. Jalankan dengan --apply untuk menulis.");
        }

        return self::SUCCESS;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> kolom => [sekarang, seharusnya] */
    private function dateChanges(ContractSwitching $switching, Contract $old, Contract $new): array
    {
        $changes = [];
        $oldRaw = ContractSwitching::rawDateAttributes($old);
        $newRaw = ContractSwitching::rawDateAttributes($new);

        $executedDate = $switching->executed_at
            ? Carbon::parse($switching->executed_at)->toDateString()
            : null;
        if ($executedDate && array_key_exists('contract_date', $newRaw) && $this->dateOnly($newRaw['contract_date']) !== $executedDate) {
            $changes['contract_date'] = [$newRaw['contract_date'], $executedDate];
        }

        foreach ($oldRaw as $key => $oldValue) {
            // start/end ditentukan mode switching; created/updated/deleted bukan salinan.
            if (in_array($key, ['contract_date', 'start_date', 'end_date', 'created_at', 'updated_at', 'deleted_at'], true)
                || $oldValue === null || ! array_key_exists($key, $newRaw) || $newRaw[$key] === null) {
                continue;
            }

            $oldAt = Carbon::parse($oldValue);
            $newAt = Carbon::parse($newRaw[$key]);
            $isDateOnly = strlen((string) $oldValue) <= 10;
            $shifted = $isDateOnly
                ? $newAt->toDateString() === $oldAt->copy()->subDay()->toDateString()
                : $newAt->equalTo($oldAt->copy()->subHours(7));

            if ($shifted) {
                $changes[$key] = [$newRaw[$key], $oldValue];
            }
        }

        return $changes;
    }

    private function dateOnly($value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toDateString();
    }

    /** @return array<string, int> tabel => jumlah baris yang memakai nomor itu */
    private function contractNumberReferences(string $contractNumber): array
    {
        $references = [];
        foreach (Schema::getTableListing() as $table) {
            $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
            if (in_array($table, self::SKIP_TABLES, true) || ! Schema::hasColumn($table, 'contract_number')) {
                continue;
            }

            $count = DB::table($table)->where('contract_number', $contractNumber)->count();
            if ($count > 0) {
                $references[$table] = $count;
            }
        }

        return $references;
    }
}
