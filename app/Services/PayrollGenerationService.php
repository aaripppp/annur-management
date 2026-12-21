<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Support\AttendanceRecapPeriod;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollGenerationService
{
    private const MAX_MONEY = '9999999999999.99';

    private const MAX_QUANTITY = '9999999999.99';

    public function __construct(private readonly AttendanceRecapService $attendanceRecapService) {}

    /**
     * @return array{
     *     candidate_count:int,
     *     created_count:int,
     *     existing_count:int,
     *     skipped_count:int,
     *     skipped_employees:list<array{employee_id:int,employee_number:string,name:string,reason:string}>,
     *     employees_without_bank_account:list<array{employee_id:int,employee_number:string,name:string}>
     * }
     */
    public function generate(User $actor, int $year, int $month, ?int $schoolUnitId = null): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $period = AttendanceRecapPeriod::forMonth($year, $month);

        if ($schoolUnitId !== null) {
            SchoolUnit::query()->findOrFail($schoolUnitId);
        }

        $components = PayrollComponent::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $componentIds = $components->modelKeys();
        $projection = $this->attendanceRecapService->exportProjection(
            $actor,
            $year,
            $month,
            $schoolUnitId,
        );
        $summary = [
            'candidate_count' => 0,
            'created_count' => 0,
            'existing_count' => 0,
            'skipped_count' => 0,
            'skipped_employees' => [],
            'employees_without_bank_account' => [],
        ];

        foreach ($projection['chunks'] as $rows) {
            $scopedRows = collect($rows)
                ->filter(function (array $row) use ($schoolUnitId): bool {
                    if ($row['primary_unit'] === null) {
                        return true;
                    }

                    return $schoolUnitId === null || (int) $row['primary_unit']['id'] === $schoolUnitId;
                })
                ->values();

            if ($scopedRows->isEmpty()) {
                continue;
            }

            $employees = $this->employeesForRows($scopedRows, $componentIds);

            foreach ($scopedRows as $row) {
                $employeeId = (int) $row['employee']['id'];
                $employee = $employees->get($employeeId);

                if (! $employee instanceof Employee) {
                    $summary['candidate_count']++;
                    $this->skipEmployee($summary, $row, 'Data pegawai tidak lagi tersedia.');

                    continue;
                }

                if (! $employee->is_active) {
                    continue;
                }

                $summary['candidate_count']++;

                if ($row['primary_unit'] === null) {
                    $this->skipEmployee($summary, $row, 'Unit Utama tidak tersedia pada akhir periode penggajian.');

                    continue;
                }

                $created = $this->createPayroll(
                    $employee,
                    $row,
                    $components,
                    $period,
                );

                if ($created === null) {
                    $summary['candidate_count']--;

                    continue;
                }

                if ($employee->bankAccount === null || ! $employee->bankAccount->is_active) {
                    $summary['employees_without_bank_account'][] = $this->employeeIdentity($row);
                }

                if ($created) {
                    $summary['created_count']++;
                } else {
                    $summary['existing_count']++;
                }
            }
        }

        return $summary;
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @param  list<int>  $componentIds
     * @return EloquentCollection<int,Employee>
     */
    private function employeesForRows(Collection $rows, array $componentIds): EloquentCollection
    {
        $employeeIds = $rows
            ->pluck('employee.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return Employee::query()
            ->with([
                'bankAccount:id,employee_id,is_active',
                'payrollComponents' => fn (HasMany $query): HasMany => $query
                    ->whereIn('payroll_component_id', $componentIds),
            ])
            ->whereIn('id', $employeeIds)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  EloquentCollection<int,PayrollComponent>  $components
     */
    private function createPayroll(
        Employee $employee,
        array $row,
        EloquentCollection $components,
        AttendanceRecapPeriod $period,
    ): ?bool {
        try {
            return DB::transaction(function () use ($employee, $row, $components, $period): ?bool {
                $lockedEmployee = Employee::query()
                    ->whereKey($employee->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedEmployee->is_active) {
                    return null;
                }

                $exists = Payroll::query()
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('period_year', $period->year)
                    ->where('period_month', $period->month)
                    ->exists();

                if ($exists) {
                    return false;
                }

                $configurations = $employee->payrollComponents->keyBy('payroll_component_id');
                $items = $components
                    ->map(fn (PayrollComponent $component): array => $this->itemAttributes(
                        $component,
                        $configurations->get($component->id),
                        $row,
                    ))
                    ->all();
                $totals = $this->totals($items);
                $primaryUnit = $row['primary_unit'];
                $payroll = Payroll::query()->create([
                    'employee_id' => $lockedEmployee->id,
                    'period_year' => $period->year,
                    'period_month' => $period->month,
                    'period_start_date' => $period->startDate->toDateString(),
                    'period_end_date' => $period->endDate->toDateString(),
                    'employee_number' => $lockedEmployee->employee_number,
                    'employee_name' => $lockedEmployee->name,
                    'position' => $lockedEmployee->position,
                    'primary_unit_id' => (int) $primaryUnit['id'],
                    'primary_unit_code' => (string) $primaryUnit['code'],
                    'primary_unit_name' => (string) $primaryUnit['name'],
                    'status' => PayrollStatus::Draft,
                    'payment_status' => PayrollPaymentStatus::Unpaid,
                    ...$totals,
                ]);

                $payroll->items()->createMany($items);

                return true;
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($this->isDuplicatePayrollException($exception)
                && Payroll::query()
                    ->where('employee_id', $employee->id)
                    ->where('period_year', $period->year)
                    ->where('period_month', $period->month)
                    ->exists()) {
                return false;
            }

            throw $exception;
        }
    }

    private function isDuplicatePayrollException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = $exception->getMessage();

        return in_array($sqlState, ['23000', '23505'], true)
            && (str_contains($message, 'payrolls_employee_period_unique')
                || str_contains($message, 'payrolls.employee_id, payrolls.period_year, payrolls.period_month'));
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function itemAttributes(
        PayrollComponent $component,
        ?EmployeePayrollComponent $configuration,
        array $row,
    ): array {
        $rate = $this->decimal($configuration?->rate ?? '0', self::MAX_MONEY, 'Tarif');
        $fixedAmount = $this->decimal($configuration?->fixed_amount ?? '0', self::MAX_MONEY, 'Nominal');
        $attendanceQuantity = $this->decimal(
            $row['report_total_hadir'] ?? 0,
            self::MAX_QUANTITY,
            'Jumlah kehadiran',
        );

        [$quantity, $itemRate, $amount] = match ($component->calculation_method) {
            PayrollCalculationMethod::FixedMonthly => [null, null, $fixedAmount],
            PayrollCalculationMethod::AttendanceQuantityXRate => [
                $attendanceQuantity,
                $rate,
                $this->multiplyMoney($attendanceQuantity, $rate),
            ],
            PayrollCalculationMethod::ManualQuantityXRate => ['0.00', $rate, '0.00'],
            PayrollCalculationMethod::ManualMonthlyAmount => [null, null, $fixedAmount],
        };

        return [
            'payroll_component_id' => $component->id,
            'component_code' => $component->code,
            'component_name' => $component->name,
            'component_type' => $component->type,
            'calculation_method' => $component->calculation_method,
            'sort_order' => $component->sort_order,
            'tu_can_input_quantity' => $component->tu_can_input_quantity,
            'quantity' => $quantity,
            'rate' => $itemRate,
            'amount' => $amount,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @return array{total_earnings:string,total_deductions:string,net_amount:string}
     */
    private function totals(array $items): array
    {
        $earnings = '0.00';
        $deductions = '0.00';

        foreach ($items as $item) {
            if ($item['component_type'] === PayrollComponentType::Earning) {
                $earnings = bcadd($earnings, (string) $item['amount'], 2);
            } else {
                $deductions = bcadd($deductions, (string) $item['amount'], 2);
            }

            $this->assertMoneyRange($earnings, 'Total pendapatan');
            $this->assertMoneyRange($deductions, 'Total potongan');
        }

        $netAmount = bcsub($earnings, $deductions, 2);
        $this->assertSignedMoneyRange($netAmount, 'Gaji bersih');

        return [
            'total_earnings' => $earnings,
            'total_deductions' => $deductions,
            'net_amount' => $netAmount,
        ];
    }

    private function multiplyMoney(string $quantity, string $rate): string
    {
        $amount = bcadd(bcmul($quantity, $rate, 4), '0.005', 2);
        $this->assertMoneyRange($amount, 'Nominal komponen');

        return $amount;
    }

    private function decimal(mixed $value, string $maximum, string $label): string
    {
        $string = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $string) || bccomp($string, $maximum, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll' => "{$label} tidak valid atau melebihi batas penyimpanan.",
            ]);
        }

        return bcadd($string, '0', 2);
    }

    private function assertMoneyRange(string $value, string $label): void
    {
        if (bccomp($value, self::MAX_MONEY, 2) === 1 || bccomp($value, '0', 2) === -1) {
            throw ValidationException::withMessages([
                'payroll' => "{$label} melebihi batas penyimpanan.",
            ]);
        }
    }

    private function assertSignedMoneyRange(string $value, string $label): void
    {
        $absolute = str_starts_with($value, '-') ? substr($value, 1) : $value;

        if (bccomp($absolute, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll' => "{$label} melebihi batas penyimpanan.",
            ]);
        }
    }

    /** @param array<string,mixed> $summary
     * @param  array<string,mixed>  $row
     */
    private function skipEmployee(array &$summary, array $row, string $reason): void
    {
        $summary['skipped_count']++;
        $summary['skipped_employees'][] = [
            ...$this->employeeIdentity($row),
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array{employee_id:int,employee_number:string,name:string}
     */
    private function employeeIdentity(array $row): array
    {
        return [
            'employee_id' => (int) $row['employee']['id'],
            'employee_number' => (string) $row['employee']['employee_number'],
            'name' => (string) $row['employee']['name'],
        ];
    }
}
