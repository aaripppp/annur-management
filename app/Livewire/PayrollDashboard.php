<?php

namespace App\Livewire;

use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\PayrollDashboardService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class PayrollDashboard extends Component
{
    public int $month;

    public int $year;

    public string $unitFilter = '';

    public function mount(): void
    {
        $this->authorize('manage-payroll');
        $today = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE);
        $this->month = $today->month;
        $this->year = $today->year;
    }

    public function render(PayrollDashboardService $service): View
    {
        $this->authorize('manage-payroll');
        $period = AttendanceRecapPeriod::forMonth($this->normalizedYear(), $this->normalizedMonth());
        $dashboard = $service->dashboard(
            $this->actor(),
            $period->year,
            $period->month,
            $this->normalizedUnitId(),
        );
        $history = $dashboard['history']->map(fn (array $row): array => [
            ...$row,
            'period_label' => CarbonImmutable::create(
                $this->normalizedYear(),
                $row['month'],
                1,
                timezone: AttendanceRecapPeriod::TIMEZONE,
            )->locale('id')->translatedFormat('F Y'),
        ]);
        $currentYear = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->year;

        return view('livewire.payroll-dashboard', [
            'statistics' => $dashboard['statistics'],
            'history' => $history,
            'yearlyTotals' => $dashboard['yearly_totals'],
            'months' => $this->months(),
            'years' => range($currentYear + 1, $currentYear - 5),
            'schoolUnits' => SchoolUnit::query()->ordered()->get(['id', 'code', 'name']),
            'periodLabel' => $period->startDate->locale('id')->translatedFormat('d F Y')
                .' - '.$period->endDate->locale('id')->translatedFormat('d F Y'),
            'monthLabel' => CarbonImmutable::create(
                $period->year,
                $period->month,
                1,
                timezone: AttendanceRecapPeriod::TIMEZONE,
            )->locale('id')->translatedFormat('F Y'),
        ]);
    }

    public function formatMoney(mixed $value): string
    {
        $value = bcadd((string) ($value ?? '0'), '0', 2);
        $isNegative = str_starts_with($value, '-');
        $absolute = $isNegative ? substr($value, 1) : $value;
        [$integer] = array_pad(explode('.', $absolute, 2), 2, '00');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);

        return ($isNegative ? '-' : '').'Rp'.$grouped;
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function normalizedMonth(): int
    {
        return min(max($this->month, 1), 12);
    }

    private function normalizedYear(): int
    {
        return min(max($this->year, 1), 9999);
    }

    private function normalizedUnitId(): ?int
    {
        if ($this->unitFilter === '' || ! ctype_digit($this->unitFilter)) {
            return null;
        }

        return (int) $this->unitFilter;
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
}
