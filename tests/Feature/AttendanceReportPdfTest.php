<?php

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\AttendanceSessionTargetOrigin;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentType;
use App\Enums\SchoolLevel;
use App\Http\Controllers\AttendanceReportPdfController;
use App\Http\Middleware\AddPrivateResponseHeaders;
use App\Livewire\AttendanceReport;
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
use App\Services\AttendanceRecapService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta', 'session.driver' => 'array']);
    CarbonImmutable::setTestNow('2026-12-11 08:00:00 Asia/Jakarta');
    $this->actingAs(attendancePdfUser());
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function attendancePdfUser(string $role = User::ROLE_SUPER_ADMIN, array $overrides = []): User
{
    $user = User::factory()->create(array_merge([
        'role' => $role,
        'is_active' => true,
    ], $overrides));

    if ($role === User::ROLE_EMPLOYEE) {
        Employee::factory()->create([
            'user_id' => $user->id,
            'joined_at' => '2025-01-01',
            'ended_at' => null,
        ]);
    }

    return $user;
}

function attendancePdfEmployee(array $overrides = []): Employee
{
    return Employee::factory()->create(array_merge([
        'joined_at' => '2025-01-01',
        'ended_at' => null,
    ], $overrides));
}

function attendancePdfAssignUnit(Employee $employee, SchoolUnit $unit): EmployeeUnit
{
    return EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $unit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
}

function attendancePdfSecurityGroup(): AttendanceGroup
{
    return AttendanceGroup::factory()->shift()->create([
        'code' => AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
        'is_attendance_required' => true,
        'is_active' => true,
    ]);
}

function attendancePdfAssignGroup(
    Employee $employee,
    AttendanceGroup $group,
    string $effectiveFrom = '2025-01-01',
): EmployeeAttendanceGroupAssignment {
    return EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => $effectiveFrom,
        'effective_until' => null,
    ]);
}

function attendancePdfAttendance(
    Employee $employee,
    string $workDate,
    ?string $checkInAt,
    ?string $checkOutAt,
    ?WorkShift $shift = null,
): EmployeeAttendance {
    $factory = $shift instanceof WorkShift
        ? EmployeeAttendance::factory()->selectedShift($shift, $workDate)
        : EmployeeAttendance::factory();

    return $factory->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => $shift instanceof WorkShift
            ? EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift)
            : EmployeeAttendance::regularOccurrenceKey($workDate),
        'scheduled_start_at' => $workDate.' 07:00:00',
        'scheduled_end_at' => $workDate.' 16:00:00',
        'check_in_at' => $checkInAt,
        'check_out_at' => $checkOutAt,
    ]);
}

function attendancePdfDecision(Employee $employee, string $date, AdministrativeAttendanceStatus $status): void
{
    EmployeeAttendanceDailyDecision::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $date,
        'administrative_status' => $status,
        'reason' => 'Keputusan final untuk pengujian PDF laporan absensi.',
    ]);
}

function attendancePdfCorrection(
    Employee $employee,
    EmployeeAttendance $attendance,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $attendance->work_date,
        'occurrence_key' => $attendance->occurrence_key,
        'employee_attendance_id' => $attendance->id,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $attendance->work_shift_id,
        'target_origin' => AttendanceSessionTargetOrigin::ActualAttendance,
        'administrative_status' => $status,
        'reason' => 'Koreksi sesi untuk pengujian PDF.',
        'scheduled_start_at' => $attendance->scheduled_start_at,
        'scheduled_end_at' => $attendance->scheduled_end_at,
    ]);
}

function attendancePdfVirtualCorrection(
    Employee $employee,
    WorkShift $shift,
    string $workDate,
    AdministrativeAttendanceStatus $status,
): void {
    EmployeeAttendanceSessionCorrection::query()->create([
        'employee_id' => $employee->id,
        'work_date' => $workDate,
        'occurrence_key' => EmployeeAttendance::selectedShiftOccurrenceKey($workDate, $shift),
        'employee_attendance_id' => null,
        'attendance_source' => AttendanceSource::SelectedShift,
        'work_shift_id' => $shift->id,
        'target_origin' => AttendanceSessionTargetOrigin::AssignedRoster,
        'administrative_status' => $status,
        'reason' => 'Koreksi virtual untuk pengujian PDF.',
        'scheduled_start_at' => "{$workDate} {$shift->start_time}",
        'scheduled_end_at' => "{$workDate} {$shift->end_time}",
    ]);
}

/** @return array<string,mixed> */
function attendancePdfProjection(User $actor, array $query = []): array
{
    $period = CarbonImmutable::createFromFormat(
        '!Y-m',
        (string) ($query['period'] ?? '2026-12'),
        'Asia/Jakarta',
    );

    if (! $period instanceof CarbonImmutable) {
        throw new RuntimeException('Periode pengujian PDF tidak valid.');
    }

    return app(AttendanceRecapService::class)->exportProjection(
        actor: $actor,
        year: (int) $period->year,
        month: (int) $period->month,
        schoolUnitId: filled($query['unit'] ?? null) ? (int) $query['unit'] : null,
        search: trim((string) ($query['search'] ?? '')),
        employmentType: filled($query['employment_type'] ?? null)
            ? EmploymentType::from((string) $query['employment_type'])
            : null,
    );
}

/**
 * @param  array<string,mixed>  $projection
 * @return array{projection:array<string,mixed>,rowsByCategory:array<string,list<array<string,mixed>>>}
 */
function attendancePdfCategoryRows(array $projection): array
{
    $rowsByCategory = [
        AttendanceRecapService::EXPORT_CATEGORY_GENERAL => [],
        AttendanceRecapService::EXPORT_CATEGORY_SECURITY => [],
    ];

    foreach ($projection['chunks'] as $chunk) {
        foreach ($chunk as $row) {
            $rowsByCategory[$row['export_category']][] = $row;
        }
    }

    unset($projection['chunks']);

    return ['projection' => $projection, 'rowsByCategory' => $rowsByCategory];
}

function attendancePdfHtml(User $actor, array $query = []): string
{
    $data = attendancePdfCategoryRows(attendancePdfProjection($actor, $query));

    return view('reports.attendance-report-pdf', $data)->render();
}

function attendancePdfResponse(array $query = []): TestResponse
{
    return test()->get(route('attendance-report.pdf', array_merge([
        'period' => '2026-12',
    ], $query)));
}

