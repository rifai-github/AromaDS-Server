<?php

namespace Tests\Unit;

use App\Http\Controllers\Warehouse\SerialNumberController;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Models\UnitOnWallHistory;
use Tests\TestCase;

/**
 * QA 29 Nov 2026 (UoW 63, Ruang-4): SN baru hasil Ganti Unit di ADS-CSR/26-12/0001 tampil di
 * Check Serial Number sebagai "INSTALLED oleh ADS-IF/26-11/0003" - instalasi awal milik unit lama.
 * Riwayat slot harus dipilah per SN yang menempati slot saat itu.
 */
class SerialNumberSwapHistoryAttributionTest extends TestCase
{
    private function history(int $id, string $action, string $date, ?array $metadata = null): UnitOnWallHistory
    {
        $row = new UnitOnWallHistory;
        $row->forceFill([
            'id' => $id,
            'unit_on_wall_id' => 63,
            'action' => $action,
            'action_date' => $date,
            'metadata' => $metadata,
        ]);

        return $row;
    }

    private function attribute(string $serial, $histories, UnitOnWall $uow, int $serialId): array
    {
        $sn = new SerialNumber;
        $sn->forceFill(['id' => $serialId, 'serial_number' => $serial]);

        $method = new \ReflectionMethod(SerialNumberController::class, 'historiesOccupiedBySerial');
        $method->setAccessible(true);

        return $method->invoke(app(SerialNumberController::class), $histories, collect([$uow]), $sn)
            ->pluck('id')->sort()->values()->all();
    }

    public function test_each_serial_only_sees_the_slot_history_from_its_own_time(): void
    {
        $uow = new UnitOnWall;
        $uow->forceFill(['id' => 63, 'serial_number_id' => 1138, 'serial_number' => 'NEW-014']);

        $histories = collect([
            $this->history(23, 'install', '2026-11-27'),
            $this->history(30, 'service', '2026-11-27'),
            $this->history(41, 'swap', '2026-11-29', ['serial_number_before' => 'OLD-015', 'serial_number_after' => 'NEW-014']),
            $this->history(42, 'service', '2026-11-29'),
        ]);

        $this->assertSame([41, 42], $this->attribute('NEW-014', $histories, $uow, 1138));
        $this->assertSame([23, 30, 41], $this->attribute('OLD-015', $histories, $uow, 1139));
    }

    public function test_legacy_swap_without_metadata_hides_rows_of_the_unknown_previous_unit(): void
    {
        $uow = new UnitOnWall;
        $uow->forceFill(['id' => 63, 'serial_number_id' => 1138, 'serial_number' => 'NEW-014']);

        $histories = collect([
            $this->history(23, 'install', '2026-11-27'),
            $this->history(41, 'swap', '2026-11-29'),
            $this->history(42, 'service', '2026-11-29'),
        ]);

        $this->assertSame([42], $this->attribute('NEW-014', $histories, $uow, 1138));
    }

    public function test_slot_without_swaps_keeps_all_rows(): void
    {
        $uow = new UnitOnWall;
        $uow->forceFill(['id' => 63, 'serial_number_id' => 1138, 'serial_number' => 'NEW-014']);

        $histories = collect([
            $this->history(23, 'install', '2026-11-27'),
            $this->history(30, 'service', '2026-12-27'),
        ]);

        $this->assertSame([23, 30], $this->attribute('NEW-014', $histories, $uow, 1138));
    }
}
