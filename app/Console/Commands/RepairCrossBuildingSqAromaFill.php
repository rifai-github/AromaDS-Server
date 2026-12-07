<?php

namespace App\Console\Commands;

use App\Models\QuotationRoom;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 7 Des 2026 (MDN-CSR/26-12/0006): QuotationAromaGapService::fillFromMaterialIssue dulu
 * mencocokkan ruangan SQ hanya lewat NAMA ruangan se-SQ. SQ Catalyst satu customer memuat banyak
 * gedung dengan nama ruangan kembar ("Store 1", "Store 2"), jadi aroma yang dipilih di Material
 * Assign satu gedung ikut tertulis ke ruangan bernama sama di gedung lain (prod: 248 dari 264
 * pengisian sejak 4 Des, 230 di ADS-SQ/26-01/0251). Kode sudah diperbaiki (cocok per gedung);
 * command ini mengosongkan lagi aroma yang tertulis lintas gedung.
 *
 * Sumber: baris log "SQ aroma kosong diisi dari Material Assign" (quotation_room_id, product_id,
 * material_issue_id). Satu ruangan dikosongkan hanya bila:
 *  - gedung ruangan SQ (master_rooms.building_id) != gedung job material issue itu, dan
 *  - aroma_product_id ruangan masih sama dengan produk di log, dan updated_at-nya masih sama
 *    dengan waktu log (belum disentuh lagi sesudahnya).
 * Ruangan yang dikosongkan kembali ke aturan "SQ aroma kosong" dan akan terisi benar dari
 * Material Assign gedungnya sendiri.
 *
 * Default dry-run. --apply untuk menulis.
 */
class RepairCrossBuildingSqAromaFill extends Command
{
    protected $signature = 'quotations:repair-cross-building-aroma-fill
        {--apply : Tulis perubahan (default hanya laporan)}
        {--log=* : File log yang dibaca (default storage/logs/laravel*.log)}';

    protected $description = 'Kosongkan aroma ruangan SQ yang terisi dari Material Assign gedung lain (pencocokan nama ruangan lama)';

    private const MARKER = 'SQ aroma kosong diisi dari Material Assign';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $entries = $this->readLogEntries();
        $this->line('Baris log pengisian: '.count($entries));

        $jobBuildingByIssue = [];
        $candidates = [];
        $skipped = ['same_building' => 0, 'changed_since' => 0, 'unknown' => 0];

        foreach ($entries as [$loggedAt, $data]) {
            $issueId = (int) ($data['material_issue_id'] ?? 0);
            $roomId = (int) ($data['quotation_room_id'] ?? 0);
            $productId = (int) ($data['product_id'] ?? 0);

            if (! array_key_exists($issueId, $jobBuildingByIssue)) {
                $jobBuildingByIssue[$issueId] = DB::table('job_assign_material_issues as jami')
                    ->join('job_assign_schedules as jas', 'jas.id', '=', 'jami.job_assign_schedule_id')
                    ->join('job_schedules as js', 'js.id', '=', 'jas.job_schedule_id')
                    ->where('jami.material_issue_id', $issueId)
                    ->value('js.building_id');
            }

            $room = QuotationRoom::query()->with('room:id,building_id')->find($roomId);
            $jobBuildingId = (int) ($jobBuildingByIssue[$issueId] ?? 0);
            $roomBuildingId = (int) ($room?->room?->building_id ?? 0);

            if (! $room || $jobBuildingId <= 0 || $roomBuildingId <= 0) {
                $skipped['unknown']++;

                continue;
            }

            if ($jobBuildingId === $roomBuildingId) {
                $skipped['same_building']++;

                continue;
            }

            if ((int) $room->aroma_product_id !== $productId
                || optional($room->updated_at)->format('Y-m-d H:i:s') !== $loggedAt) {
                $skipped['changed_since']++;

                continue;
            }

            $candidates[$room->id] = [$room, $issueId, $jobBuildingId, $roomBuildingId];
        }

        foreach ($candidates as [$room, $issueId, $jobBuildingId, $roomBuildingId]) {
            $this->line(sprintf(
                'SQ %d ruangan %d "%s" (gedung %d) <- MI %d (gedung %d): %s',
                $room->quotation_id,
                $room->id,
                $room->room_name,
                $roomBuildingId,
                $issueId,
                $jobBuildingId,
                $room->aroma_variant
            ));
        }

        $this->line(sprintf(
            'Lintas gedung dikosongkan: %d | lewati: sama gedung %d, sudah berubah %d, tak terlacak %d',
            count($candidates),
            $skipped['same_building'],
            $skipped['changed_since'],
            $skipped['unknown']
        ));

        if (! $apply) {
            $this->warn('Dry-run. Jalankan ulang dengan --apply untuk menulis.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($candidates) {
            foreach ($candidates as [$room]) {
                // Query builder: tanpa event model / updated_at baru yang menyamarkan riwayat.
                DB::table('quotation_rooms')->where('id', $room->id)->update([
                    'aroma_product_id' => null,
                    'aroma_variant' => null,
                ]);
            }
        });

        $this->info('Selesai: '.count($candidates).' ruangan SQ dikosongkan.');

        return self::SUCCESS;
    }

    /** @return array<int, array{0: string, 1: array}> [waktu log, konteks] urut kronologis per file */
    private function readLogEntries(): array
    {
        $files = $this->option('log') ?: glob(storage_path('logs/laravel*.log')) ?: [];
        sort($files);

        $entries = [];
        foreach ($files as $file) {
            if (! is_readable($file)) {
                $this->warn("Log tak terbaca: {$file}");

                continue;
            }

            // Baca per baris: laravel.log prod bisa ratusan MB.
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                $this->warn("Log tak terbaca: {$file}");
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                if (! str_contains($line, self::MARKER)) {
                    continue;
                }
                $line = rtrim($line, "\r\n");

                if (preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\].*?(\{.*\})\s*$/', $line, $m)) {
                    $data = json_decode($m[2], true);
                    if (is_array($data)) {
                        $entries[] = [$m[1], $data];
                    }
                }
            }
            fclose($handle);
        }

        return $entries;
    }
}
