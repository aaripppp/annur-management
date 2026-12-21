<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\EmployeeAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    Storage::fake('local');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} */
function gps2bEmployee(string $workDate = '2026-12-01'): array
{
    $actor = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    $employee = Employee::factory()->create([
        'user_id' => $actor->id,
        'joined_at' => '2025-01-01',
        'is_active' => true,
    ]);
    $unit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $location = AttendanceLocation::factory()->create([
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $location->schoolUnits()->attach($unit);

    return compact('actor', 'employee', 'unit', 'location');
}

/** @param array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} $context */
function gps2bRegularSchedule(array $context, string $workDate = '2026-12-01', array $shiftAttributes = [], array $scheduleAttributes = []): WorkShift
{
    $shift = WorkShift::factory()->create(array_merge([
        'school_unit_id' => $context['unit']->id,
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ], $shiftAttributes));
    $date = CarbonImmutable::parse($workDate, 'Asia/Jakarta');
    EmployeeWorkSchedule::factory()->create(array_merge([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => $date->dayOfWeekIso,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ], $scheduleAttributes));

    return $shift;
}

/** @param array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} $context */
function gps2bShiftEmployee(array $context): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $context['employee']->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);

    return $group;
}

function gps2bAllowShifts(AttendanceGroup $group, WorkShift ...$shifts): void
{
    foreach ($shifts as $shift) {
        $group->allowedShifts()->syncWithoutDetaching([$shift->id]);
    }
}

function gps2bSelfie(string $name = 'selfie.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 640, 480);
}

/** @param array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation} $context */
function gps2bCheckIn(array $context, ?int $shiftId = null): EmployeeAttendance
{
    return app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'],
        -6.2000000,
        106.8166667,
        10,
        gps2bSelfie(),
        $shiftId,
    );
}

/** @return array{unit: SchoolUnit, location: AttendanceLocation} */
function gps2c1UnitWithLocation(string $name, float $latitude, float $longitude, int $radiusMeters = 100): array
{
    $unit = SchoolUnit::factory()->create(['name' => $name, 'is_active' => true]);
    $location = AttendanceLocation::factory()->create([
        'name' => $name.' Gate',
        'latitude' => $latitude,
        'longitude' => $longitude,
        'radius_meters' => $radiusMeters,
        'is_active' => true,
    ]);
    $location->schoolUnits()->attach($unit);

    return compact('unit', 'location');
}

function gps2c1AssignUnit(Employee $employee, SchoolUnit $unit): void
{
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
}

function gps2c3LocationForUnit(
    SchoolUnit $unit,
    string $name,
    float $latitude,
    float $longitude,
): AttendanceLocation {
    $location = AttendanceLocation::factory()->create([
        'name' => $name,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $location->schoolUnits()->attach($unit);

    return $location;
}

/**
 * @param  array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation}  $context
 */
function gps2c1CheckIn(
    array $context,
    ?int $shiftId,
    float $latitude,
    float $longitude,
    float $accuracyMeters = 10,
): EmployeeAttendance {
    return app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'],
        $latitude,
        $longitude,
        $accuracyMeters,
        gps2bSelfie(),
        $shiftId,
    );
}

/**
 * @param  array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation}  $context
 */
function gps2c1CheckOut(
    array $context,
    int $attendanceId,
    float $latitude,
    float $longitude,
    float $accuracyMeters = 10,
    string $selfieName = 'out.jpg',
): EmployeeAttendance {
    return app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'],
        $attendanceId,
        $latitude,
        $longitude,
        $accuracyMeters,
        gps2bSelfie($selfieName),
    );
}

/**
 * @param  array{actor: User, employee: Employee, unit: SchoolUnit, location: AttendanceLocation}  $context
 * @return array<string, mixed>
 */
function gps2bOverview(array $context): array
{
    return app(EmployeeAttendanceService::class)->overview($context['actor']);
}

/** @param array<string, mixed> $overview */
function gps2bShiftOption(array $overview, int $shiftId): ?array
{
    foreach ($overview['shift_options'] ?? [] as $option) {
        if (is_array($option) && ($option['shift_id'] ?? null) === $shiftId) {
            return $option;
        }
    }

    return null;
}

it('checks in a regular employee from the effective schedule with a zero tolerance snapshot', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:15:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $shift = gps2bRegularSchedule($context, shiftAttributes: ['late_tolerance_minutes' => 120]);

    $attendance = gps2bCheckIn($context);

    expect($attendance->attendance_source)->toBe(AttendanceSource::RegularSchedule)
        ->and($attendance->work_shift_id)->toBe($shift->id)
        ->and($attendance->late_tolerance_minutes)->toBe(0)
        ->and($attendance->check_in_at->toDateTimeString())->toBe('2026-12-01 07:15:00');
});

it('checks in regular employees using the resolved schedule snapshot', function (int $tolerance) {
    CarbonImmutable::setTestNow('2026-12-01 07:15:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $shift = gps2bRegularSchedule(
        $context,
        shiftAttributes: ['late_tolerance_minutes' => 30],
        scheduleAttributes: ['late_tolerance_minutes' => $tolerance],
    );

    $attendance = gps2bCheckIn($context);

    expect($attendance->attendance_source)->toBe(AttendanceSource::RegularSchedule)
        ->and($attendance->work_shift_id)->toBe($shift->id)
        ->and($attendance->late_tolerance_minutes)->toBe($tolerance);
})->with([
    'zero' => 0,
    'ten' => 10,
    'twenty' => 20,
    'maximum' => 1440,
]);

it('checks in from a group weekly schedule using its historical snapshot instead of the current master', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:15:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = AttendanceGroup::factory()->create([
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $context['employee']->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2025-01-01',
    ]);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 20,
    ]);
    AttendanceGroupWorkSchedule::factory()->create([
        'attendance_group_id' => $group->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 2,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'late_tolerance_minutes' => 10,
        'effective_from' => '2025-01-01',
    ]);

    $attendance = gps2bCheckIn($context);

    expect($attendance->work_shift_id)->toBe($shift->id)
        ->and($attendance->late_tolerance_minutes)->toBe(10);
});

it('keeps the existing regular fallback for a custom time exception without WorkShift', function () {
    CarbonImmutable::setTestNow('2026-12-01 08:15:00 Asia/Jakarta');
    $context = gps2bEmployee();
    ScheduleException::factory()->additionalCustomTime()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'work_date' => '2026-12-01',
        'custom_start_time' => '08:00:00',
        'custom_end_time' => '12:00:00',
        'late_tolerance_minutes' => null,
    ]);

    $attendance = gps2bCheckIn($context);

    expect($attendance->work_shift_id)->toBeNull()
        ->and($attendance->scheduled_start_at->toDateTimeString())->toBe('2026-12-01 08:00:00')
        ->and($attendance->late_tolerance_minutes)->toBe(0);
});

it('rejects regular check in without an effective schedule including a holiday without an added schedule', function (bool $withHoliday) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    if ($withHoliday) {
        ScheduleException::factory()->create([
            'employee_id' => $context['employee']->id,
            'school_unit_id' => $context['unit']->id,
            'work_date' => '2026-12-01',
            'exception_type' => 'day_off',
            'work_shift_id' => null,
        ]);
    }

    expect(fn () => gps2bCheckIn($context))
        ->toThrow(ValidationException::class, 'Tidak ada jadwal efektif');
})->with([
    'no schedule' => false,
    'holiday' => true,
]);

it('enforces inclusive minus 120 minutes and exclusive scheduled end for check in', function (string $time, bool $accepted) {
    CarbonImmutable::setTestNow("2026-12-01 {$time} Asia/Jakarta");
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);

    $attempt = fn () => gps2bCheckIn($context);

    if ($accepted) {
        expect($attempt())->toBeInstanceOf(EmployeeAttendance::class);
    } else {
        expect($attempt)->toThrow(ValidationException::class);
    }
})->with([
    'exactly 120 minutes early' => ['05:00:00', true],
    'one second too early' => ['04:59:59', false],
    'one second before end' => ['14:59:59', true],
    'exactly at end' => ['15:00:00', false],
]);

