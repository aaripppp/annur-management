<?php

namespace App\Livewire;

use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\User;
use App\Services\EmployeeAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\Response;

#[Layout('layouts.employee')]
class EmployeePayslips extends Component
{
    use WithPagination;

    #[Url(as: 'tahun', except: null)]
    public ?int $selectedYear = null;

    public function mount(EmployeeAccessService $employeeAccessService): void
    {
        $this->authorizeAccess($employeeAccessService);

        $this->selectedYear = $this->normalizeSelectedYear($this->selectedYear);
    }

    public function updatedSelectedYear(): void
    {
        $this->selectedYear = $this->normalizeSelectedYear($this->selectedYear);
        $this->resetPage();
    }

    public function render(EmployeeAccessService $employeeAccessService): View
    {
        $employee = $this->authorizeAccess($employeeAccessService);

        $years = $this->availableYears($employee->id);

        if ($this->selectedYear !== null && ! in_array($this->selectedYear, $years, true)) {
            $this->selectedYear = $this->normalizeSelectedYear(null, $years);
            $this->resetPage();
        }

        $latestPublishedSlip = $this->publishedSlipsQuery($employee->id)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->first([
                'id',
                'period_year',
                'period_month',
                'period_start_date',
                'period_end_date',
                'net_amount',
                'published_at',
            ]);

        $payslips = $this->publishedSlipsQuery($employee->id)
            ->when($this->selectedYear !== null, fn (Builder $query) => $query->where('period_year', $this->selectedYear))
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->select([
                'id',
                'period_year',
                'period_month',
                'period_start_date',
                'period_end_date',
                'net_amount',
                'published_at',
            ])
            ->simplePaginate(perPage: 12);

        return view('livewire.employee-payslips', [
            'availableYears' => $years,
            'latestPublishedSlip' => $latestPublishedSlip,
            'payslips' => $payslips,
        ])->response(function (Response $response): void {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        });
    }

    private function authorizeAccess(EmployeeAccessService $employeeAccessService): Employee
    {
        $user = auth()->user();

        abort_unless($user instanceof User && Gate::allows('access-employee-portal'), 403);

        $employee = $user->employee;
        abort_unless($employee instanceof Employee && $employeeAccessService->allows($user), 403);

        return $employee;
    }

    /**
     * @return Builder<Payroll>
     */
    private function publishedSlipsQuery(int $employeeId): Builder
    {
        return Payroll::query()
            ->where('employee_id', $employeeId)
            ->where('status', PayrollStatus::Final)
            ->whereNotNull('published_at');
    }

    /**
     * @return list<int>
     */
    private function availableYears(int $employeeId): array
    {
        return $this->publishedSlipsQuery($employeeId)
            ->select('period_year')
            ->distinct()
            ->orderByDesc('period_year')
            ->pluck('period_year')
            ->map(static fn (mixed $year): int => (int) $year)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>|null  $availableYears
     */
    private function normalizeSelectedYear(mixed $year, ?array $availableYears = null): ?int
    {
        $resolvedYear = is_numeric($year) ? (int) $year : null;

        if ($resolvedYear !== null && ($resolvedYear < 2000 || $resolvedYear > 9999)) {
            $resolvedYear = null;
        }

        if ($availableYears === null) {
            return $resolvedYear ?? $this->currentYear();
        }

        if ($availableYears === []) {
            return $resolvedYear ?? $this->currentYear();
        }

        if ($resolvedYear !== null && in_array($resolvedYear, $availableYears, true)) {
            return $resolvedYear;
        }

        $currentYear = $this->currentYear();

        if (in_array($currentYear, $availableYears, true)) {
            return $currentYear;
        }

        return $availableYears[0];
    }

    private function currentYear(): int
    {
        return (int) CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->year;
    }
}