function attendancePdfPath(TestResponse $response): string
{
    expect($response->baseResponse)->toBeInstanceOf(Response::class);

    $content = $response->baseResponse->getContent();
    $path = tempnam(sys_get_temp_dir(), 'attendance-report-pdf-');

    if ($path === false || $content === false) {
        throw new RuntimeException('Tidak dapat membuat file PDF sementara untuk pengujian.');
    }

    file_put_contents($path, $content);

    return $path;
}

/** @return array{pages:int,width:float,height:float,text:string,page_texts:list<string>} */
function attendancePdfMeta(string $path): array
{
    $script = <<<'PY'
import json, sys
from pypdf import PdfReader
reader = PdfReader(sys.argv[1])
texts = [page.extract_text() or '' for page in reader.pages]
box = reader.pages[0].mediabox
print(json.dumps({
    'pages': len(reader.pages),
    'width': float(box.width),
    'height': float(box.height),
    'text': "\n".join(texts),
    'page_texts': texts,
}))
PY;

    $command = sprintf('python3 -c %s %s', escapeshellarg($script), escapeshellarg($path));
    $output = shell_exec($command);

    if (! is_string($output) || trim($output) === '') {
        throw new RuntimeException('Gagal membaca metadata PDF dengan python3/pypdf.');
    }

    /** @var array{pages:int,width:float,height:float,text:string,page_texts:list<string>} $meta */
    $meta = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

    return $meta;
}

/**
 * @return array{pages:list<array{date_widths:list<float>,table_left:float,table_right:float,page_width:float}>}
 */
function attendancePdfGeometry(string $path, int $dateCount): array
{
    $script = <<<'PY'
import json, sys
from pypdf import PdfReader
from pypdf.generic import ContentStream

reader = PdfReader(sys.argv[1])
date_count = int(sys.argv[2])
expected_columns = date_count + 8
pages = []

for page in reader.pages:
    groups = {}
    stream = ContentStream(page.get_contents(), reader)

    for operands, operator in stream.operations:
        if operator != b're' or len(operands) != 4:
            continue

        x, y, width, height = [float(value) for value in operands]

        if width <= 0 or height <= 0:
            continue

        key = (round(y, 3), round(height, 3))
        groups.setdefault(key, []).append((x, width))

    candidates = [
        sorted(rectangles)
        for rectangles in groups.values()
        if len(rectangles) == expected_columns
    ]

    if not candidates:
        continue

    header = max(candidates, key=lambda rectangles: rectangles[0][0])
    pages.append({
        'date_widths': [width for _, width in header[3:3 + date_count]],
        'table_left': header[0][0],
        'table_right': max(x + width for x, width in header),
        'page_width': float(page.mediabox.width),
    })

print(json.dumps({'pages': pages}))
PY;

    $command = sprintf(
        'python3 -c %s %s %d',
        escapeshellarg($script),
        escapeshellarg($path),
        $dateCount,
    );
    $output = shell_exec($command);

    if (! is_string($output) || trim($output) === '') {
        throw new RuntimeException('Gagal membaca geometri tabel PDF dengan python3/pypdf.');
    }

    /** @var array{pages:list<array{date_widths:list<float>,table_left:float,table_right:float,page_width:float}>} $geometry */
    $geometry = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

    return $geometry;
}

function attendancePdfElement(string $html, string $testId): string
{
    preg_match(
        '/<(?<tag>[a-z0-9]+)[^>]*data-testid="'.preg_quote($testId, '/').'"[^>]*>.*?<\/\k<tag>>/is',
        $html,
        $matches,
    );

    return $matches[0] ?? '';
}

/** @return list<string> */
function attendancePdfCellTimes(string $html, string $testId): array
{
    preg_match(
        '/<td[^>]*data-testid="'.preg_quote($testId, '/').'"[^>]*>.*?<\/td>/is',
        $html,
        $cellMatch,
    );
    $cell = $cellMatch[0] ?? '';
    preg_match_all('/<span class="[^"]*\btime-line\b[^"]*"[^>]*>\s*([^<]*)<\/span>/i', $cell, $timeMatches);

    return array_map(static fn (string $time): string => trim($time), $timeMatches[1]);
}

function attendancePdfCellIndicator(string $html, string $testId): string
{
    preg_match(
        '/<td[^>]*data-testid="'.preg_quote($testId, '/').'"[^>]*data-indicator="([^"]*)"/is',
        $html,
        $matches,
    );

    return $matches[1] ?? '';
}

