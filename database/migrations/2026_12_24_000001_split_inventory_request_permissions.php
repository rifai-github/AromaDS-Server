<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 24 Des 2026 15.23: Inventory Request melibatkan bagian terpisah, jadi izinnya dipecah:
 * - kolom Request           = warehouse.inventory-requests.update (sudah ada)
 * - kolom Approved          = warehouse.inventory-requests.approve (sudah ada)
 * - assign warehouse+Issued = warehouse.inventory-requests-issue.update
 * - complete shipping       = warehouse.inventory-requests-shipping.update
 *
 * Dua izin baru diberikan ke role yang sekarang punya izin Update, karena aksi itu selama ini lewat
 * Update; admin tinggal melepas centangnya di Master Role.
 */
return new class extends Migration
{
    private const SOURCE = 'warehouse.inventory-requests.update';

    private const PERMISSIONS = [
        'warehouse.inventory-requests-issue.update' => 'Inventory Request: Assign Warehouse & isi Qty Issued',
        'warehouse.inventory-requests-shipping.update' => 'Inventory Request: Complete Shipping',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        $sourceId = DB::table('permissions')->where('name', self::SOURCE)->value('id');
        $roleIds = $sourceId
            ? DB::table('role_permissions')->where('permission_id', $sourceId)->distinct()->pluck('role_id')
            : collect();

        foreach (self::PERMISSIONS as $name => $description) {
            if (DB::table('permissions')->where('name', $name)->exists()) {
                continue; // Sudah pernah dibuat: jangan menimpa centang yang sudah diatur admin.
            }

            $values = [
                'name' => $name,
                'description' => $description,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('permissions', 'system_reserved')) {
                $values['system_reserved'] = false;
            }
            $permissionId = DB::table('permissions')->insertGetId($values);

            DB::table('role_permissions')->insert($roleIds->map(fn ($roleId) => [
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        }
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
