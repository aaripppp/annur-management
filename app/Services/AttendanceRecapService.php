<?php

namespace App\Services;

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class AttendanceRecapService
{
    public const ABILITY = DailyAttendanceMonitoringService::ABILITY;

    public const DEFAULT_EXPORT_CHUNK_SIZE = 100;

    public const MAX_EXPORT_CHUNK_SIZE = 500;

    public const EXPORT_CATEGORY_GENERAL = 'guru_karyawan';

    public const EXPORT_CATEGORY_SECURITY = 'satpam';

    public function __construct(
        private readonly EmployeeScheduleResolver $scheduleResolver,
        private readonly AttendanceSessionTargetResolver $targetResolver,
        private readonly AttendanceCorrectionService $correctionService,
    ) {}

    /**
     * @return array{
     *   period:array{year:int,month:int,start_date:string,end_date:string,label:string,dates:list<array{date:string,day:string,month:string}>},
     *   filter_unit:array{id:int,code:string,name:string}|null,
     *   all_units:bool,
     *   employees:LengthAwarePaginator<int,array<string,mixed>>
     * }
     */
    public function report(
        User $actor,
        int $year,
        int $month,
        ?int $schoolUnitId = null,
        string $search = '',
        ?EmploymentType $employmentType = null,
        int $perPage = 15,
        int $page = 1,
    ): array {
        Gate::forUser($actor)->authorize(self::ABILITY);
        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $authorizedUnit = $this->authorizedUnit($actor, $schoolUnitId);
        $effectiveUnitId = $authorizedUnit?->id ?? $schoolUnitId;
        $filterUnit = $this->filterUnit($authorizedUnit, $effectiveUnitId);
        $employees = $this->employeeQuery($period, $effectiveUnitId, $search, $employmentType)
            ->paginate($perPage, ['*'], 'page', $page);
        $employees->setCollection($this->projectRows($employees->getCollection(), $period));

        return [
            'period' => $this->periodProjection($period),
            'filter_unit' => $this->unitProjection($filterUnit),
            'all_units' => $effectiveUnitId === null,
            'employees' => $employees,
        ];
    }

    /**
     * @return array{
     *   period:array{year:int,month:int,start_date:string,end_date:string,label:string,dates:list<array{date:string,day:string,month:string}>},
     *   filter_unit:array{id:int,code:string,name:string}|null,
     *   all_units:bool,
     *   category:string,
     *   employee_count:int,
     *   session_slot_count:int,
     *   employees:LengthAwarePaginator<int,array<string,mixed>>
     * }
     */
    public function reportForCategory(
        User $actor,
        int $year,
        int $month,
        string $category,
        ?int $schoolUnitId = null,
        string $search = '',
        ?EmploymentType $employmentType = null,
        int $perPage = 15,
        int $page = 1,
    ): array {
        Gate::forUser($actor)->authorize(self::ABILITY);
        $this->assertValidExportCategory($category);

        if ($perPage < 1 || $page < 1) {
            throw new InvalidArgumentException('Pagination laporan absensi harus menggunakan nilai positif.');
        }

        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $authorizedUnit = $this->authorizedUnit($actor, $schoolUnitId);
        $effectiveUnitId = $authorizedUnit?->id ?? $schoolUnitId;
        $filterUnit = $this->filterUnit($authorizedUnit, $effectiveUnitId);
        $employeeQuery = $this->employeeQuery($period, $effectiveUnitId, $search, $employmentType);
        $this->applyExportCategoryFilter($employeeQuery, $period, $category);
        $sessionSlotCount = $this->sessionSlotCount($employeeQuery, $period, $category);
        $employees = $employeeQuery->paginate($perPage, ['*'], 'page', $page);
        $employees->setCollection($this->projectRows($employees->getCollection(), $period));

        return [
            'period' => $this->periodProjection($period),
            'filter_unit' => $this->unitProjection($filterUnit),
            'all_units' => $effectiveUnitId === null,
            'category' => $category,
            'employee_count' => $employees->total(),
            'session_slot_count' => $sessionSlotCount,
            'employees' => $employees,
        ];
    }

    /**
     * @return array{
     *   period:array{year:int,month:int,start_date:string,end_date:string,label:string,dates:list<array{date:string,day:string,month:string}>},
     *   filter_unit:array{id:int,code:string,name:string}|null,
     *   all_units:bool,
     *   employee_count:int,
     *   chunks:Generator<int,list<array<string,mixed>>>
     * }
     */
    public function exportProjection(
        User $actor,
        int $year,
        int $month,
        ?int $schoolUnitId = null,
        string $search = '',
        ?EmploymentType $employmentType = null,
        int $chunkSize = self::DEFAULT_EXPORT_CHUNK_SIZE,
    ): array {
        Gate::forUser($actor)->authorize(self::ABILITY);

        if ($chunkSize < 1 || $chunkSize > self::MAX_EXPORT_CHUNK_SIZE) {
            throw new InvalidArgumentException('Ukuran chunk export rekap harus antara 1 dan '.self::MAX_EXPORT_CHUNK_SIZE.'.');
        }

        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $authorizedUnit = $this->authorizedUnit($actor, $schoolUnitId);
        $effectiveUnitId = $authorizedUnit?->id ?? $schoolUnitId;
        $filterUnit = $this->filterUnit($authorizedUnit, $effectiveUnitId);
        $employeeIds = $this->employeeQuery($period, $effectiveUnitId, $search, $employmentType)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();

        return [
            'period' => $this->periodProjection($period),
            'filter_unit' => $this->unitProjection($filterUnit),
            'all_units' => $effectiveUnitId === null,
            'employee_count' => $employeeIds->count(),
            'chunks' => $this->exportChunks($employeeIds, $period, $chunkSize),
        ];
    }

    /** @return array<string,mixed>|null */
    public function employeeProjection(User $actor, int $employeeId, int $year, int $month): ?array
    {
        Gate::forUser($actor)->authorize(self::ABILITY);
        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $employees = $this->employeeQuery($period, null, '', null)
            ->whereKey($employeeId)
            ->get([
                'id',
                'employee_number',
                'name',
                'employment_type',
                'joined_at',
                'ended_at',
            ]);

        return $this->projectRows($employees, $period)->first();
    }

    /** @return list<array{id:int,code:string,name:string}> */
    public function availableUnits(User $actor): array
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        if ($actor->isTuUnit()) {
            return [$this->unitProjection($this->tuUnit($actor))];
        }

        return SchoolUnit::query()
            ->ordered()
            ->get(['id', 'code', 'name'])
            ->map(fn (SchoolUnit $unit): array => $this->unitProjection($unit))
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    public function correctionDetail(
        User $actor,
        int $employeeId,
        string $workDate,
        ?int $schoolUnitId = null,
    ): array {
        Gate::forUser($actor)->authorize(self::ABILITY);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $workDate, AttendanceRecapPeriod::TIMEZONE);

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $workDate) {
            abort(404);
        }

        $authorizedUnit = $this->authorizedUnit($actor, $schoolUnitId);
        $effectiveUnitId = $authorizedUnit?->id ?? $schoolUnitId;
        $employee = Employee::query()
            ->whereKey($employeeId)
            ->whereDate('joined_at', '<=', $workDate)
            ->where(function (Builder $query) use ($workDate): void {
                $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $workDate);
            })
            ->when($effectiveUnitId !== null, function (Builder $query) use ($effectiveUnitId, $workDate): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($effectiveUnitId, $workDate): void {
                    $assignmentQuery
                        ->where('school_unit_id', $effectiveUnitId)
                        ->where('is_primary', true)
                        ->whereDate('effective_from', '<=', $workDate)
                        ->where(function (Builder $rangeQuery) use ($workDate): void {
                            $rangeQuery->whereNull('effective_until')
                                ->orWhereDate('effective_until', '>', $workDate);
                        });
                });
            })
            ->firstOrFail();
        $primaryUnit = EmployeeUnit::query()
            ->with('schoolUnit:id,code,name')
            ->where('employee_id', $employee->id)
            ->where('is_primary', true)
            ->whereDate('effective_from', '<=', $workDate)
            ->where(function (Builder $query) use ($workDate): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $workDate);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
        $resolution = $this->targetResolver->resolve($employee, $date);
        $attendances = EmployeeAttendance::query()
            ->with([
                'workShift:id,code,name',
                'schoolUnit:id,code,name',
                'checkInLocation:id,name',
                'checkOutLocation:id,name',
            ])
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->get()
            ->keyBy('occurrence_key');
        $corrections = EmployeeAttendanceSessionCorrection::query()
            ->with('updatedBy:id,name')
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->get()
            ->keyBy('occurrence_key');
        $dailyDecision = EmployeeAttendanceDailyDecision::query()
            ->with('updatedBy:id,name')
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->first();
        $canCorrect = Gate::forUser($actor)->allows(AttendanceCorrectionService::ABILITY);

        return [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'employee_number' => $employee->employee_number,
            ],
            'work_date' => $workDate,
            'primary_unit' => $this->unitProjection($primaryUnit?->schoolUnit),
            'resolution_state' => $resolution->state,
            'can_correct' => $canCorrect,
            'sessions' => collect($resolution->targets)->map(function ($resolvedTarget) use (
                $attendances,
                $corrections,
                $canCorrect,
            ): array {
                $target = $resolvedTarget->target;
                $attendance = $attendances->get($target->occurrenceKey);
                $correction = $corrections->get($target->occurrenceKey);

                return [
                    'occurrence_key' => $target->occurrenceKey,
                    'attendance_source' => $target->attendanceSource->value,
                    'target_origin' => $target->targetOrigin->value,
                    'shift' => [
                        'id' => $target->workShiftId,
                        'code' => $resolvedTarget->workShiftCode,
                        'name' => $resolvedTarget->workShiftName,
                    ],
                    'scheduled_start_at' => $resolvedTarget->scheduledStartAt?->toIso8601String(),
                    'scheduled_end_at' => $resolvedTarget->scheduledEndAt?->toIso8601String(),
                    'has_original_attendance' => $resolvedTarget->hasOriginalAttendanceEvidence,
                    'evidence' => $attendance instanceof EmployeeAttendance
                        ? $this->evidenceProjection($attendance)
                        : null,
                    'administrative_decision' => $correction instanceof EmployeeAttendanceSessionCorrection
                        ? $this->sessionDecisionProjection($correction, $canCorrect)
                        : null,
                ];
            })->values()->all(),
            'daily_decision' => $dailyDecision instanceof EmployeeAttendanceDailyDecision
                ? $this->dailyDecisionProjection($dailyDecision, $canCorrect)
                : null,
        ];
    }

    /**
     * @param  Collection<int,Employee>  $employees
     * @return Collection<int,array<string,mixed>>
     */
    private function projectRows(Collection $employees, AttendanceRecapPeriod $period): Collection
    {
        $employeeIds = $employees
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
        $attendances = $this->attendances($employeeIds, $period);
        $unitAssignments = $this->unitAssignments($employeeIds, $period);
        $groupAssignments = $this->groupAssignments($employeeIds, $period);
        $dailyDecisions = $this->dailyDecisions($employeeIds, $period);
        $sessionCorrections = $this->sessionCorrections($employeeIds, $period);
        $schedules = $this->scheduleResolver->resolveRangeForEmployees(
            $employeeIds,
            $period->startDate,
            $period->endDate,
            loadedEmployees: $employees->keyBy('id'),
            loadedGroupAssignments: $groupAssignments,
            loadedEmployeeUnits: $unitAssignments,
        );

        return $employees->map(function (Employee $employee) use (
            $period,
            $attendances,
            $unitAssignments,
            $groupAssignments,
            $dailyDecisions,
            $sessionCorrections,
            $schedules,
        ): array {
            $employeeAttendances = $attendances->get($employee->id, collect());
            $employeeUnits = $unitAssignments->get($employee->id, collect());
            $employeeGroups = $groupAssignments->get($employee->id, collect());
            $employeeDailyDecisions = $dailyDecisions->get($employee->id, collect());
            $employeeSessionCorrections = $sessionCorrections->get($employee->id, collect());
            $employeeSchedules = $schedules->get($employee->id, collect());
            $primaryUnit = $this->primaryUnitAt($employeeUnits, $period->endDate);
            $cells = collect($period->dates())
                ->mapWithKeys(fn (CarbonImmutable $date): array => [
                    $date->toDateString() => $this->cellProjection(
                        $employee,
                        $date,
                        $employeeAttendances->get($date->toDateString(), collect()),
                        $employeeGroups,
                        $employeeSchedules->get($date->toDateString()),
                        $employeeDailyDecisions->get($date->toDateString()),
                        $employeeSessionCorrections->get($date->toDateString(), collect()),
                    ),
                ])
                ->all();
            $isSatpam = $this->isSatpamOn($employeeGroups, $period->endDate);
            $dailyTotals = $this->dailyTotals($cells);

            return [
                'employee' => [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'name' => $employee->name,
                    'employment_type' => $employee->employment_type->value,
                    'employment_type_label' => $employee->employment_type->label(),
                ],
                'primary_unit' => $this->unitProjection($primaryUnit?->schoolUnit),
                'unit_changed_in_period' => $employeeUnits
                    ->where('is_primary', true)
                    ->pluck('school_unit_id')
                    ->unique()
                    ->count() > 1,
                'is_satpam' => $isSatpam,
                'export_category' => $isSatpam
                    ? self::EXPORT_CATEGORY_SECURITY
                    : self::EXPORT_CATEGORY_GENERAL,
                ...$dailyTotals,
                ...($isSatpam
                    ? $this->reportSessionTotals($cells)
                    : [
                        'report_total_hadir' => $dailyTotals['total_hadir'],
                        'report_total_izin' => $dailyTotals['total_izin'],
                        'report_total_sakit' => $dailyTotals['total_sakit'],
                        'report_total_alfa' => $dailyTotals['total_alfa'],
                        'report_total_late' => $dailyTotals['total_late'],
                    ]),
                'cells' => $cells,
            ];
        })->values();
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Generator<int,list<array<string,mixed>>>
     */
    private function exportChunks(
        Collection $employeeIds,
        AttendanceRecapPeriod $period,
        int $chunkSize,
    ): Generator {
        foreach ($employeeIds->chunk($chunkSize) as $chunkIds) {
            $employeesById = Employee::query()
                ->whereIn('id', $chunkIds)
                ->get()
                ->keyBy('id');
            $employees = $chunkIds
                ->map(fn (int $employeeId): ?Employee => $employeesById->get($employeeId))
                ->filter(fn (?Employee $employee): bool => $employee instanceof Employee)
                ->values();

            yield $this->projectRows($employees, $period)->all();
        }
    }

    /**
     * @return array{year:int,month:int,start_date:string,end_date:string,label:string,dates:list<array{date:string,day:string,month:string}>}
     */
    private function periodProjection(AttendanceRecapPeriod $period): array
    {
        return [
            'year' => $period->year,
            'month' => $period->month,
            'start_date' => $period->startDate->toDateString(),
            'end_date' => $period->endDate->toDateString(),
            'label' => $period->startDate->locale('id')->translatedFormat('d M Y')
                .' – '.$period->endDate->locale('id')->translatedFormat('d M Y'),
            'dates' => collect($period->dates())->map(fn (CarbonImmutable $date): array => [
                'date' => $date->toDateString(),
                'day' => $date->format('d'),
                'month' => $date->locale('id')->translatedFormat('M'),
            ])->all(),
        ];
    }

    /** @return Builder<Employee> */
    private function employeeQuery(
        AttendanceRecapPeriod $period,
        ?int $schoolUnitId,
        string $search,
        ?EmploymentType $employmentType,
    ): Builder {
        return Employee::query()
            ->whereDate('joined_at', '<=', $period->endDate->toDateString())
            ->where(function (Builder $query) use ($period): void {
                $query->whereNull('ended_at')
                    ->orWhereDate('ended_at', '>=', $period->startDate->toDateString());
            })
            ->when($schoolUnitId !== null, function (Builder $query) use ($period, $schoolUnitId): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($period, $schoolUnitId): void {
                    $assignmentQuery
                        ->where('school_unit_id', $schoolUnitId)
                        ->where('is_primary', true)
                        ->whereDate('effective_from', '<=', $period->endDate->toDateString())
                        ->where(function (Builder $rangeQuery) use ($period): void {
                            $rangeQuery->whereNull('effective_until')
                                ->orWhereDate('effective_until', '>', $period->startDate->toDateString());
                        });
                });
            })
            ->when($employmentType !== null, fn (Builder $query): Builder => $query->where('employment_type', $employmentType->value))
            ->when(trim($search) !== '', function (Builder $query) use ($search): void {
                $needle = '%'.trim($search).'%';
                $query->where(function (Builder $searchQuery) use ($needle): void {
                    $searchQuery->where('name', 'like', $needle)
                        ->orWhere('employee_number', 'like', $needle);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @param Builder<Employee> $query */
    private function applyExportCategoryFilter(
        Builder $query,
        AttendanceRecapPeriod $period,
        string $category,
    ): void {
        $method = $category === self::EXPORT_CATEGORY_SECURITY ? 'whereHas' : 'whereDoesntHave';

        $query->{$method}('attendanceGroupAssignments', function (Builder $assignmentQuery) use ($period): void {
            $assignmentQuery
                ->activeOn($period->endDate)
                ->whereHas('attendanceGroup', function (Builder $groupQuery): void {
                    $groupQuery->where('code', self::EXPORT_CATEGORY_SECURITY);
                });
        });
    }

    /** @param Builder<Employee> $employeeQuery */
    private function sessionSlotCount(
        Builder $employeeQuery,
        AttendanceRecapPeriod $period,
        string $category,
    ): int {
        $sessionCounts = EmployeeAttendance::query()
            ->selectRaw('COUNT(*) AS session_count')
            ->whereDate('work_date', '>=', $period->startDate->toDateString())
            ->whereDate('work_date', '<=', $period->endDate->toDateString())
            ->whereIn('employee_id', (clone $employeeQuery)->reorder()->select('employees.id'))
            ->groupBy('employee_id', 'work_date');
        $maximumSessionCount = (int) DB::query()
            ->fromSub($sessionCounts, 'filtered_session_counts')
            ->max('session_count');
        $minimumSessionCount = $category === self::EXPORT_CATEGORY_SECURITY ? 2 : 1;

        return max($minimumSessionCount, $maximumSessionCount);
    }

    private function assertValidExportCategory(string $category): void
    {
        if (! in_array($category, [self::EXPORT_CATEGORY_GENERAL, self::EXPORT_CATEGORY_SECURITY], true)) {
            throw new InvalidArgumentException('Kategori laporan absensi tidak valid.');
        }
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Collection<int,Collection<string,Collection<int,EmployeeAttendance>>>
     */
    private function attendances(Collection $employeeIds, AttendanceRecapPeriod $period): Collection
    {
        return EmployeeAttendance::query()
            ->with(['workShift:id,code,name', 'schoolUnit:id,code,name'])
            ->select([
                'id',
                'employee_id',
                'work_date',
                'occurrence_key',
                'attendance_source',
                'work_shift_id',
                'school_unit_id',
                'scheduled_start_at',
                'scheduled_end_at',
                'late_tolerance_minutes',
                'check_in_at',
                'check_out_at',
            ])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $period->startDate->toDateString())
            ->whereDate('work_date', '<=', $period->endDate->toDateString())
            ->orderBy('scheduled_start_at')
            ->orderBy('occurrence_key')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): Collection => $rows->groupBy(
                fn (EmployeeAttendance $attendance): string => $attendance->work_date->toDateString(),
            ));
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Collection<int,Collection<int,EmployeeUnit>>
     */
    private function unitAssignments(Collection $employeeIds, AttendanceRecapPeriod $period): Collection
    {
        return EmployeeUnit::query()
            ->with('schoolUnit:id,code,name')
            ->select([
                'id',
                'employee_id',
                'school_unit_id',
                'effective_from',
                'effective_until',
                'is_primary',
            ])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $period->endDate->toDateString())
            ->where(function (Builder $query) use ($period): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $period->startDate->toDateString());
            })
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Collection<int,Collection<int,EmployeeAttendanceGroupAssignment>>
     */
    private function groupAssignments(Collection $employeeIds, AttendanceRecapPeriod $period): Collection
    {
        return EmployeeAttendanceGroupAssignment::query()
            ->with('attendanceGroup:id,code,schedule_mode,is_attendance_required,is_active')
            ->select([
                'id',
                'employee_id',
                'attendance_group_id',
                'effective_from',
                'effective_until',
            ])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $period->endDate->toDateString())
            ->where(function (Builder $query) use ($period): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $period->startDate->toDateString());
            })
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Collection<int,Collection<string,EmployeeAttendanceDailyDecision>>
     */
    private function dailyDecisions(Collection $employeeIds, AttendanceRecapPeriod $period): Collection
    {
        return EmployeeAttendanceDailyDecision::query()
            ->select(['id', 'employee_id', 'work_date', 'administrative_status'])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $period->startDate->toDateString())
            ->whereDate('work_date', '<=', $period->endDate->toDateString())
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): Collection => $rows->keyBy(
                fn (EmployeeAttendanceDailyDecision $decision): string => $decision->work_date->toDateString(),
            ));
    }

    /**
     * @param  Collection<int,int>  $employeeIds
     * @return Collection<int,Collection<string,Collection<string,EmployeeAttendanceSessionCorrection>>>
     */
    private function sessionCorrections(Collection $employeeIds, AttendanceRecapPeriod $period): Collection
    {
        return EmployeeAttendanceSessionCorrection::query()
            ->select([
                'id',
                'employee_id',
                'work_date',
                'occurrence_key',
                'administrative_status',
                'scheduled_start_at',
            ])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $period->startDate->toDateString())
            ->whereDate('work_date', '<=', $period->endDate->toDateString())
            ->orderBy('scheduled_start_at')
            ->orderBy('occurrence_key')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): Collection => $rows
                ->groupBy(fn (EmployeeAttendanceSessionCorrection $correction): string => $correction->work_date->toDateString())
                ->map(fn (Collection $dateRows): Collection => $dateRows->keyBy('occurrence_key')));
    }

    /** @param Collection<int,EmployeeUnit> $assignments */
    private function primaryUnitAt(Collection $assignments, CarbonImmutable $date): ?EmployeeUnit
    {
        return $assignments
            ->filter(fn (EmployeeUnit $assignment): bool => $assignment->is_primary
                && $assignment->effective_from->lte($date)
                && ($assignment->effective_until === null || $date->lt($assignment->effective_until)))
            ->sortByDesc('id')
            ->first();
    }

    /**
     * @param  Collection<int,EmployeeAttendance>  $attendances
     * @param  Collection<int,EmployeeAttendanceGroupAssignment>  $groupAssignments
     * @param  array<string,mixed>|null  $schedule
     * @param  Collection<string,EmployeeAttendanceSessionCorrection>  $sessionCorrections
     * @return array<string,mixed>
     */
    private function cellProjection(
        Employee $employee,
        CarbonImmutable $date,
        Collection $attendances,
        Collection $groupAssignments,
        ?array $schedule,
        ?EmployeeAttendanceDailyDecision $dailyDecision,
        Collection $sessionCorrections,
    ): array {
        $correctionsByOccurrence = $sessionCorrections->keyBy('occurrence_key');
        $reportSessionEntries = $this->reportSessionEntries(
            $date,
            $attendances,
            $correctionsByOccurrence,
            $schedule,
            $dailyDecision,
            $this->isShiftEmployeeOn($groupAssignments, $date),
        );
        $reportSessionTotals = $this->sessionEntryTotals($reportSessionEntries);
        $sessionPresence = collect($reportSessionEntries)
            ->filter(fn (array $entry): bool => ($entry['has_actual_attendance'] ?? false) === true)
            ->mapWithKeys(fn (array $entry): array => [
                $entry['occurrence_key'] => $entry['indicator'] === 'H',
            ])
            ->all();
        $sessionLateStatuses = collect($reportSessionEntries)
            ->filter(fn (array $entry): bool => ($entry['has_actual_attendance'] ?? false) === true)
            ->mapWithKeys(fn (array $entry): array => [
                $entry['occurrence_key'] => ($entry['is_late'] ?? false) === true,
            ])
            ->all();
        $sessions = $attendances
            ->map(function (EmployeeAttendance $attendance) use ($correctionsByOccurrence, $sessionPresence, $sessionLateStatuses): array {
                $correction = $correctionsByOccurrence->get($attendance->occurrence_key);

                return [
                    'id' => $attendance->id,
                    'work_date' => $attendance->work_date->toDateString(),
                    'occurrence_key' => $attendance->occurrence_key,
                    'source' => $attendance->attendance_source->value,
                    'shift_name' => $attendance->workShift?->name,
                    'unit_code' => $attendance->schoolUnit === null ? null : (string) $attendance->schoolUnit->getAttribute('code'),
                    'shift' => $attendance->workShift === null ? null : [
                        'id' => $attendance->workShift->id,
                        'code' => (string) $attendance->workShift->getAttribute('code'),
                        'name' => $attendance->workShift->name,
                    ],
                    'unit' => $this->unitProjection($attendance->schoolUnit),
                    'scheduled_start_at' => $attendance->scheduled_start_at->toIso8601String(),
                    'scheduled_end_at' => $attendance->scheduled_end_at->toIso8601String(),
                    'check_in_at' => $attendance->check_in_at?->toIso8601String(),
                    'check_out_at' => $attendance->check_out_at?->toIso8601String(),
                    'is_missing_checkout' => $attendance->check_in_at !== null && $attendance->check_out_at === null,
                    'correction_indicator' => $correction instanceof EmployeeAttendanceSessionCorrection
                        ? $this->sessionCorrectionIndicator($correction)
                        : null,
                    'report_is_present' => (bool) ($sessionPresence[$attendance->occurrence_key] ?? false),
                    'is_late' => (bool) ($sessionLateStatuses[$attendance->occurrence_key] ?? false),
                ];
            })
            ->values()
            ->all();
        $base = [
            'date' => $date->toDateString(),
            'sessions' => $sessions,
            'session_count' => count($sessions),
            'has_missing_checkout' => collect($sessions)->contains('is_missing_checkout', true),
            'session_corrections' => $correctionsByOccurrence
                ->map(fn (EmployeeAttendanceSessionCorrection $correction): array => [
                    'occurrence_key' => $correction->occurrence_key,
                    'indicator' => $this->sessionCorrectionIndicator($correction),
                    'is_present' => $correction->administrative_status === AdministrativeAttendanceStatus::Present,
                    'has_actual_attendance' => $attendances->contains(
                        fn (EmployeeAttendance $attendance): bool => $attendance->occurrence_key === $correction->occurrence_key,
                    ),
                ])
                ->values()
                ->all(),
            'report_session_entries' => $reportSessionEntries,
            'report_display_lines' => collect($reportSessionEntries)->pluck('display_lines')->flatten()->values()->all(),
            'report_session_totals' => $reportSessionTotals,
            'is_late' => collect($reportSessionEntries)->contains('is_late', true),
            'report_hadir_session_count' => $reportSessionTotals['H'],
            'report_izin_session_count' => $reportSessionTotals['I'],
            'report_sakit_session_count' => $reportSessionTotals['S'],
            'report_alfa_session_count' => $reportSessionTotals['A'],
        ];

        if ($date->lt($employee->joined_at) || ($employee->ended_at !== null && $date->gt($employee->ended_at))) {
            $machineStatus = [...$base, ...$this->status('not_employed', '—', 'Di luar masa kerja')];
        } elseif ($sessions !== []) {
            $hasCheckInEvidence = collect($sessions)->contains(fn (array $session): bool => $session['check_in_at'] !== null);
            $machineStatus = $hasCheckInEvidence
                ? [...$base, ...$this->status('present_evidence', 'H', 'Ada bukti attendance')]
                : [...$base, ...$this->status('review', '?', 'Sesi tanpa bukti check-in')];
        } elseif ($this->isShiftEmployeeOn($groupAssignments, $date)) {
            $machineStatus = [...$base, ...$this->status('shift_unresolved', '?', 'Shift wajib belum dapat dipastikan')];
        } elseif (($schedule['is_working_day'] ?? false) === true) {
            $machineStatus = [...$base, ...$this->status('not_checked_in', 'B', 'Belum absen — status sementara')];
        } else {
            $machineStatus = [...$base, ...$this->status('not_scheduled', '—', 'Tidak dijadwalkan')];
        }

        if (! $dailyDecision instanceof EmployeeAttendanceDailyDecision) {
            return [...$machineStatus, 'is_administrative' => false];
        }

        $indicator = match ($dailyDecision->administrative_status->value) {
            'present' => 'H',
            'permitted' => 'I',
            'sick' => 'S',
            'absent' => 'A',
        };

        return [
            ...$machineStatus,
            'machine_status' => $machineStatus['status'],
            'machine_indicator' => $machineStatus['indicator'],
            'machine_label' => $machineStatus['label'],
            'status' => 'administrative_'.$dailyDecision->administrative_status->value,
            'indicator' => $indicator,
            'label' => 'Keputusan admin: '.$dailyDecision->administrative_status->label(),
            'is_administrative' => true,
        ];
    }

    /**
     * @param  Collection<int,EmployeeAttendance>  $attendances
     * @param  Collection<string,EmployeeAttendanceSessionCorrection>  $corrections
     * @param  array<string,mixed>|null  $schedule
     * @return list<array{occurrence_key:string,indicator:?string,display_lines:list<string>,has_actual_attendance:bool,is_virtual_correction:bool,is_administrative:bool,is_late:bool}>
     */
    private function reportSessionEntries(
        CarbonImmutable $date,
        Collection $attendances,
        Collection $corrections,
        ?array $schedule,
        ?EmployeeAttendanceDailyDecision $dailyDecision,
        bool $hasShiftAttendanceRequirement,
    ): array {
        $occurrences = collect();

        foreach ($attendances as $attendance) {
            $occurrences->put($attendance->occurrence_key, [
                'occurrence_key' => $attendance->occurrence_key,
                'attendance' => $attendance,
                'correction' => $corrections->get($attendance->occurrence_key),
                'scheduled_start_at' => $attendance->scheduled_start_at,
            ]);
        }

        foreach ($corrections as $correction) {
            if ($occurrences->has($correction->occurrence_key)) {
                continue;
            }

            $occurrences->put($correction->occurrence_key, [
                'occurrence_key' => $correction->occurrence_key,
                'attendance' => null,
                'correction' => $correction,
                'scheduled_start_at' => $correction->scheduled_start_at,
            ]);
        }

        if (! $hasShiftAttendanceRequirement && ($schedule['is_working_day'] ?? false) === true) {
            $occurrenceKey = EmployeeAttendance::regularOccurrenceKey($date);

            if (! $occurrences->has($occurrenceKey)) {
                $occurrences->put($occurrenceKey, [
                    'occurrence_key' => $occurrenceKey,
                    'attendance' => null,
                    'correction' => null,
                    'scheduled_start_at' => $schedule['scheduled_start_at'] ?? null,
                ]);
            }
        }

        $entries = $occurrences
            ->sortBy(fn (array $occurrence): string => sprintf(
                '%s|%s',
                $occurrence['scheduled_start_at'] instanceof CarbonInterface
                    ? $occurrence['scheduled_start_at']->toIso8601String()
                    : '9999-12-31T23:59:59+00:00',
                $occurrence['occurrence_key'],
            ))
            ->map(function (array $occurrence): array {
                $attendance = $occurrence['attendance'];
                $correction = $occurrence['correction'];
                $status = $correction instanceof EmployeeAttendanceSessionCorrection
                    ? $correction->administrative_status
                    : ($attendance instanceof EmployeeAttendance && $attendance->check_in_at !== null
                        ? AdministrativeAttendanceStatus::Present
                        : null);
                $indicator = $status instanceof AdministrativeAttendanceStatus
                    ? $this->administrativeIndicator($status)
                    : ($attendance instanceof EmployeeAttendance ? '?' : 'B');

                return [
                    'occurrence_key' => $occurrence['occurrence_key'],
                    'indicator' => $indicator,
                    'display_lines' => $this->sessionDisplayLines($indicator, $attendance),
                    'has_actual_attendance' => $attendance instanceof EmployeeAttendance,
                    'is_virtual_correction' => $correction instanceof EmployeeAttendanceSessionCorrection
                        && ! $attendance instanceof EmployeeAttendance,
                    'is_administrative' => false,
                    'is_late' => $indicator === 'H' && $this->attendanceIsLate($attendance),
                ];
            })
            ->values();

        if ($dailyDecision instanceof EmployeeAttendanceDailyDecision
            && $dailyDecision->administrative_status !== AdministrativeAttendanceStatus::Present) {
            $indicator = $this->administrativeIndicator($dailyDecision->administrative_status);

            if ($entries->isEmpty()) {
                $entries->push($this->administrativeSessionEntry($date, $indicator));
            } else {
                $entries = $entries->map(fn (array $entry): array => [
                    ...$entry,
                    'indicator' => $indicator,
                    'display_lines' => [$this->indicatorLabel($indicator)],
                    'is_administrative' => true,
                    'is_late' => false,
                ]);
            }
        }

        if ($dailyDecision instanceof EmployeeAttendanceDailyDecision
            && $dailyDecision->administrative_status === AdministrativeAttendanceStatus::Present
            && ! $entries->contains(fn (array $entry): bool => $entry['indicator'] === 'H')) {
            $entries->push($this->administrativeSessionEntry($date, 'H'));
        }

        return $entries->all();
    }

    /**
     * @param  list<array{indicator:?string}>  $entries
     * @return array{H:int,I:int,S:int,A:int}
     */
    private function sessionEntryTotals(array $entries): array
    {
        $totals = ['H' => 0, 'I' => 0, 'S' => 0, 'A' => 0];

        foreach ($entries as $entry) {
            $indicator = $entry['indicator'];

            if (is_string($indicator) && array_key_exists($indicator, $totals)) {
                $totals[$indicator]++;
            }
        }

        return $totals;
    }

    /** @return list<string> */
    private function sessionDisplayLines(?string $indicator, ?EmployeeAttendance $attendance): array
    {
        if (in_array($indicator, ['I', 'S', 'A'], true)) {
            return [$this->indicatorLabel($indicator)];
        }

        if (in_array($indicator, ['B', '?'], true)) {
            return [$indicator];
        }

        if ($attendance instanceof EmployeeAttendance) {
            return [
                $this->reportTime($attendance->check_in_at),
                $this->reportTime($attendance->check_out_at),
            ];
        }

        return $indicator === 'H' ? ['HADIR'] : [];
    }

    /** @return array{occurrence_key:string,indicator:string,display_lines:list<string>,has_actual_attendance:bool,is_virtual_correction:bool,is_administrative:bool,is_late:bool} */
    private function administrativeSessionEntry(CarbonImmutable $date, string $indicator): array
    {
        return [
            'occurrence_key' => 'daily:'.$date->toDateString().':'.$indicator,
            'indicator' => $indicator,
            'display_lines' => [$this->indicatorLabel($indicator)],
            'has_actual_attendance' => false,
            'is_virtual_correction' => false,
            'is_administrative' => true,
            'is_late' => false,
        ];
    }

    private function attendanceIsLate(mixed $attendance): bool
    {
        if (! $attendance instanceof EmployeeAttendance || $attendance->check_in_at === null) {
            return false;
        }

        $lateThreshold = $attendance->scheduled_start_at->addMinutes($attendance->late_tolerance_minutes);

        return $attendance->check_in_at->gt($lateThreshold);
    }

    private function reportTime(?CarbonInterface $value): string
    {
        return $value?->setTimezone(AttendanceRecapPeriod::TIMEZONE)->format('H:i') ?? '-';
    }

    private function administrativeIndicator(AdministrativeAttendanceStatus $status): string
    {
        return match ($status) {
            AdministrativeAttendanceStatus::Present => 'H',
            AdministrativeAttendanceStatus::Permitted => 'I',
            AdministrativeAttendanceStatus::Sick => 'S',
            AdministrativeAttendanceStatus::Absent => 'A',
        };
    }

    private function indicatorLabel(string $indicator): string
    {
        return match ($indicator) {
            'H' => 'HADIR',
            'I' => 'IZIN',
            'S' => 'SAKIT',
            'A' => 'ALFA',
            default => $indicator,
        };
    }

    private function sessionCorrectionIndicator(EmployeeAttendanceSessionCorrection $correction): string
    {
        return $this->administrativeIndicator($correction->administrative_status);
    }

    /**
     * @param  array<string,array<string,mixed>>  $cells
     * @return array{report_total_hadir:int,report_total_izin:int,report_total_sakit:int,report_total_alfa:int,report_total_late:int}
     */
    private function reportSessionTotals(array $cells): array
    {
        return [
            'report_total_hadir' => (int) collect($cells)->sum('report_session_totals.H'),
            'report_total_izin' => (int) collect($cells)->sum('report_session_totals.I'),
            'report_total_sakit' => (int) collect($cells)->sum('report_session_totals.S'),
            'report_total_alfa' => (int) collect($cells)->sum('report_session_totals.A'),
            'report_total_late' => (int) collect($cells)
                ->pluck('report_session_entries')
                ->flatten(1)
                ->where('is_late', true)
                ->count(),
        ];
    }

    /** @return array<string,mixed> */
    private function evidenceProjection(EmployeeAttendance $attendance): array
    {
        return [
            'attendance_id' => $attendance->id,
            'check_in_at' => $attendance->check_in_at?->toIso8601String(),
            'check_out_at' => $attendance->check_out_at?->toIso8601String(),
            'check_in' => [
                'location_name' => $attendance->checkInLocation?->name,
                'latitude' => $attendance->check_in_latitude,
                'longitude' => $attendance->check_in_longitude,
                'accuracy_meters' => $attendance->check_in_accuracy_meters,
                'distance_meters' => $attendance->check_in_distance_meters,
                'selfie_available' => $attendance->check_in_selfie_path !== null && $attendance->check_in_selfie_deleted_at === null,
                'selfie_deleted' => $attendance->check_in_selfie_deleted_at !== null,
            ],
            'check_out' => [
                'location_name' => $attendance->checkOutLocation?->name,
                'latitude' => $attendance->check_out_latitude,
                'longitude' => $attendance->check_out_longitude,
                'accuracy_meters' => $attendance->check_out_accuracy_meters,
                'distance_meters' => $attendance->check_out_distance_meters,
                'selfie_available' => $attendance->check_out_selfie_path !== null && $attendance->check_out_selfie_deleted_at === null,
                'selfie_deleted' => $attendance->check_out_selfie_deleted_at !== null,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function sessionDecisionProjection(
        EmployeeAttendanceSessionCorrection $correction,
        bool $includeToken,
    ): array {
        return [
            'status' => $correction->administrative_status->value,
            'status_label' => $correction->administrative_status->label(),
            'reason' => $correction->reason,
            'updated_by' => $correction->updatedBy?->name,
            'updated_at' => $correction->updated_at?->toIso8601String(),
            'decision_token' => $includeToken ? $this->correctionService->decisionToken($correction) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function dailyDecisionProjection(
        EmployeeAttendanceDailyDecision $decision,
        bool $includeToken,
    ): array {
        return [
            'status' => $decision->administrative_status->value,
            'status_label' => $decision->administrative_status->label(),
            'reason' => $decision->reason,
            'updated_by' => $decision->updatedBy?->name,
            'updated_at' => $decision->updated_at?->toIso8601String(),
            'decision_token' => $includeToken ? $this->correctionService->decisionToken($decision) : null,
        ];
    }

    /**
     * @param  array<string,array<string,mixed>>  $cells
     * @return array{total_hadir:int,total_izin:int,total_sakit:int,total_alfa:int,total_late:int}
     */
    private function dailyTotals(array $cells): array
    {
        $totals = [
            'total_hadir' => 0,
            'total_izin' => 0,
            'total_sakit' => 0,
            'total_alfa' => 0,
            'total_late' => 0,
        ];

        foreach ($cells as $cell) {
            $key = match ($cell['indicator'] ?? null) {
                'H' => 'total_hadir',
                'I' => 'total_izin',
                'S' => 'total_sakit',
                'A' => 'total_alfa',
                default => null,
            };

            if ($key !== null) {
                $totals[$key]++;
            }

            if (($cell['is_late'] ?? false) === true) {
                $totals['total_late']++;
            }
        }

        return $totals;
    }

    /** @param Collection<int,EmployeeAttendanceGroupAssignment> $assignments */
    private function isSatpamOn(Collection $assignments, CarbonImmutable $date): bool
    {
        return $assignments->contains(function (EmployeeAttendanceGroupAssignment $assignment) use ($date): bool {
            return $assignment->effective_from->lte($date)
                && ($assignment->effective_until === null || $date->lt($assignment->effective_until))
                && $assignment->attendanceGroup?->code === self::EXPORT_CATEGORY_SECURITY;
        });
    }

    /** @param Collection<int,EmployeeAttendanceGroupAssignment> $assignments */
    private function isShiftEmployeeOn(Collection $assignments, CarbonImmutable $date): bool
    {
        return $assignments->contains(function (EmployeeAttendanceGroupAssignment $assignment) use ($date): bool {
            $group = $assignment->attendanceGroup;

            return $assignment->effective_from->lte($date)
                && ($assignment->effective_until === null || $date->lt($assignment->effective_until))
                && $group !== null
                && $group->is_active
                && $group->is_attendance_required
                && $group->schedule_mode === AttendanceScheduleMode::Shift;
        });
    }

    /** @return array{status:string,indicator:string,label:string} */
    private function status(string $status, string $indicator, string $label): array
    {
        return compact('status', 'indicator', 'label');
    }

    private function filterUnit(?SchoolUnit $authorizedUnit, ?int $effectiveUnitId): ?SchoolUnit
    {
        if ($authorizedUnit instanceof SchoolUnit) {
            return $authorizedUnit;
        }

        if ($effectiveUnitId === null) {
            return null;
        }

        return SchoolUnit::query()->find($effectiveUnitId);
    }

    private function authorizedUnit(User $actor, ?int $requestedUnitId): ?SchoolUnit
    {
        if (! $actor->isTuUnit()) {
            return null;
        }

        $unit = $this->tuUnit($actor);

        if ($requestedUnitId !== null && $requestedUnitId !== $unit->id) {
            throw new AuthorizationException('TU Unit tidak dapat mengakses rekap unit lain.');
        }

        return $unit;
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
}
