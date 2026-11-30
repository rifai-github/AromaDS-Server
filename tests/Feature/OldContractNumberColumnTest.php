<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Tests\TestCase;

/**
 * Tim 30 Nov 2026 (poin 4 & 5 Tracking old contract): nomor kontrak lama ditampilkan per baris
 * rental di detail SQ renewal dan tab Room & Rental kontrak, sebagai teks dari Catalyst.
 */
class OldContractNumberColumnTest extends TestCase
{
    public function test_old_contract_numbers_of_a_merged_row_are_joined_sorted_and_unique(): void
    {
        $importer = app(CatalystMasterDataImporter::class);
        $join = new \ReflectionMethod($importer, 'joinOldContractNumbers');
        $join->setAccessible(true);

        $this->assertSame('BDG-AG/25-01/0003, BDG-AG/25-07/0003', $join->invoke($importer, ['BDG-AG/25-07/0003', ' BDG-AG/25-01/0003', 'BDG-AG/25-07/0003', '']));
        $this->assertNull($join->invoke($importer, ['', null]));
    }

    /**
     * BDG-SQ/26-01/0008: Catalyst menulis OldContractNo hanya di baris rental lama (A304, qty 0);
     * baris rental baru (L2K) di ruangan yang sama mengambil nomor ruangan itu. Ruangan baru tetap
     * kosong.
     */
    public function test_replacement_rental_takes_the_old_contract_of_its_room(): void
    {
        $importer = app(CatalystMasterDataImporter::class);
        $cache = new \ReflectionProperty($importer, 'sourceQuotationRentalRowsCache');
        $cache->setAccessible(true);
        $row = fn ($room, $product, $old) => (object) ['TransNmbr' => 'BDG-SQ/26-01/0008', 'Building' => '04195', 'Room' => $room, 'Product' => $product, 'OldContractNo' => $old];
        $cache->setValue($importer, [
            $row('Cai Lobby H & M', 'A304-12-10-500', 'BDG-AG/25-01/0003'),
            $row('Lobby Langit Paskal 23', 'A304600', 'BDG-AG/25-07/0003'),
            $row('Cai Lobby H - M', 'L2K-500', ''),
            $row('Lobby Langit Paskal 23', 'L2K-600', ''),
            $row('Ruang Baru', 'L2K-500', ''),
        ]);
        $method = new \ReflectionMethod($importer, 'quotationRowOldContractNumber');
        $method->setAccessible(true);

        $this->assertSame('BDG-AG/25-01/0003', $method->invoke($importer, (array) $row('Cai Lobby H - M', 'L2K-500', '')));
        $this->assertSame('BDG-AG/25-07/0003', $method->invoke($importer, (array) $row('Lobby Langit Paskal 23', 'L2K-600', null)));
        $this->assertNull($method->invoke($importer, (array) $row('Ruang Baru', 'L2K-500', '')));
    }

    public function test_importer_writes_old_contract_number_on_both_rental_tables(): void
    {
        $source = file_get_contents(app_path('Services/Imports/Catalyst/CatalystMasterDataImporter.php'));

        $this->assertStringContainsString("'old_contract_number' => \$this->quotationRowOldContractNumber(\$row),", $source);
        $this->assertStringContainsString("'old_contract_number' => \$this->joinOldContractNumbers(\$row['__old_contract_numbers'] ?? [])", $source);
    }

    public function test_views_show_the_old_contract_column(): void
    {
        $contract = file_get_contents(resource_path('views/marketing/contracts/show.blade.php'));
        $quotation = file_get_contents(resource_path('views/marketing/quotations/show.blade.php'));

        $this->assertStringContainsString('<th data-column="old_contract_number">Old Contract</th>', $contract);
        $this->assertStringContainsString('$rowRental?->old_contract_number ?: $renewalOldContractNumber', $contract);
        $this->assertStringContainsString('<th data-column="old_contract_number">Old Contract</th>', $quotation);
        $this->assertStringContainsString('(kontrak lama tidak ada di sistem)', $quotation);
    }
}
