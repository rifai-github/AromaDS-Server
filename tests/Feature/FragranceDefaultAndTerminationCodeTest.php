<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractTerminationController;
use App\Models\Contract;
use App\Models\RentalDetail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 12-14 Des 2026: default Fragrance di Master Rental kosong (Diffuser/cleaner tetap),
 * dan nomor Contract Terminate ikut kode kontrak (BDG), bukan cabang building (SMG).
 */
class FragranceDefaultAndTerminationCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['product_categories', 'product_types', 'branches'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->string('code')->nullable();
                $t->softDeletes();
            });
        }

        DB::table('product_categories')->insert([['id' => 1, 'name' => 'FRAGRANCE'], ['id' => 2, 'name' => 'Difusser']]);
        DB::table('product_types')->insert([['id' => 1, 'name' => 'Cleaner']]);
        DB::table('branches')->insert([['id' => 1, 'name' => 'Bandung', 'code' => 'BDG']]);
    }

    public function test_only_fragrance_rows_keep_a_blank_default(): void
    {
        $this->assertTrue(RentalDetail::isFragranceScope(1));
        $this->assertFalse(RentalDetail::isFragranceScope(2));
        $this->assertFalse(RentalDetail::isFragranceScope(2, 1));
    }

    /** Pak Hengky 31 Des 2026: aroma di SQ wajib hanya untuk rental yang punya komponen Fragrance. */
    public function test_only_rentals_with_a_fragrance_component_need_an_aroma(): void
    {
        Schema::dropIfExists('rental_details');
        Schema::create('rental_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('master_rental_id');
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->softDeletes();
        });
        DB::table('rental_details')->insert([
            ['master_rental_id' => 10, 'product_category_id' => 1, 'product_type_id' => null, 'deleted_at' => null],
            ['master_rental_id' => 10, 'product_category_id' => 2, 'product_type_id' => null, 'deleted_at' => null],
            ['master_rental_id' => 20, 'product_category_id' => 2, 'product_type_id' => 1, 'deleted_at' => null],
            ['master_rental_id' => 30, 'product_category_id' => 1, 'product_type_id' => null, 'deleted_at' => now()],
        ]);

        $this->assertSame([10], RentalDetail::fragranceRentalIds());
    }

    public function test_termination_code_follows_the_contract_branch_prefix(): void
    {
        $method = new \ReflectionMethod(ContractTerminationController::class, 'contractBranchCode');
        $method->setAccessible(true);
        $controller = app(ContractTerminationController::class);

        $bdg = new Contract(['contract_number' => 'BDG-AG/25-12/0012']);
        $bdg->setRelation('quotation', null);
        $this->assertSame('BDG', $method->invoke($controller, $bdg));

        // Prefix import Catalyst bukan kode cabang -> aturan lama (cabang building).
        $ads = new Contract(['contract_number' => 'ADS-AG/25-12/0077']);
        $ads->setRelation('quotation', null);
        $this->assertNull($method->invoke($controller, $ads));
    }
}
