<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * master-data:sync-product-excel - Excel Master Product klien (revisi) di atas master yang sudah
 * ada. Fixture sintetis kecil; bukan isi Excel klien.
 */
class SyncMasterProductExcelTest extends TestCase
{
    private const TABLES = [
        'rental_detail_materials', 'rental_details', 'rental_components', 'master_rentals',
        'rental_service_frequencies', 'master_products', 'packaging_sizes', 'product_brand_variants',
        'option_details', 'product_types', 'product_categories',
    ];

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        $this->seedMasters();
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $before = $this->snapshot();

        $this->artisan('master-data:sync-product-excel', ['file' => $this->newExcel(), '--old' => $this->oldExcel()])
            ->expectsOutputToContain('DRY-RUN')
            ->expectsOutputToContain('Tidak ada yang ditulis')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_upserts_keeping_ids_and_manual_edits(): void
    {
        $this->artisan('master-data:sync-product-excel', [
            'file' => $this->newExcel(), '--old' => $this->oldExcel(), '--apply' => true,
            '--variant-brand' => ['Green Atmosphere=Artisan'],
        ])->assertSuccessful();

        // --- products -----------------------------------------------------------------
        $green = DB::table('master_products')->where('sku', 'GREENATS250')->first();
        $this->assertNotNull($green);
        $this->assertSame(8, (int) $green->product_category_id);
        $this->assertSame(1, (int) $green->product_type_id);
        $this->assertSame('Bottle', $green->unit);                        // unit dari tipe
        $this->assertSame('250 ml', $green->packaging_size);             // dari nama, bukan Qty Bom (1)
        $this->assertSame('250ML', DB::table('packaging_sizes')->where('id', $green->packaging_size_id)->value('code'));
        $this->assertNull($green->part_no);                               // "NULL" placeholder
        $this->assertSame('Artisan', $green->brand_line);
        $variant = DB::table('product_brand_variants')->find($green->brand_variant_id);
        $this->assertSame(['Green Atmosphere', 520], [$variant->name, (int) $variant->brand_line_id]);

        $e500 = DB::table('master_products')->where('sku', 'E500BLACK')->first();
        $this->assertSame(2, (int) $e500->product_category_id);           // "Diffuser" = Difusser (squash)
        $this->assertSame('Pcs', $e500->unit);

        $this->assertSame('Fragrance Airy Ginger 50 ml (rev)', DB::table('master_products')->where('id', 6)->value('name')); // klien ubah
        $this->assertSame(9, (int) DB::table('master_products')->where('id', 4)->value('product_category_id'));            // editan DB dipertahankan
        $this->assertTrue(DB::table('master_products')->where('sku', 'PRD0001')->exists());                                // tidak ada di Excel, tidak dihapus
        $this->assertSame(8, DB::table('master_products')->count());

        // --- existing rental BOM ---------------------------------------------------------
        $fragrance = DB::table('rental_details')->find(2);
        $this->assertSame([2, 200.0], [(int) $fragrance->quantity, (float) $fragrance->bom_rental_qty]); // klien ubah Qty 1 -> 2 (ml x100)
        $this->assertSame(2, (int) DB::table('rental_details')->where('id', 3)->value('service_frequency_multiplier')); // editan DB dipertahankan
        $this->assertSame('DISPENSER', DB::table('rental_components')->where('id', 4)->value('component_name'));        // kolom C diubah klien
        $this->assertTrue(DB::table('rental_details')->where('id', 5)->exists());                                        // db-only tetap ada

        // --- new rental ------------------------------------------------------------------
        $rental = DB::table('master_rentals')->where('rental_code', 'E500300')->first();
        $this->assertSame(['E500 1Bln 1x 300ml', 'unit_refill', 'Rental', 8],
            [$rental->rental_name, $rental->rental_type, $rental->category, (int) $rental->service_frequency_id]);
        $details = DB::table('rental_details')->where('master_rental_id', $rental->id)->orderBy('id')->get();
        $this->assertSame([[2, 1, 1.0, 0], [8, 3, 250.0, 1], [9, 1, 50.0, 1]], $details->map(fn ($d) => [
            (int) $d->product_category_id, (int) $d->quantity, (float) $d->bom_rental_qty, (int) $d->service_frequency_multiplier,
        ])->all()); // REFILL -> Fragrance lewat kolom Category; 2.5 -> 3 (floor x+0.5); #N/A dilewati
        foreach ($details as $detail) {
            $component = DB::table('rental_components')->find($detail->id); // id komponen = id detail
            $this->assertSame((int) $rental->id, (int) $component->master_rental_id);
        }
        $this->assertSame('REFILL', DB::table('rental_components')->where('id', $details[1]->id)->value('component_name'));

        // --- categories ------------------------------------------------------------------
        $soap = DB::table('product_categories')->where('name', 'Dispenser Hand Soap')->first();
        $this->assertSame(['DHSO', 10], [$soap->code, (int) $soap->parent_id]);
        $this->assertFalse(DB::table('product_categories')->where('name', 'Signature')->exists()); // brand line bukan kategori

        // --- material lists (aturan MasterProduct::syncAutoExpandedRentalDetails) ----------
        $this->assertTrue(DB::table('rental_detail_materials')->where(['rental_detail_id' => 2, 'master_product_id' => $green->id])->exists());
        $this->assertTrue(DB::table('rental_detail_materials')->where(['rental_detail_id' => 6, 'master_product_id' => $green->id])->exists());
        $this->assertTrue(DB::table('rental_detail_materials')->where(['rental_detail_id' => 1, 'master_product_id' => $e500->id])->exists());
        $this->assertSame(3, DB::table('rental_detail_materials')->where('rental_detail_id', $details[1]->id)->count()); // 3 fragrance aktif

        // --- idempotent ------------------------------------------------------------------
        $after = $this->snapshot();
        $this->artisan('master-data:sync-product-excel', [
            'file' => $this->newExcel(), '--old' => $this->oldExcel(), '--apply' => true,
            '--variant-brand' => ['Green Atmosphere=Artisan'],
        ])->assertSuccessful();
        $this->assertSame($after, $this->snapshot());
    }

