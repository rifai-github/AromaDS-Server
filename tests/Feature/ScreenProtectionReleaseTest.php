<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ScreenProtectionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 6 Des 2026: proteksi layar (screenshot, klik kanan, copy) bisa dilepas sementara untuk
 * semua user dari Hirarki Data, lalu diaktifkan lagi tanpa mengubah izin per user.
 */
class ScreenProtectionReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->text('description')->nullable();
            $table->string('type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        ScreenProtectionService::flushMemo();
    }

    protected function tearDown(): void
    {
        ScreenProtectionService::flushMemo();
        parent::tearDown();
    }

    public function test_release_lets_protected_users_screenshot_and_reactivating_restores_them(): void
    {
        $protected = new User(['screenshot_allowed' => false]);
        $allowed = new User(['screenshot_allowed' => true]);
        $service = app(ScreenProtectionService::class);

        $this->assertFalse($service->isReleased(), 'Default: proteksi aktif');
        $this->assertFalse($protected->canTakeScreenshot());
        $this->assertTrue($allowed->canTakeScreenshot());

        $service->setReleased(true, 'Hengky');
        $this->assertTrue($protected->canTakeScreenshot(), 'Dilepas: semua user bebas');
        $this->assertFalse((bool) $protected->screenshot_allowed, 'Izin per user tidak diubah');
        $this->assertStringContainsString('dilepas untuk semua user oleh Hengky', $service->state()['note']);

        $service->setReleased(false, 'Hengky');
        $this->assertFalse($protected->canTakeScreenshot(), 'Diaktifkan lagi: kembali terproteksi');
        $this->assertTrue($allowed->canTakeScreenshot());
        $this->assertSame(1, DB::table('system_settings')->where('key', ScreenProtectionService::KEY)->count());
    }

    public function test_missing_settings_table_keeps_protection_on(): void
    {
        Schema::drop('system_settings');

        $this->assertFalse(app(ScreenProtectionService::class)->isReleased());
        $this->assertFalse((new User(['screenshot_allowed' => false]))->canTakeScreenshot());
    }
}
