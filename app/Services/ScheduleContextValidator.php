<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ScheduleContextValidator
{
    public function assertEmployeeCanReceiveSchedule(
        Employee $employee,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        if (! $employee->is_active) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pegawai nonaktif tidak dapat menerima jadwal baru.',
            ]);
        }

        if ($effectiveUntil !== null && ! $effectiveFrom->lt($effectiveUntil)) {
            throw ValidationException::withMessages([
                'effective_until' => 'Tanggal akhir jadwal harus setelah tanggal mulai.',
            ]);
        }

        $employmentUntil = $employee->ended_at?->toImmutable()->addDay()->startOfDay();

        if ($effectiveFrom->lt($employee->joined_at)) {
            throw ValidationException::withMessages([
                'effective_from' => 'Jadwal tidak boleh dimulai sebelum masa kerja pegawai.',
            ]);
        }

        if ($employmentUntil !== null
            && (! $effectiveFrom->lt($employmentUntil)
                || $effectiveUntil === null
                || $effectiveUntil->gt($employmentUntil))) {
            throw ValidationException::withMessages([
                'effective_until' => 'Periode jadwal tidak boleh melewati masa kerja pegawai.',
            ]);
        }
    }

    public function assertEmployeeCanReceiveException(Employee $employee, CarbonImmutable $workDate): void
    {
        if (! $employee->is_active) {
            throw ValidationException::withMessages([
                'employee_id' => 'Pegawai nonaktif tidak dapat menerima exception baru.',
            ]);
        }

        if ($workDate->lt($employee->joined_at)
            || ($employee->ended_at !== null && $workDate->gt($employee->ended_at))) {
            throw ValidationException::withMessages([
                'work_date' => 'Tanggal exception harus berada dalam masa kerja pegawai.',
            ]);
        }
    }

    /** @param list<int> $ids
     * @return Collection<int, WorkShift>
     */
    public function lockedShifts(array $ids): Collection
    {
        $uniqueIds = collect($ids)->filter()->unique()->sort()->values();

        /** @var Collection<int, WorkShift> $shifts */
        $shifts = WorkShift::query()
            ->whereKey($uniqueIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($shifts->count() !== $uniqueIds->count()) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Shift kerja tidak ditemukan.',
            ]);
        }

        return $shifts;
    }

    /** @param list<int> $ids
     * @return Collection<int, SchoolUnit>
     */
    public function lockedUnits(array $ids): Collection
    {
        $uniqueIds = collect($ids)->filter()->unique()->sort()->values();

        /** @var Collection<int, SchoolUnit> $units */
        $units = SchoolUnit::query()
            ->whereKey($uniqueIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($units->count() !== $uniqueIds->count()) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Unit sekolah tidak ditemukan.',
            ]);
        }

        if ($units->contains(fn (SchoolUnit $unit): bool => ! $unit->is_active)) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Unit nonaktif tidak dapat digunakan pada jadwal baru.',
            ]);
        }

        return $units;
    }

    /** @return Collection<int, EmployeeUnit> */
    public function lockedAssignments(int $employeeId): Collection
    {
        return EmployeeUnit::query()
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    public function assertUnitCoversPeriod(
        Collection $assignments,
        int $schoolUnitId,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        $coversPeriod = $assignments->contains(function (EmployeeUnit $assignment) use (
            $schoolUnitId,
            $effectiveFrom,
            $effectiveUntil,
        ): bool {
            if ($assignment->school_unit_id !== $schoolUnitId
                || $assignment->effective_from->gt($effectiveFrom)) {
                return false;
            }

            if ($effectiveUntil === null) {
                return $assignment->effective_until === null;
            }

            return $assignment->effective_until === null
                || $assignment->effective_until->gte($effectiveUntil);
        });

        if (! $coversPeriod) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Penempatan pegawai harus mencakup seluruh periode jadwal pada unit tersebut.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    public function assertUnitCoversDate(
        Collection $assignments,
        int $schoolUnitId,
        CarbonImmutable $workDate,
    ): void {
        $coversDate = $assignments->contains(fn (EmployeeUnit $assignment): bool => $assignment->school_unit_id === $schoolUnitId
            && $assignment->effective_from->lte($workDate)
            && ($assignment->effective_until === null || $workDate->lt($assignment->effective_until)));

        if (! $coversDate) {
            throw ValidationException::withMessages([
                'school_unit_id' => 'Pegawai tidak memiliki penempatan aktif pada unit dan tanggal tersebut.',
            ]);
        }
    }

    public function assertShiftCanBeAssigned(WorkShift $shift, ?int $schoolUnitId): void
    {
        if (! $shift->is_active) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Shift nonaktif tidak dapat digunakan pada jadwal baru.',
            ]);
        }

        if ($shift->school_unit_id !== null && $shift->school_unit_id !== $schoolUnitId) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Shift khusus unit hanya dapat digunakan pada unit yang sama.',
            ]);
        }
    }

    public function lateToleranceMinutes(WorkShift $shift): int
    {
        $value = filter_var($shift->getRawOriginal('late_tolerance_minutes'), FILTER_VALIDATE_INT);

        if ($value === false || $value < 0 || $value > 1440) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Toleransi keterlambatan master shift harus berupa bilangan bulat antara 0 sampai 1440 menit.',
            ]);
        }

        return $value;
    }
}
