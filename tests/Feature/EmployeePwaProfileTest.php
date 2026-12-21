<?php

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    Date::setTestNow('2026-12-17 08:00:00 Asia/Jakarta');
});

afterEach(function () {
    Date::setTestNow();
});

/** @return array{user: User, employee: Employee, primaryUnit: SchoolUnit, additionalUnit: SchoolUnit} */
function employeePwaProfileContext(array $employeeOverrides = []): array
{
    $user = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'email' => 'akun.pegawai@example.test',
        'password' => 'password',
    ]);
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'employee_number' => '001.2024',
        'name' => 'Arif Hamdani',
        'position' => 'Staf Kepegawaian',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2024-07-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeOverrides));
    $primaryUnit = SchoolUnit::factory()->create(['name' => 'Unit Utama Profil', 'is_active' => true]);
    $additionalUnit = SchoolUnit::factory()->create(['name' => 'Unit Tambahan Profil', 'is_active' => true]);

    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $primaryUnit->id,
        'effective_from' => '2024-07-01',
        'effective_until' => null,
        'is_primary' => true,
    ]);
    EmployeeUnit::factory()->create([
        'employee_id' => $employee->id,
        'school_unit_id' => $additionalUnit->id,
        'effective_from' => '2025-01-01',
        'effective_until' => null,
        'is_primary' => false,
    ]);

    return compact('user', 'employee', 'primaryUnit', 'additionalUnit');
}

it('renders the authenticated employee complete private profile with actual data contract', function () {
    $context = employeePwaProfileContext([
        'national_id_number' => '0123456789012345',
        'gender' => EmployeeGender::Male,
        'birth_place' => 'Surakarta',
        'birth_date' => '1990-01-23',
        'employment_status' => EmployeeEmploymentStatus::Permanent,
        'education_level' => EmployeeEducationLevel::S1,
        'education_major' => 'Pendidikan Matematika',
        'marital_status' => EmployeeMaritalStatus::Married,
        'spouse_name' => 'Nama Pasangan',
        'children_count' => 0,
        'personal_phone' => '081234567890',
        'personal_email' => 'pribadi@example.test',
        'domicile_address' => 'Jalan Pendidikan 45',
        'emergency_contact_name' => 'Kontak Darurat',
        'emergency_contact_relationship' => 'Saudara',
        'emergency_phone' => '089876543210',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $context['employee']->id,
        'bank_name' => 'Bank BSI',
        'account_number' => '001234567890',
        'account_holder_name' => 'ARIF HAMDANI',
        'is_active' => true,
    ]);
    $otherEmployee = Employee::factory()->create([
        'name' => 'Pegawai Rahasia Lain',
        'national_id_number' => '9999888877776666',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $otherEmployee->id,
        'account_number' => '000000999999',
        'account_holder_name' => 'REKENING PEGAWAI LAIN',
    ]);

    $response = $this->actingAs($context['user'])->get(route('employee.profile.edit'));

    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Akun Saya')
        ->assertSee('EMPLOYEE ID')
        ->assertSee('Arif Hamdani')
        ->assertSee('001.2024')
        ->assertSee('Unit Utama Profil')
        ->assertSee('Unit Tambahan Profil')
        ->assertSee('0123456789012345')
        ->assertSee('Laki-laki')
        ->assertSee('Tetap')
        ->assertSee('S1')
        ->assertSee('Menikah')
        ->assertSee('>0<', false)
        ->assertSee('pribadi@example.test')
        ->assertSee('001234567890')
        ->assertSee('ARIF HAMDANI')
        ->assertSee(route('employee.profile.update'), false)
        ->assertSee(route('employee.password.update'), false)
        ->assertSee(route('employee.logout'), false)
        ->assertDontSee('Pegawai Rahasia Lain')
        ->assertDontSee('9999888877776666')
        ->assertDontSee('000000999999')
        ->assertDontSee('REKENING PEGAWAI LAIN')
        ->assertDontSee('national_id_hash');
});

