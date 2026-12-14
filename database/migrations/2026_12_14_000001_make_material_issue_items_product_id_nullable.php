<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Pak Hengky 14 Des 2026: slot aroma tanpa aroma SQ & tanpa default rental tetap tampil di
// Material Assign dengan material kosong; wajib dipilih sebelum Submit Issue.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('material_issue_items')) {
            Schema::table('material_issue_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Baris aroma kosong harus dipilih / dihapus dulu sebelum rollback.
        if (Schema::hasTable('material_issue_items')) {
            Schema::table('material_issue_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable(false)->change();
            });
        }
    }
};
