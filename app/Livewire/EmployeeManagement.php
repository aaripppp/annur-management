<?php

namespace App\Livewire;

use App\Enums\AttendanceScheduleMode;
use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Livewire\Concerns\ManagesEmployeePayrollAndBank;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeePayrollComponent;
use App\Models\EmployeeUnit;
use App\Models\PayrollComponent;
use App\Models\SchoolUnit;
use App\Models\User;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeAttendanceGroupService;
use App\Services\EmployeeBankAccountService;
use App\Services\EmployeeDeletionService;
use App\Services\EmployeePayrollConfigurationService;
use App\Services\EmployeeUnifiedTemplateSpreadsheet;
use App\Services\EmployeeUnitAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

#[Layout('layouts.app')]
class EmployeeManagement extends Component
{
    use ManagesEmployeePayrollAndBank;
    use WithPagination;

    public string $search = '';

    public string $employmentTypeFilter = '';

    public string $unitFilter = '';

    public string $statusFilter = '';

    public bool $isEmployeeFormOpen = false;

    public bool $isDetailOpen = false;

    public bool $isAssignmentFormOpen = false;

    public bool $isEndAssignmentOpen = false;

    public bool $isPrimaryFormOpen = false;

    public bool $isCreateAccountOpen = false;

    public bool $isLinkAccountOpen = false;

    public bool $isManageAccountOpen = false;

    public bool $isResetPasswordOpen = false;

    public bool $isDeletionConfirmationOpen = false;

    public bool $isStatusConfirmationOpen = false;

    #[Locked]
    public ?int $employeeId = null;

    #[Locked]
    public ?string $employeeEditToken = null;

    #[Locked]
    public ?int $selectedEmployeeId = null;

    #[Locked]
    public ?int $selectedAssignmentId = null;

    #[Locked]
    public ?int $accountEmployeeId = null;

    #[Locked]
    public ?int $deletionEmployeeId = null;

    #[Locked]
    public ?int $statusEmployeeId = null;

    #[Locked]
    public ?bool $statusExpectedActive = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $deletionImpact = [];

    public string $employeeNumber = '';

    public string $name = '';

    public string $employmentType = EmploymentType::Staff->value;

    public string $position = '';

    public string $joinedAt = '';

    public string $endedAt = '';

    public string $nationalIdNumber = '';

    public string $gender = '';

    public string $birthPlace = '';

    public string $birthDate = '';

    public string $employmentStatus = '';

    public string $educationLevel = '';

    public string $educationMajor = '';

    public string $maritalStatus = '';

    public string $spouseName = '';

    public string $childrenCount = '';

    public string $personalPhone = '';

    public string $personalEmail = '';

    public string $domicileAddress = '';

    public string $emergencyPhone = '';

    public string $emergencyContactName = '';

    public string $emergencyContactRelationship = '';

    public string $assignmentUnitId = '';

    public string $assignmentEffectiveFrom = '';

    public string $assignmentEffectiveUntil = '';

    public bool $assignmentIsPrimary = false;

    public string $assignmentEndDate = '';

    public string $primaryEffectiveFrom = '';

    public string $accountEmail = '';

    public string $accountPassword = '';

    public string $accountPasswordConfirmation = '';

    public string $existingAccountId = '';

    public string $deletionConfirmation = '';

    public string $attendanceGroupId = '';

    public string $attendanceGroupEffectiveFrom = '';

    public string $attendanceGroupReason = '';

    /** @var array<int, int|string> */
    public array $placementUnitIds = [];

    public string $placementPrimaryUnitId = '';

    public string $placementEffectiveFrom = '';

    public string $currentAttendanceGroupLabel = 'Belum Diatur';

    public bool $isAttendanceGroupFormOpen = false;

    public bool $isAttendanceGroupConfirmOpen = false;

    /** @var array<string, mixed> */
    public array $attendanceGroupPreview = [];

