<?php

namespace App\Services\Finance;

use App\Models\Contract;
use App\Models\Finance\BillingGroup;
use App\Models\Invoice;
use App\Models\JobSchedule;
use App\Services\DocumentNumberService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Invoice CI kontrak DP: invoice per bulan dari service yang Done/DPF, memakai mesin After Service
 * dengan periode 1 bulan. Nilainya = harga per TOP dibagi jumlah bulan periode itu, lalu dipotong
 * invoice DP periode yang mencakupnya (DownPaymentService). Label periodenya "Bulan n" supaya tidak
 * tertukar dengan "Period n" milik invoice DP.
 */
class DpServiceInvoiceGenerator extends InvoiceGenerationService
{
    public function __construct(DocumentNumberService $documentNumberService, private DownPaymentService $downPayments)
    {
        parent::__construct($documentNumberService);
    }

    public function attemptAutoInvoiceForContract(int $contractId): void
    {
        try {
            $contract = Contract::with('quotation')->find($contractId);
            if (! $contract || ! $contract->usesDownPayment() || $contract->hold_invoice) {
                return;
            }
        } catch (\Throwable $e) {
            Log::error('Invoice CI: '.$e->getMessage());

            return;
        }

        parent::attemptAutoInvoiceForContract($contractId);
    }

    public function autoGenerateInvoiceForRentalPeriod(int $contractId, string $rentalPeriod, \Carbon\Carbon $periodStart, \Carbon\Carbon $periodEnd): array
    {
        $contract = Contract::with(['quotation', 'contractRentals', 'contractRooms.room'])->findOrFail($contractId);
        $month = (int) preg_replace('/\D/', '', $rentalPeriod);

        if ($this->downPayments->sources($contract, DownPaymentService::periodForMonth($contract, $month)['period'])->isEmpty()) {
            return ['success' => false, 'message' => "Invoice CI {$rentalPeriod} belum dibuat: invoice DP periode ini belum ada."];
        }
        if (empty($this->computeBillableRentalPairs($contract, $periodStart, $periodEnd, [], null, $month))) {
            return ['success' => false, 'message' => "Invoice CI {$rentalPeriod}: tidak ada service yang bisa ditagih."];
        }

        return parent::autoGenerateInvoiceForRentalPeriod($contractId, $rentalPeriod, $periodStart, $periodEnd);
    }

    /** Semua bulan kontrak; dengan $withStatus hanya bulan yang punya service selesai dan DP-nya sudah ada. */
    public function getRentalPeriodsForContract(int $contractId, bool $withStatus = true): array
    {
        $contract = Contract::with('quotation')->findOrFail($contractId);
        $periods = $this->months($contract);

        if (! $withStatus) {
            return $periods;
        }

        $doneMonths = $this->monthsWithDoneService($contract, $periods);

        return collect($periods)
            ->filter(fn (array $period) => in_array($period['month'], $doneMonths, true)
                && $this->downPayments->sources($contract, DownPaymentService::periodForMonth($contract, $period['month'])['period'])->isNotEmpty())
            ->map(fn (array $period) => array_merge($period, [
                'status' => $this->getPeriodStatus($contract, Carbon::parse($period['period_start']), Carbon::parse($period['period_end']), $period['period_number']),
            ]))
            ->values()
            ->all();
    }

    private function months(Contract $contract): array
    {
        if ($contract->invoice_period_type === 'monthly') {
            return collect(parent::getRentalPeriodsForContract($contract->id, false))
                ->map(fn (array $period, int $index) => array_merge($period, [
                    'rental_period' => 'Bulan '.($index + 1), 'month' => $index + 1, 'period_number' => null,
                ]))
                ->all();
        }

        $months = [];
        for ($month = 1, $total = DownPaymentService::monthCount($contract); $month <= $total; $month++) {
            $end = DownPaymentService::monthStart($contract, $month + 1)->subDay();
            $months[] = [
                'rental_period' => 'Bulan '.$month,
                'month' => $month,
                'period_start' => DownPaymentService::monthStart($contract, $month)->toDateString(),
                'period_end' => $end->min($contract->end_date)->toDateString(),
                'period_number' => $month,
                'status' => null,
            ];
        }

        return $months;
    }

