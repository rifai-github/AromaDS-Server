<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SingleSessionManager
{
    protected static ?bool $hasUserSessionsTable = null;

    public function __construct(
        protected AccessControlService $accessControlService
    ) {
    }

    public function registerCurrentSession(User $user, Request $request): void
    {
        $sessionId = $request->session()->getId();

        if (!$user->multi_login) {
            $this->forgetOtherSessions($user, $sessionId);
            Cache::put($this->cacheKey($user), $sessionId, now()->addMinutes(config('session.lifetime', 120)));
        }

        if (!$this->hasUserSessionsTable()) {
            return;
        }

        $this->syncUserSessionRecord($user, $request, $sessionId);
    }

    public function hasActiveWebSession(User $user): bool
    {
        if ($user->multi_login) {
            return false;
        }

        $cachedSessionId = Cache::get($this->cacheKey($user));

        if (!empty($cachedSessionId)) {
            if (!$this->hasUserSessionsTable()) {
                return true;
            }

            $hasActiveCachedSession = UserSession::where('last_activity', '>', $this->activeSessionThreshold($user))
                ->where('user_id', $user->id)
                ->where('session_id', $cachedSessionId)
                ->exists();

            if ($hasActiveCachedSession) {
                return true;
            }

            Cache::forget($this->cacheKey($user));
        }

        if (!$this->hasUserSessionsTable()) {
            return false;
        }

        $activeSession = UserSession::where('last_activity', '>', $this->activeSessionThreshold($user))
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->first();

        if (!$activeSession) {
            return false;
        }

        Cache::put($this->cacheKey($user), $activeSession->session_id, now()->addMinutes(config('session.lifetime', 120)));

        return true;
    }

    /**
     * Kapan sesi aktif user di perangkat lain dianggap selesai (aktivitas terakhir + idle timeout).
     * Dipakai pesan login ditolak supaya user tahu kapan bisa coba lagi tanpa admin
     * (tim 7 Des 2026: tutup tab/browser bukan logout, akun tetap terkunci sampai idle habis).
     */
    public function activeWebSessionEndsAt(User $user): ?\Illuminate\Support\Carbon
    {
        if ($user->multi_login || ! $this->hasUserSessionsTable()) {
            return null;
        }

        $lastActivity = UserSession::where('user_id', $user->id)
            ->where('last_activity', '>', $this->activeSessionThreshold($user))
            ->max('last_activity');

        if (! $lastActivity) {
            return null;
        }

        $idleTimeout = max(1, (int) $this->accessControlService->getIdleTimeout($user));

        return \Illuminate\Support\Carbon::createFromTimestamp((int) $lastActivity, config('app.timezone'))
            ->addMinutes($idleTimeout);
    }

    public function touchCurrentSession(User $user, Request $request): void
    {
        $sessionId = $request->session()->getId();

        if (!$user->multi_login) {
            Cache::put($this->cacheKey($user), $sessionId, now()->addMinutes(config('session.lifetime', 120)));
        }

        if (!$this->hasUserSessionsTable()) {
            return;
        }

        try {
            $updated = UserSession::where('session_id', $sessionId)
                ->where('user_id', $user->id)
                ->update($this->userSessionPayload($user, $request));

            if ($updated === 0) {
                $this->syncUserSessionRecord($user, $request, $sessionId);
            }
        } catch (\Throwable $e) {
            \Log::warning('SingleSessionManager: Failed to touch user session', [
                'user_id' => $user->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether the current session has been idle longer than the user's
     * configured idle timeout. Applies to every user (multi_login or not) -
     * each session is tracked independently by session_id.
     */
    public function isSessionIdle(User $user, Request $request): bool
    {
        if (!$this->hasUserSessionsTable()) {
            return false;
        }

        $sessionId = $request->session()->getId();

        $session = UserSession::where('session_id', $sessionId)
            ->where('user_id', $user->id)
            ->first();

        if (!$session || $session->last_activity === null) {
            return false;
        }

        return $session->last_activity->getTimestamp() <= $this->activeSessionThreshold($user);
    }

    public function isCurrentSessionValid(User $user, Request $request): bool
    {
        if ($user->multi_login) {
            return true;
        }

        $sessionId = $request->session()->getId();
        $expectedSessionId = Cache::get($this->cacheKey($user));

        if (!empty($expectedSessionId)) {
            return hash_equals((string) $expectedSessionId, (string) $sessionId);
        }

        if (!$this->hasUserSessionsTable()) {
            return true;
        }

        return UserSession::where('session_id', $sessionId)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function forgetCurrentSession(?User $user, ?string $sessionId): void
    {
        if (!$user || !$sessionId) {
            return;
        }

        if (!$user->multi_login) {
            $expectedSessionId = Cache::get($this->cacheKey($user));

            if ((string) $expectedSessionId === (string) $sessionId) {
                Cache::forget($this->cacheKey($user));
            }
        }

        if ($this->hasUserSessionsTable()) {
            try {
                UserSession::where('session_id', $sessionId)
                    ->where('user_id', $user->id)
                    ->delete();
            } catch (\Throwable $e) {
                \Log::warning('SingleSessionManager: Failed to forget current user session', [
                    'user_id' => $user->id,
                    'session_id' => $sessionId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function forgetOtherSessions(User $user, string $currentSessionId): void
    {
        if ($this->hasUserSessionsTable()) {
            try {
                UserSession::where('user_id', $user->id)
                    ->where('session_id', '!=', $currentSessionId)
                    ->delete();
            } catch (\Throwable $e) {
                \Log::warning('SingleSessionManager: Failed to forget other user sessions', [
                    'user_id' => $user->id,
                    'session_id' => $currentSessionId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function syncUserSessionRecord(User $user, Request $request, string $sessionId): void
    {
        try {
            UserSession::updateOrCreate(
                ['session_id' => $sessionId],
                $this->userSessionPayload($user, $request)
            );
        } catch (\Throwable $e) {
            \Log::warning('SingleSessionManager: Failed to sync user session record', [
                'user_id' => $user->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function userSessionPayload(User $user, Request $request): array
    {
        return [
            'user_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            // The existing user_sessions table stores last_activity as an integer unix timestamp.
            'last_activity' => now()->timestamp,
        ];
    }

    protected function activeSessionThreshold(User $user): int
    {
        $idleTimeout = max(1, (int) $this->accessControlService->getIdleTimeout($user));

        return now()->subMinutes($idleTimeout)->timestamp;
    }

    protected function cacheKey(User $user): string
    {
        return 'single_login_active_session:' . $user->id;
    }

    protected function hasUserSessionsTable(): bool
    {
        if (self::$hasUserSessionsTable !== null) {
            return self::$hasUserSessionsTable;
        }

        return self::$hasUserSessionsTable = Schema::hasTable('user_sessions');
    }
}
