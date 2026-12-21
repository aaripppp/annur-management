<?php

namespace App\Livewire;

use App\Models\Payroll;
use App\Models\User;
use App\Services\EmployeeAccessService;
use App\Services\PayrollSlipService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;

#[Layout('layouts.employee')]
class EmployeePayslipShow extends Component
{
    #[Locked]
    public int $payrollId;

    public function mount(Payroll $payroll, EmployeeAccessService $employeeAccessService): void
    {
        $this->authorizeAccess($employeeAccessService);
        $this->payrollId = $payroll->id;
    }

    public function render(EmployeeAccessService $employeeAccessService, PayrollSlipService $payrollSlipService): View
    {
        $this->authorizeAccess($employeeAccessService);

        $slip = $payrollSlipService->forEmployee($this->actor(), $this->payrollId);

        return view('livewire.employee-payslip-show', [
            'slip' => $slip,
        ])->response(function (Response $response): void {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        });
    }

    private function authorizeAccess(EmployeeAccessService $employeeAccessService): User
    {
        $user = $this->actor();

        abort_unless($user instanceof User && Gate::allows('access-employee-portal'), 403);
        abort_unless($employeeAccessService->allows($user), 403);

        return $user;
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
