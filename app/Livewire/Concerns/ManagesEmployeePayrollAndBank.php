<?php

namespace App\Livewire\Concerns;

use App\Enums\PayrollCalculationMethod;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Services\EmployeeBankAccountService;
use App\Services\EmployeePayrollConfigurationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait ManagesEmployeePayrollAndBank
{
    #[Locked]
    public ?int $payrollEmployeeId = null;

    #[Locked]
    public bool $isPayrollPanelOpen = false;

    #[Locked]
    public string $payrollMasterSignature = '';

    #[Locked]
    public string $payrollEmployeeLabel = '';

    /** @var array<int, array{rate: string, fixed_amount: string}> */
    public array $payrollInputs = [];

    /** @var array<int, string|null> */
    #[Locked]
    public array $payrollRowTokens = [];

    public string $bankName = '';

    public string $bankAccountNumber = '';

    public string $bankAccountHolderName = '';

    public bool $bankIsActive = true;

    #[Locked]
    public bool $bankAccountExists = false;

    #[Locked]
    public ?string $bankRowToken = null;

    protected function openPayrollPanelFor(int $employeeId): void
    {
        $this->authorize('manage-payroll');

        $employee = Employee::query()->findOrFail($employeeId);
        $this->loadPayrollPanel($employee);
        $this->resetValidation();
    }

    public function closePayrollPanel(): void
    {
        abort_unless($this->canManagePayroll() || $this->canManageBankAccount(), 403);
        $this->resetPayrollPanel();
        $this->resetValidation();
    }

    protected function loadPayrollPanel(Employee $employee): void
    {
        $canManagePayroll = $this->canManagePayroll();
        $canManageBankAccount = $this->canManageBankAccount();
        abort_unless($canManagePayroll || $canManageBankAccount, 403);

        $components = $canManagePayroll ? $this->activePayrollComponents() : new Collection;
        $configurations = $canManagePayroll
            ? EmployeePayrollComponent::query()
                ->where('employee_id', $employee->id)
                ->whereIn('payroll_component_id', $components->pluck('id'))
                ->get()
                ->keyBy('payroll_component_id')
            : collect();
        $account = $canManageBankAccount
            ? EmployeeBankAccount::query()->where('employee_id', $employee->id)->first()
            : null;

        $this->payrollEmployeeId = $employee->id;
        $this->payrollEmployeeLabel = $employee->employee_number.' · '.$employee->name;
        $this->isPayrollPanelOpen = true;
        $this->payrollMasterSignature = $this->payrollMasterSignatureFor($components);
        $this->payrollInputs = [];
        $this->payrollRowTokens = [];

        foreach ($components as $component) {
            $configuration = $configurations->get($component->id);
            $this->payrollInputs[$component->id] = [
                'rate' => $configuration?->rate ?? '',
                'fixed_amount' => $configuration?->fixed_amount ?? '',
            ];
            $this->payrollRowTokens[$component->id] = $configuration?->updated_at?->toISOString();
        }

        $this->bankName = $account?->bank_name ?? '';
        $this->bankAccountNumber = $account?->account_number ?? '';
        $this->bankAccountHolderName = $account?->account_holder_name ?? '';
        $this->bankIsActive = $account?->is_active ?? true;
        $this->bankAccountExists = $account !== null;
        $this->bankRowToken = $account?->updated_at?->toISOString();
    }

    protected function initializePayrollPanelForNewEmployee(): void
    {
        $canManagePayroll = $this->canManagePayroll();

        if (! $canManagePayroll && ! $this->canManageBankAccount()) {
            $this->resetPayrollPanel();

            return;
        }

        $components = $canManagePayroll ? $this->activePayrollComponents() : new Collection;

        $this->payrollEmployeeId = null;
        $this->payrollEmployeeLabel = 'Pegawai Baru';
        $this->isPayrollPanelOpen = true;
        $this->payrollMasterSignature = $this->payrollMasterSignatureFor($components);
        $this->payrollInputs = [];
        $this->payrollRowTokens = [];

        foreach ($components as $component) {
            $this->payrollInputs[$component->id] = [
                'rate' => '',
                'fixed_amount' => '',
            ];
            $this->payrollRowTokens[$component->id] = null;
        }

        $this->bankName = '';
        $this->bankAccountNumber = '';
        $this->bankAccountHolderName = '';
        $this->bankIsActive = true;
        $this->bankAccountExists = false;
        $this->bankRowToken = null;
    }

    protected function resetPayrollPanel(): void
    {
        $this->payrollEmployeeId = null;
        $this->isPayrollPanelOpen = false;
        $this->payrollMasterSignature = '';
        $this->payrollEmployeeLabel = '';
        $this->payrollInputs = [];
        $this->payrollRowTokens = [];
        $this->bankName = '';
        $this->bankAccountNumber = '';
        $this->bankAccountHolderName = '';
        $this->bankIsActive = true;
        $this->bankAccountExists = false;
        $this->bankRowToken = null;
    }

    protected function persistPayrollConfiguration(
        Employee $employee,
        EmployeePayrollConfigurationService $service,
        bool $checkConcurrency,
    ): void {
        DB::transaction(function () use ($employee, $service, $checkConcurrency): void {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $components = PayrollComponent::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($checkConcurrency && $this->payrollMasterSignature !== ''
                && $this->payrollMasterSignatureFor($components) !== $this->payrollMasterSignature) {
                throw ValidationException::withMessages([
                    'payroll' => 'Daftar komponen gaji telah berubah. Muat ulang data sebelum menyimpan.',
                ]);
            }

            $componentIds = $components->pluck('id')->all();
            $configurations = EmployeePayrollComponent::query()
                ->where('employee_id', $employee->id)
                ->whereIn('payroll_component_id', $componentIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('payroll_component_id');
            $componentsToSave = [];
            $componentIdsToRemove = [];

            foreach ($components as $component) {
                if (! array_key_exists($component->id, $this->payrollInputs)) {
                    continue;
                }

                $configuration = $configurations->get($component->id);

                if ($checkConcurrency) {
                    $expectedToken = $this->payrollRowTokens[$component->id] ?? null;

                    if (($configuration?->updated_at?->toISOString()) !== $expectedToken) {
                        throw ValidationException::withMessages([
                            'payroll' => 'Konfigurasi '.$component->name.' telah diperbarui pengguna lain. Muat ulang data sebelum menyimpan.',
                        ]);
                    }
                }

                $input = $this->payrollInputs[$component->id];
                $input = is_array($input) ? $input : [];
                $applicableFields = $this->payrollApplicableFields($component);
                $submittedFields = array_filter(
                    $applicableFields,
                    fn (string $field): bool => array_key_exists($field, $input),
                );

                if ($submittedFields === []) {
                    continue;
                }

                $driverField = match ($component->calculation_method) {
                    PayrollCalculationMethod::FixedMonthly => 'fixed_amount',
                    PayrollCalculationMethod::AttendanceQuantityXRate,
                    PayrollCalculationMethod::ManualQuantityXRate => 'rate',
                    PayrollCalculationMethod::ManualMonthlyAmount => 'fixed_amount',
                };

                if ($driverField !== null
                    && array_key_exists($driverField, $input)
                    && is_string($input[$driverField])
                    && trim($input[$driverField]) === '') {
                    if ($configuration !== null) {
                        $componentIdsToRemove[] = $component->id;
                    }

                    continue;
                }

                $input = array_merge(
                    [
                        'rate' => $configuration?->rate,
                        'fixed_amount' => $configuration?->fixed_amount,
                    ],
                    array_intersect_key($input, array_flip($applicableFields)),
                );

                $values = $this->validatedPayrollValues($component, $input);

                if ($values === null) {
                    if ($configuration !== null) {
                        $componentIdsToRemove[] = $component->id;
                    }

                    continue;
                }

                if ($configuration !== null && $this->payrollValuesAreUnchanged($configuration, $values)) {
                    continue;
                }

                $componentsToSave[] = [
                    'payroll_component_id' => $component->id,
                    ...$values,
                ];
            }

            try {
                if ($componentsToSave !== []) {
                    $service->syncComponents($employee, $componentsToSave, reload: false);
                }

                if ($componentIdsToRemove !== []) {
                    $service->removeComponents($employee, $componentIdsToRemove);
                }
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(
                    $this->mapBatchPayrollValidationErrors($exception->errors(), $componentsToSave),
                );
            }
        }, attempts: 3);
    }

    protected function persistBankAccount(
        Employee $employee,
        EmployeeBankAccountService $service,
        bool $checkConcurrency,
    ): void {
        DB::transaction(function () use ($employee, $service, $checkConcurrency): void {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $account = EmployeeBankAccount::query()
                ->where('employee_id', $employee->id)
                ->lockForUpdate()
                ->first();

            if ($checkConcurrency && ($account?->updated_at?->toISOString()) !== $this->bankRowToken) {
                throw ValidationException::withMessages([
                    'bank' => 'Informasi rekening telah diperbarui pengguna lain. Muat ulang data sebelum menyimpan.',
                ]);
            }

            $values = $this->validatedBankValues();

            if ($values === null) {
                if ($account === null) {
                    return;
                }

                if (! $this->bankIsActive && $account->is_active) {
                    $service->deactivate($employee);

                    return;
                }

                if ($this->bankIsActive && ! $account->is_active) {
                    $this->saveBankValues($service, $employee, [
                        'bank_name' => $account->bank_name,
                        'account_number' => $account->account_number,
                        'account_holder_name' => $account->account_holder_name,
                    ]);
                }

                return;
            }

            if ($account !== null
                && $account->bank_name === $values['bank_name']
                && $account->account_number === $values['account_number']
                && $account->account_holder_name === $values['account_holder_name']
                && $account->is_active === $this->bankIsActive) {
                return;
            }

            $this->saveBankValues($service, $employee, $values);

            if (! $this->bankIsActive) {
                $service->deactivate($employee);
            }
        }, attempts: 3);
    }

    /** @param array{rate: ?string, fixed_amount: ?string} $values */
    private function payrollValuesAreUnchanged(EmployeePayrollComponent $configuration, array $values): bool
    {
        return $this->normalizedPayrollDecimal($configuration->rate) === $this->normalizedPayrollDecimal($values['rate'])
            && $this->normalizedPayrollDecimal($configuration->fixed_amount) === $this->normalizedPayrollDecimal($values['fixed_amount']);
    }

    private function normalizedPayrollDecimal(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        [$integer, $fraction] = array_pad(explode('.', trim($value), 2), 2, '');
        $integer = ltrim($integer, '0');

        return ($integer === '' ? '0' : $integer).'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }

    /** @return Collection<int, PayrollComponent> */
    protected function activePayrollComponents(): Collection
    {
        return PayrollComponent::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, EmployeePayrollComponent> */
    protected function inactivePayrollConfigurations(Employee $employee): Collection
    {
        return EmployeePayrollComponent::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollComponent', fn ($query) => $query->where('is_active', false))
            ->with('payrollComponent')
            ->get()
            ->sortBy(fn (EmployeePayrollComponent $configuration): array => [
                $configuration->payrollComponent->sort_order,
                $configuration->payroll_component_id,
            ])
            ->values();
    }

    protected function canManagePayroll(): bool
    {
        return Gate::allows('manage-payroll');
    }

    protected function canManageBankAccount(): bool
    {
        return Gate::allows('manage-employee-bank-account');
    }

    protected function currentPayrollEmployee(): Employee
    {
        abort_if($this->payrollEmployeeId === null || ! $this->isPayrollPanelOpen, 403);

        return Employee::query()->findOrFail($this->payrollEmployeeId);
    }

    /** @param Collection<int, PayrollComponent> $components */
    private function payrollMasterSignatureFor(Collection $components): string
    {
        return hash('sha256', $components
            ->sortBy('id')
            ->map(
                fn (PayrollComponent $component): string => implode('|', [
                    $component->id,
                    $component->calculation_method->value,
                    $component->is_active ? '1' : '0',
                ]),
            )
            ->implode(';'));
    }

    /** @return list<string> */
    private function payrollApplicableFields(PayrollComponent $component): array
    {
        return match ($component->calculation_method) {
            PayrollCalculationMethod::FixedMonthly => ['fixed_amount'],
            PayrollCalculationMethod::AttendanceQuantityXRate => ['rate'],
            PayrollCalculationMethod::ManualQuantityXRate => ['rate'],
            PayrollCalculationMethod::ManualMonthlyAmount => ['fixed_amount'],
        };
    }

    /** @param array<string, mixed> $input
     * @return array{rate: ?string, fixed_amount: ?string}|null
     */
    private function validatedPayrollValues(PayrollComponent $component, array $input): ?array
    {
        $prefix = 'payrollInputs.'.$component->id.'.';
        $applicable = $this->payrollApplicableFields($component);
        $rate = in_array('rate', $applicable, true)
            ? $this->normalizeMoneyInput($input['rate'] ?? null, $prefix.'rate', 'Tarif', 13)
            : null;
        $fixedAmount = in_array('fixed_amount', $applicable, true)
            ? $this->normalizeMoneyInput($input['fixed_amount'] ?? null, $prefix.'fixed_amount', 'Nominal', 13)
            : null;

        if ($component->calculation_method === PayrollCalculationMethod::ManualMonthlyAmount) {
            return $fixedAmount === null
                ? null
                : ['rate' => null, 'fixed_amount' => $fixedAmount];
        }

        if ($fixedAmount === null && $rate === null) {
            $requiredField = $component->calculation_method === PayrollCalculationMethod::FixedMonthly
                ? 'fixed_amount'
                : 'rate';
            $requiredMessage = $requiredField === 'fixed_amount'
                ? 'Nominal wajib diisi untuk komponen nominal tetap bulanan.'
                : 'Tarif wajib diisi untuk komponen ini.';

            throw ValidationException::withMessages([
                $prefix.$requiredField => $requiredMessage,
            ]);
        }

        return [
            'rate' => $rate,
            'fixed_amount' => $fixedAmount,
        ];
    }

    private function normalizeMoneyInput(mixed $value, string $errorKey, string $label, int $maxDigits): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                $errorKey => $label.' harus dikirim sebagai teks angka.',
            ]);
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $value);

        if (! preg_match('/^\d{1,'.$maxDigits.'}(\.\d{1,2})?$/', $normalized)) {
            throw ValidationException::withMessages([
                $errorKey => $label.' harus berupa angka tanpa pemisah ribuan, maksimal 2 desimal.',
            ]);
        }

        return $normalized;
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @param  list<array{payroll_component_id: int, rate: ?string, fixed_amount: ?string}>  $items
     * @return array<string, array<int, string>>
     */
    private function mapBatchPayrollValidationErrors(array $errors, array $items): array
    {
        $mapped = [];

        foreach ($errors as $field => $messages) {
            if (preg_match('/^items\.(\d+)\.(rate|fixed_amount)$/', $field, $matches) === 1) {
                $componentId = $items[(int) $matches[1]]['payroll_component_id'] ?? null;

                if ($componentId !== null) {
                    $mapped['payrollInputs.'.$componentId.'.'.$matches[2]] = $messages;

                    continue;
                }
            }

            $mapped['payroll'] = [...($mapped['payroll'] ?? []), ...$messages];
        }

        return $mapped;
    }

    /** @return array{bank_name: string, account_number: string, account_holder_name: string}|null */
    private function validatedBankValues(): ?array
    {
        $bankName = is_string($this->bankName) ? trim($this->bankName) : '';
        $accountNumber = is_string($this->bankAccountNumber) ? trim($this->bankAccountNumber) : '';
        $accountHolderName = is_string($this->bankAccountHolderName) ? trim($this->bankAccountHolderName) : '';

        if ($bankName === '' && $accountNumber === '' && $accountHolderName === '') {
            return null;
        }

        $errors = [];

        if ($bankName === '') {
            $errors['bankName'] = 'Nama bank wajib diisi.';
        } elseif (mb_strlen($bankName) > 100) {
            $errors['bankName'] = 'Nama bank maksimal 100 karakter.';
        }

        if ($accountNumber === '') {
            $errors['bankAccountNumber'] = 'Nomor rekening wajib diisi.';
        } elseif (mb_strlen($accountNumber) > 100) {
            $errors['bankAccountNumber'] = 'Nomor rekening maksimal 100 karakter.';
        }

        if ($accountHolderName === '') {
            $errors['bankAccountHolderName'] = 'Nama pemilik rekening wajib diisi.';
        } elseif (mb_strlen($accountHolderName) > 255) {
            $errors['bankAccountHolderName'] = 'Nama pemilik rekening maksimal 255 karakter.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'account_holder_name' => $accountHolderName,
        ];
    }

    /** @param array{bank_name: string, account_number: string, account_holder_name: string} $values */
    private function saveBankValues(EmployeeBankAccountService $service, Employee $employee, array $values): void
    {
        try {
            $service->save($employee, $values);
        } catch (ValidationException $exception) {
            $map = [
                'bank_name' => 'bankName',
                'account_number' => 'bankAccountNumber',
                'account_holder_name' => 'bankAccountHolderName',
            ];
            $mapped = [];

            foreach ($exception->errors() as $field => $messages) {
                $mapped[$map[$field] ?? 'bank'] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }
    }
}
