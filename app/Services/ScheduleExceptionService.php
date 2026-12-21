<?php

namespace App\Services;

use App\Enums\ScheduleExceptionType;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleExceptionService
{
    public function __construct(
        private readonly ScheduleContextValidator $contextValidator,
        private readonly EmployeeScheduleResolver $resolver,
    ) {}

    public function create(
        int $employeeId,
        CarbonInterface|string $workDate,
        ScheduleExceptionType $type,
        string $reason,
        ?int $workShiftId = null,
        ?int $schoolUnitId = null,
        ?string $customStartTime = null,
        ?string $customEndTime = null,
        ?bool $customEndsNextDay = null,
        ?int $actorId = null,
    ): ScheduleException {
        return DB::transaction(function () use (
            $employeeId,
            $workDate,
            $type,
            $reason,
            $workShiftId,
            $schoolUnitId,
            $customStartTime,
            $customEndTime,
            $customEndsNextDay,
            $actorId,
        ): ScheduleException {
            $date = $this->date($workDate);
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $this->lockedSchedules($employee->id);
            $exceptions = $this->lockedExceptions($employee->id);

            return $this->createLocked(
                $employee,
                $exceptions,
                $date,
                $type,
                $reason,
                $workShiftId,
                $schoolUnitId,
                $customStartTime,
                $customEndTime,
                $customEndsNextDay,
                $actorId,
            );
        });
    }

    public function replace(
        int $employeeId,
        int $exceptionId,
        ScheduleExceptionType $type,
        string $reason,
        ?int $workShiftId = null,
        ?int $schoolUnitId = null,
        ?string $customStartTime = null,
        ?string $customEndTime = null,
        ?bool $customEndsNextDay = null,
        ?int $actorId = null,
    ): ScheduleException {
        return DB::transaction(function () use (
            $employeeId,
            $exceptionId,
            $type,
            $reason,
            $workShiftId,
            $schoolUnitId,
            $customStartTime,
            $customEndTime,
            $customEndsNextDay,
            $actorId,
        ): ScheduleException {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $this->lockedSchedules($employee->id);
            $exceptions = $this->lockedExceptions($employee->id);
            $current = $exceptions->firstWhere('id', $exceptionId);

            if ($current === null || $current->voided_at !== null) {
                throw ValidationException::withMessages([
                    'exception_id' => 'Exception aktif tidak ditemukan untuk pegawai ini.',
                ]);
            }

            if ($current->work_date->lt($this->today())) {
                throw ValidationException::withMessages([
                    'work_date' => 'Exception historis tidak dapat diganti.',
                ]);
            }

            $current->update([
                'voided_at' => now(),
                'voided_by' => $actorId,
                'void_reason' => $reason,
            ]);

            return $this->createLocked(
                $employee,
                $exceptions,
                $current->work_date->toImmutable()->startOfDay(),
                $type,
                $reason,
                $workShiftId,
                $schoolUnitId,
                $customStartTime,
                $customEndTime,
                $customEndsNextDay,
                $actorId,
                $current->id,
            );
        });
    }

    public function void(
        int $employeeId,
        int $exceptionId,
        string $reason,
        ?int $actorId = null,
    ): ScheduleException {
        return DB::transaction(function () use ($employeeId, $exceptionId, $reason, $actorId): ScheduleException {
            if (trim($reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'Alasan pembatalan Jadwal Khusus wajib diisi.',
                ]);
            }

            Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $this->lockedSchedules($employeeId);
            $exceptions = $this->lockedExceptions($employeeId);
            $exception = $exceptions->firstWhere('id', $exceptionId);

            if ($exception === null || $exception->voided_at !== null) {
                throw ValidationException::withMessages([
                    'exception_id' => 'Exception aktif tidak ditemukan untuk pegawai ini.',
                ]);
            }

            if ($exception->work_date->lt($this->today())) {
                throw ValidationException::withMessages([
                    'work_date' => 'Exception historis tidak dapat dibatalkan.',
                ]);
            }

            $exception->update([
                'voided_at' => now(),
                'voided_by' => $actorId,
                'void_reason' => trim($reason),
            ]);

            return $exception->refresh();
        });
    }

    /** @param Collection<int, ScheduleException> $exceptions */
    private function createLocked(
        Employee $employee,
        Collection $exceptions,
        CarbonImmutable $workDate,
        ScheduleExceptionType $type,
        string $reason,
        ?int $workShiftId,
        ?int $schoolUnitId,
        ?string $customStartTime,
        ?string $customEndTime,
        ?bool $customEndsNextDay,
        ?int $actorId,
        ?int $replacesExceptionId = null,
    ): ScheduleException {
        $this->contextValidator->assertEmployeeCanReceiveException($employee, $workDate);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan Jadwal Khusus wajib diisi.',
            ]);
        }

        if ($workDate->lt($this->today())) {
            throw ValidationException::withMessages([
                'work_date' => 'Exception baru tidak boleh dibuat untuk tanggal historis.',
            ]);
        }

        if ($exceptions->contains(fn (ScheduleException $exception): bool => $exception->voided_at === null
            && $exception->work_date->isSameDay($workDate))) {
            throw ValidationException::withMessages([
                'work_date' => 'Pegawai hanya boleh memiliki satu exception aktif pada tanggal yang sama.',
            ]);
        }

        $regular = $this->resolver->resolveBaseline($employee->id, $workDate);

        if ($type === ScheduleExceptionType::Additional && $regular['is_working_day']) {
            throw ValidationException::withMessages([
                'exception_type' => 'Jadwal tambahan hanya dapat dibuat pada hari reguler nonkerja.',
            ]);
        }

        if (in_array($type, [ScheduleExceptionType::DayOff, ScheduleExceptionType::Replace], true)
            && ! $regular['is_working_day']) {
            throw ValidationException::withMessages([
                'exception_type' => 'Day off dan replace hanya dapat dibuat pada hari reguler bekerja.',
            ]);
        }

        $shifts = $this->contextValidator->lockedShifts($workShiftId === null ? [] : [$workShiftId]);
        $this->contextValidator->lockedUnits($schoolUnitId === null ? [] : [$schoolUnitId]);
        $assignments = $this->contextValidator->lockedAssignments($employee->id);

        if ($schoolUnitId !== null) {
            $this->contextValidator->assertUnitCoversDate($assignments, $schoolUnitId, $workDate);
        }

        if ($workShiftId !== null) {
            /** @var WorkShift $shift */
            $shift = $shifts->get($workShiftId);
            $this->contextValidator->assertShiftCanBeAssigned($shift, $schoolUnitId);
        }

        $lateToleranceMinutes = $workShiftId === null
            ? null
            : $this->contextValidator->lateToleranceMinutes($shifts->get($workShiftId));

        $exception = ScheduleException::query()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $schoolUnitId,
            'work_date' => $workDate->toDateString(),
            'exception_type' => $type,
            'work_shift_id' => $workShiftId,
            'late_tolerance_minutes' => $lateToleranceMinutes,
            'custom_start_time' => $customStartTime,
            'custom_end_time' => $customEndTime,
            'custom_ends_next_day' => $customEndsNextDay,
            'reason' => trim($reason),
            'created_by' => $actorId,
            'replaces_exception_id' => $replacesExceptionId,
        ]);

        $this->assertNoCrossDayOverlap($employee->id, $workDate);

        return $exception;
    }

    private function assertNoCrossDayOverlap(int $employeeId, CarbonImmutable $workDate): void
    {
        $occurrences = collect([-1, 0, 1])
            ->map(fn (int $offset): array => $this->resolver->resolve($employeeId, $workDate->addDays($offset)))
            ->filter(fn (array $occurrence): bool => $occurrence['is_working_day'])
            ->sortBy('scheduled_start_at')
            ->values();

        for ($index = 1; $index < $occurrences->count(); $index++) {
            if ($this->resolver->occurrencesOverlap($occurrences[$index - 1], $occurrences[$index])) {
                throw ValidationException::withMessages([
                    'work_date' => 'Exception bertabrakan dengan occurrence hari sebelumnya atau berikutnya.',
                ]);
            }
        }
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        $value = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return CarbonImmutable::parse($value, config('app.timezone'))->startOfDay();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }

    /** @return Collection<int, EmployeeWorkSchedule> */
    private function lockedSchedules(int $employeeId): Collection
    {
        return EmployeeWorkSchedule::query()
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @return Collection<int, ScheduleException> */
    private function lockedExceptions(int $employeeId): Collection
    {
        return ScheduleException::query()
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
