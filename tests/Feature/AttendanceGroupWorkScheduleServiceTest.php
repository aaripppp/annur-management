<?php

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceGroupWorkScheduleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Date::setTestNow('2026-11-19 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function groupScheduleAdmin(string $role = User::ROLE_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

/** @param array<string, mixed> $overrides */
function regularAttendanceGroup(array $overrides = []): AttendanceGroup
{
    return AttendanceGroup::factory()->create(array_merge([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ], $overrides));
}

/** @param array<string, mixed> $overrides */
function globalWorkShift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create(array_merge([
        'school_unit_id' => null,
        'is_active' => true,
    ], $overrides));
}

/** @return list<array{weekday:int,is_working_day:bool,work_shift_id:?int}> */
function weeklyGroupDays(WorkShift $weekdayShift, ?WorkShift $saturdayShift = null): array
{
    return collect(range(1, 7))->map(fn (int $weekday): array => [
        'weekday' => $weekday,
        'is_working_day' => $weekday <= 6,
        'work_shift_id' => $weekday <= 5 ? $weekdayShift->id : ($weekday === 6 ? ($saturdayShift ?? $weekdayShift)->id : null),
    ])->all();
}

/** @param list<array{weekday:int,is_working_day:bool,work_shift_id:?int}> $days */
function saveGroupSchedule(AttendanceGroup $group, array $days, string $date = '2026-11-19'): Collection
{
    $service = app(AttendanceGroupWorkScheduleService::class);
    $admin = groupScheduleAdmin();
    $preview = $service->preview($group->id, $days, $date, 'Penetapan jam kerja.', $admin->id);

    return $service->saveRevision($group->id, $days, $date, 'Penetapan jam kerja.', $admin->id, $preview['state_version']);
}

it('creates one complete seven day group work schedule revision', function () {
    $group = regularAttendanceGroup();
    $created = saveGroupSchedule($group, weeklyGroupDays(globalWorkShift()));

    expect($created)->toHaveCount(7)
        ->and($created->pluck('weekday')->sort()->values()->all())->toBe(range(1, 7))
        ->and($created->pluck('revision_key')->unique())->toHaveCount(1);
});

it('supports matching Monday through Friday and a different Saturday shift', function () {
    $regular = globalWorkShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $saturday = globalWorkShift(['start_time' => '07:00:00', 'end_time' => '12:00:00']);
    $created = saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays($regular, $saturday));

    expect($created->whereBetween('weekday', [1, 5])->pluck('work_shift_id')->unique()->all())->toBe([$regular->id])
        ->and($created->firstWhere('weekday', 6)->work_shift_id)->toBe($saturday->id)
        ->and($created->firstWhere('weekday', 7)->is_working_day)->toBeFalse()
        ->and($created->firstWhere('weekday', 7)->work_shift_id)->toBeNull();
});

it('rejects incomplete or duplicate weekdays', function (array $days) {
    $service = app(AttendanceGroupWorkScheduleService::class);

    expect(fn () => $service->preview(regularAttendanceGroup()->id, $days, '2026-11-19', 'Alasan valid.', groupScheduleAdmin()->id))
        ->toThrow(ValidationException::class);
})->with([
    'six days' => fn () => array_slice(weeklyGroupDays(globalWorkShift()), 0, 6),
    'duplicate day' => function () {
        $days = weeklyGroupDays(globalWorkShift());
        $days[6]['weekday'] = 6;

        return $days;
    },
]);

it('rejects inactive and unit scoped shifts', function (array $shiftOverrides) {
    $shift = globalWorkShift($shiftOverrides);

    expect(fn () => saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays($shift)))
        ->toThrow(ValidationException::class);
})->with([
    'inactive' => [['is_active' => false]],
    'unit scoped' => fn () => ['school_unit_id' => SchoolUnit::factory()->create()->id],
]);

it('rejects a working day without a shift', function () {
    $days = weeklyGroupDays(globalWorkShift());
    $days[0]['work_shift_id'] = null;

    expect(fn () => saveGroupSchedule(regularAttendanceGroup(), $days))->toThrow(ValidationException::class);
});

