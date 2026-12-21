@php
    $errorKeys = collect($errors->getBag('default')->keys());
    $mainErrorFields = [
        'employeeConflict', 'employeeNumber', 'name', 'employmentType', 'position', 'joinedAt', 'endedAt',
        'attendanceGroupId', 'attendanceGroupEffectiveFrom', 'placementUnitIds', 'placementPrimaryUnitId',
        'placementEffectiveFrom', 'effective_from', 'effective_until', 'school_unit_id', 'is_primary',
        'primary_effective_from', 'assignment_id',
    ];
    $biodataErrorFields = [
        'nationalIdNumber', 'gender', 'birthPlace', 'birthDate', 'employmentStatus', 'educationLevel',
        'educationMajor', 'maritalStatus', 'spouseName', 'childrenCount', 'personalPhone', 'personalEmail',
        'domicileAddress', 'emergencyPhone', 'emergencyContactName', 'emergencyContactRelationship',
    ];
    $hasMainErrors = $errorKeys->contains(fn (string $key) => in_array($key, $mainErrorFields, true) || str_starts_with($key, 'placementUnitIds.'));
    $hasBiodataErrors = $errorKeys->contains(fn (string $key) => in_array($key, $biodataErrorFields, true));
    $hasPayrollErrors = $errorKeys->contains(fn (string $key) => $key === 'payroll' || str_starts_with($key, 'payrollInputs.'));
    $hasBankErrors = $errorKeys->contains(fn (string $key) => $key === 'bank' || str_starts_with($key, 'bank'));
    $initialTab = $hasMainErrors ? 'main' : ($hasBiodataErrors ? 'biodata' : ($hasPayrollErrors ? 'payroll' : ($hasBankErrors ? 'bank' : 'main')));
    $canManagePayroll = auth()->user()->can('manage-payroll') && $isPayrollPanelOpen;
    $canManageBankAccount = auth()->user()->can('manage-employee-bank-account') && $isPayrollPanelOpen;
@endphp

<div
    class="fixed inset-0 z-[70] flex items-center justify-center overflow-hidden bg-on-surface/50 p-2 backdrop-blur-sm sm:p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="employee-form-title"
    x-data="{
        activeTab: @js($initialTab),
        joinedAt: @js($joinedAt),
        endedAt: @js($endedAt),
        today: @js($today),
        tenureLabel() {
            if (!this.joinedAt) return '—';
            const parseDate = (value) => {
                const parts = value.split('-').map(Number);
                return parts.length === 3 && parts.every(Number.isFinite)
                    ? new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]))
                    : null;
            };
            const joined = parseDate(this.joinedAt);
            const today = parseDate(this.today);
            const ended = this.endedAt ? parseDate(this.endedAt) : null;
            if (!joined || !today) return '—';
            const until = ended && ended < today ? ended : today;
            if (joined > until) return '0 bulan';
            let completeMonths = ((until.getUTCFullYear() - joined.getUTCFullYear()) * 12)
                + (until.getUTCMonth() - joined.getUTCMonth());
            if (until.getUTCDate() < joined.getUTCDate()) completeMonths--;
            completeMonths = Math.max(0, completeMonths);
            const years = Math.floor(completeMonths / 12);
            const months = completeMonths % 12;
            return years === 0 ? `${months} bulan` : `${years} tahun ${months} bulan`;
        },
    }"
    @employee-form-errors.window="activeTab = $event.detail.tab"
    @keydown.escape.window="$wire.closeEmployeeForm()"
