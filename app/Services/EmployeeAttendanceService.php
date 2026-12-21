<?php

namespace App\Services;

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\AttendanceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class EmployeeAttendanceService
{
    /**
     * Attendance writes lock in this order: actor, employee, schedule/group/unit/shift
     * context, existing employee attendance rows, then eligible locations. The locked
     * employee row serializes competing requests before any selfie is persisted.
     */
    public function __construct(
        private readonly EmployeeAccessService $employeeAccessService,
        private readonly EmployeeScheduleResolver $scheduleResolver,
        private readonly AttendanceGpsValidationService $gpsValidationService,
    ) {}

    public function resolveEligibilityContext(User $actor, ?int $selectedShiftId = null): AttendanceContext
    {
        $now = $this->now();

        return DB::transaction(function () use ($actor, $selectedShiftId, $now): AttendanceContext {
            $employee = $this->lockActorAndEmployee($actor, $now);

            return $this->resolveLockedContext($employee, $selectedShiftId, $now);
        });
    }

    /**
     * Read-only projection for the employee PWA. It intentionally excludes GPS
     * coordinates and private selfie metadata.
     *
     * @return array<string, mixed>
     */
    public function overview(User $actor): array
    {
        $now = $this->now();
        $employee = $this->employeeForRead($actor, $now);
        $today = $now->startOfDay();
        $isShiftEmployee = $this->hasShiftGroupOn($employee, $today, false);
        $allowedShiftState = $isShiftEmployee ? $this->allowedShiftConfigurationState($employee, $now) : 'ready';
        $attendances = EmployeeAttendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $today->subDay()->toDateString())
            ->whereDate('work_date', '<=', $today->addDay()->toDateString())
            ->orderByDesc('scheduled_start_at')
            ->orderByDesc('id')
            ->get();
        $operationalAttendance = $attendances->first(function (EmployeeAttendance $attendance) use ($now): bool {
            return $attendance->check_in_at !== null
                && $attendance->check_out_at === null
                && $now->lte($attendance->scheduled_end_at->addMinutes($this->checkOutDeadlineMinutes()));
        });
        $expiredAttendance = $attendances->first(function (EmployeeAttendance $attendance) use ($now): bool {
            return $attendance->check_in_at !== null
                && $attendance->check_out_at === null
                && $now->gt($attendance->scheduled_end_at->addMinutes($this->checkOutDeadlineMinutes()));
        });

        if ($operationalAttendance instanceof EmployeeAttendance) {
            $checkoutOpen = $now->gte($operationalAttendance->scheduled_end_at);
            $shiftOptions = $isShiftEmployee && $allowedShiftState !== 'migration_required'
                ? $this->shiftDisplayProjections($employee, $now, $attendances)
                : [];

            return [
                'server_now' => $now->toIso8601String(),
                'mode' => $isShiftEmployee ? 'shift' : 'regular',
                'schedule' => $this->attendanceScheduleProjection($operationalAttendance),
                'attendance' => $this->attendanceProjection($operationalAttendance),
                'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($expiredAttendance)
                    : null,
                'eligible_shifts' => [],
                'shift_options' => $shiftOptions,
                'action' => $checkoutOpen ? 'check_out' : null,
                'status' => $checkoutOpen
                    ? $this->status('checkout_open', 'Waktunya Check-out', 'Window check-out sudah dibuka.')
                    : $this->status('checked_in', 'Sudah Check-in', 'Check-out dibuka saat jadwal kerja berakhir.'),
                'shift_configuration_notice' => $allowedShiftState === 'migration_required'
                    ? 'Konfigurasi shift yang diizinkan belum tersedia. Migration konfigurasi harus dijalankan sebelum fitur shift digunakan.'
                    : null,
            ];
        }

        if ($isShiftEmployee) {
            $shiftOptions = $allowedShiftState === 'migration_required'
                ? []
                : $this->shiftDisplayProjections($employee, $now, $attendances);
            $eligibleShifts = $allowedShiftState === 'migration_required'
                ? []
                : $this->eligibleShiftProjections($employee, $now, $attendances);
            $hasSelectableShift = collect($shiftOptions)
                ->contains(fn (array $option): bool => ($option['selectable'] ?? false) === true);
            $todayAttendance = $attendances->first(
                fn (EmployeeAttendance $attendance): bool => $attendance->work_date->isSameDay($today)
            );

            return [
                'server_now' => $now->toIso8601String(),
                'mode' => 'shift',
                'schedule' => $todayAttendance instanceof EmployeeAttendance
                    ? $this->attendanceScheduleProjection($todayAttendance)
                    : null,
                'attendance' => $todayAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($todayAttendance)
                    : null,
                'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($expiredAttendance)
                    : null,
                'eligible_shifts' => $eligibleShifts,
                'shift_options' => $shiftOptions,
                'action' => $hasSelectableShift ? 'check_in' : null,
                'status' => $this->shiftAvailabilityStatus($allowedShiftState, $eligibleShifts, $shiftOptions),
                'shift_configuration_notice' => $allowedShiftState === 'migration_required'
                    ? 'Konfigurasi shift yang diizinkan belum tersedia. Migration konfigurasi harus dijalankan sebelum fitur shift digunakan.'
                    : null,
            ];
        }

        return $this->regularOverview($employee, $now, $attendances, $expiredAttendance);
    }

    public function checkIn(
        User $actor,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
        ?UploadedFile $selfie,
        ?int $selectedShiftId = null,
    ): EmployeeAttendance {
        $preparedSelfie = $this->prepareSelfie($selfie);
        $now = $this->now();
        $storedSelfie = null;

        try {
            return DB::transaction(function () use (
                $actor,
                $latitude,
                $longitude,
                $accuracyMeters,
                $selectedShiftId,
                $preparedSelfie,
                $now,
                &$storedSelfie,
            ): EmployeeAttendance {
                $employee = $this->lockActorAndEmployee($actor, $now);
                $context = $this->resolveLockedContext($employee, $selectedShiftId, $now);
                $attendances = $this->lockEmployeeAttendances($employee);

                if ($attendances->contains('occurrence_key', $context->occurrenceKey)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Sesi absensi untuk occurrence ini sudah tercatat.',
                    ]);
                }

                $this->assertNoBlockingOpenSession($attendances, $now);
                $this->assertNoOverlappingSession($attendances, $context);

                $gps = $this->validateGpsForEmployee(
                    $employee,
                    $context->workDate,
                    $latitude,
                    $longitude,
                    $accuracyMeters,
                    $context->source === AttendanceSource::SelectedShift
                        ? $context->schoolUnitId
                        : null,
                );
                $storedSelfie = $this->storeSelfie($preparedSelfie, $employee, 'check-in', $now);

                return EmployeeAttendance::query()->create([
                    'employee_id' => $employee->id,
                    'work_date' => $context->workDate->toDateString(),
                    'occurrence_key' => $context->occurrenceKey,
                    'attendance_source' => $context->source,
                    'work_shift_id' => $context->workShiftId,
                    'school_unit_id' => $context->schoolUnitId,
                    'scheduled_start_at' => $context->scheduledStartAt,
                    'scheduled_end_at' => $context->scheduledEndAt,
                    'late_tolerance_minutes' => $context->lateToleranceMinutes,
                    'check_in_at' => $now,
                    'check_in_location_id' => $gps['location']->id,
                    'check_in_latitude' => $latitude,
                    'check_in_longitude' => $longitude,
                    'check_in_accuracy_meters' => $gps['accuracy_meters'],
                    'check_in_distance_meters' => $gps['distance_meters'],
                    'check_in_selfie_disk' => $storedSelfie['disk'],
                    'check_in_selfie_path' => $storedSelfie['path'],
                    'check_in_selfie_mime_type' => $storedSelfie['mime_type'],
                    'check_in_selfie_size_bytes' => $storedSelfie['size_bytes'],
                    'check_in_selfie_captured_at' => $now,
                ]);
            });
        } catch (Throwable $exception) {
            $this->cleanupStoredSelfie($storedSelfie);

            throw $exception;
        }
    }

    public function checkOut(
        User $actor,
        int $attendanceId,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
        ?UploadedFile $selfie,
    ): EmployeeAttendance {
        $preparedSelfie = $this->prepareSelfie($selfie);
        $now = $this->now();
        $storedSelfie = null;

        try {
            return DB::transaction(function () use (
                $actor,
                $attendanceId,
                $latitude,
                $longitude,
                $accuracyMeters,
                $preparedSelfie,
                $now,
                &$storedSelfie,
            ): EmployeeAttendance {
                $employee = $this->lockActorAndEmployee($actor, $now);
                $attendances = $this->lockEmployeeAttendances($employee);
                $attendance = $attendances->firstWhere('id', $attendanceId);

                if (! $attendance instanceof EmployeeAttendance) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Sesi absensi tidak ditemukan untuk pegawai ini.',
                    ]);
                }

                if ($attendance->check_in_at === null) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Sesi belum memiliki check-in asli.',
                    ]);
                }

                if ($attendance->check_out_at !== null) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Check-out untuk sesi ini sudah tercatat.',
                    ]);
                }

                $deadline = $attendance->scheduled_end_at->addMinutes($this->checkOutDeadlineMinutes());

                if ($now->lt($attendance->scheduled_end_at)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Check-out belum dibuka sebelum jadwal selesai.',
                    ]);
                }

                if ($now->gt($deadline)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Batas waktu check-out normal telah berakhir.',
                    ]);
                }

                $gps = $this->validateGpsForCheckOut(
                    $employee,
                    $attendance,
                    $latitude,
                    $longitude,
                    $accuracyMeters,
                );
                $storedSelfie = $this->storeSelfie($preparedSelfie, $employee, 'check-out', $now);

                $attendance->update([
                    'check_out_at' => $now,
                    'check_out_location_id' => $gps['location']->id,
                    'check_out_latitude' => $latitude,
                    'check_out_longitude' => $longitude,
                    'check_out_accuracy_meters' => $gps['accuracy_meters'],
                    'check_out_distance_meters' => $gps['distance_meters'],
                    'check_out_selfie_disk' => $storedSelfie['disk'],
                    'check_out_selfie_path' => $storedSelfie['path'],
                    'check_out_selfie_mime_type' => $storedSelfie['mime_type'],
                    'check_out_selfie_size_bytes' => $storedSelfie['size_bytes'],
                    'check_out_selfie_captured_at' => $now,
                ]);

                return $attendance->refresh();
            });
        } catch (Throwable $exception) {
            $this->cleanupStoredSelfie($storedSelfie);

            throw $exception;
        }
    }

    private function lockActorAndEmployee(User $actor, CarbonImmutable $now): Employee
    {
        $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->first();

        if (! $lockedActor instanceof User || ! $lockedActor->isEmployee()) {
            throw ValidationException::withMessages([
                'attendance' => 'Akses absensi hanya tersedia untuk akun pegawai aktif.',
            ]);
        }

        $employee = Employee::query()
            ->where('user_id', $lockedActor->id)
            ->lockForUpdate()
            ->first();
        $lockedActor->setRelation('employee', $employee);
        $denialMessage = $this->employeeAccessService->denialMessage($lockedActor, $now);

        if (! $employee instanceof Employee || $denialMessage !== null) {
            throw ValidationException::withMessages([
                'attendance' => $denialMessage ?? 'Akun tidak terhubung dengan data pegawai.',
            ]);
        }

        return $employee;
    }

    private function resolveLockedContext(
        Employee $employee,
        ?int $selectedShiftId,
        CarbonImmutable $now,
    ): AttendanceContext {
        return $selectedShiftId === null
            ? $this->resolveRegularContext($employee, $now)
            : $this->resolveSelectedShiftContext($employee, $selectedShiftId, $now);
    }

    private function resolveRegularContext(Employee $employee, CarbonImmutable $now): AttendanceContext
    {
        if ($this->hasShiftGroupOn($employee, $now->startOfDay())) {
            throw ValidationException::withMessages([
                'shift' => 'Pegawai kelompok shift wajib memilih shift yang tersedia.',
            ]);
        }

        $candidates = $this->scheduleResolver
            ->candidatesForTimestamp($employee, $now, $this->checkInEarlyMinutes())
            ->filter(function (array $occurrence) use ($now): bool {
                $start = $occurrence['scheduled_start_at'];
                $end = $occurrence['scheduled_end_at'];

                return $now->gte($start->subMinutes($this->checkInEarlyMinutes()))
                    && $now->lt($end);
            })
            ->values();

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'attendance' => 'Tidak ada jadwal efektif yang sedang membuka check-in.',
            ]);
        }

        if ($candidates->count() > 1) {
            throw ValidationException::withMessages([
                'attendance' => 'Ditemukan lebih dari satu jadwal check-in yang berlaku.',
            ]);
        }

        $occurrence = $candidates->first();
        $workDate = CarbonImmutable::parse($occurrence['work_date'], $this->timezone())->startOfDay();

        if ($this->hasShiftGroupOn($employee, $workDate)) {
            throw ValidationException::withMessages([
                'shift' => 'Pegawai kelompok shift tidak menggunakan jadwal reguler.',
            ]);
        }

        return new AttendanceContext(
            employee: $employee,
            source: AttendanceSource::RegularSchedule,
            workDate: $workDate,
            occurrenceKey: EmployeeAttendance::regularOccurrenceKey($workDate),
            workShiftId: $occurrence['work_shift_id'],
            schoolUnitId: $occurrence['school_unit_id'],
            scheduledStartAt: $occurrence['scheduled_start_at'],
            scheduledEndAt: $occurrence['scheduled_end_at'],
            lateToleranceMinutes: $this->regularToleranceMinutes($occurrence),
        );
    }

    private function resolveSelectedShiftContext(
        Employee $employee,
        int $selectedShiftId,
        CarbonImmutable $now,
    ): AttendanceContext {
        $shift = WorkShift::query()->whereKey($selectedShiftId)->lockForUpdate()->first();

        if (! $shift instanceof WorkShift || ! $shift->is_active) {
            throw ValidationException::withMessages([
                'shift' => 'Shift yang dipilih tidak valid atau tidak aktif.',
            ]);
        }

        $evaluation = $this->selectedShiftCandidateEvaluation($employee, $shift, $now, true);
        $candidates = $evaluation['contexts'];

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'shift' => match ($evaluation['rejection']) {
                    'unit_mismatch' => 'Shift tidak tersedia untuk unit tugas pegawai yang aktif.',
                    'outside_window' => 'Shift berada di luar window check-in saat ini.',
                    default => 'Shift tidak diizinkan untuk kelompok absensi pegawai.',
                },
            ]);
        }

        if ($candidates->count() > 1) {
            throw ValidationException::withMessages([
                'shift' => 'Tanggal kerja shift bersifat ambigu untuk waktu server saat ini.',
            ]);
        }

        return $candidates->first();
    }

    /** @return Collection<int, AttendanceContext> */
    private function selectedShiftCandidates(
        Employee $employee,
        WorkShift $shift,
        CarbonImmutable $now,
        bool $lock,
    ): Collection {
        return $this->selectedShiftCandidateEvaluation($employee, $shift, $now, $lock)['contexts'];
    }

    /**
     * Single eligibility path for selected shifts so the PWA projection and the
     * backend write path cannot drift apart.
     *
     * @return array{contexts: Collection<int, AttendanceContext>, rejection: ?string}
     */
    private function selectedShiftCandidateEvaluation(
        Employee $employee,
        WorkShift $shift,
        CarbonImmutable $now,
        bool $lock,
    ): array {
        $rejections = [];

        $today = $now->startOfDay();
        $activeUnitIdsToday = $this->activeUnitIds($employee, $today, $lock);

        $contexts = collect([-1, 0, 1])->map(function (int $offset) use ($employee, $shift, $now, $lock, &$rejections, $activeUnitIdsToday): ?AttendanceContext {
            $workDate = $now->startOfDay()->addDays($offset);
            $allowedShiftIds = $this->allowedShiftIdsOn($employee, $workDate, $lock);

            if ($allowedShiftIds === [] || ! in_array($shift->id, $allowedShiftIds, true)) {
                $rejections[] = 'not_allowed';

                return null;
            }

            $unitIds = $this->activeUnitIds($employee, $workDate, $lock);

            if ($unitIds === [] || ($shift->school_unit_id !== null && ! in_array($shift->school_unit_id, $unitIds, true))) {
                $rejections[] = 'unit_mismatch';

                return null;
            }

            if ($shift->school_unit_id !== null && ! in_array($shift->school_unit_id, $activeUnitIdsToday, true)) {
                $rejections[] = 'unit_inactive';

                return null;
            }

            $scheduledStart = CarbonImmutable::parse($workDate->toDateString().' '.$shift->start_time, $this->timezone());
            $scheduledEnd = CarbonImmutable::parse($workDate->toDateString().' '.$shift->end_time, $this->timezone());

            if ($shift->ends_next_day) {
                $scheduledEnd = $scheduledEnd->addDay();
            }

            if ($now->lt($scheduledStart->subMinutes($this->checkInEarlyMinutes())) || $now->gte($scheduledEnd)) {
                $rejections[] = 'outside_window';

                return null;
            }

            return new AttendanceContext(
                employee: $employee,
                source: AttendanceSource::SelectedShift,
                workDate: $workDate,
                occurrenceKey: EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
                workShiftId: $shift->id,
                schoolUnitId: $shift->school_unit_id,
                scheduledStartAt: $scheduledStart,
                scheduledEndAt: $scheduledEnd,
                lateToleranceMinutes: $this->selectedShiftToleranceMinutes($shift),
            );
        })->filter()->values();

        $rejection = match (true) {
            in_array('unit_mismatch', $rejections, true) => 'unit_mismatch',
            in_array('unit_inactive', $rejections, true) => 'unit_mismatch',
            in_array('outside_window', $rejections, true) => 'outside_window',
            in_array('not_allowed', $rejections, true) => 'not_allowed',
            default => null,
        };

        return [
            'contexts' => $contexts,
            'rejection' => $rejection,
        ];
    }

    private function hasShiftGroupOn(Employee $employee, CarbonImmutable $workDate, bool $lock = true): bool
    {
        return $this->shiftGroupIdsOn($employee, $workDate, $lock) !== [];
    }

    private function allowedShiftConfigurationState(Employee $employee, CarbonImmutable $now): string
    {
        $groupIds = collect([-1, 0, 1])
            ->flatMap(fn (int $offset): array => $this->shiftGroupIdsOn($employee, $now->startOfDay()->addDays($offset), false))
            ->unique()
            ->values();

        if ($groupIds->isEmpty()) {
            return 'not_shift';
        }

        if (! Schema::hasTable('attendance_group_allowed_shifts')) {
            return 'migration_required';
        }

        $allowedShiftIds = $this->allowedShiftIdsOverWindow($employee, $now, false);

        if ($allowedShiftIds === []) {
            return 'unconfigured';
        }

        $activeShiftIds = WorkShift::query()
            ->active()
            ->whereIn('id', $allowedShiftIds)
            ->pluck('id')
            ->map(fn (mixed $shiftId): int => (int) $shiftId)
            ->values()
            ->all();

        if ($activeShiftIds === []) {
            return 'inactive';
        }

        $unitIds = collect([-1, 0, 1])
            ->flatMap(fn (int $offset): array => $this->activeUnitIds($employee, $now->startOfDay()->addDays($offset), false))
            ->unique()
            ->values()
            ->all();

        if ($unitIds === []) {
            return 'unit_mismatch';
        }

        $hasUnitMatchedShift = WorkShift::query()
            ->active()
            ->whereIn('id', $activeShiftIds)
            ->where(function ($query) use ($unitIds): void {
                $query->whereNull('school_unit_id')->orWhereIn('school_unit_id', $unitIds);
            })
            ->exists();

        return $hasUnitMatchedShift ? 'ready' : 'unit_mismatch';
    }

    /** @return list<int> */
    private function allowedShiftIdsOverWindow(Employee $employee, CarbonImmutable $now, bool $lock = false): array
    {
        return collect([-1, 0, 1])
            ->flatMap(fn (int $offset): array => $this->allowedShiftIdsOn($employee, $now->startOfDay()->addDays($offset), $lock))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Authoritative allow-list for a shift employee on a work date.
     *
     * @return list<int>
     */
    private function allowedShiftIdsOn(Employee $employee, CarbonImmutable $workDate, bool $lock = true): array
    {
        $groupIds = $this->shiftGroupIdsOn($employee, $workDate, $lock);

        if ($groupIds === []) {
            return [];
        }

        if (! Schema::hasTable('attendance_group_allowed_shifts')) {
            throw ValidationException::withMessages([
                'shift' => 'Konfigurasi shift yang diizinkan belum tersedia. Migration konfigurasi harus dijalankan terlebih dahulu.',
            ]);
        }

        $query = DB::table('attendance_group_allowed_shifts')
            ->whereIn('attendance_group_id', $groupIds)
            ->orderBy('work_shift_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $shiftIds = $query->pluck('work_shift_id')
            ->map(fn (mixed $shiftId): int => (int) $shiftId)
            ->unique()
            ->values()
            ->all();

        return array_values($shiftIds);
    }

    /**
     * Presentation order for allowed shifts on one effective work date.
     *
     * @return array<int, array{group_priority: int, sort_order: int, work_shift_id: int}>
     */
    private function allowedShiftDisplayOrderOn(Employee $employee, CarbonImmutable $workDate): array
    {
        $groupIds = $this->shiftGroupIdsOn($employee, $workDate, false);

        if ($groupIds === []) {
            return [];
        }

        $groupPriorities = array_flip($groupIds);
        $rows = DB::table('attendance_group_allowed_shifts')
            ->whereIn('attendance_group_id', $groupIds)
            ->get(['attendance_group_id', 'work_shift_id', 'sort_order'])
            ->sortBy(fn (object $row): array => [
                $groupPriorities[(int) $row->attendance_group_id] ?? PHP_INT_MAX,
                (int) $row->sort_order,
                (int) $row->work_shift_id,
            ]);
        $displayOrder = [];

        foreach ($rows as $row) {
            $shiftId = (int) $row->work_shift_id;

            if (isset($displayOrder[$shiftId])) {
                continue;
            }

            $displayOrder[$shiftId] = [
                'group_priority' => $groupPriorities[(int) $row->attendance_group_id] ?? PHP_INT_MAX,
                'sort_order' => (int) $row->sort_order,
                'work_shift_id' => $shiftId,
            ];
        }

        return $displayOrder;
    }

    /** @return list<int> */
    private function shiftGroupIdsOn(Employee $employee, CarbonImmutable $workDate, bool $lock = true): array
    {
        $query = EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $employee->id)
            ->activeOn($workDate)
            ->whereHas('attendanceGroup', function ($query): void {
                $query
                    ->where('is_active', true)
                    ->where('is_attendance_required', true)
                    ->where('schedule_mode', AttendanceScheduleMode::Shift->value);
            })
            ->orderBy('attendance_group_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->pluck('attendance_group_id')
            ->map(fn (mixed $groupId): int => (int) $groupId)
            ->unique()
            ->values()
            ->all();
    }

    /** @param array<string, mixed> $occurrence */
    private function regularToleranceMinutes(array $occurrence): int
    {
        return $this->resolvedRegularToleranceMinutes($occurrence['late_tolerance_minutes'] ?? null);
    }

    /** @return EloquentCollection<int, EmployeeAttendance> */
    private function lockEmployeeAttendances(Employee $employee): EloquentCollection
    {
        return EmployeeAttendance::query()
            ->where('employee_id', $employee->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param EloquentCollection<int, EmployeeAttendance> $attendances */
    private function hasBlockingOpenSession(EloquentCollection $attendances, CarbonImmutable $now): bool
    {
        return $attendances->contains(function (EmployeeAttendance $attendance) use ($now): bool {
            return $attendance->check_in_at !== null
                && $attendance->check_out_at === null
                && $now->gte($attendance->check_in_at)
                && $now->lte($attendance->scheduled_end_at->addMinutes($this->checkOutDeadlineMinutes()));
        });
    }

    /** @param EloquentCollection<int, EmployeeAttendance> $attendances */
    private function assertNoBlockingOpenSession(EloquentCollection $attendances, CarbonImmutable $now): void
    {
        if ($this->hasBlockingOpenSession($attendances, $now)) {
            throw ValidationException::withMessages([
                'attendance' => 'Sesi sebelumnya masih dalam window operasional dan wajib check-out terlebih dahulu.',
            ]);
        }
    }

    /** @param EloquentCollection<int, EmployeeAttendance> $attendances */
    private function hasOverlappingSession(EloquentCollection $attendances, AttendanceContext $context): bool
    {
        return $attendances->contains(fn (EmployeeAttendance $attendance): bool => $context->scheduledStartAt->lt($attendance->scheduled_end_at)
            && $attendance->scheduled_start_at->lt($context->scheduledEndAt));
    }

    /** @param EloquentCollection<int, EmployeeAttendance> $attendances */
    private function assertNoOverlappingSession(EloquentCollection $attendances, AttendanceContext $context): void
    {
        if ($this->hasOverlappingSession($attendances, $context)) {
            throw ValidationException::withMessages([
                'attendance' => 'Shift yang dipilih bertumpang tindih dengan sesi absensi yang sudah tercatat.',
            ]);
        }
    }

    /**
     * @return array{location: AttendanceLocation, distance_meters: float, accuracy_meters: float}
     */
    private function validateGpsForCheckOut(
        Employee $employee,
        EmployeeAttendance $attendance,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
    ): array {
        if ($attendance->attendance_source !== AttendanceSource::SelectedShift) {
            return $this->validateGpsForEmployee(
                $employee,
                $attendance->work_date,
                $latitude,
                $longitude,
                $accuracyMeters,
            );
        }

        if ($attendance->school_unit_id !== null) {
            return $this->validateGpsForEmployee(
                $employee,
                $attendance->work_date,
                $latitude,
                $longitude,
                $accuracyMeters,
                $attendance->school_unit_id,
            );
        }

        $workShift = $attendance->workShift;

        // A null snapshot is either a truly global shift or a legacy unit-specific
        // session. Only the former may use the new check-in-location policy.
        if (! $workShift instanceof WorkShift || $workShift->school_unit_id !== null) {
            return $this->validateGpsForEmployee(
                $employee,
                $attendance->work_date,
                $latitude,
                $longitude,
                $accuracyMeters,
            );
        }

        return $this->validateGlobalShiftCheckOutGps(
            $employee,
            $attendance,
            $latitude,
            $longitude,
            $accuracyMeters,
        );
    }

    /**
     * Global shifts have no unit snapshot. Their checkout is bound to the
     * check-in location: one linked unit becomes the scope, while a shared
     * multi-unit location stays restricted to that exact location.
     *
     * @return array{location: AttendanceLocation, distance_meters: float, accuracy_meters: float}
     */
    private function validateGlobalShiftCheckOutGps(
        Employee $employee,
        EmployeeAttendance $attendance,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
    ): array {
        $location = $attendance->check_in_location_id === null
            ? null
            : AttendanceLocation::query()
                ->whereKey($attendance->check_in_location_id)
                ->lockForUpdate()
                ->first();

        if (! $location instanceof AttendanceLocation) {
            throw ValidationException::withMessages([
                'location' => 'Lokasi check-in sesi tidak ditemukan. Hubungi admin untuk koreksi absensi.',
            ]);
        }

        if (! $location->is_active) {
            throw ValidationException::withMessages([
                'location' => 'Lokasi check-in sesi sudah tidak aktif. Hubungi admin untuk koreksi absensi.',
            ]);
        }

        $unitIds = $location->schoolUnits()
            ->orderBy('school_units.id')
            ->pluck('school_units.id')
            ->map(fn (mixed $unitId): int => (int) $unitId)
            ->unique()
            ->values()
            ->all();

        if ($unitIds === []) {
            throw ValidationException::withMessages([
                'location' => 'Lokasi check-in sesi tidak terhubung dengan unit sekolah. Hubungi admin untuk koreksi absensi.',
            ]);
        }

        if (count($unitIds) === 1) {
            return $this->validateGpsForEmployee(
                $employee,
                $attendance->work_date,
                $latitude,
                $longitude,
                $accuracyMeters,
                $unitIds[0],
            );
        }

        return $this->gpsValidationService->validate(
            $latitude,
            $longitude,
            $accuracyMeters,
            [$location],
        );
    }

    /**
     * When a school unit scope is given, only active locations linked to that
     * backend-resolved unit are eligible. A null scope preserves the original
     * behaviour of accepting any active location from the employee assignments.
     *
     * @return array{location: AttendanceLocation, distance_meters: float, accuracy_meters: float}
     */
    private function validateGpsForEmployee(
        Employee $employee,
        CarbonImmutable $workDate,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
        ?int $schoolUnitId = null,
    ): array {
        if ($schoolUnitId !== null) {
            $locations = AttendanceLocation::query()
                ->where('is_active', true)
                ->whereHas('schoolUnits', fn ($query) => $query->where('school_units.id', $schoolUnitId))
                ->with('schoolUnits:id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($locations->isEmpty()) {
                throw ValidationException::withMessages([
                    'location' => 'Lokasi absensi untuk unit shift ini belum tersedia.',
                ]);
            }

            return $this->gpsValidationService->validate(
                $latitude,
                $longitude,
                $accuracyMeters,
                $locations,
            );
        }

        $unitIds = $this->activeUnitIds($employee, $workDate);

        if ($unitIds === []) {
            throw ValidationException::withMessages([
                'location' => 'Pegawai tidak memiliki unit sekolah aktif pada tanggal kerja.',
            ]);
        }

        $locations = AttendanceLocation::query()
            ->where('is_active', true)
            ->whereHas('schoolUnits', fn ($query) => $query->whereIn('school_units.id', $unitIds))
            ->with('schoolUnits:id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $this->gpsValidationService->validate(
            $latitude,
            $longitude,
            $accuracyMeters,
            $locations,
        );
    }

    /** @return list<int> */
    private function activeUnitIds(Employee $employee, CarbonImmutable $workDate, bool $lock = true): array
    {
        $query = EmployeeUnit::query()
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', '<=', $workDate->toDateString())
            ->where(function ($query) use ($workDate): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $workDate->toDateString());
            })
            ->whereHas('schoolUnit', fn ($query) => $query->where('is_active', true))
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $unitIds = $query->pluck('school_unit_id')
            ->map(fn (mixed $unitId): int => (int) $unitId)
            ->unique()
            ->values()
            ->all();

        return array_values($unitIds);
    }

    private function employeeForRead(User $actor, CarbonImmutable $now): Employee
    {
        $currentActor = User::query()->with('employee')->find($actor->id);
        $denialMessage = $currentActor instanceof User
            ? $this->employeeAccessService->denialMessage($currentActor, $now)
            : 'Sesi login tidak lagi tersedia.';

        if (! $currentActor instanceof User || ! $currentActor->isEmployee() || $denialMessage !== null) {
            throw ValidationException::withMessages([
                'attendance' => $denialMessage ?? 'Akses absensi hanya tersedia untuk akun pegawai aktif.',
            ]);
        }

        $employee = $currentActor->employee;

        if (! $employee instanceof Employee) {
            throw ValidationException::withMessages([
                'attendance' => 'Akun tidak terhubung dengan data pegawai.',
            ]);
        }

        return $employee;
    }

    /**
     * @param  EloquentCollection<int, EmployeeAttendance>  $attendances
     * @return array<string, mixed>
     */
    private function regularOverview(
        Employee $employee,
        CarbonImmutable $now,
        EloquentCollection $attendances,
        ?EmployeeAttendance $expiredAttendance,
    ): array {
        $checkInOccurrence = $this->scheduleResolver
            ->candidatesForTimestamp($employee, $now, $this->checkInEarlyMinutes())
            ->first(function (array $occurrence) use ($now): bool {
                return $now->gte($occurrence['scheduled_start_at']->subMinutes($this->checkInEarlyMinutes()))
                    && $now->lt($occurrence['scheduled_end_at']);
            });
        $todayOccurrence = $this->scheduleResolver->resolve($employee, $now->toDateString());
        $displayOccurrence = is_array($checkInOccurrence)
            ? $checkInOccurrence
            : ($todayOccurrence['is_working_day'] ? $todayOccurrence : null);
        $occurrenceKey = is_array($displayOccurrence)
            ? EmployeeAttendance::regularOccurrenceKey($displayOccurrence['work_date'])
            : null;
        $attendance = $occurrenceKey === null
            ? null
            : $attendances->firstWhere('occurrence_key', $occurrenceKey);

        if (! $attendance instanceof EmployeeAttendance) {
            $attendance = $attendances->first(fn (EmployeeAttendance $candidate): bool => $candidate->attendance_source === AttendanceSource::RegularSchedule
                && $candidate->work_date->isSameDay($now));
        }

        if ($attendance instanceof EmployeeAttendance) {
            $status = $attendance->check_out_at !== null
                ? $this->status('completed', 'Absensi Selesai', 'Check-in dan check-out telah tercatat.')
                : $this->status('checkout_missed', 'Belum Check-out', 'Batas check-out normal telah berakhir.');

            return [
                'server_now' => $now->toIso8601String(),
                'mode' => 'regular',
                'schedule' => $this->attendanceScheduleProjection($attendance),
                'attendance' => $this->attendanceProjection($attendance),
                'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($expiredAttendance)
                    : null,
                'eligible_shifts' => [],
                'shift_options' => [],
                'action' => null,
                'status' => $status,
            ];
        }

        if (is_array($checkInOccurrence)) {
            return [
                'server_now' => $now->toIso8601String(),
                'mode' => 'regular',
                'schedule' => $this->occurrenceProjection($checkInOccurrence),
                'attendance' => null,
                'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($expiredAttendance)
                    : null,
                'eligible_shifts' => [],
                'shift_options' => [],
                'action' => 'check_in',
                'status' => $this->status('checkin_open', 'Siap Check-in', 'Window check-in sedang dibuka.'),
            ];
        }

        if (is_array($displayOccurrence)) {
            $beforeWindow = $now->lt($displayOccurrence['scheduled_start_at']->subMinutes($this->checkInEarlyMinutes()));

            return [
                'server_now' => $now->toIso8601String(),
                'mode' => 'regular',
                'schedule' => $this->occurrenceProjection($displayOccurrence),
                'attendance' => null,
                'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                    ? $this->attendanceProjection($expiredAttendance)
                    : null,
                'eligible_shifts' => [],
                'shift_options' => [],
                'action' => null,
                'status' => $beforeWindow
                    ? $this->status('checkin_not_open', 'Check-in Belum Dibuka', 'Check-in dibuka 120 menit sebelum jadwal masuk.')
                    : $this->status('checkin_closed', 'Check-in Ditutup', 'Jadwal hari ini sudah melewati batas check-in.'),
            ];
        }

        $isHoliday = $todayOccurrence['source_type'] === 'day_off';

        return [
            'server_now' => $now->toIso8601String(),
            'mode' => 'regular',
            'schedule' => null,
            'attendance' => null,
            'expired_attendance' => $expiredAttendance instanceof EmployeeAttendance
                ? $this->attendanceProjection($expiredAttendance)
                : null,
            'eligible_shifts' => [],
            'shift_options' => [],
            'action' => null,
            'status' => $isHoliday
                ? $this->status('holiday', 'Hari Libur', 'Tidak ada jadwal tambahan yang mewajibkan absensi hari ini.')
                : $this->status('no_schedule', 'Belum Ada Jadwal', 'Tidak ada jadwal kerja efektif untuk hari ini.'),
        ];
    }

    /**
     * @param  EloquentCollection<int, EmployeeAttendance>  $attendances
     * @return list<array<string, mixed>>
     */
    private function eligibleShiftProjections(
        Employee $employee,
        CarbonImmutable $now,
        EloquentCollection $attendances,
    ): array {
        $allowedShiftIds = $this->allowedShiftIdsOverWindow($employee, $now, false);

        if ($allowedShiftIds === []) {
            return [];
        }

        $today = $now->startOfDay();
        $activeUnitIdsToday = $this->activeUnitIds($employee, $today, false);

        $unitIds = collect([-1, 0, 1])
            ->flatMap(fn (int $offset): array => $this->activeUnitIds($employee, $now->startOfDay()->addDays($offset), false))
            ->unique()
            ->filter(fn (int $unitId): bool => in_array($unitId, $activeUnitIdsToday, true))
            ->values();

        if ($unitIds->isEmpty()) {
            return [];
        }

        $shifts = WorkShift::query()
            ->active()
            ->whereIn('id', $allowedShiftIds)
            ->where(function ($query) use ($unitIds): void {
                $query->whereNull('school_unit_id')->orWhereIn('school_unit_id', $unitIds);
            })
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();
        $usedOccurrenceKeys = $attendances->pluck('occurrence_key');

        $contexts = [];

        foreach ($shifts as $shift) {
            foreach ($this->selectedShiftCandidates($employee, $shift, $now, false) as $context) {
                if (! $usedOccurrenceKeys->contains($context->occurrenceKey)) {
                    $contexts[] = $context;
                }
            }
        }

        usort(
            $contexts,
            fn (AttendanceContext $first, AttendanceContext $second): int => $first->scheduledStartAt->getTimestamp()
                <=> $second->scheduledStartAt->getTimestamp(),
        );

        return array_map(function (AttendanceContext $context) use ($shifts): array {
            $shift = $shifts->firstWhere('id', $context->workShiftId);

            return [
                ...$this->contextProjection($context),
                'name' => $shift instanceof WorkShift ? (string) $shift->getAttribute('name') : 'Shift',
                'code' => $shift instanceof WorkShift ? (string) $shift->getAttribute('code') : '',
            ];
        }, $contexts);
    }

    /**
     * Read-only projection of every shift that is viewable for a shift employee,
     * including shifts whose check-in window is not currently open.
     *
     * @param  EloquentCollection<int, EmployeeAttendance>  $attendances
     * @return list<array<string, mixed>>
     */
    private function shiftDisplayProjections(
        Employee $employee,
        CarbonImmutable $now,
        EloquentCollection $attendances,
    ): array {
        $dates = collect([-1, 0, 1])
            ->map(fn (int $offset): CarbonImmutable => $now->startOfDay()->addDays($offset));
        $today = $now->startOfDay();
        $activeUnitIdsToday = $this->activeUnitIds($employee, $today, false);
        $allowedShiftIdsByDate = [];
        $allowedShiftDisplayOrderByDate = [];
        $unitIdsByDate = [];
        $allAllowedShiftIds = [];

        foreach ($dates as $workDate) {
            $dateKey = $workDate->toDateString();
            $allowedShiftIds = $this->allowedShiftIdsOn($employee, $workDate, false);
            $allowedShiftIdsByDate[$dateKey] = $allowedShiftIds;
            $allowedShiftDisplayOrderByDate[$dateKey] = $this->allowedShiftDisplayOrderOn($employee, $workDate);
            $allAllowedShiftIds = array_merge($allAllowedShiftIds, $allowedShiftIds);

            if ($allowedShiftIds === []) {
                $unitIdsByDate[$dateKey] = [];

                continue;
            }

            $unitIdsByDate[$dateKey] = array_values(array_intersect(
                $this->activeUnitIds($employee, $workDate, false),
                $activeUnitIdsToday,
            ));
        }

        $allAllowedShiftIds = array_values(array_unique($allAllowedShiftIds));

        if ($allAllowedShiftIds === []) {
            return [];
        }

        $shifts = WorkShift::query()
            ->active()
            ->whereIn('id', $allAllowedShiftIds)
            ->with('schoolUnit:id,name')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if ($shifts->isEmpty()) {
            return [];
        }

        /** @var array<int, list<array<string, mixed>>> $candidatesByShift */
        $candidatesByShift = [];

        foreach ($dates as $workDate) {
            $dateKey = $workDate->toDateString();
            $allowedShiftIds = $allowedShiftIdsByDate[$dateKey] ?? [];
            $allowedShiftDisplayOrder = $allowedShiftDisplayOrderByDate[$dateKey] ?? [];
            $unitIds = $unitIdsByDate[$dateKey] ?? [];

            if ($allowedShiftIds === [] || $unitIds === []) {
                continue;
            }

            foreach ($shifts as $shift) {
                if (! in_array($shift->id, $allowedShiftIds, true)) {
                    continue;
                }

                if ($shift->school_unit_id !== null && ! in_array($shift->school_unit_id, $unitIds, true)) {
                    continue;
                }

                $scheduledStart = CarbonImmutable::parse($workDate->toDateString().' '.$shift->start_time, $this->timezone());
                $scheduledEnd = CarbonImmutable::parse($workDate->toDateString().' '.$shift->end_time, $this->timezone());

                if ($shift->ends_next_day) {
                    $scheduledEnd = $scheduledEnd->addDay();
                }

                $windowOpensAt = $scheduledStart->subMinutes($this->checkInEarlyMinutes());

                $candidatesByShift[$shift->id][] = [
                    'shift' => $shift,
                    'work_date' => $workDate,
                    'scheduled_start_at' => $scheduledStart,
                    'scheduled_end_at' => $scheduledEnd,
                    'window_opens_at' => $windowOpensAt,
                    'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
                    'window_open' => $now->gte($windowOpensAt) && $now->lt($scheduledEnd),
                    'display_sort' => [
                        $allowedShiftDisplayOrder[$shift->id]['sort_order'] ?? 0,
                        $allowedShiftDisplayOrder[$shift->id]['work_shift_id'] ?? (int) $shift->id,
                    ],
                ];
            }
        }

        $options = [];

        foreach ($candidatesByShift as $candidates) {
            $options[] = $this->shiftDisplayOption($employee, $candidates, $now, $attendances);
        }

        usort($options, fn (array $first, array $second): int => $first['_sort'] <=> $second['_sort']);

        return array_map(function (array $option): array {
            unset($option['_sort']);

            return $option;
        }, $options);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{occurrence: array<string, mixed>, ambiguous: bool}
     */
    private function representativeShiftOccurrence(array $candidates, CarbonImmutable $now): array
    {
        $openCandidates = array_values(array_filter(
            $candidates,
            fn (array $candidate): bool => $candidate['window_open'] === true,
        ));

        if ($openCandidates !== []) {
            usort($openCandidates, function (array $first, array $second): int {
                return [$first['work_date']->toDateString(), $first['scheduled_start_at']->getTimestamp(), $first['shift']->id]
                    <=> [$second['work_date']->toDateString(), $second['scheduled_start_at']->getTimestamp(), $second['shift']->id];
            });

            return [
                'occurrence' => $openCandidates[0],
                'ambiguous' => count($openCandidates) > 1,
            ];
        }

        usort($candidates, function (array $first, array $second) use ($now): int {
            $firstDistance = $this->distanceToNearestWindowBoundary($first, $now);
            $secondDistance = $this->distanceToNearestWindowBoundary($second, $now);

            if ($firstDistance !== $secondDistance) {
                return $firstDistance <=> $secondDistance;
            }

            return [$first['work_date']->toDateString(), $first['scheduled_start_at']->getTimestamp(), $first['scheduled_end_at']->getTimestamp()]
                <=> [$second['work_date']->toDateString(), $second['scheduled_start_at']->getTimestamp(), $second['scheduled_end_at']->getTimestamp()];
        });

        return [
            'occurrence' => $candidates[0],
            'ambiguous' => false,
        ];
    }

    /** @param array<string, mixed> $candidate */
    private function distanceToNearestWindowBoundary(array $candidate, CarbonImmutable $now): int
    {
        $windowOpensAt = $candidate['window_opens_at'];
        $scheduledEnd = $candidate['scheduled_end_at'];

        if ($now->lt($windowOpensAt)) {
            return abs((int) $now->diffInSeconds($windowOpensAt));
        }

        return abs((int) $now->diffInSeconds($scheduledEnd));
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @param  EloquentCollection<int, EmployeeAttendance>  $attendances
     * @return array<string, mixed>
     */
    private function shiftDisplayOption(
        Employee $employee,
        array $candidates,
        CarbonImmutable $now,
        EloquentCollection $attendances,
    ): array {
        $representative = $this->representativeShiftOccurrence($candidates, $now);
        $occurrence = $representative['occurrence'];
        $shift = $occurrence['shift'];
        $recorded = $attendances->contains('occurrence_key', $occurrence['occurrence_key']);
        $context = new AttendanceContext(
            employee: $employee,
            source: AttendanceSource::SelectedShift,
            workDate: $occurrence['work_date'],
            occurrenceKey: $occurrence['occurrence_key'],
            workShiftId: $shift->id,
            schoolUnitId: $shift->school_unit_id,
            scheduledStartAt: $occurrence['scheduled_start_at'],
            scheduledEndAt: $occurrence['scheduled_end_at'],
            lateToleranceMinutes: $this->selectedShiftToleranceMinutes($shift),
        );
        $selectable = false;
        $disabledReason = null;

        if ($recorded) {
            $status = $this->status('already_recorded', 'Sudah Absen', 'Absensi untuk shift ini sudah tercatat.');
            $disabledReason = 'already_recorded';
        } elseif ($representative['ambiguous']) {
            $status = $this->status('unavailable', 'Tidak Tersedia', 'Tanggal kerja shift ini ambigu untuk waktu server saat ini.');
            $disabledReason = 'ambiguous';
        } elseif ($occurrence['window_open']) {
            if ($this->hasBlockingOpenSession($attendances, $now)) {
                $status = $this->status('unavailable', 'Tidak Tersedia', 'Sesi absensi lain masih terbuka dan wajib check-out terlebih dahulu.');
                $disabledReason = 'open_session';
            } elseif ($this->hasOverlappingSession($attendances, $context)) {
                $status = $this->status('unavailable', 'Tidak Tersedia', 'Shift ini bertumpang tindih dengan sesi absensi yang sudah tercatat.');
                $disabledReason = 'overlap';
            } else {
                $status = $this->status('available', 'Bisa Absen', 'Window check-in shift ini sedang dibuka.');
                $selectable = true;
            }
        } elseif ($now->lt($occurrence['window_opens_at'])) {
            $status = $this->status('not_yet', 'Belum Waktunya', 'Window check-in shift ini belum dibuka.');
            $disabledReason = 'not_yet';
        } else {
            $status = $this->status('expired', 'Sudah Lewat', 'Window check-in shift ini sudah berakhir.');
            $disabledReason = 'expired';
        }

        $schoolUnitId = $shift->school_unit_id;

        return [
            ...$this->contextProjection($context),
            'code' => (string) $shift->getAttribute('code'),
            'name' => (string) $shift->getAttribute('name'),
            'school_unit_id' => $schoolUnitId,
            'unit_label' => $schoolUnitId === null
                ? 'Semua Unit'
                : ($shift->schoolUnit?->name ?? 'Unit'),
            'ends_next_day' => (bool) $shift->ends_next_day,
            'status' => $status,
            'selectable' => $selectable,
            'disabled_reason' => $disabledReason,
            '_sort' => $occurrence['display_sort'],
        ];
    }

    /**
     * @param  array<string, mixed>  $occurrence
     * @return array<string, mixed>
     */
    private function occurrenceProjection(array $occurrence): array
    {
        $workDateValue = $occurrence['work_date'] ?? null;
        $scheduledStart = $occurrence['scheduled_start_at'] ?? null;
        $scheduledEnd = $occurrence['scheduled_end_at'] ?? null;

        if ((! is_string($workDateValue) && ! $workDateValue instanceof CarbonImmutable)
            || ! $scheduledStart instanceof CarbonImmutable
            || ! $scheduledEnd instanceof CarbonImmutable) {
            throw new RuntimeException('Projection jadwal absensi tidak valid.');
        }

        $workDate = CarbonImmutable::parse($workDateValue, $this->timezone());

        return [
            'source' => AttendanceSource::RegularSchedule->value,
            'work_date' => $workDate->toDateString(),
            'work_date_label' => $this->workDateLabel($workDate),
            'shift_id' => is_int($occurrence['work_shift_id'] ?? null) ? $occurrence['work_shift_id'] : null,
            'name' => 'Jadwal Reguler',
            'start_at' => $scheduledStart->toIso8601String(),
            'end_at' => $scheduledEnd->toIso8601String(),
            'start_label' => $scheduledStart->format('H.i'),
            'end_label' => $scheduledEnd->format('H.i'),
            'late_tolerance_minutes' => $this->regularToleranceMinutesForRead($occurrence),
        ];
    }

    /** @return array<string, mixed> */
    private function contextProjection(AttendanceContext $context): array
    {
        return [
            'source' => $context->source->value,
            'work_date' => $context->workDate->toDateString(),
            'work_date_label' => $this->workDateLabel($context->workDate),
            'shift_id' => $context->workShiftId,
            'start_at' => $context->scheduledStartAt->toIso8601String(),
            'end_at' => $context->scheduledEndAt->toIso8601String(),
            'start_label' => $context->scheduledStartAt->format('H.i'),
            'end_label' => $context->scheduledEndAt->format('H.i'),
            'late_tolerance_minutes' => $context->lateToleranceMinutes,
        ];
    }

    /** @return array<string, mixed> */
    private function attendanceScheduleProjection(EmployeeAttendance $attendance): array
    {
        $shiftName = $attendance->work_shift_id === null
            ? 'Jadwal Reguler'
            : WorkShift::query()->whereKey($attendance->work_shift_id)->value('name');

        return [
            'source' => $attendance->attendance_source->value,
            'work_date' => $attendance->work_date->toDateString(),
            'work_date_label' => $this->workDateLabel($attendance->work_date),
            'shift_id' => $attendance->work_shift_id,
            'name' => is_string($shiftName) ? $shiftName : 'Shift',
            'start_at' => $attendance->scheduled_start_at->toIso8601String(),
            'end_at' => $attendance->scheduled_end_at->toIso8601String(),
            'start_label' => $attendance->scheduled_start_at->format('H.i'),
            'end_label' => $attendance->scheduled_end_at->format('H.i'),
            'late_tolerance_minutes' => $attendance->late_tolerance_minutes,
        ];
    }

    /** @return array<string, mixed> */
    private function attendanceProjection(EmployeeAttendance $attendance): array
    {
        return [
            'id' => $attendance->id,
            'work_date' => $attendance->work_date->toDateString(),
            'check_in_at' => $attendance->check_in_at === null
                ? null
                : CarbonImmutable::parse($attendance->check_in_at)->toIso8601String(),
            'check_in_label' => $attendance->check_in_at === null
                ? null
                : CarbonImmutable::parse($attendance->check_in_at)->format('H.i'),
            'check_out_at' => $attendance->check_out_at === null
                ? null
                : CarbonImmutable::parse($attendance->check_out_at)->toIso8601String(),
            'check_out_label' => $attendance->check_out_at === null
                ? null
                : CarbonImmutable::parse($attendance->check_out_at)->format('H.i'),
            'checkout_deadline_label' => $attendance->scheduled_end_at
                ->addMinutes($this->checkOutDeadlineMinutes())
                ->format('H.i'),
        ];
    }

    /** @param array<string, mixed> $occurrence */
    private function regularToleranceMinutesForRead(array $occurrence): int
    {
        return $this->resolvedRegularToleranceMinutes($occurrence['late_tolerance_minutes'] ?? null);
    }

    private function resolvedRegularToleranceMinutes(mixed $lateToleranceMinutes): int
    {
        if ($lateToleranceMinutes === null) {
            return max(0, (int) config('attendance.late_tolerance_minutes.regular', 0));
        }

        $value = filter_var($lateToleranceMinutes, FILTER_VALIDATE_INT);

        if ($value === false || $value < 0 || $value > 1440) {
            throw ValidationException::withMessages([
                'attendance' => 'Snapshot toleransi keterlambatan jadwal tidak valid. Hubungi admin untuk memperbaiki konfigurasi jadwal.',
            ]);
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $eligibleShifts
     * @param  list<array<string, mixed>>  $shiftOptions
     * @return array{code: string, label: string, message: string}
     */
    private function shiftAvailabilityStatus(string $state, array $eligibleShifts, array $shiftOptions = []): array
    {
        $hasSelectableShift = collect($shiftOptions)
            ->contains(fn (array $option): bool => ($option['selectable'] ?? false) === true);

        if ($hasSelectableShift) {
            return $this->status('choose_shift', 'Pilih Shift', 'Pilih shift kerja sebelum mengambil selfie.');
        }

        if ($eligibleShifts !== [] && $shiftOptions === []) {
            return $this->status('choose_shift', 'Pilih Shift', 'Pilih shift kerja sebelum mengambil selfie.');
        }

        $optionCodes = collect($shiftOptions)
            ->map(fn (array $option): string => (string) ($option['status']['code'] ?? ''))
            ->unique()
            ->values()
            ->all();

        if (in_array('unavailable', $optionCodes, true)) {
            return $this->status(
                'no_selectable_shift',
                'Semua Shift Tidak Dapat Dipilih',
                'Semua shift yang tersedia sedang tidak dapat dipilih. Periksa sesi absensi yang masih terbuka.',
            );
        }

        if ($optionCodes !== [] && array_diff($optionCodes, ['already_recorded']) === []) {
            return $this->status(
                'already_attended',
                'Sudah Absen',
                'Absensi untuk shift yang tersedia sudah tercatat.',
            );
        }

        return match ($state) {
            'migration_required' => $this->status(
                'shift_configuration_missing',
                'Konfigurasi Shift Belum Siap',
                'Konfigurasi shift yang diizinkan belum tersedia. Hubungi admin untuk menyiapkan konfigurasi shift.',
            ),
            'unconfigured' => $this->status(
                'no_allowed_shift',
                'Belum Ada Shift Diizinkan',
                'Belum ada shift yang diizinkan admin untuk kelompok absensi Anda.',
            ),
            'inactive' => $this->status(
                'no_active_shift',
                'Belum Ada Shift Aktif',
                'Shift yang diizinkan untuk kelompok absensi Anda sedang tidak aktif.',
            ),
            'unit_mismatch' => $this->status(
                'no_unit_shift',
                'Shift Tidak Sesuai Unit',
                'Tidak ada shift yang cocok dengan unit tugas Anda.',
            ),
            default => $this->status(
                'no_shift_window',
                'Belum Masuk Waktu Absensi',
                'Belum ada shift yang tersedia untuk absensi saat ini.',
            ),
        };
    }

    private function status(string $code, string $label, string $message): array
    {
        return compact('code', 'label', 'message');
    }

    private function workDateLabel(CarbonImmutable|string $workDate): string
    {
        $date = CarbonImmutable::parse($workDate, $this->timezone());
        $date->locale('id');

        return $date->translatedFormat('l, d F Y');
    }

    /** @return array{binary: string, mime_type: string, size_bytes: int} */
    private function prepareSelfie(?UploadedFile $selfie): array
    {
        if (! $selfie instanceof UploadedFile || ! $selfie->isValid()) {
            throw ValidationException::withMessages([
                'selfie' => 'Selfie wajib tersedia dan berhasil diunggah.',
            ]);
        }

        $size = $selfie->getSize();
        $maxSize = (int) config('attendance.selfie.max_size_bytes', 5 * 1024 * 1024);

        if (! is_int($size) || $size < 1 || $size > $maxSize) {
            throw ValidationException::withMessages([
                'selfie' => 'Ukuran selfie tidak valid atau melebihi batas.',
            ]);
        }

        $path = $selfie->getRealPath();
        $contents = is_string($path) ? file_get_contents($path) : false;
        $imageInfo = is_string($contents) ? @getimagesizefromstring($contents) : false;
        $detectedMime = is_string($contents)
            ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents)
            : false;

        if (! is_string($contents)
            || ! is_array($imageInfo)
            || ! is_string($detectedMime)
            || ! in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw ValidationException::withMessages([
                'selfie' => 'File selfie bukan gambar JPEG, PNG, atau WebP yang valid.',
            ]);
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $minWidth = (int) config('attendance.selfie.min_width', 240);
        $minHeight = (int) config('attendance.selfie.min_height', 240);
        $maxWidth = (int) config('attendance.selfie.max_width', 4096);
        $maxHeight = (int) config('attendance.selfie.max_height', 4096);
        $maxPixels = (int) config('attendance.selfie.max_pixels', 12_000_000);

        if ($width < $minWidth
            || $height < $minHeight
            || $width > $maxWidth
            || $height > $maxHeight
            || ($width * $height) > $maxPixels) {
            throw ValidationException::withMessages([
                'selfie' => 'Dimensi selfie berada di luar batas yang diizinkan.',
            ]);
        }

        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            throw ValidationException::withMessages([
                'selfie' => 'Isi gambar selfie gagal didekode.',
            ]);
        }

        $maxDimension = (int) config('attendance.selfie.output_max_dimension', 1280);
        $scale = min(1, $maxDimension / max($width, $height));
        $outputWidth = max(1, (int) round($width * $scale));
        $outputHeight = max(1, (int) round($height * $scale));
        $output = imagecreatetruecolor($outputWidth, $outputHeight);

        if ($output === false) {
            imagedestroy($image);
            throw new RuntimeException('Buffer kompresi selfie tidak dapat dibuat.');
        }

        $background = imagecolorallocate($output, 255, 255, 255);

        if ($background === false) {
            imagedestroy($output);
            imagedestroy($image);
            throw new RuntimeException('Warna latar kompresi selfie tidak dapat dibuat.');
        }

        imagefilledrectangle($output, 0, 0, $outputWidth, $outputHeight, $background);
        imagecopyresampled($output, $image, 0, 0, 0, 0, $outputWidth, $outputHeight, $width, $height);
        ob_start();
        $encoded = imagejpeg($output, null, (int) config('attendance.selfie.jpeg_quality', 82));
        $binary = ob_get_clean();
        imagedestroy($output);
        imagedestroy($image);

        if (! $encoded || ! is_string($binary) || $binary === '') {
            throw new RuntimeException('Selfie gagal dikompresi.');
        }

        return [
            'binary' => $binary,
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($binary),
        ];
    }

    /**
     * @param  array{binary: string, mime_type: string, size_bytes: int}  $preparedSelfie
     * @return array{disk: string, path: string, mime_type: string, size_bytes: int}
     */
    private function storeSelfie(
        array $preparedSelfie,
        Employee $employee,
        string $event,
        CarbonImmutable $capturedAt,
    ): array {
        $disk = (string) config('attendance.selfie.disk', 'local');
        $prefix = trim((string) config('attendance.selfie.prefix', 'attendance/selfies'), '/');
        $path = $prefix.'/'.$employee->id.'/'.$capturedAt->format('Y/m').'/'.$event.'-'.Str::uuid().'.jpg';
        $storage = Storage::disk($disk);

        if ($storage->exists($path) || ! $storage->put($path, $preparedSelfie['binary'])) {
            throw new RuntimeException('Selfie gagal disimpan pada private storage.');
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'mime_type' => $preparedSelfie['mime_type'],
            'size_bytes' => $preparedSelfie['size_bytes'],
        ];
    }

    /** @param array{disk: string, path: string, mime_type: string, size_bytes: int}|null $storedSelfie */
    private function cleanupStoredSelfie(?array $storedSelfie): void
    {
        if ($storedSelfie === null) {
            return;
        }

        Storage::disk($storedSelfie['disk'])->delete($storedSelfie['path']);
    }

    private function checkInEarlyMinutes(): int
    {
        return max(0, (int) config('attendance.check_in_early_minutes', 120));
    }

    private function checkOutDeadlineMinutes(): int
    {
        return max(0, (int) config('attendance.check_out_deadline_minutes', 120));
    }

    private function selectedShiftToleranceMinutes(WorkShift $shift): int
    {
        $value = filter_var($shift->getRawOriginal('late_tolerance_minutes'), FILTER_VALIDATE_INT);

        if ($value === false || $value < 0 || $value > 1440) {
            throw ValidationException::withMessages([
                'shift' => 'Toleransi keterlambatan shift tidak valid. Hubungi admin untuk memperbaiki konfigurasi shift.',
            ]);
        }

        return $value;
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    private function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Jakarta');
    }
}