it('accepts an authorized active selected shift and snapshots the fifteen minute tolerance', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:15:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2bCheckIn($context, $shift->id);

    expect($attendance->attendance_source)->toBe(AttendanceSource::SelectedShift)
        ->and($attendance->occurrence_key)->toBe("selected-shift:2026-12-01:shift:{$shift->id}")
        ->and($attendance->late_tolerance_minutes)->toBe(15);
});

it('uses the selected WorkShift tolerance consistently in the PWA projection and check in snapshot', function (int $tolerance) {
    CarbonImmutable::setTestNow('2026-12-01 07:16:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => $tolerance,
    ]);
    gps2bAllowShifts($group, $shift);

    $option = gps2bShiftOption(gps2bOverview($context), $shift->id);
    $attendance = gps2bCheckIn($context, $shift->id);

    expect($option['late_tolerance_minutes'])->toBe($tolerance)
        ->and($attendance->late_tolerance_minutes)->toBe($tolerance)
        ->and($attendance->work_date->toDateString())->toBe('2026-12-01')
        ->and($attendance->occurrence_key)->toBe("selected-shift:2026-12-01:shift:{$shift->id}")
        ->and($attendance->check_in_at->toDateTimeString())->toBe('2026-12-01 07:16:00');
})->with([
    'zero minutes' => 0,
    'ten minutes' => 10,
    'default fifteen minutes' => 15,
    'twenty minutes' => 20,
]);

it('keeps an existing snapshot after the master tolerance changes and uses the new value for a later check in', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $firstContext = gps2bEmployee();
    $firstGroup = gps2bShiftEmployee($firstContext);
    $globalShift = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    gps2bAllowShifts($firstGroup, $globalShift);
    $historicalAttendance = gps2bCheckIn($firstContext, $globalShift->id);

    $globalShift->update(['late_tolerance_minutes' => 20]);

    $secondContext = gps2bEmployee();
    $secondGroup = gps2bShiftEmployee($secondContext);
    gps2bAllowShifts($secondGroup, $globalShift);
    $newOption = gps2bShiftOption(gps2bOverview($secondContext), $globalShift->id);
    $newAttendance = gps2bCheckIn($secondContext, $globalShift->id);

    expect($historicalAttendance->fresh()?->late_tolerance_minutes)->toBe(15)
        ->and($newOption['late_tolerance_minutes'])->toBe(20)
        ->and($newAttendance->late_tolerance_minutes)->toBe(20)
        ->and($newAttendance->school_unit_id)->toBeNull();
});

it('rejects a selected shift with an invalid persisted tolerance without silently falling back', function (int $invalidTolerance) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);
    DB::table('work_shifts')->where('id', $shift->id)->update([
        'late_tolerance_minutes' => $invalidTolerance,
    ]);

    expect(fn () => gps2bOverview($context))
        ->toThrow(ValidationException::class, 'Toleransi keterlambatan shift tidak valid')
        ->and(EmployeeAttendance::query()->count())->toBe(0);
})->with([
    'negative' => -1,
    'over business maximum' => 1441,
]);

it('rejects a selected shift belonging to a unit outside every active assignment', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit()->create();
    gps2bAllowShifts($group, $shift);

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'Shift tidak tersedia');
});

it('supports two non-overlapping selected shifts on the same work date and rejects the same shift twice', function () {
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '06:00:00',
        'end_time' => '10:00:00',
        'late_tolerance_minutes' => 10,
    ]);
    $second = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '12:00:00',
        'end_time' => '16:00:00',
        'late_tolerance_minutes' => 20,
    ]);
    gps2bAllowShifts($group, $first, $second);

    CarbonImmutable::setTestNow('2026-12-01 06:00:00 Asia/Jakarta');
    $firstAttendance = gps2bCheckIn($context, $first->id);
    CarbonImmutable::setTestNow('2026-12-01 10:00:00 Asia/Jakarta');
    app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'], $firstAttendance->id, -6.2, 106.8166667, 10, gps2bSelfie('out.jpg'),
    );
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 Asia/Jakarta');
    $secondAttendance = gps2bCheckIn($context, $second->id);

    expect($secondAttendance->id)->not->toBe($firstAttendance->id)
        ->and($firstAttendance->late_tolerance_minutes)->toBe(10)
        ->and($secondAttendance->late_tolerance_minutes)->toBe(20)
        ->and(EmployeeAttendance::query()->where('employee_id', $context['employee']->id)->count())->toBe(2)
        ->and(fn () => gps2bCheckIn($context, $second->id))
        ->toThrow(ValidationException::class, 'sudah tercatat');
});

it('blocks a next shift during the previous checkout window but not after that deadline', function (bool $expired) {
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $second = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => $expired ? '17:01:00' : '15:00:00',
        'end_time' => '23:00:00',
    ]);
    gps2bAllowShifts($group, $first, $second);
    EmployeeAttendance::factory()->selectedShift($first)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);
    CarbonImmutable::setTestNow($expired
        ? '2026-12-01 17:01:00 Asia/Jakarta'
        : '2026-12-01 15:00:00 Asia/Jakarta');

    $attempt = fn () => gps2bCheckIn($context, $second->id);

    if ($expired) {
        expect($attempt())->toBeInstanceOf(EmployeeAttendance::class);
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'wajib check-out');
    }
})->with([
    'still open' => false,
    'expired' => true,
]);

it('allows a regular check in the next day after a missed checkout without mutating the previous session', function () {
    $context = gps2bEmployee();
    $shift = gps2bRegularSchedule($context, '2026-12-01');
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 3,
        'work_shift_id' => $shift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ]);

    CarbonImmutable::setTestNow('2026-12-01 07:15:00 Asia/Jakarta');
    $yesterday = gps2bCheckIn($context);

    expect($yesterday->work_date->toDateString())->toBe('2026-12-01')
        ->and($yesterday->check_out_at)->toBeNull();

    $yesterdayKey = $yesterday->occurrence_key;

    // Yesterday's checkout deadline was 15:00 + 120 minutes, so the next day's
    // 05:00 check-in window opens long after it has expired.
    CarbonImmutable::setTestNow('2026-12-02 07:15:00 Asia/Jakarta');
    $today = gps2bCheckIn($context);

    expect($today->id)->not->toBe($yesterday->id)
        ->and($today->work_date->toDateString())->toBe('2026-12-02')
        ->and($today->attendance_source)->toBe(AttendanceSource::RegularSchedule)
        ->and($today->occurrence_key)->toBe(EmployeeAttendance::regularOccurrenceKey('2026-12-02'))
        ->and($today->occurrence_key)->not->toBe($yesterdayKey)
        ->and($today->check_out_at)->toBeNull();

    $yesterday->refresh();

    expect($yesterday->check_out_at)->toBeNull()
        ->and($yesterday->check_in_at->toDateTimeString())->toBe('2026-12-01 07:15:00')
        ->and(EmployeeAttendance::query()->where('employee_id', $context['employee']->id)->count())->toBe(2);
});

it('blocks a regular next day check in while the previous session is still inside the checkout window and allows it after the deadline', function (bool $expired) {
    $context = gps2bEmployee();
    $overnightShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '18:00:00',
        'end_time' => '02:00:00',
        'ends_next_day' => true,
    ]);
    $morningShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '05:00:00',
        'end_time' => '13:00:00',
        'ends_next_day' => false,
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 2,
        'work_shift_id' => $overnightShift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ]);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $context['unit']->id,
        'weekday' => 3,
        'work_shift_id' => $morningShift->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_working_day' => true,
    ]);
    EmployeeAttendance::factory()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => $overnightShift->id,
        'scheduled_start_at' => '2026-12-01 18:00:00',
        'scheduled_end_at' => '2026-12-02 02:00:00',
        'late_tolerance_minutes' => 0,
        'check_in_at' => '2026-12-01 18:05:00',
        'check_out_at' => null,
    ]);

    // Previous deadline is 02:00 + 120 minutes = 04:00. The next day's window
    // is already open at 03:00, so only the still-open session blocks early.
    CarbonImmutable::setTestNow($expired
        ? '2026-12-02 04:01:00 Asia/Jakarta'
        : '2026-12-02 03:30:00 Asia/Jakarta');

    $attempt = fn () => gps2bCheckIn($context);

    if ($expired) {
        $today = $attempt();

        expect($today->work_date->toDateString())->toBe('2026-12-02')
            ->and($today->check_in_at->toDateTimeString())->toBe('2026-12-02 04:01:00');
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'wajib check-out');
    }
})->with([
    'still open' => false,
    'expired' => true,
]);

