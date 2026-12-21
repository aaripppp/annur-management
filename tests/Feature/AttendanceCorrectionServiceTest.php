<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\SchoolLevel;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceCorrectionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    CarbonImmutable::setTestNow('2026-12-06 10:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function correction2eActor(string $role = User::ROLE_SUPER_ADMIN, bool $active = true): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => $active,
        'school_level' => $role === User::ROLE_TU_UNIT ? SchoolLevel::SD : null,
    ]);
}

function correction2eEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

function correction2eSchedule(Employee $employee, WorkShift $shift): EmployeeWorkSchedule
{
    return EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'school_unit_id' => $shift->school_unit_id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
}

function correction2eShiftEmployee(Employee $employee): AttendanceGroup
{
    $group = AttendanceGroup::factory()->shift()->create([
        'is_active' => true,
        'is_attendance_required' => true,
    ]);
    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
    ]);

    return $group;
}

it('creates a virtual regular session correction from the server resolved snapshot', function () {
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $unit = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD An-Nur']);
    $shift = WorkShift::factory()->forUnit($unit)->create([
        'code' => 'PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '07:00:00',
        'end_time' => '15:00:00',
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'is_primary' => true,
    ]);
    correction2eSchedule($employee, $shift);

    $correction = app(AttendanceCorrectionService::class)->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        AdministrativeAttendanceStatus::Present,
        'Kehadiran dikonfirmasi oleh admin.',
    );

    expect($correction->employee_id)->toBe($employee->id)
        ->and($correction->employee_attendance_id)->toBeNull()
        ->and($correction->work_shift_id)->toBe($shift->id)
        ->and($correction->work_shift_code)->toBe('PAGI')
        ->and($correction->school_unit_id)->toBe($unit->id)
        ->and($correction->school_unit_name)->toBe('SD An-Nur')
        ->and($correction->scheduled_start_at->format('Y-m-d H:i'))->toBe('2026-12-06 07:00')
        ->and($correction->updated_by)->toBe($editor->id)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('updates the same session row and preserves its historical snapshot', function () {
    $service = app(AttendanceCorrectionService::class);
    $firstEditor = correction2eActor();
    $lastEditor = correction2eActor(User::ROLE_ADMIN_KEPEGAWAIAN);
    $employee = correction2eEmployee();
    $shift = WorkShift::factory()->create(['code' => 'PAGI', 'name' => 'Nama Historis']);
    correction2eSchedule($employee, $shift);
    $correction = $service->saveSessionCorrection(
        $firstEditor,
        $employee,
        '2026-12-06',
        EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        AdministrativeAttendanceStatus::Sick,
        'Informasi awal sakit.',
    );
    $token = $service->decisionToken($correction);
    $shift->update(['code' => 'BARU', 'name' => 'Nama Master Terbaru', 'is_active' => false]);
    CarbonImmutable::setTestNow('2026-12-06 11:00:00 Asia/Jakarta');

    $updated = $service->saveSessionCorrection(
        $lastEditor,
        $employee,
        '2026-12-06',
        $correction->occurrence_key,
        AdministrativeAttendanceStatus::Permitted,
        'Diklarifikasi menjadi izin.',
        $token,
    );

    expect(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and($updated->id)->toBe($correction->id)
        ->and($updated->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($updated->reason)->toBe('Diklarifikasi menjadi izin.')
        ->and($updated->updated_by)->toBe($lastEditor->id)
        ->and($updated->work_shift_code)->toBe('PAGI')
        ->and($updated->work_shift_name)->toBe('Nama Historis')
        ->and($updated->updated_at->toDateTimeString())->toBe('2026-12-06 11:00:00');
});

it('rejects replacing an existing virtual correction after its resolved target changes', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $originalShift = WorkShift::factory()->create(['code' => 'LAMA']);
    $replacementShift = WorkShift::factory()->create(['code' => 'BARU']);
    $originalSchedule = correction2eSchedule($employee, $originalShift);
    $correction = $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'sick',
        'Keputusan untuk target jadwal awal.',
    );
    $token = $service->decisionToken($correction);
    $originalSchedule->update(['effective_until' => '2026-12-06']);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 7,
        'is_working_day' => true,
        'work_shift_id' => $replacementShift->id,
        'effective_from' => '2026-12-06',
        'revision_key' => (string) Str::uuid(),
    ]);

    expect(fn () => $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        $correction->occurrence_key,
        'present',
        'Tidak boleh dipindahkan diam-diam ke target baru.',
        $token,
    ))->toThrow(ValidationException::class)
        ->and($correction->fresh()->work_shift_id)->toBe($originalShift->id)
        ->and($correction->fresh()->work_shift_code)->toBe('LAMA')
        ->and($correction->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Sick);
});

