<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Hengky 14 Des 2026 19.58 (MARS-CA/26-12/0003 periode 5): DPF di Job View hanya mengenai satu
 * dari dua job di baris; job satunya tetap New Job dan masih bisa di-Material Assign.
 */
class JobViewDpfCoversWholeRowTest extends TestCase
{
    public function test_suspend_and_dpf_send_every_job_of_the_row(): void
    {
        $view = file_get_contents(resource_path('views/operational/job-schedules/index.blade.php'));

        $this->assertStringContainsString('data-job-ids="{{ $groupedJobIds }}"', $view);
        $this->assertStringContainsString("->merge(\$job->allGroupedRooms->pluck('job_schedule_id'))", $view);
        $this->assertStringContainsString("const visitLevelActions = ['suspend', 'unsuspend', 'dpf'];", $view);
        $this->assertStringContainsString("visitLevelActions.includes(actionType) && cb.dataset.jobIds ? cb.dataset.jobIds.split(',') : [cb.value]", $view);
    }
}
