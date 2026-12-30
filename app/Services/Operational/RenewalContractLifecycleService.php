<?php

namespace App\Services\Operational;

use App\Models\Contract;
use App\Models\ContractRenewal;
use App\Models\JobAdvice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Siklus kontrak RENEWAL (SQ renewal, bisa menggabung beberapa kontrak lama).
 *
 * Klien 6 Des 2026:
 * - #25: kontrak lama (SEMUA sumber, termasuk gabungan) diselesaikan saat kontrak renewal
 *   di-APPROVE/POST; job yang masih berjalan di kontrak lama otomatis di-Cancel saat itu
 *   (sejak 23 Des 2026 hanya job mulai tanggal kontrak baru).
 *   Dulu Merge di Contract Wizard sudah men-terminate sumber saat DRAFT dibuat.
 * - Job otomatis renewal dibuat saat JA renewal di-APPROVE, bukan saat kontrak aktif:
 *     * pengurangan ruangan/rental/qty -> job Remove (RV) untuk mengambil unit di dinding;
 *     * penambahan -> Install (IR) + CSR pertama, lewat alur JA Install yang sudah ada;
 *     * yang tidak berubah -> tanpa IR/RV, tetapi service rutin tetap wajib: CSR pertama
 *       kontrak baru untuk ruangan yang unitnya tetap terpasang (ContractOnWallCsrService).
 *   Bila JA renewal di-approve sebelum kontraknya aktif, job otomatis itu dibuat saat kontrak
 *   aktif (supaya RV tidak ikut ter-cancel oleh pembatalan job kontrak lama).
 *
 * Pak Hengky 15 Des 2026 12.04: tidak perlu lagi JA renewal manual. Saat kontrak renewal aktif,
 * semuanya otomatis & langsung approved: rental berkurang -> JA Remove + RV, rental bertambah ->
 * JA Install khusus tambahannya (IR), rental tetap -> CSR pertama. Selisih dihitung dari rental
 * kontrak lama vs kontrak renewal (unit Catalyst tidak tercatat di Unit On Wall).
 */
class RenewalContractLifecycleService
{
    /** Tipe JA yang dianggap "JA renewal" pemicu job otomatis. */
    private const TRIGGER_JOB_ADVICE_TYPES = ['install', 'service'];

    public function isRenewalContract(?Contract $contract): bool
    {
        $quotation = $contract?->quotation;

        return $quotation !== null
            && $quotation->quotation_type === 'renewal'
            && (bool) $quotation->existing_contract_id;
    }

    /**
     * @return Collection<int, Contract>
     */
    public function sourceContracts(Contract $contract): Collection
    {
        return $this->isRenewalContract($contract) ? $contract->renewalSourceContracts() : collect();
    }