it('uses the shift start date as work date for an overnight selected shift', function () {
    CarbonImmutable::setTestNow('2026-12-02 01:00:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
        'late_tolerance_minutes' => 10,
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2bCheckIn($context, $shift->id);

    expect($attendance->work_date->toDateString())->toBe('2026-12-01')
        ->and($attendance->scheduled_end_at->toDateTimeString())->toBe('2026-12-02 07:00:00')
        ->and($attendance->late_tolerance_minutes)->toBe(10);
});

it('blocks another session after an early check in even before the first shift starts', function () {
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $futureShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '15:00:00',
        'end_time' => '23:00:00',
    ]);
    $earlierShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $futureShift, $earlierShift);

    CarbonImmutable::setTestNow('2026-12-01 13:00:00 Asia/Jakarta');
    gps2bCheckIn($context, $futureShift->id);
    CarbonImmutable::setTestNow('2026-12-01 14:00:00 Asia/Jakarta');

    expect(fn () => gps2bCheckIn($context, $earlierShift->id))
        ->toThrow(ValidationException::class, 'wajib check-out');
});

it('rejects an active same-unit shift that is not explicitly allowed for the group', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $allowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Satpam Diizinkan',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $notAllowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Guru Satu Unit',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $allowed);

    expect(fn () => gps2bCheckIn($context, $notAllowed->id))
        ->toThrow(ValidationException::class, 'tidak diizinkan')
        ->and(gps2bCheckIn($context, $allowed->id)->work_shift_id)->toBe($allowed->id);
});

it('rejects a shift whose permission was revoked before submit', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);
    expect($overview['eligible_shifts'])->not->toBeEmpty();

    $group->allowedShifts()->detach($shift->id);

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'tidak diizinkan')
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('fails closed for a shift group without allowed shifts instead of using every active shift', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bShiftEmployee($context);
    $unitShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $globalShift = WorkShift::factory()->create([
        'name' => 'Shift Global Tanpa Izin',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

    expect($overview['eligible_shifts'])->toBe([])
        ->and($overview['shift_options'])->toBe([])
        ->and($overview['action'])->toBeNull()
        ->and($overview['status']['code'])->toBe('no_allowed_shift');

    expect(fn () => gps2bCheckIn($context, $unitShift->id))
        ->toThrow(ValidationException::class, 'tidak diizinkan');
    expect(fn () => gps2bCheckIn($context, $globalShift->id))
        ->toThrow(ValidationException::class, 'tidak diizinkan');
});

it('fails closed and reports missing migration when the allowed shift table is unavailable', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    Schema::rename('attendance_group_allowed_shifts', 'attendance_group_allowed_shifts_unavailable');

    try {
        $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

        expect($overview['eligible_shifts'])->toBe([])
            ->and($overview['shift_options'])->toBe([])
            ->and($overview['action'])->toBeNull()
            ->and($overview['status']['code'])->toBe('shift_configuration_missing')
            ->and($overview['shift_configuration_notice'])->toContain('Migration konfigurasi');

        expect(fn () => gps2bCheckIn($context, $shift->id))
            ->toThrow(ValidationException::class, 'Migration konfigurasi')
            ->and(EmployeeAttendance::query()->count())->toBe(0);
    } finally {
        Schema::rename('attendance_group_allowed_shifts_unavailable', 'attendance_group_allowed_shifts');
    }
});

it('rejects inactive allowed shifts and fake shift identifiers', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $inactive = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
        'is_active' => false,
    ]);
    gps2bAllowShifts($group, $inactive);

    expect(fn () => gps2bCheckIn($context, $inactive->id))
        ->toThrow(ValidationException::class, 'tidak valid atau tidak aktif');
    expect(fn () => gps2bCheckIn($context, 999999))
        ->toThrow(ValidationException::class, 'tidak valid atau tidak aktif');
});

it('rejects an allowed shift from a unit outside every effective assignment', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $unassignedUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $shift = WorkShift::factory()->forUnit($unassignedUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'unit tugas')
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('does not grant a multi-unit employee access to a shift from an unassigned unit', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $secondUnit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $secondUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $unassignedUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $shift = WorkShift::factory()->forUnit($unassignedUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'unit tugas')
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('keeps the shift check in window and GPS selfie validation enforced', function () {
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'window check-in');

    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');

    expect(fn () => app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'], -6.21, 106.8166667, 10, gps2bSelfie(), $shift->id,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'], -6.2, 106.8166667, 10, null, $shift->id,
    ))->toThrow(ValidationException::class, 'Selfie wajib');
});

it('still rejects overlapping scheduled sessions after the previous session is checked out', function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $overlapping = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '14:00:00',
        'end_time' => '22:00:00',
    ]);
    gps2bAllowShifts($group, $first, $overlapping);
    EmployeeAttendance::factory()->selectedShift($first)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => '2026-12-01 15:00:00',
    ]);

    expect(fn () => gps2bCheckIn($context, $overlapping->id))
        ->toThrow(ValidationException::class, 'bertumpang tindih');
});

it('keeps an existing shift session check-out working after permission is revoked', function () {
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => null,
    ]);
    $group->allowedShifts()->detach($shift->id);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'], $attendance->id, -6.2, 106.8166667, 10, gps2bSelfie('out.jpg'),
    );

    expect($checkedOut->check_out_at->toDateTimeString())->toBe('2026-12-01 15:00:00')
        ->and($checkedOut->work_shift_id)->toBe($shift->id)
        ->and($checkedOut->work_date->toDateString())->toBe('2026-12-01')
        ->and($checkedOut->scheduled_start_at->toDateTimeString())->toBe('2026-12-01 07:00:00')
        ->and($checkedOut->scheduled_end_at->toDateTimeString())->toBe('2026-12-01 15:00:00');
});

it('enforces the inclusive checkout window boundaries', function (string $time, bool $accepted) {
    CarbonImmutable::setTestNow("2026-12-01 {$time} Asia/Jakarta");
    $context = gps2bEmployee();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 15:00:00',
        'check_in_at' => '2026-12-01 07:00:00',
    ]);

    $attempt = fn () => app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'], $attendance->id, -6.2, 106.8166667, 10, gps2bSelfie(),
    );

    if ($accepted) {
        expect($attempt()->check_out_at->toDateTimeString())->toBe("2026-12-01 {$time}");
    } else {
        expect($attempt)->toThrow(ValidationException::class);
        expect($attendance->fresh()->check_out_at)->toBeNull();
    }
})->with([
    'before end' => ['14:59:59', false],
    'at end' => ['15:00:00', true],
    'at deadline' => ['17:00:00', true],
    'after deadline' => ['17:00:01', false],
]);

it('validates radius accuracy active locations and all active employee units', function (string $case, bool $accepted) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);
    $latitude = -6.2;
    $accuracy = 10.0;

    if ($case === 'outside') {
        $latitude = -6.21;
    } elseif ($case === 'accuracy') {
        $accuracy = 100.01;
    } elseif ($case === 'accuracy zero') {
        $accuracy = 0;
    } elseif ($case === 'inactive') {
        $context['location']->update(['is_active' => false]);
    } elseif ($case === 'second unit') {
        $context['location']->schoolUnits()->detach();
        $secondUnit = SchoolUnit::factory()->create(['is_active' => true]);
        EmployeeUnit::factory()->create([
            'employee_id' => $context['employee']->id,
            'school_unit_id' => $secondUnit->id,
            'effective_from' => '2025-01-01',
            'effective_until' => null,
        ]);
        $context['location']->schoolUnits()->attach($secondUnit);
    }

    $attempt = fn () => app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'], $latitude, 106.8166667, $accuracy, gps2bSelfie(),
    );

    if ($accepted) {
        expect($attempt()->check_in_location_id)->toBe($context['location']->id);
    } else {
        expect($attempt)->toThrow(ValidationException::class);
    }
})->with([
    'inside radius' => ['inside', true],
    'outside radius' => ['outside', false],
    'accuracy above 100' => ['accuracy', false],
    'accuracy zero' => ['accuracy zero', false],
    'inactive location' => ['inactive', false],
    'valid second active unit' => ['second unit', true],
]);

