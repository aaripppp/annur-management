<?php

namespace App\Services;

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class EmployeeScheduleResolver
{
    private const TIMEZONE = 'Asia/Jakarta';

    /**
     * @return array{
     *   employee_id:int,
     *   work_date:string,
     *   scheduled_start_at:?CarbonImmutable,
     *   scheduled_end_at:?CarbonImmutable,
     *   work_shift_id:?int,
     *   late_tolerance_minutes:?int,
     *   school_unit_id:?int,
     *   source_type:string,
     *   source_id:?int,
     *   is_working_day:bool,
     *   attendance_group_id:?int,
     *   group_revision_key:?string
     * }
     */
    public function resolve(Employee|int $employee, CarbonInterface|string $workDate): array
    {
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;

        return $this->resolveMany([$employeeId], $workDate)->get($employeeId)
            ?? throw (new ModelNotFoundException)->setModel(Employee::class, [$employeeId]);
    }

    /**
     * Resolve the effective schedule below the individual exception layer.
     *
     * @return array<string, mixed>
     */
    public function resolveBaseline(Employee|int $employee, CarbonInterface|string $workDate): array
    {
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;

        return $this->resolveManySources([$employeeId], $workDate, false)->get($employeeId)
            ?? throw (new ModelNotFoundException)->setModel(Employee::class, [$employeeId]);
    }

    /**
     * Resolve many employees with a bounded, fixed number of eager-loaded queries.
     *
     * @param  iterable<int>  $employeeIds
     * @return Collection<int, array{
     *   employee_id:int,
     *   work_date:string,
     *   scheduled_start_at:?CarbonImmutable,
     *   scheduled_end_at:?CarbonImmutable,
     *   work_shift_id:?int,
     *   late_tolerance_minutes:?int,
     *   school_unit_id:?int,
     *   source_type:string,
     *   source_id:?int,
     *   is_working_day:bool,
     *   attendance_group_id:?int,
     *   group_revision_key:?string
     * }>
     */
    public function resolveMany(iterable $employeeIds, CarbonInterface|string $workDate): Collection
    {
        return $this->resolveManySources($employeeIds, $workDate, true);
    }

    /**
     * @param  iterable<int>  $employeeIds
     * @return Collection<int, array<string, mixed>>
     */
    private function resolveManySources(iterable $employeeIds, CarbonInterface|string $workDate, bool $includeExceptions): Collection
    {
        $date = $this->date($workDate);
        $ids = collect($employeeIds)->map(fn (int $id): int => $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $employees = Employee::query()
            ->whereKey($ids)
            ->get(['id'])
            ->keyBy('id');

        if ($employees->count() !== $ids->count()) {
            $missingId = $ids->first(fn (int $id): bool => ! $employees->has($id));

            throw (new ModelNotFoundException)->setModel(Employee::class, [$missingId]);
        }

        $employeeUnits = EmployeeUnit::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $date->toDateString());
            })
            ->get()
            ->groupBy('employee_id');

        $queryUnitIds = $employeeUnits
            ->flatten(1)
            ->pluck('school_unit_id')
            ->filter(fn (mixed $unitId): bool => $unitId !== null)
            ->unique()
            ->values();

        $exceptions = $includeExceptions
            ? ScheduleException::query()
                ->with('workShift:id,start_time,end_time,ends_next_day')
                ->whereIn('employee_id', $ids)
                ->active()
                ->forWorkDate($date)
                ->get()
                ->groupBy('employee_id')
            : collect();

        $schedules = EmployeeWorkSchedule::query()
            ->with('workShift:id,start_time,end_time,ends_next_day')
            ->whereIn('employee_id', $ids)
            ->forWeekday($date->dayOfWeekIso)
            ->effectiveOn($date)
            ->get()
            ->groupBy('employee_id');

        $groupAssignments = EmployeeAttendanceGroupAssignment::query()
            ->with('attendanceGroup:id,schedule_mode,is_attendance_required,is_active')
            ->whereIn('employee_id', $ids)
            ->activeOn($date)
            ->get()
            ->groupBy('employee_id');

        $eligibleGroupIds = $groupAssignments
            ->flatten(1)
            ->filter(fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->canUseGroupFallback($assignment))
            ->pluck('attendance_group_id')
            ->unique()
            ->values();

        $groupSchedules = $eligibleGroupIds->isEmpty()
            ? collect()
            : AttendanceGroupWorkSchedule::query()
                ->with('workShift:id,start_time,end_time,ends_next_day')
                ->whereIn('attendance_group_id', $eligibleGroupIds)
                ->where('weekday', $date->dayOfWeekIso)
                ->where(function ($query) use ($queryUnitIds): void {
                    $query->whereNull('school_unit_id');

                    if ($queryUnitIds->isNotEmpty()) {
                        $query->orWhereIn('school_unit_id', $queryUnitIds);
                    }
                })
                ->effectiveOn($date)
                ->get()
                ->groupBy('attendance_group_id');

        $groupDateRules = $eligibleGroupIds->isEmpty()
            ? collect()
            : AttendanceGroupDateRule::query()
                ->with('workShift:id,start_time,end_time,ends_next_day')
                ->whereIn('attendance_group_id', $eligibleGroupIds)
                ->where(function ($query) use ($queryUnitIds): void {
                    $query->whereNull('school_unit_id');

                    if ($queryUnitIds->isNotEmpty()) {
                        $query->orWhereIn('school_unit_id', $queryUnitIds);
                    }
                })
                ->active()
                ->forWorkDate($date)
                ->get()
                ->groupBy('attendance_group_id');

        return $ids->mapWithKeys(function (int $employeeId) use ($date, $exceptions, $schedules, $employeeUnits, $groupAssignments, $groupSchedules, $groupDateRules): array {
            /** @var Collection<int, EmployeeWorkSchedule> $employeeSchedules */
            $employeeSchedules = $schedules->get($employeeId, collect());

            return [$employeeId => $this->resolveFromLoadedSources(
                $employeeId,
                $date,
                $exceptions->get($employeeId, collect()),
                $employeeSchedules,
                $groupAssignments->get($employeeId, collect()),
                $groupDateRules,
                $groupSchedules,
                $employeeUnits->get($employeeId, collect()),
            )];
        });
    }

    /**
     * Resolve one employee for an inclusive date range with a fixed number of
     * eager-loaded queries. Results are keyed by ISO work date.
     *
     * @return Collection<string, array{
     *   employee_id:int,
     *   work_date:string,
     *   scheduled_start_at:?CarbonImmutable,
     *   scheduled_end_at:?CarbonImmutable,
     *   work_shift_id:?int,
     *   late_tolerance_minutes:?int,
     *   school_unit_id:?int,
     *   source_type:string,
     *   source_id:?int,
     *   is_working_day:bool,
     *   attendance_group_id:?int,
     *   group_revision_key:?string
     * }>
     */
    public function resolveRange(
        Employee|int $employee,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): Collection {
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;

        return $this->resolveRangeForEmployees([$employeeId], $startDate, $endDate)->get($employeeId)
            ?? throw (new ModelNotFoundException)->setModel(Employee::class, [$employeeId]);
    }

    /**
     * Resolve many employees for an inclusive date range with a bounded number
     * of eager-loaded queries. Results are keyed by employee ID and work date.
     *
     * @param  iterable<int>  $employeeIds
     * @param  Collection<int,Employee>|null  $loadedEmployees
     * @param  Collection<int,Collection<int,EmployeeAttendanceGroupAssignment>>|null  $loadedGroupAssignments
     * @param  Collection<int,Collection<int,EmployeeUnit>>|null  $loadedEmployeeUnits
     * @return Collection<int, Collection<string, array{
     *   employee_id:int,
     *   work_date:string,
     *   scheduled_start_at:?CarbonImmutable,
     *   scheduled_end_at:?CarbonImmutable,
     *   work_shift_id:?int,
     *   late_tolerance_minutes:?int,
     *   school_unit_id:?int,
     *   source_type:string,
     *   source_id:?int,
     *   is_working_day:bool,
     *   attendance_group_id:?int,
     *   group_revision_key:?string
     * }>>
     */
    public function resolveRangeForEmployees(
        iterable $employeeIds,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
        ?Collection $loadedEmployees = null,
        ?Collection $loadedGroupAssignments = null,
        ?Collection $loadedEmployeeUnits = null,
    ): Collection {
        $start = $this->date($startDate);
        $end = $this->date($endDate);

        if ($end->lt($start)) {
            throw new InvalidArgumentException('Tanggal akhir rentang jadwal tidak boleh lebih awal dari tanggal mulai.');
        }

        $ids = collect($employeeIds)->map(fn (int $id): int => $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $employees = $loadedEmployees ?? Employee::query()
            ->whereKey($ids)
            ->get(['id'])
            ->keyBy('id');

        if ($employees->count() !== $ids->count()) {
            $missingId = $ids->first(fn (int $id): bool => ! $employees->has($id));

            throw (new ModelNotFoundException)->setModel(Employee::class, [$missingId]);
        }

        $exceptions = ScheduleException::query()
            ->with('workShift:id,start_time,end_time,ends_next_day')
            ->whereIn('employee_id', $ids)
            ->active()
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $employeeExceptions): Collection => $employeeExceptions->groupBy(
                fn (ScheduleException $exception): string => $exception->work_date->toDateString(),
            ));

        $schedules = EmployeeWorkSchedule::query()
            ->with('workShift:id,start_time,end_time,ends_next_day')
            ->whereIn('employee_id', $ids)
            ->whereNull('cancelled_at')
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query
                    ->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $start->toDateString());
            })
            ->get()
            ->groupBy('employee_id');

        $groupAssignments = $loadedGroupAssignments ?? EmployeeAttendanceGroupAssignment::query()
            ->with('attendanceGroup:id,schedule_mode,is_attendance_required,is_active')
            ->whereIn('employee_id', $ids)
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $start->toDateString());
            })
            ->get()
            ->groupBy('employee_id');

        $employeeUnits = $loadedEmployeeUnits ?? EmployeeUnit::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $start->toDateString());
            })
            ->get()
            ->groupBy('employee_id');

        $queryUnitIds = $employeeUnits
            ->flatten(1)
            ->pluck('school_unit_id')
            ->filter(fn (mixed $unitId): bool => $unitId !== null)
            ->unique()
            ->values();

        $eligibleGroupIds = $groupAssignments
            ->flatten(1)
            ->filter(fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->canUseGroupFallback($assignment))
            ->pluck('attendance_group_id')
            ->unique()
            ->values();

        $groupSchedules = $eligibleGroupIds->isEmpty()
            ? collect()
            : AttendanceGroupWorkSchedule::query()
                ->with('workShift:id,start_time,end_time,ends_next_day')
                ->whereIn('attendance_group_id', $eligibleGroupIds)
                ->where(function ($query) use ($queryUnitIds): void {
                    $query->whereNull('school_unit_id');

                    if ($queryUnitIds->isNotEmpty()) {
                        $query->orWhereIn('school_unit_id', $queryUnitIds);
                    }
                })
                ->whereDate('effective_from', '<=', $end->toDateString())
                ->where(function ($query) use ($start): void {
                    $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $start->toDateString());
                })
                ->get()
                ->groupBy('attendance_group_id');

        $groupDateRules = $eligibleGroupIds->isEmpty()
            ? collect()
            : AttendanceGroupDateRule::query()
                ->with('workShift:id,start_time,end_time,ends_next_day')
                ->whereIn('attendance_group_id', $eligibleGroupIds)
                ->where(function ($query) use ($queryUnitIds): void {
                    $query->whereNull('school_unit_id');

                    if ($queryUnitIds->isNotEmpty()) {
                        $query->orWhereIn('school_unit_id', $queryUnitIds);
                    }
                })
                ->active()
                ->whereDate('work_date', '>=', $start->toDateString())
                ->whereDate('work_date', '<=', $end->toDateString())
                ->get()
                ->groupBy('attendance_group_id');

        return $ids->mapWithKeys(fn (int $employeeId): array => [
            $employeeId => $this->resolveRangeFromLoadedSources(
                $employeeId,
                $start,
                $end,
                $exceptions->get($employeeId, collect()),
                $schedules->get($employeeId, collect()),
                $groupAssignments->get($employeeId, collect()),
                $groupDateRules,
                $groupSchedules,
                $employeeUnits->get($employeeId, collect()),
            ),
        ]);
    }

    /**
     * @param  Collection<string, Collection<int, ScheduleException>>  $exceptions
     * @param  Collection<int, EmployeeWorkSchedule>  $schedules
     * @param  Collection<int, EmployeeAttendanceGroupAssignment>  $groupAssignments
     * @param  Collection<int, Collection<int, AttendanceGroupDateRule>>  $groupDateRules
     * @param  Collection<int, Collection<int, AttendanceGroupWorkSchedule>>  $groupSchedules
     * @param  Collection<int, EmployeeUnit>  $employeeUnits
     * @return Collection<string, array<string,mixed>>
     */
    private function resolveRangeFromLoadedSources(
        int $employeeId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        Collection $exceptions,
        Collection $schedules,
        Collection $groupAssignments,
        Collection $groupDateRules,
        Collection $groupSchedules,
        Collection $employeeUnits,
    ): Collection {
        return collect(range(0, $start->diffInDays($end)))
            ->mapWithKeys(function (int $offset) use ($employeeId, $start, $exceptions, $schedules, $employeeUnits, $groupAssignments, $groupSchedules, $groupDateRules): array {
                $date = $start->addDays($offset);
                $effectiveSchedules = $schedules->filter(
                    fn (EmployeeWorkSchedule $schedule): bool => $schedule->weekday === $date->dayOfWeekIso
                        && $schedule->effective_from->lte($date)
                        && ($schedule->effective_until === null || $date->lt($schedule->effective_until)),
                );
                $effectiveAssignments = $groupAssignments->filter(
                    fn (EmployeeAttendanceGroupAssignment $assignment): bool => $assignment->effective_from->lte($date)
                        && ($assignment->effective_until === null || $date->lt($assignment->effective_until)),
                );

                return [$date->toDateString() => $this->resolveFromLoadedSources(
                    $employeeId,
                    $date,
                    $exceptions->get($date->toDateString(), collect()),
                    $effectiveSchedules,
                    $effectiveAssignments,
                    $groupDateRules,
                    $groupSchedules,
                    $employeeUnits,
                )];
            });
    }

    /**
     * Return occurrences around an actual instant. A margin can represent future
     * check-in/check-out windows without creating attendance records.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function candidatesForTimestamp(
        Employee|int $employee,
        CarbonInterface|string $timestamp,
        int $marginMinutes = 0,
    ): Collection {
        if ($marginMinutes < 0) {
            throw new InvalidArgumentException('Margin occurrence tidak boleh negatif.');
        }

        $employeeId = $employee instanceof Employee ? $employee->id : $employee;
        $instant = $timestamp instanceof CarbonInterface
            ? CarbonImmutable::instance($timestamp)->setTimezone(self::TIMEZONE)
            : CarbonImmutable::parse($timestamp, self::TIMEZONE);

        return collect([-1, 0, 1])
            ->map(fn (int $dayOffset): array => $this->resolve($employeeId, $instant->addDays($dayOffset)->toDateString()))
            ->filter(function (array $occurrence) use ($instant, $marginMinutes): bool {
                if (! $occurrence['is_working_day']) {
                    return false;
                }

                /** @var CarbonImmutable $start */
                $start = $occurrence['scheduled_start_at'];
                /** @var CarbonImmutable $end */
                $end = $occurrence['scheduled_end_at'];

                return $instant->betweenIncluded(
                    $start->subMinutes($marginMinutes),
                    $end->addMinutes($marginMinutes),
                );
            })
            ->values();
    }

    /** @param array<string, mixed> $first
     * @param  array<string, mixed>  $second
     */
    public function occurrencesOverlap(array $first, array $second): bool
    {
        if (! $first['is_working_day'] || ! $second['is_working_day']) {
            return false;
        }

        return $first['scheduled_start_at']->lt($second['scheduled_end_at'])
            && $second['scheduled_start_at']->lt($first['scheduled_end_at']);
    }

    /** @return array<string, mixed> */
    private function fromException(ScheduleException $exception, CarbonImmutable $date): array
    {
        if ($exception->exception_type->value === 'day_off') {
            return $this->nonWorkingResult(
                $exception->employee_id,
                $date,
                'day_off',
                $exception->id,
                $exception->school_unit_id,
            );
        }

        if ($exception->workShift !== null) {
            return $this->workingResult(
                $exception->employee_id,
                $date,
                (string) $exception->workShift->start_time,
                (string) $exception->workShift->end_time,
                $exception->workShift->ends_next_day,
                $exception->workShift->id,
                $this->scheduleTolerance($exception->late_tolerance_minutes),
                $exception->school_unit_id,
                $exception->exception_type->value,
                $exception->id,
            );
        }

        return $this->workingResult(
            $exception->employee_id,
            $date,
            (string) $exception->custom_start_time,
            (string) $exception->custom_end_time,
            (bool) $exception->custom_ends_next_day,
            null,
            $this->scheduleTolerance($exception->late_tolerance_minutes),
            $exception->school_unit_id,
            $exception->exception_type->value,
            $exception->id,
        );
    }

    /**
     * @param  Collection<int, EmployeeWorkSchedule>  $schedules
     * @return array<string, mixed>
     */
    private function resolveFromLoadedSources(
        int $employeeId,
        CarbonImmutable $date,
        Collection $exceptions,
        Collection $schedules,
        Collection $groupAssignments,
        Collection $groupDateRules,
        Collection $groupSchedules,
        Collection $employeeUnits,
    ): array {
        if ($exceptions->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu jadwal khusus aktif untuk pegawai dan tanggal yang sama.');
        }

        $exception = $exceptions->first();

        if ($exception instanceof ScheduleException) {
            return $this->fromException($exception, $date);
        }

        if ($groupAssignments->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu kelompok absensi efektif untuk pegawai dan tanggal yang sama.');
        }

        $groupAssignment = $groupAssignments->first();

        $selectedSchoolUnitId = null;
        $unitSelectionResolved = false;

        if ($groupAssignment instanceof EmployeeAttendanceGroupAssignment && $this->canUseGroupFallback($groupAssignment)) {
            /** @var Collection<int, AttendanceGroupDateRule> $candidateDateRules */
            $candidateDateRules = $groupDateRules
                ->get($groupAssignment->attendance_group_id, collect())
                ->filter(fn (AttendanceGroupDateRule $rule): bool => $rule->work_date->isSameDay($date) && $rule->voided_at === null);

            if ($candidateDateRules->isNotEmpty()) {
                $selectedSchoolUnitId = $this->selectedSchoolUnitId($employeeUnits, $date);
                $unitSelectionResolved = true;
                $dateRule = $this->selectGroupDateRule($candidateDateRules, $selectedSchoolUnitId);

                if ($dateRule instanceof AttendanceGroupDateRule) {
                    if ($dateRule->rule_type === AttendanceGroupDateRuleType::Holiday) {
                        return $this->nonWorkingResult(
                            $employeeId,
                            $date,
                            'group_date_rule',
                            $dateRule->id,
                            $this->toSchoolUnitId($dateRule->school_unit_id),
                            $groupAssignment->attendance_group_id,
                        );
                    }

                    $dateRuleShift = $dateRule->workShift;
                    if ($dateRuleShift === null) {
                        throw new InvalidArgumentException('Aturan masuk kelompok tidak memiliki master shift.');
                    }

                    return $this->workingResult(
                        $employeeId,
                        $date,
                        (string) $dateRuleShift->start_time,
                        (string) $dateRuleShift->end_time,
                        $dateRuleShift->ends_next_day,
                        $dateRuleShift->id,
                        $this->scheduleTolerance($dateRule->late_tolerance_minutes),
                        $this->toSchoolUnitId($dateRule->school_unit_id),
                        'group_date_rule',
                        $dateRule->id,
                        $groupAssignment->attendance_group_id,
                    );
                }
            }
        }

        if ($schedules->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu jadwal reguler efektif untuk pegawai dan tanggal yang sama.');
        }

        $schedule = $schedules->first();

        if ($schedule instanceof EmployeeWorkSchedule && ! $schedule->is_working_day) {
            return $this->nonWorkingResult($employeeId, $date, 'weekly_schedule', $schedule->id, $schedule->school_unit_id);
        }

        if ($schedule instanceof EmployeeWorkSchedule) {
            $shift = $schedule->workShift;
            if ($shift === null) {
                throw new InvalidArgumentException('Jadwal hari kerja tidak memiliki master shift.');
            }

            return $this->workingResult($employeeId, $date, (string) $shift->start_time, (string) $shift->end_time, $shift->ends_next_day, $shift->id, $this->scheduleTolerance($schedule->late_tolerance_minutes), $schedule->school_unit_id, 'weekly_schedule', $schedule->id);
        }

        if (! $groupAssignment instanceof EmployeeAttendanceGroupAssignment || ! $this->canUseGroupFallback($groupAssignment)) {
            return $this->nonWorkingResult($employeeId, $date, 'none', null, null);
        }

        if (! $unitSelectionResolved) {
            $selectedSchoolUnitId = $this->selectedSchoolUnitId($employeeUnits, $date);
        }

        /** @var Collection<int, AttendanceGroupWorkSchedule> $effectiveGroupSchedules */
        $effectiveGroupSchedules = $groupSchedules
            ->get($groupAssignment->attendance_group_id, collect())
            ->filter(fn (AttendanceGroupWorkSchedule $groupSchedule): bool => $groupSchedule->weekday === $date->dayOfWeekIso
                && $groupSchedule->effective_from->lte($date)
                && ($groupSchedule->effective_until === null || $date->lt($groupSchedule->effective_until))
                && $groupSchedule->cancelled_at === null);

        /** @var Collection<int, AttendanceGroupWorkSchedule> $unitGroupSchedules */
        $unitGroupSchedules = $effectiveGroupSchedules->filter(
            fn (AttendanceGroupWorkSchedule $groupSchedule): bool => $this->matchesSchoolUnitId(
                $groupSchedule->school_unit_id,
                $selectedSchoolUnitId,
            ),
        );

        /** @var Collection<int, AttendanceGroupWorkSchedule> $candidateGroupSchedules */
        $candidateGroupSchedules = $unitGroupSchedules->isNotEmpty()
            ? $unitGroupSchedules
            : $effectiveGroupSchedules->filter(
                fn (AttendanceGroupWorkSchedule $groupSchedule): bool => $groupSchedule->school_unit_id === null,
            );

        if ($candidateGroupSchedules->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu jadwal kelompok efektif untuk kelompok, unit, dan tanggal yang sama.');
        }

        $groupSchedule = $candidateGroupSchedules->first();

        if (! $groupSchedule instanceof AttendanceGroupWorkSchedule) {
            return $this->nonWorkingResult($employeeId, $date, 'none', null, null);
        }

        if (! $groupSchedule->is_working_day) {
            return $this->nonWorkingResult(
                $employeeId,
                $date,
                'group_schedule',
                $groupSchedule->id,
                $this->toSchoolUnitId($groupSchedule->school_unit_id),
                $groupAssignment->attendance_group_id,
                $groupSchedule->revision_key,
            );
        }

        $groupShift = $groupSchedule->workShift;

        if ($groupShift === null) {
            throw new InvalidArgumentException('Jadwal kelompok hari kerja tidak memiliki master shift.');
        }

        return $this->workingResult(
            $employeeId,
            $date,
            (string) $groupShift->start_time,
            (string) $groupShift->end_time,
            $groupShift->ends_next_day,
            $groupShift->id,
            $this->scheduleTolerance($groupSchedule->late_tolerance_minutes),
            $this->toSchoolUnitId($groupSchedule->school_unit_id),
            'group_schedule',
            $groupSchedule->id,
            $groupAssignment->attendance_group_id,
            $groupSchedule->revision_key,
        );
    }

    /** @param Collection<int, AttendanceGroupDateRule> $rules */
    private function selectGroupDateRule(Collection $rules, ?int $selectedSchoolUnitId): ?AttendanceGroupDateRule
    {
        $unitRules = $selectedSchoolUnitId === null
            ? collect()
            : $rules->filter(fn (AttendanceGroupDateRule $rule): bool => $rule->school_unit_id !== null && (int) $rule->school_unit_id === $selectedSchoolUnitId);

        if ($unitRules->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu aturan tanggal kelompok aktif pada unit dan tanggal yang sama.');
        }

        $dateRule = $unitRules->first();

        if ($dateRule instanceof AttendanceGroupDateRule) {
            return $dateRule;
        }

        $globalRules = $rules->filter(fn (AttendanceGroupDateRule $rule): bool => $rule->school_unit_id === null);

        if ($globalRules->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu aturan tanggal kelompok aktif untuk kelompok dan tanggal yang sama.');
        }

        return $globalRules->first();
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    private function selectedSchoolUnitId(Collection $assignments, CarbonImmutable $date): ?int
    {
        /** @var Collection<int, EmployeeUnit> $activeAssignments */
        $activeAssignments = $assignments
            ->filter(fn (EmployeeUnit $assignment): bool => $assignment->effective_from->lte($date)
                && ($assignment->effective_until === null || $date->lt($assignment->effective_until)))
            ->values();

        if ($activeAssignments->isEmpty()) {
            return null;
        }

        /** @var Collection<int, EmployeeUnit> $primaryAssignments */
        $primaryAssignments = $activeAssignments->where('is_primary', true)->values();

        if ($primaryAssignments->count() > 1) {
            throw new InvalidArgumentException('Ditemukan lebih dari satu Unit Utama aktif untuk pegawai dan tanggal yang sama.');
        }

        if ($activeAssignments->count() === 1) {
            return $this->assignmentSchoolUnitId($activeAssignments->first());
        }

        if ($primaryAssignments->isEmpty()) {
            throw new InvalidArgumentException('Penempatan unit aktif untuk pegawai dan tanggal yang sama bersifat ambigu tanpa Unit Utama.');
        }

        return $this->assignmentSchoolUnitId($primaryAssignments->first());
    }

    private function assignmentSchoolUnitId(EmployeeUnit $assignment): int
    {
        if ($assignment->school_unit_id === null) {
            throw new InvalidArgumentException('Penempatan unit aktif tidak memiliki unit sekolah.');
        }

        return (int) $assignment->school_unit_id;
    }

    private function matchesSchoolUnitId(mixed $scheduleUnitId, ?int $selectedSchoolUnitId): bool
    {
        if ($scheduleUnitId === null) {
            return $selectedSchoolUnitId === null;
        }

        return (int) $scheduleUnitId === $selectedSchoolUnitId;
    }

    private function toSchoolUnitId(mixed $schoolUnitId): ?int
    {
        return $schoolUnitId === null ? null : (int) $schoolUnitId;
    }

    /** @return array<string, mixed> */
    private function workingResult(
        int $employeeId,
        CarbonImmutable $date,
        string $startTime,
        string $endTime,
        bool $endsNextDay,
        ?int $workShiftId,
        ?int $lateToleranceMinutes,
        ?int $schoolUnitId,
        string $sourceType,
        int $sourceId,
        ?int $attendanceGroupId = null,
        ?string $groupRevisionKey = null,
    ): array {
        $start = $this->dateTime($date, $startTime);
        $end = $this->dateTime($endsNextDay ? $date->addDay() : $date, $endTime);

        return [
            'employee_id' => $employeeId,
            'work_date' => $date->toDateString(),
            'scheduled_start_at' => $start,
            'scheduled_end_at' => $end,
            'work_shift_id' => $workShiftId,
            'late_tolerance_minutes' => $lateToleranceMinutes,
            'school_unit_id' => $schoolUnitId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'is_working_day' => true,
            'attendance_group_id' => $attendanceGroupId,
            'group_revision_key' => $groupRevisionKey,
        ];
    }

    /** @return array<string, mixed> */
    private function nonWorkingResult(
        int $employeeId,
        CarbonImmutable $date,
        string $sourceType,
        ?int $sourceId,
        ?int $schoolUnitId,
        ?int $attendanceGroupId = null,
        ?string $groupRevisionKey = null,
    ): array {
        return [
            'employee_id' => $employeeId,
            'work_date' => $date->toDateString(),
            'scheduled_start_at' => null,
            'scheduled_end_at' => null,
            'work_shift_id' => null,
            'late_tolerance_minutes' => null,
            'school_unit_id' => $schoolUnitId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'is_working_day' => false,
            'attendance_group_id' => $attendanceGroupId,
            'group_revision_key' => $groupRevisionKey,
        ];
    }

    private function canUseGroupFallback(EmployeeAttendanceGroupAssignment $assignment): bool
    {
        $group = $assignment->attendanceGroup;

        return $group !== null
            && $group->is_active
            && $group->schedule_mode === AttendanceScheduleMode::Regular
            && $group->is_attendance_required;
    }

    private function scheduleTolerance(mixed $lateToleranceMinutes): ?int
    {
        if ($lateToleranceMinutes === null) {
            return null;
        }

        $value = filter_var($lateToleranceMinutes, FILTER_VALIDATE_INT);

        if ($value === false || $value < 0 || $value > 1440) {
            throw new InvalidArgumentException('Snapshot toleransi keterlambatan jadwal tidak valid.');
        }

        return $value;
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        $value = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return CarbonImmutable::parse($value, self::TIMEZONE)->startOfDay();
    }

    private function dateTime(CarbonImmutable $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString().' '.$time, self::TIMEZONE);
    }
}
