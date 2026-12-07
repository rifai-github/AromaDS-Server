<?php

namespace App\Http\Controllers\Reports;

use App\Exports\BusinessReportExport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Models\Branch;
use App\Reports\BusinessReport;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Halaman menu Report (spec Halaman Report 24 Nov 2026): satu controller untuk semua laporan di
 * ReportRegistry. Izin per laporan dicek di route (middleware permission:reports.{key}).
 */
class BusinessReportController extends Controller
{
    /** PDF dibuat dompdf di memori; di atas ini user diminta mempersempit filter. */
    private const PDF_MAX_ROWS = 3000;

    public function show(Request $request, string $report)
    {
        $definition = $this->resolve($report);
        $filters = ReportFilters::fromRequest($request, $definition);
        $rows = $this->rowsFor($definition, $filters);

        $perPage = (int) $request->query('per_page', 25);
        $perPage = in_array($perPage, [25, 50, 100], true) ? $perPage : 25;
        $page = max(1, (int) $request->query('page', 1));

        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->except('page')]
        );

        return view('reports.business.show', [
            'report' => $definition,
            'filters' => $filters,
            'rows' => $paginator,
            'branches' => $this->branches(),
            'exportQuery' => $filters->toQuery(),
            // WA Pak Hengky 6 Des 2026: setiap report menampilkan tanggal & jam di-generate.
            'generatedAt' => now(),
        ]);
    }

    public function export(Request $request, string $report, string $format)
    {
        $definition = $this->resolve($report);
        $filters = ReportFilters::fromRequest($request, $definition);
        $rows = $this->rowsFor($definition, $filters);
        $filename = Str::slug($definition->title()).'_'.$filters->dateFrom->format('Ymd').'-'.$filters->dateTo->format('Ymd');

        if ($format === 'xlsx') {
            $columns = $definition->columns();
            $groupKey = $definition->groupColumn();
            $groupRows = [];

            if ($groupKey === null) {
                $headers = array_values($columns);
                $data = $rows->map(fn (array $row) => array_map(fn ($key) => $row[$key] ?? '', array_keys($columns)))->all();
            } else {
                // Report Pipeline (format Pak Hengky 7 Des 2026): nama grup di kolom A pada barisnya
                // sendiri, baris detail mulai kolom B.
                $detailKeys = array_values(array_filter(array_keys($columns), fn ($key) => $key !== $groupKey));
                $headers = array_merge([''], array_map(fn ($key) => $columns[$key], $detailKeys));
                $data = [];
                $previous = null;
                foreach ($rows as $index => $row) {
                    if ($index === 0 || ($row[$groupKey] ?? null) !== $previous) {
                        $groupRows[] = count($data);
                        $data[] = [$row[$groupKey] ?? '-'];
                        $previous = $row[$groupKey] ?? null;
                    }
                    $data[] = array_merge([''], array_map(fn ($key) => $row[$key] ?? '', $detailKeys));
                }
            }

            $preamble = [
                [$definition->title()],
                [$definition->dateLabel().': '.$filters->displayValue($filters->dateFrom).' - '.$filters->displayValue($filters->dateTo)],
            ];
            $activeFilters = $this->activeFilterLabels($definition, $filters);
            if ($activeFilters !== []) {
                $preamble[] = ['Filter: '.implode(' · ', $activeFilters)];
            }
            $preamble[] = ['Digenerate: '.now()->format('d/m/Y H:i').' oleh '.(auth()->user()->name ?? '-')];

            return Excel::download(new BusinessReportExport($headers, $data, $preamble, $groupRows), $filename.'.xlsx');
        }

        if ($rows->count() > self::PDF_MAX_ROWS) {
            return back()->with('error', 'Data terlalu banyak untuk PDF ('.number_format($rows->count(), 0, ',', '.')
                .' baris, maks. '.number_format(self::PDF_MAX_ROWS, 0, ',', '.').'). Persempit filter atau gunakan Export Excel.');
        }

        $branchName = $filters->branchId ? Branch::whereKey($filters->branchId)->value('name') : null;

        return Pdf::loadView('reports.business.pdf', [
            'report' => $definition,
            'filters' => $filters,
            'rows' => $rows,
            'branchName' => $branchName,
            'generatedAt' => now(),
        ])->setPaper('a4', 'landscape')->download($filename.'.pdf');
    }

    private function resolve(string $key): BusinessReport
    {
        $definition = ReportRegistry::find($key);
        abort_unless($definition, 404);

        // Izin per laporan (reports.{key}) dengan aturan yang sama seperti middleware
        // permission: Admin/Management lolos, role lain lewat System Role.
        $response = app(CheckPermission::class)->handle(request(), fn () => response('ok'), $definition->permission());
        abort_if($response->getStatusCode() === 403, 403);

        return $definition;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rowsFor(BusinessReport $definition, ReportFilters $filters): Collection
    {
        $rows = $definition->rows($filters)->values();

        if ($filters->search !== null) {
            $needle = Str::lower($filters->search);
            $rows = $rows->filter(function (array $row) use ($needle) {
                foreach ($row as $key => $value) {
                    if (! str_starts_with((string) $key, '_') && is_scalar($value) && str_contains(Str::lower((string) $value), $needle)) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        return $rows;
    }

    /** @return array<int, string> "Branch: Jakarta", "Marketing: Hengky", ... untuk kepala export. */
    private function activeFilterLabels(BusinessReport $definition, ReportFilters $filters): array
    {
        $labels = [];
        if ($filters->branchId) {
            $labels[] = 'Branch: '.(Branch::whereKey($filters->branchId)->value('name') ?? $filters->branchId);
        }
        foreach ($definition->extraFilters() as $key => $filter) {
            $value = $filters->extra($key);
            if ($value === null) {
                continue;
            }
            $shown = ($filter['type'] ?? 'select') === 'date'
                ? (\Illuminate\Support\Carbon::hasFormat($value, 'Y-m-d') ? \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $value)->format('d/m/Y') : $value)
                : ($filter['options'][$value] ?? $value);
            $labels[] = $filter['label'].': '.$shown;
        }
        if ($filters->search !== null) {
            $labels[] = 'Cari: '.$filters->search;
        }

        return $labels;
    }

    private function branches(): Collection
    {
        return Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }
}
