<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\SurveyController;
use App\Http\Controllers\Marketing\SurveyWizardController;
use App\Http\Traits\AccessControlFilterTrait;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WA Pak Hengky 7 Des 2026: akun Marketing Admin ber-Hirarki Data atasan Edward Kosasih melihat
 * SEMUA user di "Marketing Staff" form Survey, padahal dropdown Marketing SQ sudah benar (Edward
 * + bawahannya). Dropdown Survey (create = get-marketing-staff, edit draft = surveys.surveyors)
 * kini memakai sumber yang sama dengan Marketing SQ (applyAccessibleUserFilter).
 */
class SurveyMarketingStaffHierarchyTest extends TestCase
{
    private const JKT = 23;

    private const LAMPUNG = 32;

    private const TABLES = ['role_permissions', 'user_permission', 'permissions', 'user_roles', 'roles', 'user_access_levels', 'users', 'surveys'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('salutation')->nullable();
            $t->string('department_name')->nullable();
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
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->timestamps();
        });
        // Hanya agar cek izin "PIC Info" di SurveyController::update bisa berjalan.
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['user_permission' => 'user_id', 'role_permissions' => 'role_id'] as $table => $owner) {
            Schema::create($table, function (Blueprint $t) use ($owner) {
                $t->id();
                $t->unsignedBigInteger($owner)->nullable();
                $t->unsignedBigInteger('permission_id')->nullable();
                $t->timestamps();
            });
        }
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // Data prod 7 Des 2026 (id asli).
        $users = [
            [997, 'TEST Hengky', self::JKT, null],
            [771, 'Edward Kosasih', self::JKT, 'MKT-JKT-2'],
            [700, 'Agung Prayogo', self::JKT, null],
            [811, 'Hendra Fenli', self::JKT, null],
            [584, 'Indra Sakti', self::JKT, null],
            [585, 'Muhammad Ridwan Nurizal', self::JKT, null],
            [627, 'Rio Fortuna Rival', self::LAMPUNG, null],
            [902, 'Riri Rizky Nasution', self::JKT, null],
            [645, 'Sepriyadi Kurniawan', self::LAMPUNG, null],
            [660, 'Dwi Ubaydila Pratiwi', self::JKT, null],
            [500, 'Sales Lain', self::JKT, 'Marketing'],
            [1, 'Boss Management', self::JKT, null],
        ];
        foreach ($users as [$id, $name, $branch, $dept]) {
            DB::table('users')->insert([
                'id' => $id, 'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
                'branch_id' => $branch, 'department_name' => $dept, 'is_active' => true,
            ]);
        }

        DB::table('roles')->insert([['id' => 1, 'name' => 'Marketing Admin'], ['id' => 2, 'name' => 'Management']]);
        DB::table('user_roles')->insert([
            ['user_id' => 997, 'role_id' => 1],
            ['user_id' => 660, 'role_id' => 1],
            ['user_id' => 1, 'role_id' => 2],
        ]);

        $this->accessLevel(997, 'hierarchical', ['subordinates' => [771]]);
        $this->accessLevel(771, 'hierarchical', ['subordinates' => [700, 811, 584, 585, 627, 902]]);
        $this->accessLevel(660, 'hierarchical', ['subordinates' => [771]]);
        $this->accessLevel(660, 'branch', ['allowed_branches' => [self::LAMPUNG]]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function accessLevel(int $userId, string $type, array $config): void
    {
        DB::table('user_access_levels')->insert([
            'user_id' => $userId, 'access_type' => $type, 'access_config' => json_encode($config), 'is_active' => true,
        ]);
    }

    /** Daftar Marketing SQ (QuotationWizardController::create). */
    private function quotationMarketingIds(User $user): array
    {
        $probe = new class
        {
            use AccessControlFilterTrait;

            public function run(User $user): array
            {
                return $this->applyAccessibleUserFilter(User::where('is_active', true), $user)
                    ->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
        };

        return $probe->run($user);
    }

    private function wizardStaffIds(int $userId, string $q = ''): array
    {
        $this->actingAs(User::find($userId));

        return collect(app(SurveyWizardController::class)
            ->getMarketingStaff(Request::create('/get-marketing-staff', 'GET', ['q' => $q]))
            ->getData(true))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function showPageSurveyorIds(int $userId): array
    {
        $this->actingAs(User::find($userId));

        return collect(app(SurveyController::class)->getSurveyors()->getData(true))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_create_marketing_staff_follows_hierarchy_like_quotation(): void
    {
        $ids = $this->wizardStaffIds(997);

        // Edward + 6 bawahannya + akun itu sendiri, urut nama.
        $this->assertSame([700, 771, 811, 584, 585, 627, 902, 997], $ids);
        $this->assertSame($this->quotationMarketingIds(User::find(997)), $ids);
        $this->assertNotContains(500, $ids);
        $this->assertNotContains(1, $ids);
    }

    public function test_create_marketing_staff_search_stays_inside_hierarchy(): void
    {
        $this->assertSame([811], $this->wizardStaffIds(997, 'Hendra'));
        $this->assertSame([], $this->wizardStaffIds(997, 'Sales Lain'));
    }

    public function test_edit_draft_marketing_list_follows_hierarchy_like_quotation(): void
    {
        $ids = $this->showPageSurveyorIds(997);

        $this->assertSame($this->quotationMarketingIds(User::find(997)), $ids);
        $this->assertNotContains(500, $ids);
    }

    public function test_branch_hierarchy_matches_quotation_branch_rule(): void
    {
        // Tim 7 Des 2026: Hirarki Cabang + Hirarki atasan->bawahan = gabungan. Tiwi (Hirarki Edward
        // + Cabang Lampung) melihat Edward & bawahannya (Jakarta) plus user cabang Lampung.
        $expected = $this->quotationMarketingIds(User::find(660));

        $this->assertSame([700, 660, 771, 811, 584, 585, 627, 902, 645], $expected);
        $this->assertSame($expected, $this->wizardStaffIds(660));
        $this->assertSame($expected, $this->showPageSurveyorIds(660));
    }

    public function test_peer_opens_the_peers_subordinates(): void
    {
        // Tim 7 Des 2026: Indah (Peer: Tjen Maria, One Yuliani) membuat survey/SQ untuk Fahrul,
        // bawahan Maria -> dulu ditolak "Marketing Staff di luar Hirarki Data Anda".
        foreach ([[1001, 'Septi Nurul Indah'], [1002, 'Tjen Maria'], [1003, 'One Yuliani'], [1004, 'Fahrul Hidayat']] as [$id, $name]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $id.'@example.test', 'branch_id' => self::JKT, 'is_active' => true]);
        }
        DB::table('user_roles')->insert(['user_id' => 1001, 'role_id' => 1]);
        $this->accessLevel(1001, 'peer', ['peer_users' => [1002, 1003]]);
        $this->accessLevel(1002, 'hierarchical', ['subordinates' => [1003, 1004]]);

        $this->assertSame([1004, 1003, 1001, 1002], $this->wizardStaffIds(1001));

        $this->actingAs(User::find(1001));
        $accepted = app(SurveyWizardController::class)
            ->processStep1(Request::create('/step1', 'POST', ['marketing_id' => 1004, 'survey_date' => '2026-12-07']));
        $this->assertSame(200, $accepted->getStatusCode(), 'Fahrul (bawahan peer Maria) boleh dipilih');
    }

    public function test_management_stays_unrestricted(): void
    {
        $this->assertCount(12, $this->wizardStaffIds(1));
        $this->assertCount(12, $this->showPageSurveyorIds(1));
    }

    public function test_step1_rejects_marketing_outside_hierarchy(): void
    {
        $this->actingAs(User::find(997));
        $controller = app(SurveyWizardController::class);

        $rejected = $controller->processStep1(Request::create('/step1', 'POST', ['marketing_id' => 500, 'survey_date' => '2026-12-07']));
        $this->assertSame(422, $rejected->getStatusCode());
        $this->assertArrayHasKey('marketing_id', $rejected->getData(true)['errors']);

        $accepted = $controller->processStep1(Request::create('/step1', 'POST', ['marketing_id' => 771, 'survey_date' => '2026-12-07']));
        $this->assertSame(200, $accepted->getStatusCode());
    }

    public function test_edit_keeps_existing_marketing_outside_hierarchy(): void
    {
        $user = User::find(997);
        $probe = new class
        {
            use AccessControlFilterTrait;

            public function canPick(User $user, $id, $current = null): bool
            {
                return $this->canPickAccessibleUser($user, $id, $current);
            }
        };

        // Survey lama dipegang 500 (di luar hirarki): tetap boleh disimpan tanpa diganti.
        $this->assertTrue($probe->canPick($user, 500, 500));
        $this->assertFalse($probe->canPick($user, 500, 771));
        $this->assertTrue($probe->canPick($user, 771, 500));
        $this->assertTrue($probe->canPick(User::find(1), 500));
    }

    public function test_draft_update_rejects_switch_to_marketing_outside_hierarchy(): void
    {
        DB::table('surveys')->insert(['id' => 1, 'marketing_id' => 771]);
        $this->actingAs(User::find(997));

        $response = app(SurveyController::class)->update(Request::create('/surveys/1', 'PUT', [
            'survey_number' => 'SV-1', 'status' => 'draft', 'survey_date' => '2026-12-07',
            'surveyor_id' => 500, 'marketing_id' => 500, 'survey_location' => 'Jakarta',
            'company_name' => 'PT A', 'contact_person' => 'Budi', 'address_1' => 'Jl. A',
            'email' => 'a@example.test', 'phone_1' => '0812',
        ]), Survey::find(1));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(771, (int) DB::table('surveys')->where('id', 1)->value('marketing_id'));
    }
}
