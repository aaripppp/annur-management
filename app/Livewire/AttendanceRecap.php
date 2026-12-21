<?php

namespace App\Livewire;

use App\Enums\AdministrativeAttendanceStatus;
use App\Enums\EmploymentType;
use App\Models\User;
use App\Services\AttendanceCorrectionService;
use App\Services\AttendanceRecapService;
use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class AttendanceRecap extends Component
{
    use WithPagination;

    public string $periodMonth = '';

    public string $unitFilter = '';

    public string $employmentTypeFilter = '';

    public string $search = '';

    public bool $isCorrectionOpen = false;

    /** @var array<string,mixed>|array{} */
    #[Locked]
    public array $correctionDetail = [];

    #[Locked]
    public ?int $correctionEmployeeId = null;

    #[Locked]
    public string $correctionWorkDate = '';

    public string $selectedOccurrenceKey = '';

    public string $sessionStatus = '';

    public ?string $sessionReason = null;

    #[Locked]
    public string $sessionDecisionToken = '';

    public string $dailyStatus = '';

    public ?string $dailyReason = null;

    #[Locked]
    public string $dailyDecisionToken = '';

    #[Locked]
    public string $correctionConflictMessage = '';

    #[Locked]
    public string $pendingCancellationType = '';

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
        $this->periodMonth = CarbonImmutable::createFromFormat('!Y-m', $this->periodMonth, AttendanceRecapPeriod::TIMEZONE)
            ->subMonthNoOverflow()
            ->format('Y-m');
        $this->resetPage();
    }

    public function nextPeriod(): void
    {
        $this->periodMonth = CarbonImmutable::createFromFormat('!Y-m', $this->periodMonth, AttendanceRecapPeriod::TIMEZONE)
            ->addMonthNoOverflow()
            ->format('Y-m');
        $this->resetPage();
    }

    public function updatedPeriodMonth(): void
    {
        $this->resetPage();
        $this->closeCorrection();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetPage();
        $this->closeCorrection();
    }

    public function updatedEmploymentTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openCorrection(
        int $employeeId,
        string $workDate,
        AttendanceRecapService $recapService,
    ): void {
        $this->authorize(AttendanceRecapService::ABILITY);
        $filters = $this->validatedFilters();
        $period = AttendanceRecapPeriod::forMonth($filters['year'], $filters['month']);
        abort_unless($period->containsWorkDate($workDate), 404);
        $this->correctionEmployeeId = $employeeId;
        $this->correctionWorkDate = $workDate;
        $this->loadCorrectionDetail($recapService);
        $this->isCorrectionOpen = true;
    }

    public function selectCorrectionSession(string $occurrenceKey): void
    {
        if ($this->pendingCancellationType !== '') {
            abort(404);
        }

        $session = collect($this->correctionDetail['sessions'] ?? [])
            ->firstWhere('occurrence_key', $occurrenceKey);
        abort_unless(is_array($session), 404);
        $this->selectedOccurrenceKey = $occurrenceKey;
        $this->fillSessionDecision($session);
        $this->correctionConflictMessage = '';
        $this->resetValidation([
            'selectedOccurrenceKey',
            'sessionStatus',
            'sessionReason',
            'expected_decision_token',
        ]);
    }

    public function saveSessionCorrection(
        AttendanceCorrectionService $correctionService,
        AttendanceRecapService $recapService,
    ): void {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        $this->sessionReason = $this->normalizedReason($this->sessionReason);
        $validated = $this->validate([
            'selectedOccurrenceKey' => ['required', 'string', 'max:100'],
            'sessionStatus' => ['required', Rule::enum(AdministrativeAttendanceStatus::class)],
            'sessionReason' => ['nullable', 'string', 'max:'.AttendanceCorrectionService::MAX_REASON_LENGTH],
        ]);
        $this->attemptDecisionWrite(fn (): mixed => $correctionService->saveSessionCorrection(
            $this->actor(),
            $this->requiredCorrectionEmployeeId(),
            $this->correctionWorkDate,
            $validated['selectedOccurrenceKey'],
            $validated['sessionStatus'],
            $validated['sessionReason'] ?? null,
            $this->sessionDecisionToken !== '' ? $this->sessionDecisionToken : null,
        ));
        $this->loadCorrectionDetail($recapService, $validated['selectedOccurrenceKey']);
        $this->dispatch('annur-toast', message: 'Koreksi sesi berhasil disimpan.', type: 'success');
    }

    public function saveDailyDecision(
        AttendanceCorrectionService $correctionService,
        AttendanceRecapService $recapService,
    ): void {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        $this->dailyReason = $this->normalizedReason($this->dailyReason);
        $validated = $this->validate([
            'dailyStatus' => ['required', Rule::enum(AdministrativeAttendanceStatus::class)],
            'dailyReason' => ['nullable', 'string', 'max:'.AttendanceCorrectionService::MAX_REASON_LENGTH],
        ]);
        $this->attemptDecisionWrite(fn (): mixed => $correctionService->saveDailyDecision(
            $this->actor(),
            $this->requiredCorrectionEmployeeId(),
            $this->correctionWorkDate,
            $validated['dailyStatus'],
            $validated['dailyReason'] ?? null,
            $this->dailyDecisionToken !== '' ? $this->dailyDecisionToken : null,
        ));
        $this->loadCorrectionDetail($recapService, $this->selectedOccurrenceKey);
        $this->dispatch('annur-toast', message: 'Keputusan rekap harian berhasil disimpan.', type: 'success');
    }

    public function cancelSessionCorrection(
        AttendanceCorrectionService $correctionService,
        AttendanceRecapService $recapService,
    ): void {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        abort_if($this->selectedOccurrenceKey === '' || $this->sessionDecisionToken === '', 404);
        $this->attemptDecisionWrite(fn (): mixed => $correctionService->cancelSessionCorrection(
            $this->actor(),
            $this->requiredCorrectionEmployeeId(),
            $this->correctionWorkDate,
            $this->selectedOccurrenceKey,
            $this->sessionDecisionToken,
        ));
        $this->loadCorrectionDetail($recapService, $this->selectedOccurrenceKey);
        $this->dispatch('annur-toast', message: 'Koreksi sesi berhasil dibatalkan.', type: 'success');
    }

    public function cancelDailyDecision(
        AttendanceCorrectionService $correctionService,
        AttendanceRecapService $recapService,
    ): void {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        abort_if($this->dailyDecisionToken === '', 404);
        $this->attemptDecisionWrite(fn (): mixed => $correctionService->cancelDailyDecision(
            $this->actor(),
            $this->requiredCorrectionEmployeeId(),
            $this->correctionWorkDate,
            $this->dailyDecisionToken,
        ));
        $this->loadCorrectionDetail($recapService, $this->selectedOccurrenceKey);
        $this->dispatch('annur-toast', message: 'Keputusan harian berhasil dibatalkan.', type: 'success');
    }

    public function refreshCorrectionDecisions(AttendanceRecapService $recapService): void
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $this->resetValidation();
        $this->loadCorrectionDetail($recapService, $this->selectedOccurrenceKey);
        $this->dispatch('annur-toast', message: 'Keputusan terbaru telah dimuat.', type: 'info');
    }

    public function confirmCancelSessionCorrection(): void
    {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        abort_if($this->selectedOccurrenceKey === '' || $this->sessionDecisionToken === '', 404);

        $this->pendingCancellationType = 'session';
    }

    public function confirmCancelDailyDecision(): void
    {
        $this->authorize(AttendanceCorrectionService::ABILITY);
        abort_if($this->dailyDecisionToken === '', 404);

        $this->pendingCancellationType = 'daily';
    }

    public function dismissCancellation(): void
    {
        $this->pendingCancellationType = '';
    }

    public function executePendingCancellation(
        AttendanceCorrectionService $correctionService,
        AttendanceRecapService $recapService,
    ): void {
        $type = $this->pendingCancellationType;
        abort_unless(in_array($type, ['session', 'daily'], true), 404);

        $this->pendingCancellationType = '';

        if ($type === 'session') {
            $this->cancelSessionCorrection($correctionService, $recapService);

            return;
        }

        $this->cancelDailyDecision($correctionService, $recapService);
    }

    public function closeCorrection(): void
    {
        $this->isCorrectionOpen = false;
        $this->correctionDetail = [];
        $this->correctionEmployeeId = null;
        $this->correctionWorkDate = '';
        $this->selectedOccurrenceKey = '';
        $this->sessionStatus = '';
        $this->sessionReason = null;
        $this->sessionDecisionToken = '';
        $this->dailyStatus = '';
        $this->dailyReason = null;
        $this->dailyDecisionToken = '';
        $this->correctionConflictMessage = '';
        $this->pendingCancellationType = '';
        $this->resetValidation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(AttendanceRecapService $service): View
    {
        $this->authorize(AttendanceRecapService::ABILITY);
        $filters = $this->validatedFilters();
        $actor = $this->actor();
        $report = $service->report(
            actor: $actor,
            year: $filters['year'],
            month: $filters['month'],
            schoolUnitId: $filters['unitId'],
            search: $filters['search'],
            employmentType: $filters['employmentType'],
            page: $this->getPage(),
        );

        return view('livewire.attendance-recap', [
            'report' => $report,
            'employees' => $report['employees'],
            'unitOptions' => $service->availableUnits($actor),
            'employmentTypeOptions' => EmploymentType::options(),
            'administrativeStatusOptions' => AdministrativeAttendanceStatus::options(),
            'isTuUnit' => $actor->isTuUnit(),
            'canCorrect' => $actor->can(AttendanceCorrectionService::ABILITY),
        ]);
    }

    /** @return array{year:int,month:int,unitId:?int,search:string,employmentType:?EmploymentType} */
    private function validatedFilters(): array
    {
        $validated = $this->validate([
            'periodMonth' => ['required', 'date_format:Y-m'],
            'unitFilter' => ['nullable', 'integer', 'exists:school_units,id'],
            'employmentTypeFilter' => ['nullable', Rule::enum(EmploymentType::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        [$year, $month] = array_map('intval', explode('-', $validated['periodMonth']));

        return [
            'year' => $year,
            'month' => $month,
            'unitId' => filled($validated['unitFilter'] ?? null) ? (int) $validated['unitFilter'] : null,
            'search' => trim((string) ($validated['search'] ?? '')),
            'employmentType' => filled($validated['employmentTypeFilter'] ?? null)
                ? EmploymentType::from($validated['employmentTypeFilter'])
                : null,
        ];
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function attemptDecisionWrite(callable $write): void
    {
        $this->correctionConflictMessage = '';

        try {
            $write();
        } catch (ValidationException $exception) {
            $conflictMessage = $exception->errors()['expected_decision_token'][0] ?? null;

            if (! is_string($conflictMessage)) {
                throw $exception;
            }

            $this->correctionConflictMessage = $conflictMessage;

            throw ValidationException::withMessages([
                'expected_decision_token' => $conflictMessage,
            ]);
        }
    }

    private function loadCorrectionDetail(
        AttendanceRecapService $recapService,
        ?string $preferredOccurrenceKey = null,
    ): void {
        $this->correctionConflictMessage = '';
        $filters = $this->validatedFilters();
        $this->correctionDetail = $recapService->correctionDetail(
            $this->actor(),
            $this->requiredCorrectionEmployeeId(),
            $this->correctionWorkDate,
            $filters['unitId'],
        );
        $sessions = collect($this->correctionDetail['sessions'] ?? []);
        $session = $preferredOccurrenceKey === null || $preferredOccurrenceKey === ''
            ? $sessions->first()
            : $sessions->firstWhere('occurrence_key', $preferredOccurrenceKey);
        $session ??= $sessions->first();

        if (is_array($session)) {
            $this->selectedOccurrenceKey = (string) $session['occurrence_key'];
            $this->fillSessionDecision($session);
        } else {
            $this->selectedOccurrenceKey = '';
            $this->sessionStatus = '';
            $this->sessionReason = null;
            $this->sessionDecisionToken = '';
        }

        $dailyDecision = $this->correctionDetail['daily_decision'] ?? null;
        $this->dailyStatus = is_array($dailyDecision) ? (string) $dailyDecision['status'] : '';
        $this->dailyReason = is_array($dailyDecision) ? $this->nullableReason($dailyDecision['reason'] ?? null) : null;
        $this->dailyDecisionToken = is_array($dailyDecision)
            ? (string) ($dailyDecision['decision_token'] ?? '')
            : '';
    }

    /** @param array<string,mixed> $session */
    private function fillSessionDecision(array $session): void
    {
        $decision = $session['administrative_decision'] ?? null;
        $this->sessionStatus = is_array($decision) ? (string) $decision['status'] : '';
        $this->sessionReason = is_array($decision) ? $this->nullableReason($decision['reason'] ?? null) : null;
        $this->sessionDecisionToken = is_array($decision)
            ? (string) ($decision['decision_token'] ?? '')
            : '';
    }

    private function nullableReason(mixed $reason): ?string
    {
        if (! is_scalar($reason)) {
            return null;
        }

        $normalized = trim((string) $reason);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizedReason(?string $reason): ?string
    {
        return $this->nullableReason($reason);
    }

    private function requiredCorrectionEmployeeId(): int
    {
        abort_unless(is_int($this->correctionEmployeeId) && $this->correctionEmployeeId > 0, 404);

        return $this->correctionEmployeeId;
    }
}
