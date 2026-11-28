<?php

namespace App\Console\Commands;

use App\Services\Imports\EmployeeExcel\EmployeeExcelImporter;
use App\Services\Imports\EmployeeExcel\EmployeeExcelReader;
use Illuminate\Console\Command;

/**
 * Import Employee-*.xlsx klien (username, password, role, Hirarki Data, Commission Achiever,
 * team). Dry-run secara default; --apply menulis dalam satu transaksi.
 *
 * Dijalankan SESUDAH Catalyst Full Migration (yang meng-upsert users dari MsEmployee), karena
 * user dicocokkan lewat EmpNumb = source_import_maps MsEmployee / users.nik.
 *
 * Password dan data pribadi (KTP/NPWP/tanggal lahir) tidak pernah dicetak atau ditulis ke laporan.
 */
class ImportEmployeeExcel extends Command
{
    protected $signature = 'users:import-employee-excel
        {file : Path ke Employee-*.xlsx}
        {--apply : Tulis ke database (default: dry-run)}
        {--only= : users | teams}
        {--report= : Tulis laporan per baris ke file .csv atau .md (tanpa password)}
        {--role-map=* : Alias role "Nama Excel=Nama di tabel roles", boleh berulang}
        {--free-conflicting-usernames : Username yang dipakai user lain (di luar file) di-rename jadi <username>-old<id>}
        {--prune-team-members : Hapus anggota team yang tidak ada di sheet Team}
        {--create-missing-roles : Buat role yang tidak ada di tabel roles (tanpa izin - atur di Master Role)}
        {--adopt-username-matches : EmpNumb tanpa user: pakai akun manual ber-username sama (nik-nya diganti EmpNumb)}';

    protected $description = 'Import user/role/Hirarki Data/team dari Employee Excel klien (dry-run default)';

    public function handle(): int
    {
        $only = $this->option('only') ?: null;
        if ($only !== null && ! in_array($only, ['users', 'teams'], true)) {
            $this->error('--only harus users atau teams.');

            return self::INVALID;
        }

        $roleMap = [];
        foreach ((array) $this->option('role-map') as $pair) {
            if (! str_contains((string) $pair, '=')) {
                $this->error("--role-map harus berbentuk \"Excel=Role\": {$pair}");

                return self::INVALID;
            }
            [$from, $to] = array_map('trim', explode('=', $pair, 2));
            $roleMap[$from] = $to;
        }

        $data = (new EmployeeExcelReader)->read($this->argument('file'));
        $apply = (bool) $this->option('apply');

        $importer = new EmployeeExcelImporter(
            roleMap: $roleMap,
            freeConflictingUsernames: (bool) $this->option('free-conflicting-usernames'),
            pruneTeamMembers: (bool) $this->option('prune-team-members'),
            createMissingRoles: (bool) $this->option('create-missing-roles'),
            adoptUsernameMatches: (bool) $this->option('adopt-username-matches'),
        );
        $report = $importer->run($data['employees'], $data['teams'], $apply, $only);

        $this->line($apply ? '<info>APPLY selesai (transaksi di-commit).</info>' : '<comment>DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.</comment>');
        $this->printSummary($report);

        if ($path = $this->option('report')) {
            $this->writeReport($path, $importer->userRows(), $report);
            $this->info("Laporan ditulis ke {$path}");
        }

        return self::SUCCESS;
    }

    protected function printSummary(array $report): void
    {
        $fmt = fn ($value) => is_array($value)
            ? ($value === [] ? '-' : collect($value)->map(fn ($v, $k) => is_int($k) ? $v : "{$k}: {$v}")->implode(', '))
            : (is_bool($value) ? ($value ? 'ya' : 'tidak') : (string) $value);

        foreach (['users', 'roles', 'hierarchy', 'teams'] as $section) {
            if (($report['only'] === 'teams' && $section !== 'teams') || ($report['only'] === 'users' && $section === 'teams')) {
                continue;
            }
            $this->newLine();
            $this->line("<options=bold>[{$section}]</>");
            $this->table(['item', 'nilai'], collect($report[$section])->map(fn ($v, $k) => [$k, $fmt($v)])->values()->all());
        }

        $problems = $report['problems'];
        $teamProblems = collect($report['team_rows'])->filter(fn ($r) => $r['problems'] !== '')->count();
        $this->newLine();
        $this->line('<options=bold>Masalah: '.count($problems).' baris user, '.$teamProblems.' team</>');
        foreach (array_slice($problems, 0, 60) as $problem) {
            $this->line(sprintf('  baris %s  %s  %s  %s', $problem['row'] ?? '-', $problem['emp_numb'] ?? '-', $problem['username'] ?? '-', $problem['message']));
        }
        if (count($problems) > 60) {
            $this->line('  ... '.(count($problems) - 60).' lagi - lihat --report.');
        }
    }

    protected function writeReport(string $path, array $userRows, array $report): void
    {
        $dir = dirname($path);
        if ($dir !== '' && ! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if (str_ends_with(strtolower($path), '.md')) {
            $lines = ['# Import Employee Excel - '.($report['applied'] ? 'APPLY' : 'DRY-RUN').' '.now()->toDateTimeString(), ''];
            foreach (['users', 'roles', 'hierarchy', 'teams'] as $section) {
                $lines[] = "## {$section}";
                $lines[] = '';
                foreach ($report[$section] as $key => $value) {
                    $lines[] = '- '.$key.': '.(is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : var_export($value, true));
                }
                $lines[] = '';
            }
            $lines = array_merge($lines, $this->markdownTable('Users', $userRows), $this->markdownTable('Teams', $report['team_rows']));
            file_put_contents($path, implode("\n", $lines)."\n");

            return;
        }

        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        $rows = array_merge(
            array_map(fn ($r) => ['section' => 'user'] + $r, $userRows),
            array_map(fn ($r) => ['section' => 'team'] + $r, $report['team_rows'])
        );
        $columns = [];
        foreach ($rows as $row) {
            $columns = array_values(array_unique(array_merge($columns, array_keys($row))));
        }
        fputcsv($handle, $columns);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($c) => $row[$c] ?? '', $columns));
        }
        fclose($handle);
    }

    protected function markdownTable(string $title, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $columns = array_keys($rows[0]);
        $lines = ["## {$title}", '', '| '.implode(' | ', $columns).' |', '|'.str_repeat(' --- |', count($columns))];
        foreach ($rows as $row) {
            $lines[] = '| '.implode(' | ', array_map(fn ($c) => str_replace(['|', "\n"], ['/', ' '], (string) ($row[$c] ?? '')), $columns)).' |';
        }
        $lines[] = '';

        return $lines;
    }
}
