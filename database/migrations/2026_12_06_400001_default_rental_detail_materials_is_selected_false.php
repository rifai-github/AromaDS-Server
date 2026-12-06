<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan klien #2 (6 Des 2026): is_selected kini berarti "dipilih di Komponen yang diijinkan"
 * (penyempitan). Baris Material List baru harus masuk sebagai TIDAK dipilih; default kolom 1
 * akan menyempitkan diam-diam bila ada penulis yang lupa mengisi kolom ini.
 *
 * Hanya default kolom yang diubah - data tidak disentuh. Konversi data lama ("semua dipilih"
 * -> kosong) dilakukan terpisah lewat `php artisan master-rentals:normalize-allowed-materials`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setDefault(0);
    }

    public function down(): void
    {
        $this->setDefault(1);
    }

    private function setDefault(int $value): void
    {
        if (! Schema::hasTable('rental_detail_materials') || ! Schema::hasColumn('rental_detail_materials', 'is_selected')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `rental_detail_materials` ALTER COLUMN `is_selected` SET DEFAULT {$value}");
        }
    }
};
