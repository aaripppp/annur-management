<?php

use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Services\EmployeeBankAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('creates one encrypted bank account and updates it without double encryption', function () {
    $service = app(EmployeeBankAccountService::class);
    $employee = Employee::factory()->create();

    $created = $service->save($employee, [
        'bank_name' => ' Bank Syariah Indonesia ',
        'account_number' => ' 001234567890 ',
        'account_holder_name' => ' Nur Aini ',
    ]);
    $stored = DB::table('employee_bank_accounts')->where('id', $created->id)->firstOrFail();

    expect($created->bank_name)->toBe('Bank Syariah Indonesia')
        ->and($created->account_number)->toBe('001234567890')
        ->and($created->account_holder_name)->toBe('Nur Aini')
        ->and($stored->account_number)->not->toBe('001234567890')
        ->and($created->toArray())->not->toHaveKeys(['account_number', 'account_holder_name']);

    $updated = $service->save($employee, [
        'bank_name' => 'Bank Mandiri',
        'account_number' => '009876543210',
        'account_holder_name' => 'Nur Aini',
    ]);
    $updatedStored = DB::table('employee_bank_accounts')->where('id', $updated->id)->firstOrFail();

    expect($updated->is($created))->toBeTrue()
        ->and(EmployeeBankAccount::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and($updated->bank_name)->toBe('Bank Mandiri')
        ->and($updated->fresh()?->account_number)->toBe('009876543210')
        ->and($updatedStored->account_number)->not->toBe('009876543210')
        ->and($updatedStored->account_number)->not->toBe($stored->account_number);
});

it('deactivates an account while preserving the record and its ciphertext', function () {
    $service = app(EmployeeBankAccountService::class);
    $account = EmployeeBankAccount::factory()->create([
        'account_number' => '001122334455',
        'is_active' => true,
    ]);
    $storedBefore = DB::table('employee_bank_accounts')->where('id', $account->id)->firstOrFail();

    $deactivated = $service->deactivate($account->employee);
    $storedAfter = DB::table('employee_bank_accounts')->where('id', $account->id)->firstOrFail();

    expect($deactivated?->is_active)->toBeFalse()
        ->and($storedAfter->account_number)->toBe($storedBefore->account_number)
        ->and($storedAfter->account_holder_name)->toBe($storedBefore->account_holder_name)
        ->and($deactivated?->fresh()?->account_number)->toBe('001122334455')
        ->and($service->deactivate($account->employee)?->is_active)->toBeFalse();
});

it('deletes an existing account and treats a missing account as a no-op', function () {
    $service = app(EmployeeBankAccountService::class);
    $account = EmployeeBankAccount::factory()->create();
    $employee = $account->employee;

    $service->delete($employee);

    expect(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();

    $service->delete($employee);

    expect(EmployeeBankAccount::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('validates bank name, string account number and account holder name', function () {
    $service = app(EmployeeBankAccountService::class);
    $employee = Employee::factory()->create();

    expect(fn () => $service->save($employee, [
        'bank_name' => ' ',
        'account_number' => '001234',
        'account_holder_name' => 'Nur Aini',
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->save($employee, [
            'bank_name' => 'Bank BRI',
            'account_number' => 1234,
            'account_holder_name' => 'Nur Aini',
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->save($employee, [
            'bank_name' => 'Bank BRI',
            'account_number' => '001234',
            'account_holder_name' => ' ',
        ]))->toThrow(ValidationException::class)
        ->and(EmployeeBankAccount::query()->count())->toBe(0);
});