it('snapshots the master tolerance for working days and stores zero for nonworking days', function (int $tolerance) {
    $created = saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays(globalWorkShift(['late_tolerance_minutes' => $tolerance])));

    expect($created->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([$tolerance])
        ->and($created->where('is_working_day', false)->pluck('late_tolerance_minutes')->unique()->all())->toBe([0]);
})->with([
    'zero' => 0,
    'ten' => 10,
    'fifteen' => 15,
    'twenty' => 20,
    'maximum' => 1440,
]);

it('ignores a forged tolerance payload and uses the validated master value', function () {
    $days = weeklyGroupDays(globalWorkShift(['late_tolerance_minutes' => 20]));

    foreach ($days as $index => $day) {
        $days[$index]['late_tolerance_minutes'] = $day['is_working_day'] ? 999 : 555;
    }

    $created = saveGroupSchedule(regularAttendanceGroup(), $days);

    expect($created->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20])
        ->and($created->where('is_working_day', false)->pluck('late_tolerance_minutes')->unique()->all())->toBe([0]);
});

it('snapshots the tolerance from a unit scoped shift for a scoped schedule', function () {
    $unit = SchoolUnit::factory()->create();
    $shift = globalWorkShift(['school_unit_id' => $unit->id, 'late_tolerance_minutes' => 20]);
    $group = regularAttendanceGroup();
    $admin = groupScheduleAdmin();
    $days = weeklyGroupDays($shift);
    $service = app(AttendanceGroupWorkScheduleService::class);
    $preview = $service->preview($group->id, $days, '2026-11-19', 'Jadwal unit.', $admin->id, $unit->id);
    $created = $service->saveRevision($group->id, $days, '2026-11-19', 'Jadwal unit.', $admin->id, $preview['state_version'], $unit->id);

    expect(collect($preview['days'])->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20])
        ->and($created->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20])
        ->and($created->where('is_working_day', false)->pluck('late_tolerance_minutes')->unique()->all())->toBe([0])
        ->and($created->pluck('school_unit_id')->unique()->all())->toBe([$unit->id]);
});

it('rejects an invalid persisted master tolerance without creating rows', function () {
    $shift = globalWorkShift();
    DB::table('work_shifts')->where('id', $shift->id)->update(['late_tolerance_minutes' => 1441]);

    expect(fn () => saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays($shift)))
        ->toThrow(ValidationException::class, 'Toleransi keterlambatan master shift')
        ->and(AttendanceGroupWorkSchedule::query()->count())->toBe(0);
});

it('keeps the old snapshot when the master changes and snapshots the new revision', function () {
    $shift = globalWorkShift(['late_tolerance_minutes' => 0]);
    $group = regularAttendanceGroup();
    $oldRows = saveGroupSchedule($group, weeklyGroupDays($shift));

    $shift->update(['late_tolerance_minutes' => 20]);

    $service = app(AttendanceGroupWorkScheduleService::class);
    $admin = groupScheduleAdmin();
    $days = weeklyGroupDays($shift);
    $preview = $service->preview($group->id, $days, '2026-12-01', 'Revisi toleransi.', $admin->id);
    $newRows = $service->saveRevision($group->id, $days, '2026-12-01', 'Revisi toleransi.', $admin->id, $preview['state_version']);

    expect($oldRows->where('is_working_day', true)->map->fresh()->pluck('late_tolerance_minutes')->unique()->all())->toBe([0])
        ->and($newRows->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20]);
});

it('rejects a preview when the master tolerance changes before save', function () {
    $shift = globalWorkShift(['late_tolerance_minutes' => 10]);
    $group = regularAttendanceGroup();
    $admin = groupScheduleAdmin();
    $days = weeklyGroupDays($shift);
    $service = app(AttendanceGroupWorkScheduleService::class);
    $preview = $service->preview($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id);

    $shift->update(['late_tolerance_minutes' => 20]);

    expect(fn () => $service->saveRevision($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id, $preview['state_version']))
        ->toThrow(ValidationException::class, 'Data jadwal berubah sejak pratinjau')
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(0);

    $freshPreview = $service->preview($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id);
    $created = $service->saveRevision($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id, $freshPreview['state_version']);

    expect($created->where('is_working_day', true)->pluck('late_tolerance_minutes')->unique()->all())->toBe([20]);
});

