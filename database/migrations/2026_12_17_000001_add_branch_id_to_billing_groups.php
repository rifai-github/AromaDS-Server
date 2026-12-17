<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DR 17 Des 2026 14.31: cabang penagihan per Billing Group (Catalyst MsBillingGroup.Branch). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('billing_groups') && ! Schema::hasColumn('billing_groups', 'branch_id')) {
            Schema::table('billing_groups', fn (Blueprint $table) => $table->unsignedBigInteger('branch_id')->nullable()->after('contract_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('billing_groups') && Schema::hasColumn('billing_groups', 'branch_id')) {
            Schema::table('billing_groups', fn (Blueprint $table) => $table->dropColumn('branch_id'));
        }
    }
};
