<?php

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Livewire\EmployeeManagement;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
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

function profileDetailUser(string $role): User
{
    return User::factory()->create(['role' => $role, 'is_active' => true]);
}

function profileDetailPayrollComponent(PayrollCalculationMethod $method = PayrollCalculationMethod::FixedMonthly): PayrollComponent
{
    return PayrollComponent::factory()->create([
        'type' => PayrollComponentType::Earning,
        'calculation_method' => $method,
        'tu_can_input_quantity' => $method->usesQuantity(),
        'is_active' => true,
    ]);
}

it('shows complete employee biodata payroll and bank details to super admin', function () {
    $employee = Employee::factory()->create([
        'employee_number' => '001.2024',
        'name' => 'Arif Hamdani',
        'position' => 'Staf Kepegawaian',
        'employment_type' => EmploymentType::Staff,
        'joined_at' => '2024-07-01',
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
        'domicile_address' => 'Jalan Pendidikan No. 45, Surakarta',
        'emergency_contact_name' => 'Kontak Darurat',
        'emergency_contact_relationship' => 'Saudara',
        'emergency_phone' => '089876543210',
    ]);
    $employeeAccount = User::factory()->create([
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
        'email' => '001.2024@accounts.invalid',
    ]);
    $employee->update(['user_id' => $employeeAccount->id]);
    $unit = SchoolUnit::factory()->create(['name' => 'Unit Utama', 'is_active' => true]);
    $employee->unitAssignments()->create([
        'school_unit_id' => $unit->id,
        'is_primary' => true,
        'effective_from' => '2024-07-01',
    ]);
    $component = profileDetailPayrollComponent();
    $component->update(['code' => 'GAJI_POKOK_DETAIL', 'name' => 'Gaji Pokok Detail']);
    EmployeePayrollComponent::factory()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'fixed_amount' => 62500.50,
        'rate' => null,
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'bank_name' => 'Bank BSI',
        'account_number' => '001234567890',
        'account_holder_name' => 'ARIF HAMDANI',
        'is_active' => true,
    ]);

    Livewire::actingAs(profileDetailUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Detail Profil Pegawai')
        ->assertSee('Informasi lengkap pegawai')
        ->assertSee('Data Utama')
        ->assertSee('Biodata')
        ->assertSee('Payroll')
        ->assertSee('Rekening Bank')
        ->assertSee('0123456789012345')
        ->assertSee('Laki-laki')
        ->assertSee('S1')
        ->assertSee('Menikah')
        ->assertSee('Rp 62.500,50')
        ->assertSee('Gaji Pokok Detail')
        ->assertDontSee('GAJI_POKOK_DETAIL')
        ->assertSee('Username (NIP)')
        ->assertSee('Terhubung dan Aktif')
        ->assertDontSee('001.2024@accounts.invalid')
        ->assertSee('001234567890')
        ->assertSee('ARIF HAMDANI')
        ->assertSee('Informasi ini merupakan konfigurasi gaji pegawai, bukan hasil penggajian bulanan.')
        ->assertSee('Edit Pegawai')
        ->assertSee($employee->tenure_label);
});

it('shows neutral empty states and preserves null versus zero children count', function () {
    $withoutBiodata = Employee::factory()->create(['name' => 'Pegawai Tanpa Biodata']);
    $withZeroChildren = Employee::factory()->create([
        'name' => 'Pegawai Anak Nol',
        'national_id_number' => '0001112223334444',
        'children_count' => 0,
    ]);

    $component = Livewire::actingAs(profileDetailUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $withoutBiodata->id);

    $component->assertSee('Belum ada riwayat penempatan.')
        ->assertSee('Belum ada penetapan kelompok absensi.')
        ->assertSee('Belum Terhubung')
        ->assertSee('Rekening bank belum ditambahkan.')
        ->assertSee('—');

    $component = Livewire::actingAs(profileDetailUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $withZeroChildren->id)
        ->assertSee('0001112223334444')
        ->assertSeeHtml('>0</dd>');
});

