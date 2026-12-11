<?php

namespace App\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Report Pipeline (tim 4 Des 2026 poin 5, format dari Pak Hengky 7 Des 2026): kunjungan marketing
 * dikelompokkan per customer. Filter: Visit Date (range utama), FollUp Date, Branch, Marketing,
 * Cari. Kolom: Marketing, Visit Date, FollUp Date, Created At, Agenda, Dokumen, Kompetitor,
 * Catatan Kompetitor, Catatan.
 *
 * Marketing = pembuat pipeline (kolom "Created By" di daftar Pipeline). Branch = cabang gedung
 * pipeline, atau cabang utama marketing-nya (buildings.branch_id di prod masih kosong).
 * Hak lihat sama dengan halaman Pipeline (Hirarki Data).
 *
 * Hengky 12 Des 2026 (review Bu Heksa): baris grup = nama Building (fallback customer bila
 * pipeline tanpa gedung).
 */
class PipelineReport extends BusinessReport
{
    public function __construct(private ReportData $data) {}

    public function key(): string
    {
        return 'pipeline';
    }

    public function title(): string
    {
        return 'Pipeline';
    }

    public function description(): string
    {
        return 'Kunjungan marketing per customer: agenda, dokumen terkait (SQ, kontrak, survey, JA), kompetitor dan catatan.';
    }

    public function dateLabel(): string
    {
        return 'Visit Date';
    }

    /** Kunjungan umumnya sudah lewat: default 30 hari ke belakang s/d 30 hari ke depan. */
    public function defaultRange(): array
    {
        return [now()->subDays(30)->startOfDay(), now()->addDays(30)->startOfDay()];
    }

