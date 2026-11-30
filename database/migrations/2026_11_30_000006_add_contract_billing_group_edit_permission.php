<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 30 Nov 2026: yang bisa mengedit Billing Group di kontrak harus punya role sendiri.
 * Permission marketing.contract-billing-groups.update (tampil di Master Role sebagai baris
 * "Contract Billing Groups" kolom Update) dan role tambahan "Edit Billing Group" yang memegangnya,
 * sama polanya dengan role "PIC Info". Tidak ada user yang otomatis diberi role ini; Admin dan
 * Management tetap bisa.
 */
return new class extends Migration
{
    private const ROLE = 'Edit Billing Group';

    private const PERMISSION = 'marketing.contract-billing-groups.update';

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');
        if (! $permissionId) {
            $values = [
                'name' => self::PERMISSION,
                'description' => 'Edit Billing Group di kontrak',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('permissions', 'system_reserved')) {
                $values['system_reserved'] = false;
            }
            $permissionId = DB::table('permissions')->insertGetId($values);
        }

        $role = DB::table('roles')->where('name', self::ROLE)->first();
        if ($role) {
            DB::table('roles')->where('id', $role->id)->update(['deleted_at' => null, 'is_active' => true, 'updated_at' => $now]);
            $roleId = $role->id;
        } else {
            $values = [
                'name' => self::ROLE,
                'description' => 'Role tambahan: boleh mengedit Billing Group di kontrak',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('roles', 'system_reserved')) {
                $values['system_reserved'] = false;
            }
            $roleId = DB::table('roles')->insertGetId($values);
        }

        if (! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
            DB::table('role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');
        $roleId = DB::table('roles')->where('name', self::ROLE)->value('id');

        if (Schema::hasTable('role_permissions') && $permissionId) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
        }
        if (Schema::hasTable('user_roles') && $roleId) {
            DB::table('user_roles')->where('role_id', $roleId)->delete();
        }
        if ($roleId) {
            DB::table('roles')->where('id', $roleId)->delete();
        }
        if ($permissionId) {
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