function attendancePdfHref(string $html, string $testId): string
{
    $element = attendancePdfElement($html, $testId);
    preg_match('/href="([^"]+)"/i', $element, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

function attendancePdfNormalize(string $text): string
{
    return (string) preg_replace('/\s+/u', ' ', $text);
}

it('registers the pdf route inside the private kepegawaian area', function () {
    $route = Route::getRoutes()->getByName('attendance-report.pdf');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('kepegawaian/laporan-absensi/pdf')
        ->and(route('attendance-report.pdf', absolute: false))->toBe('/kepegawaian/laporan-absensi/pdf')
        ->and($route->getActionName())->toBe(AttendanceReportPdfController::class)
        ->and($route->gatherMiddleware())->toContain(
            'auth',
            'can:'.AttendanceRecapService::ABILITY,
            AddPrivateResponseHeaders::class,
        );

    auth()->logout();

    $this->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertRedirect(route('login'));
});

it('downloads a valid private F4 landscape pdf for every authorized role', function (string $role, ?SchoolLevel $level) {
    if ($level !== null) {
        SchoolUnit::factory()->create(['code' => $level->value]);
    }
    attendancePdfEmployee(['name' => 'Pegawai PDF Role']);

    $response = $this->actingAs(attendancePdfUser($role, ['school_level' => $level]))
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertOk();

    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $content = (string) $response->baseResponse->getContent();

    expect(str_starts_with($content, '%PDF'))->toBeTrue()
        ->and($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and((string) $response->headers->get('Content-Disposition'))->toContain('inline', 'laporan-absensi-2026-12.pdf')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($meta['pages'])->toBeGreaterThanOrEqual(1)
        ->and($meta['width'])->toBeGreaterThan($meta['height'])
        ->and($meta['width'])->toBeGreaterThan(900)
        ->and($meta['height'])->toBeGreaterThan(580)
        ->and($meta['height'])->toBeLessThan(650)
        ->and(attendancePdfNormalize($meta['page_texts'][0] ?? ''))->toContain('SIT ANNUR NURRAHIM')
        ->and(attendancePdfNormalize($meta['page_texts'][0] ?? ''))->toContain('LAPORAN ABSENSI PEGAWAI');

    @unlink($path);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, null],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, null],
    'TU unit' => [User::ROLE_TU_UNIT, SchoolLevel::SD],
]);

it('renders both categories in order on separate pages with every period date, one date column, Indonesian headers, names, and units', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'Sekolah Dasar']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'Sekolah Menengah']);
    $general = attendancePdfEmployee([
        'name' => 'Ahmad Satu',
        'employee_number' => 'NIP-GURU-1',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $satpamGroup = attendancePdfSecurityGroup();
    $satpam = attendancePdfEmployee([
        'name' => 'Satpam Satu',
        'employee_number' => 'NIP-SATPAM-1',
        'employment_type' => EmploymentType::Staff,
    ]);
    attendancePdfAssignUnit($general, $sd);
    attendancePdfAssignUnit($satpam, $smp);
    attendancePdfAssignGroup($satpam, $satpamGroup);
    attendancePdfAttendance($general, '2026-12-01', '2026-12-01 06:55:00', '2026-12-01 16:05:00');
    attendancePdfAttendance($satpam, '2026-12-20', '2026-12-20 06:00:00', '2026-12-20 14:00:00');

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $pages = array_map('attendancePdfNormalize', $meta['page_texts']);
    $html = attendancePdfHtml(attendancePdfUser());
    $generalCategory = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;

    expect($meta['pages'])->toBe(2)
        ->and($pages[0])->toContain('GURU & STAFF')
        ->and($pages[0])->toContain('Ahmad Satu')
        ->and($pages[0])->toContain('06:55')
        ->and($pages[0])->toContain('16:05')
        ->and($pages[0])->not->toContain('Satpam Satu')
        ->and($pages[1])->toContain('SATPAM')
        ->and($pages[1])->toContain('Satpam Satu')
        ->and($pages[1])->toContain('06:00')
        ->and($pages[1])->toContain('14:00')
        ->and($pages[1])->not->toContain('Ahmad Satu')
        ->and($meta['text'])->toContain('KAMIS')
        ->and($meta['text'])->toContain('26 NOV')
        ->and($meta['text'])->toContain('25 DES')
        ->and($meta['text'])->not->toContain('NIP-GURU-1')
        ->and($meta['text'])->not->toContain('NIP-SATPAM-1')
        ->and(substr_count($html, 'data-testid="pdf-date-header-'))->toBe(60)
        ->and($html)->toContain('data-testid="pdf-date-header-2026-11-26"')
        ->and($html)->toContain('data-testid="pdf-date-header-2026-12-25"')
        ->and($html)->not->toContain('data-testid="pdf-date-header-2026-12-26"')
        ->and(attendancePdfElement($html, 'pdf-date-header-2026-11-26'))->toContain('KAMIS', '26 NOV')
        ->and(attendancePdfElement($html, 'pdf-date-header-2026-12-25'))->toContain('JUMAT', '25 DES')
        ->and($html)->not->toContain('>IN</', '>OUT</', '-in-1', '-out-1')
        ->and(substr_count($html, 'class="time-line"'))->toBeGreaterThan(0)
        ->and(attendancePdfElement($html, "pdf-name-{$generalCategory}-{$general->id}"))->toContain('Ahmad Satu')
        ->and(attendancePdfElement($html, "pdf-name-{$generalCategory}-{$general->id}"))->not->toContain('NIP-GURU-1', 'Guru')
        ->and(attendancePdfElement($html, "pdf-unit-{$generalCategory}-{$general->id}"))->toContain('SD')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$generalCategory}-{$general->id}-2026-12-01"))->toBe(['06:55', '16:05'])
        ->and(attendancePdfElement($html, 'pdf-category-'.AttendanceRecapService::EXPORT_CATEGORY_GENERAL))
        ->not->toContain('page-break-before')
        ->and(attendancePdfElement($html, 'pdf-category-'.AttendanceRecapService::EXPORT_CATEGORY_SECURITY))
        ->toContain('page-break-before: always');

    @unlink($path);
});

