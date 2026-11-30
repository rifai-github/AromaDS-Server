<?php

namespace Tests\Feature;

use App\Models\BankPayment;
use Tests\TestCase;

/**
 * Tim 30 Nov 2026: banyak Bank Payment BCA/Permata bernama "PT PINK SERVICES INDONESIA" sehingga
 * tidak bisa dibedakan saat membuat VA. Nama tipe pembayaran Catalyst (PayName) ikut ditampilkan.
 */
class BankPaymentTypeNameTest extends TestCase
{
    public function test_option_label_uses_payment_type_name_when_present(): void
    {
        $withType = new BankPayment(['account_name' => 'PT PINK SERVICES INDONESIA', 'payment_type_name' => 'BCA VA 3727777116']);
        $without = new BankPayment(['account_name' => 'PT PINK SERVICES INDONESIA']);
        $same = new BankPayment(['account_name' => 'BANK RIAU', 'payment_type_name' => 'BANK RIAU']);

        $this->assertSame('BCA VA 3727777116 - PT PINK SERVICES INDONESIA', $withType->option_label);
        $this->assertSame('PT PINK SERVICES INDONESIA', $without->option_label);
        $this->assertSame('BANK RIAU', $same->option_label);
        $this->assertArrayHasKey('option_label', $withType->toArray(), 'ikut di JSON untuk dropdown JS');
    }

    public function test_importer_and_dropdowns_use_payment_type_name(): void
    {
        $importer = file_get_contents(app_path('Services/Imports/Catalyst/CatalystMasterDataImporter.php'));
        $va = file_get_contents(resource_path('views/company/company-virtual-accounts/index.blade.php'));

        $this->assertStringContainsString("'payment_type_name' => \$this->cleanString(\$row['PayName'] ?? null),", $importer);
        $this->assertStringContainsString("{{ \$bank->bank->name ?? 'Bank' }} - {{ \$bank->option_label }}", $va);
    }
}
