<?php

namespace App\Livewire;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollQuantityInputService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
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
    #[Locked]
    public array $quantityVersions = [];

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

    public function updatedPaginators(): void
    {
        $this->resetQuantityState();
    }

    public function save(PayrollQuantityInputService $service): void
    {
        $actor = $this->actor();
        $service->accessibleUnitId($actor);
        $changes = collect($this->quantityInputs)
            ->map(fn (mixed $quantity, int|string $itemId): array => [
                'item_id' => (int) $itemId,
                'quantity' => $quantity,
                'version' => $this->quantityVersions[(int) $itemId] ?? '',
            ])
            ->values()
            ->all();
        $result = $service->save($actor, $changes);

        $this->resetQuantityState();
        $this->resetValidation();
        $message = $result['changed_count'] > 0
            ? $result['changed_count'].' quantity payroll berhasil disimpan.'
            : 'Tidak ada perubahan quantity.';
        $this->dispatch('annur-toast', message: $message, type: 'success');
    }

    public function render(PayrollQuantityInputService $service): View
    {
        $actor = $this->actor();
        $accessibleUnitId = $service->accessibleUnitId($actor);
        $period = $this->period();
        $baseQuery = $this->payrollQuery($actor, $accessibleUnitId, $period);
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
            'months' => $this->months(),
            'years' => range($currentYear + 1, $currentYear - 5),
            'schoolUnits' => $actor->isTuUnit()
                ? collect()
                : SchoolUnit::query()->orderByDesc('is_active')->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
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
        $this->resetQuantityState();
    }

    private function resetQuantityState(): void
    {
        $this->quantityInputs = [];
        $this->quantityVersions = [];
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

    /** @return Collection<int,object{payroll_component_id:int,component_name:string,sort_order:int}> */
    private function componentColumns(Builder $payrollQuery): Collection
    {
        return PayrollItem::query()
            ->where('tu_can_input_quantity', true)
            ->whereIn('payroll_id', (clone $payrollQuery)->reorder()->select('id'))
            ->select('payroll_component_id')
            ->selectRaw('MAX(component_name) AS component_name')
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

            $this->quantityInputs[$item->id] ??= $this->displayQuantity($item->quantity);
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
}
