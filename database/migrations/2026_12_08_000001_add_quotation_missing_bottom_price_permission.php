<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pak Hengky 8 Des 2026: role khusus untuk melewati penjagaan "bottom price belum diatur" saat
 * approve SQ (lihat QuotationApprovalAuthorizer::MISSING_BOTTOM_PRICE_PERMISSION).
 *
 * Sengaja TIDAK diberikan ke role mana pun: admin mencentangnya lewat System Role
 * (Marketing > Quotation Approval - Bottom Price Belum Diatur > Approve).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'marketing.quotation-missing-bottom-price.approve' => 'Approve Quotation walau bottom price rental belum diatur',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        foreach (self::PERMISSIONS as $name => $description) {
            $values = [
                'description' => $description,
                'is_active' => true,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('permissions', 'system_reserved')) {
                $values['system_reserved'] = false;
            }

            if (DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->where('name', $name)->update($values);

                continue;
            }

            DB::table('permissions')->insert(array_merge($values, [
                'name' => $name,
                'created_at' => $now,
            ]));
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