    public function test_without_old_excel_existing_rows_are_left_alone(): void
    {
        $this->artisan('master-data:sync-product-excel', ['file' => $this->newExcel(), '--apply' => true])
            ->assertSuccessful();

        $this->assertSame(1, (int) DB::table('rental_details')->where('id', 2)->value('quantity'));
        $this->assertSame('DIFFUSER', DB::table('rental_components')->where('id', 4)->value('component_name'));
        $this->assertSame('Fragrance Airy Ginger 50 ml', DB::table('master_products')->where('id', 6)->value('name'));
        $this->assertTrue(DB::table('master_rentals')->where('rental_code', 'E500300')->exists());
        // Tanpa --variant-brand: variant baru tanpa brand line tidak dibuat.
        $green = DB::table('master_products')->where('sku', 'GREENATS250')->first();
        $this->assertNull($green->brand_variant_id);
        $this->assertSame('Green Atmosphere', $green->variant_name);
    }

    public function test_report_file_is_written(): void
    {
        $path = sys_get_temp_dir().'/mpx-report-'.uniqid().'.csv';
        $this->files[] = $path;

        $this->artisan('master-data:sync-product-excel', ['file' => $this->newExcel(), '--old' => $this->oldExcel(), '--report' => $path])
            ->assertSuccessful();

        $csv = file_get_contents($path);
        $this->assertStringContainsString('excel:rental,added,E500300', $csv);
        $this->assertStringContainsString('bom,db-only,DHS7400', $csv);
        $this->assertStringContainsString('product,keep-db,PARTX', $csv);
    }

    // ===================================================================== fixtures

    private function oldExcel(): string
    {
        return $this->workbook($this->structure(false), $this->productRows(false), $this->rentalRows(false));
    }

    private function newExcel(): string
    {
        return $this->workbook($this->structure(true), $this->productRows(true), $this->rentalRows(true));
    }

    private function structure(bool $new): array
    {
        $rows = [
            ['ADS', null, null, null, null],
            [null, 'Difusser', null, null, null],
            [null, 'Fragrance', null, null, null],
            [null, null, 'Signature', null, null],
            [null, null, null, 'Airy Ginger', 'Airy Ginger 50 ml'],
            [null, 'Cleaner', null, null, 'Cleaner 50 ml'],
            ['Dispenser', null, null, null, null],
            [null, 'Dispenser Hand Sanitizer', null, null, null],
        ];
        if ($new) {
            $rows[] = [null, 'Dispenser Hand Soap', null, null, null];
        }

        return $rows;
    }

