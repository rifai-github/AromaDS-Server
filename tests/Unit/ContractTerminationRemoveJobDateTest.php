<?php

namespace Tests\Unit;

use App\Models\ContractTermination;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContractTerminationRemoveJobDateTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function remove_job_follows_expected_terminate_date_but_never_before_today(): void
    {
        Carbon::setTestNow('2026-12-11 12:22:00');

        $this->assertSame('2026-12-22', (new ContractTermination(['expected_termination_date' => '2026-12-22']))->removeJobDate());
        $this->assertSame('2026-12-11', (new ContractTermination(['expected_termination_date' => '2026-12-01']))->removeJobDate());
        $this->assertSame('2026-12-14', (new ContractTermination)->removeJobDate(), 'termination lama tanpa tanggal: approve + 3 hari');
    }
}
