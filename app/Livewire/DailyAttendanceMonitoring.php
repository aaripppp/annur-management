<?php

namespace App\Livewire;

use App\Models\User;
use App\Services\DailyAttendanceMonitoringService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class DailyAttendanceMonitoring extends Component
{
    use WithPagination;

    public string $monitoringDate = '';

    public string $unitFilter = '';

    public string $search = '';

    public string $attendanceTab = 'checked_in';

    public bool $isDetailOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $detail = [];

    public function mount(DailyAttendanceMonitoringService $service): void
    {
        $actor = $this->actor();
        $this->authorize(DailyAttendanceMonitoringService::ABILITY);
        $this->monitoringDate = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->toDateString();

        if ($actor->isTuUnit()) {
            $this->unitFilter = (string) $service->availableUnits($actor)[0]['id'];
        }
    }

    public function updatedMonitoringDate(): void
    {
        $this->resetMonitoringState();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetMonitoringState();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedAttendanceTab(): void
    {
        $this->resetMonitoringState();
    }

    /**
     * Trigger a fresh Livewire render so the report is read again from the
     * database without resetting filters, search, pagination, or detail state.
     */
    public function refreshData(): void
    {
        //
    }

    public function openDetail(int $employeeId, DailyAttendanceMonitoringService $service): void
    {
        $this->authorize(DailyAttendanceMonitoringService::ABILITY);
        $filters = $this->validatedFilters();
        $report = $service->daily($this->actor(), $filters['monitoringDate'], $filters['unitId']);
        $row = collect($report['employees'])->firstWhere('employee.id', $employeeId);

        abort_unless(is_array($row), 404);

        $rowSessions = $row['sessions'] ?? null;
        abort_unless(is_array($rowSessions), 404);
        $sessions = [];

        foreach ($rowSessions as $session) {
            abort_unless(is_array($session), 404);
            $attendanceId = $session['id'] ?? null;
            abort_unless(is_int($attendanceId), 404);

            $sessions[] = $service->sessionDetail($this->actor(), $attendanceId)['session'];
        }

        $this->detail = [
            'employee' => $row['employee'],
            'primary_unit' => $row['primary_unit'],
            'work_date' => $row['work_date'],
            'mode' => $row['mode'],
            'status' => $row['status'],
            'presence_status' => $row['presence_status'],
            'is_late' => $row['is_late'],
            'schedule' => $row['schedule'],
            'sessions' => $sessions,
            'daily_decision' => $row['daily_decision'],
            'session_corrections' => $row['session_corrections'],
            'has_administrative_correction' => $row['has_administrative_correction'],
        ];
        $this->isDetailOpen = true;
    }

    public function closeDetail(): void
    {
        $this->isDetailOpen = false;
        $this->detail = [];
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(DailyAttendanceMonitoringService $service): View
    {
        $this->authorize(DailyAttendanceMonitoringService::ABILITY);
        $filters = $this->validatedFilters();
        $actor = $this->actor();
        $report = $service->daily($actor, $filters['monitoringDate'], $filters['unitId']);
        $employees = collect($report['employees'])
            ->filter(fn (array $row): bool => (bool) ($row['is_checked_in'] ?? false) === ($filters['attendanceTab'] === 'checked_in'));

        if ($filters['search'] !== '') {
            $needle = Str::lower($filters['search']);
            $employees = $employees->filter(function (array $row) use ($needle): bool {
                $name = Str::lower((string) data_get($row, 'employee.name', ''));
                $employeeNumber = Str::lower((string) data_get($row, 'employee.employee_number', ''));

                return Str::contains($name, $needle) || Str::contains($employeeNumber, $needle);
            })->values();
        }

        $employees = $employees
            ->sort(fn (array $first, array $second): int => $this->compareEmployees($first, $second, $filters['attendanceTab']))
            ->values();

        return view('livewire.daily-attendance-monitoring', [
            'report' => $report,
            'employees' => $this->paginate($employees),
            'unitOptions' => $service->availableUnits($actor),
            'isTuUnit' => $actor->isTuUnit(),
        ]);
    }

    /** @return array{monitoringDate:string,unitId:?int,search:string,attendanceTab:string} */
    private function validatedFilters(): array
    {
        $validated = $this->validate([
            'monitoringDate' => ['required', 'date_format:Y-m-d'],
            'unitFilter' => ['nullable', 'integer', 'exists:school_units,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'attendanceTab' => ['required', 'in:checked_in,not_checked_in'],
        ]);

        return [
            'monitoringDate' => $validated['monitoringDate'],
            'unitId' => filled($validated['unitFilter'] ?? null) ? (int) $validated['unitFilter'] : null,
            'search' => trim((string) ($validated['search'] ?? '')),
            'attendanceTab' => $validated['attendanceTab'],
        ];
    }

    /** @param array<string,mixed> $first
     * @param  array<string,mixed>  $second
     */
    private function compareEmployees(array $first, array $second, string $attendanceTab): int
    {
        if ($attendanceTab === 'checked_in') {
            $latestComparison = $this->latestCheckInTimestamp($second) <=> $this->latestCheckInTimestamp($first);

            if ($latestComparison !== 0) {
                return $latestComparison;
            }
        }

        $nameComparison = strcmp(
            Str::lower((string) data_get($first, 'employee.name', '')),
            Str::lower((string) data_get($second, 'employee.name', '')),
        );

        return $nameComparison !== 0
            ? $nameComparison
            : ((int) data_get($first, 'employee.id', 0) <=> (int) data_get($second, 'employee.id', 0));
    }

    /** @param array<string,mixed> $row */
    private function latestCheckInTimestamp(array $row): int
    {
        $sessions = $row['sessions'] ?? [];

        if (! is_array($sessions)) {
            return 0;
        }

        $latestTimestamp = 0;

        foreach ($sessions as $session) {
            if (! is_array($session) || ! is_string($session['check_in_at'] ?? null)) {
                continue;
            }

            $latestTimestamp = max(
                $latestTimestamp,
                CarbonImmutable::parse($session['check_in_at'])->getTimestamp(),
            );
        }

        return $latestTimestamp;
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $employees
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    private function paginate(Collection $employees): LengthAwarePaginator
    {
        $perPage = 25;
        $page = max(1, $this->getPage());

        return new LengthAwarePaginator(
            $employees->forPage($page, $perPage)->values(),
            $employees->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'pageName' => 'page',
            ],
        );
    }

    private function resetMonitoringState(): void
    {
        $this->resetPage();
        $this->closeDetail();
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
