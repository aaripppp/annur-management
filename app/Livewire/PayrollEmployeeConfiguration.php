<?php

namespace App\Livewire;

use App\Livewire\Concerns\ManagesEmployeePayrollAndBank;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Services\EmployeeBankAccountService;
use App\Services\EmployeePayrollConfigurationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PayrollEmployeeConfiguration extends Component
{
    use ManagesEmployeePayrollAndBank;
    use WithPagination;

    public string $search = '';

    public string $unitFilter = '';

    public string $statusFilter = '';

    public function mount(): void
    {
        $this->authorize('manage-payroll');
    }

    public function updatedSearch(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function updatedUnitFilter(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function openPanel(int $employeeId): void
    {
        $this->openPayrollPanelFor($employeeId);
    }

    public function reloadPayrollPanel(): void
    {
        $this->authorize('manage-payroll');

        if ($this->payrollEmployeeId !== null) {
            $employee = Employee::query()->findOrFail($this->payrollEmployeeId);
            $this->loadPayrollPanel($employee);
        } else {
            $this->resetPayrollPanel();
        }

        $this->resetValidation();
    }

    public function savePayroll(EmployeePayrollConfigurationService $service): void
    {
        $this->authorize('manage-payroll');
        $employee = $this->currentPayrollEmployee();

        $this->persistPayrollConfiguration($employee, $service, true);
        $this->loadPayrollPanel($employee);
        $this->dispatch('annur-toast', message: 'Informasi payroll pegawai berhasil disimpan.', type: 'success');
    }

    public function saveBank(EmployeeBankAccountService $service): void
    {
        $this->authorize('manage-payroll');
        $employee = $this->currentPayrollEmployee();

        $this->persistBankAccount($employee, $service, true);
        $this->loadPayrollPanel($employee);
        $this->dispatch('annur-toast', message: 'Informasi rekening bank pegawai berhasil disimpan.', type: 'success');
    }

    public function render(): View
    {
        $this->authorize('manage-payroll');

        $today = CarbonImmutable::today();
        $employees = Employee::query()
            ->with([
                'unitAssignments' => function ($query) use ($today): void {
                    $query
                        ->with('schoolUnit:id,code,name')
                        ->whereDate('effective_from', '<=', $today)
                        ->where(function ($periodQuery) use ($today): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                        })
                        ->orderByDesc('is_primary')
                        ->orderBy('effective_from');
                },
            ])
            ->withExists(['bankAccount as has_bank_account'])
            ->withExists(['bankAccount as has_active_bank_account' => fn ($query) => $query->where('is_active', true)])
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('employee_number', 'like', '%'.$this->search.'%')
                        ->orWhere('position', 'like', '%'.$this->search.'%');
                });
            })
            ->when($this->statusFilter !== '', fn (Builder $query): Builder => $query->where('is_active', $this->statusFilter === 'active'))
            ->when($this->unitFilter !== '', function (Builder $query) use ($today): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($today): void {
                    $assignmentQuery
                        ->where('school_unit_id', $this->unitFilter)
                        ->where('is_primary', true)
                        ->whereDate('effective_from', '<=', $today)
                        ->where(function ($periodQuery) use ($today): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                        });
                });
            })
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        $configurationSummary = $this->configurationSummaryFor($employees->getCollection());
        $selectedEmployee = $this->payrollEmployeeId === null
            ? null
            : Employee::query()->find($this->payrollEmployeeId);

        return view('livewire.payroll-employee-configuration', [
            'employees' => $employees,
            'configurationSummary' => $configurationSummary,
            'schoolUnits' => SchoolUnit::query()->orderByDesc('is_active')->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
            'activePayrollComponents' => $this->isPayrollPanelOpen ? $this->activePayrollComponents() : collect(),
            'inactivePayrollConfigurations' => $this->isPayrollPanelOpen && $selectedEmployee !== null
                ? $this->inactivePayrollConfigurations($selectedEmployee)
                : collect(),
        ]);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{required: int, configured: int, pending: int}>
     */
    private function configurationSummaryFor(Collection $employees): array
    {
        $requiredComponents = PayrollComponent::query()
            ->where('is_active', true)
            ->get(['id', 'calculation_method']);
        $requiredIds = $requiredComponents->pluck('id')->all();
        $methods = $requiredComponents->mapWithKeys(
            fn (PayrollComponent $component): array => [$component->id => $component->calculation_method],
        );

        $configured = [];

        if ($employees->isNotEmpty() && $requiredIds !== []) {
            $configurations = EmployeePayrollComponent::query()
                ->whereIn('employee_id', $employees->pluck('id'))
                ->whereIn('payroll_component_id', $requiredIds)
                ->get(['employee_id', 'payroll_component_id', 'rate', 'fixed_amount']);

            foreach ($configurations as $configuration) {
                $method = $methods->get($configuration->payroll_component_id);
                $hasValue = in_array($method?->value, ['fixed_monthly', 'manual_monthly_amount'], true)
                    ? $configuration->fixed_amount !== null
                    : $configuration->rate !== null;

                if ($hasValue) {
                    $configured[$configuration->employee_id][$configuration->payroll_component_id] = true;
                }
            }
        }

        $requiredCount = count($requiredIds);
        $summary = [];

        foreach ($employees as $employee) {
            $configuredCount = count($configured[$employee->id] ?? []);

            $summary[$employee->id] = [
                'required' => $requiredCount,
                'configured' => $configuredCount,
                'pending' => max(0, $requiredCount - $configuredCount),
            ];
        }

        return $summary;
    }
}
