<?php

namespace App\Livewire;

use App\Models\SchoolUnit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class SchoolUnitManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public bool $isFormOpen = false;

    public bool $isStatusConfirmationOpen = false;

    #[Locked]
    public ?int $unitId = null;

    #[Locked]
    public ?int $statusConfirmationUnitId = null;

    /** @var array{label:string,is_active:bool}|array{} */
    #[Locked]
    public array $statusConfirmationSummary = [];

    public string $code = '';

    public string $name = '';

    public int|string|null $sortOrder = '';

    public function mount(): void
    {
        $this->authorize('viewAny', SchoolUnit::class);
    }

    public function updatedSearch(): void
    {
        $this->authorize('viewAny', SchoolUnit::class);
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->authorize('create', SchoolUnit::class);
        $this->resetForm();
        $this->isFormOpen = true;
    }

    public function edit(int $unitId): void
    {
        $unit = SchoolUnit::query()->findOrFail($unitId);
        $this->authorize('update', $unit);

        $this->unitId = $unit->id;
        $this->code = $unit->code;
        $this->name = $unit->name;
        $this->sortOrder = $unit->sort_order;
        $this->isFormOpen = true;
        $this->resetValidation();
    }

    public function closeForm(): void
    {
        $this->isFormOpen = false;
        $this->resetForm();
    }

    public function save(): void
    {
        $unit = $this->unitId === null ? null : SchoolUnit::query()->findOrFail($this->unitId);
        $this->authorize($unit === null ? 'create' : 'update', $unit ?? SchoolUnit::class);

        $this->code = strtoupper(trim($this->code));

        if ($this->sortOrder === '') {
            $this->sortOrder = null;
        }

        $validated = $this->validate([
            'code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('school_units', 'code')->ignore($unit?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'sortOrder' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ], [
            'code.required' => 'Kode unit wajib diisi.',
            'code.max' => 'Kode unit maksimal 30 karakter.',
            'code.unique' => 'Kode unit sudah digunakan.',
            'name.required' => 'Nama unit wajib diisi.',
            'name.max' => 'Nama unit maksimal 255 karakter.',
            'sortOrder.integer' => 'Urutan harus berupa bilangan bulat.',
            'sortOrder.min' => 'Urutan minimal 1.',
            'sortOrder.max' => 'Urutan maksimal 65535.',
        ]);

        SchoolUnit::query()->updateOrCreate(
            ['id' => $unit?->id],
            [
                'code' => $validated['code'],
                'name' => trim($validated['name']),
                'sort_order' => $validated['sortOrder'] === null ? null : (int) $validated['sortOrder'],
            ],
        );

        session()->flash('success', $unit === null
            ? 'Unit sekolah berhasil ditambahkan.'
            : 'Unit sekolah berhasil diperbarui.');
        $this->closeForm();
    }

    public function requestToggleActive(int $unitId): void
    {
        $unit = SchoolUnit::query()->findOrFail($unitId);
        $this->authorize('update', $unit);

        $this->statusConfirmationUnitId = $unit->id;
        $this->statusConfirmationSummary = ['label' => $unit->displayLabel(), 'is_active' => $unit->is_active];
        $this->isStatusConfirmationOpen = true;
        $this->resetValidation();
    }

    public function cancelStatusConfirmation(): void
    {
        $this->resetStatusConfirmation();
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function confirmToggleActive(): void
    {
        $unit = SchoolUnit::query()->findOrFail($this->statusConfirmationUnitId);
        $this->authorize('update', $unit);

        $unit->update(['is_active' => ! $unit->is_active]);
        $message = $unit->is_active ? 'Unit sekolah berhasil diaktifkan.' : 'Unit sekolah berhasil dinonaktifkan.';
        $this->resetStatusConfirmation();
        $this->dispatch('annur-toast', message: $message, type: 'success');
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(): View
    {
        $this->authorize('viewAny', SchoolUnit::class);
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->toDateString();

        $units = SchoolUnit::query()
            ->withCount(['employeeAssignments as active_employees_count' => function (Builder $query) use ($today): void {
                $query
                    ->whereDate('effective_from', '<=', $today)
                    ->where(function (Builder $periodQuery) use ($today): void {
                        $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                    })
                    ->whereHas('employee', fn (Builder $employeeQuery): Builder => $employeeQuery->where('is_active', true));
            }])
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('code', 'like', '%'.$this->search.'%')
                        ->orWhere('name', 'like', '%'.$this->search.'%');
                });
            })
            ->ordered()
            ->paginate(10);

        return view('livewire.school-unit-management', [
            'units' => $units,
            'totalUnits' => SchoolUnit::query()->count(),
            'activeUnits' => SchoolUnit::query()->where('is_active', true)->count(),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset(['unitId', 'code', 'name', 'sortOrder']);
        $this->resetValidation();
    }

    private function resetStatusConfirmation(): void
    {
        $this->isStatusConfirmationOpen = false;
        $this->statusConfirmationUnitId = null;
        $this->statusConfirmationSummary = [];
        $this->resetValidation();
    }
}
