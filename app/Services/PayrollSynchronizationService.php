<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\EmployeePayrollComponent;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollSynchronizationService
{
    private const CHUNK_SIZE = 100;

    private const MAX_QUANTITY = '9999999999.99';

    public function __construct(
        private readonly AttendanceRecapService $attendanceRecapService,
        private readonly PayrollFixService $payrollFixService,
        private readonly EmployeeUnitAssignmentService $employeeUnitAssignmentService,
    ) {}

    /**
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizeAttendance(User $actor, int $year, int $month, ?int $schoolUnitId): array
    {
        Gate::forUser($actor)->authorize('input-payroll-quantity');
        $effectiveUnitId = $this->effectiveAttendanceUnitId($actor, $schoolUnitId);
        $this->validateScope($year, $month, $effectiveUnitId);

        $projection = $this->attendanceRecapService->exportProjection(
            $actor,
            $year,
            $month,
            $effectiveUnitId,
        );
        $attendanceQuantities = [];

        foreach ($projection['chunks'] as $rows) {
            foreach ($rows as $row) {
                $employeeId = (int) ($row['employee']['id'] ?? 0);

                if ($employeeId > 0 && array_key_exists('report_total_hadir', $row)) {
                    $attendanceQuantities[$employeeId] = $this->validatedQuantity((string) $row['report_total_hadir']);
                }
            }
        }

        $result = $this->emptyResult();

        foreach ($this->scopePayrollIds($year, $month, $effectiveUnitId) as $chunkIds) {
            DB::transaction(function () use ($chunkIds, $attendanceQuantities, $year, $month, $effectiveUnitId, &$result): void {
                $payrolls = $this->lockedPayrolls($chunkIds);
                $itemsByPayroll = $this->lockedItemsByPayroll($chunkIds);

                foreach ($payrolls as $payroll) {
                    if (! $this->isEligible($payroll, $year, $month, $effectiveUnitId)
                        || ! array_key_exists($payroll->employee_id, $attendanceQuantities)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    /** @var Collection<int,PayrollItem> $items */
                    $items = $itemsByPayroll->get($payroll->id, collect());
                    $attendanceItems = $items->filter(
                        fn (PayrollItem $item): bool => $item->component_code === 'TRANSPORT_01'
                            && $item->calculation_method === PayrollCalculationMethod::AttendanceQuantityXRate,
                    );

                    if ($attendanceItems->isEmpty()) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $quantity = $attendanceQuantities[$payroll->employee_id];
                    $payrollChanged = false;

                    foreach ($attendanceItems as $item) {
                        $synchronized = $this->payrollFixService->attendanceItemAttributes($item, $quantity);
                        $attributes = [];

                        if (bccomp($synchronized['quantity'], $this->normalizedDecimal($item->quantity), 2) !== 0) {
                            $attributes['quantity'] = $synchronized['quantity'];
                        }

                        if (bccomp($synchronized['amount'], $this->normalizedDecimal($item->amount), 2) !== 0) {
                            $attributes['amount'] = $synchronized['amount'];
                        }

                        if ($attributes !== []) {
                            $item->update($attributes);
                            $payrollChanged = true;
                        }
                    }

                    if ($payrollChanged) {
                        $this->payrollFixService->recalculatePayrollFromItems($payroll, $items);
                        $result['updated_count']++;
                    } else {
                        $result['unchanged_count']++;
                    }
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizePayrollConfiguration(User $actor, int $year, int $month, ?int $schoolUnitId): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $this->validateScope($year, $month, $schoolUnitId);
        $result = $this->emptyResult();

        foreach ($this->scopePayrollIds($year, $month, $schoolUnitId) as $chunkIds) {
            DB::transaction(function () use ($chunkIds, $year, $month, $schoolUnitId, &$result): void {
                $payrolls = $this->lockedPayrolls($chunkIds);
                $itemsByPayroll = $this->lockedItemsByPayroll($chunkIds);
                $components = PayrollComponent::query()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $activeComponentIds = $components
                    ->filter(fn (PayrollComponent $component): bool => $component->is_active)
                    ->keys();
                $configurationsByEmployee = EmployeePayrollComponent::query()
                    ->whereIn('employee_id', $payrolls->pluck('employee_id')->unique())
                    ->whereIn('payroll_component_id', $activeComponentIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->groupBy('employee_id')
                    ->map(fn (Collection $configurations): Collection => $configurations->keyBy('payroll_component_id'));

                foreach ($payrolls as $payroll) {
                    if (! $this->isEligible($payroll, $year, $month, $schoolUnitId)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    /** @var Collection<int,PayrollItem> $items */
                    $items = $itemsByPayroll->get($payroll->id, collect());
                    /** @var Collection<int,EmployeePayrollComponent> $configurations */
                    $configurations = $configurationsByEmployee->get($payroll->employee_id, collect());
                    $changedCount = $this->payrollFixService->synchronizeConfigurationSnapshot(
                        $payroll,
                        $items,
                        $components,
                        $configurations,
                        null,
                    );

                    if ($changedCount > 0) {
                        $result['updated_count']++;
                    } else {
                        $result['unchanged_count']++;
                    }
                }
            }, attempts: 3);
        }

        return $result;
    }

    /**
     * Refresh the primary-unit snapshot on eligible payroll rows from the
     * employee's current primary placement on the synchronization date.
     *
     * Only Draft + Unpaid payrolls are touched; quantity, rate, amount and
     * totals are left intact. Payrolls whose snapshot already matches the
     * current unit are counted as unchanged, and payrolls without an active
     * primary unit are skipped.
     *
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizeUnits(User $actor, int $year, int $month, ?int $schoolUnitId): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $this->validateScope($year, $month, $schoolUnitId);

        $referenceDate = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->startOfDay();
        $result = $this->emptyResult();

        foreach ($this->scopePayrollIds($year, $month, $schoolUnitId) as $chunkIds) {
            DB::transaction(function () use ($chunkIds, $year, $month, $schoolUnitId, $referenceDate, &$result): void {
                $payrolls = $this->lockedPayrolls($chunkIds);

                if ($payrolls->isEmpty()) {
                    return;
                }

                $employeeIds = $payrolls
                    ->pluck('employee_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                $primaryByEmployee = $this->employeeUnitAssignmentService->currentPrimaryUnits(
                    $employeeIds,
                    $referenceDate,
                );

                foreach ($payrolls as $payroll) {
                    if (! $this->isEligible($payroll, $year, $month, $schoolUnitId)) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $assignment = $primaryByEmployee->get($payroll->employee_id);
                    $schoolUnit = $assignment?->schoolUnit;

                    if (! $schoolUnit instanceof SchoolUnit) {
                        $result['skipped_count']++;

                        continue;
                    }

                    $attributes = [
                        'primary_unit_id' => (int) $schoolUnit->id,
                        'primary_unit_code' => (string) $schoolUnit->code,
                        'primary_unit_name' => (string) $schoolUnit->name,
                    ];

                    if ($this->unitSnapshotMatches($payroll, $attributes)) {
                        $result['unchanged_count']++;

                        continue;
                    }

                    $payroll->update($attributes);
                    $result['updated_count']++;
                }
            }, attempts: 3);
        }

        return $result;
    }

    private function effectiveAttendanceUnitId(User $actor, ?int $requestedUnitId): ?int
    {
        if (! $actor->isTuUnit()) {
            return $requestedUnitId;
        }

        $accessibleUnitId = SchoolUnit::query()
            ->where('code', $actor->school_level?->value)
            ->value('id');

        if ($accessibleUnitId === null) {
            throw ValidationException::withMessages([
                'unit' => 'Unit akun TU tidak tersedia.',
            ]);
        }

        if ($requestedUnitId !== null && $requestedUnitId !== (int) $accessibleUnitId) {
            throw ValidationException::withMessages([
                'unit' => 'Unit sinkronisasi berada di luar akses akun TU.',
            ]);
        }

        return (int) $accessibleUnitId;
    }

    private function validateScope(int $year, int $month, ?int $schoolUnitId): void
    {
        if ($year < 1 || $year > 9999 || $month < 1 || $month > 12) {
            throw ValidationException::withMessages([
                'payroll' => 'Periode sinkronisasi payroll tidak valid.',
            ]);
        }

        if ($schoolUnitId !== null) {
            SchoolUnit::query()->findOrFail($schoolUnitId);
        }
    }

    /** @return iterable<int,list<int>> */
    private function scopePayrollIds(int $year, int $month, ?int $schoolUnitId): iterable
    {
        $ids = Payroll::query()
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->when($schoolUnitId !== null, fn ($query) => $query->where('primary_unit_id', $schoolUnitId))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        yield from array_chunk($ids, self::CHUNK_SIZE);
    }

    /** @param list<int> $payrollIds */
    private function lockedPayrolls(array $payrollIds): Collection
    {
        return Payroll::query()
            ->whereIn('id', $payrollIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param list<int> $payrollIds */
    private function lockedItemsByPayroll(array $payrollIds): Collection
    {
        return PayrollItem::query()
            ->whereIn('payroll_id', $payrollIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('payroll_id');
    }

    private function isEligible(Payroll $payroll, int $year, int $month, ?int $schoolUnitId): bool
    {
        return $payroll->period_year === $year
            && $payroll->period_month === $month
            && ($schoolUnitId === null || $payroll->primary_unit_id === $schoolUnitId)
            && $payroll->status === PayrollStatus::Draft
            && $payroll->payment_status === PayrollPaymentStatus::Unpaid;
    }

    private function validatedQuantity(mixed $value): string
    {
        $quantity = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/', $quantity)
            || bccomp($quantity, self::MAX_QUANTITY, 2) === 1) {
            throw ValidationException::withMessages([
                'quantities' => 'Quantity hasil rekap absensi tidak valid.',
            ]);
        }

        return bcadd($quantity, '0', 2);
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

    /**
     * @param  array{primary_unit_id:int,primary_unit_code:string,primary_unit_name:string}  $attributes
     */
    private function unitSnapshotMatches(Payroll $payroll, array $attributes): bool
    {
        return (int) $payroll->primary_unit_id === $attributes['primary_unit_id']
            && (string) $payroll->primary_unit_code === $attributes['primary_unit_code']
            && (string) $payroll->primary_unit_name === $attributes['primary_unit_name'];
    }

    private function normalizedDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