it('renders identical visual date widths without right overflow for thirty and thirty one day periods', function (
    string $period,
    int $dateCount,
    string $generalDate,
    array $decisionDates,
    string $twoSessionDate,
    string $threeSessionDate,
    string $overnightCheckout,
) {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $general = attendancePdfEmployee(['name' => "Guru Geometry {$dateCount}"]);
    $satpam = attendancePdfEmployee(['name' => "Satpam Geometry {$dateCount}"]);
    $satpamGroup = attendancePdfSecurityGroup();
    attendancePdfAssignUnit($general, $unit);
    attendancePdfAssignUnit($satpam, $unit);
    attendancePdfAssignGroup($satpam, $satpamGroup);

    attendancePdfAttendance($general, $generalDate, "{$generalDate} 06:55:00", "{$generalDate} 16:05:00");
    attendancePdfDecision($general, $decisionDates['present'], AdministrativeAttendanceStatus::Present);
    attendancePdfDecision($general, $decisionDates['permitted'], AdministrativeAttendanceStatus::Permitted);
    attendancePdfDecision($general, $decisionDates['sick'], AdministrativeAttendanceStatus::Sick);
    attendancePdfDecision($general, $decisionDates['absent'], AdministrativeAttendanceStatus::Absent);

    $shifts = collect([
        ['code' => "GEO-{$dateCount}-1", 'start_time' => '06:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => "GEO-{$dateCount}-2", 'start_time' => '13:00:00', 'end_time' => '20:00:00', 'ends_next_day' => false],
        ['code' => "GEO-{$dateCount}-3", 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create($attributes));

    attendancePdfAttendance($satpam, $twoSessionDate, "{$twoSessionDate} 06:00:00", "{$twoSessionDate} 12:00:00", $shifts[0]);
    attendancePdfAttendance($satpam, $twoSessionDate, "{$twoSessionDate} 13:00:00", "{$twoSessionDate} 20:00:00", $shifts[1]);
    attendancePdfAttendance($satpam, $threeSessionDate, "{$threeSessionDate} 06:00:00", "{$threeSessionDate} 12:00:00", $shifts[0]);
    attendancePdfAttendance($satpam, $threeSessionDate, "{$threeSessionDate} 13:00:00", "{$threeSessionDate} 20:00:00", $shifts[1]);
    attendancePdfAttendance($satpam, $threeSessionDate, "{$threeSessionDate} 22:00:00", $overnightCheckout, $shifts[2]);

    $response = attendancePdfResponse(['period' => $period])->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $geometry = attendancePdfGeometry($path, $dateCount);
    $html = attendancePdfHtml(attendancePdfUser(), ['period' => $period]);
    $expectedDateWidth = number_format(68.5 / $dateCount, 4, '.', '');

    expect($meta['pages'])->toBe(2)
        ->and(abs($meta['width'] - 935.43))->toBeLessThanOrEqual(0.01)
        ->and(abs($meta['height'] - 612.28))->toBeLessThanOrEqual(0.01)
        ->and($meta['text'])->toContain(
            "Guru Geometry {$dateCount}",
            "Satpam Geometry {$dateCount}",
            '06:55',
            '16:05',
            'IZIN',
            'SAKIT',
            'ALFA',
            'HADIR',
            '22:00',
            CarbonImmutable::parse($overnightCheckout)->format('H:i'),
        )
        ->and(substr_count($html, 'data-testid="pdf-date-header-'))->toBe($dateCount * 2)
        ->and(substr_count($html, "<col style=\"width: {$expectedDateWidth}%;\">"))->toBe($dateCount * 2)
        ->and($geometry['pages'])->toHaveCount(2);

    foreach ($geometry['pages'] as $pageGeometry) {
        $widths = $pageGeometry['date_widths'];

        expect($widths)->toHaveCount($dateCount)
            ->and(max($widths) - min($widths))->toBeLessThanOrEqual(0.01)
            ->and($pageGeometry['table_left'])->toBeGreaterThan(0)
            ->and($pageGeometry['table_right'])->toBeLessThan($pageGeometry['page_width']);
    }

    @unlink($path);
})->with([
    '30 dates' => [
        '2026-12',
        30,
        '2026-12-01',
        [
            'present' => '2026-12-02',
            'permitted' => '2026-12-03',
            'sick' => '2026-12-04',
            'absent' => '2026-12-05',
        ],
        '2026-12-20',
        '2026-12-25',
        '2026-12-26 06:07:00',
    ],
    '31 dates' => [
        '2026-01',
        31,
        '2026-01-01',
        [
            'present' => '2026-01-02',
            'permitted' => '2026-01-03',
            'sick' => '2026-01-04',
            'absent' => '2026-01-05',
        ],
        '2026-01-20',
        '2026-01-25',
        '2026-01-26 06:07:00',
    ],
]);

it('keeps canonical two and three session Satpam times stacked on their work date including overnight checkout', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SMP']);
    $satpamGroup = attendancePdfSecurityGroup();
    $general = attendancePdfEmployee(['name' => 'Guru Dua Sesi Tetap Harian']);
    $twoSession = attendancePdfEmployee(['name' => 'Satpam Dua Sesi']);
    $threeSession = attendancePdfEmployee(['name' => 'Satpam Tiga Sesi']);
    attendancePdfAssignUnit($general, $unit);
    attendancePdfAssignUnit($twoSession, $unit);
    attendancePdfAssignUnit($threeSession, $unit);
    attendancePdfAssignGroup($twoSession, $satpamGroup);
    attendancePdfAssignGroup($threeSession, $satpamGroup);

    $morning = WorkShift::factory()->create([
        'code' => 'PDF-PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'ends_next_day' => false,
    ]);
    $evening = WorkShift::factory()->create([
        'code' => 'PDF-SORE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'ends_next_day' => false,
    ]);
    attendancePdfAttendance($twoSession, '2026-12-20', '2026-12-20 06:00:00', '2026-12-20 14:00:00', $morning);
    attendancePdfAttendance($twoSession, '2026-12-20', '2026-12-20 16:00:00', '2026-12-20 22:00:00', $evening);
    attendancePdfAttendance($general, '2026-12-20', '2026-12-20 06:00:00', '2026-12-20 14:00:00', $morning);
    attendancePdfAttendance($general, '2026-12-20', '2026-12-20 16:00:00', '2026-12-20 22:00:00', $evening);

    $shifts = collect([
        ['code' => 'PDF-SEC-1', 'start_time' => '06:00:00', 'end_time' => '12:00:00', 'ends_next_day' => false],
        ['code' => 'PDF-SEC-2', 'start_time' => '13:00:00', 'end_time' => '20:00:00', 'ends_next_day' => false],
        ['code' => 'PDF-SEC-3', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'ends_next_day' => true],
    ])->map(fn (array $attributes): WorkShift => WorkShift::factory()->create($attributes));

    foreach ($shifts as $index => $shift) {
        attendancePdfAttendance(
            $threeSession,
            '2026-12-25',
            "2026-12-25 {$shift->start_time}",
            $index === 2 ? '2026-12-26 06:07:00' : "2026-12-25 {$shift->end_time}",
            $shift,
        );
    }

    $security = AttendanceRecapService::EXPORT_CATEGORY_SECURITY;
    $generalCategory = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;
    $html = attendancePdfHtml(attendancePdfUser());

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $secondPage = attendancePdfNormalize($meta['page_texts'][1] ?? '');

    expect(attendancePdfCellTimes($html, "pdf-cell-{$security}-{$twoSession->id}-2026-12-20"))
        ->toBe(['06:00', '14:00', '16:00', '22:00'])
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$generalCategory}-{$general->id}-2026-12-20"))->toBe(['06:00', '14:00', '16:00', '22:00'])
        ->and(attendancePdfElement($html, "pdf-total-h-{$generalCategory}-{$general->id}"))->toContain('>1</td>')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$security}-{$threeSession->id}-2026-12-25"))
        ->toBe(['06:00', '12:00', '13:00', '20:00', '22:00', '06:07'])
        ->and(attendancePdfElement($html, "pdf-total-h-{$security}-{$twoSession->id}"))->toContain('>2</td>')
        ->and(attendancePdfElement($html, "pdf-total-h-{$security}-{$threeSession->id}"))->toContain('>3</td>')
        ->and(substr_count($html, "pdf-cell-{$security}-{$threeSession->id}-2026-12-25"))->toBe(1)
        ->and(substr_count($html, "pdf-cell-{$security}-{$threeSession->id}-2026-12-26"))->toBe(0)
        ->and($secondPage)->toContain('Satpam Tiga Sesi')
        ->and($secondPage)->toContain('06:07')
        ->and($secondPage)->not->toContain('26 DES');

    @unlink($path);
});

