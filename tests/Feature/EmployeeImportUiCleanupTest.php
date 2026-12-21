<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeImport;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeImportArtifactService;
use App\Services\EmployeeImportPreviewService;
use App\Services\EmployeeImportSpreadsheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    Date::setTestNow('2026-11-25 08:00:00');
    Storage::fake('local');

    $this->primaryUnit = SchoolUnit::factory()->create([
        'code' => 'SD',
        'name' => 'SD',
        'is_active' => true,
    ]);
    $this->group = AttendanceGroup::factory()->create([
        'code' => 'guru',
        'name' => 'Guru',
        'schedule_mode' => AttendanceScheduleMode::Regular,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
});

afterEach(function () {
    Date::setTestNow();
});

function i32Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

/** @return list<string> */
function i32Row(int $number, array $overrides = []): array
{
    return array_values(array_replace([
        'I32-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
        'Pegawai '.$number,
        EmploymentType::Teacher->value,
        'Guru',
        '2024-07-01',
        '',
        'SD',
        '',
        'guru',
    ], $overrides));
}

/** @param list<list<mixed>> $rows */
function i32Workbook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'annur-i32-import-');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName('DATA PEGAWAI');
    $writer->addRow(Row::fromValues(EmployeeImportSpreadsheet::HEADERS));

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    return $path;
}

function i32Upload(string $path): UploadedFile
{
    return UploadedFile::fake()->createWithContent('pegawai.xlsx', file_get_contents($path));
}

it('keeps the normal preview bounded while exposing errors after rows 200 and 350', function () {
    $rows = [];

    for ($index = 1; $index <= 400; $index++) {
        $overrides = match ($index) {
            201 => [6 => 'UNKNOWN-201'],
            350 => [8 => 'unknown-350'],
            default => [],
        };
        $rows[] = i32Row($index, $overrides);
    }

    $path = i32Workbook($rows);

    try {
        $parsedRows = app(EmployeeImportSpreadsheet::class)->read($path);
        $preview = app(EmployeeImportPreviewService::class)->preview($parsedRows, i32Actor());
    } finally {
        @unlink($path);
    }

    expect($preview['rows'])->toHaveCount(200)
        ->and($preview['summary'])->toBe(['total' => 400, 'create' => 398, 'update' => 0, 'unchanged' => 0, 'error' => 2])
        ->and(collect($preview['error_rows'])->pluck('row_number')->all())->toBe([202, 351])
        ->and(collect($preview['error_rows'])->pluck('employee_number')->all())->toBe(['I32-0201', 'I32-0350'])
        ->and($preview['are_error_rows_truncated'])->toBeFalse()
        ->and(json_encode($preview['rows']))->not->toContain('I32-0400');
});

it('bounds public error state and provides every blocked row in the secure report', function () {
    $rows = [];

    for ($index = 1; $index <= 80; $index++) {
        $rows[] = i32Row($index, [
            1 => $index === 1 ? '=HYPERLINK("https://invalid.test")' : 'Pegawai '.$index,
            6 => 'UNKNOWN',
        ]);
    }

    $path = i32Workbook($rows);

    try {
        $component = Livewire::actingAs(i32Actor())
            ->test(EmployeeImport::class)
            ->set('file', i32Upload($path))
            ->call('previewImport')
            ->assertSet('preview.shown_error_rows', EmployeeImportPreviewService::ERROR_ROW_LIMIT)
            ->assertSet('preview.are_error_rows_truncated', true)
            ->call('downloadErrorReport')
            ->assertFileDownloaded('kesalahan-import-pegawai.csv');

        $download = base64_decode((string) data_get($component->effects, 'download.content'));
    } finally {
        @unlink($path);
    }

    expect($component->get('preview.rows'))->toHaveCount(80)
        ->and($component->get('preview.error_rows'))->toHaveCount(EmployeeImportPreviewService::ERROR_ROW_LIMIT)
        ->and(substr_count($download, "\n"))->toBe(81)
        ->and($download)->toContain('I32-0080', 'Unit Utama tidak terdaftar.')
        ->not->toContain('HYPERLINK', 'password', 'session_id', 'employee-imports/');
});

