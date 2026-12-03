<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 4 Des 2026: Pipeline punya isian Kompetitor (dropdown dari Master Option "Kompetitor",
 * isinya diisi Pak Hengky) dan Remark Kompetitor (teks bebas dari sales).
 */
return new class extends Migration
{
    private const MASTER_OPTION = 'Kompetitor';

    public function up(): void
    {
        if (Schema::hasTable('marketing_pipelines')) {
            Schema::table('marketing_pipelines', function (Blueprint $table) {
                if (! Schema::hasColumn('marketing_pipelines', 'competitor_option_id')) {
                    $table->unsignedBigInteger('competitor_option_id')->nullable();
                    $table->index('competitor_option_id');
                }
                if (! Schema::hasColumn('marketing_pipelines', 'competitor_remark')) {
                    $table->text('competitor_remark')->nullable();
                }
            });
        }

        if (Schema::hasTable('master_options')
            && ! DB::table('master_options')->where('name', self::MASTER_OPTION)->whereNull('deleted_at')->exists()) {
            $values = [
                'name' => self::MASTER_OPTION,
                'description' => 'Daftar kompetitor untuk Pipeline',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('master_options', 'system_reserved')) {
                $values['system_reserved'] = false;
            }
            DB::table('master_options')->insert($values);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('marketing_pipelines')) {
            Schema::table('marketing_pipelines', function (Blueprint $table) {
                if (Schema::hasColumn('marketing_pipelines', 'competitor_option_id')) {
                    $table->dropIndex(['competitor_option_id']);
                    $table->dropColumn('competitor_option_id');
                }
                if (Schema::hasColumn('marketing_pipelines', 'competitor_remark')) {
                    $table->dropColumn('competitor_remark');
                }
            });
        }

        // Master Option "Kompetitor" dibiarkan: isinya mungkin sudah diisi user.
    }
};
