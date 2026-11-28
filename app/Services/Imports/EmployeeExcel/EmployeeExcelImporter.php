<?php

namespace App\Services\Imports\EmployeeExcel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Import user, role, Hirarki Data, Commission Achiever dan Team dari Employee-*.xlsx klien.
 *
 * Dua fase: plan() hanya MEMBACA database dan menyusun rencana; apply() menulis rencana itu.
 * Dry-run = plan() saja, jadi aman dijalankan di production. Password tidak pernah masuk
 * laporan - hanya disimpan di memori sampai di-hash saat apply.
 *
 * Aturan (keputusan 29 Nov 2026, lihat juga laporan dry-run):
 * - Cocokkan user: source_import_maps MsEmployee (EmpNumb) -> users.nik -> username -> email.
 *   Username/email hanya dianggap cocok bila users.nik kosong atau sama dengan EmpNumb.
 * - Role diset PERSIS role dari Excel (users hanya punya satu role - role pertama = role utama),
 *   kecuali role Admin/super_admin yang sudah dimiliki user tetap dipertahankan.
 *   Nama role yang tidak ada di tabel roles TIDAK dibuat; role user dibiarkan dan dilaporkan.
 *   Alias bisa diberikan lewat $roleMap (opsi --role-map="Teknisi=Technician").
 * - Hirarki Data ditulis seperti UI System > Hirarki Data (AccessControlController::setAccessLevel):
 *   semua baris user_access_levels user dihapus lalu dibuat ulang. Kolom Hirarki kosong =
 *   hirarki user tidak disentuh.
 * - Team: dicocokkan per kode (teams.team_code) lalu nama; anggota ditambahkan (tidak dihapus,
 *   kecuali $pruneTeamMembers).
 */
class EmployeeExcelImporter
{
    /** Role yang tidak pernah dicabut dari user yang sudah memilikinya. */
    public const PRESERVED_ROLE_NAMES = ['admin', 'super_admin', 'super admin', 'administrator'];

    public const HIERARCHY_TYPES = [
        'tidak ada' => 'none',
        'none' => 'none',
        'branch' => 'branch',
        'cabang' => 'branch',
        'perusahaan' => 'company',
        'company' => 'company',
        'hirarki' => 'hierarchical',
        'hierarki' => 'hierarchical',
        'hierarchical' => 'hierarchical',
        'peer' => 'peer',
    ];

    /**
     * Awalan nama team ("BLI-ANDRI", "SMG - NIKO") -> kode branch. Awalan yang sama dengan kode
     * branch (BDG, SBY, SMG, ...) tidak perlu didaftarkan di sini.
     */
    public const TEAM_PREFIX_BRANCH_CODES = [
        'JKT' => 'ADS',
        'BLI' => 'BAL',
        'LMP' => 'LPG',
    ];

    /** Placeholder email untuk user baru tanpa email valid - sama dengan import Catalyst. */
    public const PLACEHOLDER_EMAIL_DOMAIN = 'pinkads.internal';

    protected array $report = [];

    /** @var array<string, int> */
    protected array $fileEmpNumbs = [];

    protected array $userPlans = [];

    protected array $teamPlans = [];

    /** @var array<string, int|null> */
    protected array $branchByCode = [];

    protected ?array $branches = null;

    protected ?array $departments = null;

    protected ?array $roles = null;

