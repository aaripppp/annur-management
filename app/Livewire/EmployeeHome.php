<?php

namespace App\Livewire;

use App\Models\Employee;
use App\Models\EmployeeUnit;
use App\Models\User;
use App\Services\EmployeeAccessService;
use App\Services\EmployeeAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

#[Layout('layouts.employee')]
class EmployeeHome extends Component
{
    use WithFileUploads;

    public ?TemporaryUploadedFile $selfie = null;

    public ?int $selectedShiftId = null;

    /** @var array<string, mixed> */
    public array $attendanceOverview = [];

    public function mount(
        EmployeeAccessService $employeeAccessService,
        EmployeeAttendanceService $attendanceService,
    ): void {
        $user = auth()->user();

        abort_unless($user?->isEmployee() && $employeeAccessService->allows($user), 403);
        $this->attendanceOverview = $attendanceService->overview($this->currentActor());
    }

    public function refreshAttendanceOverview(EmployeeAttendanceService $attendanceService): void
    {
        $this->attendanceOverview = $attendanceService->overview($this->currentActor());
        $this->synchronizeSelectedShift();
    }

    /** @return array{success: bool, message: string} */
    public function submitAttendance(
        string $action,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
        EmployeeAttendanceService $attendanceService,
    ): array {
        $actor = $this->currentActor();
        $this->resetErrorBag('attendance');

        if (! in_array($action, ['check_in', 'check_out'], true)) {
            $this->addError('attendance', 'Aksi absensi tidak valid. Muat ulang halaman.');

            return ['success' => false, 'message' => 'Aksi absensi tidak valid. Muat ulang halaman.'];
        }

        if (! $this->selfie instanceof TemporaryUploadedFile) {
            $this->addError('attendance', 'Selfie wajib diambil langsung sebelum konfirmasi absensi.');

            return ['success' => false, 'message' => 'Selfie wajib diambil langsung sebelum konfirmasi absensi.'];
        }

        try {
            $this->validateOnly('selfie', [
                'selfie' => ['required', 'file', 'max:1536'],
            ], [
                'selfie.max' => 'Ukuran selfie melebihi batas 1,5 MB.',
            ]);
            $this->attendanceOverview = $attendanceService->overview($actor);

            if ($action === 'check_in') {
                $selectedShiftId = $this->attendanceOverview['mode'] === 'shift'
                    ? $this->selectedShiftId
                    : null;

                if ($this->attendanceOverview['mode'] === 'shift' && $selectedShiftId === null) {
                    throw ValidationException::withMessages([
                        'shift' => 'Pilih shift yang tersedia sebelum melakukan check-in.',
                    ]);
                }

                $attendance = $attendanceService->checkIn(
                    $actor,
                    $latitude,
                    $longitude,
                    $accuracyMeters,
                    $this->selfie,
                    $selectedShiftId,
                );
                $successMessage = 'Check-in berhasil tercatat pada '.CarbonImmutable::parse($attendance->check_in_at)->format('H.i').'.';
            } else {
                $attendanceId = $this->attendanceOverview['action'] === 'check_out'
                    ? ($this->attendanceOverview['attendance']['id'] ?? null)
                    : null;

                if (! is_int($attendanceId)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Sesi yang dapat di-check-out tidak ditemukan. Status telah diperbarui.',
                    ]);
                }

                $attendance = $attendanceService->checkOut(
                    $actor,
                    $attendanceId,
                    $latitude,
                    $longitude,
                    $accuracyMeters,
                    $this->selfie,
                );
                $successMessage = 'Check-out berhasil tercatat pada '.CarbonImmutable::parse($attendance->check_out_at)->format('H.i').'.';
            }

            $this->attendanceOverview = $attendanceService->overview($actor);
            $this->selectedShiftId = null;
            $this->dispatch('annur-toast', message: $successMessage, type: 'success');

            return ['success' => true, 'message' => $successMessage];
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $safeMessage = is_string($message) ? $message : 'Absensi ditolak. Periksa kembali jadwal, GPS, dan selfie.';
            $this->addError('attendance', $safeMessage);
            $this->safeRefreshOverview($attendanceService, $actor);

            return ['success' => false, 'message' => $safeMessage];
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('attendance', 'Status permintaan belum dapat dipastikan. Status absensi telah dimuat ulang; periksa sebelum mencoba lagi.');
            $this->safeRefreshOverview($attendanceService, $actor);

            return [
                'success' => false,
                'message' => 'Status permintaan belum dapat dipastikan. Periksa status terbaru sebelum mencoba lagi.',
            ];
        } finally {
            $this->reset('selfie');
        }
    }

    public function clearSelfie(): void
    {
        $this->reset('selfie');
        $this->resetErrorBag('attendance');
    }

    public function selectShift(int $shiftId): void
    {
        $selectableShiftIds = collect($this->attendanceOverview['shift_options'] ?? [])
            ->filter(fn (array $option): bool => ($option['selectable'] ?? false) === true)
            ->pluck('shift_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (! in_array($shiftId, $selectableShiftIds, true)) {
            return;
        }

        $this->selectedShiftId = $shiftId;
    }

    public function updatedSelectedShiftId(mixed $value): void
    {
        $this->synchronizeSelectedShift();
    }

    public function render(): View
    {
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();

        $employee = Employee::query()
            ->where('user_id', auth()->id())
            ->with(['unitAssignments' => function ($query) use ($today): void {
                $query
                    ->with('schoolUnit')
                    ->whereDate('effective_from', '<=', $today->toDateString())
                    ->where(function ($periodQuery) use ($today): void {
                        $periodQuery
                            ->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>', $today->toDateString());
                    })
                    ->orderByDesc('is_primary')
                    ->orderBy('effective_from')
                    ->orderBy('id');
            }])
            ->firstOrFail();

        /** @var EmployeeUnit|null $primaryAssignment */
        $primaryAssignment = $employee->unitAssignments->firstWhere('is_primary', true);

        return view('livewire.employee-home', [
            'employee' => $employee,
            'activeAssignments' => $employee->unitAssignments,
            'primaryAssignment' => $primaryAssignment,
        ]);
    }

    private function currentActor(): User
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User && $actor->isEmployee(), 403);

        return $actor;
    }

    private function synchronizeSelectedShift(): void
    {
        $selectableShiftIds = [];

        foreach ($this->attendanceOverview['shift_options'] ?? [] as $shift) {
            if (is_array($shift)
                && ($shift['selectable'] ?? false) === true
                && is_int($shift['shift_id'] ?? null)) {
                $selectableShiftIds[] = $shift['shift_id'];
            }
        }

        if ($this->selectedShiftId !== null && ! in_array($this->selectedShiftId, $selectableShiftIds, true)) {
            $this->selectedShiftId = null;
        }
    }

    private function safeRefreshOverview(EmployeeAttendanceService $attendanceService, User $actor): void
    {
        try {
            $this->attendanceOverview = $attendanceService->overview($actor);
            $this->synchronizeSelectedShift();
        } catch (Throwable) {
            // Keep the last known server projection; the next authorized request will refresh it.
        }
    }
}
