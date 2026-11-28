<?php

namespace App\Services\Imports\EmployeeExcel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Membaca file "Employee-*.xlsx" dari klien (Pak Hengky, 28 Nov 2026).
 *
 * - Sheet `Employee`: data karyawan + kolom U-AB (Username, Password, Commision Achiever,
 *   Role, Hirarki + kolom tanpa judul sesudahnya = nilai hirarki, lalu pasangan tipe/nilai
 *   berikutnya bila user punya lebih dari satu hirarki).
 * - Sheet `Team`: Team (kode), Team Name, EmpNumb, EmpName - satu baris per anggota.
 * - Sheet `ABAIKAN-TIDAK IMPORT` (dan sheet lain) tidak pernah dibaca.
 *
 * Kolom dicari berdasarkan judul, bukan posisi. Perhatikan: ada DUA kolom bernama
 * "username" - kolom T (`username`, isinya "agus1 ** Agus Supriyadi") dan kolom U
 * (`Username`, login). Yang dipakai adalah judul persis "Username".
 */
class EmployeeExcelReader
{
    public const EMPLOYEE_SHEET = 'Employee';

    public const TEAM_SHEET = 'Team';

    /** Nilai yang berarti "kosong" di ekspor Catalyst/Excel klien. */
    public const PLACEHOLDERS = ['\\n', '-', 'null', '#n/a', 'n/a', '0'];

    /**
     * @return array{employees: list<array<string, mixed>>, teams: list<array<string, mixed>>}
     */
    public function read(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([self::EMPLOYEE_SHEET, self::TEAM_SHEET]);
        $spreadsheet = $reader->load($path);

        $employeeSheet = $spreadsheet->getSheetByName(self::EMPLOYEE_SHEET);
        if (! $employeeSheet) {
            throw new RuntimeException('Sheet "'.self::EMPLOYEE_SHEET.'" tidak ada di file.');
        }

        $teamSheet = $spreadsheet->getSheetByName(self::TEAM_SHEET);

        return [
            'employees' => self::parseEmployeeRows($employeeSheet->toArray(null, false, false, false)),
            'teams' => $teamSheet ? self::parseTeamRows($teamSheet->toArray(null, false, false, false)) : [],
        ];
    }

    /**
     * @param  list<list<mixed>>  $rows  baris pertama = judul kolom
     * @return list<array<string, mixed>>
     */
    public static function parseEmployeeRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $header = array_map(fn ($h) => is_string($h) ? trim($h) : $h, array_values($rows[0]));
        $col = function (array $names, bool $required = true) use ($header): ?int {
            foreach ($names as $name) {
                $index = array_search($name, $header, true);
                if ($index !== false) {
                    return $index;
                }
            }
            if ($required) {
                throw new RuntimeException('Kolom "'.$names[0].'" tidak ada di sheet Employee.');
            }

            return null;
        };

        $idx = [
            'emp_numb' => $col(['EmpNumb']),
            'name' => $col(['EmpName']),
            'handphone' => $col(['HandPhone'], false),
            'email' => $col(['Email'], false),
            'branch_code' => $col(['Branch'], false),
            'job_title' => $col(['JobTitle'], false),
            'dept_name' => $col(['DeptName'], false),
            'username' => $col(['Username']),
            'password' => $col(['Password'], false),
            'achiever' => $col(['Commision Achiever', 'Commission Achiever'], false),
            'role' => $col(['Role'], false),
        ];
        $hierarchyIndex = $col(['Hirarki', 'Hierarki'], false);

