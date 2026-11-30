<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\AromaChangeController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AromaChangeContractsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->string('contract_status')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('customers')->insert([
            'id' => 10,
            'name' => 'Abadi Company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contracts')->insert([
            'id' => 20,
            'contract_number' => 'SBY-CA/26-06/0001',
            'customer_id' => 10,
            'contract_status' => 'active',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('customers');

        parent::tearDown();
    }

    public function test_aroma_change_contract_search_works_without_customer_company_name_column(): void
    {
        $response = (new AromaChangeController())->getContracts(Request::create(
            '/marketing/aroma-changes/get-contracts',
            'GET',
            ['search' => 'SBY-CA/26-06/0001']
        ));

        $payload = $response->getData(true);

        $this->assertCount(1, $payload);
        $this->assertSame(20, $payload[0]['id']);
        $this->assertSame('SBY-CA/26-06/0001 - Abadi Company', $payload[0]['text']);
    }

    /**
     * Tim 30 Nov 2026: daftar kontrak Aroma Change dulu tanpa Hirarki Data — user mana pun
     * (termasuk admin) melihat 20 kontrak terbaru semua cabang.
     */
    public function test_contract_options_go_through_the_data_hierarchy_filter(): void
    {
        Schema::table('contracts', fn (Blueprint $table) => $table->foreignId('created_by')->nullable());
        DB::table('contracts')->where('id', 20)->update(['created_by' => 5]);
        DB::table('contracts')->insert([
            'id' => 21, 'contract_number' => 'SMG-AG/26-12/0005', 'customer_id' => 10,
            'contract_status' => 'active', 'status' => 'active', 'created_by' => 9,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Hirarki Data palsu: hanya kontrak buatan user 5.
        $controller = new class extends AromaChangeController
        {
            protected function applyContractListAccess($query)
            {
                return $query->where('created_by', 5);
            }
        };

        $payload = $controller->getContracts(Request::create('/marketing/aroma-changes/get-contracts', 'GET'))->getData(true);
        $this->assertSame([20], array_column($payload, 'id'));

        $payload = $controller->getContracts(Request::create('/marketing/aroma-changes/get-contracts', 'GET', ['search' => 'SMG']))->getData(true);
        $this->assertSame([], $payload, 'kontrak di luar Hirarki Data tidak bisa dicari');
    }
}