it('never stores all two thousand rows in public preview state', function () {
    $rows = [];

    for ($index = 1; $index <= EmployeeImportSpreadsheet::MAX_ROWS; $index++) {
        $rows[] = [
            'row_number' => $index + 1,
            'employee_number' => 'PUBLIC-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
            'name' => 'Pegawai '.$index,
            'employment_type' => EmploymentType::Teacher->value,
            'position' => 'Guru',
            'joined_at' => '2024-07-01',
            'ended_at' => '',
            'primary_unit_code' => 'SD',
            'additional_unit_codes' => [],
            'attendance_group_code' => 'guru',
            'cell_errors' => [],
        ];
    }

    $preview = app(EmployeeImportPreviewService::class)->preview($rows, i32Actor());

    expect($preview['summary']['total'])->toBe(EmployeeImportSpreadsheet::MAX_ROWS)
        ->and($preview['rows'])->toHaveCount(EmployeeImportPreviewService::PREVIEW_ROW_LIMIT)
        ->and($preview['error_rows'])->toBe([])
        ->and(json_encode($preview))->not->toContain('PUBLIC-2000');
});

it('normalizes supported dates while reporting invalid date text', function () {
    $path = i32Workbook([
        i32Row(1, [4 => '2024-07-01', 5 => '2026-11-25']),
        i32Row(2, [4 => '25-11-2026', 5 => '']),
    ]);

    try {
        $parsed = app(EmployeeImportSpreadsheet::class)->read($path);
        $preview = app(EmployeeImportPreviewService::class)->preview($parsed, i32Actor());
    } finally {
        @unlink($path);
    }

    expect($parsed[0]['joined_at'])->toBe('2024-07-01')
        ->and($parsed[0]['ended_at'])->toBe('2026-11-25')
        ->and($preview['rows'][0]['status'])->toBe('new')
        ->and($preview['rows'][1]['status'])->toBe('error');
});

it('rejects confirmation when the effective reference date changes after preview', function () {
    Date::setTestNow('2026-11-25 23:50:00');
    $path = i32Workbook([i32Row(1, [8 => ''])]);

    try {
        $component = Livewire::actingAs(i32Actor())
            ->test(EmployeeImport::class)
            ->set('file', i32Upload($path))
            ->call('previewImport')
            ->assertSet('preview.rows.0.status', 'new');

        Date::setTestNow('2026-11-26 00:05:00');

        $component->call('confirmImport')->assertHasErrors(['import'])->assertSet('step', 2);
    } finally {
        @unlink($path);
    }

    expect(Employee::query()->where('employee_number', 'I32-0001')->exists())->toBeFalse();
});

it('protects error reports with authorization session binding and expiry', function () {
    $path = i32Workbook([i32Row(1, [6 => 'UNKNOWN'])]);
    $actor = i32Actor();

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i32Upload($path))
            ->call('previewImport');
        $token = session('employee_import_artifact_token');
        $metadataPath = "employee-imports/{$token}.json";
        $metadata = json_decode(Storage::disk('local')->get($metadataPath), true);
        $metadata['session_id'] = 'different-session';
        Storage::disk('local')->put($metadataPath, json_encode($metadata));

        $component->call('downloadErrorReport')
            ->assertNoFileDownloaded()
            ->assertHasErrors(['import']);

        $metadata['session_id'] = session()->getId();
        Storage::disk('local')->put($metadataPath, json_encode($metadata));
        Date::setTestNow('2026-11-25 08:31:00');

        $component->call('downloadErrorReport')
            ->assertNoFileDownloaded()
            ->assertHasErrors(['import']);
    } finally {
        @unlink($path);
    }

    Livewire::actingAs(i32Actor(User::ROLE_ADMIN))
        ->test(EmployeeImport::class)
        ->assertForbidden();
});

it('reauthorizes the error report action when actor access changes', function () {
    $path = i32Workbook([i32Row(1, [6 => 'UNKNOWN'])]);
    $actor = i32Actor();

    try {
        $component = Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i32Upload($path))
            ->call('previewImport');

        $actor->update(['is_active' => false]);

        $component->call('downloadErrorReport')->assertForbidden();
    } finally {
        @unlink($path);
    }
});

