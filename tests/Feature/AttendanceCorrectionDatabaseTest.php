<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array<string, mixed> */
function correction2bSessionData(Employee $employee, User $editor, array $overrides = []): array
{
    return array_merge([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::RegularSchedule,
        'work_shift_id' => null,
        'target_origin' => AttendanceSessionTargetOrigin::ResolvedSchedule,
        'administrative_status' => AdministrativeAttendanceStatus::Present,
        'reason' => 'Kehadiran telah diverifikasi admin.',
        'updated_by' => $editor->id,
    ], $overrides);
}

it('creates separate session correction and daily decision schemas', function () {
    expect(Schema::hasColumns('employee_attendance_session_corrections', [
        'id',
        'employee_id',
        'work_date',
        'occurrence_key',
        'employee_attendance_id',
        'attendance_source',
        'work_shift_id',
        'target_origin',
        'administrative_status',
        'reason',
        'work_shift_code',
        'work_shift_name',
        'school_unit_id',
        'school_unit_code',
        'school_unit_name',
        'scheduled_start_at',
        'scheduled_end_at',
        'updated_by',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('employee_attendance_daily_decisions', [
            'id',
            'employee_id',
            'work_date',
            'administrative_status',
            'reason',
            'updated_by',
            'created_at',
            'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasIndex(
            'employee_attendance_session_corrections',
            'easc_employee_occurrence_unique',
            'unique',
        ))->toBeTrue()
        ->and(Schema::hasIndex(
            'employee_attendance_daily_decisions',
            'eadd_employee_work_date_unique',
            'unique',
        ))->toBeTrue()
        ->and(Schema::hasTable('employee_attendance_correction_histories'))->toBeFalse();
});

it('stores a regular resolved schedule target without creating attendance', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $correction = EmployeeAttendanceSessionCorrection::query()->create(
        correction2bSessionData($employee, $editor),
    );

    expect($correction->employee->is($employee))->toBeTrue()
        ->and($correction->updatedBy->is($editor))->toBeTrue()
        ->and($correction->attendance)->toBeNull()
        ->and($correction->attendance_source)->toBe(AttendanceSource::RegularSchedule)
        ->and($correction->target_origin)->toBe(AttendanceSessionTargetOrigin::ResolvedSchedule)
        ->and($correction->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($correction->work_date->toDateString())->toBe('2026-12-06')
        ->and($correction->reason)->toBe('Kehadiran telah diverifikasi admin.')
        ->and($correction->work_shift_code)->toBeNull()
        ->and($correction->scheduled_start_at)->toBeNull()
        ->and($correction->created_at)->not->toBeNull()
        ->and($correction->updated_at)->not->toBeNull()
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('stores an overnight selected shift with readable historical snapshots', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $unit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $shift = WorkShift::factory()->forUnit($unit)->overnight()->create([
        'code' => 'MALAM',
        'name' => 'Shift Malam',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
        'employee_id' => $employee->id,
    ]);

    $correction = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'work_date' => '2026-12-25',
            'occurrence_key' => $attendance->occurrence_key,
            'employee_attendance_id' => $attendance->id,
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $shift->id,
            'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
            'work_shift_code' => 'MALAM',
            'work_shift_name' => 'Shift Malam',
            'school_unit_id' => $unit->id,
            'school_unit_code' => 'SD',
            'school_unit_name' => 'SD An-Nur',
            'scheduled_start_at' => '2026-12-25 23:00:00',
            'scheduled_end_at' => '2026-12-26 07:00:00',
        ],
    ));

    expect($correction->attendance->is($attendance))->toBeTrue()
        ->and($correction->workShift->is($shift))->toBeTrue()
        ->and($correction->schoolUnit->is($unit))->toBeTrue()
        ->and($correction->work_date->toDateString())->toBe('2026-12-25')
        ->and($correction->scheduled_start_at->toDateTimeString())->toBe('2026-12-25 23:00:00')
        ->and($correction->scheduled_end_at->toDateTimeString())->toBe('2026-12-26 07:00:00')
        ->and($correction->work_shift_code)->toBe('MALAM')
        ->and($correction->school_unit_name)->toBe('SD An-Nur');
});

it('keeps two selected shifts on one work date independent', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $firstShift = WorkShift::factory()->create();
    $secondShift = WorkShift::factory()->create();

    $first = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $firstShift),
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $firstShift->id,
            'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
            'administrative_status' => AdministrativeAttendanceStatus::Present,
        ],
    ));
    $second = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $secondShift),
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $secondShift->id,
            'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
            'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        ],
    ));

    $first->update(['reason' => 'Shift pertama telah diverifikasi.']);

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(2)
        ->and($first->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($second->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($second->fresh()->reason)->toBe('Kehadiran telah diverifikasi admin.');
});

it('enforces unique session and daily identities', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData($employee, $editor));
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'administrative_status' => AdministrativeAttendanceStatus::Present,
        'reason' => 'Keputusan harian.',
        'updated_by' => $editor->id,
    ]);

    expect(fn () => EmployeeAttendanceSessionCorrection::query()->create(
        correction2bSessionData($employee, $editor),
    ))->toThrow(QueryException::class)
        ->and(fn () => EmployeeAttendanceDailyDecision::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-06',
            'administrative_status' => AdministrativeAttendanceStatus::Absent,
            'reason' => 'Duplikat keputusan harian.',
            'updated_by' => $editor->id,
        ]))->toThrow(QueryException::class);
});

