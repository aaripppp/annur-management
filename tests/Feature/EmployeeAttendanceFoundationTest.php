<?php

use App\Enums\AttendanceSource;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

it('creates the attendance foundation schema indexes and no records', function () {
    expect(Schema::hasColumns('employee_attendances', [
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
        'check_in_location_id',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_accuracy_meters',
        'check_in_distance_meters',
        'check_out_at',
        'check_out_location_id',
        'check_out_latitude',
        'check_out_longitude',
        'check_out_accuracy_meters',
        'check_out_distance_meters',
        'check_in_selfie_disk',
        'check_in_selfie_path',
        'check_in_selfie_mime_type',
        'check_in_selfie_size_bytes',
        'check_in_selfie_captured_at',
        'check_in_selfie_deleted_at',
        'check_out_selfie_disk',
        'check_out_selfie_path',
        'check_out_selfie_mime_type',
        'check_out_selfie_size_bytes',
        'check_out_selfie_captured_at',
        'check_out_selfie_deleted_at',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasIndex(
            'employee_attendances',
            'employee_attendances_employee_occurrence_unique',
            'unique',
        ))->toBeTrue()
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('keeps GPS-1 schema and relationships available', function () {
    $location = AttendanceLocation::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $location->schoolUnits()->attach($unit);

    expect(Schema::hasColumns('attendance_locations', [
        'name',
        'latitude',
        'longitude',
        'radius_meters',
        'is_active',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('attendance_location_school_unit', [
            'attendance_location_id',
            'school_unit_id',
        ]))->toBeTrue()
        ->and($location->schoolUnits->first()->is($unit))->toBeTrue();
});

it('exposes employee shift unit and check in out location relationships', function () {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $checkInLocation = AttendanceLocation::factory()->create();
    $checkOutLocation = AttendanceLocation::factory()->create();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $unit->id,
        'check_in_location_id' => $checkInLocation->id,
        'check_out_location_id' => $checkOutLocation->id,
    ]);

    expect($attendance->employee->is($employee))->toBeTrue()
        ->and($attendance->workShift->is($shift))->toBeTrue()
        ->and($attendance->schoolUnit->is($unit))->toBeTrue()
        ->and($attendance->checkInLocation->is($checkInLocation))->toBeTrue()
        ->and($attendance->checkOutLocation->is($checkOutLocation))->toBeTrue()
        ->and($employee->attendances->first()->is($attendance))->toBeTrue()
        ->and($shift->attendances->first()->is($attendance))->toBeTrue()
        ->and($unit->attendances->first()->is($attendance))->toBeTrue()
        ->and($checkInLocation->checkInAttendances->first()->is($attendance))->toBeTrue()
        ->and($checkOutLocation->checkOutAttendances->first()->is($attendance))->toBeTrue();
});

it('builds deterministic occurrence keys for regular and selected shift sessions', function () {
    $shift = WorkShift::factory()->create();

    expect(EmployeeAttendance::regularOccurrenceKey('2026-12-01'))
        ->toBe('regular:2026-12-01')
        ->toBe(EmployeeAttendance::regularOccurrenceKey('2026-12-01 23:59:59'))
        ->and(EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-01', $shift))
        ->toBe('selected-shift:2026-12-01:shift:'.$shift->id)
        ->toBe(EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-01', $shift->id));
});

it('enforces one session for each employee occurrence at database level', function () {
    $employee = Employee::factory()->create();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 16:00:00',
    ]);

    expect(fn () => EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-01',
        'occurrence_key' => $attendance->occurrence_key,
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 16:00:00',
    ]))->toThrow(QueryException::class)
        ->and(EmployeeAttendance::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('allows different selected shifts on the same work date and rejects the same shift twice', function () {
    $employee = Employee::factory()->create();
    $firstShift = WorkShift::factory()->create([
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
    ]);
    $secondShift = WorkShift::factory()->create([
        'start_time' => '14:00:00',
        'end_time' => '22:00:00',
    ]);

    EmployeeAttendance::factory()->selectedShift($firstShift)->create(['employee_id' => $employee->id]);
    EmployeeAttendance::factory()->selectedShift($secondShift)->create(['employee_id' => $employee->id]);

    expect(EmployeeAttendance::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(fn () => EmployeeAttendance::factory()->selectedShift($firstShift)->create([
            'employee_id' => $employee->id,
        ]))->toThrow(QueryException::class);
});

it('keeps overnight work date on the shift start date', function () {
    $shift = WorkShift::factory()->overnight()->create();
    $attendance = EmployeeAttendance::factory()
        ->selectedShift($shift, '2026-12-01')
        ->create();

    expect($attendance->work_date->toDateString())->toBe('2026-12-01')
        ->and($attendance->scheduled_start_at->toDateTimeString())->toBe('2026-12-01 19:00:00')
        ->and($attendance->scheduled_end_at->toDateTimeString())->toBe('2026-12-02 07:00:00')
        ->and($attendance->occurrence_key)->toBe('selected-shift:2026-12-01:shift:'.$shift->id);
});

it('stores immutable schedule and tolerance snapshots with nullable checkout', function () {
    $attendance = EmployeeAttendance::factory()->create([
        'work_date' => '2026-12-01',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-01'),
        'scheduled_start_at' => '2026-12-01 07:15:00',
        'scheduled_end_at' => '2026-12-01 16:30:00',
        'late_tolerance_minutes' => 15,
        'check_out_at' => null,
    ]);

    expect($attendance->scheduled_start_at->toDateTimeString())->toBe('2026-12-01 07:15:00')
        ->and($attendance->scheduled_end_at->toDateTimeString())->toBe('2026-12-01 16:30:00')
        ->and($attendance->late_tolerance_minutes)->toBe(15)
        ->and($attendance->check_out_at)->toBeNull();

    $attendance->scheduled_start_at = '2026-12-01 08:00:00';

    expect(fn () => $attendance->save())->toThrow(InvalidArgumentException::class);
});

it('keeps check in and check out selfie metadata separate with nullable deletion markers', function () {
    $attendance = EmployeeAttendance::factory()->create([
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/selfies/in.jpg',
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_size_bytes' => 120000,
        'check_in_selfie_captured_at' => '2026-12-01 06:55:00',
        'check_in_selfie_deleted_at' => null,
        'check_out_selfie_disk' => 'local',
        'check_out_selfie_path' => 'attendance/selfies/out.jpg',
        'check_out_selfie_mime_type' => 'image/jpeg',
        'check_out_selfie_size_bytes' => 130000,
        'check_out_selfie_captured_at' => '2026-12-01 16:01:00',
        'check_out_selfie_deleted_at' => null,
    ]);

    expect($attendance->check_in_selfie_path)->toBe('attendance/selfies/in.jpg')
        ->and($attendance->check_out_selfie_path)->toBe('attendance/selfies/out.jpg')
        ->and($attendance->check_in_selfie_size_bytes)->toBe(120000)
        ->and($attendance->check_out_selfie_size_bytes)->toBe(130000)
        ->and($attendance->check_in_selfie_deleted_at)->toBeNull()
        ->and($attendance->check_out_selfie_deleted_at)->toBeNull();
});

it('supports lifecycle nullability and preserves original GPS values once written', function () {
    $attendance = EmployeeAttendance::factory()->create();

    expect($attendance->check_in_at)->toBeNull()
        ->and($attendance->check_in_location_id)->toBeNull()
        ->and($attendance->check_in_latitude)->toBeNull()
        ->and($attendance->check_in_longitude)->toBeNull()
        ->and($attendance->check_in_accuracy_meters)->toBeNull()
        ->and($attendance->check_in_distance_meters)->toBeNull()
        ->and($attendance->check_out_at)->toBeNull()
        ->and($attendance->check_out_location_id)->toBeNull()
        ->and($attendance->check_out_latitude)->toBeNull()
        ->and($attendance->check_out_longitude)->toBeNull()
        ->and($attendance->check_out_accuracy_meters)->toBeNull()
        ->and($attendance->check_out_distance_meters)->toBeNull();

    $attendance->update([
        'check_in_at' => '2026-12-01 06:55:00',
        'check_in_latitude' => '-6.2000000',
        'check_in_longitude' => '106.8166667',
        'check_in_accuracy_meters' => '25.50',
        'check_in_distance_meters' => '30.125',
    ]);

    $attendance->check_in_latitude = '-6.2100000';

    expect(fn () => $attendance->save())->toThrow(InvalidArgumentException::class)
        ->and($attendance->fresh()->check_in_latitude)->toBe('-6.2000000');
});

it('preserves attendance when nullable master references are deleted', function () {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $checkInLocation = AttendanceLocation::factory()->create();
    $checkOutLocation = AttendanceLocation::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'check_in_location_id' => $checkInLocation->id,
        'check_in_latitude' => '-6.2000000',
        'check_in_longitude' => '106.8166667',
        'check_out_location_id' => $checkOutLocation->id,
        'check_out_latitude' => '-6.2100000',
        'check_out_longitude' => '106.8266667',
    ]);

    $checkInLocation->delete();
    $checkOutLocation->delete();
    $shift->delete();
    $unit->delete();

    expect($attendance->refresh())
        ->check_in_location_id->toBeNull()
        ->check_out_location_id->toBeNull()
        ->work_shift_id->toBeNull()
        ->school_unit_id->toBeNull()
        ->check_in_latitude->toBe('-6.2000000')
        ->check_out_latitude->toBe('-6.2100000')
        ->and(EmployeeAttendance::query()->whereKey($attendance->id)->exists())->toBeTrue();
});

it('restricts employee deletion when attendance history exists', function () {
    $employee = Employee::factory()->create();
    $attendance = EmployeeAttendance::factory()->create(['employee_id' => $employee->id]);

    expect(fn () => $employee->delete())->toThrow(QueryException::class)
        ->and($employee->fresh())->not->toBeNull()
        ->and($attendance->fresh())->not->toBeNull();
});

it('keeps historical attendance when related masters are deactivated', function () {
    $employee = Employee::factory()->create();
    $unit = SchoolUnit::factory()->create();
    $shift = WorkShift::factory()->forUnit($unit)->create();
    $location = AttendanceLocation::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'check_in_location_id' => $location->id,
    ]);

    $employee->update(['is_active' => false]);
    $unit->update(['is_active' => false]);
    $shift->update(['is_active' => false]);
    $location->update(['is_active' => false]);

    expect($attendance->fresh())->not->toBeNull()
        ->and($attendance->employee->is_active)->toBeFalse()
        ->and($attendance->schoolUnit->is_active)->toBeFalse()
        ->and($attendance->workShift->is_active)->toBeFalse()
        ->and($attendance->checkInLocation->is_active)->toBeFalse();
});

it('rejects occurrence keys that do not match source work date and selected shift', function () {
    $shift = WorkShift::factory()->create();

    expect(fn () => EmployeeAttendance::factory()->create([
        'work_date' => '2026-12-01',
        'occurrence_key' => 'regular:2026-12-02',
        'scheduled_start_at' => '2026-12-01 07:00:00',
        'scheduled_end_at' => '2026-12-01 16:00:00',
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EmployeeAttendance::factory()->create([
            'work_date' => '2026-12-01',
            'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-01', $shift),
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => null,
            'scheduled_start_at' => '2026-12-01 07:00:00',
            'scheduled_end_at' => '2026-12-01 16:00:00',
        ]))->toThrow(InvalidArgumentException::class);
});
