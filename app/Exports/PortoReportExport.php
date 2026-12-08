<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Report Porto (Habitat 8 Des 2026): sheet Ringkasan (format PF-C) + sheet Detail (baris PF-B).
 */
class PortoReportExport implements WithMultipleSheets
{
    /**
     * @param  array<string, array<string, array<int, array<string, mixed>>>>  $summary
     * @param  array<int, array<string, mixed>>  $detail
     */
    public function __construct(private array $summary, private array $detail, private string $periodLabel) {}

    public function sheets(): array
    {
        $rows = [];
        $boldRows = [];
        foreach ($this->summary as $grouping => $categories) {
            foreach ($categories as $category => $lines) {
                $boldRows[] = count($rows);
                $rows[] = [$category.' per '.$grouping, 'Rental Category', 'Qty', 'Value'];
                foreach ($lines as $line) {
                    $rows[] = [$line['group'], $line['rental_category'], $line['qty'], $line['value']];
                }
                $boldRows[] = count($rows);
                $rows[] = ['TOTAL', '', array_sum(array_column($lines, 'qty')), array_sum(array_column($lines, 'value'))];
                $rows[] = [''];
            }
        }

        $detailHeaders = $this->detail === [] ? ['Tidak ada data'] : array_keys($this->detail[0]);
        $preamble = [['Report Porto'], ['Periode: '.$this->periodLabel], ['Digenerate: '.now()->format('d/m/Y H:i')]];

        return [
            new PortoSheet('Ringkasan', $preamble, [], $rows, $boldRows),
            new PortoSheet('Detail', $preamble, $detailHeaders, array_map('array_values', $this->detail), []),
        ];
    }
}