it('shows Indonesian enum labels and tenure from the existing accessor', function () {
    $employee = Employee::factory()->create([
        'name' => 'Pegawai Enum',
        'employment_type' => EmploymentType::Teacher,
        'employment_status' => EmployeeEmploymentStatus::Contract,
        'joined_at' => '2025-07-01',
        'gender' => EmployeeGender::Female,
        'education_level' => EmployeeEducationLevel::SmaSmk,
        'marital_status' => EmployeeMaritalStatus::Single,
    ]);

    Livewire::actingAs(profileDetailUser(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Guru')
        ->assertSee('Kontrak')
        ->assertSee('Perempuan')
        ->assertSee('SMA/SMK')
        ->assertSee('Belum Menikah')
        ->assertSee($employee->tenure_label);
});

it('limits admin kepegawaian to data utama and biodata with full nik', function () {
    $employee = Employee::factory()->create([
        'name' => 'Pegawai Admin Kepegawaian',
        'national_id_number' => '9998887776665555',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'account_number' => '000777888',
        'account_holder_name' => 'Rahasia Bank',
    ]);

    Livewire::actingAs(profileDetailUser(User::ROLE_ADMIN_KEPEGAWAIAN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Data Utama')
        ->assertSee('Biodata')
        ->assertSee('9998887776665555')
        ->assertDontSee('>Payroll<')
        ->assertDontSee('>Rekening Bank<')
        ->assertDontSee('000777888')
        ->assertDontSee('Rahasia Bank')
        ->assertDontSee('national_id_hash');
});

it('does not expose sensitive state to general admin', function () {
    $employee = Employee::factory()->create([
        'name' => 'Pegawai General Admin',
        'national_id_number' => '1234567890123456',
        'personal_email' => 'rahasia-pribadi@example.test',
    ]);
    EmployeeBankAccount::factory()->create([
        'employee_id' => $employee->id,
        'account_number' => '000555444',
        'account_holder_name' => 'Rekening Rahasia',
    ]);

    $component = Livewire::actingAs(profileDetailUser(User::ROLE_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('Data Utama')
        ->assertDontSee('>Biodata<')
        ->assertDontSee('>Payroll<')
        ->assertDontSee('>Rekening Bank<')
        ->assertDontSee('1234567890123456')
        ->assertDontSee('rahasia-pribadi@example.test')
        ->assertDontSee('000555444')
        ->assertDontSee('Rekening Rahasia')
        ->assertDontSee('national_id_hash');

    expect($component->html())->not->toContain('1234567890123456')
        ->not->toContain('rahasia-pribadi@example.test')
        ->not->toContain('000555444')
        ->not->toContain('Rekening Rahasia')
        ->not->toContain('national_id_hash');
});

it('rejects detail access for roles without employee management permission', function () {
    $employee = Employee::factory()->create(['national_id_number' => '4444333322221111']);
    $actor = profileDetailUser(User::ROLE_TU_UNIT);

    expect(Gate::forUser($actor)->allows('view', $employee))->toBeFalse();
});

it('stops sending biodata when actor permission changes before rerender', function () {
    $employee = Employee::factory()->create([
        'name' => 'Pegawai Perubahan Izin',
        'national_id_number' => '5555666677778888',
    ]);
    $actor = profileDetailUser(User::ROLE_ADMIN_KEPEGAWAIAN);

    Livewire::actingAs($actor)
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertSee('5555666677778888');

    $actor->update(['role' => User::ROLE_ADMIN]);

    Livewire::actingAs($actor->fresh())
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->assertDontSee('5555666677778888')
        ->assertDontSee('>Biodata<');
});

it('resets detail state when closing and opening a different employee', function () {
    $first = Employee::factory()->create([
        'name' => 'Pegawai Pertama',
        'national_id_number' => '1111111111111111',
    ]);
    $second = Employee::factory()->create([
        'name' => 'Pegawai Kedua',
        'national_id_number' => '2222222222222222',
    ]);

    $component = Livewire::actingAs(profileDetailUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $first->id)
        ->assertSee('1111111111111111')
        ->call('closeDetail')
        ->assertSet('isDetailOpen', false)
        ->assertSet('selectedEmployeeId', null)
        ->call('viewDetail', $second->id)
        ->assertSee('Pegawai Kedua')
        ->assertSee('2222222222222222')
        ->assertDontSee('1111111111111111');
});

it('opens the existing edit modal from detail without stacking modals', function () {
    $employee = Employee::factory()->create(['name' => 'Pegawai Edit Detail']);

    Livewire::actingAs(profileDetailUser(User::ROLE_SUPER_ADMIN))
        ->test(EmployeeManagement::class)
        ->call('viewDetail', $employee->id)
        ->call('editFromDetail')
        ->assertSet('isDetailOpen', false)
        ->assertSet('isEmployeeFormOpen', true)
        ->assertSet('employeeId', $employee->id)
        ->assertSee('Simpan Data Pegawai')
        ->assertDontSee('Detail Profil Pegawai');
});

it('keeps list queries bounded and loads detail only on open', function () {
    $admin = profileDetailUser(User::ROLE_SUPER_ADMIN);
    $employee = Employee::factory()->create(['name' => 'Pegawai Query Detail']);

    $countSelects = function (): int {
        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'))
            ->count();
    };

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($admin)->test(EmployeeManagement::class)->html();
    $listSelects = $countSelects();

    $component = Livewire::actingAs($admin)->test(EmployeeManagement::class);
    DB::flushQueryLog();
    $component->call('viewDetail', $employee->id);
    $openSelects = $countSelects();
    DB::flushQueryLog();

    $component->call('closeDetail');
    $closeSelects = $countSelects();
    DB::disableQueryLog();

    expect($listSelects)->toBe(5)
        ->and($openSelects)->toBe(12)
        ->and($closeSelects)->toBe(5);
});
