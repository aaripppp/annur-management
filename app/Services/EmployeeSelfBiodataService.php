<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EmployeeSelfBiodataService
{
    private const FIELDS = [
        'national_id_number',
        'education_level',
        'education_major',
        'marital_status',
        'spouse_name',
        'children_count',
        'personal_phone',
        'personal_email',
        'domicile_address',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_phone',
    ];

    public function __construct(
        private readonly EmployeeAccessService $employeeAccessService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(User $actor, array $validated): Employee
    {
        try {
            return DB::transaction(function () use ($actor, $validated): Employee {
                $lockedActor = User::query()
                    ->whereKey($actor->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $employee = Employee::query()
                    ->where('user_id', $lockedActor->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedActor->setRelation('employee', $employee);
                abort_unless($this->employeeAccessService->allows($lockedActor), 403);
                Gate::forUser($lockedActor)->authorize('updateOwnBiodata', $employee);

                $attributes = $this->whitelistedAttributes($validated);
                $changedAttributes = $this->changedAttributes($employee, $attributes);

                if ($changedAttributes === []) {
                    return $employee;
                }

                $employee->update($changedAttributes);

                return $employee->refresh();
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($this->isNationalIdUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'national_id_number' => 'NIK sudah digunakan oleh pegawai lain.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function whitelistedAttributes(array $validated): array
    {
        $attributes = [];

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $field === 'children_count' && $validated[$field] !== null
                    ? (int) $validated[$field]
                    : $validated[$field];
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function changedAttributes(Employee $employee, array $attributes): array
    {
        $changed = [];

        foreach ($attributes as $field => $value) {
            $currentValue = match ($field) {
                'education_level', 'marital_status' => $employee->getAttribute($field)?->value,
                'children_count' => $employee->children_count,
                default => $employee->getAttribute($field),
            };

            if ($currentValue !== $value) {
                $changed[$field] = $value;
            }
        }

        return $changed;
    }

    private function isNationalIdUniqueViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            && (str_contains($message, 'employees_national_id_hash_unique')
                || str_contains($message, 'employees.national_id_hash'));
    }
}
