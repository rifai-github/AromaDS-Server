<?php

namespace Tests\Feature;

use App\Models\StockAdjustment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 7 Des 2026 ("salah kode branch"): nomor Stock Adjustment memakai KODE cabang
 * (MARS-ADJ, BTM-ADJ), bukan 3 huruf nama cabang (PLA-ADJ, BAT-ADJ).
 */
class StockAdjustmentBranchCodeNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('code')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->foreignId('branch_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->string('adjustment_no')->nullable();
            $t->foreignId('warehouse_id')->nullable();
            $t->string('status')->default('draft');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_movements', function (Blueprint $t) {
            $t->id();
            $t->string('movement_no')->nullable();
            $t->string('reference_no')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('serial_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('serial_number')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        DB::table('branches')->insert([
            ['id' => 43, 'name' => 'Planet Mars', 'code' => 'MARS'],
            ['id' => 29, 'name' => 'BATAM', 'code' => 'BTM'],
            ['id' => 24, 'name' => 'BALI', 'code' => 'BAL'],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'name' => 'Warehouse Mars Pertamax', 'branch_id' => 43],
            ['id' => 2, 'name' => 'Gudang BATAM', 'branch_id' => 29],
            ['id' => 3, 'name' => 'Gudang BALI', 'branch_id' => 24],
        ]);

        $this->travelTo(now()->setDate(2026, 12, 7));
    }

    public function test_new_number_uses_branch_code(): void
    {
        $this->assertSame('MARS-ADJ/26-12/0001', StockAdjustment::generateAdjustmentNo(1));
        $this->assertSame('BTM-ADJ/26-12/0001', StockAdjustment::generateAdjustmentNo(2));
        $this->assertSame('BAL-ADJ/26-12/0001', StockAdjustment::generateAdjustmentNo(3));
    }

    public function test_sequence_continues_after_old_prefix_numbers_of_the_same_month(): void
    {
        DB::table('stock_adjustments')->insert([
            ['adjustment_no' => 'BAT-ADJ/26-12/0002', 'warehouse_id' => 2, 'deleted_at' => now()],
            ['adjustment_no' => 'BAT-ADJ/26-12/0003', 'warehouse_id' => 2, 'deleted_at' => null],
        ]);

        $this->assertSame('BTM-ADJ/26-12/0004', StockAdjustment::generateAdjustmentNo(2));
    }

    public function test_repair_renames_old_numbers_and_their_references(): void
    {
        DB::table('stock_adjustments')->insert([
            ['id' => 13, 'adjustment_no' => 'PLA-ADJ/26-11/0002', 'warehouse_id' => 1, 'status' => 'approved'],
            ['id' => 18, 'adjustment_no' => 'BAL-ADJ/26-12/0001', 'warehouse_id' => 3, 'status' => 'draft'],
        ]);
        DB::table('inventory_movements')->insert([
            'movement_no' => 'PLA-ADJ/26-11/0002', 'reference_no' => 'PLA-ADJ/26-11/0002',
            'notes' => 'Stock adjustment PLA-ADJ/26-11/0002',
        ]);
        DB::table('serial_numbers')->insert([
            'serial_number' => 'SN-1', 'notes' => 'Adjusted out via Stock Adjustment PLA-ADJ/26-11/0002. Reason: x',
        ]);

        $this->artisan('stock-adjustments:repair-branch-code-numbers')->assertSuccessful();
        $this->assertSame('PLA-ADJ/26-11/0002', DB::table('stock_adjustments')->where('id', 13)->value('adjustment_no'), 'Dry-run tidak menulis');

        $this->artisan('stock-adjustments:repair-branch-code-numbers', ['--apply' => true])->assertSuccessful();

        $this->assertSame('MARS-ADJ/26-11/0002', DB::table('stock_adjustments')->where('id', 13)->value('adjustment_no'));
        $this->assertSame('BAL-ADJ/26-12/0001', DB::table('stock_adjustments')->where('id', 18)->value('adjustment_no'), 'BALI kodenya memang BAL');
        $movement = DB::table('inventory_movements')->first();
        $this->assertSame('MARS-ADJ/26-11/0002', $movement->movement_no);
        $this->assertSame('MARS-ADJ/26-11/0002', $movement->reference_no);
        $this->assertSame('Stock adjustment MARS-ADJ/26-11/0002', $movement->notes);
        $this->assertSame('Adjusted out via Stock Adjustment MARS-ADJ/26-11/0002. Reason: x', DB::table('serial_numbers')->value('notes'));
    }
}
