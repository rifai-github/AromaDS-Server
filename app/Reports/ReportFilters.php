<?php

namespace App\Reports;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Filter umum semua laporan menu Report (spec 24 Nov 2026): range tanggal wajib, branch, dan
 * pencarian teks. Laporan boleh punya filter tambahan (extra) sendiri.
 *
 * Laporan dengan usesDateTime() menerima jam juga (Y-m-d\TH:i, dari input datetime-local):
 * WA Pak Hengky 6 Des 2026 menghitung approval "sejak 29 Nov 2026 jam 17:00".
 */
class ReportFilters
{
    /**
     * @param  array<string, string|null>  $extra
     */
    public function __construct(
        public readonly Carbon $dateFrom,
        public readonly Carbon $dateTo,
        public readonly ?int $branchId = null,
        public readonly ?string $search = null,
        public readonly array $extra = [],
        public readonly bool $withTime = false,
    ) {}

    public static function fromRequest(Request $request, BusinessReport $report): self
    {
        [$defaultFrom, $defaultTo] = $report->defaultRange();
        $withTime = $report->usesDateTime();

        [$from, $fromHasTime] = self::parseDate($request->query('date_from'), $withTime) ?? [$defaultFrom->copy(), $withTime];
        [$to, $toHasTime] = self::parseDate($request->query('date_to'), $withTime) ?? [$defaultTo->copy(), $withTime];
        if ($from->gt($to)) {
            [$from, $to, $fromHasTime, $toHasTime] = [$to, $from, $toHasTime, $fromHasTime];
        }

        $extra = [];
        foreach (array_keys($report->extraFilters()) as $key) {
            $value = $request->query($key);
            $extra[$key] = is_string($value) && $value !== '' ? $value : null;
        }

        $branchId = $request->query('branch_id');
        $search = trim((string) $request->query('search', ''));

        return new self(
            $fromHasTime ? $from->second(0) : $from->startOfDay(),
            // Jam "sampai" berlaku sampai akhir menit itu (17:00 = s/d 17:00:59).
            $toHasTime ? $to->second(59) : $to->endOfDay(),
            is_numeric($branchId) ? (int) $branchId : null,
            $search !== '' ? $search : null,
            $extra,
            $withTime,
        );
    }

    public function extra(string $key): ?string
    {
        return $this->extra[$key] ?? null;
    }

    /** Nilai input form / query string untuk batas range. */
    public function inputValue(Carbon $value): string
    {
        return $this->withTime ? $value->format('Y-m-d\TH:i') : $value->toDateString();
    }

    /** Batas range untuk tampilan (dengan jam bila laporannya memakai jam). */
    public function displayValue(Carbon $value): string
    {
        return $value->format($this->withTime ? 'd/m/Y H:i' : 'd/m/Y');
    }

    /** @return array<string, string> Query string untuk link export dengan filter yang sama. */
    public function toQuery(): array
    {
        return array_filter([
            'date_from' => $this->inputValue($this->dateFrom),
            'date_to' => $this->inputValue($this->dateTo),
            'branch_id' => $this->branchId ? (string) $this->branchId : null,
            'search' => $this->search,
        ] + $this->extra, fn ($value) => $value !== null && $value !== '');
    }

    /** @return array{0: Carbon, 1: bool}|null tanggal + apakah jamnya diisi */
    private static function parseDate(mixed $value, bool $withTime): ?array
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            if ($withTime && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/', $value)) {
                return [Carbon::createFromFormat('Y-m-d H:i', str_replace('T', ' ', $value))->second(0), true];
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return [Carbon::createFromFormat('Y-m-d', $value)->startOfDay(), false];
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }
}
