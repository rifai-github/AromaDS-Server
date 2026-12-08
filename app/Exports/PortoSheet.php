<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Satu sheet Report Porto: preamble, (judul kolom), baris; baris di $boldRows dicetak tebal. */
class PortoSheet implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(
        private string $title,
        private array $preamble,
        private array $headers,
        private array $rows,
        private array $boldRows,
    ) {}

    public function title(): string
    {
        return $this->title;
    }

    public function array(): array
    {
        return array_merge($this->preamble, [['']], $this->headers === [] ? [] : [$this->headers], $this->rows);
    }

    public function styles(Worksheet $sheet): array
    {
        $first = count($this->preamble) + 2 + ($this->headers === [] ? 0 : 1);
        $styles = [1 => ['font' => ['bold' => true, 'size' => 13]]];
        if ($this->headers !== []) {
            $styles[$first - 1] = ['font' => ['bold' => true]];
        }
        foreach ($this->boldRows as $index) {
            $styles[$first + $index] = ['font' => ['bold' => true]];
        }

        return $styles;
    }
}
