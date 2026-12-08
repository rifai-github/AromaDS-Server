<?php

namespace Tests\Unit;

use App\Services\Reports\PortoReportService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Habitat 8 Des 2026: Report Porto = PF-B (detail) + PF-C (ringkasan) klien. */
class PortoReportServiceTest extends TestCase
{
    private function row(array $overrides): array
    {
        return array_merge([
            'EmpName' => 'Ani', 'DeptName' => 'MKT-JKT-1', 'BuildingBranch' => 'JKT', 'ContractBranch' => 'ADS',
            'RentalCategory' => 'ADS', 'CoJ' => 'C', 'ContractPeriod' => 12, 'Remark' => 'Active: ',
            'QtyOnWall' => 2, 'QtyService' => 1, 'PFValue' => 100000,
        ], $overrides);
    }

    public function test_statements_use_the_period_and_a_temp_table(): void
    {
        $statements = app(PortoReportService::class)->statements(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertCount(3, $statements);
        foreach ($statements as $statement) {
            $this->assertStringContainsString("DECLARE @Dari VARCHAR(8)='261101', @Sampai VARCHAR(8)='261130'", $statement);
            $this->assertDoesNotMatchRegularExpression('/P\d{4}_\d{6}_\d{4}/', $statement);
            $this->assertStringContainsString('#Porto', $statement);
        }
        $this->assertStringContainsString('INTO #Porto', $statements[0]);
    }

    public function test_summary_follows_pf_c_rules(): void
    {
        $summary = app(PortoReportService::class)->summarize(collect([
            $this->row([]),
            $this->row(['CoJ' => 'x']),
            $this->row(['CoJ' => 'J', 'ContractPeriod' => 6]),
            $this->row(['CoJ' => null, 'ContractPeriod' => 3]),
            $this->row(['Remark' => 'Suspend: tutup', 'QtyOnWall' => 0, 'QtyService' => 3]),
            $this->row(['Remark' => 'Terminate: Pindah ()', 'QtyService' => 1]),
            $this->row(['Remark' => 'Remove: Bongkar', 'QtyService' => 1]),
            $this->row(['EmpName' => 'Edward Kosasih', 'ContractBranch' => 'PLB']),
        ]));

        $active = collect($summary['Departemen']['ACTIVE']);
        $this->assertSame(2.0, $active->firstWhere('group', 'MKT-JKT-1')['qty']);
        $this->assertSame(2.0, $active->firstWhere('group', 'Cross-Selling')['qty']);
        $this->assertSame(2.0, $active->firstWhere('group', 'Palembang')['qty']);

        // Job Order: CoJ J + CoJ kosong dengan periode < 12, nilai bulanan / 12 x periode.
        $jobOrder = collect($summary['Departemen']['JOB ORDER'])->firstWhere('group', 'MKT-JKT-1');
        $this->assertSame(4.0, $jobOrder['qty']);
        $this->assertEqualsWithDelta(100000 / 12 * 6 + 100000 / 12 * 3, $jobOrder['value'], 0.01);

        $this->assertSame(3.0, $summary['Departemen']['SUSPEND'][0]['qty']);
        $this->assertSame(2.0, $summary['Departemen']['REMOVE'][0]['qty']);
        $this->assertSame(['Departemen', 'Marketing', 'Cabang Gedung'], array_keys($summary));
    }
}
