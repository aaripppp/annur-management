<?php

namespace App\Http\Middleware;

use App\Services\EmployeeAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RestrictEmployeeAccess
{
    /** @var list<string> */
    private const ALLOWED_LIVEWIRE_COMPONENTS = [
        'employee-home',
        'employee-payslips',
        'employee-payslip-show',
    ];

    public function __construct(private EmployeeAccessService $employeeAccessService) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response|Redirector)  $next
     */
    public function handle(Request $request, Closure $next): Response|Redirector
    {
        $user = $request->user();
        $isEmployeeLivewireUpload = $request->routeIs('livewire.upload-file');

        if ($isEmployeeLivewireUpload && $user === null) {
            abort(403);
        }

        if ($user === null || ! $user->isEmployee()) {
            return $next($request);
        }

        $denialMessage = $this->employeeAccessService->denialMessage($user);

        if ($denialMessage !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('employee.login')->withErrors(['employee_number' => $denialMessage]);
        }

        if ($isEmployeeLivewireUpload) {
            return $next($request);
        }

        if ($request->routeIs('default.livewire.update')) {
            if (! $this->usesOnlyAllowedLivewireComponents($request)) {
                abort(403);
            }

            return $this->withPrivateHeaders($next($request));
        }

        if ($request->routeIs(
            'employee.home',
            'employee.profile.*',
            'employee.password.update',
            'employee.payslips.*',
            'employee.logout',
            'employee.pwa.*',
            'profile.edit',
            'profile.update',
            'password.update',
            'logout',
        )) {
            return $this->withPrivateHeaders($next($request));
        }

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return redirect()->route('employee.home');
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

    private function withPrivateHeaders(Response|Redirector $response): Response|Redirector
    {
        if ($response instanceof Response) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
