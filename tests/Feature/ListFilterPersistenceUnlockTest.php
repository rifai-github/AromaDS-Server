<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * QA 30 Nov 2026: Hirarki Data terkunci di filter "Maria1" - reload / klik menu tetap membuka URL
 * berfilter lama, sedangkan kotak filter tabel kosong sehingga filter tidak bisa dilepas.
 */
class ListFilterPersistenceUnlockTest extends TestCase
{
    public function test_menu_links_are_not_rewritten_and_clean_list_clears_saved_filter(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertStringContainsString("if (link.closest('#sidebar')) return;", $layout);
        $this->assertStringContainsString('sessionStorage.removeItem(storageKeyFor(window.location.pathname))', $layout);
    }

    public function test_access_control_shows_active_url_filter_with_a_reset_link(): void
    {
        $view = file_get_contents(resource_path('views/access-control/index.blade.php'));

        $this->assertStringContainsString('Filter aktif:', $view);
        $this->assertStringContainsString("route('access-control.index') }}\" class=\"btn btn-sm btn-outline-secondary\" id=\"clearAccessControlFilter\"", $view);
    }
}
