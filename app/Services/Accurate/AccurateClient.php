<?php

namespace App\Services\Accurate;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for Accurate Online using API Token auth.
 *
 * Every request carries:
 *   Authorization: Bearer <api token>
 *   X-Api-Timestamp: <timestamp string>
 *   X-Api-Signature: base64(HMAC-SHA256(<timestamp string>, <signature secret>))
 *
 * The database host comes from {account_url}/api/api-token.do and is cached
 * for 30 days. When Accurate moves the database it answers 308 on the old host;
 * we then forget the cached host, discover it again, and retry once (we do not
 * follow the redirect blindly, so the token never goes to an unexpected host).
 */
class AccurateClient
{
    private const HOST_CACHE_KEY = 'accurate.database_host';

    private static float $lastRequestAt = 0.0;

    public function isConfigured(): bool
    {
        return filled(config('accurate.api_token')) && filled(config('accurate.signature_secret'));
    }

    /** GET {host}/accurate/api/{path} */
    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, $query);
    }

    /** POST JSON to {host}/accurate/api/{path} */
    public function post(string $path, array $body): array
    {
        return $this->call('POST', $path, $body);
    }

    /** Database host, e.g. https://zeus.accurate.id */
    public function host(): string
    {
        $fixed = trim((string) config('accurate.host'));
        if ($fixed !== '') {
            return rtrim($fixed, '/');
        }

        return Cache::remember(self::HOST_CACHE_KEY, now()->addDays(30), fn () => $this->discoverHost());
    }

    public function forgetHost(): void
    {
        Cache::forget(self::HOST_CACHE_KEY);
    }

    /**
     * Calls api-token.do and returns the host of the database the token belongs to.
     */
    public function discoverHost(): string
    {
        $this->assertConfigured();

        $response = $this->send('POST', config('accurate.account_url').'/api/api-token.do', []);
        $json = $this->decode($response);

        $host = $this->findKey($json['d'] ?? $json, 'host');
        if (! is_string($host) || trim($host) === '') {
            throw new AccurateException('Host database Accurate tidak ditemukan di respons api-token.do.', false);
        }

        return rtrim($host, '/');
    }

    private function call(string $method, string $path, array $data, bool $retriedHost = false): array
    {
        $this->assertConfigured();

        $url = $this->host().'/accurate/api/'.ltrim($path, '/');
        $response = $this->send($method, $url, $data);

        if (in_array($response->status(), [301, 302, 307, 308], true) && ! $retriedHost && blank(config('accurate.host'))) {
            $this->forgetHost();

            return $this->call($method, $path, $data, true);
        }

        return $this->decode($response);
    }

    private function send(string $method, string $url, array $data): Response
    {
        $this->throttle();

        $timestamp = now('Asia/Jakarta')->format('d/m/Y H:i:s');
        $signature = base64_encode(hash_hmac('sha256', $timestamp, (string) config('accurate.signature_secret'), true));

        $request = Http::withHeaders([
            'Authorization' => 'Bearer '.config('accurate.api_token'),
            'X-Api-Timestamp' => $timestamp,
            'X-Api-Signature' => $signature,
            'X-Language-Profile' => 'US',
            'Accept' => 'application/json',
        ])
            ->timeout(max((int) config('accurate.timeout', 30), 1))
            ->withOptions(['allow_redirects' => false]);

        try {
            return $method === 'GET'
                ? $request->get($url, $data)
                : $request->asJson()->post($url, $data);
        } catch (ConnectionException $e) {
            throw new AccurateException('Tidak bisa terhubung ke Accurate: '.$e->getMessage(), true, $e);
        }
    }

    private function decode(Response $response): array
    {
        $status = $response->status();
        $json = $response->json();

        if ($status === 429 || $status >= 500) {
            throw new AccurateException("Accurate sedang sibuk/bermasalah (HTTP {$status}).", true);
        }

        if (! is_array($json)) {
            throw new AccurateException("Respons Accurate tidak valid (HTTP {$status}).", $status >= 500);
        }

        if ($status === 401 || $status === 403) {
            throw new AccurateException('Akses Accurate ditolak: '.$this->messageFrom($json), true);
        }

        if (($json['s'] ?? null) !== true) {
            $message = $this->messageFrom($json);

            // Accurate rejections (e.g. customer/item not found, rate limit) are
            // retried with back-off up to ACCURATE_MAX_ATTEMPTS: the team may fix
            // the master data in Accurate, after which the next try succeeds.
            throw new AccurateException($message !== '' ? $message : "Accurate menolak permintaan (HTTP {$status}).", true);
        }

        return $json;
    }

    private function messageFrom(array $json): string
    {
        $raw = $json['d'] ?? $json['error_description'] ?? $json['error'] ?? $json['message'] ?? '';
        if (is_array($raw)) {
            $raw = implode('; ', array_map(fn ($item) => is_scalar($item) ? (string) $item : json_encode($item), $raw));
        }

        return trim((string) $raw);
    }

    private function findKey(mixed $data, string $key): mixed
    {
        if (! is_array($data)) {
            return null;
        }

        if (array_key_exists($key, $data) && is_string($data[$key])) {
            return $data[$key];
        }

        foreach ($data as $value) {
            $found = $this->findKey($value, $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function throttle(): void
    {
        $gapMs = (int) config('accurate.min_interval_ms', 150);
        if ($gapMs <= 0) {
            return;
        }

        $elapsedMs = (microtime(true) - self::$lastRequestAt) * 1000;
        if ($elapsedMs < $gapMs) {
            usleep((int) (($gapMs - $elapsedMs) * 1000));
        }

        self::$lastRequestAt = microtime(true);
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new AccurateException('ACCURATE_API_TOKEN / ACCURATE_SIGNATURE_SECRET belum diisi di .env.', false);
        }
    }
}