it('updates only the selected shift occurrence', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $firstShift = WorkShift::factory()->create(['code' => 'PAGI']);
    $secondShift = WorkShift::factory()->create(['code' => 'SORE']);
    $firstAttendance = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $secondAttendance = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $first = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $firstAttendance->occurrence_key, 'present', 'Shift pertama hadir.');
    $second = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $secondAttendance->occurrence_key, 'sick', 'Shift kedua sakit.');

    $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        $firstAttendance->occurrence_key,
        'permitted',
        'Shift pertama diklarifikasi izin.',
        $service->decisionToken($first),
    );

    expect($first->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($second->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Sick)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(2);
});

it('creates and updates one independent daily decision', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $shift = WorkShift::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $session = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $attendance->occurrence_key, 'sick', 'Status sesi tetap sakit.');
    $daily = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'present', 'Keputusan akhir harian hadir.');

    $updatedDaily = $service->saveDailyDecision(
        $editor,
        $employee,
        '2026-12-06',
        'permitted',
        'Keputusan harian diperbarui menjadi izin.',
        $service->decisionToken($daily),
    );

    expect(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and($updatedDaily->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and($session->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Sick);

    $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        $attendance->occurrence_key,
        'present',
        'Status sesi diperbarui terpisah.',
        $service->decisionToken($session),
    );

    expect($updatedDaily->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted);
});

it('allows a manual daily decision but no invented session for unresolved shift employees', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $group = correction2eShiftEmployee($employee);
    $allowedShift = WorkShift::factory()->create();
    $group->allowedShifts()->attach($allowedShift->id, ['sort_order' => 1]);
    $inventedOccurrence = EmployeeAttendance::selectedShiftOccurrenceKey('2026-12-06', $allowedShift);

    expect(fn () => $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        $inventedOccurrence,
        'absent',
        'Tidak ada attendance aktual.',
    ))->toThrow(ValidationException::class);

    $daily = $service->saveDailyDecision(
        $editor,
        $employee,
        '2026-12-06',
        'permitted',
        'Keputusan manual admin tanpa target sesi buatan.',
    );

    expect($daily->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted)
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(0)
        ->and(EmployeeAttendance::query()->count())->toBe(0);
});

it('corrects an actual inactive selected shift and keeps overnight work date', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $shift = WorkShift::factory()->overnight()->create([
        'code' => 'MALAM',
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
    ]);
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-25')->create([
        'employee_id' => $employee->id,
        'check_in_at' => '2026-12-25 22:55:00',
        'check_out_at' => '2026-12-26 07:01:00',
    ]);
    $shift->update(['is_active' => false]);

    $correction = $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-25',
        $attendance->occurrence_key,
        'present',
        'Shift malam historis diverifikasi.',
    );

    expect($correction->work_date->toDateString())->toBe('2026-12-25')
        ->and($correction->work_shift_code)->toBe('MALAM')
        ->and($correction->scheduled_end_at->format('Y-m-d H:i'))->toBe('2026-12-26 07:00');
});

