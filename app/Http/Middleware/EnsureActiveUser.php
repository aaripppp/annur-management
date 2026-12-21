<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            $loginRoute = $user->isEmployee() ? 'employee.login' : 'login';
            $errorField = $user->isEmployee() ? 'employee_number' : 'email';

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route($loginRoute)
                ->withErrors([$errorField => 'Akun Anda sedang dinonaktifkan. Hubungi administrator.']);
        }

        return $next($request);
    }
}
