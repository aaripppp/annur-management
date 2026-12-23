<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class EmployeeBankAccountService
{
    /** @param array{bank_name:mixed,account_number:mixed,account_holder_name:mixed,is_active?:mixed} $values */
    public function save(Employee $employee, array $values): EmployeeBankAccount
    {
        $validated = Validator::make($this->normalizedValues($values), [
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:100'],
            'account_holder_name' => ['required', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($employee, $validated): EmployeeBankAccount {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $account = EmployeeBankAccount::query()
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->first();
            if ($account === null) {
                return EmployeeBankAccount::query()->create([
                    'employee_id' => $lockedEmployee->id,
                    ...$validated,
                    'is_active' => $validated['is_active'],
                ]);
            }

            $changedAttributes = [];

            foreach ($validated as $attribute => $value) {
                if ($account->getAttribute($attribute) !== $value) {
                    $changedAttributes[$attribute] = $value;
                }
            }

            if ($changedAttributes !== []) {
                $account->update($changedAttributes);
            }

            return $account;
        }, attempts: 3);
    }

    public function delete(Employee $employee): void
    {
        DB::transaction(function () use ($employee): void {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $account = EmployeeBankAccount::query()
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->first();

            $account?->delete();
        }, attempts: 3);
    }

    public function deactivate(Employee $employee): ?EmployeeBankAccount
    {
        return DB::transaction(function () use ($employee): ?EmployeeBankAccount {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $account = EmployeeBankAccount::query()
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                return null;
            }

            $account->update(['is_active' => false]);

            return $account->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array{bank_name:mixed,account_number:mixed,account_holder_name:mixed,is_active?:mixed}  $values
     * @return array{bank_name:mixed,account_number:mixed,account_holder_name:mixed,is_active:mixed}
     */
    private function normalizedValues(array $values): array
    {
        return [
            'bank_name' => $this->trimString($values['bank_name'] ?? null),
            'account_number' => $this->trimString($values['account_number'] ?? null),
            'account_holder_name' => $this->trimString($values['account_holder_name'] ?? null),
            'is_active' => $values['is_active'] ?? true,
        ];
    }

    private function trimString(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
    }
}
