<?php

namespace Tests\Feature;

use App\Models\JobAssignMaterialIssue;
use App\Services\Operational\QuotationAromaGapService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 7 Des 2026, MDN-CSR/26-12/0006 (THE PALACE - Suzuya Merdeka Mall Siantar): dropdown aroma
 * Material Assign terkunci ke Luxo padahal aroma SQ ruangan itu kosong.
 *
 * SQ Catalyst ADS-SQ/26-01/0251 memuat 264 ruangan dari banyak gedung, puluhan bernama
 * "Store 1"/"Store 2". QuotationAromaGapService mencocokkan ruangan hanya lewat nama se-SQ:
 *  - aroma "Store 1" gedung lain membuat "Store 1" gedung ini dianggap sudah beraroma, sehingga
 *    aturan "SQ aroma kosong" tidak berlaku dan dropdown dikunci ke brand line produk default
 *    BOM (urutan pertama Material List = Warm Sands, Luxo);
 *  - fillFromMaterialIssue gedung lain (MDN-CSR/26-12/0005, Medan Fair) menulis Jasmine Tuberose
 *    Artisan ke "Store 1"/"Store 2" semua gedung (prod: 248 dari 264 pengisian lintas gedung).
 */
class QuotationAromaGapBuildingScopeTest extends TestCase
{
    private const TABLES = [
        'job_advices', 'job_schedules', 'job_schedule_rooms', 'job_assign_schedules',
        'job_assign_material_issues', 'material_issues', 'material_issue_items', 'master_products',
        'product_categories', 'product_types', 'quotations', 'quotation_rooms', 'master_rooms', 'contracts',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->string('room_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotation_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->unsignedBigInteger('aroma_product_id')->nullable();
            $t->string('aroma_variant')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->unsignedBigInteger('building_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_schedule_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_material_issues', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_assign_schedule_id')->nullable();
            $t->unsignedBigInteger('material_issue_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issues', function (Blueprint $t) {
            $t->id();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issue_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('material_issue_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('room_name')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['product_categories', 'product_types'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->boolean('is_unit')->default(false);
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('variant_name')->nullable();
            $t->string('brand_line')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('product_categories')->insert(['id' => 8, 'name' => 'Fragrance']);
        DB::table('master_products')->insert([
            ['id' => 234, 'name' => 'Fragrance Jasmine Tuberose 100 ml', 'variant_name' => 'Jasmine Tuberose', 'brand_line' => 'Artisan', 'product_category_id' => 8],
            ['id' => 512, 'name' => 'Fragrance Warm Sands 100 ml', 'variant_name' => 'Warm Sands', 'brand_line' => 'Luxo', 'product_category_id' => 8],
        ]);

        // Satu SQ, dua gedung, nama ruangan kembar.
        DB::table('quotations')->insert(['id' => 17110]);
        DB::table('contracts')->insert(['id' => 10406, 'quotation_id' => 17110]);
        DB::table('master_rooms')->insert([
            ['id' => 36572, 'building_id' => 18858, 'room_name' => 'Store 1'], // Suzuya Siantar
            ['id' => 36000, 'building_id' => 17429, 'room_name' => 'Store 1'], // Medan Fair
        ]);
        DB::table('quotation_rooms')->insert([
            ['id' => 68593, 'quotation_id' => 17110, 'room_id' => 36572, 'room_name' => 'Store 1', 'aroma_product_id' => null, 'aroma_variant' => null],
            ['id' => 68571, 'quotation_id' => 17110, 'room_id' => 36000, 'room_name' => 'Store 1', 'aroma_product_id' => null, 'aroma_variant' => null],
        ]);
        DB::table('job_advices')->insert(['id' => 12678, 'contract_id' => 10406, 'quotation_id' => 17110]);

        // Job Siantar (MI 73, default BOM Warm Sands Luxo) dan job Medan Fair (MI 72).
        $this->makeJob(5750, 18858, 36572, 119, 96, 73, 230, 512);
        $this->makeJob(5749, 17429, 36000, 118, 95, 72, 220, 234);
    }

    private function makeJob(int $scheduleId, int $buildingId, int $roomId, int $jasId, int $jamiId, int $issueId, int $itemId, int $productId): void
    {
        DB::table('job_schedules')->insert(['id' => $scheduleId, 'job_advice_id' => 12678, 'building_id' => $buildingId, 'status' => 'assign_material']);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $scheduleId, 'room_id' => $roomId, 'room_name' => 'Store 1']);
        DB::table('job_assign_schedules')->insert(['id' => $jasId, 'job_schedule_id' => $scheduleId]);
        DB::table('material_issues')->insert(['id' => $issueId, 'status' => 'pending']);
        DB::table('job_assign_material_issues')->insert(['id' => $jamiId, 'job_assign_schedule_id' => $jasId, 'material_issue_id' => $issueId]);
        DB::table('material_issue_items')->insert([
            'id' => $itemId, 'material_issue_id' => $issueId, 'product_id' => $productId, 'room_name' => 'Store 1',
            'notes' => 'Room: Store 1, Rental: ADS W600 1Bln 1x 250ml, RentalDetailID: 1031',
        ]);
    }

    private function service(): QuotationAromaGapService
    {
        return new QuotationAromaGapService;
    }

    private function jami(int $id): JobAssignMaterialIssue
    {
        return JobAssignMaterialIssue::with('materialIssue.items.product')->findOrFail($id);
    }

    public function test_same_named_room_in_another_building_does_not_mark_this_room_as_having_an_aroma(): void
    {
        DB::table('quotation_rooms')->where('id', 68571)->update(['aroma_product_id' => 234, 'aroma_variant' => 'Jasmine Tuberose Artisan']);

        $this->assertSame([230 => true], $this->service()->emptyAromaItemIds([$this->jami(96)]),
            'Store 1 Siantar kosong -> dropdown dilepas, walau Store 1 Medan Fair sudah beraroma');
        $this->assertSame([], $this->service()->emptyAromaItemIds([$this->jami(95)]),
            'Store 1 Medan Fair sendiri beraroma -> aturan brand line tetap');
        $this->assertTrue($this->service()->itemHasEmptyQuotationAroma(\App\Models\MaterialIssueItem::find(230)));
    }

    public function test_own_room_aroma_still_applies_the_brand_line_rule(): void
    {
        DB::table('quotation_rooms')->where('id', 68593)->update(['aroma_product_id' => 234, 'aroma_variant' => 'Jasmine Tuberose Artisan']);

        $this->assertSame([], $this->service()->emptyAromaItemIds([$this->jami(96)]));
    }

    public function test_fill_from_material_issue_only_writes_the_rooms_of_its_own_building(): void
    {
        $filled = $this->service()->fillFromMaterialIssue($this->jami(95));

        $this->assertSame(1, $filled);
        $this->assertSame(234, (int) DB::table('quotation_rooms')->where('id', 68571)->value('aroma_product_id'));
        $this->assertNull(DB::table('quotation_rooms')->where('id', 68593)->value('aroma_product_id'),
            'Store 1 Siantar tidak boleh ikut terisi aroma Medan Fair');
    }

    /** Pak Hengky 7 Des 2026: aroma per kontrak-gedung-lantai-jenis ruang-nama ruang. "Lift P2" UPPER GROUND vs LANTAI 1. */
    private function twinFloorRoomsInSiantar(): void
    {
        DB::table('master_rooms')->insert(['id' => 36573, 'building_id' => 18858, 'room_name' => 'Store 1']); // lantai lain
        DB::table('quotation_rooms')->insert(['id' => 68594, 'quotation_id' => 17110, 'room_id' => 36573, 'room_name' => 'Store 1']);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => 5750, 'room_id' => 36573, 'room_name' => 'Store 1']);
    }

    public function test_room_ref_in_notes_matches_only_that_floor(): void
    {
        $this->twinFloorRoomsInSiantar();
        DB::table('material_issue_items')->where('id', 230)->update([
            'notes' => 'Room: Store 1, Rental: ADS W600 1Bln 1x 250ml, RentalDetailID: 1031, RoomID: 36573',
        ]);
        DB::table('quotation_rooms')->where('id', 68593)->update(['aroma_product_id' => 234, 'aroma_variant' => 'Jasmine Tuberose Artisan']);

        $this->assertSame([230 => true], $this->service()->emptyAromaItemIds([$this->jami(96)]),
            'Ruangan lantai lain beraroma tidak membuat ruangan ini dianggap beraroma');

        $this->assertSame(1, $this->service()->fillFromMaterialIssue($this->jami(96)));
        $this->assertSame(512, (int) DB::table('quotation_rooms')->where('id', 68594)->value('aroma_product_id'));
        $this->assertSame(234, (int) DB::table('quotation_rooms')->where('id', 68593)->value('aroma_product_id'));
    }

    public function test_legacy_item_without_room_ref_does_not_fill_twin_rooms_on_other_floors(): void
    {
        $this->twinFloorRoomsInSiantar();

        $this->assertSame(0, $this->service()->fillFromMaterialIssue($this->jami(96)),
            'Baris lama tanpa RoomID: tak jelas lantai mana, jangan isi keduanya');
        $this->assertNull(DB::table('quotation_rooms')->where('id', 68593)->value('aroma_product_id'));
        $this->assertNull(DB::table('quotation_rooms')->where('id', 68594)->value('aroma_product_id'));
    }

    public function test_material_issue_item_room_ref_helpers(): void
    {
        $notes = 'Room: Lift P2, Rental: ADS C100, RentalDetailID: 386'.\App\Models\MaterialIssueItem::roomRefNote(26442);
        $item = new \App\Models\MaterialIssueItem(['notes' => $notes.' | Variant changed to: Lavender']);

        $this->assertSame(26442, $item->room_ref_id);
        $this->assertSame('ADS C100', $item->rental_label);
        $this->assertSame('Room: Lift P2, Rental: ADS C100, RentalDetailID: 386', \App\Models\MaterialIssueItem::withoutRoomRef($notes));
        $this->assertNull((new \App\Models\MaterialIssueItem(['notes' => 'Room: X, Rental: Y, RentalDetailID: 1']))->room_ref_id);
    }

    public function test_room_name_still_matches_when_the_job_room_has_no_room_id(): void
    {
        DB::table('job_schedule_rooms')->where('job_schedule_id', 5750)->update(['room_id' => null]);
        DB::table('quotation_rooms')->where('id', 68571)->update(['aroma_product_id' => 234, 'aroma_variant' => 'Jasmine Tuberose Artisan']);

        // Nama cocok, tapi hanya di antara ruangan SQ milik gedung job.
        $this->assertSame([230 => true], $this->service()->emptyAromaItemIds([$this->jami(96)]));

        DB::table('quotation_rooms')->where('id', 68593)->update(['aroma_variant' => 'Warm Sands Luxo']);
        $this->assertSame([], $this->service()->emptyAromaItemIds([$this->jami(96)]));
    }

    public function test_repair_command_clears_only_cross_building_fills_that_were_not_touched_since(): void
    {
        DB::table('quotation_rooms')->whereIn('id', [68593, 68571])->update([
            'aroma_product_id' => 234, 'aroma_variant' => 'Jasmine Tuberose Artisan', 'updated_at' => '2026-12-07 12:28:32',
        ]);

        $log = tempnam(sys_get_temp_dir(), 'sqaroma');
        file_put_contents($log, implode("\n", [
            '[2026-12-07 12:28:32] production.INFO: SQ aroma kosong diisi dari Material Assign {"quotation_id":17110,"quotation_room_id":68571,"product_id":234,"material_issue_id":72} ',
            '[2026-12-07 12:28:32] production.INFO: SQ aroma kosong diisi dari Material Assign {"quotation_id":17110,"quotation_room_id":68593,"product_id":234,"material_issue_id":72} ',
            '[2026-12-07 12:30:00] production.INFO: something else',
        ])."\n");

        try {
            $this->artisan('quotations:repair-cross-building-aroma-fill', ['--log' => [$log]])->assertSuccessful();
            $this->assertSame(234, (int) DB::table('quotation_rooms')->where('id', 68593)->value('aroma_product_id'), 'dry-run tidak menulis');

            $this->artisan('quotations:repair-cross-building-aroma-fill', ['--log' => [$log], '--apply' => true])->assertSuccessful();
        } finally {
            @unlink($log);
        }

        $this->assertNull(DB::table('quotation_rooms')->where('id', 68593)->value('aroma_product_id'), 'lintas gedung dikosongkan');
        $this->assertNull(DB::table('quotation_rooms')->where('id', 68593)->value('aroma_variant'));
        $this->assertSame(234, (int) DB::table('quotation_rooms')->where('id', 68571)->value('aroma_product_id'), 'gedung sendiri dibiarkan');
    }
}
