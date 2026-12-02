<?php

namespace App\Console\Commands;

use App\Models\MasterRental;
use Illuminate\Console\Command;

/**
 * Tim 2 Des 2026: Rental Type di Master Rental harus mengikuti komponennya.
 *   - semua komponen is_unit Yes  -> Unit Only
 *   - semua komponen is_unit No   -> Refill Only
 *   - campuran                    -> Unit + Refill (default)
 *
 * Data seed menulis Unit + Refill untuk semua rental, jadi rental yang komponennya murni unit
 * (mis. Dispenser Hand Sanitizer) atau murni refill (mis. SPOO1000 PURE Shampoo) ikut tercatat
 * Unit + Refill. Perintah ini memperbarui kolom rental_type saja (tanpa reset data).
 *
 * Default hanya mengubah rental yang masih Unit + Refill. Rental yang sudah diset manual ke
 * Unit Only / Refill Only tapi komposisinya berbeda hanya dilaporkan, kecuali memakai --all.
 */
class SyncMasterRentalTypeFromComponents extends Command
{
    protected $signature = 'master-rentals:sync-rental-type
        {--rental= : Hanya satu rental_code}
        {--all : Ubah juga rental yang sudah diset Unit Only / Refill Only manual}
        {--apply : Tulis perubahan (default dry-run)}';

    protected $description = 'Samakan Rental Type Master Rental dengan komponennya (is_unit) - dry-run default';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $all = (bool) $this->option('all');

        $query = MasterRental::query()->orderBy('rental_code');
        if ($code = $this->option('rental')) {
            $query->where('rental_code', $code);
        }

        $changed = [];
        $skipped = [];

        foreach ($query->get() as $rental) {
            $derived = $rental->componentRentalType();

            if ($derived === null || $derived === $rental->rental_type) {
                continue;
            }

            $row = [
                $rental->id,
                $rental->rental_code,
                mb_strimwidth((string) $rental->rental_name, 0, 45, '...'),
                $rental->rental_type_text,
                (new MasterRental(['rental_type' => $derived]))->rental_type_text,
                $rental->contractRentals()->count(),
            ];

            if ($rental->rental_type !== 'unit_refill' && ! $all) {
                $skipped[] = $row;

                continue;
            }

            if ($apply) {
                $rental->rental_type = $derived;
                $rental->save();
            }

            $changed[] = $row;
        }

        $headers = ['ID', 'Kode', 'Nama', 'Sekarang', 'Seharusnya', 'Baris kontrak'];

        $this->info(($apply ? 'Diubah' : 'Akan diubah (dry-run)').': '.count($changed).' rental');
        if ($changed) {
            $this->table($headers, $changed);
        }

        if ($skipped) {
            $this->warn('Tidak diubah (sudah diset manual, pakai --all bila memang mau diubah): '.count($skipped));
            $this->table($headers, $skipped);
        }

        if (! $apply && $changed) {
            $this->line('Jalankan ulang dengan --apply untuk menyimpan.');
        }

        return self::SUCCESS;
    }
}
