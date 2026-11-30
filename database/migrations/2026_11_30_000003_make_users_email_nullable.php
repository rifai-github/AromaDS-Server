<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 30 Nov 2026: email user boleh kosong (login memakai username). Dulu kolomnya NOT NULL
 * + unik sehingga import mengisi placeholder emp<nik>@pinkads.internal. Unique index tetap; MySQL
 * mengizinkan banyak NULL pada unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Tidak dikembalikan ke NOT NULL: baris ber-email kosong akan membuat migrasi gagal.
    }
};
