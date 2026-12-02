<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\MasterRentalController;
use App\Models\MasterRental;
use App\Models\RentalDetail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 2 Des 2026: Rental Type mengikuti komponen (is_unit). Semua unit -> Unit Only,
 * semua bukan unit -> Refill Only, campuran -> Unit + Refill.
 */
class MasterRentalTypeFromComponentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['rental_detail_materials', 'contract_rentals', 'rental_details', 'master_products', 'product_types', 'product_categories', 'master_rentals'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code')->nullable();
            $table->string('rental_name')->nullable();
            $table->string('rental_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_unit')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_unit')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->string('product_name')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->foreignId('product_category_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_rental_id')->nullable();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_detail_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_detail_id');
            $table->foreignId('master_product_id');
            $table->boolean('is_selected')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('contract_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('master_rental_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('product_categories')->insert([
            ['id' => 1, 'name' => 'Dispenser Hand Sanitizer', 'is_unit' => 1],
            ['id' => 2, 'name' => 'Refill Shampoo', 'is_unit' => 0],
            ['id' => 3, 'name' => 'Tanpa flag', 'is_unit' => null],
        ]);
    }

    private function rental(string $code, string $type, array $categoryIds): MasterRental
    {
        $rental = MasterRental::create(['rental_code' => $code, 'rental_name' => $code, 'rental_type' => $type]);
        foreach ($categoryIds as $categoryId) {
            RentalDetail::create(['master_rental_id' => $rental->id, 'product_category_id' => $categoryId]);
        }

        return $rental;
    }

    public function test_type_is_derived_from_component_is_unit(): void
    {
        $this->assertSame('unit_only', $this->rental('DHS', 'unit_refill', [1])->componentRentalType());
        $this->assertSame('refill_only', $this->rental('SPOO1000', 'unit_refill', [2])->componentRentalType());
        $this->assertSame('unit_refill', $this->rental('MIX', 'unit_only', [1, 2])->componentRentalType());
        $this->assertNull($this->rental('EMPTY', 'unit_refill', [])->componentRentalType());

        // Komponen tanpa flag di kategori jatuh ke kategori produknya.
        DB::table('master_products')->insert(['id' => 9, 'product_name' => 'Shampoo 1L', 'product_category_id' => 2]);
        $rental = MasterRental::create(['rental_code' => 'VIA-PRODUCT', 'rental_type' => 'unit_refill']);
        RentalDetail::create(['master_rental_id' => $rental->id, 'product_category_id' => 3, 'master_product_id' => 9]);
        $this->assertSame('refill_only', $rental->componentRentalType());
    }

    public function test_command_is_dry_run_by_default_and_only_touches_unit_refill(): void
    {
        $dispenser = $this->rental('DHS', 'unit_refill', [1]);
        $shampoo = $this->rental('SPOO1000', 'unit_refill', [2]);
        $mixed = $this->rental('MIX', 'unit_refill', [1, 2]);
        $manual = $this->rental('HIK', 'unit_only', [1, 2]);

        Artisan::call('master-rentals:sync-rental-type');
        $this->assertSame('unit_refill', $dispenser->fresh()->rental_type, 'dry-run tidak boleh menulis');

        Artisan::call('master-rentals:sync-rental-type', ['--apply' => true]);
        $this->assertSame('unit_only', $dispenser->fresh()->rental_type);
        $this->assertSame('refill_only', $shampoo->fresh()->rental_type);
        $this->assertSame('unit_refill', $mixed->fresh()->rental_type);
        $this->assertSame('unit_only', $manual->fresh()->rental_type, 'yang diset manual hanya dilaporkan');

        Artisan::call('master-rentals:sync-rental-type', ['--apply' => true, '--all' => true]);
        $this->assertSame('unit_refill', $manual->fresh()->rental_type);
    }

    public function test_removing_a_component_updates_the_rental_type(): void
    {
        $rental = $this->rental('MIX', 'unit_refill', [1, 2]);
        $refill = RentalDetail::where('product_category_id', 2)->first();

        $request = Request::create('/x', 'DELETE');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $response = app(MasterRentalController::class)->detailsDestroy($request, $rental, $refill);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('unit_only', $rental->fresh()->rental_type);
    }
}
