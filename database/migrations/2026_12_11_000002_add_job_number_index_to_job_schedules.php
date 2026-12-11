<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hengky 11 Des 2026: Job Schedule filter Material Assign 504. Status per ruangan mencari semua
 * job se-nomor (job_number) dan kolom ini belum ber-index (52 rb baris, 64 ms per query).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('job_schedules', 'job_schedules_job_number_index')) {
            Schema::table('job_schedules', function (Blueprint $table) {
                $table->index('job_number');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('job_schedules', 'job_schedules_job_number_index')) {
            Schema::table('job_schedules', function (Blueprint $table) {
                $table->dropIndex(['job_number']);
            });
        }
    }
};