it('renders neutral empty states without failing on nullable profile data', function () {
    $context = employeePwaProfileContext([
        'position' => null,
        'national_id_number' => null,
        'gender' => null,
        'birth_place' => null,
        'birth_date' => null,
        'employment_status' => null,
        'education_level' => null,
        'education_major' => null,
        'marital_status' => null,
        'spouse_name' => null,
        'children_count' => null,
        'personal_phone' => null,
        'personal_email' => null,
        'domicile_address' => null,
        'emergency_contact_name' => null,
        'emergency_contact_relationship' => null,
        'emergency_phone' => null,
    ]);

    $this->actingAs($context['user'])
        ->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee('Belum diisi')
        ->assertSee('Rekening belum tersedia')
        ->assertSee('Karyawan');
});

it('keeps the password sheet open with existing validation errors', function () {
    $context = employeePwaProfileContext();

    $this->actingAs($context['user'])
        ->from(route('employee.profile.edit'))
        ->put(route('employee.password.update'), [
            'current_password' => 'password-salah',
            'password' => 'PasswordBaru123!',
            'password_confirmation' => 'PasswordBaru123!',
        ])
        ->assertRedirect(route('employee.profile.edit'))
        ->assertSessionHasErrorsIn('updatePassword', ['current_password']);

    $this->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee('Password saat ini tidak sesuai.')
        ->assertSee("employeeProfileSheets('password')", false);
});

it('keeps the administrator profile on the existing admin presentation', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $this->actingAs($admin)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('Profil Saya')
        ->assertDontSee('EMPLOYEE ID')
        ->assertDontSee('Biodata Saya');
});

it('renders adaptive employee chrome colors for direct page loads', function () {
    $context = employeePwaProfileContext();

    $this->actingAs($context['user'])
        ->get(route('employee.home'))
        ->assertOk()
        ->assertSee('name="theme-color" content="#142e29"', false)
        ->assertSee('data-employee-theme-color="#142e29"', false)
        ->assertSee('data-employee-chrome="forest"', false)
        ->assertSee('content="black-translucent"', false);

    $this->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee('name="theme-color" content="#f4f6f3"', false)
        ->assertSee('data-employee-theme-color="#f4f6f3"', false)
        ->assertSee('data-employee-chrome="canvas"', false)
        ->assertSee('content="default"', false);

    $this->get(route('employee.payslips.index'))
        ->assertOk()
        ->assertSee('name="theme-color" content="#f4f6f3"', false)
        ->assertSee('data-employee-theme-color="#f4f6f3"', false)
        ->assertSee('data-employee-chrome="canvas"', false);

    $layout = file_get_contents(resource_path('views/layouts/employee.blade.php'));

    expect($layout)
        ->toContain("pathname === '/pegawai/beranda'")
        ->toContain("document.addEventListener('livewire:navigate'")
        ->toContain("document.addEventListener('livewire:navigated'")
        ->toContain("querySelector('[data-employee-chrome]')")
        ->toContain("style.setProperty('--employee-top-color'");

    expect(file_get_contents(resource_path('css/app.css')))
        ->toContain(".employee-shell:has([data-employee-chrome='forest'])")
        ->toContain(".employee-shell:has([data-employee-chrome='canvas'])");
});

it('keeps employee sheet sections intrinsic inside one scroll container', function () {
    $styles = file_get_contents(resource_path('css/app.css'));

    expect($styles)
        ->toContain('.employee-shell .emp-sheet__panel { position: relative; width: 100%; max-width: 640px; max-height: min(88dvh,850px); min-height: 0;')
        ->toContain('min-height: 0; flex: 1 1 auto; overflow-x: hidden; overflow-y: auto;')
        ->toContain('.employee-shell .emp-sheet__content > * { min-width: 0; max-width: 100%; flex-shrink: 0; }')
        ->toContain('overflow-wrap: anywhere; word-break: break-word;');
});
