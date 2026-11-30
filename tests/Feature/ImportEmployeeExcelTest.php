<?php

namespace Tests\Feature;

use App\Services\Imports\EmployeeExcel\EmployeeExcelImporter;
use App\Services\Imports\EmployeeExcel\EmployeeExcelReader;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * users:import-employee-excel (Employee-281126.xlsx klien, 29 Nov 2026).
 * Semua data di sini sintetis - jangan pernah memakai isi file klien di test.
 */
class ImportEmployeeExcelTest extends TestCase
{
    private const HEADER = ['EmpNumb', 'EmpName', 'Gender', 'IDCard', 'HandPhone', 'Email', 'Branch', 'JobTitle', 'DeptName',
        'username', 'Username', 'Password', 'Commision Achiever', 'Role', 'Hirarki', null, null, null];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('nik')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable()->unique();
            $t->string('username')->nullable()->unique();
            $t->string('password')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('branch_name')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department_name')->nullable();
            $t->string('position_name')->nullable();
            $t->string('handphone_1')->nullable();
            $t->string('roles')->nullable();
            $t->string('data_restriction')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_commission_achiever')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('user_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('role_id');
            $t->timestamps();
        });
        Schema::create('user_access_levels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('access_type');
            $t->json('access_config')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->string('name');
            $t->boolean('is_head_office')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('branch_user', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->boolean('is_primary')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('source_import_maps', function (Blueprint $t) {
            $t->id();
            $t->string('source_system');
            $t->string('source_table');
            $t->string('source_key');
            $t->string('target_table');
            $t->unsignedBigInteger('target_id');
            $t->timestamps();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_office')->nullable();
            $t->string('team_code')->unique();
            $t->string('team_name');
            $t->boolean('active_status')->default(true);
            $t->unsignedBigInteger('team_head_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('team_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role')->nullable();
            $t->boolean('is_active')->default(true);
            $t->date('joined_date')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        $now = now();
        DB::table('branches')->insert([
            ['id' => 1, 'code' => 'ADS', 'name' => 'Jakarta', 'is_head_office' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'code' => 'BAL', 'name' => 'BALI', 'is_head_office' => 0, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'code' => 'JKP', 'name' => 'JAKARTA', 'is_head_office' => 0, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'code' => 'DIY', 'name' => 'Yogyakarta', 'is_head_office' => 0, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('departments')->insert([
            ['id' => 10, 'name' => 'Operational'],
            ['id' => 11, 'name' => 'MKT-JKT-1'],
        ]);
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'Admin', 'is_active' => 1],
            ['id' => 2, 'name' => 'Technician', 'is_active' => 1],
            ['id' => 3, 'name' => 'Marketing Staff', 'is_active' => 1],
            ['id' => 4, 'name' => 'Marketing Manager', 'is_active' => 1],
            ['id' => 5, 'name' => 'Admin Cabang', 'is_active' => 1],
            ['id' => 6, 'name' => 'Operational Staff', 'is_active' => 1],
        ]);

        // EMP901: user hasil import Catalyst (dipetakan lewat source_import_maps), punya role lama.
        DB::table('users')->insert([
            ['id' => 100, 'nik' => 'EMP901', 'name' => 'Fake Satu', 'email' => 'emp901@pinkads.internal', 'username' => 'fake.satu',
                'password' => Hash::make('lama-123'), 'branch_id' => 1, 'position_name' => 'Admin', 'is_active' => 0, 'is_commission_achiever' => 0,
                'data_restriction' => 'none', 'created_at' => $now, 'updated_at' => $now],
            // EMP902: dicocokkan lewat users.nik; sudah Admin -> Admin dipertahankan.
            ['id' => 101, 'nik' => 'EMP902', 'name' => 'Fake Dua', 'email' => 'emp902@pinkads.internal', 'username' => 'fake.dua',
                'password' => Hash::make('lama-456'), 'branch_id' => 1, 'position_name' => null, 'is_active' => 1, 'is_commission_achiever' => 1,
                'data_restriction' => 'none', 'created_at' => $now, 'updated_at' => $now],
            // Akun test yang memegang username yang diminta file untuk EMP902.
            ['id' => 102, 'nik' => 'testing001', 'name' => 'Akun Test', 'email' => 'test@example.test', 'username' => 'dua01',
                'password' => Hash::make('x'), 'branch_id' => 1, 'position_name' => null, 'is_active' => 1, 'is_commission_achiever' => 0,
                'data_restriction' => 'none', 'created_at' => $now, 'updated_at' => $now],
            // Anggota team yang tidak ada di sheet Employee.
            ['id' => 103, 'nik' => 'EMP999', 'name' => 'Fake Teknisi Lama', 'email' => 'emp999@pinkads.internal', 'username' => 'lama99',
                'password' => Hash::make('x'), 'branch_id' => 2, 'position_name' => 'Technician', 'is_active' => 1, 'is_commission_achiever' => 0,
                'data_restriction' => 'none', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('source_import_maps')->insert([
            'source_system' => 'catalyst', 'source_table' => 'MsEmployee', 'source_key' => 'EMP901', 'target_table' => 'users', 'target_id' => 100,
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => 100, 'role_id' => 6],
            ['user_id' => 101, 'role_id' => 1],
        ]);
        DB::table('user_access_levels')->insert([
            ['user_id' => 100, 'access_type' => 'company', 'access_config' => '[]', 'is_active' => 1],
            ['user_id' => 103, 'access_type' => 'branch', 'access_config' => '{"allowed_branches":[2]}', 'is_active' => 1],
        ]);
        DB::table('teams')->insert([
            'id' => 50, 'branch_office' => 2, 'team_code' => 'TM202611001', 'team_name' => 'BLI-Lama', 'active_status' => 1,
        ]);
        DB::table('team_members')->insert(['team_id' => 50, 'user_id' => 103, 'is_active' => 1]);
    }

    private function employeeRows(): array
    {
        return [
            self::HEADER,
            ['EMP901', 'Fake Satu', 'Male', '0000000000000001', 81200000001, 'satu@example.test', 'BAL', 'ADM', 'Operational',
                'satu01 ** Fake Satu', 'Satu01', 'Rahasia-1', 'Y', 'Admin Cabang', 'Branch', 'Bali, DIY, Atlantis', null, null],
            ['EMP902', 'Fake Dua', 'Female', '\\N', '\\N', '\\N', 'ADS', 'MKT', 'MKT-JKT-1',
                'dua01 ** Fake Dua', 'dua01', 'Rahasia-2', null, 'Marketing Manager', 'Hirarki', 'Fake Tiga, Orang Hilang', 'Branch', 'Jakarta'],
            ['EMP903', 'Fake Tiga', 'Male', '\\N', '\\N', '\\N', 'ADS', 'ADM', 'Gudang Antah',
                'tiga01 ** Fake Tiga', 'tiga01', 'Rahasia-3', 'Y', 'Teknisi', 'Tidak Ada', null, null, null],
            ['EMP904', 'Fake Empat', 'Male', '\\N', '\\N', '\\N', 'XXX', '\\N', '\\N',
                'empat01 ** Fake Empat', 'empat01', 'Rahasia-4', null, 'Peran Ajaib', 'Peer', 'Fake Satu', null, null],
            ['EMP905', 'Fake Lima', 'Male', '\\N', '\\N', '\\N', 'ADS', '\\N', 'Operational',
                'lima01 ** Fake Lima', 'lima01', 'Rahasia-5', null, 'Marketing Staff', 'Perusahaan', null, null, null],
            [null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null],
        ];
    }

    private function teamRows(): array
    {
        return [
            ['Team', 'Team Name', 'EmpNumb', 'EmpName'],
            ['BLI01 ', 'BLI-Lama', 'EMP999', 'Fake Teknisi Lama'],
            ['JKT-X', 'JKT-Tiga/Lima', 'EMP903', 'Fake Tiga'],
            ['JKT-X', 'JKT-Tiga/Lima', 'EMP905', 'Fake Lima'],
            ['GHOST', 'Ghost Team', 'EMP000', 'Nobody'],
            ['Baru01', 'BLI - Baru', 'EMP903', 'Fake Tiga'],
        ];
    }

    private function parsed(): array
    {
        return [
            EmployeeExcelReader::parseEmployeeRows($this->employeeRows()),
            EmployeeExcelReader::parseTeamRows($this->teamRows()),
        ];
    }

    public function test_reader_uses_login_username_column_hierarchy_pairs_and_placeholders(): void
    {
        [$employees, $teams] = $this->parsed();

        $this->assertCount(5, $employees);
        $this->assertSame('Satu01', $employees[0]['username']);
        $this->assertSame('081200000001', $employees[0]['handphone']);
        $this->assertSame('satu@example.test', $employees[0]['email']);
        $this->assertTrue($employees[0]['achiever']);
        $this->assertSame([['type' => 'Branch', 'values' => ['Bali', 'DIY', 'Atlantis']]], $employees[0]['hierarchy']);

        $this->assertNull($employees[1]['email']);
        $this->assertNull($employees[1]['handphone']);
        $this->assertSame([
            ['type' => 'Hirarki', 'values' => ['Fake Tiga', 'Orang Hilang']],
            ['type' => 'Branch', 'values' => ['Jakarta']],
        ], $employees[1]['hierarchy']);
        $this->assertNull($employees[3]['job_title']);
        $this->assertArrayNotHasKey('IDCard', $employees[0]);

        $this->assertCount(5, $teams);
        $this->assertSame('BLI01', $teams[0]['team_code']);
    }

    public function test_dry_run_reports_plan_without_writing(): void
    {
        [$employees, $teams] = $this->parsed();
        $before = [DB::table('users')->count(), DB::table('user_roles')->count(), DB::table('user_access_levels')->count(), DB::table('teams')->count()];
        $hash = DB::table('users')->where('id', 100)->value('password');

        $report = (new EmployeeExcelImporter)->run($employees, $teams, false);

        $this->assertSame($before, [DB::table('users')->count(), DB::table('user_roles')->count(), DB::table('user_access_levels')->count(), DB::table('teams')->count()]);
        $this->assertSame($hash, DB::table('users')->where('id', 100)->value('password'));
        $this->assertFalse($report['applied']);
        $this->assertSame(2, $report['users']['matched']);
        $this->assertSame(['import_map' => 1, 'nik' => 1], $report['users']['matched_by']);
        $this->assertSame(3, $report['users']['create']);
        $this->assertSame(1, $report['users']['username_conflicts']);
        $this->assertSame(1, $report['users']['reactivated']);
        $this->assertSame(['XXX' => 1], $report['users']['branch_unresolved']);
        $this->assertSame(['Gudang Antah' => 1], $report['users']['department_unresolved']);
        $this->assertSame(['Teknisi' => 1, 'Peran Ajaib' => 1], $report['roles']['unknown']);
        $this->assertSame(['Atlantis' => 1], $report['hierarchy']['unresolved_branches']);
        $this->assertSame(['Orang Hilang' => 1], $report['hierarchy']['unresolved_people']);
        $this->assertSame(['branch' => 2, 'hierarchical' => 1, 'none' => 1, 'peer' => 1, 'company' => 1], $report['hierarchy']['by_type']);
        $this->assertSame(3, $report['teams']['create']); // JKT-X, GHOST, Baru01 dibuat; BLI01 cocok lewat nama
        $this->assertSame(1, $report['teams']['matched']);
        $this->assertSame(['GHOST:EMP000'], $report['teams']['members_unresolved']);

        $encoded = json_encode([$report, (new EmployeeExcelImporter)->plan($employees, $teams)]);
        foreach (['Rahasia-1', 'Rahasia-2', '0000000000000001'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }

    public function test_apply_writes_users_roles_hierarchy_and_teams(): void
    {
        [$employees, $teams] = $this->parsed();

        $importer = new EmployeeExcelImporter(['Teknisi' => 'Technician']);
        $report = $importer->run($employees, $teams, true);
        $this->assertTrue($report['applied']);
        $this->assertSame(['Teknisi' => 'Technician'], $report['roles']['aliased']);

        // EMP901 (import map): username lowercase, password Excel, branch BAL, aktif lagi, achiever.
        $satu = DB::table('users')->find(100);
        $this->assertSame('satu01', $satu->username);
        $this->assertTrue(Hash::check('Rahasia-1', $satu->password));
        $this->assertSame(2, (int) $satu->branch_id);
        $this->assertSame(10, (int) $satu->department_id);
        $this->assertSame('Operational', $satu->department_name);
        $this->assertSame('satu@example.test', $satu->email);
        $this->assertSame('081200000001', $satu->handphone_1);
        $this->assertSame(1, (int) $satu->is_active);
        $this->assertSame(1, (int) $satu->is_commission_achiever);
        $this->assertSame('Admin Cabang', $satu->roles);
        $this->assertSame([5], DB::table('user_roles')->where('user_id', 100)->pluck('role_id')->map(fn ($v) => (int) $v)->all());
        $levels = DB::table('user_access_levels')->where('user_id', 100)->get();
        $this->assertCount(1, $levels);
        $this->assertSame('branch', $levels[0]->access_type);
        $this->assertSame(['allowed_branches' => [2, 4]], json_decode($levels[0]->access_config, true));

        // EMP902 (nik): username bentrok dengan akun test -> tidak diubah; Admin dipertahankan.
        $dua = DB::table('users')->find(101);
        $this->assertSame('fake.dua', $dua->username);
        $this->assertSame('dua01', DB::table('users')->where('id', 102)->value('username'));
        $this->assertTrue(Hash::check('Rahasia-2', $dua->password));
        $this->assertSame(0, (int) $dua->is_commission_achiever);
        $this->assertEqualsCanonicalizing([1, 4], DB::table('user_roles')->where('user_id', 101)->pluck('role_id')->map(fn ($v) => (int) $v)->all());

        // EMP903 dibuat baru, role lewat alias, Tidak Ada -> baris none, jabatan dari kode ADM.
        $tiga = DB::table('users')->where('nik', 'EMP903')->first();
        $this->assertNotNull($tiga);
        $this->assertSame('tiga01', $tiga->username);
        // Pak Hengky 30 Nov 2026: email kosong di Excel tetap kosong (tidak lagi placeholder).
        $this->assertNull($tiga->email);
        $this->assertTrue(Hash::check('Rahasia-3', $tiga->password));
        $this->assertSame('Admin', $tiga->position_name);
        $this->assertSame('Gudang Antah', $tiga->department_name);
        $this->assertNull($tiga->department_id);
        $this->assertSame([2], DB::table('user_roles')->where('user_id', $tiga->id)->pluck('role_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, DB::table('branch_user')->where('user_id', $tiga->id)->where('branch_id', 1)->where('is_primary', 1)->count());
        $this->assertSame(['none'], DB::table('user_access_levels')->where('user_id', $tiga->id)->pluck('access_type')->all());

        // Hirarki EMP902 menunjuk user baru EMP903 + Branch Jakarta (yang aktif, bukan JKP nonaktif).
        $duaLevels = DB::table('user_access_levels')->where('user_id', 101)->get()->keyBy('access_type');
        $this->assertSame(['subordinates' => [(int) $tiga->id]], json_decode($duaLevels['hierarchical']->access_config, true));
        $this->assertSame(['allowed_branches' => [1]], json_decode($duaLevels['branch']->access_config, true));

        // EMP904: role tak dikenal -> tanpa role; peer ke EMP901.
        $empat = DB::table('users')->where('nik', 'EMP904')->first();
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $empat->id)->count());
        $this->assertNull($empat->branch_id);
        $this->assertSame(['peer_users' => [100]], json_decode(DB::table('user_access_levels')->where('user_id', $empat->id)->value('access_config'), true));

        $lima = DB::table('users')->where('nik', 'EMP905')->first();
        $this->assertSame(['company'], DB::table('user_access_levels')->where('user_id', $lima->id)->pluck('access_type')->all());

        // Hirarki user di luar file tidak disentuh.
        $this->assertSame(1, DB::table('user_access_levels')->where('user_id', 103)->count());

        // Team: BLI01 cocok lewat nama (kode TM lama tetap), JKT-X dibuat dengan 2 anggota.
        $this->assertSame('TM202611001', DB::table('teams')->where('id', 50)->value('team_code'));
        $this->assertSame(1, DB::table('team_members')->where('team_id', 50)->count());
        $jkt = DB::table('teams')->where('team_code', 'JKT-X')->first();
        $this->assertSame('JKT-Tiga/Lima', $jkt->team_name);
        $this->assertSame(1, (int) $jkt->branch_office);
        $this->assertEqualsCanonicalizing([(int) $tiga->id, (int) $lima->id], DB::table('team_members')->where('team_id', $jkt->id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());

        // Team baru ber-awalan BLI -> cabang BAL walau anggotanya ber-branch ADS.
        $this->assertSame(2, (int) DB::table('teams')->where('team_code', 'Baru01')->value('branch_office'));

        // Idempoten: jalan kedua tidak menambah apa pun.
        $counts = [DB::table('users')->count(), DB::table('user_roles')->count(), DB::table('user_access_levels')->count(), DB::table('teams')->count(), DB::table('team_members')->count()];
        $second = (new EmployeeExcelImporter(['Teknisi' => 'Technician']))->run($employees, $teams, true);
        $this->assertSame($counts, [DB::table('users')->count(), DB::table('user_roles')->count(), DB::table('user_access_levels')->count(), DB::table('teams')->count(), DB::table('team_members')->count()]);
        $this->assertSame(0, $second['users']['create']);
        $this->assertSame(0, $second['roles']['assigned']);
        $this->assertSame(0, $second['teams']['members_add']);
    }

    public function test_free_conflicting_usernames_and_only_teams(): void
    {
        [$employees, $teams] = $this->parsed();

        (new EmployeeExcelImporter([], true))->run($employees, [], true, 'users');
        $this->assertSame('dua01', DB::table('users')->where('id', 101)->value('username'));
        $this->assertSame('dua01-old102', DB::table('users')->where('id', 102)->value('username'));
        $this->assertSame(1, DB::table('teams')->count());

        $report = (new EmployeeExcelImporter)->run($employees, $teams, true, 'teams');
        $this->assertSame(0, $report['users']['create']);
        $this->assertSame(4, DB::table('teams')->count());
    }

    public function test_adopt_username_matches_reuses_manual_account_for_unmatched_employee(): void
    {
        // Akun manual "empat01" (nik testing) - EMP904 tidak punya user hasil Catalyst.
        DB::table('users')->insert(['id' => 110, 'nik' => 'testing009', 'name' => 'Empat Manual', 'email' => 'empat@example.test',
            'username' => 'empat01', 'password' => Hash::make('x'), 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        [$employees] = $this->parsed();

        $plain = (new EmployeeExcelImporter)->plan($employees, []);
        $this->assertSame(3, $plain['users']['create']);
        $this->assertSame(2, $plain['users']['username_conflicts']); // dua01 + empat01

        $report = (new EmployeeExcelImporter([], false, false, false, true))->run($employees, [], true, 'users');
        $this->assertSame(1, $report['users']['adopted']);
        $this->assertSame(2, $report['users']['create']);
        $this->assertSame('EMP904', DB::table('users')->where('id', 110)->value('nik'));
        $this->assertSame(0, DB::table('users')->where('nik', 'EMP904')->where('id', '!=', 110)->count());
        // Username milik akun Catalyst/karyawan lain (dua01 = akun test 102 tapi EMP902 sudah cocok lewat nik) tidak diadopsi.
        $this->assertSame('testing001', DB::table('users')->where('id', 102)->value('nik'));
    }

    public function test_create_missing_roles_creates_role_once_without_permissions(): void
    {
        [$employees] = $this->parsed();

        $report = (new EmployeeExcelImporter([], false, false, true))->run($employees, [], true, 'users');

        $this->assertSame(['Teknisi' => 1, 'Peran Ajaib' => 1], $report['roles']['to_create']);
        $this->assertSame([], $report['roles']['unknown']);
        $teknisi = DB::table('roles')->where('name', 'Teknisi')->first();
        $this->assertNotNull($teknisi);
        $tiga = DB::table('users')->where('nik', 'EMP903')->value('id');
        $this->assertSame([(int) $teknisi->id], DB::table('user_roles')->where('user_id', $tiga)->pluck('role_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, DB::table('roles')->where('name', 'Peran Ajaib')->count());
    }

    public function test_command_reads_xlsx_dry_run_and_writes_report_without_passwords(): void
    {
        $dir = sys_get_temp_dir().'/emp-import-test-'.uniqid();
        mkdir($dir);
        $file = $dir.'/Employee-test.xlsx';
        $report = $dir.'/report.csv';

        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Employee')->fromArray($this->employeeRows(), null, 'A1', true);
        $book->createSheet()->setTitle('Team')->fromArray($this->teamRows(), null, 'A1', true);
        $book->createSheet()->setTitle('ABAIKAN-TIDAK IMPORT')->fromArray([['EmpNumb', 'Username'], ['EMP777', 'jangan01']], null, 'A1', true);
        (new Xlsx($book))->save($file);

        $this->artisan('users:import-employee-excel', ['file' => $file, '--report' => $report, '--role-map' => ['Teknisi=Technician']])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();

        $this->assertSame(4, DB::table('users')->count());
        $csv = file_get_contents($report);
        $this->assertStringContainsString('satu01', $csv);
        $this->assertStringNotContainsString('jangan01', $csv);
        foreach (['Rahasia-1', 'Rahasia-5', '0000000000000001'] as $secret) {
            $this->assertStringNotContainsString($secret, $csv);
        }

        $this->artisan('users:import-employee-excel', ['file' => $file, '--apply' => true, '--only' => 'users'])->assertSuccessful();
        $this->assertSame(7, DB::table('users')->count());

        @unlink($file);
        @unlink($report);
        @rmdir($dir);
    }
}
