<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fitur DP kontrak (Pak Hengky 24 Des 2026).
 *  - invoices.dp_type: 'dp' = invoice DP per periode TOP, 'ci' = invoice service bulanan pemotong DP.
 *  - invoice_dp_allocations: berapa tiap invoice CI memotong tiap DP.
 *  - contract_dp_openings: saldo awal DP yang ditagih di Catalyst. Sengaja bukan baris invoices supaya
 *    tidak ikut terkirim ke customer, diexport pajak, masuk piutang, atau dikirim ke Accurate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'dp_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('dp_type', 5)->nullable()->index();
                $table->decimal('dp_applied', 18, 2)->default(0);
            });
        }

        if (! Schema::hasTable('contract_dp_openings')) {
            Schema::create('contract_dp_openings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contract_id')->index();
                $table->string('dp_number', 50)->unique();
                $table->unsignedInteger('period_number');
                $table->date('dp_date')->nullable();
                $table->decimal('base_total', 18, 2);
                $table->decimal('base_used', 18, 2)->default(0);
                $table->decimal('grand_total', 18, 2)->default(0);
                $table->decimal('paid_total', 18, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('invoice_dp_allocations')) {
            Schema::create('invoice_dp_allocations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ci_invoice_id')->index();
                $table->unsignedBigInteger('dp_invoice_id')->nullable()->index();
                $table->unsignedBigInteger('dp_opening_id')->nullable()->index();
                $table->decimal('base_amount', 18, 2);
                $table->decimal('amount', 18, 2);
                $table->timestamps();
            });
        }

        // Invoice per periode milik kontrak Before Service yang sudah ada = invoice DP.
        $contracts = DB::table('contracts as c')
            ->join('quotations as q', 'q.id', '=', 'c.quotation_id')
            ->whereRaw("LOWER(COALESCE(q.payment_method, q.billing_methods, '')) LIKE '%before%'")
            ->pluck('c.id');
        foreach ($contracts->chunk(500) as $ids) {
            DB::table('invoices')
                ->whereIn('contract_id', $ids)
                ->whereNull('dp_type')
                ->where('period_invoice', 'like', 'Period %')
                ->update(['dp_type' => 'dp']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_dp_allocations');
        Schema::dropIfExists('contract_dp_openings');
        if (Schema::hasColumn('invoices', 'dp_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex(['dp_type']);
            });
            Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['dp_type', 'dp_applied']));
        }
    }
};
