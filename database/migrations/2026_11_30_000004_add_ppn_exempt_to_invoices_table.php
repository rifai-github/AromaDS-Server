<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 30 Nov 2026: invoice manual tanpa PPN (mis. penalti terminasi). Tanda ini dipakai setiap
 * kali invoice dihitung ulang supaya PPN tidak muncul lagi dari kode pajak customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && ! Schema::hasColumn('invoices', 'ppn_exempt')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->boolean('ppn_exempt')->default(false)->after('tax_obligation');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'ppn_exempt')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('ppn_exempt');
            });
        }
    }
};
