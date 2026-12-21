<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EmployeeLoginRequest;
use App\Models\User;
use App\Services\EmployeeAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class EmployeeAuthenticatedSessionController extends Controller
{
    public function entry(Request $request, EmployeeAccessService $employeeAccessService): RedirectResponse
    {
        return $this->authenticatedDestination($request, $employeeAccessService)
            ?? redirect()->route('employee.login');
    }

    public function create(Request $request, EmployeeAccessService $employeeAccessService): View|RedirectResponse
    {
        return $this->authenticatedDestination($request, $employeeAccessService)
            ?? view('auth.employee-login');
    }

    public function store(EmployeeLoginRequest $request, EmployeeAccessService $employeeAccessService): RedirectResponse
    {
        $authenticatedDestination = $this->authenticatedDestination($request, $employeeAccessService);

        if ($authenticatedDestination instanceof RedirectResponse) {
            return $authenticatedDestination;
        }

        $request->authenticate($employeeAccessService);
        $request->session()->regenerate();

        return redirect()->route('employee.home')
            ->with('success', 'Selamat datang, '.$request->user()->displayName().'!');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('employee.login')
            ->with('success', 'Anda berhasil keluar dari portal pegawai.');
    }

    private function authenticatedDestination(
        Request $request,
        EmployeeAccessService $employeeAccessService,
    ): ?RedirectResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        if ($user->isEmployee() && $employeeAccessService->allows($user)) {
            return redirect()->route('employee.home');
        }

        return redirect()->route('dashboard');
    }
}
