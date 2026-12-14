<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Hengky 14 Des 2026 19.46 (MARS-CSR/27-03/0001): tombol BA tertahan + room Cancelled tampak selesai. */
class WebBaSubmitAndCancelledRoomFinishTest extends TestCase
{
    private function showBlade(): string
    {
        return file_get_contents(resource_path('views/operational/job-schedules/show.blade.php'));
    }

    public function test_ba_submit_restores_button_before_showing_the_error(): void
    {
        $js = substr($this->showBlade(), strpos($this->showBlade(), 'function submitDoneJobBa()'));
        $error = substr($js, strpos($js, 'error: function(xhr, textStatus)'), 700);

        $this->assertStringContainsString('timeout: 120000', $js);
        $this->assertLessThan(strpos($error, "Swal.fire('Gagal'"), strpos($error, 'btn.innerHTML = original;'));
        $this->assertStringContainsString('xhr.status === 413', $error);
    }

    public function test_cancelled_room_does_not_inherit_job_finish_time(): void
    {
        $this->assertStringContainsString(
            "\$jobScheduleRoom->completed_at ?? (\$jobScheduleRoom->status === 'cancelled' ? null : \$roomJobSchedule?->completed_at)",
            $this->showBlade()
        );
    }
}
