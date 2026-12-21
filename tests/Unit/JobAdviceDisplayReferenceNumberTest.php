<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Models\JobAdvice;
use App\Models\Quotation;
use PHPUnit\Framework\TestCase;

class JobAdviceDisplayReferenceNumberTest extends TestCase
{
    private function jobAdvice(?string $reference, bool $withContract = true): JobAdvice
    {
        $quotation = new Quotation(['quotation_number' => 'SMG-SQ/26-12/0011']);
        $contract = new Contract(['contract_number' => 'SMG-CA/26-12/0010']);
        $contract->setRelation('quotation', $quotation);

        $jobAdvice = new JobAdvice(['reference_number' => $reference]);
        $jobAdvice->setRelation('contract', $withContract ? $contract : null);
        $jobAdvice->setRelation('quotation', $quotation);

        return $jobAdvice;
    }

    public function test_contract_job_advice_shows_contract_instead_of_source_quotation(): void
    {
        $this->assertSame('SMG-CA/26-12/0010', $this->jobAdvice('SMG-SQ/26-12/0011')->displayReferenceNumber());
        $this->assertSame('SMG-CA/26-12/0010', $this->jobAdvice(null)->displayReferenceNumber());
    }

    public function test_other_references_and_install_free_are_kept(): void
    {
        $this->assertSame('MARS-CT/26-12/0004', $this->jobAdvice('MARS-CT/26-12/0004')->displayReferenceNumber());
        $this->assertSame('SMG-SQ/26-12/0011', $this->jobAdvice('SMG-SQ/26-12/0011', false)->displayReferenceNumber());
    }
}
