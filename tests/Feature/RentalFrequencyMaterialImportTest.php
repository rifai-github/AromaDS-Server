<?php

namespace Tests\Feature;

use App\Services\Imports\MasterProductExcel\RentalFrequencyMaterialImport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 2 Des 2026: sheet Frekuensi + Allow-Default Excel Master Product.
 */
class RentalFrequencyMaterialImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['rental_detail_materials', 'rental_details', 'master_products', 'product_categories', 'rental_service_frequencies', 'master_rentals'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code');
            $table->unsignedBigInteger('service_frequency_id')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_service_frequencies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('frequency_months');
            $table->integer('frequency_times_per_month');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_unit')->default(false);
        });
        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku');
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id');
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->string('item_type')->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->boolean('auto_expand')->default(false);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_detail_materials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rental_detail_id');
            $table->unsignedBigInteger('master_product_id');
            $table->boolean('is_selected')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        DB::table('rental_service_frequencies')->insert([
            ['id' => 8, 'name' => 'Monthly', 'frequency_months' => 1, 'frequency_times_per_month' => 1],
            ['id' => 11, 'name' => 'Bi-Monthly', 'frequency_months' => 2, 'frequency_times_per_month' => 1],
            ['id' => 14, 'name' => '1 Bln 1X', 'frequency_months' => 1, 'frequency_times_per_month' => 1],
            ['id' => 17, 'name' => '2 Bln 1X', 'frequency_months' => 2, 'frequency_times_per_month' => 1],
        ]);
        DB::table('product_categories')->insert([
            ['id' => 2, 'name' => 'Difusser', 'is_unit' => 1],
            ['id' => 8, 'name' => 'Fragrance', 'is_unit' => 0],
            ['id' => 11, 'name' => 'Dispenser Hand Sanitizer', 'is_unit' => 1],
            ['id' => 12, 'name' => 'Dispenser Hand Soap', 'is_unit' => 1],
            ['id' => 32, 'name' => 'Standing', 'is_unit' => 0],
        ]);
        DB::table('master_products')->insert([
            ['id' => 1, 'sku' => 'DIS250BB', 'product_category_id' => 2],
            ['id' => 2, 'sku' => 'DIS250BW', 'product_category_id' => 2],
            ['id' => 3, 'sku' => 'DIS005S', 'product_category_id' => 2],
            ['id' => 4, 'sku' => 'REF100', 'product_category_id' => 8],
            ['id' => 5, 'sku' => 'DSP7600', 'product_category_id' => 11],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 66, 'rental_code' => 'ADS250-12-10', 'service_frequency_id' => 8],
            ['id' => 67, 'rental_code' => 'ADS250150', 'service_frequency_id' => 14],
            ['id' => 68, 'rental_code' => 'SO7600-BL-', 'service_frequency_id' => null],
        ]);
        DB::table('rental_details')->insert([
            ['id' => 203, 'master_rental_id' => 66, 'product_category_id' => 2, 'auto_expand' => 1],
            ['id' => 204, 'master_rental_id' => 66, 'product_category_id' => 8, 'auto_expand' => 1],
            ['id' => 300, 'master_rental_id' => 68, 'product_category_id' => 12, 'auto_expand' => 1],
            ['id' => 301, 'master_rental_id' => 68, 'product_category_id' => 32, 'auto_expand' => 0],
        ]);
        foreach ([1, 2, 3] as $i => $productId) {
            DB::table('rental_detail_materials')->insert(['rental_detail_id' => 203, 'master_product_id' => $productId, 'sort_order' => $i]);
        }
        DB::table('rental_detail_materials')->insert(['rental_detail_id' => 204, 'master_product_id' => 4, 'sort_order' => 0]);
    }

    private function sheets(): array
    {
        return RentalFrequencyMaterialImport::fromSheets([
            'Frekuensi' => [
                ['ProductCode', 'FrequencyName'],
                ['ADS250-12-10', '1 BULAN 1 x'],
                ['ADS250150', '2 BULAN 1 x'],
                ['SO7600-BL-', '1 BULAN 1 x'],
                ['TIDAKADA', '1 BULAN 1 x'],
            ],
            'Allow-Default' => [
                ['ProductRental', 'AllowedMaterial', 'DefaultMaterial'],
                ['ADS250-12-10', 'DIS250BW', 'DIS250BB'],
                ['ADS250-12-10', 'DIS250BB', 'DIS250BB'],
                ['SO7600-BL-', 'DSP7600', 'DSP7600'],
                ['TIDAKADA', 'DIS250BB', 'DIS250BB'],
            ],
        ]);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $import = new RentalFrequencyMaterialImport;
        $summary = $import->plan($this->sheets());

        $this->assertSame(2, $summary['frekuensi_diubah']);
        $this->assertSame(1, $summary['frekuensi_sama'], 'Monthly (8) sudah 1 bulan 1x: tidak diganti ke "1 Bln 1X"');
        $this->assertSame(2, $summary['material_diubah']);
        $this->assertSame(1, $summary['material_dilewati']);
        $this->assertSame(14, (int) DB::table('master_rentals')->where('id', 67)->value('service_frequency_id'));
        $this->assertSame(3, DB::table('rental_detail_materials')->where('rental_detail_id', 203)->count());
    }

    public function test_apply_sets_frequency_and_allowed_materials_with_default_first(): void
    {
        $import = new RentalFrequencyMaterialImport;
        $import->plan($this->sheets());
        $import->apply();

        // 2 bulan 1x: dua baris di master; dipilih yang paling banyak dipakai (lalu id terkecil).
        $this->assertSame(11, (int) DB::table('master_rentals')->where('id', 67)->value('service_frequency_id'));
        $this->assertSame(8, (int) DB::table('master_rentals')->where('id', 68)->value('service_frequency_id'));
        $this->assertSame(8, (int) DB::table('master_rentals')->where('id', 66)->value('service_frequency_id'));

        // ADS250-12-10: hanya DIS250BB + DIS250BW, default DIS250BB di urutan pertama.
        $this->assertSame([1, 2], DB::table('rental_detail_materials')->where('rental_detail_id', 203)->orderBy('sort_order')->pluck('master_product_id')->map(fn ($id) => (int) $id)->all());
        $detail = DB::table('rental_details')->find(203);
        $this->assertSame(1, (int) $detail->master_product_id);
        $this->assertSame(0, (int) $detail->auto_expand);

        // Baris BOM lain (Fragrance) tidak disentuh.
        $this->assertSame(1, (int) DB::table('rental_details')->find(204)->auto_expand);
        $this->assertSame([4], DB::table('rental_detail_materials')->where('rental_detail_id', 204)->pluck('master_product_id')->map(fn ($id) => (int) $id)->all());

        // Produk Dispenser Hand Sanitizer masuk ke satu-satunya baris unit (Dispenser Hand Soap).
        $this->assertSame([5], DB::table('rental_detail_materials')->where('rental_detail_id', 300)->pluck('master_product_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, DB::table('rental_detail_materials')->where('rental_detail_id', 301)->count());

        // Idempoten.
        $again = new RentalFrequencyMaterialImport;
        $summary = $again->plan($this->sheets());
        $this->assertSame(0, $summary['frekuensi_diubah']);
        $this->assertSame(0, $summary['material_diubah']);
    }
}