it('cleans expired artifacts after grace and remains idempotent', function () {
    $path = i32Workbook([i32Row(1)]);
    $service = app(EmployeeImportArtifactService::class);

    try {
        $token = $service->create($path, i32Actor()->id, 'session-cleanup');
        Date::setTestNow('2026-11-25 08:39:00');
        expect($service->cleanupExpired())->toBe(0)
            ->and(Storage::disk('local')->exists("employee-imports/{$token}.bin"))->toBeTrue();

        Date::setTestNow('2026-11-25 08:41:00');
        expect($service->cleanupExpired())->toBe(3)
            ->and(Storage::disk('local')->exists("employee-imports/{$token}.bin"))->toBeFalse()
            ->and($service->cleanupExpired())->toBe(0);
    } finally {
        @unlink($path);
    }
});

it('cleans old orphan and corrupt artifacts only inside employee imports', function () {
    $orphanToken = str_repeat('A', 64);
    $corruptToken = str_repeat('B', 64);
    Storage::disk('local')->put("employee-imports/{$orphanToken}.bin", 'orphan');
    Storage::disk('local')->put("employee-imports/{$corruptToken}.bin", 'corrupt-xlsx');
    Storage::disk('local')->put("employee-imports/{$corruptToken}.json", '{broken');
    Storage::disk('local')->put('student-imports/keep.xlsx', 'student-data');
    $oldTimestamp = Date::now()->subMinutes(41)->getTimestamp();

    foreach ([$orphanToken, $corruptToken] as $token) {
        foreach (['bin', 'json'] as $extension) {
            $path = Storage::disk('local')->path("employee-imports/{$token}.{$extension}");

            if (is_file($path)) {
                touch($path, $oldTimestamp);
            }
        }
    }

    expect(app(EmployeeImportArtifactService::class)->cleanupExpired())->toBe(5)
        ->and(Storage::disk('local')->files('employee-imports'))->toBe([])
        ->and(Storage::disk('local')->get('student-imports/keep.xlsx'))->toBe('student-data');
});

it('does not clean an expired artifact while its lease is active', function () {
    $path = i32Workbook([i32Row(1)]);
    $service = app(EmployeeImportArtifactService::class);
    $actor = i32Actor();

    try {
        $token = $service->create($path, $actor->id, 'active-session');
        $service->withArtifact($token, $actor->id, 'active-session', function () use ($service, $token): void {
            Date::setTestNow('2026-11-25 08:41:00');

            expect($service->cleanupExpired())->toBe(0)
                ->and(Storage::disk('local')->exists("employee-imports/{$token}.bin"))->toBeTrue();
        });

        expect($service->cleanupExpired())->toBe(3);
    } finally {
        @unlink($path);
    }
});

it('registers hourly non-overlapping cleanup and reports a PII-free file count', function () {
    expect(Artisan::all())->toHaveKey('employees:cleanup-import-artifacts');

    $event = collect(Schedule::events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'employees:cleanup-import-artifacts'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();

    Artisan::call('employees:cleanup-import-artifacts');

    expect(Artisan::output())->toContain('0 file dihapus.')
        ->not->toContain('NIP', 'session');
});

it('wires upload progress and responsive footer copy in the rendered UI', function () {
    $actor = i32Actor();
    $response = $this->actingAs($actor)->get(route('employees.import'));

    $response->assertOk()
        ->assertSee('livewire-upload-start', false)
        ->assertSee('livewire-upload-progress', false)
        ->assertSee('livewire-upload-finish', false)
        ->assertSee('livewire-upload-error', false)
        ->assertSee('livewire-upload-cancel', false)
        ->assertSee('Selesai')
        ->assertDontSee('secara atomic');

    $path = i32Workbook([i32Row(1)]);

    try {
        Livewire::actingAs($actor)
            ->test(EmployeeImport::class)
            ->set('file', i32Upload($path))
            ->call('previewImport')
            ->assertSee('flex-col-reverse sm:flex-row', false)
            ->assertSee('Semua data disimpan sekaligus. Jika ada yang gagal, tidak ada data yang tersimpan.');
    } finally {
        @unlink($path);
    }
});
