<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictAdminKepegawaianAccess
{
    /**
     * Explicitly verified routes for the Admin Kepegawaian role.
     *
     * @var list<string>
     */
    private const ALLOWED_ROUTES = [
        'employees.index',
        'employees.import',
        'employees.bulk-update',
        'school-units.index',
        'attendance-locations.index',
        'employee-schedules.index',
        'attendance-group-work-schedules.index',
        'attendance-group-calendar.index',
        'work-shifts.index',
        'schedule-templates.index',
        'bulk-schedule-assignments.index',
        'daily-attendance-monitoring.index',
        'daily-attendance-monitoring.selfie',
        'attendance-recap.index',
        'attendance-report.index',
        'attendance-report.export',
        'attendance-report.pdf',
        'attendance-selfie-maintenance.index',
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
        'employee-management',
        'employee-import',
        'employee-bulk-update',
        'school-unit-management',
        'attendance-location-management',
        'employee-work-schedule-management',
        'attendance-group-work-schedule-management',
        'attendance-group-calendar-management',
        'work-shift-management',
        'schedule-template-management',
        'bulk-schedule-assignment-management',
        'daily-attendance-monitoring',
        'attendance-recap',
        'attendance-report',
        'attendance-selfie-maintenance',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isAdminKepegawaian()) {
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
