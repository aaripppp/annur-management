<?php

namespace App\Livewire;

use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\WorkShiftService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class WorkShiftManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public string $unitFilter = '';

    public string $statusFilter = '';

    public bool $isFormOpen = false;

    public bool $isStatusConfirmationOpen = false;

    #[Locked]
    public ?int $workShiftId = null;

    #[Locked]
    public ?int $statusWorkShiftId = null;

    #[Locked]
    public ?bool $statusExpectedActive = null;

    public string $schoolUnitId = '';

    public string $code = '';

    public string $name = '';

    public string $startTime = '';

    public string $endTime = '';

    public string $lateToleranceMinutes = '15';

    public bool $endsNextDay = false;

    public function mount(): void
    {
        $this->authorize('viewAny', WorkShift::class);
    }

    public function updatedSearch(): void
    {
        $this->authorize('viewAny', WorkShift::class);
        $this->resetPage();
    }

    public function updatedUnitFilter(): void
    {
        $this->authorize('viewAny', WorkShift::class);
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->authorize('viewAny', WorkShift::class);
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->authorize('create', WorkShift::class);
        $this->resetForm();
        $this->isFormOpen = true;
    }

    public function edit(int $workShiftId): void
    {
        $shift = WorkShift::query()->findOrFail($workShiftId);
        $this->authorize('update', $shift);
        $this->workShiftId = $shift->id;
        $this->schoolUnitId = $shift->school_unit_id === null ? '' : (string) $shift->school_unit_id;
        $this->code = $shift->code;
        $this->name = $shift->name;
        $this->startTime = substr((string) $shift->start_time, 0, 5);
        $this->endTime = substr((string) $shift->end_time, 0, 5);
        $this->lateToleranceMinutes = (string) $shift->late_tolerance_minutes;
        $this->endsNextDay = $shift->ends_next_day;
        $this->isFormOpen = true;
        $this->resetValidation();
    }

    public function closeForm(): void
    {
        $this->isFormOpen = false;
        $this->resetForm();
    }

    public function save(WorkShiftService $service): void
    {
        $shift = $this->workShiftId === null ? null : WorkShift::query()->findOrFail($this->workShiftId);
        $this->authorize($shift === null ? 'create' : 'update', $shift ?? WorkShift::class);
        $scopeUnitId = $shift === null
            ? ($this->schoolUnitId === '' ? null : (int) $this->schoolUnitId)
            : $shift->school_unit_id;

        if ($shift !== null) {
            $this->code = trim($this->code);
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'lateToleranceMinutes' => ['required', 'integer', 'between:0,1440'],
        ];

        if ($shift === null) {
            $rules += [
                'schoolUnitId' => ['nullable', 'integer', Rule::exists('school_units', 'id')->where('is_active', true)],
                'startTime' => ['required', 'date_format:H:i'],
                'endTime' => ['required', 'date_format:H:i'],
                'endsNextDay' => ['boolean'],
            ];
        } else {
            $codeRules = ['required', 'string', 'max:30'];

            if (Str::upper($this->code) !== $shift->code) {
                $codeRules[] = 'regex:/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/';
            }

            $rules['code'] = $codeRules;
        }

        $validated = $this->validate($rules, [
            'name.required' => 'Nama shift wajib diisi.',
            'code.required' => 'Kode shift wajib diisi.',
            'code.max' => 'Kode shift maksimal 30 karakter.',
            'code.regex' => 'Kode shift hanya boleh menggunakan huruf, angka, dan tanda hubung tanpa tanda hubung berulang.',
            'schoolUnitId.exists' => 'Unit shift tidak valid atau tidak aktif.',
            'startTime.required' => 'Jam masuk wajib diisi.',
            'endTime.required' => 'Jam pulang wajib diisi.',
            'lateToleranceMinutes.required' => 'Toleransi terlambat wajib diisi.',
            'lateToleranceMinutes.integer' => 'Toleransi terlambat harus berupa bilangan bulat.',
            'lateToleranceMinutes.between' => 'Toleransi terlambat harus antara 0 sampai 1440 menit.',
        ]);

        if ($shift === null) {
            $start = $validated['startTime'];
            $end = $validated['endTime'];

            if ($start === $end
                || (! $validated['endsNextDay'] && $end < $start)
                || ($validated['endsNextDay'] && $end > $start)) {
                throw ValidationException::withMessages([
                    'endTime' => 'Rentang jam tidak sesuai dengan pilihan shift same-day atau lintas tengah malam.',
                ]);
            }
        }

        if ($shift === null) {
            $service->create(
                $scopeUnitId,
                null,
                trim($validated['name']),
                $validated['startTime'],
                $validated['endTime'],
                (bool) $validated['endsNextDay'],
                actorId: auth()->id(),
                lateToleranceMinutes: $validated['lateToleranceMinutes'],
            );
        } else {
            $service->updateMetadata(
                $shift->id,
                $validated['code'],
                trim($validated['name']),
                $validated['lateToleranceMinutes'],
            );
        }

        session()->flash('success', $shift === null
            ? 'Shift kerja berhasil ditambahkan.'
            : 'Metadata shift berhasil diperbarui tanpa mengubah jam historis.');
        $this->closeForm();
    }

    public function openStatusConfirmation(int $workShiftId): void
    {
        $this->closeStatusConfirmation();

        $shift = WorkShift::query()->findOrFail($workShiftId);
        $this->authorize('update', $shift);

        $this->statusWorkShiftId = $shift->id;
        $this->statusExpectedActive = $shift->is_active;
        $this->isStatusConfirmationOpen = true;
        $this->resetValidation(['status', 'school_unit_id']);
    }

    public function closeStatusConfirmation(): void
    {
        $this->isStatusConfirmationOpen = false;
        $this->statusWorkShiftId = null;
        $this->statusExpectedActive = null;
        $this->resetValidation(['status', 'school_unit_id']);
    }

    public function confirmStatusChange(WorkShiftService $service): void
    {
        if ($this->statusWorkShiftId === null || $this->statusExpectedActive === null) {
            return;
        }

        $workShiftId = $this->statusWorkShiftId;
        $expectedActive = $this->statusExpectedActive;

        $result = DB::transaction(function () use ($service, $workShiftId, $expectedActive): array {
            $shift = WorkShift::query()->lockForUpdate()->find($workShiftId);
            $authorizationTarget = $shift ?? (new WorkShift)->forceFill(['id' => $workShiftId]);
            $this->authorize('update', $authorizationTarget);

            if ($shift === null) {
                return ['status' => 'missing'];
            }

            if ($shift->is_active !== $expectedActive) {
                return ['status' => 'stale'];
            }

            $updated = $shift->is_active
                ? $service->deactivate($shift->id)
                : $service->activate($shift->id);

            return ['status' => 'updated', 'is_active' => $updated->is_active];
        });

        if ($result['status'] === 'missing') {
            $this->closeStatusConfirmation();
            $this->resetPage();
            $this->dispatch('annur-toast', message: 'Shift sudah tidak tersedia. Daftar telah diperbarui.', type: 'info');

            return;
        }

        if ($result['status'] === 'stale') {
            $this->addError('status', 'Status shift telah berubah. Tutup modal dan buka kembali untuk mengonfirmasi status terbaru.');

            return;
        }

        $this->closeStatusConfirmation();
        session()->flash('success', $result['is_active']
            ? 'Shift berhasil diaktifkan.'
            : 'Shift dinonaktifkan. Histori penggunaan tetap dipertahankan.');
    }

    public function render(): View
    {
        $this->authorize('viewAny', WorkShift::class);
        $shifts = WorkShift::query()
            ->with(['schoolUnit:id,code,name', 'createdBy:id,name'])
            ->withCount(['workSchedules', 'scheduleExceptions'])
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('code', 'like', '%'.$this->search.'%')
                        ->orWhere('name', 'like', '%'.$this->search.'%');
                });
            })
            ->when($this->unitFilter === 'global', fn (Builder $query): Builder => $query->whereNull('school_unit_id'))
            ->when($this->unitFilter !== '' && $this->unitFilter !== 'global', fn (Builder $query): Builder => $query->where('school_unit_id', $this->unitFilter))
            ->when($this->statusFilter === 'active', fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($this->statusFilter === 'inactive', fn (Builder $query): Builder => $query->where('is_active', false))
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        $statusShift = $this->statusWorkShiftId === null
            ? null
            : WorkShift::query()->find($this->statusWorkShiftId, ['id', 'code', 'name', 'is_active']);

        return view('livewire.work-shift-management', [
            'shifts' => $shifts,
            'statusShift' => $statusShift,
            'schoolUnits' => SchoolUnit::query()->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset([
            'workShiftId',
            'schoolUnitId',
            'code',
            'name',
            'startTime',
            'endTime',
            'lateToleranceMinutes',
            'endsNextDay',
        ]);
        $this->resetValidation();
    }
}
