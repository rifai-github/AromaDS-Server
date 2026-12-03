<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 4 Des 2026 (PDF "Penyesuaian JA Change Rental"): satu rental lama bisa diganti beberapa
 * rental baru, masing-masing dengan harga yang diketik manual. Total harga baru wajib sama
 * dengan harga rental lama di kontrak.
 *
 * - unit_price: harga satuan rental baru (null = baris JA lama, harga ikut aturan lama).
 * - change_parent_id: baris rental baru tambahan menunjuk baris JA utama (yang membawa
 *   contract_rental_id rental lama).
 * - change_snapshot: salinan rental lama di kontrak saat perubahan disimpan, untuk riwayat
 *   (baris kontraknya sendiri ikut berubah setelah job selesai).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_advice_rooms', function (Blueprint $table) {
            if (! Schema::hasColumn('job_advice_rooms', 'unit_price')) {
                $table->decimal('unit_price', 15, 2)->nullable()->after('qty_free');
            }
            if (! Schema::hasColumn('job_advice_rooms', 'change_parent_id')) {
                $table->unsignedBigInteger('change_parent_id')->nullable()->after('contract_rental_id');
                $table->index('change_parent_id');
            }
            if (! Schema::hasColumn('job_advice_rooms', 'change_snapshot')) {
                $table->json('change_snapshot')->nullable()->after('unit_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('job_advice_rooms', function (Blueprint $table) {
            if (Schema::hasColumn('job_advice_rooms', 'change_snapshot')) {
                $table->dropColumn('change_snapshot');
            }
            if (Schema::hasColumn('job_advice_rooms', 'change_parent_id')) {
                $table->dropIndex(['change_parent_id']);
                $table->dropColumn('change_parent_id');
            }
            if (Schema::hasColumn('job_advice_rooms', 'unit_price')) {
                $table->dropColumn('unit_price');
            }
        });
    }
};
