<?php

namespace Tests\Feature;

use App\Models\AromaChange;
use App\Models\JobSchedule;
use App\Models\QuotationRoom;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 3 Des 2026: "pastikan aroma switching benar-benar bisa berjalan, misal ganti
 * aroma per dua bulan sekali, beda-beda aroma, mulai di periode mana dan seterusnya".
 *
 * Dulu applyChange() langsung menimpa aroma ruangan, sehingga periode mulai diabaikan dan
 * beberapa pergantian yang diantre jatuh ke aroma terakhir yang di-apply.
 */
class AromaSwitchingScheduledRotationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['aroma_changes', 'job_schedules', 'job_advices', 'master_products', 'product_types', 'product_categories', 'packaging_sizes', 'quotation_rooms'] as $table) {
            Schema::dropIfExists($table);
        }

        foreach (['product_types', 'product_categories', 'packaging_sizes'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->unsignedBigInteger('product_category_id')->nullable();
            $t->unsignedBigInteger('packaging_size_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('job_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('job_advice_id')->nullable();
            $t->date('schedule_date')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('aroma_changes', function (Blueprint $t) {
            $t->id();
            $t->string('change_number')->nullable();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('effective_schedule_id')->nullable();
            $t->unsignedBigInteger('previous_product_id')->nullable();
            $t->unsignedBigInteger('new_product_id')->nullable();
            $t->unsignedBigInteger('new_product_type_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('quotation_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->unsignedBigInteger('room_id')->nullable();
            $t->unsignedBigInteger('aroma_product_id')->nullable();
            $t->string('aroma_variant')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('master_products')->insert([
            ['id' => 1, 'name' => 'Lemongrass 100 ml'],
            ['id' => 2, 'name' => 'Coffee 100 ml'],
            ['id' => 3, 'name' => 'Ginger Blossom 100 ml'],
            ['id' => 4, 'name' => 'Ocean 100 ml'],
        ]);
        DB::table('job_advices')->insert(['id' => 7, 'contract_id' => 100]);

        // Service bulanan Jan–Jul 2027.
        foreach (range(1, 7) as $month) {
            DB::table('job_schedules')->insert([
                'id' => 10 + $month,
                'job_advice_id' => 7,
                'schedule_date' => sprintf('2027-%02d-05', $month),
                'status' => 'scheduled',
            ]);
        }

        // Ruangan sudah menyimpan aroma TERAKHIR yang di-apply (perilaku applyChange()).
        DB::table('quotation_rooms')->insert(['id' => 1, 'room_id' => 50, 'aroma_product_id' => 4]);

        // Rotasi per 2 bulan, semua diantre & diterapkan di awal: Feb Coffee, Apr Ginger, Jun Ocean.
        $changes = [
            [12, 1, 2, '2026-12-03 09:00:00'],
            [14, 2, 3, '2026-12-03 09:05:00'],
            [16, 3, 4, '2026-12-03 09:10:00'],
        ];
        foreach ($changes as $i => [$scheduleId, $previous, $new, $appliedAt]) {
            DB::table('aroma_changes')->insert([
                'change_number' => 'JKT-AC/26-12/000'.($i + 1),
                'contract_id' => 100,
                'room_id' => 50,
                'effective_schedule_id' => $scheduleId,
                'previous_product_id' => $previous,
                'new_product_id' => $new,
                'status' => AromaChange::STATUS_COMPLETED,
                'applied_at' => $appliedAt,
            ]);
        }

        // Yang belum diterapkan / ruangan lain tidak ikut.
        DB::table('aroma_changes')->insert([
            ['contract_id' => 100, 'room_id' => 50, 'effective_schedule_id' => 13, 'previous_product_id' => 2, 'new_product_id' => 1, 'status' => AromaChange::STATUS_PENDING],
            ['contract_id' => 100, 'room_id' => 51, 'effective_schedule_id' => 11, 'previous_product_id' => 1, 'new_product_id' => 3, 'status' => AromaChange::STATUS_COMPLETED],
        ]);
    }

    private function aromaFor(string $date, int $roomId = 50): ?string
    {
        return AromaChange::scheduledAromaProductFor(100, $roomId, $date)?->name;
    }

    public function test_each_period_gets_the_aroma_of_its_switch(): void
    {
        $this->assertSame('Lemongrass 100 ml', $this->aromaFor('2027-01-05'), 'Sebelum pergantian pertama: aroma awal');
        $this->assertSame('Coffee 100 ml', $this->aromaFor('2027-02-05'));
        $this->assertSame('Coffee 100 ml', $this->aromaFor('2027-03-05'));
        $this->assertSame('Ginger Blossom 100 ml', $this->aromaFor('2027-04-05'));
        $this->assertSame('Ginger Blossom 100 ml', $this->aromaFor('2027-05-05'));
        $this->assertSame('Ocean 100 ml', $this->aromaFor('2027-06-05'));
        $this->assertSame('Ocean 100 ml', $this->aromaFor('2027-07-05'));
    }

    public function test_switch_order_of_approval_does_not_matter(): void
    {
        // Ginger (April) baru di-approve paling akhir: Juni tetap Ocean.
        DB::table('aroma_changes')->where('new_product_id', 3)->update(['applied_at' => '2026-12-04 10:00:00']);

        $this->assertSame('Coffee 100 ml', $this->aromaFor('2027-03-05'));
        $this->assertSame('Ginger Blossom 100 ml', $this->aromaFor('2027-05-05'));
        $this->assertSame('Ocean 100 ml', $this->aromaFor('2027-06-05'));
    }

    public function test_room_without_history_falls_back_to_room_aroma(): void
    {
        $this->assertNull($this->aromaFor('2027-04-05', 99));
        $this->assertNull(AromaChange::scheduledAromaProductFor(null, 50, '2027-04-05'));

        $room = QuotationRoom::find(1);
        $schedule = JobSchedule::find(11); // Januari, sebelum pergantian pertama

        $this->assertSame('Lemongrass 100 ml', $room->resolveAromaProductForSchedule($schedule)?->name,
            'Ruangan sudah menyimpan Ocean, tapi Januari harus tetap Lemongrass');
        $this->assertSame('Ginger Blossom 100 ml', $room->resolveAromaProductForSchedule(JobSchedule::find(15))?->name);
        $this->assertSame('Ocean 100 ml', $room->resolveAromaProductForSchedule(null)?->name, 'Tanpa jadwal: aroma ruangan');
    }
}