    private function productRows(bool $new): array
    {
        $rows = [
            ['REFGINGER100', 'Fragrance Airy Ginger 100 ml', 'Fragrance', 'Signature', 'Airy Ginger', 100, '\\N', 'REF'],
            ['REFGINGER50', $new ? 'Fragrance Airy Ginger 50 ml (rev)' : 'Fragrance Airy Ginger 50 ml', 'Fragrance', 'Signature', 'Airy Ginger', 50, '\\N', 'REF'],
            ['REFCLEAN100', 'Cleaner 100 ml', 'Cleaner', null, null, 100, 'NULL', 'REF'],
            ['DIS108', 'ADS 108', $new ? 'Diffuser' : 'Difusser', null, null, 1, '\\N', 'DIS'],
            ['PARTX', 'Part X', 'x', null, null, null, '\\N', null],
        ];
        if ($new) {
            $rows[] = ['GREENATS250', 'Fragrance Green Atmosphere 250ml', 'Fragrance', null, 'Green Atmosphere', 1, 'NULL', 'REF'];
            $rows[] = ['E500BLACK', 'Aroma Diffuser E500 Black', 'Diffuser', null, null, null, '\\N', 'DIS'];
        }

        return $rows;
    }

    private function rentalRows(bool $new): array
    {
        $rows = [
            ['A103-12-10', 'ADS 103 12 SVC', 'DIFFUSER', 'DIFFUSER', 1, 0, 'Y', null, 'Aroma Delivery Sys Svc'],
            ['A103-12-10', 'ADS 103 12 SVC', 'REFILL', 'Fragrance', $new ? 2 : 1, 1, 'Y', null, 'Aroma Delivery Sys Svc'],
            ['A103-12-10', 'ADS 103 12 SVC', 'REFILL 2', 'Cleaner', 1, 1, 'Y', null, 'Aroma Delivery Sys Svc'],
            ['DHS7400', 'Dispenser 7400', $new ? 'DISPENSER' : 'DIFFUSER', 'Dispenser Hand Sanitizer', 1, 0, 'Y', null, 'PURE'],
            ['DHS7400', 'Dispenser 7400', 'REFILL', 'Fragrance', 1, 1, 'Y', null, 'PURE'],
        ];
        if ($new) {
            $rows[] = ['E500300', 'E500 1Bln 1x 300ml', 'DIFFUSER', 'DIFFUSER', 1, 0, 'Y', null, 'Aroma Delivery Sys Svc'];
            $rows[] = ['E500300', 'E500 1Bln 1x 300ml', 'REFILL', 'REFILL', 2.5, 1, 'Y', null, 'Aroma Delivery Sys Svc'];
            $rows[] = ['E500300', 'E500 1Bln 1x 300ml', 'REFILL 2', 'Cleaner', 0.5, 1, 'Y', null, 'Aroma Delivery Sys Svc'];
            $rows[] = ['E500300', 'E500 1Bln 1x 300ml', 'PART', '#N/A', 1, 0, 'Y', null, 'Aroma Delivery Sys Svc'];
        }

        return $rows;
    }

    private function workbook(array $structure, array $products, array $rentals): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Product Structure');
        $sheet->fromArray(array_merge([['Product Structure', null, null, null, 'Contoh Product']], $structure), null, 'A1', true);

        $sheet = $book->createSheet();
        $sheet->setTitle('Rental-TEST');
        $sheet->fromArray(array_merge([['ProductCode', 'NamaRental', 'MaterialType', 'MaterialType', 'Qty', 'xFS', 'Rental Active', 'Rental Contract', 'Category']], $rentals), null, 'A1', true);

        $sheet = $book->createSheet();
        $sheet->setTitle('Product-TEST');
        $sheet->fromArray(array_merge([['ProductCode', 'ProductName', 'Product Category', 'Brand Line', 'Variant', 'Qty Bom', 'PartNo', 'ProductType']], $products), null, 'A1', true);

        $path = sys_get_temp_dir().'/mpx-'.uniqid().'.xlsx';
        (new Xlsx($book))->save($path);
        $this->files[] = $path;