it('selects the nearest eligible location from multiple active units', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);
    $context['location']->update(['latitude' => -6.2005]);
    $secondUnit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $secondUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $nearest = AttendanceLocation::factory()->create([
        'latitude' => -6.2001,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $nearest->schoolUnits()->attach($secondUnit);

    $attendance = gps2bCheckIn($context);

    expect($attendance->check_in_location_id)->toBe($nearest->id)
        ->and((float) $attendance->check_in_distance_meters)->toBeLessThan(20);
});

it('scopes a selected shift check-in GPS to the selected shift unit', function (
    bool $shiftOnSecondUnit,
    bool $atShiftUnit,
    bool $accepted,
) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $shiftUnit = $shiftOnSecondUnit ? $second['unit'] : $context['unit'];
    $shiftLocation = $shiftOnSecondUnit ? $second['location'] : $context['location'];
    $otherLocation = $shiftOnSecondUnit ? $context['location'] : $second['location'];

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $target = $atShiftUnit ? $shiftLocation : $otherLocation;
    $attempt = fn () => gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $target->latitude,
        (float) $target->longitude,
    );

    if ($accepted) {
        $attendance = $attempt();

        expect($attendance->school_unit_id)->toBe($shiftUnit->id)
            ->and($attendance->check_in_location_id)->toBe($shiftLocation->id);
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'di luar radius')
            ->and(EmployeeAttendance::query()->count())->toBe(0);
    }
})->with([
    'shift SD at SD' => [false, true, true],
    'shift SD at Yayasan' => [false, false, false],
    'shift Yayasan at Yayasan' => [true, true, true],
    'shift Yayasan at SD' => [true, false, false],
]);

it('fails closed when the selected shift unit has no active location', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $unitWithoutLocation = SchoolUnit::factory()->create(['is_active' => true]);
    gps2c1AssignUnit($context['employee'], $unitWithoutLocation);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($unitWithoutLocation)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    expect(fn () => gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    ))
        ->toThrow(ValidationException::class, 'Lokasi absensi untuk unit shift ini belum tersedia.')
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('selects the nearest active location of the selected shift unit and ignores other units', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $shiftUnit = gps2c1UnitWithLocation('Unit Shift 2C1', -6.2001, 106.8166667);
    gps2c1AssignUnit($context['employee'], $shiftUnit['unit']);
    $otherUnit = gps2c1UnitWithLocation('Unit Lain 2C1', -6.1999, 106.8166667);
    gps2c1AssignUnit($context['employee'], $otherUnit['unit']);
    $fartherSameUnit = AttendanceLocation::factory()->create([
        'latitude' => -6.2005,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $fartherSameUnit->schoolUnits()->attach($shiftUnit['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn($context, $shift->id, -6.2, 106.8166667);

    expect($attendance->check_in_location_id)->toBe($shiftUnit['location']->id)
        ->and($attendance->check_in_location_id)->not->toBe($otherUnit['location']->id)
        ->and((float) $attendance->check_in_distance_meters)->toBeLessThan(20);
});

it('accepts a location shared between two units for either unit shift', function (bool $shiftOnSecondUnit) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan Shared 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);
    $context['location']->schoolUnits()->attach($second['unit']);

    $shiftUnit = $shiftOnSecondUnit ? $second['unit'] : $context['unit'];
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    expect($attendance->school_unit_id)->toBe($shiftUnit->id)
        ->and($attendance->check_in_location_id)->toBe($context['location']->id);
})->with([
    'primary unit shift' => [false],
    'second unit shift' => [true],
]);

it('keeps the global shift location policy and null unit snapshot', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan Global 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    expect($attendance->attendance_source)->toBe(AttendanceSource::SelectedShift)
        ->and($attendance->school_unit_id)->toBeNull()
        ->and($attendance->check_in_location_id)->toBe($second['location']->id);
});

it('enforces radius accuracy and active location inside the selected shift unit', function (string $case) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $shiftUnit = gps2c1UnitWithLocation('Unit Shift 2C1', -6.2, 106.8166667);
    gps2c1AssignUnit($context['employee'], $shiftUnit['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $latitude = -6.2;
    $accuracy = 10.0;

    if ($case === 'outside') {
        $latitude = -6.21;
    } elseif ($case === 'accuracy') {
        $accuracy = 100.01;
    } elseif ($case === 'inactive') {
        $shiftUnit['location']->update(['is_active' => false]);
    }

    expect(fn () => gps2c1CheckIn($context, $shift->id, $latitude, 106.8166667, $accuracy))
        ->toThrow(ValidationException::class)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
})->with([
    'outside radius' => ['outside'],
    'poor accuracy' => ['accuracy'],
    'inactive location' => ['inactive'],
]);

it('keeps an overnight selected shift scoped to its unit location', function () {
    CarbonImmutable::setTestNow('2026-12-02 01:00:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $shiftUnit = gps2c1UnitWithLocation('Unit Malam 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $shiftUnit['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $shiftUnit['location']->latitude,
        (float) $shiftUnit['location']->longitude,
    );

    expect($attendance->work_date->toDateString())->toBe('2026-12-01')
        ->and($attendance->school_unit_id)->toBe($shiftUnit['unit']->id)
        ->and($attendance->check_in_location_id)->toBe($shiftUnit['location']->id)
        ->and($attendance->scheduled_end_at->toDateTimeString())->toBe('2026-12-02 07:00:00');
});

it('keeps multiple selected shifts on one day scoped per unit and checkout unchanged', function () {
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan Multi 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $firstShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '06:00:00',
        'end_time' => '10:00:00',
    ]);
    $secondShift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '12:00:00',
        'end_time' => '16:00:00',
    ]);
    gps2bAllowShifts($group, $firstShift, $secondShift);

    CarbonImmutable::setTestNow('2026-12-01 06:00:00 Asia/Jakarta');
    $firstAttendance = gps2c1CheckIn(
        $context,
        $firstShift->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 10:00:00 Asia/Jakarta');
    $checkedOut = app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'],
        $firstAttendance->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
        10,
        gps2bSelfie('first-out.jpg'),
    );

    CarbonImmutable::setTestNow('2026-12-01 12:00:00 Asia/Jakarta');
    $secondAttendance = gps2c1CheckIn(
        $context,
        $secondShift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 16:00:00 Asia/Jakarta');
    $secondCheckedOut = gps2c1CheckOut(
        $context,
        $secondAttendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
        selfieName: 'second-out.jpg',
    );

    expect($checkedOut->check_out_at->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($checkedOut->check_out_location_id)->toBe($context['location']->id)
        ->and($firstAttendance->school_unit_id)->toBe($context['unit']->id)
        ->and($secondCheckedOut->check_out_location_id)->toBe($second['location']->id)
        ->and($secondAttendance->school_unit_id)->toBe($second['unit']->id)
        ->and($secondAttendance->check_in_location_id)->toBe($second['location']->id)
        ->and(EmployeeAttendance::query()
            ->where('employee_id', $context['employee']->id)
            ->count())->toBe(2);
});

it('keeps check-out working after a unit-scoped selected shift check-in', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $shiftUnit = gps2c1UnitWithLocation('Unit Shift 2C1', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $shiftUnit['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($shiftUnit['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $shiftUnit['location']->latitude,
        (float) $shiftUnit['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'],
        $attendance->id,
        (float) $shiftUnit['location']->latitude,
        (float) $shiftUnit['location']->longitude,
        10,
        gps2bSelfie('out.jpg'),
    );

    expect($checkedOut->check_out_at->toDateTimeString())->toBe('2026-12-01 15:00:00')
        ->and($checkedOut->check_out_location_id)->toBe($shiftUnit['location']->id);
});

it('scopes selected shift check-out GPS to the session unit snapshot', function (bool $atSessionUnit) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $target = $atSessionUnit ? $second['location'] : $context['location'];
    $attempt = fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $target->latitude,
        (float) $target->longitude,
    );

    if ($atSessionUnit) {
        $checkedOut = $attempt();

        expect($checkedOut->school_unit_id)->toBe($second['unit']->id)
            ->and($checkedOut->check_in_location_id)->toBe($second['location']->id)
            ->and($checkedOut->check_out_location_id)->toBe($second['location']->id)
            ->and($checkedOut->check_out_at->toDateTimeString())->toBe('2026-12-01 15:00:00');
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'di luar radius');

        $fresh = $attendance->fresh();

        expect($fresh->check_out_at)->toBeNull()
            ->and($fresh->check_out_location_id)->toBeNull()
            ->and($fresh->check_out_accuracy_meters)->toBeNull()
            ->and($fresh->school_unit_id)->toBe($second['unit']->id)
            ->and($fresh->check_in_location_id)->toBe($second['location']->id);
    }
})->with([
    'at session unit' => [true],
    'at another unit' => [false],
]);

