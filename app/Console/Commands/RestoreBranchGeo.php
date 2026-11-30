<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pulihkan provinsi/kota/kecamatan/kelurahan/kode pos Master Branch dari snapshot JSON.
 *
 * 30 Nov 2026: import Catalyst 27 Nov 04:53 menimpa provinsi/kota 11 cabang (BAL, BDG, BTM, ...)
 * dengan DKI Jakarta / Jakarta Barat. Nilai yang benar (hasil edit Pak Hengky 13-16 Nov) diambil
 * dari backup prod sebelum import itu: database/data/branch_geo_backup_20261127.json.
 * Sejak commit ini importer tidak lagi menimpa kolom tersebut untuk cabang yang sudah ada.
 *
 * Dicocokkan per id (kode bisa berubah: id 23 JKT -> ADS). Nilai NULL di snapshot tidak
 * mengosongkan data sekarang. Hanya kolom wilayah & kode pos yang disentuh.
 */
class RestoreBranchGeo extends Command
{
    private const FIELDS = ['province_id', 'city_id', 'district_id', 'subdistrict_id', 'postal_code'];

    protected $signature = 'branches:restore-geo
        {file? : Snapshot JSON (default database/data/branch_geo_backup_20261127.json)}
        {--apply : Tulis ke database (default: dry-run)}';

    protected $description = 'Pulihkan provinsi/kota/kode pos Master Branch dari snapshot backup (dry-run default)';

    public function handle(): int
    {
        $path = $this->argument('file') ?: database_path('data/branch_geo_backup_20261127.json');
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $snapshot = json_decode(file_get_contents($path), true);
        $rows = $snapshot['branches'] ?? $snapshot;
        $columns = Schema::getColumnListing('branches');
        $fields = array_values(array_intersect(self::FIELDS, $columns));
        $province = DB::table('provinces')->pluck('name', 'id');
        $city = DB::table('cities')->pluck('name', 'id');
        $label = fn ($p, $c) => ($province[$p] ?? '-').' / '.($city[$c] ?? '-');

        $updates = [];
        $report = [];
        foreach ($rows as $row) {
            $branch = DB::table('branches')->where('id', (int) $row['id'])->first();
            if (! $branch) {
                $report[] = [$row['code'] ?? '?', $row['id'], 'tidak ada', '', ''];

                continue;
            }

            $changes = [];
            foreach ($fields as $field) {
                $value = $row[$field] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                if ((string) $branch->{$field} !== (string) $value) {
                    $changes[$field] = $value;
                }
            }

            $code = $branch->code.(($row['code'] ?? $branch->code) !== $branch->code ? " (backup {$row['code']})" : '');
            if ($changes) {
                $updates[$branch->id] = $changes;
                $report[] = [
                    $code,
                    $branch->id,
                    $label($branch->province_id, $branch->city_id),
                    $label($changes['province_id'] ?? $branch->province_id, $changes['city_id'] ?? $branch->city_id),
                    implode(', ', array_keys($changes)),
                ];
            }
        }

        $this->table(['cabang', 'id', 'sekarang', 'dipulihkan ke', 'kolom'], $report);
        $this->line(count($updates).' cabang akan diubah.');

        if (! $this->option('apply')) {
            $this->comment('DRY-RUN - tidak ada yang ditulis. Tambahkan --apply untuk menulis.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($updates, $columns) {
            foreach ($updates as $id => $changes) {
                if (in_array('updated_at', $columns, true)) {
                    $changes['updated_at'] = now();
                }
                DB::table('branches')->where('id', $id)->update($changes);
            }
        });

        $this->info(count($updates).' cabang dipulihkan.');

        return self::SUCCESS;
    }
}
