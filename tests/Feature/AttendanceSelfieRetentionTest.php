<?php

use App\Console\Commands\CleanupExpiredAttendanceSelfies;
use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDailyDecision;
use App\Models\EmployeeAttendanceSessionCorrection;
use App\Models\User;
use App\Services\AttendanceSelfieRetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'attendance.selfie.disk' => 'local',
        'attendance.selfie.prefix' => 'attendance/selfies',
        'attendance.selfie.retention_hours' => 720,
        'attendance.selfie.retention_chunk_size' => 2,
    ]);
    CarbonImmutable::setTestNow('2026-12-09 12:00:00 Asia/Jakarta');
    Storage::fake('local');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function gps6bSelfiePath(Employee $employee, CarbonImmutable $capturedAt, string $side): string
{
    return 'attendance/selfies/'.$employee->id.'/'.$capturedAt->format('Y/m').'/'.$side.'-'.Str::uuid().'.jpg';
}

function gps6bAttendance(
    ?CarbonImmutable $checkInCapturedAt = null,
    ?CarbonImmutable $checkOutCapturedAt = null,
    array $overrides = [],
): EmployeeAttendance {
    $employee = Employee::factory()->create();
    $attributes = [
        'employee_id' => $employee->id,
        'work_date' => '2026-11-09',
        'occurrence_key' => EmployeeAttendance::regularOccurrenceKey('2026-11-09'),
        'attendance_source' => AttendanceSource::RegularSchedule,
        'scheduled_start_at' => '2026-11-09 07:00:00',
        'scheduled_end_at' => '2026-11-09 15:00:00',
        'late_tolerance_minutes' => 10,
        'check_in_at' => '2026-11-09 07:00:00',
        'check_in_latitude' => '-6.2000000',
        'check_in_longitude' => '106.8166667',
        'check_in_accuracy_meters' => '8.00',
        'check_in_distance_meters' => '4.000',
    ];

    if ($checkInCapturedAt instanceof CarbonImmutable) {
        $attributes += [
            'check_in_selfie_disk' => 'local',
            'check_in_selfie_path' => gps6bSelfiePath($employee, $checkInCapturedAt, 'check-in'),
            'check_in_selfie_mime_type' => 'image/jpeg',
            'check_in_selfie_size_bytes' => 10,
            'check_in_selfie_captured_at' => $checkInCapturedAt,
        ];
    }

    if ($checkOutCapturedAt instanceof CarbonImmutable) {
        $attributes += [
            'check_out_at' => '2026-11-09 15:00:00',
            'check_out_latitude' => '-6.2001000',
            'check_out_longitude' => '106.8167000',
            'check_out_accuracy_meters' => '7.00',
            'check_out_distance_meters' => '3.000',
            'check_out_selfie_disk' => 'local',
            'check_out_selfie_path' => gps6bSelfiePath($employee, $checkOutCapturedAt, 'check-out'),
            'check_out_selfie_mime_type' => 'image/jpeg',
            'check_out_selfie_size_bytes' => 10,
            'check_out_selfie_captured_at' => $checkOutCapturedAt,
        ];
    }

    return EmployeeAttendance::factory()->create(array_replace($attributes, $overrides));
}

function gps6bStoreAttendanceSelfies(EmployeeAttendance $attendance): void
{
    foreach (['check_in', 'check_out'] as $side) {
        $path = $attendance->getAttribute($side.'_selfie_path');

        if (is_string($path)) {
            Storage::disk('local')->put($path, 'fake-jpeg');
        }
    }
}

function gps6bCleanup(bool $dryRun = false): array
{
    return app(AttendanceSelfieRetentionService::class)->cleanup(
        CarbonImmutable::now('Asia/Jakarta'),
        $dryRun,
    );
}

it('keeps a selfie younger than 720 hours', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(719));
    gps6bStoreAttendanceSelfies($attendance);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['deleted'])->toBe(0);
});

it('deletes a selfie at exactly 720 hours', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(720));
    gps6bStoreAttendanceSelfies($attendance);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertMissing($attendance->check_in_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at?->toDateTimeString())->toBe('2026-12-09 12:00:00')
        ->and($summary['deleted'])->toBe(1);
});

it('deletes a selfie older than 720 hours', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($attendance);

    expect(gps6bCleanup()['deleted'])->toBe(1);
    Storage::disk('local')->assertMissing($attendance->check_in_selfie_path);
});

