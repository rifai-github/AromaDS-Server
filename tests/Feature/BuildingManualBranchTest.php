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
    private const TABLES = ['buildings', 'branches', 'operational_areas', 'cities', 'provinces'];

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
            $t->unsignedBigInteger('city_id')->nullable();
            $t->unsignedBigInteger('province_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['cities', 'provinces'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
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

    /** Pak Hengky 17 Des 2026 18.10: Bolaang Mongondow belum dicentang cabang mana pun, jangan ikut Manado. */
    public function test_city_outside_every_operational_area_has_no_branch(): void
    {
        DB::table('operational_areas')->insert(['branch_id' => 2, 'city_id' => 358, 'province_id' => 39, 'is_active' => true]);
        $branchOf = fn (array $region) => app(BuildingBranchResolver::class)->operationalAreaBranch(new Building($region))?->code;

        $this->assertSame('BAL', $branchOf(['province_id' => 39, 'city_id' => 358]));
        $this->assertNull($branchOf(['province_id' => 39, 'city_id' => 349]));

        DB::table('operational_areas')->insert(['branch_id' => 1, 'city_id' => null, 'province_id' => 39, 'is_active' => true]);
        $this->assertSame('JKT', $branchOf(['province_id' => 39, 'city_id' => 349]), 'Area seprovinsi tetap berlaku');
    }

    public function test_survey_branch_follows_service_branch_not_administrative_province(): void
    {
        // Tim 7 Des 2026 (BDG-SR/26-12/0001): Kota Bekasi (Jawa Barat) dilayani Jakarta.
        DB::table('branches')->insert(['id' => 4, 'code' => 'BDG', 'name' => 'Bandung', 'province_id' => 27, 'is_active' => true]);
        DB::table('operational_areas')->insert(['branch_id' => 1, 'city_id' => 598, 'is_active' => true]);
        DB::table('cities')->insert([['id' => 598, 'name' => 'KOTA BEKASI'], ['id' => 599, 'name' => 'KOTA CIMAHI']]);
        DB::table('provinces')->insert(['id' => 27, 'name' => 'JAWA BARAT']);
        DB::table('buildings')->insert([
            ['id' => 15392, 'nama_gedung' => 'Avere RW Hair Studio SMB', 'city_id' => 598, 'province_id' => 27],
            ['id' => 15393, 'nama_gedung' => 'Gedung Cimahi', 'city_id' => 599, 'province_id' => 27],
        ]);

        $numbers = app(DocumentNumberService::class);
        $this->assertSame('JKT', $numbers->getBranchCodeFromBuilding(15392), 'Bekasi -> cabang yang melayani, bukan provinsi');
        $this->assertSame('BDG', $numbers->getBranchCodeFromBuilding(15393), 'Tanpa area operasional: tetap lokasi administratif');

        DB::table('buildings')->where('id', 15392)->update(['branch_id' => 2]);
        $this->assertSame('BAL', $numbers->getBranchCodeFromBuilding(15392), 'Cabang manual gedung menang');
    }

    public function test_contract_termination_number_follows_service_branch(): void
    {
        // Hengky 11 Des 2026: CT gedung Depok (Jawa Barat, dilayani Jakarta) terbit BDG-CT/26-12/0001.
        DB::table('branches')->insert(['id' => 4, 'code' => 'BDG', 'name' => 'Bandung', 'province_id' => 27, 'is_active' => true]);
        DB::table('operational_areas')->insert(['branch_id' => 1, 'city_id' => 603, 'is_active' => true]);
        DB::table('buildings')->insert(['id' => 16097, 'nama_gedung' => 'H&H Aesthetic Clinic Cinere', 'city_id' => 603, 'province_id' => 27]);
        Schema::create('contract_terminations', function (Blueprint $t) {
            $t->id();
            $t->string('termination_number')->nullable();
        });

        try {
            $number = app(DocumentNumberService::class)->generate('contract_termination', null, 16097, null, null, null, null, null, '2026-12-11');
            $this->assertSame('JKT-CT/26-12/0001', $number);
        } finally {
            Schema::dropIfExists('contract_terminations');
        }
    }
}
