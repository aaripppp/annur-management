<?php

namespace App\Services;

use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollComponentOrderService
{
    private const CHUNK_SIZE = 500;

    /**
     * @return array{
     *     earnings:list<array{id:int,code:string,name:string,is_active:bool}>,
     *     deductions:list<array{id:int,code:string,name:string,is_active:bool}>,
     *     version:string
     * }
     */
    public function modalState(User $actor): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $components = $this->orderedComponents();

        return [
            'earnings' => $this->componentRows($components, PayrollComponentType::Earning),
            'deductions' => $this->componentRows($components, PayrollComponentType::Deduction),
            'version' => $this->stateVersionFor($components),
        ];
    }

    /**
     * @param  list<int|string>  $earningIds
     * @param  list<int|string>  $deductionIds
     */
    public function reorder(User $actor, array $earningIds, array $deductionIds, string $expectedVersion): void
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $normalizedEarningIds = $this->normalizeSubmittedIds($earningIds, 'Pendapatan');
        $normalizedDeductionIds = $this->normalizeSubmittedIds($deductionIds, 'Potongan');

        if (array_intersect($normalizedEarningIds, $normalizedDeductionIds) !== []) {
            throw ValidationException::withMessages([
                'component_order' => 'Komponen tidak boleh berada pada dua kelompok urutan.',
            ]);
        }

        DB::transaction(function () use ($normalizedEarningIds, $normalizedDeductionIds, $expectedVersion): void {
            $this->lockEditablePayrolls();
            $this->lockEditablePayrollItems();
            $components = PayrollComponent::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (! hash_equals($this->stateVersionFor($components), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'component_order' => 'Urutan komponen telah berubah. Buka ulang modal lalu coba lagi.',
                ]);
            }

            $this->validateCompleteGroups($components, $normalizedEarningIds, $normalizedDeductionIds);
            $orders = $this->globalOrders($normalizedEarningIds, $normalizedDeductionIds);
            $changedMasterOrders = $components
                ->filter(fn (PayrollComponent $component): bool => $component->sort_order !== $orders[$component->id])
                ->mapWithKeys(fn (PayrollComponent $component): array => [$component->id => $orders[$component->id]])
                ->all();

            $this->batchUpdateOrders('payroll_components', $changedMasterOrders);
            $this->synchronizeEditablePayrollItems($orders);
        }, attempts: 3);
    }

    public function moveComponentToEndOfType(User $actor, int $componentId): void
    {
        $state = $this->modalState($actor);
        $earningIds = collect($state['earnings'])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $deductionIds = collect($state['deductions'])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $component = PayrollComponent::query()->findOrFail($componentId);
        $earningIds = array_values(array_diff($earningIds, [$componentId]));
        $deductionIds = array_values(array_diff($deductionIds, [$componentId]));

        if ($component->type === PayrollComponentType::Earning) {
            $earningIds[] = $componentId;
        } else {
            $deductionIds[] = $componentId;
        }

        $this->reorder($actor, $earningIds, $deductionIds, $state['version']);
    }

    public function normalize(User $actor): void
    {
        $state = $this->modalState($actor);
        $this->reorder(
            $actor,
            collect($state['earnings'])->pluck('id')->all(),
            collect($state['deductions'])->pluck('id')->all(),
            $state['version'],
        );
    }

    /** @param list<int> $payrollIds */
    public function synchronizeReopenedPayrolls(array $payrollIds): void
    {
        if ($payrollIds === []) {
            return;
        }

        $items = PayrollItem::query()
            ->whereIn('payroll_id', $payrollIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'payroll_component_id', 'sort_order']);
        $componentIds = $items
            ->pluck('payroll_component_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $orders = PayrollComponent::query()
            ->whereKey($componentIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('sort_order', 'id')
            ->mapWithKeys(fn (mixed $order, mixed $id): array => [(int) $id => (int) $order]);
        $changedItemOrders = [];

        foreach ($items as $item) {
            $masterOrder = $orders->get($item->payroll_component_id);

            if ($masterOrder !== null && $item->sort_order !== $masterOrder) {
                $changedItemOrders[$item->id] = $masterOrder;
            }
        }

        $this->batchUpdateOrders('payroll_items', $changedItemOrders);
    }

    /** @return Collection<int,PayrollComponent> */
    private function orderedComponents(): Collection
    {
        return PayrollComponent::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int,PayrollComponent>  $components
     * @return list<array{id:int,code:string,name:string,is_active:bool}>
     */
    private function componentRows(Collection $components, PayrollComponentType $type): array
    {
        return $components
            ->filter(fn (PayrollComponent $component): bool => $component->type === $type)
            ->map(fn (PayrollComponent $component): array => [
                'id' => $component->id,
                'code' => $component->code,
                'name' => $component->name,
                'is_active' => $component->is_active,
            ])
            ->values()
            ->all();
    }

    /** @param Collection<int,PayrollComponent> $components */
    private function stateVersionFor(Collection $components): string
    {
        return hash('sha256', $components
            ->sortBy('id')
            ->map(fn (PayrollComponent $component): string => implode(':', [
                $component->id,
                $component->code,
                $component->name,
                $component->type->value,
                $component->sort_order,
                $component->is_active ? '1' : '0',
                $component->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            ]))
            ->implode('|'));
    }

    /** @param list<int|string> $ids
     * @return list<int>
     */
    private function normalizeSubmittedIds(array $ids, string $group): array
    {
        $normalized = collect($ids)
            ->map(fn (mixed $id): int => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0)
            ->all();

        if (in_array(0, $normalized, true) || count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages([
                'component_order' => "Urutan {$group} memuat ID tidak valid atau duplikat.",
            ]);
        }

        return array_values($normalized);
    }

    /**
     * @param  Collection<int,PayrollComponent>  $components
     * @param  list<int>  $earningIds
     * @param  list<int>  $deductionIds
     */
    private function validateCompleteGroups(Collection $components, array $earningIds, array $deductionIds): void
    {
        $expectedEarningIds = $components
            ->where('type', PayrollComponentType::Earning)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $expectedDeductionIds = $components
            ->where('type', PayrollComponentType::Deduction)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $submittedEarningIds = collect($earningIds)->sort()->values()->all();
        $submittedDeductionIds = collect($deductionIds)->sort()->values()->all();

        if ($submittedEarningIds !== $expectedEarningIds || $submittedDeductionIds !== $expectedDeductionIds) {
            throw ValidationException::withMessages([
                'component_order' => 'Daftar urutan harus memuat seluruh komponen pada kelompok yang benar.',
            ]);
        }
    }

    /**
     * @param  list<int>  $earningIds
     * @param  list<int>  $deductionIds
     * @return array<int,int>
     */
    private function globalOrders(array $earningIds, array $deductionIds): array
    {
        $orders = [];

        foreach ([...$earningIds, ...$deductionIds] as $index => $componentId) {
            $orders[$componentId] = $index + 1;
        }

        return $orders;
    }

    private function lockEditablePayrolls(): void
    {
        Payroll::query()
            ->where('status', PayrollStatus::Draft)
            ->where('payment_status', PayrollPaymentStatus::Unpaid)
            ->orderBy('id')
            ->lockForUpdate()
            ->select('id')
            ->chunkById(self::CHUNK_SIZE, static fn (): bool => true);
    }

    private function lockEditablePayrollItems(): void
    {
        PayrollItem::query()
            ->whereHas('payroll', fn (Builder $query): Builder => $query
                ->where('status', PayrollStatus::Draft)
                ->where('payment_status', PayrollPaymentStatus::Unpaid))
            ->orderBy('id')
            ->lockForUpdate()
            ->select('id')
            ->chunkById(self::CHUNK_SIZE, static fn (): bool => true);
    }

    /** @param array<int,int> $orders */
    private function synchronizeEditablePayrollItems(array $orders): void
    {
        if ($orders === []) {
            return;
        }

        PayrollItem::query()
            ->whereIn('payroll_component_id', array_keys($orders))
            ->whereHas('payroll', fn (Builder $query): Builder => $query
                ->where('status', PayrollStatus::Draft)
                ->where('payment_status', PayrollPaymentStatus::Unpaid))
            ->orderBy('id')
            ->select(['id', 'payroll_component_id', 'sort_order'])
            ->chunkById(self::CHUNK_SIZE, function (Collection $items) use ($orders): void {
                $changedItemOrders = [];

                foreach ($items as $item) {
                    $masterOrder = $orders[$item->payroll_component_id];

                    if ($item->sort_order !== $masterOrder) {
                        $changedItemOrders[$item->id] = $masterOrder;
                    }
                }

                $this->batchUpdateOrders('payroll_items', $changedItemOrders);
            });
    }

    /** @param array<int,int> $orders */
    private function batchUpdateOrders(string $table, array $orders): void
    {
        foreach (array_chunk($orders, self::CHUNK_SIZE, true) as $chunk) {
            if ($chunk === []) {
                continue;
            }

            $case = 'CASE id '.collect($chunk)
                ->map(fn (int $order, int $id): string => "WHEN {$id} THEN {$order}")
                ->implode(' ')
                .' ELSE sort_order END';

            DB::table($table)
                ->whereIn('id', array_keys($chunk))
                ->update([
                    'sort_order' => DB::raw($case),
                    'updated_at' => now(),
                ]);
        }
    }
}
