<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\JobAdvice;
use App\Services\Operational\ContractRenewalRemovalService;
use App\Services\Operational\RenewalContractLifecycleService;
use Illuminate\Console\Command;

/**
 * Pak Hengky 15 Des 2026 12.04: job renewal (RV pengurangan, JA Install tambahan, CSR pertama)
 * kini otomatis saat kontrak renewal aktif. Kontrak renewal yang sudah aktif sebelum perubahan
 * itu belum punya job karena menunggu JA renewal manual; command ini menyusulkannya.
 * Aman diulang: RV ber-marker, JA Install dilewati bila sudah ada, CSR dilewati bila ruangan
 * sudah punya jadwal service.
 */
class BackfillRenewalAutoJobs extends Command
{
    protected $signature = 'renewal:backfill-auto-jobs
        {--contract=* : Nomor kontrak renewal tertentu (default: semua renewal aktif)}
        {--apply : Tulis ke database (default dry-run)}';

    protected $description = 'Susulkan job otomatis (RV / JA Install tambahan / CSR pertama) untuk kontrak renewal aktif';

    public function handle(RenewalContractLifecycleService $lifecycle, ContractRenewalRemovalService $removal): int
    {
        $apply = (bool) $this->option('apply');

        $contracts = Contract::query()
            ->with('quotation')
            ->whereRaw('LOWER(TRIM(contract_status)) = ?', ['active'])
            ->whereHas('quotation', fn ($q) => $q->where('quotation_type', 'renewal')->whereNotNull('existing_contract_id'))
            ->when($this->option('contract'), fn ($q, $numbers) => $q->whereIn('contract_number', $numbers))
            ->orderBy('id')
            ->get();

        $this->info(($apply ? 'APPLY' : 'DRY RUN').": {$contracts->count()} kontrak renewal aktif");

        foreach ($contracts as $contract) {
            $sources = $lifecycle->sourceContracts($contract)->reject(fn ($old) => (int) $old->id === (int) $contract->id)->values();
            $old = [];
            foreach ($sources as $source) {
                foreach ($removal->committedQuantities($source->id) as $key => $qty) {
                    $old[$key] = ($old[$key] ?? 0) + $qty;
                }
            }
            $new = $removal->committedQuantities($contract->id);

            $drop = collect($old)->filter(fn ($qty, $key) => $qty > ($new[$key] ?? 0))->count();
            $added = count($removal->resolveAdditions($contract, $sources->all()));
            $kept = collect($new)->filter(fn ($qty, $key) => ($old[$key] ?? 0) > 0)->count();
            $jobAdvices = JobAdvice::where('contract_id', $contract->id)->get(['type', 'status'])
                ->map(fn ($ja) => "{$ja->type}/{$ja->status}")->implode(', ') ?: '-';

            $line = sprintf(
                '%s <- %s | berkurang %d, bertambah %d, tetap %d | JA sekarang: %s',
                $contract->contract_number,
                $sources->pluck('contract_number')->implode(', ') ?: '?',
                $drop,
                $added,
                $kept,
                $jobAdvices
            );

            if (! $apply) {
                $this->line($line);
                foreach ($old as $key => $qty) {
                    if ($qty > ($new[$key] ?? 0)) {
                        $this->line('    - RV  '.$this->describe($key).' x'.($qty - ($new[$key] ?? 0)));
                    }
                }
                foreach ($new as $key => $qty) {
                    if ($qty > ($old[$key] ?? 0)) {
                        $this->line('    + IR  '.$this->describe($key).' x'.($qty - ($old[$key] ?? 0)));
                    }
                }

                continue;
            }

            // Dicatat atas nama yang meng-approve kontrak renewal (di CLI tidak ada user login).
            if ($actor = \App\Models\User::find($contract->approved_by ?: $contract->created_by)) {
                auth()->setUser($actor);
            }
            $result = $lifecycle->createAutoJobs($contract, 'renewal_backfill');
            $this->line($line.' => RV '.$result['remove_jobs'].', JA Install '.($result['install_job_advice'] ?? '-').', CSR '.$result['first_csr']);
        }

        return self::SUCCESS;
    }

    private function describe(string $key): string
    {
        [$roomId, $rentalId] = array_map('intval', explode(':', $key));

        return (\App\Models\MasterRoom::find($roomId)?->room_name ?? "room {$roomId}")
            .' | '.(\App\Models\MasterRental::find($rentalId)?->rental_name ?? "rental {$rentalId}");
    }
}