    /** @return array<int, int> */
    private function monthsWithDoneService(Contract $contract, array $periods): array
    {
        return JobSchedule::whereHas('jobAdvice', fn ($query) => $query->where('contract_id', $contract->id))
            ->whereNull('catalyst_backfill_at')
            ->whereIn('status', self::BILLABLE_COMPLETED_STATUSES)
            ->where('ba_date', '>=', DownPaymentService::startDate()->toDateString())
            ->get(['id', 'type', 'period', 'service_frequency', 'schedule_date'])
            ->map(function (JobSchedule $job) use ($contract, $periods) {
                $month = $contract->invoice_period_type === 'monthly' ? null : $this->computeInvoicePeriodForJob($job, $contract);
                $date = $job->schedule_date ? Carbon::parse($job->schedule_date)->toDateString() : '';

                return $month ?? (collect($periods)->first(fn ($period) => $date >= $period['period_start'] && $date <= $period['period_end'])['month'] ?? null);
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function getInvoiceTiming(Contract $contract): string
    {
        return 'after_service';
    }

    protected function billingIntervalMonths(Contract $contract): int
    {
        return 1;
    }

    protected function openingDpNumber(Contract $contract, ?int $periodNumber): ?string
    {
        return null;
    }

    /** CI selalu mengikuti service bulan itu; tidak ada baris yang diteruskan dari bulan sebelumnya. */
    protected function attemptTopAnchoredPeriodInvoice(Contract $contract, Collection $activeBillingGroups, array $period, Carbon $periodStart, Carbon $periodEnd): bool
    {
        return false;
    }

    protected function attemptServiceInvoicesForContract(int $contractId): void {}

    /** Service sebelum tanggal mulai sudah dipotong di Catalyst. */
    protected function getInvoiceTriggerJobsInPeriod(Contract $contract, Carbon $periodStart, Carbon $periodEnd, ?int $periodNumber = null, bool $includeLeftLocation = false): Collection
    {
        return parent::getInvoiceTriggerJobsInPeriod($contract, $periodStart, $periodEnd, $periodNumber, $includeLeftLocation)
            ->reject(fn (JobSchedule $job) => $job->ba_date && Carbon::parse($job->ba_date)->lt(DownPaymentService::startDate()))
            ->values();
    }

    /** Rental tanpa harga tidak memotong DP, jadi tidak perlu invoice CI. */
    protected function computeBillableRentalPairs(Contract $contract, Carbon $periodStart, Carbon $periodEnd, array $billedRentals = [], ?array $allowedContractRoomIds = null, ?int $periodNumber = null, array $billedJobRooms = []): array
    {
        return array_values(array_filter(
            parent::computeBillableRentalPairs($contract, $periodStart, $periodEnd, $billedRentals, $allowedContractRoomIds, $periodNumber, $billedJobRooms),
            fn (array $pair) => (float) ($pair['rental']['total_price'] ?? 0) > 0
        ));
    }

    protected function createInvoiceForRentalPeriod(Contract $contract, string $rentalPeriod, Carbon $periodStart, Carbon $periodEnd, ?BillingGroup $billingGroupOverride = null, ?Carbon $invoiceDateOverride = null, ?string $internalNote = null): Invoice
    {
        $invoice = parent::createInvoiceForRentalPeriod($contract, $rentalPeriod, $periodStart, $periodEnd, $billingGroupOverride, $invoiceDateOverride, $internalNote);
        $invoice->update(['dp_type' => Invoice::DP_TYPE_SERVICE]);

        return $invoice;
    }

    /**
     * Harga kontrak adalah harga per TOP. Bagian satu service = harga / jumlah bulan periode, dikali
     * interval bulan service rental itu (3 bulan 1x menutup 3 bulan). Dibulatkan ke bawah supaya
     * jumlah CI satu periode tidak melebihi DP-nya. Diskon invoice DP ikut diperhitungkan.
     */
    protected function createInvoiceDetail(Invoice $invoice, JobSchedule $jobSchedule, array $rental): void
    {
        $contract = Contract::with('quotation')->findOrFail($invoice->contract_id);
        $month = (int) preg_replace('/\D/', '', (string) $invoice->period_invoice);
        ['period' => $period, 'months' => $months] = DownPaymentService::periodForMonth($contract, $month);
        $covered = min($this->rentalServiceIntervalMonths((int) $rental['master_rental_id']), $months);
        $discount = $this->downPayments->sources($contract, $period, $invoice->billing_group_id)->first()?->discount_ratio ?? 0;
        $share = fn ($price) => floor(round((float) $price * $covered * (1 - $discount) / $months * 100, 4)) / 100;

        $rental['total_price'] = $share($rental['total_price'] ?? ($rental['quantity'] ?? 1) * ($rental['unit_price'] ?? 0));
        $rental['unit_price'] = $share($rental['unit_price'] ?? 0);

        parent::createInvoiceDetail($invoice, $jobSchedule, $rental);
    }

    private function rentalServiceIntervalMonths(int $masterRentalId): int
    {
        return max(1, (int) DB::table('master_rentals as mr')
            ->join('rental_service_frequencies as rsf', 'rsf.id', '=', 'mr.service_frequency_id')
            ->where('mr.id', $masterRentalId)
            ->where(fn ($q) => $q->whereNull('rsf.frequency_times_per_month')->orWhere('rsf.frequency_times_per_month', '<=', 1))
            ->value('rsf.frequency_months'));
    }
}
