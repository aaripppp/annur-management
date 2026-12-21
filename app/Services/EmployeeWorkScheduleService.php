<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeWorkScheduleService
{
    public function __construct(
        private readonly ScheduleContextValidator $contextValidator,
        private readonly EmployeeScheduleResolver $resolver,
    ) {}

    /**
     * Run the exact creation path inside a rollback-only transaction so callers
     * can preview eligibility without persisting schedule rows.
     *
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:?int, school_unit_id?:?int}>  $days
     */
    public function validateCreateWeeklyRevision(
        int $employeeId,
        array $days,
        CarbonInterface|string $effectiveFrom,
        CarbonInterface|string|null $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): void {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $this->createWeeklyRevision(
                $employeeId,
                $days,
                $effectiveFrom,
                $effectiveUntil,
                $reason,
                $actorId,
            );
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:?int, school_unit_id?:?int}>  $days
     * @return Collection<int, EmployeeWorkSchedule>
     */
    public function createWeeklyRevision(
        int $employeeId,
        array $days,
        CarbonInterface|string $effectiveFrom,
        CarbonInterface|string|null $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): Collection {
        return DB::transaction(function () use (
            $employeeId,
            $days,
            $effectiveFrom,
            $effectiveUntil,
            $reason,
            $actorId,
        ): Collection {
            $from = $this->date($effectiveFrom);
            $until = $effectiveUntil === null ? null : $this->date($effectiveUntil);
            $normalizedDays = $this->normalizeDays($days);
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $schedules = $this->lockedSchedules($employee->id);
            $exceptions = $this->lockedExceptions($employee->id);

            return $this->createLockedRevision(
                $employee,
                $normalizedDays,
                $from,
                $until,
                $reason,
                $actorId,
                $schedules,
                $exceptions,
            );
        });
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:?int, school_unit_id?:?int}>  $days
     * @return Collection<int, EmployeeWorkSchedule>
     */
    public function reviseWeeklySchedule(
        int $employeeId,
        array $days,
        CarbonInterface|string $effectiveFrom,
        CarbonInterface|string|null $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): Collection {
        return DB::transaction(function () use (
            $employeeId,
            $days,
            $effectiveFrom,
            $effectiveUntil,
            $reason,
            $actorId,
        ): Collection {
            $from = $this->date($effectiveFrom);
            $until = $effectiveUntil === null ? null : $this->date($effectiveUntil);
            $normalizedDays = $this->normalizeDays($days);
            $employee = Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $schedules = $this->lockedSchedules($employee->id);
            $exceptions = $this->lockedExceptions($employee->id);

            if ($from->lt($this->today())) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Revisi tidak boleh mengubah jadwal yang sudah menjadi histori masa lalu.',
                ]);
            }

            $currentRows = $schedules
                ->whereNull('cancelled_at')
                ->filter(fn (EmployeeWorkSchedule $schedule): bool => $this->containsDate($schedule, $from));

            if ($currentRows->count() !== 7 || $currentRows->pluck('revision_key')->unique()->count() !== 1) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Tidak ditemukan satu revisi mingguan lengkap pada tanggal mulai perubahan.',
                ]);
            }

            if ($currentRows->contains(fn (EmployeeWorkSchedule $schedule): bool => ! $schedule->effective_from->lt($from))) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Gunakan tanggal setelah awal revisi aktif agar histori tidak ditimpa.',
                ]);
            }

            foreach ($currentRows->sortBy('id') as $schedule) {
                $schedule->update([
                    'effective_until' => $from->toDateString(),
                    'ended_by' => $actorId,
                    'cancellation_reason' => $reason,
                ]);
            }

            return $this->createLockedRevision(
                $employee,
                $normalizedDays,
                $from,
                $until,
                $reason,
                $actorId,
                $schedules,
                $exceptions,
            );
        });
    }

    /** @return Collection<int, EmployeeWorkSchedule> */
    public function endRevision(
        int $employeeId,
        string $revisionKey,
        CarbonInterface|string $effectiveUntil,
        string $reason,
        ?int $actorId = null,
    ): Collection {
        return DB::transaction(function () use (
            $employeeId,
            $revisionKey,
            $effectiveUntil,
            $reason,
            $actorId,
        ): Collection {
            Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $schedules = $this->lockedSchedules($employeeId);
            $this->lockedExceptions($employeeId);
            $until = $this->date($effectiveUntil);
            $revision = $schedules->where('revision_key', $revisionKey);

            if ($revision->count() !== 7) {
                throw ValidationException::withMessages([
                    'revision_key' => 'Revisi mingguan tidak ditemukan atau tidak lengkap.',
                ]);
            }

            if ($until->lte($this->today())) {
                throw ValidationException::withMessages([
                    'effective_until' => 'Jadwal hanya dapat diakhiri untuk tanggal mendatang.',
                ]);
            }

            foreach ($revision->sortBy('id') as $schedule) {
                if (! $schedule->effective_from->lt($until)
                    || ($schedule->effective_until !== null && $until->gt($schedule->effective_until))) {
                    throw ValidationException::withMessages([
                        'effective_until' => 'Tanggal akhir baru harus berada di dalam periode revisi.',
                    ]);
                }

                $schedule->update([
                    'effective_until' => $until->toDateString(),
                    'ended_by' => $actorId,
                    'cancellation_reason' => $reason,
                ]);
            }

            return $revision->map->refresh()->values();
        });
    }

    /** @return Collection<int, EmployeeWorkSchedule> */
    public function cancelFutureRevision(
        int $employeeId,
        string $revisionKey,
        string $reason,
        ?int $actorId = null,
        CarbonInterface|string|null $asOf = null,
    ): Collection {
        return DB::transaction(function () use ($employeeId, $revisionKey, $reason, $actorId, $asOf): Collection {
            Employee::query()->lockForUpdate()->findOrFail($employeeId);
            $schedules = $this->lockedSchedules($employeeId);
            $this->lockedExceptions($employeeId);
            $revision = $schedules->where('revision_key', $revisionKey);
            $today = $asOf === null ? $this->today() : $this->date($asOf);

            if ($revision->count() !== 7) {
                throw ValidationException::withMessages([
                    'revision_key' => 'Revisi mingguan tidak ditemukan atau tidak lengkap.',
                ]);
            }

            if ($revision->contains(fn (EmployeeWorkSchedule $schedule): bool => ! $schedule->effective_from->gt($today))) {
                throw ValidationException::withMessages([
                    'revision_key' => 'Hanya revisi yang belum mulai berlaku yang dapat dibatalkan.',
                ]);
            }

            $cancelledAt = now();

            foreach ($revision->sortBy('id') as $schedule) {
                $schedule->update([
                    'cancelled_at' => $cancelledAt,
                    'cancelled_by' => $actorId,
                    'cancellation_reason' => $reason,
                ]);
            }

            return $revision->map->refresh()->values();
        });
    }

    /**
     * @param  array<int, array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>  $days
     * @param  Collection<int, EmployeeWorkSchedule>  $schedules
     * @param  Collection<int, ScheduleException>  $exceptions
     * @return Collection<int, EmployeeWorkSchedule>
     */
    private function createLockedRevision(
        Employee $employee,
        array $days,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
        string $reason,
        ?int $actorId,
        Collection $schedules,
        Collection $exceptions,
    ): Collection {
        $this->contextValidator->assertEmployeeCanReceiveSchedule($employee, $from, $until);
        $this->assertNoPeriodOverlap($schedules, $days, $from, $until);

        $shiftIds = collect($days)->pluck('work_shift_id')->filter()->values()->all();
        $unitIds = collect($days)->pluck('school_unit_id')->filter()->values()->all();
        $shifts = $this->contextValidator->lockedShifts($shiftIds);
        $this->contextValidator->lockedUnits($unitIds);
        $assignments = $this->contextValidator->lockedAssignments($employee->id);

        foreach ($days as $day) {
            if ($day['school_unit_id'] !== null) {
                $this->contextValidator->assertUnitCoversPeriod(
                    $assignments,
                    $day['school_unit_id'],
                    $from,
                    $until,
                );
            }

            if ($day['is_working_day']) {
                /** @var WorkShift $shift */
                $shift = $shifts->get($day['work_shift_id']);
                $this->contextValidator->assertShiftCanBeAssigned($shift, $day['school_unit_id']);
            }
        }

        $this->assertNoCrossDayOverlap($days, $shifts);
        $revisionKey = (string) Str::uuid();
        $created = collect();

        foreach ($days as $day) {
            $created->push(EmployeeWorkSchedule::query()->create([
                'employee_id' => $employee->id,
                'school_unit_id' => $day['school_unit_id'],
                'weekday' => $day['weekday'],
                'is_working_day' => $day['is_working_day'],
                'work_shift_id' => $day['work_shift_id'],
                'late_tolerance_minutes' => $day['is_working_day']
                    ? $this->contextValidator->lateToleranceMinutes($shifts->get($day['work_shift_id']))
                    : null,
                'effective_from' => $from->toDateString(),
                'effective_until' => $until?->toDateString(),
                'revision_key' => $revisionKey,
                'change_reason' => trim($reason),
                'created_by' => $actorId,
            ]));
        }

        $this->assertNoExceptionCrossDayOverlap($employee->id, $exceptions, $from, $until);

        return $created;
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:?int, school_unit_id?:?int}>  $days
     * @return array<int, array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>
     */
    private function normalizeDays(array $days): array
    {
        if (count($days) !== 7) {
            throw ValidationException::withMessages([
                'days' => 'Satu revisi mingguan wajib berisi tepat tujuh hari.',
            ]);
        }

        $normalized = [];

        foreach ($days as $day) {
            $weekday = (int) ($day['weekday'] ?? 0);
            $isWorkingDay = (bool) ($day['is_working_day'] ?? false);
            $shiftId = isset($day['work_shift_id']) ? (int) $day['work_shift_id'] : null;
            $unitId = isset($day['school_unit_id']) ? (int) $day['school_unit_id'] : null;

            if ($weekday < 1 || $weekday > 7 || isset($normalized[$weekday])) {
                throw ValidationException::withMessages([
                    'days' => 'Hari jadwal harus unik dan menggunakan ISO weekday 1 sampai 7.',
                ]);
            }

            if ($isWorkingDay !== ($shiftId !== null)) {
                throw ValidationException::withMessages([
                    'days' => 'Hari kerja wajib memiliki shift dan hari nonkerja tidak boleh memiliki shift.',
                ]);
            }

            $normalized[$weekday] = [
                'weekday' => $weekday,
                'is_working_day' => $isWorkingDay,
                'work_shift_id' => $shiftId,
                'school_unit_id' => $unitId,
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    /** @param Collection<int, EmployeeWorkSchedule> $schedules
     * @param  array<int, array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>  $days
     */
    private function assertNoPeriodOverlap(
        Collection $schedules,
        array $days,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
    ): void {
        foreach ($days as $day) {
            $overlap = $schedules
                ->where('weekday', $day['weekday'])
                ->whereNull('cancelled_at')
                ->contains(fn (EmployeeWorkSchedule $schedule): bool => $this->periodsOverlap(
                    $from,
                    $until,
                    $schedule->effective_from->toImmutable()->startOfDay(),
                    $schedule->effective_until?->toImmutable()->startOfDay(),
                ));

            if ($overlap) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Periode jadwal pada weekday yang sama tidak boleh tumpang tindih.',
                ]);
            }
        }
    }

    /** @param array<int, array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}> $days
     * @param  Collection<int, WorkShift>  $shifts
     */
    private function assertNoCrossDayOverlap(array $days, Collection $shifts): void
    {
        $monday = CarbonImmutable::parse('2026-11-16', config('app.timezone'));
        $occurrences = collect();

        foreach (range(-7, 13) as $offset) {
            $date = $monday->addDays($offset);
            $day = $days[$date->dayOfWeekIso];

            if (! $day['is_working_day']) {
                continue;
            }

            /** @var WorkShift $shift */
            $shift = $shifts->get($day['work_shift_id']);
            $start = CarbonImmutable::parse($date->toDateString().' '.$shift->start_time, config('app.timezone'));
            $endDate = $shift->ends_next_day ? $date->addDay() : $date;
            $end = CarbonImmutable::parse($endDate->toDateString().' '.$shift->end_time, config('app.timezone'));
            $occurrences->push(['start' => $start, 'end' => $end]);
        }

        $sorted = $occurrences->sortBy('start')->values();

        for ($index = 1; $index < $sorted->count(); $index++) {
            if ($sorted[$index]['start']->lt($sorted[$index - 1]['end'])) {
                throw ValidationException::withMessages([
                    'days' => 'Shift mingguan bertabrakan dengan shift hari sebelumnya atau berikutnya.',
                ]);
            }
        }
    }

    /** @param Collection<int, ScheduleException> $exceptions */
    private function assertNoExceptionCrossDayOverlap(
        int $employeeId,
        Collection $exceptions,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
    ): void {
        $dates = $exceptions
            ->whereNull('voided_at')
            ->filter(fn (ScheduleException $exception): bool => $exception->work_date->gte($from)
                && ($until === null || $exception->work_date->lt($until)))
            ->flatMap(fn (ScheduleException $exception): array => [
                $exception->work_date->subDay()->toDateString(),
                $exception->work_date->toDateString(),
                $exception->work_date->addDay()->toDateString(),
            ])
            ->unique()
            ->sort()
            ->values();

        $occurrences = $dates
            ->map(fn (string $date): array => $this->resolver->resolve($employeeId, $date))
            ->filter(fn (array $occurrence): bool => $occurrence['is_working_day'])
            ->sortBy('scheduled_start_at')
            ->values();

        for ($index = 1; $index < $occurrences->count(); $index++) {
            if ($this->resolver->occurrencesOverlap($occurrences[$index - 1], $occurrences[$index])) {
                throw ValidationException::withMessages([
                    'days' => 'Jadwal mingguan bertabrakan dengan exception lintas tanggal yang sudah ada.',
                ]);
            }
        }
    }

    private function periodsOverlap(
        CarbonImmutable $firstFrom,
        ?CarbonImmutable $firstUntil,
        CarbonImmutable $secondFrom,
        ?CarbonImmutable $secondUntil,
    ): bool {
        return ($firstUntil === null || $secondFrom->lt($firstUntil))
            && ($secondUntil === null || $firstFrom->lt($secondUntil));
    }

    private function containsDate(EmployeeWorkSchedule $schedule, CarbonImmutable $date): bool
    {
        return $schedule->effective_from->lte($date)
            && ($schedule->effective_until === null || $date->lt($schedule->effective_until));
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
