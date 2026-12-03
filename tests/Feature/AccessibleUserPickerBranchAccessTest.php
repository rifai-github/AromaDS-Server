<?php

namespace Tests\Feature;

use App\Http\Traits\AccessControlFilterTrait;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 3 Des 2026: Cindy01 (Hirarki Data Cabang Surabaya) hanya melihat namanya sendiri di
 * dropdown Marketing SQ. Dropdown user kini ikut Hirarki Cabang: semua user yang cabang
 * utamanya di cabang itu (+ diri sendiri); pivot branch_user (staf HO multi-cabang) tidak ikut.
 */
class AccessibleUserPickerBranchAccessTest extends TestCase
{
    private const SBY = 40;

    private const JKT = 23;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['branch_user', 'user_access_levels', 'users', 'records', 'warehouses', 'warehouse_admins'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('records', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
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
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('data_restriction')->nullable();
            $t->boolean('is_active')->default(true);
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
        Schema::create('branch_user', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 595, 'name' => 'Cindy', 'branch_id' => self::SBY, 'data_restriction' => 'none'],
            ['id' => 626, 'name' => 'Galuh', 'branch_id' => self::SBY, 'data_restriction' => 'none'],
            ['id' => 800, 'name' => 'Gabriella', 'branch_id' => self::SBY, 'data_restriction' => 'none'],
            ['id' => 617, 'name' => 'Staf HO', 'branch_id' => self::JKT, 'data_restriction' => 'none'],
            ['id' => 700, 'name' => 'Sales Jakarta', 'branch_id' => self::JKT, 'data_restriction' => null],
        ]);
        // Staf HO ditugaskan ke Surabaya lewat pivot: bukan sales Surabaya.
        DB::table('branch_user')->insert(['branch_id' => self::SBY, 'user_id' => 617]);
    }

    protected function tearDown(): void
    {
        foreach (['branch_user', 'user_access_levels', 'users', 'records', 'warehouses', 'warehouse_admins'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function pickerIds(int $userId): array
    {
        $controller = new class
        {
            use AccessControlFilterTrait;

            public function run(User $user): array
            {
                return $this->applyAccessibleUserFilter(User::query(), $user)->orderBy('id')->pluck('id')->all();
            }
        };

        return $controller->run(User::find($userId));
    }

    public function test_branch_hierarchy_lists_every_user_of_that_branch(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 595, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [self::SBY]]), 'is_active' => true,
        ]);

        $this->assertSame([595, 626, 800], $this->pickerIds(595));
    }

    public function test_branch_hierarchy_always_includes_the_user_itself(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 700, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [self::SBY]]), 'is_active' => true,
        ]);

        $this->assertSame([595, 626, 700, 800], $this->pickerIds(700));
    }

    public function test_without_branch_hierarchy_only_own_hierarchy_is_listed(): void
    {
        $this->assertSame([700], $this->pickerIds(700));

        DB::table('user_access_levels')->insert([
            'user_id' => 700, 'access_type' => 'peer', 'access_config' => json_encode(['peer_users' => [626]]), 'is_active' => true,
        ]);
        $this->assertSame([626, 700], $this->pickerIds(700));
    }

    /**
     * QA 3 Des 2026: menu Survey Cindy01 kosong. Cabang gedung di prod kosong semua, jadi data
     * tanpa cabang yang dibuat user se-cabang harus ikut terlihat; cabang lain tetap tidak.
     */
    public function test_branch_hierarchy_sees_branchless_records_created_by_users_of_that_branch(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 595, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [self::SBY]]), 'is_active' => true,
        ]);
        DB::table('records')->insert([
            ['id' => 1, 'created_by' => 626, 'branch_id' => null],      // sales Surabaya, tanpa cabang
            ['id' => 2, 'created_by' => 700, 'branch_id' => null],      // sales Jakarta, tanpa cabang
            ['id' => 3, 'created_by' => 700, 'branch_id' => self::SBY], // dicatat di cabang Surabaya
            ['id' => 4, 'created_by' => 626, 'branch_id' => self::JKT], // cabang lain tetap tak terlihat
            ['id' => 5, 'created_by' => 595, 'branch_id' => null],
        ]);

        $controller = new class
        {
            use AccessControlFilterTrait;

            public function run(User $user, ?string $branchField): array
            {
                $model = new class extends \Illuminate\Database\Eloquent\Model
                {
                    protected $table = 'records';
                };

                return $this->applyAccessControlFilter($model->newQuery(), $user, 'created_by', 'created_by', $branchField)
                    ->orderBy('id')->pluck('id')->all();
            }
        };

        $this->assertSame([1, 3, 5], $controller->run(User::find(595), 'branch_id'));
        // Tanpa kolom cabang (mis. customer): data user se-cabang terlihat.
        $this->assertSame([1, 4, 5], $controller->run(User::find(595), null));
    }

    public function test_inactive_branch_hierarchy_is_ignored(): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => 700, 'access_type' => 'branch', 'access_config' => json_encode(['allowed_branches' => [self::SBY]]), 'is_active' => false,
        ]);

        $this->assertSame([700], $this->pickerIds(700));
    }
}
