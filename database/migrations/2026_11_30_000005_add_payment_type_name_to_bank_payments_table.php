<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 30 Nov 2026: Bank Payment hasil import Catalyst hanya membawa nama rekening ("PT PINK
 * SERVICES INDONESIA"), jadi beberapa rekening BCA/Permata tidak bisa dibedakan di dropdown.
 * Nama tipe pembayaran Catalyst (MsPayType.PayName, mis. "BCA VA 3727777116") disimpan di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bank_payments') && ! Schema::hasColumn('bank_payments', 'payment_type_name')) {
            Schema::table('bank_payments', function (Blueprint $table) {
                $table->string('payment_type_name')->nullable()->after('account_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_payments') && Schema::hasColumn('bank_payments', 'payment_type_name')) {
            Schema::table('bank_payments', function (Blueprint $table) {
                $table->dropColumn('payment_type_name');
            });
        }
    }
};
