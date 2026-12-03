<?php

namespace Tests\Feature;

use App\Console\Commands\ImportMasterRentalAliases;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 3 Des 2026: kolom I "Category" sheet Rental Excel Master Product = Rental Alias.
 */
class MasterRentalAliasImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['option_details', 'master_options', 'master_rentals'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code');
            $table->string('rental_name')->nullable();
            $table->string('alias')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_options', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('system_reserved')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('option_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_option_id');
            $table->unsignedBigInteger('parent_option_id')->nullable();
            $table->string('option_name');
            $table->string('option_description')->nullable();
            $table->string('label')->nullable();
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('master_rentals')->insert([
            ['id' => 1, 'rental_code' => 'ADS005100', 'rental_name' => 'ADS 005 1Bln 1x 100ml', 'alias' => null],
            ['id' => 2, 'rental_code' => '7100SB3-', 'rental_name' => 'Dispenser Hand Sanitizer 7100 SB3--', 'alias' => null],
            ['id' => 3, 'rental_code' => 'ADS305-500X1', 'rental_name' => 'ADS 305', 'alias' => 'Lama'],
            ['id' => 4, 'rental_code' => 'w300100', 'rental_name' => 'ADS W300', 'alias' => 'Aroma Delivery Sys Svc'],
        ]);
        DB::table('master_options')->insert(['id' => 7, 'name' => 'rental_alias']);
        DB::table('option_details')->insert([
            ['master_option_id' => 7, 'option_name' => 'Aroma Delivery Sys Svc', 'is_active' => true],
            ['master_option_id' => 7, 'option_name' => 'Hand Sanitizer Disp', 'is_active' => false],
        ]);
    }

    private function sheets(): array
    {
        $header = ['ProductCode', 'NamaRental', 'MaterialType', 'MaterialType', 'Qty', 'xFS', 'Rental Active', 'Rental Contract', 'Category'];

        return [
            'Product Structure' => [['Level 1', 'Level 2']],
            'Rental-260818-0944C' => [
                $header,
                ['ADS005100', 'ADS 005', 'REFILL', 'Fragrance', 1, 1, 'Y', 'ADS005100', 'Aroma Delivery Sys Svc'],
                ['ADS005100', 'ADS 005', 'DIFFUSER', 'DIFFUSER', 1, 0, 'Y', 'ADS005100', 'Aroma Delivery Sys Svc'],
                ['7100SB3-', 'Dispenser', 'BATTERY', 'Battery R6', 4, 3, 'Y', '#N/A', 'Hand Sanitizer Disp'],
                ['ADS305-500X1', 'ADS 305', 'REFILL', 'Fragrance', 1, 1, 'Y', '', '\\N'],
                ['W300100', 'ADS W300', 'REFILL', 'Fragrance', 1, 1, 'Y', '', 'Aroma Delivery Sys Svc'],
                ['ZZZ-NEW', 'Belum ada', 'REFILL', 'Fragrance', 1, 1, 'Y', '', 'PURE Shampoo Svc'],
            ],
        ];
    }

    public function test_reads_category_column_and_plans_without_writing(): void
    {
        $rows = ImportMasterRentalAliases::rowsFromSheets($this->sheets());
        $this->assertContains(['ADS305-500X1', null], $rows, '\\N dibaca sebagai kosong');

        $plan = ImportMasterRentalAliases::plan($rows);

        $this->assertSame([1, 2], array_column($plan['updates'], 'id'));
        $this->assertSame(1, $plan['unchanged'], 'w300100 cocok case-insensitive dan alias sudah sama');
        $this->assertSame(['ZZZ-NEW'], $plan['unknown']);
        $this->assertSame(['PURE Shampoo Svc'], $plan['new_options']);
        $this->assertSame(['Hand Sanitizer Disp'], $plan['reactivate_options']);
        $this->assertNull(DB::table('master_rentals')->where('id', 1)->value('alias'));
    }

    public function test_apply_fills_alias_and_master_option_but_keeps_rows_without_alias(): void
    {
        $plan = ImportMasterRentalAliases::plan(ImportMasterRentalAliases::rowsFromSheets($this->sheets()));
        ImportMasterRentalAliases::apply($plan, 5);

        $this->assertSame('Aroma Delivery Sys Svc', DB::table('master_rentals')->where('id', 1)->value('alias'));
        $this->assertSame('Hand Sanitizer Disp', DB::table('master_rentals')->where('id', 2)->value('alias'));
        $this->assertSame('Lama', DB::table('master_rentals')->where('id', 3)->value('alias'), 'Excel kosong tidak menghapus alias');
        $this->assertSame(5, (int) DB::table('master_rentals')->where('id', 1)->value('updated_by'));
        $this->assertTrue((bool) DB::table('option_details')->where('option_name', 'Hand Sanitizer Disp')->value('is_active'));
        $this->assertSame(1, DB::table('option_details')->where('master_option_id', 7)->where('option_name', 'PURE Shampoo Svc')->count());

        // Dijalankan ulang: tidak ada perubahan lagi.
        $again = ImportMasterRentalAliases::plan(ImportMasterRentalAliases::rowsFromSheets($this->sheets()));
        $this->assertSame([], $again['updates']);
        $this->assertSame([], $again['new_options']);
        $this->assertSame([], $again['reactivate_options']);
    }
}
