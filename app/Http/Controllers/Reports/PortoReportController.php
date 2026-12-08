<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Habitat 8 Des 2026: menu Report > Porto. Pilih periode (bulanan / kuartal / tahunan), tekan
 * Generate, file Excel dibuat di belakang (porto:generate, ~13 menit per bulan) lalu bisa diunduh
 * dari daftar di halaman yang sama.
 */
class PortoReportController extends Controller
{
    /** Satu proses saja sekaligus: query PF-B berat untuk DB Catalyst. */
    private const RUNNING_STALE_HOURS = 3;

    public function index()
    {
        $runs = DB::table('porto_runs as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->select('r.*', 'u.name as created_by_name')
            ->orderByDesc('r.id')
            ->limit(30)
            ->get();

        return view('reports.porto.index', [
            'runs' => $runs,
            'hasActiveRun' => $runs->contains(fn ($run) => $this->isActive($run)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'period_type' => 'required|in:monthly,quarterly,yearly',
            'month' => 'required|date_format:Y-m',
        ], ['month.required' => 'Pilih bulan.']);

        $base = Carbon::createFromFormat('Y-m', $data['month'])->startOfMonth();
        [$from, $to] = match ($data['period_type']) {
            'monthly' => [$base->copy(), $base->copy()->endOfMonth()],
            'quarterly' => [$base->copy()->firstOfQuarter(), $base->copy()->lastOfQuarter()],
            'yearly' => [$base->copy()->startOfYear(), $base->copy()->endOfYear()],
        };

        $active = DB::table('porto_runs')->whereIn('status', ['queued', 'running'])->get()->first(fn ($run) => $this->isActive($run));
        if ($active) {
            return back()->with('error', 'Report Porto lain masih diproses. Tunggu sampai selesai.');
        }

        $id = DB::table('porto_runs')->insertGetId([
            'period_type' => $data['period_type'],
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'status' => 'queued',
            'created_by' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->spawn($id);
        } catch (\Throwable $e) {
            DB::table('porto_runs')->where('id', $id)->update(['status' => 'failed', 'error' => $e->getMessage(), 'updated_at' => now()]);

            return back()->with('error', 'Gagal menjalankan Report Porto: '.$e->getMessage());
        }

        return back()->with('success', 'Report Porto sedang dibuat (sekitar 15 menit per bulan). Muat ulang halaman ini untuk melihat hasilnya.');
    }

    public function download(int $id)
    {
        $run = DB::table('porto_runs')->where('id', $id)->where('status', 'done')->first();
        abort_unless($run && $run->file_name && Storage::disk('local')->exists('porto/'.$run->file_name), 404);

        return Storage::disk('local')->download('porto/'.$run->file_name, $run->file_name);
    }

    private function isActive(object $run): bool
    {
        return in_array($run->status, ['queued', 'running'], true)
            && Carbon::parse($run->updated_at)->gt(now()->subHours(self::RUNNING_STALE_HOURS));
    }

    private function spawn(int $id): void
    {
        $php = PHP_BINARY;
        if (PHP_OS_FAMILY !== 'Windows' && str_contains(basename($php), 'php-fpm') && is_executable('/usr/bin/php')) {
            $php = '/usr/bin/php';
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $process = Process::fromShellCommandline(sprintf('start /B "" %s artisan porto:generate %d', escapeshellarg($php), $id), base_path());
        } else {
            $process = Process::fromShellCommandline(sprintf(
                'nohup %s artisan porto:generate %d >> %s 2>&1 &',
                escapeshellarg($php),
                $id,
                escapeshellarg(storage_path('logs/porto.log'))
            ), base_path());
        }
        $process->run();

        if (! $process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'proses tidak bisa dijalankan');
        }
    }
}
