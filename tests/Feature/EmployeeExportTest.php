<?php

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeManagement;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeImportSpreadsheet;
use App\Services\EmployeeUnifiedTemplateSpreadsheet;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    Date::setTestNow('2026-12-17 08:00:00');

    $this->sd = SchoolUnit::factory()->create(['code' => 'SD', 'name' => 'SD', 'is_active' => true]);
    $this->smp = SchoolUnit::factory()->create(['code' => 'SMP', 'name' => 'SMP', 'is_active' => true]);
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

function e8Actor(string $role = User::ROLE_SUPER_ADMIN): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function e8Assign(Employee $employee, SchoolUnit $primary, ?SchoolUnit $additional, AttendanceGroup $group): void
{
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primary->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);

    if ($additional !== null) {
        EmployeeUnit::factory()->create([
            'employee_id' => $employee->id,
            'school_unit_id' => $additional->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'is_primary' => false,
        ]);
    }

    EmployeeAttendanceGroupAssignment::factory()->create([
        'employee_id' => $employee->id,
        'attendance_group_id' => $group->id,
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
}

/** @return array{rows: list<Row>, worksheet: string} */
function e8ReadWorkbook(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'annur-e8-export-');
    file_put_contents($path, $contents);
    $reader = new Reader;
    $rows = [];

    try {
        $reader->open($path);

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row;
            }

            break;
        }

        $reader->close();
        $zip = new ZipArchive;
        $zip->open($path);
        $worksheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
    } finally {
        @unlink($path);
    }

    return ['rows' => $rows, 'worksheet' => $worksheet];
}

