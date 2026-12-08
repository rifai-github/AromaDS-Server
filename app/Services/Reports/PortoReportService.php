<?php

namespace App\Services\Reports;

use App\Services\System\CatalystSourceConnectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Report Porto (Habitat 8 Des 2026): portofolio unit per periode, langsung dari DB Catalyst.
 *
 * Detail = query klien PF-B.sql (resources/sql/porto) apa adanya: baris Active, Suspend,
 * Terminate dan Remove per kontrak x gedung x ruang x rental. Kontrak yang sudah di-renew
 * otomatis tidak ikut (aturan PF-B). Klien menyimpan hasilnya ke tabel P####_...; di sini ke
 * tabel sementara #Porto (tempdb), jadi tidak ada yang ditulis ke tabel Catalyst.
 *
 * Ringkasan = PF-C.sql: ACTIVE (CoJ C), JOB ORDER (CoJ J, nilai x periode/12), SUSPEND, REMOVE
 * (Terminate + Remove), per Departemen / Marketing / Cabang gedung x Rental Category; CoJ X
 * dikelompokkan sebagai "Cross-Selling".
 *
 * Satu bulan ~13 menit di prod (8 Des 2026), karena itu dijalankan di belakang (porto:generate).
 */
class PortoReportService
{
    public const SQL_PATH = 'sql/porto/PF-B.tsql';

    public const CATEGORIES = ['ACTIVE', 'JOB ORDER', 'SUSPEND', 'REMOVE'];

    public const GROUPINGS = ['DeptName' => 'Departemen', 'EmpName' => 'Marketing', 'BuildingBranch' => 'Cabang Gedung'];

    /**
     * Koreksi departemen per marketing + cabang kontrak dari PF-C.sql (UPDATE DeptName ...).
     * [nama marketing, kode cabang kontrak, departemen].
     */
    public const DEPARTMENT_OVERRIDES = [
        ['Edward Kosasih', ['PLB'], 'Palembang'],
        ['Edward Kosasih', ['LPG'], 'Lampung'],
        ['Indra Setiawan', ['BLP', 'BNJ', 'SMD'], 'Kalimantan'],
        ['Dwi Unggul Prasetia', ['SMD'], 'Kalimantan'],
        ['Yudha Aditya Rizaldi', ['BNJ'], 'Kalimantan'],
        ['Krisna Pramana Putra', ['BLP'], 'Kalimantan'],
        ['Furton Susanto', ['ADS'], 'MKT-JKT-Corporate'],
        ['Furton Susanto', ['PKU'], 'Pekanbaru'],
        ['Furton Susanto', ['BTM'], 'Batam'],
    ];

    /**
     * Statement PF-B untuk periode ini: tiap blok "DECLARE @Dari" jadi satu statement dengan
     * tanggal periode, tabel P####_... diganti #Porto.
     *
     * @return array<int, string>
     */
    public function statements(Carbon $from, Carbon $to): array
    {
        $sql = preg_replace('/P\d{4}_\d{6}_\d{4}/', '#Porto', file_get_contents(resource_path(self::SQL_PATH)));
        $chunks = preg_split('/^(?=DECLARE @Dari)/m', str_replace("\r\n", "\n", $sql));
        array_shift($chunks);

        $declare = sprintf("SET NOCOUNT ON; DECLARE @Dari VARCHAR(8)='%s', @Sampai VARCHAR(8)='%s'", $from->format('ymd'), $to->format('ymd'));

        return array_map(
            fn ($chunk) => rtrim(trim(preg_replace('/^DECLARE @Dari[^\n]*/', $declare, $chunk)), ';'),
            $chunks
        );
    }

    /** @return Collection<int, array<string, mixed>> baris detail PF-B */
    public function fetchDetail(Carbon $from, Carbon $to): Collection
    {
        $connection = DB::connection(app(CatalystSourceConnectionService::class)->connectionName());
        foreach ($this->statements($from, $to) as $statement) {
            $connection->unprepared($statement);
        }

        try {
            return collect($connection->select('SELECT * FROM #Porto'))->map(fn ($row) => (array) $row);
        } finally {
            $connection->unprepared('DROP TABLE IF EXISTS #Porto');
        }
    }

    /**
     * Rapikan baris seperti PF-C sebelum dirangkum: CoJ kosong = C bila periode >= 12 bulan,
     * selain itu J; koreksi departemen per marketing/cabang.
     */
    public function normalize(array $row): array
    {
        $coj = strtoupper(trim((string) ($row['CoJ'] ?? '')));
        $row['CoJ'] = $coj !== '' ? $coj : ((int) ($row['ContractPeriod'] ?? 0) >= 12 ? 'C' : 'J');

        foreach (self::DEPARTMENT_OVERRIDES as [$employee, $branches, $department]) {
            if (($row['EmpName'] ?? null) === $employee && in_array($row['ContractBranch'] ?? null, $branches, true)) {
                $row['DeptName'] = $department;
            }
        }

        return $row;
    }

    /** Kategori PF-C sebuah baris, atau null bila tidak masuk ringkasan. */
    public function categoryOf(array $row): ?string
    {
        $remark = strtolower((string) ($row['Remark'] ?? ''));
        $coj = $row['CoJ'];

        if (str_contains($remark, 'active')) {
            return match ($coj) {
                'C', 'X' => 'ACTIVE',
                'J' => 'JOB ORDER',
                default => null,
            };
        }
        if (str_contains($remark, 'suspend:')) {
            return 'SUSPEND';
        }
        if (str_contains($remark, 'terminate:') || str_contains($remark, 'remove:')) {
            return 'REMOVE';
        }

        return null;
    }

    /**
     * Ringkasan PF-C: [kelompok][kategori] => baris {group, rental_category, qty, value}.
     * Qty Active/Job Order = unit on wall, Suspend/Remove = qty service. Nilai Job Order =
     * nilai bulanan / 12 x periode kontrak ("Job order khusus Pak Jeffry").
     *
     * @return array<string, array<string, array<int, array{group: string, rental_category: string, qty: float, value: float}>>>
     */
    public function summarize(Collection $detail): array
    {
        $rows = $detail->map(fn ($row) => $this->normalize($row))
            ->map(fn ($row) => $row + ['_category' => $this->categoryOf($row)])
            ->filter(fn ($row) => $row['_category'] !== null);

        $summary = [];
        foreach (self::GROUPINGS as $column => $label) {
            foreach (self::CATEGORIES as $category) {
                $summary[$label][$category] = $rows->where('_category', $category)
                    ->groupBy(fn ($row) => ($row['CoJ'] === 'X' ? 'Cross-Selling' : ((string) ($row[$column] ?? '') ?: '-'))."\x1F".((string) ($row['RentalCategory'] ?? '') ?: '-'))
                    ->map(function (Collection $group, string $key) use ($category) {
                        [$name, $rentalCategory] = explode("\x1F", $key);

                        return [
                            'group' => $name,
                            'rental_category' => $rentalCategory,
                            'qty' => (float) $group->sum(fn ($row) => in_array($category, ['ACTIVE', 'JOB ORDER'], true) ? $row['QtyOnWall'] : $row['QtyService']),
                            'value' => (float) $group->sum(fn ($row) => $category === 'JOB ORDER'
                                ? (float) $row['PFValue'] / 12 * (int) $row['ContractPeriod']
                                : (float) $row['PFValue']),
                        ];
                    })
                    ->sortBy(fn ($row) => [$row['group'] === 'Cross-Selling' ? 1 : 0, $row['group'], $row['rental_category']])
                    ->values()
                    ->all();
            }
        }

        return $summary;
    }
}