it('renders mixed and virtual Satpam corrections without corrected session times in real PDF output', function () {
    $group = attendancePdfSecurityGroup();
    $ali = attendancePdfEmployee(['name' => 'Satpam Ali PDF Mixed']);
    $other = attendancePdfEmployee(['name' => 'Satpam Izin Alfa PDF']);
    $virtual = attendancePdfEmployee(['name' => 'Satpam Virtual PDF']);
    attendancePdfAssignGroup($ali, $group);
    attendancePdfAssignGroup($other, $group);
    attendancePdfAssignGroup($virtual, $group);
    $morning = WorkShift::factory()->create([
        'code' => 'PDF-MIXED-PAGI',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'ends_next_day' => false,
    ]);
    $evening = WorkShift::factory()->create([
        'code' => 'PDF-MIXED-SORE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'ends_next_day' => false,
    ]);
    attendancePdfAttendance($ali, '2026-12-18', '2026-12-18 06:00:00', '2026-12-18 14:00:00', $morning);
    $corrected = attendancePdfAttendance($ali, '2026-12-18', '2026-12-18 16:00:00', '2026-12-18 22:00:00', $evening);
    attendancePdfCorrection($ali, $corrected, AdministrativeAttendanceStatus::Sick);

    foreach ([
        '2026-12-20' => AdministrativeAttendanceStatus::Permitted,
        '2026-12-21' => AdministrativeAttendanceStatus::Absent,
    ] as $date => $status) {
        attendancePdfAttendance($other, $date, "{$date} 06:00:00", "{$date} 14:00:00", $morning);
        $corrected = attendancePdfAttendance($other, $date, "{$date} 16:00:00", "{$date} 22:00:00", $evening);
        attendancePdfCorrection($other, $corrected, $status);
    }

    foreach (AdministrativeAttendanceStatus::cases() as $index => $status) {
        $shift = WorkShift::factory()->create([
            'code' => 'PDF-VIRTUAL-'.$index,
            'start_time' => str_pad((string) (6 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'end_time' => str_pad((string) (8 + ($index * 3)), 2, '0', STR_PAD_LEFT).':00:00',
            'ends_next_day' => false,
        ]);
        attendancePdfVirtualCorrection($virtual, $shift, '2026-12-19', $status);
    }

    $security = AttendanceRecapService::EXPORT_CATEGORY_SECURITY;
    $html = attendancePdfHtml(attendancePdfUser());
    $aliCell = attendancePdfElement($html, "pdf-cell-{$security}-{$ali->id}-2026-12-18");
    $izinCell = attendancePdfElement($html, "pdf-cell-{$security}-{$other->id}-2026-12-20");
    $alfaCell = attendancePdfElement($html, "pdf-cell-{$security}-{$other->id}-2026-12-21");
    $virtualCell = attendancePdfElement($html, "pdf-cell-{$security}-{$virtual->id}-2026-12-19");

    expect(attendancePdfCellTimes($html, "pdf-cell-{$security}-{$ali->id}-2026-12-18"))
        ->toBe(['06:00', '14:00', 'SAKIT'])
        ->and($aliCell)->not->toContain('16:00', '22:00')
        ->and(attendancePdfElement($html, "pdf-total-h-{$security}-{$ali->id}"))->toContain('>1</td>')
        ->and(attendancePdfElement($html, "pdf-total-s-{$security}-{$ali->id}"))->toContain('>1</td>')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$security}-{$other->id}-2026-12-20"))->toBe(['06:00', '14:00', 'IZIN'])
        ->and($izinCell)->not->toContain('16:00', '22:00')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$security}-{$other->id}-2026-12-21"))->toBe(['06:00', '14:00', 'ALFA'])
        ->and($alfaCell)->not->toContain('16:00', '22:00')
        ->and($virtualCell)->toContain('HADIR', 'IZIN', 'SAKIT', 'ALFA');

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);

    expect($meta['pages'])->toBeGreaterThanOrEqual(2)
        ->and(abs($meta['width'] - 935.43))->toBeLessThanOrEqual(0.01)
        ->and(abs($meta['height'] - 612.28))->toBeLessThanOrEqual(0.01)
        ->and($text)->toContain('Satpam Ali PDF Mixed', '06:00', '14:00', 'SAKIT', 'Satpam Izin Alfa PDF', 'Satpam Virtual PDF', 'IZIN', 'ALFA');

    @unlink($path);
});

