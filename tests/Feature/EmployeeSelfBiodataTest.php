<?php

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\Payroll;
use App\Models\User;
use App\Services\EmployeeSelfBiodataService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array{user:User,employee:Employee} */
function selfBiodataContext(array $employeeOverrides = []): array
{
    $user = User::factory()->create([
        'name' => 'Nama Akun Lama',
        'email' => 'akun.'.Str::lower((string) Str::uuid()).'@example.test',
        'role' => User::ROLE_EMPLOYEE,
        'is_active' => true,
    ]);
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
        'name' => 'Nama Pegawai Lama',
        'joined_at' => '2025-01-01',
        'ended_at' => null,
        'is_active' => true,
    ], $employeeOverrides));

    return compact('user', 'employee');
}

/** @return array<string,mixed> */
function selfBiodataPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Nama Pegawai Baru',
        'national_id_number' => '0123456789012345',
        'gender' => EmployeeGender::Female->value,
        'birth_place' => 'Surakarta',
        'birth_date' => '1992-05-10',
        'education_level' => EmployeeEducationLevel::S1->value,
        'education_major' => 'Pendidikan Matematika',
        'marital_status' => EmployeeMaritalStatus::Married->value,
        'spouse_name' => 'Nama Pasangan',
        'children_count' => '0',
        'personal_phone' => '081234567890',
        'personal_email' => 'pribadi@example.test',
        'domicile_address' => 'Jalan Pendidikan 45',
        'emergency_contact_name' => 'Kontak Darurat',
        'emergency_contact_relationship' => 'Saudara',
        'emergency_phone' => '089876543210',
    ], $overrides);
}

it('updates only the authenticated employee biodata and keeps payroll and attendance unchanged', function () {
    $context = selfBiodataContext([
        'gender' => EmployeeGender::Male,
        'birth_place' => 'Bandung',
        'birth_date' => '1990-01-02',
    ]);
    $other = selfBiodataContext(['name' => 'Pegawai Lain']);
    $payroll = Payroll::factory()->create([
        'employee_id' => $context['employee']->id,
        'employee_number' => $context['employee']->employee_number,
        'employee_name' => 'Snapshot Nama Lama',
    ]);
    $attendance = EmployeeAttendance::factory()->create([
        'employee_id' => $context['employee']->id,
    ]);
    $accountEmail = $context['user']->email;
    $payrollSnapshot = $payroll->getAttributes();
    $attendanceSnapshot = $attendance->getAttributes();

    $response = $this->actingAs($context['user'])
        ->patch(route('employee.profile.biodata.update'), selfBiodataPayload([
            'employee_id' => $other['employee']->id,
            'employee_number' => 'NIP-DILARANG',
            'employment_status' => 'permanent',
            'position' => 'Jabatan Dilarang',
            'is_active' => false,
            'user_id' => $other['user']->id,
            'national_id_hash' => str_repeat('a', 64),
            'email' => 'ubah-login@example.test',
            'role' => User::ROLE_SUPER_ADMIN,
        ]));

    $response
        ->assertRedirect(route('employee.profile.edit'))
        ->assertSessionHas('employee_profile_sheet', 'biodata')
        ->assertSessionHas('profile_notification.message', 'Biodata berhasil diperbarui.');

    $employee = $context['employee']->refresh();

    expect($employee)
        ->name->toBe('Nama Pegawai Lama')
        ->national_id_number->toBe('0123456789012345')
        ->gender->toBe(EmployeeGender::Male)
        ->birth_place->toBe('Bandung')
        ->birth_date->toDateString()->toBe('1990-01-02')
        ->education_level->toBe(EmployeeEducationLevel::S1)
        ->education_major->toBe('Pendidikan Matematika')
        ->marital_status->toBe(EmployeeMaritalStatus::Married)
        ->spouse_name->toBe('Nama Pasangan')
        ->children_count->toBe(0)
        ->personal_phone->toBe('081234567890')
        ->personal_email->toBe('pribadi@example.test')
        ->domicile_address->toBe('Jalan Pendidikan 45')
        ->emergency_contact_name->toBe('Kontak Darurat')
        ->emergency_contact_relationship->toBe('Saudara')
        ->emergency_phone->toBe('089876543210')
        ->employee_number->toBe($context['employee']->employee_number)
        ->position->toBe($context['employee']->position)
        ->is_active->toBeTrue()
        ->user_id->toBe($context['user']->id)
        ->and($context['user']->refresh())
        ->name->toBe('Nama Akun Lama')
        ->email->toBe($accountEmail)
        ->role->toBe(User::ROLE_EMPLOYEE)
        ->and($other['employee']->refresh()->name)->toBe('Pegawai Lain')
        ->and($payroll->refresh()->getAttributes())->toEqual($payrollSnapshot)
        ->and($attendance->refresh()->getAttributes())->toEqual($attendanceSnapshot);

    $rawEmployee = DB::table('employees')->where('id', $employee->id)->first();

    expect($rawEmployee->national_id_number)->not->toBe('0123456789012345')
        ->and($rawEmployee->personal_email)->not->toBe('pribadi@example.test')
        ->and($rawEmployee->national_id_hash)->toBe(Employee::nationalIdHash('0123456789012345'));
});

