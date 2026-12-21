<?php

use App\Models\EmployeeAttendance;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('adds a non nullable unsigned small integer tolerance with a database default of fifteen', function () {
    $column = collect(Schema::getColumns('work_shifts'))
        ->firstWhere('name', 'late_tolerance_minutes');
    $migrationSource = file_get_contents(database_path('migrations/2026_12_07_221024_add_late_tolerance_minutes_to_work_shifts_table.php'));

    expect($column)->not->toBeNull()
        ->and($column['type_name'])->toBe('integer')
        ->and($column['nullable'])->toBeFalse()
        ->and($migrationSource)->toContain("unsignedSmallInteger('late_tolerance_minutes')")
        ->toContain('->default(15)')
        ->not->toContain('index(');

    $shiftId = DB::table('work_shifts')->insertGetId([
        'school_unit_id' => null,
        'code' => 'DEFAULT-TOLERANCE',
        'name' => 'Default Tolerance',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ]);

    expect(DB::table('work_shifts')->where('id', $shiftId)->value('late_tolerance_minutes'))->toBe(15)
        ->and(fn () => DB::table('work_shifts')->insert([
            'school_unit_id' => null,
            'code' => 'NULL-TOLERANCE',
            'name' => 'Null Tolerance',
            'start_time' => '07:00:00',
            'end_time' => '16:00:00',
            'ends_next_day' => false,
            'late_tolerance_minutes' => null,
            'is_active' => true,
        ]))->toThrow(QueryException::class);
});

it('provides a cast integer factory default and allows factory overrides', function () {
    $defaultShift = WorkShift::factory()->create();
    $zeroToleranceShift = WorkShift::factory()->create(['late_tolerance_minutes' => 0]);

    expect($defaultShift->late_tolerance_minutes)->toBe(15)
        ->and($defaultShift->getRawOriginal('late_tolerance_minutes'))->toBe(15)
        ->and($zeroToleranceShift->late_tolerance_minutes)->toBe(0)
        ->and($zeroToleranceShift->late_tolerance_minutes)->toBeInt();
});

it('keeps existing shift attributes compatible and changes tolerance without changing unit or time', function () {
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::query()->create([
        'school_unit_id' => $unit->id,
        'code' => 'EXISTING-SHIFT',
        'name' => 'Existing Shift',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'ends_next_day' => false,
        'is_active' => true,
    ])->refresh();

    expect($shift->late_tolerance_minutes)->toBe(15);

    $shift->update(['late_tolerance_minutes' => 20]);
    $shift->refresh();

    expect($shift->late_tolerance_minutes)->toBe(20)
        ->and($shift->school_unit_id)->toBe($unit->id)
        ->and($shift->start_time)->toBe('07:00:00')
        ->and($shift->end_time)->toBe('16:00:00')
        ->and($shift->ends_next_day)->toBeFalse();
});

it('retains the historical time lock while allowing tolerance updates', function () {
    $schedule = EmployeeWorkSchedule::factory()->create();
    $shift = $schedule->workShift;

    $shift->update(['late_tolerance_minutes' => 30]);

    expect($shift->fresh()?->late_tolerance_minutes)->toBe(30);

    $shift->start_time = '08:00:00';

    expect(fn () => $shift->save())->toThrow(InvalidArgumentException::class)
        ->and($shift->fresh()?->start_time)->toBe('07:00:00')
        ->and($shift->fresh()?->late_tolerance_minutes)->toBe(30);
});

it('leaves attendance tolerance snapshots immutable and attendance schema unchanged', function () {
    $attendanceColumnsBefore = [
        'work_date',
        'occurrence_key',
        'attendance_source',
        'scheduled_start_at',
        'scheduled_end_at',
        'late_tolerance_minutes',
        'check_in_at',
        'check_out_at',
    ];
    $attendance = EmployeeAttendance::factory()->create(['late_tolerance_minutes' => 15]);

    expect(Schema::hasColumns('employee_attendances', $attendanceColumnsBefore))->toBeTrue();

    $attendance->late_tolerance_minutes = 20;

    expect(fn () => $attendance->save())->toThrow(InvalidArgumentException::class)
        ->and($attendance->fresh()?->late_tolerance_minutes)->toBe(15);
});

it('keeps the regular runtime tolerance source separate from selected shift tolerance', function () {
    $attendanceServiceSource = file_get_contents(app_path('Services/EmployeeAttendanceService.php'));

    expect(config('attendance.late_tolerance_minutes.regular'))->toBe(0)
        ->and($attendanceServiceSource)
        ->toContain("config('attendance.late_tolerance_minutes.regular', 0)")
        ->toContain('selectedShiftToleranceMinutes(WorkShift $shift)')
        ->not->toContain("config('attendance.late_tolerance_minutes.selected_shift', 15)");
});
