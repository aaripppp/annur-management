<?php

namespace App\Livewire;

use App\Enums\AttendanceScheduleMode;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\AttendanceGroupAllowedShiftService;
use App\Services\AttendanceGroupWorkScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class AttendanceGroupWorkScheduleManagement extends Component
{
    #[Locked]
    public ?int $selectedGroupId = null;

    #[Locked]
    public ?int $selectedRuleUnitId = null;

    #[Locked]
    public bool $isRevisionForm = false;

    public bool $isFormOpen = false;

    public bool $isDetailOpen = false;

    public bool $isConfirmationOpen = false;

    public bool $isDeleteConfirmationOpen = false;

    #[Locked]
    public ?string $pendingDeleteRevisionKey = null;

    /** @var array{scope_label:string,effective_from:string}|array{} */
    #[Locked]
    public array $deleteConfirmationSummary = [];

    public ?int $formUnitId = null;

    public string $effectiveFrom = '';

    public string $changeReason = '';

    /** @var list<array{weekday:int,is_working_day:bool,work_shift_id:string}> */
    public array $days = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $confirmationSummary = [];

    #[Locked]
    public ?string $confirmationToken = null;

    public string $copyMessage = '';

    public string $scopeNotice = '';

    public bool $isAllowedShiftFormOpen = false;

    /** @var list<string> */
    public array $allowedShiftIds = [];

    /** @var list<string> */
    public array $orderedAllowedShiftIds = [];

    /** @var list<string> */
    #[Locked]
    public array $inactiveAllowedShiftIds = [];

    /** @var list<string> */
    public array $releasedAllowedShiftIds = [];

    #[Locked]
    public ?string $allowedShiftStateVersion = null;

    #[Locked]
    public ?int $allowedShiftGroupId = null;

    public function mount(): void
    {
        $this->authorize('viewAny', AttendanceGroupWorkSchedule::class);
        $this->selectedGroupId = AttendanceGroup::query()->active()->orderBy('id')->value('id');
        $this->resetDays();
    }

    public function selectGroup(int $groupId): void
    {
        $this->authorize('viewAny', AttendanceGroupWorkSchedule::class);
        $group = AttendanceGroup::query()->active()->findOrFail($groupId);

        $this->selectedGroupId = $group->id;
        $this->selectedRuleUnitId = null;
        $this->formUnitId = null;
        $this->closeForm();
        $this->closeDetail();
        $this->closeAllowedShiftForm();
    }

    public function openForm(AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('create', AttendanceGroupWorkSchedule::class);
        $this->assertEligibleSelectedGroup();
        $this->closeDetail();

        $group = $this->selectedGroup();
        $history = $service->history($group->id);
        $this->formUnitId = null;
        $this->isRevisionForm = false;
        $this->effectiveFrom = $history->isEmpty() ? $this->today() : $this->suggestedEffectiveDate($history, $this->today());
        $this->changeReason = '';
        $this->copyMessage = '';
        $this->scopeNotice = $service->effectiveRevision($group->id, $this->today())->isNotEmpty()
            ? 'Scope ini sudah memiliki aturan aktif. Gunakan Edit/Revisi pada daftar aturan untuk mengubahnya.'
            : '';
        $this->resetDays();
        $this->invalidateConfirmation();
        $this->isFormOpen = true;
        $this->resetValidation();
    }

    public function openScopeForm(?int $schoolUnitId, AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('create', AttendanceGroupWorkSchedule::class);
        $this->assertEligibleSelectedGroup();
        $this->assertSelectableUnit($schoolUnitId);
        $this->closeDetail();

        $group = $this->selectedGroup();
        $editable = $this->editableRevision($service, $group, $schoolUnitId, $this->today());

        if ($editable->count() !== 7) {
            throw ValidationException::withMessages([
                'formUnitId' => 'Aturan pada scope ini hanya tersedia sebagai riwayat dan tidak dapat direvisi.',
            ]);
        }

        $this->formUnitId = $schoolUnitId;
        $this->isRevisionForm = true;
        $this->days = $this->mapDraftDays($editable);
        $this->effectiveFrom = $this->suggestedEffectiveDate($service->history($group->id, $schoolUnitId), $this->today());
        $this->changeReason = '';
        $this->copyMessage = '';
        $this->scopeNotice = 'Revisi akan mempertahankan seluruh riwayat aturan pada scope ini.';
        $this->invalidateConfirmation();
        $this->isFormOpen = true;
        $this->resetValidation();
    }

    public function updatedFormUnitId(mixed $value): void
    {
        $unitId = $value === null || $value === '' ? null : (int) $value;
        $service = app(AttendanceGroupWorkScheduleService::class);

        $this->assertEligibleSelectedGroup();
        $this->assertSelectableUnit($unitId);
        $this->invalidateConfirmation();

        if ($this->isRevisionForm) {
            return;
        }

        $group = $this->selectedGroup();
        $history = $service->history($group->id, $unitId);
        $this->effectiveFrom = $history->isEmpty() ? $this->today() : $this->suggestedEffectiveDate($history, $this->today());
        $this->copyMessage = '';

        $current = $service->effectiveRevision($group->id, $this->today(), $unitId);
        $this->scopeNotice = $current->isNotEmpty()
            ? 'Scope ini sudah memiliki aturan aktif. Tutup form ini dan gunakan Edit/Revisi pada daftar aturan.'
            : ($history->isNotEmpty()
                ? 'Scope ini memiliki riwayat aturan. Tutup form ini dan gunakan Edit/Revisi untuk mengubahnya.'
                : '');
    }

    public function openDetail(?int $schoolUnitId = null): void
    {
        $this->authorize('viewAny', AttendanceGroupWorkSchedule::class);
        $this->closeForm();
        $this->selectedRuleUnitId = $schoolUnitId;
        $this->isDetailOpen = true;
    }

    public function closeDetail(): void
    {
        $this->isDetailOpen = false;
    }

    public function closeForm(): void
    {
        $this->isFormOpen = false;
        $this->isRevisionForm = false;
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    public function cancelConfirmation(): void
    {
        $this->invalidateConfirmation();
    }

    public function openDeleteConfirmation(string $revisionKey): void
    {
        $this->authorize('deleteFuture', AttendanceGroupWorkSchedule::class);
        $rows = AttendanceGroupWorkSchedule::query()
            ->where('attendance_group_id', $this->requiredGroupId())
            ->where('revision_key', $revisionKey)
            ->orderBy('weekday')
            ->get();
        $first = $rows->first();

        if ($rows->count() !== 7
            || ! $first instanceof AttendanceGroupWorkSchedule
            || ! CarbonImmutable::parse((string) $first->effective_from)->gt(CarbonImmutable::parse($this->today()))) {
            throw ValidationException::withMessages([
                'deletion' => 'Hanya aturan berstatus Akan Berlaku yang dapat dihapus permanen.',
            ]);
        }

        $this->pendingDeleteRevisionKey = $revisionKey;
        $schoolUnitId = $first->getAttribute('school_unit_id');
        $this->deleteConfirmationSummary = [
            'scope_label' => $this->scopeLabel($schoolUnitId === null ? null : (int) $schoolUnitId, SchoolUnit::query()->get()->keyBy('id')),
            'effective_from' => $this->formatDate($first->effective_from),
        ];
        $this->isDeleteConfirmationOpen = true;
        $this->resetErrorBag('deletion');
    }

    public function cancelDeleteConfirmation(): void
    {
        $this->isDeleteConfirmationOpen = false;
        $this->pendingDeleteRevisionKey = null;
        $this->deleteConfirmationSummary = [];
        $this->resetErrorBag('deletion');
    }

    public function openAllowedShiftForm(AttendanceGroupAllowedShiftService $service): void
    {
        $group = $this->selectedGroup();
        $this->authorize('update', $group);
        $this->assertShiftModeGroup($group);

        $this->closeForm();
        $this->closeDetail();
        $this->allowedShiftGroupId = $group->id;
        $allowedShifts = $service->allowedShifts($group->id);
        $this->orderedAllowedShiftIds = $allowedShifts
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->values()
            ->all();
        $this->allowedShiftIds = $allowedShifts
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->values()
            ->all();
        $this->inactiveAllowedShiftIds = $allowedShifts
            ->where('is_active', false)
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->values()
            ->all();
        $this->releasedAllowedShiftIds = [];
        $this->allowedShiftStateVersion = $service->stateVersion($group->id);
        $this->isAllowedShiftFormOpen = true;
        $this->resetValidation();
    }

    public function closeAllowedShiftForm(): void
    {
        $this->isAllowedShiftFormOpen = false;
        $this->allowedShiftGroupId = null;
        $this->allowedShiftStateVersion = null;
        $this->allowedShiftIds = [];
        $this->orderedAllowedShiftIds = [];
        $this->inactiveAllowedShiftIds = [];
        $this->releasedAllowedShiftIds = [];
        $this->resetValidation();
    }

    public function updatedAllowedShiftIds(mixed $value = null, ?string $key = null): void
    {
        $group = $this->selectedGroup();
        $this->authorize('update', $group);
        $this->assertShiftModeGroup($group);
        $this->assertAllowedShiftFormAvailable($group);
        $this->synchronizeAllowedShiftOrder();
        $this->resetErrorBag(['allowedShiftIds', 'allowed_shifts']);
    }

    public function moveAllowedShiftUp(int $shiftId): void
    {
        $this->moveAllowedShift($shiftId, -1);
    }

    public function moveAllowedShiftDown(int $shiftId): void
    {
        $this->moveAllowedShift($shiftId, 1);
    }

    public function toggleAllowedShiftRelease(int $shiftId): void
    {
        $group = $this->selectedGroup();
        $this->authorize('update', $group);
        $this->assertShiftModeGroup($group);

        $this->assertAllowedShiftFormAvailable($group);

        $shift = $group->allowedShifts()->whereKey($shiftId)->first();

        if (! $shift instanceof WorkShift) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Shift tersebut bukan bagian dari konfigurasi kelompok ini.',
            ]);
        }

        if ($shift->is_active) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Hanya shift nonaktif yang dapat dilepas dari riwayat konfigurasi.',
            ]);
        }

        $shiftKey = (string) $shiftId;
        $this->releasedAllowedShiftIds = in_array($shiftKey, $this->releasedAllowedShiftIds, true)
            ? array_values(array_diff($this->releasedAllowedShiftIds, [$shiftKey]))
            : [...$this->releasedAllowedShiftIds, $shiftKey];
        $this->resetErrorBag('allowed_shifts');
    }

    public function saveAllowedShifts(AttendanceGroupAllowedShiftService $service): void
    {
        $group = $this->selectedGroup();
        $this->authorize('update', $group);
        $this->assertShiftModeGroup($group);
        $this->assertAllowedShiftFormAvailable($group);
        $this->synchronizeAllowedShiftOrder();

        $this->validate([
            'allowedShiftIds' => ['array'],
            'allowedShiftIds.*' => ['integer', 'distinct', 'exists:work_shifts,id'],
            'orderedAllowedShiftIds' => ['array'],
            'orderedAllowedShiftIds.*' => ['integer', 'distinct', 'exists:work_shifts,id'],
            'releasedAllowedShiftIds' => ['array'],
            'releasedAllowedShiftIds.*' => ['integer', 'distinct', 'exists:work_shifts,id'],
        ], [
            'allowedShiftIds.*.exists' => 'Sebagian shift tidak ditemukan.',
            'allowedShiftIds.*.distinct' => 'Shift yang sama tidak boleh dipilih dua kali.',
            'orderedAllowedShiftIds.*.exists' => 'Sebagian urutan shift tidak ditemukan.',
            'orderedAllowedShiftIds.*.distinct' => 'Urutan shift tidak boleh memuat ID yang sama.',
            'releasedAllowedShiftIds.*.exists' => 'Sebagian shift tidak ditemukan.',
        ]);

        if ($this->allowedShiftStateVersion === null) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Sesi pengaturan shift tidak valid. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        $releasedShiftIds = array_map('intval', $this->releasedAllowedShiftIds);
        $orderedShiftIds = collect($this->orderedAllowedShiftIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->reject(fn (int $id): bool => in_array($id, $releasedShiftIds, true))
            ->values()
            ->all();

        $service->syncOrdered(
            $group->id,
            $orderedShiftIds,
            $releasedShiftIds,
            $this->allowedShiftStateVersion,
        );

        $this->closeAllowedShiftForm();
        $this->dispatch('annur-toast', message: 'Shift yang diizinkan berhasil disimpan.', type: 'success');
    }

    public function confirmPermanentDeletion(AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('deleteFuture', AttendanceGroupWorkSchedule::class);
        $revisionKey = $this->pendingDeleteRevisionKey;

        if ($revisionKey === null || ! $this->isDeleteConfirmationOpen) {
            throw ValidationException::withMessages([
                'deletion' => 'Konfirmasi penghapusan tidak tersedia atau sudah diproses.',
            ]);
        }

        $service->deleteFutureRevision($this->requiredGroupId(), $revisionKey, (int) auth()->id());
        $this->isDeleteConfirmationOpen = false;
        $this->pendingDeleteRevisionKey = null;
        $this->deleteConfirmationSummary = [];
        $this->closeDetail();
        $this->dispatch('annur-toast', message: 'Aturan jam kerja masa depan berhasil dihapus permanen.', type: 'success');
    }

    public function updatedDays(mixed $value, ?string $key = null): void
    {
        if ($key === null) {
            $this->invalidateConfirmation();

            return;
        }

        $parts = explode('.', $key);
        $index = (int) ($parts[0] ?? -1);
        $field = $parts[1] ?? '';

        if ($field === 'is_working_day' && isset($this->days[$index]) && ! $this->days[$index]['is_working_day']) {
            $this->days[$index]['work_shift_id'] = '';
        }

        $this->invalidateConfirmation();
    }

    public function copyMondayToWeekdays(): void
    {
        $monday = collect($this->days)->firstWhere('weekday', 1);

        if (! is_array($monday)) {
            return;
        }

        foreach ($this->days as $index => $day) {
            if ($day['weekday'] >= 2 && $day['weekday'] <= 5) {
                $this->days[$index]['is_working_day'] = $monday['is_working_day'];
                $this->days[$index]['work_shift_id'] = $monday['work_shift_id'];
            }
        }

        $this->copyMessage = 'Senin disalin ke Selasa–Jumat. Sabtu dan Minggu tidak diubah.';
        $this->invalidateConfirmation();
    }

    public function copyFromGlobal(AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('create', AttendanceGroupWorkSchedule::class);
        $this->assertEligibleSelectedGroup();

        if ($this->formUnitId === null) {
            throw ValidationException::withMessages([
                'formUnitId' => 'Salin dari Semua Unit hanya tersedia untuk aturan khusus unit.',
            ]);
        }

        $this->assertSelectableUnit($this->formUnitId);
        $global = $service->effectiveRevision($this->requiredGroupId(), $this->effectiveFrom === '' ? $this->today() : $this->effectiveFrom);

        if ($global->count() !== 7) {
            $this->copyMessage = 'Belum ada jadwal Semua Unit lengkap yang dapat disalin pada tanggal ini.';
            $this->invalidateConfirmation();

            return;
        }

        $shiftIds = $global->pluck('work_shift_id')->filter()->unique()->values()->all();
        $availableShiftIds = WorkShift::query()
            ->active()
            ->availableForUnit($this->formUnitId)
            ->whereKey($shiftIds)
            ->pluck('id')
            ->all();

        if (count($availableShiftIds) !== count($shiftIds)) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Sebagian shift pada jadwal Semua Unit tidak valid untuk unit ini. Pilih shift global aktif atau shift milik unit ini.',
            ]);
        }

        $this->days = $this->mapDraftDays($global);
        $this->copyMessage = 'Jadwal Semua Unit disalin ke draft unit. Sabtu dan Minggu ikut tersalin; periksa kembali sebelum preview.';
        $this->invalidateConfirmation();
        $this->resetValidation(['days', 'work_shift_id']);
    }

    public function preview(AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('create', AttendanceGroupWorkSchedule::class);
        $validated = $this->validatedForm();

        if (! $this->isRevisionForm) {
            $existing = $service->effectiveRevision($this->requiredGroupId(), $validated['effectiveFrom'], $validated['unit_id']);

            if ($existing->count() === 7) {
                throw ValidationException::withMessages([
                    'formUnitId' => 'Scope ini sudah memiliki aturan pada tanggal tersebut. Gunakan Edit/Revisi pada daftar aturan.',
                ]);
            }
        }

        $summary = $service->preview(
            $this->requiredGroupId(),
            $validated['days'],
            $validated['effectiveFrom'],
            $validated['changeReason'],
            (int) auth()->id(),
            $validated['unit_id'],
        );

        $this->confirmationSummary = $summary;
        $this->issueConfirmation($this->formFingerprint($validated), $summary['state_version']);
    }

    public function confirm(AttendanceGroupWorkScheduleService $service): void
    {
        $this->authorize('create', AttendanceGroupWorkSchedule::class);
        $validated = $this->validatedForm();
        $isRevision = (bool) ($this->confirmationSummary['is_revision'] ?? false);
        $stateVersion = $this->consumeConfirmation($this->formFingerprint($validated));

        $service->saveRevision(
            $this->requiredGroupId(),
            $validated['days'],
            $validated['effectiveFrom'],
            $validated['changeReason'],
            (int) auth()->id(),
            $stateVersion,
            $validated['unit_id'],
        );

        $this->isFormOpen = false;
        $this->isRevisionForm = false;
        $this->confirmationSummary = [];
        $this->copyMessage = '';
        $this->scopeNotice = '';
        $this->dispatch(
            'annur-toast',
            message: $isRevision ? 'Jam kerja berhasil diperbarui.' : 'Jam kerja berhasil disimpan.',
            type: 'success',
        );
    }

    public function render(AttendanceGroupWorkScheduleService $service, AttendanceGroupAllowedShiftService $allowedShiftService): View
    {
        $this->authorize('viewAny', AttendanceGroupWorkSchedule::class);
        $today = $this->today();
        $groups = AttendanceGroup::query()->active()->orderBy('id')->get();
        $selectedGroup = $groups->firstWhere('id', $this->selectedGroupId);
        $units = SchoolUnit::query()->orderBy('name')->orderBy('code')->get()->keyBy('id');
        $activeUnits = $units->where('is_active', true)->values();
        $eligible = $selectedGroup !== null && $this->isEligible($selectedGroup);

        $allowedShiftConfig = collect();
        $activeShiftOptions = collect();
        $orderedAllowedShiftOptions = collect();
        $unselectedActiveShiftOptions = collect();

        if ($selectedGroup !== null && $selectedGroup->schedule_mode->value === 'shift') {
            $allowedShiftConfig = $allowedShiftService->allowedShifts($selectedGroup->id);
            $activeShiftOptions = WorkShift::query()
                ->active()
                ->with('schoolUnit:id,code,name')
                ->orderBy('school_unit_id')
                ->orderBy('start_time')
                ->orderBy('id')
                ->get();

            if ($this->isAllowedShiftFormOpen) {
                $orderedShiftModels = WorkShift::query()
                    ->whereKey($this->orderedAllowedShiftIds)
                    ->with('schoolUnit:id,code,name')
                    ->get()
                    ->keyBy('id');
                $orderedAllowedShiftOptions = collect($this->orderedAllowedShiftIds)
                    ->map(fn (mixed $id): ?WorkShift => $orderedShiftModels->get((int) $id))
                    ->filter()
                    ->values();
                $selectedShiftIds = collect($this->allowedShiftIds)
                    ->map(fn (mixed $id): int => (int) $id);
                $unselectedActiveShiftOptions = $activeShiftOptions
                    ->reject(fn (WorkShift $shift): bool => $selectedShiftIds->contains($shift->id))
                    ->values();
            }
        }

        $ruleCards = collect();
        $historyEntries = collect();
        $scopeData = collect();

        if ($eligible) {
            $unitIdsWithRules = AttendanceGroupWorkSchedule::query()
                ->where('attendance_group_id', $selectedGroup->id)
                ->whereNotNull('school_unit_id')
                ->distinct()
                ->orderBy('school_unit_id')
                ->pluck('school_unit_id');
            $scopes = collect([null])->merge(
                $units->filter(fn (SchoolUnit $unit): bool => $unitIdsWithRules->contains($unit->id))->keys()->all(),
            );

            $scopeData = $scopes->mapWithKeys(function (?int $unitId) use ($service, $selectedGroup, $units, $today): array {
                $unit = $unitId === null ? null : $units->get($unitId);
                $effective = $service->effectiveRevision($selectedGroup->id, $today, $unitId);
                $history = $service->history($selectedGroup->id, $unitId);
                $key = $this->scopeKey($unitId);

                return [$key => [
                    'unit_id' => $unitId,
                    'unit' => $unit,
                    'scope_key' => $key,
                    'scope_label' => $this->scopeLabel($unitId, $units),
                    'scope_badge' => $unitId === null ? 'Default' : 'Khusus Unit',
                    'effective' => $effective,
                    'history' => $history,
                    'editable' => $this->editableRevision($service, $selectedGroup, $unitId, $today),
                ]];
            });

            $ruleCards = $scopeData->map(fn (array $data): array => [
                'unit_id' => $data['unit_id'],
                'scope_key' => $data['scope_key'],
                'scope_label' => $data['scope_label'],
                'scope_badge' => $data['scope_badge'],
                'status' => $this->statusForScope($data['effective'], $data['history'], $today),
                'effective_from' => $this->formatDate($data['effective']->first()?->effective_from ?? $data['history']->first()?->first()?->effective_from),
                'summary' => $this->summarizeDays($data['effective']),
                'has_history' => $data['history']->isNotEmpty(),
                'is_inactive_unit' => $data['unit'] !== null && ! $data['unit']->is_active,
                'can_edit' => $data['editable']->count() === 7 && ($data['unit'] === null || $data['unit']->is_active),
            ])->values();

            $historyEntries = $scopeData->flatMap(function (array $data) use ($today): array {
                $entries = [];

                foreach ($data['history'] as $revisionKey => $rows) {
                    $first = $rows->first();
                    $entries[] = [
                        'revision_key' => (string) $revisionKey,
                        'scope_key' => $data['scope_key'],
                        'scope_label' => $data['scope_label'],
                        'scope_badge' => $data['scope_badge'],
                        'is_inactive_unit' => $data['unit'] !== null && ! $data['unit']->is_active,
                        'effective_from' => $this->formatDate($first?->effective_from),
                        'effective_until' => $first?->effective_until === null ? 'seterusnya' : $this->formatDate($first->effective_until),
                        'actor' => $first?->createdBy?->name ?? 'Sistem',
                        'reason' => (string) ($first?->change_reason ?? ''),
                        'status' => $this->revisionStatus($rows, $today),
                        'can_delete' => $this->revisionStatus($rows, $today) === 'Akan Berlaku',
                        'days' => $this->summarizeDays($rows),
                    ];
                }

                return $entries;
            })->values();
        }

        $detailKey = $this->scopeKey($this->selectedRuleUnitId);
        $selectedScope = $scopeData->get($detailKey);
        $detail = [
            'scope_label' => $selectedScope['scope_label'] ?? ($this->selectedRuleUnitId === null ? 'Semua Unit' : 'Unit tidak ditemukan'),
            'scope_badge' => $selectedScope['scope_badge'] ?? ($this->selectedRuleUnitId === null ? 'Default' : 'Khusus Unit'),
            'status' => $selectedScope === null ? 'Belum Diatur' : $this->statusForScope($selectedScope['effective'], $selectedScope['history'], $today),
            'effective_from' => $selectedScope === null ? '—' : $this->formatDate($selectedScope['effective']->first()?->effective_from ?? $selectedScope['history']->first()?->first()?->effective_from),
            'days' => $selectedScope === null ? [] : $this->detailDays($selectedScope['effective']),
            'history' => $selectedScope === null ? [] : $selectedScope['history']->map(fn (Collection $rows): array => [
                'effective_from' => $this->formatDate($rows->first()?->effective_from),
                'reason' => (string) ($rows->first()?->change_reason ?? ''),
                'status' => $this->revisionStatus($rows, $today),
            ])->values()->all(),
        ];

        if ($this->isDetailOpen && $selectedScope === null) {
            $this->isDetailOpen = false;
        }

        return view('livewire.attendance-group-work-schedule-management', [
            'groups' => $groups,
            'selectedGroup' => $selectedGroup,
            'eligible' => $eligible,
            'activeUnits' => $activeUnits,
            'units' => $units,
            'ruleCards' => $ruleCards,
            'globalCard' => $ruleCards->first(fn (array $card): bool => $card['scope_badge'] === 'Default'),
            'hasGlobalSchedule' => $ruleCards->contains(fn (array $card): bool => $card['scope_badge'] === 'Default' && $card['summary'] !== []),
            'historyEntries' => $historyEntries,
            'detail' => $detail,
            'formScopeLabel' => $this->scopeLabel($this->formUnitId, $units),
            'formShifts' => WorkShift::query()->active()->availableForUnit($this->formUnitId)->orderBy('start_time')->get(),
            'weekdayLabels' => AttendanceGroupWorkScheduleService::weekdayLabels(),
            'allowedShiftConfig' => $allowedShiftConfig,
            'activeShiftOptions' => $activeShiftOptions,
            'orderedAllowedShiftOptions' => $orderedAllowedShiftOptions,
            'unselectedActiveShiftOptions' => $unselectedActiveShiftOptions,
            'today' => $today,
        ]);
    }

    /** @return array{days:array,effectiveFrom:string,changeReason:string,unit_id:?int} */
    private function validatedForm(): array
    {
        $validated = $this->validate([
            'formUnitId' => ['nullable', 'integer', 'exists:school_units,id'],
            'days' => ['required', 'array', 'size:7'],
            'days.*.weekday' => ['required', 'integer', 'between:1,7'],
            'days.*.is_working_day' => ['required', 'boolean'],
            'days.*.work_shift_id' => ['nullable'],
            'effectiveFrom' => ['required', 'date_format:Y-m-d'],
            'changeReason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'formUnitId.exists' => 'Unit sekolah tidak ditemukan.',
            'days.size' => 'Pengaturan wajib berisi tujuh hari.',
            'effectiveFrom.required' => 'Tanggal mulai berlaku wajib diisi.',
            'changeReason.required' => 'Alasan perubahan wajib diisi.',
            'changeReason.min' => 'Alasan perubahan minimal 3 karakter.',
        ]);

        $unitId = $validated['formUnitId'] === null ? null : (int) $validated['formUnitId'];
        $this->assertSelectableUnit($unitId);
        $validated['unit_id'] = $unitId;

        return $validated;
    }

    private function assertEligibleSelectedGroup(): void
    {
        $group = $this->selectedGroup();

        if (! $this->isEligible($group)) {
            throw ValidationException::withMessages([
                'attendance_group_id' => 'Kelompok ini tidak menggunakan jadwal kerja reguler.',
            ]);
        }
    }

    private function assertShiftModeGroup(AttendanceGroup $group): void
    {
        if (! $group->is_active || $group->schedule_mode !== AttendanceScheduleMode::Shift) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Shift yang diizinkan hanya dapat diatur untuk kelompok aktif dengan mode shift.',
            ]);
        }
    }

    private function assertAllowedShiftFormAvailable(AttendanceGroup $group): void
    {
        if (! $this->isAllowedShiftFormOpen || $this->allowedShiftGroupId !== $group->id) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Form Atur Shift tidak tersedia atau sudah ditutup.',
            ]);
        }
    }

    private function synchronizeAllowedShiftOrder(): void
    {
        $retainedIds = collect([...$this->allowedShiftIds, ...$this->inactiveAllowedShiftIds])
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();
        $retainedLookup = $retainedIds->flip();
        $orderedIds = collect($this->orderedAllowedShiftIds)
            ->map(fn (mixed $id): string => (string) $id)
            ->filter(fn (string $id): bool => $retainedLookup->has($id))
            ->unique()
            ->values();

        $this->orderedAllowedShiftIds = $orderedIds
            ->merge($retainedIds->diff($orderedIds))
            ->values()
            ->all();
    }

    private function moveAllowedShift(int $shiftId, int $direction): void
    {
        $group = $this->selectedGroup();
        $this->authorize('update', $group);
        $this->assertShiftModeGroup($group);
        $this->assertAllowedShiftFormAvailable($group);
        $this->synchronizeAllowedShiftOrder();

        $shiftKey = (string) $shiftId;
        $currentIndex = array_search($shiftKey, $this->orderedAllowedShiftIds, true);

        if ($currentIndex === false) {
            throw ValidationException::withMessages([
                'allowed_shifts' => 'Shift tidak ditemukan dalam daftar urutan saat ini.',
            ]);
        }

        $targetIndex = $currentIndex + $direction;

        if ($targetIndex < 0 || $targetIndex >= count($this->orderedAllowedShiftIds)) {
            return;
        }

        [$this->orderedAllowedShiftIds[$currentIndex], $this->orderedAllowedShiftIds[$targetIndex]] = [
            $this->orderedAllowedShiftIds[$targetIndex],
            $this->orderedAllowedShiftIds[$currentIndex],
        ];
        $this->orderedAllowedShiftIds = array_values($this->orderedAllowedShiftIds);
        $this->resetErrorBag('allowed_shifts');
    }

    private function isEligible(AttendanceGroup $group): bool
    {
        return $group->is_active
            && $group->schedule_mode->value === 'regular'
            && $group->is_attendance_required;
    }

    private function assertSelectableUnit(?int $unitId): void
    {
        if ($unitId === null) {
            return;
        }

        $unit = SchoolUnit::query()->find($unitId);

        if ($unit === null) {
            throw ValidationException::withMessages(['formUnitId' => 'Unit sekolah tidak ditemukan.']);
        }

        if (! $unit->is_active) {
            throw ValidationException::withMessages(['formUnitId' => 'Unit sekolah nonaktif tidak dapat dikonfigurasi. Riwayatnya tetap dapat dilihat.']);
        }
    }

    private function selectedGroup(): AttendanceGroup
    {
        return AttendanceGroup::query()->findOrFail($this->requiredGroupId());
    }

    private function requiredGroupId(): int
    {
        if ($this->selectedGroupId === null) {
            abort(404);
        }

        return $this->selectedGroupId;
    }

    /**
     * @param  Collection<int, AttendanceGroupWorkSchedule>  $schedules
     * @return list<array{weekday:int,is_working_day:bool,work_shift_id:string}>
     */
    private function mapDraftDays(Collection $schedules): array
    {
        return $schedules
            ->sortBy('weekday')
            ->map(fn (AttendanceGroupWorkSchedule $schedule): array => [
                'weekday' => $schedule->weekday,
                'is_working_day' => $schedule->is_working_day,
                'work_shift_id' => $schedule->work_shift_id === null ? '' : (string) $schedule->work_shift_id,
            ])
            ->values()
            ->all();
    }

    private function resetDays(): void
    {
        $this->days = collect(range(1, 7))->map(fn (int $weekday): array => [
            'weekday' => $weekday,
            'is_working_day' => false,
            'work_shift_id' => '',
        ])->all();
    }

    /**
     * @param  Collection<int, Collection<int, AttendanceGroupWorkSchedule>>  $history
     */
    private function suggestedEffectiveDate(Collection $history, string $today): string
    {
        $candidate = CarbonImmutable::parse($today)->addDay();
        $latestFrom = $history->first()?->first()?->effective_from;

        if ($latestFrom !== null) {
            $afterLatest = CarbonImmutable::parse((string) $latestFrom)->addDay();

            if ($afterLatest->gt($candidate)) {
                $candidate = $afterLatest;
            }
        }

        return $candidate->toDateString();
    }

    /** @return Collection<int, AttendanceGroupWorkSchedule> */
    private function editableRevision(
        AttendanceGroupWorkScheduleService $service,
        AttendanceGroup $group,
        ?int $unitId,
        string $today,
    ): Collection {
        $current = $service->effectiveRevision($group->id, $today, $unitId)->sortBy('weekday')->values();

        if ($current->count() === 7) {
            return $current;
        }

        $future = $service->history($group->id, $unitId)->first();
        $from = $future?->first()?->effective_from;

        if ($future !== null
            && $future->count() === 7
            && $from !== null
            && $from->toDateString() > $today) {
            return $future->sortBy('weekday')->values();
        }

        return collect();
    }

    /**
     * @param  Collection<int, AttendanceGroupWorkSchedule>  $schedules
     * @return list<array{weekday:int,day:string,is_working_day:bool,shift:string,time:string,late_tolerance_minutes:int,note:string}>
     */
    private function detailDays(Collection $schedules): array
    {
        return $schedules
            ->sortBy('weekday')
            ->map(function (AttendanceGroupWorkSchedule $schedule): array {
                $shift = $schedule->workShift;

                return [
                    'weekday' => $schedule->weekday,
                    'day' => AttendanceGroupWorkScheduleService::weekdayLabels()[$schedule->weekday],
                    'is_working_day' => $schedule->is_working_day,
                    'shift' => $shift === null ? 'Shift tidak tersedia' : $shift->code.' — '.$shift->name,
                    'time' => $shift === null ? '—' : $this->shiftTime($shift),
                    'late_tolerance_minutes' => $schedule->late_tolerance_minutes,
                    'note' => $schedule->weekday === 6
                        ? 'Sabtu diatur terpisah dari Senin–Jumat.'
                        : ($schedule->weekday === 7 ? 'Minggu dapat ditetapkan Libur.' : ''),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AttendanceGroupWorkSchedule>  $schedules
     * @return list<array{label:string,value:string}>
     */
    private function summarizeDays(Collection $schedules): array
    {
        $byWeekday = $schedules->sortBy('weekday')->keyBy('weekday');
        $labels = AttendanceGroupWorkScheduleService::weekdayLabels();
        $segments = [];
        $current = null;

        foreach (array_merge(range(1, 5), [6, 7]) as $weekday) {
            $summary = $this->daySummary($byWeekday->get($weekday));

            if ($weekday <= 5) {
                if ($current !== null && $current['value'] === $summary && $weekday === $current['end'] + 1) {
                    $current['end'] = $weekday;

                    continue;
                }

                if ($current !== null) {
                    $segments[] = [
                        'label' => $current['start'] === $current['end']
                            ? $labels[$current['start']]
                            : $labels[$current['start']].'–'.$labels[$current['end']],
                        'value' => $current['value'],
                    ];
                }

                $current = ['start' => $weekday, 'end' => $weekday, 'value' => $summary];

                continue;
            }

            if ($current !== null) {
                $segments[] = [
                    'label' => $current['start'] === $current['end']
                        ? $labels[$current['start']]
                        : $labels[$current['start']].'–'.$labels[$current['end']],
                    'value' => $current['value'],
                ];
                $current = null;
            }

            $segments[] = ['label' => $labels[$weekday], 'value' => $summary];
        }

        if ($current !== null) {
            $segments[] = [
                'label' => $current['start'] === $current['end']
                    ? $labels[$current['start']]
                    : $labels[$current['start']].'–'.$labels[$current['end']],
                'value' => $current['value'],
            ];
        }

        return $segments;
    }

    private function daySummary(?AttendanceGroupWorkSchedule $schedule): string
    {
        if ($schedule === null) {
            return 'Hari tidak tersedia';
        }

        if (! $schedule->is_working_day) {
            return 'Libur';
        }

        $shift = $schedule->workShift;

        if ($shift === null) {
            return 'Shift tidak tersedia';
        }

        return $this->shiftTime($shift).' · Toleransi '.$schedule->late_tolerance_minutes.' mnt';
    }

    /**
     * @param  Collection<int, AttendanceGroupWorkSchedule>  $effective
     * @param  Collection<int, Collection<int, AttendanceGroupWorkSchedule>>  $history
     */
    private function statusForScope(Collection $effective, Collection $history, string $today): string
    {
        if ($effective->count() === 7) {
            return 'Aktif';
        }

        $hasFuture = $history->contains(function (Collection $rows) use ($today): bool {
            $from = $rows->first()?->effective_from;

            return $from !== null && $from->toDateString() > $today;
        });

        return $hasFuture ? 'Akan Berlaku' : 'Belum Diatur';
    }

    /** @param Collection<int, AttendanceGroupWorkSchedule> $rows */
    private function revisionStatus(Collection $rows, string $today): string
    {
        $first = $rows->first();
        $from = $first?->effective_from;

        if ($first === null || $from === null) {
            return 'Riwayat';
        }

        $until = $first->effective_until;

        if ($first->cancelled_at !== null || ($until !== null && $until->toDateString() <= $today)) {
            return 'Riwayat';
        }

        if ($from->toDateString() > $today) {
            return 'Akan Berlaku';
        }

        return $from->toDateString() <= $today && ($until === null || $until->toDateString() > $today)
            ? 'Aktif'
            : 'Riwayat';
    }

    /** @param Collection<int, SchoolUnit> $units */
    private function scopeLabel(?int $unitId, Collection $units): string
    {
        if ($unitId === null) {
            return 'Semua Unit';
        }

        return $units->get($unitId)?->displayLabel() ?? 'Unit tidak ditemukan';
    }

    private function scopeKey(?int $unitId): string
    {
        return $unitId === null ? 'global' : 'unit-'.$unitId;
    }

    private function formatDate(mixed $date): string
    {
        return $date === null ? '—' : CarbonImmutable::parse((string) $date)->format('d M Y');
    }

    private function shiftTime(WorkShift $shift): string
    {
        return substr((string) $shift->start_time, 0, 5)
            .'–'.substr((string) $shift->end_time, 0, 5)
            .($shift->ends_next_day ? ' · Lintas Hari' : '');
    }

    /** @param array<string, mixed> $validated */
    private function formFingerprint(array $validated): string
    {
        return $this->fingerprint([
            'group_id' => $this->selectedGroupId,
            'school_unit_id' => $validated['unit_id'],
            'is_revision' => $this->isRevisionForm,
            'days' => $validated['days'],
            'effective_from' => $validated['effectiveFrom'],
            'reason' => trim($validated['changeReason']),
        ]);
    }

    /** @param array<string, mixed> $payload */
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
            'school_unit_id' => $this->formUnitId,
            'is_revision' => $this->isRevisionForm,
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
            && ($confirmation['school_unit_id'] ?? null) === $this->formUnitId
            && ($confirmation['is_revision'] ?? null) === $this->isRevisionForm
            && ($confirmation['user_id'] ?? null) === auth()->id()
            && ($confirmation['expires_at'] ?? 0) >= now()->timestamp;

        if (! $valid) {
            $this->invalidateConfirmation();
            throw ValidationException::withMessages(['confirmation' => 'Pratinjau berubah atau kedaluwarsa. Silakan preview ulang.']);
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
        return 'attendance-group-work-schedule-confirmation.'.$token;
    }

    private function today(): string
    {
        return CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->toDateString();
    }
}