    public function mount(): void
    {
        $this->authorize('viewAny', Employee::class);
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

    public function downloadEmployeeExport(EmployeeUnifiedTemplateSpreadsheet $spreadsheet): BinaryFileResponse
    {
        $this->authorize('export', Employee::class);
        $this->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'employmentTypeFilter' => ['nullable', Rule::enum(EmploymentType::class)],
            'unitFilter' => ['nullable', 'integer', Rule::exists('school_units', 'id')],
            'statusFilter' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $unit = $this->unitFilter === ''
            ? null
            : SchoolUnit::query()->findOrFail((int) $this->unitFilter);
        $path = $spreadsheet->createExport($actor, $this->filteredEmployeeQuery($this->today()));

        return response()
            ->download($path, 'Data-Pegawai-'.$this->exportFilenameSuffix($unit).'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ])
            ->deleteFileAfterSend(true);
    }

    public function updatedAttendanceGroupId(): void
    {
        $this->isAttendanceGroupConfirmOpen = false;
        $this->attendanceGroupPreview = [];
    }

    public function updatedAttendanceGroupEffectiveFrom(): void
    {
        $this->isAttendanceGroupConfirmOpen = false;
    }

    public function updatedAttendanceGroupReason(): void
    {
        $this->isAttendanceGroupConfirmOpen = false;
    }

    public function updatedPlacementUnitIds(): void
    {
        $unitIds = $this->normalizedPlacementUnitIds();

        if (count($unitIds) === 1) {
            $this->placementPrimaryUnitId = (string) $unitIds[0];
        } elseif ($this->placementPrimaryUnitId !== '' && ! in_array((int) $this->placementPrimaryUnitId, $unitIds, true)) {
            $this->placementPrimaryUnitId = '';
        }
    }

    public function updatedPlacementEffectiveFrom(): void
    {
        if ($this->employeeId === null) {
            return;
        }

        $employee = Employee::query()->find($this->employeeId, ['id']);

        if ($employee !== null) {
            $this->syncPlacementSelection($employee);
        }
    }

    public function openCreate(): void
    {
        $this->authorize('create', Employee::class);
        $this->resetEmployeeForm();
        $this->joinedAt = $this->today();
        $this->placementEffectiveFrom = $this->today();
        $this->attendanceGroupEffectiveFrom = $this->today();
        $this->attendanceGroupReason = 'Penetapan awal kelompok absensi.';
        $this->initializePayrollPanelForNewEmployee();
        $this->isEmployeeFormOpen = true;
    }

    public function edit(int $employeeId): void
    {
        $canManageBiodata = Gate::allows('manageBiodata', Employee::class);
        $employee = Employee::query()
            ->select($this->employeeFormColumns($canManageBiodata))
            ->findOrFail($employeeId);
        $this->authorize('update', $employee);
        $actorId = (int) auth()->id();

        $this->forgetEmployeeEditSnapshot();

        $this->employeeId = $employee->id;
        $this->employeeEditToken = Str::random(64);
        $this->employeeNumber = $employee->employee_number;
        $this->name = $employee->name;
        $this->employmentType = $employee->employment_type->value;
        $this->position = $employee->position ?? '';
        $this->joinedAt = $employee->joined_at->toDateString();
        $this->endedAt = $employee->ended_at?->toDateString() ?? '';
        $this->resetBiodataState();

        if ($canManageBiodata) {
            $this->nationalIdNumber = $employee->national_id_number ?? '';
            $this->gender = $employee->gender?->value ?? '';
            $this->birthPlace = $employee->birth_place ?? '';
            $this->birthDate = $employee->birth_date?->toDateString() ?? '';
            $this->employmentStatus = $employee->employment_status?->value ?? '';
            $this->educationLevel = $employee->education_level?->value ?? '';
            $this->educationMajor = $employee->education_major ?? '';
            $this->maritalStatus = $employee->marital_status?->value ?? '';
            $this->spouseName = $employee->spouse_name ?? '';
            $this->childrenCount = $employee->children_count === null ? '' : (string) $employee->children_count;
            $this->personalPhone = $employee->personal_phone ?? '';
            $this->personalEmail = $employee->personal_email ?? '';
            $this->domicileAddress = $employee->domicile_address ?? '';
            $this->emergencyPhone = $employee->emergency_phone ?? '';
            $this->emergencyContactName = $employee->emergency_contact_name ?? '';
            $this->emergencyContactRelationship = $employee->emergency_contact_relationship ?? '';
        }
        $this->placementEffectiveFrom = max($this->today(), $this->joinedAt);
        $this->syncPlacementSelection($employee);
        $this->attendanceGroupEffectiveFrom = $this->today();
        $this->attendanceGroupReason = '';

        $currentGroup = $employee->attendanceGroupAssignments()
            ->activeOn($this->today())
            ->with('attendanceGroup')
            ->first();

        $this->attendanceGroupId = (string) ($currentGroup?->attendance_group_id ?? '');
        $this->currentAttendanceGroupLabel = $currentGroup?->attendanceGroup->name ?? 'Belum Diatur';
        session()->put(
            $this->employeeEditSnapshotSessionKey($actorId, $employee->id, $this->employeeEditToken),
            $this->employeeEditSnapshotHash($employee, $actorId, $this->employeeEditToken, $canManageBiodata),
        );
        if ($this->canManagePayroll() || $this->canManageBankAccount()) {
            $this->loadPayrollPanel($employee);
        } else {
            $this->resetPayrollPanel();
        }
        $this->isEmployeeFormOpen = true;
        $this->resetValidation();
    }

    public function closeEmployeeForm(): void
    {
        $this->forgetEmployeeEditSnapshot();
        $this->isEmployeeFormOpen = false;
        $this->resetEmployeeForm();
    }

    public function saveEmployee(
        EmployeeAccountService $accountService,
        EmployeeAttendanceGroupService $attendanceGroupService,
        EmployeeUnitAssignmentService $unitAssignmentService,
        EmployeePayrollConfigurationService $payrollConfigurationService,
        EmployeeBankAccountService $bankAccountService,
    ): void {
        $employeeId = $this->employeeId;
        $canManageBiodata = Gate::allows('manageBiodata', Employee::class);
        $employee = $employeeId === null
            ? null
            : Employee::query()->select($this->employeeFormColumns($canManageBiodata))->findOrFail($employeeId);
        $this->authorize($employeeId === null ? 'create' : 'update', $employee ?? Employee::class);

        if (! $canManageBiodata && $this->hasSubmittedBiodata()) {
            abort(403);
        }

        if ((! Gate::allows('manage-payroll') && $this->hasSubmittedPayroll())
            || (! Gate::allows('manage-employee-bank-account') && $this->hasSubmittedBank())) {
            abort(403);
        }

        $this->employeeNumber = strtoupper(trim($this->employeeNumber));
        $this->normalizeBiodataState();
        $this->placementUnitIds = $this->normalizedPlacementUnitIds();
        $rules = [
            'employeeNumber' => [
                'required',
                'string',
                'max:50',
                Rule::unique('employees', 'employee_number')->ignore($employeeId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'employmentType' => ['required', Rule::enum(EmploymentType::class)],
            'position' => ['nullable', 'string', 'max:255'],
            'joinedAt' => ['required', 'date_format:Y-m-d'],
            'endedAt' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:joinedAt'],
            'placementUnitIds' => ['array'],
            'placementUnitIds.*' => [
                'integer',
                Rule::exists('school_units', 'id')->where('is_active', true),
            ],
            'placementPrimaryUnitId' => [
                'nullable',
                'integer',
                Rule::exists('school_units', 'id')->where('is_active', true),
            ],
            'placementEffectiveFrom' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$this->today(),
                'after_or_equal:joinedAt',
            ],
        ];

        if ($canManageBiodata) {
            $rules = [...$rules, ...$this->biodataValidationRules($employeeId)];
        }

        if (filled($this->endedAt)) {
            $rules['placementEffectiveFrom'][] = 'before_or_equal:endedAt';
        }

        if ($employeeId === null && filled($this->attendanceGroupId)) {
            $rules['attendanceGroupId'] = [
                'integer',
                Rule::exists('attendance_groups', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ];
            $rules['attendanceGroupEffectiveFrom'] = ['required', 'date_format:Y-m-d'];
        }

        $assignedGroupName = null;
        $automaticAccountCreated = false;

        try {
            DB::transaction(function () use (
                $accountService,
                $attendanceGroupService,
                $unitAssignmentService,
                $payrollConfigurationService,
                $bankAccountService,
                $employeeId,
                $rules,
                &$assignedGroupName,
                &$automaticAccountCreated,
            ): void {
                $lockedActor = User::query()
                    ->whereKey((int) auth()->id())
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedActorCanManageBiodata = Gate::forUser($lockedActor)->allows('manageBiodata', Employee::class);
                $lockedActorCanManagePayroll = Gate::forUser($lockedActor)->allows('manage-payroll');
                $lockedActorCanManageBankAccount = Gate::forUser($lockedActor)->allows('manage-employee-bank-account');

                if (! $lockedActorCanManageBiodata && $this->hasSubmittedBiodata()) {
                    abort(403);
                }

                if ((! $lockedActorCanManagePayroll && $this->hasSubmittedPayroll())
                    || (! $lockedActorCanManageBankAccount && $this->hasSubmittedBank())) {
                    abort(403);
                }

                $lockedEmployee = $employeeId === null
                    ? null
                    : Employee::query()
                        ->select($this->employeeFormColumns($lockedActorCanManageBiodata))
                        ->whereKey($employeeId)
                        ->lockForUpdate()
                        ->firstOrFail();
                Gate::forUser($lockedActor)->authorize(
                    $lockedEmployee === null ? 'create' : 'update',
                    $lockedEmployee ?? Employee::class,
                );

                if ($lockedEmployee !== null) {
                    $editToken = $this->employeeEditToken;
                    $snapshotHash = is_string($editToken)
                        ? session()->get($this->employeeEditSnapshotSessionKey($lockedActor->id, $lockedEmployee->id, $editToken))
                        : null;
                    $currentHash = is_string($editToken)
                        ? $this->employeeEditSnapshotHash($lockedEmployee, $lockedActor->id, $editToken, $lockedActorCanManageBiodata)
                        : null;

                    if (! is_string($snapshotHash) || ! is_string($currentHash) || ! hash_equals($snapshotHash, $currentHash)) {
                        throw ValidationException::withMessages([
                            'employeeConflict' => 'Data pegawai telah diperbarui oleh pengguna lain. Silakan muat ulang data terbaru sebelum menyimpan perubahan.',
                        ]);
                    }

                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->joinedAt) === 1
                        && ($this->endedAt === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->endedAt) === 1)) {
                        $this->ensureAssignmentsFitEmploymentPeriod($lockedEmployee, $this->joinedAt, $this->endedAt ?: null);
                    }
                }

                $validated = $this->validate($rules, $this->employeeValidationMessages());
                $selectedUnitIds = collect($validated['placementUnitIds'])
                    ->map(fn (int|string $unitId): int => (int) $unitId)
                    ->unique()
                    ->values()
                    ->all();
                $primaryUnitId = $validated['placementPrimaryUnitId'] === null || $validated['placementPrimaryUnitId'] === ''
                    ? null
                    : (int) $validated['placementPrimaryUnitId'];

                if (count($selectedUnitIds) > 1 && ! in_array($primaryUnitId, $selectedUnitIds, true)) {
                    throw ValidationException::withMessages([
                        'placementPrimaryUnitId' => 'Pilih tepat satu unit utama dari unit yang dipilih.',
                    ]);
                }

                if (count($selectedUnitIds) === 1) {
                    $primaryUnitId = $selectedUnitIds[0];
                } elseif ($selectedUnitIds === []) {
                    $primaryUnitId = null;
                }

                $employeeAttributes = [
                    'employee_number' => $validated['employeeNumber'],
                    'name' => trim($validated['name']),
                    'employment_type' => $validated['employmentType'],
                    'position' => filled($validated['position']) ? trim($validated['position']) : null,
                    'joined_at' => $validated['joinedAt'],
                    'ended_at' => $validated['endedAt'] ?: null,
                ];

                if ($lockedActorCanManageBiodata) {
                    $employeeAttributes = [...$employeeAttributes, ...$this->validatedBiodataAttributes($validated)];
                }

                if ($lockedEmployee === null) {
                    $savedEmployee = Employee::query()->create([...$employeeAttributes, 'is_active' => true]);
                    $identityChanged = false;
                } else {
                    $changedEmployeeAttributes = $this->changedEmployeeAttributes($lockedEmployee, $employeeAttributes);
                    $identityChanged = array_key_exists('name', $changedEmployeeAttributes)
                        || array_key_exists('position', $changedEmployeeAttributes);

                    if ($changedEmployeeAttributes !== []) {
                        $lockedEmployee->update($changedEmployeeAttributes);
                    }

                    $savedEmployee = $lockedEmployee;
                }

                if ($identityChanged && $savedEmployee->user_id !== null) {
                    $accountService->syncIdentity($savedEmployee->id);
                }

                if ($lockedEmployee === null && filled($this->attendanceGroupId)) {
                    $assignment = $attendanceGroupService->assign(
                        $savedEmployee->id,
                        (int) $this->attendanceGroupId,
                        $validated['attendanceGroupEffectiveFrom'],
                        $lockedActor->id,
                        'Penetapan awal kelompok absensi.',
                    );
                    $assignedGroupName = $assignment->attendanceGroup->name;
                }

                $this->syncEmployeeUnitPlacements(
                    $savedEmployee->fresh(),
                    $selectedUnitIds,
                    $primaryUnitId,
                    $validated['placementEffectiveFrom'],
                    $unitAssignmentService,
                    $lockedEmployee !== null,
                );

                if ($this->isPayrollPanelOpen && $lockedActorCanManagePayroll) {
                    $this->persistPayrollConfiguration($savedEmployee, $payrollConfigurationService, true);
                }

                if ($this->isPayrollPanelOpen && $lockedActorCanManageBankAccount) {
                    $this->persistBankAccount($savedEmployee, $bankAccountService, true);
                }

                if ($lockedEmployee === null && Gate::forUser($lockedActor)->allows('manageAccount', $savedEmployee)) {
                    $accountService->createAutomaticAccount($savedEmployee->id);
                    $automaticAccountCreated = true;
                }
            });
        } catch (ValidationException $exception) {
            $this->dispatch('employee-form-errors', tab: $this->firstEmployeeErrorTab($exception));

            throw $exception;
        } catch (QueryException $exception) {
            if ($this->isNationalIdUniqueViolation($exception)) {
                $this->dispatch('employee-form-errors', tab: 'biodata');

                throw ValidationException::withMessages([
                    'nationalIdNumber' => 'NIK sudah digunakan oleh pegawai lain.',
                ]);
            }

            throw $exception;
        }

        if ($assignedGroupName !== null) {
            $this->currentAttendanceGroupLabel = $assignedGroupName;
        }

        $message = $employeeId === null
            ? (! $automaticAccountCreated
                ? 'Data pegawai berhasil ditambahkan.'
                : 'Data pegawai dan akun login berhasil ditambahkan.')
            : 'Data pegawai berhasil diperbarui.';

        $this->closeEmployeeForm();

        if ($employeeId === null) {
            session()->flash('success', $message);
            $this->redirectRoute('employees.index');

            return;
        }

        $this->dispatch('annur-toast', message: $message, type: 'success');
    }

    public function saveEmployeePayroll(EmployeePayrollConfigurationService $service): void
    {
        $this->authorize('manage-payroll');
        $employee = $this->currentPayrollEmployee();

        try {
            $this->persistPayrollConfiguration($employee, $service, true);
        } catch (ValidationException $exception) {
            $this->dispatch('employee-form-errors', tab: 'payroll');

            throw $exception;
        }

        $this->loadPayrollPanel($employee);
        $this->dispatch('annur-toast', message: 'Informasi payroll pegawai berhasil disimpan.', type: 'success');
    }

    public function saveEmployeeBank(EmployeeBankAccountService $service): void
    {
        $this->authorize('manage-employee-bank-account');
        $employee = $this->currentPayrollEmployee();

        try {
            $this->persistBankAccount($employee, $service, true);
        } catch (ValidationException $exception) {
            $this->dispatch('employee-form-errors', tab: 'bank');

            throw $exception;
        }

        $this->loadPayrollPanel($employee);
        $this->dispatch('annur-toast', message: 'Informasi rekening bank pegawai berhasil disimpan.', type: 'success');
    }

    public function reloadPayrollPanel(): void
    {
        abort_unless($this->canManagePayroll() || $this->canManageBankAccount(), 403);

        if ($this->payrollEmployeeId !== null) {
            $this->loadPayrollPanel(Employee::query()->findOrFail($this->payrollEmployeeId, ['id', 'employee_number', 'name']));
        } else {
            $this->initializePayrollPanelForNewEmployee();
        }

        $this->resetValidation();
    }

    public function openAttendanceGroupForm(int $employeeId): void
    {
        $employee = Employee::query()->findOrFail($employeeId, ['id']);
        $this->authorize('update', $employee);

        $currentGroup = $employee->attendanceGroupAssignments()
            ->activeOn($this->today())
            ->with('attendanceGroup')
            ->first();

        $this->selectedEmployeeId = $employee->id;
        $this->attendanceGroupId = (string) ($currentGroup?->attendance_group_id ?? '');
        $this->attendanceGroupEffectiveFrom = $this->today();
        $this->attendanceGroupReason = '';
        $this->currentAttendanceGroupLabel = $currentGroup?->attendanceGroup->name ?? 'Belum Diatur';
        $this->attendanceGroupPreview = [];
        $this->isAttendanceGroupConfirmOpen = false;
        $this->isAttendanceGroupFormOpen = true;
        $this->resetValidation();
    }

    public function previewAttendanceGroupChange(EmployeeAttendanceGroupService $service): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);
        $validated = $this->validate(
            $this->attendanceGroupValidationRules(),
            $this->attendanceGroupValidationMessages(),
        );