it('renders final indicators, status colors, administrative HADIR, canonical B question mark and dash, and totals without recalculating', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendancePdfEmployee(['name' => 'Guru Status Canonical']);
    attendancePdfAssignUnit($employee, $unit);
    $shift = WorkShift::factory()->create([
        'code' => 'PDF-STATUS',
        'start_time' => '07:00:00',
        'end_time' => '16:00:00',
        'ends_next_day' => false,
    ]);
    $shiftGroup = AttendanceGroup::factory()->shift()->create([
        'code' => 'PDF-SHIFT-GENERAL',
        'is_attendance_required' => true,
        'is_active' => true,
    ]);

    attendancePdfAttendance($employee, '2026-12-01', '2026-12-01 06:55:00', '2026-12-01 16:05:00');
    attendancePdfDecision($employee, '2026-12-02', AdministrativeAttendanceStatus::Present);
    attendancePdfAttendance($employee, '2026-12-03', '2026-12-03 06:58:00', '2026-12-03 16:01:00');
    attendancePdfDecision($employee, '2026-12-03', AdministrativeAttendanceStatus::Permitted);
    attendancePdfAttendance($employee, '2026-12-04', '2026-12-04 07:00:00', '2026-12-04 16:00:00');
    attendancePdfDecision($employee, '2026-12-04', AdministrativeAttendanceStatus::Sick);
    attendancePdfAttendance($employee, '2026-12-05', '2026-12-05 07:01:00', '2026-12-05 16:02:00');
    attendancePdfDecision($employee, '2026-12-05', AdministrativeAttendanceStatus::Absent);
    EmployeeWorkSchedule::factory()->create([
        'employee_id' => $employee->id,
        'weekday' => 1,
        'is_working_day' => true,
        'work_shift_id' => $shift->id,
        'effective_from' => '2026-01-01',
        'revision_key' => (string) Str::uuid(),
    ]);
    attendancePdfAssignGroup($employee, $shiftGroup, '2026-12-09');

    $general = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;
    $html = attendancePdfHtml(attendancePdfUser());

    $present = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-01");
    $administrativePresent = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-02");
    $permitted = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-03");
    $sick = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-04");
    $absent = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-05");
    $notCheckedIn = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-07");
    $notScheduled = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-08");
    $shiftUnresolved = attendancePdfElement($html, "pdf-cell-{$general}-{$employee->id}-2026-12-09");

    expect(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-01"))->toBe('H')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-01"))->toBe(['06:55', '16:05'])
        ->and($present)->toContain('background:#d1fae5', 'color:#065f46')
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-02"))->toBe('H')
        ->and($administrativePresent)->toContain('HADIR', 'background:#d1fae5')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-02"))->toBe([])
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-03"))->toBe('I')
        ->and($permitted)->toContain('IZIN', 'background:#dbeafe', 'color:#1e3a8a')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-03"))->toBe([])
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-04"))->toBe('S')
        ->and($sick)->toContain('SAKIT', 'background:#fef3c7', 'color:#78350f')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-04"))->toBe([])
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-05"))->toBe('A')
        ->and($absent)->toContain('ALFA', 'background:#ffe4e6', 'color:#881337')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-05"))->toBe([])
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-07"))->toBe('B')
        ->and($notCheckedIn)->toContain('>B</span>', 'background:#f3f4f6')
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-08"))->toBe('—')
        ->and($notScheduled)->toContain('>—</span>', 'background:#ffffff')
        ->and(attendancePdfCellIndicator($html, "pdf-cell-{$general}-{$employee->id}-2026-12-09"))->toBe('?')
        ->and($shiftUnresolved)->toContain('>?</span>', 'background:#e0f2fe')
        ->and(attendancePdfElement($html, "pdf-total-h-{$general}-{$employee->id}"))->toContain('>2</td>', 'background:#ecfdf5')
        ->and(attendancePdfElement($html, "pdf-total-i-{$general}-{$employee->id}"))->toContain('>1</td>', 'background:#eff6ff')
        ->and(attendancePdfElement($html, "pdf-total-s-{$general}-{$employee->id}"))->toContain('>1</td>', 'background:#fffbeb')
        ->and(attendancePdfElement($html, "pdf-total-a-{$general}-{$employee->id}"))->toContain('>1</td>', 'background:#fff1f2');

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);

    expect($text)->toContain('Guru Status Canonical')
        ->and($text)->toContain('HADIR')
        ->and($text)->toContain('IZIN')
        ->and($text)->toContain('SAKIT')
        ->and($text)->toContain('ALFA');

    @unlink($path);
});

it('renders missing check-in and missing checkout as a dash while keeping available session times', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendancePdfEmployee(['name' => 'Guru Sesi Tidak Lengkap']);
    attendancePdfAssignUnit($employee, $unit);
    $morning = WorkShift::factory()->create([
        'code' => 'PDF-MISSING-1',
        'start_time' => '07:00:00',
        'end_time' => '12:00:00',
        'ends_next_day' => false,
    ]);
    $afternoon = WorkShift::factory()->create([
        'code' => 'PDF-MISSING-2',
        'start_time' => '13:00:00',
        'end_time' => '18:00:00',
        'ends_next_day' => false,
    ]);
    attendancePdfAttendance($employee, '2026-12-01', '2026-12-01 06:55:00', '2026-12-01 12:05:00', $morning);
    attendancePdfAttendance($employee, '2026-12-01', null, '2026-12-01 18:03:00', $afternoon);
    attendancePdfAttendance($employee, '2026-12-02', '2026-12-02 07:01:00', null, $morning);

    $general = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;
    $html = attendancePdfHtml(attendancePdfUser());

    expect(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-01"))
        ->toBe(['06:55', '12:05', '-', '18:03'])
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$general}-{$employee->id}-2026-12-02"))
        ->toBe(['07:01', '-']);
});

it('applies period, unit, employment type, and name or NIP search filters before rendering every filtered employee', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'Sekolah Dasar']);
    $smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'Sekolah Menengah']);
    $satpamGroup = attendancePdfSecurityGroup();
    $generalMatch = attendancePdfEmployee([
        'name' => 'Target Bersama Guru',
        'employee_number' => 'FILTER-GENERAL',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $securityMatch = attendancePdfEmployee([
        'name' => 'Target Bersama Satpam',
        'employee_number' => 'FILTER-SECURITY',
        'employment_type' => EmploymentType::Teacher,
    ]);
    $wrongType = attendancePdfEmployee([
        'name' => 'Target Bersama Staff',
        'employee_number' => 'FILTER-STAFF',
        'employment_type' => EmploymentType::Staff,
    ]);
    $wrongUnit = attendancePdfEmployee([
        'name' => 'Target Bersama SMP',
        'employee_number' => 'FILTER-SMP',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendancePdfAssignUnit($generalMatch, $sd);
    attendancePdfAssignUnit($securityMatch, $sd);
    attendancePdfAssignUnit($wrongType, $sd);
    attendancePdfAssignUnit($wrongUnit, $smp);
    attendancePdfAssignGroup($securityMatch, $satpamGroup);

    $response = attendancePdfResponse([
        'unit' => $sd->id,
        'employment_type' => EmploymentType::Teacher->value,
        'search' => 'Target Bersama',
    ])->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);

    expect($text)->toContain('Target Bersama Guru')
        ->and($text)->toContain('Target Bersama Satpam')
        ->and($text)->not->toContain('Target Bersama Staff')
        ->and($text)->not->toContain('Target Bersama SMP')
        ->and($text)->toContain('SD - Sekolah Dasar')
        ->and($meta['pages'])->toBe(2);

    @unlink($path);

    $response = attendancePdfResponse(['search' => 'FILTER-STAFF'])->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);

    expect($text)->toContain('Target Bersama Staff')
        ->and($text)->not->toContain('Target Bersama Guru')
        ->and($text)->not->toContain('Target Bersama Satpam')
        ->and($text)->not->toContain('FILTER-STAFF');

    @unlink($path);

    $response = attendancePdfResponse(['period' => '2026-01'])->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);
    $html = attendancePdfHtml(attendancePdfUser(), ['period' => '2026-01']);

    expect($text)->toContain('26 DES')
        ->and($text)->toContain('25 JAN')
        ->and($html)->toContain('data-testid="pdf-date-header-2025-12-26"')
        ->and($html)->toContain('data-testid="pdf-date-header-2026-01-25"')
        ->and($html)->not->toContain('data-testid="pdf-date-header-2026-12-26"')
        ->and(substr_count($html, 'data-testid="pdf-date-header-'))->toBe(62)
        ->and($text)->not->toContain('NIP-');

    @unlink($path);
});