it('rejects invalid occurrence employee ownership and work date', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $owner = correction2eEmployee();
    $otherEmployee = correction2eEmployee();
    $shift = WorkShift::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create(['employee_id' => $owner->id]);

    expect(fn () => $service->saveSessionCorrection($editor, $owner, '2026-12-06', 'regular:2026-12-06', 'present', 'Occurrence salah.'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveSessionCorrection($editor, $otherEmployee, '2026-12-06', $attendance->occurrence_key, 'present', 'Pegawai salah.'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveSessionCorrection($editor, $owner, '2026-12-07', $attendance->occurrence_key, 'present', 'Tanggal salah.'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveDailyDecision($editor, $owner, '2026-02-30', 'present', 'Tanggal invalid.'))
        ->toThrow(ValidationException::class);
});

it('validates administrative status and optional bounded reason', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();

    expect(fn () => $service->saveDailyDecision($editor, correction2eEmployee(), '2026-12-06', 'holiday', 'Status tidak valid.'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->saveDailyDecision($editor, correction2eEmployee(), '2026-12-06', 'present', str_repeat('a', 1001)))
        ->toThrow(ValidationException::class);

    $withoutReason = $service->saveDailyDecision($editor, correction2eEmployee(), '2026-12-06', 'present', null);
    $withWhitespace = $service->saveDailyDecision($editor, correction2eEmployee(), '2026-12-06', 'present', "  \t ");

    expect($withoutReason->reason)->toBeNull()
        ->and($withWhitespace->reason)->toBeNull();
});

it('authorizes corrections only for active super admin and admin kepegawaian', function () {
    $service = app(AttendanceCorrectionService::class);
    $employee = correction2eEmployee();

    foreach ([
        null,
        correction2eActor(User::ROLE_ADMIN),
        correction2eActor(User::ROLE_TU_UNIT),
        correction2eActor(User::ROLE_EMPLOYEE),
        correction2eActor(User::ROLE_SUPER_ADMIN, false),
    ] as $unauthorizedActor) {
        expect(fn () => $service->saveDailyDecision(
            $unauthorizedActor,
            $employee,
            '2026-12-06',
            'present',
            'Percobaan langsung ke service.',
        ))->toThrow(AuthorizationException::class);
    }

    expect($service->saveDailyDecision(
        correction2eActor(User::ROLE_ADMIN_KEPEGAWAIAN),
        $employee,
        '2026-12-06',
        'present',
        'Admin kepegawaian berwenang.',
    ))->toBeInstanceOf(EmployeeAttendanceDailyDecision::class);
});

it('makes identical double submits idempotent without creating history', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $first = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'present', 'Payload yang sama.');
    $second = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'present', 'Payload yang sama.');

    expect($second->id)->toBe($first->id)
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(1)
        ->and(Schema::hasTable('employee_attendance_correction_histories'))->toBeFalse();
});

it('rejects a stale concurrent update token even within the same timestamp second', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $decision = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'sick', 'Keputusan awal.');
    $staleToken = $service->decisionToken($decision);
    $service->saveDailyDecision($editor, $employee, '2026-12-06', 'permitted', 'Update admin pertama.', $staleToken);

    expect(fn () => $service->saveDailyDecision(
        $editor,
        $employee,
        '2026-12-06',
        'absent',
        'Update admin kedua dari data lama.',
        $staleToken,
    ))->toThrow(ValidationException::class)
        ->and($decision->fresh()->administrative_status)->toBe(AdministrativeAttendanceStatus::Permitted);
});

it('requires a concurrency token for a non-idempotent existing update', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $service->saveDailyDecision($editor, $employee, '2026-12-06', 'sick', 'Keputusan awal.');

    expect(fn () => $service->saveDailyDecision(
        $editor,
        $employee,
        '2026-12-06',
        'present',
        'Perubahan tanpa token.',
    ))->toThrow(ValidationException::class);
});

