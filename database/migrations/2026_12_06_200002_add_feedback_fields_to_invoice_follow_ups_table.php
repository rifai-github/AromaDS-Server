<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan #30/#31: form "Invoice Follow Up" (tab Activities detail invoice dan menu Invoice -
 * Follow Up) berisi Tanggal Follow Up, Diterima Oleh, Feedback (Master Option "Invoice Follow Up
 * Feedback"), Aktivitas (notes) dan Target Date. Form baru tidak memakai Tipe/Status lama, jadi
 * follow_up_type dibuat nullable (status tetap default 'pending').
 */
return new class extends Migration
{
    private const MASTER_OPTION = 'Invoice Follow Up Feedback';

    private const FEEDBACKS = ['Telpon kembali', 'Siap diambil', 'Kurang kelengkapan'];

    public function up(): void
    {
        if (Schema::hasTable('invoice_follow_ups')) {
            Schema::table('invoice_follow_ups', function (Blueprint $table) {
                if (! Schema::hasColumn('invoice_follow_ups', 'received_by')) {
                    $table->string('received_by')->nullable();
                }
                if (! Schema::hasColumn('invoice_follow_ups', 'feedback_option_id')) {
                    $table->unsignedBigInteger('feedback_option_id')->nullable();
                    $table->index('feedback_option_id');
                }
                if (! Schema::hasColumn('invoice_follow_ups', 'target_date')) {
                    $table->date('target_date')->nullable();
                }
            });

            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE invoice_follow_ups MODIFY follow_up_type ENUM('email','phone','visit','letter') NULL DEFAULT NULL");
                DB::statement("ALTER TABLE invoice_follow_ups MODIFY status ENUM('pending','completed','cancelled') NULL DEFAULT 'pending'");
            }
        }

        $this->seedFeedbackOptions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('invoice_follow_ups')) {
            return;
        }

        if (Schema::hasColumn('invoice_follow_ups', 'feedback_option_id')) {
            Schema::table('invoice_follow_ups', function (Blueprint $table) {
                $table->dropIndex(['feedback_option_id']);
            });
        }

        foreach (['received_by', 'feedback_option_id', 'target_date'] as $column) {
            if (Schema::hasColumn('invoice_follow_ups', $column)) {
                Schema::table('invoice_follow_ups', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        // follow_up_type tetap nullable: baris dari form baru tidak punya tipe. Master Option
        // dibiarkan karena isinya mungkin sudah diubah user.
    }

    private function seedFeedbackOptions(): void
    {
        if (! Schema::hasTable('master_options') || ! Schema::hasTable('option_details')) {
            return;
        }

        $masterOptionId = DB::table('master_options')
            ->where('name', self::MASTER_OPTION)
            ->whereNull('deleted_at')
            ->value('id');

        if (! $masterOptionId) {
            $values = [
                'name' => self::MASTER_OPTION,
                'description' => 'Pilihan feedback customer pada Invoice Follow Up',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('master_options', 'system_reserved')) {
                $values['system_reserved'] = false;
            }
            $masterOptionId = DB::table('master_options')->insertGetId($values);
        }

        foreach (self::FEEDBACKS as $feedback) {
            $exists = DB::table('option_details')
                ->where('master_option_id', $masterOptionId)
                ->where('option_name', $feedback)
                ->whereNull('deleted_at')
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('option_details')->insert([
                'master_option_id' => $masterOptionId,
                'option_name' => $feedback,
                'label' => $feedback,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
