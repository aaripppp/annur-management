<?php

namespace App\Services;

use App\Enums\AttendanceGroupDateRuleType;
use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceGroupDateRuleService
{
    public const MAX_DATES = 31;

    private const MAX_MEMBERS = 5000;

    public function __construct(private readonly ScheduleContextValidator $contextValidator) {}

    /**
     * @param  list<string>  $dates
     * @return array{group_id:int,group_name:string,school_unit_id:?int,rule_type:string,rule_label:string,shift_id:?int,shift_label:?string,shift_time:?string,late_tolerance_minutes:?int,reason:string,dates:list<array<string,mixed>>,date_count:int,member_count:int,individual_schedule_count:int,exception_count:int,state_version:string}
     */
    public function preview(
        int $groupId,
        array $dates,
        AttendanceGroupDateRuleType|string $type,
        ?int $workShiftId,
        string $reason,
        int $actorId,
        ?int $schoolUnitId = null,
    ): array {
        $group = AttendanceGroup::query()->findOrFail($groupId);
        $ruleType = $this->ruleType($type);
        $normalizedDates = $this->normalizeDates($dates);
        $this->assertEligibleGroup($group);
        $this->assertAuthorizedActor($actorId);
        $schoolUnitId = $this->validatedUnit($schoolUnitId, false)?->id;
        $normalizedReason = $this->normalizeReason($reason);
        $shift = $this->validatedShift($ruleType, $workShiftId, false, $schoolUnitId);
        $lateToleranceMinutes = $shift === null
            ? null
            : $this->contextValidator->lateToleranceMinutes($shift);
        $rules = $this->rulesForDates($group->id, $normalizedDates, $schoolUnitId);
        $this->assertOneActiveRulePerDate($rules);
        $this->assertNoCrossDayOverlap($group->id, $normalizedDates, $ruleType, $shift, $schoolUnitId);
        $impact = $this->impact($group->id, $normalizedDates, $schoolUnitId);
        $before = $this->baselineForDates($group->id, $normalizedDates, $rules, $schoolUnitId);

        return [
            'group_id' => $group->id,
            'group_name' => $group->name,
            'school_unit_id' => $schoolUnitId,
            'rule_type' => $ruleType->value,
            'rule_label' => $ruleType->label(),
            'shift_id' => $shift?->id,
            'shift_label' => $shift === null ? null : $shift->code.' — '.$shift->name,
            'shift_time' => $shift === null ? null : $this->shiftTime($shift),
            'late_tolerance_minutes' => $lateToleranceMinutes,
            'reason' => $normalizedReason,
            'dates' => collect($normalizedDates)->map(fn (string $date): array => [
                'date' => $date,
                'label' => CarbonImmutable::parse($date)->translatedFormat('d F Y'),
                'before' => $before[$date] ?? 'Belum terdefinisi',
                'after' => $ruleType === AttendanceGroupDateRuleType::Holiday ? 'Libur' : 'Masuk · '.$this->shiftTime($shift),
            ])->all(),
            'date_count' => count($normalizedDates),
            'member_count' => $impact['member_count'],
            'individual_schedule_count' => $impact['individual_schedule_count'],
            'exception_count' => $impact['exception_count'],
            'state_version' => $this->stateVersion($rules, $schoolUnitId),
        ];
    }

    /**
     * @param  list<string>  $dates
     * @return Collection<int, AttendanceGroupDateRule>
     */
    public function apply(
        int $groupId,
        array $dates,
        AttendanceGroupDateRuleType|string $type,
        ?int $workShiftId,
        string $reason,
        int $actorId,
        string $expectedStateVersion,
        ?int $schoolUnitId = null,
    ): Collection {
        return DB::transaction(function () use ($groupId, $dates, $type, $workShiftId, $reason, $actorId, $expectedStateVersion, $schoolUnitId): Collection {
            $group = AttendanceGroup::query()->lockForUpdate()->findOrFail($groupId);
            $ruleType = $this->ruleType($type);
            $normalizedDates = $this->normalizeDates($dates);
            $this->assertEligibleGroup($group);
            $this->assertAuthorizedActor($actorId);
            $schoolUnitId = $this->validatedUnit($schoolUnitId, true)?->id;
            $normalizedReason = $this->normalizeReason($reason);
            $shift = $this->validatedShift($ruleType, $workShiftId, true, $schoolUnitId);
            $lateToleranceMinutes = $shift === null
                ? null
                : $this->contextValidator->lateToleranceMinutes($shift);
            $rules = $this->lockedRulesForDates($group->id, $normalizedDates, $schoolUnitId);

            if (! hash_equals($this->stateVersion($rules, $schoolUnitId), $expectedStateVersion)) {
                throw ValidationException::withMessages(['confirmation' => 'Aturan tanggal berubah sejak preview. Silakan preview ulang.']);
            }

            $this->assertOneActiveRulePerDate($rules);
            $this->assertNoCrossDayOverlap($group->id, $normalizedDates, $ruleType, $shift, $schoolUnitId);
            $now = now();

            foreach ($rules->whereNull('voided_at')->sortBy('id') as $activeRule) {
                $activeRule->update([
                    'voided_at' => $now,
                    'voided_by' => $actorId,
                    'void_reason' => $normalizedReason,
                ]);
            }

            $created = collect();

            foreach ($normalizedDates as $date) {
                $created->push(AttendanceGroupDateRule::query()->create([
                    'attendance_group_id' => $group->id,
                    'school_unit_id' => $schoolUnitId,
                    'work_date' => $date,
                    'rule_type' => $ruleType,
                    'work_shift_id' => $shift?->id,
                    'late_tolerance_minutes' => $lateToleranceMinutes,
                    'reason' => $normalizedReason,
                    'created_by' => $actorId,
                ]));
            }

            return $created;
        }, attempts: 3);
    }

    /** @param list<string> $dates */
    public function voidFutureRules(
        int $groupId,
        array $dates,
        string $reason,
        int $actorId,
        string $expectedStateVersion,
        ?int $schoolUnitId = null,
    ): int {
        return DB::transaction(function () use ($groupId, $dates, $reason, $actorId, $expectedStateVersion, $schoolUnitId): int {
            $group = AttendanceGroup::query()->lockForUpdate()->findOrFail($groupId);
            $normalizedDates = $this->normalizeDates($dates);
            $this->assertEligibleGroup($group);
            $this->assertAuthorizedActor($actorId);
            $schoolUnitId = $this->validatedUnit($schoolUnitId, true)?->id;
            $normalizedReason = $this->normalizeReason($reason);
            $rules = $this->lockedRulesForDates($group->id, $normalizedDates, $schoolUnitId);

            if (! hash_equals($this->stateVersion($rules, $schoolUnitId), $expectedStateVersion)) {
                throw ValidationException::withMessages(['confirmation' => 'Aturan tanggal berubah sejak preview. Silakan preview ulang.']);
            }

            $active = $rules->whereNull('voided_at');
            $now = now();

            foreach ($active as $rule) {
                $rule->update(['voided_at' => $now, 'voided_by' => $actorId, 'void_reason' => $normalizedReason]);
            }

            return $active->count();
        }, attempts: 3);
    }

    /**
     * @return Collection<string, array{rule:?AttendanceGroupDateRule,weekly:?AttendanceGroupWorkSchedule,status:string,is_special:bool,school_unit_id:?int,rule_scope:?string,has_unit_rule:bool,global_rule:?AttendanceGroupDateRule}>
     */
    public function calendar(int $groupId, string $startDate, string $endDate, ?int $schoolUnitId = null): Collection
    {
        $unitId = $this->validatedUnit($schoolUnitId, false, false)?->id;
        $start = $this->date($startDate);
        $end = $this->date($endDate);
        $dates = collect(range(0, $start->diffInDays($end)))->map(fn (int $offset): string => $start->addDays($offset)->toDateString())->all();
        $rules = $this->rulesForDates($groupId, $dates, $unitId)->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString());
        $globalRules = $unitId === null
            ? collect()
            : $this->rulesForDates($groupId, $dates, null)->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString());
        $weekly = $this->weeklySchedules($groupId, $start, $end, $unitId);
        $globalWeekly = $unitId === null ? collect() : $this->weeklySchedules($groupId, $start, $end, null);

        return collect($dates)->mapWithKeys(function (string $date) use ($rules, $globalRules, $weekly, $globalWeekly, $unitId): array {
            $day = CarbonImmutable::parse($date);
            $scopedRules = $rules->get($date, collect());

            if ($scopedRules->count() > 1) {
                throw ValidationException::withMessages(['dates' => 'Ditemukan konflik aturan tanggal kelompok aktif.']);
            }

            $context = $this->effectiveRule($scopedRules, $globalRules->get($date, collect()), $unitId);
            $rule = $context['rule'];
            $weeklySchedule = $this->effectiveWeekly($weekly, $globalWeekly, $unitId, $day);
            $isWorking = $rule instanceof AttendanceGroupDateRule
                ? $rule->rule_type === AttendanceGroupDateRuleType::Working
                : ($weeklySchedule?->is_working_day ?? false);

            return [$date => [
                'rule' => $rule,
                'weekly' => $weeklySchedule,
                'status' => $isWorking ? 'Masuk' : 'Libur',
                'is_special' => $rule instanceof AttendanceGroupDateRule,
                'school_unit_id' => $unitId,
                'rule_scope' => $context['scope'],
                'has_unit_rule' => $context['has_unit_rule'],
                'global_rule' => $context['global_rule'],
            ]];
        });
    }

    /** @param list<string> $dates */
    public function defaultShiftId(int $groupId, array $dates, ?int $schoolUnitId = null): ?int
    {
        $unitId = $this->validatedUnit($schoolUnitId, false)?->id;
        $normalized = $this->normalizeDates($dates);
        $start = CarbonImmutable::parse(min($normalized));
        $end = CarbonImmutable::parse(max($normalized));
        $weekly = $this->weeklySchedules($groupId, $start, $end, $unitId);
        $globalWeekly = $unitId === null ? collect() : $this->weeklySchedules($groupId, $start, $end, null);
        $ids = collect($normalized)->map(function (string $date) use ($weekly, $globalWeekly, $unitId): ?int {
            return $this->effectiveWeekly($weekly, $globalWeekly, $unitId, CarbonImmutable::parse($date))?->work_shift_id;
        })->unique();

        return $ids->count() === 1 ? $ids->first() : null;
    }

    /** @param list<string> $dates
     * @return list<string>
     */
    private function normalizeDates(array $dates): array
    {
        if ($dates === [] || count($dates) > self::MAX_DATES) {
            throw ValidationException::withMessages(['dates' => 'Pilih 1 sampai '.self::MAX_DATES.' tanggal per operasi.']);
        }

        $normalized = collect($dates)->map(fn (string $date): string => $this->date($date)->toDateString())->all();

        if (count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages(['dates' => 'Tanggal pilihan tidak boleh duplikat.']);
        }

        sort($normalized);

        if (CarbonImmutable::parse($normalized[0])->lt($this->today())) {
            throw ValidationException::withMessages(['dates' => 'Tanggal historis tidak dapat diubah. Hari ini masih dapat diatur.']);
        }

        return $normalized;
    }

    private function assertEligibleGroup(AttendanceGroup $group): void
    {
        if (! $group->is_active || $group->schedule_mode !== AttendanceScheduleMode::Regular || ! $group->is_attendance_required) {
            throw ValidationException::withMessages(['attendance_group_id' => 'Kelompok ini tidak dapat memiliki aturan kalender bersama.']);
        }
    }

    private function assertAuthorizedActor(int $actorId): void
    {
        $actor = User::query()->findOrFail($actorId);

        if (! $actor->canManageKepegawaian()) {
            throw ValidationException::withMessages(['actor' => 'Aktor tidak berwenang mengelola Kalender Bersama.']);
        }
    }

    private function validatedShift(AttendanceGroupDateRuleType $type, ?int $shiftId, bool $lock, ?int $schoolUnitId): ?WorkShift
    {
        if ($type === AttendanceGroupDateRuleType::Holiday) {
            if ($shiftId !== null) {
                throw ValidationException::withMessages(['work_shift_id' => 'Aturan libur tidak boleh memiliki shift.']);
            }

            return null;
        }

        if ($shiftId === null) {
            throw ValidationException::withMessages(['work_shift_id' => $schoolUnitId === null
                ? 'Aturan masuk wajib memilih shift global aktif.'
                : 'Aturan masuk wajib memilih shift.']);
        }

        $query = WorkShift::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $shift = $query->findOrFail($shiftId);

        if (! $shift->is_active) {
            throw ValidationException::withMessages(['work_shift_id' => $schoolUnitId === null
                ? 'Pilih shift global aktif yang valid.'
                : 'Shift nonaktif tidak dapat digunakan.']);
        }

        if (! $this->shiftAvailableForScope($shift, $schoolUnitId)) {
            throw ValidationException::withMessages(['work_shift_id' => $schoolUnitId === null
                ? 'Aturan global hanya dapat memakai shift global.'
                : 'Aturan unit hanya dapat memakai shift global atau shift milik unit tersebut.']);
        }

        return $shift;
    }

    private function validatedUnit(?int $schoolUnitId, bool $lock, bool $requireActive = true): ?SchoolUnit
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

        if ($requireActive && ! $unit->is_active) {
            throw ValidationException::withMessages(['school_unit_id' => 'Unit sekolah nonaktif tidak dapat digunakan.']);
        }

        return $unit;
    }

    private function shiftAvailableForScope(WorkShift $shift, ?int $schoolUnitId): bool
    {
        return $shift->school_unit_id === null || ($schoolUnitId !== null && $shift->school_unit_id === $schoolUnitId);
    }

    /** @param Collection<int, AttendanceGroupDateRule> $rules */
    private function assertOneActiveRulePerDate(Collection $rules): void
    {
        $conflict = $rules->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString())->contains(fn (Collection $rows): bool => $rows->count() > 1);

        if ($conflict) {
            throw ValidationException::withMessages(['dates' => 'Ditemukan lebih dari satu aturan aktif pada tanggal yang sama.']);
        }
    }

    /** @param list<string> $dates
     * @return array{member_count:int,individual_schedule_count:int,exception_count:int}
     */
    private function impact(int $groupId, array $dates, ?int $schoolUnitId = null): array
    {
        $min = min($dates);
        $max = max($dates);
        $assignments = EmployeeAttendanceGroupAssignment::query()
            ->where('attendance_group_id', $groupId)
            ->whereDate('effective_from', '<=', $max)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $min))
            ->limit(self::MAX_MEMBERS + 1)
            ->get(['employee_id', 'effective_from', 'effective_until']);

        if ($assignments->count() > self::MAX_MEMBERS) {
            throw ValidationException::withMessages(['dates' => 'Anggota terdampak melebihi batas preview '.self::MAX_MEMBERS.' pegawai.']);
        }

        $membersByDate = collect($dates)->mapWithKeys(fn (string $date): array => [$date => $assignments->filter(fn (EmployeeAttendanceGroupAssignment $assignment): bool => $assignment->effective_from->toDateString() <= $date && ($assignment->effective_until === null || $date < $assignment->effective_until->toDateString()))->pluck('employee_id')->unique()]);
        $employeeUnitsByEmployee = collect();

        if ($schoolUnitId !== null) {
            $candidateEmployeeIds = $membersByDate->flatten()->unique()->values();

            if ($candidateEmployeeIds->isNotEmpty()) {
                $employeeUnitsByEmployee = EmployeeUnit::query()
                    ->whereIn('employee_id', $candidateEmployeeIds)
                    ->whereDate('effective_from', '<=', $max)
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $min))
                    ->get(['employee_id', 'school_unit_id', 'effective_from', 'effective_until', 'is_primary'])
                    ->groupBy('employee_id');
            }
        }

        $scopedMembersByDate = collect($dates)->mapWithKeys(function (string $date) use ($membersByDate, $employeeUnitsByEmployee, $schoolUnitId): array {
            $members = $membersByDate->get($date, collect());

            if ($schoolUnitId === null || $members->isEmpty()) {
                return [$date => $members];
            }

            $scopedMembers = $members->filter(function (int $employeeId) use ($employeeUnitsByEmployee, $schoolUnitId, $date): bool {
                return $this->selectedSchoolUnitIdForDate($employeeUnitsByEmployee->get($employeeId, collect()), $date) === $schoolUnitId;
            })->values();

            return [$date => $scopedMembers];
        });
        $employeeIds = $scopedMembersByDate->flatten()->unique()->values();

        if ($employeeIds->isEmpty()) {
            return ['member_count' => 0, 'individual_schedule_count' => 0, 'exception_count' => 0];
        }

        $schedules = EmployeeWorkSchedule::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereNull('cancelled_at')
            ->whereDate('effective_from', '<=', $max)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $min))
            ->limit(100001)
            ->get(['employee_id', 'weekday', 'effective_from', 'effective_until']);
        $exceptions = ScheduleException::query()
            ->active()
            ->whereIn('employee_id', $employeeIds)
            ->where(function ($query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhereDate('work_date', $date);
                }
            })
            ->get(['employee_id', 'work_date']);
        $individualCount = collect($dates)->sum(function (string $date) use ($scopedMembersByDate, $schedules): int {
            $day = CarbonImmutable::parse($date);
            $members = $scopedMembersByDate[$date];

            return $schedules->filter(fn (EmployeeWorkSchedule $schedule): bool => $members->contains($schedule->employee_id) && $schedule->weekday === $day->dayOfWeekIso && $schedule->effective_from->lte($day) && ($schedule->effective_until === null || $day->lt($schedule->effective_until)))->pluck('employee_id')->unique()->count();
        });
        $exceptionCount = $exceptions->filter(function (ScheduleException $exception) use ($scopedMembersByDate): bool {
            $date = $exception->work_date->toDateString();

            return $scopedMembersByDate->has($date)
                && $scopedMembersByDate->get($date)->contains($exception->employee_id);
        })->count();

        return [
            'member_count' => $employeeIds->count(),
            'individual_schedule_count' => $individualCount,
            'exception_count' => $exceptionCount,
        ];
    }

    /** @param Collection<int, EmployeeUnit> $assignments */
    private function selectedSchoolUnitIdForDate(Collection $assignments, string $date): ?int
    {
        $activeAssignments = $assignments
            ->filter(fn (EmployeeUnit $assignment): bool => $assignment->effective_from->toDateString() <= $date
                && ($assignment->effective_until === null || $date < $assignment->effective_until->toDateString()))
            ->values();

        if ($activeAssignments->isEmpty()) {
            return null;
        }

        if ($activeAssignments->count() === 1) {
            return $this->employeeUnitSchoolUnitId($activeAssignments->first());
        }

        $primaryAssignments = $activeAssignments->where('is_primary', true)->values();

        if ($primaryAssignments->count() !== 1) {
            throw ValidationException::withMessages(['dates' => 'Unit Utama pegawai pada tanggal terpilih tidak dapat ditentukan.']);
        }

        return $this->employeeUnitSchoolUnitId($primaryAssignments->first());
    }

    private function employeeUnitSchoolUnitId(EmployeeUnit $assignment): ?int
    {
        return $assignment->school_unit_id === null ? null : (int) $assignment->school_unit_id;
    }

    /** @param list<string> $dates
     * @param  Collection<int, AttendanceGroupDateRule>  $rules
     * @return array<string, string>
     */
    private function baselineForDates(int $groupId, array $dates, Collection $rules, ?int $schoolUnitId): array
    {
        $start = CarbonImmutable::parse(min($dates));
        $end = CarbonImmutable::parse(max($dates));
        $active = $rules->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString());
        $globalActive = $schoolUnitId === null
            ? collect()
            : $this->rulesForDates($groupId, $dates, null)->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString());
        $weekly = $this->weeklySchedules($groupId, $start, $end, $schoolUnitId);
        $globalWeekly = $schoolUnitId === null ? collect() : $this->weeklySchedules($groupId, $start, $end, null);

        return collect($dates)->mapWithKeys(function (string $date) use ($active, $globalActive, $weekly, $globalWeekly, $schoolUnitId): array {
            $context = $this->effectiveRule($active->get($date, collect()), $globalActive->get($date, collect()), $schoolUnitId);
            $rule = $context['rule'];
            if ($rule instanceof AttendanceGroupDateRule) {
                return [$date => $rule->rule_type === AttendanceGroupDateRuleType::Holiday ? 'Libur khusus kelompok' : 'Masuk khusus · '.$this->shiftTime($rule->workShift)];
            }
            $schedule = $this->effectiveWeekly($weekly, $globalWeekly, $schoolUnitId, CarbonImmutable::parse($date));

            return [$date => $schedule === null ? 'Belum terdefinisi' : ($schedule->is_working_day ? 'Masuk · '.$this->shiftTime($schedule->workShift) : 'Libur')];
        })->all();
    }

    /** @param list<string> $dates */
    private function assertNoCrossDayOverlap(int $groupId, array $dates, AttendanceGroupDateRuleType $type, ?WorkShift $shift, ?int $schoolUnitId): void
    {
        $selected = array_fill_keys($dates, true);
        $candidateDates = collect($dates)->flatMap(fn (string $date): array => [CarbonImmutable::parse($date)->subDay()->toDateString(), $date, CarbonImmutable::parse($date)->addDay()->toDateString()])->unique()->sort()->values();
        $rules = $this->rulesForDates($groupId, $candidateDates->all(), $schoolUnitId)->whereNull('voided_at')->groupBy(fn (AttendanceGroupDateRule $rule): string => $rule->work_date->toDateString());
        $weekly = $this->weeklySchedules($groupId, CarbonImmutable::parse($candidateDates->first()), CarbonImmutable::parse($candidateDates->last()), $schoolUnitId);
        $occurrences = collect();

        foreach ($candidateDates as $date) {
            $day = CarbonImmutable::parse($date);
            if (isset($selected[$date])) {
                $effectiveShift = $type === AttendanceGroupDateRuleType::Working ? $shift : null;
            } else {
                $dateRules = $rules->get($date, collect());
                if ($dateRules->count() > 1) {
                    throw ValidationException::withMessages(['dates' => 'Ditemukan konflik aturan tanggal aktif di sekitar tanggal pilihan.']);
                }
                $rule = $dateRules->first();
                $effectiveShift = $rule instanceof AttendanceGroupDateRule
                    ? ($rule->rule_type === AttendanceGroupDateRuleType::Working ? $rule->workShift : null)
                    : $this->weeklyForDate($weekly, $day)?->workShift;
            }

            if ($effectiveShift instanceof WorkShift) {
                $start = CarbonImmutable::parse($date.' '.$effectiveShift->start_time, config('app.timezone'));
                $end = CarbonImmutable::parse(($effectiveShift->ends_next_day ? $day->addDay() : $day)->toDateString().' '.$effectiveShift->end_time, config('app.timezone'));
                $occurrences->push(['start' => $start, 'end' => $end]);
            }
        }

        $sorted = $occurrences->sortBy('start')->values();
        for ($index = 1; $index < $sorted->count(); $index++) {
            if ($sorted[$index - 1]['start']->lt($sorted[$index]['end']) && $sorted[$index]['start']->lt($sorted[$index - 1]['end'])) {
                throw ValidationException::withMessages(['dates' => 'Aturan masuk bertabrakan dengan jadwal hari sebelumnya atau berikutnya.']);
            }
        }
    }

    private function weeklySchedules(int $groupId, CarbonImmutable $start, CarbonImmutable $end, ?int $schoolUnitId): Collection
    {
        return AttendanceGroupWorkSchedule::query()
            ->with('workShift:id,code,name,start_time,end_time,ends_next_day')
            ->where('attendance_group_id', $groupId)
            ->forSchoolUnit($schoolUnitId)
            ->whereNull('cancelled_at')
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $start->toDateString()))
            ->get();
    }

    private function weeklyForDate(Collection $weekly, CarbonImmutable $date): ?AttendanceGroupWorkSchedule
    {
        $matches = $weekly->filter(fn (AttendanceGroupWorkSchedule $schedule): bool => $schedule->weekday === $date->dayOfWeekIso && $schedule->effective_from->lte($date) && ($schedule->effective_until === null || $date->lt($schedule->effective_until)));
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['dates' => 'Ditemukan konflik jadwal mingguan kelompok.']);
        }

        return $matches->first();
    }

    private function effectiveWeekly(Collection $scopedWeekly, Collection $globalWeekly, ?int $schoolUnitId, CarbonImmutable $date): ?AttendanceGroupWorkSchedule
    {
        $scoped = $this->weeklyForDate($scopedWeekly, $date);

        if ($scoped instanceof AttendanceGroupWorkSchedule || $schoolUnitId === null) {
            return $scoped;
        }

        return $this->weeklyForDate($globalWeekly, $date);
    }

    /**
     * @param  Collection<int, AttendanceGroupDateRule>  $scopedRules
     * @param  Collection<int, AttendanceGroupDateRule>  $globalRules
     * @return array{rule:?AttendanceGroupDateRule,scope:?string,global_rule:?AttendanceGroupDateRule,has_unit_rule:bool}
     */
    private function effectiveRule(Collection $scopedRules, Collection $globalRules, ?int $schoolUnitId): array
    {
        $scopedRule = $scopedRules->first();
        $globalRule = $schoolUnitId === null ? $scopedRule : $globalRules->first();
        $rule = $scopedRule ?? $globalRule;
        $scope = $rule === null
            ? null
            : ($scopedRule !== null ? ($schoolUnitId === null ? 'global' : 'unit') : 'global');

        return [
            'rule' => $rule,
            'scope' => $scope,
            'global_rule' => $globalRule,
            'has_unit_rule' => $schoolUnitId !== null && $scopedRule !== null,
        ];
    }

    /** @param list<string> $dates */
    private function rulesForDates(int $groupId, array $dates, ?int $schoolUnitId): Collection
    {
        return AttendanceGroupDateRule::query()
            ->with('workShift:id,code,name,start_time,end_time,ends_next_day')
            ->where('attendance_group_id', $groupId)
            ->forSchoolUnit($schoolUnitId)
            ->where(function ($query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhereDate('work_date', $date);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /** @param list<string> $dates */
    private function lockedRulesForDates(int $groupId, array $dates, ?int $schoolUnitId): Collection
    {
        return AttendanceGroupDateRule::query()
            ->where('attendance_group_id', $groupId)
            ->forSchoolUnit($schoolUnitId)
            ->where(function ($query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhereDate('work_date', $date);
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param Collection<int, AttendanceGroupDateRule> $rules */
    private function stateVersion(Collection $rules, ?int $schoolUnitId): string
    {
        return hash('sha256', json_encode([
            'school_unit_id' => $schoolUnitId,
            'rules' => $rules->map(fn (AttendanceGroupDateRule $rule): array => [$rule->id, $rule->school_unit_id, $rule->work_date?->toDateString(), $rule->rule_type?->value, $rule->work_shift_id, $rule->voided_at?->toJSON(), $rule->updated_at?->toJSON()])->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function ruleType(AttendanceGroupDateRuleType|string $type): AttendanceGroupDateRuleType
    {
        return $type instanceof AttendanceGroupDateRuleType ? $type : AttendanceGroupDateRuleType::from($type);
    }

    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi antara 3 sampai 1000 karakter.']);
        }

        return $reason;
    }

    private function shiftTime(?WorkShift $shift): string
    {
        if ($shift === null) {
            return 'Tanpa shift';
        }

        return substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : '');
    }

    private function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
