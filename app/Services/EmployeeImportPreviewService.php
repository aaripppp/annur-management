<?php

namespace App\Services;

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use UnitEnum;

class EmployeeImportPreviewService
{
    public const PREVIEW_ROW_LIMIT = 200;

    public const ERROR_ROW_LIMIT = 50;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function preview(array $rows, User $actor, CarbonInterface|string|null $referenceDate = null): array
    {
        $plannedRows = collect($this->plan($rows, $actor, $referenceDate));
        $errorRows = $plannedRows->where('status', 'error')->values();
        $summary = [
            'total' => $plannedRows->count(),
            'create' => $plannedRows->where('status', 'new')->count(),
            'update' => $plannedRows->where('status', 'update')->count(),
            'unchanged' => $plannedRows->where('status', 'unchanged')->count(),
            'error' => $errorRows->count(),
        ];

        return [
            'rows' => $plannedRows->take(self::PREVIEW_ROW_LIMIT)->map(fn (array $row): array => $this->publicRow($row))->all(),
            'error_rows' => $errorRows->take(self::ERROR_ROW_LIMIT)->map(fn (array $row): array => $this->publicRow($row))->all(),
            'summary' => $summary,
            'has_errors' => $summary['error'] > 0,
            'shown_rows' => min($summary['total'], self::PREVIEW_ROW_LIMIT),
            'is_truncated' => $summary['total'] > self::PREVIEW_ROW_LIMIT,
            'shown_error_rows' => min($summary['error'], self::ERROR_ROW_LIMIT),
            'are_error_rows_truncated' => $summary['error'] > self::ERROR_ROW_LIMIT,
            'integrity_hash' => $this->integrityHash($plannedRows->all()),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function errorRows(array $rows, User $actor, CarbonInterface|string|null $referenceDate = null): array
    {
        return collect($this->plan($rows, $actor, $referenceDate))
            ->where('status', 'error')
            ->map(fn (array $row): array => $this->publicRow($row))
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function plan(
        array $rows,
        User $actor,
        CarbonInterface|string|null $referenceDate = null,
        bool $lockForUpdate = false,
    ): array {
        Gate::forUser($actor)->authorize('import', Employee::class);
        $today = $referenceDate === null
            ? CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay()
            : CarbonImmutable::parse($referenceDate, (string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
        $normalizedRows = collect($rows)->map(fn (array $row): array => $this->normalizeRow($row))->values();
        $employeeNumbers = $normalizedRows
            ->pluck('employee_number')
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values();
        $numberCounts = $employeeNumbers->countBy();
        $nationalIdHashes = $normalizedRows
            ->pluck('national_id_number')
            ->filter(fn (mixed $value): bool => is_string($value) && preg_match('/^\d{16}$/', $value) === 1)
            ->map(fn (string $value): string => Employee::nationalIdHash($value));
        $relevantEmployees = $this->relevantEmployees(
            $employeeNumbers->unique()->all(),
            $nationalIdHashes->unique()->all(),
            $lockForUpdate,
        );
        $existingEmployees = $relevantEmployees
            ->whereIn('employee_number', $employeeNumbers->unique()->all())
            ->keyBy('employee_number');
        $employeeIds = $existingEmployees->pluck('id')->all();
        $units = $this->models(SchoolUnit::query()->orderBy('id'), $lockForUpdate);
        $groups = $this->models(AttendanceGroup::query()->orderBy('id'), $lockForUpdate);
        $unitAssignments = $this->currentUnitAssignments($employeeIds, $today, $lockForUpdate);
        $groupAssignments = $this->currentGroupAssignments($employeeIds, $today, $lockForUpdate);
        $bankAccounts = Gate::forUser($actor)->allows('manage-employee-bank-account')
            ? $this->bankAccounts($employeeIds, $lockForUpdate)
            : collect();
        $nationalIdCounts = $nationalIdHashes->countBy();
        $nationalIdOwners = $relevantEmployees
            ->filter(fn (Employee $employee): bool => is_string($employee->national_id_hash))
            ->pluck('id', 'national_id_hash');

        return $normalizedRows->map(function (array $row) use (
            $actor,
            $today,
            $numberCounts,
            $existingEmployees,
            $units,
            $groups,
            $unitAssignments,
            $groupAssignments,
            $bankAccounts,
            $nationalIdCounts,
            $nationalIdOwners,
        ): array {
            /** @var Employee|null $employee */
            $employee = is_string($row['employee_number'])
                ? $existingEmployees->get($row['employee_number'])
                : null;
            $isCreate = $employee === null;
            $errors = $row['cell_errors'];
            $validator = Validator::make($row, $this->validationRules($isCreate), $this->validationMessages());
            $errors = [...$errors, ...$validator->errors()->all()];

            if (is_string($row['employee_number']) && $row['employee_number'] !== '' && ($numberCounts[$row['employee_number']] ?? 0) > 1) {
                $errors[] = "NIP {$row['employee_number']} muncul lebih dari sekali dalam file.";
            }

            $nationalIdHash = null;
            if (is_string($row['national_id_number']) && preg_match('/^\d{16}$/', $row['national_id_number']) === 1) {
                $nationalIdHash = Employee::nationalIdHash($row['national_id_number']);

                if (($nationalIdCounts[$nationalIdHash] ?? 0) > 1) {
                    $errors[] = 'NIK muncul lebih dari sekali dalam file.';
                }

                $ownerId = $nationalIdOwners->get($nationalIdHash);
                if ($ownerId !== null && (int) $ownerId !== $employee?->id) {
                    $errors[] = 'NIK sudah digunakan pegawai lain.';
                }
            }

            $resolved = $this->resolveAssignments(
                $row,
                $employee,
                $units,
                $groups,
                $unitAssignments->get($employee?->id, collect()),
                $groupAssignments->get($employee?->id),
            );
            $errors = [...$errors, ...$resolved['errors']];
            $protectedErrors = $this->protectedFieldErrors($row, $employee);
            $errors = [...$errors, ...$protectedErrors];
            $attributes = $this->employeeAttributes($row, $employee);
            $changes = $this->employeeChanges($attributes, $employee);
            $bank = $this->bankPlan($row, $employee, $bankAccounts->get($employee?->id), $actor);
            $errors = [...$errors, ...$bank['errors']];

            if ($bank['payload'] !== null) {
                $changes['bank_account'] = $bank['payload'];
            }

            $errors = array_values(array_unique($errors));
            $status = match (true) {
                $errors !== [] => 'error',
                $isCreate => 'new',
                $changes !== [] => 'update',
                default => 'unchanged',
            };
            $effectiveFrom = $isCreate && is_string($row['joined_at']) && $this->isDateString($row['joined_at'])
                ? CarbonImmutable::parse($row['joined_at'])->max($today)->toDateString()
                : null;
            if ($isCreate && $effectiveFrom !== null && $row['ended_at'] !== '' && $row['ended_at'] < $effectiveFrom) {
                $errors[] = "Tanggal Berakhir tidak boleh sebelum tanggal efektif penempatan {$effectiveFrom}.";
                $errors = array_values(array_unique($errors));
                $status = 'error';
            }
            $changeLabels = array_values(array_map(
                fn (string $field): string => $this->fieldLabel($field),
                array_keys($changes),
            ));

            return [
                ...$row,
                'employee_id' => $employee?->id,
                'status' => $status,
                'errors' => $errors,
                'changes' => $changes,
                'change_labels' => $changeLabels,
                'employee_attributes' => $isCreate ? $attributes : array_intersect_key($attributes, $changes),
                'primary_unit_id' => $resolved['primary_unit_id'],
                'additional_unit_ids' => $resolved['additional_unit_ids'],
                'attendance_group_id' => $resolved['attendance_group_id'],
                'primary_unit_label' => $resolved['primary_unit_label'],
                'attendance_group_label' => $resolved['attendance_group_label'],
                'effective_from' => $effectiveFrom,
                'bank_payload' => $bank['payload'],
                'snapshot' => $this->snapshot($employee, $resolved, $bankAccounts->get($employee?->id), $nationalIdHash),
            ];
        })->values()->all();
    }

    /** @param list<array<string, mixed>> $plannedRows */
    public function integrityHash(array $plannedRows): string
    {
        return hash_hmac(
            'sha256',
            json_encode($plannedRows, JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    /** @param list<string> $employeeNumbers
     * @return Collection<int, Employee>
     */
    private function relevantEmployees(array $employeeNumbers, array $nationalIdHashes, bool $lockForUpdate): Collection
    {
        if ($employeeNumbers === [] && $nationalIdHashes === []) {
            return collect();
        }

        $query = Employee::query()
            ->where(function (Builder $query) use ($employeeNumbers, $nationalIdHashes): void {
                if ($employeeNumbers !== []) {
                    $query->whereIn('employee_number', $employeeNumbers);
                }

                if ($nationalIdHashes !== []) {
                    $method = $employeeNumbers === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('national_id_hash', $nationalIdHashes);
                }
            })
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /** @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function models(Builder $query, bool $lockForUpdate): Collection
    {
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /** @param list<int> $employeeIds
     * @return Collection<int, Collection<int, EmployeeUnit>>
     */
    private function currentUnitAssignments(array $employeeIds, CarbonImmutable $today, bool $lockForUpdate): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        $query = EmployeeUnit::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $today->toDateString())
            ->where(fn (Builder $periodQuery) => $periodQuery
                ->whereNull('effective_until')
                ->orWhereDate('effective_until', '>', $today->toDateString()))
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->groupBy('employee_id');
    }

    /** @param list<int> $employeeIds
     * @return Collection<int, EmployeeAttendanceGroupAssignment>
     */
    private function currentGroupAssignments(array $employeeIds, CarbonImmutable $today, bool $lockForUpdate): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        $query = EmployeeAttendanceGroupAssignment::query()
            ->whereIn('employee_id', $employeeIds)
            ->activeOn($today)
            ->orderByDesc('effective_from')
            ->orderByDesc('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->unique('employee_id')->keyBy('employee_id');
    }

    /** @param list<int> $employeeIds
     * @return Collection<int, EmployeeBankAccount>
     */
    private function bankAccounts(array $employeeIds, bool $lockForUpdate): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        $query = EmployeeBankAccount::query()->whereIn('employee_id', $employeeIds)->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('employee_id');
    }

    /** @return array<string, mixed> */
    private function normalizeRow(array $row): array
    {
        $normalized = array_replace([
            'row_number' => 0,
            'employee_number' => '',
            'name' => '',
            'employment_type' => '',
            'position' => '',
            'joined_at' => '',
            'ended_at' => '',
            'is_active_label' => '',
            'primary_unit_code' => '',
            'additional_unit_codes' => [],
            'attendance_group_code' => '',
            'national_id_number' => '',
            'gender' => '',
            'birth_place' => '',
            'birth_date' => '',
            'employment_status' => '',
            'education_level' => '',
            'education_major' => '',
            'marital_status' => '',
            'spouse_name' => '',
            'children_count' => '',
            'personal_phone' => '',
            'personal_email' => '',
            'domicile_address' => '',
            'emergency_contact_name' => '',
            'emergency_contact_relationship' => '',
            'emergency_phone' => '',
            'bank_name' => '',
            'bank_account_number' => '',
            'bank_account_holder_name' => '',
            'bank_is_active_label' => '',
            'source_format' => 'legacy',
            'cell_errors' => [],
        ], $row);

        foreach ([
            'employee_number', 'name', 'position', 'joined_at', 'ended_at', 'is_active_label',
            'primary_unit_code', 'attendance_group_code', 'national_id_number', 'birth_place',
            'birth_date', 'education_major', 'spouse_name', 'personal_phone', 'personal_email',
            'domicile_address', 'emergency_contact_name', 'emergency_contact_relationship',
            'emergency_phone', 'bank_name', 'bank_account_number', 'bank_account_holder_name',
            'bank_is_active_label',
        ] as $field) {
            if (is_string($normalized[$field] ?? null)) {
                $normalized[$field] = trim($normalized[$field]);
            }
        }

        $normalized['employment_type'] = $this->enumValue($normalized['employment_type'] ?? '', EmploymentType::class);
        $normalized['gender'] = $this->enumValue($normalized['gender'] ?? '', EmployeeGender::class);
        $normalized['employment_status'] = $this->enumValue($normalized['employment_status'] ?? '', EmployeeEmploymentStatus::class);
        $normalized['education_level'] = $this->enumValue($normalized['education_level'] ?? '', EmployeeEducationLevel::class);
        $normalized['marital_status'] = $this->enumValue($normalized['marital_status'] ?? '', EmployeeMaritalStatus::class);
        $normalized['is_active'] = $this->booleanLabel($normalized['is_active_label'] ?? '');
        $normalized['bank_is_active'] = $this->booleanLabel($normalized['bank_is_active_label'] ?? '');
        $normalized['additional_unit_codes'] = is_array($normalized['additional_unit_codes'] ?? null)
            ? array_values(array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $normalized['additional_unit_codes']))
            : [];
        $normalized['cell_errors'] = is_array($normalized['cell_errors'] ?? null) ? $normalized['cell_errors'] : [];

        return $normalized;
    }

    /** @return array<string, array<int, mixed>> */
    private function validationRules(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'nullable';

        return [
            'employee_number' => ['required', 'string', 'max:50'],
            'name' => [$required, 'string', 'max:255'],
            'employment_type' => [$required, Rule::enum(EmploymentType::class)],
            'position' => ['nullable', 'string', 'max:255'],
            'joined_at' => [$required, 'date_format:Y-m-d'],
            'ended_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:joined_at'],
            'is_active' => ['nullable', 'boolean'],
            'national_id_number' => ['nullable', 'string', 'regex:/^\d{16}$/'],
            'gender' => ['nullable', Rule::enum(EmployeeGender::class)],
            'birth_place' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'employment_status' => ['nullable', Rule::in(EmployeeEmploymentStatus::inputValues())],
            'education_level' => ['nullable', Rule::enum(EmployeeEducationLevel::class)],
            'education_major' => ['nullable', 'string', 'max:150'],
            'marital_status' => ['nullable', Rule::enum(EmployeeMaritalStatus::class)],
            'spouse_name' => ['nullable', 'string', 'max:255'],
            'children_count' => ['nullable', 'integer', 'between:0,65535'],
            'personal_phone' => ['nullable', 'string', 'max:25'],
            'personal_email' => ['nullable', 'email:rfc', 'max:254'],
            'domicile_address' => ['nullable', 'string', 'max:2000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            'emergency_phone' => ['nullable', 'string', 'max:25'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_account_holder_name' => ['nullable', 'string', 'max:255'],
            'bank_is_active' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    private function validationMessages(): array
    {
        return [
            'employee_number.required' => 'NIP wajib diisi.',
            'employee_number.string' => 'NIP harus berupa teks.',
            'employee_number.max' => 'NIP maksimal 50 karakter.',
            'name.required' => 'Nama Lengkap wajib diisi untuk pegawai baru.',
            'name.string' => 'Nama Lengkap harus berupa teks.',
            'name.max' => 'Nama Lengkap maksimal 255 karakter.',
            'employment_type.required' => 'Jenis Pegawai wajib diisi untuk pegawai baru.',
            'employment_type.enum' => 'Jenis Pegawai harus '.implode(' atau ', EmploymentType::options()).'.',
            'joined_at.required' => 'TMT wajib diisi untuk pegawai baru.',
            'joined_at.date_format' => 'TMT tidak valid.',
            'ended_at.date_format' => 'Tanggal Berakhir tidak valid.',
            'ended_at.after_or_equal' => 'Tanggal Berakhir tidak boleh sebelum TMT.',
            'is_active.boolean' => 'Status Keaktifan harus Aktif atau Nonaktif.',
            'national_id_number.regex' => 'NIK harus terdiri dari tepat 16 digit.',
            'gender.enum' => 'Jenis Kelamin tidak valid.',
            'birth_date.date_format' => 'Tanggal Lahir tidak valid.',
            'birth_date.before_or_equal' => 'Tanggal Lahir tidak boleh melebihi hari ini.',
            'employment_status.in' => 'Status Kepegawaian tidak valid.',
            'education_level.enum' => 'Pendidikan Terakhir tidak valid.',
            'marital_status.enum' => 'Status Pernikahan tidak valid.',
            'children_count.integer' => 'Jumlah Anak harus berupa bilangan bulat.',
            'children_count.between' => 'Jumlah Anak harus antara 0 dan 65535.',
            'personal_email.email' => 'Format Email Pribadi tidak valid.',
            'bank_is_active.boolean' => 'Status Rekening harus Aktif atau Nonaktif.',
            'max' => ':attribute melebihi panjang maksimum yang diizinkan.',
            'string' => ':attribute harus berupa teks.',
        ];
    }

    /**
     * @param  Collection<int, SchoolUnit>  $units
     * @param  Collection<int, AttendanceGroup>  $groups
     * @param  Collection<int, EmployeeUnit>  $currentUnits
     * @return array<string, mixed>
     */
    private function resolveAssignments(
        array $row,
        ?Employee $employee,
        Collection $units,
        Collection $groups,
        Collection $currentUnits,
        ?EmployeeAttendanceGroupAssignment $currentGroup,
    ): array {
        $errors = [];
        $currentPrimary = $currentUnits->firstWhere('is_primary', true);
        $currentAdditionalIds = $currentUnits
            ->where('is_primary', false)
            ->pluck('school_unit_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $primaryInput = is_string($row['primary_unit_code']) ? trim($row['primary_unit_code']) : '';
        $primary = $primaryInput === '' ? null : $this->masterByLabel($units, $primaryInput);
        $additionalInputs = collect($row['additional_unit_codes'])->filter(fn (mixed $value): bool => is_string($value) && $value !== '')->values();
        $additional = $additionalInputs->map(fn (string $value): ?SchoolUnit => $this->masterByLabel($units, $value));
        $groupInput = is_string($row['attendance_group_code']) ? trim($row['attendance_group_code']) : '';
        $group = $groupInput === '' ? null : $this->masterByLabel($groups, $groupInput);

        if ($employee === null && $primaryInput === '') {
            $errors[] = 'Unit Utama wajib diisi untuk pegawai baru.';
        } elseif ($primaryInput !== '' && $primary === null) {
            $errors[] = 'Unit Utama tidak terdaftar.';
        } elseif ($employee === null && $primary !== null && ! $primary->is_active) {
            $errors[] = 'Unit Utama pegawai baru harus aktif.';
        } elseif ($employee !== null && $primary !== null && $primary->id !== $currentPrimary?->school_unit_id) {
            $errors[] = 'Perubahan Unit Utama tidak diizinkan melalui import. Gunakan Master Pegawai.';
        }

        foreach ($additionalInputs as $index => $input) {
            $resolvedUnit = $additional->get($index);
            if ($resolvedUnit === null) {
                $errors[] = "Unit tambahan {$input} tidak terdaftar.";
            } elseif ($employee === null && ! $resolvedUnit->is_active) {
                $errors[] = "Unit tambahan {$input} tidak aktif.";
            }
        }

        $additionalIds = $additional->filter()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if (count($additionalIds) !== count(array_unique($additionalIds))) {
            $errors[] = 'Unit Tambahan tidak boleh duplikat.';
        }
        if ($primary !== null && in_array($primary->id, $additionalIds, true)) {
            $errors[] = 'Unit Tambahan tidak boleh sama dengan Unit Utama.';
        }

        $sortedAdditionalIds = collect($additionalIds)->unique()->sort()->values()->all();
        if ($employee !== null && $additionalInputs->isNotEmpty() && $sortedAdditionalIds !== $currentAdditionalIds) {
            $errors[] = 'Perubahan Unit Tambahan tidak diizinkan melalui import. Gunakan Master Pegawai.';
        }

        if ($groupInput !== '' && $group === null) {
            $errors[] = 'Kelompok Absensi tidak terdaftar.';
        } elseif ($employee === null && $group !== null && ! $group->is_active) {
            $errors[] = 'Kelompok Absensi pegawai baru harus aktif.';
        } elseif ($employee !== null && $group !== null && $group->id !== $currentGroup?->attendance_group_id) {
            $errors[] = 'Perubahan Kelompok Absensi tidak diizinkan melalui import. Gunakan Master Pegawai.';
        }

        return [
            'errors' => $errors,
            'primary_unit_id' => $employee !== null && $primaryInput === '' ? $currentPrimary?->school_unit_id : $primary?->id,
            'additional_unit_ids' => $employee !== null && $additionalInputs->isEmpty() ? $currentAdditionalIds : $sortedAdditionalIds,
            'attendance_group_id' => $employee !== null && $groupInput === '' ? $currentGroup?->attendance_group_id : $group?->id,
            'primary_unit_label' => $primary?->displayLabel() ?? $this->unitLabel($units, $currentPrimary?->school_unit_id),
            'attendance_group_label' => $group?->name ?? $groups->firstWhere('id', $currentGroup?->attendance_group_id)?->name,
            'master_snapshot' => [
                'primary' => $primary === null ? null : [$primary->id, $primary->is_active, $primary->updated_at?->toJSON()],
                'additional' => $additional->filter()->map(fn (SchoolUnit $unit): array => [$unit->id, $unit->is_active, $unit->updated_at?->toJSON()])->values()->all(),
                'group' => $group === null ? null : [$group->id, $group->is_active, $group->updated_at?->toJSON()],
            ],
            'assignment_snapshot' => [
                'units' => $currentUnits->map(fn (EmployeeUnit $assignment): array => [
                    $assignment->id,
                    $assignment->school_unit_id,
                    $assignment->is_primary,
                    $assignment->effective_from?->toDateString(),
                    $assignment->effective_until?->toDateString(),
                    $assignment->updated_at?->toJSON(),
                ])->values()->all(),
                'group' => $currentGroup === null ? null : [
                    $currentGroup->id,
                    $currentGroup->attendance_group_id,
                    $currentGroup->effective_from?->toDateString(),
                    $currentGroup->effective_until?->toDateString(),
                    $currentGroup->updated_at?->toJSON(),
                ],
            ],
        ];
    }

    /** @param Collection<int, SchoolUnit|AttendanceGroup> $models */
    private function masterByLabel(Collection $models, string $value): SchoolUnit|AttendanceGroup|null
    {
        $needle = $this->normalizedLabel($value);
        $matches = $models->filter(function (SchoolUnit|AttendanceGroup $model) use ($needle): bool {
            $labels = [$model->code, $model->name];

            if ($model instanceof SchoolUnit) {
                $labels[] = $model->displayLabel();
            }

            return collect($labels)->contains(fn (?string $label): bool => $label !== null && $this->normalizedLabel($label) === $needle);
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function normalizedLabel(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
    }

    /** @param Collection<int, SchoolUnit> $units */
    private function unitLabel(Collection $units, mixed $unitId): ?string
    {
        return $unitId === null ? null : $units->firstWhere('id', $unitId)?->displayLabel();
    }

    /** @return list<string> */
    private function protectedFieldErrors(array $row, ?Employee $employee): array
    {
        if ($employee === null) {
            return [];
        }

        $errors = [];
        if ($row['joined_at'] !== '' && $row['joined_at'] !== $employee->joined_at->toDateString()) {
            $errors[] = 'Perubahan TMT tidak diizinkan melalui import.';
        }
        if ($row['ended_at'] !== '' && $row['ended_at'] !== $employee->ended_at?->toDateString()) {
            $errors[] = 'Perubahan Tanggal Berakhir tidak diizinkan melalui import.';
        }
        if ($row['is_active'] !== null && $row['is_active'] !== (bool) $employee->is_active) {
            $errors[] = 'Perubahan Status Keaktifan tidak diizinkan melalui import.';
        }

        return $errors;
    }

    /** @return array<string, mixed> */
    private function employeeAttributes(array $row, ?Employee $employee): array
    {
        $attributes = [];
        $fields = [
            'name', 'employment_type', 'position', 'national_id_number', 'gender', 'birth_place',
            'birth_date', 'employment_status', 'education_level', 'education_major', 'marital_status',
            'spouse_name', 'children_count', 'personal_phone', 'personal_email', 'domicile_address',
            'emergency_contact_name', 'emergency_contact_relationship', 'emergency_phone',
        ];

        foreach ($fields as $field) {
            $value = $row[$field] ?? '';
            if ($employee !== null && $value === '') {
                continue;
            }

            $attributes[$field] = $value === '' ? null : ($field === 'children_count' ? (int) $value : $value);
        }

        if ($employee === null) {
            $attributes = [
                'employee_number' => $row['employee_number'],
                ...$attributes,
                'joined_at' => $row['joined_at'],
                'ended_at' => $row['ended_at'] === '' ? null : $row['ended_at'],
                'is_active' => $row['is_active'] ?? true,
            ];
        }

        return $attributes;
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function employeeChanges(array $attributes, ?Employee $employee): array
    {
        if ($employee === null) {
            return $attributes;
        }

        $changes = [];
        foreach ($attributes as $field => $value) {
            $current = $this->employeeComparableValue($employee, $field);
            $incoming = $field === 'national_id_number' && is_string($value)
                ? Employee::nationalIdHash($value)
                : $this->comparableValue($value);

            if ($current !== $incoming) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    private function employeeComparableValue(Employee $employee, string $field): mixed
    {
        if ($field === 'national_id_number') {
            return $employee->national_id_hash;
        }

        $value = $employee->getAttribute($field);

        return $this->comparableValue($value);
    }

    private function comparableValue(mixed $value): mixed
    {
        if ($value instanceof UnitEnum) {
            return $value->value;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (is_bool($value) || is_int($value) || $value === null) {
            return $value;
        }

        return (string) $value;
    }

    /** @return array{payload:?array<string,mixed>,errors:list<string>} */
    private function bankPlan(array $row, ?Employee $employee, ?EmployeeBankAccount $account, User $actor): array
    {
        $core = [
            'bank_name' => $row['bank_name'],
            'account_number' => $row['bank_account_number'],
            'account_holder_name' => $row['bank_account_holder_name'],
        ];
        $hasCore = collect($core)->contains(fn (mixed $value): bool => $value !== '');
        $hasAny = $hasCore || $row['bank_is_active_label'] !== '';

        if (! $hasAny) {
            return ['payload' => null, 'errors' => []];
        }

        if (! Gate::forUser($actor)->allows('manage-employee-bank-account')) {
            return ['payload' => null, 'errors' => ['Anda tidak berwenang mengimpor data rekening bank. Kosongkan kolom Z sampai AC.']];
        }

        if (collect($core)->contains(fn (mixed $value): bool => $value === '')) {
            return ['payload' => null, 'errors' => ['Data rekening belum lengkap. Nama Bank, Nomor Rekening, dan Nama Pemilik Rekening wajib diisi bersama.']];
        }

        $desiredActive = $row['bank_is_active'] ?? $account?->is_active ?? true;
        $payload = [...$core, 'is_active' => $desiredActive];

        if ($account !== null
            && $account->bank_name === $payload['bank_name']
            && $account->account_number === $payload['account_number']
            && $account->account_holder_name === $payload['account_holder_name']
            && (bool) $account->is_active === $payload['is_active']) {
            return ['payload' => null, 'errors' => []];
        }

        return ['payload' => $payload, 'errors' => []];
    }

    /** @param array<string, mixed> $resolved */
    private function snapshot(?Employee $employee, array $resolved, ?EmployeeBankAccount $bank, ?string $nationalIdHash): string
    {
        return hash('sha256', json_encode([
            'employee' => $employee?->getRawOriginal(),
            'employee_updated_at' => $employee?->updated_at?->toJSON(),
            'assignments' => $resolved['assignment_snapshot'],
            'masters' => $resolved['master_snapshot'],
            'bank' => $bank?->getRawOriginal(),
            'bank_updated_at' => $bank?->updated_at?->toJSON(),
            'national_id_hash' => $nationalIdHash,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function publicRow(array $row): array
    {
        return [
            'row_number' => $row['row_number'],
            'employee_number' => is_string($row['employee_number']) ? $row['employee_number'] : '',
            'name' => is_string($row['name']) ? $row['name'] : '',
            'primary_unit_label' => $row['primary_unit_label'] ?? '—',
            'attendance_group_label' => $row['attendance_group_label'] ?? '—',
            'status' => $row['status'],
            'status_label' => match ($row['status']) {
                'new' => 'Baru',
                'update' => 'Update',
                'unchanged' => 'Tidak Berubah',
                default => 'Error',
            },
            'change_labels' => $row['change_labels'],
            'errors' => $row['errors'],
        ];
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'name' => 'Nama Lengkap',
            'employment_type' => 'Jenis Pegawai',
            'position' => 'Jabatan',
            'national_id_number' => 'NIK',
            'gender' => 'Jenis Kelamin',
            'birth_place' => 'Tempat Lahir',
            'birth_date' => 'Tanggal Lahir',
            'employment_status' => 'Status Kepegawaian',
            'education_level' => 'Pendidikan Terakhir',
            'education_major' => 'Jurusan',
            'marital_status' => 'Status Pernikahan',
            'spouse_name' => 'Nama Suami/Istri',
            'children_count' => 'Jumlah Anak',
            'personal_phone' => 'No. HP',
            'personal_email' => 'Email Pribadi',
            'domicile_address' => 'Alamat Domisili',
            'emergency_contact_name' => 'Nama Kontak Darurat',
            'emergency_contact_relationship' => 'Hubungan',
            'emergency_phone' => 'No. HP Darurat',
            'bank_account' => 'Rekening Bank',
            default => $field,
        };
    }

    /** @param class-string<UnitEnum> $enumClass */
    private function enumValue(mixed $value, string $enumClass): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        if (method_exists($enumClass, 'tryFromImportValue')) {
            $resolved = $enumClass::tryFromImportValue($value);

            if ($resolved !== null) {
                return $resolved->value;
            }
        }

        $needle = $this->normalizedLabel($value);
        foreach ($enumClass::cases() as $case) {
            if ($this->normalizedLabel($case->value) === $needle
                || (method_exists($case, 'label') && $this->normalizedLabel($case->label()) === $needle)) {
                return $case->value;
            }
        }

        return mb_strtolower(trim($value));
    }

    private function booleanLabel(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return match (mb_strtolower(trim($value))) {
            'aktif', 'active', '1', 'ya' => true,
            'nonaktif', 'non-aktif', 'inactive', '0', 'tidak' => false,
            default => mb_strtolower(trim($value)),
        };
    }

    private function isDateString(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }
}
