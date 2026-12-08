<?php

namespace App\Console\Commands;

use App\Exports\PortoReportExport;
use App\Services\Reports\PortoReportService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Habitat 8 Des 2026: kerjakan satu permintaan Report Porto (porto_runs) — query PF-B ke DB
 * Catalyst (hanya baca; hasil antara di tabel sementara #Porto), lalu simpan Excel
 * storage/app/porto/P-YYYYMMDD-HH:MM:SS.xlsx. Dipanggil di belakang dari halaman Report Porto.
 */
class GeneratePortoReport extends Command
{
    protected $signature = 'porto:generate {run : id porto_runs}';

    protected $description = 'Buat file Excel Report Porto dari DB Catalyst (PF-B + ringkasan PF-C)';

    public function handle(PortoReportService $porto): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(0);

        $run = DB::table('porto_runs')->find($this->argument('run'));
        if (! $run || $run->status !== 'queued') {
            $this->error('Run tidak ada atau sudah diproses.');

            return self::FAILURE;
        }

        DB::table('porto_runs')->where('id', $run->id)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);

        try {
            $from = Carbon::parse($run->date_from)->startOfDay();
            $to = Carbon::parse($run->date_to)->startOfDay();
            $detail = $porto->fetchDetail($from, $to);

            $fileName = 'P-'.now()->format('Ymd-H:i:s').'.xlsx';
            Excel::store(
                new PortoReportExport($porto->summarize($detail), $detail->values()->all(), $from->format('d/m/Y').' - '.$to->format('d/m/Y')),
                'porto/'.$fileName,
                'local'
            );

            DB::table('porto_runs')->where('id', $run->id)->update([
                'status' => 'done', 'file_name' => $fileName, 'row_count' => $detail->count(),
                'finished_at' => now(), 'updated_at' => now(),
            ]);
            $this->info("Selesai: {$fileName} ({$detail->count()} baris).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            DB::table('porto_runs')->where('id', $run->id)->update([
                'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now(), 'updated_at' => now(),
            ]);
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