it('ignores later assignment changes when checking out a session unit', function (bool $atSessionUnit) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    EmployeeUnit::query()
        ->where('employee_id', $context['employee']->id)
        ->where('school_unit_id', $second['unit']->id)
        ->update(['effective_until' => '2026-12-01']);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $target = $atSessionUnit ? $second['location'] : $context['location'];
    $attempt = fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $target->latitude,
        (float) $target->longitude,
    );

    if ($atSessionUnit) {
        expect($attempt()->check_out_location_id)->toBe($second['location']->id);
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'di luar radius')
            ->and($attendance->fresh()->check_out_at)->toBeNull();
    }
})->with([
    'session unit remains valid' => [true],
    'remaining unit is rejected' => [false],
]);

it('fails closed when the session unit has no active location at check-out', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    $second['location']->update(['is_active' => false]);
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    ))->toThrow(ValidationException::class, 'Lokasi absensi untuk unit shift ini belum tersedia.');

    $fresh = $attendance->fresh();

    expect($fresh->check_out_at)->toBeNull()
        ->and($fresh->check_out_location_id)->toBeNull()
        ->and($fresh->school_unit_id)->toBe($second['unit']->id);
});

it('selects the nearest active location of the session unit at check-out', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $sessionUnit = SchoolUnit::factory()->create(['is_active' => true]);
    gps2c1AssignUnit($context['employee'], $sessionUnit);
    $first = AttendanceLocation::factory()->create([
        'latitude' => -6.2001,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $first->schoolUnits()->attach($sessionUnit);
    $secondLocation = AttendanceLocation::factory()->create([
        'latitude' => -6.2009,
        'longitude' => 106.8166667,
        'radius_meters' => 100,
        'is_active' => true,
    ]);
    $secondLocation->schoolUnits()->attach($sessionUnit);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($sessionUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $first->latitude,
        (float) $first->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $secondLocation->latitude,
        (float) $secondLocation->longitude,
    );

    expect($checkedOut->check_in_location_id)->toBe($first->id)
        ->and($checkedOut->check_out_location_id)->toBe($secondLocation->id)
        ->and((float) $checkedOut->check_out_distance_meters)->toBeLessThan(20);
});

it('accepts a location shared between units when checking out a session unit', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan Shared 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);
    $context['location']->schoolUnits()->attach($second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    expect($checkedOut->school_unit_id)->toBe($second['unit']->id)
        ->and($checkedOut->check_out_location_id)->toBe($context['location']->id);
});

it('keeps the global shift check-out policy and null snapshot', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan Global 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    expect($checkedOut->school_unit_id)->toBeNull()
        ->and($checkedOut->check_in_location_id)->toBe($second['location']->id)
        ->and($checkedOut->check_out_location_id)->toBe($second['location']->id);
});

it('scopes a global shift check-out to the unit of the check-in location', function (
    string $target,
    bool $accepted,
) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $smp = gps2c1UnitWithLocation('SMP 2C3', -6.3, 106.9);
    $yayasan = gps2c1UnitWithLocation('Yayasan 2C3', -6.4, 107.0);
    gps2c1AssignUnit($context['employee'], $smp['unit']);
    gps2c1AssignUnit($context['employee'], $yayasan['unit']);
    $secondSdLocation = gps2c3LocationForUnit($context['unit'], 'SD 2C3 B', -6.2005, 106.8166667);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $targetLocation = match ($target) {
        'same_unit' => $secondSdLocation,
        'smp' => $smp['location'],
        'yayasan' => $yayasan['location'],
        default => $context['location'],
    };
    $attempt = fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $targetLocation->latitude,
        (float) $targetLocation->longitude,
    );

    if ($accepted) {
        $checkedOut = $attempt();

        expect($checkedOut->check_out_location_id)->toBe($targetLocation->id)
            ->and($checkedOut->school_unit_id)->toBeNull()
            ->and($checkedOut->check_in_location_id)->toBe($context['location']->id);
    } else {
        expect($attempt)->toThrow(ValidationException::class, 'di luar radius');

        $fresh = $attendance->fresh();

        expect($fresh->check_out_at)->toBeNull()
            ->and($fresh->check_out_location_id)->toBeNull()
            ->and($fresh->school_unit_id)->toBeNull()
            ->and($fresh->check_in_location_id)->toBe($context['location']->id);
    }
})->with([
    'check-in location' => ['check_in', true],
    'another location in the same unit' => ['same_unit', true],
    'different assigned unit' => ['smp', false],
    'yayasan unit' => ['yayasan', false],
]);

it('keeps radius and accuracy validation for a global check-out', function (string $case, string $message) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $latitude = $case === 'outside' ? -6.21 : (float) $context['location']->latitude;
    $accuracy = $case === 'accuracy' ? 100.01 : 10.0;

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        $latitude,
        (float) $context['location']->longitude,
        $accuracy,
    ))->toThrow(ValidationException::class, $message)
        ->and($attendance->fresh()->check_out_at)->toBeNull();
})->with([
    'outside radius' => ['outside', 'di luar radius'],
    'poor accuracy' => ['accuracy', 'Akurasi GPS maksimal 100 meter.'],
]);

it('keeps a global check-out working after the check-in assignment ends', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    EmployeeUnit::query()
        ->where('employee_id', $context['employee']->id)
        ->where('school_unit_id', $context['unit']->id)
        ->update(['effective_until' => '2026-12-01']);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    expect($checkedOut->check_out_location_id)->toBe($context['location']->id)
        ->and($checkedOut->school_unit_id)->toBeNull()
        ->and($checkedOut->check_in_location_id)->toBe($context['location']->id);
});

it('does not open a global check-out to a newly assigned unit', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    $smp = gps2c1UnitWithLocation('SMP Baru 2C3', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $smp['unit']);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $smp['location']->latitude,
        (float) $smp['location']->longitude,
    ))->toThrow(ValidationException::class, 'di luar radius')
        ->and($attendance->fresh()->check_out_at)->toBeNull();
});

it('restricts a shared multi-unit check-in location to the exact snapshot location', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $smp = gps2c1UnitWithLocation('SMP Shared 2C3', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $smp['unit']);

    $shared = gps2c3LocationForUnit($context['unit'], 'Shared 2C3', -6.201, 106.8166667);
    $shared->schoolUnits()->attach($smp['unit']);
    $otherSd = gps2c3LocationForUnit($context['unit'], 'SD Lain 2C3', -6.22, 106.8166667);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $shared->latitude,
        (float) $shared->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $otherSd->latitude,
        (float) $otherSd->longitude,
    ))->toThrow(ValidationException::class, 'di luar radius')
        ->and($attendance->fresh()->check_out_at)->toBeNull();
});

it('accepts the exact shared check-in location for a global check-out', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $smp = gps2c1UnitWithLocation('SMP Shared 2C3', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $smp['unit']);

    $shared = gps2c3LocationForUnit($context['unit'], 'Shared 2C3', -6.201, 106.8166667);
    $shared->schoolUnits()->attach($smp['unit']);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $shared->latitude,
        (float) $shared->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $shared->latitude,
        (float) $shared->longitude,
    );

    expect($checkedOut->check_out_location_id)->toBe($shared->id)
        ->and($checkedOut->school_unit_id)->toBeNull()
        ->and($checkedOut->check_in_location_id)->toBe($shared->id);
});

it('fails closed when the global check-in location is inactive', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $otherSd = gps2c3LocationForUnit($context['unit'], 'SD Aktif 2C3', -6.2005, 106.8166667);

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    $context['location']->update(['is_active' => false]);
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $otherSd->latitude,
        (float) $otherSd->longitude,
    ))->toThrow(ValidationException::class, 'tidak aktif')
        ->and($attendance->fresh()->check_out_at)->toBeNull();
});

