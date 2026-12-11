<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        \App\Console\Commands\RepairPackagingSizeDeletedCodes::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
            // Reject requests that arrive through a hostname instead of the
            // server IP. Prepended so a stray domain never even starts a
            // session. See App\Http\Middleware\RestrictHostAccess.
            $middleware->prepend(\App\Http\Middleware\RestrictHostAccess::class);

            // Register custom middleware
            $middleware->alias([
                'role' => \App\Http\Middleware\CheckRole::class,
                'permission' => \App\Http\Middleware\CheckPermission::class,
                'module.access' => \App\Http\Middleware\CheckModuleAccess::class,
                'data.restriction' => \App\Http\Middleware\DataRestriction::class,
                'login.logging' => \App\Http\Middleware\LoginLogging::class,
                'download.logging' => \App\Http\Middleware\DownloadLogging::class,
                'upload.logging' => \App\Http\Middleware\UploadLogging::class,
                'pageview.logging' => \App\Http\Middleware\PageViewLogging::class,
                'report.logging' => \App\Http\Middleware\ReportGenerationLogging::class,
                'frozen.account' => \App\Http\Middleware\CheckFrozenAccount::class,
                ...(class_exists(\App\Http\Middleware\CheckLoginRestriction::class)
                    ? ['login.restriction' => \App\Http\Middleware\CheckLoginRestriction::class]
                    : []),
            ]);
            
            // Add CheckFrozenAccount middleware to web group (runs after auth middleware)
            $middleware->appendToGroup('web', \App\Http\Middleware\CheckFrozenAccount::class);
            
            // Add CheckMultiLogin middleware to web group for single session enforcement
            $middleware->appendToGroup('web', \App\Http\Middleware\CheckMultiLogin::class);
            
            // Add CheckLoginRestriction middleware to web group to enforce operational hours.
            if (class_exists(\App\Http\Middleware\CheckLoginRestriction::class)) {
                $middleware->appendToGroup('web', \App\Http\Middleware\CheckLoginRestriction::class);
            }

            // Track request duration only for inventory and mobile endpoints.
            $middleware->appendToGroup('web', \App\Http\Middleware\ApiPerformanceMiddleware::class);
            $middleware->appendToGroup('api', \App\Http\Middleware\ApiPerformanceMiddleware::class);
            
            // Add Sanctum middleware for API authentication
            $middleware->statefulApi();
            
            // Use custom VerifyCsrfToken middleware
            $middleware->validateCsrfTokens(except: [
                'logout',
            ]);
        })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->withSchedule(function (Illuminate\Console\Scheduling\Schedule $schedule): void {
        // job-schedules:update-expected-dates sengaja TIDAK dijadwalkan lagi (Hengky 12 Des 2026):
        // tiap malam menimpa Expected Date semua job service dengan "jadwal + kelipatan 30/frekuensi
        // hari pertama >= hari ini" (CSR 30 Nov jadi 30 Des), termasuk hasil Extend manual.

        // Auto-create contract renewals (dynamic window based on contract duration)
        $schedule->command('contracts:auto-renew')
            ->daily()
            ->at('01:00')
            ->description('Auto-create renewal quotations for contracts approaching expiry');

        // Auto-generate invoices for completed rental periods
        $schedule->command('finance:auto-generate-invoices')
            ->daily()
            ->at('01:00')
            ->description('Auto-generate invoices for rental periods where all jobs are completed');

        // MOM 19 Nov 2026 p3: suspend kontrak yang invoice-nya lewat grace period customer.
        // Hanya aktif bila GRACE_AUTO_SUSPEND=true.
        $schedule->command('contracts:suspend-past-grace --apply')
            ->daily()
            ->at('02:00')
            ->when(fn () => (bool) config('contract.grace_auto_suspend'))
            ->description('Suspend contract rooms with invoices past the customer grace period');

        // Accurate Online: kirim invoice approved & tarik pelunasan. Nonaktif kecuali
        // ACCURATE_ENABLED + ACCURATE_PUSH_ENABLED / ACCURATE_PULL_ENABLED = true.
        $schedule->command('accurate:push-invoices')
            ->everyFiveMinutes()
            ->withoutOverlapping(30)
            ->when(fn () => (bool) config('accurate.enabled') && (bool) config('accurate.push_enabled'))
            ->description('Push approved invoices to Accurate Online');

        $schedule->command('accurate:pull-receipts')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->when(fn () => (bool) config('accurate.enabled') && (bool) config('accurate.pull_enabled'))
            ->description('Pull sales receipts from Accurate Online');
    })
    ->create();
