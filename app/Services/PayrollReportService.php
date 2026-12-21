<?php

namespace App\Services;

use App\Enums\PayrollComponentType;
use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollReportService
{
    public const STATUS_FINAL = 'final';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ALL = 'all';

    private const IDENTITY_COLUMNS = 6;

    private const SUMMARY_COLUMNS = 3;

    private const XLSX_MAX_COLUMNS = 16384;

    /**
     * @return array{
     *   period:array{year:int,month:int,label:string,start_date:string,end_date:string},
     *   filters:array{search:string,unit_id:int|null,status:string},
     *   units:Collection<int,SchoolUnit>,
     *   payrolls:LengthAwarePaginator<int,Payroll>,
     *   rows:list<array<string,mixed>>,
     *   components:array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>},
     *   totals:array{components:array<string,string>,total_earnings:string,total_deductions:string,net_amount:string},
     *   show_status:bool
     * }
     */
    public function report(
        User $actor,
        int $year,
        int $month,
        ?int $unitId,
        ?string $search,
        string $statusFilter = self::STATUS_FINAL,
        int $perPage = 10,
        ?int $page = null,
    ): array {
        Gate::forUser($actor)->authorize('manage-payroll');

        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $statusFilter = $this->normalizedStatusFilter($statusFilter);
        $search = trim((string) $search);
        $unitId = $this->normalizedUnitId($unitId);

        $baseQuery = $this->filteredQuery($period, $unitId, $search, $statusFilter);
        $components = $this->componentColumns($period, $unitId, $search, $statusFilter);
        $this->assertSpreadsheetColumnLimit($components, $statusFilter === self::STATUS_ALL);

        $payrolls = (clone $baseQuery)->paginate($perPage, ['*'], 'page', $page)->withQueryString();
        $itemsByPayroll = $this->itemsForPayrollIds($payrolls->getCollection()->modelKeys());
        $rows = $this->rowsForPage($payrolls, $itemsByPayroll, $components, $statusFilter === self::STATUS_ALL);
        $totals = $this->totals($period, $unitId, $search, $statusFilter, $components);

        return [
            'period' => [
                'year' => $period->year,
                'month' => $period->month,
                'label' => CarbonImmutable::create($period->year, $period->month, 1, 0, 0, 0, AttendanceRecapPeriod::TIMEZONE)->translatedFormat('F Y'),
                'start_date' => $period->startDate->toDateString(),
                'end_date' => $period->endDate->toDateString(),
            ],
            'filters' => [
                'search' => $search,
                'unit_id' => $unitId,
                'status' => $statusFilter,
            ],
            'units' => SchoolUnit::query()->ordered()->get(['id', 'name']),
            'payrolls' => $payrolls,
            'rows' => $rows,
            'components' => $components,
            'totals' => $totals,
            'show_status' => $statusFilter === self::STATUS_ALL,
        ];
    }

    /**
     * @return array{
     *   period:array{year:int,month:int,label:string,start_date:string,end_date:string},
     *   components:array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>},
     *   totals:array{components:array<string,string>,total_earnings:string,total_deductions:string,net_amount:string},
     *   show_status:bool,
     *   rows:iterable<int,array<string,mixed>>
     * }
     */
    public function exportData(
        User $actor,
        int $year,
        int $month,
        ?int $unitId,
        ?string $search,
        string $statusFilter = self::STATUS_FINAL,
    ): array {
        Gate::forUser($actor)->authorize('manage-payroll');

        $period = AttendanceRecapPeriod::forMonth($year, $month);
        $statusFilter = $this->normalizedStatusFilter($statusFilter);
        $search = trim((string) $search);
        $unitId = $this->normalizedUnitId($unitId);
        $showStatus = $statusFilter === self::STATUS_ALL;

        $components = $this->componentColumns($period, $unitId, $search, $statusFilter);
        $this->assertSpreadsheetColumnLimit($components, $showStatus);
        $totals = $this->totals($period, $unitId, $search, $statusFilter, $components);

        $baseQuery = $this->filteredQuery($period, $unitId, $search, $statusFilter);

        $rows = (function () use ($baseQuery, $components, $showStatus): iterable {
            $number = 1;
            $buffer = [];

            foreach ((clone $baseQuery)->select($this->payrollSelectColumns())->cursor() as $payroll) {
                $buffer[] = $payroll;

                if (count($buffer) < 200) {
                    continue;
                }

                foreach ($this->rowsForPayrollChunk($buffer, $number, $components, $showStatus) as $row) {
                    $number++;
                    yield $row;
                }

                $buffer = [];
            }

            if ($buffer !== []) {
                foreach ($this->rowsForPayrollChunk($buffer, $number, $components, $showStatus) as $row) {
                    $number++;
                    yield $row;
                }
            }
        })();

        return [
            'period' => [
                'year' => $period->year,
                'month' => $period->month,
                'label' => CarbonImmutable::create($period->year, $period->month, 1, 0, 0, 0, AttendanceRecapPeriod::TIMEZONE)->translatedFormat('F Y'),
                'start_date' => $period->startDate->toDateString(),
                'end_date' => $period->endDate->toDateString(),
            ],
            'components' => $components,
            'totals' => $totals,
            'show_status' => $showStatus,
            'rows' => $rows,
        ];
    }

    public function normalizedStatusFilter(string $status): string
    {
        $status = strtolower(trim($status));

        if (! in_array($status, [self::STATUS_FINAL, self::STATUS_DRAFT, self::STATUS_ALL], true)) {
            throw ValidationException::withMessages([
                'status' => 'Status laporan payroll tidak valid.',
            ]);
        }

        return $status;
    }

    private function normalizedUnitId(?int $unitId): ?int
    {
        if ($unitId === null || $unitId <= 0) {
            return null;
        }

        SchoolUnit::query()->findOrFail($unitId);

        return $unitId;
    }

    private function filteredQuery(AttendanceRecapPeriod $period, ?int $unitId, string $search, string $statusFilter): Builder
    {
        return Payroll::query()
            ->leftJoin('school_units', 'school_units.id', '=', 'payrolls.primary_unit_id')
            ->select($this->payrollSelectColumns())
            ->where('payrolls.period_year', $period->year)
            ->where('payrolls.period_month', $period->month)
            ->when($unitId !== null, fn (Builder $query): Builder => $query->where('payrolls.primary_unit_id', $unitId))
            ->when($statusFilter !== self::STATUS_ALL, fn (Builder $query): Builder => $query->where('payrolls.status', $statusFilter))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('payrolls.employee_name', 'like', '%'.$search.'%')
                        ->orWhere('payrolls.employee_number', 'like', '%'.$search.'%');
                });
            })
            ->orderByRaw('CASE WHEN school_units.sort_order IS NULL THEN 1 ELSE 0 END')
            ->orderBy('school_units.sort_order')
            ->orderBy('school_units.id')
            ->orderBy('payrolls.employee_name')
            ->orderBy('payrolls.id');
    }

    /** @return list<string> */
    private function payrollSelectColumns(): array
    {
        return [
            'payrolls.id',
            'payrolls.employee_id',
            'payrolls.employee_number',
            'payrolls.employee_name',
            'payrolls.position',
            'payrolls.employee_joined_at',
            'payrolls.primary_unit_name',
            'payrolls.status',
            'payrolls.payment_status',
            'payrolls.total_earnings',
            'payrolls.total_deductions',
            'payrolls.net_amount',
            'payrolls.period_end_date',
        ];
    }

    /**
     * @return array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}
     */
    private function componentColumns(AttendanceRecapPeriod $period, ?int $unitId, string $search, string $statusFilter): array
    {
        $filteredPayrollIds = $this->filteredPayrollIdsQuery($period, $unitId, $search, $statusFilter);

        $rows = PayrollItem::query()
            ->whereIn('payroll_id', $filteredPayrollIds)
            ->selectRaw('payroll_component_id')
            ->selectRaw('component_type')
            ->selectRaw('MIN(sort_order) as sort_order')
            ->selectRaw('MAX(id) as latest_item_id')
            ->groupBy('payroll_component_id', 'component_type')
            ->orderByRaw("CASE WHEN component_type = 'earning' THEN 0 ELSE 1 END")
            ->orderBy('sort_order')
            ->orderBy('payroll_component_id')
            ->get();

        $latestNames = PayrollItem::query()
            ->whereIn('id', $rows->pluck('latest_item_id')->filter()->all())
            ->pluck('component_name', 'id');

        $components = [
            'earnings' => [],
            'deductions' => [],
        ];

        foreach ($rows as $row) {
            $type = $row->component_type instanceof PayrollComponentType
                ? $row->component_type->value
                : (string) $row->component_type;
            $key = $type.':'.(int) $row->payroll_component_id;
            $entry = [
                'key' => $key,
                'payroll_component_id' => (int) $row->payroll_component_id,
                'component_type' => $type,
                'component_name' => (string) ($latestNames[(int) $row->latest_item_id] ?? '-'),
                'sort_order' => (int) $row->sort_order,
            ];

            if ($type === 'earning') {
                $components['earnings'][] = $entry;
            } else {
                $components['deductions'][] = $entry;
            }
        }

        return $components;
    }

    private function filteredPayrollIdsQuery(AttendanceRecapPeriod $period, ?int $unitId, string $search, string $statusFilter): QueryBuilder
    {
        return DB::table('payrolls')
            ->leftJoin('school_units', 'school_units.id', '=', 'payrolls.primary_unit_id')
            ->select('payrolls.id')
            ->where('payrolls.period_year', $period->year)
            ->where('payrolls.period_month', $period->month)
            ->when($unitId !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('payrolls.primary_unit_id', $unitId))
            ->when($statusFilter !== self::STATUS_ALL, fn (QueryBuilder $query): QueryBuilder => $query->where('payrolls.status', $statusFilter))
            ->when($search !== '', function (QueryBuilder $query) use ($search): void {
                $query->where(function (QueryBuilder $inner) use ($search): void {
                    $inner->where('payrolls.employee_name', 'like', '%'.$search.'%')
                        ->orWhere('payrolls.employee_number', 'like', '%'.$search.'%');
                });
            });
    }

    /**
     * @param  list<int|string>  $payrollIds
     * @return Collection<int,Collection<int,PayrollItem>>
     */
    private function itemsForPayrollIds(array $payrollIds): Collection
    {
        if ($payrollIds === []) {
            return collect();
        }

        return PayrollItem::query()
            ->whereIn('payroll_id', $payrollIds)
            ->get(['id', 'payroll_id', 'payroll_component_id', 'component_type', 'component_name', 'amount', 'sort_order'])
            ->groupBy('payroll_id');
    }

    /**
     * @param  LengthAwarePaginator<int,Payroll>  $payrolls
     * @param  Collection<int,Collection<int,PayrollItem>>  $itemsByPayroll
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     * @return list<array<string,mixed>>
     */
    private function rowsForPage(LengthAwarePaginator $payrolls, Collection $itemsByPayroll, array $components, bool $showStatus): array
    {
        $rows = [];
        $start = (int) ($payrolls->firstItem() ?? 1);

        foreach ($payrolls->getCollection()->values() as $index => $payroll) {
            $rows[] = $this->rowFromPayroll(
                $payroll,
                $start + $index,
                $itemsByPayroll->get($payroll->id, collect()),
                $components,
                $showStatus,
            );
        }

        return $rows;
    }

    /**
     * @param  list<Payroll>  $payrolls
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     * @return list<array<string,mixed>>
     */
    private function rowsForPayrollChunk(array $payrolls, int $startNumber, array $components, bool $showStatus): array
    {
        $ids = array_map(static fn (Payroll $payroll): int => (int) $payroll->id, $payrolls);
        $itemsByPayroll = $this->itemsForPayrollIds($ids);
        $rows = [];

        foreach (array_values($payrolls) as $index => $payroll) {
            $rows[] = $this->rowFromPayroll(
                $payroll,
                $startNumber + $index,
                $itemsByPayroll->get($payroll->id, collect()),
                $components,
                $showStatus,
            );
        }

        return $rows;
    }

    /**
     * @param  Collection<int,PayrollItem>  $items
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     * @return array<string,mixed>
     */
    private function rowFromPayroll(Payroll $payroll, int $number, Collection $items, array $components, bool $showStatus): array
    {
        $amounts = [];
        foreach ($items as $item) {
            $key = (string) $item->component_type->value.':'.(int) $item->payroll_component_id;
            $amounts[$key] = bcadd($amounts[$key] ?? '0', (string) $item->amount, 2);
        }

        $componentValues = [];
        foreach ([...$components['earnings'], ...$components['deductions']] as $component) {
            $componentValues[$component['key']] = $amounts[$component['key']] ?? '0.00';
        }

        $periodEndDate = $payroll->period_end_date instanceof CarbonImmutable
            ? $payroll->period_end_date
            : CarbonImmutable::parse((string) $payroll->period_end_date);

        return [
            'number' => $number,
            'employee_name' => (string) $payroll->employee_name,
            'position' => (string) ($payroll->position ?: '-'),
            'joined_at' => $payroll->employee_joined_at?->toDateString(),
            'joined_at_label' => $payroll->employee_joined_at?->translatedFormat('d M Y') ?? '-',
            'tenure' => $this->tenureLabel($payroll->employee_joined_at, $periodEndDate),
            'unit_name' => (string) ($payroll->primary_unit_name ?: '-'),
            'status' => $payroll->status instanceof PayrollStatus ? $payroll->status->value : (string) $payroll->status,
            'status_label' => $this->statusLabel($payroll),
            'components' => $componentValues,
            'total_earnings' => (string) $payroll->total_earnings,
            'total_deductions' => (string) $payroll->total_deductions,
            'net_amount' => (string) $payroll->net_amount,
        ];
    }

    private function statusLabel(Payroll $payroll): string
    {
        $status = $payroll->status instanceof PayrollStatus ? $payroll->status : PayrollStatus::tryFrom((string) $payroll->status);
        $payment = $payroll->payment_status?->value ?? (string) $payroll->payment_status;

        return match ($status) {
            PayrollStatus::Draft => 'Draft',
            PayrollStatus::Final => $payment === 'paid' ? 'Final (Dibayar)' : 'Final (Belum Dibayar)',
            default => '-',
        };
    }

    private function tenureLabel(mixed $joinedAt, CarbonImmutable $periodEndDate): string
    {
        if (! $joinedAt) {
            return '-';
        }

        $start = $joinedAt instanceof CarbonImmutable ? $joinedAt->startOfMonth() : CarbonImmutable::parse((string) $joinedAt)->startOfMonth();
        $end = $periodEndDate->startOfMonth();

        if ($start->greaterThan($end)) {
            return '0 bulan';
        }

        $months = ($start->diffInMonths($end));
        $years = intdiv($months, 12);
        $remainingMonths = $months % 12;

        $parts = [];
        if ($years > 0) {
            $parts[] = $years.' tahun';
        }
        if ($remainingMonths > 0 || $years === 0) {
            $parts[] = $remainingMonths.' bulan';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     * @return array{components:array<string,string>,total_earnings:string,total_deductions:string,net_amount:string}
     */
    private function totals(AttendanceRecapPeriod $period, ?int $unitId, string $search, string $statusFilter, array $components): array
    {
        $filteredPayrollIds = $this->filteredPayrollIdsQuery($period, $unitId, $search, $statusFilter);

        $summary = DB::table('payrolls')
            ->leftJoin('school_units', 'school_units.id', '=', 'payrolls.primary_unit_id')
            ->where('payrolls.period_year', $period->year)
            ->where('payrolls.period_month', $period->month)
            ->when($unitId !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('payrolls.primary_unit_id', $unitId))
            ->when($statusFilter !== self::STATUS_ALL, fn (QueryBuilder $query): QueryBuilder => $query->where('payrolls.status', $statusFilter))
            ->when($search !== '', function (QueryBuilder $query) use ($search): void {
                $query->where(function (QueryBuilder $inner) use ($search): void {
                    $inner->where('payrolls.employee_name', 'like', '%'.$search.'%')
                        ->orWhere('payrolls.employee_number', 'like', '%'.$search.'%');
                });
            })
            ->selectRaw('COALESCE(SUM(payrolls.total_earnings), 0) as total_earnings')
            ->selectRaw('COALESCE(SUM(payrolls.total_deductions), 0) as total_deductions')
            ->selectRaw('COALESCE(SUM(payrolls.net_amount), 0) as net_amount')
            ->first();

        $componentTotals = [];
        $allComponents = [...$components['earnings'], ...$components['deductions']];

        if ($allComponents !== []) {
            $rows = PayrollItem::query()
                ->whereIn('payroll_id', $filteredPayrollIds)
                ->selectRaw('payroll_component_id')
                ->selectRaw('component_type')
                ->selectRaw('COALESCE(SUM(amount), 0) as total_amount')
                ->groupBy('payroll_component_id', 'component_type')
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $type = $row->component_type instanceof PayrollComponentType
                    ? $row->component_type->value
                    : (string) $row->component_type;
                $map[$type.':'.(int) $row->payroll_component_id] = $this->moneyString($row->total_amount);
            }

            foreach ($allComponents as $component) {
                $componentTotals[$component['key']] = $map[$component['key']] ?? '0.00';
            }
        }

        return [
            'components' => $componentTotals,
            'total_earnings' => $this->moneyString($summary->total_earnings ?? 0),
            'total_deductions' => $this->moneyString($summary->total_deductions ?? 0),
            'net_amount' => $this->moneyString($summary->net_amount ?? 0),
        ];
    }

    /**
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     */
    private function assertSpreadsheetColumnLimit(array $components, bool $showStatus): void
    {
        $statusColumn = $showStatus ? 1 : 0;
        $count = self::IDENTITY_COLUMNS + $statusColumn + count($components['earnings']) + 1 + count($components['deductions']) + 1 + 1;

        if ($count > self::XLSX_MAX_COLUMNS) {
            throw ValidationException::withMessages([
                'export' => 'Jumlah kolom laporan melebihi batas maksimum Excel (16.384 kolom). Persempit filter periode atau unit.',
            ]);
        }
    }

    private function moneyString(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