it('fails closed when the global check-in location is missing', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    $context['location']->delete();
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        -6.2,
        106.8166667,
    ))->toThrow(ValidationException::class, 'tidak ditemukan');

    $fresh = $attendance->fresh();

    expect($fresh->check_out_at)->toBeNull()
        ->and($fresh->check_in_location_id)->toBeNull()
        ->and($fresh->school_unit_id)->toBeNull();
});

it('fails closed when the global check-in location has no unit relation', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();

    $group = gps2bShiftEmployee($context);
    $global = WorkShift::factory()->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $global);

    $attendance = gps2c1CheckIn(
        $context,
        $global->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    );

    $context['location']->schoolUnits()->detach();
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $context['location']->latitude,
        (float) $context['location']->longitude,
    ))->toThrow(ValidationException::class, 'tidak terhubung')
        ->and($attendance->fresh()->check_out_at)->toBeNull();
});

it('keeps legacy selected shifts with a null snapshot on the existing policy', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $smp = gps2c1UnitWithLocation('SMP Legacy 2C3', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $smp['unit']);

    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => null,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_in_location_id' => $context['location']->id,
    ]);

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $smp['location']->latitude,
        (float) $smp['location']->longitude,
    );

    expect($checkedOut->check_out_location_id)->toBe($smp['location']->id)
        ->and($checkedOut->school_unit_id)->toBeNull()
        ->and($checkedOut->check_in_location_id)->toBe($context['location']->id);
});

it('keeps regular schedule check-out behaviour unchanged across active units', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);
    $second = gps2c1UnitWithLocation('Yayasan Regular 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $attendance = gps2bCheckIn($context);
    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    expect($checkedOut->attendance_source)->toBe(AttendanceSource::RegularSchedule)
        ->and($checkedOut->school_unit_id)->toBe($context['unit']->id)
        ->and($checkedOut->check_out_location_id)->toBe($second['location']->id);
});

it('keeps overnight check-out scoped to the session unit', function () {
    CarbonImmutable::setTestNow('2026-12-01 23:00:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $second = gps2c1UnitWithLocation('Unit Malam 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-02 07:00:00 Asia/Jakarta');
    $checkedOut = gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    expect($checkedOut->work_date->toDateString())->toBe('2026-12-01')
        ->and($checkedOut->scheduled_end_at->toDateTimeString())->toBe('2026-12-02 07:00:00')
        ->and($checkedOut->school_unit_id)->toBe($second['unit']->id)
        ->and($checkedOut->check_out_location_id)->toBe($second['location']->id);
});

it('rejects a poor accuracy check-out without writing the snapshot', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $second = gps2c1UnitWithLocation('Yayasan 2C2', -6.3, 106.9);
    gps2c1AssignUnit($context['employee'], $second['unit']);

    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($second['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $attendance = gps2c1CheckIn(
        $context,
        $shift->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
    );

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');

    expect(fn () => gps2c1CheckOut(
        $context,
        $attendance->id,
        (float) $second['location']->latitude,
        (float) $second['location']->longitude,
        100.01,
    ))->toThrow(ValidationException::class, 'Akurasi GPS maksimal 100 meter.');

    $fresh = $attendance->fresh();

    expect($fresh->check_out_at)->toBeNull()
        ->and($fresh->check_out_location_id)->toBeNull()
        ->and($fresh->check_out_accuracy_meters)->toBeNull();
});

it('requires a decodable selfie and stores compressed metadata on the private disk', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);

    expect(fn () => app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'], -6.2, 106.8166667, 10, null,
    ))->toThrow(ValidationException::class, 'Selfie wajib');

    $invalid = UploadedFile::fake()->createWithContent('fake.jpg', 'not-an-image');
    expect(fn () => app(EmployeeAttendanceService::class)->checkIn(
        $context['actor'], -6.2, 106.8166667, 10, $invalid,
    ))->toThrow(ValidationException::class, 'bukan gambar');

    $attendance = gps2bCheckIn($context);

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect($attendance->check_in_selfie_disk)->toBe('local')
        ->and($attendance->check_in_selfie_path)->toStartWith('attendance/selfies/'.$context['employee']->id.'/')
        ->and($attendance->check_in_selfie_mime_type)->toBe('image/jpeg')
        ->and($attendance->check_in_selfie_size_bytes)->toBeGreaterThan(0);
});

it('cleans up a newly stored selfie when attendance persistence fails', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);
    $eventName = 'eloquent.creating: '.EmployeeAttendance::class;
    Event::listen($eventName, fn (): never => throw new RuntimeException('forced database failure'));

    try {
        expect(fn () => gps2bCheckIn($context))
            ->toThrow(RuntimeException::class, 'forced database failure');
    } finally {
        Event::forget($eventName);
    }

    expect(Storage::disk('local')->allFiles('attendance/selfies'))->toBe([])
        ->and(EmployeeAttendance::query()->where('employee_id', $context['employee']->id)->exists())->toBeFalse();
});

it('rejects duplicate check in and checkout without replacing persisted originals', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);
    $attendance = gps2bCheckIn($context);
    $originalLatitude = $attendance->check_in_latitude;

    expect(fn () => gps2bCheckIn($context))
        ->toThrow(ValidationException::class, 'sudah tercatat');

    CarbonImmutable::setTestNow('2026-12-01 15:00:00 Asia/Jakarta');
    $checkedOut = app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'], $attendance->id, -6.2, 106.8166667, 10, gps2bSelfie(),
    );
    $originalCheckoutPath = $checkedOut->check_out_selfie_path;

    expect(fn () => app(EmployeeAttendanceService::class)->checkOut(
        $context['actor'], $attendance->id, -6.2, 106.8166667, 10, gps2bSelfie('retry.jpg'),
    ))->toThrow(ValidationException::class, 'sudah tercatat')
        ->and($attendance->fresh()->check_in_latitude)->toBe($originalLatitude)
        ->and($attendance->fresh()->check_out_selfie_path)->toBe($originalCheckoutPath);
});

it('rejects inactive actors and inactive employees', function (string $inactiveTarget) {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    gps2bRegularSchedule($context);

    if ($inactiveTarget === 'actor') {
        $context['actor']->update(['is_active' => false]);
    } else {
        $context['employee']->update(['is_active' => false]);
    }

    expect(fn () => gps2bCheckIn($context))->toThrow(ValidationException::class);
})->with(['actor', 'employee']);

it('projects every allowed active unit shift once including outside window shifts', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $early = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Awal 2B1A',
        'start_time' => '06:00:00',
        'end_time' => '10:00:00',
    ]);
    $day = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Siang 2B1A',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $later = WorkShift::factory()->forUnit($context['unit'])->create([
        'name' => 'Shift Lanjut 2B1A',
        'start_time' => '10:00:00',
        'end_time' => '14:00:00',
    ]);
    gps2bAllowShifts($group, $early, $day, $later);

    $overview = gps2bOverview($context);
    $options = $overview['shift_options'];

    expect($options)->toHaveCount(3)
        ->and(array_column($options, 'shift_id'))->toBe([$early->id, $day->id, $later->id])
        ->and(gps2bShiftOption($overview, $day->id)['status']['code'])->toBe('available')
        ->and(gps2bShiftOption($overview, $later->id)['status']['code'])->toBe('not_yet');
});

it('excludes shifts that are not allowed for the group and still rejects them on write', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $allowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $notAllowed = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);
    gps2bAllowShifts($group, $allowed);

    $overview = gps2bOverview($context);

    expect(array_column($overview['shift_options'], 'shift_id'))->toBe([$allowed->id])
        ->and(gps2bShiftOption($overview, $notAllowed->id))->toBeNull();

    expect(fn () => gps2bCheckIn($context, $notAllowed->id))
        ->toThrow(ValidationException::class, 'tidak diizinkan');
});

it('excludes allowed shifts assigned to a unit outside the employee assignments', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $otherUnit = SchoolUnit::factory()->create(['is_active' => true]);
    $otherShift = WorkShift::factory()->forUnit($otherUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $otherShift);

    $overview = gps2bOverview($context);

    expect($overview['shift_options'])->toBe([])
        ->and($overview['eligible_shifts'])->toBe([])
        ->and($overview['status']['code'])->toBe('no_unit_shift');

    expect(fn () => gps2bCheckIn($context, $otherShift->id))
        ->toThrow(ValidationException::class, 'unit tugas');
});

