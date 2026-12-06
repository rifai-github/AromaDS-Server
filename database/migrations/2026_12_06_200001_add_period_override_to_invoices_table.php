<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan #9 (jawaban klien: "Hanya tanggal itu saja dan hanya invoice itu aja"): Invoice Range di
 * detail invoice berlaku untuk invoice itu saja, tidak lagi menulis contracts.invoice_date_preference.
 *
 * - invoice_range_mode: aturan yang dipilih (first_service / contract_date / monthly / manual);
 *   NULL = belum pernah dipilih (periode tampil sesuai periode kontrak).
 * - period_start_override / period_end_override: periode yang tampil di detail & printout bila
 *   mode = monthly (1 s.d. akhir bulan Invoice Date) atau manual (diisi user). Hanya tampilan,
 *   nilai sewa yang ditagih tidak dihitung ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'invoice_range_mode')) {
                $table->string('invoice_range_mode', 30)->nullable();
            }
            if (! Schema::hasColumn('invoices', 'period_start_override')) {
                $table->date('period_start_override')->nullable();
            }
            if (! Schema::hasColumn('invoices', 'period_end_override')) {
                $table->date('period_end_override')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }

        foreach (['invoice_range_mode', 'period_start_override', 'period_end_override'] as $column) {
            if (Schema::hasColumn('invoices', $column)) {
                Schema::table('invoices', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
