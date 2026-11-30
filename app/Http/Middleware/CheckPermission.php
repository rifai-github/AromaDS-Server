<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckPermission
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @param  string  ...$permissions
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next, ...$permissions)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();

        // Admin sistem & Management melewati semua cek. Nama role dicocokkan persis
        // (User::bypassesPermissionChecks); dulu role apa pun yang namanya MENGANDUNG "admin"
        // (mis. "Admin Cabang", "Marketing Admin") ikut lolos — Audit Master Role 27 Nov 2026.
        if ($user->bypassesPermissionChecks()) {
            return $next($request);
        }

        $permissions = $this->permissionsForWriteAction($request, $permissions);

        if (!$user->hasAnyPermission($permissions)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. You do not have the required permission to access this resource.',
                    'error' => 'permission_denied'
                ], 403);
            }
            abort(403, 'Unauthorized. You do not have the required permission to access this resource.');
        }

        return $next($request);
    }

    /** Aksi controller yang menulis data => kolom Master Role yang wajib dicentang. */
    private const WRITE_ACTIONS = [
        'create' => 'create',
        'store' => 'create',
        'edit' => 'update',
        'update' => 'update',
        'destroy' => 'delete',
    ];

    /** @var array<string, bool> */
    private array $permissionExistsCache = [];

    /**
     * Tim 30 Nov 2026: banyak Route::resource hanya dijaga izin ".view", sehingga role yang
     * dicentang View saja ikut bisa create/edit/delete (mis. Company Virtual Account). Untuk aksi
     * tulis pada route seperti itu, yang dicek adalah izin aksinya (".create"/".update"/".delete").
     * Bila izin aksi itu tidak ada sama sekali di master permission, perilaku lama dipertahankan
     * supaya menu tanpa kolom aksi tidak terkunci untuk semua role.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    private function permissionsForWriteAction(Request $request, array $permissions): array
    {
        $route = $request->route();
        $action = $route ? (self::WRITE_ACTIONS[$route->getActionMethod()] ?? null) : null;
        if ($action === null || $permissions === []) {
            return $permissions;
        }

        $mapped = [];
        foreach ($permissions as $permission) {
            if (! str_ends_with($permission, '.view')) {
                return $permissions;
            }

            $base = substr($permission, 0, -strlen('.view'));
            $mapped[] = $base.'.'.$action;
            if ($action === 'update') {
                $mapped[] = $base.'.edit';
            }
            if ($action === 'create') {
                $mapped[] = $base.'.add';
            }
        }

        return $this->anyPermissionDefined($mapped) ? $mapped : $permissions;
    }

    /**
     * @param  array<int, string>  $names
     */
    private function anyPermissionDefined(array $names): bool
    {
        $key = implode('|', $names);
        if (array_key_exists($key, $this->permissionExistsCache)) {
            return $this->permissionExistsCache[$key];
        }

        $candidates = $names;
        foreach ($names as $name) {
            foreach (\App\Models\User::MASTER_ROLE_UI_MODULES as $module) {
                if (! str_starts_with($name, $module.'.')) {
                    $candidates[] = $module.'.'.$name;
                }
            }
        }

        try {
            $exists = \App\Models\Permission::query()->whereIn('name', array_unique($candidates))->exists();
        } catch (\Throwable) {
            $exists = false;
        }

        return $this->permissionExistsCache[$key] = $exists;
    }
}