it('includes a global shift only when the group explicitly allows it', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $allowedGlobal = WorkShift::factory()->create([
        'name' => 'Shift Global Diizinkan 2B1A',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $otherGlobal = WorkShift::factory()->create([
        'name' => 'Shift Global Lain 2B1A',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $allowedGlobal);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $allowedGlobal->id);

    expect(array_column($overview['shift_options'], 'shift_id'))->toBe([$allowedGlobal->id])
        ->and(gps2bShiftOption($overview, $otherGlobal->id))->toBeNull()
        ->and($option['school_unit_id'])->toBeNull()
        ->and($option['unit_label'])->toBe('Semua Unit');
});

it('keeps a shift before its check-in window visible as Belum Waktunya', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '10:00:00',
        'end_time' => '14:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($overview['shift_options'])->toHaveCount(1)
        ->and($option['work_date'])->toBe('2026-12-01')
        ->and($option['start_label'])->toBe('10.00')
        ->and($option['end_label'])->toBe('14.00')
        ->and($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('not_yet')
        ->and($option['status']['code'])->toBe('not_yet')
        ->and($option['status']['label'])->toBe('Belum Waktunya')
        ->and($overview['action'])->toBeNull();
});

it('keeps a shift after its check-in window visible as Sudah Lewat', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '00:00:00',
        'end_time' => '06:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('expired')
        ->and($option['status']['code'])->toBe('expired')
        ->and($option['status']['label'])->toBe('Sudah Lewat')
        ->and($overview['action'])->toBeNull();
});

it('marks an open conflict-free shift as Bisa Absen and selectable', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($option['selectable'])->toBeTrue()
        ->and($option['disabled_reason'])->toBeNull()
        ->and($option['status']['code'])->toBe('available')
        ->and($option['status']['label'])->toBe('Bisa Absen')
        ->and($overview['action'])->toBe('check_in')
        ->and($overview['status']['code'])->toBe('choose_shift');
});

it('marks a recorded shift occurrence as Sudah Absen', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $shift);
    EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 07:00:00',
        'check_out_at' => '2026-12-01 09:00:00',
    ]);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('already_recorded')
        ->and($option['status']['code'])->toBe('already_recorded')
        ->and($option['status']['label'])->toBe('Sudah Absen')
        ->and($overview['action'])->toBeNull()
        ->and($overview['status']['code'])->toBe('already_attended');
});

it('marks a shift as unavailable while another operational session still requires check-out', function () {
    CarbonImmutable::setTestNow('2026-12-01 11:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $openShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '06:00:00',
        'end_time' => '10:00:00',
    ]);
    $candidate = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '11:30:00',
        'end_time' => '19:00:00',
    ]);
    gps2bAllowShifts($group, $openShift, $candidate);
    EmployeeAttendance::factory()->selectedShift($openShift)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 06:05:00',
        'check_out_at' => null,
    ]);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $candidate->id);

    expect($overview['action'])->toBe('check_out')
        ->and($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('open_session')
        ->and($option['status']['label'])->toBe('Tidak Tersedia');
});

it('marks a shift with an overlapping recorded session as unavailable', function () {
    CarbonImmutable::setTestNow('2026-12-01 11:30:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $previous = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '06:00:00',
        'end_time' => '12:00:00',
    ]);
    $candidate = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '11:30:00',
        'end_time' => '19:00:00',
    ]);
    gps2bAllowShifts($group, $previous, $candidate);
    EmployeeAttendance::factory()->selectedShift($previous)->create([
        'employee_id' => $context['employee']->id,
        'check_in_at' => '2026-12-01 06:00:00',
        'check_out_at' => '2026-12-01 11:00:00',
    ]);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $candidate->id);

    expect($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('overlap')
        ->and($option['status']['label'])->toBe('Tidak Tersedia');
});

it('orders shift options by the effective group pivot rather than time or status', function () {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $shiftOne = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $shiftTwo = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '15:00:00',
        'end_time' => '22:00:00',
    ]);
    $fullShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '11:00:00',
    ]);
    $group->allowedShifts()->attach([
        $shiftOne->id => ['sort_order' => 1],
        $shiftTwo->id => ['sort_order' => 2],
        $fullShift->id => ['sort_order' => 3],
    ]);

    $overview = gps2bOverview($context);

    expect(array_column($overview['shift_options'], 'shift_id'))
        ->toBe([$shiftOne->id, $shiftTwo->id, $fullShift->id])
        ->and(array_column(array_column($overview['shift_options'], 'status'), 'code'))
        ->toBe(['available', 'not_yet', 'expired']);
});

it('uses shift id as the deterministic tie breaker for legacy zero and equal sort orders without writing', function () {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create();
    $second = WorkShift::factory()->forUnit($context['unit'])->create();
    $third = WorkShift::factory()->forUnit($context['unit'])->create();
    $group->allowedShifts()->attach([
        $third->id => ['sort_order' => 0],
        $second->id => ['sort_order' => 0],
        $first->id => ['sort_order' => 0],
    ]);
    $before = DB::table('attendance_group_allowed_shifts')
        ->where('attendance_group_id', $group->id)
        ->orderBy('work_shift_id')
        ->get()
        ->map(fn (object $row): array => (array) $row)
        ->all();

    $overview = gps2bOverview($context);

    expect(array_column($overview['shift_options'], 'shift_id'))->toBe([$first->id, $second->id, $third->id])
        ->and(DB::table('attendance_group_allowed_shifts')
            ->where('attendance_group_id', $group->id)
            ->orderBy('work_shift_id')
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all())->toBe($before);
});

it('keeps an inactive shift hidden and restores its stored position after reactivation', function () {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $group = gps2bShiftEmployee($context);
    $first = WorkShift::factory()->forUnit($context['unit'])->create();
    $restored = WorkShift::factory()->forUnit($context['unit'])->create();
    $last = WorkShift::factory()->forUnit($context['unit'])->create();
    $group->allowedShifts()->attach([
        $first->id => ['sort_order' => 1],
        $restored->id => ['sort_order' => 2],
        $last->id => ['sort_order' => 3],
    ]);
    $restored->update(['is_active' => false]);

    expect(array_column(gps2bOverview($context)['shift_options'], 'shift_id'))
        ->toBe([$first->id, $last->id]);

    $restored->update(['is_active' => true]);

    expect(array_column(gps2bOverview($context)['shift_options'], 'shift_id'))
        ->toBe([$first->id, $restored->id, $last->id]);
});