it('exports every filtered employee across pagination with complete data and no template references', function () {
    $expectedNumbers = [];

    for ($index = 1; $index <= 12; $index++) {
        $employee = Employee::factory()->create([
            'employee_number' => '00.EMP.'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'name' => 'Ekspor Pegawai '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'employment_type' => EmploymentType::Staff,
            'position' => 'Administrasi',
            'is_active' => true,
            'joined_at' => '2024-07-01',
            'created_at' => '2026-12-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT).' 08:00:00',
            ...($index === 12 ? [
                'national_id_number' => '0012345678901234',
                'gender' => EmployeeGender::Female,
                'birth_place' => 'Bandung',
                'birth_date' => '1995-03-02',
                'employment_status' => EmployeeEmploymentStatus::Contract,
                'education_level' => EmployeeEducationLevel::S1,
                'education_major' => 'Administrasi',
                'marital_status' => EmployeeMaritalStatus::Married,
                'spouse_name' => 'Pasangan',
                'children_count' => 0,
                'personal_phone' => '081200000001',
                'personal_email' => 'pegawai@example.test',
                'domicile_address' => 'Jalan Contoh',
                'emergency_contact_name' => 'Kontak Darurat',
                'emergency_contact_relationship' => 'Saudara',
                'emergency_phone' => '080000000002',
            ] : []),
        ]);
        e8Assign($employee, $index === 1 ? $this->sd : $this->smp, $index === 1 ? $this->smp : null, $this->group);
        $expectedNumbers[] = $employee->employee_number;

        if ($index === 12) {
            EmployeeBankAccount::factory()->create([
                'employee_id' => $employee->id,
                'bank_name' => 'Bank BRI',
                'account_number' => '0000098765',
                'account_holder_name' => 'Ekspor Pegawai 12',
                'is_active' => true,
            ]);
        }
    }

    $excluded = Employee::factory()->create([
        'employee_number' => 'EXCLUDED-TEACHER',
        'name' => 'Ekspor Tidak Masuk',
        'employment_type' => EmploymentType::Teacher,
        'is_active' => true,
    ]);
    e8Assign($excluded, $this->smp, null, $this->group);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $component = Livewire::actingAs(e8Actor(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->set('search', 'Ekspor')
        ->set('employmentTypeFilter', EmploymentType::Staff->value)
        ->set('unitFilter', (string) $this->smp->id)
        ->set('statusFilter', 'active')
        ->call('setPage', 2)
        ->call('downloadEmployeeExport')
        ->assertFileDownloaded(
            'Data-Pegawai-SMP.xlsx',
            contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    $workbook = e8ReadWorkbook(base64_decode((string) data_get($component->effects, 'download.content')));
    $rows = $workbook['rows'];
    $values = array_map(fn ($row): array => $row->toArray(), array_slice($rows, 1));
    $exportedNumbers = array_column($values, 1);

    expect($rows)->toHaveCount(13)
        ->and($rows[0]->toArray())->toBe(EmployeeUnifiedTemplateSpreadsheet::HEADERS)
        ->and(array_column($values, 0))->toBe(range(1, 12))
        ->and($exportedNumbers)->toBe(array_reverse($expectedNumbers))
        ->and(array_count_values($exportedNumbers)['00.EMP.01'])->toBe(1)
        ->and($values[0])->toMatchArray([
            0 => 1,
            1 => '00.EMP.12',
            10 => '0012345678901234',
            20 => '081200000001',
            26 => 'Bank BRI',
            27 => '0000098765',
            28 => 'Ekspor Pegawai 12',
        ])
        ->and($rows[1]->cells[0])->toBeInstanceOf(NumericCell::class)
        ->and($rows[1]->cells[1])->toBeInstanceOf(StringCell::class)
        ->and($rows[1]->cells[6])->toBeInstanceOf(DateTimeCell::class)
        ->and($rows[1]->cells[10])->toBeInstanceOf(StringCell::class)
        ->and($rows[1]->cells[27])->toBeInstanceOf(StringCell::class)
        ->and($workbook['worksheet'])->toContain('<autoFilter ref="A1:AD13"')
        ->not->toContain('dataValidations', 'hidden="1"', '2003')
        ->and(collect($queries)->filter(fn (string $query): bool => str_starts_with(ltrim($query), 'select') && str_contains($query, 'employee_bank_accounts')))->toHaveCount(1);
});

it('does not expose export to other employee master roles', function () {
    $admin = e8Actor(User::ROLE_ADMIN);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->assertDontSee('Export Excel')
        ->call('downloadEmployeeExport')
        ->assertForbidden();
});

it('loads export relationships in bounded batch queries', function () {
    for ($index = 1; $index <= 20; $index++) {
        $employee = Employee::factory()->create([
            'employee_number' => 'QUERY-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
        ]);
        e8Assign($employee, $this->sd, null, $this->group);
    }

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $queries[] = strtolower($query->sql);
        }
    });
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createExport(
        e8Actor(),
        Employee::query()->orderByDesc('is_active')->orderByDesc('created_at')->orderByDesc('id'),
    );

    try {
        expect($queries)->toHaveCount(4)
            ->and(collect($queries)->filter(fn (string $query): bool => str_contains($query, 'employee_units')))->toHaveCount(1)
            ->and(collect($queries)->filter(fn (string $query): bool => str_contains($query, 'employee_attendance_group_assignments')))->toHaveCount(1)
            ->and(collect($queries)->filter(fn (string $query): bool => str_contains($query, 'employee_bank_accounts')))->toHaveCount(1);
    } finally {
        @unlink($path);
    }
});

it('exports more rows than the import template maximum without truncation', function () {
    Employee::factory()->count(EmployeeImportSpreadsheet::MAX_ROWS + 1)->create([
        'employment_type' => EmploymentType::Staff,
        'is_active' => true,
    ]);
    $path = app(EmployeeUnifiedTemplateSpreadsheet::class)->createExport(
        e8Actor(),
        Employee::query()->orderByDesc('is_active')->orderByDesc('created_at')->orderByDesc('id'),
    );

    try {
        $contents = file_get_contents($path);
        $workbook = e8ReadWorkbook(is_string($contents) ? $contents : '');
        $dataRows = array_slice($workbook['rows'], 1);

        expect($workbook['rows'])->toHaveCount(EmployeeImportSpreadsheet::MAX_ROWS + 2)
            ->and($dataRows[0]->toArray()[0])->toBe(1)
            ->and($dataRows[499]->toArray()[0])->toBe(500)
            ->and($dataRows[500]->toArray()[0])->toBe(501)
            ->and($dataRows[2000]->toArray()[0])->toBe(2001)
            ->and($workbook['worksheet'])->toContain('<autoFilter ref="A1:AD2002"')
            ->not->toContain('dataValidations', 'hidden="1"');
    } finally {
        @unlink($path);
    }
});
