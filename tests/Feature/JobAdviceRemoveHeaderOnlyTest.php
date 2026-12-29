<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\JobAdviceController;
use App\Models\Building;
use App\Models\JobAdvice;
use App\Models\JobAdviceRoom;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Klien 6 Des 2026 (#24): JA Remove dibuat seperti JA Install - header saja (referensi kontrak),
 * ruangan dipilih di detail JA lewat Add/Choose Rooms, rental yang di-remove ikut dari kontrak,
 * tetap lewat approval. Job Remove (RV) dibuat saat approve per ruangan / rental yang unitnya
 * masih terpasang, sehingga Inventory Receiving PENDING tetap terbentuk saat RV selesai.
 */
class JobAdviceRemoveHeaderOnlyTest extends TestCase
{
    private const CONTRACT = 'MARS-CA/26-11/0001';

    private const TABLES = [
        'users', 'customers', 'contracts', 'quotations', 'surveys', 'buildings', 'cities', 'provinces', 'branches',
        'contract_rooms', 'contract_rentals', 'master_rooms', 'master_rentals', 'rental_details', 'master_products',
        'packaging_sizes', 'job_advices', 'job_advice_rooms', 'job_schedules', 'job_schedule_rooms',
        'job_schedule_room_rentals', 'unit_on_walls',
    ];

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
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->foreignId('customer_id')->nullable();
            $t->foreignId('quotation_id')->nullable();
            $t->date('contract_date')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->string('quotation_number')->nullable();
            $t->foreignId('survey_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('building_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->string('nama_gedung')->nullable();
            $t->foreignId('city_id')->nullable();
            $t->foreignId('province_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['cities', 'provinces'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->timestamps();
            });
        }
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable();
            $t->foreignId('city_id')->nullable();
            $t->foreignId('province_id')->nullable();
            $t->boolean('is_active')->default(true);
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
        Schema::create('contract_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contract_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->timestamps();
        });
        Schema::create('master_rentals', function (Blueprint $t) {
            $t->id();
            $t->string('rental_name')->nullable();
            $t->string('rental_type')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contract_rentals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contract_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->foreignId('master_rental_id')->nullable();
            $t->string('rental_alias')->nullable();
            $t->decimal('quantity', 10, 2)->default(1);
            $t->decimal('qty_free', 10, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('rental_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('master_rental_id')->nullable();
            $t->foreignId('master_product_id')->nullable();
            $t->decimal('quantity', 10, 2)->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('packaging_size_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('packaging_sizes', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->string('job_advice_number')->nullable();
            $t->string('type')->nullable();
            $t->string('reference_number')->nullable();
            $t->string('company_name')->nullable();
            $t->foreignId('contract_id')->nullable();
            $t->foreignId('quotation_id')->nullable();
            $t->foreignId('customer_id')->nullable();
            $t->foreignId('request_by')->nullable();
            $t->foreignId('customer_contact_id')->nullable();
            $t->foreignId('submitted_by')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->date('expected_date')->nullable();
            $t->date('first_service_date')->nullable();
            $t->date('remove_date')->nullable();
            $t->string('status')->nullable();
            $t->boolean('with_invoicing')->default(false);
            $t->boolean('with_materials')->default(false);
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advice_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('contract_room_id')->nullable();
            $t->foreignId('quotation_room_id')->nullable();
            $t->foreignId('contract_rental_id')->nullable();
            $t->foreignId('quotation_rental_id')->nullable();
            $t->foreignId('quotation_detail_id')->nullable();
            $t->foreignId('rental_product_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('rental_name')->nullable();
            $t->integer('quantity')->default(1);
            $t->decimal('qty_free', 10, 2)->default(0);
            $t->decimal('rental_specification_ml', 10, 2)->default(0);
            $t->boolean('rental_has_installation')->default(true);
            $t->boolean('rental_has_service')->default(false);
            $t->string('status')->nullable();
            $t->boolean('is_trial')->default(false);
            $t->boolean('unit_already_installed')->default(false);
            $t->foreignId('existing_unit_on_wall_id')->nullable();
            $t->foreignId('remove_job_schedule_id')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('job_number')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->foreignId('job_advice_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->string('building_name')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('contract_number')->nullable();
            $t->string('quotation_number')->nullable();
            $t->date('schedule_date')->nullable();
            $t->date('expected_date')->nullable();
            $t->integer('period')->nullable();
            $t->string('service_frequency')->nullable();
            $t->string('service_period_type')->nullable();
            $t->text('internal_notes')->nullable();
            $t->string('reference_number')->nullable();
            $t->string('postal_code')->nullable();
            $t->string('district')->nullable();
            $t->string('sub_district')->nullable();
            $t->boolean('material_checked')->default(false);
            $t->timestamp('material_checked_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_rooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_id');
            $t->foreignId('job_advice_room_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->string('status')->nullable();
            $t->string('material_return_status')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedule_room_rentals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_schedule_room_id');
            $t->foreignId('job_advice_room_id')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });
        Schema::create('unit_on_walls', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->nullable();
            $t->foreignId('contract_id')->nullable();
            $t->foreignId('building_id')->nullable();
            $t->foreignId('room_id')->nullable();
            $t->string('room_name')->nullable();
            $t->foreignId('rental_id')->nullable();
            $t->foreignId('serial_number_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Admin']);
        DB::table('customers')->insert(['id' => 10, 'name' => 'PT Mars']);
        DB::table('contracts')->insert(['id' => 20, 'contract_number' => self::CONTRACT, 'customer_id' => 10]);
        DB::table('buildings')->insert(['id' => 1, 'nama_gedung' => 'Gedung Mars']);
        DB::table('master_rooms')->insert([
            ['id' => 46191, 'building_id' => 1, 'room_name' => 'Ruang Receptionis'],
            ['id' => 46192, 'building_id' => 1, 'room_name' => 'Ruang Toilet'],
        ]);
        DB::table('contract_rooms')->insert([
            ['id' => 44181, 'contract_id' => 20, 'room_id' => 46191],
            ['id' => 44182, 'contract_id' => 20, 'room_id' => 46192],
        ]);
        DB::table('master_rentals')->insert([
            ['id' => 100, 'rental_name' => 'Diffuser Toilet'],
            ['id' => 101, 'rental_name' => 'Hand Sanitizer Toilet'],
            ['id' => 102, 'rental_name' => 'Diffuser Receptionis'],
        ]);
        DB::table('contract_rentals')->insert([
            ['id' => 300, 'contract_id' => 20, 'room_id' => 46192, 'master_rental_id' => 100, 'quantity' => 1, 'qty_free' => 1],
            ['id' => 301, 'contract_id' => 20, 'room_id' => 46192, 'master_rental_id' => 101, 'quantity' => 1, 'qty_free' => 0],
            ['id' => 302, 'contract_id' => 20, 'room_id' => 46191, 'master_rental_id' => 102, 'quantity' => 1, 'qty_free' => 0],
        ]);

        // MARS-RV/26-11/0001: Remove hasil Ganti Rental di Receptionis, belum selesai.
        $rv = DB::table('job_schedules')->insertGetId([
            'job_advice_id' => 2, 'contract_number' => self::CONTRACT, 'job_number' => 'MARS-RV/26-11/0001',
            'type' => 'remove', 'status' => 'new_job', 'room_id' => 46191,
        ]);
        DB::table('job_schedule_rooms')->insert(['job_schedule_id' => $rv, 'room_id' => 46191, 'status' => 'pending']);

        Auth::login(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function jsonRequest(string $uri, array $data): Request
    {
        $request = Request::create($uri, 'POST', $data);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function draftRemoveJobAdvice(): JobAdvice
    {
        DB::table('job_advices')->insert([
            'id' => 70, 'job_advice_number' => 'MARS-JA/26-12/0001', 'type' => 'Remove', 'contract_id' => 20,
            'customer_id' => 10, 'company_name' => 'PT Mars', 'status' => 'draft', 'expected_date' => '2026-12-10',
        ]);

        return JobAdvice::findOrFail(70);
    }

    public function test_remove_is_created_header_only_and_not_blocked_by_unfinished_job_in_another_room(): void
    {
        $response = app(JobAdviceController::class)->store($this->jsonRequest('/marketing/job-advices', [
            'contract_id' => 20,
            'type' => 'Remove',
            'expected_date' => '2026-12-10',
            // Form lama masih bisa mengirim baris rental; diabaikan seperti JA Install.
            'rooms' => [['contract_room_id' => 44182, 'rental_product_id' => 100, 'quantity' => 1]],
        ]));

        $payload = $response->getData(true);
        $this->assertSame('success', $payload['status'], json_encode($payload));
        $this->assertDatabaseHas('job_advices', [
            'contract_id' => 20, 'type' => 'Remove', 'status' => 'draft', 'reference_number' => self::CONTRACT,
        ]);
        $this->assertSame(0, DB::table('job_advice_rooms')->count(), 'Ruangan dipilih di detail JA');
    }

    public function test_add_rooms_takes_every_contract_rental_of_the_room_and_keeps_the_per_room_guard(): void
    {
        $jobAdvice = $this->draftRemoveJobAdvice();
        $controller = app(JobAdviceController::class);

        // Receptionis masih punya RV yang belum selesai: ditolak.
        $blocked = $controller->addRooms($this->jsonRequest('/x', ['rooms' => [['contract_room_id' => 44181]]]), $jobAdvice);
        $this->assertSame(422, $blocked->getStatusCode());
        $this->assertStringContainsString('MARS-RV/26-11/0001', $blocked->getData(true)['message']);

        // Toilet: rental yang dikirim form diabaikan, semua rental kontrak ruangan itu ikut.
        $added = $controller->addRooms($this->jsonRequest('/x', [
            'rooms' => [['contract_room_id' => 44182, 'rental_product_id' => 102, 'quantity' => 5]],
        ]), $jobAdvice);
        $this->assertSame('success', $added->getData(true)['status'], json_encode($added->getData(true)));

        $rooms = JobAdviceRoom::where('job_advice_id', 70)->orderBy('contract_rental_id')->get();
        $this->assertSame([300, 301], $rooms->pluck('contract_rental_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([100, 101], $rooms->pluck('rental_product_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([1, 1], $rooms->pluck('quantity')->map(fn ($q) => (int) $q)->all());
        $this->assertSame(1.0, (float) $rooms->first()->qty_free);
    }

    public function test_approve_creates_one_remove_job_per_room_with_only_rentals_still_on_wall(): void
    {
        $jobAdvice = $this->draftRemoveJobAdvice();
        app(JobAdviceController::class)->addRooms($this->jsonRequest('/x', ['rooms' => [['contract_room_id' => 44182]]]), $jobAdvice);

        // Hanya Diffuser (rental 100) yang unitnya masih terpasang di Toilet.
        DB::table('unit_on_walls')->insert([
            ['customer_id' => 10, 'contract_id' => 20, 'building_id' => 1, 'room_id' => 46192, 'rental_id' => 100, 'serial_number_id' => 9001, 'status' => 'active'],
            ['customer_id' => 10, 'contract_id' => 20, 'building_id' => 1, 'room_id' => 46192, 'rental_id' => 101, 'serial_number_id' => 9002, 'status' => 'removed'],
        ]);

        $jobAdvice = JobAdvice::with(['rooms.contractRoom.room', 'contract'])->findOrFail(70);
        $create = new \ReflectionMethod(JobAdviceController::class, 'createJobSchedulesPerRoom');
        $jobs = $create->invoke(app(JobAdviceController::class), $jobAdvice, $jobAdvice->rooms, 'remove', Building::findOrFail(1));

        $this->assertCount(1, $jobs);
        $job = $jobs->first();
        $this->assertSame('remove', $job->type);
        $this->assertSame(46192, (int) $job->room_id);
        $this->assertTrue((bool) $job->material_checked, 'Remove tidak perlu Material Assign');

        $scheduleRoomId = DB::table('job_schedule_rooms')->where('job_schedule_id', $job->id)->value('id');
        $linkedAdviceRooms = DB::table('job_schedule_room_rentals')->where('job_schedule_room_id', $scheduleRoomId)->pluck('job_advice_room_id');
        $this->assertSame(
            [(int) JobAdviceRoom::where('job_advice_id', 70)->where('rental_product_id', 100)->value('id')],
            $linkedAdviceRooms->map(fn ($id) => (int) $id)->all(),
            'RV hanya memuat rental yang unitnya masih on wall (dipakai autoRemoveUnitOnWall untuk receiving)'
        );
    }

    /** Topan 17 Des 2026 (MARS-RV/26-12/0007): 1 ruangan 2 rental, rental kedua tak tertaut ke RV. */
    public function test_approve_links_every_rental_of_the_room_to_its_remove_job(): void
    {
        $jobAdvice = $this->draftRemoveJobAdvice();
        app(JobAdviceController::class)->addRooms($this->jsonRequest('/x', ['rooms' => [['contract_room_id' => 44182]]]), $jobAdvice);
        foreach ([100 => 9001, 101 => 9002] as $rentalId => $serialId) {
            DB::table('unit_on_walls')->insert(['customer_id' => 10, 'contract_id' => 20, 'building_id' => 1, 'room_id' => 46192, 'rental_id' => $rentalId, 'serial_number_id' => $serialId, 'status' => 'active']);
        }

        $jobAdvice = JobAdvice::with(['rooms.contractRoom.room', 'contract'])->findOrFail(70);
        $create = new \ReflectionMethod(JobAdviceController::class, 'createJobSchedulesPerRoom');
        $jobs = $create->invoke(app(JobAdviceController::class), $jobAdvice, $jobAdvice->rooms, 'remove', Building::findOrFail(1));

        $this->assertCount(1, $jobs);
        $this->assertSame(
            [$jobs->first()->id, $jobs->first()->id],
            DB::table('job_advice_rooms')->where('job_advice_id', 70)->pluck('remove_job_schedule_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    /** DR 29 Des 2026 (MKS-JA/26-12/0023): layar bilang berhasil padahal ruangan tanpa rental dilewati. */
    public function test_add_rooms_reports_rooms_that_have_no_rental(): void
    {
        $jobAdvice = $this->draftRemoveJobAdvice();
        DB::table('job_schedules')->delete();
        DB::table('contract_rentals')->where('room_id', 46191)->delete();
        $add = fn (array $ids) => app(JobAdviceController::class)->addRooms(
            $this->jsonRequest('/x', ['rooms' => array_map(fn ($id) => ['contract_room_id' => $id], $ids)]), $jobAdvice
        )->getData(true);

        $none = $add([44181]);
        $this->assertSame(['warning', false], [$none['status'], $none['success']]);
        $this->assertStringContainsString('Ruang Receptionis', $none['message']);

        $partial = $add([44181, 44182]);
        $this->assertSame(['warning', true], [$partial['status'], $partial['success']]);
        $this->assertStringContainsString('1 ruangan berhasil ditambahkan', $partial['message']);
    }
}
