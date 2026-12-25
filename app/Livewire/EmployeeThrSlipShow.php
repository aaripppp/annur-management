<?php

namespace App\Livewire;

use App\Models\ThrTransaction;
use App\Models\User;
use App\Services\EmployeeAccessService;
use App\Services\ThrSlipService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;

#[Layout('layouts.employee')]
class EmployeeThrSlipShow extends Component
{
    #[Locked]
    public int $transactionId;

    public function mount(ThrTransaction $transaction, EmployeeAccessService $employeeAccessService): void
    {
        $this->authorizeAccess($employeeAccessService);
        $this->transactionId = $transaction->id;
    }

    public function render(EmployeeAccessService $employeeAccessService, ThrSlipService $thrSlipService): View
    {
        $this->authorizeAccess($employeeAccessService);

        $slip = $thrSlipService->forEmployee($this->actor(), $this->transactionId);

        return view('livewire.employee-thr-slip-show', [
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

        abort_unless(Gate::forUser($user)->allows('access-employee-portal'), 403);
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
