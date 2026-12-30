<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\SerialNumberController;
use App\Models\SerialNumber;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 30 Des 2026: detail SN 23100001 error 500 karena pernah discan di opname yang sudah dihapus. */
class SerialNumberDetailDeletedOpnameTest extends TestCase
{
    public function test_detail_skips_scans_and_issuings_whose_document_was_deleted(): void
    {
        $tables = [
            'serial_numbers' => ['serial_number', 'warehouse_id', 'master_product_id', 'inventory_receiving_id', 'created_by', 'updated_by'],
            'unit_on_walls' => ['serial_number_id'],
            'unit_on_wall_histories' => ['unit_on_wall_id', 'action', 'metadata', 'action_date'],
            'unit_installations' => ['serial_number', 'job_schedule_id', 'room_id'],
            'unit_repairs' => ['unit_id', 'reported_at'],
            'users' => ['name'],
            'inventory_receivings' => ['receiving_number', 'receive_date', 'created_by', 'updated_by'],
            'inventory_issuings' => ['issuing_number'],
            'inventory_issuing_items' => ['serial_number_id', 'inventory_issuing_id', 'created_by'],
            'stock_opnames' => ['opname_no', 'warehouse_id', 'created_by'],
            'stock_opname_details' => ['stock_opname_id', 'scanned_serial_numbers'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
                $table->timestamps();
                $table->softDeletes();
            });
        }

        DB::table('users')->insert([['id' => 1, 'name' => 'Pembuat SN'], ['id' => 2, 'name' => 'Penerima Gudang']]);
        DB::table('inventory_receivings')->insert(['id' => 9, 'receiving_number' => 'IRC-9', 'receive_date' => '2026-12-23', 'created_by' => 1, 'updated_by' => 2]);
        DB::table('serial_numbers')->insert(['id' => 1, 'serial_number' => '23100001', 'inventory_receiving_id' => 9, 'created_by' => 1]);
        DB::table('stock_opnames')->insert([
            ['id' => 1, 'opname_no' => 'SO-HAPUS', 'deleted_at' => now()],
            ['id' => 2, 'opname_no' => 'SO-ADA', 'deleted_at' => null],
        ]);
        DB::table('stock_opname_details')->insert([
            ['stock_opname_id' => 1, 'scanned_serial_numbers' => '["23100001"]'],
            ['stock_opname_id' => 2, 'scanned_serial_numbers' => '["23100001"]'],
        ]);
        DB::table('inventory_issuings')->insert(['id' => 1, 'issuing_number' => 'MI-HAPUS', 'deleted_at' => now()]);
        DB::table('inventory_issuing_items')->insert(['serial_number_id' => 1, 'inventory_issuing_id' => 1]);

        $view = app(SerialNumberController::class)->show(SerialNumber::findOrFail(1));

        $histories = $view->getData()['movementHistories'];
        $this->assertEqualsCanonicalizing(['SO-ADA', 'IRC-9'], $histories->pluck('reference')->all());
        // Pak Hengky 30 Des 2026 19.37: Receiving memakai nama yang menerima, bukan pembuat SN.
        $this->assertSame('Penerima Gudang', $histories->firstWhere('reference', 'IRC-9')->user);
    }
}