it('includes every filtered employee beyond the fifteen row web pagination, repeats headers, resets numbering, and produces no blank page', function () {
    $satpamGroup = attendancePdfSecurityGroup();
    $generalEmployees = collect(range(1, 60))->map(function (int $index): Employee {
        $employee = attendancePdfEmployee([
            'name' => 'Pegawai Massal '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
        attendancePdfAttendance($employee, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');

        return $employee;
    });
    $securityEmployees = collect(range(1, 2))->map(function (int $index) use ($satpamGroup): Employee {
        $employee = attendancePdfEmployee([
            'name' => 'Satpam Massal '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        ]);
        attendancePdfAssignGroup($employee, $satpamGroup);

        return $employee;
    });

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $pages = array_map('attendancePdfNormalize', $meta['page_texts']);
    $text = attendancePdfNormalize($meta['text']);
    $html = attendancePdfHtml(attendancePdfUser());
    $general = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;
    $security = AttendanceRecapService::EXPORT_CATEGORY_SECURITY;
    $generalSection = attendancePdfElement($html, "pdf-category-{$general}");
    $securitySection = attendancePdfElement($html, "pdf-category-{$security}");
    preg_match_all('/data-testid="pdf-no-'.preg_quote($general, '/').'-\d+">(\d+)<\/td>/', $generalSection, $generalNumbers);
    preg_match_all('/data-testid="pdf-no-'.preg_quote($security, '/').'-\d+">(\d+)<\/td>/', $securitySection, $securityNumbers);

    expect($meta['pages'])->toBeGreaterThanOrEqual(3)
        ->and($text)->toContain('Pegawai Massal 01')
        ->and($text)->toContain('Pegawai Massal 60')
        ->and($text)->toContain('Satpam Massal 01')
        ->and($text)->toContain('Satpam Massal 02')
        ->and(substr_count($html, 'class="data-row"'))->toBe(62)
        ->and($generalNumbers[1])->toHaveCount(60)
        ->and($generalNumbers[1][0])->toBe('1')
        ->and($generalNumbers[1][59])->toBe('60')
        ->and($securityNumbers[1])->toBe(['1', '2'])
        ->and($pages[1])->toContain('NAMA')
        ->and($pages[1])->toContain('NO')
        ->and($pages[1])->toContain('Pegawai Massal');

    foreach ($pages as $page) {
        expect(mb_strlen($page))->toBeGreaterThan(20);
    }

    @unlink($path);
});

it('keeps an empty category on its own page with a clear note and no extra blank page', function () {
    attendancePdfEmployee(['name' => 'Hanya Guru Saja']);

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $pages = array_map('attendancePdfNormalize', $meta['page_texts']);

    expect($meta['pages'])->toBe(2)
        ->and($pages[0])->toContain('GURU & STAFF')
        ->and($pages[0])->toContain('Hanya Guru Saja')
        ->and($pages[1])->toContain('SATPAM')
        ->and($pages[1])->toContain('Tidak ada pegawai yang sesuai dengan filter.')
        ->and($pages[1])->not->toContain('Hanya Guru Saja')
        ->and(mb_strlen($pages[1]))->toBeGreaterThan(20);

    @unlink($path);
});

it('rejects guests, ordinary admins, employees, inactive users, invalid filters, and out of scope TU units', function () {
    $this->actingAs(attendancePdfUser(User::ROLE_ADMIN))
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertForbidden();

    $this->actingAs(attendancePdfUser(User::ROLE_EMPLOYEE))
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertRedirect(route('employee.home'));

    $this->actingAs(attendancePdfUser(User::ROLE_SUPER_ADMIN, ['is_active' => false]))
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertRedirect(route('login'));

    $this->actingAs(attendancePdfUser())
        ->getJson(route('attendance-report.pdf', ['period' => '2026-13']))
        ->assertUnprocessable();

    $this->actingAs(attendancePdfUser())
        ->getJson(route('attendance-report.pdf', ['period' => '2026-12', 'unit' => 999999]))
        ->assertUnprocessable();

    $this->actingAs(attendancePdfUser())
        ->getJson(route('attendance-report.pdf', ['period' => '2026-12', 'employment_type' => 'unknown']))
        ->assertUnprocessable();
});

it('scopes TU unit users to their own unit and forbids URL tampering', function () {
    $sd = SchoolUnit::factory()->create(['code' => SchoolLevel::SD->value, 'name' => 'Sekolah Dasar']);
    $smp = SchoolUnit::factory()->create(['code' => SchoolLevel::SMP->value, 'name' => 'Sekolah Menengah']);
    $sdEmployee = attendancePdfEmployee(['name' => 'Pegawai Unit SD']);
    $smpEmployee = attendancePdfEmployee(['name' => 'Pegawai Unit SMP']);
    attendancePdfAssignUnit($sdEmployee, $sd);
    attendancePdfAssignUnit($smpEmployee, $smp);
    $tu = attendancePdfUser(User::ROLE_TU_UNIT, ['school_level' => SchoolLevel::SD]);

    $response = $this->actingAs($tu)
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);

    expect(attendancePdfNormalize($meta['text']))->toContain('Pegawai Unit SD')
        ->and(attendancePdfNormalize($meta['text']))->not->toContain('Pegawai Unit SMP');

    @unlink($path);

    $this->actingAs($tu)
        ->get(route('attendance-report.pdf', ['period' => '2026-12', 'unit' => $sd->id]))
        ->assertOk();

    $this->actingAs($tu)
        ->get(route('attendance-report.pdf', ['period' => '2026-12', 'unit' => $smp->id]))
        ->assertForbidden();

    $this->actingAs(attendancePdfUser(User::ROLE_TU_UNIT, ['school_level' => null]))
        ->get(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertForbidden();
});

it('returns a clear validation error instead of a partial pdf when the dataset exceeds the Dompdf guard', function () {
    $service = Mockery::mock(AttendanceRecapService::class);
    $service->shouldReceive('exportProjection')
        ->once()
        ->andReturn(['employee_count' => 2001]);
    app()->instance(AttendanceRecapService::class, $service);

    $this->getJson(route('attendance-report.pdf', ['period' => '2026-12']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pdf'])
        ->assertJsonPath(
            'errors.pdf.0',
            'Jumlah pegawai terlalu besar untuk dicetak sebagai PDF. Perkecil filter terlebih dahulu.',
        );
});

it('builds the Cetak PDF button URL from active normalized filters without page state', function () {
    $sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'Sekolah Dasar']);
    $employee = attendancePdfEmployee([
        'name' => 'Pegawai Tombol PDF',
        'employment_type' => EmploymentType::Teacher,
    ]);
    attendancePdfAssignUnit($employee, $sd);

    $html = Livewire::actingAs(attendancePdfUser())
        ->test(AttendanceReport::class)
        ->set('periodMonth', '2026-12')
        ->set('unitFilter', (string) $sd->id)
        ->set('employmentTypeFilter', EmploymentType::Teacher->value)
        ->set('search', 'Pegawai Tombol')
        ->html();
    $href = attendancePdfHref($html, 'attendance-report-pdf');
    $pdfLink = attendancePdfElement($html, 'attendance-report-pdf');
    $exportLink = attendancePdfElement($html, 'attendance-report-export');
    $query = [];
    parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

    expect($html)->toContain('Cetak PDF')
        ->and($pdfLink)->toContain('picture_as_pdf', 'target="_blank"', 'rel="noopener noreferrer"')
        ->and(parse_url($href, PHP_URL_PATH))->toBe('/kepegawaian/laporan-absensi/pdf')
        ->and($query)->toMatchArray([
            'period' => '2026-12',
            'unit' => (string) $sd->id,
            'employment_type' => EmploymentType::Teacher->value,
            'search' => 'Pegawai Tombol',
        ])
        ->and($query)->not->toHaveKeys(['generalPage', 'securityPage'])
        ->and($exportLink)->toContain('Export Excel', 'download')
        ->and($exportLink)->not->toContain('target="_blank"', 'rel="noopener noreferrer"');
});

it('does not write to the database and never exposes selfies, coordinates, tokens, or credentials in the pdf', function () {
    $unit = SchoolUnit::factory()->create(['code' => 'SD']);
    $employee = attendancePdfEmployee([
        'name' => 'Pegawai Aman <script>alert("x")</script>',
        'employee_number' => 'NIP-AMAN-001',
    ]);
    attendancePdfAssignUnit($employee, $unit);
    attendancePdfAttendance($employee, '2026-12-01', '2026-12-01 06:55:00', '2026-12-01 16:05:00')->update([
        'check_in_selfie_path' => 'private/attendance/selfie-rahasia.jpg',
        'check_in_latitude' => -6.1234567,
        'check_in_longitude' => 106.7654321,
        'check_in_location_id' => null,
    ]);

    $writes = [];
    $actor = attendancePdfUser();
    $this->actingAs($actor);
    $html = attendancePdfHtml($actor);

    DB::listen(function ($query) use (&$writes): void {
        $sql = strtolower(trim($query->sql));

        if (
            str_starts_with($sql, 'insert')
            || str_starts_with($sql, 'update')
            || str_starts_with($sql, 'delete')
            || str_starts_with($sql, 'replace')
        ) {
            $writes[] = $query->sql;
        }
    });

    $response = attendancePdfResponse()->assertOk();
    $path = attendancePdfPath($response);
    $meta = attendancePdfMeta($path);
    $text = attendancePdfNormalize($meta['text']);

    expect($writes)->toBe([])
        ->and($text)->toContain('Pegawai Aman')
        ->and($text)->not->toContain('private/attendance/selfie-rahasia.jpg')
        ->and($text)->not->toContain('-6.1234567')
        ->and($text)->not->toContain('106.7654321')
        ->and($text)->not->toContain('decision_token')
        ->and($text)->not->toContain('password')
        ->and($html)->not->toContain('private/attendance/selfie-rahasia.jpg')
        ->and($html)->not->toContain('-6.1234567')
        ->and($html)->not->toContain('106.7654321')
        ->and($html)->not->toContain('decision_token')
        ->and($html)->toContain('Pegawai Aman &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;')
        ->and($html)->not->toContain('<script>alert("x")</script>');

    @unlink($path);
});

it('renders late indicators with per-session Satpam highlighting and the T total from the shared projection', function () {
    $general = attendancePdfEmployee(['name' => 'Guru PDF Telat']);
    attendancePdfAttendance($general, '2026-12-10', '2026-12-10 07:01:00', '2026-12-10 16:00:00');

    $satpam = attendancePdfEmployee(['name' => 'Satpam PDF Telat']);
    attendancePdfAssignGroup($satpam, attendancePdfSecurityGroup());
    $onTimeShift = WorkShift::factory()->create([
        'code' => 'PDF-ONTIME',
        'start_time' => '06:00:00',
        'end_time' => '14:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    $lateShift = WorkShift::factory()->create([
        'code' => 'PDF-LATE',
        'start_time' => '16:00:00',
        'end_time' => '22:00:00',
        'late_tolerance_minutes' => 15,
    ]);
    attendancePdfAttendance($satpam, '2026-12-10', '2026-12-10 06:15:00', '2026-12-10 14:00:00', $onTimeShift);
    attendancePdfAttendance($satpam, '2026-12-10', '2026-12-10 16:16:00', '2026-12-10 22:00:00', $lateShift);

    $html = attendancePdfHtml(attendancePdfUser());
    $generalCategory = AttendanceRecapService::EXPORT_CATEGORY_GENERAL;
    $security = AttendanceRecapService::EXPORT_CATEGORY_SECURITY;
    $generalCell = attendancePdfElement($html, "pdf-cell-{$generalCategory}-{$general->id}-2026-12-10");
    $satpamCell = attendancePdfElement($html, "pdf-cell-{$security}-{$satpam->id}-2026-12-10");

    expect($generalCell)->toContain('background:#FECDD3', 'color:#9F1239')
        ->and(attendancePdfCellTimes($html, "pdf-cell-{$generalCategory}-{$general->id}-2026-12-10"))->toBe(['07:01', '16:00'])
        ->and(attendancePdfElement($html, "pdf-total-t-{$generalCategory}-{$general->id}"))->toContain('>1</td>', 'background:#FECDD3')
        ->and($satpamCell)->toContain('session-entry late')
        ->and(substr_count($satpamCell, 'data-is-late="true"'))->toBe(1)
        ->and(substr_count($satpamCell, 'data-is-late="false"'))->toBe(1)
        ->and(attendancePdfElement($html, "pdf-total-t-{$security}-{$satpam->id}"))->toContain('>1</td>')
        ->and(substr_count($html, 'Merah: Hadir terlambat'))->toBe(2)
        ->and(substr_count($html, 'T:</strong> Total Telat'))->toBe(2);
});
