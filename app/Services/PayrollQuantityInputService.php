<?php

namespace App\Services;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollQuantityInputService
{
    private const MAX_QUANTITY = '9999999999.99';

    private const MAX_MONEY = '9999999999999.99';

    /** @var array<int,string> */
    private array $payrollItemSetFingerprints = [];

    public function __construct(
        private readonly PayrollSynchronizationService $payrollSynchronizationService,
    ) {}

    public function accessibleUnitId(User $actor): ?int
    {
        Gate::forUser($actor)->authorize('input-payroll-quantity');

        if (! $actor->isTuUnit()) {
            return null;
        }

        $unitId = SchoolUnit::query()
            ->where('code', $actor->school_level?->value)
            ->value('id');

        if ($unitId === null) {
            throw ValidationException::withMessages([
                'unit' => 'Unit akun TU tidak tersedia.',
            ]);
        }

        return (int) $unitId;
    }

    public function versionToken(PayrollItem $item): string
    {
        $payload = implode('|', [
            $item->id,
            $item->component_name,
            $item->component_type->value,
            $item->calculation_method->value,
            $item->sort_order,
            $item->tu_can_input_quantity ? '1' : '0',
            $this->payrollItemSetFingerprint($item->payroll_id),
            $this->normalizeStoredDecimal($item->quantity),
            $this->normalizeStoredDecimal($item->rate),
            $this->normalizeStoredDecimal($item->amount),
            $item->updated_at?->format('Y-m-d H:i:s.u') ?? '',
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @param  list<array{item_id:int,quantity?:mixed,amount?:mixed,version:string}>  $changes
     * @return array{changed_count:int}
     */
    public function save(User $actor, array $changes): array
    {
        $accessibleUnitId = $this->accessibleUnitId($actor);

        if ($changes === []) {
            return ['changed_count' => 0];
        }

        foreach ($changes as $change) {
            $hasQuantity = array_key_exists('quantity', $change);
            $hasAmount = array_key_exists('amount', $change);

            if (array_diff(array_keys($change), ['item_id', 'quantity', 'amount', 'version']) !== []
                || ! array_key_exists('item_id', $change)
                || ! array_key_exists('version', $change)
                || $hasQuantity === $hasAmount) {
                throw ValidationException::withMessages([
                    'quantities' => 'Payload input payroll tidak valid.',
                ]);
            }
        }

        $itemIds = collect($changes)->pluck('item_id')->map(fn (mixed $id): int => (int) $id);

        if ($itemIds->contains(fn (int $id): bool => $id < 1) || $itemIds->unique()->count() !== $itemIds->count()) {
            throw ValidationException::withMessages([
                'quantities' => 'Data komponen payroll tidak valid.',
            ]);
        }

        $changesByItemId = collect($changes)->keyBy(fn (array $change): int => (int) $change['item_id']);

        return DB::transaction(function () use ($accessibleUnitId, $changesByItemId, $itemIds): array {
            $itemReferences = PayrollItem::query()
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->get(['id', 'payroll_id']);

            if ($itemReferences->count() !== $itemIds->count()) {
                throw ValidationException::withMessages([
                    'quantities' => 'Komponen payroll tidak tersedia.',
                ]);
            }

            $payrolls = Payroll::query()
                ->whereIn('id', $itemReferences->pluck('payroll_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'primary_unit_id', 'status', 'payment_status'])
                ->keyBy('id');

            foreach ($payrolls as $payroll) {
                $this->authorizePayroll($payroll, $accessibleUnitId);
            }

            $items = PayrollItem::query()
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $changedPayrollIds = [];
            $changedCount = 0;

            foreach ($itemIds as $itemId) {
                $item = $items->get($itemId);
                $change = $changesByItemId->get($itemId);

                if (! $item instanceof PayrollItem
                    || ! is_array($change)
                    || ! $item->tu_can_input_quantity
                    || ! $item->calculation_method->supportsTuInput()) {
                    throw ValidationException::withMessages([
                        'quantities' => 'Komponen payroll tidak diizinkan untuk input TU.',
                    ]);
                }

                if (! $payrolls->has($item->payroll_id)) {
                    throw ValidationException::withMessages([
                        'quantities' => 'Payroll komponen tidak tersedia.',
                    ]);
                }

                $version = is_string($change['version'] ?? null) ? $change['version'] : '';

                if (! hash_equals($this->versionToken($item), $version)) {
                    throw ValidationException::withMessages([
                        'quantities' => 'Data payroll telah berubah. Muat ulang halaman sebelum menyimpan kembali.',
                    ]);
                }

                if ($item->calculation_method === PayrollCalculationMethod::ManualMonthlyAmount) {
                    if (! array_key_exists('amount', $change)) {
                        throw ValidationException::withMessages([
                            'quantities' => 'Komponen Nominal Manual harus diisi menggunakan nominal.',
                        ]);
                    }

                    $amount = $this->validatedAmount($change['amount']);

                    if (bccomp($amount, $this->normalizeStoredDecimal($item->amount), 2) === 0) {
                        continue;
                    }

                    $item->update(['amount' => $amount]);
                    $changedPayrollIds[$item->payroll_id] = true;
                    $changedCount++;

                    continue;
                }

                if (! array_key_exists('quantity', $change)) {
                    throw ValidationException::withMessages([
                        'quantities' => 'Komponen berbasis quantity harus diisi menggunakan quantity.',
                    ]);
                }

                $quantity = $this->validatedQuantity($change['quantity']);

                if (bccomp($quantity, $this->normalizeStoredDecimal($item->quantity), 2) === 0) {
                    continue;
                }

                $rate = $this->validatedRate($item->rate);
                $amount = $this->multiplyMoney($quantity, $rate);
                $item->update([
                    'quantity' => $quantity,
                    'amount' => $amount,
                ]);
                $changedPayrollIds[$item->payroll_id] = true;
                $changedCount++;
            }

            foreach (array_keys($changedPayrollIds) as $payrollId) {
                $this->recalculatePayroll((int) $payrollId);
            }

            return ['changed_count' => $changedCount];
        }, attempts: 3);
    }

    /**
     * @return array{updated_count:int,unchanged_count:int,skipped_count:int}
     */
    public function synchronizeAttendance(User $actor, int $year, int $month, ?int $schoolUnitId): array
    {
        return $this->payrollSynchronizationService->synchronizeAttendance(
            $actor,
            $year,
            $month,
            $schoolUnitId,
        );
    }

    private function authorizePayroll(Payroll $payroll, ?int $accessibleUnitId): void
    {
        if ($accessibleUnitId !== null && $payroll->primary_unit_id !== $accessibleUnitId) {
            throw ValidationException::withMessages([
                'quantities' => 'Payroll berada di luar unit akun TU.',
            ]);
        }

        if ($payroll->status !== PayrollStatus::Draft || $payroll->payment_status !== PayrollPaymentStatus::Unpaid) {
            throw ValidationException::withMessages([
                'quantities' => 'Hanya payroll Draft dan Belum Dibayar yang dapat diubah.',
            ]);
        }
    }

    private function validatedQuantity(mixed $value): string
    {
        $quantity = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/', $quantity)
            || bccomp($quantity, self::MAX_QUANTITY, 2) === 1) {
            throw ValidationException::withMessages([
                'quantities' => 'Quantity harus nonnegatif dan maksimal memiliki 2 angka desimal.',
            ]);
        }

        return bcadd($quantity, '0', 2);
    }

    private function validatedRate(mixed $value): string
    {
        $rate = $this->normalizeStoredDecimal($value);

        if (! preg_match('/^\d+(?:\.\d{2})$/', $rate) || bccomp($rate, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'quantities' => 'Rate snapshot payroll tidak valid.',
            ]);
        }

        return $rate;
    }

    private function validatedAmount(mixed $value): string
    {
        $amount = is_int($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(?:0|[1-9]\d{0,12})(?:\.\d{1,2})?$/', $amount)
            || bccomp($amount, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'quantities' => 'Nominal harus nonnegatif dan maksimal memiliki 2 angka desimal.',
            ]);
        }

        return bcadd($amount, '0', 2);
    }

    private function multiplyMoney(string $quantity, string $rate): string
    {
        $amount = bcadd(bcmul($quantity, $rate, 4), '0.005', 2);

        if (bccomp($amount, self::MAX_MONEY, 2) === 1) {
            throw ValidationException::withMessages([
                'quantities' => 'Nominal hasil perhitungan melebihi batas penyimpanan.',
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
        }

        Payroll::query()->whereKey($payrollId)->update([
            'total_earnings' => $earnings,
            'total_deductions' => $deductions,
            'net_amount' => bcsub($earnings, $deductions, 2),
        ]);
    }

    private function normalizeStoredDecimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    private function payrollItemSetFingerprint(int $payrollId): string
    {
        return $this->payrollItemSetFingerprints[$payrollId] ??= hash(
            'sha256',
            PayrollItem::query()
                ->where('payroll_id', $payrollId)
                ->orderBy('id')
                ->pluck('id')
                ->implode(','),
        );
    }
}
