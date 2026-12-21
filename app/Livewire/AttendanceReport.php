<?php

namespace App\Livewire;

use App\Enums\EmploymentType;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Laporan Absensi Pegawai - Annur Management')]
class AttendanceReport extends Component
{
    public string $periodMonth = '';

    public string $unitFilter = '';

    public string $employmentTypeFilter = '';

    public string $search = '';

    public int $generalPage = 1;

    public int $securityPage = 1;

    public function mount(AttendanceRecapService $service): void
    {
        $actor = $this->actor();
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->periodMonth = CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->format('Y-m');

        if ($actor->isTuUnit()) {
            $this->unitFilter = (string) $service->availableUnits($actor)[0]['id'];
        }
    }

    public function previousPeriod(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('periodMonth', ['periodMonth' => ['required', 'date_format:Y-m']]);
        $this->periodMonth = CarbonImmutable::createFromFormat('!Y-m', $this->periodMonth, AttendanceRecapPeriod::TIMEZONE)
            ->subMonthNoOverflow()
            ->format('Y-m');
        $this->resetReportPages();
    }

    public function nextPeriod(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('periodMonth', ['periodMonth' => ['required', 'date_format:Y-m']]);
        $this->periodMonth = CarbonImmutable::createFromFormat('!Y-m', $this->periodMonth, AttendanceRecapPeriod::TIMEZONE)
            ->addMonthNoOverflow()
            ->format('Y-m');
        $this->resetReportPages();
    }

    public function updatedPeriodMonth(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('periodMonth', $this->filterRules());
        $this->resetReportPages();
    }

    public function updatedUnitFilter(AttendanceRecapService $service): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('unitFilter', $this->filterRules());
        $actor = $this->actor();
        $this->assertUnitFilterAllowed($actor, $service->availableUnits($actor));
        $this->resetReportPages();
    }

    public function updatedEmploymentTypeFilter(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('employmentTypeFilter', $this->filterRules());
        $this->resetReportPages();
    }

    public function updatedSearch(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('search', $this->filterRules());
        $this->resetReportPages();
    }

    public function updatedGeneralPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('generalPage', ['generalPage' => ['required', 'integer', 'min:1']]);
    }

    public function updatedSecurityPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->validateOnly('securityPage', ['securityPage' => ['required', 'integer', 'min:1']]);
    }

    public function previousGeneralPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->generalPage = max(1, $this->generalPage - 1);
    }

    public function nextGeneralPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->generalPage++;
    }

    public function previousSecurityPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->securityPage = max(1, $this->securityPage - 1);
    }

    public function nextSecurityPage(): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->securityPage++;
    }

    public function render(AttendanceRecapService $service): View
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $actor = $this->actor();
        $unitOptions = $service->availableUnits($actor);
        $filters = $this->normalizedFilters($actor, $unitOptions);
        $generalReport = $service->reportForCategory(
            actor: $actor,
            year: $filters['year'],
            month: $filters['month'],
            category: AttendanceRecapService::EXPORT_CATEGORY_GENERAL,
            schoolUnitId: $filters['unitId'],
            search: $filters['search'],
            employmentType: $filters['employmentType'],
            perPage: 15,
            page: $this->generalPage,
        );
        $securityReport = $service->reportForCategory(
            actor: $actor,
            year: $filters['year'],
            month: $filters['month'],
            category: AttendanceRecapService::EXPORT_CATEGORY_SECURITY,
            schoolUnitId: $filters['unitId'],
            search: $filters['search'],
            employmentType: $filters['employmentType'],
            perPage: 15,
            page: $this->securityPage,
        );

        $activeFilters = array_filter([
            'period' => sprintf('%04d-%02d', $filters['year'], $filters['month']),
            'unit' => $filters['unitId'],
            'employment_type' => $filters['employmentType']?->value,
            'search' => $filters['search'],
        ], static fn (mixed $value): bool => filled($value));

        return view('livewire.attendance-report', [
            'period' => $generalReport['period'],
            'generalReport' => $generalReport,
            'securityReport' => $securityReport,
            'unitOptions' => $unitOptions,
            'employmentTypeOptions' => EmploymentType::options(),
            'isTuUnit' => $actor->isTuUnit(),
            'exportUrl' => route('attendance-report.export', $activeFilters),
            'pdfUrl' => route('attendance-report.pdf', $activeFilters),
        ]);
    }

    /**
     * @param  list<array{id:int,code:string,name:string}>  $unitOptions
     * @return array{year:int,month:int,unitId:?int,search:string,employmentType:?EmploymentType}
     */
    private function normalizedFilters(User $actor, array $unitOptions): array
    {
        $periodMonth = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->periodMonth) === 1
            ? $this->periodMonth
            : CarbonImmutable::now(AttendanceRecapPeriod::TIMEZONE)->format('Y-m');
        [$year, $month] = array_map('intval', explode('-', $periodMonth));
        $unitId = filled($this->unitFilter) ? (int) $this->unitFilter : null;
        $this->assertUnitFilterAllowed($actor, $unitOptions);

        return [
            'year' => $year,
            'month' => $month,
            'unitId' => $unitId,
            'search' => trim($this->search),
            'employmentType' => filled($this->employmentTypeFilter)
                ? EmploymentType::tryFrom($this->employmentTypeFilter)
                : null,
        ];
    }

    /** @return array<string,list<mixed>> */
    private function filterRules(): array
    {
        return [
            'periodMonth' => ['required', 'date_format:Y-m'],
            'unitFilter' => ['nullable', 'integer', 'exists:school_units,id'],
            'employmentTypeFilter' => ['nullable', Rule::enum(EmploymentType::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @param list<array{id:int,code:string,name:string}> $unitOptions */
    private function assertUnitFilterAllowed(User $actor, array $unitOptions): void
    {
        if (! $actor->isTuUnit()) {
            return;
        }

        $unitId = filled($this->unitFilter) ? (int) $this->unitFilter : null;
        $allowedUnitIds = collect($unitOptions)->pluck('id')->map(fn (mixed $id): int => (int) $id);
        abort_unless($unitId !== null && $allowedUnitIds->contains($unitId), 403);
    }

    private function resetReportPages(): void
    {
        $this->generalPage = 1;
        $this->securityPage = 1;
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
