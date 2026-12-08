<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 8 Des 2026 (ADS-AG/25-12/0080): marketing kontrak import Catalyst diambil dari
 * MKTContractHd.Sales2 (sales pengganti yang aktif), tetapi SQ dan survey-nya masih dari
 * MKTQuotationHd.Sales (sales awal, mis. Yenni yang sudah resign). Samakan SQ (semua revisinya)
 * dan survey SQ itu dengan marketing kontraknya. Survey hanya diubah bila marketing-nya masih
 * sama dengan marketing lama SQ. Dry-run kecuali --apply.
 */
class SyncQuotationMarketingFromContract extends Command
{
    protected $signature = 'quotations:sync-marketing-from-contract
        {--contract= : Batasi ke satu nomor kontrak}
        {--apply : Tulis perubahan (default hanya laporan)}';

    protected $description = 'Samakan marketing SQ & survey dengan marketing kontraknya (Sales2 Catalyst)';

    public function handle(): int
    {
        $rows = DB::table('contracts as c')
            ->join('quotations as q', 'q.id', '=', 'c.quotation_id')
            ->whereNull('c.deleted_at')
            ->whereNotNull('c.marketing_id')
            ->where(fn ($query) => $query->whereNull('q.marketing_id')->orWhereColumn('q.marketing_id', '!=', 'c.marketing_id'))
            ->when($this->option('contract'), fn ($query, $number) => $query->where('c.contract_number', $number))
            ->orderBy('c.contract_number')
            ->get(['c.contract_number', 'c.marketing_id as contract_marketing_id', 'q.id as quotation_id',
                'q.quotation_number', 'q.marketing_id as quotation_marketing_id']);

        $names = DB::table('users')
            ->whereIn('id', $rows->pluck('contract_marketing_id')->merge($rows->pluck('quotation_marketing_id'))->filter()->unique())
            ->pluck('name', 'id');

        $surveyCount = 0;
        $plan = $rows->map(function ($row) use (&$surveyCount) {
            $surveyIds = DB::table('quotation_surveys as qs')
                ->join('surveys as s', 's.id', '=', 'qs.survey_id')
                ->where('qs.quotation_id', $row->quotation_id)
                ->whereNull('s.deleted_at')
                ->when($row->quotation_marketing_id,
                    fn ($query) => $query->where('s.marketing_id', $row->quotation_marketing_id),
                    fn ($query) => $query->whereNull('s.marketing_id'))
                ->pluck('s.id')->unique()->values();
            $surveyCount += $surveyIds->count();
            $row->survey_ids = $surveyIds->all();

            return $row;
        });

        $this->table(['Kontrak', 'SQ', 'Marketing SQ (lama)', 'Marketing kontrak (baru)', 'Survey'],
            $plan->map(fn ($row) => [
                $row->contract_number,
                $row->quotation_number,
                $names[$row->quotation_marketing_id] ?? '-',
                $names[$row->contract_marketing_id] ?? '-',
                count($row->survey_ids),
            ])->all());

        $this->info("{$plan->count()} SQ dan {$surveyCount} survey beda marketing dengan kontraknya.");

        if (! $this->option('apply')) {
            $this->comment('Dry-run. Jalankan ulang dengan --apply untuk menyamakan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan) {
            foreach ($plan as $row) {
                // Semua revisi SQ yang sama yang masih memegang marketing lama.
                DB::table('quotations')
                    ->where('quotation_number', $row->quotation_number)
                    ->when($row->quotation_marketing_id,
                        fn ($query) => $query->where('marketing_id', $row->quotation_marketing_id),
                        fn ($query) => $query->whereNull('marketing_id'))
                    ->update(['marketing_id' => $row->contract_marketing_id, 'updated_at' => now()]);

                if ($row->survey_ids) {
                    DB::table('surveys')->whereIn('id', $row->survey_ids)
                        ->update(['marketing_id' => $row->contract_marketing_id, 'updated_at' => now()]);
                }
            }
        });

        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