>
    <div class="flex max-h-[94vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
        <header class="shrink-0 border-b border-outline-variant bg-surface-container-lowest px-4 py-4 sm:px-6">
            <div class="flex items-start justify-between gap-4">
                <div class="flex min-w-0 items-start gap-3">
                    <span class="material-symbols-outlined mt-0.5 rounded-xl bg-primary-fixed p-2 text-primary" aria-hidden="true">{{ $employeeId === null ? 'person_add' : 'manage_accounts' }}</span>
                    <div class="min-w-0">
                        <h2 id="employee-form-title" class="text-headline-sm font-headline-sm text-on-surface">{{ $employeeId === null ? 'Tambah Pegawai' : 'Edit Pegawai' }}</h2>
                        <p class="mt-0.5 text-body-sm text-on-surface-variant">Lengkapi informasi utama dan data pendukung pegawai sesuai kewenangan Anda.</p>
                    </div>
                </div>
                <button type="button" wire:click="closeEmployeeForm" wire:loading.attr="disabled" wire:target="saveEmployee" class="shrink-0 rounded-lg p-2 text-on-surface-variant hover:bg-surface-container-high hover:text-error disabled:opacity-60" aria-label="Tutup form pegawai">
                    <span class="material-symbols-outlined" aria-hidden="true">close</span>
                </button>
            </div>
        </header>

        <nav class="shrink-0 overflow-x-auto border-b border-outline-variant bg-surface-container-lowest px-3 sm:px-6" aria-label="Bagian form pegawai">
            <div class="flex min-w-max gap-1" role="tablist">
                <button type="button" @click="activeTab = 'main'" :aria-selected="activeTab === 'main'" class="relative inline-flex min-h-12 items-center gap-2 whitespace-nowrap px-3 py-3 font-label-md transition-colors" :class="activeTab === 'main' ? 'text-primary' : 'text-on-surface-variant hover:text-on-surface'" role="tab">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">person</span>
                    Data Utama
                    @if ($hasMainErrors)<span class="h-2 w-2 rounded-full bg-error" aria-label="Terdapat kesalahan"></span>@endif
                    <span class="absolute inset-x-2 bottom-0 h-0.5 rounded-full bg-primary" x-show="activeTab === 'main'"></span>
                </button>
                @if ($canManageBiodata)
                    <button type="button" @click="activeTab = 'biodata'" :aria-selected="activeTab === 'biodata'" class="relative inline-flex min-h-12 items-center gap-2 whitespace-nowrap px-3 py-3 font-label-md transition-colors" :class="activeTab === 'biodata' ? 'text-primary' : 'text-on-surface-variant hover:text-on-surface'" role="tab">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">badge</span>
                        Biodata
                        @if ($hasBiodataErrors)<span class="h-2 w-2 rounded-full bg-error" aria-label="Terdapat kesalahan"></span>@endif
                        <span class="absolute inset-x-2 bottom-0 h-0.5 rounded-full bg-primary" x-show="activeTab === 'biodata'"></span>
                    </button>
                @endif
                @if ($canManagePayroll)
                    <button type="button" @click="activeTab = 'payroll'" :aria-selected="activeTab === 'payroll'" class="relative inline-flex min-h-12 items-center gap-2 whitespace-nowrap px-3 py-3 font-label-md transition-colors" :class="activeTab === 'payroll' ? 'text-primary' : 'text-on-surface-variant hover:text-on-surface'" role="tab">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">account_balance_wallet</span>
                        Payroll
                        @if ($hasPayrollErrors)<span class="h-2 w-2 rounded-full bg-error" aria-label="Terdapat kesalahan"></span>@endif
                        <span class="absolute inset-x-2 bottom-0 h-0.5 rounded-full bg-primary" x-show="activeTab === 'payroll'"></span>
                    </button>
                @endif
                @if ($canManageBankAccount)
                    <button type="button" @click="activeTab = 'bank'" :aria-selected="activeTab === 'bank'" class="relative inline-flex min-h-12 items-center gap-2 whitespace-nowrap px-3 py-3 font-label-md transition-colors" :class="activeTab === 'bank' ? 'text-primary' : 'text-on-surface-variant hover:text-on-surface'" role="tab">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">account_balance</span>
                        Rekening Bank
                        @if ($hasBankErrors)<span class="h-2 w-2 rounded-full bg-error" aria-label="Terdapat kesalahan"></span>@endif
                        <span class="absolute inset-x-2 bottom-0 h-0.5 rounded-full bg-primary" x-show="activeTab === 'bank'"></span>
                    </button>
                @endif
            </div>
        </nav>

        <div class="min-h-0 flex-1 overflow-y-auto bg-surface-container-low/40 p-4 sm:p-6">
            <div x-show="activeTab === 'main'" role="tabpanel" class="space-y-5">
                @error('employeeConflict')
                    <div class="flex flex-col gap-3 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-on-error-container sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-body-sm">{{ $message }}</p>
                        <button type="button" wire:click="edit({{ $employeeId }})" class="shrink-0 whitespace-nowrap rounded-lg border border-error/40 px-3 py-2 text-label-md">Muat ulang data terbaru</button>
                    </div>
                @enderror

                <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                    <div class="mb-5 flex items-start gap-3 border-b border-outline-variant pb-4">
                        <span class="material-symbols-outlined text-primary" aria-hidden="true">work</span>
                        <div><h3 class="text-title-md font-title-md text-on-surface">Informasi Kepegawaian</h3><p class="mt-0.5 text-body-sm text-on-surface-variant">Identitas kerja, periode kerja, dan status kepegawaian.</p></div>
                    </div>
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div>
                            <label for="employee-number" class="mb-1 block text-label-md text-on-surface">NIP <span class="text-error">*</span></label>
                            <input id="employee-number" type="text" wire:model="employeeNumber" maxlength="50" autocomplete="off" class="w-full rounded-lg border-outline-variant uppercase focus:border-primary focus:ring-primary">
                            @error('employeeNumber')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="employee-name" class="mb-1 block text-label-md text-on-surface">Nama Lengkap <span class="text-error">*</span></label>
                            <input id="employee-name" type="text" wire:model="name" maxlength="255" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                            @error('name')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="employee-type" class="mb-1 block text-label-md text-on-surface">Jenis Pegawai <span class="text-error">*</span></label>
                            <select id="employee-type" wire:model="employmentType" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                @foreach ($employmentTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                            </select>
                            <p class="mt-1 text-body-sm text-on-surface-variant">Kategori operasional Guru atau Karyawan.</p>
                            @error('employmentType')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="employee-position" class="mb-1 block text-label-md text-on-surface">Jabatan <span class="font-normal text-on-surface-variant">(opsional)</span></label>
                            <input id="employee-position" type="text" wire:model="position" maxlength="255" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                            @error('position')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        @if ($canManageBiodata)
                            <div>
                                <label for="employee-employment-status" class="mb-1 block text-label-md text-on-surface">Status Kepegawaian <span class="font-normal text-on-surface-variant">(opsional)</span></label>
                                <select id="employee-employment-status" wire:model="employmentStatus" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                    <option value="">Belum diisi</option>
                                    @foreach ($employmentStatuses as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                </select>
                                @error('employmentStatus')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        <div>
                            <label class="mb-1 block text-label-md text-on-surface">Masa Kerja</label>
                            <div class="flex min-h-11 items-center rounded-lg border border-outline-variant bg-surface-container-low px-3 text-body-md text-on-surface" x-text="tenureLabel()"></div>
                            <p class="mt-1 text-body-sm text-on-surface-variant">Dihitung otomatis dari TMT dan tanggal berhenti.</p>
                        </div>
                        <div>
                            <label for="employee-joined-at" class="mb-1 block text-label-md text-on-surface">TMT (Terhitung Mulai Tanggal) <span class="text-error">*</span></label>
                            <input id="employee-joined-at" type="date" wire:model="joinedAt" @input="joinedAt = $event.target.value" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                            @error('joinedAt')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="employee-ended-at" class="mb-1 block text-label-md text-on-surface">Tanggal Berhenti <span class="font-normal text-on-surface-variant">(opsional)</span></label>
                            <input id="employee-ended-at" type="date" wire:model="endedAt" @input="endedAt = $event.target.value" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                            @error('endedAt')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                    <div class="mb-5 flex items-start gap-3 border-b border-outline-variant pb-4">
                        <span class="material-symbols-outlined text-primary" aria-hidden="true">corporate_fare</span>
                        <div><h3 class="text-title-md font-title-md text-on-surface">Penempatan Unit & Absensi</h3><p class="mt-0.5 text-body-sm text-on-surface-variant">Kelola unit aktif, unit utama, dan kelompok absensi tanpa menghapus riwayat.</p></div>
                    </div>

                    <div class="space-y-5">
                        <div class="rounded-xl border border-outline-variant bg-surface-container-low p-4">
                            @php($selectedAttendanceGroup = $attendanceGroups->firstWhere('id', (int) $attendanceGroupId))
                            <label class="mb-1 block text-label-md text-on-surface">Kelompok Absensi</label>
                            <p class="mb-3 text-body-sm text-on-surface-variant">Menentukan kewajiban absensi dan sumber jadwal kerja; terpisah dari Jenis Pegawai.</p>
                            @if ($employeeId === null)
                                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                    <select wire:model="attendanceGroupId" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                        <option value="">Belum Diatur</option>
                                        @foreach ($attendanceGroups as $attendanceGroup)<option value="{{ $attendanceGroup->id }}">{{ $attendanceGroup->name }}</option>@endforeach
                                    </select>
                                    <input type="date" wire:model="attendanceGroupEffectiveFrom" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" aria-label="Tanggal mulai berlaku kelompok absensi">
                                </div>
                                <p class="mt-1 text-body-sm text-on-surface-variant">Tanggal mulai berlaku default hari ini.</p>
                                @error('attendanceGroupEffectiveFrom')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            @else
                                <div class="flex flex-col gap-3 rounded-lg bg-surface-container-lowest px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div><p class="font-label-md text-on-surface">{{ $currentAttendanceGroupLabel }}</p><p class="mt-0.5 text-body-sm text-on-surface-variant">Perubahan dibuat melalui modal khusus agar riwayat tetap terjaga.</p></div>
                                    <button type="button" wire:click="openAttendanceGroupForm({{ $employeeId }})" class="shrink-0 whitespace-nowrap rounded-xl border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-high">Ubah Kelompok</button>
                                </div>
                            @endif
                            @if ($selectedAttendanceGroup)
                                <p class="mt-2 rounded-lg bg-secondary-container px-3 py-2 text-body-sm text-on-secondary-container">{{ ! $selectedAttendanceGroup->is_attendance_required ? 'Tidak diwajibkan melakukan absensi' : 'Wajib absensi · '.($selectedAttendanceGroup->schedule_mode->value === 'shift' ? 'Mengikuti shift' : 'Jam reguler') }}</p>
                            @endif
                            @error('attendanceGroupId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="rounded-xl border border-outline-variant bg-surface-container-low p-4">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div><h4 class="font-label-lg text-on-surface">Penempatan Multi-unit <span class="font-normal text-on-surface-variant">(opsional)</span></h4><p class="mt-0.5 text-body-sm text-on-surface-variant">Unit aktif pada tanggal efektif akan tercentang saat mengedit.</p></div>
                                <label class="shrink-0 text-label-sm text-on-surface-variant">TANGGAL EFEKTIF<input type="date" wire:model.live="placementEffectiveFrom" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary sm:w-44"></label>
                            </div>
                            <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                @forelse ($activeSchoolUnits as $unit)
                                    <label class="flex items-center gap-2 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface">
                                        <input type="checkbox" value="{{ $unit->id }}" wire:model.live="placementUnitIds" class="rounded border-outline-variant text-primary focus:ring-primary">
                                        <span>{{ $unit->displayLabel() }}</span>
                                    </label>
                                @empty
                                    <p class="col-span-full text-body-sm text-on-surface-variant">Belum ada unit aktif yang dapat dipilih.</p>
                                @endforelse
                            </div>
                            @if (count($placementUnitIds) > 1)
                                <label class="mt-3 block text-label-sm text-on-surface-variant">UNIT UTAMA
                                    <select wire:model.live="placementPrimaryUnitId" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary sm:w-72">
                                        <option value="">Pilih unit utama</option>
                                        @foreach ($activeSchoolUnits->whereIn('id', $placementUnitIds) as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach
                                    </select>
                                </label>
                            @elseif (count($placementUnitIds) === 1)
                                <p class="mt-3 rounded-lg bg-primary-fixed px-3 py-2 text-body-sm text-on-primary-fixed">Unit utama ditetapkan otomatis: {{ $activeSchoolUnits->firstWhere('id', $placementUnitIds[0])?->displayLabel() ?? '—' }}</p>
                            @endif
                            @foreach (['placementUnitIds', 'placementUnitIds.*', 'placementPrimaryUnitId', 'placementEffectiveFrom', 'effective_from', 'effective_until', 'school_unit_id', 'is_primary', 'primary_effective_from', 'assignment_id'] as $placementError)
                                @error($placementError)<p class="mt-2 text-body-sm text-error">{{ $message }}</p>@enderror
                            @endforeach
                        </div>
                    </div>
                </section>

                <p class="rounded-xl bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">
                    @if (auth()->user()->isSuperAdmin() || auth()->user()->isAdminKepegawaian())
                        Akun login dan password sementara akan dibuat otomatis saat pegawai baru disimpan.
                    @else
                        Data pegawai akan disimpan tanpa akun login karena Anda tidak memiliki izin mengelola kredensial.
                    @endif
                </p>
            </div>

            @if ($canManageBiodata)
                <div x-cloak x-show="activeTab === 'biodata'" role="tabpanel" class="space-y-5">
                    <p class="rounded-xl border border-outline-variant bg-surface-container-lowest px-4 py-3 text-body-sm text-on-surface-variant">Informasi biodata bersifat opsional dan dapat dilengkapi kapan saja.</p>

                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="mb-5 flex items-center gap-3 border-b border-outline-variant pb-4"><span class="material-symbols-outlined text-primary" aria-hidden="true">id_card</span><h3 class="text-title-md font-title-md text-on-surface">Identitas Pribadi</h3></div>
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div>
                                <label for="employee-national-id" class="mb-1 block text-label-md text-on-surface">NIK <span class="font-normal text-on-surface-variant">(opsional)</span></label>
                                <input id="employee-national-id" type="text" wire:model="nationalIdNumber" maxlength="16" inputmode="numeric" pattern="[0-9]*" autocomplete="off" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-primary focus:ring-primary" placeholder="16 digit">
                                @error('nationalIdNumber')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </div>
                            <fieldset>
                                <legend class="mb-1 text-label-md text-on-surface">Jenis Kelamin <span class="font-normal text-on-surface-variant">(opsional)</span></legend>
                                <div class="flex flex-col gap-2 sm:flex-row">
                                    @foreach ($employeeGenders as $value => $label)
                                        <label class="flex min-h-11 flex-1 cursor-pointer items-center gap-2 rounded-lg border border-outline-variant px-3 py-2 hover:bg-surface-container-low">
                                            <input type="radio" wire:model="gender" value="{{ $value }}" class="border-outline-variant text-primary focus:ring-primary">
                                            <span class="text-body-md text-on-surface">{{ $label }}</span>
                                        </label>
                                    @endforeach
                                    <button type="button" wire:click="$set('gender', '')" class="whitespace-nowrap rounded-lg px-3 py-2 text-label-md text-on-surface-variant hover:bg-surface-container-high" aria-label="Kosongkan jenis kelamin">Kosongkan</button>
                                </div>
                                @error('gender')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </fieldset>
                            <div><label for="employee-birth-place" class="mb-1 block text-label-md text-on-surface">Tempat Lahir</label><input id="employee-birth-place" type="text" wire:model="birthPlace" maxlength="100" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('birthPlace')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-birth-date" class="mb-1 block text-label-md text-on-surface">Tanggal Lahir</label><input id="employee-birth-date" type="date" wire:model="birthDate" max="{{ $today }}" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('birthDate')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                        </div>
                    </section>

                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="mb-5 flex items-center gap-3 border-b border-outline-variant pb-4"><span class="material-symbols-outlined text-primary" aria-hidden="true">school</span><h3 class="text-title-md font-title-md text-on-surface">Pendidikan</h3></div>
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div><label for="employee-education-level" class="mb-1 block text-label-md text-on-surface">Pendidikan Terakhir</label><select id="employee-education-level" wire:model="educationLevel" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Belum diisi</option>@foreach ($educationLevels as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>@error('educationLevel')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-education-major" class="mb-1 block text-label-md text-on-surface">Jurusan</label><input id="employee-education-major" type="text" wire:model="educationMajor" maxlength="150" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('educationMajor')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                        </div>
                    </section>

                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="mb-5 flex items-center gap-3 border-b border-outline-variant pb-4"><span class="material-symbols-outlined text-primary" aria-hidden="true">family_restroom</span><h3 class="text-title-md font-title-md text-on-surface">Informasi Keluarga</h3></div>
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div><label for="employee-marital-status" class="mb-1 block text-label-md text-on-surface">Status Pernikahan</label><select id="employee-marital-status" wire:model="maritalStatus" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Belum diisi</option>@foreach ($maritalStatuses as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>@error('maritalStatus')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-spouse-name" class="mb-1 block text-label-md text-on-surface">Nama Suami/Istri</label><input id="employee-spouse-name" type="text" wire:model="spouseName" maxlength="255" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('spouseName')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-children-count" class="mb-1 block text-label-md text-on-surface">Jumlah Anak</label><input id="employee-children-count" type="number" wire:model="childrenCount" min="0" max="65535" step="1" inputmode="numeric" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><p class="mt-1 text-body-sm text-on-surface-variant">Kosong berarti belum diisi; 0 berarti tidak memiliki anak.</p>@error('childrenCount')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                        </div>
                    </section>

                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="mb-5 flex items-center gap-3 border-b border-outline-variant pb-4"><span class="material-symbols-outlined text-primary" aria-hidden="true">contact_phone</span><h3 class="text-title-md font-title-md text-on-surface">Kontak & Alamat</h3></div>
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div><label for="employee-personal-phone" class="mb-1 block text-label-md text-on-surface">No. HP Pribadi</label><input id="employee-personal-phone" type="text" wire:model="personalPhone" maxlength="25" inputmode="tel" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('personalPhone')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-personal-email" class="mb-1 block text-label-md text-on-surface">Email Pribadi</label><input id="employee-personal-email" type="email" wire:model="personalEmail" maxlength="254" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('personalEmail')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div class="md:col-span-2"><label for="employee-domicile-address" class="mb-1 block text-label-md text-on-surface">Alamat Domisili</label><textarea id="employee-domicile-address" wire:model="domicileAddress" maxlength="2000" rows="3" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"></textarea>@error('domicileAddress')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                        </div>
                    </section>

                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="mb-5 flex items-center gap-3 border-b border-outline-variant pb-4"><span class="material-symbols-outlined text-primary" aria-hidden="true">emergency</span><h3 class="text-title-md font-title-md text-on-surface">Kontak Darurat</h3></div>
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div><label for="employee-emergency-name" class="mb-1 block text-label-md text-on-surface">Nama Kontak Darurat</label><input id="employee-emergency-name" type="text" wire:model="emergencyContactName" maxlength="255" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('emergencyContactName')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-emergency-relationship" class="mb-1 block text-label-md text-on-surface">Hubungan</label><input id="employee-emergency-relationship" type="text" wire:model="emergencyContactRelationship" maxlength="50" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('emergencyContactRelationship')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                            <div><label for="employee-emergency-phone" class="mb-1 block text-label-md text-on-surface">No. Telp Darurat</label><input id="employee-emergency-phone" type="text" wire:model="emergencyPhone" maxlength="25" inputmode="tel" autocomplete="off" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">@error('emergencyPhone')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                        </div>
                    </section>
                </div>
            @endif

            @if ($canManagePayroll)
                <div x-cloak x-show="activeTab === 'payroll'" role="tabpanel">
                    <section class="space-y-4 rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="flex flex-col gap-3 border-b border-outline-variant pb-4 sm:flex-row sm:items-start sm:justify-between">
                            <div class="flex items-start gap-3"><span class="material-symbols-outlined text-primary" aria-hidden="true">account_balance_wallet</span><div><h3 class="text-title-md font-title-md text-on-surface">Informasi Payroll <span class="font-normal text-on-surface-variant">(opsional)</span></h3><p class="mt-1 text-body-sm text-on-surface-variant">Komponen aktif dimuat dinamis sesuai metode perhitungan yang telah dikonfigurasi.</p></div></div>
                        </div>
                        @include('livewire.payroll.partials.payroll-information-fields')
                        <p class="rounded-lg bg-primary-fixed px-4 py-3 text-body-sm text-on-primary-fixed">Konfigurasi payroll akan disimpan bersama seluruh perubahan melalui tombol Simpan Data Pegawai.</p>
                    </section>
                </div>

            @endif

            @if ($canManageBankAccount)
                <div x-cloak x-show="activeTab === 'bank'" role="tabpanel">
                    <section class="space-y-4 rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                        <div class="flex flex-col gap-3 border-b border-outline-variant pb-4 sm:flex-row sm:items-start sm:justify-between">
                            <div class="flex items-start gap-3"><span class="material-symbols-outlined text-primary" aria-hidden="true">account_balance</span><div><h3 class="text-title-md font-title-md text-on-surface">Rekening Bank <span class="font-normal text-on-surface-variant">(opsional)</span></h3><p class="mt-1 text-body-sm text-on-surface-variant">Nomor rekening dan nama pemilik disimpan terenkripsi.</p></div></div>
                        </div>
                        @include('livewire.payroll.partials.bank-account-fields')
                        <p class="rounded-lg bg-primary-fixed px-4 py-3 text-body-sm text-on-primary-fixed">Rekening akan disimpan bersama seluruh perubahan melalui tombol Simpan Data Pegawai.</p>
                    </section>
                </div>
            @endif
        </div>

        <footer class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant bg-surface-container-lowest px-4 py-4 sm:flex-row sm:items-center sm:justify-end sm:px-6">
            <button type="button" wire:click="closeEmployeeForm" wire:loading.attr="disabled" wire:target="saveEmployee" class="min-h-11 whitespace-nowrap rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
            <button type="button" wire:click="saveEmployee" wire:loading.attr="disabled" wire:target="saveEmployee" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-6 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                <span wire:loading.remove wire:target="saveEmployee">Simpan Data Pegawai</span>
                <span wire:loading wire:target="saveEmployee" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                <span wire:loading wire:target="saveEmployee">Menyimpan...</span>
            </button>
        </footer>
    </div>
</div>
