<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 4 Des 2026: login prod gagal "Terjadi kesalahan" (27x POST /login = 419) karena halaman login
 * yang dibuka lama membawa token CSRF basi. Halaman login kini mengambil token baru dan mengirim
 * ulang sekali, serta menampilkan pesan server untuk 401/409/429.
 */
class LoginPageStaleCsrfTest extends TestCase
{
    public function test_csrf_token_endpoint_returns_the_session_token(): void
    {
        $response = $this->get('/csrf-token');

        $response->assertOk();
        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($response->json('token'), $response->headers->get('X-CSRF-TOKEN'));
    }

    public function test_login_page_retries_once_with_a_fresh_token_on_419(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString(route('csrf-token'), $html);
        $this->assertStringContainsString('xhr.status === 419 && !retried', $html);
        $this->assertStringContainsString('sendLogin(email, password, remember, true)', $html);
        $this->assertStringContainsString('Sesi halaman login sudah habis', $html);
        // 409 "masih aktif di perangkat lain" dan pesan server lain tidak lagi ditelan pesan umum.
        $this->assertStringContainsString('serverMessage && xhr.status < 500', $html);
    }
}