it('cannot target another employee and the dedicated policy denies another employee record', function () {
    $context = selfBiodataContext();
    $other = selfBiodataContext(['name' => 'Target Pegawai Lain']);

    expect(Gate::forUser($context['user'])->allows('updateOwnBiodata', $context['employee']))->toBeTrue()
        ->and(Gate::forUser($context['user'])->denies('updateOwnBiodata', $other['employee']))->toBeTrue();

    $this->actingAs($context['user'])
        ->patch(route('employee.profile.biodata.update'), selfBiodataPayload([
            'name' => 'Nama Milik Sendiri',
            'employee_id' => $other['employee']->id,
            'personal_phone' => '081200000001',
        ]))
        ->assertRedirect(route('employee.profile.edit'));

    app(EmployeeSelfBiodataService::class)->update($context['user'], [
        'name' => 'Manipulasi Langsung Service',
        'gender' => EmployeeGender::Female->value,
        'birth_place' => 'Manipulasi Kota',
        'birth_date' => '2000-01-01',
        'personal_phone' => '081200000002',
    ]);

    expect($context['employee']->refresh())
        ->name->toBe('Nama Pegawai Lama')
        ->gender->toBeNull()
        ->birth_place->toBeNull()
        ->birth_date->toBeNull()
        ->personal_phone->toBe('081200000002')
        ->and($other['employee']->refresh()->name)->toBe('Target Pegawai Lain');
});

it('rejects duplicate national ids while allowing the authenticated employee existing national id', function () {
    Employee::factory()->create(['national_id_number' => '1111222233334444']);
    $context = selfBiodataContext(['national_id_number' => '0123456789012345']);

    $this->actingAs($context['user'])
        ->patch(route('employee.profile.biodata.update'), selfBiodataPayload([
            'national_id_number' => '1111222233334444',
        ]))
        ->assertRedirect(route('employee.profile.edit'))
        ->assertSessionHasErrorsIn('employeeBiodata', ['national_id_number']);

    expect($context['employee']->refresh()->national_id_number)->toBe('0123456789012345');

    $this->patch(route('employee.profile.biodata.update'), selfBiodataPayload([
        'national_id_number' => '5555666677778888',
    ]))->assertSessionHasNoErrors();

    expect($context['employee']->refresh()->national_id_number)->toBe('5555666677778888');

    $rawEmployee = DB::table('employees')->where('id', $context['employee']->id)->first();

    expect($rawEmployee->national_id_number)->not->toBe('5555666677778888')
        ->and($rawEmployee->national_id_hash)->toBe(Employee::nationalIdHash('5555666677778888'));
});

it('uses the database unique index as the final national id concurrency protection', function () {
    Employee::factory()->create(['national_id_number' => '1111222233334444']);
    $context = selfBiodataContext();

    try {
        app(EmployeeSelfBiodataService::class)->update($context['user'], [
            'national_id_number' => '1111222233334444',
        ]);

        $this->fail('Duplicate NIK should have failed.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('national_id_number');
    }
});

it('does not write when normalized biodata has not changed', function () {
    $context = selfBiodataContext([
        'national_id_number' => '0123456789012345',
        'gender' => EmployeeGender::Male,
        'children_count' => 0,
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $updatedAt = $context['employee']->updated_at;

    $this->actingAs($context['user'])
        ->patch(route('employee.profile.biodata.update'), [
            'national_id_number' => '0123456789012345',
            'children_count' => '0',
        ])
        ->assertSessionHasNoErrors();

    expect($context['employee']->refresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('validates biodata inline without flashing sensitive fields and keeps responses private', function () {
    $context = selfBiodataContext([
        'national_id_number' => '0123456789012345',
        'personal_phone' => '081111111111',
    ]);

    $this->actingAs($context['user'])
        ->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Edit Biodata')
        ->assertSee(route('employee.profile.biodata.update'), false)
        ->assertSee('Perubahan data yang terkunci dapat diajukan melalui bagian kepegawaian.')
        ->assertDontSee('name="name"', false)
        ->assertDontSee('name="gender"', false)
        ->assertDontSee('name="birth_place"', false)
        ->assertDontSee('name="birth_date"', false);

    $response = $this->patch(route('employee.profile.biodata.update'), selfBiodataPayload([
        'name' => '',
        'national_id_number' => '123',
        'gender' => 'invalid',
        'birth_date' => '2999-01-01',
        'children_count' => '-1',
        'personal_email' => 'bukan-email',
        'personal_phone' => '089999999999',
    ]));

    $response
        ->assertRedirect(route('employee.profile.edit'))
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSessionHasErrorsIn('employeeBiodata', [
            'national_id_number',
            'children_count',
            'personal_email',
        ])
        ->assertSessionHas('employee_profile_sheet', 'biodata')
        ->assertSessionHas('employee_biodata_editing', true)
        ->assertSessionMissing('_old_input.national_id_number')
        ->assertSessionMissing('_old_input.personal_phone')
        ->assertSessionMissing('_old_input.personal_email')
        ->assertSessionMissing('_old_input.domicile_address');

    $this->get(route('employee.profile.edit'))
        ->assertOk()
        ->assertSee('editing: true', false)
        ->assertSee('NIK harus terdiri dari tepat 16 digit.');

    expect($context['employee']->refresh())
        ->name->toBe('Nama Pegawai Lama')
        ->gender->toBeNull()
        ->birth_place->toBeNull()
        ->birth_date->toBeNull();
});
