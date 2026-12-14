<?php

namespace Tests\Feature;

use App\Services\OperationalAreaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Hengky 14 Des 2026: job MDN di Banda Aceh tampil Branch Service "PSTEST" - TEST PUSAT berkota
 * asal Banda Aceh tapi tak mencentang wilayah apa pun, sedangkan Banda Aceh dicentang MDN.
 */
class ServiceBranchPrefersOperationalAreaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('operational_areas');
        Schema::dropIfExists('branches');
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('has_warehouse')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('operational_areas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('city_id');
            $table->boolean('is_active')->default(true);
            $table->timestamp('delete_at')->nullable();
            $table->timestamps();
        });
        $cache = new ReflectionProperty(OperationalAreaService::class, 'serviceBranchByCity');
        $cache->setAccessible(true);
        $cache->setValue(null, []);
    }

    public function test_ticked_operational_area_beats_the_branch_home_city(): void
    {
        DB::table('branches')->insert([
            ['id' => 44, 'code' => 'PSTEST', 'city_id' => 499, 'has_warehouse' => false],
            ['id' => 20, 'code' => 'MDN', 'city_id' => 300, 'has_warehouse' => true],
        ]);
        DB::table('operational_areas')->insert(['branch_id' => 20, 'city_id' => 499]);

        $this->assertSame('MDN', OperationalAreaService::resolveServiceBranchForCity(499)?->code);
    }

    public function test_home_city_is_still_the_fallback_when_nobody_ticks_it(): void
    {
        DB::table('branches')->insert(['id' => 44, 'code' => 'PSTEST', 'city_id' => 499]);

        $this->assertSame('PSTEST', OperationalAreaService::resolveServiceBranchForCity(499)?->code);
    }
}