it('uses the pivot order from each representative occurrence effective group', function () {
    CarbonImmutable::setTestNow('2026-12-02 01:00:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $oldGroup = gps2bShiftEmployee($context);
    EmployeeAttendanceGroupAssignment::query()
        ->where('employee_id', $context['employee']->id)
        ->where('attendance_group_id', $oldGroup->id)
        ->update(['effective_until' => '2026-12-02']);
    $newGroup = AttendanceGroup::factory()->shift()->create([
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $context['employee']->id,
        'attendance_group_id' => $newGroup->id,
        'effective_from' => '2026-12-02',
        'effective_until' => null,
    ]);
    $overnight = WorkShift::factory()->forUnit($context['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    $day = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $oldGroup->allowedShifts()->attach([
        $overnight->id => ['sort_order' => 1],
        $day->id => ['sort_order' => 2],
    ]);
    $newGroup->allowedShifts()->attach([
        $overnight->id => ['sort_order' => 2],
        $day->id => ['sort_order' => 1],
    ]);

    $overview = gps2bOverview($context);

    expect(array_column($overview['shift_options'], 'shift_id'))->toBe([$overnight->id, $day->id])
        ->and(gps2bShiftOption($overview, $overnight->id)['work_date'])->toBe('2026-12-01')
        ->and(gps2bShiftOption($overview, $day->id)['work_date'])->toBe('2026-12-02');
});

it('projects overnight shifts before and after midnight with the shift start work date', function (string $now) {
    CarbonImmutable::setTestNow($now.' Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($overview['shift_options'])->toHaveCount(1)
        ->and($option['work_date'])->toBe('2026-12-01')
        ->and($option['start_label'])->toBe('23.00')
        ->and($option['end_label'])->toBe('07.00')
        ->and($option['ends_next_day'])->toBeTrue()
        ->and($option['status']['code'])->toBe('available')
        ->and($option['selectable'])->toBeTrue();
})->with([
    'before midnight' => ['2026-12-01 23:30:00'],
    'after midnight' => ['2026-12-02 01:00:00'],
]);

it('keeps one display option per shift and marks multiple open occurrences as ambiguous', function () {
    CarbonImmutable::setTestNow('2026-12-02 21:30:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-01');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->forUnit($context['unit'])->overnight()->create([
        'start_time' => '23:00:00',
        'end_time' => '22:59:00',
    ]);
    gps2bAllowShifts($group, $shift);

    $overview = gps2bOverview($context);
    $option = gps2bShiftOption($overview, $shift->id);

    expect($overview['shift_options'])->toHaveCount(1)
        ->and($option['selectable'])->toBeFalse()
        ->and($option['disabled_reason'])->toBe('ambiguous')
        ->and($option['status']['code'])->toBe('unavailable')
        ->and($option['status']['label'])->toBe('Tidak Tersedia');

    expect(fn () => gps2bCheckIn($context, $shift->id))
        ->toThrow(ValidationException::class, 'ambigu');
});

it('projects shifts from multiple active units and keeps their unit labels', function () {
    CarbonImmutable::setTestNow('2026-12-01 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee();
    $secondUnit = SchoolUnit::factory()->create(['name' => 'Unit Kedua 2B1A', 'is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $secondUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
    ]);
    $group = gps2bShiftEmployee($context);
    $firstShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    $secondShift = WorkShift::factory()->forUnit($secondUnit)->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $firstShift, $secondShift);

    $overview = gps2bOverview($context);

    expect(array_column($overview['shift_options'], 'shift_id'))->toBe([$firstShift->id, $secondShift->id])
        ->and(gps2bShiftOption($overview, $firstShift->id)['unit_label'])->toBe($context['unit']->name)
        ->and(gps2bShiftOption($overview, $secondShift->id)['unit_label'])->toBe($secondUnit->name);
});

it('does not combine a group permission from one date with an active unit from another date', function () {
    CarbonImmutable::setTestNow('2026-12-02 07:00:00 Asia/Jakarta');
    $context = gps2bEmployee('2026-12-02');
    $group = gps2bShiftEmployee($context);
    EmployeeAttendanceGroupAssignment::query()
        ->where('employee_id', $context['employee']->id)
        ->where('attendance_group_id', $group->id)
        ->update(['effective_from' => '2026-12-02']);
    EmployeeUnit::query()
        ->where('employee_id', $context['employee']->id)
        ->where('school_unit_id', $context['unit']->id)
        ->update(['effective_until' => '2026-12-02']);
    $replacementUnit = SchoolUnit::factory()->create(['is_active' => true]);
    EmployeeUnit::factory()->create([
        'employee_id' => $context['employee']->id,
        'school_unit_id' => $replacementUnit->id,
        'effective_from' => '2026-12-02',
        'effective_until' => null,
    ]);
    $oldUnitShift = WorkShift::factory()->forUnit($context['unit'])->create([
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    gps2bAllowShifts($group, $oldUnitShift);

    $overview = gps2bOverview($context);

    expect($overview['shift_options'])->toBe([])
        ->and(gps2bShiftOption($overview, $oldUnitShift->id))->toBeNull()
        ->and($overview['action'])->toBeNull();
});

it('does not show a completed yesterday shift attendance on today overview', function () {
    $context = gps2bEmployee('2026-12-20');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->create([
        'school_unit_id' => $context['unit']->id,
        'name' => 'YYS - Shif 1',
        'code' => 'YYS-1',
        'start_time' => '08:00:00',
        'end_time' => '15:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ]);
    gps2bAllowShifts($group, $shift);

    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-19',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-19', $shift),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-19 08:00:00',
        'scheduled_end_at' => '2026-12-19 15:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-19 08:30:00',
        'check_out_at' => '2026-12-19 15:34:00',
    ]);

    CarbonImmutable::setTestNow('2026-12-20 07:30:00');

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

    expect($overview['attendance'])->toBeNull()
        ->and($overview['schedule'])->toBeNull()
        ->and($overview['action'])->toBe('check_in')
        ->and(collect($overview['shift_options'])->where('shift_id', $shift->id)->isNotEmpty())->toBeTrue();
});

it('keeps an overnight shift attendance operational for check-out after midnight', function () {
    $context = gps2bEmployee('2026-12-19');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->create([
        'school_unit_id' => $context['unit']->id,
        'name' => 'Malam',
        'code' => 'MLM',
        'start_time' => '22:00:00',
        'end_time' => '06:00:00',
        'ends_next_day' => true,
        'is_active' => true,
    ]);
    gps2bAllowShifts($group, $shift);

    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-19',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-19', $shift),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-19 22:00:00',
        'scheduled_end_at' => '2026-12-20 06:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-19 22:05:00',
        'check_out_at' => null,
    ]);

    CarbonImmutable::setTestNow('2026-12-20 05:30:00');

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

    expect($overview['action'])->toBeNull()
        ->and($overview['status']['code'])->toBe('checked_in')
        ->and($overview['attendance']['check_in_at'])->not->toBeNull()
        ->and($overview['attendance']['check_out_at'])->toBeNull()
        ->and($overview['schedule']['work_date'])->toBe('2026-12-19');
});

it('shows the latest today shift attendance when there is no operational session', function () {
    $context = gps2bEmployee('2026-12-20');
    $group = gps2bShiftEmployee($context);
    $shiftOne = WorkShift::factory()->create([
        'school_unit_id' => $context['unit']->id,
        'name' => 'Pagi',
        'code' => 'PAGI',
        'start_time' => '07:00:00',
        'end_time' => '11:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ]);
    $shiftTwo = WorkShift::factory()->create([
        'school_unit_id' => $context['unit']->id,
        'name' => 'Siang',
        'code' => 'SIANG',
        'start_time' => '13:00:00',
        'end_time' => '17:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ]);
    gps2bAllowShifts($group, $shiftOne, $shiftTwo);

    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-20',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-20', $shiftOne),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shiftOne->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-20 07:00:00',
        'scheduled_end_at' => '2026-12-20 11:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-20 07:05:00',
        'check_out_at' => '2026-12-20 11:02:00',
    ]);
    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-20',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-20', $shiftTwo),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shiftTwo->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-20 13:00:00',
        'scheduled_end_at' => '2026-12-20 17:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-20 13:03:00',
        'check_out_at' => '2026-12-20 17:01:00',
    ]);

    CarbonImmutable::setTestNow('2026-12-20 18:00:00');

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

    expect($overview['attendance']['work_date'])->toBe('2026-12-20')
        ->and($overview['schedule']['name'])->toBe('Siang');
});

it('keeps expired attendance warning available while hiding completed yesterday session from today card', function () {
    $context = gps2bEmployee('2026-12-20');
    $group = gps2bShiftEmployee($context);
    $shift = WorkShift::factory()->create([
        'school_unit_id' => $context['unit']->id,
        'name' => 'YYS - Shif 1',
        'code' => 'YYS-1',
        'start_time' => '08:00:00',
        'end_time' => '15:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ]);
    gps2bAllowShifts($group, $shift);

    // Yesterday completed session (should not be shown as today's attendance)
    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-19',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-19', $shift),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-19 08:00:00',
        'scheduled_end_at' => '2026-12-19 15:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-19 08:30:00',
        'check_out_at' => '2026-12-19 15:34:00',
    ]);
    // Expired open session (no checkout, past deadline)
    EmployeeAttendance::query()->create([
        'employee_id' => $context['employee']->id,
        'work_date' => '2026-12-20',
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-20', $shift),
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $context['unit']->id,
        'scheduled_start_at' => '2026-12-20 06:00:00',
        'scheduled_end_at' => '2026-12-20 07:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-12-20 06:05:00',
        'check_out_at' => null,
    ]);

    CarbonImmutable::setTestNow('2026-12-20 23:00:00');

    $overview = app(EmployeeAttendanceService::class)->overview($context['actor']);

    expect($overview['attendance'])->not->toBeNull()
        ->and($overview['attendance']['work_date'])->toBe('2026-12-20')
        ->and($overview['attendance']['check_out_at'])->toBeNull()
        ->and($overview['expired_attendance'])->not->toBeNull()
        ->and($overview['expired_attendance']['work_date'])->toBe('2026-12-20');
});
