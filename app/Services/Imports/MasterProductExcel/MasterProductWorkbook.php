<?php

namespace App\Services\Imports\MasterProductExcel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Isi "Master Product*.xlsx" klien (Pak Hengky) yang sudah dinormalisasi.
 *
 * Batas kolom (catatan klien, lihat CLAUDE.md "Product / Rental Master Data Source"):
 * - Sheet Rental (judul kolom A = ProductCode, B = NamaRental): HANYA kolom A-F. Kolom C dan D
 *   dua-duanya berjudul "MaterialType"; D sebenarnya Material (nama kategori produk). Kolom I
 *   "Category" (baru di file 28 Nov) hanya dipakai sebagai petunjuk untuk Material generik
 *   "REFILL" yang tidak menunjuk kategori mana pun.
 * - Sheet Product (A = ProductCode, B = ProductName): kolom A-G + H ProductType. Kolom F Qty Bom
 *   dibaca tetapi tidak dipakai (klien: kolom itu salah, ukuran ikut "ml" di ProductName).
 * - Sheet "Product Structure": pohon kategori di kolom A-D, kolom E contoh produk (diabaikan).
 *
 * Sheet dicari dari judul kolomnya, bukan nama sheet, supaya ekspor ulang dengan akhiran tanggal
 * lain tetap terbaca.
 */
class MasterProductWorkbook
{
    /** @var array<int, array{depth:int, name:string, path:string[], row:int}> */
    public array $structure = [];

    /** @var array<string, array{row:int, sku:string, name:string, category:string, brand_line:string, variant:string, qty_bom:string, part_no:string, type:string}> */
    public array $products = [];

    /** @var array<string, array{code:string, name:string, rows: array<int, array{row:int, component:string, material:string, qty:float, xfs:int, hint:string}>}> */
    public array $rentals = [];

    /** @var string[] */
    public array $warnings = [];

    public function __construct(public string $source = '') {}

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $sheets = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
        }
        $spreadsheet->disconnectWorksheets();

        return self::fromSheets($sheets, basename($path));
    }

    /**
     * @param  array<string, array<int, array<int, mixed>>>  $sheets  judul sheet => baris (kolom berindeks 0)
     */
    public static function fromSheets(array $sheets, string $source = ''): self
    {
        $book = new self($source);
        $found = ['structure' => false, 'products' => false, 'rentals' => false];

        foreach ($sheets as $title => $rows) {
            $rows = array_values($rows);
            $headerIndex = null;
            $kind = null;
            foreach (array_slice($rows, 0, 5, true) as $index => $row) {
                $a = strtolower(self::text($row[0] ?? null));
                $b = strtolower(self::text($row[1] ?? null));
                if ($a === 'productcode' && $b === 'productname') {
                    [$headerIndex, $kind] = [$index, 'products'];
                    break;
                }
                if ($a === 'productcode' && $b === 'namarental') {
                    [$headerIndex, $kind] = [$index, 'rentals'];
                    break;
                }
                if ($a === 'product structure') {
                    [$headerIndex, $kind] = [$index, 'structure'];
                    break;
                }
            }
            if ($kind === null && strtolower(trim((string) $title)) === 'product structure') {
                [$headerIndex, $kind] = [-1, 'structure'];
            }
            if ($kind === null) {
                continue;
            }
            if ($found[$kind]) {
                $book->warnings[] = "Sheet '{$title}' diabaikan: sheet {$kind} sudah ditemukan sebelumnya.";

                continue;
            }
            $found[$kind] = true;
            $data = array_slice($rows, $headerIndex + 1, null, true);
            match ($kind) {
                'structure' => $book->readStructure($data),
                'products' => $book->readProducts($data),
                'rentals' => $book->readRentals($data),
            };
        }

        foreach ($found as $kind => $ok) {
            if (! $ok) {
                $book->warnings[] = "Sheet {$kind} tidak ditemukan di file.";
            }
        }

        return $book;
    }

    private function readStructure(array $rows): void
    {
        $path = [];
        foreach ($rows as $index => $row) {
            for ($depth = 0; $depth < 4; $depth++) {
                $name = self::text($row[$depth] ?? null);
                if ($name === '') {
                    continue;
                }
                $path = array_slice($path, 0, $depth);
                if (count($path) < $depth) {
                    $this->warnings[] = 'Product Structure baris '.($index + 1)." '{$name}' tidak punya induk; dilewati.";
                    break;
                }
                $path[$depth] = $name;
                $this->structure[] = ['depth' => $depth, 'name' => $name, 'path' => $path, 'row' => $index + 1];
                break;
            }
        }
    }

    private function readProducts(array $rows): void
    {
        foreach ($rows as $index => $row) {
            $sku = self::text($row[0] ?? null);
            if ($sku === '') {
                continue;
            }
            $key = strtolower($sku);
            if (isset($this->products[$key])) {
                $this->warnings[] = "Produk {$sku} muncul lebih dari sekali (baris ".($index + 1).'); baris pertama yang dipakai.';

                continue;
            }
            $this->products[$key] = [
                'row' => $index + 1,
                'sku' => $sku,
                'name' => self::text($row[1] ?? null),
                'category' => self::text($row[2] ?? null),
                'brand_line' => self::text($row[3] ?? null),
                'variant' => self::text($row[4] ?? null),
                'qty_bom' => self::text($row[5] ?? null),
                'part_no' => self::text($row[6] ?? null),
                'type' => self::text($row[7] ?? null),
            ];
        }
    }

    private function readRentals(array $rows): void
    {
        foreach ($rows as $index => $row) {
            $code = self::text($row[0] ?? null);
            if ($code === '') {
                continue;
            }
            $key = strtolower($code);
            $name = self::text($row[1] ?? null);
            if (! isset($this->rentals[$key])) {
                $this->rentals[$key] = ['code' => $code, 'name' => $name, 'rows' => []];
            } elseif ($name !== '' && $name !== $this->rentals[$key]['name']) {
                $this->warnings[] = "Rental {$code}: nama berbeda di baris ".($index + 1)." ('{$name}'); nama pertama yang dipakai.";
            }

            $qty = $row[4] ?? null;
            $this->rentals[$key]['rows'][] = [
                'row' => $index + 1,
                'component' => self::text($row[2] ?? null),
                'material' => self::text($row[3] ?? null),
                'qty' => is_numeric($qty) ? (float) $qty : (float) str_replace(',', '.', self::text($qty)),
                'xfs' => (int) round((float) (is_numeric($row[5] ?? null) ? $row[5] : 0)),
                'hint' => self::text($row[8] ?? null),
            ];
        }
    }

    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim((string) $value);
    }
}
