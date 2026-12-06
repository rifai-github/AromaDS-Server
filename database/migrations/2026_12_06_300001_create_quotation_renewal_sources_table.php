<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Klien 6 Des 2026 (#25): SQ Renewal boleh memilih LEBIH DARI SATU kontrak lama (gabung).
 *
 * quotations.existing_contract_id tetap ada sebagai kontrak sumber UTAMA (kompatibel dengan
 * semua pembaca lama); tabel ini memuat SEMUA kontrak sumber, termasuk yang utama
 * (sort_order 0). Baris SQ renewal lama di-backfill dari existing_contract_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quotation_renewal_sources')) {
            Schema::create('quotation_renewal_sources', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('quotation_id');
                $table->unsignedBigInteger('contract_id');
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['quotation_id', 'contract_id'], 'quotation_renewal_sources_unique');
                $table->index('contract_id');
            });
        }

        if (Schema::hasColumn('quotations', 'existing_contract_id')) {
            $now = now();

            DB::table('quotations')
                ->whereNotNull('existing_contract_id')
                ->where('quotation_type', 'renewal')
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('quotation_renewal_sources')
                        ->whereColumn('quotation_renewal_sources.quotation_id', 'quotations.id');
                })
                ->orderBy('id')
                ->select(['id', 'existing_contract_id'])
                ->chunk(500, function ($rows) use ($now) {
                    DB::table('quotation_renewal_sources')->insert($rows->map(fn ($row) => [
                        'quotation_id' => $row->id,
                        'contract_id' => $row->existing_contract_id,
                        'sort_order' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_renewal_sources');
    }
};
