<?php

namespace App\Services;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollDashboardService
{
    /**
     * @return array{
     *   statistics:array{employee_count:int,total_net:string,paid_net:string,unpaid_net:string},
     *   history:Collection<int,array{month:int,employee_count:int,total_net:string,paid_net:string,unpaid_net:string}>,
     *   yearly_totals:array{total_net:string,paid_net:string,unpaid_net:string}
     * }
     */
    public function dashboard(User $actor, int $year, int $month, ?int $schoolUnitId): array
    {
        Gate::forUser($actor)->authorize('manage-payroll');
        $this->validateFilters($year, $month);

        $statistics = $this->statisticsQuery($year, $month, $schoolUnitId)
            ->selectRaw('COUNT(DISTINCT employee_id) AS employee_count')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? THEN net_amount ELSE 0 END), 0) AS total_net',
                [PayrollStatus::Final->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN net_amount ELSE 0 END), 0) AS paid_net',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Paid->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN net_amount ELSE 0 END), 0) AS unpaid_net',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Unpaid->value],
            )
            ->toBase()
            ->first();

        $history = Payroll::query()
            ->where('period_year', $year)
            ->when($schoolUnitId !== null, fn (Builder $query): Builder => $query->where('primary_unit_id', $schoolUnitId))
            ->select('period_month')
            ->selectRaw('COUNT(DISTINCT employee_id) AS employee_count')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? THEN net_amount ELSE 0 END), 0) AS total_net',
                [PayrollStatus::Final->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN net_amount ELSE 0 END), 0) AS paid_net',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Paid->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND payment_status = ? THEN net_amount ELSE 0 END), 0) AS unpaid_net',
                [PayrollStatus::Final->value, PayrollPaymentStatus::Unpaid->value],
            )
            ->groupBy('period_month')
            ->orderByDesc('period_month')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'month' => (int) $row->period_month,
                'employee_count' => (int) $row->employee_count,
                'total_net' => $this->money($row->total_net),
                'paid_net' => $this->money($row->paid_net),
                'unpaid_net' => $this->money($row->unpaid_net),
            ]);

        return [
            'statistics' => [
                'employee_count' => (int) ($statistics?->employee_count ?? 0),
                'total_net' => $this->money($statistics?->total_net),
                'paid_net' => $this->money($statistics?->paid_net),
                'unpaid_net' => $this->money($statistics?->unpaid_net),
            ],
            'history' => $history,
            'yearly_totals' => [
                'total_net' => $this->sumHistory($history, 'total_net'),
                'paid_net' => $this->sumHistory($history, 'paid_net'),
                'unpaid_net' => $this->sumHistory($history, 'unpaid_net'),
            ],
        ];
    }

    private function statisticsQuery(int $year, int $month, ?int $schoolUnitId): Builder
    {
        return Payroll::query()
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->when($schoolUnitId !== null, fn (Builder $query): Builder => $query->where('primary_unit_id', $schoolUnitId));
    }

    private function validateFilters(int $year, int $month): void
    {
        if ($year < 1 || $year > 9999 || $month < 1 || $month > 12) {
            throw ValidationException::withMessages([
                'period' => 'Periode dashboard payroll tidak valid.',
            ]);
        }
    }

    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    /** @param Collection<int,array<string,mixed>> $history */
    private function sumHistory(Collection $history, string $key): string
    {
        return $history->reduce(
            fn (string $sum, array $row): string => bcadd($sum, (string) $row[$key], 2),
            '0.00',
        );
    }
}
