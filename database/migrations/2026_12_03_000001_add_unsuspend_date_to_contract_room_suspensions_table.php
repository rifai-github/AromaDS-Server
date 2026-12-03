<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky & Pak Roy 3 Des 2026: suspend room berlaku sebagai PERIODE. Suspend 15 Des 2026 ->
 * job room itu >= 15 Des terkunci; unsuspend 25 Mar 2027 -> job >= 25 Mar jalan lagi, sedangkan
 * job 15 Des s.d. 24 Mar tetap suspend. Dulu unsuspend tanpa tanggal dan membuka semua job.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contract_room_suspensions') || Schema::hasColumn('contract_room_suspensions', 'unsuspend_date')) {
            return;
        }

        Schema::table('contract_room_suspensions', function (Blueprint $table) {
            $table->date('unsuspend_date')->nullable()->after('suspend_date')
                ->comment('Tanggal unsuspend: job mulai tanggal ini jalan lagi; NULL = belum di-unsuspend');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('contract_room_suspensions') && Schema::hasColumn('contract_room_suspensions', 'unsuspend_date')) {
            Schema::table('contract_room_suspensions', function (Blueprint $table) {
                $table->dropColumn('unsuspend_date');
            });
        }
    }
};