        $attendanceGroupId = (int) $validated['attendanceGroupId'];
        $effectiveFrom = $validated['attendanceGroupEffectiveFrom'];
        $reason = $validated['attendanceGroupReason'];

        if (! $employee->attendanceGroupAssignments()->exists()) {
            $this->attendanceGroupPreview = $service->previewInitial(
                $employee->id,
                $attendanceGroupId,
                $effectiveFrom,
                (int) auth()->id(),
                $reason,
            );
        } else {
            $this->attendanceGroupPreview = $service->previewChange(
                $employee->id,
                $attendanceGroupId,
                $effectiveFrom,
                (int) auth()->id(),
                $reason,
            );
        }

        $this->isAttendanceGroupConfirmOpen = true;
    }

    public function confirmAttendanceGroupChange(EmployeeAttendanceGroupService $service): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);
        $validated = $this->validate(
            $this->attendanceGroupValidationRules(),
            $this->attendanceGroupValidationMessages(),
        );

        $attendanceGroupId = (int) $validated['attendanceGroupId'];
        $effectiveFrom = $validated['attendanceGroupEffectiveFrom'];
        $reason = $validated['attendanceGroupReason'];
        $actorId = (int) auth()->id();
        $isInitialAssignment = ! $employee->attendanceGroupAssignments()->exists();

        if ($isInitialAssignment) {
            $assignment = $service->assign($employee->id, $attendanceGroupId, $effectiveFrom, $actorId, $reason);
        } else {
            $assignment = $service->change($employee->id, $attendanceGroupId, $effectiveFrom, $actorId, $reason);
        }

        $this->currentAttendanceGroupLabel = $assignment->attendanceGroup->name;
        $this->closeAttendanceGroupForms();
        $this->dispatch('annur-toast', message: 'Kelompok absensi pegawai berhasil disimpan.', type: 'success');
    }

    public function openStatusConfirmation(int $employeeId): void
    {
        $this->closeStatusConfirmation();

        $employee = Employee::query()->findOrFail($employeeId, ['id', 'is_active']);
        $this->authorize('update', $employee);

        $this->statusEmployeeId = $employee->id;
        $this->statusExpectedActive = $employee->is_active;
        $this->isStatusConfirmationOpen = true;
        $this->resetValidation('status');
    }

    public function closeStatusConfirmation(): void
    {
        $this->isStatusConfirmationOpen = false;
        $this->statusEmployeeId = null;
        $this->statusExpectedActive = null;
        $this->resetValidation('status');
    }

    public function confirmStatusChange(): void
    {
        if ($this->statusEmployeeId === null || $this->statusExpectedActive === null) {
            return;
        }

        $employeeId = $this->statusEmployeeId;
        $expectedActive = $this->statusExpectedActive;

        $result = DB::transaction(function () use ($employeeId, $expectedActive): array {
            $employee = Employee::query()
                ->select(['id', 'joined_at', 'ended_at', 'is_active'])
                ->lockForUpdate()
                ->find($employeeId);
            $authorizationTarget = $employee ?? (new Employee)->forceFill(['id' => $employeeId]);
            $this->authorize('update', $authorizationTarget);

            if ($employee === null) {
                return ['status' => 'missing'];
            }

            if ($employee->is_active !== $expectedActive) {
                return ['status' => 'stale'];
            }

            if (! $employee->is_active) {
                $today = CarbonImmutable::parse($this->today());

                if ($employee->joined_at->gt($today) || ($employee->ended_at !== null && $employee->ended_at->lt($today))) {
                    throw ValidationException::withMessages([
                        'status' => 'Pegawai hanya dapat diaktifkan kembali ketika tanggal hari ini berada dalam masa kerja.',
                    ]);
                }
            }

            $employee->update(['is_active' => ! $employee->is_active]);

            return ['status' => 'updated', 'is_active' => $employee->is_active];
        });

        if ($result['status'] === 'missing') {
            $this->closeStatusConfirmation();
            $this->resetEmployeePage();
            $this->dispatch('annur-toast', message: 'Pegawai sudah tidak tersedia. Daftar telah diperbarui.', type: 'info');

            return;
        }

        if ($result['status'] === 'stale') {
            $this->addError('status', 'Status pegawai telah berubah. Tutup modal dan buka kembali untuk mengonfirmasi status terbaru.');

            return;
        }

        $this->closeStatusConfirmation();
        session()->flash('success', $result['is_active']
            ? 'Pegawai berhasil diaktifkan kembali. Status akun user tidak diubah.'
            : 'Pegawai berhasil dinonaktifkan. Riwayat penempatan tetap dipertahankan.');
    }

    public function openDeletionConfirmation(int $employeeId, EmployeeDeletionService $service): void
    {
        $this->closeDeletionConfirmation();

        $employee = Employee::query()->findOrFail($employeeId, ['id', 'employee_number']);
        $actor = $this->currentActor();
        Gate::forUser($actor)->authorize('forceDelete', $employee);

        if (trim($employee->employee_number) === '') {
            throw ValidationException::withMessages([
                'deletion' => 'Pegawai tidak memiliki NIP yang valid. Penghapusan memerlukan mekanisme konfirmasi alternatif.',
            ]);
        }

        $this->deletionEmployeeId = $employee->id;
        $this->deletionImpact = $service->preview($employee, $actor);
        $this->deletionConfirmation = '';
        session()->put(
            $this->deletionSnapshotSessionKey($actor->id, $employee->id),
            $this->deletionSnapshotHash($employee->id, $employee->employee_number),
        );
        $this->isDeletionConfirmationOpen = true;
        $this->resetValidation(['deletionConfirmation', 'deletion']);
    }

    public function closeDeletionConfirmation(): void
    {
        if ($this->deletionEmployeeId !== null && auth()->id() !== null) {
            session()->forget($this->deletionSnapshotSessionKey((int) auth()->id(), $this->deletionEmployeeId));
        }

        $this->isDeletionConfirmationOpen = false;
        $this->deletionEmployeeId = null;
        $this->deletionImpact = [];
        $this->deletionConfirmation = '';
        $this->resetValidation(['deletionConfirmation', 'deletion']);
    }

    public function confirmDeletion(EmployeeDeletionService $service): void
    {
        if ($this->deletionEmployeeId === null) {
            abort(404);
        }

        $employeeId = $this->deletionEmployeeId;
        $actor = $this->currentActor();
        $employee = Employee::query()->find($employeeId);
        $authorizationTarget = $employee ?? (new Employee)->forceFill(['id' => $employeeId]);
        Gate::forUser($actor)->authorize('forceDelete', $authorizationTarget);

        if ($employee === null) {
            $this->closeDeletionConfirmation();
            $this->resetEmployeePage();
            $this->dispatch('annur-toast', message: 'Pegawai sudah dihapus oleh proses lain. Daftar telah diperbarui.', type: 'info');

            return;
        }

        $snapshotHash = session()->get($this->deletionSnapshotSessionKey($actor->id, $employeeId));
        $currentHash = $this->deletionSnapshotHash($employee->id, $employee->employee_number);

        if (! is_string($snapshotHash) || ! hash_equals($snapshotHash, $currentHash)) {
            $this->addError('deletionConfirmation', 'NIP pegawai berubah setelah preview. Tutup modal dan buka kembali untuk mengonfirmasi data terbaru.');

            return;
        }

        if ($this->deletionConfirmation === '' || $this->deletionConfirmation !== $employee->employee_number) {
            $this->addError('deletionConfirmation', 'Ketik NIP pegawai secara tepat untuk melanjutkan penghapusan permanen.');

            return;
        }

        try {
            $result = $service->delete($employee, $actor, $employee->employee_number);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->addError('deletion', is_string($message) ? $message : 'Penghapusan pegawai diblokir demi keamanan data.');

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('deletion', 'Penghapusan pegawai gagal diproses. Tidak ada data yang dinyatakan berhasil dihapus.');

            return;
        }

        $this->closeDeletionConfirmation();
        $this->resetEmployeePage();

        if ($result['status'] === 'already_deleted') {
            $this->dispatch('annur-toast', message: 'Pegawai sudah dihapus oleh proses lain. Daftar telah diperbarui.', type: 'info');

            return;
        }

        $this->dispatch('annur-toast', message: 'Pegawai dan seluruh riwayat miliknya berhasil dihapus permanen.', type: 'success');
    }

    public function viewDetail(int $employeeId): void
    {
        $employee = Employee::query()->findOrFail($employeeId, ['id']);
        $this->authorize('view', $employee);

        $this->selectedEmployeeId = $employee->id;
        $this->isDetailOpen = true;
    }

    public function closeDetail(): void
    {
        $this->isDetailOpen = false;
        $this->selectedEmployeeId = null;
        $this->closeAssignmentForms();
        $this->closeAttendanceGroupForms();
        $this->closeAccountForms();
    }

    public function editFromDetail(): void
    {
        $employeeId = $this->selectedEmployeeId;

        if ($employeeId === null) {
            return;
        }

        $employee = Employee::query()->findOrFail($employeeId, ['id']);
        $this->authorize('update', $employee);

        $this->closeDetail();
        $this->edit($employeeId);
    }

    public function openCreateAccount(): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('manageAccount', $employee);

        if ($employee->user_id !== null) {
            throw ValidationException::withMessages(['account' => 'Pegawai ini sudah memiliki akun login.']);
        }

        $this->resetAccountForm();
        $this->accountEmployeeId = $employee->id;
        $this->isCreateAccountOpen = true;
    }

    public function createAccount(EmployeeAccountService $service): void
    {
        $employee = $this->accountEmployee();
        $this->authorize('manageAccount', $employee);

        $validated = $this->validate([
            'accountEmail' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'accountPassword' => ['required', 'string', 'same:accountPasswordConfirmation', Password::defaults()],
            'accountPasswordConfirmation' => ['required', 'string'],
        ], $this->accountValidationMessages());

        $service->create($employee->id, $validated['accountEmail'], $validated['accountPassword']);
        $this->closeAccountForms();
        session()->flash('success', 'Akun login pegawai berhasil dibuat dan dihubungkan.');
    }

    public function openLinkAccount(): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('manageAccount', $employee);

        if ($employee->user_id !== null) {
            throw ValidationException::withMessages(['account' => 'Pegawai ini sudah memiliki akun login.']);
        }

        $this->resetAccountForm();
        $this->accountEmployeeId = $employee->id;
        $this->isLinkAccountOpen = true;
    }

    public function linkAccount(EmployeeAccountService $service): void
    {
        $employee = $this->accountEmployee();
        $this->authorize('manageAccount', $employee);

        $validated = $this->validate([
            'existingAccountId' => ['required', 'integer', Rule::exists('users', 'id')],
        ], $this->accountValidationMessages());

        $service->link($employee->id, (int) $validated['existingAccountId']);
        $this->closeAccountForms();
        session()->flash('success', 'Akun employee existing berhasil dihubungkan.');
    }

    public function openManageAccount(): void
    {
        $employee = $this->selectedEmployee()->load('user');
        $this->authorize('manageAccount', $employee);

        if ($employee->user === null) {
            throw ValidationException::withMessages(['account' => 'Pegawai belum memiliki akun login.']);
        }

        $this->resetAccountForm();
        $this->accountEmployeeId = $employee->id;
        $this->accountEmail = $employee->user->email;
        $this->isManageAccountOpen = true;
    }

    public function updateAccountEmail(EmployeeAccountService $service): void
    {
        $employee = $this->accountEmployee()->load('user');
        $this->authorize('manageAccount', $employee);

        $validated = $this->validate([
            'accountEmail' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class, 'email')->ignore($employee->user_id),
            ],
        ], $this->accountValidationMessages());

        $service->updateEmail($employee->id, $validated['accountEmail']);
        $this->isManageAccountOpen = false;
        $this->resetAccountForm();
        session()->flash('success', 'Email akun pegawai berhasil diperbarui.');
    }

    public function openResetPassword(): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('manageAccount', $employee);

        if ($employee->user_id === null) {
            throw ValidationException::withMessages(['account' => 'Pegawai belum memiliki akun login.']);
        }

        $this->resetAccountForm();
        $this->accountEmployeeId = $employee->id;
        $this->isResetPasswordOpen = true;
    }

    public function resetAccountPassword(EmployeeAccountService $service): void
    {
        $employee = $this->accountEmployee();
        $this->authorize('manageAccount', $employee);

        $service->resetPassword($employee->id);
        $this->closeAccountForms();
        session()->flash('success', 'Password pegawai berhasil direset. Pegawai harus login kembali.');
    }

    public function toggleAccountStatus(int $employeeId, EmployeeAccountService $service): void
    {
        $employee = Employee::query()->findOrFail($employeeId);
        $this->authorize('manageAccount', $employee);
        $user = $service->toggleStatus($employee->id);

        session()->flash('success', $user->is_active
            ? 'Akun pegawai berhasil diaktifkan.'
            : 'Akun pegawai berhasil dinonaktifkan.');
    }

    public function detachAccount(int $employeeId, EmployeeAccountService $service): void
    {
        $employee = Employee::query()->findOrFail($employeeId);
        $this->authorize('manageAccount', $employee);
        $service->detach($employee->id);
        $this->closeAccountForms();

        session()->flash('success', 'Hubungan akun dilepas dan akun dinonaktifkan untuk mencegah akses tanpa relasi.');
    }

    public function openAssignmentForm(): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);

        $this->resetAssignmentForm();
        $this->assignmentEffectiveFrom = $this->today();
        $this->isAssignmentFormOpen = true;
    }

    public function saveAssignment(EmployeeUnitAssignmentService $service): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);

        $validated = $this->validate([
            'assignmentUnitId' => ['required', 'integer', Rule::exists('school_units', 'id')],
            'assignmentEffectiveFrom' => ['required', 'date_format:Y-m-d'],
            'assignmentEffectiveUntil' => ['nullable', 'date_format:Y-m-d', 'after:assignmentEffectiveFrom'],
            'assignmentIsPrimary' => ['boolean'],
        ], [
            'assignmentUnitId.required' => 'Unit sekolah wajib dipilih.',
            'assignmentUnitId.exists' => 'Unit sekolah tidak ditemukan.',
            'assignmentEffectiveFrom.required' => 'Tanggal mulai wajib diisi.',
            'assignmentEffectiveUntil.after' => 'Tanggal akhir harus setelah tanggal mulai.',
        ]);

        $service->assign(
            $employee->id,
            (int) $validated['assignmentUnitId'],
            $validated['assignmentEffectiveFrom'],
            $validated['assignmentEffectiveUntil'] ?: null,
            $validated['assignmentIsPrimary'],
        );

        $this->isAssignmentFormOpen = false;
        $this->resetAssignmentForm();
        session()->flash('success', 'Penempatan unit berhasil ditambahkan.');
    }

    public function openEndAssignment(int $assignmentId): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);
        $this->assignmentForSelectedEmployee($assignmentId);

        $this->selectedAssignmentId = $assignmentId;
        $this->assignmentEndDate = $this->today();
        $this->isEndAssignmentOpen = true;
        $this->resetValidation();
    }

    public function endAssignment(EmployeeUnitAssignmentService $service): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);

        $validated = $this->validate([
            'assignmentEndDate' => ['required', 'date_format:Y-m-d'],
        ], [
            'assignmentEndDate.required' => 'Tanggal akhir wajib diisi.',
        ]);

        $service->endAssignment($employee->id, $this->requiredAssignmentId(), $validated['assignmentEndDate']);

        $this->isEndAssignmentOpen = false;
        $this->selectedAssignmentId = null;
        session()->flash('success', 'Penempatan berhasil diakhiri tanpa menghapus riwayat.');
    }

    public function openPrimaryForm(int $assignmentId): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);
        $this->assignmentForSelectedEmployee($assignmentId);

        $this->selectedAssignmentId = $assignmentId;
        $this->primaryEffectiveFrom = $this->today();
        $this->isPrimaryFormOpen = true;
        $this->resetValidation();
    }

    public function changePrimary(EmployeeUnitAssignmentService $service): void
    {
        $employee = $this->selectedEmployee();
        $this->authorize('update', $employee);

        $validated = $this->validate([
            'primaryEffectiveFrom' => ['required', 'date_format:Y-m-d'],
        ], [
            'primaryEffectiveFrom.required' => 'Tanggal berlaku unit utama wajib diisi.',
        ]);

        $service->changePrimary($employee->id, $this->requiredAssignmentId(), $validated['primaryEffectiveFrom']);

        $this->isPrimaryFormOpen = false;
        $this->selectedAssignmentId = null;
        session()->flash('success', 'Unit utama berhasil diubah dengan riwayat yang tetap terjaga.');
    }

    public function render(): View
    {
        $this->authorize('viewAny', Employee::class);
        $today = $this->today();
        $canManageBiodata = Gate::allows('manageBiodata', Employee::class);
        $schoolUnits = SchoolUnit::query()
            ->orderByDesc('is_active')
            ->ordered()
            ->get(['id', 'code', 'name', 'is_active']);
        $needsAttendanceGroupOptions = $this->isEmployeeFormOpen
            || $this->isAttendanceGroupFormOpen
            || $this->isAttendanceGroupConfirmOpen;

        $filteredEmployees = $this->filteredEmployeeQuery($today);
        $employeeStatistics = $this->employeeStatistics((clone $filteredEmployees)->reorder());
        $employees = (clone $filteredEmployees)
            ->select([
                'id',
                'user_id',
                'employee_number',
                'name',
                'employment_type',
                'position',
                'joined_at',
                'ended_at',
                'is_active',
                'created_at',
            ])
            ->with([
                'unitAssignments' => function ($query) use ($today): void {
                    $query
                        ->with('schoolUnit:id,code,name')
                        ->whereDate('effective_from', '<=', $today)
                        ->where(function ($periodQuery) use ($today): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                        })
                        ->orderByDesc('is_primary')
                        ->orderBy('effective_from');
                },
                'attendanceGroupAssignments' => function ($query) use ($today): void {
                    $query
                        ->activeOn($today)
                        ->with('attendanceGroup:id,code,name,schedule_mode,is_attendance_required,is_active');
                },
            ])
            ->withCount(['unitAssignments as active_units_count' => function ($query) use ($today): void {
                $query
                    ->whereDate('effective_from', '<=', $today)
                    ->where(function ($periodQuery) use ($today): void {
                        $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                    });
            }])
            ->paginate(10);

        $canManagePayroll = Gate::allows('manage-payroll');
        $canManageBankAccount = Gate::allows('manage-employee-bank-account');
        $selectedEmployee = $this->selectedEmployeeId === null
            ? null
            : Employee::query()
                ->select($this->employeeFormColumns($canManageBiodata))
                ->with([
                    'user:id,name,email,is_active',
                    'unitAssignments' => fn ($query) => $query->with('schoolUnit:id,code,name,is_active')->orderByDesc('effective_from')->orderByDesc('id'),
                    'attendanceGroupAssignments' => fn ($query) => $query
                        ->with('attendanceGroup:id,code,name,schedule_mode,is_attendance_required,is_active')
                        ->with('createdBy:id,name')
                        ->orderByDesc('effective_from')
                        ->orderByDesc('id'),
                ])
                ->findOrFail($this->selectedEmployeeId);

        $statusEmployee = $this->statusEmployeeId === null
            ? null
            : Employee::query()->find($this->statusEmployeeId, ['id', 'employee_number', 'name', 'is_active']);

        $payrollPanelEmployee = $this->payrollEmployeeId === null
            ? null
            : Employee::query()->find($this->payrollEmployeeId, ['id']);

        $detailPayrollComponents = collect();
        $detailBankAccount = null;

        if ($selectedEmployee !== null && $canManagePayroll) {
            $components = $this->activePayrollComponents();
            $configurations = EmployeePayrollComponent::query()
                ->where('employee_id', $selectedEmployee->id)
                ->whereIn('payroll_component_id', $components->pluck('id'))
                ->get(['id', 'employee_id', 'payroll_component_id', 'rate', 'fixed_amount'])
                ->keyBy('payroll_component_id');

            $detailPayrollComponents = $components->map(fn (PayrollComponent $component): array => [
                'component' => $component,
                'configuration' => $configurations->get($component->id),
            ]);
        }

        if ($selectedEmployee !== null && $canManageBankAccount) {
            $detailBankAccount = EmployeeBankAccount::query()
                ->where('employee_id', $selectedEmployee->id)
                ->first(['id', 'employee_id', 'bank_name', 'account_number', 'account_holder_name', 'is_active']);
        }

        return view('livewire.employee-management', [
            'employees' => $employees,
            'employeeStatistics' => $employeeStatistics,
            'selectedEmployee' => $selectedEmployee,
            'statusEmployee' => $statusEmployee,
            'schoolUnits' => $schoolUnits,
            'activeSchoolUnits' => $schoolUnits->where('is_active', true)->values(),
            'attendanceGroups' => $needsAttendanceGroupOptions
                ? AttendanceGroup::query()->active()->orderBy('id')->get(['id', 'code', 'name', 'schedule_mode', 'is_attendance_required', 'is_active'])
                : collect(),
            'attendanceScheduleModes' => AttendanceScheduleMode::options(),
            'employmentTypes' => EmploymentType::options(),
            'employmentStatuses' => EmployeeEmploymentStatus::options(),
            'employeeGenders' => EmployeeGender::options(),
            'educationLevels' => EmployeeEducationLevel::options(),
            'maritalStatuses' => EmployeeMaritalStatus::options(),
            'canManageBiodata' => $canManageBiodata,
            'canManagePayroll' => $canManagePayroll,
            'canManageBankAccount' => $canManageBankAccount,
            'detailPayrollComponents' => $detailPayrollComponents,
            'detailBankAccount' => $detailBankAccount,
            'today' => $today,
            'activePayrollComponents' => $this->isPayrollPanelOpen && $canManagePayroll ? $this->activePayrollComponents() : collect(),
            'inactivePayrollConfigurations' => $this->isPayrollPanelOpen && $canManagePayroll && $payrollPanelEmployee !== null
                ? $this->inactivePayrollConfigurations($payrollPanelEmployee)
                : collect(),
            'availableEmployeeAccounts' => $this->isLinkAccountOpen
                && (auth()->user()->isSuperAdmin() || auth()->user()->isAdminKepegawaian())
                ? User::query()
                    ->where('role', User::ROLE_EMPLOYEE)
                    ->whereDoesntHave('employee')
                    ->orderBy('name')
                    ->limit(100)
                    ->get(['id', 'name', 'email', 'is_active'])
                : collect(),
        ])->response(function (Response $response): void {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        });
    }

    private function resetEmployeePage(): void
    {
        $this->authorize('viewAny', Employee::class);
        $this->resetPage();
    }

    /** @return Builder<Employee> */
    private function filteredEmployeeQuery(string $today): Builder
    {
        return Employee::query()
            ->when($this->search !== '', function (Builder $query): void {
                $query->where(function (Builder $searchQuery): void {
                    $searchQuery
                        ->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('employee_number', 'like', '%'.$this->search.'%')
                        ->orWhere('position', 'like', '%'.$this->search.'%');
                });
            })
            ->when($this->employmentTypeFilter !== '', fn (Builder $query): Builder => $query->where('employment_type', $this->employmentTypeFilter))
            ->when($this->statusFilter !== '', fn (Builder $query): Builder => $query->where('is_active', $this->statusFilter === 'active'))
            ->when($this->unitFilter !== '', function (Builder $query) use ($today): void {
                $query->whereHas('unitAssignments', function (Builder $assignmentQuery) use ($today): void {
                    $assignmentQuery
                        ->where('school_unit_id', $this->unitFilter)
                        ->whereDate('effective_from', '<=', $today)
                        ->where(function (Builder $periodQuery) use ($today): void {
                            $periodQuery->whereNull('effective_until')->orWhereDate('effective_until', '>', $today);
                        });
                });
            })
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<Employee>  $query
     * @return array{total:int,male:int,female:int,active:int,inactive:int}
     */
    private function employeeStatistics(Builder $query): array
    {
        $statistics = $query
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN gender = ? THEN 1 ELSE 0 END) AS male', [EmployeeGender::Male->value])
            ->selectRaw('SUM(CASE WHEN gender = ? THEN 1 ELSE 0 END) AS female', [EmployeeGender::Female->value])
            ->selectRaw('SUM(CASE WHEN is_active = ? THEN 1 ELSE 0 END) AS active', [true])
            ->selectRaw('SUM(CASE WHEN is_active = ? THEN 1 ELSE 0 END) AS inactive', [false])
            ->toBase()
            ->first();

        return [
            'total' => (int) ($statistics?->total ?? 0),
            'male' => (int) ($statistics?->male ?? 0),
            'female' => (int) ($statistics?->female ?? 0),
            'active' => (int) ($statistics?->active ?? 0),
            'inactive' => (int) ($statistics?->inactive ?? 0),
        ];
    }

    private function exportFilenameSuffix(?SchoolUnit $unit): string
    {
        if ($unit === null) {
            return 'Semua-Unit';
        }

        $suffix = trim(preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($unit->displayLabel())) ?? '', '-');

        return $suffix !== '' ? $suffix : 'Unit-'.$unit->id;
    }

    private function currentActor(): User
    {
        $actor = User::query()->find((int) auth()->id());

        abort_if($actor === null, 403);

        return $actor;
    }

    private function deletionSnapshotSessionKey(int $actorId, int $employeeId): string
    {
        return "employee_deletion_snapshot_{$actorId}_{$employeeId}";
    }

    private function deletionSnapshotHash(int $employeeId, string $employeeNumber): string
    {
        return hash_hmac('sha256', $employeeId."\0".$employeeNumber, (string) config('app.key'));
    }

    private function employeeEditSnapshotSessionKey(int $actorId, int $employeeId, string $editToken): string
    {
        return "employee_edit_snapshot_{$actorId}_{$employeeId}_{$editToken}";
    }

    private function employeeEditSnapshotHash(
        Employee $employee,
        int $actorId,
        string $editToken,
        bool $includeBiodata,
    ): string {
        $snapshot = [
            'actor_id' => $actorId,
            'employee_id' => $employee->id,
            'edit_token' => $editToken,
            'user_id' => $employee->user_id,
            'employee_number' => $employee->employee_number,
            'name' => $employee->name,
            'employment_type' => $employee->employment_type->value,
            'position' => $employee->position,
            'joined_at' => $employee->joined_at->toDateString(),
            'ended_at' => $employee->ended_at?->toDateString(),
            'is_active' => $employee->is_active,
        ];

        if ($includeBiodata) {
            $snapshot['biodata'] = [
                'national_id_number' => $employee->national_id_number,
                'gender' => $employee->gender?->value,
                'birth_place' => $employee->birth_place,
                'birth_date' => $employee->birth_date?->toDateString(),
                'employment_status' => $employee->employment_status?->value,
                'education_level' => $employee->education_level?->value,
                'education_major' => $employee->education_major,
                'marital_status' => $employee->marital_status?->value,
                'spouse_name' => $employee->spouse_name,
                'children_count' => $employee->children_count,
                'personal_phone' => $employee->personal_phone,
                'personal_email' => $employee->personal_email,
                'domicile_address' => $employee->domicile_address,
                'emergency_phone' => $employee->emergency_phone,
                'emergency_contact_name' => $employee->emergency_contact_name,
                'emergency_contact_relationship' => $employee->emergency_contact_relationship,
            ];
        }

        $payload = json_encode($snapshot, JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function forgetEmployeeEditSnapshot(): void
    {
        if ($this->employeeId === null || $this->employeeEditToken === null || auth()->id() === null) {
            return;
        }

        session()->forget($this->employeeEditSnapshotSessionKey(
            (int) auth()->id(),
            $this->employeeId,
            $this->employeeEditToken,
        ));
    }

    private function resetEmployeeForm(): void
    {
        $this->reset([
            'employeeId',
            'employeeEditToken',
            'employeeNumber',
            'name',
            'position',
            'joinedAt',
            'endedAt',
            'nationalIdNumber',
            'gender',
            'birthPlace',
            'birthDate',
            'employmentStatus',
            'educationLevel',
            'educationMajor',
            'maritalStatus',
            'spouseName',
            'childrenCount',
            'personalPhone',
            'personalEmail',
            'domicileAddress',
            'emergencyPhone',
            'emergencyContactName',
            'emergencyContactRelationship',
            'attendanceGroupId',
            'attendanceGroupEffectiveFrom',
            'attendanceGroupReason',
            'placementUnitIds',
            'placementPrimaryUnitId',
            'placementEffectiveFrom',
            'currentAttendanceGroupLabel',
        ]);
        $this->employmentType = EmploymentType::Staff->value;
        $this->closeAttendanceGroupForms();
        $this->resetPayrollPanel();
        $this->resetValidation();
    }

    private function resetAssignmentForm(): void
    {
        $this->reset(['assignmentUnitId', 'assignmentEffectiveFrom', 'assignmentEffectiveUntil', 'assignmentIsPrimary']);
        $this->resetValidation();
    }

    private function closeAssignmentForms(): void
    {
        $this->isAssignmentFormOpen = false;
        $this->isEndAssignmentOpen = false;
        $this->isPrimaryFormOpen = false;
        $this->selectedAssignmentId = null;
        $this->resetAssignmentForm();
    }

    public function closeAttendanceGroupForms(): void
    {
        $this->isAttendanceGroupFormOpen = false;
        $this->isAttendanceGroupConfirmOpen = false;
        $this->attendanceGroupPreview = [];
        $this->attendanceGroupReason = '';
    }

    /** @return array<string, array<int, mixed>> */
    private function attendanceGroupValidationRules(): array
    {
        return [
            'attendanceGroupId' => [
                'required',
                'integer',
                Rule::exists('attendance_groups', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'attendanceGroupEffectiveFrom' => ['required', 'date_format:Y-m-d'],
            'attendanceGroupReason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    private function attendanceGroupValidationMessages(): array
    {
        return [
            'attendanceGroupId.required' => 'Kelompok absensi wajib dipilih.',
            'attendanceGroupId.exists' => 'Kelompok absensi tidak ditemukan atau tidak aktif.',
            'attendanceGroupEffectiveFrom.required' => 'Tanggal mulai berlaku wajib diisi.',
            'attendanceGroupEffectiveFrom.date_format' => 'Format tanggal mulai tidak valid.',
            'attendanceGroupReason.required' => 'Alasan perubahan wajib diisi.',
            'attendanceGroupReason.min' => 'Alasan perubahan minimal 3 karakter.',
        ];
    }

    private function closeAccountForms(): void
    {
        $this->isCreateAccountOpen = false;
        $this->isLinkAccountOpen = false;
        $this->isManageAccountOpen = false;
        $this->isResetPasswordOpen = false;
        $this->resetAccountForm();
    }

    private function resetAccountForm(): void
    {
        $this->reset([
            'accountEmployeeId',
            'accountEmail',
            'accountPassword',
            'accountPasswordConfirmation',
            'existingAccountId',
        ]);
        $this->resetValidation();
    }

    private function accountEmployee(): Employee
    {
        if ($this->accountEmployeeId === null) {
            abort(404);
        }

        return Employee::query()->findOrFail($this->accountEmployeeId);
    }

    private function selectedEmployee(): Employee
    {
        if ($this->selectedEmployeeId === null) {
            abort(404);
        }

        return Employee::query()->findOrFail($this->selectedEmployeeId, [
            'id',
            'user_id',
            'employee_number',
            'name',
            'employment_type',
            'position',
            'joined_at',
            'ended_at',
            'is_active',
        ]);
    }

    private function assignmentForSelectedEmployee(int $assignmentId): EmployeeUnit
    {
        $assignment = EmployeeUnit::query()
            ->where('employee_id', $this->selectedEmployee()->id)
            ->find($assignmentId);

        abort_if($assignment === null, 404);

        return $assignment;
    }

    private function requiredAssignmentId(): int
    {
        if ($this->selectedAssignmentId === null) {
            abort(404);
        }

        return $this->selectedAssignmentId;
    }

    /** @return array<string, string> */
    private function employeeValidationMessages(): array
    {
        return [
            'employeeNumber.required' => 'Nomor pegawai wajib diisi.',
            'employeeNumber.unique' => 'Nomor pegawai sudah digunakan.',
            'name.required' => 'Nama pegawai wajib diisi.',
            'employmentType.required' => 'Jenis pegawai wajib dipilih.',
            'employmentType.enum' => 'Jenis pegawai tidak valid.',
            'joinedAt.required' => 'Tanggal bergabung wajib diisi.',
            'endedAt.after_or_equal' => 'Tanggal akhir kerja tidak boleh sebelum tanggal bergabung.',
            'nationalIdNumber.regex' => 'NIK harus terdiri dari tepat 16 digit.',
            'gender.enum' => 'Jenis kelamin tidak valid.',
            'birthDate.before_or_equal' => 'Tanggal lahir tidak boleh melebihi hari ini.',
            'employmentStatus.in' => 'Status kepegawaian tidak valid.',
            'educationLevel.enum' => 'Pendidikan terakhir tidak valid.',
            'maritalStatus.enum' => 'Status pernikahan tidak valid.',
            'childrenCount.integer' => 'Jumlah anak harus berupa bilangan bulat.',
            'childrenCount.between' => 'Jumlah anak harus antara 0 dan 65535.',
            'personalEmail.email' => 'Format email pribadi tidak valid.',
            'placementUnitIds.array' => 'Format penempatan unit tidak valid.',
            'placementUnitIds.*.exists' => 'Unit penempatan tidak ditemukan atau tidak aktif.',
            'placementPrimaryUnitId.exists' => 'Unit utama tidak ditemukan atau tidak aktif.',
            'placementEffectiveFrom.required' => 'Tanggal efektif penempatan wajib diisi.',
            'placementEffectiveFrom.after_or_equal' => 'Tanggal efektif penempatan tidak boleh sebelum tanggal bergabung atau hari ini.',
            'placementEffectiveFrom.before_or_equal' => 'Tanggal efektif penempatan tidak boleh setelah tanggal akhir kerja.',
        ];
    }

    /** @return array<string, string> */
    private function accountValidationMessages(): array
    {
        return [
            'accountEmail.required' => 'Email akun wajib diisi.',
            'accountEmail.email' => 'Format email tidak valid.',
            'accountEmail.lowercase' => 'Email harus menggunakan huruf kecil.',
            'accountEmail.unique' => 'Email sudah digunakan akun lain.',
            'accountPassword.required' => 'Password wajib diisi.',
            'accountPassword.same' => 'Konfirmasi password tidak cocok.',
            'accountPasswordConfirmation.required' => 'Konfirmasi password wajib diisi.',
            'existingAccountId.required' => 'Pilih akun employee yang akan dihubungkan.',
            'existingAccountId.exists' => 'Akun yang dipilih tidak ditemukan.',
        ];
    }

    /** @return array<int, int> */
    private function normalizedPlacementUnitIds(): array
    {
        return collect($this->placementUnitIds)
            ->filter(fn (int|string|null $unitId): bool => $unitId !== null && $unitId !== '')
            ->map(fn (int|string $unitId): int => (int) $unitId)
            ->unique()
            ->values()
            ->all();
    }

    /** @return Collection<int, EmployeeUnit> */
    private function activeUnitAssignments(Employee $employee, string $referenceDate): Collection
    {
        return EmployeeUnit::query()
            ->with('schoolUnit:id,code,name,is_active')
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', '<=', $referenceDate)
            ->where(function (Builder $periodQuery) use ($referenceDate): void {
                $periodQuery
                    ->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $referenceDate);
            })
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get();
    }

    private function syncPlacementSelection(Employee $employee): void
    {
        if ($this->placementEffectiveFrom === '') {
            return;
        }

        $selectableAssignments = $this->activeUnitAssignments($employee, $this->placementEffectiveFrom)
            ->filter(fn (EmployeeUnit $assignment): bool => $assignment->schoolUnit?->is_active === true);
        $primaryAssignment = $selectableAssignments->firstWhere('is_primary', true);

        $this->placementUnitIds = $selectableAssignments
            ->pluck('school_unit_id')
            ->map(fn (int $unitId): int => $unitId)
            ->values()
            ->all();
        $this->placementPrimaryUnitId = $primaryAssignment === null
            ? ''
            : (string) $primaryAssignment->school_unit_id;
    }

    /**
     * @param  array<int, int>  $selectedUnitIds
     */
    private function syncEmployeeUnitPlacements(
        Employee $employee,
        array $selectedUnitIds,
        ?int $primaryUnitId,
        string $referenceDate,
        EmployeeUnitAssignmentService $service,
        bool $isEdit,
    ): void {
        DB::transaction(function () use (
            $employee,
            $selectedUnitIds,
            $primaryUnitId,
            $referenceDate,
            $service,
            $isEdit,
        ): void {
            if (! $isEdit) {
                foreach ($selectedUnitIds as $unitId) {
                    $service->assign($employee->id, $unitId, $referenceDate, null, $unitId === $primaryUnitId);
                }

                return;
            }

            $activeAssignments = $this->activeUnitAssignments($employee, $referenceDate);
            $activeByUnit = $activeAssignments->keyBy('school_unit_id');
            $selectableUnitIds = $activeAssignments
                ->filter(fn (EmployeeUnit $assignment): bool => $assignment->schoolUnit?->is_active === true)
                ->pluck('school_unit_id')
                ->map(fn (int $unitId): int => $unitId)
                ->values()
                ->all();

            $removedUnitIds = array_diff($selectableUnitIds, $selectedUnitIds);
            $addedUnitIds = array_diff($selectedUnitIds, $selectableUnitIds);

            foreach ($removedUnitIds as $unitId) {
                $assignment = $activeByUnit->get($unitId);

                if ($assignment === null) {
                    throw ValidationException::withMessages([
                        'placementUnitIds' => 'Penempatan aktif tidak ditemukan. Muat ulang data pegawai dan coba lagi.',
                    ]);
                }

                $isTodayReference = $referenceDate === CarbonImmutable::now(config('app.timezone'))->toDateString();
                $isSameDayStart = $assignment->effective_from->toDateString() === $referenceDate;

                if ($isTodayReference && $isSameDayStart) {
                    $service->removeAssignmentFromDate($employee->id, $assignment->id, $referenceDate);
                } elseif ($isTodayReference && $assignment->effective_until !== null && $assignment->effective_from->toDateString() < $referenceDate) {
                    $service->removeAssignmentFromDate($employee->id, $assignment->id, $referenceDate);
                } elseif ($assignment->effective_until !== null) {
                    throw ValidationException::withMessages([
                        'placementUnitIds' => 'Penempatan dengan tanggal akhir terjadwal tidak dapat dilepas dari form ini.',
                    ]);
                } else {
                    $service->endAssignment($employee->id, $assignment->id, $referenceDate);
                }
            }

            foreach ($addedUnitIds as $unitId) {
                $service->assign($employee->id, $unitId, $referenceDate, null, false);
            }

            if ($primaryUnitId === null) {
                return;
            }

            $freshEmployee = $employee->fresh();

            if ($freshEmployee === null) {
                return;
            }

            $activeAfterChanges = $this->activeUnitAssignments($freshEmployee, $referenceDate);
            $targetAssignment = $activeAfterChanges->firstWhere('school_unit_id', $primaryUnitId);
            $currentPrimaryAssignment = $activeAfterChanges->firstWhere('is_primary', true);

            if ($targetAssignment === null) {
                throw ValidationException::withMessages([
                    'placementPrimaryUnitId' => 'Unit utama harus menjadi penempatan aktif pada tanggal efektif.',
                ]);
            }

            if ($currentPrimaryAssignment?->school_unit_id === $primaryUnitId) {
                return;
            }

            $service->changePrimary($employee->id, $targetAssignment->id, $referenceDate);
        });
    }

    private function ensureAssignmentsFitEmploymentPeriod(Employee $employee, string $joinedAt, ?string $endedAt): void
    {
        $employmentUntil = $endedAt === null ? null : CarbonImmutable::parse($endedAt)->addDay()->toDateString();

        $hasInvalidAssignment = $employee->unitAssignments()
            ->where(function (Builder $query) use ($joinedAt, $employmentUntil): void {
                $query->whereDate('effective_from', '<', $joinedAt);

                if ($employmentUntil !== null) {
                    $query->orWhereDate('effective_from', '>=', $employmentUntil)
                        ->orWhereNull('effective_until')
                        ->orWhereDate('effective_until', '>', $employmentUntil);
                }
            })
            ->exists();

        if ($hasInvalidAssignment) {
            throw ValidationException::withMessages([
                'endedAt' => 'Periode kerja baru tidak mencakup seluruh riwayat penempatan pegawai.',
            ]);
        }
    }

    /** @return list<string> */
    private function employeeFormColumns(bool $includeBiodata): array
    {
        $columns = [
            'id',
            'user_id',
            'employee_number',
            'name',
            'employment_type',
            'position',
            'joined_at',
            'ended_at',
            'is_active',
        ];

        if (! $includeBiodata) {
            return $columns;
        }

        return [...$columns,
            'national_id_number',
            'gender',
            'birth_place',
            'birth_date',
            'employment_status',
            'education_level',
            'education_major',
            'marital_status',
            'spouse_name',
            'children_count',
            'personal_phone',
            'personal_email',
            'domicile_address',
            'emergency_phone',
            'emergency_contact_name',
            'emergency_contact_relationship',
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function biodataValidationRules(?int $employeeId): array
    {
        return [
            'nationalIdNumber' => [
                'nullable',
                'string',
                'regex:/^\d{16}$/',
                function (string $attribute, mixed $value, \Closure $fail) use ($employeeId): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    $query = Employee::query()
                        ->where('national_id_hash', Employee::nationalIdHash($value));

                    if ($employeeId !== null) {
                        $query->whereKeyNot($employeeId);
                    }

                    if ($query->exists()) {
                        $fail('NIK sudah digunakan oleh pegawai lain.');
                    }
                },
            ],
            'gender' => ['nullable', Rule::enum(EmployeeGender::class)],
            'birthPlace' => ['nullable', 'string', 'max:100'],
            'birthDate' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'employmentStatus' => ['nullable', Rule::in(EmployeeEmploymentStatus::inputValues())],
            'educationLevel' => ['nullable', Rule::enum(EmployeeEducationLevel::class)],
            'educationMajor' => ['nullable', 'string', 'max:150'],
            'maritalStatus' => ['nullable', Rule::enum(EmployeeMaritalStatus::class)],
            'spouseName' => ['nullable', 'string', 'max:255'],
            'childrenCount' => ['nullable', 'integer', 'between:0,65535'],
            'personalPhone' => ['nullable', 'string', 'max:25'],
            'personalEmail' => ['nullable', 'email:rfc', 'max:254'],
            'domicileAddress' => ['nullable', 'string', 'max:2000'],
            'emergencyPhone' => ['nullable', 'string', 'max:25'],
            'emergencyContactName' => ['nullable', 'string', 'max:255'],
            'emergencyContactRelationship' => ['nullable', 'string', 'max:50'],
        ];
    }

    /** @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function validatedBiodataAttributes(array $validated): array
    {
        return [
            'national_id_number' => $this->nullableString($validated['nationalIdNumber'] ?? null),
            'gender' => $this->nullableString($validated['gender'] ?? null),
            'birth_place' => $this->nullableString($validated['birthPlace'] ?? null),
            'birth_date' => $this->nullableString($validated['birthDate'] ?? null),
            'employment_status' => $this->nullableString($validated['employmentStatus'] ?? null),
            'education_level' => $this->nullableString($validated['educationLevel'] ?? null),
            'education_major' => $this->nullableString($validated['educationMajor'] ?? null),
            'marital_status' => $this->nullableString($validated['maritalStatus'] ?? null),
            'spouse_name' => $this->nullableString($validated['spouseName'] ?? null),
            'children_count' => ($validated['childrenCount'] ?? '') === ''
                ? null
                : (int) $validated['childrenCount'],
            'personal_phone' => $this->nullableString($validated['personalPhone'] ?? null),
            'personal_email' => $this->nullableString($validated['personalEmail'] ?? null),
            'domicile_address' => $this->nullableString($validated['domicileAddress'] ?? null),
            'emergency_phone' => $this->nullableString($validated['emergencyPhone'] ?? null),
            'emergency_contact_name' => $this->nullableString($validated['emergencyContactName'] ?? null),
            'emergency_contact_relationship' => $this->nullableString($validated['emergencyContactRelationship'] ?? null),
        ];
    }

    private function normalizeBiodataState(): void
    {
        foreach ([
            'nationalIdNumber',
            'gender',
            'birthPlace',
            'birthDate',
            'employmentStatus',
            'educationLevel',
            'educationMajor',
            'maritalStatus',
            'spouseName',
            'childrenCount',
            'personalPhone',
            'personalEmail',
            'domicileAddress',
            'emergencyPhone',
            'emergencyContactName',
            'emergencyContactRelationship',
        ] as $property) {
            $this->{$property} = trim($this->{$property});
        }
    }

    private function resetBiodataState(): void
    {
        $this->reset([
            'nationalIdNumber',
            'gender',
            'birthPlace',
            'birthDate',
            'employmentStatus',
            'educationLevel',
            'educationMajor',
            'maritalStatus',
            'spouseName',
            'childrenCount',
            'personalPhone',
            'personalEmail',
            'domicileAddress',
            'emergencyPhone',
            'emergencyContactName',
            'emergencyContactRelationship',
        ]);
    }

    private function hasSubmittedBiodata(): bool
    {
        foreach ([
            $this->nationalIdNumber,
            $this->gender,
            $this->birthPlace,
            $this->birthDate,
            $this->employmentStatus,
            $this->educationLevel,
            $this->educationMajor,
            $this->maritalStatus,
            $this->spouseName,
            $this->childrenCount,
            $this->personalPhone,
            $this->personalEmail,
            $this->domicileAddress,
            $this->emergencyPhone,
            $this->emergencyContactName,
            $this->emergencyContactRelationship,
        ] as $value) {
            if ($value !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasSubmittedPayroll(): bool
    {
        return $this->payrollInputs !== [];
    }

    private function hasSubmittedBank(): bool
    {
        return trim($this->bankName) !== ''
            || trim($this->bankAccountNumber) !== ''
            || trim($this->bankAccountHolderName) !== ''
            || ! $this->bankIsActive;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function changedEmployeeAttributes(Employee $employee, array $attributes): array
    {
        return collect($attributes)
            ->filter(function (mixed $value, string $attribute) use ($employee): bool {
                $currentValue = match ($attribute) {
                    'employment_type' => $employee->employment_type->value,
                    'joined_at' => $employee->joined_at->toDateString(),
                    'ended_at' => $employee->ended_at?->toDateString(),
                    'gender' => $employee->gender?->value,
                    'birth_date' => $employee->birth_date?->toDateString(),
                    'employment_status' => $employee->employment_status?->value,
                    'education_level' => $employee->education_level?->value,
                    'marital_status' => $employee->marital_status?->value,
                    default => $employee->getAttribute($attribute),
                };

                return $currentValue !== $value;
            })
            ->all();
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function isNationalIdUniqueViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            && (str_contains($message, 'employees_national_id_hash_unique')
                || str_contains($message, 'employees.national_id_hash'));
    }

    private function firstEmployeeErrorTab(ValidationException $exception): string
    {
        $errorFields = array_keys($exception->errors());
        $biodataFields = [
            'nationalIdNumber',
            'gender',
            'birthPlace',
            'birthDate',
            'employmentStatus',
            'educationLevel',
            'educationMajor',
            'maritalStatus',
            'spouseName',
            'childrenCount',
            'personalPhone',
            'personalEmail',
            'domicileAddress',
            'emergencyPhone',
            'emergencyContactName',
            'emergencyContactRelationship',
        ];
        $mainFields = [
            'employeeConflict',
            'employeeNumber',
            'name',
            'employmentType',
            'position',
            'joinedAt',
            'endedAt',
            'placementUnitIds',
            'placementPrimaryUnitId',
            'placementEffectiveFrom',
            'attendanceGroupId',
            'attendanceGroupEffectiveFrom',
        ];

        if (collect($errorFields)->contains(function (string $field) use ($mainFields): bool {
            return in_array($field, $mainFields, true)
                || str_starts_with($field, 'placementUnitIds.');
        })) {
            return 'main';
        }

        if (collect($errorFields)->contains(fn (string $field): bool => in_array($field, $biodataFields, true))) {
            return 'biodata';
        }

        if (collect($errorFields)->contains(fn (string $field): bool => $field === 'payroll' || str_starts_with($field, 'payrollInputs.'))) {
            return 'payroll';
        }

        if (collect($errorFields)->contains(fn (string $field): bool => $field === 'bank' || str_starts_with($field, 'bank'))) {
            return 'bank';
        }

        return 'main';
    }

    private function today(): string
    {
        return CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->toDateString();
    }
}
