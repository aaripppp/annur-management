<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\EmployeePayrollComponent;
use App\Models\Payroll;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollFixService
{
    private const MAX_QUANTITY = '9999999999.99';

    private const MAX_MONEY = '9999999999999.99';

    /** @var array{report_total_hadir:int,report_total_izin:int,report_total_sakit:int,report_total_alfa:int,is_satpam:bool}|null */
    private ?array $attendanceSummaryProjection = null;

    public function __construct(private readonly AttendanceRecapService $attendanceRecapService) {}

    public function versionToken(PayrollItem $item): string
    {
        $payload = implode('|', [
            $item->id,
            $item->component_name,
            $item->component_type->value,
            $item->calculation_method->value,
            $item->sort_order,
            $item->tu_can_input_quantity ? '1' : '0',
            $this->normalizeStoredDecimal($item->quantity),
            $this->normalizeStoredDecimal($item->rate),
            $this->normalizeStoredDecimal($item->amount),
            $item->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    public function previewAmount(mixed $quantity, mixed $rate): ?string
    {
        try {
            return $this->multiplyMoney(
                $this->validatedQuantity($quantity),
                $this->validatedMoney($rate, 'Tarif'),
            );
        } catch (ValidationException) {
            return null;
        }
    }

    /** @return array{quantity:string,amount:string} */
    public function attendanceItemAttributes(PayrollItem $item, mixed $quantity): array
    {
        if ($item->calculation_method !== PayrollCalculationMethod::AttendanceQuantityXRate) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Komponen payroll bukan komponen berbasis absensi.',
            ]);
        }

        $validatedQuantity = $this->validatedQuantity($quantity);
        $rate = $this->validatedMoney($item->rate, 'Tarif');

        return [
            'quantity' => $validatedQuantity,
            'amount' => $this->multiplyMoney($validatedQuantity, $rate),
        ];
    }

    /** @return array{report_total_hadir:int,report_total_izin:int,report_total_sakit:int,report_total_alfa:int,is_satpam:bool}|null */
    public function attendanceSummaryProjection(): ?array
    {
        return $this->attendanceSummaryProjection;
    }

    /**
     * @param  list<array{item_id:int,quantity?:mixed,rate?:mixed,amount?:mixed,version:string}>  $changes
     * @return array{changed_count:int}
     */
    public function save(User $actor, int $payrollId, array $changes): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        if ($changes === []) {
            return ['changed_count' => 0];
        }

        foreach ($changes as $change) {
            if (array_diff(array_keys($change), ['item_id', 'quantity', 'rate', 'amount', 'version']) !== []
                || ! array_key_exists('item_id', $change)
                || ! array_key_exists('version', $change)) {
                throw ValidationException::withMessages([
                    'payroll_items' => 'Payload koreksi payroll tidak valid.',
                ]);
            }
        }

        $itemIds = collect($changes)->pluck('item_id')->map(fn (mixed $id): int => (int) $id);

        if ($itemIds->contains(fn (int $id): bool => $id < 1) || $itemIds->unique()->count() !== $itemIds->count()) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Data komponen payroll tidak valid.',
            ]);
        }

        $changesByItemId = collect($changes)->keyBy(fn (array $change): int => (int) $change['item_id']);

        return DB::transaction(function () use ($payrollId, $changesByItemId, $itemIds): array {
            $payroll = Payroll::query()
                ->whereKey($payrollId)
                ->lockForUpdate()
                ->first();

            if (! $payroll instanceof Payroll) {
                throw ValidationException::withMessages([
                    'payroll' => 'Payroll tidak tersedia.',
                ]);
            }

            $this->authorizePayroll($payroll);

            $items = PayrollItem::query()
                ->where('payroll_id', $payroll->id)
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($items->count() !== $itemIds->count()) {
                throw ValidationException::withMessages([
                    'payroll_items' => 'Komponen payroll tidak tersedia pada transaksi ini.',
                ]);
            }

            $changedCount = 0;

            foreach ($itemIds as $itemId) {
                $item = $items->get($itemId);
                $change = $changesByItemId->get($itemId);

                if (! $item instanceof PayrollItem || ! is_array($change)) {
                    throw ValidationException::withMessages([
                        'payroll_items' => 'Komponen payroll tidak tersedia pada transaksi ini.',
                    ]);
                }

                $version = is_string($change['version'] ?? null) ? $change['version'] : '';

                if (! hash_equals($this->versionToken($item), $version)) {
                    throw ValidationException::withMessages([
                        'payroll_items' => 'Data payroll telah berubah. Muat ulang halaman sebelum menyimpan kembali.',
                    ]);
                }

                $attributes = $this->changedAttributes($item, $change);

                if ($attributes === []) {
                    continue;
                }

                $item->update($attributes);
                $changedCount++;
            }

            if ($changedCount > 0) {
                $this->recalculatePayroll($payroll->id);
            }

            return ['changed_count' => $changedCount];
        }, attempts: 3);
    }

    /**
     * @param  array<int,string>  $itemVersions
     * @return array{synced_count:int,changed_count:int}
     */
    public function synchronizeAttendance(User $actor, int $payrollId, array $itemVersions): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $this->attendanceSummaryProjection = null;
        $reference = Payroll::query()->find($payrollId, [
            'id',
            'employee_id',
            'period_year',
            'period_month',
        ]);

        if (! $reference instanceof Payroll) {
            throw ValidationException::withMessages([
                'payroll' => 'Payroll tidak tersedia.',
            ]);
        }

        $projection = $this->attendanceRecapService->employeeProjection(
            $actor,
            $reference->employee_id,
            $reference->period_year,
            $reference->period_month,
        );

        if ($projection === null || ! array_key_exists('report_total_hadir', $projection)) {
            throw ValidationException::withMessages([
                'payroll' => 'Rekap absensi pegawai pada periode payroll tidak ditemukan.',
            ]);
        }

        $this->attendanceSummaryProjection = $this->compactAttendanceProjection($projection);
        $quantity = $this->validatedQuantity((string) $projection['report_total_hadir']);

        return DB::transaction(function () use ($payrollId, $quantity, $itemVersions): array {
            $payroll = $this->lockedEditablePayroll($payrollId);
            $items = $this->lockedPayrollItems($payroll->id);
            $this->validateItemVersions($items, $itemVersions);
            $attendanceItems = $items
                ->filter(fn (PayrollItem $item): bool => $item->calculation_method === PayrollCalculationMethod::AttendanceQuantityXRate);
            $changedCount = 0;

            foreach ($attendanceItems as $item) {
                $synchronized = $this->attendanceItemAttributes($item, $quantity);
                $attributes = [];

                if (bccomp($synchronized['quantity'], $this->normalizeStoredDecimal($item->quantity), 2) !== 0) {
                    $attributes['quantity'] = $synchronized['quantity'];
                }

                if (bccomp($synchronized['amount'], $this->normalizeStoredDecimal($item->amount), 2) !== 0) {
                    $attributes['amount'] = $synchronized['amount'];
                }

                if ($attributes !== []) {
                    $item->update($attributes);
                    $changedCount++;
                }
            }

            if ($changedCount > 0) {
                $this->recalculatePayroll($payroll->id);
            }

            return [
                'synced_count' => $attendanceItems->count(),
                'changed_count' => $changedCount,
            ];
        }, attempts: 3);
    }

    /**
     * @param  array<int,string>  $itemVersions
     * @return array{synced_count:int,changed_count:int}
     */
    public function synchronizePayrollConfiguration(User $actor, int $payrollId, array $itemVersions): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $this->attendanceSummaryProjection = null;

        return DB::transaction(function () use ($actor, $payrollId, $itemVersions): array {
            $payroll = $this->lockedEditablePayroll($payrollId);
            $items = $this->lockedPayrollItems($payroll->id);
            $this->validateItemVersions($items, $itemVersions);
            $components = PayrollComponent::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $activeComponents = $components
                ->filter(fn (PayrollComponent $component): bool => $component->is_active);
            $activeComponentIds = $activeComponents->keys()->sort()->values();
            $configurations = EmployeePayrollComponent::query()
                ->where('employee_id', $payroll->employee_id)
                ->whereIn('payroll_component_id', $activeComponentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('payroll_component_id');
            $itemsByComponent = $items->keyBy('payroll_component_id');
            $requiresAttendanceProjection = $activeComponents->contains(function (PayrollComponent $component) use ($itemsByComponent): bool {
                $item = $itemsByComponent->get($component->id);

                return $component->calculation_method === PayrollCalculationMethod::AttendanceQuantityXRate
                    && (! $item instanceof PayrollItem
                        || $item->calculation_method !== PayrollCalculationMethod::AttendanceQuantityXRate);
            });
            $attendanceQuantity = null;

            if ($requiresAttendanceProjection) {
                $projection = $this->attendanceRecapService->employeeProjection(
                    $actor,
                    $payroll->employee_id,
                    $payroll->period_year,
                    $payroll->period_month,
                );

                if ($projection === null || ! array_key_exists('report_total_hadir', $projection)) {
                    throw ValidationException::withMessages([
                        'payroll' => 'Rekap absensi pegawai pada periode payroll tidak ditemukan.',
                    ]);
                }

                $this->attendanceSummaryProjection = $this->compactAttendanceProjection($projection);
                $attendanceQuantity = $this->validatedQuantity((string) $projection['report_total_hadir']);
            }

            $changedCount = $this->synchronizeConfigurationSnapshot(
                $payroll,
                $items,
                $components,
                $configurations,
                $attendanceQuantity,
            );

            return [
                'synced_count' => $activeComponents->count(),
                'changed_count' => $changedCount,
            ];
        }, attempts: 3);
    }

    /**
     * Apply the same snapshot synchronization rules used by Fix Gaji.
     *
     * A null attendance quantity intentionally initializes a newly-added or
     * method-changed attendance component to zero. Existing attendance and
     * manual quantities are retained when their calculation method is unchanged.
     *
     * @param  Collection<int,PayrollItem>  $items
     * @param  Collection<int,PayrollComponent>  $components
     * @param  Collection<int,EmployeePayrollComponent>  $configurations
     */
    public function synchronizeConfigurationSnapshot(
        Payroll $payroll,
        Collection $items,
        Collection $components,
        Collection $configurations,
        ?string $attendanceQuantity,
    ): int {
        $activeComponents = $components->filter(
            fn (PayrollComponent $component): bool => $component->is_active,
        );
        $itemsByComponent = $items->keyBy('payroll_component_id');
        $currentItems = $items;
        $changedCount = 0;

        foreach ($items as $item) {
            $component = $components->get($item->payroll_component_id);

            if (! $component instanceof PayrollComponent) {
                throw ValidationException::withMessages([
                    'payroll_items' => 'Master komponen payroll tidak tersedia.',
                ]);
            }

            if (! $component->is_active) {
                $item->delete();
                $currentItems = $currentItems->reject(
                    fn (PayrollItem $currentItem): bool => $currentItem->is($item),
                );
                $changedCount++;

                continue;
            }

            $configuration = $configurations->get($item->payroll_component_id);
            $financialAttributes = $this->synchronizedFinancialAttributes(
                $component->calculation_method,
                $item,
                $configuration,
                $attendanceQuantity,
            );

            $item->fill([
                'component_code' => $component->code,
                'component_name' => $component->name,
                'component_type' => $component->type,
                'calculation_method' => $component->calculation_method,
                'sort_order' => $component->sort_order,
                'tu_can_input_quantity' => $component->tu_can_input_quantity,
                ...$financialAttributes,
            ]);

            if ($item->isDirty()) {
                $item->save();
                $changedCount++;
            }
        }

        foreach ($activeComponents as $component) {
            if ($itemsByComponent->has($component->id)) {
                continue;
            }

            $configuration = $configurations->get($component->id);
            $financialAttributes = $this->synchronizedFinancialAttributes(
                $component->calculation_method,
                null,
                $configuration,
                $attendanceQuantity,
            );

            $createdItem = $payroll->items()->create([
                'payroll_component_id' => $component->id,
                'component_code' => $component->code,
                'component_name' => $component->name,
                'component_type' => $component->type,
                'calculation_method' => $component->calculation_method,
                'sort_order' => $component->sort_order,
                'tu_can_input_quantity' => $component->tu_can_input_quantity,
                ...$financialAttributes,
            ]);
            $currentItems->push($createdItem);
            $changedCount++;
        }

        if ($changedCount > 0) {
            $this->recalculatePayrollFromItems($payroll, $currentItems);
        }

        return $changedCount;
    }

    /**
     * @param  array<string,mixed>  $projection
     * @return array{report_total_hadir:int,report_total_izin:int,report_total_sakit:int,report_total_alfa:int,is_satpam:bool}
     */
    private function compactAttendanceProjection(array $projection): array
    {
        return [
            'report_total_hadir' => max(0, (int) ($projection['report_total_hadir'] ?? 0)),
            'report_total_izin' => max(0, (int) ($projection['report_total_izin'] ?? 0)),
            'report_total_sakit' => max(0, (int) ($projection['report_total_sakit'] ?? 0)),
            'report_total_alfa' => max(0, (int) ($projection['report_total_alfa'] ?? 0)),
            'is_satpam' => ($projection['is_satpam'] ?? false) === true,
        ];
    }

    /**
     * @return array{quantity:?string,rate:?string,amount:string}
     */
    private function synchronizedFinancialAttributes(
        PayrollCalculationMethod $method,
        ?PayrollItem $existingItem,
        ?EmployeePayrollComponent $configuration,
        ?string $attendanceQuantity,
    ): array {
        if ($method === PayrollCalculationMethod::FixedMonthly
            || $method === PayrollCalculationMethod::ManualMonthlyAmount) {
            return [
                'quantity' => null,
                'rate' => null,
                'amount' => $this->validatedMoney($configuration?->fixed_amount ?? '0', 'Nominal'),
            ];
        }

        $quantity = match ($method) {
            PayrollCalculationMethod::ManualQuantityXRate => $existingItem?->calculation_method === PayrollCalculationMethod::ManualQuantityXRate
                ? $this->validatedQuantity($existingItem->quantity)
                : '0.00',
            PayrollCalculationMethod::AttendanceQuantityXRate => $existingItem?->calculation_method === PayrollCalculationMethod::AttendanceQuantityXRate
                ? $this->validatedQuantity($existingItem->quantity)
                : $this->validatedQuantity($attendanceQuantity ?? '0'),
            default => throw new \LogicException('Unsupported payroll calculation method.'),
        };
        $rate = $this->validatedMoney($configuration?->rate ?? '0', 'Tarif');

        return [
            'quantity' => $quantity,
            'rate' => $rate,
            'amount' => $this->multiplyMoney($quantity, $rate),
        ];
    }

    /**
     * @param  array<string,mixed>  $change
     * @return array<string,string>
     */
    private function changedAttributes(PayrollItem $item, array $change): array
    {
        $method = $item->calculation_method;

        if ($method === PayrollCalculationMethod::FixedMonthly || $method === PayrollCalculationMethod::ManualMonthlyAmount) {
            $amount = $this->validatedMoney($change['amount'] ?? null, 'Nominal');

            return bccomp($amount, $this->normalizeStoredDecimal($item->amount), 2) === 0
                ? []
                : ['amount' => $amount];
        }

        $quantity = $this->validatedQuantity($change['quantity'] ?? null);
        $rate = $this->validatedMoney($change['rate'] ?? null, 'Tarif');
        $submittedAmount = $this->validatedMoney($change['amount'] ?? null, 'Nominal');
        $expectedAmount = $this->multiplyMoney($quantity, $rate);
        $storedQuantity = $this->normalizeStoredDecimal($item->quantity);
        $storedRate = $this->normalizeStoredDecimal($item->rate);
        $storedAmount = $this->normalizeStoredDecimal($item->amount);
        $quantityOrRateChanged = bccomp($quantity, $storedQuantity, 2) !== 0
            || bccomp($rate, $storedRate, 2) !== 0;
        $amount = match (true) {
            ! $quantityOrRateChanged => $submittedAmount,
            bccomp($submittedAmount, $expectedAmount, 2) === 0 => $expectedAmount,
            bccomp($submittedAmount, $storedAmount, 2) === 0 => $expectedAmount,
            default => $submittedAmount,
        };

        $attributes = [];

        if (bccomp($quantity, $storedQuantity, 2) !== 0) {
            $attributes['quantity'] = $quantity;
        }

        if (bccomp($rate, $storedRate, 2) !== 0) {
            $attributes['rate'] = $rate;
        }

        if (bccomp($amount, $storedAmount, 2) !== 0) {
            $attributes['amount'] = $amount;
        }

        return $attributes;
    }

    private function authorizePayroll(Payroll $payroll): void
    {
        if ($payroll->status !== PayrollStatus::Draft || $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            throw ValidationException::withMessages([
                'payroll' => 'Hanya payroll Draft dan Belum Dibayar yang dapat diubah.',
            ]);
        }
    }

    private function lockedEditablePayroll(int $payrollId): Payroll
    {
        $payroll = Payroll::query()
            ->whereKey($payrollId)
            ->lockForUpdate()
            ->first();

        if (! $payroll instanceof Payroll) {
            throw ValidationException::withMessages([
                'payroll' => 'Payroll tidak tersedia.',
            ]);
        }

        $this->authorizePayroll($payroll);

        return $payroll;
    }

    /** @return Collection<int,PayrollItem> */
    private function lockedPayrollItems(int $payrollId): Collection
    {
        return PayrollItem::query()
            ->where('payroll_id', $payrollId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  Collection<int,PayrollItem>  $items
     * @param  array<int,string>  $itemVersions
     */
    private function validateItemVersions(Collection $items, array $itemVersions): void
    {
        if ($items->count() !== count($itemVersions)) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Data payroll telah berubah. Muat ulang halaman sebelum melakukan sinkronisasi.',
            ]);
        }

        foreach ($items as $item) {
            $version = $itemVersions[$item->id] ?? '';

            if (! is_string($version) || ! hash_equals($this->versionToken($item), $version)) {
                throw ValidationException::withMessages([
                    'payroll_items' => 'Data payroll telah berubah. Muat ulang halaman sebelum melakukan sinkronisasi.',
                ]);
            }
        }
    }

    private function validatedQuantity(mixed $value): string
    {
        $quantity = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/', $quantity)
            || bccomp($quantity, self::MAX_QUANTITY, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Quantity harus nonnegatif dan maksimal memiliki 2 angka desimal.',
            ]);
        }

        return bcadd($quantity, '0', 2);
    }

    private function validatedMoney(mixed $value, string $label): string
    {
        $money = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(?:0|[1-9]\d{0,12})(?:\.\d{1,2})?$/', $money)
            || bccomp($money, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll_items' => "{$label} harus nonnegatif dan maksimal memiliki 2 angka desimal.",
            ]);
        }

        return bcadd($money, '0', 2);
    }

    private function multiplyMoney(string $quantity, string $rate): string
    {
        $amount = bcadd(bcmul($quantity, $rate, 4), '0.005', 2);

        if (bccomp($amount, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Nominal hasil perhitungan melebihi batas penyimpanan.',
            ]);
        }

        return $amount;
    }

    private function recalculatePayroll(int $payrollId): void
    {
        /** @var Collection<int,PayrollItem> $items */
        $items = PayrollItem::query()
            ->where('payroll_id', $payrollId)
            ->orderBy('id')
            ->get(['component_type', 'amount']);

        $earnings = '0.00';
        $deductions = '0.00';

        foreach ($items as $item) {
            if ($item->component_type === PayrollComponentType::Earning) {
                $earnings = bcadd($earnings, $this->normalizeStoredDecimal($item->amount), 2);
            } else {
                $deductions = bcadd($deductions, $this->normalizeStoredDecimal($item->amount), 2);
            }

            $this->assertMoneyRange($earnings, 'Total pendapatan');
            $this->assertMoneyRange($deductions, 'Total potongan');
        }

        $netAmount = bcsub($earnings, $deductions, 2);
        $absoluteNet = str_starts_with($netAmount, '-') ? substr($netAmount, 1) : $netAmount;

        if (bccomp($absoluteNet, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'payroll_items' => 'Gaji bersih melebihi batas penyimpanan.',
            ]);
        }

        Payroll::query()->whereKey($payrollId)->update([
            'total_earnings' => $earnings,
            'total_deductions' => $deductions,
            'net_amount' => $netAmount,
        ]);
    }

    /** @param Collection<int,PayrollItem> $items */
    public function recalculatePayrollFromItems(Payroll $payroll, Collection $items): void
    {
        $earnings = '0.00';
        $deductions = '0.00';

        foreach ($items as $item) {
            if ($item->component_type === PayrollComponentType::Earning) {
                $earnings = bcadd($earnings, $this->normalizeStoredDecimal($item->amount), 2);
            } else {
                $deductions = bcadd($deductions, $this->normalizeStoredDecimal($item->amount), 2);
            }
        }

        $attributes = [
            'total_earnings' => $earnings,
            'total_deductions' => $deductions,
            'net_amount' => bcsub($earnings, $deductions, 2),
        ];

        $payroll->fill($attributes);

        if ($payroll->isDirty()) {
            $payroll->save();
        }
    }

    private function assertMoneyRange(string $value, string $label): void
    {
        if (bccomp($value, self::MAX_MONEY, 2) === 1 || bccomp($value, '0', 2) === -1) {
            throw ValidationException::withMessages([
                'payroll_items' => "{$label} melebihi batas penyimpanan.",
            ]);
        }
    }

    private function normalizeStoredDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
