<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DR 30 Nov 2026 (ADS-SMGY0009): City customer selalu kosong. Model, form tambah/edit, filter list,
 * dan import Catalyst sudah memakai customers.city_id, tetapi kolomnya tidak pernah ada di tabel
 * (bootstrap hanya punya teks `city`), sehingga kota yang dipilih diam-diam dibuang.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'city_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->unsignedBigInteger('city_id')->nullable()->after('province_id');
                $table->index('city_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'city_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropIndex(['city_id']);
                $table->dropColumn('city_id');
            });
        }
    }
};
