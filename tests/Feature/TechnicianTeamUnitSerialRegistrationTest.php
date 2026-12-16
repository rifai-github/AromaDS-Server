<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\JobController;
use App\Models\JobSchedule;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Services\Operational\JobMaterialCompletionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Klien 6 Des 2026, catatan #14 dan #13b: "Bedakan issuing dan Job detail."
 *
 * Gudang tetap mengikat SN ke job lewat Inventory Issuing dan APK tetap memverifikasi material.
 * Saat bekerja di ruangan, teknisi MENDAFTARKAN unit yang dipasang ke job itu: unit yang
 * disiapkan untuk job lain (atau dari issuing manual teknisi pengganti satu tim) diterima bila
 * sedang On Hand teknisi tim job ini dan sesuai BOM rental. Unit gudang / tim lain tetap ditolak.
 * Unit lama hasil import Catalyst yang baru dicatat SN-nya saat service dibuatkan Serial Number.
 */
class TechnicianTeamUnitSerialRegistrationTest extends TestCase
{
    private const BRANCH = 1;
    private const WAREHOUSE = 1;
    private const CAT_DIFFUSER = 5;
    private const CAT_REFILL = 6;
    private const PRODUCT = 31;
    private const RENTAL = 100;

    private const JOB_A = 501;
    private const JOB_B = 502;
    private const ROOM_A = 11;      // job_advice_room job A, Lobby
    private const ROOM_B = 21;      // job_advice_room job B, Ruang Rapat
    private const ROOM_B2 = 22;     // job_advice_room job B, Pantry
    private const ITEM_A = 111;
    private const ITEM_B = 211;
    private const ITEM_MANUAL = 311;

    private int $tech1;
    private int $tech2;
    private int $tech3;

    private array $serial = [];

