<?php

namespace App\Livewire;

use App\Enums\EmploymentType;
use App\Enums\ScheduleExceptionType;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\EmployeeWorkSchedule;
use App\Models\ScheduleException;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\EmployeeScheduleResolver;
use App\Services\EmployeeWorkScheduleService;
use App\Services\ScheduleExceptionService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class EmployeeWorkScheduleManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public string $employmentTypeFilter = '';

    public string $unitFilter = '';

    public string $statusFilter = '';

    public string $referenceDate = '';

    public string $calendarMonth = '';

    public string $selectedDate = '';

    public string $activeSection = 'calendar';

    #[Locked]
    public ?int $selectedEmployeeId = null;

    #[Locked]
    public ?string $editingRevisionKey = null;

    public bool $isDetailOpen = false;

    public bool $isWeeklyFormOpen = false;

    public bool $isWeeklyPreviewOpen = false;

    /** @var list<array{weekday:int, is_working_day:bool, work_shift_id:string, school_unit_id:string}> */
    public array $weeklyDays = [];

    /** @var list<array<string, mixed>> */
    public array $weeklyComparison = [];

    /** @var array<int, string> */
    public array $weeklyDayNotices = [];

    public string $weeklyCopyMessage = '';

    public string $effectiveFrom = '';

    public string $effectiveUntil = '';

    public string $weeklyReason = '';

    #[Locked]
    public ?string $editingRevisionVersion = null;

    #[Locked]
    public ?string $managedRevisionKey = null;

    #[Locked]
    public ?string $managedRevisionVersion = null;

    public bool $isEndFormOpen = false;

    public string $endEffectiveUntil = '';

    public string $endReason = '';

    public bool $isCancelFormOpen = false;

    public string $cancelReason = '';

    public bool $isExceptionFormOpen = false;

    public bool $isExceptionPreviewOpen = false;

    public string $exceptionDate = '';

    public string $exceptionType = ScheduleExceptionType::Additional->value;

    public string $exceptionUnitId = '';

    public string $exceptionShiftId = '';

    public bool $exceptionUsesCustomTime = false;

    public string $exceptionStartTime = '';

    public string $exceptionEndTime = '';

    public bool $exceptionEndsNextDay = false;

    public string $exceptionReason = '';

    #[Locked]
    public ?int $editingExceptionId = null;

    /** @var array<string, mixed> */
    public array $exceptionBeforePreview = [];

    /** @var array<string, mixed> */
    public array $exceptionAfterPreview = [];

    public string $historyMonth = '';

    public bool $isConfirmationOpen = false;

    /** @var array<string, mixed> */
    #[Locked]
    public array $confirmationSummary = [];

    #[Locked]
    public ?string $confirmationToken = null;

    #[Locked]
    public string $confirmationAction = '';

    #[Locked]
    public ?int $pendingExceptionId = null;

    public bool $isVoidFormOpen = false;

    public string $voidReason = '';

    public function mount(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $today = $this->today();
        $this->referenceDate = $today;
        $this->selectedDate = $today;
        $this->calendarMonth = substr($today, 0, 7);
        $this->historyMonth = substr($today, 0, 7);
        $this->resetWeeklyDays();
    }

    public function updatedSearch(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedEmploymentTypeFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetEmployeePage();
    }

    public function updatedReferenceDate(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->validateOnly('referenceDate', ['referenceDate' => ['required', 'date_format:Y-m-d']]);
        $this->selectedDate = $this->referenceDate;
        $this->calendarMonth = substr($this->referenceDate, 0, 7);
        $this->historyMonth = $this->calendarMonth;
        $this->resetEmployeePage();
    }

    public function updatedCalendarMonth(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->validateOnly('calendarMonth', ['calendarMonth' => ['required', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth)->startOfMonth();
        $this->selectedDate = $month->toDateString();
        $this->referenceDate = $this->selectedDate;
        $this->historyMonth = $this->calendarMonth;
    }

    public function updatedExceptionUnitId(): void
    {
        $this->authorize('create', ScheduleException::class);
        $this->exceptionShiftId = '';
        $this->invalidateConfirmation();
    }

    public function updatedVoidReason(): void
    {
        $this->authorize('create', ScheduleException::class);
        $this->invalidateConfirmation(keepSummary: $this->isVoidFormOpen);
    }

    public function updatedEffectiveFrom(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->clearWeeklyPresentationFeedback();
    }

    public function updatedEffectiveUntil(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->clearWeeklyPresentationFeedback();
    }

    public function updatedEndEffectiveUntil(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation();
    }

    public function updatedEndReason(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation();
    }

    public function updatedCancelReason(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation();
    }

    public function updatedWeeklyDays(mixed $value, ?string $key = null): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);

        if ($key === null || preg_match('/^(\d+)\.school_unit_id$/', $key, $matches) !== 1) {
            return;
        }

        $index = (int) $matches[1];
        $day = $this->weeklyDays[$index] ?? null;

        if (! is_array($day)) {
            return;
        }

        unset($this->weeklyDayNotices[$index]);
        $shiftId = $day['work_shift_id'] ?? '';

        if ($shiftId !== '' && ! $this->isShiftAvailableForUnit((int) $shiftId, $this->unitId($day['school_unit_id'] ?? ''))) {
            $this->weeklyDays[$index]['work_shift_id'] = '';
            $this->weeklyDayNotices[$index] = 'Shift dikosongkan karena tidak tersedia untuk Unit Bertugas yang dipilih.';
        }

        $this->weeklyCopyMessage = '';
        $this->weeklyComparison = [];
        $this->isWeeklyPreviewOpen = false;
        $this->invalidateConfirmation();
    }

    public function previousMonth(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->moveCalendarMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->moveCalendarMonth(1);
    }

    public function selectCalendarDate(string $date): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $selected = CarbonImmutable::createFromFormat('Y-m-d', $date)->startOfDay();
        $this->selectedDate = $selected->toDateString();
        $this->referenceDate = $this->selectedDate;
        $this->resetValidation();
    }

    public function setActiveSection(string $section): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);

        if (! in_array($section, ['calendar', 'routine', 'special', 'history'], true)) {
            abort(404);
        }

        $this->activeSection = $section;
        $this->isWeeklyFormOpen = $section === 'routine' && $this->isWeeklyFormOpen;
        $this->isExceptionFormOpen = $section === 'special' && $this->isExceptionFormOpen;
        $this->resetValidation();
    }

    public function selectEmployee(int $employeeId): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $employee = Employee::query()->findOrFail($employeeId);
        $this->authorize('update', $employee);
        $this->selectedEmployeeId = $employee->id;
        $this->isDetailOpen = true;
        $this->activeSection = 'calendar';
        $this->historyMonth = $this->calendarMonth;
        $this->isWeeklyFormOpen = false;
        $this->isExceptionFormOpen = false;
        $this->resetRoutineMutationState();
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function closeDetail(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation();
        $this->reset([
            'selectedEmployeeId',
            'editingRevisionKey',
            'editingRevisionVersion',
            'isDetailOpen',
            'isWeeklyFormOpen',
            'isWeeklyPreviewOpen',
            'isExceptionFormOpen',
            'isExceptionPreviewOpen',
            'exceptionBeforePreview',
            'exceptionAfterPreview',
            'weeklyComparison',
        ]);
        $this->resetRoutineMutationState();
        $this->activeSection = 'calendar';
        $this->resetValidation();
    }

    public function openWeeklyEditor(): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->resetWeeklyDays();
        $current = EmployeeWorkSchedule::query()
            ->where('employee_id', $employee->id)
            ->forWeekday(1)
            ->effectiveOn($this->selectedDate)
            ->first();

        if ($current !== null) {
            $this->loadEditableRevision($employee, $current->revision_key);
        } else {
            $this->editingRevisionKey = null;
            $this->editingRevisionVersion = null;
        }

        $tomorrow = $this->todayImmutable()->addDay();
        $selectedDate = CarbonImmutable::parse($this->selectedDate, config('app.timezone'))->startOfDay();
        $this->effectiveFrom = $selectedDate->greaterThan($tomorrow) ? $selectedDate->toDateString() : $tomorrow->toDateString();
        $this->effectiveUntil = '';
        $this->weeklyReason = '';
        $this->weeklyComparison = [];
        $this->weeklyDayNotices = [];
        $this->weeklyCopyMessage = '';
        $this->isWeeklyPreviewOpen = false;
        $this->isWeeklyFormOpen = true;
        $this->isEndFormOpen = false;
        $this->isCancelFormOpen = false;
        $this->isExceptionFormOpen = false;
        $this->activeSection = 'routine';
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function editRevision(string $revisionKey): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->assertRevisionOwnership($employee, $revisionKey);
        $this->loadEditableRevision($employee, $revisionKey);

        $rows = $this->revisionRows($employee, $revisionKey);
        $first = $rows->first();
        $this->weeklyReason = $first->change_reason;
        $tomorrow = $this->todayImmutable()->addDay();
        $from = $first->effective_from->toImmutable()->gt($tomorrow)
            ? $first->effective_from->toImmutable()->addDay()
            : $tomorrow;
        $this->effectiveFrom = $from->toDateString();
        $this->effectiveUntil = '';
        $this->weeklyComparison = [];
        $this->weeklyDayNotices = [];
        $this->weeklyCopyMessage = '';
        $this->isWeeklyPreviewOpen = false;
        $this->isWeeklyFormOpen = true;
        $this->isEndFormOpen = false;
        $this->isCancelFormOpen = false;
        $this->isExceptionFormOpen = false;
        $this->activeSection = 'routine';
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function closeWeeklyEditor(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->isWeeklyFormOpen = false;
        $this->isWeeklyPreviewOpen = false;
        $this->weeklyComparison = [];
        $this->weeklyDayNotices = [];
        $this->weeklyCopyMessage = '';
        $this->invalidateConfirmation();
        $this->resetValidation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function openEndEditor(string $revisionKey): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->assertRevisionOwnership($employee, $revisionKey);
        $rows = $this->revisionRows($employee, $revisionKey);
        $this->assertCompleteRevision($rows);
        $this->assertEndableRevision($rows);

        $this->managedRevisionKey = $revisionKey;
        $this->managedRevisionVersion = $this->revisionVersion($rows);
        $this->endEffectiveUntil = $this->todayImmutable()->addDay()->toDateString();
        $this->endReason = '';
        $this->isEndFormOpen = true;
        $this->isCancelFormOpen = false;
        $this->isWeeklyFormOpen = false;
        $this->isWeeklyPreviewOpen = false;
        $this->isExceptionFormOpen = false;
        $this->activeSection = 'routine';
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function closeEndEditor(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->isEndFormOpen = false;
        $this->resetManagedRevision();
        $this->invalidateConfirmation();
        $this->resetValidation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function openCancelEditor(string $revisionKey): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->assertRevisionOwnership($employee, $revisionKey);
        $rows = $this->revisionRows($employee, $revisionKey);
        $this->assertCompleteRevision($rows);
        $this->assertCancellableRevision($rows);

        $this->managedRevisionKey = $revisionKey;
        $this->managedRevisionVersion = $this->revisionVersion($rows);
        $this->cancelReason = '';
        $this->isCancelFormOpen = true;
        $this->isEndFormOpen = false;
        $this->isWeeklyFormOpen = false;
        $this->isWeeklyPreviewOpen = false;
        $this->isExceptionFormOpen = false;
        $this->activeSection = 'routine';
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function closeCancelEditor(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->isCancelFormOpen = false;
        $this->resetManagedRevision();
        $this->invalidateConfirmation();
        $this->resetValidation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function closeScheduleModal(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation();
        $this->isWeeklyFormOpen = false;
        $this->isWeeklyPreviewOpen = false;
        $this->isEndFormOpen = false;
        $this->isCancelFormOpen = false;
        $this->isExceptionFormOpen = false;
        $this->isExceptionPreviewOpen = false;
        $this->isVoidFormOpen = false;
        $this->editingExceptionId = null;
        $this->pendingExceptionId = null;
        $this->voidReason = '';
        $this->exceptionBeforePreview = [];
        $this->exceptionAfterPreview = [];
        $this->resetRoutineMutationState();
        $this->weeklyComparison = [];
        $this->weeklyDayNotices = [];
        $this->weeklyCopyMessage = '';
        $this->resetValidation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function previewEnd(): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedEndInput();
        $rows = $this->managedRevisionRows($employee);
        $this->assertEndableRevision($rows);
        $stopDate = CarbonImmutable::parse($validated['endEffectiveUntil'])->startOfDay();
        $this->assertEndDate($rows, $stopDate);
        $exceptionNotice = $this->activeExceptionNotice($employee, $rows, $stopDate->toDateString());
        $first = $rows->first();

        $this->confirmationSummary = [
            'context' => 'end',
            'title' => 'Akhiri Jadwal Rutin?',
            'employee' => $employee->name.' ('.$employee->employee_number.')',
            'period' => $this->periodLabel($first->effective_from->toDateString(), null),
            'before' => $this->revisionPattern($rows),
            'after' => 'Jadwal rutin berhenti mulai '.$stopDate->translatedFormat('d F Y').'. Tanggal sebelum itu tetap tercatat.',
            'stop_date' => $stopDate->translatedFormat('l, d F Y'),
            'exception_notice' => $exceptionNotice,
            'reason' => trim($validated['endReason']),
        ];
        $this->issueConfirmation('end', $this->endFingerprint($rows, $validated, $exceptionNotice));
    }

    public function confirmEnd(EmployeeWorkScheduleService $service): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedEndInput();
        $rows = $this->managedRevisionRows($employee);
        $this->assertEndableRevision($rows);
        $stopDate = CarbonImmutable::parse($validated['endEffectiveUntil'])->startOfDay();
        $this->assertEndDate($rows, $stopDate);
        $exceptionNotice = $this->activeExceptionNotice($employee, $rows, $stopDate->toDateString());

        $this->consumeConfirmation('end', $this->endFingerprint($rows, $validated, $exceptionNotice));
        $service->endRevision(
            $employee->id,
            (string) $this->managedRevisionKey,
            $stopDate->toDateString(),
            trim($validated['endReason']),
            auth()->id(),
        );

        $this->dispatch('annur-toast', message: 'Jadwal berhasil diakhiri.', type: 'success');
        $this->selectedDate = $stopDate->toDateString();
        $this->referenceDate = $this->selectedDate;
        $this->calendarMonth = substr($this->selectedDate, 0, 7);
        $this->isEndFormOpen = false;
        $this->resetManagedRevision();
        $this->activeSection = 'history';
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function previewCancel(): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedCancelInput();
        $rows = $this->managedRevisionRows($employee);
        $this->assertCancellableRevision($rows);
        $exceptionNotice = $this->activeExceptionNotice($employee, $rows);
        $first = $rows->first();

        $this->confirmationSummary = [
            'context' => 'cancel',
            'title' => 'Hapus Jadwal Rutin?',
            'employee' => $employee->name.' ('.$employee->employee_number.')',
            'period' => $this->periodLabel($first->effective_from->toDateString(), $first->effective_until?->toDateString()),
            'before' => $this->revisionPattern($rows),
            'after' => 'Jadwal ini tidak akan digunakan mulai '.$first->effective_from->translatedFormat('d F Y').'.',
            'exception_notice' => $exceptionNotice,
            'reason' => trim($validated['cancelReason']),
        ];
        $this->issueConfirmation('cancel', $this->cancelFingerprint($rows, $validated, $exceptionNotice));
    }

    public function confirmCancel(EmployeeWorkScheduleService $service): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedCancelInput();
        $rows = $this->managedRevisionRows($employee);
        $this->assertCancellableRevision($rows);
        $exceptionNotice = $this->activeExceptionNotice($employee, $rows);

        $this->consumeConfirmation('cancel', $this->cancelFingerprint($rows, $validated, $exceptionNotice));
        $service->cancelFutureRevision(
            $employee->id,
            (string) $this->managedRevisionKey,
            trim($validated['cancelReason']),
            auth()->id(),
        );

        $this->dispatch('annur-toast', message: 'Jadwal berhasil dibatalkan.', type: 'success');
        $this->isCancelFormOpen = false;
        $this->resetManagedRevision();
        $this->activeSection = 'history';
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function copyWeeklyDayToWorkingDays(int $sourceIndex): void
    {
        $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);

        if (! array_key_exists($sourceIndex, $this->weeklyDays)) {
            throw ValidationException::withMessages([
                'weeklyDays' => 'Hari sumber tidak ditemukan.',
            ]);
        }

        $source = $this->weeklyDays[$sourceIndex];

        if (! ($source['is_working_day'] ?? false)) {
            throw ValidationException::withMessages([
                "weeklyDays.$sourceIndex.is_working_day" => 'Pengaturan hanya dapat disalin dari Hari Kerja.',
            ]);
        }

        $unitId = $this->unitId($source['school_unit_id'] ?? '');

        if ($unitId !== null && ! $this->validWeeklyUnits()->contains('id', $unitId)) {
            throw ValidationException::withMessages([
                "weeklyDays.$sourceIndex.school_unit_id" => 'Unit Bertugas tidak valid untuk seluruh periode jadwal.',
            ]);
        }

        $shiftId = $source['work_shift_id'] ?? '';

        if ($shiftId === '') {
            throw ValidationException::withMessages([
                "weeklyDays.$sourceIndex.work_shift_id" => 'Pilih Shift Kerja sebelum menyalin pengaturan.',
            ]);
        }

        if (! $this->isShiftAvailableForUnit((int) $shiftId, $unitId)) {
            throw ValidationException::withMessages([
                "weeklyDays.$sourceIndex.work_shift_id" => 'Shift Kerja tidak tersedia untuk Unit Bertugas yang dipilih.',
            ]);
        }

        foreach ($this->weeklyDays as $index => $day) {
            if (! ($day['is_working_day'] ?? false)) {
                continue;
            }

            $this->weeklyDays[$index]['school_unit_id'] = $unitId === null ? '' : (string) $unitId;
            $this->weeklyDays[$index]['work_shift_id'] = (string) $shiftId;
            unset($this->weeklyDayNotices[$index]);
        }

        $this->weeklyCopyMessage = 'Unit Bertugas dan Shift Kerja disalin ke semua Hari Kerja. Klik Simpan Jadwal untuk memeriksa konfirmasi.';
        $this->weeklyComparison = [];
        $this->isWeeklyPreviewOpen = false;
        $this->invalidateConfirmation();
    }

    public function previewWeekly(): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedWeeklyInput();
        $this->assertEditableRevision($validated);
        $this->weeklyComparison = $this->weeklyComparison($employee, $validated);
        $this->isWeeklyPreviewOpen = true;
        $this->confirmationSummary = [
            'context' => 'weekly',
            'title' => 'Simpan Jadwal Rutin?',
            'employee' => $employee->name.' ('.$employee->employee_number.')',
            'period' => $this->periodLabel($validated['effectiveFrom'], $validated['effectiveUntil'] ?: null),
            'effective_from' => CarbonImmutable::parse($validated['effectiveFrom'])->translatedFormat('d F Y'),
            'effective_until' => $validated['effectiveUntil'] === ''
                ? 'Tidak ditentukan'
                : CarbonImmutable::parse($validated['effectiveUntil'])->translatedFormat('d F Y'),
            'before' => $this->weeklySummary($this->weeklyComparison, 'before'),
            'after' => $this->weeklySummary($this->weeklyComparison, 'after'),
            'details' => $this->weeklyComparison,
            'reason' => $validated['weeklyReason'],
        ];
        $this->issueConfirmation('weekly', $this->weeklyFingerprint($validated));
    }

    public function saveWeekly(EmployeeWorkScheduleService $service): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $validated = $this->validatedWeeklyInput();
        $this->consumeConfirmation('weekly', $this->weeklyFingerprint($validated));
        $this->assertEditableRevision($validated);
        $days = collect($validated['weeklyDays'])->map(fn (array $day): array => [
            'weekday' => (int) $day['weekday'],
            'is_working_day' => (bool) $day['is_working_day'],
            'work_shift_id' => $day['is_working_day'] ? (int) $day['work_shift_id'] : null,
            'school_unit_id' => $day['school_unit_id'] === '' ? null : (int) $day['school_unit_id'],
        ])->all();

        if ($this->editingRevisionKey === null) {
            $service->createWeeklyRevision(
                $employee->id,
                $days,
                $validated['effectiveFrom'],
                $validated['effectiveUntil'] ?: null,
                $validated['weeklyReason'],
                auth()->id(),
            );
        } else {
            $service->reviseWeeklySchedule(
                $employee->id,
                $days,
                $validated['effectiveFrom'],
                $validated['effectiveUntil'] ?: null,
                $validated['weeklyReason'],
                auth()->id(),
            );
        }

        $this->dispatch('annur-toast', message: $this->editingRevisionKey === null
            ? 'Jadwal berhasil dibuat.'
            : 'Jadwal berhasil diubah.', type: 'success');
        $this->selectedDate = $validated['effectiveFrom'];
        $this->referenceDate = $this->selectedDate;
        $this->calendarMonth = substr($this->selectedDate, 0, 7);
        $this->closeWeeklyEditor();
        $this->activeSection = 'calendar';
    }

    public function openExceptionEditor(?string $type = null): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('create', ScheduleException::class);

        if (CarbonImmutable::parse($this->selectedDate)->lt(CarbonImmutable::today(config('app.timezone')))) {
            $this->addError('selectedDate', 'Jadwal historis hanya dapat dilihat dan tidak dapat diubah.');

            return;
        }

        $resolved = app(EmployeeScheduleResolver::class)->resolve($employee, $this->selectedDate);

        if ($resolved['source_type'] === 'none') {
            $this->addError('selectedDate', 'Atur Jadwal Rutin terlebih dahulu sebelum membuat Jadwal Khusus pada tanggal ini.');

            return;
        }

        $defaultType = $resolved['is_working_day']
            ? ScheduleExceptionType::Replace->value
            : ScheduleExceptionType::Additional->value;
        $requestedType = $type ?? $defaultType;

        if (ScheduleExceptionType::tryFrom($requestedType) === null) {
            abort(404);
        }

        $this->exceptionDate = $this->selectedDate;
        $this->exceptionType = $requestedType;
        $this->exceptionUnitId = $resolved['school_unit_id'] === null ? '' : (string) $resolved['school_unit_id'];
        $this->exceptionShiftId = '';
        $this->exceptionUsesCustomTime = false;
        $this->exceptionStartTime = '';
        $this->exceptionEndTime = '';
        $this->exceptionEndsNextDay = false;
        $this->exceptionReason = '';
        $this->editingExceptionId = null;
        $this->exceptionBeforePreview = [];
        $this->exceptionAfterPreview = [];
        $this->isExceptionPreviewOpen = false;
        $this->isExceptionFormOpen = true;
        $this->isWeeklyFormOpen = false;
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function editException(int $exceptionId): void
    {
        $employee = $this->authorizedEmployee();
        $exception = ScheduleException::query()->findOrFail($exceptionId);
        $this->authorize('update', $exception);
        $this->loadExceptionEditor($employee, $exception);
    }

    private function loadExceptionEditor(Employee $employee, ScheduleException $exception): void
    {
        if ($exception->employee_id !== $employee->id || $exception->voided_at !== null) {
            abort(403);
        }

        if ($exception->work_date->lt($this->todayImmutable())) {
            throw ValidationException::withMessages([
                'selectedDate' => 'Jadwal Khusus historis hanya dapat dilihat.',
            ]);
        }

        $this->editingExceptionId = $exception->id;
        $this->exceptionDate = $exception->work_date->toDateString();
        $this->exceptionType = $exception->exception_type->value;
        $this->exceptionUnitId = $exception->school_unit_id === null ? '' : (string) $exception->school_unit_id;
        $this->exceptionShiftId = $exception->work_shift_id === null ? '' : (string) $exception->work_shift_id;
        $this->exceptionUsesCustomTime = $exception->exception_type !== ScheduleExceptionType::DayOff
            && $exception->work_shift_id === null;
        $this->exceptionStartTime = $exception->custom_start_time === null ? '' : substr((string) $exception->custom_start_time, 0, 5);
        $this->exceptionEndTime = $exception->custom_end_time === null ? '' : substr((string) $exception->custom_end_time, 0, 5);
        $this->exceptionEndsNextDay = (bool) $exception->custom_ends_next_day;
        $this->exceptionReason = $exception->reason;
        $this->exceptionBeforePreview = [];
        $this->exceptionAfterPreview = [];
        $this->isExceptionPreviewOpen = false;
        $this->isExceptionFormOpen = true;
        $this->isWeeklyFormOpen = false;
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function closeExceptionEditor(): void
    {
        $this->authorize('viewAny', ScheduleException::class);
        $this->isExceptionFormOpen = false;
        $this->isExceptionPreviewOpen = false;
        $this->editingExceptionId = null;
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function previewException(EmployeeScheduleResolver $resolver): void
    {
        $employee = $this->authorizedEmployee();
        $this->authorize('create', ScheduleException::class);
        $validated = $this->validatedExceptionInput();
        $this->assertExceptionTypeMatchesBaseline($employee, $validated, $resolver);
        $this->exceptionBeforePreview = $this->formatResolved($resolver->resolve($employee, $validated['exceptionDate']));
        $this->exceptionAfterPreview = $this->proposedExceptionPreview();
        $this->isExceptionPreviewOpen = true;
        $this->confirmationSummary = [
            'context' => 'exception',
            'title' => 'Simpan Jadwal Khusus?',
            'employee' => $employee->name.' ('.$employee->employee_number.')',
            'period' => CarbonImmutable::parse($validated['exceptionDate'])->translatedFormat('l, d F Y'),
            'change_type' => $this->exceptionTypeLabel($validated['exceptionType']),
            'before' => $this->resolvedSummary($this->exceptionBeforePreview),
            'after' => $this->resolvedSummary($this->exceptionAfterPreview),
            'unit' => $this->exceptionAfterPreview['unit_label'] ?? 'Global',
            'shift' => $this->exceptionAfterPreview['shift_label'] ?? 'Tidak ada shift',
            'reason' => $validated['exceptionReason'],
            'impact' => 'Perubahan hanya berlaku untuk '.$employee->name.' dan tidak mengubah jadwal pegawai lain.',
        ];
        $this->issueConfirmation('exception', $this->exceptionFingerprint($validated));
    }

    public function saveException(
        ScheduleExceptionService $service,
        EmployeeScheduleResolver $resolver,
    ): void {
        $employee = $this->authorizedEmployee();
        $this->authorize('create', ScheduleException::class);
        $validated = $this->validatedExceptionInput();
        $this->assertExceptionTypeMatchesBaseline($employee, $validated, $resolver);
        $this->consumeConfirmation('exception', $this->exceptionFingerprint($validated));
        $type = ScheduleExceptionType::from($validated['exceptionType']);
        $shiftId = $type === ScheduleExceptionType::DayOff || $this->exceptionUsesCustomTime
            ? null
            : (int) $validated['exceptionShiftId'];
        $unitId = $validated['exceptionUnitId'] === '' ? null : (int) $validated['exceptionUnitId'];
        $customStart = $this->exceptionUsesCustomTime && $type !== ScheduleExceptionType::DayOff ? $validated['exceptionStartTime'] : null;
        $customEnd = $this->exceptionUsesCustomTime && $type !== ScheduleExceptionType::DayOff ? $validated['exceptionEndTime'] : null;
        $customNextDay = $this->exceptionUsesCustomTime && $type !== ScheduleExceptionType::DayOff ? $this->exceptionEndsNextDay : null;
        $activeException = ScheduleException::query()
            ->where('employee_id', $employee->id)
            ->forWorkDate($validated['exceptionDate'])
            ->active()
            ->first();

        if ($this->editingExceptionId !== null && $activeException?->id !== $this->editingExceptionId) {
            throw ValidationException::withMessages([
                'confirmation' => 'Jadwal Khusus yang diedit sudah berubah. Silakan buka editor kembali.',
            ]);
        }

        if ($activeException === null) {
            $service->create(
                $employee->id,
                $validated['exceptionDate'],
                $type,
                $validated['exceptionReason'],
                $shiftId,
                $unitId,
                $customStart,
                $customEnd,
                $customNextDay,
                auth()->id(),
            );
        } else {
            $this->authorize('update', $activeException);
            $service->replace(
                $employee->id,
                $activeException->id,
                $type,
                $validated['exceptionReason'],
                $shiftId,
                $unitId,
                $customStart,
                $customEnd,
                $customNextDay,
                auth()->id(),
            );
        }

        $this->exceptionAfterPreview = $this->formatResolved($resolver->resolve($employee, $validated['exceptionDate']));
        $this->dispatch(
            'annur-toast',
            message: $activeException === null ? 'Jadwal khusus berhasil disimpan.' : 'Jadwal khusus berhasil diubah.',
            type: 'success',
        );
        $this->selectedDate = $validated['exceptionDate'];
        $this->referenceDate = $this->selectedDate;
        $this->calendarMonth = substr($this->selectedDate, 0, 7);
        $this->isExceptionFormOpen = false;
        $this->isExceptionPreviewOpen = false;
        $this->editingExceptionId = null;
        $this->activeSection = 'calendar';
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function voidException(int $exceptionId): void
    {
        $this->requestVoidException($exceptionId);
    }

    public function requestVoidException(int $exceptionId): void
    {
        $employee = $this->authorizedEmployee();
        $exception = ScheduleException::query()->findOrFail($exceptionId);
        $this->authorize('update', $exception);

        if ($exception->employee_id !== $employee->id || $exception->voided_at !== null) {
            abort(403);
        }

        if ($exception->work_date->lt(CarbonImmutable::today(config('app.timezone')))) {
            throw ValidationException::withMessages([
                'selectedDate' => 'Jadwal Khusus historis tidak dapat dibatalkan.',
            ]);
        }

        $this->pendingExceptionId = $exception->id;
        $this->voidReason = '';
        $resolvedException = $this->formatResolved(app(EmployeeScheduleResolver::class)->resolve($employee, $exception->work_date));
        $baseline = $this->formatResolved(app(EmployeeScheduleResolver::class)->resolveBaseline($employee, $exception->work_date));
        $this->confirmationSummary = [
            'context' => 'void',
            'title' => 'Batalkan Jadwal Khusus?',
            'employee' => $employee->name.' ('.$employee->employee_number.')',
            'period' => $exception->work_date->translatedFormat('l, d F Y'),
            'change_type' => $this->exceptionTypeLabel($exception->exception_type->value),
            'before' => $this->resolvedSummary($resolvedException),
            'after' => $this->resolvedSummary($baseline),
            'unit' => $resolvedException['unit_label'] ?? 'Global',
            'shift' => $resolvedException['shift_label'] ?? 'Tidak ada shift',
            'reason' => '',
            'impact' => 'Pembatalan hanya berlaku untuk '.$employee->name.' dan tidak mengubah jadwal pegawai lain.',
        ];
        $this->isVoidFormOpen = true;
        $this->invalidateConfirmation(keepSummary: true);
        $this->resetValidation();
    }

    public function previewVoidException(): void
    {
        $employee = $this->authorizedEmployee();
        $validated = $this->validate([
            'voidReason' => ['required', 'string', 'max:1000'],
        ], [
            'voidReason.required' => 'Alasan pembatalan wajib diisi.',
        ]);
        $exception = ScheduleException::query()->findOrFail($this->pendingExceptionId);
        $this->authorize('update', $exception);

        if ($exception->employee_id !== $employee->id || $exception->voided_at !== null) {
            abort(403);
        }

        $this->confirmationSummary['reason'] = trim($validated['voidReason']);
        $this->issueConfirmation('void', $this->voidFingerprint($exception, $validated['voidReason']));
    }

    public function confirmVoidException(ScheduleExceptionService $service): void
    {
        $employee = $this->authorizedEmployee();
        $exception = ScheduleException::query()->findOrFail($this->pendingExceptionId);
        $this->authorize('update', $exception);

        if ($exception->employee_id !== $employee->id || $exception->voided_at !== null) {
            abort(403);
        }

        $validated = $this->validate([
            'voidReason' => ['required', 'string', 'max:1000'],
        ]);
        $this->consumeConfirmation('void', $this->voidFingerprint($exception, $validated['voidReason']));
        $service->void($employee->id, $exception->id, $validated['voidReason'], auth()->id());
        $this->pendingExceptionId = null;
        $this->isVoidFormOpen = false;
        $this->voidReason = '';
        $this->activeSection = 'calendar';
        $this->dispatch('annur-toast', message: 'Jadwal khusus berhasil dibatalkan.', type: 'success');
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function cancelConfirmation(): void
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $this->invalidateConfirmation(keepSummary: $this->isVoidFormOpen);
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(EmployeeScheduleResolver $resolver): View
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $referenceDate = $this->safeReferenceDate();
        $employees = Employee::query()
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
            ->paginate(10, pageName: 'employeePage');
        $resolvedSchedules = $resolver->resolveMany($employees->getCollection()->pluck('id'), $referenceDate);
        $selectedEmployee = $this->selectedEmployeeId === null
            ? null
            : Employee::query()
                ->with(['unitAssignments' => function ($query) use ($referenceDate): void {
                    $query
                        ->with('schoolUnit:id,code,name')
                        ->whereDate('effective_from', '<=', $referenceDate)
                        ->where(function (Builder $periodQuery) use ($referenceDate): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $referenceDate);
                        })
                        ->orderByDesc('is_primary');
                }])
                ->findOrFail($this->selectedEmployeeId);
        [$calendarStart, $calendarEnd] = $this->calendarBounds();
        $calendarSchedules = $selectedEmployee === null
            ? collect()
            : $resolver->resolveRange($selectedEmployee, $calendarStart, $calendarEnd);
        $calendarShifts = WorkShift::query()
            ->with('schoolUnit:id,code,name')
            ->whereKey($calendarSchedules->pluck('work_shift_id')->filter()->unique())
            ->get()
            ->keyBy('id');
        $calendarUnits = SchoolUnit::query()
            ->whereKey($calendarSchedules->pluck('school_unit_id')->filter()->unique())
            ->get(['id', 'code', 'name'])
            ->keyBy('id');
        $calendarDays = $this->calendarDays($calendarStart, $calendarEnd, $calendarSchedules, $calendarShifts, $calendarUnits);
        $selectedPreview = $calendarSchedules->get($this->selectedDate);
        $selectedGroupAssignment = $selectedEmployee === null
            ? null
            : EmployeeAttendanceGroupAssignment::query()
                ->with('attendanceGroup:id,code,name,schedule_mode,is_attendance_required,is_active')
                ->where('employee_id', $selectedEmployee->id)
                ->activeOn($this->selectedDate)
                ->first();
        $selectedAttendanceGroup = $selectedGroupAssignment?->attendanceGroup;
        [$scheduleHistory, $exceptionHistory] = $this->activeSection === 'history'
            ? $this->historyData()
            : [collect(), collect()];
        $activeShifts = WorkShift::query()
            ->with('schoolUnit:id,code,name')
            ->active()
            ->orderBy('school_unit_id')
            ->orderBy('code')
            ->get();
        $exceptionShifts = $activeShifts->filter(fn (WorkShift $shift): bool => $shift->school_unit_id === null
            || ($this->exceptionUnitId !== '' && $shift->school_unit_id === (int) $this->exceptionUnitId));
        $weeklyUnits = $this->isWeeklyFormOpen ? $this->validWeeklyUnits() : collect();
        $routineRevisions = $selectedEmployee === null || $this->activeSection !== 'routine'
            ? collect()
            : $this->routineRevisions($selectedEmployee);
        $managedRevisionDetails = null;

        if ($selectedEmployee !== null && $this->managedRevisionKey !== null) {
            $managedRows = $this->revisionRows($selectedEmployee, $this->managedRevisionKey);

            if ($managedRows->count() === 7
                && $this->managedRevisionVersion !== null
                && hash_equals($this->managedRevisionVersion, $this->revisionVersion($managedRows))) {
                $first = $managedRows->first();
                $stopDate = $this->isEndFormOpen && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->endEffectiveUntil) === 1
                    ? $this->endEffectiveUntil
                    : null;
                $managedRevisionDetails = [
                    'employee' => $selectedEmployee->name.' ('.$selectedEmployee->employee_number.')',
                    'period' => $this->periodLabel($first->effective_from->toDateString(), $first->effective_until?->toDateString()),
                    'pattern' => $this->revisionPattern($managedRows),
                    'exception_notice' => $this->activeExceptionNotice($selectedEmployee, $managedRows, $stopDate),
                ];
            }
        }

        return view('livewire.employee-work-schedule-management', [
            'employees' => $employees,
            'resolvedSchedules' => $resolvedSchedules,
            'selectedEmployee' => $selectedEmployee,
            'selectedPreview' => $selectedPreview,
            'selectedAttendanceGroup' => $selectedAttendanceGroup,
            'calendarDays' => $calendarDays,
            'calendarTitle' => $this->monthLabel($this->calendarMonth),
            'calendarShifts' => $calendarShifts,
            'calendarUnits' => $calendarUnits,
            'scheduleHistory' => $scheduleHistory,
            'exceptionHistory' => $exceptionHistory,
            'activeShifts' => $activeShifts,
            'weeklyUnits' => $weeklyUnits,
            'routineRevisions' => $routineRevisions,
            'managedRevisionDetails' => $managedRevisionDetails,
            'exceptionShifts' => $exceptionShifts,
            'schoolUnits' => SchoolUnit::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'employmentTypes' => EmploymentType::options(),
            'exceptionTypes' => [
                ScheduleExceptionType::Additional->value => 'Jadwal Tambahan',
                ScheduleExceptionType::Replace->value => 'Ganti Shift',
                ScheduleExceptionType::DayOff->value => 'Libur Khusus',
            ],
            'weekdayLabels' => self::weekdayLabels(),
        ]);
    }

    private function todayImmutable(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }

    private function resetRoutineMutationState(): void
    {
        $this->editingRevisionKey = null;
        $this->editingRevisionVersion = null;
        $this->isEndFormOpen = false;
        $this->isCancelFormOpen = false;
        $this->resetManagedRevision();
    }

    private function resetManagedRevision(): void
    {
        $this->managedRevisionKey = null;
        $this->managedRevisionVersion = null;
        $this->endEffectiveUntil = '';
        $this->endReason = '';
        $this->cancelReason = '';
    }

    private function assertRevisionOwnership(Employee $employee, string $revisionKey): void
    {
        $ownerId = EmployeeWorkSchedule::query()
            ->where('revision_key', $revisionKey)
            ->value('employee_id');

        if ($ownerId === null || (int) $ownerId !== $employee->id) {
            abort(403);
        }
    }

    /** @return Collection<int, EmployeeWorkSchedule> */
    private function revisionRows(Employee $employee, string $revisionKey): Collection
    {
        return EmployeeWorkSchedule::query()
            ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'schoolUnit:id,code,name'])
            ->where('employee_id', $employee->id)
            ->where('revision_key', $revisionKey)
            ->orderBy('weekday')
            ->get();
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function assertCompleteRevision(Collection $rows): void
    {
        if ($rows->count() !== 7 || $rows->pluck('weekday')->sort()->values()->all() !== range(1, 7)) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal Rutin tidak lengkap. Silakan muat ulang halaman.',
            ]);
        }

        if ($rows->contains(fn (EmployeeWorkSchedule $row): bool => $row->cancelled_at !== null)) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal ini sudah dibatalkan dan hanya tersedia sebagai riwayat.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function revisionVersion(Collection $rows): string
    {
        $first = $rows->first();

        return $this->fingerprint([
            'employee_id' => $first->employee_id,
            'revision_key' => $first->revision_key,
            'effective_from' => $first->effective_from->toDateString(),
            'effective_until' => $first->effective_until?->toDateString(),
            'cancelled_at' => $first->cancelled_at?->toJSON(),
            'cancellation_reason' => $first->cancellation_reason,
            'ended_by' => $first->ended_by,
            'updated_at' => $first->updated_at?->toJSON(),
            'rows' => $rows->sortBy('id')->map(fn (EmployeeWorkSchedule $row): array => [
                'id' => $row->id,
                'weekday' => $row->weekday,
                'work_shift_id' => $row->work_shift_id,
                'school_unit_id' => $row->school_unit_id,
                'effective_until' => $row->effective_until?->toDateString(),
                'cancelled_at' => $row->cancelled_at?->toJSON(),
                'updated_at' => $row->updated_at?->toJSON(),
            ])->values()->all(),
        ]);
    }

    private function loadEditableRevision(Employee $employee, string $revisionKey): void
    {
        $this->assertRevisionOwnership($employee, $revisionKey);
        $rows = $this->revisionRows($employee, $revisionKey);
        $this->assertCompleteRevision($rows);
        $first = $rows->first();
        $from = $first->effective_from->toImmutable();
        $until = $first->effective_until?->toImmutable();
        $today = $this->todayImmutable();

        if (($until !== null && ! $until->gt($today)) || ($from->gt($today) && ($until === null || ! $from->addDay()->lt($until)))) {
            throw ValidationException::withMessages([
                'effectiveFrom' => 'Jadwal ini tidak dapat direvisi pada tanggal yang dipilih.',
            ]);
        }

        $this->editingRevisionKey = $revisionKey;
        $this->editingRevisionVersion = $this->revisionVersion($rows);
        $this->weeklyDays = $rows->map(fn (EmployeeWorkSchedule $row): array => [
            'weekday' => $row->weekday,
            'is_working_day' => $row->is_working_day,
            'work_shift_id' => $row->work_shift_id === null ? '' : (string) $row->work_shift_id,
            'school_unit_id' => $row->school_unit_id === null ? '' : (string) $row->school_unit_id,
        ])->values()->all();
    }

    /** @param array<string, mixed> $validated */
    private function assertEditableRevision(array $validated): void
    {
        if ($this->editingRevisionKey === null) {
            return;
        }

        $employee = $this->authorizedEmployee();
        $revisionKey = $this->editingRevisionKey;
        $this->assertRevisionOwnership($employee, $revisionKey);
        $rows = $this->revisionRows($employee, $revisionKey);
        $this->assertCompleteRevision($rows);

        if ($this->editingRevisionVersion === null
            || ! hash_equals($this->editingRevisionVersion, $this->revisionVersion($rows))) {
            throw ValidationException::withMessages([
                'confirmation' => 'Jadwal berubah setelah pratinjau. Silakan periksa ulang dan buat pratinjau lagi.',
            ]);
        }

        $first = $rows->first();
        $target = CarbonImmutable::parse($validated['effectiveFrom'], config('app.timezone'))->startOfDay();
        $from = $first->effective_from->toImmutable();
        $until = $first->effective_until?->toImmutable();

        if (! $target->gt($from) || ($until !== null && ! $target->lt($until))) {
            throw ValidationException::withMessages([
                'effectiveFrom' => 'Tanggal mulai perubahan harus berada di dalam jadwal yang sedang diedit.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function assertEndableRevision(Collection $rows): void
    {
        $first = $rows->first();
        $from = $first->effective_from->toImmutable();
        $until = $first->effective_until?->toImmutable();
        $today = $this->todayImmutable();

        if ($from->gt($today)) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal yang belum mulai berlaku dapat dihapus, bukan diakhiri.',
            ]);
        }

        if ($until !== null && ! $until->gt($today)) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal sudah berakhir dan hanya dapat dilihat di Riwayat Jadwal.',
            ]);
        }

        if ($rows->contains(fn (EmployeeWorkSchedule $row): bool => $row->ended_by !== null)) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal ini sudah memiliki tanggal berhenti dan hanya dapat dilihat di Riwayat Jadwal.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function assertCancellableRevision(Collection $rows): void
    {
        $first = $rows->first();

        if (! $first->effective_from->toImmutable()->gt($this->todayImmutable())) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal yang sudah berlaku tidak dapat dihapus. Gunakan Akhiri Jadwal.',
            ]);
        }
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function assertEndDate(Collection $rows, CarbonImmutable $stopDate): void
    {
        if (! $stopDate->gt($this->todayImmutable())) {
            throw ValidationException::withMessages([
                'endEffectiveUntil' => 'Jadwal paling cepat dapat dihentikan mulai besok.',
            ]);
        }

        $first = $rows->first();
        $from = $first->effective_from->toImmutable();
        $existingUntil = $first->effective_until?->toImmutable();

        if (! $stopDate->gt($from) || ($existingUntil !== null && $stopDate->gt($existingUntil))) {
            throw ValidationException::withMessages([
                'endEffectiveUntil' => 'Tanggal berhenti harus berada di dalam periode jadwal ini.',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function validatedEndInput(): array
    {
        return $this->validate([
            'endEffectiveUntil' => [
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, callable $fail): void {
                    if (is_string($value) && CarbonImmutable::parse($value, config('app.timezone'))->lte($this->todayImmutable())) {
                        $fail('Jadwal paling cepat dapat dihentikan mulai besok.');
                    }
                },
            ],
            'endReason' => ['required', 'string', 'max:1000'],
        ], [
            'endEffectiveUntil.required' => 'Tanggal Berhenti Mulai wajib diisi.',
            'endReason.required' => 'Alasan Perubahan wajib diisi.',
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedCancelInput(): array
    {
        return $this->validate([
            'cancelReason' => ['required', 'string', 'max:1000'],
        ], [
            'cancelReason.required' => 'Alasan Penghapusan wajib diisi.',
        ]);
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows
     * @param  array<string, mixed>  $validated
     */
    private function endFingerprint(Collection $rows, array $validated, string $exceptionNotice): string
    {
        return $this->fingerprint([
            'action' => 'end',
            'employee_id' => $this->selectedEmployeeId,
            'revision_key' => $this->managedRevisionKey,
            'revision_version' => $this->revisionVersion($rows),
            'stop_date' => $validated['endEffectiveUntil'],
            'reason' => trim($validated['endReason']),
            'exception_notice' => $exceptionNotice,
        ]);
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows
     * @param  array<string, mixed>  $validated
     */
    private function cancelFingerprint(Collection $rows, array $validated, string $exceptionNotice): string
    {
        return $this->fingerprint([
            'action' => 'cancel',
            'employee_id' => $this->selectedEmployeeId,
            'revision_key' => $this->managedRevisionKey,
            'revision_version' => $this->revisionVersion($rows),
            'reason' => trim($validated['cancelReason']),
            'exception_notice' => $exceptionNotice,
        ]);
    }

    /** @return Collection<int, EmployeeWorkSchedule> */
    private function managedRevisionRows(Employee $employee): Collection
    {
        if ($this->managedRevisionKey === null) {
            throw ValidationException::withMessages([
                'managedRevision' => 'Jadwal yang dipilih tidak ditemukan. Silakan pilih kembali.',
            ]);
        }

        $revisionKey = $this->managedRevisionKey;
        $this->assertRevisionOwnership($employee, $revisionKey);
        $rows = $this->revisionRows($employee, $revisionKey);
        $this->assertCompleteRevision($rows);

        if ($this->managedRevisionVersion === null
            || ! hash_equals($this->managedRevisionVersion, $this->revisionVersion($rows))) {
            throw ValidationException::withMessages([
                'confirmation' => 'Jadwal berubah setelah pratinjau. Silakan periksa ulang dan buat pratinjau lagi.',
            ]);
        }

        return $rows;
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function activeExceptionNotice(Employee $employee, Collection $rows, ?string $fromDate = null): string
    {
        $first = $rows->first();
        $start = $fromDate === null
            ? $first->effective_from->toImmutable()
            : CarbonImmutable::parse($fromDate, config('app.timezone'))->startOfDay();
        $until = $first->effective_until?->toImmutable();
        $exceptions = ScheduleException::query()
            ->where('employee_id', $employee->id)
            ->active()
            ->whereDate('work_date', '>=', $start->toDateString())
            ->when(
                $until !== null,
                fn (Builder $query): Builder => $query->whereDate('work_date', '<', $until->toDateString()),
            )
            ->orderBy('work_date')
            ->limit(10)
            ->get();
        $total = ScheduleException::query()
            ->where('employee_id', $employee->id)
            ->active()
            ->whereDate('work_date', '>=', $start->toDateString())
            ->when(
                $until !== null,
                fn (Builder $query): Builder => $query->whereDate('work_date', '<', $until->toDateString()),
            )
            ->count();

        if ($total === 0) {
            return 'Tidak ada Jadwal Khusus aktif yang relevan.';
        }

        $dates = $exceptions->map(fn (ScheduleException $exception): string => $exception->work_date->format('d-m-Y'))->implode(', ');

        return 'Ada '.$total.' Jadwal Khusus aktif pada '.$dates.($total > $exceptions->count() ? ' ...' : '').'. Jadwal Khusus tetap dapat berlaku.';
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows */
    private function revisionPattern(Collection $rows): string
    {
        return $rows->sortBy('weekday')->map(function (EmployeeWorkSchedule $row): string {
            $label = self::weekdayLabels()[$row->weekday];

            if (! $row->is_working_day) {
                return $label.': Libur Reguler';
            }

            return $label.': '.($row->workShift?->code ?? 'Shift tidak tersedia');
        })->implode(' · ');
    }

    /** @return Collection<int, array<string, mixed>> */
    private function routineRevisions(Employee $employee): Collection
    {
        $today = $this->todayImmutable();

        return EmployeeWorkSchedule::query()
            ->with([
                'workShift:id,code,name,start_time,end_time,ends_next_day',
                'schoolUnit:id,code,name',
                'createdBy:id,name',
            ])
            ->where('employee_id', $employee->id)
            ->orderByDesc('effective_from')
            ->orderBy('weekday')
            ->get()
            ->groupBy('revision_key')
            ->take(10)
            ->map(function (Collection $rows, string $revisionKey) use ($today): array {
                $first = $rows->first();
                $from = $first->effective_from->toImmutable();
                $until = $first->effective_until?->toImmutable();
                $complete = $rows->count() === 7 && $rows->pluck('weekday')->sort()->values()->all() === range(1, 7);
                $cancelled = $rows->contains(fn (EmployeeWorkSchedule $row): bool => $row->cancelled_at !== null);
                $status = $cancelled
                    ? 'Dibatalkan'
                    : ($until !== null && $until->lte($today)
                        ? 'Berakhir'
                        : ($from->gt($today) ? 'Akan Datang' : 'Aktif'));
                $nextTarget = $from->gt($today) ? $from->addDay() : $today->addDay();

                return [
                    'revision_key' => $revisionKey,
                    'period' => $this->periodLabel($from->toDateString(), $until?->toDateString()),
                    'start_label' => $from->translatedFormat('d F Y'),
                    'end_label' => $until?->translatedFormat('d F Y') ?? 'Tanpa batas akhir',
                    'status' => $status,
                    'status_badge_class' => match ($status) {
                        'Akan Datang' => 'bg-primary-fixed text-on-primary-fixed',
                        'Aktif' => 'bg-secondary-fixed text-on-secondary-fixed',
                        default => 'bg-surface-container-high text-on-surface-variant',
                    },
                    'pattern' => $this->revisionPattern($rows),
                    'day_groups' => $this->scheduleDayGroups($rows),
                    'reason' => $first->change_reason,
                    'creator_label' => ($first->createdBy?->name ?? 'Sistem').' · '.$first->created_at->translatedFormat('d-m-Y H:i'),
                    'cancellation_reason' => $cancelled ? $first->cancellation_reason : null,
                    'can_edit' => $complete
                        && ! $cancelled
                        && ($until === null || $until->gt($today))
                        && $nextTarget->gt($from)
                        && ($until === null || $nextTarget->lt($until)),
                    'can_end' => $complete
                        && ! $cancelled
                        && ! $from->gt($today)
                        && ($until === null || $until->gt($today))
                        && ! $rows->contains(fn (EmployeeWorkSchedule $row): bool => $row->ended_by !== null),
                    'can_cancel' => $complete && ! $cancelled && $from->gt($today),
                ];
            })
            ->values();
    }

    /** @param Collection<int, EmployeeWorkSchedule> $rows
     * @return list<array{label:string, is_working_day:bool, detail:string, hint:string}>
     */
    private function scheduleDayGroups(Collection $rows): array
    {
        $labels = self::weekdayLabels();

        return $rows
            ->sortBy('weekday')
            ->values()
            ->groupBy(function (EmployeeWorkSchedule $row): string {
                if (! $row->is_working_day) {
                    return 'off';
                }

                return implode('|', [
                    'work',
                    (string) ($row->school_unit_id ?? 'global'),
                    (string) ($row->work_shift_id ?? 'none'),
                    (string) ($row->workShift?->start_time ?? ''),
                    (string) ($row->workShift?->end_time ?? ''),
                    $row->workShift?->ends_next_day ? '1' : '0',
                ]);
            })
            ->map(function (Collection $group) use ($labels): array {
                /** @var EmployeeWorkSchedule $first */
                $first = $group->first();
                $label = $this->weekdayRangeLabel($group->pluck('weekday')->all(), $labels);

                if (! $first->is_working_day) {
                    return [
                        'label' => $label,
                        'is_working_day' => false,
                        'detail' => 'Libur Rutin',
                        'hint' => 'Tidak ada shift efektif',
                    ];
                }

                $shift = $first->workShift;
                $unit = $first->schoolUnit;
                $unitLabel = $unit === null ? 'Global' : $unit->code.' — '.$unit->name;
                $shiftLabel = $shift === null ? 'Shift tidak tersedia' : $shift->code.' · '.$shift->name;
                $timeLabel = $shift === null
                    ? 'Jam tidak tersedia'
                    : substr($shift->start_time, 0, 5).'–'.substr($shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : '');

                return [
                    'label' => $label,
                    'is_working_day' => true,
                    'detail' => $unitLabel.' · '.$shiftLabel,
                    'hint' => $timeLabel,
                ];
            })
            ->values()
            ->all();
    }

    /** @param list<int> $weekdays
     * @param  array<int, string>  $labels
     */
    private function weekdayRangeLabel(array $weekdays, array $labels): string
    {
        $weekdays = array_values(array_unique($weekdays));
        sort($weekdays);

        if ($weekdays === []) {
            return '—';
        }

        $ranges = [];
        $start = $end = $weekdays[0];

        foreach (array_slice($weekdays, 1) as $weekday) {
            if ($weekday === $end + 1) {
                $end = $weekday;

                continue;
            }

            $ranges[] = [$start, $end];
            $start = $end = $weekday;
        }

        $ranges[] = [$start, $end];

        return implode(', ', array_map(
            fn (array $range): string => $range[0] === $range[1]
                ? $labels[$range[0]]
                : $labels[$range[0]].'–'.$labels[$range[1]],
            $ranges,
        ));
    }

    /** @return array<string, mixed> */
    private function validatedWeeklyInput(): array
    {
        $validated = $this->validate([
            'weeklyDays' => ['required', 'array', 'size:7'],
            'weeklyDays.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'weeklyDays.*.is_working_day' => ['boolean'],
            'weeklyDays.*.work_shift_id' => ['nullable', 'integer', Rule::exists('work_shifts', 'id')],
            'weeklyDays.*.school_unit_id' => ['nullable', 'integer', Rule::exists('school_units', 'id')],
            'effectiveFrom' => ['required', 'date_format:Y-m-d'],
            'effectiveUntil' => ['nullable', 'date_format:Y-m-d', 'after:effectiveFrom'],
            'weeklyReason' => ['required', 'string', 'max:1000'],
        ], [
            'weeklyDays.size' => 'Jadwal Rutin harus berisi tujuh hari.',
            'effectiveFrom.required' => 'Tanggal mulai berlaku wajib diisi.',
            'effectiveUntil.after' => 'Tanggal berakhir harus setelah tanggal mulai.',
            'weeklyReason.required' => 'Alasan pengaturan atau perubahan wajib diisi.',
        ]);

        $validUnitIds = $this->validWeeklyUnits()->pluck('id');

        foreach ($validated['weeklyDays'] as $index => $day) {
            if ($day['is_working_day'] && empty($day['work_shift_id'])) {
                throw ValidationException::withMessages([
                    "weeklyDays.$index.work_shift_id" => 'Shift wajib dipilih untuk hari kerja.',
                ]);
            }

            $unitId = $this->unitId($day['school_unit_id'] ?? '');

            if ($unitId !== null && ! $validUnitIds->contains($unitId)) {
                throw ValidationException::withMessages([
                    "weeklyDays.$index.school_unit_id" => 'Unit Bertugas tidak valid untuk seluruh periode jadwal.',
                ]);
            }

            if ($day['is_working_day'] && ! $this->isShiftAvailableForUnit((int) $day['work_shift_id'], $unitId)) {
                throw ValidationException::withMessages([
                    "weeklyDays.$index.work_shift_id" => 'Shift Kerja tidak tersedia untuk Unit Bertugas yang dipilih.',
                ]);
            }
        }

        return $validated;
    }

    /** @return array<string, mixed> */
    private function validatedExceptionInput(): array
    {
        $rules = [
            'exceptionDate' => ['required', 'date_format:Y-m-d'],
            'exceptionType' => ['required', Rule::enum(ScheduleExceptionType::class)],
            'exceptionUnitId' => ['nullable', 'integer', Rule::exists('school_units', 'id')],
            'exceptionReason' => ['required', 'string', 'max:1000'],
        ];

        if ($this->exceptionType !== ScheduleExceptionType::DayOff->value) {
            if ($this->exceptionUsesCustomTime) {
                $rules['exceptionStartTime'] = ['required', 'date_format:H:i'];
                $rules['exceptionEndTime'] = ['required', 'date_format:H:i'];
                $rules['exceptionEndsNextDay'] = ['boolean'];
            } else {
                $rules['exceptionShiftId'] = ['required', 'integer', Rule::exists('work_shifts', 'id')->where('is_active', true)];
            }
        }

        $validated = $this->validate($rules, [
            'exceptionDate.required' => 'Tanggal Jadwal Khusus wajib diisi.',
            'exceptionType.required' => 'Jenis Jadwal Khusus wajib dipilih.',
            'exceptionShiftId.required' => 'Pilih shift atau gunakan jam khusus.',
            'exceptionStartTime.required' => 'Jam masuk khusus wajib diisi.',
            'exceptionEndTime.required' => 'Jam pulang khusus wajib diisi.',
            'exceptionReason.required' => 'Alasan Jadwal Khusus wajib diisi.',
        ]);

        if ($this->exceptionUsesCustomTime
            && $this->exceptionType !== ScheduleExceptionType::DayOff->value) {
            $start = $validated['exceptionStartTime'];
            $end = $validated['exceptionEndTime'];

            if ($start === $end
                || (! $this->exceptionEndsNextDay && $end < $start)
                || ($this->exceptionEndsNextDay && $end > $start)) {
                throw ValidationException::withMessages([
                    'exceptionEndTime' => 'Rentang jam khusus tidak sesuai dengan pilihan Lintas Hari.',
                ]);
            }
        }

        return $validated;
    }

    /** @param array<string, mixed> $validated */
    private function assertExceptionTypeMatchesBaseline(
        Employee $employee,
        array $validated,
        EmployeeScheduleResolver $resolver,
    ): void {
        $baseline = $resolver->resolveBaseline($employee, $validated['exceptionDate']);
        $type = ScheduleExceptionType::from($validated['exceptionType']);

        if ($baseline['source_type'] === 'none') {
            throw ValidationException::withMessages([
                'exceptionType' => 'Atur Jadwal Rutin terlebih dahulu sebelum membuat Jadwal Khusus.',
            ]);
        }

        if ($type === ScheduleExceptionType::Additional && $baseline['is_working_day']) {
            throw ValidationException::withMessages([
                'exceptionType' => 'Masuk Khusus hanya dapat dibuat pada hari libur efektif.',
            ]);
        }

        if (in_array($type, [ScheduleExceptionType::Replace, ScheduleExceptionType::DayOff], true)
            && ! $baseline['is_working_day']) {
            throw ValidationException::withMessages([
                'exceptionType' => 'Ganti Shift dan Libur Khusus hanya dapat dibuat pada hari kerja efektif.',
            ]);
        }
    }

    private function authorizedEmployee(): Employee
    {
        $this->authorize('manage', EmployeeWorkSchedule::class);
        $employee = Employee::query()->findOrFail($this->selectedEmployeeId);
        $this->authorize('update', $employee);

        return $employee;
    }

    /** @return array{0: Collection<int, EmployeeWorkSchedule>, 1: Collection<int, ScheduleException>} */
    private function historyData(): array
    {
        if ($this->selectedEmployeeId === null) {
            return [collect(), collect()];
        }

        $month = preg_match('/^\d{4}-\d{2}$/', $this->historyMonth) === 1
            ? CarbonImmutable::createFromFormat('Y-m', $this->historyMonth)->startOfMonth()
            : CarbonImmutable::parse($this->selectedDate)->startOfMonth();

        return [
            EmployeeWorkSchedule::query()
                ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'schoolUnit:id,code,name', 'createdBy:id,name', 'endedBy:id,name', 'cancelledBy:id,name'])
                ->where('employee_id', $this->selectedEmployeeId)
                ->orderByDesc('effective_from')
                ->orderBy('weekday')
                ->limit(70)
                ->get(),
            ScheduleException::query()
                ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'schoolUnit:id,code,name', 'createdBy:id,name', 'voidedBy:id,name'])
                ->where('employee_id', $this->selectedEmployeeId)
                ->whereBetween('work_date', [$month->toDateString(), $month->endOfMonth()->toDateString()])
                ->orderBy('work_date')
                ->orderByDesc('created_at')
                ->limit(50)
                ->get(),
        ];
    }

    /** @param array<string, mixed> $validated
     * @return list<array<string, mixed>>
     */
    private function weeklyComparison(Employee $employee, array $validated): array
    {
        $date = CarbonImmutable::parse($validated['effectiveFrom']);
        $currentRows = EmployeeWorkSchedule::query()
            ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'schoolUnit:id,code,name'])
            ->where('employee_id', $employee->id)
            ->effectiveOn($date)
            ->get()
            ->keyBy('weekday');
        $shiftIds = collect($validated['weeklyDays'])->pluck('work_shift_id')->filter()->map(fn ($id): int => (int) $id)->unique();
        $unitIds = collect($validated['weeklyDays'])->pluck('school_unit_id')->filter()->map(fn ($id): int => (int) $id)->unique();
        $shifts = WorkShift::query()->whereKey($shiftIds)->get()->keyBy('id');
        $units = SchoolUnit::query()->whereKey($unitIds)->get()->keyBy('id');

        return collect($validated['weeklyDays'])->map(function (array $day) use ($currentRows, $shifts, $units): array {
            $weekday = (int) $day['weekday'];
            $current = $currentRows->get($weekday);
            $before = $current instanceof EmployeeWorkSchedule
                ? $this->weeklyScheduleDescription($current->is_working_day, $current->workShift, $current->schoolUnit)
                : 'Belum Dijadwalkan';
            $shift = $day['work_shift_id'] === '' ? null : $shifts->get((int) $day['work_shift_id']);
            $unit = $day['school_unit_id'] === '' ? null : $units->get((int) $day['school_unit_id']);
            $after = $this->weeklyScheduleDescription((bool) $day['is_working_day'], $shift, $unit);

            return [
                'weekday' => $weekday,
                'day' => self::weekdayLabels()[$weekday],
                'before' => $before,
                'after' => $after,
                'changed' => $before !== $after,
            ];
        })->values()->all();
    }

    /** @param list<array<string, mixed>> $comparison */
    private function weeklySummary(array $comparison, string $key): string
    {
        return collect($comparison)
            ->map(fn (array $row): string => $row['day'].': '.$row[$key])
            ->implode(' • ');
    }

    /** @param array<string, mixed> $validated */
    private function weeklyFingerprint(array $validated): string
    {
        return $this->fingerprint([
            'employee_id' => $this->selectedEmployeeId,
            'editing_revision_key' => $this->editingRevisionKey,
            'editing_revision_version' => $this->editingRevisionVersion,
            'days' => $validated['weeklyDays'],
            'from' => $validated['effectiveFrom'],
            'until' => $validated['effectiveUntil'] ?: null,
            'reason' => trim($validated['weeklyReason']),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function exceptionFingerprint(array $validated): string
    {
        $baseline = app(EmployeeScheduleResolver::class)->resolveBaseline(
            (int) $this->selectedEmployeeId,
            $validated['exceptionDate'],
        );
        $activeException = ScheduleException::query()
            ->where('employee_id', $this->selectedEmployeeId)
            ->forWorkDate($validated['exceptionDate'])
            ->active()
            ->first();

        return $this->fingerprint([
            'employee_id' => $this->selectedEmployeeId,
            'date' => $validated['exceptionDate'],
            'type' => $validated['exceptionType'],
            'unit_id' => $validated['exceptionUnitId'] ?: null,
            'shift_id' => $validated['exceptionShiftId'] ?? null,
            'custom' => $this->exceptionUsesCustomTime,
            'start' => $validated['exceptionStartTime'] ?? null,
            'end' => $validated['exceptionEndTime'] ?? null,
            'next_day' => $this->exceptionEndsNextDay,
            'reason' => trim($validated['exceptionReason']),
            'baseline' => $this->resolvedFingerprintState($baseline),
            'active_exception' => $activeException === null ? null : [
                'id' => $activeException->id,
                'updated_at' => $activeException->updated_at?->toJSON(),
                'voided_at' => $activeException->voided_at?->toJSON(),
            ],
        ]);
    }

    private function voidFingerprint(ScheduleException $exception, string $reason): string
    {
        $baseline = app(EmployeeScheduleResolver::class)->resolveBaseline($exception->employee_id, $exception->work_date);

        return $this->fingerprint([
            'employee_id' => $this->selectedEmployeeId,
            'exception_id' => $exception->id,
            'updated_at' => $exception->updated_at?->toJSON(),
            'voided_at' => $exception->voided_at?->toJSON(),
            'reason' => trim($reason),
            'baseline' => $this->resolvedFingerprintState($baseline),
        ]);
    }

    /** @param array<string, mixed> $resolved
     * @return array<string, mixed>
     */
    private function resolvedFingerprintState(array $resolved): array
    {
        return [
            'source_type' => $resolved['source_type'],
            'source_id' => $resolved['source_id'],
            'is_working_day' => $resolved['is_working_day'],
            'work_shift_id' => $resolved['work_shift_id'],
            'school_unit_id' => $resolved['school_unit_id'],
            'attendance_group_id' => $resolved['attendance_group_id'],
            'scheduled_start_at' => $resolved['scheduled_start_at']?->toJSON(),
            'scheduled_end_at' => $resolved['scheduled_end_at']?->toJSON(),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function fingerprint(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function issueConfirmation(string $action, string $fingerprint): void
    {
        $this->forgetConfirmationToken();

        if (! $this->hasValidConfirmationSummary($this->confirmationSummary)) {
            $this->invalidateConfirmation();

            throw ValidationException::withMessages([
                'confirmation' => 'Pratinjau jadwal tidak tersedia. Silakan periksa kembali jadwal.',
            ]);
        }

        $token = Str::random(48);
        session()->put($this->confirmationSessionKey($token), [
            'action' => $action,
            'fingerprint' => $fingerprint,
            'summary' => $this->confirmationSummary,
            'summary_fingerprint' => $this->fingerprint($this->confirmationSummary),
            'employee_id' => $this->selectedEmployeeId,
            'user_id' => auth()->id(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);
        $this->confirmationToken = $token;
        $this->confirmationAction = $action;
        $this->isConfirmationOpen = true;
    }

    private function consumeConfirmation(string $action, string $fingerprint): void
    {
        $token = $this->confirmationToken;
        $confirmation = $token === null ? null : session()->get($this->confirmationSessionKey($token));
        $summaryIsValid = is_array($confirmation)
            && isset($confirmation['summary'], $confirmation['summary_fingerprint'])
            && is_array($confirmation['summary'])
            && $this->hasValidConfirmationSummary($confirmation['summary'])
            && $this->hasValidConfirmationSummary($this->confirmationSummary)
            && hash_equals(
                (string) $confirmation['summary_fingerprint'],
                $this->fingerprint($confirmation['summary']),
            )
            && hash_equals(
                (string) $confirmation['summary_fingerprint'],
                $this->fingerprint($this->confirmationSummary),
            );

        if (! is_array($confirmation)
            || ($confirmation['action'] ?? null) !== $action
            || ! hash_equals((string) ($confirmation['fingerprint'] ?? ''), $fingerprint)
            || ! $summaryIsValid
            || ($confirmation['employee_id'] ?? null) !== $this->selectedEmployeeId
            || ($confirmation['user_id'] ?? null) !== auth()->id()
            || ($confirmation['expires_at'] ?? 0) < now()->timestamp) {
            $this->invalidateConfirmation();

            if ($action === 'void') {
                $this->isVoidFormOpen = false;
            }

            throw ValidationException::withMessages([
                'confirmation' => 'Pratinjau jadwal tidak tersedia. Silakan periksa kembali jadwal.',
            ]);
        }

        session()->forget($this->confirmationSessionKey($token));
        $this->confirmationToken = null;
        $this->confirmationAction = '';
        $this->isConfirmationOpen = false;
        $this->confirmationSummary = [];
    }

    private function invalidateConfirmation(bool $keepSummary = false): void
    {
        $this->forgetConfirmationToken();

        if (! $keepSummary) {
            $this->confirmationSummary = [];
        }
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

    /** @param array<string, mixed> $summary */
    private function hasValidConfirmationSummary(array $summary): bool
    {
        foreach (['context', 'title', 'employee', 'period', 'before', 'after', 'reason'] as $key) {
            if (! isset($summary[$key]) || ! is_string($summary[$key]) || trim($summary[$key]) === '') {
                return false;
            }
        }

        if ($summary['context'] === 'weekly') {
            return isset($summary['details']) && is_array($summary['details']) && count($summary['details']) === 7;
        }

        if (in_array($summary['context'], ['end', 'cancel'], true)) {
            return isset($summary['exception_notice'])
                && is_string($summary['exception_notice'])
                && trim($summary['exception_notice']) !== ''
                && ($summary['context'] !== 'end'
                    || (isset($summary['stop_date']) && is_string($summary['stop_date']) && trim($summary['stop_date']) !== ''));
        }

        return true;
    }

    private function confirmationSessionKey(string $token): string
    {
        return 'schedule-confirmation.'.auth()->id().'.'.$token;
    }

    private function resetWeeklyDays(): void
    {
        $this->weeklyDays = collect(range(1, 7))->map(fn (int $weekday): array => [
            'weekday' => $weekday,
            'is_working_day' => $weekday <= 5,
            'work_shift_id' => '',
            'school_unit_id' => '',
        ])->all();
    }

    /** @return Collection<int, SchoolUnit> */
    private function validWeeklyUnits(): Collection
    {
        $period = $this->weeklyPeriod();

        if ($this->selectedEmployeeId === null || $period === null) {
            return collect();
        }

        [$effectiveFrom, $effectiveUntil] = $period;

        return EmployeeUnit::query()
            ->with('schoolUnit:id,code,name,is_active')
            ->where('employee_id', $this->selectedEmployeeId)
            ->whereDate('effective_from', '<=', $effectiveFrom->toDateString())
            ->when(
                $effectiveUntil === null,
                fn (Builder $query): Builder => $query->whereNull('effective_until'),
                fn (Builder $query): Builder => $query->where(function (Builder $periodQuery) use ($effectiveUntil): void {
                    $periodQuery
                        ->whereNull('effective_until')
                        ->orWhereDate('effective_until', '>=', $effectiveUntil->toDateString());
                }),
            )
            ->get()
            ->pluck('schoolUnit')
            ->filter(fn (?SchoolUnit $unit): bool => $unit?->is_active === true)
            ->unique('id')
            ->sortBy('code')
            ->values();
    }

    /** @return array{CarbonImmutable, ?CarbonImmutable}|null */
    private function weeklyPeriod(): ?array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->effectiveFrom) !== 1
            || ($this->effectiveUntil !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->effectiveUntil) !== 1)) {
            return null;
        }

        $effectiveFrom = CarbonImmutable::createFromFormat('Y-m-d', $this->effectiveFrom)->startOfDay();
        $effectiveUntil = $this->effectiveUntil === ''
            ? null
            : CarbonImmutable::createFromFormat('Y-m-d', $this->effectiveUntil)->startOfDay();

        return [$effectiveFrom, $effectiveUntil];
    }

    private function isShiftAvailableForUnit(int $shiftId, ?int $unitId): bool
    {
        return WorkShift::query()
            ->active()
            ->availableForUnit($unitId)
            ->whereKey($shiftId)
            ->exists();
    }

    private function unitId(mixed $unitId): ?int
    {
        return $unitId === '' || $unitId === null ? null : (int) $unitId;
    }

    private function clearWeeklyPresentationFeedback(): void
    {
        $this->weeklyCopyMessage = '';
        $this->weeklyComparison = [];
        $this->isWeeklyPreviewOpen = false;
        $this->invalidateConfirmation();
    }

    private function weeklyScheduleDescription(
        bool $isWorkingDay,
        ?WorkShift $shift,
        ?SchoolUnit $unit,
    ): string {
        if (! $isWorkingDay) {
            return 'Libur Reguler';
        }

        if ($shift === null) {
            return 'Shift tidak tersedia';
        }

        $unitLabel = $unit === null ? 'Global' : $unit->code.' — '.$unit->name;
        $time = substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5);

        return 'Unit: '.$unitLabel
            .' · Shift: '.$shift->code.' — '.$shift->name
            .' · Jam: '.$time
            .($shift->ends_next_day ? ' · Lintas Hari' : '');
    }

    /** @param array<string, mixed> $resolved
     * @return array<string, mixed>
     */
    private function formatResolved(array $resolved): array
    {
        $shift = $resolved['work_shift_id'] === null
            ? null
            : WorkShift::query()->find($resolved['work_shift_id']);
        $unit = $resolved['school_unit_id'] === null
            ? null
            : SchoolUnit::query()->find($resolved['school_unit_id']);

        return [
            'is_working_day' => $resolved['is_working_day'],
            'source_type' => $resolved['source_type'],
            'source_label' => $this->sourceLabel($resolved['source_type'], $resolved['is_working_day']),
            'start' => $resolved['scheduled_start_at']?->format('d-m-Y H:i'),
            'end' => $resolved['scheduled_end_at']?->format('d-m-Y H:i'),
            'work_shift_id' => $resolved['work_shift_id'],
            'school_unit_id' => $resolved['school_unit_id'],
            'unit_label' => $unit === null ? 'Global' : $unit->code.' — '.$unit->name,
            'shift_label' => $shift === null
                ? ($resolved['is_working_day'] ? 'Jam khusus' : 'Tidak ada shift')
                : $shift->code.' — '.$shift->name,
        ];
    }

    /** @return array<string, mixed> */
    private function proposedExceptionPreview(): array
    {
        $unit = $this->exceptionUnitId === ''
            ? null
            : SchoolUnit::query()->find($this->exceptionUnitId);

        if ($this->exceptionType === ScheduleExceptionType::DayOff->value) {
            return [
                'is_working_day' => false,
                'source_type' => 'day_off',
                'source_label' => 'Libur Khusus',
                'start' => null,
                'end' => null,
                'unit_label' => $unit === null ? 'Global' : $unit->code.' — '.$unit->name,
                'shift_label' => 'Tidak ada shift',
            ];
        }

        $shift = $this->exceptionUsesCustomTime
            ? null
            : WorkShift::query()->find($this->exceptionShiftId);
        $startTime = $shift?->start_time ?? $this->exceptionStartTime;
        $endTime = $shift?->end_time ?? $this->exceptionEndTime;
        $endsNextDay = $shift?->ends_next_day ?? $this->exceptionEndsNextDay;
        $date = CarbonImmutable::parse($this->exceptionDate, config('app.timezone'));

        return [
            'is_working_day' => true,
            'source_type' => $this->exceptionType,
            'source_label' => $this->sourceLabel($this->exceptionType, true),
            'start' => $date->format('d-m-Y').' '.substr((string) $startTime, 0, 5),
            'end' => ($endsNextDay ? $date->addDay() : $date)->format('d-m-Y').' '.substr((string) $endTime, 0, 5),
            'unit_label' => $unit === null ? 'Global' : $unit->code.' — '.$unit->name,
            'shift_label' => $shift === null ? 'Jam khusus' : $shift->code.' — '.$shift->name,
        ];
    }

    /** @param array<string, mixed> $resolved */
    private function resolvedSummary(array $resolved): string
    {
        $time = $resolved['start'] ?? null;

        if (($resolved['end'] ?? null) !== null) {
            $time .= ' — '.$resolved['end'];
        }

        $context = collect([
            $resolved['unit_label'] ?? null,
            $resolved['shift_label'] ?? null,
            $time,
        ])->filter()->implode(' · ');

        return ($resolved['source_label'] ?? $this->sourceLabel($resolved['source_type'], $resolved['is_working_day']))
            .($context !== '' ? ' · '.$context : '');
    }

    private function weeklyScheduleDescriptionAtDate(Employee $employee, CarbonInterface|string $workDate): string
    {
        $date = CarbonImmutable::parse($workDate)->startOfDay();
        $schedule = EmployeeWorkSchedule::query()
            ->with(['workShift:id,code,name,start_time,end_time,ends_next_day', 'schoolUnit:id,code,name'])
            ->where('employee_id', $employee->id)
            ->forWeekday($date->dayOfWeekIso)
            ->effectiveOn($date)
            ->first();

        if ($schedule === null) {
            return 'Belum ada Jadwal Rutin yang berlaku setelah pembatalan.';
        }

        return $this->weeklyScheduleDescription(
            $schedule->is_working_day,
            $schedule->workShift,
            $schedule->schoolUnit,
        );
    }

    private function exceptionTypeLabel(string $type): string
    {
        return match ($type) {
            ScheduleExceptionType::Additional->value => 'Masuk Khusus',
            ScheduleExceptionType::Replace->value => 'Ganti Shift',
            ScheduleExceptionType::DayOff->value => 'Libur Khusus',
            default => 'Jadwal Khusus',
        };
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function calendarBounds(): array
    {
        $month = preg_match('/^\d{4}-\d{2}$/', $this->calendarMonth) === 1
            ? CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth)->startOfMonth()
            : CarbonImmutable::parse($this->today())->startOfMonth();

        return [
            $month->startOfWeek(CarbonInterface::MONDAY),
            $month->endOfMonth()->endOfWeek(CarbonInterface::SUNDAY),
        ];
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $schedules
     * @param  Collection<int, WorkShift>  $shifts
     * @param  Collection<int, SchoolUnit>  $units
     * @return Collection<int, array<string, mixed>>
     */
    private function calendarDays(
        CarbonImmutable $start,
        CarbonImmutable $end,
        Collection $schedules,
        Collection $shifts,
        Collection $units,
    ): Collection {
        $month = substr($this->calendarMonth, 5, 2);

        return collect(range(0, $start->diffInDays($end)))->map(function (int $offset) use ($start, $schedules, $shifts, $units, $month): array {
            $date = $start->addDays($offset);
            $resolved = $schedules->get($date->toDateString());
            $shift = is_array($resolved) && $resolved['work_shift_id'] !== null
                ? $shifts->get($resolved['work_shift_id'])
                : null;
            $unit = is_array($resolved) && $resolved['school_unit_id'] !== null
                ? $units->get($resolved['school_unit_id'])
                : null;

            return [
                'date' => $date->toDateString(),
                'day' => $date->day,
                'in_month' => $date->format('m') === $month,
                'is_today' => $date->toDateString() === $this->today(),
                'is_selected' => $date->toDateString() === $this->selectedDate,
                'resolved' => $resolved,
                'shift' => $shift,
                'unit' => $unit,
                'status_key' => is_array($resolved)
                    ? $this->calendarStatusKey($resolved['source_type'], $resolved['is_working_day'])
                    : 'unscheduled',
                'status_label' => is_array($resolved)
                    ? $this->calendarStatusLabel($resolved['source_type'], $resolved['is_working_day'])
                    : 'Belum Dijadwalkan',
                'source_label' => is_array($resolved)
                    ? $this->calendarSourceLabel($resolved['source_type'])
                    : 'Belum Dijadwalkan',
            ];
        });
    }

    private function calendarStatusKey(string $sourceType, bool $isWorkingDay): string
    {
        if ($sourceType === 'none') {
            return 'unscheduled';
        }

        return $isWorkingDay ? 'working' : 'off';
    }

    private function calendarStatusLabel(string $sourceType, bool $isWorkingDay): string
    {
        return match ($this->calendarStatusKey($sourceType, $isWorkingDay)) {
            'working' => 'Masuk',
            'off' => 'Libur',
            default => 'Belum Dijadwalkan',
        };
    }

    private function calendarSourceLabel(string $sourceType): string
    {
        return match ($sourceType) {
            'group_schedule' => 'Jadwal Kelompok',
            'group_date_rule' => 'Jadwal Kelompok · Aturan Tanggal',
            'weekly_schedule' => 'Jadwal Khusus · Rutin',
            'additional' => 'Jadwal Khusus · Individu (Jadwal Tambahan)',
            'replace' => 'Jadwal Khusus · Individu (Perubahan Shift)',
            'day_off' => 'Jadwal Khusus · Individu (Libur Khusus)',
            default => 'Belum Dijadwalkan',
        };
    }

    private function moveCalendarMonth(int $months): void
    {
        $month = CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth)->startOfMonth()->addMonths($months);
        $this->calendarMonth = $month->format('Y-m');
        $this->selectedDate = $month->toDateString();
        $this->referenceDate = $this->selectedDate;
        $this->historyMonth = $this->calendarMonth;
        $this->isWeeklyFormOpen = false;
        $this->isExceptionFormOpen = false;
        $this->invalidateConfirmation();
    }

    private function sourceLabel(string $sourceType, bool $isWorkingDay): string
    {
        return match ($sourceType) {
            'weekly_schedule' => $isWorkingDay ? 'Bekerja' : 'Libur Reguler',
            'group_schedule' => $isWorkingDay ? 'Jadwal Kelompok' : 'Libur',
            'group_date_rule' => $isWorkingDay ? 'Masuk Bersama' : 'Libur Bersama',
            'additional' => 'Jadwal Tambahan',
            'replace' => 'Perubahan Shift',
            'day_off' => 'Libur Khusus',
            default => 'Belum Dijadwalkan',
        };
    }

    private function periodLabel(string $from, ?string $until): string
    {
        return CarbonImmutable::parse($from)->format('d-m-Y').' — '.($until ? CarbonImmutable::parse($until)->format('d-m-Y') : 'seterusnya');
    }

    private function monthLabel(string $month): string
    {
        $date = CarbonImmutable::createFromFormat('Y-m', $month)->startOfMonth();
        $months = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];

        return $months[$date->month].' '.$date->year;
    }

    private function safeReferenceDate(): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->referenceDate) !== 1) {
            return $this->today();
        }

        return CarbonImmutable::parse($this->referenceDate)->toDateString();
    }

    private function resetEmployeePage(): void
    {
        $this->authorize('viewAny', EmployeeWorkSchedule::class);
        $this->resetPage(pageName: 'employeePage');
    }

    private function today(): string
    {
        return CarbonImmutable::now(config('app.timezone'))->toDateString();
    }

    /** @return array<int, string> */
    private static function weekdayLabels(): array
    {
        return [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
    }
}
