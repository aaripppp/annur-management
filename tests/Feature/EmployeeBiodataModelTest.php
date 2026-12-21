<?php

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-16 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('adds nullable biodata columns without changing existing required employee fields', function () {
    $columns = collect(Schema::getColumns('employees'))->keyBy('name');
    $biodataColumns = [
        'national_id_number',
        'national_id_hash',
        'gender',
        'birth_place',
        'birth_date',
        'employment_status',
        'education_level',
        'education_major',
        'marital_status',
        'spouse_name',
        'children_count',
        'personal_phone',
        'personal_email',
        'domicile_address',
        'emergency_phone',
        'emergency_contact_name',
        'emergency_contact_relationship',
    ];

    expect($columns->only($biodataColumns))->toHaveCount(count($biodataColumns));

    foreach ($biodataColumns as $column) {
        expect($columns[$column]['nullable'])->toBeTrue();
    }

    $employee = Employee::factory()->create([
        'employee_number' => '001.002.0003',
    ])->refresh();

    expect($employee->employee_number)->toBe('001.002.0003')
        ->and($employee->national_id_number)->toBeNull()
        ->and($employee->gender)->toBeNull()
        ->and($employee->birth_date)->toBeNull()
        ->and($employee->children_count)->toBeNull();

    expect(fn () => DB::table('employees')->insert([
        'employee_number' => null,
        'name' => null,
        'employment_type' => null,
        'joined_at' => null,
    ]))->toThrow(QueryException::class);
});

it('casts nullable biodata enums dates and children count without conflating null and zero', function () {
    $employee = Employee::factory()->create([
        'gender' => EmployeeGender::Female,
        'birth_date' => '1995-04-23',
        'employment_status' => EmployeeEmploymentStatus::Permanent,
        'education_level' => EmployeeEducationLevel::S1,
        'marital_status' => EmployeeMaritalStatus::Married,
        'children_count' => 0,
    ])->refresh();

    expect($employee->gender)->toBe(EmployeeGender::Female)
        ->and($employee->birth_date->toDateString())->toBe('1995-04-23')
        ->and($employee->employment_status)->toBe(EmployeeEmploymentStatus::Permanent)
        ->and($employee->education_level)->toBe(EmployeeEducationLevel::S1)
        ->and($employee->marital_status)->toBe(EmployeeMaritalStatus::Married)
        ->and($employee->children_count)->toBe(0);

    $employee->update([
        'gender' => null,
        'birth_date' => null,
        'employment_status' => null,
        'education_level' => null,
        'marital_status' => null,
        'children_count' => null,
    ]);
    $employee->refresh();

    expect($employee->gender)->toBeNull()
        ->and($employee->birth_date)->toBeNull()
        ->and($employee->employment_status)->toBeNull()
        ->and($employee->education_level)->toBeNull()
        ->and($employee->marital_status)->toBeNull()
        ->and($employee->children_count)->toBeNull();
});

it('exposes the approved Indonesian enum labels and option values', function () {
    expect(EmployeeGender::options())->toBe([
        'male' => 'Laki-laki',
        'female' => 'Perempuan',
    ])->and(EmployeeEmploymentStatus::options())->toBe([
        'permanent' => 'Tetap',
        'contract' => 'Kontrak',
        'honorary' => 'Honorer',
    ])->and(EmployeeEducationLevel::options())->toBe([
        'sd' => 'SD',
        'smp' => 'SMP',
        'sma_smk' => 'SMA/SMK',
        'd1' => 'D1',
        'd2' => 'D2',
        'd3' => 'D3',
        'd4' => 'D4',
        's1' => 'S1',
        's2' => 'S2',
        's3' => 'S3',
    ])->and(EmployeeMaritalStatus::options())->toBe([
        'single' => 'Belum Menikah',
        'married' => 'Menikah',
        'divorced' => 'Cerai Hidup',
        'widowed' => 'Cerai Mati',
    ]);
});

