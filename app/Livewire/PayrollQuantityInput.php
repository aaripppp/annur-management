<?php

namespace App\Livewire;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollQuantityInputService;
use App\Services\PayrollSynchronizationService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PayrollQuantityInput extends Component
{
    use WithPagination;

    public int $month;

    public int $year;

    public string $search = '';

    public string $unitFilter = '';

    /** @var array<int,string> */
    public array $quantityInputs = [];

    /** @var array<int,string> */
    public array $amountInputs = [];

    /** @var array<int,string> */
    #[Locked]
    public array $quantityVersions = [];

    /** @var array<int,string> */
    #[Locked]
    public array $originalQuantityInputs = [];

    /** @var array<int,string> */
    #[Locked]
    public array $originalAmountInputs = [];

    #[Locked]
    public bool $hasUnsavedQuantityChanges = false;

    #[Locked]
    public string $bulkSyncConfirmation = '';

    #[Locked]
    public int $bulkSyncMonth = 0;

    #[Locked]
    public int $bulkSyncYear = 0;

    #[Locked]
    public ?int $bulkSyncUnitId = null;

    #[Locked]
    public string $bulkSyncUnitLabel = '';

    #[Locked]
    public string $bulkSyncPeriodLabel = '';

    public function mount(PayrollQuantityInputService $service): void
    {
        $service->accessibleUnitId($this->actor());
        $today = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE);
        $this->month = $today->month;
        $this->year = $today->year;
    }

    public function updatedMonth(): void
    {
        $this->filtersUpdated();
    }

    public function updatedYear(): void
    {
        $this->filtersUpdated();
    }

    public function updatedSearch(): void
    {
        $this->filtersUpdated();
    }

    public function updatedUnitFilter(): void
    {
        $this->filtersUpdated();
    }

    public function updatedQuantityInputs(mixed $value, int|string $key): void
    {
        $this->refreshUnsavedChangesState();
    }

    public function updatedAmountInputs(mixed $value, int|string $key): void
    {
        $this->refreshUnsavedChangesState();
    }

    public function updatedPaginators(): void
    {
        $this->resetQuantityState();
    }

    public function save(PayrollQuantityInputService $service): void
    {
        $actor = $this->actor();
        $service->accessibleUnitId($actor);
        $quantityChanges = collect($this->quantityInputs)
            ->map(fn (mixed $quantity, int|string $itemId): array => [
                'item_id' => (int) $itemId,
                'quantity' => $quantity,
                'version' => $this->quantityVersions[(int) $itemId] ?? '',
            ])
            ->values()
            ->all();
        $amountChanges = collect($this->amountInputs)
            ->map(fn (mixed $amount, int|string $itemId): array => [
                'item_id' => (int) $itemId,
                'amount' => $amount,
                'version' => $this->quantityVersions[(int) $itemId] ?? '',
            ])
            ->values()
            ->all();
        $changes = array_merge($quantityChanges, $amountChanges);
        $result = $service->save($actor, $changes);

        $this->resetQuantityState();
        $this->resetValidation();
        $message = $result['changed_count'] > 0
            ? $result['changed_count'].' input payroll berhasil disimpan.'
            : 'Tidak ada perubahan input payroll.';
        $this->dispatch('annur-toast', message: $message, type: 'success');
    }

    public function openAttendanceSyncConfirmation(PayrollQuantityInputService $service): void
    {
        $actor = $this->actor();
        $accessibleUnitId = $service->accessibleUnitId($actor);

        if ($this->hasUnsavedQuantityChanges) {
            $this->dispatch(
                'annur-toast',
                message: 'Simpan atau batalkan perubahan quantity terlebih dahulu sebelum sinkronisasi.',
                type: 'error',
            );

            return;
        }

        $this->openBulkSyncConfirmation('attendance', $accessibleUnitId);
    }

    public function openPayrollSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');

        if ($this->hasUnsavedQuantityChanges) {
            $this->dispatch(
                'annur-toast',
                message: 'Simpan atau batalkan perubahan quantity terlebih dahulu sebelum sinkronisasi.',
                type: 'error',
            );

            return;
        }

        $this->openBulkSyncConfirmation('payroll', null);
    }

    public function openUnitSyncConfirmation(): void
    {
        $this->authorize('manage-payroll');

        if ($this->hasUnsavedQuantityChanges) {
            $this->dispatch(
                'annur-toast',
                message: 'Simpan atau batalkan perubahan quantity terlebih dahulu sebelum sinkronisasi.',
                type: 'error',
            );

            return;
        }

        $this->openBulkSyncConfirmation('unit', null);
    }

    public function cancelBulkSynchronization(): void
    {
        $this->resetBulkSyncScope();
        $this->resetValidation();
    }

    public function synchronizeAttendance(PayrollSynchronizationService $service): void
    {
        $this->ensureBulkSyncConfirmation('attendance');

        $result = $service->synchronizeAttendance(
            $this->actor(),
            $this->bulkSyncYear,
            $this->bulkSyncMonth,
            $this->bulkSyncUnitId,
        );

        $this->completeBulkSynchronization($result, 'Absensi');
    }

    public function synchronizePayrollConfiguration(PayrollSynchronizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->ensureBulkSyncConfirmation('payroll');
        $result = $service->synchronizePayrollConfiguration(
            $this->actor(),
            $this->bulkSyncYear,
            $this->bulkSyncMonth,
            $this->bulkSyncUnitId,
        );

        $this->completeBulkSynchronization($result, 'Payroll');
    }

    public function synchronizeUnits(PayrollSynchronizationService $service): void
    {
        $this->authorize('manage-payroll');
        $this->ensureBulkSyncConfirmation('unit');
        $result = $service->synchronizeUnits(
            $this->actor(),
            $this->bulkSyncYear,
            $this->bulkSyncMonth,
            $this->bulkSyncUnitId,
        );
        $this->resetBulkSyncScope();
        $this->resetQuantityState();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: "Sinkronisasi Unit selesai: {$result['updated_count']} unit diperbarui, {$result['unchanged_count']} sudah sesuai, {$result['skipped_count']} dilewati.",
            type: 'success',
        );
    }

    /** @param array{updated_count:int,unchanged_count:int,skipped_count:int} $result */
    private function completeBulkSynchronization(array $result, string $type): void
    {
        $this->resetBulkSyncScope();
        $this->resetQuantityState();
        $this->resetValidation();
        $this->dispatch(
            'annur-toast',
            message: "Sinkronisasi {$type} selesai: {$result['updated_count']} diperbarui, {$result['unchanged_count']} tidak berubah, {$result['skipped_count']} dilewati.",
            type: 'success',
        );
    }

    public function render(PayrollQuantityInputService $service): View
    {
        $actor = $this->actor();
        $accessibleUnitId = $service->accessibleUnitId($actor);
        $period = $this->period();
        $baseQuery = $this->payrollQuery($actor, $accessibleUnitId, $period);
        $syncScopeQuery = $this->periodPayrollQuery($accessibleUnitId, $period)
            ->when(! $actor->isTuUnit() && $this->unitFilter !== '' && ctype_digit($this->unitFilter), fn (Builder $builder): Builder => $builder->where('primary_unit_id', (int) $this->unitFilter));
        $hasSynchronizablePayrolls = (clone $syncScopeQuery)
            ->where('status', PayrollStatus::Draft)
            ->where('payment_status', PayrollPaymentStatus::Unpaid)
            ->exists();
        $payrolls = (clone $baseQuery)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10, [
                'id',
                'employee_name',
                'employee_number',
                'primary_unit_id',
                'primary_unit_name',
                'status',
                'payment_status',
                'created_at',
            ]);
        $columns = $this->componentColumns($baseQuery);
        $itemsByPayroll = $this->itemsForPage($payrolls, $service);
        $hasPayrollForPeriod = $this->periodPayrollQuery($accessibleUnitId, $period)->exists();
        $currentYear = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->year;

        return view('livewire.payroll-quantity-input', [
            'payrolls' => $payrolls,
            'columns' => $columns,
            'itemsByPayroll' => $itemsByPayroll,
            'hasPayrollForPeriod' => $hasPayrollForPeriod,
            'canSynchronizeAttendance' => $hasSynchronizablePayrolls,
            'canSynchronizePayroll' => Gate::forUser($actor)->allows('manage-payroll'),
            'months' => $this->months(),
            'years' => range($currentYear + 1, $currentYear - 5),
            'schoolUnits' => $actor->isTuUnit()
                ? collect()
                : SchoolUnit::query()->orderByDesc('is_active')->ordered()->get(['id', 'code', 'name', 'is_active']),
            'isTuUnit' => $actor->isTuUnit(),
            'periodLabel' => $period->startDate->locale('id')->translatedFormat('d F Y')
                .' - '.$period->endDate->locale('id')->translatedFormat('d F Y'),
            'monthLabel' => CarbonImmutable::create($period->year, $period->month, 1, timezone: AttendanceRecapPeriod::TIMEZONE)
                ->locale('id')
                ->translatedFormat('F Y'),
        ]);
    }

    private function filtersUpdated(): void
    {
        $this->resetPage();
        $this->resetBulkSyncScope();
        $this->resetQuantityState();
    }

    private function resetQuantityState(): void
    {
        $this->quantityInputs = [];
        $this->amountInputs = [];
        $this->quantityVersions = [];
        $this->originalQuantityInputs = [];
        $this->originalAmountInputs = [];
        $this->hasUnsavedQuantityChanges = false;
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function period(): AttendanceRecapPeriod
    {
        $month = $this->month >= 1 && $this->month <= 12 ? $this->month : 1;
        $year = $this->year >= 1 && $this->year <= 9999 ? $this->year : 1;

        return AttendanceRecapPeriod::forMonth($year, $month);
    }

    private function payrollQuery(User $actor, ?int $accessibleUnitId, AttendanceRecapPeriod $period): Builder
    {
        $query = $this->periodPayrollQuery($accessibleUnitId, $period);
        $search = trim($this->search);

        return $query
            ->when(! $actor->isTuUnit() && $this->unitFilter !== '' && ctype_digit($this->unitFilter), fn (Builder $builder): Builder => $builder->where('primary_unit_id', (int) $this->unitFilter))
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $builder->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery
                        ->where('employee_name', 'like', '%'.$search.'%')
                        ->orWhere('employee_number', 'like', '%'.$search.'%');
                });
            });
    }

    private function periodPayrollQuery(?int $accessibleUnitId, AttendanceRecapPeriod $period): Builder
    {
        return Payroll::query()
            ->where('period_year', $period->year)
            ->where('period_month', $period->month)
            ->when($accessibleUnitId !== null, fn (Builder $query): Builder => $query->where('primary_unit_id', $accessibleUnitId));
    }

    /** @return Collection<int,object{payroll_component_id:int,component_name:string,calculation_method:PayrollCalculationMethod,sort_order:int}> */
    private function componentColumns(Builder $payrollQuery): Collection
    {
        return PayrollItem::query()
            ->where('tu_can_input_quantity', true)
            ->whereIn('payroll_id', (clone $payrollQuery)->reorder()->select('id'))
            ->select('payroll_component_id')
            ->selectRaw('MAX(component_name) AS component_name')
            ->selectRaw('MAX(calculation_method) AS calculation_method')
            ->selectRaw('MIN(sort_order) AS sort_order')
            ->groupBy('payroll_component_id')
            ->orderBy('sort_order')
            ->orderBy('payroll_component_id')
            ->get();
    }

    /**
     * @param  LengthAwarePaginator<int,Payroll>  $payrolls
     * @return Collection<int,Collection<int,PayrollItem>>
     */
    private function itemsForPage(LengthAwarePaginator $payrolls, PayrollQuantityInputService $service): Collection
    {
        $items = PayrollItem::query()
            ->whereIn('payroll_id', $payrolls->getCollection()->modelKeys())
            ->where('tu_can_input_quantity', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'payroll_id',
                'payroll_component_id',
                'component_code',
                'component_name',
                'component_type',
                'calculation_method',
                'sort_order',
                'tu_can_input_quantity',
                'quantity',
                'rate',
                'amount',
                'updated_at',
            ]);
        $editablePayrolls = $payrolls->getCollection()
            ->filter(fn (Payroll $payroll): bool => $payroll->status === PayrollStatus::Draft
                && $payroll->payment_status === PayrollPaymentStatus::Unpaid)
            ->keyBy('id');

        foreach ($items as $item) {
            if (! $editablePayrolls->has($item->payroll_id)) {
                continue;
            }

            if ($item->calculation_method === PayrollCalculationMethod::ManualMonthlyAmount) {
                $this->amountInputs[$item->id] ??= $this->displayAmount($item->amount);
                $this->originalAmountInputs[$item->id] ??= $this->displayAmount($item->amount);
            } else {
                $this->quantityInputs[$item->id] ??= $this->displayQuantity($item->quantity);
                $this->originalQuantityInputs[$item->id] ??= $this->displayQuantity($item->quantity);
            }

            $this->quantityVersions[$item->id] ??= $service->versionToken($item);
        }

        return $items
            ->groupBy('payroll_id')
            ->map(fn (Collection $payrollItems): Collection => $payrollItems->keyBy('payroll_component_id'));
    }

    /** @return array<int,string> */
    private function months(): array
    {
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = CarbonImmutable::create(2000, $month, 1, timezone: AttendanceRecapPeriod::TIMEZONE)
                ->locale('id')
                ->translatedFormat('F');
        }

        return $months;
    }

    private function displayQuantity(mixed $quantity): string
    {
        $value = (string) ($quantity ?? '0');

        return str_contains($value, '.')
            ? rtrim(rtrim($value, '0'), '.')
            : $value;
    }

    private function displayAmount(mixed $amount): string
    {
        return bcadd((string) ($amount ?? '0'), '0', 2);
    }

    private function refreshUnsavedChangesState(): void
    {
        $quantityChanged = collect($this->quantityInputs)->contains(
            fn (mixed $quantity, int|string $id): bool => (string) $quantity !== ($this->originalQuantityInputs[(int) $id] ?? null),
        );
        $amountChanged = collect($this->amountInputs)->contains(
            fn (mixed $amount, int|string $id): bool => (string) $amount !== ($this->originalAmountInputs[(int) $id] ?? null),
        );

        $this->hasUnsavedQuantityChanges = $quantityChanged || $amountChanged;
    }

    private function openBulkSyncConfirmation(string $type, ?int $accessibleUnitId): void
    {
        $period = $this->period();
        $selectedUnitId = $accessibleUnitId ?? ($this->unitFilter !== '' && ctype_digit($this->unitFilter)
            ? (int) $this->unitFilter
            : null);
        $unit = $selectedUnitId === null ? null : SchoolUnit::query()->findOrFail($selectedUnitId);

        $this->bulkSyncConfirmation = $type;
        $this->bulkSyncMonth = $period->month;
        $this->bulkSyncYear = $period->year;
        $this->bulkSyncUnitId = $selectedUnitId;
        $this->bulkSyncUnitLabel = $unit?->displayLabel() ?? 'Semua Unit';
        $this->bulkSyncPeriodLabel = $period->startDate->locale('id')->translatedFormat('d F Y')
            .' - '.$period->endDate->locale('id')->translatedFormat('d F Y');
        $this->resetValidation();
    }

    private function ensureBulkSyncConfirmation(string $type): void
    {
        if ($this->hasUnsavedQuantityChanges) {
            throw ValidationException::withMessages([
                'quantities' => 'Simpan atau batalkan perubahan quantity terlebih dahulu sebelum sinkronisasi.',
            ]);
        }

        if ($this->bulkSyncConfirmation !== $type || $this->bulkSyncYear < 1 || $this->bulkSyncMonth < 1) {
            throw ValidationException::withMessages([
                'payroll' => 'Konfirmasi sinkronisasi tidak valid. Buka kembali dialog sinkronisasi.',
            ]);
        }
    }

    private function resetBulkSyncScope(): void
    {
        $this->bulkSyncConfirmation = '';
        $this->bulkSyncMonth = 0;
        $this->bulkSyncYear = 0;
        $this->bulkSyncUnitId = null;
        $this->bulkSyncUnitLabel = '';
        $this->bulkSyncPeriodLabel = '';
    }
}
