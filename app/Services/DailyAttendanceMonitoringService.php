<?php

namespace App\Services;

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class DailyAttendanceMonitoringService
{
    public const ABILITY = 'view-daily-attendance-monitoring';

    private const STATUS_NOT_CHECKED_IN = 'not_checked_in';

    private const STATUS_PRESENT = 'present';

    private const STATUS_WAITING_CHECKOUT = 'waiting_checkout';

    private const STATUS_CHECKOUT_OPEN = 'checkout_open';

    private const STATUS_MISSING_CHECKOUT = 'missing_checkout';

    private const STATUS_COMPLETED = 'completed';

    private const STATUS_TEMPORARY_ABSENT = 'temporary_absent';

    private const STATUS_NO_SCHEDULE = 'no_schedule';

    private const STATUS_NO_SHIFT_SESSION = 'no_shift_session';

    public function __construct(private readonly EmployeeScheduleResolver $scheduleResolver) {}

    /**
     * @return array{
     *   work_date:string,
     *   server_now:string,
     *   filter_unit:array{id:int,code:string,name:string}|null,
     *   summary:array<string,int>,
     *   employees:list<array<string,mixed>>
     * }
     */
    public function daily(
        User $actor,
        CarbonInterface|string|null $workDate = null,
        ?int $schoolUnitId = null,
    ): array {
        $this->authorize($actor);
        $date = $this->date($workDate);
        $now = CarbonImmutable::now($this->timezone());
        $authorizedUnit = $this->authorizedUnit($actor, $schoolUnitId);
        $effectiveUnitId = $authorizedUnit instanceof SchoolUnit ? $authorizedUnit->id : $schoolUnitId;

        if ($effectiveUnitId !== null && $authorizedUnit === null) {
            $authorizedUnit = SchoolUnit::query()->findOrFail($effectiveUnitId);
        }

        $employees = $this->eligibleEmployees($date, $effectiveUnitId);
        $employeeIds = $employees->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        $primaryUnits = $this->primaryUnits($employeeIds, $date);
        $attendances = $this->attendances($employeeIds, $date);
        $sessionCorrections = $this->sessionCorrections($employeeIds, $date);
        $dailyDecisions = $this->dailyDecisions($employeeIds, $date);
        $activeGroupAssignments = $this->activeGroupAssignments($employeeIds, $date);
        $shiftEmployeeIds = $this->shiftEmployeeIds($activeGroupAssignments, $attendances);
        $regularEmployeeIds = collect($employeeIds)->reject(
            fn (int $employeeId): bool => $shiftEmployeeIds->containsStrict($employeeId),
        )->values();
        $resolvedSchedules = $this->scheduleResolver->resolveMany($regularEmployeeIds, $date);
        $regularAttendanceEmployeeIds = $this->regularAttendanceEligibleEmployeeIds($employeeIds, $activeGroupAssignments);

        $rows = $employees->map(function (Employee $employee) use (
            $attendances,
            $date,
            $now,
            $primaryUnits,
            $regularAttendanceEmployeeIds,
            $resolvedSchedules,
            $sessionCorrections,
            $dailyDecisions,
            $shiftEmployeeIds,
        ): array {
            /** @var Collection<int, EmployeeAttendance> $employeeAttendances */
            $employeeAttendances = $attendances->get($employee->id, collect());
            $isShiftEmployee = $shiftEmployeeIds->containsStrict($employee->id);
            $schedule = $resolvedSchedules->get($employee->id);
            /** @var Collection<string, EmployeeAttendanceSessionCorrection> $employeeSessionCorrections */
            $employeeSessionCorrections = $sessionCorrections->get($employee->id, collect());
            $dailyDecision = $dailyDecisions->get($employee->id);
            $sessions = $employeeAttendances
                ->sortBy([['scheduled_start_at', 'asc'], ['id', 'asc']])
                ->map(fn (EmployeeAttendance $attendance): array => $this->sessionProjection(
                    $attendance,
                    $now,
                    $employeeSessionCorrections->get($attendance->occurrence_key),
                ))
                ->values();
            $status = $this->employeeStatus($isShiftEmployee, $schedule, $sessions, $now);
            $primaryUnit = $primaryUnits->get($employee->id)?->schoolUnit;
            $firstSession = $sessions->first();
            $isCheckedIn = $sessions->contains(fn (array $session): bool => $session['check_in_at'] !== null);
            $isCheckedOut = $sessions->contains(fn (array $session): bool => $session['check_out_at'] !== null);
            $isNotScheduled = $regularAttendanceEmployeeIds->containsStrict($employee->id)
                && $sessions->isEmpty()
                && is_array($schedule)
                && (string) $schedule['source_type'] === 'none';

            return [
                'employee' => [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'name' => $employee->name,
                ],
                'work_date' => $date->toDateString(),
                'primary_unit' => $this->unitProjection($primaryUnit),
                'mode' => $isShiftEmployee ? AttendanceSource::SelectedShift->value : AttendanceSource::RegularSchedule->value,
                'status' => $status,
                'presence_status' => $isCheckedIn ? $this->status(self::STATUS_PRESENT) : $status,
                'check_in_at' => $firstSession['check_in_at'] ?? null,
                'check_out_at' => $firstSession['check_out_at'] ?? null,
                'is_checked_in' => $isCheckedIn,
                'is_checked_out' => $isCheckedOut,
                'is_late' => $sessions->contains(fn (array $session): bool => $session['is_late']),
                'is_waiting_checkout' => $status['code'] === self::STATUS_WAITING_CHECKOUT,
                'is_missing_checkout' => $status['code'] === self::STATUS_MISSING_CHECKOUT,
                'is_temporary_absent' => $status['code'] === self::STATUS_TEMPORARY_ABSENT,
                'is_not_scheduled' => $isNotScheduled,
                'schedule' => $this->scheduleProjection($schedule),
                'sessions' => $sessions->all(),
                'daily_decision' => $dailyDecision instanceof EmployeeAttendanceDailyDecision
                    ? $this->administrativeDecisionProjection($dailyDecision)
                    : null,
                'session_corrections' => $employeeSessionCorrections
                    ->map(fn (EmployeeAttendanceSessionCorrection $correction): array => $this->administrativeDecisionProjection($correction))
                    ->all(),
                'has_administrative_correction' => $dailyDecision instanceof EmployeeAttendanceDailyDecision
                    || $employeeSessionCorrections->isNotEmpty(),
            ];
        })->values();

        return [
            'work_date' => $date->toDateString(),
            'server_now' => $now->toIso8601String(),
            'filter_unit' => $this->unitProjection($authorizedUnit),
            'summary' => $this->summary($rows->all()),
            'employees' => array_values($rows->all()),
        ];
    }

    /** @return array<string,mixed> */
    public function sessionDetail(User $actor, int $attendanceId): array
    {
        $this->authorize($actor);
        $attendance = EmployeeAttendance::query()
            ->with(['employee:id,employee_number,name', 'workShift:id,code,name', 'schoolUnit:id,code,name', 'checkInLocation:id,name', 'checkOutLocation:id,name'])
            ->findOrFail($attendanceId);
        $date = CarbonImmutable::parse($attendance->work_date, $this->timezone())->startOfDay();
        $primaryAssignment = $this->primaryUnits([$attendance->employee_id], $date)->get($attendance->employee_id);
        $this->authorizeEmployeeUnit($actor, $primaryAssignment?->schoolUnit);
        $sessionCorrection = $this->sessionCorrections([$attendance->employee_id], $date)
            ->get($attendance->employee_id, collect())
            ->get($attendance->occurrence_key);

        return [
            'employee' => [
                'id' => $attendance->employee->id,
                'employee_number' => $attendance->employee->employee_number,
                'name' => $attendance->employee->name,
            ],
            'primary_unit' => $this->unitProjection($primaryAssignment?->schoolUnit),
            'session' => $this->sessionProjection(
                $attendance,
                CarbonImmutable::now($this->timezone()),
                $sessionCorrection,
            ),
        ];
    }

    /** @return list<array{id:int,code:string,name:string}> */
    public function availableUnits(User $actor): array
    {
        $this->authorize($actor);

        if ($actor->isTuUnit()) {
            $unit = $this->tuUnit($actor);

            return [$this->unitProjection($unit)];
        }

        return array_values(SchoolUnit::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (SchoolUnit $unit): array => $this->unitProjection($unit))
            ->all());
    }

    private function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(self::ABILITY);
    }

    private function authorizedUnit(User $actor, ?int $requestedUnitId): ?SchoolUnit
    {
        if (! $actor->isTuUnit()) {
            return null;
        }

        $unit = $this->tuUnit($actor);

        if ($requestedUnitId !== null && $requestedUnitId !== $unit->id) {
            throw new AuthorizationException('TU Unit tidak dapat mengakses monitoring unit lain.');
        }

        return $unit;
    }

    private function authorizeEmployeeUnit(User $actor, ?SchoolUnit $primaryUnit): void
    {
        if (! $actor->isTuUnit()) {
            return;
        }

        if ($primaryUnit === null || $primaryUnit->id !== $this->tuUnit($actor)->id) {
            throw new AuthorizationException('TU Unit tidak dapat mengakses sesi pegawai unit lain.');
        }
    }

    private function tuUnit(User $actor): SchoolUnit
    {
        if ($actor->school_level === null) {
            throw new AuthorizationException('Akun TU Unit tidak memiliki scope unit yang valid.');
        }

        $unit = SchoolUnit::query()->where('code', $actor->school_level->value)->first();

        if (! $unit instanceof SchoolUnit) {
            throw new AuthorizationException('Scope TU Unit tidak dapat dipetakan ke unit sekolah.');
        }

        return $unit;
    }

    /** @return Collection<int, Employee> */
    private function eligibleEmployees(CarbonImmutable $date, ?int $schoolUnitId): Collection
    {
        return Employee::query()
            ->whereDate('joined_at', '<=', $date->toDateString())
            ->where(function (Builder $query) use ($date): void {
                $query->whereNull('ended_at')
                    ->orWhereDate('ended_at', '>=', $date->toDateString());
            })
            ->when(
                $date->isSameDay(CarbonImmutable::now($this->timezone())),
                fn (Builder $query): Builder => $query->where('is_active', true),
            )
            ->when($schoolUnitId !== null, function (Builder $query) use ($date, $schoolUnitId): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($date, $schoolUnitId): void {
                    $assignmentQuery
                        ->where('school_unit_id', $schoolUnitId)
                        ->where('is_primary', true)
                        ->whereDate('effective_from', '<=', $date->toDateString())
                        ->where(function (Builder $periodQuery) use ($date): void {
                            $periodQuery->whereNull('effective_until')
                                ->orWhereDate('effective_until', '>', $date->toDateString());
                        });
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'employee_number', 'name']);
    }

    /** @param iterable<int> $employeeIds
     * @return Collection<int, EmployeeUnit>
     */
    private function primaryUnits(iterable $employeeIds, CarbonImmutable $date): Collection
    {
        return EmployeeUnit::query()
            ->with('schoolUnit:id,code,name')
            ->whereIn('employee_id', $employeeIds)
            ->where('is_primary', true)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(function (Builder $query) use ($date): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $date->toDateString());
            })
            ->orderBy('id')
            ->get()
            ->keyBy('employee_id');
    }

    /** @param iterable<int> $employeeIds
     * @return Collection<int, Collection<int, EmployeeAttendance>>
     */
    private function attendances(iterable $employeeIds, CarbonImmutable $date): Collection
    {
        $attendances = EmployeeAttendance::query()
            ->with(['workShift:id,code,name', 'schoolUnit:id,code,name', 'checkInLocation:id,name', 'checkOutLocation:id,name'])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', $date->toDateString())
            ->orderBy('scheduled_start_at')
            ->orderBy('id')
            ->get();
        $grouped = $this->emptyAttendanceGroups();

        foreach ($attendances as $attendance) {
            $employeeId = (int) $attendance->employee_id;
            $sessions = $grouped->get($employeeId, collect());
            $sessions->push($attendance);
            $grouped->put($employeeId, $sessions);
        }

        return $grouped;
    }

    /**
     * @param  iterable<int>  $employeeIds
     * @return Collection<int, Collection<string, EmployeeAttendanceSessionCorrection>>
     */
    private function sessionCorrections(iterable $employeeIds, CarbonImmutable $date): Collection
    {
        return EmployeeAttendanceSessionCorrection::query()
            ->leftJoin('users as correction_editors', 'correction_editors.id', '=', 'employee_attendance_session_corrections.updated_by')
            ->whereIn('employee_attendance_session_corrections.employee_id', $employeeIds)
            ->whereDate('employee_attendance_session_corrections.work_date', $date->toDateString())
            ->select('employee_attendance_session_corrections.*', 'correction_editors.name as updated_by_name')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): Collection => $rows->keyBy('occurrence_key'));
    }

    /**
     * @param  iterable<int>  $employeeIds
     * @return Collection<int, EmployeeAttendanceDailyDecision>
     */
    private function dailyDecisions(iterable $employeeIds, CarbonImmutable $date): Collection
    {
        return EmployeeAttendanceDailyDecision::query()
            ->leftJoin('users as decision_editors', 'decision_editors.id', '=', 'employee_attendance_daily_decisions.updated_by')
            ->whereIn('employee_attendance_daily_decisions.employee_id', $employeeIds)
            ->whereDate('employee_attendance_daily_decisions.work_date', $date->toDateString())
            ->select('employee_attendance_daily_decisions.*', 'decision_editors.name as updated_by_name')
            ->get()
            ->keyBy('employee_id');
    }

    /** @return Collection<int, Collection<int, EmployeeAttendance>> */
    private function emptyAttendanceGroups(): Collection
    {
        return collect();
    }

    /**
     * @param  iterable<int>  $employeeIds
     * @return array<int, list<EmployeeAttendanceGroupAssignment>>
     */
    private function activeGroupAssignments(iterable $employeeIds, CarbonImmutable $date): array
    {
        $assignments = EmployeeAttendanceGroupAssignment::query()
            ->with('attendanceGroup:id,schedule_mode,is_attendance_required,is_active')
            ->whereIn('employee_id', $employeeIds)
            ->activeOn($date)
            ->get();
        $grouped = [];

        foreach ($assignments as $assignment) {
            $grouped[(int) $assignment->employee_id][] = $assignment;
        }

        return $grouped;
    }

    /**
     * @param  array<int, list<EmployeeAttendanceGroupAssignment>>  $activeGroupAssignments
     * @param  Collection<int, Collection<int, EmployeeAttendance>>  $attendances
     * @return Collection<int, int>
     */
    private function shiftEmployeeIds(array $activeGroupAssignments, Collection $attendances): Collection
    {
        $assignedIds = collect($activeGroupAssignments)
            ->filter(fn (array $assignments): bool => collect($assignments)->contains(
                fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->hasGroupMode($assignment, AttendanceScheduleMode::Shift),
            ))
            ->keys();
        $sessionIds = $attendances
            ->filter(fn (Collection $sessions): bool => $sessions->contains(
                fn (EmployeeAttendance $attendance): bool => $attendance->attendance_source === AttendanceSource::SelectedShift,
            ))
            ->keys();

        return $assignedIds->merge($sessionIds)->map(fn (mixed $id): int => (int) $id)->unique()->values();
    }

    /**
     * Employees without an active group assignment keep the legacy regular
     * schedule requirement. Employees assigned to a non-attendance or
     * non-regular group are not required to have a regular schedule.
     *
     * @param  iterable<int>  $employeeIds
     * @param  array<int, list<EmployeeAttendanceGroupAssignment>>  $activeGroupAssignments
     * @return Collection<int, int>
     */
    private function regularAttendanceEligibleEmployeeIds(iterable $employeeIds, array $activeGroupAssignments): Collection
    {
        return collect($employeeIds)
            ->reject(function (int $employeeId) use ($activeGroupAssignments): bool {
                $assignments = $activeGroupAssignments[$employeeId] ?? [];

                if ($assignments === []) {
                    return false;
                }

                return ! collect($assignments)->contains(
                    fn (EmployeeAttendanceGroupAssignment $assignment): bool => $this->hasGroupMode($assignment, AttendanceScheduleMode::Regular),
                );
            })
            ->values();
    }

    private function hasGroupMode(EmployeeAttendanceGroupAssignment $assignment, AttendanceScheduleMode $mode): bool
    {
        $group = $assignment->attendanceGroup;

        if ($group === null || ! $group->is_active || ! $group->is_attendance_required) {
            return false;
        }

        $rawMode = $group->getRawOriginal('schedule_mode');

        return is_string($rawMode) && $rawMode === $mode->value;
    }

    /** @param array<string,mixed>|null $schedule
     * @param  Collection<int,array<string,mixed>>  $sessions
     * @return array{code:string,label:string}
     */
    private function employeeStatus(bool $isShiftEmployee, ?array $schedule, Collection $sessions, CarbonImmutable $now): array
    {
        if ($sessions->isNotEmpty()) {
            $codes = $sessions->pluck('status.code');

            foreach ([self::STATUS_MISSING_CHECKOUT, self::STATUS_CHECKOUT_OPEN, self::STATUS_WAITING_CHECKOUT] as $code) {
                if ($codes->containsStrict($code)) {
                    return $this->status($code);
                }
            }

            return $codes->every(fn (mixed $code): bool => $code === self::STATUS_COMPLETED)
                ? $this->status(self::STATUS_COMPLETED)
                : $this->status(self::STATUS_PRESENT);
        }

        if ($isShiftEmployee) {
            return $this->status(self::STATUS_NO_SHIFT_SESSION);
        }

        if (! is_array($schedule) || ! ($schedule['is_working_day'] ?? false)) {
            return $this->status(self::STATUS_NO_SCHEDULE);
        }

        $scheduledEnd = $schedule['scheduled_end_at'] ?? null;

        return $scheduledEnd instanceof CarbonInterface && $now->gt($scheduledEnd)
            ? $this->status(self::STATUS_TEMPORARY_ABSENT)
            : $this->status(self::STATUS_NOT_CHECKED_IN);
    }

    /** @return array<string,mixed> */
    private function sessionProjection(
        EmployeeAttendance $attendance,
        CarbonImmutable $now,
        ?EmployeeAttendanceSessionCorrection $correction = null,
    ): array {
        $checkIn = $attendance->check_in_at === null ? null : CarbonImmutable::parse($attendance->check_in_at, $this->timezone());
        $checkOut = $attendance->check_out_at === null ? null : CarbonImmutable::parse($attendance->check_out_at, $this->timezone());
        $scheduledStart = CarbonImmutable::parse($attendance->scheduled_start_at, $this->timezone());
        $scheduledEnd = CarbonImmutable::parse($attendance->scheduled_end_at, $this->timezone());
        $lateThreshold = $scheduledStart->addMinutes($attendance->late_tolerance_minutes);
        $isLate = $checkIn !== null && $checkIn->gt($lateThreshold);
        $status = $this->sessionStatus($checkIn, $checkOut, $scheduledEnd, $now);

        return [
            'id' => $attendance->id,
            'source' => $attendance->attendance_source->value,
            'occurrence_key' => $attendance->occurrence_key,
            'work_date' => $attendance->work_date->toDateString(),
            'unit' => $this->unitProjection($attendance->schoolUnit),
            'shift' => $attendance->workShift === null ? null : [
                'id' => $attendance->workShift->id,
                'code' => (string) $attendance->workShift->getAttribute('code'),
                'name' => $attendance->workShift->name,
            ],
            'scheduled_start_at' => $scheduledStart->toIso8601String(),
            'scheduled_end_at' => $scheduledEnd->toIso8601String(),
            'check_in_at' => $checkIn?->toIso8601String(),
            'check_out_at' => $checkOut?->toIso8601String(),
            'late_tolerance_minutes' => $attendance->late_tolerance_minutes,
            'late_minutes' => $checkIn === null ? 0 : max(0, (int) floor($scheduledStart->diffInSeconds($checkIn, false) / 60)),
            'is_late' => $isLate,
            'status' => $status,
            'administrative_decision' => $correction instanceof EmployeeAttendanceSessionCorrection
                ? $this->administrativeDecisionProjection($correction)
                : null,
            'is_administratively_corrected' => $correction instanceof EmployeeAttendanceSessionCorrection,
            'check_in' => [
                'location_name' => $attendance->checkInLocation?->name,
                'gps_accuracy_meters' => $this->nullableFloat($attendance->check_in_accuracy_meters),
                'distance_meters' => $this->nullableFloat($attendance->check_in_distance_meters),
                'selfie_available' => $attendance->check_in_selfie_path !== null && $attendance->check_in_selfie_deleted_at === null,
                'selfie_deleted' => $attendance->check_in_selfie_deleted_at !== null,
            ],
            'check_out' => [
                'location_name' => $attendance->checkOutLocation?->name,
                'gps_accuracy_meters' => $this->nullableFloat($attendance->check_out_accuracy_meters),
                'distance_meters' => $this->nullableFloat($attendance->check_out_distance_meters),
                'selfie_available' => $attendance->check_out_selfie_path !== null && $attendance->check_out_selfie_deleted_at === null,
                'selfie_deleted' => $attendance->check_out_selfie_deleted_at !== null,
            ],
        ];
    }

    /** @return array{administrative_status:string,label:string,reason:?string,updated_at:?string,updated_by:?string} */
    private function administrativeDecisionProjection(
        EmployeeAttendanceSessionCorrection|EmployeeAttendanceDailyDecision $decision,
    ): array {
        return [
            'administrative_status' => $decision->administrative_status->value,
            'label' => $decision->administrative_status->label(),
            'reason' => $decision->reason,
            'updated_at' => $decision->updated_at?->toIso8601String(),
            'updated_by' => is_string($decision->getAttribute('updated_by_name'))
                ? $decision->getAttribute('updated_by_name')
                : null,
        ];
    }

    /** @return array{code:string,label:string} */
    private function sessionStatus(?CarbonImmutable $checkIn, ?CarbonImmutable $checkOut, CarbonImmutable $scheduledEnd, CarbonImmutable $now): array
    {
        if ($checkOut !== null) {
            return $this->status(self::STATUS_COMPLETED);
        }

        if ($checkIn === null) {
            return $this->status(self::STATUS_NOT_CHECKED_IN);
        }

        if ($now->lt($scheduledEnd)) {
            return $this->status(self::STATUS_WAITING_CHECKOUT);
        }

        if ($now->lte($scheduledEnd->addMinutes($this->checkOutDeadlineMinutes()))) {
            return $this->status(self::STATUS_CHECKOUT_OPEN);
        }

        return $this->status(self::STATUS_MISSING_CHECKOUT);
    }

    /** @param array<int,array<string,mixed>> $rows
     * @return array<string,int>
     */
    private function summary(array $rows): array
    {
        $rows = collect($rows);
        $totalEmployees = $rows->count();
        $checkedInEmployees = $rows->where('is_checked_in', true)->count();

        return [
            'total_employees' => $totalEmployees,
            'checked_in' => $checkedInEmployees,
            'not_checked_in' => $totalEmployees - $checkedInEmployees,
            'late' => $rows->where('is_late', true)->count(),
            'checked_out' => $rows->where('is_checked_out', true)->count(),
            'not_checked_out' => $rows->where('status.code', self::STATUS_MISSING_CHECKOUT)->count(),
            'not_scheduled' => $rows->where('is_not_scheduled', true)->count(),
            'waiting_checkout' => $rows->where('status.code', self::STATUS_WAITING_CHECKOUT)->count(),
            'checkout_open' => $rows->where('status.code', self::STATUS_CHECKOUT_OPEN)->count(),
            'without_schedule' => $rows->where('status.code', self::STATUS_NO_SCHEDULE)->count(),
            'temporary_absent' => $rows->where('status.code', self::STATUS_TEMPORARY_ABSENT)->count(),
            'shift_without_session' => $rows->where('status.code', self::STATUS_NO_SHIFT_SESSION)->count(),
        ];
    }

    /** @param array<string,mixed>|null $schedule
     * @return array<string,mixed>|null
     */
    private function scheduleProjection(?array $schedule): ?array
    {
        if (! is_array($schedule)) {
            return null;
        }

        $start = $schedule['scheduled_start_at'] ?? null;
        $end = $schedule['scheduled_end_at'] ?? null;

        return [
            'is_working_day' => (bool) ($schedule['is_working_day'] ?? false),
            'source_type' => (string) ($schedule['source_type'] ?? 'none'),
            'work_shift_id' => is_int($schedule['work_shift_id'] ?? null) ? $schedule['work_shift_id'] : null,
            'scheduled_start_at' => $start instanceof CarbonInterface ? $start->toIso8601String() : null,
            'scheduled_end_at' => $end instanceof CarbonInterface ? $end->toIso8601String() : null,
        ];
    }

    /** @return array{id:int,code:string,name:string}|null */
    private function unitProjection(?SchoolUnit $unit): ?array
    {
        if (! $unit instanceof SchoolUnit) {
            return null;
        }

        return [
            'id' => $unit->id,
            'code' => (string) $unit->getAttribute('code'),
            'name' => $unit->name,
        ];
    }

    /** @return array{code:string,label:string} */
    private function status(string $code): array
    {
        return [
            'code' => $code,
            'label' => match ($code) {
                self::STATUS_NOT_CHECKED_IN => 'Belum Absen',
                self::STATUS_PRESENT => 'Hadir',
                self::STATUS_WAITING_CHECKOUT => 'Menunggu Pulang',
                self::STATUS_CHECKOUT_OPEN => 'Waktunya Check-out',
                self::STATUS_MISSING_CHECKOUT => 'Belum Check-out',
                self::STATUS_COMPLETED => 'Selesai',
                self::STATUS_TEMPORARY_ABSENT => 'Alpa Sementara',
                self::STATUS_NO_SCHEDULE => 'Libur/Tanpa Jadwal',
                self::STATUS_NO_SHIFT_SESSION => 'Belum Ada Sesi Satpam',
                default => 'Tidak Diketahui',
            },
        ];
    }

    private function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private function checkOutDeadlineMinutes(): int
    {
        return max(0, (int) config('attendance.check_out_deadline_minutes', 120));
    }

    private function date(CarbonInterface|string|null $date): CarbonImmutable
    {
        if ($date === null) {
            return CarbonImmutable::now($this->timezone())->startOfDay();
        }

        $value = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return CarbonImmutable::parse($value, $this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Jakarta');
    }
}
