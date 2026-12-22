<?php

namespace App\Http\Controllers;

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeMaritalStatus;
use App\Http\Requests\EmployeeSelfBiodataUpdateRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use App\Services\EmployeeSelfBiodataService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        $user = $request->user();

        if ($user->isEmployee()) {
            $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->startOfDay();

            $user->loadMissing([
                'employee.unitAssignments' => function ($query) use ($today): void {
                    $query
                        ->whereDate('effective_from', '<=', $today->toDateString())
                        ->where(function ($periodQuery) use ($today): void {
                            $periodQuery
                                ->whereNull('effective_until')
                                ->orWhereDate('effective_until', '>', $today->toDateString());
                        })
                        ->orderByDesc('is_primary')
                        ->orderBy('effective_from')
                        ->orderBy('id');
                },
                'employee.unitAssignments.schoolUnit',
                'employee.bankAccount',
            ]);

            $employee = $user->employee;
            abort_if($employee === null, 404);

            $activeAssignments = $employee->unitAssignments;
            $primaryAssignment = $activeAssignments->firstWhere('is_primary', true);

            return view('profile.employee', [
                'user' => $user,
                'employee' => $employee,
                'activeAssignments' => $activeAssignments,
                'primaryAssignment' => $primaryAssignment,
                'bankAccount' => $employee->bankAccount,
                'employeeEducationLevels' => EmployeeEducationLevel::options(),
                'employeeMaritalStatuses' => EmployeeMaritalStatus::options(),
            ]);
        }

        return view('profile.edit', [
            'user' => $user,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $payload = ['email' => $validated['email']];

        if (! $user->isEmployee()) {
            $payload['name'] = $validated['name'];
        }

        if (! $user->isEmployee() && ! $user->hasReservedPosition()) {
            $payload['position'] = ($validated['position'] ?? null) ?: null;
        }

        $user->update($payload);

        $profileRoute = $user->isEmployee() ? 'employee.profile.edit' : 'profile.edit';

        return Redirect::route($profileRoute)->with('profile_notification', [
            'type' => 'success',
            'message' => 'Profil berhasil diperbarui.',
        ]);
    }

    public function updateEmployeeBiodata(
        EmployeeSelfBiodataUpdateRequest $request,
        EmployeeSelfBiodataService $service,
    ): RedirectResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        try {
            $service->update($actor, $request->validated());
        } catch (ValidationException $exception) {
            return Redirect::route('employee.profile.edit')
                ->withErrors($exception->errors(), 'employeeBiodata')
                ->withInput($request->safeOldInput())
                ->with('employee_profile_sheet', 'biodata')
                ->with('employee_biodata_editing', true)
                ->with('employee_biodata_errors', $exception->errors())
                ->with('profile_notification', [
                    'type' => 'error',
                    'message' => collect($exception->errors())->flatten()->first(),
                ]);
        }

        return Redirect::route('employee.profile.edit')
            ->with('employee_profile_sheet', 'biodata')
            ->with('employee_biodata_editing', false)
            ->with('profile_notification', [
                'type' => 'success',
                'message' => 'Biodata berhasil diperbarui.',
            ]);
    }

    /**
     * Deny self-service account deletion.
     */
    public function destroy(): never
    {
        abort(403);
    }
}
