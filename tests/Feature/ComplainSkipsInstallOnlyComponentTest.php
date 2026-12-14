<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Hengky 14 Des 2026 18.34 (JKT-NR/26-12/0001): Complain dengan material = YES mengeluarkan
 * diffuser (Frequency 0x). Complain hanya mengeluarkan consumable; kedua jalur pembuat MA
 * harus melewati komponen 0x.
 */
class ComplainSkipsInstallOnlyComponentTest extends TestCase
{
    public function test_both_material_issue_generators_skip_frequency_zero_on_complain(): void
    {
        foreach (['JobScheduleController', 'JobAssignScheduleController'] as $controller) {
            $source = file_get_contents(app_path("Http/Controllers/Operational/{$controller}.php"));
            $this->assertMatchesRegularExpression(
                "/isDueAtServiceSequence\(\\\$serviceSequenceNumber\)\) \{\s+continue;\s+\}\s+(\/\/[^\n]*\n\s+)*if \(\\\$jobType === 'complain' && \(int\) \(\\\$detail->service_frequency_multiplier \?\? -1\) === 0\) \{\s+continue;/",
                $source,
                $controller
            );
        }
    }
}
