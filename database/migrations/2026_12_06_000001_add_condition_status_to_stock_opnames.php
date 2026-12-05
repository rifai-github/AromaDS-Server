<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 6 Des 2026: stock opname per kondisi barang (Baru / Bekas / Rusak), user opname 3x.
 * NULL = opname lama (semua kondisi). Item adjustment membawa kondisi SN baru yang dibuat
 * dari opname supaya unit temuan di opname Bekas tidak tercatat sebagai Baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_opnames') && ! Schema::hasColumn('stock_opnames', 'condition_status')) {
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->string('condition_status', 32)->nullable()->after('warehouse_id');
            });
        }

        if (Schema::hasTable('stock_adjustment_items') && ! Schema::hasColumn('stock_adjustment_items', 'serial_condition_status')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                $table->string('serial_condition_status', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_opnames', 'condition_status')) {
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->dropColumn('condition_status');
            });
        }

        if (Schema::hasColumn('stock_adjustment_items', 'serial_condition_status')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                $table->dropColumn('serial_condition_status');
            });
        }
    }
};
