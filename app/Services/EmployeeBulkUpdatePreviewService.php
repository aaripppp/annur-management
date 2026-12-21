<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class EmployeeBulkUpdatePreviewService
{
    public const PREVIEW_ROW_LIMIT = 200;

    public const ERROR_ROW_LIMIT = 50;

    public const STATUS_READY = 'ready';

    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_BLOCKED = 'blocked';

    /** @var array<string, string> */
    private const EDITABLE_FIELDS = [
        'employee_number' => 'NIP',
        'name' => 'Nama',
        'employment_type' => 'Jenis Kepegawaian',
        'position' => 'Jabatan',
    ];

    public function __construct(private readonly EmployeeBulkUpdateSpreadsheet $spreadsheet) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function preview(array $rows, User $actor): array
    {
        $evaluation = $this->evaluate($rows, $actor);
        $previewRows = collect($evaluation['rows']);
        $blockedRows = $previewRows->where('status', self::STATUS_BLOCKED)->values();
        $summary = $evaluation['summary'];

        return [
            'rows' => $previewRows->take(self::PREVIEW_ROW_LIMIT)->all(),
            'error_rows' => $blockedRows->take(self::ERROR_ROW_LIMIT)->all(),
            'summary' => $summary,
            'shown_rows' => min($summary['total'], self::PREVIEW_ROW_LIMIT),
            'is_truncated' => $summary['total'] > self::PREVIEW_ROW_LIMIT,
            'shown_error_rows' => min($summary['blocked'], self::ERROR_ROW_LIMIT),
            'are_error_rows_truncated' => $summary['blocked'] > self::ERROR_ROW_LIMIT,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, summary: array{total: int, ready: int, unchanged: int, blocked: int}}
     */
    public function evaluate(array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize('bulkUpdate', Employee::class);
        $evaluatedRows = $this->validatedRows($rows);

        return [
            'rows' => $evaluatedRows->all(),
            'summary' => [
                'total' => $evaluatedRows->count(),
                'ready' => $evaluatedRows->where('status', self::STATUS_READY)->count(),
                'unchanged' => $evaluatedRows->where('status', self::STATUS_UNCHANGED)->count(),
                'blocked' => $evaluatedRows->where('status', self::STATUS_BLOCKED)->count(),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function errorRows(array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize('bulkUpdate', Employee::class);

        return $this->validatedRows($rows)
            ->where('status', self::STATUS_BLOCKED)
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function validatedRows(array $rows): Collection
    {
        $ids = collect($rows)
            ->pluck('id_sistem')
            ->filter(fn (mixed $id): bool => $this->isValidId($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
        $idCounts = $ids->countBy();
        $employees = $this->spreadsheet->employeesForIds($ids->unique()->all());
        $effectiveNips = $this->effectiveNips($rows, $employees);
        $nipCounts = collect($effectiveNips)->filter()->countBy();
        $existingNips = Employee::query()
            ->whereIn('employee_number', array_values(array_unique(array_filter($effectiveNips))))
            ->pluck('id', 'employee_number');

        return collect($rows)->map(function (array $row, int $index) use ($employees, $idCounts, $effectiveNips, $nipCounts, $existingNips): array {
            $errors = $row['cell_errors'] ?? [];
            $id = $row['id_sistem'] ?? '';
            $employee = null;

            if (! $this->isValidId($id)) {
                $errors[] = 'ID Sistem wajib berupa bilangan bulat positif.';
            } else {
                $employee = $employees->get((int) $id);

                if ($employee === null) {
                    $errors[] = "ID Sistem {$id} tidak ditemukan.";
                } elseif (($idCounts[(int) $id] ?? 0) > 1) {
                    $errors[] = "ID Sistem {$id} muncul lebih dari sekali dalam file.";
                }
            }

            $changes = [];

            if ($employee !== null) {
                if (! $employee->is_active) {
                    $errors[] = 'Pegawai nonaktif tidak dapat diperbarui melalui Bulk Update.';
                }

                $references = $this->spreadsheet->referenceSnapshot($employee);
                $expectedToken = $this->spreadsheet->integrityToken($employee, $references);
                $token = $row['integrity_token'] ?? '';

                if (! is_string($token) || $token === '' || ! hash_equals($expectedToken, $token)) {
                    $errors[] = 'Token integritas tidak valid. ID Sistem mungkin diubah atau data pegawai sudah berubah sejak export.';
                }

                $errors = [...$errors, ...$this->readonlyErrors($row, $employee, $references)];
                [$changes, $fieldErrors] = $this->editableChanges($row, $employee);
                $errors = [...$errors, ...$fieldErrors];
                $effectiveNip = $effectiveNips[$index] ?? $employee->employee_number;

                if (($nipCounts[$effectiveNip] ?? 0) > 1) {
                    $errors[] = "NIP {$effectiveNip} digunakan lebih dari sekali dalam file.";
                }

                $existingEmployeeId = $existingNips[$effectiveNip] ?? null;
                if ($existingEmployeeId !== null && (int) $existingEmployeeId !== $employee->id) {
                    $errors[] = "NIP {$effectiveNip} sudah digunakan pegawai lain.";
                }
            }

            $errors = array_values(array_unique($errors));
            $status = $errors !== []
                ? self::STATUS_BLOCKED
                : ($changes === [] ? self::STATUS_UNCHANGED : self::STATUS_READY);
            $accountSyncPlanned = $employee?->user_id !== null
                && collect($changes)->contains(fn (array $change): bool => in_array($change['field'], ['name', 'position'], true));

            return [
                'row_number' => (int) ($row['row_number'] ?? 0),
                'id_sistem' => (string) $id,
                'employee_number' => $employee?->employee_number ?? (is_string($row['employee_number'] ?? null) ? $row['employee_number'] : ''),
                'name' => $employee?->name ?? (is_string($row['name'] ?? null) ? $row['name'] : ''),
                'status' => $status,
                'status_label' => match ($status) {
                    self::STATUS_READY => 'Ready',
                    self::STATUS_UNCHANGED => 'Unchanged',
                    default => 'Blocked',
                },
                'changes' => $changes,
                'errors' => $errors,
                'account_sync_planned' => $accountSyncPlanned,
            ];
        })->values();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, Employee>  $employees
     * @return array<int, string>
     */
    private function effectiveNips(array $rows, Collection $employees): array
    {
        $effective = [];

        foreach ($rows as $index => $row) {
            $id = $row['id_sistem'] ?? '';
            $employee = $this->isValidId($id) ? $employees->get((int) $id) : null;
            $incoming = $row['employee_number'] ?? '';
            $normalizedIncoming = is_string($incoming) ? strtoupper(trim($incoming)) : '';
            $current = $employee?->employee_number ?? '';
            $effective[$index] = $normalizedIncoming === ''
                || $this->isFormulaSafeEncodingOfCurrentValue($normalizedIncoming, $current)
                    ? $current
                    : $normalizedIncoming;
        }

        return $effective;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{primary_unit: string, additional_units: string, attendance_group: string}  $references
     * @return list<string>
     */
    private function readonlyErrors(array $row, Employee $employee, array $references): array
    {
        $readonly = [
            'joined_at' => ['label' => 'Tanggal Bergabung', 'current' => $employee->joined_at->toDateString()],
            'ended_at' => ['label' => 'Tanggal Berakhir', 'current' => $employee->ended_at?->toDateString() ?? ''],
            'is_active_label' => ['label' => 'Status Aktif', 'current' => $employee->is_active ? 'Aktif' : 'Nonaktif'],
            'primary_unit' => ['label' => 'Unit Utama', 'current' => $references['primary_unit']],
            'additional_units' => ['label' => 'Unit Tambahan', 'current' => $references['additional_units']],
            'attendance_group' => ['label' => 'Kelompok Absensi', 'current' => $references['attendance_group']],
        ];
        $errors = [];

        foreach ($readonly as $field => $spec) {
            $incoming = $row[$field] ?? '';

            if (! is_string($incoming) || trim($incoming) === '') {
                continue;
            }

            $normalizedIncoming = $this->normalizedReadonly($field, $incoming);
            $normalizedCurrent = $this->normalizedReadonly($field, $spec['current']);

            if ($this->isFormulaSafeEncodingOfCurrentValue($normalizedIncoming, $normalizedCurrent)) {
                continue;
            }

            if ($normalizedIncoming !== $normalizedCurrent) {
                $errors[] = "{$spec['label']} adalah kolom readonly dan tidak boleh diubah.";
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function editableChanges(array $row, Employee $employee): array
    {
        $changes = [];
        $errors = [];

        foreach (self::EDITABLE_FIELDS as $field => $label) {
            $incoming = $row[$field] ?? '';

            if (! is_string($incoming) || trim($incoming) === '') {
                continue;
            }

            $normalized = $this->normalizedEditable($field, $incoming);
            $current = $this->currentValue($employee, $field);

            if ($this->isFormulaSafeEncodingOfCurrentValue($normalized, $current)) {
                continue;
            }

            $error = $this->fieldError($field, $label, $normalized);

            if ($error !== null) {
                $errors[] = $error;

                continue;
            }

            if ($normalized === $current) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => $label,
                'old' => $current,
                'new' => $normalized,
                'old_display' => $current === '' ? '—' : $current,
                'new_display' => $normalized,
            ];
        }

        return [$changes, $errors];
    }

    private function fieldError(string $field, string $label, string $value): ?string
    {
        $max = match ($field) {
            'employee_number' => 50,
            'name', 'position' => 255,
            default => null,
        };

        if ($max !== null && mb_strlen($value) > $max) {
            return "{$label} maksimal {$max} karakter.";
        }

        if ($field === 'employment_type' && EmploymentType::tryFrom($value) === null) {
            return 'Jenis Kepegawaian harus '.implode(' atau ', EmploymentType::options()).'.';
        }

        return null;
    }

    private function currentValue(Employee $employee, string $field): string
    {
        return match ($field) {
            'employee_number' => $employee->employee_number,
            'name' => $employee->name,
            'employment_type' => $employee->employment_type->value,
            'position' => $employee->position ?? '',
        };
    }

    private function normalizedEditable(string $field, string $value): string
    {
        $trimmed = trim($value);

        return match ($field) {
            'employee_number' => strtoupper($trimmed),
            'employment_type' => strtolower($trimmed),
            default => $trimmed,
        };
    }

    private function normalizedReadonly(string $field, string $value): string
    {
        $trimmed = trim($value);

        return match ($field) {
            'primary_unit', 'additional_units' => strtoupper($trimmed),
            'attendance_group' => strtolower($trimmed),
            'is_active_label' => strtolower($trimmed),
            default => $trimmed,
        };
    }

    private function isFormulaSafeEncodingOfCurrentValue(string $incoming, string $current): bool
    {
        return $current !== ''
            && str_contains('=+-@', $current[0])
            && $incoming === "'{$current}";
    }

    private function isValidId(mixed $id): bool
    {
        return is_string($id) && ctype_digit($id) && (int) $id > 0;
    }
}
