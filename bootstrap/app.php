<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureCredentialSessionIsCurrent;
use App\Http\Middleware\RestrictAdminKepegawaianAccess;
use App\Http\Middleware\RestrictAdminPayrollAccess;
use App\Http\Middleware\RestrictEmployeeAccess;
use App\Http\Middleware\RestrictTuUnitAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(static function (Request $request): string {
            $referer = $request->headers->get('referer');
            $refererPath = is_string($referer) ? parse_url($referer, PHP_URL_PATH) : null;
            $isEmployeePortalRequest = $request->is('pegawai')
                || $request->is('pegawai/*')
                || (is_string($refererPath) && str_starts_with($refererPath, '/pegawai/'));

            return route($isEmployeePortalRequest ? 'employee.login' : 'login');
        });

        $middleware->appendToGroup('web', [
            EnsureCredentialSessionIsCurrent::class,
            EnsureActiveUser::class,
            RestrictTuUnitAccess::class,
            RestrictEmployeeAccess::class,
            RestrictAdminKepegawaianAccess::class,
            RestrictAdminPayrollAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
