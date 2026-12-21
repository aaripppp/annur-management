<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmployeePayrollConfigurationService
{
    /** @param array{rate?:mixed,fixed_amount?:mixed} $values */
    public function saveComponent(
        Employee $employee,
        PayrollComponent $component,
        array $values,
    ): EmployeePayrollComponent {
        return DB::transaction(function () use ($employee, $component, $values): EmployeePayrollComponent {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $lockedComponent = PayrollComponent::query()->lockForUpdate()->findOrFail($component->id);
            $configuration = EmployeePayrollComponent::query()
                ->where('employee_id', $lockedEmployee->id)
                ->where('payroll_component_id', $lockedComponent->id)
                ->lockForUpdate()
                ->first();

            if ($configuration === null && ! $lockedComponent->is_active) {
                throw ValidationException::withMessages([
                    'payroll_component_id' => 'Komponen Payroll nonaktif tidak dapat ditambahkan.',
                ]);
            }

            return $this->persistConfiguration(
                $lockedEmployee,
                $lockedComponent,
                $configuration,
                $this->validatedValues($lockedComponent, $values),
            );
        }, attempts: 3);
    }

    public function removeComponent(Employee $employee, PayrollComponent $component): bool
    {
        return DB::transaction(function () use ($employee, $component): bool {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $configuration = EmployeePayrollComponent::query()
                ->where('employee_id', $lockedEmployee->id)
                ->where('payroll_component_id', $component->id)
                ->lockForUpdate()
                ->first();

            return $configuration?->delete() ?? false;
        }, attempts: 3);
    }

    /**
     * @param  list<array{payroll_component_id:mixed,rate?:mixed,fixed_amount?:mixed}>  $items
     * @return Collection<int, EmployeePayrollComponent>
     */
    public function syncComponents(
        Employee $employee,
        array $items,
        bool $removeMissing = false,
        bool $reload = true,
    ): Collection {
        return DB::transaction(function () use ($employee, $items, $removeMissing, $reload): Collection {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $componentIds = $this->componentIds($items);
            $components = PayrollComponent::query()
                ->whereIn('id', $componentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $existing = EmployeePayrollComponent::query()
                ->where('employee_id', $lockedEmployee->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('payroll_component_id');

            $validatedItems = collect($items)->map(function (array $item, int $index) use ($components, $existing): array {
                $componentId = (int) $item['payroll_component_id'];
                $component = $components->get($componentId);

                if (! $component instanceof PayrollComponent) {
                    throw ValidationException::withMessages([
                        "items.{$index}.payroll_component_id" => 'Komponen Payroll tidak ditemukan.',
                    ]);
                }

                if (! $component->is_active && ! $existing->has($componentId)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.payroll_component_id" => 'Komponen Payroll nonaktif tidak dapat ditambahkan.',
                    ]);
                }

                return [
                    'component' => $component,
                    'configuration' => $existing->get($componentId),
                    'values' => $this->validatedValues($component, $item, "items.{$index}."),
                ];
            });

            foreach ($validatedItems as $validatedItem) {
                $this->persistConfiguration(
                    $lockedEmployee,
                    $validatedItem['component'],
                    $validatedItem['configuration'],
                    $validatedItem['values'],
                );
            }

            if ($removeMissing) {
                $query = EmployeePayrollComponent::query()->where('employee_id', $lockedEmployee->id);

                if ($componentIds !== []) {
                    $query->whereNotIn('payroll_component_id', $componentIds);
                }

                $query->delete();
            }

            if (! $reload) {
                return new Collection;
            }

            return EmployeePayrollComponent::query()
                ->where('employee_id', $lockedEmployee->id)
                ->with('payrollComponent')
                ->orderBy('payroll_component_id')
                ->get();
        }, attempts: 3);
    }

    /** @param list<int> $componentIds */
    public function removeComponents(Employee $employee, array $componentIds): int
    {
        return DB::transaction(function () use ($employee, $componentIds): int {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $configurationIds = EmployeePayrollComponent::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereIn('payroll_component_id', array_values(array_unique($componentIds)))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($configurationIds->isEmpty()) {
                return 0;
            }

            return EmployeePayrollComponent::query()->whereKey($configurationIds)->delete();
        }, attempts: 3);
    }

    /**
     * @param  list<array{payroll_component_id:mixed}>  $items
     * @return list<int>
     */
    private function componentIds(array $items): array
    {
        $componentIds = [];

        foreach ($items as $index => $item) {
            if (! is_array($item) || filter_var($item['payroll_component_id'] ?? null, FILTER_VALIDATE_INT) === false) {
                throw ValidationException::withMessages([
                    "items.{$index}.payroll_component_id" => 'Komponen Payroll wajib dipilih.',
                ]);
            }

            $componentId = (int) $item['payroll_component_id'];

            if (in_array($componentId, $componentIds, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.payroll_component_id" => 'Komponen Payroll tidak boleh duplikat.',
                ]);
            }

            $componentIds[] = $componentId;
        }

        sort($componentIds);

        return $componentIds;
    }

    /**
     * @param  array{rate?:mixed,fixed_amount?:mixed}  $values
     * @return array{rate:?string,fixed_amount:?string}
     */
    private function validatedValues(PayrollComponent $component, array $values, string $prefix = ''): array
    {
        $normalized = [
            'rate' => $this->normalizeDecimal($values['rate'] ?? null, $prefix.'rate'),
            'fixed_amount' => $this->normalizeDecimal($values['fixed_amount'] ?? null, $prefix.'fixed_amount'),
        ];
        $rules = [
            'rate' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'fixed_amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ];

        if ($component->calculation_method === PayrollCalculationMethod::FixedMonthly) {
            $rules['fixed_amount'][0] = 'required';
            $this->rejectNonNull($normalized, ['rate'], $prefix);
        } elseif ($component->calculation_method === PayrollCalculationMethod::AttendanceQuantityXRate) {
            $rules['rate'][0] = 'required';
            $this->rejectNonNull($normalized, ['fixed_amount'], $prefix);
        } elseif ($component->calculation_method === PayrollCalculationMethod::ManualQuantityXRate) {
            $rules['rate'][0] = 'required';
            $this->rejectNonNull($normalized, ['fixed_amount'], $prefix);
        } elseif ($component->calculation_method === PayrollCalculationMethod::ManualMonthlyAmount) {
            $this->rejectNonNull($normalized, ['rate'], $prefix);
        } else {
            $this->rejectNonNull($normalized, ['rate', 'fixed_amount'], $prefix);
        }

        return Validator::make($normalized, $rules)->validate();
    }

    private function normalizeDecimal(mixed $value, string $field): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (is_float($value) || (! is_int($value) && ! is_string($value))) {
            throw ValidationException::withMessages([
                $field => 'Nilai harus dikirim sebagai angka desimal yang presisi.',
            ]);
        }

        return trim((string) $value);
    }

    /** @param array{rate:?string,fixed_amount:?string} $values */
    private function rejectNonNull(array $values, array $fields, string $prefix): void
    {
        foreach ($fields as $field) {
            if ($values[$field] !== null) {
                throw ValidationException::withMessages([
                    $prefix.$field => 'Field tidak berlaku untuk metode kalkulasi komponen ini.',
                ]);
            }
        }
    }

    /**
     * @param  array{rate:?string,fixed_amount:?string}  $values
     */
    private function persistConfiguration(
        Employee $employee,
        PayrollComponent $component,
        ?EmployeePayrollComponent $configuration,
        array $values,
    ): EmployeePayrollComponent {
        if ($configuration === null) {
            return EmployeePayrollComponent::query()->create([
                'employee_id' => $employee->id,
                'payroll_component_id' => $component->id,
                ...$values,
            ]);
        }

        $configuration->update($values);

        return $configuration->refresh();
    }
}
