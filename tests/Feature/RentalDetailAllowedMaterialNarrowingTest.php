<?php

namespace Tests\Feature;

use App\Models\MasterProduct;
use App\Models\RentalDetail;
use App\Services\Imports\MasterProductExcel\RentalFrequencyMaterialImport;
use App\Services\Warehouse\RentalDetailMaterialSelection;
use App\Services\Warehouse\RentalDetailMaterialSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Catatan klien #2 (dijawab 6 Des 2026): "komponen yang diijinkan" di Rental Detail adalah
 * penyempitan di dalam Material List. Kosong = semua produk Material List diijinkan; bila ada yang
 * dipilih hanya itu (plus produk default) yang boleh, di semua tempat yang membaca rental detail.
 */
class RentalDetailAllowedMaterialNarrowingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['rental_detail_materials', 'rental_details', 'master_products', 'master_rentals', 'product_categories', 'product_types', 'packaging_sizes', 'audit_logs'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('product_categories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name');
            $t->boolean('is_unit')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('product_types', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('is_unit')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('packaging_sizes', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('sku')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->unsignedBigInteger('packaging_size_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rentals', function (Blueprint $t) {
            $t->id();
            $t->string('rental_code');
            $t->string('rental_name')->nullable();
            $t->string('rental_type')->nullable();
            $t->unsignedBigInteger('service_frequency_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $t) {
            $t->id();
            $t->string('item_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('master_rental_id');
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('master_product_id')->nullable();
            $t->integer('service_frequency_multiplier')->default(1);
            $t->integer('quantity')->default(1);
            $t->decimal('bom_rental_qty', 10, 2)->nullable();
            $t->string('unit')->nullable();
            $t->boolean('auto_expand')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('rental_detail_materials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rental_detail_id');
            $t->unsignedBigInteger('master_product_id');
            // Seperti produksi sebelum migrasi 2026_12_06_400001: default 1.
            $t->boolean('is_selected')->default(true);
            $t->integer('sort_order')->default(0);
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action')->nullable();
            $t->string('model_type')->nullable();
            $t->unsignedBigInteger('model_id')->nullable();
            $t->text('old_values')->nullable();
            $t->text('new_values')->nullable();
            $t->text('changed_fields')->nullable();
            $t->string('ip_address')->nullable();
            $t->text('user_agent')->nullable();
            $t->string('page_name')->nullable();
            $t->string('module_name')->nullable();
            $t->timestamps();
        });

        DB::table('product_categories')->insert([['id' => 1, 'name' => 'FRAGRANCE', 'is_unit' => false]]);
        DB::table('master_products')->insert([
            ['id' => 11, 'name' => 'Alluring Floral 100 ml', 'sku' => 'AF100', 'product_category_id' => 1, 'is_active' => true],
            ['id' => 12, 'name' => 'Amberwood 100 ml', 'sku' => 'AW100', 'product_category_id' => 1, 'is_active' => true],
            ['id' => 13, 'name' => 'Citrus 100 ml', 'sku' => 'CT100', 'product_category_id' => 1, 'is_active' => true],
        ]);
        DB::table('master_rentals')->insert(['id' => 1, 'rental_code' => 'ADS106', 'rental_name' => 'ADS 106']);
        DB::table('rental_details')->insert([
            'id' => 1, 'master_rental_id' => 1, 'product_category_id' => 1, 'master_product_id' => 11, 'auto_expand' => true,
        ]);
    }

    private function members(array $selected = [], int $detailId = 1): void
    {
        foreach ([11, 12, 13] as $order => $productId) {
            DB::table('rental_detail_materials')->insert([
                'rental_detail_id' => $detailId,
                'master_product_id' => $productId,
                'is_selected' => in_array($productId, $selected, true),
                'sort_order' => $order,
            ]);
        }
    }

    private function selectedIds(int $detailId = 1): array
    {
        return DB::table('rental_detail_materials')->where('rental_detail_id', $detailId)->where('is_selected', true)
            ->orderBy('master_product_id')->pluck('master_product_id')->map(fn ($id) => (int) $id)->all();
    }

    private function memberIds(int $detailId = 1): array
    {
        return DB::table('rental_detail_materials')->where('rental_detail_id', $detailId)
            ->orderBy('master_product_id')->pluck('master_product_id')->map(fn ($id) => (int) $id)->all();
    }

    // ------------------------------------------------------------------ resolver

    public function test_empty_selection_allows_the_whole_material_list(): void
    {
        $this->members([]);
        $detail = RentalDetail::findOrFail(1);

        $this->assertFalse($detail->hasNarrowedMaterialSelection());
        $this->assertSame([], $detail->narrowedMaterialProductIds());
        $this->assertSame([11, 12, 13], $detail->effectiveAllowedProductIds());
        $this->assertSame([11, 12, 13], $detail->effectiveAllowedProducts()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([11, 12, 13], $detail->effectiveAllowedProductsQuery()->pluck('master_products.id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_narrowed_selection_allows_only_the_subset_plus_the_default_product(): void
    {
        $this->members([13]);
        $detail = RentalDetail::findOrFail(1);

        $this->assertTrue($detail->hasNarrowedMaterialSelection());
        $this->assertSame([13], $detail->narrowedMaterialProductIds());
        // Produk default (11) selalu diijinkan walau tidak dipilih; 12 tidak.
        $this->assertSame([11, 13], $detail->effectiveAllowedProductIds());
        $this->assertSame([11, 13], $detail->effectiveAllowedProductsQuery()->pluck('master_products.id')->map(fn ($id) => (int) $id)->all());

        $this->assertTrue(RentalDetail::allowsProduct(1, 13));
        $this->assertTrue(RentalDetail::allowsProduct(1, 11));
        $this->assertFalse(RentalDetail::allowsProduct(1, 12));
        $this->assertFalse(RentalDetail::allowsProduct(1, 99), 'Produk di luar Material List tidak pernah diijinkan.');

        $this->assertSame(
            [1 => ['narrowed' => true, 'allowed' => [11, 13], 'selected' => [13]]],
            RentalDetail::materialSelectionsFor([1])
        );
    }

    public function test_eager_loaded_relation_is_used_and_respects_narrowing(): void
    {
        $this->members([12]);
        $detail = RentalDetail::with('allowedProducts')->findOrFail(1);

        $this->assertSame([11, 12], $detail->effectiveAllowedProducts()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_legacy_all_selected_and_selection_covering_the_list_mean_all(): void
    {
        $this->members([11, 12, 13]);
        $this->assertFalse(RentalDetail::findOrFail(1)->hasNarrowedMaterialSelection());
        $this->assertSame([11, 12, 13], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());

        // 12 + 13 dipilih, default 11 selalu ikut -> setara semua.
        DB::table('rental_detail_materials')->where('master_product_id', 11)->update(['is_selected' => false]);
        $this->assertFalse(RentalDetail::findOrFail(1)->hasNarrowedMaterialSelection());
    }

    // ------------------------------------------------------------------ writers

    public function test_set_narrowing_keeps_only_material_list_members_and_empty_means_all(): void
    {
        $this->members([]);
        $selection = app(RentalDetailMaterialSelection::class);

        $this->assertSame([12], $selection->setNarrowing(1, [12, 99]));
        $this->assertSame([12], $this->selectedIds());

        // Memilih semua (atau pilihan + default menutup seluruh daftar) disimpan sebagai kosong.
        $this->assertSame([], $selection->setNarrowing(1, [12, 13]));
        $this->assertSame([], $this->selectedIds());

        $selection->setNarrowing(1, [13]);
        $this->assertSame([], $selection->setNarrowing(1, []));
        $this->assertSame([], $this->selectedIds());
        $this->assertSame([11, 12, 13], $this->memberIds(), 'Penyempitan tidak pernah mengubah Material List.');
    }

    public function test_material_list_save_keeps_the_narrowing_of_remaining_products(): void
    {
        $this->members([13]);
        DB::table('master_products')->insert(['id' => 14, 'name' => 'Ocean 100 ml', 'product_category_id' => 1, 'is_active' => true]);

        // Modal Daftar Material: 12 dibuang, 14 ditambahkan.
        app(RentalDetailMaterialSelection::class)->replaceMembership(1, [11, 13, 14], 11);

        $this->assertSame([11, 13, 14], $this->memberIds());
        $this->assertSame([13], $this->selectedIds(), '14 masuk Material List tanpa ikut diijinkan.');
        $this->assertSame([11, 13], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());
    }

    public function test_adding_a_member_to_legacy_all_selected_data_keeps_it_allowed(): void
    {
        // Data lama (sebelum command dijalankan): semua dipilih.
        $this->members([11, 12, 13]);
        DB::table('master_products')->insert(['id' => 14, 'name' => 'Ocean 100 ml', 'product_category_id' => 1, 'is_active' => true]);

        app(RentalDetailMaterialSelection::class)->replaceMembership(1, [11, 12, 13, 14], 11);

        $this->assertSame([], $this->selectedIds());
        $this->assertSame([11, 12, 13, 14], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());
    }

    public function test_auto_expand_sync_does_not_wipe_the_narrowing(): void
    {
        $this->members([13]);
        DB::table('master_products')->insert(['id' => 14, 'name' => 'Ocean 100 ml', 'product_category_id' => 1, 'is_active' => true]);

        app(RentalDetailMaterialSync::class)->syncAutoExpanded(RentalDetail::findOrFail(1));

        $this->assertSame([11, 12, 13, 14], $this->memberIds());
        $this->assertSame([13], $this->selectedIds());
        $this->assertSame([11, 13], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());
    }

    public function test_saving_a_product_adds_it_unselected_and_never_reselects_existing_rows(): void
    {
        $this->members([13]);

        // Produk baru di kategori ini masuk Material List, tidak dipilih.
        $new = MasterProduct::create(['name' => 'Ocean 100 ml', 'product_category_id' => 1, 'is_active' => true]);
        $this->assertContains((int) $new->id, $this->memberIds());
        $this->assertSame([13], $this->selectedIds());

        // Menyimpan ulang produk lama dulu memaksa is_selected = 1 (= menyempitkan ke produk itu).
        MasterProduct::findOrFail(12)->update(['name' => 'Amberwood 100 ml (baru)']);
        $this->assertSame([13], $this->selectedIds());
    }

    public function test_allow_default_import_keeps_the_narrowing_and_ignores_it_when_comparing(): void
    {
        DB::table('rental_details')->where('id', 1)->update(['auto_expand' => false]);
        $this->members([13]);

        $sheets = ['Allow-Default' => [
            ['ProductRental', 'AllowedMaterial', 'DefaultMaterial'],
            ['ADS106', 'AF100', 'AF100'],
            ['ADS106', 'AW100', null],
            ['ADS106', 'CT100', null],
        ]];

        // Material List + default sama persis: tidak dianggap berubah karena is_selected.
        $import = new RentalFrequencyMaterialImport;
        $summary = $import->plan(RentalFrequencyMaterialImport::fromSheets($sheets));
        $this->assertSame(1, $summary['material_sama']);
        $this->assertSame(0, $summary['material_diubah']);

        // Allow = keanggotaan: CT100 dibuang dari Excel -> ikut keluar, AW100 tetap tidak dipilih.
        $sheets['Allow-Default'] = [
            ['ProductRental', 'AllowedMaterial', 'DefaultMaterial'],
            ['ADS106', 'AF100', 'AF100'],
            ['ADS106', 'AW100', null],
        ];
        $import = new RentalFrequencyMaterialImport;
        $import->plan(RentalFrequencyMaterialImport::fromSheets($sheets));
        $import->apply();

        $this->assertSame([11, 12], $this->memberIds());
        $this->assertSame([], $this->selectedIds(), 'Pilihan satu-satunya (CT100) keluar dari Material List -> kembali ke semua.');

        // Pilihan untuk produk yang tetap ada dipertahankan.
        app(RentalDetailMaterialSelection::class)->replaceMembership(1, [11, 12, 13], 11);
        app(RentalDetailMaterialSelection::class)->setNarrowing(1, [12]);
        $sheets['Allow-Default'][] = ['ADS106', 'CT100', null];
        $import = new RentalFrequencyMaterialImport;
        $import->plan(RentalFrequencyMaterialImport::fromSheets($sheets));
        $import->apply();
        $this->assertSame([12], $this->selectedIds());
    }

    public function test_pencil_modal_saves_only_the_narrowing_and_keeps_material_list_and_default(): void
    {
        DB::table('rental_details')->where('id', 1)->update(['auto_expand' => false]);
        $this->members([]);

        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'product_category_id' => 1,
            'service_frequency_multiplier' => 1,
            'bom_rental_qty' => 1,
            'auto_expand' => 0,
            // Salinan tersembunyi Material List, urutan DOM (default bukan yang pertama).
            'master_product_id' => 13,
            'master_product_ids' => [13, 11, 12],
            'allowed_selection_submitted' => 1,
            'allowed_product_ids' => [12],
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(\App\Http\Controllers\Warehouse\MasterRentalController::class)
            ->detailsUpdate($request, \App\Models\MasterRental::findOrFail(1), RentalDetail::findOrFail(1));

        $this->assertSame('success', $response->getData(true)['status'], json_encode($response->getData(true)));
        $this->assertSame([11, 12, 13], $this->memberIds());
        $this->assertSame([12], $this->selectedIds());
        $this->assertSame(11, (int) DB::table('rental_details')->where('id', 1)->value('master_product_id'), 'Produk default tidak bergeser.');
        $this->assertSame([11, 12], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());

        // Kotak dikosongkan = semua lagi.
        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'product_category_id' => 1,
            'service_frequency_multiplier' => 1,
            'master_product_ids' => [11, 12, 13],
            'allowed_selection_submitted' => 1,
        ]);
        $request->headers->set('Accept', 'application/json');
        app(\App\Http\Controllers\Warehouse\MasterRentalController::class)
            ->detailsUpdate($request, \App\Models\MasterRental::findOrFail(1), RentalDetail::findOrFail(1));

        $this->assertSame([], $this->selectedIds());
        $this->assertSame([11, 12, 13], RentalDetail::findOrFail(1)->effectiveAllowedProductIds());
    }

    // ------------------------------------------------------------------ data command

    public function test_command_dry_run_reports_and_apply_converts_all_selected_to_none(): void
    {
        $this->members([11, 12, 13], 1);
        DB::table('rental_details')->insert([
            ['id' => 2, 'master_rental_id' => 1, 'product_category_id' => 1, 'master_product_id' => 11],
            ['id' => 3, 'master_rental_id' => 1, 'product_category_id' => 1, 'master_product_id' => 11],
        ]);
        $this->members([13], 2);   // benar-benar dipersempit: tidak disentuh
        $this->members([], 3);     // sudah kosong

        $this->artisan('master-rentals:normalize-allowed-materials')
            ->expectsOutputToContain('semua dipilih (akan dijadikan kosong = semua): 1 detail, 3 baris pivot')
            ->expectsOutputToContain('benar-benar dipersempit (tidak disentuh, periksa manual): 1')
            ->assertSuccessful();
        $this->assertSame([11, 12, 13], $this->selectedIds(1), 'Dry-run tidak menulis.');

        $this->artisan('master-rentals:normalize-allowed-materials', ['--apply' => true])->assertSuccessful();

        $this->assertSame([], $this->selectedIds(1));
        $this->assertSame([13], $this->selectedIds(2));
        $this->assertSame([], $this->selectedIds(3));
        $this->assertSame([11, 12, 13], RentalDetail::findOrFail(1)->effectiveAllowedProductIds(), 'Hasil efektif tidak berubah.');

        // Idempoten.
        $this->artisan('master-rentals:normalize-allowed-materials')
            ->expectsOutputToContain('semua dipilih (akan dijadikan kosong = semua): 0 detail')
            ->assertSuccessful();
    }

    // ------------------------------------------------------------------ readers

    public function test_readers_do_not_read_the_raw_is_selected_flag(): void
    {
        $files = [
            'app/Http/Controllers/Operational/JobAssignMaterialIssueController.php',
            'app/Http/Controllers/Operational/JobAssignScheduleController.php',
            'app/Http/Controllers/Operational/JobScheduleController.php',
            'app/Http/Controllers/Marketing/JobAdviceController.php',
            'app/Http/Controllers/Marketing/QuotationWizardController.php',
            'app/Http/Controllers/Warehouse/InventoryIssuingController.php',
            'app/Models/MasterRental.php',
            'app/Console/Commands/RepairRentalProductMappings.php',
            'resources/views/operational/job-assign-material-issues/index.blade.php',
        ];

        foreach ($files as $file) {
            $source = file_get_contents(base_path($file));
            $this->assertDoesNotMatchRegularExpression(
                "/pivot\.is_selected|wherePivot\('is_selected'|where\('is_selected'/",
                $source,
                "{$file} harus memakai resolver RentalDetail (effectiveAllowedProducts / materialSelectionsFor / allowsProduct)."
            );
        }

        $controller = file_get_contents(base_path('app/Http/Controllers/Operational/JobAssignMaterialIssueController.php'));
        $this->assertStringContainsString('RentalDetail::allowsProduct($rentalDetailId', $controller);
        $this->assertStringContainsString('RentalDetail::materialSelectionsFor($rentalDetailIds)', $controller);

        $view = file_get_contents(base_path('resources/views/operational/job-assign-material-issues/index.blade.php'));
        $this->assertStringContainsString('$narrowedRentalDetailIds', $view, 'Dropdown brand line ikut dibatasi bila dipersempit.');
    }
}
