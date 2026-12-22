<?php

namespace App\Services;

use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeUnitAssignmentService
{
    public function assign(
        int $employeeId,
        int $schoolUnitId,
        CarbonInterface|string $effectiveFrom,
        CarbonInterface|string|null $effectiveUntil = null,
        bool $isPrimary = false,
    ): EmployeeUnit {
        return DB::transaction(function () use (
            $employeeId,
            $schoolUnitId,
            $effectiveFrom,
            $effectiveUntil,
            $isPrimary,
        ): EmployeeUnit {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $schoolUnit = SchoolUnit::query()->lockForUpdate()->findOrFail($schoolUnitId);
            $from = $this->date($effectiveFrom);
            $until = $effectiveUntil === null ? null : $this->date($effectiveUntil);

            if (! $schoolUnit->is_active) {
                throw ValidationException::withMessages([
                    'school_unit_id' => 'Unit nonaktif tidak dapat menerima penempatan baru.',
                ]);
            }

            $this->validatePeriod($employee, $from, $until);

            /** @var Collection<int, EmployeeUnit> $assignments */
            $assignments = EmployeeUnit::query()
                ->where('employee_id', $employee->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->validateUnitOverlap($assignments, $schoolUnit->id, $from, $until);

            if ($isPrimary) {
                $this->validatePrimaryOverlap($assignments, $from, $until);
            }

            return EmployeeUnit::query()->create([
                'employee_id' => $employee->id,
                'school_unit_id' => $schoolUnit->id,
                'effective_from' => $from->toDateString(),
                'effective_until' => $until?->toDateString(),
                'is_primary' => $isPrimary,
            ]);
        });
    }

    public function endAssignment(
        int $employeeId,
        int $assignmentId,
        CarbonInterface|string $effectiveUntil,
    ): EmployeeUnit {
        return DB::transaction(function () use ($employeeId, $assignmentId, $effectiveUntil): EmployeeUnit {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $assignments = $this->lockedAssignments($employee->id);
            $assignment = $assignments->firstWhere('id', $assignmentId);

            if ($assignment === null) {
                throw ValidationException::withMessages([
                    'assignment_id' => 'Penempatan tidak ditemukan untuk pegawai ini.',
                ]);
            }

            if ($assignment->effective_until !== null) {
                throw ValidationException::withMessages([
                    'effective_until' => 'Penempatan ini sudah memiliki tanggal akhir.',
                ]);
            }

            $until = $this->date($effectiveUntil);
            $this->validatePeriod(
                $employee,
                $assignment->effective_from->toImmutable()->startOfDay(),
                $until,
            );

            $assignment->update(['effective_until' => $until->toDateString()]);

            return $assignment->refresh();
        });
    }

    public function changePrimary(
        int $employeeId,
        int $targetAssignmentId,
        CarbonInterface|string $effectiveFrom,
    ): EmployeeUnit {
        return DB::transaction(function () use ($employeeId, $targetAssignmentId, $effectiveFrom): EmployeeUnit {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $assignments = $this->lockedAssignments($employee->id);
            $target = $assignments->firstWhere('id', $targetAssignmentId);

            if ($target === null) {
                throw ValidationException::withMessages([
                    'assignment_id' => 'Penempatan tidak ditemukan untuk pegawai ini.',
                ]);
            }

            $from = $this->date($effectiveFrom);

            if (! $this->containsDate($target, $from)) {
                throw ValidationException::withMessages([
                    'primary_effective_from' => 'Tanggal perubahan unit utama harus berada dalam periode penempatan tujuan.',
                ]);
            }

            if ($target->is_primary) {
                return $target;
            }

            $currentPrimary = $assignments
                ->where('is_primary', true)
                ->first(fn (EmployeeUnit $assignment): bool => $this->containsDate($assignment, $from));

            if ($currentPrimary !== null) {
                $this->splitAssignmentAt($currentPrimary, $from, false);
            }

            return $this->splitAssignmentAt($target, $from, true);
        });
    }

    /**
     * Resolve the current primary unit assignment for each employee on the
     * given reference date (inclusive), in a single batch query.
     *
     * When multiple primary assignments match the same employee (defensive
     * against overlapping data), the latest assignment (highest id) wins
     * deterministically. Employees without an applicable primary assignment
     * on that date are omitted from the result.
     *
     * @param  list<int>  $employeeIds
     * @return Collection<int, EmployeeUnit>
     */
    public function currentPrimaryUnits(array $employeeIds, CarbonInterface|string $referenceDate): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        $date = $this->date($referenceDate);

        return EmployeeUnit::query()
            ->with('schoolUnit:id,code,name')
            ->whereIn('employee_id', $employeeIds)
            ->where('is_primary', true)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $date->toDateString());
            })
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $assignments): EmployeeUnit => $assignments->sortByDesc('id')->first());
    }

    public function cancelMistakenSameDayAssignment(
        int $employeeId,
        int $assignmentId,
        CarbonInterface|string $referenceDate,
    ): void {
        $this->removeAssignmentFromDate($employeeId, $assignmentId, $referenceDate);
    }

    public function removeAssignmentFromDate(
        int $employeeId,
        int $assignmentId,
        CarbonInterface|string $referenceDate,
    ): void {
        DB::transaction(function () use ($employeeId, $assignmentId, $referenceDate): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $assignments = $this->lockedAssignments($employee->id);
            $assignment = $assignments->firstWhere('id', $assignmentId);

            if ($assignment === null) {
                throw ValidationException::withMessages([
                    'assignment_id' => 'Penempatan tidak ditemukan untuk pegawai ini.',
                ]);
            }

            $reference = $this->date($referenceDate);
            $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

            if (! $reference->equalTo($today)) {
                throw ValidationException::withMessages([
                    'placementUnitIds' => 'Perubahan penempatan ini hanya dapat dilakukan dengan tanggal efektif hari ini.',
                ]);
            }

            if (! $this->containsDate($assignment, $reference)) {
                throw ValidationException::withMessages([
                    'placementUnitIds' => 'Penempatan tidak aktif pada tanggal efektif yang dipilih.',
                ]);
            }

            $effectiveFrom = $assignment->effective_from->toImmutable()->startOfDay();
            $effectiveUntil = $assignment->effective_until?->toImmutable()->startOfDay();

            if ($effectiveFrom->equalTo($reference)) {
                $this->assertNoAssignmentDependenciesInRange($employee->id, $reference, $effectiveUntil);
                $assignment->delete();

                return;
            }

            $this->assertNoAssignmentDependenciesInRange($employee->id, $reference, $effectiveUntil);

            $this->validatePeriod($employee, $effectiveFrom, $reference);
            $assignment->update(['effective_until' => $reference->toDateString()]);
        });
    }

    private function validatePeriod(
        Employee $employee,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        if ($effectiveUntil !== null && ! $effectiveFrom->lt($effectiveUntil)) {
            throw ValidationException::withMessages([
                'effective_until' => 'Tanggal akhir penempatan harus setelah tanggal mulai.',
            ]);
        }

        $joinedAt = $employee->joined_at->toImmutable()->startOfDay();
        $employmentUntil = $employee->ended_at?->toImmutable()->addDay()->startOfDay();

        if ($effectiveFrom->lt($joinedAt)) {
            throw ValidationException::withMessages([
                'effective_from' => 'Tanggal mulai penempatan tidak boleh mendahului tanggal bergabung pegawai.',
            ]);
        }

        if ($employmentUntil !== null && ! $effectiveFrom->lt($employmentUntil)) {
            throw ValidationException::withMessages([
                'effective_from' => 'Tanggal mulai penempatan harus berada dalam masa kerja pegawai.',
            ]);
        }

        if ($employmentUntil !== null && ($effectiveUntil === null || $effectiveUntil->gt($employmentUntil))) {
            throw ValidationException::withMessages([
                'effective_until' => 'Tanggal akhir penempatan tidak boleh melewati masa kerja pegawai.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    private function validateUnitOverlap(
        Collection $assignments,
        int $schoolUnitId,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        $overlaps = $assignments
            ->where('school_unit_id', $schoolUnitId)
            ->contains(fn (EmployeeUnit $assignment): bool => $this->overlaps(
                $effectiveFrom,
                $effectiveUntil,
                $assignment->effective_from->toImmutable()->startOfDay(),
                $assignment->effective_until?->toImmutable()->startOfDay(),
            ));

        if ($overlaps) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Periode penempatan pada unit yang sama tidak boleh tumpang tindih.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    private function validatePrimaryOverlap(
        Collection $assignments,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        $overlaps = $assignments
            ->where('is_primary', true)
            ->contains(fn (EmployeeUnit $assignment): bool => $this->overlaps(
                $effectiveFrom,
                $effectiveUntil,
                $assignment->effective_from->toImmutable()->startOfDay(),
                $assignment->effective_until?->toImmutable()->startOfDay(),
            ));

        if ($overlaps) {
            throw ValidationException::withMessages([
                'is_primary' => 'Pegawai hanya boleh memiliki satu unit utama pada tanggal yang sama.',
            ]);
        }
    }

    private function assertNoAssignmentDependenciesInRange(
        int $employeeId,
        CarbonImmutable $from,
        ?CarbonImmutable $untilExclusive,
    ): void {
        $fromDate = $from->toDateString();
        $untilDate = $untilExclusive?->toDateString();

        $attendanceQuery = DB::table('employee_attendances')
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', '>=', $fromDate);
        $sessionCorrectionQuery = DB::table('employee_attendance_session_corrections')
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', '>=', $fromDate);
        $dailyDecisionQuery = DB::table('employee_attendance_daily_decisions')
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', '>=', $fromDate);

        if ($untilDate !== null) {
            $attendanceQuery->whereDate('work_date', '<', $untilDate);
            $sessionCorrectionQuery->whereDate('work_date', '<', $untilDate);
            $dailyDecisionQuery->whereDate('work_date', '<', $untilDate);
        }

        if ($attendanceQuery->exists()) {
            throw ValidationException::withMessages([
                'placementUnitIds' => 'Penempatan tidak dapat diubah karena sudah ada data absensi aktual pada rentang tanggal yang terdampak.',
            ]);
        }

        if ($sessionCorrectionQuery->exists()) {
            throw ValidationException::withMessages([
                'placementUnitIds' => 'Penempatan tidak dapat diubah karena sudah ada koreksi absensi pada rentang tanggal yang terdampak.',
            ]);
        }

        if ($dailyDecisionQuery->exists()) {
            throw ValidationException::withMessages([
                'placementUnitIds' => 'Penempatan tidak dapat diubah karena sudah ada keputusan absensi harian pada rentang tanggal yang terdampak.',
            ]);
        }

        $payrollQuery = DB::table('payrolls')
            ->where('employee_id', $employeeId)
            ->where('status', '!=', PayrollStatus::Draft->value)
            ->whereDate('period_end_date', '>=', $fromDate);

        if ($untilDate !== null) {
            $payrollQuery->whereDate('period_start_date', '<', $untilDate);
        }

        if ($payrollQuery->exists()) {
            throw ValidationException::withMessages([
                'placementUnitIds' => 'Penempatan tidak dapat diubah karena sudah ada payroll final pada periode yang terdampak.',
            ]);
        }
    }

    private function overlaps(
        CarbonImmutable $firstFrom,
        ?CarbonImmutable $firstUntil,
        CarbonImmutable $secondFrom,
        ?CarbonImmutable $secondUntil,
    ): bool {
        return ($firstUntil === null || $secondFrom->lt($firstUntil))
            && ($secondUntil === null || $firstFrom->lt($secondUntil));
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        $value = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return CarbonImmutable::parse($value)->startOfDay();
    }

    /** @return Collection<int, EmployeeUnit> */
    private function lockedAssignments(int $employeeId): Collection
    {
        return EmployeeUnit::query()
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function containsDate(EmployeeUnit $assignment, CarbonImmutable $date): bool
    {
        return ! $date->lt($assignment->effective_from)
            && ($assignment->effective_until === null || $date->lt($assignment->effective_until));
    }

    private function splitAssignmentAt(
        EmployeeUnit $assignment,
        CarbonImmutable $effectiveFrom,
        bool $isPrimaryAfterSplit,
    ): EmployeeUnit {
        if ($assignment->effective_from->equalTo($effectiveFrom)) {
            $assignment->update(['is_primary' => $isPrimaryAfterSplit]);

            return $assignment->refresh();
        }

        $originalUntil = $assignment->effective_until?->toDateString();
        $assignment->update(['effective_until' => $effectiveFrom->toDateString()]);

        return EmployeeUnit::query()->create([
            'employee_id' => $assignment->employee_id,
            'school_unit_id' => $assignment->school_unit_id,
            'effective_from' => $effectiveFrom->toDateString(),
            'effective_until' => $originalUntil,
            'is_primary' => $isPrimaryAfterSplit,
        ]);
    }
}
