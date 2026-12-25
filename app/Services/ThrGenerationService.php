<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\ThrTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrGenerationService
{
    private const MAX_MONEY = '9999999999999.99';

    /** @var array<string, int> */
    private const COMPONENT_SORT_ORDER = [
        'GAJI_POKOK' => 1,
        'TUNJANGAN_JABATAN' => 2,
        'TUNJANGAN_MASA_KERJA' => 3,
        'TTM' => 4,
    ];

    /** @var list<string> */
    private const DERIVED_COMPONENT_CODES = [
        'GAJI_POKOK',
        'TUNJANGAN_JABATAN',
        'TUNJANGAN_MASA_KERJA',
    ];

    public function __construct(
        private readonly EmployeeUnitAssignmentService $employeeUnitAssignmentService,
    ) {}

    /**
     * @return array{
     *     candidate_count:int,
     *     created_count:int,
     *     existing_count:int,
     *     skipped_count:int,
     *     skipped_employees:list<array{employee_id:int,employee_number:string,name:string,reason:string}>
     * }
     */
    public function generate(User $actor, int $year, ?int $schoolUnitId = null): array
    {
        Gate::forUser($actor)->authorize('manage-thr');
        $this->validateYear($year);
        $this->validateUnit($schoolUnitId);
        $components = $this->requiredComponents();
        $referenceDate = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->startOfDay();
        $result = [
            'candidate_count' => 0,
            'created_count' => 0,
            'existing_count' => 0,
            'skipped_count' => 0,
            'skipped_employees' => [],
        ];

        Employee::query()
            ->where('is_active', true)
            ->whereDate('joined_at', '<=', $referenceDate->toDateString())
            ->orderBy('id')
            ->chunkById(100, function (Collection $employees) use (
                $year,
                $schoolUnitId,
                $components,
                $referenceDate,
                &$result,
            ): void {
                $primaryUnits = $this->employeeUnitAssignmentService->currentPrimaryUnits(
                    $employees->modelKeys(),
                    $referenceDate,
                );
                $activeUnits = SchoolUnit::query()
                    ->whereIn('id', $primaryUnits->pluck('school_unit_id'))
                    ->where('is_active', true)
                    ->pluck('id')
                    ->flip();
                $configurationsByEmployee = EmployeePayrollComponent::query()
                    ->whereIn('employee_id', $employees->modelKeys())
                    ->whereIn('payroll_component_id', $components->pluck('id'))
                    ->get()
                    ->groupBy('employee_id')
                    ->map(fn (Collection $configurations): Collection => $configurations->keyBy('payroll_component_id'));

                foreach ($employees as $employee) {
                    $result['candidate_count']++;
                    $assignment = $primaryUnits->get($employee->id);
                    $schoolUnit = $assignment?->schoolUnit;

                    if (! $schoolUnit instanceof SchoolUnit || ! $activeUnits->has($schoolUnit->id)) {
                        $result['skipped_count']++;
                        $this->addSkipped($result, $employee, 'Unit Utama aktif tidak tersedia.');

                        continue;
                    }

                    if ($schoolUnitId !== null && $schoolUnit->id !== $schoolUnitId) {
                        $result['candidate_count']--;

                        continue;
                    }

                    $created = $this->createTransaction(
                        $employee,
                        $schoolUnit,
                        $year,
                        $components,
                        $configurationsByEmployee->get($employee->id, collect()),
                    );

                    if ($created) {
                        $result['created_count']++;
                    } else {
                        $result['existing_count']++;
                    }
                }
            });

        return $result;
    }

    /** @return Collection<string,PayrollComponent> */
    private function requiredComponents(): Collection
    {
        $components = PayrollComponent::query()
            ->whereIn('code', self::DERIVED_COMPONENT_CODES)
            ->where('is_active', true)
            ->get(['id', 'code', 'name', 'type', 'calculation_method'])
            ->keyBy('code');

        foreach (self::DERIVED_COMPONENT_CODES as $code) {
            $component = $components->get($code);

            if (! $component instanceof PayrollComponent) {
                throw ValidationException::withMessages([
                    'generate' => "Komponen payroll {$code} tidak ditemukan.",
                ]);
            }

            if ($component->type !== PayrollComponentType::Earning
                || $component->calculation_method !== PayrollCalculationMethod::FixedMonthly) {
                throw ValidationException::withMessages([
                    'generate' => "Komponen payroll {$code} harus berupa pendapatan fixed monthly.",
                ]);
            }
        }

        return $components;
    }

    /** @param Collection<string,PayrollComponent> $components */
    private function createTransaction(
        Employee $employee,
        SchoolUnit $schoolUnit,
        int $year,
        Collection $components,
        Collection $configurations,
    ): bool {
        try {
            return DB::transaction(function () use ($employee, $schoolUnit, $year, $components, $configurations): bool {
                $lockedEmployee = Employee::query()
                    ->whereKey($employee->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedEmployee->is_active) {
                    return false;
                }

                if (ThrTransaction::query()
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('period_year', $year)
                    ->exists()) {
                    return false;
                }

                $items = [];
                $total = '0.00';

                foreach (self::DERIVED_COMPONENT_CODES as $code) {
                    $component = $components->get($code);
                    $amount = $this->configurationAmount($configurations->get($component->id));
                    $total = bcadd($total, $amount, 2);
                    $items[] = [
                        'payroll_component_id' => $component->id,
                        'component_key' => $code,
                        'component_code' => $component->code,
                        'component_name' => $component->name,
                        'sort_order' => self::COMPONENT_SORT_ORDER[$code],
                        'amount' => $amount,
                    ];
                }

                $items[] = [
                    'payroll_component_id' => null,
                    'component_key' => 'TTM',
                    'component_code' => null,
                    'component_name' => 'TTM',
                    'sort_order' => self::COMPONENT_SORT_ORDER['TTM'],
                    'amount' => '0.00',
                ];

                $transaction = ThrTransaction::query()->create([
                    'employee_id' => $lockedEmployee->id,
                    'period_year' => $year,
                    'employee_number' => $lockedEmployee->employee_number,
                    'employee_name' => $lockedEmployee->name,
                    'position' => $lockedEmployee->position,
                    'primary_unit_id' => $schoolUnit->id,
                    'primary_unit_code' => $schoolUnit->code,
                    'primary_unit_name' => $schoolUnit->name,
                    'status' => PayrollStatus::Draft,
                    'payment_status' => PayrollPaymentStatus::Unpaid,
                    'total_amount' => $total,
                ]);
                $transaction->items()->createMany($items);

                return true;
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($this->isDuplicateTransactionException($exception)
                && ThrTransaction::query()
                    ->where('employee_id', $employee->id)
                    ->where('period_year', $year)
                    ->exists()) {
                return false;
            }

            throw $exception;
        }
    }

    private function configurationAmount(?EmployeePayrollComponent $configuration): string
    {
        $amount = $configuration?->fixed_amount ?? '0';
        $value = is_int($amount) || is_string($amount) ? trim((string) $amount) : '';

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $value)
            || bccomp($value, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'generate' => 'Nominal konfigurasi payroll tidak valid atau melebihi kapasitas THR.',
            ]);
        }

        return bcadd($value, '0', 2);
    }

    private function isDuplicateTransactionException(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'thr_transactions_employee_period_unique')
            || str_contains($message, 'thr_transactions.employee_id, thr_transactions.period_year');
    }

    private function validateYear(int $year): void
    {
        if ($year < 1 || $year > 9999) {
            throw ValidationException::withMessages([
                'year' => 'Tahun THR tidak valid.',
            ]);
        }
    }

    private function validateUnit(?int $schoolUnitId): void
    {
        if ($schoolUnitId !== null) {
            SchoolUnit::query()->findOrFail($schoolUnitId);
        }
    }

    /** @param array<string,mixed> $result */
    private function addSkipped(array &$result, Employee $employee, string $reason): void
    {
        $result['skipped_employees'][] = [
            'employee_id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'name' => $employee->name,
            'reason' => $reason,
        ];
    }
}
