<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 8 Des 2026: Master Company PT Pink Services berubah jadi "X" karena blok route
 * "Frontend API Routes (no middleware for testing)" di routes/api.php bisa dipanggil tanpa login
 * (6 Des ada pihak luar yang membuat company uji dan menimpa company 7 lewat PUT /api/companies/7).
 */
class PublicApiRoutesRequireLoginTest extends TestCase
{
    /**
     * Route yang memang boleh dibuka tanpa login. Tambah di sini hanya kalau sengaja publik.
     */
    private const PUBLIC_URIS = [
        '/',
        'login',
        'logout',
        'up',
        'csrf-token',
        'sanctum/csrf-cookie',
        'api/login',
        'api/logout',
        'email/verify/{token}',
        'sign/contract/{token}',
        'sign/contract/{token}/document',
    ];

    private const PUBLIC_PREFIXES = [
        'api/v1/location/',
        'api/v1/regions/',
        '_ignition/',
        'storage/',
    ];

    public function test_former_testing_routes_reject_guests(): void
    {
        $this->postJson('/api/companies', ['name' => 'X', 'status' => 'active', 'company_type' => 'pt'])->assertUnauthorized();
        $this->putJson('/api/companies/7', ['name' => 'X', 'status' => 'active', 'company_type' => 'pt'])->assertUnauthorized();
        $this->postJson('/api/companies/bulk-delete', ['ids' => [7]])->assertUnauthorized();
        $this->getJson('/api/companies')->assertUnauthorized();
        $this->putJson('/api/billing-groups/1', [])->assertUnauthorized();
        $this->deleteJson('/api/billing-groups/1')->assertUnauthorized();
        $this->postJson('/api/contracts/1/billing-groups', [])->assertUnauthorized();
        $this->getJson('/api/users')->assertUnauthorized();
        $this->getJson('/api/customers')->assertUnauthorized();
        $this->getJson('/api/customer-contacts')->assertUnauthorized();
        $this->getJson('/api/teams-test')->assertUnauthorized();
    }

    public function test_every_other_route_requires_login(): void
    {
        $open = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (in_array($uri, self::PUBLIC_URIS, true)) {
                continue;
            }
            foreach (self::PUBLIC_PREFIXES as $prefix) {
                if (str_starts_with($uri, $prefix)) {
                    continue 2;
                }
            }

            $middleware = collect($route->gatherMiddleware())->map(fn ($m) => is_string($m) ? $m : '');
            // permission:... (CheckPermission) juga menolak tamu - redirect ke login.
            $guarded = $middleware->contains(fn ($m) => $m === 'auth'
                || str_starts_with($m, 'auth:')
                || str_starts_with($m, 'permission:')
                || str_contains($m, 'Middleware\\Authenticate'));

            if (! $guarded) {
                $open[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame([], $open, "Route berikut bisa diakses tanpa login:\n".implode("\n", $open));
    }
}
