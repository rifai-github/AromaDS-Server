<?php

namespace Tests\Feature;

use App\Models\Role;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pak Hengky 9 Des 2026: role baru harus langsung muncul di dropdown Roles Master User. */
class RoleUserDropdownCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('permissions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('system_reserved')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('roles');

        parent::tearDown();
    }

    public function test_creating_updating_and_deleting_a_role_clears_the_user_form_role_cache(): void
    {
        Cache::put('user:index:roles', collect(['lama']), 300);
        $role = Role::create(['name' => 'Invoice-AR-Tax', 'is_active' => true]);
        $this->assertFalse(Cache::has('user:index:roles'));

        Cache::put('user:index:roles', collect(['lama']), 300);
        $role->update(['is_active' => false]);
        $this->assertFalse(Cache::has('user:index:roles'));

        Cache::put('user:index:roles', collect(['lama']), 300);
        $role->delete();
        $this->assertFalse(Cache::has('user:index:roles'));
    }
}
