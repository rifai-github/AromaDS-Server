<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Mas Topan 15 Des 2026: gudang pusat tidak memakai cabang (stoknya unlimited, stok asli di Accurate).
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Gudang pusat tanpa cabang harus diberi cabang dulu sebelum rollback.
        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            });
        }
    }
};
