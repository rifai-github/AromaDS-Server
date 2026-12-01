<?php

namespace Tests\Feature;

use App\Http\Controllers\System\CustomerTypeController;
use App\Models\CustomerCategory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 1 Des 2026: menu "Master Customer Category" berisi PT/UD/CV (customer_types, tidak dipakai),
 * padahal pilihan Category di form customer (Hotel, Mall, ...) dari customer_categories.
 */
class MasterCustomerCategoryMenuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('customers');
        Schema::dropIfExists('customer_categories');
        Schema::create('customer_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('customer_category_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('customer_categories')->insert([
            ['id' => 1, 'name' => 'Hotel', 'is_active' => true],
            ['id' => 2, 'name' => 'Mall', 'is_active' => true],
        ]);
        DB::table('customers')->insert(['name' => 'Hotel Laras Asri', 'customer_category_id' => 1]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('customers');
        Schema::dropIfExists('customer_categories');

        parent::tearDown();
    }

    public function test_menu_lists_the_categories_used_by_the_customer_form(): void
    {
        $view = app(CustomerTypeController::class)->index();

        $rows = $view->getData()['customerTypes'];
        $this->assertSame(['Hotel', 'Mall'], $rows->pluck('name')->all());
        $this->assertSame(1, $rows->firstWhere('name', 'Hotel')->customers_count);
    }

    public function test_create_rejects_duplicates_and_adds_a_new_category(): void
    {
        $controller = app(CustomerTypeController::class);

        $controller->store(Request::create('/x', 'POST', ['name' => 'Hotel', 'is_active' => '1']));
        $this->assertSame(1, CustomerCategory::where('name', 'Hotel')->count());

        $controller->store(Request::create('/x', 'POST', ['name' => 'Beach Club', 'is_active' => '1']));
        $this->assertTrue(CustomerCategory::where('name', 'Beach Club')->where('is_active', true)->exists());
    }

    public function test_category_in_use_is_not_deleted(): void
    {
        $controller = app(CustomerTypeController::class);

        $controller->destroy(CustomerCategory::find(1));
        $this->assertNotNull(CustomerCategory::find(1), 'Hotel masih dipakai 1 customer');

        $controller->destroy(CustomerCategory::find(2));
        $this->assertNull(CustomerCategory::find(2));
    }
}
