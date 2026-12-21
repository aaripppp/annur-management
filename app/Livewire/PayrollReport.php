<?php

namespace App\Livewire;

use App\Models\SchoolUnit;
use App\Services\PayrollReportService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PayrollReport extends Component
{
    use WithPagination;

    public int $month;

    public int $year;

    public string $unitFilter = '';

    public string $statusFilter = PayrollReportService::STATUS_FINAL;

    public string $search = '';

    public function mount(): void
    {
        $this->authorize('manage-payroll');

        $now = CarbonImmutable::now('Asia/Jakarta');
        $this->month = (int) $now->month;
        $this->year = (int) $now->year;
    }

    public function updatedSearch(): void
    {
        $this->resetPageForFilter();
    }

    public function updatedMonth(): void
    {
        $this->resetPageForFilter();
    }

    public function updatedYear(): void
    {
        $this->resetPageForFilter();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetPageForFilter();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPageForFilter();
    }

    public function render(PayrollReportService $service): View
    {
        $this->authorize('manage-payroll');

        $report = $service->report(
            Auth::user(),
            $this->normalizedYear(),
            $this->normalizedMonth(),
            $this->normalizedUnitId(),
            $this->search,
            $this->normalizedStatusFilter(),
            perPage: 15,
            page: $this->getPage(),
        );

        return view('livewire.payroll-report', [
            'rows' => $report['rows'],
            'payrolls' => $report['payrolls'],
            'units' => $report['units'],
            'components' => $report['components'],
            'totals' => $report['totals'],
            'showStatus' => $report['show_status'],
            'monthOptions' => $this->monthOptions(),
            'yearOptions' => $this->yearOptions(),
            'selectedPeriodLabel' => $report['period']['label'],
            'startRowNumber' => $report['payrolls']->firstItem() ?? 0,
        ]);
    }

    public function exportUrl(PayrollReportService $service): string
    {
        $this->authorize('manage-payroll');
        $service->normalizedStatusFilter($this->normalizedStatusFilter());

        return route('payroll-report.export', [
            'period' => sprintf('%04d-%02d', $this->normalizedYear(), $this->normalizedMonth()),
            'unit' => $this->normalizedUnitId(),
            'search' => trim($this->search) !== '' ? trim($this->search) : null,
            'status' => $this->normalizedStatusFilter(),
        ]);
    }

    /** @return array<int,string> */
    private function monthOptions(): array
    {
        $options = [];

        for ($month = 1; $month <= 12; $month++) {
            $options[$month] = CarbonImmutable::create(2026, $month, 1, 0, 0, 0, 'Asia/Jakarta')->translatedFormat('F');
        }

        return $options;
    }

    /** @return list<int> */
    private function yearOptions(): array
    {
        $currentYear = (int) CarbonImmutable::now('Asia/Jakarta')->year;
        $start = min($currentYear, $this->normalizedYear()) - 2;
        $end = max($currentYear, $this->normalizedYear()) + 2;

        return range($start, $end);
    }

    private function normalizedMonth(): int
    {
        return min(max($this->month, 1), 12);
    }

    private function normalizedYear(): int
    {
        return min(max($this->year, 2000), 9999);
    }

    private function normalizedUnitId(): ?int
    {
        if ($this->unitFilter === '' || ! ctype_digit($this->unitFilter)) {
            return null;
        }

        $id = (int) $this->unitFilter;

        return SchoolUnit::query()->whereKey($id)->exists() ? $id : null;
    }

    private function normalizedStatusFilter(): string
    {
        return in_array($this->statusFilter, [
            PayrollReportService::STATUS_FINAL,
            PayrollReportService::STATUS_DRAFT,
            PayrollReportService::STATUS_ALL,
        ], true)
            ? $this->statusFilter
            : PayrollReportService::STATUS_FINAL;
    }

    private function resetPageForFilter(): void
    {
        $this->authorize('manage-payroll');
        $this->resetPage();
    }
}
