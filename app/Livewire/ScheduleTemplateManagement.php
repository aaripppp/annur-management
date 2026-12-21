<?php

namespace App\Livewire;

use App\Enums\EmploymentType;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\ScheduleTemplateService;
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
class ScheduleTemplateManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public string $unitFilter = '';

    public string $employmentTypeFilter = '';

    public string $statusFilter = '';

    public bool $isFormOpen = false;

    public bool $isReadOnly = false;

    #[Locked]
    public ?int $scheduleTemplateId = null;

    public string $name = '';

    public string $schoolUnitId = '';

    public string $employmentType = '';

    public string $positionHint = '';

    /** @var list<array{weekday:int, is_working_day:bool, school_unit_id:string, work_shift_id:string}> */
    public array $days = [];

    /** @var array<int, string> */
    public array $dayNotices = [];

    public string $copyMessage = '';

    public bool $isConfirmationOpen = false;

    #[Locked]
    public string $confirmationAction = '';

    #[Locked]
    public ?string $confirmationToken = null;

    #[Locked]
    public ?int $pendingStatusTemplateId = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $confirmationSummary = [];

    public function mount(): void
    {
        $this->authorize('viewAny', ScheduleTemplate::class);
        $this->resetDays();
    }

    public function updatedSearch(): void
    {
        $this->resetTemplatePage();
    }

    public function updatedUnitFilter(): void
    {
        $this->resetTemplatePage();
    }

    public function updatedEmploymentTypeFilter(): void
    {
        $this->resetTemplatePage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetTemplatePage();
    }

    public function updatedDays(mixed $value, ?string $key = null): void
    {
        $this->authorize('create', ScheduleTemplate::class);

        if ($key === null || preg_match('/^(\d+)\.(is_working_day|school_unit_id)$/', $key, $matches) !== 1) {
            return;
        }

        $index = (int) $matches[1];

        if (! isset($this->days[$index])) {
            return;
        }

        unset($this->dayNotices[$index]);

        if ($matches[2] === 'is_working_day' && ! $this->days[$index]['is_working_day']) {
            $this->days[$index]['work_shift_id'] = '';
        }

        if ($matches[2] === 'school_unit_id' && $this->days[$index]['work_shift_id'] !== '') {
            $unitId = $this->nullableId($this->days[$index]['school_unit_id']);

            if (! $this->isShiftAvailable((int) $this->days[$index]['work_shift_id'], $unitId)) {
                $this->days[$index]['work_shift_id'] = '';
                $this->dayNotices[$index] = 'Shift dikosongkan karena tidak tersedia untuk Unit Bertugas yang dipilih.';
            }
        }

        $this->copyMessage = '';
        $this->invalidateConfirmation();
    }

    public function openCreate(): void
    {
        $this->authorize('create', ScheduleTemplate::class);
        $this->resetForm();
        $this->isFormOpen = true;
    }

    public function viewTemplate(int $scheduleTemplateId): void
    {
        $template = $this->authorizedTemplate($scheduleTemplateId, 'view');
        $this->fillFormFromTemplate($template);
        $this->isReadOnly = true;
        $this->isFormOpen = true;
    }

    public function edit(int $scheduleTemplateId): void
    {
        $template = $this->authorizedTemplate($scheduleTemplateId, 'update');
        $this->fillFormFromTemplate($template);
        $this->isReadOnly = false;
        $this->isFormOpen = true;
    }

    public function closeForm(): void
    {
        $this->authorize('viewAny', ScheduleTemplate::class);
        $this->invalidateConfirmation();
        $this->resetForm();
    }

    public function copyDayToWorkingDays(int $sourceIndex): void
    {
        $this->authorize('create', ScheduleTemplate::class);

        if (! isset($this->days[$sourceIndex]) || ! $this->days[$sourceIndex]['is_working_day']) {
            throw ValidationException::withMessages([
                "days.$sourceIndex.is_working_day" => 'Pengaturan hanya dapat disalin dari Hari Kerja.',
            ]);
        }

        $source = $this->days[$sourceIndex];
        $unitId = $this->nullableId($source['school_unit_id']);

        if ($unitId !== null && ! SchoolUnit::query()->whereKey($unitId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                "days.$sourceIndex.school_unit_id" => 'Unit Bertugas tidak valid atau tidak aktif.',
            ]);
        }

        if ($source['work_shift_id'] === '') {
            throw ValidationException::withMessages([
                "days.$sourceIndex.work_shift_id" => 'Pilih Shift Kerja sebelum menyalin pengaturan.',
            ]);
        }

        if (! $this->isShiftAvailable((int) $source['work_shift_id'], $unitId)) {
            throw ValidationException::withMessages([
                "days.$sourceIndex.work_shift_id" => 'Shift Kerja tidak tersedia untuk Unit Bertugas yang dipilih.',
            ]);
        }

        foreach ($this->days as $index => $day) {
            if (! $day['is_working_day']) {
                continue;
            }

            $this->days[$index]['school_unit_id'] = $unitId === null ? '' : (string) $unitId;
            $this->days[$index]['work_shift_id'] = (string) $source['work_shift_id'];
            unset($this->dayNotices[$index]);
        }

        $this->copyMessage = 'Unit Bertugas dan Shift Kerja disalin ke semua Hari Kerja.';
        $this->invalidateConfirmation();
    }

    public function previewSave(ScheduleTemplateService $service): void
    {
        $template = $this->scheduleTemplateId === null
            ? null
            : $this->authorizedTemplate($this->scheduleTemplateId, 'update');
        $this->authorize($template === null ? 'create' : 'update', $template ?? ScheduleTemplate::class);
        $validated = $this->validatedInput();
        $normalizedDays = $service->validateAndNormalizeDays($validated['days']);
        $this->confirmationSummary = $this->buildSaveSummary($validated, $normalizedDays);
        $this->issueConfirmation('save', $this->formFingerprint($validated));
    }

    public function confirmSave(ScheduleTemplateService $service): void
    {
        if ($this->confirmationToken === null || $this->confirmationAction !== 'save') {
            throw ValidationException::withMessages([
                'confirmation' => 'Konfirmasi simpan sudah digunakan atau tidak tersedia.',
            ]);
        }

        $template = $this->scheduleTemplateId === null
            ? null
            : $this->authorizedTemplate($this->scheduleTemplateId, 'update');
        $this->authorize($template === null ? 'create' : 'update', $template ?? ScheduleTemplate::class);
        $validated = $this->validatedInput();
        $normalizedDays = $service->validateAndNormalizeDays($validated['days']);
        $this->consumeConfirmation('save', $this->formFingerprint($validated));
        $employmentType = $validated['employmentType'] === ''
            ? null
            : EmploymentType::from($validated['employmentType']);
        $unitId = $this->nullableId($validated['schoolUnitId']);

        if ($template === null) {
            $service->create(
                $validated['name'],
                $unitId,
                $employmentType,
                $validated['positionHint'],
                $normalizedDays,
                auth()->id(),
            );
        } else {
            $service->update(
                $template->id,
                $validated['name'],
                $unitId,
                $employmentType,
                $validated['positionHint'],
                $normalizedDays,
                auth()->id(),
            );
        }

        session()->flash('success', $template === null
            ? 'Template Jadwal berhasil dibuat.'
            : 'Template Jadwal berhasil diperbarui tanpa mengubah jadwal pegawai.');
        $this->resetForm();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function requestToggleActive(int $scheduleTemplateId): void
    {
        $template = $this->authorizedTemplate($scheduleTemplateId, 'update');
        $this->pendingStatusTemplateId = $template->id;
        $this->confirmationSummary = [
            'title' => $template->is_active ? 'Nonaktifkan Template Jadwal?' : 'Aktifkan Template Jadwal?',
            'name' => $template->name,
            'description' => $template->is_active
                ? 'Template tidak akan tersedia untuk penerapan baru. Jadwal pegawai yang sudah ada tidak berubah.'
                : 'Template akan tersedia kembali untuk penerapan baru setelah divalidasi ulang.',
        ];
        $this->issueConfirmation('toggle', $this->statusFingerprint($template));
    }

    public function confirmToggleActive(ScheduleTemplateService $service): void
    {
        if ($this->confirmationToken === null || $this->confirmationAction !== 'toggle' || $this->pendingStatusTemplateId === null) {
            throw ValidationException::withMessages([
                'confirmation' => 'Konfirmasi perubahan status sudah digunakan atau tidak tersedia.',
            ]);
        }

        $template = $this->authorizedTemplate((int) $this->pendingStatusTemplateId, 'update');
        $this->consumeConfirmation('toggle', $this->statusFingerprint($template));
        $updated = $template->is_active
            ? $service->deactivate($template->id, auth()->id())
            : $service->activate($template->id, auth()->id());
        $this->pendingStatusTemplateId = null;
        session()->flash('success', $updated->is_active
            ? 'Template Jadwal berhasil diaktifkan.'
            : 'Template Jadwal dinonaktifkan. Jadwal pegawai tetap tidak berubah.');
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function cancelConfirmation(): void
    {
        $this->authorize('viewAny', ScheduleTemplate::class);
        $this->invalidateConfirmation();
        $this->pendingStatusTemplateId = null;
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(): View
    {
        $this->authorize('viewAny', ScheduleTemplate::class);
        $templates = ScheduleTemplate::query()
            ->with([
                'schoolUnit:id,code,name',
                'days.workShift:id,code,name,start_time,end_time,ends_next_day',
                'days.schoolUnit:id,code,name',
                'updatedBy:id,name',
            ])
            ->when($this->search !== '', fn (Builder $query): Builder => $query->where(function (Builder $searchQuery): void {
                $searchQuery
                    ->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('position_hint', 'like', '%'.$this->search.'%');
            }))
            ->when($this->unitFilter === 'global', fn (Builder $query): Builder => $query->whereNull('school_unit_id'))
            ->when($this->unitFilter !== '' && $this->unitFilter !== 'global', fn (Builder $query): Builder => $query->where('school_unit_id', $this->unitFilter))
            ->when($this->employmentTypeFilter !== '', fn (Builder $query): Builder => $query->where('employment_type', $this->employmentTypeFilter))
            ->when($this->statusFilter === 'active', fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($this->statusFilter === 'inactive', fn (Builder $query): Builder => $query->where('is_active', false))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate(10, pageName: 'templatePage');

        return view('livewire.schedule-template-management', [
            'templates' => $templates,
            'schoolUnits' => SchoolUnit::query()->orderByDesc('is_active')->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
            'activeShifts' => WorkShift::query()->with('schoolUnit:id,code,name')->active()->orderBy('school_unit_id')->orderBy('code')->get(),
            'employmentTypes' => EmploymentType::options(),
            'weekdayLabels' => self::weekdayLabels(),
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedInput(): array
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'schoolUnitId' => ['nullable', 'integer', Rule::exists('school_units', 'id')->where('is_active', true)],
            'employmentType' => ['nullable', Rule::enum(EmploymentType::class)],
            'positionHint' => ['nullable', 'string', 'max:255'],
            'days' => ['required', 'array', 'size:7'],
            'days.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'days.*.is_working_day' => ['required', 'boolean'],
            'days.*.school_unit_id' => ['nullable', 'integer', Rule::exists('school_units', 'id')->where('is_active', true)],
            'days.*.work_shift_id' => ['nullable', 'integer', Rule::exists('work_shifts', 'id')->where('is_active', true)],
        ], [
            'name.required' => 'Nama Template wajib diisi.',
            'schoolUnitId.exists' => 'Unit template tidak valid atau tidak aktif.',
            'employmentType.enum' => 'Jenis pegawai tidak valid.',
            'days.size' => 'Template wajib berisi tepat tujuh hari.',
            'days.*.weekday.distinct' => 'Hari template tidak boleh duplikat.',
            'days.*.school_unit_id.exists' => 'Unit Bertugas tidak valid atau tidak aktif.',
            'days.*.work_shift_id.exists' => 'Shift Kerja tidak valid atau tidak aktif.',
        ]);

        foreach ($validated['days'] as $index => $day) {
            if ($day['is_working_day'] && empty($day['work_shift_id'])) {
                throw ValidationException::withMessages([
                    "days.$index.work_shift_id" => 'Shift Kerja wajib dipilih untuk Hari Kerja.',
                ]);
            }

            if (! $day['is_working_day'] && ! empty($day['work_shift_id'])) {
                throw ValidationException::withMessages([
                    "days.$index.work_shift_id" => 'Hari Libur tidak boleh memiliki Shift Kerja.',
                ]);
            }

            if ($day['is_working_day'] && ! $this->isShiftAvailable(
                (int) $day['work_shift_id'],
                $this->nullableId($day['school_unit_id']),
            )) {
                throw ValidationException::withMessages([
                    "days.$index.work_shift_id" => 'Shift Kerja tidak tersedia untuk Unit Bertugas yang dipilih.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<array{weekday:int, is_working_day:bool, work_shift_id:?int, school_unit_id:?int}>  $normalizedDays
     * @return array<string, mixed>
     */
    private function buildSaveSummary(array $validated, array $normalizedDays): array
    {
        $shiftIds = collect($normalizedDays)->pluck('work_shift_id')->filter()->unique();
        $unitIds = collect($normalizedDays)->pluck('school_unit_id')->filter()->unique();
        $shifts = WorkShift::query()->whereKey($shiftIds)->get()->keyBy('id');
        $units = SchoolUnit::query()->whereKey($unitIds)->get()->keyBy('id');
        $templateUnit = $validated['schoolUnitId'] === ''
            ? null
            : SchoolUnit::query()->find($validated['schoolUnitId']);

        return [
            'title' => $this->scheduleTemplateId === null ? 'Simpan Template Jadwal?' : 'Simpan Perubahan Template?',
            'name' => $validated['name'],
            'unit' => $templateUnit === null ? 'Semua unit / tidak dibatasi' : $templateUnit->code.' — '.$templateUnit->name,
            'employment_type' => $validated['employmentType'] === ''
                ? 'Semua jenis pegawai'
                : EmploymentType::from($validated['employmentType'])->label(),
            'position_hint' => trim($validated['positionHint']) === '' ? 'Tidak dibatasi' : trim($validated['positionHint']),
            'details' => collect($normalizedDays)->map(function (array $day) use ($shifts, $units): array {
                $shift = $day['work_shift_id'] === null ? null : $shifts->get($day['work_shift_id']);
                $unit = $day['school_unit_id'] === null ? null : $units->get($day['school_unit_id']);

                return [
                    'day' => self::weekdayLabels()[$day['weekday']],
                    'is_working_day' => $day['is_working_day'],
                    'unit' => $unit === null ? 'Global' : $unit->code.' — '.$unit->name,
                    'shift' => $shift === null ? 'Libur' : $shift->code.' — '.$shift->name,
                    'time' => $shift === null
                        ? 'Tidak ada jam kerja'
                        : substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : ''),
                ];
            })->all(),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function formFingerprint(array $validated): string
    {
        return $this->fingerprint([
            'template_id' => $this->scheduleTemplateId,
            'name' => trim($validated['name']),
            'school_unit_id' => $validated['schoolUnitId'] === '' ? null : (int) $validated['schoolUnitId'],
            'employment_type' => $validated['employmentType'] ?: null,
            'position_hint' => trim($validated['positionHint']),
            'days' => $validated['days'],
        ]);
    }

    private function statusFingerprint(ScheduleTemplate $template): string
    {
        return $this->fingerprint([
            'template_id' => $template->id,
            'updated_at' => $template->updated_at?->toJSON(),
            'target_active' => ! $template->is_active,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function fingerprint(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function issueConfirmation(string $action, string $fingerprint): void
    {
        $this->forgetConfirmationToken();

        if ($this->confirmationSummary === []) {
            throw ValidationException::withMessages([
                'confirmation' => 'Pratinjau template tidak tersedia. Silakan periksa kembali template.',
            ]);
        }

        $token = Str::random(48);
        session()->put($this->confirmationSessionKey($token), [
            'action' => $action,
            'fingerprint' => $fingerprint,
            'summary' => $this->confirmationSummary,
            'summary_fingerprint' => $this->fingerprint($this->confirmationSummary),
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
        $valid = is_array($confirmation)
            && ($confirmation['action'] ?? null) === $action
            && hash_equals((string) ($confirmation['fingerprint'] ?? ''), $fingerprint)
            && is_array($confirmation['summary'] ?? null)
            && $this->confirmationSummary !== []
            && hash_equals(
                (string) ($confirmation['summary_fingerprint'] ?? ''),
                $this->fingerprint($confirmation['summary']),
            )
            && hash_equals(
                (string) ($confirmation['summary_fingerprint'] ?? ''),
                $this->fingerprint($this->confirmationSummary),
            )
            && ($confirmation['user_id'] ?? null) === auth()->id()
            && ($confirmation['expires_at'] ?? 0) >= now()->timestamp;

        if (! $valid) {
            $this->invalidateConfirmation();

            throw ValidationException::withMessages([
                'confirmation' => 'Pratinjau template berubah atau kedaluwarsa. Silakan periksa kembali template.',
            ]);
        }

        session()->forget($this->confirmationSessionKey($token));
        $this->confirmationToken = null;
        $this->confirmationAction = '';
        $this->isConfirmationOpen = false;
        $this->confirmationSummary = [];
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
        return 'schedule-template-confirmation.'.auth()->id().'.'.$token;
    }

    private function authorizedTemplate(int $scheduleTemplateId, string $ability): ScheduleTemplate
    {
        $template = ScheduleTemplate::query()
            ->with(['schoolUnit:id,code,name', 'days.schoolUnit:id,code,name', 'days.workShift:id,school_unit_id,code,name,start_time,end_time,ends_next_day,is_active'])
            ->findOrFail($scheduleTemplateId);
        $this->authorize($ability, $template);

        return $template;
    }

    private function fillFormFromTemplate(ScheduleTemplate $template): void
    {
        if ($template->days->count() !== 7) {
            throw ValidationException::withMessages([
                'days' => 'Template tidak memiliki tujuh hari lengkap.',
            ]);
        }

        $this->scheduleTemplateId = $template->id;
        $this->name = $template->name;
        $this->schoolUnitId = $template->school_unit_id === null ? '' : (string) $template->school_unit_id;
        $this->employmentType = $template->employment_type?->value ?? '';
        $this->positionHint = $template->position_hint ?? '';
        $this->days = $template->days->sortBy('weekday')->map(fn ($day): array => [
            'weekday' => $day->weekday,
            'is_working_day' => $day->is_working_day,
            'school_unit_id' => $day->school_unit_id === null ? '' : (string) $day->school_unit_id,
            'work_shift_id' => $day->work_shift_id === null ? '' : (string) $day->work_shift_id,
        ])->values()->all();
        $this->dayNotices = [];
        $this->copyMessage = '';
        $this->invalidateConfirmation();
        $this->resetValidation();
    }

    private function resetForm(): void
    {
        $this->reset([
            'scheduleTemplateId',
            'name',
            'schoolUnitId',
            'employmentType',
            'positionHint',
            'isFormOpen',
            'isReadOnly',
            'dayNotices',
            'copyMessage',
        ]);
        $this->resetDays();
        $this->resetValidation();
    }

    private function resetDays(): void
    {
        $this->days = collect(range(1, 7))->map(fn (int $weekday): array => [
            'weekday' => $weekday,
            'is_working_day' => $weekday <= 5,
            'school_unit_id' => '',
            'work_shift_id' => '',
        ])->all();
    }

    private function isShiftAvailable(int $workShiftId, ?int $schoolUnitId): bool
    {
        return WorkShift::query()
            ->active()
            ->availableForUnit($schoolUnitId)
            ->whereKey($workShiftId)
            ->exists();
    }

    private function nullableId(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function resetTemplatePage(): void
    {
        $this->authorize('viewAny', ScheduleTemplate::class);
        $this->resetPage(pageName: 'templatePage');
    }

    /** @return array<int, string> */
    private static function weekdayLabels(): array
    {
        return [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
    }
}