    public function activationBlockReason(Contract $contract): ?string
    {
        if (! $this->isRenewalContract($contract)) {
            return null;
        }

        $quotation = $contract->quotation;
        $sourceIds = $contract->renewalSourceContractIds();

        if (empty($sourceIds)) {
            return 'Contract lama untuk renewal tidak ditemukan.';
        }

        // Pak Hengky 30 Des 2026 (MDN-CA/26-12/0007): rental tanpa ruangan dikira tidak dilanjutkan,
        // sehingga unitnya dibuatkan JA Remove dan CSR pertama dilewati.
        if ($contract->contractRentals()->whereNull('room_id')->exists()) {
            return 'Ada rental di contract ini yang belum terhubung ke ruangan. Perbaiki ruangannya di SQ lalu buat ulang contract-nya.';
        }

        foreach ($sourceIds as $sourceId) {
            $oldContract = Contract::findRenewalSource($sourceId);
            if (! $oldContract) {
                return 'Contract lama untuk renewal tidak ditemukan.';
            }

            $reason = $oldContract->getRenewalBlockReason($contract->id, $quotation->id);
            if ($reason) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Dipanggil saat kontrak renewal di-approve / di-post.
     *
     * @return array{cancelled_jobs: array<string, int>, auto_jobs: array}
     */
    public function completeSourceContracts(Contract $contract): array
    {
        $result = ['cancelled_jobs' => [], 'auto_jobs' => []];

        foreach ($this->sourceContracts($contract) as $oldContract) {
            $renewal = ContractRenewal::where('contract_id', $oldContract->id)
                ->whereIn('status', [
                    ContractRenewal::STATUS_DRAFT,
                    ContractRenewal::STATUS_PENDING_CUSTOMER,
                    ContractRenewal::STATUS_CUSTOMER_APPROVED,
                    ContractRenewal::STATUS_PENDING_INTERNAL,
                    ContractRenewal::STATUS_APPROVED,
                ])
                ->latest()
                ->first();

            if ($renewal) {
                $renewal->complete($contract->id);
            }

            // Job yang belum final mulai tanggal kontrak baru di-Cancel; yang sebelumnya tetap jalan.
            $cancelledJobs = $oldContract->cancelRemainingJobSchedules(
                "Contract di-renewal ke {$contract->contract_number}",
                $contract->start_date
            );
            $result['cancelled_jobs'][$oldContract->contract_number] = $cancelledJobs;

            if ($oldContract->contract_status !== 'completed') {
                $oldContract->update([
                    'contract_status' => 'completed',
                    'updated_by' => Auth::id(),
                ]);
            }

            Log::info('Renewal source contract linked to successor', [
                'old_contract_id' => $oldContract->id,
                'old_contract_number' => $oldContract->contract_number,
                'old_contract_status' => $oldContract->fresh()?->contract_status,
                'new_contract_id' => $contract->id,
                'new_contract_number' => $contract->contract_number,
                'cancelled_job_schedules' => $cancelledJobs,
            ]);
        }

        // Pak Hengky 15 Des 2026: job otomatis renewal dibuat langsung saat kontrak aktif.
        // Tidak boleh menggagalkan aktivasi kontrak: error dicatat lalu lanjut.
        try {
            if ($this->isRenewalContract($contract)) {
                $result['auto_jobs'] = $this->createAutoJobs($contract, 'renewal_contract_activated');
            }
        } catch (\Throwable $e) {
            Log::error("Renewal {$contract->contract_number}: failed to create deferred renewal auto jobs: ".$e->getMessage());
        }

        return $result;
    }

    /**
     * Dipanggil sesudah Job Schedule JA dibuat saat JA di-approve.
     */
    public function handleJobAdviceApproved(JobAdvice $jobAdvice): array
    {
        if (! $this->isTriggerJobAdvice($jobAdvice)) {
            return [];
        }

        $contract = Contract::find($jobAdvice->contract_id);
        if (! $contract || ! $this->isRenewalContract($contract)) {
            return [];
        }

        if (strtolower(trim((string) $contract->contract_status)) !== 'active') {
            Log::info('Renewal JA approved before the renewal contract is active; auto RV/CSR deferred to activation.', [
                'job_advice_id' => $jobAdvice->id,
                'contract_id' => $contract->id,
                'contract_status' => $contract->contract_status,
            ]);

            return [];
        }

        return $this->createAutoJobs($contract, 'renewal_job_advice_approved');
    }

    /**
     * RV untuk pengurangan + CSR pertama untuk ruangan yang unitnya tetap terpasang dan belum
     * punya jadwal service. Install untuk penambahan dibuat oleh alur JA Install itu sendiri.
     * Aman dipanggil berulang (marker RV + cek jadwal service yang sudah ada).
     */
    public function createAutoJobs(Contract $contract, string $trigger): array
    {
        $result = ['remove_jobs' => 0, 'install_job_advice' => null, 'first_csr' => 0];

        try {
            $result['remove_jobs'] = app(ContractRenewalRemovalService::class)
                ->handleRenewal($contract, $this->sourceContracts($contract)->all());
        } catch (\Throwable $e) {
            Log::error("Renewal {$contract->contract_number}: failed to raise Remove jobs for dropped rooms/quantities: ".$e->getMessage());
        }

        try {
            $result['install_job_advice'] = $this->createAdditionInstall($contract)?->job_advice_number;
        } catch (\Throwable $e) {
            Log::error("Renewal {$contract->contract_number}: failed to create Install Job Advice for added rentals: ".$e->getMessage());
        }

        try {
            $result['first_csr'] = app(ContractOnWallCsrService::class)
                ->createForContract($contract->fresh(), Auth::id(), $trigger);

            if ($result['first_csr'] > 0) {
                app(\App\Services\Finance\InvoiceGenerationService::class)
                    ->attemptAutoInvoiceForContract($contract->id);
            }
        } catch (\Throwable $e) {
            Log::error("Renewal {$contract->contract_number}: failed to create first CSR for on-wall rooms: ".$e->getMessage());
        }

        Log::info("Renewal {$contract->contract_number}: auto jobs ({$trigger})", $result);

        return $result;
    }

    /**
     * JA Install (langsung approved) hanya untuk qty/rental yang ditambah renewal. Dilewati bila
     * kontrak ini sudah punya JA Install yang tidak batal (manual atau otomatis), agar IR tidak dobel.
     */
    public function createAdditionInstall(Contract $contract): ?JobAdvice
    {
        $hasInstallJobAdvice = JobAdvice::query()
            ->where('contract_id', $contract->id)
            ->whereRaw('LOWER(TRIM(type)) = ?', ['install'])
            ->whereRaw('LOWER(TRIM(COALESCE(status, ?))) NOT IN (?, ?)', ['', 'cancelled', 'rejected'])
            ->exists();

        if ($hasInstallJobAdvice) {
            return null;
        }

        $additions = app(ContractRenewalRemovalService::class)
            ->resolveAdditions($contract, $this->sourceContracts($contract)->all());

        if ($additions === []) {
            return null;
        }

        return app(\App\Http\Controllers\Marketing\JobAdviceController::class)
            ->createApprovedRenewalAdditionInstall($contract, $additions);
    }

    private function isTriggerJobAdvice(JobAdvice $jobAdvice): bool
    {
        $type = str_replace(' ', '_', strtolower(trim((string) $jobAdvice->type)));

        if (! in_array($type, self::TRIGGER_JOB_ADVICE_TYPES, true)) {
            return false;
        }

        // JA buatan sistem (CSR otomatis) bukan JA renewal dari user.
        return ! str_starts_with((string) $jobAdvice->notes, 'Auto-generated first CSR');
    }
}
