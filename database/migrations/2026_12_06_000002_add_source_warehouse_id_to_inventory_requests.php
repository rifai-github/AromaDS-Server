<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 6 Des 2026: Inventory Request mencatat Gudang Asal (gudang pusat / Logistik HO)
 * yang stoknya dikurangi saat Complete Issue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_requests', 'source_warehouse_id')) {
            Schema::table('inventory_requests', function (Blueprint $table) {
                $table->unsignedBigInteger('source_warehouse_id')->nullable()->after('warehouse_id');
                $table->index('source_warehouse_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inventory_requests', 'source_warehouse_id')) {
            Schema::table('inventory_requests', function (Blueprint $table) {
                $table->dropIndex(['source_warehouse_id']);
                $table->dropColumn('source_warehouse_id');
            });
        }
    }
};
