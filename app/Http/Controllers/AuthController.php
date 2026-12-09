<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\SingleSessionManager;

class AuthController extends Controller
{
    protected $accessControlService;
    protected $singleSessionManager;

    public function __construct(
        AccessControlService $accessControlService,
        SingleSessionManager $singleSessionManager
    )
    {
        $this->accessControlService = $accessControlService;
        $this->singleSessionManager = $singleSessionManager;
    }
    public function showLogin()
    {
        if (Auth::check()) {
            $user = Auth::user();
            $redirectUrl = $this->getRedirectUrlByRole($user);
            return redirect($redirectUrl);
        }
        return view('auth.login');
    }

    /**
     * Pak Hengky 9 Des 2026 19.40: semua login gagal cukup satu pesan ini (akun tak ada, password
     * salah, nonaktif, dibekukan, di luar jam login). Alasan asli tetap dicatat di Login History.
     */
    public const LOGIN_FAILED_MESSAGE = 'Username dan atau Password tidak sesuai';

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string', // Changed from 'email' to 'string' to allow username
            'password' => 'required|min:6'
        ]);

        if ($validator->fails()) {
            // Password < 6 karakter pasti salah: pesan sama dengan login gagal lainnya.
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE,
            ], 401);
        }

        $loginField = $request->input('email');
        $password = $request->input('password');

        // Try to find user by email or username
        $user = User::where('email', $loginField)
                   ->orWhere('username', $loginField)
                   ->first();

        // Check if user exists
        if (!$user) {
            // Log failed login attempt - user not found
            $this->logLoginAttempt($request, null, false, 'User tidak ditemukan', $loginField);
            
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check if user is active
        if (!$user->is_active) {
            // Log failed login attempt - inactive account
            $this->logLoginAttempt($request, $user->id, false, 'Akun tidak aktif', $loginField);
            
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check if user is frozen
        if ($user->is_frozen) {
            // Log failed login attempt - frozen account
            $this->logLoginAttempt($request, $user->id, false, 'Akun dibekukan', $loginField);
            
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check login time restrictions (Check for permission to bypass)
        if (!$user->hasPermission('system.admin.view')) {
            if (!$this->accessControlService->canLoginAtTime($user)) {
                // Log failed login attempt - restricted time
                $this->logLoginAttempt($request, $user->id, false, 'Waktu login tidak diizinkan', $loginField);
                
                return response()->json([
                    'status' => 'error',
                    'message' => self::LOGIN_FAILED_MESSAGE
                ], 401);
            }
        }

        if (!Hash::check($password, $user->password)) {
            // Log failed login attempt - wrong password
            $this->logLoginAttempt($request, $user->id, false, 'Password salah', $loginField);

            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        if ($this->singleSessionManager->hasActiveWebSession($user)) {
            $this->logLoginAttempt($request, $user->id, false, 'User masih login di perangkat lain', $loginField);

            // Tim 7 Des 2026: tutup tab/browser tidak sama dengan logout; sesi lama tetap aktif
            // sampai idle timeout. Beri tahu jam akun terbuka sendiri.
            $endsAt = $this->singleSessionManager->activeWebSessionEndsAt($user);
            $message = 'Akun ini masih aktif di perangkat lain. Silakan logout dari perangkat tersebut terlebih dahulu';
            $message .= $endsAt
                ? ', atau coba lagi setelah pukul '.$endsAt->format('H:i').' (otomatis terbuka bila perangkat lain tidak dipakai).'
                : ' atau hubungi administrator.';

            return response()->json([
                'status' => 'error',
                'message' => $message,
            ], 409);
        }

        // Attempt authentication
        Auth::login($user, $request->filled('remember'));

        if (Auth::check()) {
            $request->session()->regenerate();
            $user = Auth::user();

            $this->singleSessionManager->registerCurrentSession($user, $request);
            
            // Log successful login
            $this->logLoginAttempt($request, $user->id, true, null);

            // Determine redirect URL based on user role. Link tanda tangan Pihak Pink yang dibuka
            // sebelum login (PublicContractSignatureController) dikembalikan ke link itu.
            $redirectUrl = $request->hasSession()
                ? $request->session()->pull(\App\Http\Controllers\PublicContractSignatureController::INTENDED_SESSION_KEY)
                : null;
            $redirectUrl = $redirectUrl ?: $this->getRedirectUrlByRole($user);

            return response()->json([
                'status' => 'success',
                'message' => 'Login berhasil',
                'data' => [
                    'user' => $user,
                    'redirect' => $redirectUrl
                ]
            ]);
        }

        $this->logLoginAttempt($request, $user->id, false, 'Login gagal', $loginField);

        return response()->json([
            'status' => 'error',
            'message' => self::LOGIN_FAILED_MESSAGE
        ], 401);
    }
    
    /**
     * Log login attempt with location and device info
     */
    protected function logLoginAttempt(Request $request, $userId, $isSuccessful, $failureReason = null, $attemptedIdentifier = null)
    {
        try {
            $userAgent = $request->userAgent();
            $location = $this->parseUserAgentForLocation($userAgent, $request->ip());
            
            \App\Models\LoginHistory::create([
                'user_id' => $userId,
                'attempted_identifier' => $attemptedIdentifier,
                'ip_address' => $request->ip(),
                'user_agent' => $userAgent,
                'location' => $location,
                'login_at' => now(),
                'is_successful' => $isSuccessful,
                'failure_reason' => $failureReason
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to create login history: ' . $e->getMessage());
        }
    }
    
    /**
     * Parse user agent to get browser and OS info for location display
     */
    protected function parseUserAgentForLocation($userAgent, $ipAddress)
    {
        // Check for localhost
        if ($ipAddress === '127.0.0.1' || $ipAddress === '::1') {
            $ipLocation = 'Localhost';
        } else {
            $ipLocation = $ipAddress;
        }
        
        // Parse browser
        $browser = 'Unknown Browser';
        if (preg_match('/MSIE|Trident/i', $userAgent)) {
            $browser = 'Internet Explorer';
        } elseif (preg_match('/Firefox/i', $userAgent)) {
            $browser = 'Firefox';
        } elseif (preg_match('/Chrome/i', $userAgent) && !preg_match('/Edge|Edg/i', $userAgent)) {
            $browser = 'Chrome';
        } elseif (preg_match('/Safari/i', $userAgent) && !preg_match('/Chrome/i', $userAgent)) {
            $browser = 'Safari';
        } elseif (preg_match('/Edge|Edg/i', $userAgent)) {
            $browser = 'Edge';
        } elseif (preg_match('/Opera|OPR/i', $userAgent)) {
            $browser = 'Opera';
        }
        
        // Parse OS
        $os = 'Unknown OS';
        if (preg_match('/Windows NT 10/i', $userAgent)) {
            $os = 'Windows 10/11';
        } elseif (preg_match('/Windows NT 6.3/i', $userAgent)) {
            $os = 'Windows 8.1';
        } elseif (preg_match('/Windows NT 6.2/i', $userAgent)) {
            $os = 'Windows 8';
        } elseif (preg_match('/Windows NT 6.1/i', $userAgent)) {
            $os = 'Windows 7';
        } elseif (preg_match('/Windows/i', $userAgent)) {
            $os = 'Windows';
        } elseif (preg_match('/Mac OS X/i', $userAgent)) {
            $os = 'macOS';
        } elseif (preg_match('/Linux/i', $userAgent) && preg_match('/Android/i', $userAgent)) {
            $os = 'Android';
        } elseif (preg_match('/Linux/i', $userAgent)) {
            $os = 'Linux';
        } elseif (preg_match('/iPhone|iPad|iPod/i', $userAgent)) {
            $os = 'iOS';
        }
        
        return "{$browser} on {$os}";
    }

    /**
     * API Login with Sanctum Token
     */
    public function apiLogin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string',
            'password' => 'required|min:6'
        ]);

        if ($validator->fails()) {
            // Password < 6 karakter pasti salah: pesan sama dengan login gagal lainnya.
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE,
            ], 401);
        }

        $loginField = $request->input('email');
        $password = $request->input('password');

        // Try to find user by email or username
        $user = User::where('email', $loginField)
                   ->orWhere('username', $loginField)
                   ->first();

        // Check if user exists
        if (!$user || !\Hash::check($password, $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check if user is active
        if (!$user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check if user is frozen
        if ($user->is_frozen) {
            return response()->json([
                'status' => 'error',
                'message' => self::LOGIN_FAILED_MESSAGE
            ], 401);
        }

        // Check login time restrictions (Check for permission to bypass)
        if (!$user->hasPermission('admin.view')) {
            if (!$this->accessControlService->canLoginAtTime($user)) {
                return response()->json([
                    'status' => 'error',
                    'message' => self::LOGIN_FAILED_MESSAGE
                ], 401);
            }
        }

        // Create token
        $token = $user->createToken('mobile-app')->plainTextToken;

        // Get role as string
        $role = 'Staff';
        try {
            $userRole = $user->roles()->first();
            if ($userRole) {
                $role = $userRole->name;
            } elseif ($user->department_name) {
                $role = $user->department_name;
            }
        } catch (\Exception $e) {
            \Log::warning('Failed to get user role: ' . $e->getMessage());
        }

        // Get photo path - return relative path that mobile app can construct URL from
        $photoPath = null;
        if ($user->photo_file_path && !empty(trim($user->photo_file_path))) {
            // Return just the path without 'uploads/' prefix, mobile app will add it
            $photoPath = $user->photo_file_path;
        }

        $user->loadMissing('branch');
        $branchName = trim((string) ($user->branch_name ?: $user->branch?->name));

        return response()->json([
            'status' => 'success',
            'message' => 'Login berhasil',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name ?? '',
                'username' => $user->username ?? $user->email ?? '',
                'email' => $user->email ?? '',
                'phone' => $user->phone ?? '',
                'role' => $role,
                'team' => $this->mobileTeamLabel($user),
                'area' => $branchName !== '' ? 'Area '.$branchName : '-',
                'photo_path' => $photoPath,
            ]
        ]);
    }

    /**
     * API Logout
     */
    public function apiLogout(Request $request)
    {
        // Check if user is authenticated
        $user = $request->user();
        
        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logout berhasil'
        ]);
    }

    public function logout(Request $request)
    {
        try {
            // Log logout activity
            if (Auth::check()) {
                $user = Auth::user();
                
                // Update login history with logout time
                try {
                    // Hanya baris login yang berhasil: dulu logout tercatat di baris percobaan
                    // gagal terakhir, jadi riwayat login sukses tak pernah punya jam logout.
                    $latestLogin = \App\Models\LoginHistory::where('user_id', $user->id)
                        ->where('is_successful', true)
                        ->whereNull('logout_at')
                        ->latest('login_at')
                        ->first();
                    
                    if ($latestLogin) {
                        $latestLogin->update([
                            'logout_at' => now(),
                            'ip_address' => $request->ip(),
                            'user_agent' => $request->userAgent()
                        ]);
                    }
                } catch (\Exception $e) {
                    // Log error but don't prevent logout
                    \Log::error('Failed to update logout history: ' . $e->getMessage());
                }
            }
            
            // Perform logout
            $sessionId = $request->hasSession() ? $request->session()->getId() : null;
            $user = Auth::user();

            $this->singleSessionManager->forgetCurrentSession($user, $sessionId);
            Auth::logout();
            
            // Invalidate session (only if session exists)
            try {
                if ($request->hasSession()) {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
            } catch (\Exception $e) {
                // If session is already invalid, just continue
                \Log::warning('Session already invalid during logout: ' . $e->getMessage());
            }
            
            // Return appropriate response based on request type
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Logout berhasil',
                    'redirect' => route('login')
                ]);
            }
            
            return redirect()->route('login')->with('success', 'Logout berhasil');
            
        } catch (\Exception $e) {
            \Log::error('Logout error: ' . $e->getMessage());
            
            // Force logout even if there's an error
            try {
                Auth::logout();
                if ($request->hasSession()) {
                    $request->session()->invalidate();
                }
            } catch (\Exception $logoutError) {
                // Ignore logout errors
                \Log::warning('Error during force logout: ' . $logoutError->getMessage());
            }
            
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Logout berhasil',
                    'redirect' => route('login')
                ]);
            }
            
            return redirect()->route('login');
        }
    }

    public function dashboard()
    {
        $user = Auth::user();
        
        // Redirect to role-specific dashboard
        $redirectUrl = $this->getRedirectUrlByRole($user);
        
        // If redirect URL is different from current route, redirect
        if ($redirectUrl !== route('dashboard')) {
            return redirect($redirectUrl);
        }
        
        // Add your dashboard logic here
        return view('dashboard', compact('user'));
    }

    /**
     * Get redirect URL based on user role
     */
    private function getRedirectUrlByRole($user)
    {
        // Audit Master Role 27 Nov 2026: role yang sengaja diberi "Dashboard Utama" mendarat di
        // /dashboard, bukan di dashboard modul. Tim 1 Des 2026: system.admin.view tidak lagi
        // membawa ke /dashboard; hanya centang Dashboard yang menentukan.
        if (\App\Http\Controllers\DashboardController::canView($user)) {
            return route('dashboard');
        }

        if ($user->hasPermission('marketing.dashboard.view')) {
            return route('marketing.dashboard');
        }
        
        if ($user->hasPermission('operational.dashboard.view')) {
            return route('operational.dashboard');
        }
        
        if ($user->hasPermission('finance.dashboard.view')) {
            return route('finance.dashboard');
        }
        
        if ($user->hasPermission('warehouse.dashboard.view')) {
            return route('warehouse.dashboard');
        }

        // QA 26 Nov 2026: Dashboard utama bisa ditutup per role; user tanpa aksesnya diarahkan
        // ke halaman yang boleh ia buka, bukan ke /dashboard.
        return \App\Http\Controllers\DashboardController::canView($user)
            ? route('dashboard')
            : \App\Http\Controllers\DashboardController::landingUrlFor($user);
    }

    /**
     * Field "Tim" di profil APK. QA 26 Nov 2026: dulu diisi nama departemen ("Logistik"),
     * padahal yang dimaksud tim dari Master Team ("Tim Service Ops"). Sumbernya sama dengan
     * daftar job APK: tim yang dipimpin user + keanggotaan aktif di tim yang aktif.
     */
    private function mobileTeamLabel(User $user): string
    {
        $teamNames = \Illuminate\Support\Facades\DB::table('teams')
            ->where('team_head_id', $user->id)
            ->where('active_status', true)
            ->whereNull('deleted_at')
            ->pluck('team_name')
            ->merge(
                \Illuminate\Support\Facades\DB::table('team_members')
                    ->join('teams', 'teams.id', '=', 'team_members.team_id')
                    ->where('team_members.user_id', $user->id)
                    ->where('team_members.is_active', true)
                    ->where('teams.active_status', true)
                    ->whereNull('teams.deleted_at')
                    ->pluck('teams.team_name')
            )
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique()
            ->values();

        return $teamNames->isNotEmpty() ? $teamNames->implode(', ') : ($user->department_name ?? 'Teknisi');
    }
}
