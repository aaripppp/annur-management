<?php

namespace App\Services;

use App\Enums\PayrollComponentType;
use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollSlipService
{
    /**
     * @return array{
     *   payroll_id:int,
     *   employee:array{name:string,number:string,position:string,unit:string},
     *   period:array{label:string,date_label:string},
     *   payment:array{status:string,status_label:string,paid_at_label:?string},
     *   earnings:list<array<string,mixed>>,
     *   deductions:list<array<string,mixed>>,
     *   totals:array{earnings:string,deductions:string,net:string,earnings_formatted:string,deductions_formatted:string,net_formatted:string},
     *   can_print:bool,
     *   filename:string
     * }
     */
    public function preview(User $actor, int $payrollId): array
    {
        return $this->projection($actor, $payrollId, false);
    }

    /** @return array<string,mixed> */
    public function official(User $actor, int $payrollId): array
    {
        return $this->projection($actor, $payrollId, true);
    }

    /**
     * Employee-owned, published Final slip projection (Paid/Unpaid allowed).
     *
     * @return array<string,mixed>
     */
    public function forEmployee(User $actor, int $payrollId): array
    {
        Gate::forUser($actor)->authorize('access-employee-portal');

        $employee = $actor->employee;
        abort_unless($employee !== null, 403);

        $payroll = Payroll::query()
            ->where('employee_id', $employee->id)
            ->whereKey($payrollId)
            ->where('status', PayrollStatus::Final)
            ->whereNotNull('published_at')
            ->first([
                'id',
                'employee_id',
                'period_year',
                'period_month',
                'period_start_date',
                'period_end_date',
                'employee_number',
                'employee_name',
                'position',
                'primary_unit_name',
                'status',
                'payment_status',
                'total_earnings',
                'total_deductions',
                'net_amount',
                'paid_at',
                'published_at',
            ]);

        abort_unless($payroll instanceof Payroll, 403);

        return $this->buildProjection($payroll);
    }

    /** @return array<string,mixed> */
    private function projection(User $actor, int $payrollId, bool $requirePaid): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');

        $payroll = Payroll::query()->findOrFail($payrollId, [
            'id',
            'employee_id',
            'period_year',
            'period_month',
            'period_start_date',
            'period_end_date',
            'employee_number',
            'employee_name',
            'position',
            'primary_unit_name',
            'status',
            'payment_status',
            'total_earnings',
            'total_deductions',
            'net_amount',
            'paid_at',
            'published_at',
        ]);

        if ($payroll->status !== PayrollStatus::Final) {
            throw ValidationException::withMessages([
                'payrollSlip' => 'Slip gaji hanya tersedia untuk payroll berstatus Final.',
            ]);
        }

        if ($requirePaid && $payroll->payment_status !== PayrollPaymentStatus::Paid) {
            throw ValidationException::withMessages([
                'payrollSlip' => 'Slip gaji resmi hanya dapat dicetak atau diunduh setelah payroll dibayar.',
            ]);
        }

        return $this->buildProjection($payroll);
    }

    /** @return array<string,mixed> */
    private function buildProjection(Payroll $payroll): array
    {
        $items = PayrollItem::query()
            ->where('payroll_id', $payroll->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'component_name',
                'component_type',
                'calculation_method',
                'sort_order',
                'quantity',
                'rate',
                'amount',
            ]);
        $earnings = [];
        $deductions = [];

        foreach ($items as $item) {
            $projection = $this->itemProjection($item);

            if ($item->component_type === PayrollComponentType::Earning) {
                $earnings[] = $projection;
            } elseif ($item->component_type === PayrollComponentType::Deduction) {
                $deductions[] = $projection;
            }
        }

        $isPaid = $payroll->payment_status === PayrollPaymentStatus::Paid;
        $periodLabel = CarbonImmutable::create($payroll->period_year, $payroll->period_month, 1, timezone: 'Asia/Jakarta')
            ->locale('id')
            ->translatedFormat('F Y');
        $number = trim((string) $payroll->employee_number);
        $safeNumber = preg_replace('/[^0-9A-Za-z_-]+/', '_', $number);
        $safeNumber = trim((string) $safeNumber, '_');

        return [
            'payroll_id' => $payroll->id,
            'employee' => [
                'name' => (string) $payroll->employee_name,
                'number' => $number,
                'position' => trim((string) ($payroll->position ?? '')) ?: '-',
                'unit' => (string) $payroll->primary_unit_name,
            ],
            'period' => [
                'label' => $periodLabel,
                'date_label' => $this->periodDateLabel($payroll),
            ],
            'payment' => [
                'status' => $isPaid ? PayrollPaymentStatus::Paid->value : PayrollPaymentStatus::Unpaid->value,
                'status_label' => $isPaid ? 'Sudah Dibayar' : 'Belum Dibayar',
                'paid_at_label' => $isPaid && $payroll->paid_at !== null
                    ? CarbonImmutable::parse($payroll->paid_at)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y, H:i')
                    : null,
            ],
            'earnings' => $earnings,
            'deductions' => $deductions,
            'totals' => [
                'earnings' => $this->money($payroll->total_earnings),
                'deductions' => $this->money($payroll->total_deductions),
                'net' => $this->money($payroll->net_amount),
                'earnings_formatted' => $this->formatMoney($payroll->total_earnings),
                'deductions_formatted' => $this->formatMoney($payroll->total_deductions),
                'net_formatted' => $this->formatMoney($payroll->net_amount),
            ],
            'can_print' => $isPaid,
            'filename' => 'Slip_Gaji_'.($safeNumber !== '' ? $safeNumber : 'Payroll_'.$payroll->id).'_'.str_replace(' ', '_', $periodLabel).'.pdf',
        ];
    }

    /** @return array<string,mixed> */
    private function itemProjection(PayrollItem $item): array
    {
        $amount = $this->money($item->amount);
        $usesQuantity = $item->calculation_method->usesQuantity();
        $quantity = $item->quantity === null ? null : $this->money($item->quantity);
        $rate = $item->rate === null ? null : $this->money($item->rate);
        $expectedAmount = $usesQuantity && $quantity !== null && $rate !== null
            ? bcmul($quantity, $rate, 2)
            : null;

        return [
            'id' => (int) $item->id,
            'name' => (string) $item->component_name,
            'type' => $item->component_type->value,
            'calculation_method' => $item->calculation_method->value,
            'quantity' => $quantity,
            'rate' => $rate,
            'amount' => $amount,
            'amount_formatted' => $this->formatMoney($amount),
            'calculation_label' => $usesQuantity && $quantity !== null && $rate !== null
                ? $this->formatQuantity($quantity).' x '.$this->formatMoney($rate)
                : '—',
            'is_adjusted' => $expectedAmount !== null && bccomp($expectedAmount, $amount, 2) !== 0,
        ];
    }

    private function periodDateLabel(Payroll $payroll): string
    {
        $start = CarbonImmutable::parse($payroll->period_start_date, 'Asia/Jakarta')->locale('id');
        $end = CarbonImmutable::parse($payroll->period_end_date, 'Asia/Jakarta')->locale('id');

        return $start->year === $end->year
            ? $start->translatedFormat('d F').' - '.$end->translatedFormat('d F Y')
            : $start->translatedFormat('d F Y').' - '.$end->translatedFormat('d F Y');
    }

    private function formatQuantity(string $value): string
    {
        $value = bcadd($value, '0', 2);

        return str_replace('.', ',', rtrim(rtrim($value, '0'), '.'));
    }

    private function formatMoney(mixed $value): string
    {
        $value = $this->money($value);
        $isNegative = str_starts_with($value, '-');
        $absolute = $isNegative ? substr($value, 1) : $value;
        [$integer, $decimal] = array_pad(explode('.', $absolute, 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);
        $decimal = str_pad(substr($decimal, 0, 2), 2, '0');

        return ($isNegative ? '-' : '').'Rp '.$grouped.($decimal === '00' ? '' : ','.$decimal);
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
