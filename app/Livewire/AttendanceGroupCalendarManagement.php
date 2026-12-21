<?php

namespace App\Livewire;

use App\Enums\AttendanceGroupDateRuleType;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\AttendanceGroupDateRuleService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class AttendanceGroupCalendarManagement extends Component
{
    #[Locked]
    public ?int $selectedGroupId = null;

    #[Locked]
    public ?int $schoolUnitId = null;

    public string $calendarMonth = '';

    /** @var list<string> */
    public array $selectedDates = [];

    public bool $isActionModalOpen = false;

    public bool $isConfirmationOpen = false;

    public string $actionType = '';

    public string $workShiftId = '';

    public string $reason = '';

    /** @var array<string, mixed> */
    #[Locked]
    public array $confirmationSummary = [];

    #[Locked]
    public ?string $confirmationToken = null;

    public function mount(): void
    {
        $this->authorize('viewAny', AttendanceGroupDateRule::class);
        $this->calendarMonth = $this->today()->format('Y-m');
        $this->selectedGroupId = AttendanceGroup::query()
            ->active()
            ->where('schedule_mode', 'regular')
            ->where('is_attendance_required', true)
            ->orderBy('id')
            ->value('id');
    }

    public function selectGroup(int $groupId): void
    {
        $this->authorize('viewAny', AttendanceGroupDateRule::class);
        AttendanceGroup::query()
            ->active()
            ->where('schedule_mode', 'regular')
            ->where('is_attendance_required', true)
            ->findOrFail($groupId);
        $this->selectedGroupId = $groupId;
        $this->resetSelection();
    }

    public function selectSchoolUnit(?int $schoolUnitId): void
    {
        $this->authorize('viewAny', AttendanceGroupDateRule::class);

        if ($schoolUnitId !== null && ! SchoolUnit::query()->where('is_active', true)->whereKey($schoolUnitId)->exists()) {
            throw ValidationException::withMessages(['school_unit_id' => 'Unit sekolah aktif tidak ditemukan.']);
        }

        $this->schoolUnitId = $schoolUnitId;
        $this->resetSelection();
    }

    public function updatedSelectedGroupId(): void
    {
        $this->resetSelection();
    }

    public function updatedCalendarMonth(): void
    {
        $this->resetSelection();
    }

    public function previousMonth(): void
    {
        $this->moveMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->moveMonth(1);
    }

    public function selectDate(string $date): void
    {
        $this->authorize('create', AttendanceGroupDateRule::class);
        $day = CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
        [$start, $end] = $this->calendarBounds();

        if ($day->lt($this->today()) || $day->lt($start) || $day->gt($end) || $day->format('Y-m') !== $this->calendarMonth) {
            return;
        }

        if (in_array($date, $this->selectedDates, true)) {
            $this->selectedDates = array_values(array_filter($this->selectedDates, fn (string $selected): bool => $selected !== $date));
        } elseif (count($this->selectedDates) < AttendanceGroupDateRuleService::MAX_DATES) {
            $this->selectedDates[] = $date;
            sort($this->selectedDates);
        }

        $this->invalidateConfirmation();
    }

    public function openAction(string $type, AttendanceGroupDateRuleService $service): void
    {
        $this->authorize('create', AttendanceGroupDateRule::class);
        $ruleType = AttendanceGroupDateRuleType::from($type);

        if ($this->selectedDates === []) {
            throw ValidationException::withMessages(['dates' => 'Pilih minimal satu tanggal.']);
        }

        $schoolUnitId = $this->validatedSchoolUnitId();
        $this->selectedEligibleGroup();
        $this->actionType = $ruleType->value;
        $this->reason = '';
        $defaultShiftId = $ruleType === AttendanceGroupDateRuleType::Working
            ? $service->defaultShiftId($this->requiredGroupId(), $this->selectedDates, $schoolUnitId)
            : null;
        $this->workShiftId = $defaultShiftId !== null && $this->shiftAvailableForScope($defaultShiftId, $schoolUnitId)
            ? (string) $defaultShiftId
            : '';
        $this->invalidateConfirmation();
        $this->isActionModalOpen = true;
        $this->resetValidation();
    }

    public function closeAction(): void
    {
        $this->isActionModalOpen = false;
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function preview(AttendanceGroupDateRuleService $service): void
    {
        $this->authorize('create', AttendanceGroupDateRule::class);
        $validated = $this->validatedAction();
        $schoolUnitId = $this->validatedSchoolUnitId();
        $summary = $service->preview(
            $this->requiredGroupId(),
            $this->selectedDates,
            $validated['actionType'],
            $validated['actionType'] === AttendanceGroupDateRuleType::Working->value ? (int) $validated['workShiftId'] : null,
            $validated['reason'],
            (int) auth()->id(),
            $schoolUnitId,
        );

        $this->confirmationSummary = $summary;
        $this->issueConfirmation($this->actionFingerprint($validated), $summary['state_version']);
    }

    public function confirm(AttendanceGroupDateRuleService $service): void
    {
        $this->authorize('create', AttendanceGroupDateRule::class);
        $validated = $this->validatedAction();
        $schoolUnitId = $this->validatedSchoolUnitId();
        $stateVersion = $this->consumeConfirmation($this->actionFingerprint($validated));

        $service->apply(
            $this->requiredGroupId(),
            $this->selectedDates,
            $validated['actionType'],
            $validated['actionType'] === AttendanceGroupDateRuleType::Working->value ? (int) $validated['workShiftId'] : null,
            $validated['reason'],
            (int) auth()->id(),
            $stateVersion,
            $schoolUnitId,
        );

        $message = $validated['actionType'] === AttendanceGroupDateRuleType::Holiday->value
            ? 'Tanggal bersama berhasil diliburkan.'
            : 'Tanggal bersama berhasil diatur masuk.';
        $this->isActionModalOpen = false;
        $this->resetSelection();
        $this->dispatch('annur-toast', message: $message, type: 'success');
    }

    public function cancelConfirmation(): void
    {
        $this->invalidateConfirmation();
    }

    public function render(AttendanceGroupDateRuleService $service): View
    {
        $this->authorize('viewAny', AttendanceGroupDateRule::class);
        [$start, $end] = $this->calendarBounds();
        $schoolUnitId = $this->validatedSchoolUnitId(false);
        $units = SchoolUnit::query()->where('is_active', true)->orderBy('name')->orderBy('id')->get();
        $unitLabels = $units->mapWithKeys(fn (SchoolUnit $unit): array => [$unit->id => $unit->displayLabel()])->all();
        $groups = AttendanceGroup::query()
            ->active()
            ->where('schedule_mode', 'regular')
            ->where('is_attendance_required', true)
            ->orderBy('id')
            ->get();
        $selectedGroup = $groups->firstWhere('id', $this->selectedGroupId);
        $calendar = $selectedGroup !== null && $selectedGroup->schedule_mode->value === 'regular' && $selectedGroup->is_attendance_required
            ? $service->calendar($selectedGroup->id, $start->toDateString(), $end->toDateString(), $schoolUnitId)
            : collect();
        $days = collect(range(0, 41))->map(function (int $offset) use ($start, $calendar, $unitLabels): array {
            $date = $start->addDays($offset);
            $value = $calendar->get($date->toDateString());
            /** @var AttendanceGroupDateRule|null $rule */
            $rule = $value['rule'] ?? null;
            /** @var AttendanceGroupWorkSchedule|null $weekly */
            $weekly = $value['weekly'] ?? null;
            $scopeLabel = null;
            $scopeCaption = null;
            $sourceCaption = null;

            if ($rule instanceof AttendanceGroupDateRule) {
                $status = $rule->rule_type === AttendanceGroupDateRuleType::Working ? 'Masuk' : 'Libur';
                $scopeLabel = ($value['rule_scope'] ?? null) === 'unit'
                    ? ($unitLabels[(int) $rule->school_unit_id] ?? 'Unit')
                    : 'Semua Unit';
                $scopeCaption = 'Aturan Bersama · '.$scopeLabel;
            } elseif ($weekly instanceof AttendanceGroupWorkSchedule) {
                $status = $weekly->is_working_day ? 'Masuk' : 'Libur';
                $scopeLabel = $weekly->school_unit_id === null
                    ? 'Semua Unit'
                    : ($unitLabels[(int) $weekly->school_unit_id] ?? 'Unit');
                $sourceCaption = 'Jadwal rutin · '.$scopeLabel;
            } else {
                $status = 'Tidak Ada Jadwal';
            }

            return [
                'date' => $date->toDateString(),
                'day' => $date->day,
                'in_month' => $date->format('Y-m') === $this->calendarMonth,
                'is_historic' => $date->lt($this->today()),
                'is_selected' => in_array($date->toDateString(), $this->selectedDates, true),
                'status' => $status,
                'scope_caption' => $scopeCaption,
                'source_caption' => $sourceCaption,
                'is_special' => $rule instanceof AttendanceGroupDateRule,
                'shift' => $rule?->workShift ?? $weekly?->workShift,
            ];
        });

        return view('livewire.attendance-group-calendar-management', [
            'groups' => $groups,
            'selectedGroup' => $selectedGroup,
            'units' => $units,
            'calendarDays' => $days,
            'calendarTitle' => $this->monthTitle(),
            'selectedScopeLabel' => $this->scopeLabel($schoolUnitId, $unitLabels),
            'confirmationScopeLabel' => $this->scopeLabel($this->confirmationSummary['school_unit_id'] ?? null, $unitLabels),
            'shiftOptions' => $this->shiftOptions($schoolUnitId),
        ]);
    }

    private function validatedSchoolUnitId(bool $requireActive = true): ?int
    {
        if ($this->schoolUnitId === null) {
            return null;
        }

        $unit = SchoolUnit::query()->whereKey($this->schoolUnitId)->first();

        if ($unit === null || ($requireActive && ! $unit->is_active)) {
            throw ValidationException::withMessages(['school_unit_id' => 'Unit sekolah aktif tidak ditemukan.']);
        }

        return $unit->id;
    }

    private function shiftAvailableForScope(int $shiftId, ?int $schoolUnitId): bool
    {
        return WorkShift::query()
            ->active()
            ->availableForUnit($schoolUnitId)
            ->whereKey($shiftId)
            ->exists();
    }

    /** @return list<array{id:int,label:string}> */
    private function shiftOptions(?int $schoolUnitId): array
    {
        return WorkShift::query()
            ->active()
            ->availableForUnit($schoolUnitId)
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->map(fn (WorkShift $shift): array => [
                'id' => $shift->id,
                'label' => $shift->name.' · '.$this->shiftTimeLabel($shift),
            ])
            ->all();
    }

    private function shiftTimeLabel(WorkShift $shift): string
    {
        return substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' (besok)' : '');
    }

    /** @param array<int,string> $unitLabels */
    private function scopeLabel(?int $schoolUnitId, array $unitLabels): string
    {
        return $schoolUnitId === null ? 'Semua Unit' : ($unitLabels[$schoolUnitId] ?? 'Unit');
    }

    private function canonicalScope(): string
    {
        return $this->schoolUnitId === null ? 'global' : 'unit:'.$this->schoolUnitId;
    }

    /** @return array{actionType:string,workShiftId:string,reason:string} */
    private function validatedAction(): array
    {
        return $this->validate([
            'actionType' => ['required', Rule::enum(AttendanceGroupDateRuleType::class)],
            'workShiftId' => [Rule::requiredIf($this->actionType === AttendanceGroupDateRuleType::Working->value), 'nullable', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'selectedDates' => ['required', 'array', 'min:1', 'max:'.AttendanceGroupDateRuleService::MAX_DATES],
            'selectedDates.*' => ['date_format:Y-m-d'],
        ], [
            'workShiftId.required' => 'Shift wajib dipilih untuk aturan masuk.',
            'reason.required' => 'Alasan perubahan wajib diisi.',
            'reason.min' => 'Alasan minimal 3 karakter.',
        ]);
    }

    private function selectedEligibleGroup(): AttendanceGroup
    {
        $group = AttendanceGroup::query()->findOrFail($this->requiredGroupId());
        if (! $group->is_active || ! $group->is_attendance_required || $group->schedule_mode->value !== 'regular') {
            throw ValidationException::withMessages(['attendance_group_id' => 'Kelompok ini tidak mendukung Kalender Bersama.']);
        }

        return $group;
    }

    private function moveMonth(int $months): void
    {
        $this->calendarMonth = CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth)->startOfMonth()->addMonths($months)->format('Y-m');
        $this->resetSelection();
    }

    private function resetSelection(): void
    {
        $this->selectedDates = [];
        $this->isActionModalOpen = false;
        $this->actionType = '';
        $this->workShiftId = '';
        $this->reason = '';
        $this->invalidateConfirmation();
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable} */
    private function calendarBounds(): array
    {
        $month = CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth)->startOfMonth();
        $start = $month->startOfWeek(CarbonImmutable::MONDAY);

        return [$start, $start->addDays(41)];
    }

    /** @param array<string,mixed> $validated */
    private function actionFingerprint(array $validated): string
    {
        return $this->fingerprint([
            'group_id' => $this->selectedGroupId,
            'school_unit_id' => $this->canonicalScope(),
            'user_id' => auth()->id(),
            'dates' => $this->selectedDates,
            'type' => $validated['actionType'],
            'shift_id' => $validated['workShiftId'] === '' ? null : (int) $validated['workShiftId'],
            'reason' => trim($validated['reason']),
        ]);
    }

    /** @param array<string,mixed> $payload */
    private function fingerprint(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function issueConfirmation(string $fingerprint, string $stateVersion): void
    {
        $this->forgetConfirmationToken();
        $token = Str::random(48);
        session()->put($this->confirmationSessionKey($token), [
            'fingerprint' => $fingerprint,
            'summary_fingerprint' => $this->fingerprint($this->confirmationSummary),
            'state_version' => $stateVersion,
            'group_id' => $this->selectedGroupId,
            'school_unit_id' => $this->canonicalScope(),
            'user_id' => auth()->id(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);
        $this->confirmationToken = $token;
        $this->isConfirmationOpen = true;
    }

    private function consumeConfirmation(string $fingerprint): string
    {
        $token = $this->confirmationToken;
        $confirmation = $token === null ? null : session()->get($this->confirmationSessionKey($token));
        $valid = is_array($confirmation)
            && hash_equals((string) ($confirmation['fingerprint'] ?? ''), $fingerprint)
            && hash_equals((string) ($confirmation['summary_fingerprint'] ?? ''), $this->fingerprint($this->confirmationSummary))
            && ($confirmation['group_id'] ?? null) === $this->selectedGroupId
            && hash_equals((string) ($confirmation['school_unit_id'] ?? ''), $this->canonicalScope())
            && ($confirmation['user_id'] ?? null) === auth()->id()
            && ($confirmation['expires_at'] ?? 0) >= now()->timestamp;

        if (! $valid) {
            $this->invalidateConfirmation();
            throw ValidationException::withMessages(['confirmation' => 'Preview berubah atau kedaluwarsa. Silakan preview ulang.']);
        }

        session()->forget($this->confirmationSessionKey($token));
        $this->confirmationToken = null;
        $this->isConfirmationOpen = false;

        return (string) $confirmation['state_version'];
    }

    private function invalidateConfirmation(): void
    {
        $this->forgetConfirmationToken();
        $this->isConfirmationOpen = false;
        $this->confirmationSummary = [];
    }

    private function forgetConfirmationToken(): void
    {
        if ($this->confirmationToken !== null) {
            session()->forget($this->confirmationSessionKey($this->confirmationToken));
        }
        $this->confirmationToken = null;
    }

    private function confirmationSessionKey(string $token): string
    {
        return 'attendance-group-calendar-confirmation.'.$token;
    }

    private function requiredGroupId(): int
    {
        return $this->selectedGroupId ?? abort(404);
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }

    private function monthTitle(): string
    {
        $month = CarbonImmutable::createFromFormat('Y-m', $this->calendarMonth);
        $names = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return $names[$month->month].' '.$month->year;
    }
}
