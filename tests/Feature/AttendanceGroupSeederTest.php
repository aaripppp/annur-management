<?php

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use Database\Seeders\AttendanceGroupSeeder;
use Illuminate\Database\QueryException;

it('seeds the six canonical attendance groups with correct flags', function () {
    $this->seed(AttendanceGroupSeeder::class);

    $expected = [
        'guru' => ['Guru', AttendanceScheduleMode::Regular, true],
        'tu' => ['TU', AttendanceScheduleMode::Regular, true],
        'direktorat' => ['Direktorat', AttendanceScheduleMode::Regular, true],
        'ob' => ['OB', AttendanceScheduleMode::Regular, true],
        'satpam' => ['Satpam', AttendanceScheduleMode::Shift, true],
        'non_attendance' => ['Tidak Wajib Absensi', AttendanceScheduleMode::Regular, false],
    ];

    $groups = AttendanceGroup::query()->orderBy('id')->get()->keyBy('code');

    expect($groups)->toHaveCount(6);

    foreach ($expected as $code => [$name, $mode, $required]) {
        expect($groups->get($code))
            ->name->toBe($name)
            ->schedule_mode->toBe($mode)
            ->is_attendance_required->toBe($required)
            ->is_active->toBeTrue();
    }
});

it('is safe to run the attendance group seeder repeatedly', function () {
    $this->seed(AttendanceGroupSeeder::class);
    $this->seed(AttendanceGroupSeeder::class);

    expect(AttendanceGroup::query()->count())->toBe(6)
        ->and(AttendanceGroup::query()->where('code', 'satpam')->first())
        ->schedule_mode->toBe(AttendanceScheduleMode::Shift);
});

it('enforces unique attendance group codes', function () {
    $this->seed(AttendanceGroupSeeder::class);

    expect(fn () => AttendanceGroup::factory()->create(['code' => 'guru']))
        ->toThrow(QueryException::class);
});

it('only accepts supported schedule modes', function () {
    expect(AttendanceScheduleMode::options())->toBe([
        'regular' => 'Reguler',
        'shift' => 'Shift',
    ]);

    expect(AttendanceScheduleMode::tryFrom('elastic'))->toBeNull();
});
