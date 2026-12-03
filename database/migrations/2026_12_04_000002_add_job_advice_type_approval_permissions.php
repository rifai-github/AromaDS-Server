<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 4 Des 2026: role approval Job Advice per tipe. Izin "Approve" Job Advices yang lama tetap
 * berarti semua tipe; izin di bawah ini membatasi approve (juga reject/cancel/unpost) ke satu tipe.
 *
 * Sengaja TIDAK diberikan ke role mana pun: admin membuat role khusus lewat System Role
 * (Marketing > Job Advice Approval - <tipe> > Approve).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'marketing.job-advice-type-install.approve' => 'Approve Job Advice type Install',
        'marketing.job-advice-type-install-free.approve' => 'Approve Job Advice type Install Free',
        'marketing.job-advice-type-remove.approve' => 'Approve Job Advice type Remove',
        'marketing.job-advice-type-extra.approve' => 'Approve Job Advice type Extra',
        'marketing.job-advice-type-change-rental.approve' => 'Approve Job Advice type Change Rental',
        'marketing.job-advice-type-complain.approve' => 'Approve Job Advice type Complain',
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
