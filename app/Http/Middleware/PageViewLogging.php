<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\AuditLog;

class PageViewLogging
{
    /**
     * Tim 8 Des 2026: Transaction No. di Audit Trail kosong untuk halaman detail yang route-nya
     * memakai {id} biasa (bukan model binding), mis. Inventory Issuing, Job Advice, Role, Pipeline.
     * Segmen URL sebelum id menentukan jenis datanya.
     */
    private const PATH_MODELS = [
        'contracts' => \App\Models\Contract::class,
        'quotations' => \App\Models\Quotation::class,
        'surveys' => \App\Models\Survey::class,
        'job-advices' => \App\Models\JobAdvice::class,
        'pipeline' => \App\Models\MarketingPipeline::class,
        'prospects' => \App\Models\Prospect::class,
        'job-schedules' => \App\Models\JobSchedule::class,
        'inventory-issuings' => \App\Models\InventoryIssuing::class,
        'inventory-receivings' => \App\Models\InventoryReceiving::class,
        'inventory-requests' => \App\Models\InventoryRequest::class,
        'inventory-transfers' => \App\Models\InventoryTransfer::class,
        'stock-adjustments' => \App\Models\StockAdjustment::class,
        'stock-opnames' => \App\Models\StockOpname::class,
        'invoices' => \App\Models\Finance\Invoice::class,
        'billing-groups' => \App\Models\Finance\BillingGroup::class,
        'aroma-changes' => \App\Models\AromaChange::class,
        'lost-unit-reports' => \App\Models\LostUnitReport::class,
        'contract-terminations' => \App\Models\ContractTermination::class,
        'contract-switchings' => \App\Models\ContractSwitching::class,
        'customers' => \App\Models\Customer::class,
        'buildings' => \App\Models\Building::class,
        'warehouses' => \App\Models\Warehouse::class,
        'roles' => \App\Models\Role::class,
        'users' => \App\Models\User::class,
    ];

    /** Data tanpa nomor dokumen (Role, Gudang, Gedung, User): pakai namanya sebagai Transaction No. */
    private const NAME_KEYS = ['name', 'nama_gedung', 'building_name', 'warehouse_name', 'customer_name'];

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // Log page view after processing
        if ($this->shouldLogPageView($request, $response)) {
            $this->logPageView($request, $response);
        }

