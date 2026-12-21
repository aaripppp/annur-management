<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $landingRoute = match (true) {
            $request->user()->isEmployee() => 'employee.home',
            $request->user()->isTuUnit() => 'siswa.index',
            $request->user()->isAdminKepegawaian() => 'employees.index',
            $request->user()->isAdminPayroll() => 'attendance-recap.index',
            default => 'dashboard',
        };

        return redirect()->route($landingRoute)
            ->with('success', 'Selamat datang, '.$request->user()->displayName().'!');
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', 'Anda berhasil keluar dari sistem.');
    }
}