it('encrypts sensitive biodata and excludes all biodata and the blind index from serialization', function () {
    $employee = Employee::factory()->create([
        'national_id_number' => '0012345678901234',
        'spouse_name' => 'Nama Pasangan',
        'personal_phone' => '081234567890',
        'personal_email' => 'personal@example.test',
        'domicile_address' => 'Alamat Domisili',
        'emergency_phone' => '089876543210',
        'emergency_contact_name' => 'Kontak Darurat',
        'birth_place' => 'Surakarta',
        'children_count' => 2,
    ])->refresh();

    $raw = DB::table('employees')->where('id', $employee->id)->first();

    expect($raw->national_id_number)->not->toBe('0012345678901234')
        ->and($raw->spouse_name)->not->toBe('Nama Pasangan')
        ->and($raw->personal_phone)->not->toBe('081234567890')
        ->and($raw->personal_email)->not->toBe('personal@example.test')
        ->and($raw->domicile_address)->not->toBe('Alamat Domisili')
        ->and($raw->emergency_phone)->not->toBe('089876543210')
        ->and($raw->emergency_contact_name)->not->toBe('Kontak Darurat')
        ->and($raw->national_id_hash)->not->toBe('0012345678901234')
        ->and($employee->national_id_number)->toBe('0012345678901234')
        ->and($employee->spouse_name)->toBe('Nama Pasangan')
        ->and($employee->personal_phone)->toBe('081234567890');

    $serialized = $employee->toArray();

    foreach ([
        'national_id_number', 'national_id_hash', 'gender', 'birth_place', 'birth_date',
        'employment_status', 'education_level', 'education_major', 'marital_status',
        'spouse_name', 'children_count', 'personal_phone', 'personal_email',
        'domicile_address', 'emergency_phone', 'emergency_contact_name',
        'emergency_contact_relationship',
    ] as $hiddenField) {
        expect($serialized)->not->toHaveKey($hiddenField);
    }
});

it('keeps the NIK blind index synchronized and enforces uniqueness while allowing null values', function () {
    $first = Employee::factory()->create(['national_id_number' => '0012345678901234']);
    $second = Employee::factory()->create(['national_id_number' => null]);
    $third = Employee::factory()->create(['national_id_number' => null]);
    $originalHash = DB::table('employees')->where('id', $first->id)->value('national_id_hash');

    expect($originalHash)->toBe(Employee::nationalIdHash('0012345678901234'))
        ->and($originalHash)->not->toContain('0012345678901234')
        ->and($second->fresh()->national_id_hash)->toBeNull()
        ->and($third->fresh()->national_id_hash)->toBeNull();

    expect(fn () => Employee::factory()->create([
        'national_id_number' => '0012345678901234',
    ]))->toThrow(QueryException::class);

    $first->update(['national_id_number' => '0098765432101234']);
    $updatedHash = DB::table('employees')->where('id', $first->id)->value('national_id_hash');

    expect($updatedHash)->toBe(Employee::nationalIdHash('0098765432101234'))
        ->not->toBe($originalHash);

    $first->update(['national_id_number' => null]);

    expect(DB::table('employees')->where('id', $first->id)->value('national_id_hash'))->toBeNull()
        ->and($first->fresh()->national_id_number)->toBeNull();
});

it('rejects a non-null NIK that is not exactly 16 digits', function (string $invalidNationalId) {
    expect(fn () => Employee::factory()->create([
        'national_id_number' => $invalidNationalId,
    ]))->toThrow(InvalidArgumentException::class);
})->with([
    'too short' => '123456789012345',
    'too long' => '12345678901234567',
    'non numeric' => '123456789012345A',
]);

it('calculates complete calendar years and months for active and ended employees', function (array $attributes, string $expected) {
    $employee = Employee::factory()->create($attributes);

    expect($employee->tenure_label)->toBe($expected);
})->with([
    'active' => [['joined_at' => '2025-10-16', 'ended_at' => null], '1 tahun 2 bulan'],
    'ended' => [['joined_at' => '2020-01-10', 'ended_at' => '2022-06-10'], '2 tahun 5 bulan'],
    'future TMT' => [['joined_at' => '2027-01-01', 'ended_at' => null], '0 bulan'],
    'future end date uses today' => [['joined_at' => '2026-07-16', 'ended_at' => '2027-01-01'], '5 bulan'],
    'less than one month' => [['joined_at' => '2026-12-01', 'ended_at' => null], '0 bulan'],
    'month and year boundary' => [['joined_at' => '2025-11-16', 'ended_at' => null], '1 tahun 1 bulan'],
]);

it('calculates tenure without adding a database query', function () {
    $employee = Employee::factory()->create([
        'joined_at' => '2025-10-16',
        'ended_at' => null,
    ])->fresh();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $label = $employee->tenure_label;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($label)->toBe('1 tahun 2 bulan')
        ->and($queries)->toBeEmpty();
});