        return $response;
    }

    /**
     * Check if page view should be logged
     */
    protected function shouldLogPageView(Request $request, $response)
    {
        // Only log for authenticated users
        if (!Auth::check()) {
            return false;
        }

        // Tim 8 Des 2026: hanya membuka halaman (GET) yang dicatat sebagai page view. Aksi
        // POST/PUT (update-qty, post, save, approve) sudah dicatat audit model-nya sendiri dan
        // dulu muncul di kolom Menu sebagai "Update-qty", "Post", "Save".
        if (! $request->isMethod('GET')) {
            return false;
        }

        // Skip AJAX requests
        if ($request->ajax() || $request->wantsJson()) {
            return false;
        }

        // Skip API routes (termasuk endpoint data seperti operational/api/check-operational-area/{id})
        if ($request->is('api/*') || $request->is('*/api/*')) {
            return false;
        }

        // Skip asset requests
        if ($request->is('css/*') || $request->is('js/*') || $request->is('images/*')) {
            return false;
        }

        // Only log successful responses
        if ($response->getStatusCode() !== 200) {
            return false;
        }

        // Skip certain routes
        $skipRoutes = [
            'login',
            'logout',
            'password/reset',
            'password/email',
            'audit-trails/*',
            'access-control/*'
        ];

        foreach ($skipRoutes as $route) {
            if ($request->is($route)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Log page view activity
     */
    protected function logPageView(Request $request, $response)
    {
        $user = Auth::user();
        
        // Check if we already logged this page view recently (within 5 minutes)
        $recentLog = AuditLog::where('user_id', $user->id)
            ->where('action', 'page_view')
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', now()->subMinutes(5))
            ->whereJsonContains('new_values->page', $request->path())
            ->first();

        if ($recentLog) {
            return; // Skip duplicate logging
        }

        // QA 25 Nov 2026: catat transaksi mana yang dibuka (halaman detail dengan model terikat),
        // supaya ketahuan siapa membuka modul apa dan transaksi apa.
        $viewedModel = $this->resolveViewedModel($request);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'page_view',
            'model_type' => $viewedModel ? get_class($viewedModel) : 'PageView',
            'model_id' => $viewedModel ? (int) $viewedModel->getKey() : 0,
            'old_values' => null,
            'new_values' => [
                'reference' => $viewedModel ? $this->referenceFor($viewedModel) : null,
                'page' => $request->path(),
                'method' => $request->method(),
                'url' => $request->fullUrl(),
                'referrer' => $request->header('referer'),
                'user_agent' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'session_id' => session()->getId()
            ],
            'changed_fields' => null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'page_name' => $this->getCurrentPageName($request),
            'module_name' => $this->getCurrentModuleName($request),
        ]);
    }

    /** Data yang sedang dibuka: model binding route, atau dari segmen URL "<jenis>/<id>". */
    protected function resolveViewedModel(Request $request): ?\Illuminate\Database\Eloquent\Model
    {
        $bound = collect($request->route()?->parameters() ?? [])
            ->first(fn ($parameter) => $parameter instanceof \Illuminate\Database\Eloquent\Model);
        if ($bound) {
            return $bound;
        }

        $segments = array_values(array_filter(explode('/', $request->path()), 'strlen'));
        foreach ($segments as $index => $segment) {
            if ($index === 0 || ! ctype_digit($segment)) {
                continue;
            }

            $class = self::PATH_MODELS[$segments[$index - 1]] ?? null;
            if (! $class) {
                return null;
            }

            try {
                return $class::query()->find((int) $segment);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    protected function referenceFor(\Illuminate\Database\Eloquent\Model $model): ?string
    {
        $attributes = $model->getAttributes();
        $reference = AuditLog::referenceFromValues($attributes);
        if ($reference !== null) {
            return $reference;
        }

        foreach (self::NAME_KEYS as $key) {
            $value = $attributes[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 100);
            }
        }

        return null;
    }

    /**
     * Get current page name from request
     */
    protected function getCurrentPageName(Request $request)
    {
        $route = $request->route();
        
        if ($route) {
            $routeName = $route->getName();
            if ($routeName) {
                // Extract page name from route name
                $parts = explode('.', $routeName);
                
                // If the last part is "index" and we have more parts, use the second to last part
                // e.g. marketing.pipeline.index -> pipeline
                if (end($parts) === 'index' && count($parts) >= 2) {
                    $pageName = $parts[count($parts) - 2];
                    return $pageName;
                }
                
                return end($parts);
            }
        }
        
        // Fallback to URL path
        $path = $request->path();
        $segments = explode('/', $path);
        
        // Remove empty segments
        $segments = array_filter($segments);
        
        if (empty($segments)) {
            return 'dashboard';
        }
        
        return end($segments);
    }

    /**
     * Get current module name from request
     */
    protected function getCurrentModuleName(Request $request)
    {
        $route = $request->route();
        
        if ($route) {
            $routeName = $route->getName();
            if ($routeName) {
                // Extract module name from route name
                $parts = explode('.', $routeName);
                if (count($parts) >= 2) {
                    return $parts[0]; // First part is usually the module
                }
            }
        }
        
        // Fallback to URL path
        $path = $request->path();
        $segments = explode('/', $path);
        
        // Remove empty segments
        $segments = array_filter($segments);
        
        if (empty($segments)) {
            return 'dashboard';
        }
        
        // Map common paths to modules
        $moduleMap = [
            'dashboard' => 'dashboard',
            'users' => 'system',
            'roles' => 'system',
            'permissions' => 'system',
            'audit-trails' => 'system',
            'customers' => 'marketing',
            'prospects' => 'marketing',
            'surveys' => 'marketing',
            'quotations' => 'sales',
            'invoices' => 'finance',
            'reports' => 'reports',
            'settings' => 'system'
        ];
        
        $firstSegment = $segments[0];
        return $moduleMap[$firstSegment] ?? $firstSegment;
    }
}
