<?php

namespace App\Livewire;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\User;
use App\Services\PayrollComponentOrderService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PayrollComponentManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public string $typeFilter = '';

    public string $statusFilter = '';

    public bool $isFormOpen = false;

    public bool $isDeleteConfirmationOpen = false;

    #[Locked]
    public ?int $componentId = null;

    #[Locked]
    public string $code = '';

    #[Locked]
    public ?int $deletingComponentId = null;

    #[Locked]
    public string $deletingComponentName = '';

    #[Locked]
    public int $deletingEmployeeConfigurationCount = 0;

    #[Locked]
    public int $deletingPayrollItemCount = 0;

    #[Locked]
    public string $deletingReferenceFingerprint = '';

    public string $name = '';

    public string $type = '';

    public string $calculationMethod = '';

    public bool $tuCanInputQuantity = false;

    public bool $isActive = true;

    #[Locked]
    public bool $isOrderModalOpen = false;

    /** @var list<array{id:int,code:string,name:string,is_active:bool}> */
    #[Locked]
    public array $earningOrderComponents = [];

    /** @var list<array{id:int,code:string,name:string,is_active:bool}> */
    #[Locked]
    public array $deductionOrderComponents = [];

    #[Locked]
    public string $componentOrderVersion = '';

    public function mount(): void
    {
        $this->authorize('manage-payroll');
    }

    public function updatedSearch(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }

    public function updatedCalculationMethod(): void
    {
        $this->authorize('manage-payroll');

        if (! $this->calculationMethodSupportsTuInput()) {
            $this->tuCanInputQuantity = false;
        }
    }

    public function openCreate(): void
    {
        $this->authorize('manage-payroll');
        $this->resetForm();
        $this->type = PayrollComponentType::Earning->value;
        $this->calculationMethod = PayrollCalculationMethod::FixedMonthly->value;
        $this->isActive = true;
        $this->isFormOpen = true;
    }

    public function edit(int $componentId): void
    {
        $component = PayrollComponent::query()->findOrFail($componentId);
        $this->authorize('manage-payroll');

        $this->componentId = $component->id;
        $this->code = $component->code;
        $this->name = $component->name;
        $this->type = $component->type->value;
        $this->calculationMethod = $component->calculation_method->value;
        $this->tuCanInputQuantity = $component->tu_can_input_quantity;
        $this->isActive = $component->is_active;
        $this->isFormOpen = true;
        $this->resetValidation();
    }

    public function closeForm(): void
    {
        $this->isFormOpen = false;
        $this->resetForm();
    }

    public function save(PayrollComponentOrderService $orderService): void
    {
        $this->authorize('manage-payroll');

        $component = $this->componentId === null
            ? null
            : PayrollComponent::query()->findOrFail($this->componentId);

        $this->name = trim($this->name);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(PayrollComponentType::class)],
            'calculationMethod' => ['required', Rule::enum(PayrollCalculationMethod::class)],
            'tuCanInputQuantity' => ['boolean'],
            'isActive' => ['boolean'],
        ], [
            'name.required' => 'Nama komponen wajib diisi.',
            'name.max' => 'Nama komponen maksimal 150 karakter.',
            'type.required' => 'Jenis komponen wajib dipilih.',
            'type.enum' => 'Jenis komponen tidak valid.',
            'calculationMethod.required' => 'Metode perhitungan wajib dipilih.',
            'calculationMethod.enum' => 'Metode perhitungan tidak valid.',
        ]);

        $calculationMethod = PayrollCalculationMethod::from($validated['calculationMethod']);

        if ($component === null) {
            if ((bool) $validated['tuCanInputQuantity'] && ! $calculationMethod->supportsTuInput()) {
                throw ValidationException::withMessages([
                    'tuCanInputQuantity' => 'Izin input TU hanya berlaku untuk metode berbasis quantity atau Nominal Manual.',
                ]);
            }

            $component = $this->createComponent($validated);
            $orderService->moveComponentToEndOfType($this->actor(), $component->id);
            $message = 'Komponen gaji berhasil ditambahkan.';
        } else {
            $typeChanged = $component->type->value !== $validated['type'];
            $this->updateComponent($component, $validated, $typeChanged);

            if ($typeChanged) {
                $orderService->moveComponentToEndOfType($this->actor(), $component->id);
            }

            $message = 'Komponen gaji berhasil diperbarui.';
        }

        $this->dispatch('annur-toast', message: $message, type: 'success');
        $this->closeForm();
    }

    public function openDeleteConfirmation(int $componentId): void
    {
        $this->closeDeleteConfirmation();

        $component = PayrollComponent::query()->findOrFail($componentId);
        $this->authorize('manage-payroll');

        $this->deletingComponentId = $component->id;
        $this->deletingComponentName = $component->name;
        $this->refreshDeletionReferences($component->id);
        $this->isDeleteConfirmationOpen = true;
        $this->resetValidation(['deletion']);
    }

    public function closeDeleteConfirmation(): void
    {
        $this->isDeleteConfirmationOpen = false;
        $this->deletingComponentId = null;
        $this->deletingComponentName = '';
        $this->deletingEmployeeConfigurationCount = 0;
        $this->deletingPayrollItemCount = 0;
        $this->deletingReferenceFingerprint = '';
        $this->resetValidation(['deletion']);
    }

    public function deleteComponent(PayrollComponentOrderService $orderService): void
    {
        $this->authorize('manage-payroll');

        if ($this->deletingComponentId === null) {
            return;
        }

        $componentId = $this->deletingComponentId;

        try {
            $result = DB::transaction(function () use ($componentId): string {
                $component = PayrollComponent::query()->lockForUpdate()->find($componentId);

                if ($component === null) {
                    return 'missing';
                }

                $payrollItemIds = $component->payrollItems()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');
                $employeeConfigurationIds = $component->employeeConfigurations()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');

                if (! $this->deletionReferencesMatchSnapshot($employeeConfigurationIds->all(), $payrollItemIds->all())) {
                    return 'stale';
                }

                if ($payrollItemIds->isNotEmpty()) {
                    return 'payroll_referenced';
                }

                $component->employeeConfigurations()->delete();
                $component->delete();

                return 'deleted';
            }, attempts: 3);
        } catch (QueryException $exception) {
            if (! $this->isForeignKeyConstraintViolation($exception)) {
                throw $exception;
            }

            $result = 'payroll_referenced';
        }

        if ($result === 'missing') {
            $this->closeDeleteConfirmation();
            $this->resetPage();
            $this->dispatch('annur-toast', message: 'Komponen sudah tidak tersedia. Daftar telah diperbarui.', type: 'info');

            return;
        }

        if ($result === 'stale') {
            $this->refreshDeletionReferences($componentId);
            $this->addError('deletion', 'Referensi komponen telah berubah. Informasi terbaru sudah dimuat. Silakan periksa dan konfirmasi kembali.');

            return;
        }

        if ($result === 'payroll_referenced') {
            $this->refreshDeletionReferences($componentId);
            $this->addError('deletion', 'Komponen ini masih digunakan dalam transaksi payroll dan tidak dapat dihapus. Silakan nonaktifkan melalui menu Edit.');

            return;
        }

        $this->closeDeleteConfirmation();
        $orderService->normalize($this->actor());
        $this->adjustPageAfterDeletion();
        $this->dispatch('annur-toast', message: 'Komponen gaji berhasil dihapus.', type: 'success');
    }

    public function openOrderModal(PayrollComponentOrderService $service): void
    {
        $state = $service->modalState($this->actor());
        $this->earningOrderComponents = $state['earnings'];
        $this->deductionOrderComponents = $state['deductions'];
        $this->componentOrderVersion = $state['version'];
        $this->isOrderModalOpen = true;
        $this->resetErrorBag('component_order');
    }

    public function closeOrderModal(): void
    {
        $this->authorize('manage-payroll');
        $this->resetOrderModal();
    }

    /**
     * @param  list<int|string>  $earningIds
     * @param  list<int|string>  $deductionIds
     */
    public function saveOrder(
        array $earningIds,
        array $deductionIds,
        PayrollComponentOrderService $service,
    ): void {
        $this->authorize('manage-payroll');

        if (! $this->isOrderModalOpen || $this->componentOrderVersion === '') {
            throw ValidationException::withMessages([
                'component_order' => 'Modal urutan tidak tersedia. Buka ulang modal lalu coba lagi.',
            ]);
        }

        $service->reorder(
            $this->actor(),
            $earningIds,
            $deductionIds,
            $this->componentOrderVersion,
        );
        $this->resetOrderModal();
        $this->dispatch('annur-toast', message: 'Urutan komponen gaji berhasil disimpan.', type: 'success');
    }

    public function calculationMethodSupportsTuInput(): bool
    {
        return PayrollCalculationMethod::tryFrom($this->calculationMethod)?->supportsTuInput() ?? false;
    }

    public function render(): View
    {
        $this->authorize('manage-payroll');

        $components = PayrollComponent::query()
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('code', 'like', '%'.$this->search.'%');
                });
            })
            ->when(
                $this->typeFilter !== '' && PayrollComponentType::tryFrom($this->typeFilter) !== null,
                fn (Builder $query): Builder => $query->where('type', $this->typeFilter),
            )
            ->when($this->statusFilter === 'active', fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($this->statusFilter === 'inactive', fn (Builder $query): Builder => $query->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(10);

        return view('livewire.payroll-component-management', [
            'components' => $components,
            'types' => PayrollComponentType::options(),
            'calculationMethods' => PayrollCalculationMethod::options(),
        ]);
    }

    /**
     * @param  array{name:string,type:string,calculationMethod:string,tuCanInputQuantity:mixed,isActive:mixed}  $validated
     */
    private function createComponent(array $validated): PayrollComponent
    {
        $attempts = 5;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return DB::transaction(function () use ($validated): PayrollComponent {
                    return PayrollComponent::query()->create([
                        'code' => $this->generateCode($validated['name']),
                        'name' => $validated['name'],
                        'type' => $validated['type'],
                        'calculation_method' => $validated['calculationMethod'],
                        'tu_can_input_quantity' => (bool) $validated['tuCanInputQuantity'],
                        'sort_order' => 65535,
                        'is_active' => (bool) $validated['isActive'],
                    ]);
                }, attempts: 3);

            } catch (QueryException $exception) {
                if (! $this->isUniqueCodeCollision($exception) || $attempt === $attempts) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array{name:string,type:string,calculationMethod:string,tuCanInputQuantity:mixed,isActive:mixed}  $validated
     */
    private function updateComponent(PayrollComponent $component, array $validated, bool $typeChanged): void
    {
        DB::transaction(function () use ($component, $validated, $typeChanged): void {
            $lockedComponent = PayrollComponent::query()->lockForUpdate()->findOrFail($component->id);
            $calculationMethod = PayrollCalculationMethod::from($validated['calculationMethod']);
            $tuCanInputQuantity = (bool) $validated['tuCanInputQuantity'];

            if ($tuCanInputQuantity && ! $calculationMethod->supportsTuInput()) {
                throw ValidationException::withMessages([
                    'tuCanInputQuantity' => 'Izin input TU hanya berlaku untuk metode berbasis quantity atau Nominal Manual.',
                ]);
            }

            if ($lockedComponent->calculation_method !== $calculationMethod) {
                $configurations = EmployeePayrollComponent::query()
                    ->where('payroll_component_id', $lockedComponent->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($configurations as $configuration) {
                    if ($calculationMethod->usesQuantity() && $configuration->fixed_amount !== null) {
                        $configuration->update(['fixed_amount' => null]);
                    } elseif (! $calculationMethod->usesQuantity() && $configuration->rate !== null) {
                        $configuration->update(['rate' => null]);
                    }
                }
            }

            $lockedComponent->update([
                'name' => $validated['name'],
                'type' => $validated['type'],
                'calculation_method' => $calculationMethod->value,
                'tu_can_input_quantity' => $tuCanInputQuantity,
                'sort_order' => $typeChanged ? 65535 : $lockedComponent->sort_order,
                'is_active' => (bool) $validated['isActive'],
            ]);
        }, attempts: 3);
    }

    private function generateCode(string $name): string
    {
        $base = Str::upper(Str::slug($name, '_'));
        $base = $base === '' ? 'KOMPONEN' : Str::substr($base, 0, 50);
        $code = $base;
        $suffix = 2;

        while (PayrollComponent::query()->where('code', $code)->exists()) {
            $suffixText = '_'.$suffix;
            $code = Str::substr($base, 0, 50 - strlen($suffixText)).$suffixText;
            $suffix++;
        }

        return $code;
    }

    private function isUniqueCodeCollision(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || Str::contains($exception->getMessage(), ['Duplicate entry', 'UNIQUE constraint failed']);
    }

    private function isForeignKeyConstraintViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return in_array($sqlState, ['23000', '23503'], true)
            && Str::contains($exception->getMessage(), [
                'foreign key constraint fails',
                'FOREIGN KEY constraint failed',
                'foreign key violation',
            ], ignoreCase: true);
    }

    private function refreshDeletionReferences(int $componentId): void
    {
        $employeeConfigurationIds = EmployeePayrollComponent::query()
            ->where('payroll_component_id', $componentId)
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $payrollItemIds = DB::table('payroll_items')
            ->where('payroll_component_id', $componentId)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->deletingEmployeeConfigurationCount = count($employeeConfigurationIds);
        $this->deletingPayrollItemCount = count($payrollItemIds);
        $this->deletingReferenceFingerprint = $this->deletionReferenceFingerprint(
            $employeeConfigurationIds,
            $payrollItemIds,
        );
    }

    /**
     * @param  array<int,int>  $employeeConfigurationIds
     * @param  array<int,int>  $payrollItemIds
     */
    private function deletionReferencesMatchSnapshot(array $employeeConfigurationIds, array $payrollItemIds): bool
    {
        return $this->deletingEmployeeConfigurationCount === count($employeeConfigurationIds)
            && $this->deletingPayrollItemCount === count($payrollItemIds)
            && hash_equals(
                $this->deletingReferenceFingerprint,
                $this->deletionReferenceFingerprint($employeeConfigurationIds, $payrollItemIds),
            );
    }

    /**
     * @param  array<int,int>  $employeeConfigurationIds
     * @param  array<int,int>  $payrollItemIds
     */
    private function deletionReferenceFingerprint(array $employeeConfigurationIds, array $payrollItemIds): string
    {
        return hash('sha256', json_encode([
            'employee_configuration_ids' => $employeeConfigurationIds,
            'payroll_item_ids' => $payrollItemIds,
        ], JSON_THROW_ON_ERROR));
    }

    private function adjustPageAfterDeletion(): void
    {
        $remainingComponents = PayrollComponent::query()
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('code', 'like', '%'.$this->search.'%');
                });
            })
            ->when(
                $this->typeFilter !== '' && PayrollComponentType::tryFrom($this->typeFilter) !== null,
                fn (Builder $query): Builder => $query->where('type', $this->typeFilter),
            )
            ->when($this->statusFilter === 'active', fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($this->statusFilter === 'inactive', fn (Builder $query): Builder => $query->where('is_active', false))
            ->count();
        $lastPage = max(1, (int) ceil($remainingComponents / 10));

        if ($this->getPage() > $lastPage) {
            $this->setPage($lastPage);
        }
    }

    private function resetForm(): void
    {
        $this->reset([
            'componentId',
            'code',
            'name',
            'type',
            'calculationMethod',
            'tuCanInputQuantity',
            'isActive',
        ]);
        $this->resetValidation();
    }

    private function resetOrderModal(): void
    {
        $this->isOrderModalOpen = false;
        $this->earningOrderComponents = [];
        $this->deductionOrderComponents = [];
        $this->componentOrderVersion = '';
        $this->resetErrorBag('component_order');
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
