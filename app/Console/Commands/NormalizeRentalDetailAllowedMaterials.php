<?php

namespace App\Console\Commands;

use App\Services\Warehouse\RentalDetailMaterialSelection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Catatan klien #2 (dijawab 6 Des 2026): "komponen yang diijinkan" di Rental Detail adalah
 * penyempitan di dalam Material List; kosong = semua produk Material List diijinkan.
 *
 * Sampai sekarang setiap penulis pivot rental_detail_materials menyimpan semua baris dengan
 * is_selected = 1, sehingga modal pensil menampilkan seluruh Material List (568+ produk). Dengan
 * aturan baru "semua dipilih" setara "tidak ada yang dipilih"; command ini menyimpannya sebagai
 * "tidak ada yang dipilih" supaya kotak di modal pensil mulai kosong. Hasil Material Assign /
 * Job Assign / validasi tidak berubah - resolver sudah memperlakukan keduanya sama.
 *
 * Baris yang benar-benar dipersempit (sebagian dipilih) TIDAK disentuh, hanya dilaporkan.
 * Idempoten. Default dry-run; tulis ke database hanya dengan --apply.
 */
class NormalizeRentalDetailAllowedMaterials extends Command
{
    protected $signature = 'master-rentals:normalize-allowed-materials
        {--apply : Simpan perubahan ke database}
        {--limit=20 : Jumlah contoh yang ditampilkan}';

    protected $description = 'Ubah material list rental detail yang "semua dipilih" menjadi "tidak dipersempit" (komponen yang diijinkan kosong = semua)';

    public function handle(RentalDetailMaterialSelection $selection): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $scan = $selection->scan();

        $this->info('Komponen yang diijinkan (rental_detail_materials.is_selected) - mode '.($apply ? 'apply' : 'dry-run').'.');

        $toNormalize = $scan['to_normalize'];
        $rowsAffected = $toNormalize
            ? DB::table('rental_detail_materials')->whereIn('rental_detail_id', $toNormalize)->where('is_selected', true)->count()
            : 0;

        $this->line('Rental detail dengan Material List: '.(count($toNormalize) + count($scan['narrowed']) + $scan['untouched']));
        $this->line('- semua dipilih (akan dijadikan kosong = semua): '.count($toNormalize)." detail, {$rowsAffected} baris pivot");
        $this->line('- sudah kosong (tidak disentuh): '.$scan['untouched']);
        $this->line('- benar-benar dipersempit (tidak disentuh, periksa manual): '.count($scan['narrowed']));

        if ($scan['narrowed'] && $limit) {
            $labels = DB::table('rental_details as rd')
                ->leftJoin('master_rentals as mr', 'mr.id', '=', 'rd.master_rental_id')
                ->leftJoin('product_categories as pc', 'pc.id', '=', 'rd.product_category_id')
                ->whereIn('rd.id', array_column($scan['narrowed'], 'detail_id'))
                ->get(['rd.id', 'mr.rental_code', 'pc.name as category'])
                ->keyBy('id');

            $this->table(
                ['Detail ID', 'Rental', 'Kategori', 'Material List', 'Dipilih'],
                collect($scan['narrowed'])->take($limit)->map(fn ($row) => [
                    $row['detail_id'],
                    $labels[$row['detail_id']]->rental_code ?? '-',
                    $labels[$row['detail_id']]->category ?? '-',
                    $row['members'],
                    $row['selected'],
                ])->all()
            );
        }

        if (! $apply) {
            $this->warn('Dry-run: belum ada yang disimpan. Jalankan ulang dengan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        $updated = 0;
        foreach (array_chunk($toNormalize, 500) as $chunk) {
            $updated += DB::table('rental_detail_materials')
                ->whereIn('rental_detail_id', $chunk)
                ->where('is_selected', true)
                ->update(['is_selected' => false, 'updated_at' => now()]);
        }

        $this->info('Selesai: '.count($toNormalize)." rental detail, {$updated} baris pivot diubah ke tidak dipilih.");

        return self::SUCCESS;
    }
}
