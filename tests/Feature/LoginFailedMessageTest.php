<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 9 Des 2026 19.40: semua login gagal hanya menampilkan "Username dan atau Password
 * tidak sesuai" — status akun (nonaktif/dibekukan) tidak boleh terbaca dari pesan login.
 */
class LoginFailedMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('username')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_frozen')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert([
            ['name' => 'Nonaktif', 'username' => 'nonaktif01', 'password' => Hash::make('rahasia123'), 'is_active' => false, 'is_frozen' => false],
            ['name' => 'Beku', 'username' => 'beku01', 'password' => Hash::make('rahasia123'), 'is_active' => true, 'is_frozen' => true],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_every_failed_web_and_mobile_login_shows_the_same_message(): void
    {
        $cases = [
            'akun tidak ada' => ['email' => 'tidakada', 'password' => 'rahasia123'],
            'akun nonaktif' => ['email' => 'nonaktif01', 'password' => 'rahasia123'],
            'akun dibekukan' => ['email' => 'beku01', 'password' => 'salahsalah'],
            'password terlalu pendek' => ['email' => 'nonaktif01', 'password' => '123'],
        ];

        foreach (['/login', '/api/login'] as $url) {
            foreach ($cases as $label => $payload) {
                $this->postJson($url, $payload)
                    ->assertStatus(401)
                    ->assertJson(['status' => 'error', 'message' => AuthController::LOGIN_FAILED_MESSAGE], "{$url} {$label}");
            }
        }

        $this->assertSame('Username dan atau Password tidak sesuai', AuthController::LOGIN_FAILED_MESSAGE);
    }
}
