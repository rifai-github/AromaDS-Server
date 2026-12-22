<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Models\JobAdvice;
use App\Models\JobSchedule;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 3 Sep 2026, job 725 SBY-NR/26-08/0004 (Complain, "With Materials" = No): "saya coba
 * mulai pekerjaan via APK tidak bisa karena minta masukan SN, saya coba masukan SN yang
 * sudah terpasang, tidak bisa" - the technician had to finish the job from the web instead.
 *
 * A no-material Complain has no MaterialIssue / InventoryIssuing at all, so Step 1 of
 * validateSerialNumber() (match against verified materials) can never succeed. The Unit On
 * Wall fallback that would have matched the installed SN was gated on isServiceLikeJob(),
 * which deliberately excludes `complain` - so every scan died on the final 404 "Serial
 * number tidak terdaftar untuk job ini" (live log: SN DW300W2606017, active on the wall in
 * the job's own room).
 *
 * The scoping is the load-bearing part of these tests: Complain may read Unit On Wall
 * because it is sent to an already-installed unit, but Install must keep failing without
 * verified material, and the customer/building/room checks must keep rejecting a SN that
 * belongs somewhere else.
 */
class ComplainSerialNumberUnitOnWallTest extends TestCase
{
    private const CUSTOMER_ID = 10;

    private const BUILDING_ID = 206;

    private const ROOM_ID = 13266;

    private const SIBLING_ROOM_ID = 13267;

    private const PRODUCT_ID = 31;

    private const SERIAL = 'DW300W2606017';

