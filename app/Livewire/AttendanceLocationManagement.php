<?php

namespace App\Livewire;

use App\Models\AttendanceLocation;
use App\Models\SchoolUnit;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class AttendanceLocationManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public bool $isFormOpen = false;

    public bool $isStatusConfirmationOpen = false;

    #[Locked]
    public ?int $attendanceLocationId = null;

    #[Locked]
    public ?int $statusConfirmationLocationId = null;

    /** @var array{name:string,is_active:bool}|array{} */
    #[Locked]
    public array $statusConfirmationSummary = [];

    public string $name = '';

    public string $latitude = '';

    public string $longitude = '';

    public string $radiusMeters = '100';

    /** @var list<int|string> */
    public array $schoolUnitIds = [];

    public bool $isActive = true;

    public function mount(): void
    {
        $this->authorize('viewAny', AttendanceLocation::class);
    }

    public function updatedSearch(): void
    {
        $this->authorize('viewAny', AttendanceLocation::class);
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->authorize('create', AttendanceLocation::class);
        $this->resetForm();
        $this->isFormOpen = true;
    }

    public function edit(int $attendanceLocationId): void
    {
        $location = AttendanceLocation::query()->with('schoolUnits:id')->findOrFail($attendanceLocationId);
        $this->authorize('update', $location);

        $this->attendanceLocationId = $location->id;
        $this->name = $location->name;
        $this->latitude = (string) $location->latitude;
        $this->longitude = (string) $location->longitude;
        $this->radiusMeters = (string) $location->radius_meters;
        $this->schoolUnitIds = [];

        foreach ($location->schoolUnits as $schoolUnit) {
            $this->schoolUnitIds[] = $schoolUnit->id;
        }

        sort($this->schoolUnitIds);
        $this->isActive = $location->is_active;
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
        $location = $this->attendanceLocationId === null
            ? null
            : AttendanceLocation::query()->findOrFail($this->attendanceLocationId);
        $this->authorize($location === null ? 'create' : 'update', $location ?? AttendanceLocation::class);
        $this->name = trim($this->name);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radiusMeters' => ['required', 'integer', 'min:1', 'max:10000'],
            'schoolUnitIds' => ['required', 'array', 'min:1'],
            'schoolUnitIds.*' => ['required', 'integer', 'distinct', Rule::exists('school_units', 'id')],
            'isActive' => ['boolean'],
        ], [
            'name.required' => 'Nama lokasi wajib diisi.',
            'name.max' => 'Nama lokasi maksimal 255 karakter.',
            'latitude.required' => 'Latitude wajib diisi.',
            'latitude.numeric' => 'Latitude harus berupa angka.',
            'latitude.between' => 'Latitude harus berada antara -90 dan 90.',
            'longitude.required' => 'Longitude wajib diisi.',
            'longitude.numeric' => 'Longitude harus berupa angka.',
            'longitude.between' => 'Longitude harus berada antara -180 dan 180.',
            'radiusMeters.required' => 'Radius wajib diisi.',
            'radiusMeters.integer' => 'Radius harus berupa bilangan bulat.',
            'radiusMeters.min' => 'Radius minimal 1 meter.',
            'radiusMeters.max' => 'Radius maksimal 10.000 meter.',
            'schoolUnitIds.required' => 'Minimal satu unit sekolah wajib dipilih.',
            'schoolUnitIds.min' => 'Minimal satu unit sekolah wajib dipilih.',
            'schoolUnitIds.*.integer' => 'Unit sekolah tidak valid.',
            'schoolUnitIds.*.distinct' => 'Unit sekolah tidak boleh dipilih lebih dari sekali.',
            'schoolUnitIds.*.exists' => 'Unit sekolah tidak ditemukan.',
        ]);

        $unitIds = array_map(
            fn (int|string $unitId): int => (int) $unitId,
            $this->schoolUnitIds,
        );

        DB::transaction(function () use ($location, $validated, $unitIds): void {
            SchoolUnit::query()->whereKey($unitIds)->lockForUpdate()->get(['id']);

            $savedLocation = $location ?? new AttendanceLocation;
            $savedLocation->fill([
                'name' => $validated['name'],
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'radius_meters' => $validated['radiusMeters'],
                'is_active' => $validated['isActive'],
            ]);
            $savedLocation->save();
            $savedLocation->schoolUnits()->sync($unitIds);
        });

        session()->flash('success', $location === null
            ? 'Lokasi absensi berhasil ditambahkan.'
            : 'Lokasi absensi berhasil diperbarui.');
        $this->closeForm();
    }

    public function requestToggleActive(int $attendanceLocationId): void
    {
        $location = AttendanceLocation::query()->findOrFail($attendanceLocationId);
        $this->authorize('update', $location);

        $this->statusConfirmationLocationId = $location->id;
        $this->statusConfirmationSummary = [
            'name' => $location->name,
            'is_active' => $location->is_active,
        ];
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
        $location = AttendanceLocation::query()->findOrFail($this->statusConfirmationLocationId);
        $this->authorize('update', $location);

        $location->update(['is_active' => ! $location->is_active]);
        $message = $location->is_active
            ? 'Lokasi absensi berhasil diaktifkan.'
            : 'Lokasi absensi berhasil dinonaktifkan.';

        $this->resetStatusConfirmation();
        $this->dispatch('annur-toast', message: $message, type: 'success');
        $this->dispatch('annur-restore-dialog-focus');
    }

    public function render(): View
    {
        $this->authorize('viewAny', AttendanceLocation::class);

        $locations = AttendanceLocation::query()
            ->with(['schoolUnits' => fn ($query) => $query->orderBy('code')])
            ->when($this->search !== '', function (Builder $query): void {
                $query->where('name', 'like', '%'.$this->search.'%');
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        return view('livewire.attendance-location-management', [
            'locations' => $locations,
            'schoolUnits' => SchoolUnit::query()->orderBy('code')->orderBy('name')->get(['id', 'code', 'name', 'is_active']),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset([
            'attendanceLocationId',
            'name',
            'latitude',
            'longitude',
            'schoolUnitIds',
        ]);
        $this->radiusMeters = '100';
        $this->isActive = true;
        $this->resetValidation();
    }

    private function resetStatusConfirmation(): void
    {
        $this->isStatusConfirmationOpen = false;
        $this->statusConfirmationLocationId = null;
        $this->statusConfirmationSummary = [];
        $this->resetValidation();
    }
}
