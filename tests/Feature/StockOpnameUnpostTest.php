<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\StockOpnameController;
use App\Models\StockOpname;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 7 Des 2026 (MKS-SO/26-12/0003): Unpost opname yang sudah punya Stock Adjustment
 * (MKS-ADJ/26-12/0001 Draft) masih bisa, dan opname mundur ke Draft (tombol Start Opname).
 * Seharusnya ditolak sampai adjustment-nya dihapus, lalu kembali ke In-Progress.
 */
class StockOpnameUnpostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_number')->nullable();
            $table->string('opname_no')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('completion_date')->nullable();
            $table->text('completion_notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // unpost() memuat relasi opname untuk respons JSON.
        foreach (['branches', 'warehouses', 'users'] as $table) {
            Schema::create($table, function (Blueprint $blueprint) {
                $blueprint->id();
                $blueprint->string('name')->nullable();
                $blueprint->timestamps();
                $blueprint->softDeletes();
            });
        }

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no')->nullable();
            $table->foreignId('warehouse_id')->nullable();
            $table->string('reason')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('stock_opnames')->insert([
            'id' => 31,
            'opname_number' => 'MKS-SO/26-12/0003',
            'warehouse_id' => 134,
            'status' => 'approved',
            'started_at' => now()->subHours(3),
            'completed_at' => now()->subHours(2),
            'completion_date' => now()->subHours(2),
            'completion_notes' => 'hitung ulang rak B',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['stock_adjustments', 'stock_opnames', 'branches', 'warehouses', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function seedAdjustment(string $status, bool $deleted = false): void
    {
        DB::table('stock_adjustments')->insert([
            'adjustment_no' => 'MKS-ADJ/26-12/0001',
            'warehouse_id' => 134,
            'reason' => 'Adjustment from Stock Opname MKS-SO/26-12/0003',
            'status' => $status,
            'deleted_at' => $deleted ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unpost()
    {
        return app(StockOpnameController::class)->unpost(
            Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']),
            StockOpname::findOrFail(31)
        );
    }

    public function test_unpost_is_refused_while_a_draft_adjustment_exists(): void
    {
        $this->seedAdjustment('draft');

        $response = $this->unpost();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Hapus dulu adjustment-nya', $response->getData(true)['message']);
        $this->assertStringContainsString('MKS-ADJ/26-12/0001', $response->getData(true)['message']);
        $this->assertSame('approved', StockOpname::find(31)->status);
    }

    public function test_unpost_is_refused_while_an_approved_adjustment_exists(): void
    {
        $this->seedAdjustment('approved');

        $response = $this->unpost();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Kembalikan adjustment-nya ke Draft', $response->getData(true)['message']);
    }

    public function test_unpost_after_the_adjustment_is_deleted_returns_to_in_progress(): void
    {
        $this->seedAdjustment('draft', deleted: true);

        $response = $this->unpost();

        $this->assertSame(200, $response->getStatusCode(), $response->getData(true)['message'] ?? '');
        $opname = StockOpname::find(31);
        $this->assertSame('in-progress', $opname->status);
        $this->assertNotNull($opname->started_at, 'Tetap tercatat sudah dimulai');
        $this->assertNull($opname->completed_at);
        $this->assertSame('hitung ulang rak B', $opname->completion_notes);
    }

    /** Pak Hengky 30 Des 2026: SN bermasalah menahan approve, jadi opname yang menunggu approval bisa dibuka lagi. */
    public function test_waiting_opname_can_be_unposted(): void
    {
        DB::table('stock_opnames')->update(['status' => 'waiting for approval']);

        $this->assertSame(200, $this->unpost()->getStatusCode());
        $this->assertSame('in-progress', StockOpname::find(31)->status);
    }
}
