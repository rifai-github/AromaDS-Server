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

    public function test_importer_writes_old_contract_number_on_both_rental_tables(): void
    {
        $source = file_get_contents(app_path('Services/Imports/Catalyst/CatalystMasterDataImporter.php'));

        $this->assertStringContainsString("'old_contract_number' => \$this->cleanString(\$row['OldContractNo'] ?? null)", $source);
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
