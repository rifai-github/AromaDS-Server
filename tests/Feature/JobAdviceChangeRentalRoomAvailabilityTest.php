<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Change Rental always targets a room that is already installed, so its room is
 * always "used" by the earlier Install Job Advice. If the endpoint filters used
 * rooms out for this type, no room is ever selectable and the JA cannot be made.
 */
class JobAdviceChangeRentalRoomAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Audit Master Role 27 Nov 2026: endpoint /api/contracts/... kini wajib login (dulu publik).
        $this->actingAs((new \App\Models\User)->forceFill(['id' => 1, 'name' => 'Tester', 'is_active' => true]));
        $this->withoutMiddleware([
            \App\Http\Middleware\CheckFrozenAccount::class,
            \App\Http\Middleware\CheckMultiLogin::class,
            \App\Http\Middleware\CheckLoginRestriction::class,
        ]);

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('marketing_id')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('quotation_id')->nullable();
            $table->string('status')->nullable();
            $table->string('contract_status')->nullable();
            $table->text('notes_operation')->nullable();
            $table->text('notes_finance')->nullable();
            $table->text('notes_sales')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('existing_contract_id')->nullable();
            $table->string('quotation_type')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('new_contract_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('nama_gedung')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('master_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable();
            $table->string('room_name')->nullable();
            $table->string('room_type')->nullable();
            $table->string('room_floor')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
        });

        Schema::create('master_rentals', function (Blueprint $table) {
            $table->id();
            $table->string('rental_code')->nullable();
            $table->string('rental_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contract_rentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->foreignId('master_rental_id')->nullable();
            $table->string('rental_alias')->nullable();
            $table->integer('quantity')->nullable();
            $table->decimal('qty_free', 8, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('room_name')->nullable();
            $table->string('rental_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advices', function (Blueprint $table) {
            $table->id();
            $table->string('job_advice_number')->nullable();
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('quotation_id')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('job_advice_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('contract_room_id')->nullable();
            $table->foreignId('quotation_room_id')->nullable();
            $table->foreignId('contract_rental_id')->nullable();
            $table->foreignId('rental_product_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->decimal('qty_free', 8, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('customers')->insert([
            'id' => 10,
            'name' => 'Maju Sejahtera Indonesia',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('buildings')->insert([
            'id' => 30,
            'name' => 'Gedung Utama',
            'nama_gedung' => 'Gedung Utama',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('master_rooms')->insert([
            'id' => 40,
            'building_id' => 30,
            'room_name' => 'Lobby',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contracts')->insert([
            'id' => 20,
            'contract_number' => 'BDG-CA/26-05/0001',
            'customer_id' => 10,
            'marketing_id' => 1,
            'created_by' => 1,
            'status' => 'active',
            'contract_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contract_rooms')->insert([
            'id' => 50,
            'contract_id' => 20,
            'room_id' => 40,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contract_rentals')->insert([
            'id' => 55,
            'contract_id' => 20,
            'room_id' => 40,
            'master_rental_id' => 7,
            'rental_alias' => 'Aroma Unit + Refill',
            'quantity' => 1,
            'qty_free' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The room is already consumed by an approved Install JA - exactly the
        // state of any contract that is already running.
        DB::table('job_advices')->insert([
            'id' => 80,
            'job_advice_number' => 'JA/26-05/0001',
            'contract_id' => 20,
            'customer_id' => 10,
            'type' => 'install',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('job_advice_rooms')->insert([
            'id' => 90,
            'job_advice_id' => 80,
            'contract_room_id' => 50,
            'contract_rental_id' => 55,
            'rental_product_id' => 7,
            'quantity' => 1,
            'qty_free' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'job_advice_rooms',
            'job_advices',
            'unit_on_walls',
            'contract_rentals',
            'contract_rooms',
            'master_rooms',
            'buildings',
            'contract_renewals',
            'quotations',
            'contracts',
            'customers',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    /** Unit rental lama sudah terpasang di room itu (syarat Change Rental, Tim 30 Nov 2026). */
    private function installUnitOnWall(): void
    {
        DB::table('unit_on_walls')->insert([
            'customer_id' => 10, 'contract_id' => 20, 'contract_room_id' => 50, 'room_id' => 40,
            'serial_number' => 'DIFF-OLD-01', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_change_rental_still_offers_a_room_already_used_by_another_job_advice(): void
    {
        $this->installUnitOnWall();
        $response = $this->getJson('/api/contracts/20/for-job-advice?type=change_rental');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'contract_rooms')
            ->assertJsonPath('contract_rooms.0.id', 50)
            ->assertJsonPath('contract_rooms.0.is_used_in_other_ja', true)
            ->assertJsonPath('contract_rooms.0.used_by_ja.job_advice_number', 'JA/26-05/0001');
    }

    public function test_change_rental_with_a_space_in_the_type_behaves_the_same(): void
    {
        $this->installUnitOnWall();
        $response = $this->getJson('/api/contracts/20/for-job-advice?type=change%20rental');

        $response->assertOk()
            ->assertJsonCount(1, 'contract_rooms')
            ->assertJsonPath('contract_rooms.0.id', 50);
    }

    /**
     * Tim 30 Nov 2026: Change Rental hanya menawarkan room yang unitnya sudah terpasang.
     */
    public function test_change_rental_hides_a_room_whose_unit_is_not_installed_yet(): void
    {
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        try {
            $this->getJson('/api/contracts/20/for-job-advice?type=change_rental')
                ->assertOk()
                ->assertJsonCount(0, 'contract_rooms');

            // Install sudah selesai (tanpa data unit on wall) juga dihitung terpasang.
            DB::table('job_schedules')->insert([
                'job_number' => 'JKT-IR/26-05/0001', 'type' => 'install', 'status' => 'done_job',
                'job_advice_id' => 80, 'room_id' => 40, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->getJson('/api/contracts/20/for-job-advice?type=change_rental')
                ->assertOk()
                ->assertJsonCount(1, 'contract_rooms');
        } finally {
            Schema::dropIfExists('job_schedules');
        }
    }

    /**
     * Tim 2 Des 2026: JA Remove hanya menawarkan room yang unitnya masih on wall, bukan
     * semua room kontrak (sama seperti Change Rental).
     */
    public function test_remove_only_offers_rooms_whose_unit_is_still_on_wall(): void
    {
        DB::table('master_rooms')->insert(['id' => 41, 'building_id' => 30, 'room_name' => 'Pantry', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contract_rooms')->insert(['id' => 51, 'contract_id' => 20, 'room_id' => 41, 'created_at' => now(), 'updated_at' => now()]);
        $this->installUnitOnWall();
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        try {
            foreach (['Remove', 'remove'] as $type) {
                $this->getJson("/api/contracts/20/for-job-advice?type={$type}")
                    ->assertOk()
                    ->assertJsonCount(1, 'contract_rooms')
                    ->assertJsonPath('contract_rooms.0.id', 50);
            }
        } finally {
            Schema::dropIfExists('job_schedules');
        }
    }

    /**
     * Tim 3 Des 2026: JA Extra memilih ruangan di detail JA; hanya room yang unitnya sudah
     * terpasang yang ditawarkan (dulu lewat picker Unit On Wall di form).
     */
    public function test_extra_only_offers_rooms_whose_unit_is_installed(): void
    {
        DB::table('master_rooms')->insert(['id' => 41, 'building_id' => 30, 'room_name' => 'Pantry', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contract_rooms')->insert(['id' => 51, 'contract_id' => 20, 'room_id' => 41, 'created_at' => now(), 'updated_at' => now()]);
        $this->installUnitOnWall();
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        try {
            $this->getJson('/api/contracts/20/for-job-advice?type=extra')
                ->assertOk()
                ->assertJsonCount(1, 'contract_rooms')
                ->assertJsonPath('contract_rooms.0.id', 50)
                ->assertJsonPath('contract_rooms.0.is_used_in_other_ja', true);
        } finally {
            Schema::dropIfExists('job_schedules');
        }
    }

    public function test_remove_hides_a_room_whose_unit_was_already_removed(): void
    {
        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('job_advice_id')->nullable();
            $table->foreignId('room_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        try {
            DB::table('job_schedules')->insert([
                'job_number' => 'JKT-IR/26-05/0001', 'type' => 'install', 'status' => 'done_job',
                'job_advice_id' => 80, 'room_id' => 40, 'created_at' => now(), 'updated_at' => now(),
            ]);

            // Install selesai tanpa catatan unit on wall (data lama): tetap bisa di-remove.
            $this->getJson('/api/contracts/20/for-job-advice?type=Remove')
                ->assertOk()
                ->assertJsonCount(1, 'contract_rooms');

            // Unitnya sudah di-remove: tak ada lagi yang bisa di-remove.
            DB::table('unit_on_walls')->insert([
                'customer_id' => 10, 'contract_id' => 20, 'contract_room_id' => 50, 'room_id' => 40,
                'serial_number' => 'DIFF-OLD-01', 'status' => 'removed', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->getJson('/api/contracts/20/for-job-advice?type=Remove')
                ->assertOk()
                ->assertJsonCount(0, 'contract_rooms');

            // Change Rental tidak berubah perilakunya.
            $this->getJson('/api/contracts/20/for-job-advice?type=change_rental')
                ->assertOk()
                ->assertJsonCount(1, 'contract_rooms');
        } finally {
            Schema::dropIfExists('job_schedules');
        }
    }

    public function test_install_still_hides_a_room_already_used_by_another_job_advice(): void
    {
        $response = $this->getJson('/api/contracts/20/for-job-advice?type=install');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(0, 'contract_rooms')
            ->assertJsonPath('used_rooms', 1);
    }
}