it('keeps the daily decision independent from session corrections', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $shift = WorkShift::factory()->create();
    $session = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $shift),
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $shift->id,
            'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
            'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        ],
    ));
    $daily = EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'administrative_status' => AdministrativeAttendanceStatus::Present,
        'reason' => 'Status akhir harian ditentukan terpisah.',
        'updated_by' => $editor->id,
    ]);

    expect($daily->employee->is($employee))->toBeTrue()
        ->and($daily->updatedBy->is($editor))->toBeTrue()
        ->and($daily->administrative_status)->toBe(AdministrativeAttendanceStatus::Present)
        ->and($session->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted);
});

it('replaces the latest decision on the same row without creating history', function () {
    CarbonImmutable::setTestNow('2026-12-06 10:00:00 Asia/Jakarta');
    $employee = Employee::factory()->create();
    $firstEditor = User::factory()->create();
    $secondEditor = User::factory()->create();
    $decision = EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'administrative_status' => AdministrativeAttendanceStatus::Sick,
        'reason' => 'Informasi awal sakit.',
        'updated_by' => $firstEditor->id,
    ]);

    CarbonImmutable::setTestNow('2026-12-06 11:00:00 Asia/Jakarta');
    $decision->update([
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Diklarifikasi menjadi izin.',
        'updated_by' => $secondEditor->id,
    ]);
    $fresh = $decision->fresh();

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and($fresh->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($fresh->reason)->toBe('Diklarifikasi menjadi izin.')
        ->and($fresh->updated_by)->toBe($secondEditor->id)
        ->and($fresh->updated_at->toDateTimeString())->toBe('2026-12-06 11:00:00');
});

it('preserves corrections and snapshots when optional foreign records are deleted', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $unit = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP An-Nur']);
    $shift = WorkShift::factory()->forUnit($unit)->create(['code' => 'SORE', 'name' => 'Shift Sore']);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift)->create([
        'employee_id' => $employee->id,
    ]);
    $correction = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'work_date' => $attendance->work_date,
            'occurrence_key' => $attendance->occurrence_key,
            'employee_attendance_id' => $attendance->id,
            'attendance_source' => AttendanceSource::SelectedShift,
            'work_shift_id' => $shift->id,
            'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
            'work_shift_code' => 'SORE',
            'work_shift_name' => 'Shift Sore',
            'school_unit_id' => $unit->id,
            'school_unit_code' => 'SMP',
            'school_unit_name' => 'SMP An-Nur',
        ],
    ));

    $editor->delete();
    $attendance->delete();
    $shift->delete();
    $unit->delete();
    $fresh = $correction->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->updated_by)->toBeNull()
        ->and($fresh->employee_attendance_id)->toBeNull()
        ->and($fresh->work_shift_id)->toBeNull()
        ->and($fresh->school_unit_id)->toBeNull()
        ->and($fresh->work_shift_code)->toBe('SORE')
        ->and($fresh->school_unit_name)->toBe('SMP An-Nur')
        ->and(fn () => $employee->delete())->toThrow(QueryException::class);
});

it('enforces employee and editor foreign keys', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();

    expect(fn () => EmployeeAttendanceSessionCorrection::query()->create(
        correction2bSessionData($employee, $editor, ['employee_id' => 999999]),
    ))->toThrow(QueryException::class)
        ->and(fn () => EmployeeAttendanceDailyDecision::query()->create([
            'employee_id' => $employee->id,
            'work_date' => '2026-12-06',
            'administrative_status' => AdministrativeAttendanceStatus::Present,
            'reason' => 'Editor tidak valid.',
            'updated_by' => 999999,
        ]))->toThrow(QueryException::class);
});

it('does not alter original attendance evidence when a correction changes', function () {
    $employee = Employee::factory()->create();
    $editor = User::factory()->create();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-06 06:55:00',
        'check_in_latitude' => -6.2000000,
        'check_in_longitude' => 106.8166667,
        'check_in_accuracy_meters' => 10,
        'check_in_distance_meters' => 5,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/original-in.jpg',
        'check_out_at' => null,
    ]);
    $evidenceFields = [
        'check_in_at',
        'check_out_at',
        'check_in_latitude',
        'check_in_longitude',
        'check_in_accuracy_meters',
        'check_in_distance_meters',
        'check_in_selfie_disk',
        'check_in_selfie_path',
    ];
    $original = collect($evidenceFields)
        ->mapWithKeys(fn (string $field): array => [$field => $attendance->getRawOriginal($field)])
        ->all();
    $correction = EmployeeAttendanceSessionCorrection::query()->create(correction2bSessionData(
        $employee,
        $editor,
        [
            'work_date' => $attendance->work_date,
            'occurrence_key' => $attendance->occurrence_key,
            'employee_attendance_id' => $attendance->id,
            'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        ],
    ));

    $correction->update([
        'administrative_status' => AdministrativeAttendanceStatus::Present,
        'reason' => 'Lupa check-out, kehadiran diverifikasi.',
    ]);

    $freshAttendance = $attendance->fresh();
    $freshEvidence = collect($evidenceFields)
        ->mapWithKeys(fn (string $field): array => [$field => $freshAttendance->getRawOriginal($field)])
        ->all();

    expect($freshEvidence)->toBe($original)
        ->and($freshAttendance->check_out_at)->toBeNull()
        ->and(EmployeeAttendance::query()->count())->toBe(1);
});