it('expires check in independently while preserving a younger check out', function () {
    $attendance = gps6bAttendance(
        CarbonImmutable::now()->subHours(721),
        CarbonImmutable::now()->subHours(719),
    );
    gps6bStoreAttendanceSelfies($attendance);

    gps6bCleanup();

    Storage::disk('local')->assertMissing($attendance->check_in_selfie_path);
    Storage::disk('local')->assertExists($attendance->check_out_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->not->toBeNull()
        ->and($attendance->fresh()->check_out_selfie_deleted_at)->toBeNull();
});

it('expires check out using its own captured timestamp', function () {
    $attendance = gps6bAttendance(
        CarbonImmutable::now()->subHours(719),
        CarbonImmutable::now()->subHours(721),
    );
    gps6bStoreAttendanceSelfies($attendance);

    gps6bCleanup();

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    Storage::disk('local')->assertMissing($attendance->check_out_selfie_path);
    expect($attendance->fresh()->check_out_selfie_deleted_at)->not->toBeNull();
});

it('does not process an existing deletion marker again', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721), overrides: [
        'check_in_selfie_deleted_at' => '2026-12-08 12:00:00',
    ]);
    gps6bStoreAttendanceSelfies($attendance);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at?->toDateTimeString())->toBe('2026-12-08 12:00:00')
        ->and($summary['candidates'])->toBe(0);
});

it('reconciles an eligible selfie whose physical file is already missing', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));

    $summary = gps6bCleanup();

    expect($attendance->fresh()->check_in_selfie_deleted_at)->not->toBeNull()
        ->and($summary['reconciled'])->toBe(1)
        ->and($summary['deleted'])->toBe(0);
});

it('does not mark a selfie when storage deletion returns false', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($attendance);
    $realStorage = Storage::disk('local');
    $storage = Mockery::mock(FilesystemAdapter::class);
    $storage->shouldReceive('path')->andReturnUsing(fn (string $path): string => $realStorage->path($path));
    $storage->shouldReceive('exists')->with($attendance->check_in_selfie_path)->andReturnTrue();
    $storage->shouldReceive('delete')->with($attendance->check_in_selfie_path)->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->andReturn($storage);

    $summary = gps6bCleanup();

    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['failed'])->toBe(1);
});

it('rejects invalid disks without exposing raw paths in logs', function () {
    Log::spy();
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721), overrides: [
        'check_in_selfie_disk' => 'public',
    ]);
    gps6bStoreAttendanceSelfies($attendance);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['skipped'])->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['reason'] === 'invalid_disk'
        && ! in_array($attendance->check_in_selfie_path, $context, true));
});

it('rejects noncanonical and traversal paths', function (string $path) {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721), overrides: [
        'check_in_selfie_path' => $path,
    ]);
    Storage::disk('local')->put($path, 'keep');

    gps6bCleanup();

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull();
})->with([
    'outside managed prefix' => 'other/selfie.jpg',
    'path traversal' => 'attendance/selfies/../outside.jpg',
]);

it('rejects a symlink at any canonical path segment', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    $storage = Storage::disk('local');
    $target = $storage->path('safe-target.jpg');
    File::put($target, 'keep');
    File::ensureDirectoryExists(dirname($storage->path($attendance->check_in_selfie_path)));

    if (! symlink($target, $storage->path($attendance->check_in_selfie_path))) {
        $this->markTestSkipped('Symlink tidak tersedia pada filesystem test.');
    }

    $summary = gps6bCleanup();

    expect(File::get($target))->toBe('keep')
        ->and(is_link($storage->path($attendance->check_in_selfie_path)))->toBeTrue()
        ->and($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['skipped'])->toBe(1);
});

it('preserves a selfie path referenced by another metadata field', function () {
    $first = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($first);
    gps6bAttendance(CarbonImmutable::now()->subHours(721), overrides: [
        'check_in_selfie_path' => $first->check_in_selfie_path,
    ]);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($first->check_in_selfie_path);
    expect($first->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['skipped'])->toBeGreaterThanOrEqual(1);
});

it('skips a selfie with a missing captured timestamp', function () {
    $employee = Employee::factory()->create();
    $capturedAt = CarbonImmutable::now()->subHours(721);
    $path = gps6bSelfiePath($employee, $capturedAt, 'check-in');
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $employee->id,
        'check_in_selfie_disk' => 'local',
        'check_in_selfie_path' => $path,
        'check_in_selfie_mime_type' => 'image/jpeg',
        'check_in_selfie_captured_at' => null,
    ]);
    Storage::disk('local')->put($path, 'keep');

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['skipped'])->toBe(1);
});

it('skips a selfie with a future captured timestamp', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->addHour());
    gps6bStoreAttendanceSelfies($attendance);

    $summary = gps6bCleanup();

    Storage::disk('local')->assertExists($attendance->check_in_selfie_path);
    expect($attendance->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['skipped'])->toBe(1);
});

