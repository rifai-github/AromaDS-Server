<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Habitat 8 Des 2026: Report Porto dari DB Catalyst. Satu bulan ~13 menit, jadi setiap
 * permintaan dicatat di porto_runs dan dikerjakan di belakang (porto:generate); hasilnya file
 * Excel yang diunduh dari halaman Report Porto. Izin: reports.porto (Admin/Management lolos).
 */
return new class extends Migration
{
    private const PERMISSION = 'reports.porto';

    public function up(): void
    {
        if (! Schema::hasTable('porto_runs')) {
            Schema::create('porto_runs', function (Blueprint $table) {
                $table->id();
                $table->string('period_type', 20);
                $table->date('date_from');
                $table->date('date_to');
                $table->string('status', 20)->default('queued');
                $table->string('file_name')->nullable();
                $table->unsignedInteger('row_count')->nullable();
                $table->text('error')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }
        $values = ['description' => 'Report: Porto', 'is_active' => true, 'updated_at' => now()];
        if (Schema::hasColumn('permissions', 'system_reserved')) {
            $values['system_reserved'] = false;
        }
        if (DB::table('permissions')->where('name', self::PERMISSION)->exists()) {
            DB::table('permissions')->where('name', self::PERMISSION)->update($values);
        } else {
            DB::table('permissions')->insert(array_merge($values, ['name' => self::PERMISSION, 'created_at' => now()]));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('porto_runs');

        if (! Schema::hasTable('permissions')) {
            return;
        }
        $id = DB::table('permissions')->where('name', self::PERMISSION)->value('id');
        if ($id && Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
        }
        DB::table('permissions')->where('name', self::PERMISSION)->delete();
    }
};
