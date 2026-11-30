<?php

namespace Tests\Feature;

use App\Models\Building;
use App\Services\DocumentNumberService;
use App\Services\Operational\BuildingBranchResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 30 Nov 2026 (jawaban 1 Des): Branch di detail gedung. Default dari area operasional, bisa
 * diganti manual; nomor job yang dibuat SETELAH diganti memakai branch baru.
 */
class BuildingManualBranchTest extends TestCase
{
    private const TABLES = ['buildings', 'branches', 'operational_areas'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('operational_areas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('province_id')->nullable();
            $t->unsignedBigInteger('city_id')->nullable();
            $t->unsignedBigInteger('district_id')->nullable();
            $t->unsignedBigInteger('subdistrict_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->string('nama_gedung')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('province_id')->nullable();
            $t->unsignedBigInteger('city_id')->nullable();
            $t->unsignedBigInteger('district_id')->nullable();
            $t->unsignedBigInteger('subdistrict_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('branches')->insert([
            ['id' => 1, 'code' => 'JKT', 'name' => 'Jakarta', 'is_active' => true],
            ['id' => 2, 'code' => 'BAL', 'name' => 'Bali', 'is_active' => true],
            ['id' => 3, 'code' => 'OLD', 'name' => 'Tutup', 'is_active' => false],
        ]);
        DB::table('operational_areas')->insert(['branch_id' => 1, 'city_id' => 100, 'is_active' => true]);
        DB::table('buildings')->insert(['id' => 7, 'nama_gedung' => 'Gedung Jakarta', 'city_id' => 100]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_default_branch_follows_operational_area_and_manual_branch_wins(): void
    {
        $resolver = app(BuildingBranchResolver::class);
        $numbers = app(DocumentNumberService::class);

        $this->assertSame('JKT', $resolver->effectiveBranch(Building::find(7))->code);
        $this->assertSame('JKT', $numbers->getBranchCodeFromOperationalArea(7));

        DB::table('buildings')->where('id', 7)->update(['branch_id' => 2]);

        $this->assertSame('BAL', $resolver->effectiveBranch(Building::find(7))->code);
        $this->assertSame('JKT', $resolver->operationalAreaBranch(Building::find(7))->code);
        $this->assertSame('BAL', $numbers->getBranchCodeFromOperationalArea(7), 'nomor job baru memakai branch manual');

        // Branch nonaktif diabaikan: kembali ke area operasional.
        DB::table('buildings')->where('id', 7)->update(['branch_id' => 3]);
        $this->assertSame('JKT', $numbers->getBranchCodeFromOperationalArea(7));
    }
}