        return $path;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except(['created_at', 'updated_at'])->all())->all();
        }

        return $out;
    }

    private function createSchema(): void
    {
        $audit = function (Blueprint $t) {
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        };
        Schema::create('product_categories', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('code');
            $t->string('name');
            $t->string('sku_prefix')->nullable();
            $t->boolean('has_serial_number')->default(false);
            $t->boolean('is_unit')->default(false);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        Schema::create('product_types', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->string('sku_prefix');
            $t->string('name');
            $t->string('unit');
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        Schema::create('option_details', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->unsignedBigInteger('master_option_id');
            $t->string('option_name');
            $t->string('label')->nullable();
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        Schema::create('product_brand_variants', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->unsignedBigInteger('brand_line_id');
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        Schema::create('packaging_sizes', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('name');
            $t->string('code');
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        Schema::create('master_products', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('sku')->unique();
            $t->string('part_no')->nullable();
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->string('name');
            $t->string('variant_name')->nullable();
            $t->string('packaging_size')->nullable();
            $t->unsignedBigInteger('packaging_size_id')->nullable();
            $t->string('brand_line')->nullable();
            $t->unsignedBigInteger('brand_variant_id')->nullable();
            $t->string('unit')->nullable();
            $t->integer('minimum_stock')->default(0);
            $t->integer('maximum_stock')->default(0);
            $t->decimal('bom_quantity', 10, 2)->default(1);
            $t->boolean('is_active')->default(true);
            $t->boolean('is_trading')->default(false);
            $t->boolean('is_stock_substitute')->default(false);
            $audit($t);
        });
        Schema::create('rental_service_frequencies', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('code');
            $t->string('name');
            $audit($t);
        });
        Schema::create('master_rentals', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('rental_code')->unique();
            $t->string('rental_name');
            $t->string('category')->nullable();
            $t->string('rental_type')->default('unit_refill');
            $t->unsignedBigInteger('service_frequency_id')->nullable();
            $t->decimal('daily_price', 15, 2)->default(0);
            $t->decimal('monthly_price', 15, 2)->default(0);
            $t->decimal('lost_unit_price', 15, 2)->default(0);
            $t->string('unit')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('has_activation_component')->default(false);
            $audit($t);
        });
        Schema::create('rental_components', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->unsignedBigInteger('master_rental_id');
            $t->string('component_name');
            $t->text('description')->nullable();
            $t->integer('quantity');
            $t->string('unit');
            $t->integer('replacement_frequency_months')->default(1);
            $t->decimal('replacement_price', 15, 2)->default(0);
            $t->boolean('is_activation_component')->default(false);
            $t->boolean('is_active')->default(true);
            $t->integer('sort_order')->default(0);
            $audit($t);
        });
        Schema::create('rental_details', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('item_type')->default('product');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('master_rental_id');
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('master_product_id')->nullable();
            $t->integer('service_frequency_multiplier')->default(1);
            $t->integer('quantity')->default(0);
            $t->decimal('bom_rental_qty', 10, 2)->default(1);
            $t->boolean('auto_expand')->default(false);
            $t->string('unit')->nullable();
            $audit($t);
        });
        Schema::create('rental_detail_materials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rental_detail_id');
            $t->unsignedBigInteger('master_product_id');
            $t->boolean('is_selected')->default(true);
            $t->integer('sort_order')->default(0);
            $t->timestamps();
            $t->unique(['rental_detail_id', 'master_product_id']);
        });
    }

    private function seedMasters(): void
    {
        $cat = fn ($id, $code, $name, $parent, $unit) => ['id' => $id, 'code' => $code, 'name' => $name, 'parent_id' => $parent,
            'is_unit' => $unit, 'has_serial_number' => $unit, 'sort_order' => $id];
        DB::table('product_categories')->insert([
            $cat(1, 'ADS', 'ADS', null, true), $cat(2, 'DIFUS', 'Difusser', 1, true), $cat(8, 'FRAGR', 'Fragrance', 1, false),
            $cat(9, 'CLEAN', 'Cleaner', 1, false), $cat(10, 'DISPE', 'Dispenser', null, true),
            $cat(11, 'DHS', 'Dispenser Hand Sanitizer', 10, true),
        ]);
        DB::table('product_types')->insert([
            ['id' => 1, 'sku_prefix' => 'REF', 'name' => 'Refill', 'unit' => 'Bottle', 'product_category_id' => 8],
            ['id' => 2, 'sku_prefix' => 'DIS', 'name' => 'Diffuser', 'unit' => 'Pcs', 'product_category_id' => 2],
        ]);
        DB::table('option_details')->insert([
            ['id' => 519, 'master_option_id' => 42, 'option_name' => 'Signature', 'label' => 'Signature'],
            ['id' => 520, 'master_option_id' => 42, 'option_name' => 'Artisan', 'label' => 'Artisan'],
        ]);
        DB::table('product_brand_variants')->insert(['id' => 1, 'brand_line_id' => 519, 'name' => 'Airy Ginger']);
        DB::table('packaging_sizes')->insert([
            ['id' => 3, 'name' => '50 ml', 'code' => '50ML', 'sort_order' => 3],
            ['id' => 5, 'name' => '100 ml', 'code' => '100ML', 'sort_order' => 5],
        ]);
        $product = fn ($id, $sku, $name, $cat, $type, $pkg, $brand = null, $variant = null) => [
            'id' => $id, 'sku' => $sku, 'name' => $name, 'product_category_id' => $cat, 'product_type_id' => $type,
            'unit' => $type === 1 ? 'Bottle' : ($type === 2 ? 'Pcs' : null), 'packaging_size_id' => $pkg,
            'packaging_size' => $pkg ? DB::table('packaging_sizes')->where('id', $pkg)->value('name') : null,
            'brand_line' => $brand, 'brand_variant_id' => $variant, 'variant_name' => $variant ? 'Airy Ginger' : null,
        ];
        DB::table('master_products')->insert([
            $product(1, 'REFGINGER100', 'Fragrance Airy Ginger 100 ml', 8, 1, 5, 'Signature', 1),
            $product(2, 'REFCLEAN100', 'Cleaner 100 ml', 9, 1, 5),
            $product(3, 'DIS108', 'ADS 108', 2, 2, null),
            $product(4, 'PARTX', 'Part X', 9, null, null),            // Excel 'x' (kosong), DB diberi kategori manual
            $product(5, 'PRD0001', 'Test Aroma Baru 1', null, null, null),
            $product(6, 'REFGINGER50', 'Fragrance Airy Ginger 50 ml', 8, 1, 3, 'Signature', 1),
        ]);
        DB::table('rental_service_frequencies')->insert(['id' => 8, 'code' => '1M1X', 'name' => 'Monthly']);
        DB::table('master_rentals')->insert([
            ['id' => 1, 'rental_code' => 'A103-12-10', 'rental_name' => 'ADS 103 12 SVC', 'category' => 'Rental', 'service_frequency_id' => 8, 'unit' => 'UNIT'],
            ['id' => 2, 'rental_code' => 'DHS7400', 'rental_name' => 'Dispenser 7400', 'category' => 'Rental', 'service_frequency_id' => 8, 'unit' => 'UNIT'],
        ]);
        // id => [rental, category, qty, bom, mult, component, material]
        $bom = [
            1 => [1, 2, 1, 1, 0, 'DIFFUSER', 'DIFFUSER'],
            2 => [1, 8, 1, 100, 1, 'REFILL', 'Fragrance'],
            3 => [1, 9, 1, 100, 2, 'REFILL 2', 'Cleaner'],               // multiplier diedit manual (Excel 1)
            4 => [2, 11, 1, 1, 0, 'DIFFUSER', 'Dispenser Hand Sanitizer'],
            6 => [2, 8, 1, 100, 1, 'REFILL', 'Fragrance'],
        ];
        foreach ($bom as $id => [$rental, $category, $qty, $bomQty, $mult, $component, $material]) {
            DB::table('rental_details')->insert(['id' => $id, 'item_type' => 'product_type', 'master_rental_id' => $rental,
                'product_category_id' => $category, 'quantity' => $qty, 'bom_rental_qty' => $bomQty,
                'service_frequency_multiplier' => $mult, 'auto_expand' => true, 'unit' => 'UNIT']);
            DB::table('rental_components')->insert(['id' => $id, 'master_rental_id' => $rental, 'component_name' => $component,
                'description' => "Material: {$material}", 'quantity' => $qty, 'unit' => 'UNIT', 'replacement_frequency_months' => $mult]);
        }
        // Baris BOM buatan manual (tanpa komponen, tidak ada di Excel).
        DB::table('rental_details')->insert(['id' => 5, 'item_type' => 'product', 'master_rental_id' => 2, 'product_category_id' => 9,
            'quantity' => 1, 'bom_rental_qty' => 100, 'service_frequency_multiplier' => 1, 'auto_expand' => true]);
        DB::table('rental_detail_materials')->insert([
            ['rental_detail_id' => 1, 'master_product_id' => 3, 'sort_order' => 0],
            ['rental_detail_id' => 2, 'master_product_id' => 1, 'sort_order' => 0],
            ['rental_detail_id' => 2, 'master_product_id' => 6, 'sort_order' => 1],
            ['rental_detail_id' => 6, 'master_product_id' => 1, 'sort_order' => 0],
        ]);
    }
}
