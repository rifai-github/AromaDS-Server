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
 * Tim 8 Des 2026: (1) BAL-SO/26-12/0001 yang sudah punya BAL-ADJ/26-12/0001 Draft bisa dihapus,
 * adjustment-nya tertinggal; (2) BAL-SO/26-12/0002-0004 yang sudah Completed (adjustment gabungan
 * dibuat) masih menampilkan "Get Approved" dan balik ke Approved.
 */
class StockOpnameDeleteAndResubmitGuardTest extends TestCase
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

        // Get Approved mengunci stok sistem tiap produk opname.
        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->nullable();
            $table->foreignId('master_product_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->softDeletes();
        });
        Schema::create('stock_opname_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->nullable();
            $table->timestamps();
        });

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
        foreach (['stock_opname_details', 'warehouse_products', 'stock_adjustments', 'stock_opnames', 'branches', 'warehouses', 'users'] as $table) {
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

    private function jsonRequest(): Request
    {
        return Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    public function test_opname_with_a_live_adjustment_cannot_be_deleted(): void
    {
        $this->seedAdjustment('draft');

        $response = app(StockOpnameController::class)->destroy(StockOpname::findOrFail(31));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('MKS-ADJ/26-12/0001', $response->getData(true)['message']);

        $request = Request::create('/', 'POST', ['ids' => [31]], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = app(StockOpnameController::class)->bulkDelete($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);

        $this->assertNotNull(StockOpname::find(31), 'opname tetap ada');
    }

    public function test_opname_can_be_deleted_once_its_adjustment_is_gone(): void
    {
        $this->seedAdjustment('draft', deleted: true);

        $response = app(StockOpnameController::class)->destroy(StockOpname::findOrFail(31));

        $this->assertSame(200, $response->getStatusCode(), $response->getData(true)['message'] ?? '');
        $this->assertNull(StockOpname::find(31));
    }

    /** Tim 8 Des 2026: opname baru tampil Completed setelah adjustment-nya Approved. */
    /** Pak Hengky 8 Des 2026: Get Approved dari In Progress juga mencatat waktu Complete. */
    public function test_get_approved_from_in_progress_records_the_complete_time(): void
    {
        DB::table('stock_opnames')->where('id', 31)->update(['status' => 'in-progress', 'completed_at' => null, 'completion_date' => null]);
        $startedAt = StockOpname::findOrFail(31)->started_at;

        $this->travelTo(now()->addMinutes(5));
        StockOpname::findOrFail(31)->submitForApproval();

        $opname = StockOpname::findOrFail(31);
        $this->assertSame('waiting for approval', $opname->status);
        $this->assertSame(now()->format('Y-m-d H:i'), $opname->completed_at->format('Y-m-d H:i'));
        $this->assertEquals($startedAt, $opname->started_at, 'waktu Start tidak berubah');
    }

    public function test_completed_opname_shows_adjustment_draft_until_the_adjustment_is_approved(): void
    {
        DB::table('stock_opnames')->where('id', 31)->update(['status' => 'completed']);
        $this->seedAdjustment('draft');

        $opname = StockOpname::findOrFail(31);
        $this->assertSame('Adjustment Draft', $opname->status_label);
        $this->assertSame('status-waiting-for-approval', $opname->status_badge_class);

        DB::table('stock_adjustments')->update(['status' => 'approved']);
        $this->assertSame('Completed', StockOpname::findOrFail(31)->status_label);
        $this->assertSame('status-completed', StockOpname::findOrFail(31)->status_badge_class);

        DB::table('stock_opnames')->where('id', 31)->update(['status' => 'waiting for approval']);
        $this->assertSame('Waiting For Approval', StockOpname::findOrFail(31)->status_label);
    }

    /** Tim 8 Des 2026: opname/adjustment yang dihapus tercatat dengan nomornya di Audit Trail. */
    public function test_audit_trail_reads_the_opname_and_adjustment_numbers(): void
    {
        $this->assertSame('BAL-SO/26-12/0001', \App\Models\AuditLog::referenceFromValues(['id' => 27, 'opname_no' => 'BAL-SO/26-12/0001']));
        $this->assertSame('BAL-ADJ/26-12/0001', \App\Models\AuditLog::referenceFromValues(['id' => 9, 'adjustment_no' => 'BAL-ADJ/26-12/0001']));
    }

    public function test_completed_opname_with_adjustment_cannot_be_submitted_again(): void
    {
        DB::table('stock_opnames')->where('id', 31)->update(['status' => 'completed']);
        $this->seedAdjustment('draft');
        $opname = StockOpname::findOrFail(31);

        $this->assertFalse($opname->canSubmitForApproval());
        $response = app(StockOpnameController::class)->submit($this->jsonRequest(), $opname);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('completed', StockOpname::find(31)->status);
    }

    public function test_draft_in_progress_and_legacy_completed_without_adjustment_can_still_be_submitted(): void
    {
        foreach (['draft', 'in-progress', 'completed'] as $status) {
            DB::table('stock_opnames')->where('id', 31)->update(['status' => $status]);
            $this->assertTrue(StockOpname::findOrFail(31)->canSubmitForApproval(), $status);
        }

        foreach (['waiting for approval', 'approved'] as $status) {
            DB::table('stock_opnames')->where('id', 31)->update(['status' => $status]);
            $this->assertFalse(StockOpname::findOrFail(31)->canSubmitForApproval(), $status);
        }
    }
}
