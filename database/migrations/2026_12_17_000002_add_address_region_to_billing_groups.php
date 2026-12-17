<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pak Hengky 17 Des 2026 15.14: wilayah alamat penagihan seperti master Building; menentukan cabang invoice. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('billing_groups') && ! Schema::hasColumn('billing_groups', 'province_id')) {
            Schema::table('billing_groups', function (Blueprint $table) {
                foreach (['province_id', 'city_id', 'district_id', 'subdistrict_id'] as $column) {
                    $table->unsignedBigInteger($column)->nullable();
                }
                $table->string('postal_code', 10)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('billing_groups') && Schema::hasColumn('billing_groups', 'province_id')) {
            Schema::table('billing_groups', fn (Blueprint $table) => $table->dropColumn(['province_id', 'city_id', 'district_id', 'subdistrict_id', 'postal_code']));
        }
    }
};
