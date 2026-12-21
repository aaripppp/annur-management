<?php

namespace App\Services;

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceGroupWorkScheduleService
{
    public function __construct(
        private EmployeeScheduleResolver $scheduleResolver,
        private ScheduleContextValidator $contextValidator,
    ) {}

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:int|string|null}>  $days
     * @return array{group_id:int,group_name:string,school_unit_id:?int,effective_from:string,is_revision:bool,state_version:string,days:list<array<string,mixed>>}
     */
    public function preview(
        int $attendanceGroupId,
        array $days,
        CarbonInterface|string $effectiveFrom,
        string $reason,
        int $actorId,
        ?int $schoolUnitId = null,
    ): array {
        $group = AttendanceGroup::query()->findOrFail($attendanceGroupId);
        $this->assertEligibleGroup($group);
        $this->assertAuthorizedActor($actorId);
        $this->validatedUnit($schoolUnitId, false);
        $from = $this->date($effectiveFrom);
        $this->assertFutureDate($from);
        $this->normalizeReason($reason);
        $normalizedDays = $this->normalizeDays($days);
        $shifts = $this->validatedShifts($normalizedDays, false, $schoolUnitId);
        $tolerances = $this->shiftTolerances($shifts);
        $schedules = $this->schedules($group->id, $schoolUnitId);
        $this->assertCanCreateAt($schedules, $from);

        return [
            'group_id' => $group->id,
            'group_name' => $group->name,
            'school_unit_id' => $schoolUnitId,
            'effective_from' => $from->toDateString(),
            'is_revision' => $schedules->isNotEmpty(),
            'state_version' => $this->stateVersion($schedules, $tolerances),
            'days' => collect($normalizedDays)->map(function (array $day) use ($shifts, $tolerances): array {
                /** @var WorkShift|null $shift */
                $shift = $day['work_shift_id'] === null ? null : $shifts->get($day['work_shift_id']);

                return [
                    'weekday' => $day['weekday'],
                    'day' => self::weekdayLabels()[$day['weekday']],
                    'is_working_day' => $day['is_working_day'],
                    'shift' => $shift === null ? 'Libur' : $shift->code.' — '.$shift->name,
                    'time' => $shift === null ? 'Libur' : $this->shiftTime($shift),
                    'late_tolerance_minutes' => $day['is_working_day'] ? $tolerances[$day['work_shift_id']] : 0,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:int|string|null}>  $days
     * @return Collection<int, AttendanceGroupWorkSchedule>
     */
    public function saveRevision(
        int $attendanceGroupId,
        array $days,
        CarbonInterface|string $effectiveFrom,
        string $reason,
        int $actorId,
        string $expectedStateVersion,
        ?int $schoolUnitId = null,
    ): Collection {
        return DB::transaction(function () use ($attendanceGroupId, $days, $effectiveFrom, $reason, $actorId, $expectedStateVersion, $schoolUnitId): Collection {
            $group = AttendanceGroup::query()->lockForUpdate()->findOrFail($attendanceGroupId);
            $this->assertEligibleGroup($group);
            $this->assertAuthorizedActor($actorId);
            $this->validatedUnit($schoolUnitId, true);
            $from = $this->date($effectiveFrom);
            $this->assertFutureDate($from);
            $normalizedReason = $this->normalizeReason($reason);
            $normalizedDays = $this->normalizeDays($days);
            $schedules = $this->lockedSchedules($group->id, $schoolUnitId);
            $shifts = $this->validatedShifts($normalizedDays, true, $schoolUnitId);
            $tolerances = $this->shiftTolerances($shifts);

            if (! hash_equals($this->stateVersion($schedules, $tolerances), $expectedStateVersion)) {
                throw ValidationException::withMessages([
                    'confirmation' => 'Data jadwal berubah sejak pratinjau. Silakan preview ulang.',
                ]);
            }

            $this->assertCanCreateAt($schedules, $from);
            $currentRows = $schedules
                ->whereNull('cancelled_at')
                ->filter(fn (AttendanceGroupWorkSchedule $schedule): bool => $this->containsDate($schedule, $from));
            $until = null;

            if ($schedules->isNotEmpty()) {
                $until = $currentRows->first()?->effective_until;

                foreach ($currentRows->sortBy('id') as $schedule) {
                    $schedule->update([
                        'effective_until' => $from->toDateString(),
                        'ended_by' => $actorId,
                        'cancellation_reason' => $normalizedReason,
                    ]);
                }
            }

            $revisionKey = (string) Str::uuid();
            $created = collect();

            foreach ($normalizedDays as $day) {
                $created->push(AttendanceGroupWorkSchedule::query()->create([
                    'attendance_group_id' => $group->id,
                    'school_unit_id' => $schoolUnitId,
                    'weekday' => $day['weekday'],
                    'is_working_day' => $day['is_working_day'],
                    'work_shift_id' => $day['work_shift_id'],
                    'late_tolerance_minutes' => $day['is_working_day'] ? $tolerances[$day['work_shift_id']] : 0,
                    'effective_from' => $from->toDateString(),
                    'effective_until' => $until?->toDateString(),
                    'revision_key' => $revisionKey,
                    'change_reason' => $normalizedReason,
                    'created_by' => $actorId,
                ]));
            }

            return $created;
        }, attempts: 3);
    }

    /** @return Collection<int, AttendanceGroupWorkSchedule> */
    public function effectiveRevision(
        int $attendanceGroupId,
        CarbonInterface|string $date,
        ?int $schoolUnitId = null,
    ): Collection {
        return AttendanceGroupWorkSchedule::query()
            ->where('attendance_group_id', $attendanceGroupId)
            ->forSchoolUnit($schoolUnitId)
            ->effectiveOn($date)
            ->with('workShift:id,code,name,start_time,end_time,ends_next_day')
            ->orderBy('weekday')
            ->get();
    }

    /** @return Collection<int, Collection<int, AttendanceGroupWorkSchedule>> */
    public function history(int $attendanceGroupId, ?int $schoolUnitId = null): Collection
    {
        return AttendanceGroupWorkSchedule::query()
            ->where('attendance_group_id', $attendanceGroupId)
            ->forSchoolUnit($schoolUnitId)
            ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'createdBy:id,name'])
            ->orderByDesc('effective_from')
            ->orderBy('weekday')
            ->get()
            ->groupBy('revision_key');
    }

    public function deleteFutureRevision(int $attendanceGroupId, string $revisionKey, int $actorId): void
    {
        DB::transaction(function () use ($attendanceGroupId, $revisionKey, $actorId): void {
            $this->assertAuthorizedActor($actorId);

            $candidate = AttendanceGroupWorkSchedule::query()
                ->where('attendance_group_id', $attendanceGroupId)
                ->where('revision_key', $revisionKey)
                ->first();

            if (! $candidate instanceof AttendanceGroupWorkSchedule) {
                throw ValidationException::withMessages([
                    'deletion' => 'Aturan jam kerja tidak ditemukan atau sudah dihapus.',
                ]);
            }

            $from = CarbonImmutable::parse((string) $candidate->effective_from)->startOfDay();
            $until = $candidate->effective_until === null
                ? null
                : CarbonImmutable::parse((string) $candidate->effective_until)->startOfDay();
            $this->lockPotentialEmployees($attendanceGroupId, $from, $until);

            $group = AttendanceGroup::query()->whereKey($attendanceGroupId)->lockForUpdate()->firstOrFail();
            $this->assertEligibleGroup($group);
            $candidateUnitId = $candidate->getAttribute('school_unit_id');
            $schedules = $this->lockedSchedules($group->id, $candidateUnitId === null ? null : (int) $candidateUnitId);
            $targetRows = $schedules->where('revision_key', $revisionKey)->values();
            $this->assertFutureRevisionCanBeDeleted($targetRows, $from, $until);
            $this->assertRevisionHasNoAttendance($group->id, $targetRows, $revisionKey, $from, $until);

            $predecessorRows = $schedules
                ->filter(fn (AttendanceGroupWorkSchedule $schedule): bool => $schedule->revision_key !== $revisionKey
                    && $schedule->effective_until !== null
                    && CarbonImmutable::parse((string) $schedule->effective_until)->isSameDay($from))
                ->values();
            $this->assertCompleteOptionalRevision($predecessorRows, 'Interval aturan sebelumnya tidak lengkap dan penghapusan dibatalkan.');

            $successorRows = $until === null
                ? collect()
                : $schedules
                    ->filter(fn (AttendanceGroupWorkSchedule $schedule): bool => $schedule->revision_key !== $revisionKey
                        && CarbonImmutable::parse((string) $schedule->effective_from)->isSameDay($until))
                    ->values();
            $this->assertCompleteOptionalRevision($successorRows, 'Interval aturan berikutnya tidak lengkap dan penghapusan dibatalkan.');

            if ($until !== null && $successorRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'deletion' => 'Batas akhir aturan tidak memiliki revisi berikutnya yang valid.',
                ]);
            }

            $successor = $successorRows->first();

            foreach ($predecessorRows as $predecessor) {
                $predecessor->update([
                    'effective_until' => $until?->toDateString(),
                    'ended_by' => $successor?->created_by,
                    'cancellation_reason' => $successor?->change_reason,
                ]);
            }

            DB::table('attendance_group_work_schedules')
                ->whereIn('id', $targetRows->pluck('id')->all())
                ->delete();
        }, attempts: 3);
    }

    /**
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id?:int|string|null}>  $days
     * @return array<int, array{weekday:int,is_working_day:bool,work_shift_id:?int}>
     */
    private function normalizeDays(array $days): array
    {
        if (count($days) !== 7) {
            throw ValidationException::withMessages(['days' => 'Satu revisi wajib berisi tepat tujuh hari.']);
        }

        $normalized = [];

        foreach ($days as $day) {
            $weekday = (int) ($day['weekday'] ?? 0);
            $isWorkingDay = filter_var($day['is_working_day'] ?? false, FILTER_VALIDATE_BOOL);
            $shiftId = filled($day['work_shift_id'] ?? null) ? (int) $day['work_shift_id'] : null;

            if ($weekday < 1 || $weekday > 7 || isset($normalized[$weekday])) {
                throw ValidationException::withMessages(['days' => 'Hari harus unik dan menggunakan ISO weekday 1 sampai 7.']);
            }

            if ($isWorkingDay !== ($shiftId !== null)) {
                throw ValidationException::withMessages(['days' => 'Hari kerja wajib memiliki shift dan hari libur tidak boleh memiliki shift.']);
            }

            $normalized[$weekday] = [
                'weekday' => $weekday,
                'is_working_day' => $isWorkingDay,
                'work_shift_id' => $shiftId,
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param  Collection<int, WorkShift>  $shifts
     * @return array<int, int>
     */
    private function shiftTolerances(Collection $shifts): array
    {
        return $shifts
            ->mapWithKeys(fn (WorkShift $shift): array => [
                $shift->id => $this->contextValidator->lateToleranceMinutes($shift),
            ])
            ->sortKeys()
            ->all();
    }

    /** @param array<int, array{work_shift_id:?int}> $days
     * @return Collection<int, WorkShift>
     */
    private function validatedShifts(array $days, bool $lock, ?int $schoolUnitId = null): Collection
    {
        $ids = collect($days)->pluck('work_shift_id')->filter()->unique()->sort()->values();
        $query = WorkShift::query()->whereKey($ids)->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $shifts = $query->get()->keyBy('id');

        if ($shifts->count() !== $ids->count()) {
            throw ValidationException::withMessages(['work_shift_id' => 'Shift kerja tidak ditemukan.']);
        }

        if ($shifts->contains(fn (WorkShift $shift): bool => ! $shift->is_active)) {
            throw ValidationException::withMessages(['work_shift_id' => 'Shift nonaktif tidak dapat digunakan.']);
        }

        if ($shifts->contains(fn (WorkShift $shift): bool => $shift->school_unit_id !== null && $shift->school_unit_id !== $schoolUnitId)) {
            throw ValidationException::withMessages([
                'work_shift_id' => $schoolUnitId === null
                    ? 'Jadwal kelompok global hanya dapat memakai shift global tanpa unit.'
                    : 'Jadwal kelompok unit hanya dapat memakai shift global atau shift milik unit tersebut.',
            ]);
        }

        return $shifts;
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $schedules */
    private function assertCanCreateAt(Collection $schedules, CarbonImmutable $from): void
    {
        if ($schedules->isEmpty()) {
            return;
        }

        $currentRows = $schedules
            ->whereNull('cancelled_at')
            ->filter(fn (AttendanceGroupWorkSchedule $schedule): bool => $this->containsDate($schedule, $from));

        if ($currentRows->count() !== 7 || $currentRows->pluck('revision_key')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['effective_from' => 'Tanggal perubahan harus berada dalam satu revisi aktif yang lengkap.']);
        }

        if ($currentRows->contains(fn (AttendanceGroupWorkSchedule $schedule): bool => ! $schedule->effective_from->lt($from))) {
            throw ValidationException::withMessages(['effective_from' => 'Tanggal perubahan harus setelah awal revisi aktif.']);
        }
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $rows */
    private function assertFutureRevisionCanBeDeleted(
        Collection $rows,
        CarbonImmutable $expectedFrom,
        ?CarbonImmutable $expectedUntil,
    ): void {
        if ($rows->count() !== 7
            || $rows->pluck('weekday')->sort()->values()->all() !== range(1, 7)
            || $rows->pluck('revision_key')->unique()->count() !== 1
            || $rows->pluck('attendance_group_id')->unique()->count() !== 1
            || $rows->pluck('school_unit_id')->uniqueStrict()->count() !== 1
            || $rows->contains(fn (AttendanceGroupWorkSchedule $row): bool => ! CarbonImmutable::parse((string) $row->effective_from)->isSameDay($expectedFrom)
                || ! $this->sameOptionalDate($row->effective_until, $expectedUntil))) {
            throw ValidationException::withMessages([
                'deletion' => 'Revisi aturan tidak lengkap atau intervalnya telah berubah.',
            ]);
        }

        if (! $expectedFrom->gt($this->today())) {
            throw ValidationException::withMessages([
                'deletion' => 'Hanya aturan berstatus Akan Berlaku yang dapat dihapus permanen.',
            ]);
        }

        if ($rows->contains(fn (AttendanceGroupWorkSchedule $row): bool => $row->cancelled_at !== null)) {
            throw ValidationException::withMessages([
                'deletion' => 'Aturan yang sudah menjadi riwayat tidak dapat dihapus permanen.',
            ]);
        }
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $rows */
    private function assertCompleteOptionalRevision(Collection $rows, string $message): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        if ($rows->count() !== 7
            || $rows->pluck('weekday')->sort()->values()->all() !== range(1, 7)
            || $rows->pluck('revision_key')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['deletion' => $message]);
        }
    }

    private function lockPotentialEmployees(
        int $attendanceGroupId,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
    ): void {
        $assignmentQuery = EmployeeAttendanceGroupAssignment::query()
            ->where('attendance_group_id', $attendanceGroupId)
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $from->toDateString());
            });

        if ($until !== null) {
            $assignmentQuery->whereDate('effective_from', '<', $until->toDateString());
        }

        $employeeIds = $assignmentQuery
            ->pluck('employee_id')
            ->unique()
            ->sort()
            ->values();

        if ($employeeIds->isNotEmpty()) {
            Employee::query()->whereKey($employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $targetRows */
    private function assertRevisionHasNoAttendance(
        int $attendanceGroupId,
        Collection $targetRows,
        string $revisionKey,
        CarbonImmutable $from,
        ?CarbonImmutable $until,
    ): void {
        $query = EmployeeAttendance::query()
            ->where('attendance_source', AttendanceSource::RegularSchedule->value)
            ->whereDate('work_date', '>=', $from->toDateString());

        if ($until !== null) {
            $query->whereDate('work_date', '<', $until->toDateString());
        }

        $attendances = $query
            ->orderBy('employee_id')
            ->orderBy('work_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'employee_id', 'work_date']);

        foreach ($attendances as $attendance) {
            $resolved = $this->scheduleResolver->resolve($attendance->employee_id, $attendance->work_date);

            if (($resolved['group_revision_key'] ?? null) === $revisionKey
                || $this->attendanceMatchesRevisionSnapshot($attendanceGroupId, $targetRows, $attendance)) {
                throw ValidationException::withMessages([
                    'deletion' => 'Aturan sudah digunakan sebagai dasar sesi absensi dan tidak dapat dihapus.',
                ]);
            }
        }
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $targetRows */
    private function attendanceMatchesRevisionSnapshot(
        int $attendanceGroupId,
        Collection $targetRows,
        EmployeeAttendance $attendance,
    ): bool {
        $workDate = CarbonImmutable::parse((string) $attendance->work_date)->startOfDay();
        $target = $targetRows->firstWhere('weekday', $workDate->dayOfWeekIso);

        if (! $target instanceof AttendanceGroupWorkSchedule || ! $target->is_working_day) {
            return false;
        }

        $hasAssignment = EmployeeAttendanceGroupAssignment::query()
            ->where('employee_id', $attendance->employee_id)
            ->where('attendance_group_id', $attendanceGroupId)
            ->activeOn($workDate)
            ->exists();

        if (! $hasAssignment) {
            return false;
        }

        return $attendance->work_shift_id === $target->work_shift_id
            && $attendance->school_unit_id === $target->getAttribute('school_unit_id')
            && $attendance->late_tolerance_minutes === $target->late_tolerance_minutes;
    }

    private function sameOptionalDate(mixed $first, ?CarbonImmutable $second): bool
    {
        if ($first === null || $second === null) {
            return $first === null && $second === null;
        }

        return CarbonImmutable::parse((string) $first)->isSameDay($second);
    }

    private function assertEligibleGroup(AttendanceGroup $group): void
    {
        if (! $group->is_active || $group->schedule_mode !== AttendanceScheduleMode::Regular || ! $group->is_attendance_required) {
            throw ValidationException::withMessages(['attendance_group_id' => 'Kelompok ini tidak dapat memiliki jadwal kerja reguler.']);
        }
    }

    private function assertAuthorizedActor(int $actorId): void
    {
        $actor = User::query()->findOrFail($actorId);

        if (! $actor->canManageKepegawaian()) {
            throw ValidationException::withMessages(['actor' => 'Aktor tidak berwenang mengelola jam kerja kelompok.']);
        }
    }

    private function validatedUnit(?int $schoolUnitId, bool $lock): ?SchoolUnit
    {
        if ($schoolUnitId === null) {
            return null;
        }

        $query = SchoolUnit::query()->whereKey($schoolUnitId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $unit = $query->first();

        if ($unit === null) {
            throw ValidationException::withMessages(['school_unit_id' => 'Unit sekolah tidak ditemukan.']);
        }

        if (! $unit->is_active) {
            throw ValidationException::withMessages(['school_unit_id' => 'Unit sekolah nonaktif tidak dapat digunakan.']);
        }

        return $unit;
    }

    private function assertFutureDate(CarbonImmutable $from): void
    {
        if ($from->lt($this->today())) {
            throw ValidationException::withMessages(['effective_from' => 'Jadwal tidak dapat dibuat atau direvisi secara retroaktif.']);
        }
    }

    private function normalizeReason(string $reason): string
    {
        $normalized = trim($reason);

        if (mb_strlen($normalized) < 3 || mb_strlen($normalized) > 1000) {
            throw ValidationException::withMessages(['change_reason' => 'Alasan perubahan wajib diisi antara 3 sampai 1000 karakter.']);
        }

        return $normalized;
    }

    /** @return Collection<int, AttendanceGroupWorkSchedule> */
    private function schedules(int $groupId, ?int $schoolUnitId): Collection
    {
        return AttendanceGroupWorkSchedule::query()
            ->where('attendance_group_id', $groupId)
            ->forSchoolUnit($schoolUnitId)
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, AttendanceGroupWorkSchedule> */
    private function lockedSchedules(int $groupId, ?int $schoolUnitId): Collection
    {
        return AttendanceGroupWorkSchedule::query()
            ->where('attendance_group_id', $groupId)
            ->forSchoolUnit($schoolUnitId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function containsDate(AttendanceGroupWorkSchedule $schedule, CarbonImmutable $date): bool
    {
        return ! $date->lt($schedule->effective_from)
            && ($schedule->effective_until === null || $date->lt($schedule->effective_until));
    }

    /**
     * @param  Collection<int, AttendanceGroupWorkSchedule>  $schedules
     * @param  array<int, int>  $shiftTolerances
     */
    private function stateVersion(Collection $schedules, array $shiftTolerances): string
    {
        $scheduleState = $schedules->map(fn (AttendanceGroupWorkSchedule $schedule): array => [
            $schedule->id,
            $schedule->school_unit_id,
            $schedule->revision_key,
            $schedule->effective_from?->toDateString(),
            $schedule->effective_until?->toDateString(),
            $schedule->cancelled_at?->toJSON(),
            $schedule->updated_at?->toJSON(),
        ])->values()->all();

        return hash('sha256', json_encode([
            'schedules' => $scheduleState,
            'shift_tolerances' => $shiftTolerances,
        ]));
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date instanceof CarbonInterface ? $date->toDateString() : $date)->startOfDay();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();
    }

    private function shiftTime(WorkShift $shift): string
    {
        return substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : '');
    }

    /** @return array<int, string> */
    public static function weekdayLabels(): array
    {
        return [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
    }
}