it('rejects an overlapping revision at the same effective date', function () {
    $group = regularAttendanceGroup();
    $days = weeklyGroupDays(globalWorkShift());
    saveGroupSchedule($group, $days);
    $service = app(AttendanceGroupWorkScheduleService::class);

    expect(fn () => $service->preview($group->id, $days, '2026-11-19', 'Tanggal sama.', groupScheduleAdmin()->id))
        ->toThrow(ValidationException::class);
});

it('uses half open boundaries and preserves historical rows on a future revision', function () {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $group = regularAttendanceGroup();
    $oldShift = globalWorkShift(['start_time' => '07:00:00', 'end_time' => '15:30:00']);
    $newShift = globalWorkShift(['start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $oldRows = saveGroupSchedule($group, weeklyGroupDays($oldShift));
    $admin = groupScheduleAdmin();
    $newDays = weeklyGroupDays($newShift);
    $preview = $service->preview($group->id, $newDays, '2026-12-01', 'Perubahan jam Desember.', $admin->id);
    $newRows = $service->saveRevision($group->id, $newDays, '2026-12-01', 'Perubahan jam Desember.', $admin->id, $preview['state_version']);

    expect($oldRows->first()->refresh()->effective_until->toDateString())->toBe('2026-12-01')
        ->and($oldRows->first()->work_shift_id)->toBe($oldShift->id)
        ->and($newRows->first()->effective_from->toDateString())->toBe('2026-12-01')
        ->and($service->effectiveRevision($group->id, '2026-11-30')->first()->work_shift_id)->toBe($oldShift->id)
        ->and($service->effectiveRevision($group->id, '2026-12-01')->first()->work_shift_id)->toBe($newShift->id)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(14);
});

it('rejects retroactive revisions', function () {
    expect(fn () => saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays(globalWorkShift()), '2026-11-18'))
        ->toThrow(ValidationException::class);
});

it('rejects stale preview state and protects against double submit', function () {
    $service = app(AttendanceGroupWorkScheduleService::class);
    $group = regularAttendanceGroup();
    $days = weeklyGroupDays(globalWorkShift());
    $admin = groupScheduleAdmin();
    $preview = $service->preview($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id);
    $service->saveRevision($group->id, $days, '2026-11-19', 'Penetapan awal.', $admin->id, $preview['state_version']);

    expect(fn () => $service->saveRevision($group->id, $days, '2026-11-19', 'Duplikat.', $admin->id, $preview['state_version']))
        ->toThrow(ValidationException::class)
        ->and(AttendanceGroupWorkSchedule::query()->where('attendance_group_id', $group->id)->count())->toBe(7);
});

it('accepts active required regular groups and rejects shift or non attendance groups', function (AttendanceGroup $group, bool $accepted) {
    $action = fn () => saveGroupSchedule($group, weeklyGroupDays(globalWorkShift()));

    if ($accepted) {
        expect($action())->toHaveCount(7);
    } else {
        expect($action)->toThrow(ValidationException::class);
    }
})->with([
    'regular' => fn () => [regularAttendanceGroup(), true],
    'shift' => fn () => [regularAttendanceGroup(['schedule_mode' => AttendanceScheduleMode::Shift]), false],
    'non attendance' => fn () => [regularAttendanceGroup(['is_attendance_required' => false]), false],
]);

it('rejects unauthorized actors at the service boundary', function () {
    $employeeUser = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_active' => true]);

    expect(fn () => app(AttendanceGroupWorkScheduleService::class)->preview(
        regularAttendanceGroup()->id,
        weeklyGroupDays(globalWorkShift()),
        '2026-11-19',
        'Tidak berwenang.',
        $employeeUser->id,
    ))->toThrow(ValidationException::class);
});

it('prevents changing time on a shift already used by group history', function () {
    $shift = globalWorkShift();
    saveGroupSchedule(regularAttendanceGroup(), weeklyGroupDays($shift));

    expect(fn () => $shift->update(['start_time' => '08:00:00']))->toThrow(InvalidArgumentException::class);
});