    private array $tables = [
        'users', 'permissions', 'user_permission', 'roles', 'user_roles', 'teams', 'team_members',
        'customers', 'branches', 'buildings', 'master_rooms', 'job_advices', 'job_advice_rooms',
        'contract_rooms', 'quotation_rooms', 'job_schedules', 'job_assign_schedules',
        'job_assign_material_issues', 'material_issues', 'material_issue_items', 'job_schedule_rooms',
        'job_schedule_room_assignments', 'job_schedule_units', 'product_categories', 'product_types',
        'master_products', 'master_rentals', 'rental_details', 'warehouses', 'serial_numbers',
        'unit_on_walls', 'inventory_issuings', 'inventory_issuing_items', 'inventory_issuing_item_serials',
        'inventory_receivings', 'inventory_receiving_items',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->foreignId('update_by_1')->nullable();
            $t->timestamp('update_at_1')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['permissions', 'roles'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('user_permission', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->foreignId('permission_id')->nullable();
            $t->timestamps();
        });
        Schema::create('user_roles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->foreignId('role_id')->nullable();
            $t->timestamps();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('team_name')->nullable();
            $t->foreignId('team_head_id')->nullable();
            $t->unsignedBigInteger('branch_office')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('team_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('team_id')->nullable();
            $t->foreignId('user_id')->nullable();
            $t->timestamps();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('customer_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->string('nama_gedung')->nullable();
            $t->foreignId('branch_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('building_id')->nullable();
            $t->string('room_name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->nullable();
            $t->foreignId('contract_id')->nullable();
            $t->string('type')->nullable();
            $t->boolean('with_materials')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->foreignId('contract_room_id')->nullable();
            $t->foreignId('quotation_room_id')->nullable();
            $t->foreignId('contract_rental_id')->nullable();
            $t->foreignId('quotation_detail_id')->nullable();
            $t->string('room_name')->nullable();
            $t->foreignId('rental_product_id')->nullable();
            $t->string('rental_name')->nullable();
            $t->integer('quantity')->nullable();
            $t->integer('operational_quantity')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['contract_rooms', 'quotation_rooms'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->foreignId('room_id')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->date('schedule_date')->nullable();
            $t->string('company_name')->nullable();
            $t->boolean('material_checked')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->foreignId('team_id')->nullable();
            $t->string('status')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_assign_material_issues', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->foreignId('material_issue_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issues', function (Blueprint $t) {
            $t->id();
            $t->string('issue_number')->nullable();
            $t->string('status')->nullable();
            $t->foreignId('warehouse_id')->nullable();
            $t->text('metadata')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('material_issue_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('material_issue_id')->nullable();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->foreignId('product_id')->nullable();
            $t->string('room_name')->nullable();
            $t->integer('quantity')->nullable();
            $t->string('notes')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->foreignId('job_advice_room_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_room_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_room_id')->nullable();
            $t->foreignId('team_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->foreignId('job_advice_room_id')->nullable();
            $t->foreignId('unit_id')->nullable();
            $t->foreignId('unit_on_wall_id')->nullable();
            $t->string('mac')->nullable();
            $t->string('device_type')->nullable();
            $t->string('device_name')->nullable();
            $t->json('device_snapshot')->nullable();
            $t->timestamp('scanned_at')->nullable();
            $t->string('photo_path')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        foreach (['product_categories', 'product_types'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('code')->nullable();
                $t->string('name')->nullable();
                $t->boolean('is_unit')->default(false);
                $t->boolean('has_serial_number')->default(false);
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('sku')->nullable();
            $t->foreignId('product_category_id')->nullable();
            $t->foreignId('product_type_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_rentals', function (Blueprint $t) {
            $t->id();
            $t->string('rental_name')->nullable();
            $t->string('rental_type')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('master_rental_id')->nullable();
            $t->foreignId('product_category_id')->nullable();
            $t->foreignId('product_type_id')->nullable();
            $t->foreignId('master_product_id')->nullable();
            $t->integer('bom_rental_qty')->nullable();
            $t->integer('quantity')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('warehouse_code')->nullable();
            $t->string('name')->nullable();
            $t->foreignId('branch_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_default')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('serial_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('serial_number')->nullable();
            $t->string('status')->nullable();
            $t->string('condition_status')->nullable();
            $t->string('location_type')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->unsignedBigInteger('master_product_id')->nullable();
            $t->unsignedBigInteger('warehouse_id')->nullable();
            $t->unsignedBigInteger('inventory_receiving_id')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('unit_on_walls', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->nullable();
            $t->foreignId('contract_id')->nullable();
            $t->foreignId('contract_room_id')->nullable();
            $t->foreignId('install_job_schedule_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->foreignId('rental_id')->nullable();
            $t->foreignId('product_id')->nullable();
            $t->foreignId('serial_number_id')->nullable();
            $t->string('serial_number')->nullable();
            $t->string('room_name')->nullable();
            $t->string('building_name')->nullable();
            $t->string('product_name')->nullable();
            $t->string('rental_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('status')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_issuings', function (Blueprint $t) {
            $t->id();
            $t->string('issuing_number')->nullable();
            $t->string('reference_no')->nullable();
            $t->foreignId('warehouse_id')->nullable();
            $t->foreignId('received_by')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_issuing_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_issuing_id')->nullable();
            $t->foreignId('job_assign_schedule_id')->nullable();
            $t->string('room_name')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('serial_number_id')->nullable();
            $t->integer('quantity_requested')->nullable();
            $t->integer('quantity_issued')->nullable();
            $t->integer('quantity_received')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('inventory_issuing_item_serials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_issuing_item_id')->nullable();
            $t->foreignId('serial_number_id')->nullable();
            $t->integer('unit_index')->nullable();
            $t->integer('quantity')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('inventory_receivings', function (Blueprint $t) {
            $t->id();
            $t->string('receiving_number')->nullable();
            $t->string('reference_no')->nullable();
            $t->foreignId('issuing_id')->nullable();
            $t->foreignId('branch_id')->nullable();
            $t->foreignId('received_from')->nullable();
            $t->foreignId('received_by_old')->nullable();
            $t->date('receive_date')->nullable();
            $t->date('schedule_date')->nullable();
            $t->string('status')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_receiving_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_receiving_id')->nullable();
            $t->foreignId('master_product_id')->nullable();
            $t->integer('quantity')->nullable();
            $t->integer('quantity_received')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        $this->seedFixture();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tables) as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function seedFixture(): void
    {
        $now = now();

        DB::table('branches')->insert(['id' => self::BRANCH, 'code' => 'JKT', 'name' => 'Jakarta']);
        DB::table('warehouses')->insert([
            'id' => self::WAREHOUSE, 'name' => 'Gudang JKT', 'branch_id' => self::BRANCH, 'is_active' => true, 'is_default' => true,
        ]);
        DB::table('customers')->insert([['id' => 10, 'customer_name' => 'PT A'], ['id' => 11, 'customer_name' => 'PT B']]);
        DB::table('buildings')->insert([
            ['id' => 206, 'nama_gedung' => 'Gedung A', 'branch_id' => self::BRANCH],
            ['id' => 207, 'nama_gedung' => 'Gedung B', 'branch_id' => self::BRANCH],
        ]);

        DB::table('product_categories')->insert([
            ['id' => self::CAT_DIFFUSER, 'name' => 'Diffuser', 'is_unit' => true, 'has_serial_number' => true],
            ['id' => self::CAT_REFILL, 'name' => 'Refill', 'is_unit' => false, 'has_serial_number' => true],
        ]);
        DB::table('master_products')->insert([
            ['id' => self::PRODUCT, 'name' => 'Diffuser W300', 'sku' => 'ADW300', 'product_category_id' => self::CAT_DIFFUSER],
            ['id' => 40, 'name' => 'Refill Lemon', 'sku' => 'RFL', 'product_category_id' => self::CAT_REFILL],
        ]);
        DB::table('master_rentals')->insert(['id' => self::RENTAL, 'rental_name' => 'Rental Diffuser W300', 'rental_type' => 'unit_only']);
        DB::table('rental_details')->insert([
            'master_rental_id' => self::RENTAL, 'product_category_id' => self::CAT_DIFFUSER, 'master_product_id' => self::PRODUCT, 'bom_rental_qty' => 1,
        ]);

        $this->tech1 = User::create(['name' => 'Teknisi 1', 'email' => 't1@test.local'])->id;
        $this->tech2 = User::create(['name' => 'Teknisi 2 (pengganti)', 'email' => 't2@test.local'])->id;
        $this->tech3 = User::create(['name' => 'Teknisi tim lain', 'email' => 't3@test.local'])->id;
        DB::table('teams')->insert([
            ['id' => 1, 'team_name' => 'Tim 1', 'team_head_id' => $this->tech1, 'branch_office' => self::BRANCH],
            ['id' => 2, 'team_name' => 'Tim 2', 'team_head_id' => $this->tech3, 'branch_office' => self::BRANCH],
        ]);
        DB::table('team_members')->insert([
            ['team_id' => 1, 'user_id' => $this->tech1],
            ['team_id' => 1, 'user_id' => $this->tech2],
            ['team_id' => 2, 'user_id' => $this->tech3],
        ]);

        // Job A (PT A, Lobby) dan Job B (PT B, Ruang Rapat + Pantry), keduanya IR tim 1.
        DB::table('job_advices')->insert([
            ['id' => 1, 'customer_id' => 10, 'type' => 'install'],
            ['id' => 2, 'customer_id' => 11, 'type' => 'install'],
        ]);
        DB::table('job_advice_rooms')->insert([
            ['id' => self::ROOM_A, 'job_advice_id' => 1, 'room_name' => 'Lobby', 'rental_product_id' => self::RENTAL, 'rental_name' => 'Rental Diffuser W300', 'quantity' => 1],
            ['id' => self::ROOM_B, 'job_advice_id' => 2, 'room_name' => 'Ruang Rapat', 'rental_product_id' => self::RENTAL, 'rental_name' => 'Rental Diffuser W300', 'quantity' => 1],
            ['id' => self::ROOM_B2, 'job_advice_id' => 2, 'room_name' => 'Pantry', 'rental_product_id' => self::RENTAL, 'rental_name' => 'Rental Diffuser W300', 'quantity' => 1],
        ]);
        DB::table('job_schedules')->insert([
            ['id' => self::JOB_A, 'job_number' => 'JKT-IR/26-12/0001', 'type' => 'install', 'status' => 'teknisi_sedang_pengerjaan', 'job_advice_id' => 1, 'building_id' => 206, 'schedule_date' => '2026-12-07'],
            ['id' => self::JOB_B, 'job_number' => 'JKT-IR/26-12/0002', 'type' => 'install', 'status' => 'teknisi_sedang_pengerjaan', 'job_advice_id' => 2, 'building_id' => 207, 'schedule_date' => '2026-12-07'],
        ]);
        DB::table('job_schedule_rooms')->insert([
            ['job_schedule_id' => self::JOB_A, 'job_advice_room_id' => self::ROOM_A, 'room_name' => 'Lobby', 'status' => 'pending'],
            ['job_schedule_id' => self::JOB_B, 'job_advice_room_id' => self::ROOM_B, 'room_name' => 'Ruang Rapat', 'status' => 'pending'],
            ['job_schedule_id' => self::JOB_B, 'job_advice_room_id' => self::ROOM_B2, 'room_name' => 'Pantry', 'status' => 'pending'],
        ]);
        DB::table('job_assign_schedules')->insert([
            ['id' => 1, 'job_schedule_id' => self::JOB_A, 'team_id' => 1, 'status' => 'assigned'],
            ['id' => 2, 'job_schedule_id' => self::JOB_B, 'team_id' => 1, 'status' => 'assigned'],
        ]);
        DB::table('material_issues')->insert([
            ['id' => 1, 'issue_number' => 'JKT-MI/26-12/0001', 'status' => 'issued', 'warehouse_id' => self::WAREHOUSE],
            ['id' => 2, 'issue_number' => 'JKT-MI/26-12/0002', 'status' => 'issued', 'warehouse_id' => self::WAREHOUSE],
        ]);
        DB::table('job_assign_material_issues')->insert([
            ['job_assign_schedule_id' => 1, 'material_issue_id' => 1],
            ['job_assign_schedule_id' => 2, 'material_issue_id' => 2],
        ]);
        DB::table('material_issue_items')->insert([
            ['material_issue_id' => 1, 'job_assign_schedule_id' => 1, 'product_id' => self::PRODUCT, 'room_name' => 'Lobby', 'quantity' => 1],
            ['material_issue_id' => 2, 'job_assign_schedule_id' => 2, 'product_id' => self::PRODUCT, 'room_name' => 'Ruang Rapat', 'quantity' => 1],
            ['material_issue_id' => 2, 'job_assign_schedule_id' => 2, 'product_id' => self::PRODUCT, 'room_name' => 'Pantry', 'quantity' => 1],
        ]);

        $serial = fn (string $sn, string $status, ?int $holder, string $locationType = 'technician') => SerialNumber::create([
            'serial_number' => $sn,
            'status' => $status,
            'condition_status' => 'new',
            'location_type' => $locationType,
            'location_id' => $holder,
            'master_product_id' => self::PRODUCT,
            'warehouse_id' => self::WAREHOUSE,
        ])->id;
        // Disiapkan gudang: X untuk job A, Y untuk job B (Ruang Rapat), P untuk job B (Pantry).
        $this->serial['X'] = $serial('SNX-001', 'on_hand', $this->tech1);
        $this->serial['Y'] = $serial('SNY-002', 'on_hand', $this->tech1);
        $this->serial['P'] = $serial('SNP-006', 'on_hand', $this->tech1);
        $this->serial['W'] = $serial('SNW-003', 'ready', null, 'warehouse');   // masih di gudang
        $this->serial['Z'] = $serial('SNZ-004', 'on_hand', $this->tech3);      // tim lain
        $this->serial['V'] = $serial('SNV-005', 'on_hand', $this->tech2);      // issuing manual teknisi pengganti

        DB::table('inventory_issuings')->insert([
            ['id' => 1, 'issuing_number' => 'JKT-WI/26-12/0001', 'reference_no' => 'JKT-MI/26-12/0001', 'warehouse_id' => self::WAREHOUSE, 'received_by' => $this->tech1, 'status' => 'sent'],
            ['id' => 2, 'issuing_number' => 'JKT-WI/26-12/0002', 'reference_no' => 'JKT-MI/26-12/0002', 'warehouse_id' => self::WAREHOUSE, 'received_by' => $this->tech1, 'status' => 'sent'],
            ['id' => 3, 'issuing_number' => 'JKT-WI/26-12/0003', 'reference_no' => null, 'warehouse_id' => self::WAREHOUSE, 'received_by' => $this->tech2, 'status' => 'sent'],
        ]);
        DB::table('inventory_issuing_items')->insert([
            ['id' => self::ITEM_A, 'inventory_issuing_id' => 1, 'job_assign_schedule_id' => 1, 'room_name' => 'Lobby', 'product_id' => self::PRODUCT, 'serial_number_id' => $this->serial['X'], 'quantity_requested' => 1, 'quantity_issued' => 1],
            ['id' => self::ITEM_B, 'inventory_issuing_id' => 2, 'job_assign_schedule_id' => 2, 'room_name' => 'Ruang Rapat', 'product_id' => self::PRODUCT, 'serial_number_id' => $this->serial['Y'], 'quantity_requested' => 1, 'quantity_issued' => 1],
            ['id' => 212, 'inventory_issuing_id' => 2, 'job_assign_schedule_id' => 2, 'room_name' => 'Pantry', 'product_id' => self::PRODUCT, 'serial_number_id' => $this->serial['P'], 'quantity_requested' => 1, 'quantity_issued' => 1],
            ['id' => self::ITEM_MANUAL, 'inventory_issuing_id' => 3, 'job_assign_schedule_id' => null, 'room_name' => null, 'product_id' => self::PRODUCT, 'serial_number_id' => $this->serial['V'], 'quantity_requested' => 1, 'quantity_issued' => 1],
        ]);
        DB::table('inventory_issuing_item_serials')->insert([
            ['inventory_issuing_item_id' => self::ITEM_A, 'serial_number_id' => $this->serial['X'], 'unit_index' => 0],
            ['inventory_issuing_item_id' => self::ITEM_B, 'serial_number_id' => $this->serial['Y'], 'unit_index' => 0],
            ['inventory_issuing_item_id' => 212, 'serial_number_id' => $this->serial['P'], 'unit_index' => 0],
            ['inventory_issuing_item_id' => self::ITEM_MANUAL, 'serial_number_id' => $this->serial['V'], 'unit_index' => 0],
        ]);
    }

    private function loginAs(int $userId): void
    {
        Auth::login(User::find($userId));
    }

    private function validate(int $jobId, string $serial, ?string $roomName, ?int $adviceRoomId = null): array
    {
        $response = app(JobController::class)->validateSerialNumber(
            Request::create("/api/v1/mobile/jobs/{$jobId}/validate-serial-number", 'POST', array_filter([
                'serial_number' => $serial,
                'room_name' => $roomName,
                'room_id' => $adviceRoomId,
            ])),
            $jobId
        );

        return [$response->getStatusCode(), $response->getData(true)];
    }

    private function save(int $jobId, int $adviceRoomId, string $serial): array
    {
        $response = app(JobController::class)->saveScannedUnit(Request::create('/api/v1/mobile/units/save-scanned', 'POST', [
            'job_schedule_id' => $jobId,
            'room_id' => $adviceRoomId,
            'mac' => $serial,
            'device_type' => 'Diffuser',
            'device_snapshot' => '{}',
        ]));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    private function linkedItemOf(string $key): array
    {
        return DB::table('inventory_issuing_item_serials')
            ->where('serial_number_id', $this->serial[$key])
            ->pluck('inventory_issuing_item_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function complete(int $jobId): void
    {
        DB::table('job_schedules')->where('id', $jobId)->update(['status' => 'done_job']);
        app(JobMaterialCompletionService::class)->finalizeForCompletedJob(JobSchedule::find($jobId));
    }

    public function test_unit_prepared_for_another_job_is_registered_and_issuing_links_are_swapped(): void
    {
        $this->loginAs($this->tech1);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNX-001', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame('team_on_hand', $payload['source']);
        $this->assertSame('Ruang Rapat', $payload['data']['room_name']);

        [$status, $payload] = $this->save(self::JOB_B, self::ROOM_B, 'SNX-001');
        $this->assertSame(200, $status, json_encode($payload));

        // X kini di slot job B; Y (disiapkan untuk B, belum terpasang) pindah ke slot job A.
        $this->assertSame([self::ITEM_B], $this->linkedItemOf('X'));
        $this->assertSame([self::ITEM_A], $this->linkedItemOf('Y'));
        $this->assertSame($this->serial['X'], (int) DB::table('inventory_issuing_items')->where('id', self::ITEM_B)->value('serial_number_id'));
        $this->assertSame($this->serial['Y'], (int) DB::table('inventory_issuing_items')->where('id', self::ITEM_A)->value('serial_number_id'));
        $this->assertSame('on_hand', SerialNumber::find($this->serial['X'])->status, 'Daftar unit tidak mengubah status SN');

        // Di job A, Y kini SN issuing job itu sendiri.
        [$status, $payload] = $this->validate(self::JOB_A, 'SNY-002', 'Lobby', self::ROOM_A);
        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame('verified_materials', $payload['source']);
    }

    /**
     * Topan 16 Des 2026 (MARS-RF/26-12/0002, qty 2): SN unit yang sudah selesai (punya foto
     * Before & After sendiri) tidak bisa discan lagi untuk unit berikutnya di job yang sama.
     */
    public function test_serial_of_a_finished_unit_cannot_be_scanned_again_in_the_same_job(): void
    {
        Schema::create('job_photos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id')->nullable();
            $t->foreignId('job_schedule_room_id')->nullable();
            $t->foreignId('job_schedule_unit_id')->nullable();
            $t->string('photo_path')->nullable();
            $t->string('photo_type')->nullable();
            $t->text('description')->nullable();
            $t->foreignId('uploaded_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->loginAs($this->tech1);
        $unitId = DB::table('job_schedule_units')->insertGetId([
            'job_schedule_id' => self::JOB_B, 'job_advice_room_id' => self::ROOM_B, 'mac' => 'SNX-001',
        ]);

        // Unit tersimpan tapi foto belum masuk (kiriman diulang): masih boleh.
        [$status, $payload] = $this->validate(self::JOB_B, 'SNX-001', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(200, $status, json_encode($payload));

        DB::table('job_photos')->insert([
            ['job_schedule_id' => self::JOB_B, 'job_schedule_unit_id' => $unitId, 'photo_type' => 'Before Work', 'photo_path' => 'b.jpg'],
            ['job_schedule_id' => self::JOB_B, 'job_schedule_unit_id' => $unitId, 'photo_type' => 'After Work', 'photo_path' => 'a.jpg'],
        ]);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNX-001', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(409, $status);
        $this->assertTrue($payload['already_finished']);
    }

    public function test_unit_from_the_same_job_prepared_for_another_room_is_accepted(): void
    {
        $this->loginAs($this->tech1);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNY-002', 'Pantry', self::ROOM_B2);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame('Pantry', $payload['data']['room_name']);
    }

    public function test_unit_held_by_another_team_is_rejected(): void
    {
        $this->loginAs($this->tech1);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNZ-004', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(404, $status);
        $this->assertStringContainsString('di luar tim', $payload['message']);

        [$status, $payload] = $this->save(self::JOB_B, self::ROOM_B, 'SNZ-004');
        $this->assertSame(409, $status);
        $this->assertTrue($payload['serial_rejected']);
        $this->assertSame(0, DB::table('job_schedule_units')->count());
        $this->assertSame([self::ITEM_B], $this->linkedItemOf('Y'));
    }

    public function test_unit_still_in_the_warehouse_is_rejected(): void
    {
        $this->loginAs($this->tech1);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNW-003', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(404, $status);
        $this->assertStringContainsString('masih tercatat di gudang', $payload['message']);

        [$status, $payload] = $this->save(self::JOB_B, self::ROOM_B, 'SNW-003');
        $this->assertSame(409, $status);
        $this->assertTrue($payload['serial_rejected']);
    }

    public function test_unit_already_registered_to_another_open_job_is_rejected(): void
    {
        $this->loginAs($this->tech1);
        DB::table('job_schedule_units')->insert([
            'job_schedule_id' => self::JOB_A, 'job_advice_room_id' => self::ROOM_A, 'mac' => 'SNX-001',
        ]);

        [$status, $payload] = $this->validate(self::JOB_B, 'SNX-001', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(409, $status);
        $this->assertTrue($payload['serial_rejected']);
        $this->assertStringContainsString('JKT-IR/26-12/0001', $payload['message']);

        [$status] = $this->save(self::JOB_B, self::ROOM_B, 'SNX-001');
        $this->assertSame(409, $status);
        $this->assertSame([self::ITEM_A], $this->linkedItemOf('X'));
    }

    public function test_material_completion_of_both_jobs_follows_the_registered_units(): void
    {
        $this->loginAs($this->tech1);
        $this->save(self::JOB_B, self::ROOM_B, 'SNX-001');   // X (disiapkan A) dipasang di B
        $this->save(self::JOB_B, self::ROOM_B2, 'SNP-006');
        $this->save(self::JOB_A, self::ROOM_A, 'SNY-002');   // Y (disiapkan B) dipasang di A

        $this->complete(self::JOB_B);
        $x = SerialNumber::find($this->serial['X']);
        $this->assertSame('in_use', $x->status);
        $this->assertSame(11, (int) $x->location_id, 'X terpasang di customer job B');
        $this->assertSame('on_hand', SerialNumber::find($this->serial['Y'])->status, 'Y milik job A yang belum selesai');

        $this->complete(self::JOB_A);
        $y = SerialNumber::find($this->serial['Y']);
        $this->assertSame('in_use', $y->status);
        $this->assertSame(10, (int) $y->location_id);
        $this->assertSame(11, (int) SerialNumber::find($this->serial['X'])->location_id, 'X tidak ditarik ke customer job A');
        $this->assertSame(0, DB::table('inventory_receivings')->count());
    }

    public function test_job_done_queues_the_unused_prepared_unit_to_a_pending_receiving(): void
    {
        $this->mock(DocumentNumberService::class, function ($mock) {
            $mock->shouldReceive('generate')->andReturn('JKT-IRC/26-12/0001');
        });

        // #13b: teknisi pengganti satu tim memasang unit dari issuing manual di job B.
        $this->loginAs($this->tech2);
        [$status, $payload] = $this->validate(self::JOB_B, 'SNV-005', 'Ruang Rapat', self::ROOM_B);
        $this->assertSame(200, $status, json_encode($payload));
        [$status] = $this->save(self::JOB_B, self::ROOM_B, 'SNV-005');
        $this->assertSame(200, $status);
        $this->save(self::JOB_B, self::ROOM_B2, 'SNP-006');

        // Issuing manual tetap memegang V; Y tetap di slot B (tidak ada job tujuan tukar).
        $this->assertSame([self::ITEM_MANUAL], $this->linkedItemOf('V'));
        $this->assertSame([self::ITEM_B], $this->linkedItemOf('Y'));

        $this->complete(self::JOB_B);

        $y = SerialNumber::find($this->serial['Y']);
        $this->assertSame('pending', $y->status, 'Unit sisa menunggu konfirmasi gudang, tidak ke customer');
        $this->assertSame('technician', $y->location_type);
        $this->assertNotNull($y->inventory_receiving_id);

        $receiving = DB::table('inventory_receivings')->find($y->inventory_receiving_id);
        $this->assertSame('pending', $receiving->status);
        $this->assertSame('JKT-IR/26-12/0002', $receiving->reference_no);
        $this->assertSame(self::BRANCH, (int) $receiving->branch_id);
        $this->assertSame($this->tech1, (int) $receiving->received_from, 'Received From = teknisi pemegang unit');
        $item = DB::table('inventory_receiving_items')->where('inventory_receiving_id', $receiving->id)->first();
        $this->assertSame(self::PRODUCT, (int) $item->master_product_id);
        $this->assertSame(1, (int) $item->quantity);

        $this->assertSame('in_use', SerialNumber::find($this->serial['P'])->status, 'Unit yang terpasang tetap ke customer');

        // Idempoten: finalize ulang tidak membuat receiving kedua.
        app(JobMaterialCompletionService::class)->finalizeForCompletedJob(JobSchedule::find(self::JOB_B));
        $this->assertSame(1, DB::table('inventory_receivings')->count());
    }

    public function test_job_completed_without_scans_keeps_moving_issued_units_to_the_customer(): void
    {
        $this->complete(self::JOB_B);

        $this->assertSame('in_use', SerialNumber::find($this->serial['Y'])->status);
        $this->assertSame('in_use', SerialNumber::find($this->serial['P'])->status);
        $this->assertSame(0, DB::table('inventory_receivings')->count());
    }

    public function test_service_job_records_a_serial_number_row_for_a_unit_on_wall_without_serial(): void
    {
        DB::table('job_advices')->insert(['id' => 3, 'customer_id' => 10, 'type' => 'service']);
        DB::table('master_rooms')->insert(['id' => 900, 'building_id' => 206, 'room_name' => 'Lobby Catalyst']);
        DB::table('job_advice_rooms')->insert([
            'id' => 31, 'job_advice_id' => 3, 'room_id' => 900, 'room_name' => 'Lobby Catalyst', 'rental_product_id' => self::RENTAL, 'quantity' => 1,
        ]);
        DB::table('job_schedules')->insert([
            'id' => 503, 'job_number' => 'JKT-CSR/26-12/0003', 'type' => 'service_routine', 'status' => 'teknisi_sedang_pengerjaan',
            'job_advice_id' => 3, 'building_id' => 206, 'room_id' => 900, 'schedule_date' => '2026-12-07',
        ]);
        DB::table('job_assign_schedules')->insert(['id' => 3, 'job_schedule_id' => 503, 'team_id' => 1, 'status' => 'assigned']);
        $unit = UnitOnWall::create([
            'customer_id' => 10, 'building_id' => 206, 'room_id' => 900, 'room_name' => 'Lobby Catalyst',
            'rental_id' => self::RENTAL, 'status' => 'active', 'notes' => 'Import Catalyst',
        ]);
        $this->loginAs($this->tech1);

        [$status, $payload] = $this->validate(503, 'CAT-OLD-0001', 'Lobby Catalyst');

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertTrue($payload['recorded_new_serial']);
        $serial = SerialNumber::where('serial_number', 'CAT-OLD-0001')->first();
        $this->assertNotNull($serial, 'SN unit lama ikut dicatat di serial_numbers');
        $this->assertSame('in_use', $serial->status);
        $this->assertSame('customer', $serial->location_type);
        $this->assertSame(10, (int) $serial->location_id);
        $this->assertSame(self::PRODUCT, (int) $serial->master_product_id, 'Produk unit dari BOM rental');
        $this->assertSame(self::WAREHOUSE, (int) $serial->warehouse_id, 'Gudang default cabang job');

        $unit->refresh();
        $this->assertSame($serial->id, (int) $unit->serial_number_id);
        $this->assertSame('CAT-OLD-0001', $unit->serial_number);
        $this->assertSame(self::PRODUCT, (int) $unit->product_id);

        // Scan berikutnya = validasi biasa lewat Unit On Wall; SN lain untuk ruangan ini ditolak.
        [$status, $payload] = $this->validate(503, 'CAT-OLD-0001', 'Lobby Catalyst');
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('recorded_new_serial', $payload);
        [$status] = $this->validate(503, 'CAT-OLD-0002', 'Lobby Catalyst');
        $this->assertSame(404, $status);
        $this->assertSame(1, SerialNumber::where('serial_number', 'like', 'CAT-OLD-%')->count());
    }
}
