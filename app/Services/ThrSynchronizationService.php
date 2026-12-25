<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\EmployeePayrollComponent;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrSynchronizationService
{
    private const CHUNK_SIZE = 100;

    private const MAX_MONEY = '9999999999999.99';

    /** @var list<string> */
    private const COMPONENT_CODES = [
        'GAJI_POKOK',
        'TUNJANGAN_JABATAN',
        'TUNJANGAN_MASA_KERJA',
    ];

    public function __construct(
        private readonly EmployeeUnitAssignmentService $employeeUnitAssignmentService,
    ) {}

    /**
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizeConfiguration(User $actor, int $year, ?int $schoolUnitId = null): array
    {
        Gate::forUser($actor)->authorize('manage-thr');
        $components = $this->requiredComponents();
        $transactionIds = $this->scopedTransactionIds($year, $schoolUnitId);
        $result = $this->emptyResult();

        foreach (array_chunk($transactionIds, self::CHUNK_SIZE) as $chunkIds) {
            DB::transaction(function () use ($chunkIds, $year, $schoolUnitId, $components, &$result): void {
                $transactions = $this->lockedTransactions($chunkIds);
                $itemsByTransaction = $this->lockedItemsByTransaction($chunkIds);
                $configurationsByEmployee = $this->lockedConfigurations(
                    $transactions->pluck('employee_id')->unique()->values()->all(),
                    $components->pluck('id')->all(),
                );

                foreach ($transactions as $transaction) {
                    if (! $this->isEligible($transaction, $year, $schoolUnitId)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $items = $itemsByTransaction->get($transaction->id, collect());

                    if (! $this->hasCompleteStructure($items, $components)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $configurations = $configurationsByEmployee->get($transaction->employee_id, collect());
                    $changed = false;

                    foreach (self::COMPONENT_CODES as $code) {
                        $component = $components->get($code);
                        $item = $items->firstWhere('component_key', $code);
                        $configuration = $configurations->get($component->id);
                        $amount = $this->configurationAmount($configuration?->fixed_amount);

                        if (bccomp($amount, $this->normalizedDecimal($item->amount), 2) !== 0) {
                            $item->update(['amount' => $amount]);
                            $changed = true;
                        }
                    }

                    $total = $this->totalFromItems($items);

                    if (bccomp($total, $this->normalizedDecimal($transaction->total_amount), 2) !== 0) {
                        $transaction->update(['total_amount' => $total]);
                        $changed = true;
                    }

                    $result[$changed ? 'updated_count' : 'unchanged_count']++;
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizeUnits(User $actor, int $year, ?int $schoolUnitId = null): array
    {
        Gate::forUser($actor)->authorize('manage-thr');
        $transactionIds = $this->scopedTransactionIds($year, $schoolUnitId);
        $result = $this->emptyResult();
        $referenceDate = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->startOfDay();

        foreach (array_chunk($transactionIds, self::CHUNK_SIZE) as $chunkIds) {
            DB::transaction(function () use ($chunkIds, $year, $schoolUnitId, $referenceDate, &$result): void {
                $transactions = $this->lockedTransactions($chunkIds);
                $employeeIds = $transactions->pluck('employee_id')->unique()->values()->all();

                Employee::query()
                    ->whereIn('id', $employeeIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                $primaryUnits = $this->employeeUnitAssignmentService->currentPrimaryUnits(
                    $employeeIds,
                    $referenceDate,
                );
                $activeUnitIds = SchoolUnit::query()
                    ->whereIn('id', $primaryUnits->pluck('school_unit_id'))
                    ->where('is_active', true)
                    ->pluck('id')
                    ->flip();

                foreach ($transactions as $transaction) {
                    if (! $this->isEligible($transaction, $year, $schoolUnitId)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $schoolUnit = $primaryUnits->get($transaction->employee_id)?->schoolUnit;

                    if (! $schoolUnit instanceof SchoolUnit || ! $activeUnitIds->has($schoolUnit->id)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $attributes = [
                        'primary_unit_id' => (int) $schoolUnit->id,
                        'primary_unit_code' => (string) $schoolUnit->code,
                        'primary_unit_name' => (string) $schoolUnit->name,
                    ];

                    if ($this->unitSnapshotMatches($transaction, $attributes)) {
                        $result['unchanged_count']++;

                        continue;
                    }

                    $transaction->update($attributes);
                    $result['updated_count']++;
                }
            }, attempts: 3);
        }

        return $result;
    }

    /** @return list<int> */
    private function scopedTransactionIds(int $year, ?int $schoolUnitId): array
    {
        $this->validateScope($year, $schoolUnitId);

        return ThrTransaction::query()
            ->where('period_year', $year)
            ->when($schoolUnitId !== null, fn ($query) => $query->where('primary_unit_id', $schoolUnitId))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @param list<int> $transactionIds */
    private function lockedTransactions(array $transactionIds): Collection
    {
        return ThrTransaction::query()
            ->whereIn('id', $transactionIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param list<int> $transactionIds */
    private function lockedItemsByTransaction(array $transactionIds): Collection
    {
        return ThrItem::query()
            ->whereIn('thr_transaction_id', $transactionIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('thr_transaction_id');
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>  $componentIds
     * @return Collection<int,Collection<int,EmployeePayrollComponent>>
     */
    private function lockedConfigurations(array $employeeIds, array $componentIds): Collection
    {
        return EmployeePayrollComponent::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('payroll_component_id', $componentIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $configurations): Collection => $configurations->keyBy('payroll_component_id'));
    }

    /** @return Collection<string,PayrollComponent> */
    private function requiredComponents(): Collection
    {
        $components = PayrollComponent::query()
            ->whereIn('code', self::COMPONENT_CODES)
            ->where('is_active', true)
            ->get(['id', 'code', 'name', 'type', 'calculation_method'])
            ->keyBy('code');

        foreach (self::COMPONENT_CODES as $code) {
            $component = $components->get($code);

            if (! $component instanceof PayrollComponent
                || $component->type !== PayrollComponentType::Earning
                || $component->calculation_method !== PayrollCalculationMethod::FixedMonthly) {
                throw ValidationException::withMessages([
                    'synchronization' => "Komponen payroll {$code} harus aktif dan berupa pendapatan fixed monthly.",
                ]);
            }
        }

        return $components;
    }

    private function validateScope(int $year, ?int $schoolUnitId): void
    {
        if ($year < 1 || $year > 9999) {
            throw ValidationException::withMessages([
                'synchronization' => 'Tahun sinkronisasi THR tidak valid.',
            ]);
        }

        if ($schoolUnitId !== null) {
            SchoolUnit::query()->findOrFail($schoolUnitId);
        }
    }

    private function isEligible(ThrTransaction $transaction, int $year, ?int $schoolUnitId): bool
    {
        return $transaction->period_year === $year
            && ($schoolUnitId === null || $transaction->primary_unit_id === $schoolUnitId)
            && $transaction->status === PayrollStatus::Draft
            && $transaction->payment_status === PayrollPaymentStatus::Unpaid;
    }

    /**
     * @param  Collection<int,ThrItem>  $items
     * @param  Collection<string,PayrollComponent>  $components
     */
    private function hasCompleteStructure(Collection $items, Collection $components): bool
    {
        $ttm = $items->firstWhere('component_key', 'TTM');

        if (! $ttm instanceof ThrItem || $ttm->payroll_component_id !== null) {
            return false;
        }

        foreach (self::COMPONENT_CODES as $code) {
            $item = $items->firstWhere('component_key', $code);
            $component = $components->get($code);

            if (! $item instanceof ThrItem || (int) $item->payroll_component_id !== (int) $component->id) {
                return false;
            }
        }

        return true;
    }

    /** @param  Collection<int,ThrItem>  $items */
    private function totalFromItems(Collection $items): string
    {
        $total = '0.00';

        foreach ($items as $item) {
            $total = bcadd($total, $this->normalizedDecimal($item->amount), 2);
        }

        return $total;
    }

    private function configurationAmount(mixed $amount): string
    {
        $value = is_int($amount) || is_string($amount) ? trim((string) $amount) : '0';

        if ($value === '') {
            $value = '0';
        }

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $value)
            || bccomp($value, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'synchronization' => 'Nominal konfigurasi payroll tidak valid atau melebihi kapasitas THR.',
            ]);
        }

        return bcadd($value, '0', 2);
    }

    /**
     * @param  array{primary_unit_id:int,primary_unit_code:string,primary_unit_name:string}  $attributes
     */
    private function unitSnapshotMatches(ThrTransaction $transaction, array $attributes): bool
    {
        return (int) $transaction->primary_unit_id === $attributes['primary_unit_id']
            && (string) $transaction->primary_unit_code === $attributes['primary_unit_code']
            && (string) $transaction->primary_unit_name === $attributes['primary_unit_name'];
    }

    private function normalizedDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    /** @return array{updated_count:int,unchanged_count:int,skipped_count:int} */
    private function emptyResult(): array
    {
        return [
            'updated_count' => 0,
            'unchanged_count' => 0,
            'skipped_count' => 0,
        ];
    }
}
