<?php

namespace Tests\Feature;

use App\Http\Controllers\Company\CustomerController;
use App\Http\Controllers\Marketing\SurveyWizardController;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 30 Nov 2026: maria1 (5 bawahan) membuka Master Customer dan kosong, karena semua customer hasil
 * import Catalyst tercatat dibuat Administrator. Keputusan tim: customer juga terlihat bila punya
 * SQ/kontrak dengan marketing user itu atau bawahannya.
 */
class CustomerTeamVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['users', 'user_access_levels', 'warehouses', 'warehouse_admins', 'branch_user', 'customers', 'customer_tax_settings', 'quotations', 'contracts'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('data_restriction')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_access_levels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('access_type');
            $t->json('access_config')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('manager')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('warehouse_admins', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->timestamps();
        });
        Schema::create('branch_user', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('customer_type')->nullable();
            $t->string('company_type')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customer_tax_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->string('tax_number')->nullable();
            $t->string('tax_address')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['quotations', 'contracts'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('customer_id')->nullable();
                $t->unsignedBigInteger('marketing_id')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }

        DB::table('users')->insert([
            ['id' => 28, 'name' => 'Administrator'],
            ['id' => 855, 'name' => 'maria1'],
            ['id' => 641, 'name' => 'bawahan'],
            ['id' => 900, 'name' => 'marketing lain'],
            ['id' => 950, 'name' => 'marketing baru'],
        ]);
        DB::table('user_access_levels')->insert([
            'user_id' => 855, 'access_type' => 'hierarchical', 'access_config' => json_encode(['subordinates' => [641]]), 'is_active' => true,
        ]);
        DB::table('customers')->insert([
            ['id' => 1, 'name' => 'SQ bawahan', 'created_by' => 28],
            ['id' => 2, 'name' => 'Kontrak maria1', 'created_by' => 28],
            ['id' => 3, 'name' => 'Milik tim lain', 'created_by' => 28],
            ['id' => 4, 'name' => 'Dibuat maria1', 'created_by' => 855],
            ['id' => 5, 'name' => 'Tanpa SQ', 'created_by' => 28],
        ]);
        DB::table('quotations')->insert([
            ['customer_id' => 1, 'marketing_id' => 641],
            ['customer_id' => 3, 'marketing_id' => 900],
        ]);
        DB::table('contracts')->insert([['customer_id' => 2, 'marketing_id' => 855]]);
    }

    private function visibleFor(int $userId): array
    {
        $controller = app(CustomerController::class);
        $method = new \ReflectionMethod($controller, 'applyCustomerAccessFilter');
        $method->setAccessible(true);

        $query = Customer::withoutGlobalScopes();
        $method->invoke($controller, $query, User::findOrFail($userId));

        return $query->orderBy('id')->pluck('id')->all();
    }

    public function test_manager_sees_customers_of_own_and_subordinates_quotations_and_contracts(): void
    {
        $this->assertSame([1, 2, 4], $this->visibleFor(855));
    }

    public function test_subordinate_only_sees_own_quotation_customer(): void
    {
        $this->assertSame([1], $this->visibleFor(641));
    }

    /** QA 3 Des 2026: Survey Wizard step 2 dulu menampilkan semua customer untuk akun marketing baru. */
    public function test_survey_wizard_customer_picker_follows_the_same_hierarchy(): void
    {
        $this->assertSame([], $this->surveyWizardCustomersFor(950), 'Marketing baru belum punya customer');
        $this->assertSame([1], $this->surveyWizardCustomersFor(641));
        $this->assertSame([1, 2, 4], $this->surveyWizardCustomersFor(855));
    }

    /** QA 3 Des 2026: Cindy01 (Hirarki Cabang Surabaya) melihat Master Customer kosong. */
    public function test_branch_hierarchy_sees_customers_of_every_marketing_in_that_branch(): void
    {
        DB::table('users')->where('id', 641)->update(['branch_id' => 40]);
        DB::table('users')->where('id', 900)->update(['branch_id' => 23]);
        DB::table('users')->insert(['id' => 960, 'name' => 'admin marketing SBY', 'branch_id' => 40, 'data_restriction' => 'none']);
        DB::table('user_access_levels')->insert([
            'user_id' => 960, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [40]]), 'is_active' => true,
        ]);

        $this->assertSame([1], $this->visibleFor(960), 'SQ marketing Surabaya terlihat, cabang lain tidak');

        // Hirarki "none" (hanya data sendiri) tetap menang atas cabang.
        DB::table('user_access_levels')->insert(['user_id' => 960, 'access_type' => 'none', 'is_active' => true]);
        $this->assertSame([], $this->visibleFor(960));
    }

    private function surveyWizardCustomersFor(int $userId): array
    {
        $this->actingAs(User::findOrFail($userId));

        $response = app(SurveyWizardController::class)->getCustomers(\Illuminate\Http\Request::create('/', 'GET', ['q' => '']));

        return collect($response->getData(true))->pluck('id')->sort()->values()->all();
    }
}