        $employees = [];
        foreach (array_slice($rows, 1, null, true) as $offset => $row) {
            $row = array_values($row);
            $empNumb = self::cleanCode($row[$idx['emp_numb']] ?? null);
            if ($empNumb === null) {
                continue; // baris kosong
            }

            $get = fn (string $key) => $idx[$key] === null ? null : ($row[$idx[$key]] ?? null);

            $hierarchy = [];
            if ($hierarchyIndex !== null) {
                // Pasangan (tipe, nilai): kolom Hirarki + kolom sesudahnya, lalu pasangan
                // berikutnya selama kolomnya tanpa judul.
                for ($k = $hierarchyIndex; $k < count($header); $k += 2) {
                    if ($k !== $hierarchyIndex && ! self::isBlankHeader($header[$k] ?? null)) {
                        break;
                    }
                    $type = self::cleanString($row[$k] ?? null);
                    if ($type === null) {
                        continue;
                    }
                    $hierarchy[] = [
                        'type' => $type,
                        'values' => self::splitList($row[$k + 1] ?? null),
                    ];
                }
            }

            $employees[] = [
                'row' => $offset + 1,
                'emp_numb' => $empNumb,
                'name' => self::cleanString($get('name')),
                'handphone' => self::normalizePhone($get('handphone')),
                'email' => self::normalizeEmail($get('email')),
                'branch_code' => self::cleanCode($get('branch_code')),
                'job_title' => self::cleanCode($get('job_title')),
                'dept_name' => self::cleanString($get('dept_name')),
                'username' => self::cleanCode($get('username')),
                'password' => self::rawString($get('password')),
                'achiever' => strtoupper((string) self::cleanString($get('achiever'))) === 'Y',
                'role' => self::cleanString($get('role')),
                'hierarchy' => $hierarchy,
            ];
        }

        return $employees;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function parseTeamRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $header = array_map(fn ($h) => is_string($h) ? trim($h) : $h, array_values($rows[0]));
        $find = function (string $name) use ($header): int {
            $index = array_search($name, $header, true);
            if ($index === false) {
                throw new RuntimeException('Kolom "'.$name.'" tidak ada di sheet Team.');
            }

            return $index;
        };
        $codeIdx = $find('Team');
        $nameIdx = $find('Team Name');
        $empIdx = $find('EmpNumb');

        $teams = [];
        foreach (array_slice($rows, 1, null, true) as $offset => $row) {
            $row = array_values($row);
            $code = self::cleanCode($row[$codeIdx] ?? null);
            $name = self::cleanString($row[$nameIdx] ?? null);
            if ($code === null && $name === null) {
                continue;
            }

            $teams[] = [
                'row' => $offset + 1,
                'team_code' => $code ?? $name,
                'team_name' => $name ?? $code,
                'emp_numb' => self::cleanCode($row[$empIdx] ?? null),
            ];
        }

        return $teams;
    }

    public static function isPlaceholder(?string $value): bool
    {
        return $value === null || in_array(strtolower(trim($value)), self::PLACEHOLDERS, true);
    }

    /** Spasi/tab dirapikan; placeholder (\N, -, NULL, #N/A) jadi null. */
    public static function cleanString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) && floor($value) === $value) {
            $value = (string) (int) $value;
        }
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return ($value === '' || self::isPlaceholder($value)) ? null : $value;
    }

    /** Kode/username: sama dengan cleanString tetapi angka Excel (20540.0) jadi "20540". */
    public static function cleanCode($value): ?string
    {
        return self::cleanString($value);
    }

    /** Password diambil apa adanya (hanya trim) - tidak pernah dicetak. */
    public static function rawString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) && floor($value) === $value) {
            $value = (string) (int) $value;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public static function normalizeEmail($value): ?string
    {
        $value = self::cleanString($value);
        if ($value === null) {
            return null;
        }
        $value = strtolower(str_replace(' ', '', $value));

        return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    /**
     * Nomor HP. Sel angka di Excel kehilangan nol di depan (81234567890) - dikembalikan jadi
     * 081234567890. Placeholder / kurang dari 6 digit = null.
     */
    public static function normalizePhone($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || (is_float($value) && floor($value) === $value)) {
            $value = (string) (int) $value;
        }
        $value = self::cleanString($value);
        if ($value === null || str_contains($value, '@')) {
            return null;
        }
        $value = trim(preg_replace('/\s+/', ' ', preg_replace('/[^0-9+\-\s()\/]/', ' ', $value)));
        if (preg_match_all('/\d/', $value) < 6) {
            return null;
        }
        if (preg_match('/^8\d{7,12}$/', $value)) {
            $value = '0'.$value;
        }

        return mb_substr($value, 0, 20);
    }

    /** "Balikpapan, Banjarmasin, Samarinda" -> ['Balikpapan', 'Banjarmasin', 'Samarinda'] */
    public static function splitList($value): array
    {
        $value = self::cleanString($value);
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($part) => self::cleanString($part),
            preg_split('/[,;\n]+/', $value)
        )));
    }

    protected static function isBlankHeader($value): bool
    {
        return $value === null || trim((string) $value) === '';
    }
}
