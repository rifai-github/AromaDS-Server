<?php

namespace Tests\Feature;

use App\Models\MasterRental;
use Tests\TestCase;

class QuotationPdfItemLabelTest extends TestCase
{
    private function source(string $view): string
    {
        return file_get_contents(resource_path("views/{$view}.blade.php"));
    }

    // MOM 18 Nov 2026 p3c: category master rental diganti Rental Alias; alias kosong -> nama rental.
    public function test_item_column_falls_back_to_rental_name_not_category(): void
    {
        $view = $this->source('marketing/quotations/pdf');

        $this->assertStringNotContainsString('$detail->masterRental->category', $view);
        $this->assertStringContainsString('$detail->masterRental->rental_name', $view);
    }

    public function test_print_views_use_price_basis_aware_label(): void
    {
        // Aturan klien 3 Des 2026 berlaku di semua cetakan: SQ, kontrak, invoice.
        $this->assertStringContainsString('MasterRental::printLabel(', $this->source('marketing/quotations/pdf'));
        $this->assertStringContainsString('$quotation->price_basis', $this->source('marketing/quotations/pdf'));
        $this->assertStringContainsString('MasterRental::printLabel(', $this->source('marketing/contracts/pdf'));
        $this->assertStringContainsString('MasterRental::printLabel(', $this->source('finance/invoices/print_template'));
    }

    public function test_room_basis_prints_alias_and_rental_basis_prints_original_name(): void
    {
        // MARS-SQ/26-12/0004: basis rental tapi PDF mencetak alias "Aroma Delivery Sys Svc".
        $this->assertSame('ADS 005 1Bln 1x 100ml', MasterRental::printLabel('Aroma Delivery Sys Svc', 'ADS 005 1Bln 1x 100ml', 'ADS005100', 'rental'));
        $this->assertSame('ADS 005 1Bln 1x 100ml', MasterRental::printLabel('Aroma Delivery Sys Svc', 'ADS 005 1Bln 1x 100ml', 'ADS005100', ' Rental '));

        // Basis ruangan: alias menyembunyikan nama rental asli.
        $this->assertSame('Aroma Delivery Sys Svc', MasterRental::printLabel('Aroma Delivery Sys Svc', 'ADS 005 1Bln 1x 100ml', 'ADS005100', 'room'));

        // Basis kosong (data lama): perilaku lama, alias menang.
        $this->assertSame('Aroma Delivery Sys Svc', MasterRental::printLabel('Aroma Delivery Sys Svc', 'ADS 005 1Bln 1x 100ml', 'ADS005100', null));
    }

    public function test_alias_that_is_only_the_rental_code_or_empty_falls_back_to_rental_name(): void
    {
        // Import Catalyst mengisi rental_alias dengan kode rental -> jangan cetak "A10812100".
        $this->assertSame('ADS 100 12 Bln', MasterRental::printLabel('a10812100', 'ADS 100 12 Bln', 'A10812100', 'room'));
        $this->assertSame('ADS 100 12 Bln', MasterRental::printLabel(null, 'ADS 100 12 Bln', 'A10812100', 'room'));
        $this->assertSame('ADS 100 12 Bln', MasterRental::printLabel('  ', 'ADS 100 12 Bln', 'A10812100', 'room'));

        // Tanpa nama rental sama sekali.
        $this->assertSame('Alias X', MasterRental::printLabel('Alias X', null, null, 'rental'));
        $this->assertSame('-', MasterRental::printLabel(null, null, null, 'room'));
    }

    public function test_sq_detail_and_wizard_summary_show_original_rental_name(): void
    {
        // Pak Hengky 3 Des 2026: di UI selalu nama rental asli, apapun basis harganya.
        $show = $this->source('marketing/quotations/show');
        $this->assertMatchesRegularExpression(
            '/\$displayRentalName = collect\(\[\s*\$detail->masterRental\?->rental_name,/',
            $show
        );

        $wizard = $this->source('marketing/quotations/wizard/create');
        $this->assertStringNotContainsString('const displayName = rentalAlias || productName', $wizard);
        $this->assertSame(2, substr_count($wizard, 'const displayName = productName'));
    }
}
