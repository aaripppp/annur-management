<?php

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function () {
    Date::setTestNow('2026-12-16 08:00:00');
});

afterEach(function () {
    Date::setTestNow();
});

function employeeBiodataAdministrator(string $role): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

it('creates an employee with complete normalized biodata', function () {
    $superAdmin = employeeBiodataAdministrator(User::ROLE_SUPER_ADMIN);

    Livewire::actingAs($superAdmin)
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', ' 01.002.0003 ')
        ->set('name', 'Pegawai Biodata Lengkap')
        ->set('employmentType', EmploymentType::Staff->value)
        ->set('position', 'Staf Administrasi')
        ->set('joinedAt', '2025-01-15')
        ->set('nationalIdNumber', ' 0012345678901234 ')
        ->set('gender', EmployeeGender::Female->value)
        ->set('birthPlace', '  Surakarta  ')
        ->set('birthDate', '1995-04-23')
        ->set('employmentStatus', EmployeeEmploymentStatus::Permanent->value)
        ->set('educationLevel', EmployeeEducationLevel::S1->value)
        ->set('educationMajor', '  Pendidikan Matematika  ')
        ->set('maritalStatus', EmployeeMaritalStatus::Married->value)
        ->set('spouseName', '  Nama Pasangan  ')
        ->set('childrenCount', '0')
        ->set('personalPhone', ' 081234567890 ')
        ->set('personalEmail', ' pribadi@example.test ')
        ->set('domicileAddress', '  Jalan Pendidikan  ')
        ->set('emergencyPhone', ' 089876543210 ')
        ->set('emergencyContactName', '  Kontak Darurat  ')
        ->set('emergencyContactRelationship', '  Saudara  ')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', '01.002.0003')->firstOrFail();

    expect($employee)
        ->national_id_number->toBe('0012345678901234')
        ->gender->toBe(EmployeeGender::Female)
        ->birth_place->toBe('Surakarta')
        ->birth_date->toDateString()->toBe('1995-04-23')
        ->employment_status->toBe(EmployeeEmploymentStatus::Permanent)
        ->education_level->toBe(EmployeeEducationLevel::S1)
        ->education_major->toBe('Pendidikan Matematika')
        ->marital_status->toBe(EmployeeMaritalStatus::Married)
        ->spouse_name->toBe('Nama Pasangan')
        ->children_count->toBe(0)
        ->personal_phone->toBe('081234567890')
        ->personal_email->toBe('pribadi@example.test')
        ->domicile_address->toBe('Jalan Pendidikan')
        ->emergency_phone->toBe('089876543210')
        ->emergency_contact_name->toBe('Kontak Darurat')
        ->emergency_contact_relationship->toBe('Saudara');
});

it('allows every optional biodata field to remain null', function () {
    Livewire::actingAs(employeeBiodataAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('openCreate')
        ->set('employeeNumber', 'BIO-NULL-01')
        ->set('name', 'Pegawai Tanpa Biodata')
        ->set('employmentType', EmploymentType::Teacher->value)
        ->set('joinedAt', '2025-01-01')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $employee = Employee::query()->where('employee_number', 'BIO-NULL-01')->firstOrFail();

    expect($employee->national_id_number)->toBeNull()
        ->and($employee->gender)->toBeNull()
        ->and($employee->birth_place)->toBeNull()
        ->and($employee->birth_date)->toBeNull()
        ->and($employee->employment_status)->toBeNull()
        ->and($employee->education_level)->toBeNull()
        ->and($employee->children_count)->toBeNull();
});

it('populates updates and intentionally clears optional biodata', function () {
    $admin = employeeBiodataAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN);
    $employee = Employee::factory()->create([
        'national_id_number' => '0012345678901234',
        'gender' => EmployeeGender::Male,
        'birth_place' => 'Bandung',
        'birth_date' => '1990-01-02',
        'employment_status' => EmployeeEmploymentStatus::Contract,
        'education_level' => EmployeeEducationLevel::D3,
        'education_major' => 'Akuntansi',
        'marital_status' => EmployeeMaritalStatus::Married,
        'spouse_name' => 'Nama Lama',
        'children_count' => 2,
        'personal_phone' => '081111111111',
        'personal_email' => 'lama@example.test',
        'domicile_address' => 'Alamat Lama',
        'emergency_phone' => '082222222222',
        'emergency_contact_name' => 'Kontak Lama',
        'emergency_contact_relationship' => 'Orang Tua',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('nationalIdNumber', '0012345678901234')
        ->assertSet('gender', EmployeeGender::Male->value)
        ->assertSet('childrenCount', '2')
        ->assertSet('personalEmail', 'lama@example.test');

    foreach ([
        'nationalIdNumber', 'gender', 'birthPlace', 'birthDate', 'employmentStatus', 'educationLevel',
        'educationMajor', 'maritalStatus', 'spouseName', 'childrenCount', 'personalPhone', 'personalEmail',
        'domicileAddress', 'emergencyPhone', 'emergencyContactName', 'emergencyContactRelationship',
    ] as $property) {
        $component->set($property, '');
    }

    $component->call('saveEmployee')->assertHasNoErrors();
    $employee->refresh();

    expect($employee->national_id_number)->toBeNull()
        ->and($employee->gender)->toBeNull()
        ->and($employee->birth_place)->toBeNull()
        ->and($employee->birth_date)->toBeNull()
        ->and($employee->employment_status)->toBeNull()
        ->and($employee->education_level)->toBeNull()
        ->and($employee->marital_status)->toBeNull()
        ->and($employee->children_count)->toBeNull()
        ->and($employee->personal_email)->toBeNull();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('childrenCount', '0')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($employee->refresh()->children_count)->toBe(0);
});

it('uses the indexed blind hash for NIK uniqueness while allowing the current employee value', function () {
    $admin = employeeBiodataAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN);
    $first = Employee::factory()->create(['national_id_number' => '0012345678901234']);
    $second = Employee::factory()->create(['national_id_number' => null]);

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $first->id)
        ->call('saveEmployee')
        ->assertHasNoErrors();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $second->id)
        ->set('nationalIdNumber', '0012345678901234')
        ->call('saveEmployee')
        ->assertHasErrors(['nationalIdNumber'])
        ->assertSee('NIK sudah digunakan oleh pegawai lain.');

    expect($second->refresh()->national_id_number)->toBeNull();
});

