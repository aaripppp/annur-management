<?php

namespace App\Services;

use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EmployeeImportService
{
    public function __construct(
        private readonly EmployeeImportSpreadsheet $spreadsheet,
        private readonly EmployeeImportPreviewService $previewService,
        private readonly EmployeeUnitAssignmentService $unitAssignmentService,
        private readonly EmployeeAttendanceGroupService $attendanceGroupService,
        private readonly EmployeeAccountService $accountService,
        private readonly EmployeeBankAccountService $bankAccountService,
    ) {}

    /**
     * @return array{
     *   created:int,
     *   updated:int,
     *   unchanged:int,
     *   employees:int,
     *   accounts:int,
     *   unit_assignments:int,
     *   group_assignments:int,
     *   bank_accounts:int
     * }
     */
    public function import(string $path, User $actor, ?string $expectedIntegrityHash = null): array
    {
        Gate::forUser($actor)->authorize('import', Employee::class);
        $referenceDate = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
        $rows = $this->spreadsheet->read($path);

        if ($rows === []) {
            throw ValidationException::withMessages(['import' => 'File tidak memiliki data pegawai.']);
        }

        return DB::transaction(function () use ($rows, $actor, $referenceDate, $expectedIntegrityHash): array {
            $lockedActor = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->firstOrFail();
            Gate::forUser($lockedActor)->authorize('import', Employee::class);
            $plan = $this->previewService->plan($rows, $lockedActor, $referenceDate, lockForUpdate: true);
            $this->ensureReady($plan);
            $currentIntegrityHash = $this->previewService->integrityHash($plan);

            if ($expectedIntegrityHash !== null && ! hash_equals($expectedIntegrityHash, $currentIntegrityHash)) {
                throw ValidationException::withMessages([
                    'import' => 'Data berubah sejak preview. Silakan unggah dan preview ulang file.',
                ]);
            }

            $existingIds = collect($plan)->pluck('employee_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
            $existingEmployees = $existingIds === []
                ? collect()
                : Employee::query()->whereKey($existingIds)->lockForUpdate()->get()->keyBy('id');
            $units = SchoolUnit::query()->whereIn('id', collect($plan)
                ->flatMap(fn (array $row): array => array_values(array_filter([
                    $row['primary_unit_id'],
                    ...$row['additional_unit_ids'],
                ])))
                ->unique()
                ->all())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $groups = AttendanceGroup::query()->whereIn('id', collect($plan)
                ->pluck('attendance_group_id')
                ->filter()
                ->unique()
                ->all())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $result = [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'employees' => 0,
                'accounts' => 0,
                'unit_assignments' => 0,
                'group_assignments' => 0,
                'bank_accounts' => 0,
            ];

            foreach ($plan as $row) {
                if ($row['status'] === 'unchanged') {
                    $result['unchanged']++;

                    continue;
                }

                if ($row['status'] === 'new') {
                    $employee = Employee::query()->create($row['employee_attributes']);
                    $result['created']++;
                    $result['employees']++;
                    $this->createAssignments($employee, $row, $units, $groups, $lockedActor, $result);
                    $this->accountService->createAutomaticAccount($employee->id);
                    $result['accounts']++;
                } else {
                    /** @var Employee $employee */
                    $employee = $existingEmployees->get($row['employee_id']);
                    $attributes = $row['employee_attributes'];

                    if ($attributes !== []) {
                        $employee->update($attributes);
                    }

                    if ($employee->user_id !== null
                        && (array_key_exists('name', $attributes) || array_key_exists('position', $attributes))) {
                        $this->accountService->syncIdentity($employee->id);
                    }

                    $result['updated']++;
                }

                if ($row['bank_payload'] !== null) {
                    $this->bankAccountService->save($employee, $row['bank_payload']);
                    $result['bank_accounts']++;
                }
            }

            return $result;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, SchoolUnit>  $units
     * @param  Collection<int, AttendanceGroup>  $groups
     * @param  array<string, int>  $result
     */
    private function createAssignments(
        Employee $employee,
        array $row,
        $units,
        $groups,
        User $actor,
        array &$result,
    ): void {
        $effectiveFrom = CarbonImmutable::parse($row['effective_from']);
        $effectiveUntil = filled($employee->ended_at)
            ? $employee->ended_at->toImmutable()->addDay()->startOfDay()
            : null;

        foreach ([$row['primary_unit_id'], ...$row['additional_unit_ids']] as $unitId) {
            /** @var SchoolUnit|null $unit */
            $unit = $units->get($unitId);
            if ($unit === null || ! $unit->is_active) {
                throw ValidationException::withMessages([
                    'import' => 'Import dibatalkan karena unit penempatan tidak lagi aktif.',
                ]);
            }

            $this->unitAssignmentService->assign(
                $employee->id,
                $unit->id,
                $effectiveFrom,
                $effectiveUntil,
                $unit->id === $row['primary_unit_id'],
            );
            $result['unit_assignments']++;
        }

        if ($row['attendance_group_id'] === null) {
            return;
        }

        /** @var AttendanceGroup|null $group */
        $group = $groups->get($row['attendance_group_id']);
        if ($group === null || ! $group->is_active) {
            throw ValidationException::withMessages([
                'import' => 'Import dibatalkan karena kelompok absensi tidak lagi aktif.',
            ]);
        }

        $this->attendanceGroupService->assign(
            $employee->id,
            $group->id,
            $effectiveFrom,
            $actor->id,
            'Import Excel Pegawai',
        );
        $result['group_assignments']++;
    }

    /** @param list<array<string, mixed>> $plan */
    private function ensureReady(array $plan): void
    {
        if ($plan === [] || collect($plan)->contains(fn (array $row): bool => $row['status'] === 'error')) {
            throw ValidationException::withMessages([
                'import' => 'Import dibatalkan karena hasil validasi terbaru memiliki baris bermasalah.',
            ]);
        }
    }
}
