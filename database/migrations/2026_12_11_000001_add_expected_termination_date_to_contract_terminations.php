<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('contract_terminations', 'expected_termination_date')) {
            Schema::table('contract_terminations', function (Blueprint $table) {
                $table->date('expected_termination_date')->nullable()->after('reason');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('contract_terminations', 'expected_termination_date')) {
            Schema::table('contract_terminations', function (Blueprint $table) {
                $table->dropColumn('expected_termination_date');
            });
        }
    }
};
