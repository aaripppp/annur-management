<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictAdminPayrollAccess
{
    /**
     * Explicitly verified routes for the Admin Payroll role.
     *
     * Master Pegawai and all payroll/bank entry points stay out of this
     * allowlist until their read-only and authorization boundaries exist.
     *
     * @var list<string>
     */
    private const ALLOWED_ROUTES = [
        'daily-attendance-monitoring.index',
        'daily-attendance-monitoring.selfie',
        'attendance-recap.index',
        'attendance-report.index',
        'attendance-report.export',
        'attendance-report.pdf',
        'payroll-dashboard.index',
        'payroll-components.index',
        'payroll-employee-configuration.index',
        'monthly-payroll.index',
        'payroll-fix.edit',
        'payroll-quantity-input.index',
        'payroll-report.index',
        'payroll-report.export',
        'thr-management.index',
        'thr-management.slip-pdf',
        'profile.edit',
        'profile.update',
        'password.update',
        'logout',
    ];

    /**
     * Livewire components reachable through the shared update endpoint.
     *
     * @var list<string>
     */
    private const ALLOWED_LIVEWIRE_COMPONENTS = [
        'daily-attendance-monitoring',
        'attendance-recap',
        'attendance-report',
        'payroll-dashboard',
        'payroll-component-management',
        'payroll-employee-configuration',
        'monthly-payroll-management',
        'payroll-fix',
        'payroll-quantity-input',
        'payroll-report',
        'thr-management',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isAdminPayroll()) {
            return $next($request);
        }

        if ($request->routeIs('default.livewire.update')) {
            if (! $this->usesOnlyAllowedLivewireComponents($request)) {
                abort(403);
            }

            return $next($request);
        }

        if ($request->routeIs(...self::ALLOWED_ROUTES)) {
            return $next($request);
        }

        abort(403);
    }

    private function usesOnlyAllowedLivewireComponents(Request $request): bool
    {
        $components = $request->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            if (! is_array($component) || ! is_string($component['snapshot'] ?? null)) {
                return false;
            }

            $snapshot = json_decode($component['snapshot'], true);

            if (! is_array($snapshot) || ! in_array($snapshot['memo']['name'] ?? null, self::ALLOWED_LIVEWIRE_COMPONENTS, true)) {
                return false;
            }
        }

        return true;
    }
}