    public function extraFilters(): array
    {
        $marketing = $this->data->pipelines()
            ->join('users as mk', 'mk.id', '=', 'marketing_pipelines.created_by')
            ->orderBy('mk.name')
            ->distinct()
            ->pluck('mk.name', 'mk.id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => $name])
            ->all();

        return [
            'follow_up_from' => ['label' => 'FollUp Date dari', 'type' => 'date'],
            'follow_up_to' => ['label' => 'FollUp Date sampai', 'type' => 'date'],
            'marketing_id' => ['label' => 'Marketing', 'options' => $marketing, 'placeholder' => 'Semua marketing'],
        ];
    }

    public function groupColumn(): ?string
    {
        return 'building';
    }

    public function columns(): array
    {
        return [
            'building' => 'Building',
            'marketing' => 'Marketing',
            'visit_date' => 'Visit Date',
            'follow_up_date' => 'FollUp Date',
            'created_at' => 'Created At',
            'agenda' => 'Agenda',
            'documents' => 'Dokumen',
            'competitor' => 'Kompetitor',
            'competitor_remark' => 'Catatan Kompetitor',
            'notes' => 'Catatan',
        ];
    }

    public function rows(ReportFilters $filters): Collection
    {
        $query = $this->data->pipelines()
            ->leftJoin('customers as cu', 'cu.id', '=', 'marketing_pipelines.customer_id')
            ->leftJoin('users as mk', 'mk.id', '=', 'marketing_pipelines.created_by')
            ->leftJoin('buildings as b', 'b.id', '=', 'marketing_pipelines.building_id')
            ->leftJoin('option_details as comp', 'comp.id', '=', 'marketing_pipelines.competitor_option_id')
            ->whereBetween('marketing_pipelines.visit_date', [$filters->dateFrom, $filters->dateTo]);

        if ($from = $this->parseDate($filters->extra('follow_up_from'))) {
            $query->where('marketing_pipelines.follow_up_date', '>=', $from->startOfDay());
        }
        if ($to = $this->parseDate($filters->extra('follow_up_to'))) {
            $query->where('marketing_pipelines.follow_up_date', '<=', $to->endOfDay());
        }
        if ($marketingId = $filters->extra('marketing_id')) {
            $query->where('marketing_pipelines.created_by', (int) $marketingId);
        }
        if ($filters->branchId) {
            $query->where(fn ($q) => $q->where('b.branch_id', $filters->branchId)
                ->orWhere(fn ($q) => $q->whereNull('b.branch_id')->where('mk.branch_id', $filters->branchId)));
        }

        $pipelines = $query
            ->orderByRaw("COALESCE(NULLIF(TRIM(b.nama_gedung), ''), NULLIF(TRIM(b.name), ''), cu.name, marketing_pipelines.company_name)")
            ->orderBy('marketing_pipelines.visit_date')
            ->orderBy('marketing_pipelines.id')
            ->get([
                'marketing_pipelines.id', 'marketing_pipelines.visit_date', 'marketing_pipelines.follow_up_date',
                'marketing_pipelines.created_at', 'marketing_pipelines.company_name', 'marketing_pipelines.agenda_list',
                'marketing_pipelines.visit_result', 'marketing_pipelines.quotation_list', 'marketing_pipelines.contract_list',
                'marketing_pipelines.survey_list', 'marketing_pipelines.job_advice_list', 'marketing_pipelines.competitor_remark',
                'marketing_pipelines.notes', 'cu.name as customer_name', 'mk.name as marketing_name',
                'comp.option_name as competitor_name', 'b.nama_gedung as building_nama_gedung', 'b.name as building_name',
            ]);

        $numbers = $this->documentNumbers($pipelines);

        return $pipelines->map(function ($row) use ($numbers) {
            $agenda = collect($this->idList($row->agenda_list, false))->filter(fn ($item) => trim((string) $item) !== '');
            if ($agenda->isEmpty() && trim((string) $row->visit_result) !== '') {
                $agenda = collect([$row->visit_result]);
            }

            $documents = collect(['quotation_list' => 'quotations', 'contract_list' => 'contracts', 'survey_list' => 'surveys', 'job_advice_list' => 'job_advices'])
                ->flatMap(fn ($table, $column) => collect($this->idList($row->{$column}))->map(fn ($id) => $numbers[$table][$id] ?? null))
                ->filter()
                ->unique();

            return [
                'building' => trim((string) ($row->building_nama_gedung ?: $row->building_name ?: $row->customer_name ?: $row->company_name)) ?: '-',
                'marketing' => $row->marketing_name ?: '-',
                'visit_date' => $this->dateTime($row->visit_date),
                'follow_up_date' => $this->dateTime($row->follow_up_date),
                'created_at' => $this->dateTime($row->created_at),
                'agenda' => $agenda->isEmpty() ? '-' : $agenda->implode("\n"),
                'documents' => $documents->isEmpty() ? '-' : $documents->implode("\n"),
                'competitor' => $row->competitor_name ?: '-',
                'competitor_remark' => trim((string) $row->competitor_remark) ?: '-',
                'notes' => trim((string) $row->notes) ?: '-',
            ];
        })->values();
    }

    /** "01 Des 2026 - 19:30"; jam tidak ditulis bila 00:00 (visit date lama tanpa jam). */
    private function dateTime(mixed $value): string
    {
        if (empty($value)) {
            return '-';
        }

        try {
            $date = Carbon::parse($value)->locale('id');
        } catch (\Throwable) {
            return '-';
        }

        return $date->format('H:i') === '00:00'
            ? $date->translatedFormat('d M Y')
            : $date->translatedFormat('d M Y - H:i');
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value);
    }

    /** @return array<int, mixed> isi kolom JSON list (id dokumen / teks agenda) */
    private function idList(mixed $value, bool $ids = true): array
    {
        $list = is_array($value) ? $value : json_decode((string) $value, true);
        if (! is_array($list)) {
            return [];
        }

        return $ids ? array_values(array_filter(array_map('intval', $list))) : array_values($list);
    }

    /** @return array<string, array<int, string>> tabel => [id => nomor dokumen] */
    private function documentNumbers(Collection $pipelines): array
    {
        $sources = [
            'quotations' => ['quotation_list', 'quotation_number'],
            'contracts' => ['contract_list', 'contract_number'],
            'surveys' => ['survey_list', 'survey_number'],
            'job_advices' => ['job_advice_list', 'job_advice_number'],
        ];

        $numbers = [];
        foreach ($sources as $table => [$column, $numberColumn]) {
            $ids = $pipelines->flatMap(fn ($row) => $this->idList($row->{$column}))->unique()->values()->all();
            $numbers[$table] = $ids === [] ? [] : DB::table($table)->whereIn('id', $ids)->pluck($numberColumn, 'id')->all();
        }

        return $numbers;
    }
}
