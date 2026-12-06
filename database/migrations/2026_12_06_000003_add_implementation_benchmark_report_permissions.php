<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WA Pak Hengky 6 Des 2026: 4 laporan benchmark harian implementasi di menu Report. Admin/
 * Management lolos otomatis (CheckPermission); role lain diberi lewat System Role.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'reports.benchmark-approval-marketing' => 'Report: Benchmark 1 - SQ/CA/JA Approved',
        'reports.benchmark-jadwal-teknisi' => 'Report: Benchmark 2 - Jadwal Teknisi',
        'reports.benchmark-ba-teknisi' => 'Report: Benchmark 3 - Job BA per Teknisi',
        'reports.benchmark-approval-invoice' => 'Report: Benchmark 4 - Invoice Approved',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        foreach (self::PERMISSIONS as $name => $description) {
            $values = ['description' => $description, 'is_active' => true, 'updated_at' => now()];
            if (Schema::hasColumn('permissions', 'system_reserved')) {
                $values['system_reserved'] = false;
            }

            if (DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->where('name', $name)->update($values);

                continue;
            }

            DB::table('permissions')->insert(array_merge($values, ['name' => $name, 'created_at' => now()]));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        foreach (array_keys(self::PERMISSIONS) as $name) {
            $id = DB::table('permissions')->where('name', $name)->value('id');
            if ($id && Schema::hasTable('role_permissions')) {
                DB::table('role_permissions')->where('permission_id', $id)->delete();
            }
            DB::table('permissions')->where('name', $name)->delete();
        }
    }
};
