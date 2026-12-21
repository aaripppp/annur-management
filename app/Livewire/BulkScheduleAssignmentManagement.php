<?php

namespace App\Livewire;

use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\BulkScheduleAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class BulkScheduleAssignmentManagement extends Component
{
    use WithPagination;

    public int $step = 1;

    public string $scheduleTemplateId = '';

    public string $search = '';

    public string $unitFilter = '';

    public string $employmentTypeFilter = '';

    public string $positionFilter = '';

    public string $statusFilter = 'active';

    /** @var list<int> */
    public array $selectedEmployeeIds = [];

    public string $effectiveFrom = '';

    public string $effectiveUntil = '';

    public string $reason = '';

    /** @var array<string, mixed> */
    #[Locked]
    public array $preview = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $applicationResult = [];

    public bool $isConfirmationOpen = false;

    #[Locked]
    public ?string $confirmationToken = null;

    #[Locked]
    public string $confirmationAction = '';

    /** @var array<string, mixed> */
    #[Locked]
    public array $confirmationSummary = [];

    public function mount(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->effectiveFrom = CarbonImmutable::now(config('app.timezone'))->addDay()->toDateString();
    }

    public function updatedSearch(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedEmploymentTypeFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedPositionFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedEffectiveFrom(): void
    {
        $this->authorizeManage();
        $this->invalidatePreview();
    }

    public function updatedEffectiveUntil(): void
    {
        $this->authorizeManage();
        $this->invalidatePreview();
    }

    public function updatedReason(): void
    {
        $this->authorizeManage();
        $this->invalidatePreview();
    }

    public function updatedSelectedEmployeeIds(): void
    {
        $this->authorizeManage();
        $this->selectedEmployeeIds = $this->normalizeSelectedEmployeeIds($this->selectedEmployeeIds);
        $this->invalidatePreview();
        $this->resetValidation('selectedEmployeeIds');
    }

    public function selectTemplate(int $scheduleTemplateId): void
    {
        $this->authorizeManage();
        $template = ScheduleTemplate::query()->eligibleForApplication()->findOrFail($scheduleTemplateId);
        $this->authorize('view', $template);
        $this->scheduleTemplateId = (string) $template->id;
        $this->selectedEmployeeIds = [];
        $this->step = 2;
        $this->applicationResult = [];
        $this->invalidatePreview();
        $this->resetValidation();
    }

    public function goToStep(int $step): void
    {
        $this->authorizeManage();

        if ($step < 1 || $step > 4 || $step > $this->step) {
            abort(404);
        }

        if ($step === 1) {
            $this->scheduleTemplateId = '';
            $this->selectedEmployeeIds = [];
        }

        $this->step = $step;
        $this->applicationResult = [];
        $this->invalidatePreview();
        $this->resetValidation();
    }

    public function continueToPeriod(): void
    {
        $this->authorizeManage();
        $this->assertTemplateSelected();
        $this->selectedEmployeeIds = $this->validateSelectedEmployeeIds();

        $this->step = 3;
        $this->invalidatePreview();
        $this->resetValidation();
    }

    public function toggleEmployee(int $employeeId): void
    {
        $this->authorizeManage();
        Employee::query()->findOrFail($employeeId);

        $selectedEmployeeIds = $this->normalizeSelectedEmployeeIds($this->selectedEmployeeIds);

        if (in_array($employeeId, $selectedEmployeeIds, true)) {
            $this->selectedEmployeeIds = array_values(array_diff($selectedEmployeeIds, [$employeeId]));
        } else {
            if (count($selectedEmployeeIds) >= BulkScheduleAssignmentService::MAX_EMPLOYEES) {
                throw ValidationException::withMessages([
                    'selectedEmployeeIds' => 'Maksimal 50 pegawai dapat diterapkan dalam satu proses.',
                ]);
            }

            $this->selectedEmployeeIds = $selectedEmployeeIds;
            $this->selectedEmployeeIds[] = $employeeId;
            sort($this->selectedEmployeeIds);
        }

        $this->invalidatePreview();
    }

    public function selectCurrentPage(): void
    {
        $this->authorizeManage();
        $pageIds = $this->employeeQuery()
            ->paginate(10, page: $this->getPage('employeePage'), pageName: 'employeePage')
            ->getCollection()
            ->pluck('id')
            ->map(fn (int $id): int => $id)
            ->all();
        $selected = collect($this->selectedEmployeeIds)
            ->merge($pageIds)
            ->unique()
            ->sort()
            ->values();

        if ($selected->count() > BulkScheduleAssignmentService::MAX_EMPLOYEES) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilihan halaman ini melewati batas maksimal 50 pegawai.',
            ]);
        }

        $this->selectedEmployeeIds = $selected->all();
        $this->invalidatePreview();
    }

    public function clearSelection(): void
    {
        $this->authorizeManage();
        $this->selectedEmployeeIds = [];
        $this->invalidatePreview();
    }

    public function previewAssignment(BulkScheduleAssignmentService $service): void
    {
        $this->authorizeManage();
        $validated = $this->validatedRequest();
        $this->preview = $this->decoratePreview($service->preview(
            (int) $validated['scheduleTemplateId'],
            $this->selectedEmployeeIds,
            $validated['effectiveFrom'],
            $validated['effectiveUntil'] ?: null,
            $validated['reason'],
            auth()->id(),
        ));
        $this->step = 4;
        $this->applicationResult = [];
        $this->invalidateConfirmation();
    }

    public function requestApply(BulkScheduleAssignmentService $service): void
    {
        $this->authorizeManage();
        $validated = $this->validatedRequest();
        $freshPreview = $this->decoratePreview($service->preview(
            (int) $validated['scheduleTemplateId'],
            $this->selectedEmployeeIds,
            $validated['effectiveFrom'],
            $validated['effectiveUntil'] ?: null,
            $validated['reason'],
            auth()->id(),
        ));
        $this->preview = $freshPreview;

        if (! $freshPreview['can_apply']) {
            throw ValidationException::withMessages([
                'employees' => 'Masih ada pegawai yang perlu diperbaiki. Perbaiki datanya atau keluarkan pegawai tersebut dari pilihan.',
            ]);
        }

        $this->confirmationSummary = [
            'title' => 'Terapkan Template Jadwal?',
            'template' => $freshPreview['template']['name'],
            'employee_count' => count($freshPreview['employee_ids']),
            'period' => $this->periodLabel($freshPreview['effective_from'], $freshPreview['effective_until']),
            'reason' => $freshPreview['reason'],
            'operation' => 'Membuat penetapan jadwal pertama untuk seluruh pegawai terpilih.',
        ];
        $this->issueConfirmation($this->assignmentFingerprint($freshPreview));
    }

    public function confirmApply(BulkScheduleAssignmentService $service): void
    {
        $this->authorizeManage();

        if ($this->confirmationToken === null || $this->confirmationAction !== 'apply') {
            throw ValidationException::withMessages([
                'confirmation' => 'Konfirmasi sudah digunakan atau tidak tersedia.',
            ]);
        }

        $validated = $this->validatedRequest();
        $freshPreview = $service->preview(
            (int) $validated['scheduleTemplateId'],
            $this->selectedEmployeeIds,
            $validated['effectiveFrom'],
            $validated['effectiveUntil'] ?: null,
            $validated['reason'],
            auth()->id(),
        );

        if (! $freshPreview['can_apply']) {
            $this->invalidateConfirmation();
            $this->preview = $this->decoratePreview($freshPreview);

            throw ValidationException::withMessages([
                'employees' => 'Kondisi pegawai berubah setelah pratinjau. Silakan periksa ulang.',
            ]);
        }

        $this->consumeConfirmation($this->assignmentFingerprint($freshPreview));
        $this->applicationResult = $service->apply(
            (int) $validated['scheduleTemplateId'],
            $freshPreview['template']['version'],
            $this->selectedEmployeeIds,
            $validated['effectiveFrom'],
            $validated['effectiveUntil'] ?: null,
            $validated['reason'],
            auth()->id(),
        );
        $this->preview = $this->decoratePreview($freshPreview);
        session()->flash('success', 'Template Jadwal berhasil diterapkan kepada '.$this->applicationResult['employee_count'].' pegawai.');
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function cancelConfirmation(): void
    {
        $this->authorizeManage();
        $this->invalidateConfirmation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(): View
    {
        $this->authorizeManage();
        $employees = $this->employeeQuery()->paginate(10, pageName: 'employeePage');
        $templates = ScheduleTemplate::query()
            ->with([
                'schoolUnit:id,code,name',
                'days.workShift:id,code,name,start_time,end_time,ends_next_day',
                'days.schoolUnit:id,code,name',
            ])
            ->eligibleForApplication()
            ->orderBy('name')
            ->get();

        return view('livewire.bulk-schedule-assignment-management', [
            'employees' => $employees,
            'templates' => $templates,
            'schoolUnits' => SchoolUnit::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'employmentTypes' => EmploymentType::options(),
            'weekdayLabels' => self::weekdayLabels(),
        ]);
    }

    /** @return Builder<Employee> */
    private function employeeQuery(): Builder
    {
        $referenceDate = $this->safeReferenceDate();

        return Employee::query()
            ->with(['unitAssignments' => function ($query) use ($referenceDate): void {
                $query
                    ->with('schoolUnit:id,code,name')
                    ->whereDate('effective_from', '<=', $referenceDate)
                    ->where(function (Builder $periodQuery) use ($referenceDate): void {
                        $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $referenceDate);
                    })
                    ->orderByDesc('is_primary');
            }])
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('employee_number', 'like', '%'.$this->search.'%');
                });
            })
            ->when($this->employmentTypeFilter !== '', fn (Builder $query): Builder => $query->where('employment_type', $this->employmentTypeFilter))
            ->when($this->positionFilter !== '', fn (Builder $query): Builder => $query->where('position', 'like', '%'.$this->positionFilter.'%'))
            ->when($this->statusFilter === 'active', fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($this->statusFilter === 'inactive', fn (Builder $query): Builder => $query->where('is_active', false))
            ->when($this->unitFilter !== '', function (Builder $query) use ($referenceDate): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($referenceDate): void {
                    $assignmentQuery
                        ->where('school_unit_id', $this->unitFilter)
                        ->whereDate('effective_from', '<=', $referenceDate)
                        ->where(function (Builder $periodQuery) use ($referenceDate): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $referenceDate);
                        });
                });
            })
            ->orderBy('name')
            ->orderBy('id');
    }

    /** @return array<string, mixed> */
    private function validatedRequest(): array
    {
        return $this->validate([
            'scheduleTemplateId' => ['required', 'integer', Rule::exists('schedule_templates', 'id')->where('is_active', true)],
            'selectedEmployeeIds' => ['required', 'array', 'min:1', 'max:'.BulkScheduleAssignmentService::MAX_EMPLOYEES],
            'selectedEmployeeIds.*' => ['required', 'integer', 'distinct'],
            'effectiveFrom' => ['required', 'date_format:Y-m-d'],
            'effectiveUntil' => ['nullable', 'date_format:Y-m-d', 'after:effectiveFrom'],
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'scheduleTemplateId.required' => 'Pilih Template Jadwal.',
            'scheduleTemplateId.exists' => 'Template tidak aktif atau tidak tersedia.',
            'selectedEmployeeIds.required' => 'Pilih minimal satu pegawai.',
            'selectedEmployeeIds.max' => 'Maksimal 50 pegawai dapat diterapkan dalam satu proses.',
            'effectiveFrom.required' => 'Tanggal mulai berlaku wajib diisi.',
            'effectiveUntil.after' => 'Tanggal berakhir harus setelah tanggal mulai.',
            'reason.required' => 'Alasan penerapan wajib diisi.',
        ]);
    }

    private function assertTemplateSelected(): void
    {
        $this->validateOnly('scheduleTemplateId', [
            'scheduleTemplateId' => ['required', 'integer', Rule::exists('schedule_templates', 'id')->where('is_active', true)],
        ], [
            'scheduleTemplateId.required' => 'Pilih Template Jadwal.',
            'scheduleTemplateId.exists' => 'Template tidak aktif atau tidak tersedia.',
        ]);
    }

    /** @return list<int> */
    private function validateSelectedEmployeeIds(): array
    {
        $employeeIds = $this->normalizeSelectedEmployeeIds($this->selectedEmployeeIds);

        if ($employeeIds === []) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilih minimal satu pegawai sebelum melanjutkan.',
            ]);
        }

        if (Employee::query()->whereKey($employeeIds)->count() !== count($employeeIds)) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilihan pegawai tidak valid atau sudah tidak tersedia.',
            ]);
        }

        return $employeeIds;
    }

    /**
     * @param  array<int, mixed>  $employeeIds
     * @return list<int>
     */
    private function normalizeSelectedEmployeeIds(array $employeeIds): array
    {
        if (collect($employeeIds)->contains(fn (mixed $employeeId): bool => ! is_int($employeeId)
            && ! (is_string($employeeId) && ctype_digit($employeeId)))) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Pilihan pegawai mengandung ID yang tidak valid.',
            ]);
        }

        $normalizedEmployeeIds = collect($employeeIds)
            ->map(fn (int|string $employeeId): int => (int) $employeeId)
            ->filter(fn (int $employeeId): bool => $employeeId > 0)
            ->unique()
            ->sort()
            ->values();

        if ($normalizedEmployeeIds->count() > BulkScheduleAssignmentService::MAX_EMPLOYEES) {
            throw ValidationException::withMessages([
                'selectedEmployeeIds' => 'Maksimal 50 pegawai dapat diterapkan dalam satu proses.',
            ]);
        }

        return $normalizedEmployeeIds->all();
    }

    /** @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function decoratePreview(array $preview): array
    {
        $shiftIds = collect($preview['pattern'])->pluck('work_shift_id')->filter()->unique();
        $unitIds = collect($preview['pattern'])->pluck('school_unit_id')->filter()->unique();
        $shifts = WorkShift::query()->whereKey($shiftIds)->get()->keyBy('id');
        $units = SchoolUnit::query()->whereKey($unitIds)->get()->keyBy('id');
        $preview['pattern_details'] = collect($preview['pattern'])->map(function (array $day) use ($shifts, $units): array {
            $shift = $day['work_shift_id'] === null ? null : $shifts->get($day['work_shift_id']);
            $unit = $day['school_unit_id'] === null ? null : $units->get($day['school_unit_id']);

            return [
                'day' => self::weekdayLabels()[$day['weekday']],
                'is_working_day' => $day['is_working_day'],
                'unit' => $unit === null ? 'Global' : $unit->code,
                'shift' => $shift === null ? 'Libur' : $shift->code.' — '.$shift->name,
                'time' => $shift === null
                    ? 'Tidak ada jam kerja'
                    : substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : ''),
            ];
        })->all();
        $preview['employees'] = collect($preview['employees'])
            ->map(fn (array $employee): array => $this->presentEmployeeStatus($employee))
            ->all();

        return $preview;
    }

    /**
     * @param  array<string, mixed>  $employee
     * @return array<string, mixed>
     */
    private function presentEmployeeStatus(array $employee): array
    {
        $presentation = match ($employee['status']) {
            'ready' => [
                'status_label' => 'Bisa Diproses',
                'message' => 'Jadwal pegawai ini siap dibuat.',
                'operation' => 'Bisa Diterapkan',
                'action_label' => null,
                'action_url' => null,
            ],
            'active_schedule' => [
                'status_label' => 'Sudah Memiliki Jadwal',
                'message' => 'Pegawai ini sudah mempunyai jadwal kerja. Template baru tidak dapat langsung menggantikan jadwal tersebut.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Jadwal Pegawai',
                'action_url' => route('employee-schedules.index'),
            ],
            'future_revision' => [
                'status_label' => 'Sudah Memiliki Jadwal Mendatang',
                'message' => 'Pegawai sudah memiliki jadwal lain yang akan berlaku di kemudian hari.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Jadwal Pegawai',
                'action_url' => route('employee-schedules.index'),
            ],
            'overlap' => [
                'status_label' => 'Jadwal Bertumpang Tindih',
                'message' => 'Periode yang dipilih bertabrakan dengan jadwal yang sudah ada.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Jadwal Pegawai',
                'action_url' => route('employee-schedules.index'),
            ],
            'inactive' => [
                'status_label' => 'Pegawai Tidak Aktif',
                'message' => 'Pegawai ini tidak aktif. Periksa statusnya di Data Pegawai.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'not_started' => [
                'status_label' => 'Belum Mulai Bekerja',
                'message' => 'Tanggal mulai jadwal lebih awal daripada tanggal mulai kerja pegawai.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'employment_ended' => [
                'status_label' => 'Masa Kerja Berakhir',
                'message' => 'Pegawai sudah melewati masa kerjanya pada periode yang dipilih.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'employment_type' => [
                'status_label' => 'Jenis Pegawai Tidak Sesuai',
                'message' => 'Jenis pegawai tidak sesuai dengan template jadwal yang dipilih.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'employment_period' => [
                'status_label' => 'Masa Kerja Tidak Sesuai',
                'message' => 'Periode jadwal tidak sesuai dengan masa kerja pegawai.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'unit_assignment' => [
                'status_label' => 'Unit Tidak Sesuai',
                'message' => 'Pegawai tidak bertugas di unit yang digunakan oleh jadwal ini.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Data Pegawai',
                'action_url' => route('employees.index'),
            ],
            'shift_unit' => [
                'status_label' => 'Shift Tidak Sesuai',
                'message' => 'Shift pada template tidak sesuai dengan unit tempat pegawai bertugas.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Template Jadwal',
                'action_url' => route('schedule-templates.index'),
            ],
            'cross_day_overlap' => [
                'status_label' => 'Konflik Jam',
                'message' => 'Jam kerja bertabrakan dengan jadwal yang sudah ada.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => 'Lihat Template Jadwal',
                'action_url' => route('schedule-templates.index'),
            ],
            default => [
                'status_label' => 'Data Perlu Diperiksa',
                'message' => 'Jadwal belum bisa diterapkan. Periksa data pegawai dan template jadwal.',
                'operation' => 'Tidak Bisa Diterapkan',
                'action_label' => null,
                'action_url' => null,
            ],
        };

        return array_merge($employee, $presentation);
    }

    /** @param array<string, mixed> $preview */
    private function assignmentFingerprint(array $preview): string
    {
        return $this->fingerprint([
            'operation' => 'bulk-create-weekly-revision',
            'template_id' => $preview['template']['id'],
            'template_version' => $preview['template']['version'],
            'employee_ids' => collect($preview['employee_ids'])->sort()->values()->all(),
            'effective_from' => $preview['effective_from'],
            'effective_until' => $preview['effective_until'],
            'reason' => trim($preview['reason']),
        ]);
    }

    private function issueConfirmation(string $fingerprint): void
    {
        $this->forgetConfirmationToken();
        $token = Str::random(48);
        session()->put($this->confirmationSessionKey($token), [
            'action' => 'apply',
            'fingerprint' => $fingerprint,
            'summary' => $this->confirmationSummary,
            'summary_fingerprint' => $this->fingerprint($this->confirmationSummary),
            'user_id' => auth()->id(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);
        $this->confirmationToken = $token;
        $this->confirmationAction = 'apply';
        $this->isConfirmationOpen = true;
    }

    private function consumeConfirmation(string $fingerprint): void
    {
        $token = $this->confirmationToken;
        $confirmation = $token === null ? null : session()->get($this->confirmationSessionKey($token));
        $isValid = is_array($confirmation)
            && ($confirmation['action'] ?? null) === 'apply'
            && hash_equals((string) ($confirmation['fingerprint'] ?? ''), $fingerprint)
            && is_array($confirmation['summary'] ?? null)
            && $this->confirmationSummary !== []
            && hash_equals((string) ($confirmation['summary_fingerprint'] ?? ''), $this->fingerprint($confirmation['summary']))
            && hash_equals((string) ($confirmation['summary_fingerprint'] ?? ''), $this->fingerprint($this->confirmationSummary))
            && ($confirmation['user_id'] ?? null) === auth()->id()
            && ($confirmation['expires_at'] ?? 0) >= now()->timestamp;

        if (! $isValid) {
            $this->invalidateConfirmation();

            throw ValidationException::withMessages([
                'confirmation' => 'Pratinjau berubah atau kedaluwarsa. Silakan periksa ulang.',
            ]);
        }

        session()->forget($this->confirmationSessionKey($token));
        $this->confirmationToken = null;
        $this->confirmationAction = '';
        $this->isConfirmationOpen = false;
        $this->confirmationSummary = [];
    }

    private function invalidatePreview(): void
    {
        $this->preview = [];
        $this->applicationResult = [];
        $this->invalidateConfirmation();
    }

    private function invalidateConfirmation(): void
    {
        $this->forgetConfirmationToken();
        $this->confirmationSummary = [];
    }

    private function forgetConfirmationToken(): void
    {
        if ($this->confirmationToken !== null) {
            session()->forget($this->confirmationSessionKey($this->confirmationToken));
        }

        $this->confirmationToken = null;
        $this->confirmationAction = '';
        $this->isConfirmationOpen = false;
    }

    private function confirmationSessionKey(string $token): string
    {
        return 'bulk-schedule-confirmation.'.auth()->id().'.'.$token;
    }

    /** @param array<string, mixed> $payload */
    private function fingerprint(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function periodLabel(string $from, ?string $until): string
    {
        $start = CarbonImmutable::parse($from)->translatedFormat('d F Y');

        return $until === null
            ? $start.' — seterusnya'
            : $start.' — '.CarbonImmutable::parse($until)->translatedFormat('d F Y');
    }

    private function safeReferenceDate(): string
    {
        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $this->effectiveFrom, config('app.timezone'));

            if ($date->format('Y-m-d') === $this->effectiveFrom) {
                return $this->effectiveFrom;
            }
        } catch (\Throwable) {
            return CarbonImmutable::now(config('app.timezone'))->toDateString();
        }

        return CarbonImmutable::now(config('app.timezone'))->toDateString();
    }

    private function authorizeManage(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
    }

    private function resetEmployeePage(): void
    {
        $this->authorizeManage();
        $this->resetPage(pageName: 'employeePage');
    }

    /** @return array<int, string> */
    private static function weekdayLabels(): array
    {
        return [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
    }
}
