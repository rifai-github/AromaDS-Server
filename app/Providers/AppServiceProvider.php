<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use App\Models\User;
use App\Observers\UserObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Shared per request so generating material for a job with many rooms resolves
        // each repeated aroma label once instead of once per room.
        $this->app->singleton(\App\Services\Marketing\AromaProductResolver::class);

        // Tim 3 Des 2026: daftar room yang di-HOLD karena Ganti Rental dihitung sekali per request
        // (dipakai per baris di daftar Job Schedule dan di tiap gate Material Assign).
        $this->app->scoped(\App\Services\Operational\ChangeRentalHoldService::class);

        // currency_symbol()/currency_code(). Dimuat di sini juga (selain composer "files") supaya
        // deploy tanpa `composer dump-autoload` tetap jalan.
        require_once app_path('Helpers/CurrencyHelper.php');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Force set timezone to Asia/Jakarta
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        
        if (class_exists(User::class) && class_exists(UserObserver::class)) {
            User::observe(UserObserver::class);
        }

        // UAT 17 Nov: catat semua penghapusan model (yang belum punya trait audit) ke Audit Trail.
        \App\Support\DeletionAuditLogger::resetCache();
        \Illuminate\Support\Facades\Event::listen(
            'eloquent.deleted: *',
            [\App\Support\DeletionAuditLogger::class, 'handle']
        );

        // Standardize pagination rendering across all views
        Paginator::defaultView('pagination.custom');
        Paginator::defaultSimpleView('pagination.custom');

        // Standardized pagination size resolver:
        // reads ?per_page (allowed 25/50/100/500, max 500 - Hengky 15 Des 2026), falls back to
        // $default (25), and keeps per_page in generated links so the selection persists.
        $resolvePerPage = function (int $default = 25): int {
            $allowed = [25, 50, 100, 500];
            $requested = (int) request()->input('per_page', 0);
            if ($requested > 0) {
                if ($requested > 500) {
                    $requested = 500;
                }
                return in_array($requested, $allowed, true) ? $requested : $default;
            }
            return $default;
        };

        $paginateStd = function ($default = 25, $columns = ['*'], $pageName = 'page', $page = null) use ($resolvePerPage) {
            /** @var \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $this */
            // Pak Hengky 24 Des 2026: data import punya created_at yang persis sama, jadi urutannya acak
            // tiap halaman (baris dobel atau tidak pernah muncul). Primary key jadi penentu terakhir,
            // searah dengan urutan terakhir supaya index tetap terpakai.
            if ($this instanceof EloquentBuilder && $this->getModel()->getKeyName()) {
                $base = $this->getQuery();
                if ($base->orders && ! $base->groups && ! $base->unions && ! $base->distinct && $base->from === $this->getModel()->getTable()) {
                    $this->orderBy($this->getModel()->getQualifiedKeyName(), end($base->orders)['direction'] ?? 'desc');
                }
            }

            $perPage = $resolvePerPage((int) $default);
            return $this->paginate($perPage, $columns, $pageName, $page)
                        ->appends(request()->except($pageName));
        };

        EloquentBuilder::macro('paginateStd', $paginateStd);
        QueryBuilder::macro('paginateStd', $paginateStd);
    }
}
