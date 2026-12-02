<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 2 Des 2026: retur unit ber-SN cabang -> pusat lewat Inventory Transfer mengambil SN
 * secara acak. SN yang dipilih/scan user saat membuat transfer disimpan per item di sini,
 * lalu SN itulah yang dikirim ke Inventory Receiving gudang tujuan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_transfer_items') && ! Schema::hasColumn('inventory_transfer_items', 'serial_numbers')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->json('serial_numbers')->nullable()->after('quantity');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_transfer_items') && Schema::hasColumn('inventory_transfer_items', 'serial_numbers')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->dropColumn('serial_numbers');
            });
        }
    }
};
