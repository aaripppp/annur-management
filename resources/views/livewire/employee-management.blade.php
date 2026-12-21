<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Master Data Pegawai</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola identitas, status, dan riwayat penempatan pegawai.</p>
        </div>
        <div class="flex flex-col sm:flex-row gap-2">
            @can('export', \App\Models\Employee::class)
                <button type="button" wire:click="downloadEmployeeExport" wire:loading.attr="disabled" wire:target="downloadEmployeeExport" class="inline-flex items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:cursor-not-allowed disabled:opacity-60">
                    <span wire:loading.remove wire:target="downloadEmployeeExport" class="material-symbols-outlined text-[20px]">download</span>
                    <span wire:loading wire:target="downloadEmployeeExport" class="material-symbols-outlined animate-spin text-[20px]">progress_activity</span>
                    Export Excel
                </button>
            @endcan
            @can('import', \App\Models\Employee::class)
                <a href="{{ route('employees.import') }}" wire:navigate class="inline-flex items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed">
                    <span class="material-symbols-outlined text-[20px]">upload_file</span>
                    Import Pegawai
                </a>
            @endcan
            @can('bulkUpdate', \App\Models\Employee::class)
                <a href="{{ route('employees.bulk-update') }}" wire:navigate class="inline-flex items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed">
                    <span class="material-symbols-outlined text-[20px]">edit_document</span>
                    Bulk Update
                </a>
            @endcan
            <button type="button" wire:click="openCreate" class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90">
                <span class="material-symbols-outlined text-[20px]">person_add</span>
                Tambah Pegawai
            </button>
        </div>
    </div>

    <x-employee-statistics :statistics="$employeeStatistics" />

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
            <label class="block text-label-sm text-on-surface-variant">
                PENCARIAN
                <input type="search" wire:model.live.debounce.300ms="search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
            </label>
            <label class="block text-label-sm text-on-surface-variant">
                JENIS PEGAWAI
                <select wire:model.live="employmentTypeFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Jenis</option>
                    @foreach ($employmentTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <label class="block text-label-sm text-on-surface-variant">
                UNIT KERJA AKTIF
                <select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Unit</option>
                    @foreach ($schoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach
                </select>
            </label>
            <label class="block text-label-sm text-on-surface-variant">
                STATUS
                <select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
            </label>
        </div>
    </section>

    @error('status')
        <div class="rounded-xl border border-error bg-error-container px-4 py-3 text-on-error-container">{{ $message }}</div>
    @enderror
    @error('deletion')
        @if (! $isDeletionConfirmationOpen)
            <div class="rounded-xl border border-error bg-error-container px-4 py-3 text-on-error-container">{{ $message }}</div>
        @endif
    @enderror

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[1250px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-5 py-3">Pegawai</th>
                        <th class="px-5 py-3">Jenis / Jabatan</th>
                        <th class="px-5 py-3">Unit Utama</th>
                        <th class="px-5 py-3">Kelompok Absensi</th>
                        <th class="px-5 py-3 text-center">Unit Aktif</th>
                        <th class="px-5 py-3 text-center">Akun</th>
                        <th class="px-5 py-3 text-center">Status</th>
                        <th class="px-5 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($employees as $employee)
                        @php($primary = $employee->unitAssignments->firstWhere('is_primary', true))
                        <tr wire:key="employee-{{ $employee->id }}" class="hover:bg-surface-container-low/50">
                            <td data-testid="employee-row-number-{{ $employee->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $employees->firstItem() + $loop->index }}</td>
                            <td class="px-5 py-4">
                                <p class="font-label-lg text-on-surface">{{ $employee->name }}</p>
                                <p class="mt-0.5 text-body-sm text-on-surface-variant">{{ $employee->employee_number }}</p>
                            </td>
                            <td class="px-5 py-4">
                                <p class="text-body-md text-on-surface">{{ $employee->employment_type->label() }}</p>
                                <p class="mt-0.5 text-body-sm text-on-surface-variant">{{ $employee->position ?: '—' }}</p>
                            </td>
                            <td class="px-5 py-4 text-body-md text-on-surface">{{ $primary?->schoolUnit->name ?? '—' }}</td>
                            <td class="px-5 py-4">
                                @php($activeGroupAssignment = $employee->attendanceGroupAssignments->first())
                                @php($activeGroup = $activeGroupAssignment?->attendanceGroup)
                                <p class="whitespace-nowrap font-label-md text-on-surface">{{ $activeGroup?->name ?? 'Belum Diatur' }}</p>
                                @if ($activeGroup)
                                    <p class="mt-0.5 whitespace-nowrap text-body-sm text-on-surface-variant">{{ $activeGroup->is_attendance_required ? 'Wajib Absensi' : 'Tidak diwajibkan absen' }}</p>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-center text-body-md text-on-surface">{{ $employee->active_units_count }}</td>
                            <td class="px-5 py-4 text-center">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-label-sm {{ $employee->user_id ? 'bg-secondary-container text-on-secondary-container' : 'bg-surface-container-high text-on-surface-variant' }}">
                                    {{ $employee->user_id ? 'Terhubung' : 'Belum' }}
                                </span>
                            </td>
                            <td class="px-5 py-4 text-center">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-label-sm {{ $employee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">
                                    {{ $employee->is_active ? 'Aktif' : 'Nonaktif' }}
                                </span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex justify-end gap-1">
                                     <button type="button" wire:click="viewDetail({{ $employee->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Detail dan penempatan"><span class="material-symbols-outlined text-[20px]">visibility</span></button>
                                     <button type="button" wire:click="edit({{ $employee->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Edit pegawai"><span class="material-symbols-outlined text-[20px]">edit</span></button>
                                     <button type="button" wire:click="openStatusConfirmation({{ $employee->id }})" data-testid="employee-status-action-{{ $employee->id }}" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="{{ $employee->is_active ? 'Nonaktifkan' : 'Aktifkan' }}" aria-label="{{ $employee->is_active ? 'Nonaktifkan' : 'Aktifkan' }} {{ $employee->name }}"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $employee->is_active ? 'person_off' : 'person_check' }}</span></button>
                                     @can('forceDelete', $employee)
                                         <button type="button" wire:click="openDeletionConfirmation({{ $employee->id }})" data-testid="delete-employee-{{ $employee->id }}" class="rounded-lg p-2 text-error hover:bg-error-container" title="Hapus pegawai permanen"><span class="material-symbols-outlined text-[20px]">delete_forever</span></button>
                                     @endcan
                                 </div>
                             </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-5 py-12 text-center text-on-surface-variant">Tidak ada data pegawai ditemukan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $employees->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isStatusConfirmationOpen && $statusEmployee)
        @php($willActivateEmployee = ! $statusExpectedActive)
        <div
            class="fixed inset-0 z-[105] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="employee-status-title"
            aria-describedby="employee-status-description"
            data-testid="employee-status-modal"
            x-data
            x-init="$nextTick(() => $refs.cancelStatus.focus())"
            @keydown.escape.window="$wire.closeStatusConfirmation()"
        >
            <div class="my-auto w-full max-w-lg overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-5 py-5 sm:px-6">
                    <div>
                        <h2 id="employee-status-title" class="text-headline-sm font-headline-sm {{ $willActivateEmployee ? 'text-primary' : 'text-error' }}">{{ $willActivateEmployee ? 'Aktifkan Pegawai' : 'Nonaktifkan Pegawai' }}</h2>
                        <p id="employee-status-description" class="mt-1 text-body-sm text-on-surface-variant">
                            {{ $willActivateEmployee ? 'Pegawai akan diaktifkan kembali.' : 'Pegawai akan dinonaktifkan. Riwayat absensi dan akun tidak akan dihapus.' }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeStatusConfirmation" wire:loading.attr="disabled" wire:target="confirmStatusChange" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error disabled:opacity-60" aria-label="Tutup konfirmasi status"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <form wire:submit="confirmStatusChange" class="space-y-5 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-2"><dt class="text-label-sm text-on-surface-variant">Nama Pegawai</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $statusEmployee->name }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4"><dt class="text-label-sm text-on-surface-variant">Status Saat Ini</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $statusExpectedActive ? 'Aktif' : 'Nonaktif' }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-3"><dt class="text-label-sm text-on-surface-variant">NIP</dt><dd class="mt-1 font-numeric-data text-on-surface">{{ $statusEmployee->employee_number }}</dd></div>
                    </dl>

                    @error('status') <p class="rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p> @enderror

                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelStatus" type="button" wire:click="closeStatusConfirmation" wire:loading.attr="disabled" wire:target="confirmStatusChange" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="confirmStatusChange" data-testid="confirm-employee-status" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-5 py-2.5 font-label-lg disabled:cursor-not-allowed disabled:opacity-60 {{ $willActivateEmployee ? 'bg-primary text-on-primary' : 'bg-error text-on-error' }}">
                            <span wire:loading.remove wire:target="confirmStatusChange">{{ $willActivateEmployee ? 'Aktifkan Pegawai' : 'Nonaktifkan Pegawai' }}</span>
                            <span wire:loading wire:target="confirmStatusChange" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="confirmStatusChange">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isEmployeeFormOpen)
        @include('livewire.employees.partials.employee-form-modal')
    @endif

    @if ($isDetailOpen && $selectedEmployee)
        @include('livewire.employees.partials.employee-detail-modal')
    @endif

    @if ($isAssignmentFormOpen)
        <div class="fixed inset-0 z-[80] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-xl rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Tambah Penempatan Unit</h2>
                <form wire:submit="saveAssignment" class="mt-5 space-y-4">
                    <div><label class="mb-1 block text-label-md text-on-surface">Unit Sekolah</label><select wire:model="assignmentUnitId" class="w-full rounded-lg border-outline-variant"><option value="">Pilih unit aktif</option>@foreach($activeSchoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select>@error('assignmentUnitId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="mb-1 block text-label-md text-on-surface">Mulai</label><input type="date" wire:model="assignmentEffectiveFrom" class="w-full rounded-lg border-outline-variant">@error('assignmentEffectiveFrom')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div><div><label class="mb-1 block text-label-md text-on-surface">Selesai (opsional)</label><input type="date" wire:model="assignmentEffectiveUntil" class="w-full rounded-lg border-outline-variant">@error('assignmentEffectiveUntil')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div></div>
                    <label class="flex items-center gap-2 text-body-md text-on-surface"><input type="checkbox" wire:model="assignmentIsPrimary" class="rounded border-outline-variant text-primary focus:ring-primary">Jadikan unit utama</label>
                    @error('school_unit_id')<p class="text-body-sm text-error">{{ $message }}</p>@enderror @error('effective_until')<p class="text-body-sm text-error">{{ $message }}</p>@enderror @error('effective_from')<p class="text-body-sm text-error">{{ $message }}</p>@enderror @error('is_primary')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    <div class="flex justify-end gap-3 pt-3"><button type="button" wire:click="$set('isAssignmentFormOpen', false)" class="rounded-xl border border-outline-variant px-5 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary">Simpan</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($isEndAssignmentOpen)
        <div class="fixed inset-0 z-[85] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true"><div class="w-full max-w-md rounded-2xl bg-surface-container-lowest p-6 shadow-2xl"><h2 class="text-headline-sm font-headline-sm text-on-surface">Akhiri Penempatan</h2><p class="mt-2 text-body-sm text-on-surface-variant">Tanggal akhir tidak termasuk dalam periode aktif.</p><form wire:submit="endAssignment" class="mt-5 space-y-4"><div><label class="mb-1 block text-label-md">Tanggal Akhir</label><input type="date" wire:model="assignmentEndDate" class="w-full rounded-lg border-outline-variant">@error('assignmentEndDate')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('effective_until')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div><div class="flex justify-end gap-3"><button type="button" wire:click="$set('isEndAssignmentOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-error px-4 py-2.5 font-label-lg text-on-error">Akhiri</button></div></form></div></div>
    @endif

    @if ($isPrimaryFormOpen)
        <div class="fixed inset-0 z-[85] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true"><div class="w-full max-w-md rounded-2xl bg-surface-container-lowest p-6 shadow-2xl"><h2 class="text-headline-sm font-headline-sm text-on-surface">Ubah Unit Utama</h2><p class="mt-2 text-body-sm text-on-surface-variant">Perubahan akan membentuk segmen riwayat baru tanpa menimpa periode sebelumnya.</p><form wire:submit="changePrimary" class="mt-5 space-y-4"><div><label class="mb-1 block text-label-md">Berlaku Mulai</label><input type="date" wire:model="primaryEffectiveFrom" class="w-full rounded-lg border-outline-variant">@error('primaryEffectiveFrom')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('primary_effective_from')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div><div class="flex justify-end gap-3"><button type="button" wire:click="$set('isPrimaryFormOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-primary px-4 py-2.5 font-label-lg text-on-primary">Simpan</button></div></form></div></div>
    @endif

    @if ($selectedEmployee && auth()->user()->can('manageAccount', $selectedEmployee) && $isCreateAccountOpen)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Buat Akun Login Pegawai</h2>
                <p class="mt-1 text-body-sm text-on-surface-variant">Nama dan jabatan akun mengikuti Master Pegawai.</p>
                <form wire:submit="createAccount" class="mt-5 space-y-4">
                    <div><label class="mb-1 block text-label-md text-on-surface">Email</label><input type="email" wire:model="accountEmail" autocomplete="email" class="w-full rounded-lg border-outline-variant">@error('accountEmail')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('email')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div><label class="mb-1 block text-label-md text-on-surface">Password</label><input type="password" wire:model="accountPassword" autocomplete="new-password" class="w-full rounded-lg border-outline-variant">@error('accountPassword')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div><label class="mb-1 block text-label-md text-on-surface">Konfirmasi Password</label><input type="password" wire:model="accountPasswordConfirmation" autocomplete="new-password" class="w-full rounded-lg border-outline-variant">@error('accountPasswordConfirmation')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div class="flex justify-end gap-3 pt-2"><button type="button" wire:click="$set('isCreateAccountOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" wire:loading.attr="disabled" wire:target="createAccount" class="rounded-xl bg-primary px-4 py-2.5 font-label-lg text-on-primary disabled:opacity-60">Buat Akun</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($selectedEmployee && auth()->user()->can('manageAccount', $selectedEmployee) && $isLinkAccountOpen)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Hubungkan Akun Employee Existing</h2>
                <p class="mt-1 text-body-sm text-on-surface-variant">Hanya akun role Pegawai yang belum terhubung yang tersedia.</p>
                <form wire:submit="linkAccount" class="mt-5 space-y-4">
                    <div><label class="mb-1 block text-label-md text-on-surface">Akun Employee</label><select wire:model="existingAccountId" class="w-full rounded-lg border-outline-variant"><option value="">Pilih akun</option>@foreach($availableEmployeeAccounts as $availableAccount)<option value="{{ $availableAccount->id }}">{{ $availableAccount->name }} — {{ $availableAccount->email }}{{ $availableAccount->is_active ? '' : ' (nonaktif)' }}</option>@endforeach</select>@error('existingAccountId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    @if ($availableEmployeeAccounts->isEmpty())<p class="rounded-lg bg-surface-container-low p-3 text-body-sm text-on-surface-variant">Tidak ada akun employee yang dapat dihubungkan.</p>@endif
                    <div class="flex justify-end gap-3 pt-2"><button type="button" wire:click="$set('isLinkAccountOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-primary px-4 py-2.5 font-label-lg text-on-primary">Hubungkan</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($selectedEmployee && auth()->user()->can('manageAccount', $selectedEmployee) && $isManageAccountOpen)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Ubah Email Akun Pegawai</h2>
                <form wire:submit="updateAccountEmail" class="mt-5 space-y-4">
                    <div><label class="mb-1 block text-label-md text-on-surface">Email</label><input type="email" wire:model="accountEmail" autocomplete="email" class="w-full rounded-lg border-outline-variant">@error('accountEmail')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('email')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div class="flex justify-end gap-3 pt-2"><button type="button" wire:click="$set('isManageAccountOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-primary px-4 py-2.5 font-label-lg text-on-primary">Simpan Email</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($selectedEmployee && auth()->user()->can('manageAccount', $selectedEmployee) && $isResetPasswordOpen)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-on-surface/50 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Reset Password Pegawai</h2>
                <form wire:submit="resetAccountPassword" class="mt-5 space-y-4">
                    <p class="text-body-md text-on-surface-variant">Reset password pegawai ini? Pegawai akan diminta login ulang di seluruh perangkat.</p>
                    <div class="flex justify-end gap-3 pt-2"><button type="button" wire:click="$set('isResetPasswordOpen', false)" class="rounded-xl border border-outline-variant px-4 py-2.5">Batal</button><button type="submit" class="rounded-xl bg-primary px-4 py-2.5 font-label-lg text-on-primary">Ya, Reset Password</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($isAttendanceGroupFormOpen && $selectedEmployee)
        @php($selectedAttendanceGroup = $attendanceGroups->firstWhere('id', (int) $attendanceGroupId))
        <div class="fixed inset-0 z-[95] flex items-center justify-center bg-on-surface/50 p-4 backdrop-blur-sm" role="dialog" aria-modal="true">
            <div class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-headline-sm font-headline-sm text-on-surface">Kelompok Absensi</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">{{ $selectedEmployee->name }} · Saat ini: {{ $currentAttendanceGroupLabel }}</p>
                    </div>
                    <button type="button" wire:click="closeAttendanceGroupForms" class="p-1 text-on-surface-variant hover:text-error"><span class="material-symbols-outlined">close</span></button>
                </div>
                <form wire:submit="previewAttendanceGroupChange" class="mt-5 space-y-4">
                    <div>
                        <label class="mb-1 block text-label-md text-on-surface">Kelompok Absensi <span class="text-error">*</span></label>
                        <select wire:model="attendanceGroupId" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                            <option value="">Pilih kelompok</option>
                            @foreach ($attendanceGroups as $attendanceGroup)
                                <option value="{{ $attendanceGroup->id }}">{{ $attendanceGroup->name }}</option>
                            @endforeach
                        </select>
                        @error('attendanceGroupId') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('attendance_group_id') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    @if ($selectedAttendanceGroup)
                        <p class="rounded-lg bg-secondary-container px-3 py-2 text-body-sm text-on-secondary-container">{{ ! $selectedAttendanceGroup->is_attendance_required ? 'Tidak diwajibkan melakukan absensi' : 'Wajib absensi · '.($selectedAttendanceGroup->schedule_mode->value === 'shift' ? 'Mengikuti shift' : 'Jam reguler') }}</p>
                    @endif
                    <div>
                        <label class="mb-1 block text-label-md text-on-surface">Mulai Berlaku <span class="text-error">*</span></label>
                        <input type="date" wire:model="attendanceGroupEffectiveFrom" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                        @error('attendanceGroupEffectiveFrom') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('attendance_group_effective_from') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-label-md text-on-surface">Alasan <span class="text-error">*</span></label>
                        <textarea wire:model="attendanceGroupReason" rows="3" maxlength="1000" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Contoh: Mutasi tugas mulai bulan ini"></textarea>
                        @error('attendanceGroupReason') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('attendance_group_reason') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    @error('actor') <p class="text-body-sm text-error">{{ $message }}</p> @enderror
                    <p class="rounded-lg bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">Perubahan dibuat sebagai periode baru. Jadwal individual existing tidak diubah otomatis.</p>
                    <div class="flex justify-end gap-3 border-t border-outline-variant pt-4">
                        <button type="button" wire:click="closeAttendanceGroupForms" class="rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="previewAttendanceGroupChange" class="rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:opacity-60">Preview Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isAttendanceGroupConfirmOpen && $selectedEmployee && $attendanceGroupPreview !== [])
        <div class="fixed inset-0 z-[100] flex items-center justify-center bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg rounded-2xl bg-surface-container-lowest p-6 shadow-2xl">
                <h2 class="text-headline-sm font-headline-sm text-on-surface">Konfirmasi Kelompok Absensi</h2>
                <p class="mt-1 text-body-sm text-on-surface-variant">Periksa dampak berikut sebelum menyimpan.</p>
                <dl class="mt-5 divide-y divide-outline-variant rounded-xl border border-outline-variant">
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Pegawai</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['employee_name'] }}</dd></div>
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Kelompok saat ini</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['current_group_name'] ?? 'Belum Diatur' }}</dd></div>
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Kelompok baru</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['new_group_name'] }}</dd></div>
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Mulai berlaku</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['effective_from'] }}</dd></div>
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Sampai (eksklusif)</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['effective_until'] ?? 'Terbuka' }}</dd></div>
                    <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-body-sm text-on-surface-variant">Jumlah riwayat setelah simpan</dt><dd class="text-right font-label-md text-on-surface">{{ $attendanceGroupPreview['history_rows_after'] }}</dd></div>
                </dl>
                @if ($attendanceGroupPreview['warning'] ?? null)
                    <p class="mt-4 rounded-lg border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $attendanceGroupPreview['warning'] }}</p>
                @endif
                <form wire:submit="confirmAttendanceGroupChange" class="mt-5 flex justify-end gap-3">
                    <button type="button" wire:click="closeAttendanceGroupForms" class="rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant">Batal</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="confirmAttendanceGroupChange" class="rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:opacity-60">Konfirmasi</button>
                </form>
            </div>
        </div>
    @endif

    @if ($isDeletionConfirmationOpen && $deletionImpact !== [])
        @php($deletionEmployee = $deletionImpact['employee'])
        @php($deletionOwnedData = $deletionImpact['owned_data'])
        @php($deletionAccount = $deletionImpact['account_data'])
        @php($deletionAttendanceHistory = $deletionImpact['attendance_history'])
        <div class="fixed inset-0 z-[110] flex items-center justify-center bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="employee-deletion-title">
            <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-6 py-5">
                    <div>
                        <h2 id="employee-deletion-title" class="text-headline-sm font-headline-sm text-error">Hapus Pegawai Permanen</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Periksa identitas dan seluruh dampak sebelum melanjutkan.</p>
                    </div>
                    <button type="button" wire:click="closeDeletionConfirmation" class="rounded-lg p-1 text-on-surface-variant hover:bg-error-container hover:text-error" aria-label="Tutup konfirmasi hapus"><span class="material-symbols-outlined">close</span></button>
                </div>

                <form wire:submit="confirmDeletion" class="space-y-5 p-6">
                    @if ($deletionAttendanceHistory['blocks_deletion'])
                        <p class="rounded-xl border border-error bg-error-container px-4 py-3 font-label-md text-on-error-container">{{ $deletionAttendanceHistory['message'] }}</p>
                    @else
                        <p class="rounded-xl border border-error bg-error-container px-4 py-3 font-label-md text-on-error-container">Pegawai dan seluruh riwayat miliknya akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.</p>
                    @endif

                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-2"><dt class="text-label-sm text-on-surface-variant">Nama Pegawai</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $deletionEmployee['name'] }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4"><dt class="text-label-sm text-on-surface-variant">Status</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $deletionEmployee['is_active'] ? 'Aktif' : 'Nonaktif' }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-3"><dt class="text-label-sm text-on-surface-variant">NIP</dt><dd class="mt-1 font-numeric-data text-on-surface">{{ $deletionEmployee['employee_number'] }}</dd></div>
                    </dl>

                    <div>
                        <h3 class="text-title-md font-title-md text-on-surface">Riwayat Milik Pegawai</h3>
                        <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Unit</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $deletionOwnedData['unit_assignments']['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Kelompok</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $deletionOwnedData['attendance_group_assignments']['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Jadwal Kerja</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $deletionOwnedData['work_schedules']['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Schedule Exceptions</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $deletionOwnedData['schedule_exceptions']['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Absensi</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface">{{ $deletionAttendanceHistory['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Konfigurasi Payroll</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface" data-testid="deletion-payroll-count">{{ $deletionOwnedData['payroll_components']['count'] }}</dd></div>
                            <div class="rounded-xl border border-outline-variant p-3 text-center"><dt class="text-body-sm text-on-surface-variant">Rekening Bank</dt><dd class="mt-1 font-numeric-data text-title-lg text-on-surface" data-testid="deletion-bank-count">{{ $deletionOwnedData['bank_accounts']['count'] }}</dd></div>
                        </dl>
                    </div>

                    <div class="space-y-2 rounded-xl border border-outline-variant bg-surface-container-low p-4 text-body-sm text-on-surface-variant">
                        <p><span class="font-label-md text-on-surface">Status akun:</span> {{ $deletionAccount['linked'] ? 'Akun login terhubung (ownership UNKNOWN).' : 'Tidak ada akun login terhubung.' }}</p>
                        @if ($deletionAccount['linked'])
                            <p>Akun employee dipertahankan, lalu login dinonaktifkan, session dicabut, dan hubungan akun dilepas jika service membuktikannya aman. Akun tidak dihapus otomatis.</p>
                        @endif
                        <p>Master unit, shift, dan kelompok absensi tidak ikut terhapus.</p>
                    </div>

                    @unless ($deletionAttendanceHistory['blocks_deletion'])
                        <div>
                            <label class="mb-1 block text-label-md text-on-surface" for="deletion-confirmation">Ketik NIP <span class="font-numeric-data font-bold">{{ $deletionEmployee['employee_number'] }}</span> untuk konfirmasi</label>
                            <input id="deletion-confirmation" type="text" wire:model.live="deletionConfirmation" autocomplete="off" spellcheck="false" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-error focus:ring-error">
                            @error('deletionConfirmation') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        </div>
                    @endunless

                    @error('deletion') <p class="rounded-lg border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p> @enderror

                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button type="button" wire:click="closeDeletionConfirmation" wire:loading.attr="disabled" wire:target="confirmDeletion" class="rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        @unless ($deletionAttendanceHistory['blocks_deletion'])
                            <button type="submit" wire:loading.attr="disabled" wire:target="confirmDeletion" @disabled($deletionConfirmation !== $deletionEmployee['employee_number']) data-testid="confirm-delete-employee" class="inline-flex items-center justify-center gap-2 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error disabled:cursor-not-allowed disabled:opacity-50">
                                <span wire:loading.remove wire:target="confirmDeletion">Hapus Permanen</span>
                                <span wire:loading wire:target="confirmDeletion" class="material-symbols-outlined animate-spin text-[20px]">progress_activity</span>
                                <span wire:loading wire:target="confirmDeletion">Menghapus...</span>
                            </button>
                        @endunless
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