it('cancels only the requested session correction and daily decision', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $firstShift = WorkShift::factory()->create();
    $secondShift = WorkShift::factory()->create();
    $firstAttendance = EmployeeAttendance::factory()->selectedShift($firstShift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $secondAttendance = EmployeeAttendance::factory()->selectedShift($secondShift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $first = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $firstAttendance->occurrence_key, 'present', 'Sesi pertama.');
    $second = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $secondAttendance->occurrence_key, 'sick', 'Sesi kedua.');
    $daily = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'permitted', 'Keputusan harian.');

    expect($service->cancelSessionCorrection($editor, $employee, '2026-12-06', $first->occurrence_key, $service->decisionToken($first)))->toBeTrue()
        ->and($service->cancelDailyDecision($editor, $employee, '2026-12-06', $service->decisionToken($daily)))->toBeTrue()
        ->and($service->cancelSessionCorrection($editor, $employee, '2026-12-06', $first->occurrence_key, null))->toBeFalse()
        ->and(EmployeeAttendanceSessionCorrection::query()->count())->toBe(1)
        ->and($second->fresh())->not->toBeNull()
        ->and(EmployeeAttendanceDailyDecision::query()->count())->toBe(0)
        ->and(EmployeeAttendance::query()->count())->toBe(2);
});

it('does not mutate original attendance evidence or operational session state', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'work_date' => '2026-12-06',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-12-06'),
        'scheduled_start_at' => '2026-12-06 07:00:00',
        'scheduled_end_at' => '2026-12-06 15:00:00',
        'check_in_at' => '2026-12-06 06:55:00',
        'check_out_at' => null,
        'check_in_latitude' => -6.2000000,
        'check_in_longitude' => 106.8166667,
        'check_in_accuracy_meters' => 8,
        'check_in_distance_meters' => 4,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => 'attendance/original.jpg',
    ]);
    $original = $attendance->getRawOriginal();

    $service->saveSessionCorrection(
        $editor,
        $employee,
        '2026-12-06',
        $attendance->occurrence_key,
        'present',
        'Hadir administratif tanpa menutup sesi.',
    );
    $fresh = $attendance->fresh();

    foreach ([
        'check_in_at', 'check_out_at', 'check_in_location_id', 'check_out_location_id',
        'check_in_latitude', 'check_in_longitude', 'check_in_accuracy_meters',
        'check_in_distance_meters', 'check_in_selfie_disk', 'check_in_selfie_path',
        'attendance_source', 'occurrence_key', 'scheduled_start_at', 'scheduled_end_at',
    ] as $field) {
        expect($fresh->getRawOriginal($field))->toBe($original[$field]);
    }

    expect($fresh->check_out_at)->toBeNull()
        ->and(EmployeeAttendance::query()->count())->toBe(1);
});

it('reads current session and daily administrative decisions separately', function () {
    $service = app(AttendanceCorrectionService::class);
    $editor = correction2eActor();
    $employee = correction2eEmployee();
    $shift = WorkShift::factory()->create();
    $attendance = EmployeeAttendance::factory()->selectedShift($shift, '2026-12-06')->create(['employee_id' => $employee->id]);
    $session = $service->saveSessionCorrection($editor, $employee, '2026-12-06', $attendance->occurrence_key, 'sick', 'Keputusan sesi.');
    $daily = $service->saveDailyDecision($editor, $employee, '2026-12-06', 'present', 'Keputusan harian.');

    expect($service->sessionCorrection($editor, $employee, '2026-12-06', $attendance->occurrence_key)?->is($session))->toBeTrue()
        ->and($service->dailyDecision($editor, $employee, '2026-12-06')?->is($daily))->toBeTrue()
        ->and($session->administrative_status)->toBe(AdministrativeAttendanceStatus::Sick)
        ->and($daily->administrative_status)->toBe(AdministrativeAttendanceStatus::Present);
});