it('is idempotent across repeated cleanup runs and uses configured chunks', function () {
    $attendances = collect(range(1, 5))->map(function (): EmployeeAttendance {
        $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
        gps6bStoreAttendanceSelfies($attendance);

        return $attendance;
    });

    $first = gps6bCleanup();
    $second = gps6bCleanup();

    expect($first['deleted'])->toBe(5)
        ->and($second['candidates'])->toBe(0)
        ->and($attendances->every(fn (EmployeeAttendance $attendance): bool => $attendance->fresh()->check_in_selfie_deleted_at !== null))->toBeTrue();
});

it('reports a dry run without mutating files or database markers', function () {
    $stored = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    $missing = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($stored);

    $summary = gps6bCleanup(true);

    Storage::disk('local')->assertExists($stored->check_in_selfie_path);
    expect($stored->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($missing->fresh()->check_in_selfie_deleted_at)->toBeNull()
        ->and($summary['would_delete'])->toBe(1)
        ->and($summary['would_reconcile'])->toBe(1)
        ->and($summary['deleted'])->toBe(0)
        ->and($summary['reconciled'])->toBe(0);
});

it('returns accurate command exit codes and dry run output', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($attendance);

    expect(Artisan::call('attendance:cleanup-expired-selfies', ['--dry-run' => true]))->toBe(CleanupExpiredAttendanceSelfies::SUCCESS)
        ->and(Artisan::output())->toContain('[DRY RUN]', 'Would delete: 1');

    $service = Mockery::mock(AttendanceSelfieRetentionService::class);
    $service->shouldReceive('cleanup')->once()->andReturn([
        'scanned' => 1,
        'candidates' => 1,
        'deleted' => 0,
        'reconciled' => 0,
        'would_delete' => 0,
        'would_reconcile' => 0,
        'skipped' => 0,
        'failed' => 1,
    ]);
    app()->instance(AttendanceSelfieRetentionService::class, $service);

    $this->artisan('attendance:cleanup-expired-selfies')->assertFailed();
});

it('registers a daily Jakarta scheduler with overlap protection', function () {
    expect(Artisan::all())->toHaveKey('attendance:cleanup-expired-selfies');

    $event = collect(Schedule::events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'attendance:cleanup-expired-selfies'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 2 * * *')
        ->and($event->timezone)->toBe('Asia/Jakarta')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('preserves attendance evidence snapshots corrections decisions and unrelated files', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($attendance);
    Storage::disk('local')->put('unrelated/keep.txt', 'keep');
    $editor = User::factory()->create();
    $correction = EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => $attendance->attendance_source,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => AdministrativeAttendanceStatus::Sick,
        'reason' => 'Tetap tersimpan.',
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
        'updated_by' => $editor->id,
    ]);
    $dailyDecision = EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $attendance->employee_id,
        'work_date' => $attendance->work_date,
        'administrative_status' => AdministrativeAttendanceStatus::Permitted,
        'reason' => 'Keputusan tetap.',
        'updated_by' => $editor->id,
    ]);
    $attendance->refresh();
    $original = $attendance->getRawOriginal();

    gps6bCleanup();

    $fresh = $attendance->fresh();
    Storage::disk('local')->assertExists('unrelated/keep.txt');
    foreach ([
        'employee_id', 'work_date', 'occurrence_key', 'attendance_source', 'scheduled_start_at', 'scheduled_end_at',
        'late_tolerance_minutes', 'check_in_at', 'check_in_latitude', 'check_in_longitude',
        'check_in_accuracy_meters', 'check_in_distance_meters', 'updated_at',
    ] as $field) {
        expect($fresh->getRawOriginal($field))->toBe($original[$field]);
    }
    expect($fresh->check_in_selfie_deleted_at)->not->toBeNull()
        ->and($correction->fresh()->reason)->toBe('Tetap tersimpan.')
        ->and($dailyDecision->fresh()->reason)->toBe('Keputusan tetap.')
        ->and(EmployeeAttendance::query()->whereKey($attendance->id)->exists())->toBeTrue();
});

it('keeps the private endpoint unavailable after retention cleanup', function () {
    $attendance = gps6bAttendance(CarbonImmutable::now()->subHours(721));
    gps6bStoreAttendanceSelfies($attendance);
    gps6bCleanup();
    $actor = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => true]);

    $this->actingAs($actor)
        ->get(route('daily-attendance-monitoring.selfie', [$attendance, 'check-in']))
        ->assertNotFound();
});

it('uses bounded chunk queries rather than loading all attendance records', function () {
    $source = file_get_contents(app_path('Services/AttendanceSelfieRetentionService.php'));

    expect($source)->toContain('->chunkById(')
        ->not->toContain('EmployeeAttendance::all(', '->cursor(');
});
