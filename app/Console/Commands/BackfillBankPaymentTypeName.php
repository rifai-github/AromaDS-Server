<?php

namespace App\Console\Commands;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tim 30 Nov 2026: isi bank_payments.payment_type_name dari MsPayType.PayName Catalyst untuk
 * Bank Payment yang sudah diimport (lewat peta source_import_maps MsPayType). Hanya mengisi yang
 * masih kosong, supaya nama yang sudah diubah di KGI tidak tertimpa.
 */
class BackfillBankPaymentTypeName extends Command
{
    protected $signature = 'bank-payments:backfill-payment-type-name {--apply : Tulis perubahan}';

    protected $description = 'Isi Payment Type Name Bank Payment dari MsPayType.PayName Catalyst';

    public function handle(CatalystMasterDataImporter $importer): int
    {
        $apply = (bool) $this->option('apply');
        $names = $importer->sourcePaymentTypeNames();
        $maps = DB::table('source_import_maps')
            ->where('source_table', 'MsPayType')
            ->where('target_table', 'bank_payments')
            ->get(['source_key', 'target_id']);

        $rows = [];
        $filled = 0;
        foreach ($maps as $map) {
            $name = $names[$map->source_key] ?? null;
            $payment = DB::table('bank_payments')->where('id', $map->target_id)->whereNull('deleted_at')->first(['id', 'account_name', 'payment_type_name']);
            if (! $name || ! $payment || filled($payment->payment_type_name)) {
                continue;
            }

            $rows[] = [$payment->id, $map->source_key, $payment->account_name, $name];
            $filled++;
            if ($apply) {
                DB::table('bank_payments')->where('id', $payment->id)->update(['payment_type_name' => $name, 'updated_at' => now()]);
            }
        }

        $this->table(['id', 'PayCode', 'account name', 'payment type name'], $rows);
        $this->info(($apply ? 'APPLY selesai: ' : 'DRY-RUN: ').$filled.' Bank Payment diisi.'.($apply ? '' : ' Tambahkan --apply untuk menulis.'));

        return self::SUCCESS;
    }
}
