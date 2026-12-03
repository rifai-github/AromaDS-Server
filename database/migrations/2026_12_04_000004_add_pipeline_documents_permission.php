<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 4 Des 2026: role khusus Pipeline. Default link SQ / Survey / Kontrak / JA di detail
 * Pipeline hanya bisa dibuka marketing pemegang dokumen itu; role dengan izin ini boleh membuka
 * semuanya.
 *
 * Sengaja TIDAK otomatis diberikan ke role mana pun (Admin/Management selalu boleh): admin
 * memilih role lewat System Role (Marketing > Pipeline Documents > View).
 */
return new class extends Migration
{
    private const NAME = 'marketing.pipeline-documents.view';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $values = [
            'description' => 'Pipeline: buka semua SQ, Survey, Kontrak & JA dari Pipeline (bukan hanya milik sendiri)',
            'is_active' => true,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('permissions', 'system_reserved')) {
            $values['system_reserved'] = false;
        }

        if (DB::table('permissions')->where('name', self::NAME)->exists()) {
            DB::table('permissions')->where('name', self::NAME)->update($values);

            return;
        }

        DB::table('permissions')->insert(array_merge($values, [
            'name' => self::NAME,
            'created_at' => $now,
        ]));
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', self::NAME)->value('id');
        if (! $permissionId) {
            return;
        }

        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
        }

        DB::table('permissions')->where('id', $permissionId)->delete();
    }
};
