<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use Tests\TestCase;

/**
 * DR 30 Nov 2026: alamat customer import dobel ("Jl. Braga No.10, Braga Jl. Braga No.10") dan
 * City kosong (ADS-SMGY0009 Semarang).
 */
class CatalystCustomerAddressCityTest extends TestCase
{
    private function address(array $row, array $fallback): ?string
    {
        $importer = app(CatalystMasterDataImporter::class);
        $method = new \ReflectionMethod($importer, 'customerAddressFromSource');
        $method->setAccessible(true);

        return $method->invoke($importer, $row, $fallback);
    }

    public function test_delivery_address_is_only_a_fallback(): void
    {
        $this->assertSame(
            'Jl. Braga No.10, Braga',
            $this->address(['Address1' => 'Jl. Braga No.10, Braga', 'Address2' => ''], ['address_1' => 'Jl. Braga No.10'])
        );
        $this->assertSame(
            'Jl. Braga No.10',
            $this->address(['Address1' => '', 'Address2' => null], ['address_1' => 'Jl. Braga No.10'])
        );
    }

    public function test_city_id_is_written_and_kept_fillable(): void
    {
        $importer = file_get_contents(app_path('Services/Imports/Catalyst/CatalystMasterDataImporter.php'));
        $this->assertStringContainsString("'city_id' => \$city['target_city_id'] ?? null,\n                'postal_code' => \$postalCode,", str_replace("\r\n", "\n", $importer));
        $this->assertContains('city_id', (new \App\Models\Customer)->getFillable());
    }
}
