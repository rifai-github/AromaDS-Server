<?php

namespace Tests\Feature;

use App\Models\Quotation;
use App\Models\User;
use Tests\TestCase;

/**
 * Pak Hengky 7 Des 2026 (SBY-SQ/26-12/0001, W300200 Rp 650.000): rental yang bottom price-nya
 * belum diatur ditulis "Ada harga di bawah bottom price". Kartu approval harus menyebut bahwa
 * bottom price belum diatur, dan teks "di bawah bottom price" hanya untuk harga yang memang di bawah.
 */
class QuotationBottomPriceApprovalCardTextTest extends TestCase
{
    private function render(array $issues): string
    {
        $approver = new class extends User
        {
            public function canApprove($module = null): bool
            {
                return true;
            }
        };
        $approver->forceFill(['id' => 1, 'name' => 'Hengky']);
        $this->actingAs($approver);

        $quotation = (new Quotation)->forceFill(['id' => 30578, 'status' => 'waiting_for_approval']);

        return view('marketing.quotations.partials._bottom-price-approval', [
            'quotation' => $quotation,
            'bottomPriceEvaluation' => [
                'requires_approval' => true,
                'issues' => $issues,
                'required_level' => ['id' => 7, 'level_code' => '4', 'level_name' => 'Level Owner', 'max_discount_percentage' => 100],
            ],
            'canApproveQuotation' => true,
            'currentUserApprovalLevel' => null,
        ])->render();
    }

    public function test_missing_bottom_price_is_not_called_below_bottom_price(): void
    {
        $html = $this->render([[
            'type' => 'missing_bottom_price',
            'rental_name' => 'ADS W300 1Bln 1x 200ml',
            'room_name' => 'LOBBY KLINIK',
            'unit_price' => 650000,
            'bottom_price' => null,
            'discount_percentage' => null,
            'required_level_name' => 'Level Owner',
        ]]);

        $this->assertStringContainsString('belum diatur di Master Rental untuk', $html);
        $this->assertStringContainsString('ADS W300 1Bln 1x 200ml', $html);
        $this->assertStringNotContainsString('Ada harga di bawah', $html);
    }

    public function test_price_below_bottom_price_keeps_the_discount_text(): void
    {
        $html = $this->render([[
            'type' => 'below_bottom_price',
            'rental_name' => 'ADS W300 1Bln 1x 200ml',
            'room_name' => 'LOBBY KLINIK',
            'unit_price' => 650000,
            'bottom_price' => 700000,
            'discount_percentage' => 7.1429,
            'required_level_name' => 'Level Owner',
        ]]);

        $this->assertStringContainsString('Ada harga di bawah', $html);
        $this->assertStringNotContainsString('belum diatur di Master Rental untuk', $html);
    }
}