it('detects concurrent biodata changes with the existing edit snapshot', function () {
    $admin = employeeBiodataAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN);
    $employee = Employee::factory()->create(['spouse_name' => 'Nilai Awal']);
    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('spouseName', 'Nilai Form Lama');

    $employee->update(['spouse_name' => 'Nilai Pengguna Lain']);

    $component->call('saveEmployee')
        ->assertHasErrors(['employeeConflict'])
        ->assertDispatched('employee-form-errors', tab: 'main');

    expect($employee->refresh()->spouse_name)->toBe('Nilai Pengguna Lain');
});

it('allows only active super admin and admin kepegawaian to manage biodata', function (string $role, bool $allowed) {
    $user = employeeBiodataAdministrator($role);

    expect(Gate::forUser($user)->allows('manageBiodata', Employee::class))->toBe($allowed);
})->with([
    'super admin' => [User::ROLE_SUPER_ADMIN, true],
    'admin kepegawaian' => [User::ROLE_ADMIN_KEPEGAWAIAN, true],
    'general admin' => [User::ROLE_ADMIN, false],
    'admin payroll' => [User::ROLE_ADMIN_PAYROLL, false],
]);

it('does not load or render biodata for general admin and rejects a manipulated payload', function () {
    $admin = employeeBiodataAdministrator(User::ROLE_ADMIN);
    $employee = Employee::factory()->create([
        'national_id_number' => '0012345678901234',
        'personal_phone' => '081299999999',
        'personal_email' => 'rahasia@example.test',
    ]);

    $component = Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSet('nationalIdNumber', '')
        ->assertSet('personalPhone', '')
        ->assertDontSee('0012345678901234')
        ->assertDontSee('081299999999')
        ->assertDontSee('rahasia@example.test')
        ->assertDontSee('Biodata')
        ->set('personalPhone', '081200000000')
        ->call('saveEmployee')
        ->assertForbidden();

    expect($employee->refresh()->personal_phone)->toBe('081299999999');
});

it('preserves encrypted NIK and its blind hash during an authorized core-only update', function () {
    $admin = employeeBiodataAdministrator(User::ROLE_ADMIN);
    $employee = Employee::factory()->create([
        'name' => 'Nama Sebelum',
        'national_id_number' => '0012345678901234',
        'personal_phone' => '081234567890',
    ]);
    $before = DB::table('employees')->where('id', $employee->id)->first();

    Livewire::actingAs($admin)
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->set('name', 'Nama Sesudah')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    $after = DB::table('employees')->where('id', $employee->id)->first();

    expect($employee->refresh()->name)->toBe('Nama Sesudah')
        ->and($employee->national_id_number)->toBe('0012345678901234')
        ->and($employee->personal_phone)->toBe('081234567890')
        ->and($after->national_id_number)->toBe($before->national_id_number)
        ->and($after->national_id_hash)->toBe($before->national_id_hash);
});

it('renders only authorized form tabs with the approved modal structure', function () {
    $employee = Employee::factory()->create();

    Livewire::actingAs(employeeBiodataAdministrator(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSee('Data Utama')
        ->assertSee('Biodata')
        ->assertSee('Payroll')
        ->assertSee('Rekening Bank')
        ->assertSeeHtml('max-w-6xl')
        ->assertSeeHtml('type="radio"')
        ->assertSeeHtml("@click=\"activeTab = 'biodata'\"");

    Livewire::actingAs(employeeBiodataAdministrator(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSee('Data Utama')
        ->assertSee('Biodata')
        ->assertSee('Rekening Bank')
        ->assertDontSee('Payroll');

    Livewire::actingAs(employeeBiodataAdministrator(User::ROLE_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('edit', $employee->id)
        ->assertSee('Data Utama')
        ->assertDontSee('Biodata')
        ->assertDontSee('Rekening Bank');
});

it('keeps sensitive biodata columns out of employee list models', function () {
    Employee::factory()->create([
        'national_id_number' => '0012345678901234',
        'personal_email' => 'private@example.test',
    ]);

    $employees = Livewire::actingAs(employeeBiodataAdministrator(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->viewData('employees');

    expect(array_keys($employees->first()->getAttributes()))
        ->toContain('id', 'employee_number', 'name', 'employment_type', 'created_at')
        ->not->toContain('national_id_number', 'national_id_hash', 'personal_email', 'personal_phone');
});

it('returns private response headers for the employee master page', function () {
    $response = $this->actingAs(employeeBiodataAdministrator(User::ROLE_SUPER_ADMIN))
        ->get(route('employees.index'))
        ->assertOk()
        ->assertHeader('Pragma', 'no-cache')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->headers->get('Cache-Control'))
        ->toContain('no-store')
        ->toContain('private');
});