    private const SIBLING_SERIAL = 'DW300W2606099';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->foreignId('update_by_1')->nullable();
            $table->timestamp('update_at_1')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('team_name')->nullable();
            $table->foreignId('team_head_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('nama_gedung')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->string('type')->nullable();
            $table->boolean('with_materials')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('quotation_room_id')->nullable();
            $table->string('room_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotation_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->date('schedule_date')->nullable();
            $table->boolean('material_checked')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_assign_material_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_assign_schedule_id')->nullable();
            $table->foreignId('material_issue_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('material_issues', function (Blueprint $table) {
            $table->id();
            $table->string('issue_number')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_schedule_room_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Dibaca validateSerialNumber (unit yang sudah selesai tak bisa discan ulang, 16 Des 2026).
        Schema::create('job_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_schedule_unit_id')->nullable();
            $table->string('photo_type')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('job_schedule_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_advice_room_id')->nullable();
            $table->string('mac')->nullable();
            $table->timestamps();
        });

        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('is_unit')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('warehouse_code')->nullable();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('condition_status')->nullable();
            $table->string('location_type')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('inventory_receiving_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('product_id')->nullable();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('room_name')->nullable();
            $table->string('building_name')->nullable();
            $table->string('product_name')->nullable();
            $table->string('status')->nullable();
            // Kolom skema asli yang dipakai saat SN unit lama dicatat dari input teknisi.
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('rental_id')->nullable();
            $table->string('company_name')->nullable();
            $table->string('rental_name')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuings', function (Blueprint $table) {
            $table->id();
            $table->string('issuing_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_issuing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_issuing_id')->nullable();
            $table->string('room_name')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('serial_number_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'inventory_issuing_items',
            'inventory_issuings',
            'unit_on_walls',
            'serial_numbers',
            'warehouses',
            'branches',
            'master_products',
            'product_types',
            'job_schedule_units',
            'job_photos',
            'job_schedule_room_assignments',
            'job_schedule_rooms',
            'material_issues',
            'job_assign_material_issues',
            'job_assign_schedules',
            'job_schedules',
            'quotation_rooms',
            'contract_rooms',
            'job_advice_rooms',
            'job_advices',
            'master_rooms',
            'buildings',
            'customers',
            'team_members',
            'teams',
            'user_roles',
            'roles',
            'user_permission',
            'permissions',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    /**
     * A Complain job exactly like QA's: no material issue anywhere, one room, and the unit
     * the technician is being sent to already active on the wall in that room.
     */
    private function seedNoMaterialFixture(string $jobType = 'complain'): JobSchedule
    {
        DB::table('customers')->insert([
            'id' => self::CUSTOMER_ID, 'customer_name' => 'PT Jayadi', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('buildings')->insert([
            'id' => self::BUILDING_ID, 'nama_gedung' => 'Gedung Jayadi', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('master_rooms')->insert([
            'id' => self::ROOM_ID,
            'building_id' => self::BUILDING_ID,
            'room_name' => 'Ruang Extra',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_types')->insert([
            'id' => 1, 'name' => 'Diffuser', 'is_unit' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('master_products')->insert([
            'id' => self::PRODUCT_ID,
            'product_type_id' => 1,
            'name' => 'Diffuser W300 White',
            'sku' => 'ADW300',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::create(['name' => 'Test Teknisi', 'email' => 'teknisi@test.local']);
        $teamId = DB::table('teams')->insertGetId([
            'team_name' => 'Tim Teknisi', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('team_members')->insert([
            'team_id' => $teamId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $jobAdvice = JobAdvice::create([
            'customer_id' => self::CUSTOMER_ID,
            'type' => $jobType,
            'with_materials' => false,
        ]);

        DB::table('job_advice_rooms')->insert([
            'job_advice_id' => $jobAdvice->id,
            'room_id' => self::ROOM_ID,
            'room_name' => 'Ruang Extra',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $job = JobSchedule::create([
            'job_number' => 'SBY-NR/26-08/0004',
            'type' => $jobType,
            'status' => 'teknisi_sedang_pengerjaan',
            'job_advice_id' => $jobAdvice->id,
            'building_id' => self::BUILDING_ID,
            'room_id' => self::ROOM_ID,
        ]);

        DB::table('job_assign_schedules')->insert([
            'job_schedule_id' => $job->id,
            'team_id' => $teamId,
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $serial = SerialNumber::create([
            'serial_number' => self::SERIAL,
            'status' => 'in_use',
            'condition_status' => 'new',
            'location_type' => 'customer',
            'master_product_id' => self::PRODUCT_ID,
        ]);

        UnitOnWall::create([
            'customer_id' => self::CUSTOMER_ID,
            'building_id' => self::BUILDING_ID,
            'room_id' => self::ROOM_ID,
            'room_name' => 'Ruang Extra',
            'product_id' => self::PRODUCT_ID,
            'serial_number_id' => $serial->id,
            'serial_number' => self::SERIAL,
            'status' => 'active',
        ]);

        Auth::login($user);

        return $job;
    }

    private function validate(JobSchedule $job, string $serialNumber, ?string $roomName = 'Ruang Extra'): array
    {
        $response = app(JobController::class)->validateSerialNumber(
            Request::create(
                "/api/v1/mobile/jobs/{$job->id}/validate-serial-number",
                'POST',
                array_filter([
                    'serial_number' => $serialNumber,
                    'room_name' => $roomName,
                ])
            ),
            $job->id
        );

        return [$response->getStatusCode(), $response->getData(true)];
    }

    public function test_complain_job_without_material_accepts_the_serial_number_on_the_wall(): void
    {
        $job = $this->seedNoMaterialFixture();

        [$status, $payload] = $this->validate($job, self::SERIAL);

        $this->assertSame(200, $status, 'Complain must be able to resolve an installed SN: '.json_encode($payload));
        $this->assertSame('success', $payload['status']);
        $this->assertSame('unit_on_wall', $payload['source']);
        $this->assertSame(self::SERIAL, $payload['data']['serial_number']);
    }

    /** Tim 2 Des 2026: Extra "With Materials = No" juga tanpa issuing, jadi SN dicocokkan ke unit terpasang. */
    public function test_extra_job_without_material_accepts_the_serial_number_on_the_wall(): void
    {
        $job = $this->seedNoMaterialFixture('extra');

        [$status, $payload] = $this->validate($job, self::SERIAL);

        $this->assertSame(200, $status, 'Extra tanpa material harus bisa membaca SN terpasang: '.json_encode($payload));
        $this->assertSame('unit_on_wall', $payload['source']);
    }

    public function test_extra_job_with_material_keeps_matching_against_issued_material_only(): void
    {
        $job = $this->seedNoMaterialFixture('extra');
        JobAdvice::whereKey($job->job_advice_id)->update(['with_materials' => true]);

        [$status] = $this->validate($job->fresh(), self::SERIAL);

        $this->assertSame(404, $status);
    }

    /** Topan 17 Des 2026: Extra "With Materials = Yes" yang materialnya cuma aroma tetap memakai unit terpasang. */
    public function test_extra_job_with_material_but_no_unit_accepts_the_serial_number_on_the_wall(): void
    {
        $job = $this->seedNoMaterialFixture('extra');
        JobAdvice::whereKey($job->job_advice_id)->update(['with_materials' => true]);
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_unit')->nullable();
            $table->softDeletes();
        });
        Schema::create('material_issue_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('material_issue_id');
            $table->unsignedBigInteger('product_id');
            $table->string('room_name')->nullable();
            $table->decimal('quantity')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('master_products', fn (Blueprint $table) => $table->unsignedBigInteger('product_category_id')->nullable());
        DB::table('product_categories')->insert([['id' => 3, 'is_unit' => false], ['id' => 4, 'is_unit' => true]]);
        DB::table('master_products')->update(['product_category_id' => 4]);
        $aroma = DB::table('master_products')->insertGetId(['name' => 'Aroma', 'sku' => 'ARM', 'product_category_id' => 3]);
        $issue = DB::table('material_issues')->insertGetId(['issue_number' => 'SBY-MI/26-12/0001', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('job_assign_material_issues')->insert(['job_assign_schedule_id' => DB::table('job_assign_schedules')->value('id'), 'material_issue_id' => $issue]);
        DB::table('material_issue_items')->insert([
            ['material_issue_id' => $issue, 'product_id' => $aroma, 'room_name' => 'Ruang Extra', 'quantity' => 2],
            ['material_issue_id' => $issue, 'product_id' => self::PRODUCT_ID, 'room_name' => 'Ruang Lain', 'quantity' => 1],
        ]);

        [$status, $payload] = $this->validate($job->fresh(), self::SERIAL);
        $this->assertSame(200, $status, json_encode($payload));

        // Unit baru dikeluarkan gudang untuk ruangan ini: SN harus dari material, bukan unit lama.
        DB::table('material_issue_items')->update(['room_name' => 'Ruang Extra']);
        [$status] = $this->validate($job->fresh(), self::SERIAL);
        $this->assertSame(404, $status);

        Schema::dropIfExists('material_issue_items');
        Schema::dropIfExists('product_categories');
    }

    public function test_install_job_without_material_still_rejects_an_installed_serial_number(): void
    {
        $job = $this->seedNoMaterialFixture('install');

        [$status, $payload] = $this->validate($job, self::SERIAL);

        $this->assertSame(404, $status);
        $this->assertSame('error', $payload['status']);
    }

    public function test_complain_job_rejects_a_serial_number_installed_in_another_room(): void
    {
        $job = $this->seedNoMaterialFixture();

        [$status, $payload] = $this->validate($job, self::SERIAL, 'Ruang Complain');

        $this->assertSame(400, $status);
        $this->assertTrue($payload['room_mismatch'] ?? false);
        $this->assertSame('Ruang Extra', $payload['expected_room']);
    }

    public function test_complain_job_rejects_a_serial_number_belonging_to_another_customer(): void
    {
        $job = $this->seedNoMaterialFixture();

        UnitOnWall::query()->update(['customer_id' => self::CUSTOMER_ID + 1]);

        [$status, $payload] = $this->validate($job, self::SERIAL);

        $this->assertSame(404, $status);
        $this->assertSame('error', $payload['status']);
    }

    public function test_complain_job_rejects_a_serial_number_that_is_no_longer_on_the_wall(): void
    {
        $job = $this->seedNoMaterialFixture();

        UnitOnWall::query()->update(['status' => 'removed']);

        [$status, $payload] = $this->validate($job, self::SERIAL);

        $this->assertSame(404, $status);
        $this->assertSame('error', $payload['status']);
    }

    /**
     * A second room on the same job advice, with its own unit on the wall.
     *
     * This is what a multi-room service really looks like: the advice carries both rooms,
     * but it is split into one JobSchedule per room, each pinning its own room_id - while
     * getJobRooms() hands the technician every room their team is assigned to across the
     * sibling schedules. So the picker lists this room even though $job->room_id points at
     * the other one.
     */
    private function seedSiblingRoomWithUnit(JobSchedule $job): void
    {
        DB::table('master_rooms')->insert([
            'id' => self::SIBLING_ROOM_ID,
            'building_id' => self::BUILDING_ID,
            'room_name' => 'Ruang Lobby',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            'job_advice_id' => $job->job_advice_id,
            'room_id' => self::SIBLING_ROOM_ID,
            'room_name' => 'Ruang Lobby',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $serial = SerialNumber::create([
            'serial_number' => self::SIBLING_SERIAL,
            'status' => 'in_use',
            'condition_status' => 'new',
            'location_type' => 'customer',
            'master_product_id' => self::PRODUCT_ID,
        ]);

        UnitOnWall::create([
            'customer_id' => self::CUSTOMER_ID,
            'building_id' => self::BUILDING_ID,
            'room_id' => self::SIBLING_ROOM_ID,
            'room_name' => 'Ruang Lobby',
            'product_id' => self::PRODUCT_ID,
            'serial_number_id' => $serial->id,
            'serial_number' => self::SIBLING_SERIAL,
            'status' => 'active',
        ]);
    }

    public function test_service_job_resolves_a_unit_standing_in_a_listed_sibling_room(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $this->seedSiblingRoomWithUnit($job);

        // No room name: this is the room picker asking which room the unit is in.
        [$status, $payload] = $this->validate($job, self::SIBLING_SERIAL, null);

        $this->assertSame(200, $status, 'A unit in a room the picker lists must resolve: '.json_encode($payload));
        $this->assertSame('unit_on_wall', $payload['source']);
        $this->assertSame('Ruang Lobby', $payload['data']['room_name']);
    }

    public function test_service_job_reports_the_room_name_of_the_scanned_unit(): void
    {
        $job = $this->seedNoMaterialFixture('service');

        [$status, $payload] = $this->validate($job, self::SERIAL, null);

        $this->assertSame(200, $status);
        // The APK room picker reads data.room_name; the unit on wall branch used to send
        // the room only under data.location.room, so every scan fell back to the list.
        $this->assertSame('Ruang Extra', $payload['data']['room_name']);
    }

    public function test_service_job_still_rejects_a_unit_standing_in_a_room_the_caller_did_not_name(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $this->seedSiblingRoomWithUnit($job);

        [$status, $payload] = $this->validate($job, self::SIBLING_SERIAL, 'Ruang Extra');

        $this->assertSame(400, $status);
        $this->assertTrue($payload['room_mismatch'] ?? false);
        $this->assertSame('Ruang Lobby', $payload['expected_room']);
    }

    public function test_service_job_still_rejects_a_unit_belonging_to_another_customer(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $this->seedSiblingRoomWithUnit($job);

        UnitOnWall::query()->update(['customer_id' => self::CUSTOMER_ID + 1]);

        [$status, $payload] = $this->validate($job, self::SIBLING_SERIAL, null);

        $this->assertSame(404, $status);
        $this->assertSame('error', $payload['status']);
    }

    /**
     * Klien 24 Nov 2026: unit lama (mis. kontrak import Catalyst) belum punya SN di sistem.
     * SN yang diinput teknisi di ruangan tanpa SN langsung dicatat; setelah itu SN tersebut
     * divalidasi seperti biasa dan SN lain untuk ruangan yang sama ditolak.
     */
    public function test_service_job_records_a_new_serial_for_a_room_without_any_unit(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();

        [$status, $payload] = $this->validate($job, 'NEW-SN-0001');

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertTrue($payload['recorded_new_serial']);
        $unit = UnitOnWall::where('serial_number', 'NEW-SN-0001')->first();
        $this->assertNotNull($unit);
        $this->assertSame('active', $unit->status);
        $this->assertSame(self::ROOM_ID, (int) $unit->room_id);
        $this->assertSame($unit->id, $payload['data']['unit_on_wall_id']);

        [$status, $payload] = $this->validate($job, 'NEW-SN-0001');
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('recorded_new_serial', $payload, 'Scan kedua = validasi biasa');

        [$status] = $this->validate($job, 'NEW-SN-0002');
        $this->assertSame(404, $status, 'Ruangan sudah ber-SN: SN lain ditolak');
        $this->assertSame(1, UnitOnWall::count());
    }

    public function test_room_with_rental_qty_three_records_three_serials(): void
    {
        // Hengky 15 Des 2026: ruangan qty 4 di APK cuma bisa scan 1 SN.
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();
        Schema::table('job_advice_rooms', fn (Blueprint $table) => $table->integer('quantity')->nullable());
        DB::table('job_advice_rooms')->update(['quantity' => 3]);

        foreach (['QTY-SN-1', 'QTY-SN-2', 'QTY-SN-3'] as $serial) {
            [$status, $payload] = $this->validate($job, $serial);
            $this->assertSame(200, $status, $serial.' '.json_encode($payload));
        }
        [$status, $payload] = $this->validate($job, 'QTY-SN-4');
        $this->assertSame(404, $status, 'Qty 3 sudah penuh: SN ke-4 ditolak');
        $this->assertStringContainsString('QTY-SN-1, QTY-SN-2, QTY-SN-3', $payload['message']);
        $this->assertSame(3, UnitOnWall::count());
    }

    public function test_web_address_qr_is_never_recorded_as_a_serial(): void
    {
        // MDN-CSR/26-12/0082: QR menu hotel tercatat sebagai SN.
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();

        [$status, $payload] = $this->validate($job, 'https://hotel.example/menu.html');

        $this->assertSame(404, $status);
        $this->assertStringContainsString('alamat web', $payload['message']);
        $this->assertSame(0, UnitOnWall::count());
    }

    public function test_complain_room_with_rental_qty_two_needs_two_unit_slots(): void
    {
        // Topan 16 Des 2026 (MARS-NR/26-12/0001): Complain ADS 005 qty 2 selesai setelah 1 SN.
        $job = $this->seedNoMaterialFixture('complain');
        Schema::table('job_advice_rooms', function (Blueprint $table) {
            $table->unsignedBigInteger('rental_product_id')->nullable();
            $table->integer('quantity')->nullable();
        });
        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id');
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->unsignedBigInteger('product_type_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_unit')->nullable();
            $table->softDeletes();
        });
        Schema::table('master_products', fn (Blueprint $table) => $table->unsignedBigInteger('product_category_id')->nullable());
        DB::table('master_rentals')->insert(['id' => 36, 'rental_type' => 'unit_refill']);
        DB::table('job_advice_rooms')->update(['rental_product_id' => 36, 'quantity' => 2]);

        $slots = fn () => (new \ReflectionMethod(JobController::class, 'requiredUnitSlotCountForRoom'))
            ->invoke(app(JobController::class), $job, \App\Models\JobAdviceRoom::first(), 'Ruang Extra');

        $this->assertSame(2, $slots());

        // Topan 16 Des 2026 (MARS-NR/26-12/0002): b5 selesai, b4 belum discan -> ruangan tetap terbuka.
        $advice = \App\Models\JobAdviceRoom::first();
        Schema::create('job_schedule_room_rentals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_schedule_room_id')->nullable();
            $table->unsignedBigInteger('job_advice_room_id')->nullable();
            $table->unsignedBigInteger('rental_product_id')->nullable();
            $table->string('rental_name')->nullable();
            $table->decimal('quantity')->nullable();
            $table->boolean('is_primary')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('job_schedule_rooms', function (Blueprint $table) {
            foreach (['job_advice_room_id', 'completed_by', 'created_by', 'updated_by'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            foreach (['room_name', 'status', 'material_return_status', 'completion_notes', 'completion_source', 'completed_at', 'notes'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::table('job_advice_rooms', fn (Blueprint $table) => $table->string('status')->nullable());
        Schema::table('job_schedules', fn (Blueprint $table) => $table->unsignedBigInteger('updated_by')->nullable());
        Schema::table('job_photos', function (Blueprint $table) {
            $table->unsignedBigInteger('job_schedule_room_id')->nullable();
            $table->string('description')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
        });
        $complete = function (string $mac) use ($job, $advice) {
            SerialNumber::create(['serial_number' => $mac, 'status' => 'in_use', 'master_product_id' => self::PRODUCT_ID]);
            DB::table('job_schedule_units')->insert([
                'job_schedule_id' => $job->id, 'job_advice_room_id' => $advice->id, 'mac' => $mac,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $response = app(JobController::class)->completeRoom(Request::create("/api/v1/mobile/rooms/{$advice->id}/complete", 'POST', [
                'job_schedule_id' => $job->id, 'mac' => $mac,
            ], [], [
                'before_photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg')],
                'after_photos' => [\Illuminate\Http\UploadedFile::fake()->image('b.jpg')],
            ]), $advice->id);
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());

            return DB::table('job_schedule_rooms')->where('job_schedule_id', $job->id)->value('status');
        };
        $this->assertNotSame('completed', $complete('b5'));
        $this->assertSame('completed', $complete('b4'));

        DB::table('job_advice_rooms')->update(['quantity' => 1]);
        $this->assertSame(0, $slots(), 'Qty 1 tetap seperti dulu');
        Schema::dropIfExists('master_rentals');
        Schema::dropIfExists('rental_details');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('job_schedule_room_rentals');
    }

    public function test_remove_job_records_the_serial_of_a_unit_that_was_never_on_the_wall(): void
    {
        // Hengky 11 Des 2026: Job Remove kontrak Catalyst (unit lama tanpa Unit On Wall).
        $job = $this->seedNoMaterialFixture('remove');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();

        [$status, $payload] = $this->validate($job, 'OLD-SN-0001');

        $this->assertSame(200, $status, json_encode($payload));
        $unit = UnitOnWall::where('serial_number', 'OLD-SN-0001')->first();
        $this->assertNotNull($unit);
        $this->assertSame($unit->id, $payload['data']['unit_on_wall_id']);

        [$status] = $this->validate($job, 'OLD-SN-0002');
        $this->assertSame(404, $status, 'Ruangan sudah ber-SN: SN lain ditolak');
        $this->assertSame(1, UnitOnWall::count());
    }

    public function test_new_serial_is_recorded_in_the_same_named_room_of_the_job_building(): void
    {
        // PDG-CSR/26-12/0002 (14 Des 2026): JA Catalyst 5 gedung, semuanya punya "LOBBY". Unit Padang
        // dulu tercatat di LOBBY gedung pertama (Bintaro) -> "Pengerjaan Selesai" ditolak "room lain".
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();
        DB::table('job_advice_rooms')->delete();
        DB::table('master_rooms')->insert(['id' => 99001, 'building_id' => 999, 'room_name' => 'Ruang Extra']);
        DB::table('contract_rooms')->insert([['id' => 501, 'room_id' => 99001], ['id' => 502, 'room_id' => self::ROOM_ID]]);
        DB::table('job_advice_rooms')->insert([
            ['job_advice_id' => $job->job_advice_id, 'contract_room_id' => 501, 'room_name' => 'Ruang Extra'],
            ['job_advice_id' => $job->job_advice_id, 'contract_room_id' => 502, 'room_name' => 'Ruang Extra'],
        ]);

        [$status, $payload] = $this->validate($job, 'NEW-SN-0009');

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(self::ROOM_ID, (int) UnitOnWall::where('serial_number', 'NEW-SN-0009')->value('room_id'));
    }

    public function test_two_rentals_in_one_room_each_record_their_own_unit_serial(): void
    {
        // JKT-CSR/26-12/0187 (14 Des 2026): STORE punya rental ADS2500S + L1000 (2 unit). Unit kedua
        // ditolak "Ruangan ini sudah punya unit dengan SN tercatat" setelah unit pertama dicatat.
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();
        Schema::table('job_advice_rooms', fn (Blueprint $table) => $table->unsignedBigInteger('rental_product_id')->nullable());
        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_rental_id');
            $table->unsignedBigInteger('master_product_id');
            $table->softDeletes();
        });
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_unit')->nullable();
        });
        Schema::table('master_products', fn (Blueprint $table) => $table->unsignedBigInteger('product_category_id')->nullable());
        DB::table('master_rentals')->insert([['id' => 61, 'rental_name' => 'ADS 2500S'], ['id' => 308, 'rental_name' => 'ADS L1000']]);
        DB::table('job_advice_rooms')->delete();
        $first = DB::table('job_advice_rooms')->insertGetId(['job_advice_id' => $job->job_advice_id, 'room_id' => self::ROOM_ID, 'room_name' => 'Ruang Extra', 'rental_product_id' => 61]);
        $second = DB::table('job_advice_rooms')->insertGetId(['job_advice_id' => $job->job_advice_id, 'room_id' => self::ROOM_ID, 'room_name' => 'Ruang Extra', 'rental_product_id' => 308]);

        $scan = fn (string $serial, int $adviceRoomId) => app(JobController::class)->validateSerialNumber(
            Request::create("/api/v1/mobile/jobs/{$job->id}/validate-serial-number", 'POST', [
                'serial_number' => $serial, 'room_name' => 'Ruang Extra', 'room_id' => $adviceRoomId,
            ]),
            $job->id
        );

        $this->assertSame(200, $scan('OLD-2500S', $first)->getStatusCode());
        $response = $scan('OLD-L1000', $second);
        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame(308, (int) UnitOnWall::where('serial_number', 'OLD-L1000')->value('rental_id'));
        $this->assertSame(404, $scan('OLD-OTHER', $second)->getStatusCode(), 'Unit L1000 sudah ber-SN: SN lain ditolak');

        // Uji HP 17 Des 2026: Complain tidak mengirim service_units, jadi APK tak tahu rental pemilik SN.
        $units = new \ReflectionMethod(JobController::class, 'serviceUnitsForRoom');
        foreach (['complain' => ['OLD-L1000'], 'install' => []] as $type => $expected) {
            DB::table('job_schedules')->where('id', $job->id)->update(['type' => $type]);
            $this->assertSame($expected, array_column($units->invoke(
                app(JobController::class), \App\Models\JobSchedule::find($job->id), \App\Models\JobAdviceRoom::find($second)
            ), 'serial_number'), $type);
        }
        Schema::dropIfExists('master_rentals');
        Schema::dropIfExists('rental_details');
        Schema::dropIfExists('product_categories');
    }

    public function test_service_job_fills_the_serial_of_an_existing_unit_without_serial(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $unitId = UnitOnWall::value('id');
        UnitOnWall::query()->update(['serial_number' => null, 'serial_number_id' => null]);
        SerialNumber::query()->delete();

        [$status, $payload] = $this->validate($job, 'NEW-SN-0003');

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame($unitId, $payload['data']['unit_on_wall_id']);
        $this->assertSame('NEW-SN-0003', UnitOnWall::find($unitId)->serial_number);
        $this->assertSame(1, UnitOnWall::count());
    }

    public function test_room_lookup_scan_and_install_jobs_never_record_a_serial(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();

        $response = app(JobController::class)->validateSerialNumber(
            Request::create("/api/v1/mobile/jobs/{$job->id}/validate-serial-number", 'POST', [
                'serial_number' => 'NEW-SN-0004', 'resolve_only' => true,
            ]),
            $job->id
        );
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Pilih ruangan dari daftar, lalu scan SN di dalam ruangan', $response->getData(true)['message']);

        $job->update(['type' => 'install']);
        [$status] = $this->validate($job, 'NEW-SN-0005');
        $this->assertSame(404, $status);

        $this->assertSame(0, UnitOnWall::count());
    }

    /** DR 8 Des 2026: SN yang tercatat sebagai stok gudang ditolak dengan nama gudangnya. */
    public function test_serial_registered_as_warehouse_stock_names_the_warehouse(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        UnitOnWall::query()->delete();
        SerialNumber::query()->delete();
        $warehouseId = DB::table('warehouses')->insertGetId(['name' => 'Gudang MEDAN', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('serial_numbers')->insert([
            'serial_number' => 'STOCK-SN-0001', 'status' => 'ready', 'location_type' => 'warehouse',
            'location_id' => $warehouseId, 'warehouse_id' => $warehouseId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = app(JobController::class)->validateSerialNumber(
            Request::create("/api/v1/mobile/jobs/{$job->id}/validate-serial-number", 'POST', [
                'serial_number' => 'STOCK-SN-0001', 'resolve_only' => true,
            ]),
            $job->id
        );
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('stok di Gudang MEDAN', $response->getData(true)['message']);

        [$status, $payload] = $this->validate($job, 'STOCK-SN-0001');
        $this->assertSame(404, $status);
        $this->assertStringContainsString('stok di Gudang MEDAN', $payload['message']);
        $this->assertSame(0, UnitOnWall::count());
    }

    public function test_service_job_still_rejects_a_unit_from_a_room_outside_this_job_advice(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $this->seedSiblingRoomWithUnit($job);

        // The room exists in the building but was never put on this job advice.
        DB::table('job_advice_rooms')->where('room_id', self::SIBLING_ROOM_ID)->delete();

        [$status, $payload] = $this->validate($job, self::SIBLING_SERIAL, null);

        $this->assertSame(404, $status);
        $this->assertSame('error', $payload['status']);
    }

    /**
     * UAT 24 Nov 2026 (FATAL): "SN yang terdaftar di room A bisa di buka di room B".
     * Unit On Wall baru dibuat saat job selesai, jadi SN yang baru di-scan di room A pada
     * kunjungan ini belum punya Unit On Wall - bukti room-nya adalah scan job_schedule_units.
     */
    private function seedEmptySiblingRoom(JobSchedule $job): int
    {
        DB::table('master_rooms')->insert([
            'id' => self::SIBLING_ROOM_ID,
            'building_id' => self::BUILDING_ID,
            'room_name' => 'Ruang Lobby',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('job_advice_rooms')->insertGetId([
            'job_advice_id' => $job->job_advice_id,
            'room_id' => self::SIBLING_ROOM_ID,
            'room_name' => 'Ruang Lobby',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function extraAdviceRoomId(JobSchedule $job): int
    {
        return (int) DB::table('job_advice_rooms')
            ->where('job_advice_id', $job->job_advice_id)
            ->where('room_id', self::ROOM_ID)
            ->value('id');
    }

    public function test_serial_scanned_in_another_room_this_visit_is_rejected_in_a_new_room(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $this->seedEmptySiblingRoom($job);

        // Sibling schedule of the same visit already scanned this SN in Ruang Extra.
        $sibling = JobSchedule::create([
            'type' => 'service',
            'status' => 'teknisi_sedang_pengerjaan',
            'job_advice_id' => $job->job_advice_id,
            'building_id' => self::BUILDING_ID,
            'room_id' => self::ROOM_ID,
        ]);
        DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $sibling->id,
            'job_advice_room_id' => $this->extraAdviceRoomId($job),
            'mac' => 'OLDUNIT-0001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$status, $payload] = $this->validate($job, 'OLDUNIT-0001', 'Ruang Lobby');

        $this->assertSame(400, $status, json_encode($payload));
        $this->assertTrue($payload['room_mismatch'] ?? false);
        $this->assertSame('Ruang Extra', $payload['expected_room']);
        // Nothing may have been recorded for the wrong room.
        $this->assertSame(0, UnitOnWall::where('serial_number', 'OLDUNIT-0001')->count());
    }

    public function test_serial_scanned_in_the_same_room_this_visit_still_passes(): void
    {
        $job = $this->seedNoMaterialFixture('service');

        DB::table('job_schedule_units')->insert([
            'job_schedule_id' => $job->id,
            'job_advice_room_id' => $this->extraAdviceRoomId($job),
            'mac' => self::SERIAL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$status, $payload] = $this->validate($job, self::SERIAL, 'Ruang Extra');

        $this->assertSame(200, $status, json_encode($payload));
    }

    /**
     * UAT 24 Nov 2026: admin Done Job dari web saat teknisi masih membuka job di APK ->
     * aksi APK berikutnya ditolak JOB_CLOSED, tak ada yang tersimpan.
     */
    public function test_actions_on_a_job_closed_on_the_web_are_rejected(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $job->update(['status' => 'done_job']);

        [$status, $payload] = $this->validate($job, self::SERIAL);
        $this->assertSame(409, $status);
        $this->assertSame('JOB_CLOSED', $payload['code']);

        $response = app(JobController::class)->saveScannedUnit(Request::create('/api/v1/mobile/units/save-scanned', 'POST', [
            'job_schedule_id' => $job->id,
            'room_id' => $this->extraAdviceRoomId($job),
            'mac' => self::SERIAL,
            'device_type' => 'Diffuser',
        ]));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('JOB_CLOSED', $response->getData(true)['code']);
        $this->assertSame(0, DB::table('job_schedule_units')->count());

        // The room-picker lookup is read-only and still answers.
        $lookup = app(JobController::class)->validateSerialNumber(
            Request::create("/api/v1/mobile/jobs/{$job->id}/validate-serial-number", 'POST', [
                'serial_number' => self::SERIAL,
                'resolve_only' => true,
            ]),
            $job->id
        );
        $this->assertSame(200, $lookup->getStatusCode());
    }

    public function test_save_scanned_unit_rejects_a_unit_on_the_wall_of_another_room(): void
    {
        $job = $this->seedNoMaterialFixture('service');
        $lobbyAdviceRoomId = $this->seedEmptySiblingRoom($job);

        $response = app(JobController::class)->saveScannedUnit(Request::create('/api/v1/mobile/units/save-scanned', 'POST', [
            'job_schedule_id' => $job->id,
            'room_id' => $lobbyAdviceRoomId,
            'mac' => self::SERIAL,
            'device_type' => 'Diffuser',
        ]));

        $this->assertSame(409, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame('Ruang Extra', $response->getData(true)['expected_room']);
        $this->assertSame(0, DB::table('job_schedule_units')->count());
    }
}
