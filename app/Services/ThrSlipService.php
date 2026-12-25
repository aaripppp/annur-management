<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\ThrItem;
use App\Models\ThrTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThrSlipService
{
    /** @var list<string> */
    private const REQUIRED_COMPONENTS = [
        'GAJI_POKOK',
        'TUNJANGAN_JABATAN',
        'TUNJANGAN_MASA_KERJA',
        'TTM',
    ];

    /**
     * @return array<string,mixed>
     */
    public function preview(User $actor, int $transactionId): array
    {
        return $this->projection($actor, $transactionId);
    }

    /**
     * @return array<string,mixed>
     */
    public function official(User $actor, int $transactionId): array
    {
        return $this->projection($actor, $transactionId);
    }

    /**
     * Employee-owned, published Final THR slip projection.
     *
     * @return array<string,mixed>
     */
    public function forEmployee(User $actor, int $transactionId): array
    {
        return $this->projection($actor, $transactionId, employeeAccess: true);
    }

    /**
     * @return array<string,mixed>
     */
    private function projection(User $actor, int $transactionId, bool $employeeAccess = false): array
    {
        $query = ThrTransaction::query()
            ->whereKey($transactionId);

        if ($employeeAccess) {
            Gate::forUser($actor)->authorize('access-employee-portal');
            $employee = $actor->employee;
            abort_unless($employee !== null, 403);
            $query
                ->where('employee_id', $employee->id)
                ->where('status', PayrollStatus::Final)
                ->whereNotNull('published_at');
        } else {
            Gate::forUser($actor)->authorize('manage-thr');
        }

        $transaction = $query
            ->with(['items' => function (HasMany $items): void {
                $items
                    ->whereIn('component_key', self::REQUIRED_COMPONENTS)
                    ->orderBy('sort_order')
                    ->orderBy('id');
            }])
            ->first([
                'id',
                'employee_id',
                'period_year',
                'employee_number',
                'employee_name',
                'position',
                'primary_unit_name',
                'status',
                'payment_status',
                'total_amount',
                'published_at',
                'updated_at',
            ]);

        if (! $transaction instanceof ThrTransaction) {
            if ($employeeAccess) {
                abort(403);
            }

            throw ValidationException::withMessages([
                'thrSlip' => 'Transaksi THR tidak tersedia.',
            ]);
        }

        if ($transaction->status !== PayrollStatus::Final) {
            throw ValidationException::withMessages([
                'thrSlip' => 'Slip THR hanya tersedia untuk transaksi berstatus Final.',
            ]);
        }

        $items = $transaction->items->keyBy('component_key');

        if ($items->count() !== count(self::REQUIRED_COMPONENTS)
            || $items->keys()->sort()->values()->all() !== collect(self::REQUIRED_COMPONENTS)->sort()->values()->all()) {
            throw ValidationException::withMessages([
                'thrSlip' => 'Empat komponen THR wajib belum lengkap.',
            ]);
        }

        $total = '0.00';
        $componentRows = [];

        foreach (self::REQUIRED_COMPONENTS as $key) {
            $item = $items->get($key);
            $amount = $this->money($item?->amount);

            if (! $item instanceof ThrItem || bccomp($amount, '0.00', 2) === -1) {
                throw ValidationException::withMessages([
                    'thrSlip' => 'Nominal item THR tidak valid.',
                ]);
            }

            $total = bcadd($total, $amount, 2);
            $componentRows[] = [
                'key' => $key,
                'name' => (string) $item->component_name,
                'amount' => $amount,
                'amount_formatted' => $this->formatMoney($amount),
            ];
        }

        if (bccomp($total, $this->money($transaction->total_amount), 2) !== 0) {
            throw ValidationException::withMessages([
                'thrSlip' => 'Total THR tidak konsisten dengan item transaksi.',
            ]);
        }

        $safeNumber = preg_replace('/[^0-9A-Za-z_-]+/', '_', trim((string) $transaction->employee_number));
        $safeNumber = trim((string) $safeNumber, '_');

        return [
            'transaction_id' => $transaction->id,
            'employee' => [
                'name' => (string) $transaction->employee_name,
                'number' => (string) $transaction->employee_number,
                'position' => trim((string) ($transaction->position ?? '')) ?: '-',
                'unit' => (string) $transaction->primary_unit_name,
            ],
            'period' => [
                'year' => $transaction->period_year,
                'label' => 'Tahun '.$transaction->period_year,
            ],
            'payment' => [
                'status' => $transaction->payment_status instanceof PayrollPaymentStatus
                    ? $transaction->payment_status->value
                    : (string) $transaction->payment_status,
                'status_label' => $transaction->payment_status === PayrollPaymentStatus::Paid
                    ? 'Sudah Dibayar'
                    : 'Belum Dibayar',
            ],
            'components' => $componentRows,
            'total' => [
                'amount' => $total,
                'formatted' => $this->formatMoney($total),
            ],
            'signature' => [
                'date' => CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))
                    ->locale('id')
                    ->translatedFormat('d F Y'),
                'issuer_title' => 'Bendahara',
                'issuer_name' => '( ................................ )',
                'recipient_title' => 'Penerima THR',
                'recipient_name' => (string) $transaction->employee_name,
            ],
            'filename' => 'Slip_THR_'.($safeNumber !== '' ? $safeNumber : 'Transaction_'.$transaction->id).'_'.$transaction->period_year.'.pdf',
        ];
    }

    private function formatMoney(mixed $value): string
    {
        $value = $this->money($value);
        [$integer, $decimal] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);
        $decimal = rtrim(str_pad(substr($decimal, 0, 2), 2, '0'), '0');

        return 'Rp '.$grouped.($decimal === '' ? '' : ','.$decimal);
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
