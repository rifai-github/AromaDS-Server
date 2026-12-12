<?php

namespace Tests\Feature;

use App\Http\Controllers\Operational\JobScheduleController;
use App\Models\InventoryReceiving;
use App\Models\InventoryReceivingItem;
use App\Models\JobSchedule;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Services\Warehouse\SerialNumberReceivingQueueService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Item 22 (Des 2026, prod MARS-IRC/26-12/0009): Inventory Receiving otomatis dari Remove Job
 * (dan Swap Unit APK) sudah membawa SN-nya, tapi queueRemovedUnitReceiving() menulis
 * quantity_received = 0, sehingga layar menampilkan Qty Received kosong. Sekarang
 * quantity_received = min(quantity, jumlah SN terpasang), sama seperti fix Inventory Transfer
 * 9a67d04. Stok tetap baru bertambah saat Finalize.
 */
class RemoveUnitReceivingQuantityReceivedTest extends TestCase
{
    private const JOB_NUMBER = 'MARS-RV/26-12/0003';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('job_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('job_number')->nullable();
            $table->string('type')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('building_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('warehouse_code')->nullable();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_center')->default(false);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->string('location_type')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('inventory_receiving_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_receivings', function (Blueprint $table) {
            $table->id();
            $table->string('receiving_number')->nullable();
            $table->string('reference_no')->nullable();
            $table->foreignId('issuing_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->unsignedBigInteger('received_from')->nullable();
            $table->unsignedBigInteger('received_by_old')->nullable();
            $table->date('receive_date')->nullable();
            $table->date('schedule_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('inventory_receiving_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_receiving_id')->nullable();
            $table->unsignedBigInteger('master_product_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->integer('quantity_received')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        DB::table('job_schedules')->insert([
            'id' => 1,
            'job_number' => self::JOB_NUMBER,
            'type' => 'remove',
            'status' => 'in_progress',
            'branch_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('warehouses')->insert([
            'id' => 5,
            'warehouse_code' => 'WH-MARS',
            'name' => 'Gudang Mars',
            'branch_id' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // RR pending untuk job ini sudah ada, supaya DocumentNumberService tidak dipanggil.
        DB::table('inventory_receivings')->insert([
            'id' => 9,
            'receiving_number' => 'MARS-IRC/26-12/0009',
            'reference_no' => self::JOB_NUMBER,
            'branch_id' => 1,
            'status' => 'pending',
            'notes' => 'Auto-return dari Remove Job '.self::JOB_NUMBER.' (Unit remove menunggu penerimaan gudang).',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['inventory_receiving_items', 'inventory_receivings', 'serial_numbers', 'warehouses', 'job_schedules'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_quantity_received_follows_linked_serial_numbers(): void
    {
        $job = JobSchedule::findOrFail(1);

        $this->queue($job, $this->unit(), $this->serial(101, 'DW300-0001'));

        $item = $this->onlyItem();
        $this->assertSame(1, $item->quantity);
        $this->assertSame(1, $item->quantity_received, 'Qty Received harus = jumlah SN terpasang, bukan 0.');
        $this->assertSame(9, (int) SerialNumber::find(101)->inventory_receiving_id);

        $this->queue($job, $this->unit(), $this->serial(102, 'DW300-0002'));

        $item = $this->onlyItem();
        $this->assertSame(2, $item->quantity);
        $this->assertSame(2, $item->quantity_received);

        // Re-run untuk SN yang sama (retry) tidak menggandakan.
        $this->queue($job, $this->unit(), SerialNumber::find(102));
        $item = $this->onlyItem();
        $this->assertSame(2, $item->quantity);
        $this->assertSame(2, $item->quantity_received);
    }

    public function test_releasing_a_queued_serial_keeps_quantity_received_in_step(): void
    {
        $job = JobSchedule::findOrFail(1);
        $this->queue($job, $this->unit(), $this->serial(101, 'DW300-0001'));
        $this->queue($job, $this->unit(), $this->serial(102, 'DW300-0002'));

        // Unit dipasang lagi (Swap Unit) sebelum RR di-finalize.
        app(SerialNumberReceivingQueueService::class)->release(SerialNumber::find(102));

        $item = $this->onlyItem();
        $this->assertSame(1, $item->quantity);
        $this->assertSame(1, $item->quantity_received);
    }

    public function test_unit_without_serial_number_keeps_quantity_received_zero(): void
    {
        $job = JobSchedule::findOrFail(1);

        $this->queue($job, $this->unit(), null);

        $item = $this->onlyItem();
        $this->assertSame(1, $item->quantity);
        $this->assertSame(0, $item->quantity_received);
    }

    public function test_unit_from_another_branch_warehouse_returns_to_the_building_branch(): void
    {
        // Pak Hengky 12 Des 2026: gudang tujuan unit Remove ikut cabang building, bukan gudang
        // asal SN di cabang lain (teknisi bisa tugas lintas cabang).
        DB::table('warehouses')->insert([
            'id' => 6,
            'warehouse_code' => 'WH-JKT',
            'name' => 'Gudang Jakarta',
            'branch_id' => 2,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $serial = $this->serial(103, 'DW300-0003');
        $serial->update(['warehouse_id' => 6]);

        $this->queue(JobSchedule::findOrFail(1), $this->unit(), $serial);

        $this->assertSame(5, (int) SerialNumber::find(103)->warehouse_id);
    }

    private function queue(JobSchedule $job, UnitOnWall $unit, ?SerialNumber $serialNumber): void
    {
        $controller = new JobScheduleController;
        $method = new \ReflectionMethod($controller, 'queueRemovedUnitReceiving');
        $method->setAccessible(true);
        $method->invoke($controller, $job, $unit, $serialNumber);
    }

    private function unit(): UnitOnWall
    {
        return (new UnitOnWall)->forceFill(['id' => 77, 'product_id' => 55]);
    }

    private function serial(int $id, string $code): SerialNumber
    {
        DB::table('serial_numbers')->insert([
            'id' => $id,
            'serial_number' => $code,
            'status' => 'in_use',
            'master_product_id' => 55,
            'warehouse_id' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SerialNumber::findOrFail($id);
    }

    private function onlyItem(): InventoryReceivingItem
    {
        $items = InventoryReceivingItem::where('inventory_receiving_id', 9)->get();
        $this->assertCount(1, $items);

        return $items->first();
    }
}
