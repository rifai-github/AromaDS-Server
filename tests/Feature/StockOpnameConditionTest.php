<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\SerialNumber;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\Warehouse\StockOpnameConditionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 6 Des 2026: stock opname per kondisi barang (Baru / Bekas / Rusak). Stok tiap kondisi
 * dihitung terpisah: 3 unit Baru di gudang lalu opname 4 unit Bekas = 7 unit, tidak menimpa.
 */
class StockOpnameConditionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['users', 'roles', 'permissions'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('password')->nullable();
                $table->string('roles')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('role_id')->nullable();
            $table->timestamps();
        });
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->nullable();
            $table->foreignId('permission_id')->nullable();
        });
        Schema::create('user_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('permission_id')->nullable();
        });
        foreach (['product_categories', 'product_types'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->boolean('has_serial_number')->default(false);
                $table->boolean('is_unit')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }
        Schema::create('master_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->nullable();
            $table->foreignId('product_type_id')->nullable();
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_no')->nullable();
            $table->string('opname_number')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('condition_status')->nullable();
            $table->foreignId('person_responsible')->nullable();
            $table->date('opname_date')->nullable();
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_opname_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('system_stock')->default(0);
            $table->integer('physical_stock')->nullable();
            $table->integer('variance')->default(0);
            $table->text('notes')->nullable();
            $table->json('scanned_serial_numbers')->nullable();
            $table->timestamps();
        });
        Schema::create('serial_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->string('condition_status')->nullable();
            $table->string('location_type')->nullable();
            $table->foreignId('location_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('unit_on_walls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_number_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->date('adjustment_date')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('adjustment_qty')->default(0);
            $table->string('adjustment_type')->nullable();
            $table->string('notes')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->string('serial_condition_status')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Petugas Gudang', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('warehouses')->insert(['id' => 1, 'name' => 'Gudang Jakarta', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_types')->insert([
            ['id' => 1, 'name' => 'Diffuser', 'has_serial_number' => true, 'is_unit' => true],
            ['id' => 2, 'name' => 'Refill', 'has_serial_number' => false, 'is_unit' => false],
        ]);
        DB::table('master_products')->insert([
            ['id' => 10, 'product_type_id' => 1, 'name' => 'Diffuser A', 'sku' => 'DIF-A'],
            ['id' => 20, 'product_type_id' => 2, 'name' => 'Refill Bakers Life', 'sku' => 'RF-BL'],
        ]);

        // 3 unit Baru (satu tanpa kondisi = data lama, dianggap Baru) + 2 unit Bekas.
        $this->serial('N1', 'new');
        $this->serial('N2', 'new');
        $this->serial('N3', null);
        $this->serial('B1', 'second_ready');
        $this->serial('B2', 'second_ready');

        $this->actingAs(User::findOrFail(1));
    }

    private function serial(string $serial, ?string $condition, int $productId = 10): void
    {
        DB::table('serial_numbers')->insert([
            'serial_number' => $serial,
            'master_product_id' => $productId,
            'warehouse_id' => 1,
            'status' => 'ready',
            'condition_status' => $condition,
            'location_type' => 'warehouse',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function opname(int $id, string $condition, string $status, array $details): StockOpname
    {
        DB::table('stock_opnames')->insert([
            'id' => $id,
            'opname_no' => "JKT-SO/26-12/000{$id}",
            'opname_number' => "JKT-SO/26-12/000{$id}",
            'warehouse_id' => 1,
            'condition_status' => $condition,
            'status' => $status,
            'opname_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ($details as $productId => [$system, $scanned]) {
            DB::table('stock_opname_details')->insert([
                'stock_opname_id' => $id,
                'master_product_id' => $productId,
                'system_stock' => $system,
                'physical_stock' => count($scanned),
                'variance' => count($scanned) - $system,
                'scanned_serial_numbers' => json_encode($scanned),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return StockOpname::findOrFail($id);
    }

    private function conditionOf(string $serial): ?string
    {
        return DB::table('serial_numbers')->where('serial_number', $serial)->value('condition_status');
    }

    public function test_condition_opname_lists_units_per_condition_and_non_units_only_in_baru(): void
    {
        $controller = app(StockOpnameController::class);
        $method = new \ReflectionMethod($controller, 'applyOpnameCondition');
        $registered = collect([
            (object) ['master_product_id' => 10, 'system_stock' => 5],
            (object) ['master_product_id' => 20, 'system_stock' => 50],
        ]);

        $bekas = $method->invoke($controller, $registered, 1, 'second_ready')->keyBy('master_product_id');
        $this->assertSame([10], $bekas->keys()->all(), 'Refill tanpa SN unit tidak ikut opname Bekas');
        $this->assertSame(2, $bekas[10]->system_stock);

        $baru = $method->invoke($controller, $registered, 1, 'new')->keyBy('master_product_id');
        $this->assertSame(3, $baru[10]->system_stock, 'SN tanpa kondisi (data lama) dihitung Baru');
        $this->assertSame(50, $baru[20]->system_stock, 'Refill tetap pakai stok gudang di opname Baru');

        $rusak = $method->invoke($controller, $registered, 1, 'damaged')->keyBy('master_product_id');
        $this->assertSame(0, $rusak[10]->system_stock);
    }

    public function test_bekas_opname_adds_new_units_moves_condition_and_keeps_baru_stock(): void
    {
        // Pertanyaan tim: 3 unit Baru di gudang, opname 4 unit Bekas. Hasil: Baru tetap,
        // Bekas jadi 4 -> per kondisi, tidak saling menimpa. N3 tercatat Baru tapi ditemukan
        // di tumpukan Bekas -> kondisinya saja yang berubah. B2 ada di sistem tapi tidak
        // ditemukan -> dikurangi. B1 ikut di-scan -> tetap.
        $opname = $this->opname(1, 'second_ready', 'approved', [
            10 => [2, ['B1', 'N3', 'X1', 'X2']],
        ]);

        $response = app(StockOpnameController::class)->createAdjustment(request(), $opname);
        $payload = $response->getData(true);

        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');
        $this->assertSame(1, $payload['data']['condition_changed']);
        $this->assertStringContainsString('Kondisi 1 SN diubah jadi Bekas', $payload['message']);

        $items = StockAdjustmentItem::orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame('increase', $items[0]->adjustment_type);
        $this->assertSame(2, $items[0]->adjustment_qty);
        $this->assertSame(['X1', 'X2'], $items[0]->serial_numbers);
        $this->assertSame('second_ready', $items[0]->serial_condition_status);
        $this->assertSame('decrease', $items[1]->adjustment_type);
        $this->assertSame(['B2'], $items[1]->serial_numbers);

        $this->assertSame('second_ready', $this->conditionOf('N3'));
        $this->assertSame('new', $this->conditionOf('N1'), 'Unit Baru lain tidak tersentuh');
        $this->assertSame('completed', $opname->fresh()->status);
    }

    public function test_unit_scanned_in_another_open_condition_opname_is_not_reduced(): void
    {
        // N1 tidak ditemukan di tumpukan Baru, tapi sudah di-scan di opname Bekas yang masih
        // berjalan -> unitnya ada, jadi opname Baru tidak boleh mengurangi stok N1.
        $this->opname(2, 'second_ready', 'in-progress', [10 => [2, ['B1', 'B2', 'N1']]]);
        $baru = $this->opname(1, 'new', 'approved', [10 => [3, ['N2', 'N3']]]);

        $payload = app(StockOpnameController::class)->createAdjustment(request(), $baru)->getData(true);

        $this->assertSame('error', $payload['status']);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_condition_change_only_does_not_create_an_empty_adjustment(): void
    {
        $rusak = $this->opname(1, 'damaged', 'approved', [10 => [0, ['N1']]]);

        $payload = app(StockOpnameController::class)->createAdjustment(request(), $rusak)->getData(true);

        $this->assertSame('success', $payload['status']);
        $this->assertNull($payload['data']['adjustment_id']);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame('damaged', $this->conditionOf('N1'));
        $this->assertSame('completed', $rusak->fresh()->status);
    }

    public function test_adjustment_creates_found_serials_with_the_opname_condition(): void
    {
        $adjustment = StockAdjustment::create(['adjustment_no' => 'ADJ/26-12/0001', 'warehouse_id' => 1, 'status' => 'draft']);
        $item = StockAdjustmentItem::create([
            'stock_adjustment_id' => $adjustment->id,
            'master_product_id' => 10,
            'adjustment_qty' => 1,
            'adjustment_type' => 'increase',
            'serial_numbers' => ['R9'],
            'serial_condition_status' => 'damaged',
        ]);

        (new \ReflectionMethod($adjustment, 'applySerialNumbersForItem'))->invoke($adjustment, $item->load('masterProduct'), 1);

        $this->assertSame('damaged', $this->conditionOf('R9'));
    }

    public function test_scan_note_explains_condition_change_and_double_scan(): void
    {
        $this->opname(2, 'new', 'in-progress', [10 => [3, ['B1']]]);
        $bekas = $this->opname(1, 'second_ready', 'in-progress', [10 => [2, ['N1']]]);
        $service = app(StockOpnameConditionService::class);

        $this->assertSame(
            'Tercatat Baru, kondisinya diubah jadi Bekas saat Create Adjustment.',
            $service->scanNote($bekas, 10, 'N1')
        );
        $this->assertStringContainsString('juga sudah di-scan di opname Baru JKT-SO/26-12/0002', $service->scanNote($bekas, 10, 'B1'));
        $this->assertSame('Semua Kondisi', StockOpnameConditionService::label(null));
        $this->assertSame('Rusak', $bekas->forceFill(['condition_status' => 'damaged'])->condition_label);
    }
}