    /**
     * @param  array<string, string>  $roleMap  nama role Excel => nama role di tabel roles
     */
    public function __construct(
        protected array $roleMap = [],
        protected bool $freeConflictingUsernames = false,
        protected bool $pruneTeamMembers = false,
        protected bool $createMissingRoles = false,
        protected bool $adoptUsernameMatches = false,
        protected ?int $actorId = null,
    ) {
        $this->roleMap = collect($roleMap)
            ->mapWithKeys(fn ($to, $from) => [self::norm($from) => trim((string) $to)])
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $employees  hasil EmployeeExcelReader
     * @param  list<array<string, mixed>>  $teams
     * @param  string|null  $only  null | 'users' | 'teams'
     */
    public function run(array $employees, array $teams, bool $apply, ?string $only = null): array
    {
        $this->plan($employees, $teams, $only);

        if ($apply) {
            DB::transaction(fn () => $this->apply($only));
            $this->report['applied'] = true;
        }

        return $this->report;
    }

    // =====================================================================
    // PLAN (read-only)
    // =====================================================================

    public function plan(array $employees, array $teams, ?string $only = null): array
    {
        $this->report = [
            'applied' => false,
            'only' => $only,
            'users' => [
                'rows' => count($employees),
                'matched' => 0,
                'matched_by' => [],
                'create' => 0,
                'update' => 0,
                'unchanged' => 0,
                'password_set' => 0,
                'username_changed' => 0,
                'username_conflicts' => 0,
                'email_set' => 0,
                'email_conflicts' => 0,
                'reactivated' => 0,
                'achiever_on' => 0,
                'achiever_off' => 0,
                'branch_unresolved' => [],
                'department_unresolved' => [],
                'duplicate_rows' => 0,
                'adopted' => 0,
            ],
            'roles' => [
                'assigned' => 0,
                'unchanged' => 0,
                'by_role' => [],
                'unknown' => [],
                'aliased' => [],
                'to_create' => [],
                'preserved_admin' => 0,
            ],
            'hierarchy' => [
                'users_written' => 0,
                'rows' => 0,
                'by_type' => [],
                'blank_untouched' => 0,
                'unknown_types' => [],
                'unresolved_branches' => [],
                'unresolved_people' => [],
                'ambiguous_people' => [],
            ],
            'teams' => [
                'rows' => count($teams),
                'teams' => 0,
                'matched' => 0,
                'create' => 0,
                'renamed' => 0,
                'members_add' => 0,
                'members_existing' => 0,
                'members_unresolved' => [],
                'members_extra' => 0,
                'members_pruned' => 0,
            ],
            'problems' => [],
            'user_rows' => [],
            'team_rows' => [],
        ];
        $this->userPlans = [];
        $this->fileEmpNumbs = array_flip(array_map(fn ($e) => (string) $e['emp_numb'], $employees));
        $this->teamPlans = [];

        // Dedup per EmpNumb (baris terakhir menang) supaya rencana tidak dobel.
        $byEmp = [];
        foreach ($employees as $employee) {
            if (isset($byEmp[$employee['emp_numb']])) {
                $this->report['users']['duplicate_rows']++;
                $this->problem($employee, 'EmpNumb muncul lebih dari sekali - baris terakhir yang dipakai.');
            }
            $byEmp[$employee['emp_numb']] = $employee;
        }

        if ($only !== 'teams') {
            $this->planUsers(array_values($byEmp));
            $this->planHierarchy();
        } else {
            // Team butuh resolusi EmpNumb -> user tanpa menulis user.
            foreach ($byEmp as $emp => $employee) {
                $this->userPlans[$emp] = ['emp' => $employee, 'user_id' => $this->findUser($employee)['id'] ?? null, 'create' => false];
            }
        }

        if ($only !== 'users') {
            $this->planTeams($teams);
        }

        return $this->report;
    }

    protected function planUsers(array $employees): void
    {
        $usernamesInFile = [];
        $emailsInFile = [];
        $empNumbsInFile = array_flip(array_column($employees, 'emp_numb'));
        $positionByCode = $this->positionNamesByJobTitle($employees);

        foreach ($employees as $employee) {
            $match = $this->findUser($employee);
            $user = $match['user'] ?? null;
            $plan = [
                'emp' => $employee,
                'user_id' => $user->id ?? null,
                'create' => $user === null,
                'match' => $match['by'] ?? 'new',
                'changes' => [],
                'password' => null,
                'role_id' => null,
                'role_name' => null,
                'role_ids' => null,
                'access_levels' => null,
                'free_username_of' => null,
                'problems' => [],
            ];

            if ($user) {
                $this->report['users']['matched']++;
                $this->report['users']['matched_by'][$plan['match']] = ($this->report['users']['matched_by'][$plan['match']] ?? 0) + 1;
            }

            $changes = [];
            $set = function (string $column, $value) use (&$changes, $user) {
                if (! $this->hasColumn('users', $column)) {
                    return;
                }
                if ($user === null || ! property_exists($user, $column) || (string) ($user->{$column} ?? '') !== (string) ($value ?? '')) {
                    $changes[$column] = $value;
                }
            };

            if (($match['by'] ?? null) === 'username_adopt') {
                // Akun manual (nik lain, mis. "testingop001") dipakai sebagai akun karyawan ini.
                $changes['nik'] = $employee['emp_numb'];
                $this->report['users']['adopted']++;
                $this->problem($employee, "Akun '{$user->username}' (id {$user->id}, nik lama ".($user->nik ?: '-').') diadopsi untuk EmpNumb ini (--adopt-username-matches).', $plan);
            }

            if ($employee['name']) {
                $set('name', $employee['name']);
            }

            // --- username ---
            $username = $employee['username'] ? Str::lower($employee['username']) : null;
            if ($username !== null) {
                $owner = DB::table('users')->whereRaw('LOWER(username) = ?', [$username])
                    ->when($user, fn ($q) => $q->where('id', '!=', $user->id))
                    ->first(['id', 'nik', 'username', 'deleted_at']);
                $ownerInFile = $owner && $owner->nik && isset($empNumbsInFile[$owner->nik]);
                if (isset($usernamesInFile[$username])) {
                    $this->conflict($plan, 'username', "Username '{$username}' dipakai baris lain di file - username tidak diubah.");
                } elseif ($owner && $this->freeConflictingUsernames && ! $ownerInFile) {
                    $plan['free_username_of'] = (int) $owner->id;
                    $set('username', $username);
                    $this->problem($employee, "Username '{$username}' dipakai user lain (id {$owner->id}, nik ".($owner->nik ?: '-').') - user itu di-rename (--free-conflicting-usernames).', $plan);
                } elseif ($owner) {
                    $this->conflict($plan, 'username', "Username '{$username}' sudah dipakai user lain (id {$owner->id}, nik ".($owner->nik ?: '-').($owner->deleted_at ? ', terhapus' : '').') - username tidak diubah.');
                } else {
                    $set('username', $username);
                }
                $usernamesInFile[$username] = true;
            }
            if (isset($changes['username']) && $user) {
                $this->report['users']['username_changed']++;
            }
            if ($plan['create'] && ! isset($changes['username'])) {
                $changes['username'] = 'emp'.Str::lower($employee['emp_numb']);
            }

            // --- email ---
            if ($employee['email']) {
                $email = $employee['email'];
                $emailOwner = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])
                    ->when($user, fn ($q) => $q->where('id', '!=', $user->id))
                    ->value('id');
                if ($emailOwner || isset($emailsInFile[$email])) {
                    $this->conflict($plan, 'email', "Email ({$this->maskEmail($email)}) sudah dipakai user lain - email tidak diubah.");
                } else {
                    $before = count($changes);
                    $set('email', $email);
                    if (count($changes) > $before) {
                        $this->report['users']['email_set']++;
                    }
                }
                $emailsInFile[$email] = true;
            }
            if ($plan['create'] && ! isset($changes['email'])) {
                $changes['email'] = 'emp'.Str::lower($employee['emp_numb']).'@'.self::PLACEHOLDER_EMAIL_DOMAIN;
            }

            // --- password (tidak pernah dilaporkan) ---
            if ($employee['password'] !== null) {
                $plan['password'] = $employee['password'];
                $this->report['users']['password_set']++;
            } elseif ($plan['create']) {
                $this->problem($employee, 'Password kosong - user baru diberi password acak (tidak bisa login sebelum direset).', $plan);
            }

            // --- branch ---
            if ($employee['branch_code']) {
                $branchId = $this->branchIdByCode($employee['branch_code']);
                if ($branchId) {
                    $set('branch_id', $branchId);
                    if ($plan['create']) {
                        $set('branch_name', $this->branchList()[$branchId]->name ?? null);
                    }
                } else {
                    $this->bump('users', 'branch_unresolved', $employee['branch_code']);
                    $this->problem($employee, "Branch '{$employee['branch_code']}' tidak ditemukan - branch tidak diubah.", $plan);
                }
            }

            // --- department ---
            if ($employee['dept_name']) {
                $department = $this->departmentByName($employee['dept_name']);
                if ($department) {
                    $set('department_id', $department->id);
                    $set('department_name', $department->name);
                } else {
                    $this->bump('users', 'department_unresolved', $employee['dept_name']);
                    $set('department_name', $employee['dept_name']);
                }
            }

            // --- job title: kode Catalyst (ADM/TCH) -> nama jabatan; hanya mengisi yang kosong ---
            if ($employee['job_title'] && blank($user->position_name ?? null)) {
                $positionName = $positionByCode[Str::upper($employee['job_title'])] ?? null;
                if ($positionName) {
                    $changes['position_name'] = $positionName;
                }
            }

            if ($employee['handphone']) {
                $set('handphone_1', $employee['handphone']);
            }

            // --- aktif & commission achiever ---
            if ($user && ! (bool) ($user->is_active ?? true)) {
                $this->report['users']['reactivated']++;
            }
            $set('is_active', 1);
            if ($this->hasColumn('users', 'is_commission_achiever')) {
                $current = (bool) ($user->is_commission_achiever ?? false);
                if ($employee['achiever'] !== $current || $user === null) {
                    $changes['is_commission_achiever'] = $employee['achiever'] ? 1 : 0;
                    if ($employee['achiever'] && ! $current) {
                        $this->report['users']['achiever_on']++;
                    } elseif (! $employee['achiever'] && $current) {
                        $this->report['users']['achiever_off']++;
                    }
                }
            }

            // --- role ---
            $this->planRole($plan, $user);

            $plan['changes'] = $changes;
            if ($plan['create']) {
                $this->report['users']['create']++;
            } elseif ($changes !== [] || $plan['password'] !== null) {
                $this->report['users']['update']++;
            } else {
                $this->report['users']['unchanged']++;
            }

            $this->userPlans[$employee['emp_numb']] = $plan;
        }
    }

    protected function planRole(array &$plan, ?object $user): void
    {
        $roleName = $plan['emp']['role'];
        if ($roleName === null) {
            return;
        }

        $resolvedName = $this->roleMap[self::norm($roleName)] ?? $roleName;
        $role = $this->roleByName($resolvedName);
        if (! $role && $this->createMissingRoles) {
            // --create-missing-roles: role dibuat TANPA izin (atur di Master Role sesudahnya).
            $this->bump('roles', 'to_create', $resolvedName);
            $role = (object) ['id' => 'new-role:'.$resolvedName, 'name' => $resolvedName];
        } elseif (! $role) {
            $this->bump('roles', 'unknown', $roleName);
            $this->problem($plan['emp'], "Role '{$roleName}' tidak ada di tabel roles - role user tidak diubah.", $plan);

            return;
        }
        if (self::norm($resolvedName) !== self::norm($roleName)) {
            $this->report['roles']['aliased'][$roleName] = $role->name;
        }
        $roleId = is_string($role->id) ? $role->id : (int) $role->id;

        $currentIds = $user
            ? DB::table('user_roles')->where('user_id', $user->id)->orderBy('id')->pluck('role_id')->map(fn ($id) => (int) $id)->all()
            : [];
        $preserved = [];
        foreach ($currentIds as $id) {
            $current = $this->roleList()[$id] ?? null;
            if ($current && $id !== $roleId && in_array(self::norm($current->name), self::PRESERVED_ROLE_NAMES, true)) {
                $preserved[] = $id;
            }
        }
        if ($preserved !== []) {
            $this->report['roles']['preserved_admin']++;
        }

        $target = array_values(array_unique(array_merge([$roleId], $preserved)));
        $plan['role_id'] = $roleId;
        $plan['role_name'] = $role->name;
        $this->report['roles']['by_role'][$role->name] = ($this->report['roles']['by_role'][$role->name] ?? 0) + 1;

        $sortedCurrent = $currentIds;
        $sortedTarget = $target;
        sort($sortedCurrent);
        sort($sortedTarget);
        $primaryOk = ($currentIds[0] ?? null) === $roleId;
        $columnOk = $user && property_exists($user, 'roles') ? (string) ($user->roles ?? '') === $role->name : true;
        if ($sortedCurrent === $sortedTarget && $primaryOk && $columnOk) {
            $this->report['roles']['unchanged']++;

            return;
        }

        $plan['role_ids'] = $target;
        $this->report['roles']['assigned']++;
    }

    protected function planHierarchy(): void
    {
        foreach ($this->userPlans as &$plan) {
            $entries = $plan['emp']['hierarchy'] ?? [];
            if ($entries === []) {
                $this->report['hierarchy']['blank_untouched']++;

                continue;
            }

            $levels = [];
            foreach ($entries as $entry) {
                $type = self::HIERARCHY_TYPES[self::norm($entry['type'])] ?? null;
                if ($type === null) {
                    $this->bump('hierarchy', 'unknown_types', $entry['type']);
                    $this->problem($plan['emp'], "Tipe Hirarki '{$entry['type']}' tidak dikenal - dilewati.", $plan);

                    continue;
                }

                $config = $levels[$type] ?? [];
                if ($type === 'branch') {
                    foreach ($entry['values'] as $value) {
                        $branchId = $this->branchIdByName($value);
                        if ($branchId) {
                            $config['allowed_branches'][] = $branchId;
                        } else {
                            $this->bump('hierarchy', 'unresolved_branches', $value);
                            $this->problem($plan['emp'], "Cabang Hirarki '{$value}' tidak ditemukan.", $plan);
                        }
                    }
                    $config['allowed_branches'] = array_values(array_unique($config['allowed_branches'] ?? []));
                } elseif ($type === 'hierarchical' || $type === 'peer') {
                    $key = $type === 'hierarchical' ? 'subordinates' : 'peer_users';
                    foreach ($entry['values'] as $value) {
                        $ref = $this->resolvePerson($value, $plan);
                        if ($ref !== null) {
                            $config[$key][] = $ref;
                        }
                    }
                    $config[$key] = array_values(array_unique($config[$key] ?? []));
                }
                $levels[$type] = $config;
            }

            if ($levels === []) {
                continue;
            }

            // Branch tanpa satu cabang pun yang terbaca justru berarti "cabang user sendiri"
            // (explicitAccessBranchIds) - jangan tulis, laporkan saja.
            if (isset($levels['branch']) && ($levels['branch']['allowed_branches'] ?? []) === []) {
                unset($levels['branch']);
                $this->problem($plan['emp'], 'Hirarki Branch tanpa cabang yang valid - baris Branch tidak ditulis.', $plan);
            }

            $plan['access_levels'] = $levels;
            $this->report['hierarchy']['users_written']++;
            foreach (array_keys($levels) as $type) {
                $this->report['hierarchy']['rows']++;
                $this->report['hierarchy']['by_type'][$type] = ($this->report['hierarchy']['by_type'][$type] ?? 0) + 1;
            }
        }
        unset($plan);
    }

    /**
     * Nama karyawan di kolom Hirarki/Peer -> user id (atau "new:EMPNUMB" bila user baru).
     * Dicari di nama karyawan file dulu, lalu users.name aktif.
     */
    protected function resolvePerson(string $name, array $plan): int|string|null
    {
        $needle = self::norm($name);
        $hits = [];
        foreach ($this->userPlans as $emp => $other) {
            if (self::norm($other['emp']['name'] ?? '') === $needle) {
                $hits[] = $other['user_id'] ?? 'new:'.$emp;
            }
        }
        if ($hits === []) {
            $hits = DB::table('users')->whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(name)) = ?', [$needle])
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        $hits = array_values(array_unique($hits));

        if (count($hits) === 1) {
            return $hits[0];
        }
        if ($hits === []) {
            $this->bump('hierarchy', 'unresolved_people', $name);
            $this->problem($plan['emp'], "Nama '{$name}' di Hirarki tidak ditemukan sebagai user.", $plan);
        } else {
            $this->bump('hierarchy', 'ambiguous_people', $name);
            $this->problem($plan['emp'], "Nama '{$name}' di Hirarki cocok dengan ".count($hits).' user - dilewati.', $plan);
        }

        return null;
    }

    protected function planTeams(array $teamRows): void
    {
        $grouped = [];
        foreach ($teamRows as $row) {
            $key = self::norm($row['team_code']);
            $grouped[$key] ??= ['code' => $row['team_code'], 'name' => $row['team_name'], 'rows' => []];
            $grouped[$key]['rows'][] = $row;
        }

        foreach ($grouped as $group) {
            $this->report['teams']['teams']++;
            $team = DB::table('teams')->whereNull('deleted_at')->whereRaw('LOWER(team_code) = ?', [self::norm($group['code'])])->first()
                ?? DB::table('teams')->whereNull('deleted_at')->whereRaw('LOWER(TRIM(team_name)) = ?', [self::norm($group['name'])])->first();

            $plan = [
                'code' => $group['code'],
                'name' => $group['name'],
                'team_id' => $team->id ?? null,
                'create' => $team === null,
                'rename' => false,
                'branch_id' => $team->branch_office ?? null,
                'add' => [],
                'prune' => [],
                'problems' => [],
            ];

            if ($team) {
                $this->report['teams']['matched']++;
                if (trim((string) $team->team_name) !== $group['name']) {
                    $nameTaken = DB::table('teams')->whereNull('deleted_at')->where('id', '!=', $team->id)
                        ->whereRaw('LOWER(TRIM(team_name)) = ?', [self::norm($group['name'])])->exists();
                    if (! $nameTaken) {
                        $plan['rename'] = true;
                        $this->report['teams']['renamed']++;
                    }
                }
            } else {
                $this->report['teams']['create']++;
                if (DB::table('teams')->whereRaw('LOWER(team_code) = ?', [self::norm($group['code'])])->exists()) {
                    $plan['problems'][] = "Kode team '{$group['code']}' dipakai team yang sudah dihapus - dibuat dengan kode berakhiran -2.";
                    $plan['code'] = $group['code'].'-2';
                }
            }

            $memberRefs = [];
            foreach ($group['rows'] as $row) {
                $ref = $this->resolveEmpNumb($row['emp_numb']);
                if ($ref === null) {
                    $this->report['teams']['members_unresolved'][] = $group['code'].':'.($row['emp_numb'] ?? '-');
                    $plan['problems'][] = 'EmpNumb '.($row['emp_numb'] ?? '-').' tidak ditemukan sebagai user.';

                    continue;
                }
                $memberRefs[] = $ref;
                if (! $plan['branch_id']) {
                    $plan['branch_id'] = $this->branchOfRef($ref);
                }
            }
            $memberRefs = array_values(array_unique($memberRefs));
            // Team baru: cabang dari awalan nama team (wilayah operasinya) bila dikenali; kalau
            // tidak, cabang anggota pertama (sudah diisi di atas), lalu head office.
            if ($plan['create'] && ($prefixBranch = $this->branchIdFromTeamName($group['name']))) {
                if ($plan['branch_id'] && $plan['branch_id'] !== $prefixBranch) {
                    $plan['problems'][] = 'Cabang dari nama team berbeda dengan cabang anggota (branch '.$plan['branch_id'].') - dipakai cabang dari nama team.';
                }
                $plan['branch_id'] = $prefixBranch;
            }
            if (! $plan['branch_id']) {
                $plan['branch_id'] = $this->headOfficeBranchId();
                $plan['problems'][] = 'Cabang team tidak bisa ditentukan dari anggota - dipakai head office.';
            }

            $existing = $team
                ? DB::table('team_members')->where('team_id', $team->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all()
                : [];
            foreach ($memberRefs as $ref) {
                if (is_int($ref) && in_array($ref, $existing, true)) {
                    $this->report['teams']['members_existing']++;
                } else {
                    $plan['add'][] = $ref;
                    $this->report['teams']['members_add']++;
                }
            }
            $extra = array_values(array_diff($existing, array_filter($memberRefs, 'is_int')));
            $this->report['teams']['members_extra'] += count($extra);
            if ($this->pruneTeamMembers) {
                $plan['prune'] = $extra;
                $this->report['teams']['members_pruned'] += count($extra);
            }

            $this->teamPlans[] = $plan;
            $this->report['team_rows'][] = [
                'team_code' => $plan['code'],
                'team_name' => $plan['name'],
                'action' => $plan['create'] ? 'create' : ($plan['rename'] ? 'rename' : 'match'),
                'team_id' => $plan['team_id'],
                'branch_id' => $plan['branch_id'],
                'members_add' => count($plan['add']),
                'members_extra' => count($extra),
                'problems' => implode(' | ', $plan['problems']),
            ];
        }
    }

    // =====================================================================
    // APPLY
    // =====================================================================

    protected function apply(?string $only): void
    {
        $now = now();
        $resolved = []; // emp_numb => user id

        if ($only !== 'teams') {
            foreach ($this->userPlans as $emp => $plan) {
                $changes = $plan['changes'];
                if ($plan['password'] !== null) {
                    $currentHash = $plan['user_id'] ? DB::table('users')->where('id', $plan['user_id'])->value('password') : null;
                    if (! $currentHash || ! $this->passwordMatches($plan['password'], $currentHash)) {
                        $changes['password'] = Hash::make($plan['password']);
                    }
                }

                if ($plan['free_username_of']) {
                    $other = DB::table('users')->where('id', $plan['free_username_of'])->first(['id', 'username']);
                    DB::table('users')->where('id', $other->id)->update([
                        'username' => Str::limit($other->username, 40, '').'-old'.$other->id,
                        'updated_at' => $now,
                    ]);
                }

                if ($plan['role_id'] && Schema::hasColumn('users', 'roles')) {
                    $changes['roles'] = $plan['role_name'];
                }

                if ($plan['create']) {
                    $changes['nik'] = $plan['emp']['emp_numb'];
                    $changes['password'] ??= Hash::make(Str::random(64));
                    if (Schema::hasColumn('users', 'data_restriction')) {
                        $changes['data_restriction'] = 'none'; // sama dengan user hasil import Catalyst
                    }
                    $changes['created_at'] = $now;
                    $changes['updated_at'] = $now;
                    if ($this->actorId && Schema::hasColumn('users', 'created_by')) {
                        $changes['created_by'] = $this->actorId;
                    }
                    $userId = (int) DB::table('users')->insertGetId($this->onlyExistingColumns('users', $changes));

                    if (($changes['branch_id'] ?? null) && Schema::hasTable('branch_user')) {
                        DB::table('branch_user')->insert($this->onlyExistingColumns('branch_user', [
                            'user_id' => $userId,
                            'branch_id' => $changes['branch_id'],
                            'is_primary' => true,
                            'created_by' => $this->actorId,
                            'updated_by' => $this->actorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]));
                    }
                } else {
                    $userId = (int) $plan['user_id'];
                    if ($changes !== []) {
                        $changes['updated_at'] = $now;
                        if ($this->actorId && Schema::hasColumn('users', 'updated_by')) {
                            $changes['updated_by'] = $this->actorId;
                        }
                        DB::table('users')->where('id', $userId)->update($this->onlyExistingColumns('users', $changes));
                    }
                }
                $resolved[$emp] = $userId;
                $this->userPlans[$emp]['user_id'] = $userId;

                if ($plan['role_ids'] !== null) {
                    DB::table('user_roles')->where('user_id', $userId)->delete();
                    foreach (array_map(fn ($id) => $this->resolveRoleId($id, $now), $plan['role_ids']) as $roleId) {
                        DB::table('user_roles')->insert([
                            'user_id' => $userId,
                            'role_id' => $roleId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }

            foreach ($this->userPlans as $emp => $plan) {
                if ($plan['access_levels'] === null) {
                    continue;
                }
                $userId = $resolved[$emp];
                DB::table('user_access_levels')->where('user_id', $userId)->delete();
                foreach ($plan['access_levels'] as $type => $config) {
                    foreach (['subordinates', 'peer_users'] as $key) {
                        if (isset($config[$key])) {
                            $config[$key] = array_values(array_filter(array_map(
                                fn ($ref) => is_int($ref) ? $ref : ($resolved[substr((string) $ref, 4)] ?? null),
                                $config[$key]
                            )));
                        }
                    }
                    DB::table('user_access_levels')->insert([
                        'user_id' => $userId,
                        'access_type' => $type,
                        'access_config' => json_encode($config === [] ? [] : $config),
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        if ($only !== 'users') {
            foreach ($this->teamPlans as $plan) {
                if ($plan['create']) {
                    $teamId = (int) DB::table('teams')->insertGetId($this->onlyExistingColumns('teams', [
                        'team_code' => $plan['code'],
                        'team_name' => $plan['name'],
                        'branch_office' => $plan['branch_id'],
                        'active_status' => 1,
                        'created_by' => $this->actorId,
                        'updated_by' => $this->actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                } else {
                    $teamId = (int) $plan['team_id'];
                    if ($plan['rename']) {
                        DB::table('teams')->where('id', $teamId)->update(['team_name' => $plan['name'], 'updated_at' => $now]);
                    }
                }

                foreach ($plan['add'] as $ref) {
                    $userId = is_int($ref) ? $ref : ($resolved[substr((string) $ref, 4)] ?? null);
                    if (! $userId || DB::table('team_members')->where('team_id', $teamId)->where('user_id', $userId)->exists()) {
                        continue;
                    }
                    DB::table('team_members')->insert($this->onlyExistingColumns('team_members', [
                        'team_id' => $teamId,
                        'user_id' => $userId,
                        'is_active' => 1,
                        'joined_date' => $now->toDateString(),
                        'created_by' => $this->actorId,
                        'updated_by' => $this->actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                }
                if ($plan['prune'] !== []) {
                    DB::table('team_members')->where('team_id', $teamId)->whereIn('user_id', $plan['prune'])->delete();
                }
            }
        }
    }

    // =====================================================================
    // Lookups
    // =====================================================================

    protected array $createdRoleIds = [];

    protected function resolveRoleId(int|string $id, $now): int
    {
        if (is_int($id)) {
            return $id;
        }
        $name = substr($id, strlen('new-role:'));

        return $this->createdRoleIds[$name] ??= (int) DB::table('roles')->insertGetId($this->onlyExistingColumns('roles', [
            'name' => $name,
            'description' => 'Dibuat import Employee Excel '.$now->toDateString().' - atur izinnya di Master Role.',
            'is_active' => 1,
            'system_reserved' => 0,
            'created_by' => $this->actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]));
    }

    /** @return array{user?: object, id?: int, by?: string} */
    protected function findUser(array $employee): array
    {
        $emp = $employee['emp_numb'];

        if (Schema::hasTable('source_import_maps')) {
            $mappedId = DB::table('source_import_maps')
                ->where('source_system', 'catalyst')
                ->where('source_table', 'MsEmployee')
                ->where('source_key', $emp)
                ->where('target_table', 'users')
                ->value('target_id');
            if ($mappedId && ($user = DB::table('users')->where('id', $mappedId)->whereNull('deleted_at')->first())) {
                return ['user' => $user, 'id' => (int) $user->id, 'by' => 'import_map'];
            }
        }

        $user = DB::table('users')->where('nik', $emp)->whereNull('deleted_at')->orderBy('id')->first();
        if ($user) {
            return ['user' => $user, 'id' => (int) $user->id, 'by' => 'nik'];
        }

        $sameOrEmptyNik = fn ($q) => $q->where(fn ($w) => $w->whereNull('nik')->orWhere('nik', '')->orWhere('nik', $emp));

        if ($employee['username']) {
            $user = DB::table('users')->whereNull('deleted_at')
                ->whereRaw('LOWER(username) = ?', [Str::lower($employee['username'])])
                ->where($sameOrEmptyNik)->first();
            if ($user) {
                return ['user' => $user, 'id' => (int) $user->id, 'by' => 'username'];
            }

            if ($this->adoptUsernameMatches) {
                $user = DB::table('users')->whereNull('deleted_at')
                    ->whereRaw('LOWER(username) = ?', [Str::lower($employee['username'])])
                    ->first();
                $nikIsCatalystEmployee = $user && $user->nik && Schema::hasTable('source_import_maps')
                    && DB::table('source_import_maps')->where('source_system', 'catalyst')->where('source_table', 'MsEmployee')
                        ->where('source_key', $user->nik)->where('target_table', 'users')->exists();
                if ($user && ! isset($this->fileEmpNumbs[(string) $user->nik]) && ! $nikIsCatalystEmployee) {
                    return ['user' => $user, 'id' => (int) $user->id, 'by' => 'username_adopt'];
                }
            }
        }

        if ($employee['email']) {
            $user = DB::table('users')->whereNull('deleted_at')
                ->whereRaw('LOWER(email) = ?', [$employee['email']])
                ->where($sameOrEmptyNik)->first();
            if ($user) {
                return ['user' => $user, 'id' => (int) $user->id, 'by' => 'email'];
            }
        }

        return [];
    }

    protected function resolveEmpNumb(?string $emp): int|string|null
    {
        if ($emp === null) {
            return null;
        }
        if (isset($this->userPlans[$emp])) {
            return $this->userPlans[$emp]['user_id'] ?? ($this->userPlans[$emp]['create'] ? 'new:'.$emp : null);
        }

        return $this->findUser(['emp_numb' => $emp, 'username' => null, 'email' => null])['id'] ?? null;
    }

    protected function branchOfRef(int|string $ref): ?int
    {
        if (is_string($ref)) {
            $code = $this->userPlans[substr($ref, 4)]['emp']['branch_code'] ?? null;

            return $code ? $this->branchIdByCode($code) : null;
        }

        $id = DB::table('users')->where('id', $ref)->value('branch_id');

        return $id ? (int) $id : null;
    }

    /** Kode branch Catalyst (ADS/SBY) -> branches.id via source_import_maps lalu branches.code. */
    protected function branchIdByCode(string $code): ?int
    {
        $key = Str::upper($code);
        if (array_key_exists($key, $this->branchByCode)) {
            return $this->branchByCode[$key];
        }

        $id = null;
        if (Schema::hasTable('source_import_maps')) {
            $id = DB::table('source_import_maps')->where('source_system', 'catalyst')
                ->where('source_table', 'MsBranch')->where('target_table', 'branches')
                ->where('source_key', $code)->value('target_id');
            $id = $id && isset($this->branchList()[(int) $id]) ? (int) $id : null;
        }
        if (! $id) {
            foreach ($this->branchList() as $branch) {
                if (Str::upper(trim((string) ($branch->code ?? ''))) === $key) {
                    $id = (int) $branch->id;
                    if ((bool) ($branch->is_active ?? true)) {
                        break;
                    }
                }
            }
        }

        return $this->branchByCode[$key] = $id;
    }

    /** Nama cabang di kolom Hirarki ("Bali", "DIY") -> branches.id; cabang aktif didahulukan. */
    protected function branchIdByName(string $name): ?int
    {
        $needle = self::norm($name);
        $byName = null;
        $byCode = null;
        foreach ($this->branchList() as $branch) {
            $active = (bool) ($branch->is_active ?? true);
            if (self::norm($branch->name) === $needle && ($byName === null || $active)) {
                $byName = $active ? (int) $branch->id : ($byName ?? (int) $branch->id);
                if ($active) {
                    break;
                }
            }
        }
        if ($byName) {
            return $byName;
        }
        foreach ($this->branchList() as $branch) {
            if (self::norm((string) ($branch->code ?? '')) === $needle) {
                $byCode = (int) $branch->id;
                break;
            }
        }

        return $byCode;
    }

    protected function branchIdFromTeamName(string $teamName): ?int
    {
        if (! preg_match('/^([A-Za-z]{2,5})\s*[-_]/', trim($teamName), $m)) {
            return null;
        }
        $prefix = Str::upper($m[1]);
        $code = self::TEAM_PREFIX_BRANCH_CODES[$prefix] ?? $prefix;
        $id = $this->branchIdByCode($code);

        return $id && (bool) ($this->branchList()[$id]->is_active ?? true) ? $id : null;
    }

    protected function headOfficeBranchId(): ?int
    {
        foreach ($this->branchList() as $branch) {
            if ((bool) ($branch->is_head_office ?? false)) {
                return (int) $branch->id;
            }
        }

        return $this->branchIdByCode('ADS');
    }

    protected function branchList(): array
    {
        if ($this->branches === null) {
            $this->branches = DB::table('branches')->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id')->all();
        }

        return $this->branches;
    }

    protected function departmentByName(string $name): ?object
    {
        if ($this->departments === null) {
            $query = DB::table('departments');
            if (Schema::hasColumn('departments', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $this->departments = $query->orderBy('id')->get()->all();
        }
        foreach ($this->departments as $department) {
            if (self::norm($department->name) === self::norm($name)) {
                return $department;
            }
        }

        return null;
    }

    protected function roleList(): array
    {
        if ($this->roles === null) {
            $query = DB::table('roles');
            if (Schema::hasColumn('roles', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $this->roles = $query->orderBy('id')->get()->keyBy('id')->all();
        }

        return $this->roles;
    }

    /** Persis dulu, lalu tanpa beda huruf besar/kecil & spasi. Role aktif didahulukan. */
    protected function roleByName(string $name): ?object
    {
        $candidates = [];
        foreach ($this->roleList() as $role) {
            if ($role->name === $name) {
                $candidates[0][] = $role;
            } elseif (self::norm($role->name) === self::norm($name)) {
                $candidates[1][] = $role;
            }
        }
        ksort($candidates);
        foreach ($candidates as $group) {
            usort($group, fn ($a, $b) => ((int) ! ($a->is_active ?? true)) <=> ((int) ! ($b->is_active ?? true)) ?: $a->id <=> $b->id);

            return $group[0];
        }

        return null;
    }

    /**
     * Kode JobTitle (ADM/TCH) tidak punya nama di file; nama jabatannya diambil dari user lain
     * di file yang position_name-nya sudah diisi import Catalyst (MsJobTitle.JobTtlName).
     */
    protected function positionNamesByJobTitle(array $employees): array
    {
        $votes = [];
        foreach ($employees as $employee) {
            if (! $employee['job_title']) {
                continue;
            }
            $user = $this->findUser($employee)['user'] ?? null;
            $position = trim((string) ($user->position_name ?? ''));
            if ($position !== '') {
                $code = Str::upper($employee['job_title']);
                $votes[$code][$position] = ($votes[$code][$position] ?? 0) + 1;
            }
        }

        return collect($votes)->map(function ($counts) {
            arsort($counts);

            return array_key_first($counts);
        })->all();
    }

    protected function passwordMatches(string $plain, string $hash): bool
    {
        try {
            return Hash::check($plain, $hash);
        } catch (\Throwable) {
            return false; // hash lama non-bcrypt
        }
    }

    protected array $columnCache = [];

    protected function hasColumn(string $table, string $column): bool
    {
        $this->columnCache[$table] ??= array_flip(Schema::getColumnListing($table));

        return isset($this->columnCache[$table][$column]);
    }

    protected function onlyExistingColumns(string $table, array $values): array
    {
        $this->columnCache[$table] ??= array_flip(Schema::getColumnListing($table));

        return array_intersect_key($values, $this->columnCache[$table]);
    }

    // =====================================================================
    // Reporting
    // =====================================================================

    protected function conflict(array &$plan, string $field, string $message): void
    {
        $this->report['users'][$field.'_conflicts']++;
        $this->problem($plan['emp'], $message, $plan);
    }

    protected function problem(array $employee, string $message, ?array &$plan = null): void
    {
        $this->report['problems'][] = [
            'row' => $employee['row'] ?? null,
            'emp_numb' => $employee['emp_numb'] ?? null,
            'username' => $employee['username'] ?? null,
            'message' => $message,
        ];
        if ($plan !== null) {
            $plan['problems'][] = $message;
        }
    }

    protected function bump(string $section, string $key, string $value): void
    {
        $this->report[$section][$key][$value] = ($this->report[$section][$key][$value] ?? 0) + 1;
    }

    protected function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }

    /**
     * Baris laporan per user - TANPA password, NIK KTP, NPWP. Kolom changed hanya berisi nama
     * kolom yang berubah.
     *
     * @return list<array<string, mixed>>
     */
    public function userRows(): array
    {
        $rows = [];
        foreach ($this->userPlans as $emp => $plan) {
            $levels = $plan['access_levels'] ?? null;
            $rows[] = [
                'row' => $plan['emp']['row'] ?? null,
                'emp_numb' => $emp,
                'username' => isset($plan['emp']['username']) ? Str::lower($plan['emp']['username']) : null,
                'name' => $plan['emp']['name'] ?? null,
                'action' => ($plan['create'] ?? false) ? 'create' : ((($plan['changes'] ?? []) !== [] || ($plan['password'] ?? null) !== null) ? 'update' : 'unchanged'),
                'matched_by' => $plan['match'] ?? null,
                'user_id' => is_int($plan['user_id'] ?? null) ? $plan['user_id'] : null,
                'changed_columns' => implode(' ', array_keys($plan['changes'] ?? [])).(($plan['password'] ?? null) !== null ? ' password' : ''),
                'excel_role' => $plan['emp']['role'] ?? null,
                'role' => $plan['role_name'] ?? null,
                'role_changed' => ($plan['role_ids'] ?? null) !== null ? 'yes' : 'no',
                'hierarchy' => $levels === null ? '(tidak disentuh)' : collect($levels)->map(function ($config, $type) {
                    $ids = $config['allowed_branches'] ?? $config['subordinates'] ?? $config['peer_users'] ?? null;

                    return $ids === null ? $type : $type.'['.implode(',', $ids).']';
                })->implode(' + '),
                'achiever' => ($plan['emp']['achiever'] ?? false) ? 'Y' : '',
                'problems' => implode(' | ', $plan['problems'] ?? []),
            ];
        }

        return $rows;
    }

    public static function norm(?string $value): string
    {
        return Str::lower(trim(preg_replace('/\s+/u', ' ', (string) $value)));
    }
}
