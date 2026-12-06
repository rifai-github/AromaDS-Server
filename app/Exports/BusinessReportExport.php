<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel laporan menu Report. WithStrictNullComparison supaya angka 0 (mis. Qty Free 0)
 * tetap tertulis 0, bukan sel kosong.
 *
 * Preamble (judul, range, waktu generate — WA Pak Hengky 6 Des 2026) ditulis di atas tabel,
 * dipisah satu baris kosong dari judul kolom.
 */
class BusinessReportExport implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithStyles
{
    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, array<int, string>>  $preamble
     */
    public function __construct(
        private array $headers,
        private array $rows,
        private array $preamble = [],
    ) {}

    public function array(): array
    {
        $top = $this->preamble === [] ? [] : array_merge($this->preamble, [['']]);

        return array_merge($top, [$this->headers], $this->rows);
    }

    /** Nomor baris judul kolom (1-based). */
    public function headerRow(): int
    {
        return $this->preamble === [] ? 1 : count($this->preamble) + 2;
    }

    public function styles(Worksheet $sheet): array
    {
        $styles = [$this->headerRow() => ['font' => ['bold' => true]]];
        if ($this->preamble !== []) {
            $styles[1] = ['font' => ['bold' => true, 'size' => 13]];
        }

        return $styles;
    }
}
