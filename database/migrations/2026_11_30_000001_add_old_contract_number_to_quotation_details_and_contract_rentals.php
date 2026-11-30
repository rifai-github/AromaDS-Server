<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 30 Nov 2026 (poin 4 & 5 Tracking old contract): nomor kontrak lama ditampilkan per baris
 * rental di detail SQ renewal dan tab Room & Rental kontrak, walau kontrak lamanya tidak ada
 * di KGI (kontrak yang sudah berakhir tidak ikut diimport). Disimpan sebagai teks dari
 * Catalyst MKTQuotationRental.OldContractNo / MKTContractDt.OldContractNo.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['quotation_details', 'contract_rentals'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'old_contract_number')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('old_contract_number')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['quotation_details', 'contract_rentals'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'old_contract_number')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('old_contract_number');
                });
            }
        }
    }
};
