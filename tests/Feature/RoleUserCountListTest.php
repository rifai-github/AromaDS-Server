<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * QA 30 Nov 2026: User Count di Master Role bisa diklik untuk melihat daftar user role itu.
 * Datanya dari endpoint show role (AJAX) yang sudah memuat relasi users.
 */
class RoleUserCountListTest extends TestCase
{
    public function test_user_count_opens_the_user_list(): void
    {
        $view = file_get_contents(resource_path('views/system/roles/index.blade.php'));
        $controller = file_get_contents(app_path('Http/Controllers/System/RoleController.php'));

        $this->assertStringContainsString('showRoleUsers({{ $role->id }}, @js($role->name))', $view);
        $this->assertStringContainsString('event.stopPropagation()', $view);
        $this->assertStringContainsString('function showRoleUsers(id, roleName)', $view);
        $this->assertStringContainsString("Role::with(['users',", $controller);
    }
}
