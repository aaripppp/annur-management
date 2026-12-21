@php
    $canManageBiodata = $canManageBiodata ?? false;
    $canManagePayroll = $canManagePayroll ?? false;
    $canManageBankAccount = $canManageBankAccount ?? false;
    $detailPayrollComponents = $detailPayrollComponents ?? collect();
    $detailBankAccount = $detailBankAccount ?? null;
    $today = $today ?? now()->toDateString();
    $currentGroupAssignment = $selectedEmployee->attendanceGroupAssignments->first(fn ($assignment) => $assignment->effective_from->toDateString() <= $today && ($assignment->effective_until === null || $assignment->effective_until->toDateString() > $today));
    $currentGroup = $currentGroupAssignment?->attendanceGroup;
    $primaryAssignment = $selectedEmployee->unitAssignments->first(fn ($assignment) => $assignment->is_primary && $assignment->effective_from->toDateString() <= $today && ($assignment->effective_until === null || $assignment->effective_until->toDateString() > $today))
        ?? $selectedEmployee->unitAssignments->firstWhere('is_primary', true);
    $primaryUnitLabel = $primaryAssignment?->schoolUnit?->displayLabel();
    $initial = collect(preg_split('/\s+/u', trim((string) $selectedEmployee->name), -1, PREG_SPLIT_NO_EMPTY))
        ->filter()
        ->take(2)
        ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
        ->implode('');
    $initial = $initial !== '' ? $initial : 'P';
    $tabs = [
        ['key' => 'data', 'label' => 'Data Utama', 'icon' => 'person'],
    ];
    if ($canManageBiodata) {
        $tabs[] = ['key' => 'biodata', 'label' => 'Biodata', 'icon' => 'badge'];
    }
    if ($canManagePayroll) {
        $tabs[] = ['key' => 'payroll', 'label' => 'Payroll', 'icon' => 'account_balance_wallet'];
    }
    if ($canManageBankAccount) {
        $tabs[] = ['key' => 'bank', 'label' => 'Rekening Bank', 'icon' => 'account_balance'];
    }
    $formatDate = fn ($value): string => $value ? $value->locale('id')->translatedFormat('d F Y') : '—';
    $formatMoney = function ($value): string {
        if ($value === null || $value === '') {
            return 'Belum diatur';
        }

        $number = (float) $value;

        if (fmod($number, 1.0) === 0.0) {
            return 'Rp '.number_format($number, 0, ',', '.');
        }

        return 'Rp '.number_format($number, 2, ',', '.');
    };
@endphp

<div
    x-data="{ tab: 'data' }"
    x-init="tab = 'data'"
    wire:key="employee-detail-{{ $selectedEmployee->id }}"
    class="fixed inset-0 z-[65] overflow-y-auto bg-on-surface/40 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-labelledby="employee-detail-title"
>
    <div class="mx-auto my-4 flex max-h-[calc(100dvh-2rem)] w-full max-w-6xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
        <div class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-outline-variant bg-surface-container-lowest px-5 py-4 sm:px-6">
            <div class="flex min-w-0 items-start gap-3">
                <span class="mt-0.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-primary-fixed text-primary shadow-sm">
                    <span class="material-symbols-outlined text-[24px]" aria-hidden="true">id_card</span>
                </span>
                <div class="min-w-0">
                    <h2 id="employee-detail-title" class="text-title-lg font-bold text-on-surface">Detail Profil Pegawai</h2>
                    <p class="mt-0.5 text-body-sm text-on-surface-variant">Informasi lengkap pegawai</p>
                </div>
            </div>
            <button type="button" wire:click="closeDetail" class="shrink-0 rounded-lg p-2 text-on-surface-variant transition-colors hover:bg-surface-container-high hover:text-error" aria-label="Tutup detail pegawai">
                <span class="material-symbols-outlined" aria-hidden="true">close</span>
            </button>
        </div>

        <div class="min-h-0 overflow-y-auto bg-surface-container-low/40 p-4 pb-6 sm:p-5 sm:pb-6">
            <section class="overflow-hidden rounded-2xl border border-primary/15 bg-primary-fixed/20 p-4 sm:p-5">
                <div class="flex min-w-0 flex-col">
                    <div class="flex min-w-0 flex-col gap-4 sm:flex-row sm:items-center">
                        <div class="flex h-[72px] w-[72px] shrink-0 items-center justify-center rounded-full bg-primary-fixed text-title-lg font-bold text-primary ring-4 ring-surface-container-lowest/80">
                            {{ $initial }}
                        </div>
                        <div class="min-w-0 flex-1">
                            <h3 class="break-words text-headline-sm font-bold text-on-surface">{{ $selectedEmployee->name }}</h3>
                            <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-body-sm text-on-surface-variant">
                                <span class="inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">work</span>{{ $selectedEmployee->position ?: 'Tanpa jabatan' }}</span>
                                <span class="inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">apartment</span>{{ $primaryUnitLabel ?: 'Belum ada unit utama' }}</span>
                            </div>
                            <div class="mt-2.5 flex flex-wrap items-center gap-2">
                                <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm {{ $selectedEmployee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $selectedEmployee->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                @if ($canManageBiodata && $selectedEmployee->employment_status)
                                    <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-secondary-fixed px-2.5 py-1 text-label-sm text-on-secondary-fixed">{{ $selectedEmployee->employment_status->label() }}</span>
                                @endif
                                <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-surface-container-high px-2.5 py-1 text-label-sm text-on-surface-variant">{{ $selectedEmployee->employment_type->label() }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 border-t border-primary/15 pt-4">
                        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3 sm:gap-0">
                            <div class="min-w-0 sm:border-r sm:border-primary/15 sm:pr-5">
                                <dt class="flex items-center gap-1.5 text-label-sm text-on-surface-variant"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">badge</span><span>NIP</span></dt>
                                <dd class="mt-1 break-words font-numeric-data text-body-md font-semibold text-on-surface">{{ $selectedEmployee->employee_number ?: '—' }}</dd>
                            </div>
                            <div class="min-w-0 sm:border-r sm:border-primary/15 sm:px-5">
                                <dt class="flex items-center gap-1.5 text-label-sm text-on-surface-variant"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">event</span><span>TMT</span></dt>
                                <dd class="mt-1 break-words text-body-md font-semibold text-on-surface">{{ $formatDate($selectedEmployee->joined_at) }}</dd>
                            </div>
                            <div class="min-w-0 sm:pl-5">
                                <dt class="flex items-center gap-1.5 whitespace-nowrap text-label-sm text-on-surface-variant"><span class="material-symbols-outlined text-[16px]" aria-hidden="true">schedule</span><span>Masa Kerja</span></dt>
                                <dd class="mt-1 break-words text-body-md font-semibold text-on-surface">{{ $selectedEmployee->tenure_label }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </section>

            <div class="mt-4 overflow-x-auto rounded-xl border border-outline-variant bg-surface-container-lowest p-1.5">
                <div class="flex min-w-max gap-1.5" role="tablist" aria-label="Tab detail pegawai">
                    @foreach ($tabs as $detailTab)
                        <button
                            type="button"
                            role="tab"
                            @click="tab = @js($detailTab['key'])"
                            :aria-selected="tab === @js($detailTab['key'])"
                            :class="tab === @js($detailTab['key']) ? 'bg-primary text-on-primary shadow-sm' : 'bg-transparent text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface'"
                            class="inline-flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-lg px-4 py-2 text-label-md transition-colors"
                        >
                            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">{{ $detailTab['icon'] }}</span>
                            <span>{{ $detailTab['label'] }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
            <div class="mt-4">
                <section x-show="tab === 'data'" x-cloak class="space-y-4">
                    <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                        <div class="mb-2.5 flex items-center gap-3 border-b border-outline-variant pb-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">badge</span></span>
                            <div>
                                <h3 class="text-title-md font-semibold text-on-surface">Informasi Kepegawaian</h3>
                                <p class="text-body-sm text-on-surface-variant">Identitas dan status kerja</p>
                            </div>
                        </div>
                        <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Nama Lengkap</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->name ?: '—' }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">NIP</dt><dd class="mt-1 font-numeric-data text-body-md font-semibold text-on-surface">{{ $selectedEmployee->employee_number ?: '—' }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Jenis Pegawai</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->employment_type->label() }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Jabatan</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->position ?: '—' }}</dd></div>
                            @if ($canManageBiodata)
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Status Kepegawaian</dt><dd class="mt-1"><span class="inline-flex whitespace-nowrap rounded-full bg-secondary-fixed px-2.5 py-1 text-label-sm text-on-secondary-fixed">{{ $selectedEmployee->employment_status?->label() ?? '—' }}</span></dd></div>
                            @endif
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">TMT</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $formatDate($selectedEmployee->joined_at) }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Tanggal Berhenti</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $formatDate($selectedEmployee->ended_at) }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Masa Kerja</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->tenure_label }}</dd></div>
                            <div class="border-b border-outline-variant/70 py-3">
                                <dt class="text-label-sm text-on-surface-variant">Status Aktif</dt>
                                <dd class="mt-1">
                                    <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm {{ $selectedEmployee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $selectedEmployee->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                        <div class="mb-3 flex flex-col gap-3 border-b border-outline-variant pb-3 sm:flex-row sm:items-start sm:justify-between">
                            <div class="flex items-start gap-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">apartment</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Penempatan Unit</h3>
                                    <p class="text-body-sm text-on-surface-variant">Unit aktif dan riwayat</p>
                                </div>
                            </div>
                            @can('update', $selectedEmployee)
                                <button type="button" wire:click="openAssignmentForm" class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg bg-primary px-3 py-2 text-label-sm text-on-primary">
                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">add</span>
                                    <span>Tambah Penempatan</span>
                                </button>
                            @endcan
                        </div>
                        <div class="overflow-x-auto rounded-xl border border-outline-variant">
                            <table class="w-full min-w-[820px] table-auto text-left">
                                <thead class="bg-surface-container-low text-label-sm uppercase tracking-wider text-on-surface-variant"><tr><th class="w-11 px-3 py-2.5 text-center">No</th><th class="px-3 py-2.5">Unit</th><th class="px-3 py-2.5">Periode</th><th class="px-3 py-2.5 text-center">Penanda</th><th class="px-3 py-2.5 text-center">Status</th><th class="px-3 py-2.5 text-right">Aksi</th></tr></thead>
                                <tbody class="divide-y divide-outline-variant">
                                    @forelse ($selectedEmployee->unitAssignments as $assignment)
                                        @php $isCurrent = $assignment->effective_from->toDateString() <= $today && ($assignment->effective_until === null || $assignment->effective_until->toDateString() > $today); @endphp
                                        <tr wire:key="detail-assignment-{{ $assignment->id }}">
                                            <td class="px-3 py-2.5 text-center font-numeric-data text-body-sm text-on-surface-variant">{{ $loop->iteration }}</td>
                                            <td class="px-3 py-2.5">
                                                <p class="font-label-md text-on-surface">{{ $assignment->schoolUnit->displayLabel() }}</p>
                                                @if(! $assignment->schoolUnit->is_active)<p class="text-body-sm text-on-surface-variant">Unit nonaktif</p>@endif
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-body-sm text-on-surface">{{ $assignment->effective_from->format('d-m-Y') }} — {{ $assignment->effective_until?->format('d-m-Y') ?? 'Terbuka' }}</td>
                                            <td class="px-3 py-2.5 text-center">
                                                @if ($assignment->is_primary)
                                                    <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-primary-fixed px-2.5 py-1 text-label-sm text-on-primary-fixed">Unit Utama</span>
                                                @else
                                                    <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-surface-container-high px-2.5 py-1 text-label-sm text-on-surface-variant">Tambahan</span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-2.5 text-center"><span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm {{ $isCurrent ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $isCurrent ? 'Aktif' : 'Riwayat' }}</span></td>
                                            <td class="px-3 py-2.5">
                                                <div class="flex justify-end gap-1">
                                                    @can('update', $selectedEmployee)
                                                        @if ($isCurrent && ! $assignment->is_primary)
                                                            <button type="button" wire:click="openPrimaryForm({{ $assignment->id }})" class="inline-flex min-h-10 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-2 text-label-sm text-primary hover:bg-primary/10" title="Jadikan unit utama"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">star</span>Jadikan Utama</button>
                                                        @endif
                                                    @endcan
                                                    @if ($assignment->effective_until === null)
                                                        <button type="button" wire:click="openEndAssignment({{ $assignment->id }})" class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-on-surface-variant hover:bg-error/10 hover:text-error" title="Akhiri penempatan"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">event_busy</span></button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="px-4 py-8 text-center text-body-md text-on-surface-variant">Belum ada riwayat penempatan.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                        <div class="mb-3 flex flex-col gap-3 border-b border-outline-variant pb-3 sm:flex-row sm:items-start sm:justify-between">
                            <div class="flex items-start gap-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-secondary-fixed text-on-secondary-fixed"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">groups</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Informasi Absensi</h3>
                                    <p class="text-body-sm text-on-surface-variant">Kelompok dan status penetapan</p>
                                </div>
                            </div>
                            @can('update', $selectedEmployee)
                                <button type="button" wire:click="openAttendanceGroupForm({{ $selectedEmployee->id }})" class="inline-flex min-h-9 shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-outline-variant px-3 py-2 text-label-sm text-on-surface hover:bg-surface-container-low">
                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">edit</span>
                                    <span>Kelompok Absensi</span>
                                </button>
                            @endcan
                        </div>
                        <div class="mb-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div class="rounded-lg bg-surface-container-low p-3">
                                <p class="text-label-sm font-label-sm text-on-surface-variant">Kelompok Absensi</p>
                                <p class="mt-1 text-body-md font-label-lg text-on-surface">{{ $currentGroup?->name ?? 'Belum Diatur' }}</p>
                                @if ($currentGroup)
                                    <p class="mt-1 text-body-sm text-on-surface-variant">{{ ! $currentGroup->is_attendance_required ? 'Tidak diwajibkan melakukan absensi' : 'Wajib absensi · '.($currentGroup->schedule_mode->value === 'shift' ? 'Mengikuti shift' : 'Jam reguler') }}</p>
                                @endif
                            </div>
                            <div class="rounded-lg bg-surface-container-low p-3">
                                <p class="text-label-sm font-label-sm text-on-surface-variant">Status Penetapan</p>
                                <p class="mt-1 text-body-md font-label-lg text-on-surface">{{ $currentGroupAssignment ? 'Memiliki penetapan aktif' : 'Belum ada penetapan aktif' }}</p>
                                @if ($currentGroupAssignment)
                                    <p class="mt-1 text-body-sm text-on-surface-variant">Berlaku sejak {{ $currentGroupAssignment->effective_from->format('d-m-Y') }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="overflow-x-auto rounded-xl border border-outline-variant">
                            <table class="w-full min-w-[820px] table-auto text-left">
                                <thead class="bg-surface-container-low text-label-sm uppercase tracking-wider text-on-surface-variant"><tr><th class="w-11 px-3 py-2.5 text-center">No</th><th class="px-3 py-2.5">Kelompok</th><th class="px-3 py-2.5">Periode</th><th class="px-3 py-2.5">Actor</th><th class="px-3 py-2.5">Alasan</th><th class="px-3 py-2.5">Dicatat</th></tr></thead>
                                <tbody class="divide-y divide-outline-variant">
                                    @forelse ($selectedEmployee->attendanceGroupAssignments as $groupAssignment)
                                        @php $groupIsActive = $groupAssignment->effective_from->toDateString() <= $today && ($groupAssignment->effective_until === null || $groupAssignment->effective_until->toDateString() > $today); @endphp
                                        <tr wire:key="detail-attendance-group-{{ $groupAssignment->id }}">
                                            <td class="px-3 py-2.5 text-center font-numeric-data text-body-sm text-on-surface-variant">{{ $loop->iteration }}</td>
                                            <td class="px-3 py-2.5">
                                                <p class="font-label-md text-on-surface">{{ $groupAssignment->attendanceGroup->name }}</p>
                                                <span class="mt-1 inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2 py-0.5 text-label-sm {{ $groupIsActive ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $groupIsActive ? 'Aktif' : 'Riwayat' }}</span>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-body-sm text-on-surface">{{ $groupAssignment->effective_from->format('d-m-Y') }} — {{ $groupAssignment->effective_until?->format('d-m-Y') ?? 'Terbuka' }}</td>
                                            <td class="px-3 py-2.5 text-body-sm text-on-surface">{{ $groupAssignment->createdBy?->name ?? 'Sistem' }}</td>
                                            <td class="px-3 py-2.5 text-body-sm text-on-surface-variant">{{ $groupAssignment->reason }}</td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-body-sm text-on-surface-variant">{{ $groupAssignment->created_at->format('d-m-Y H:i') }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="px-4 py-8 text-center text-body-md text-on-surface-variant">Belum ada penetapan kelompok absensi.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex items-start gap-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">manage_accounts</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Akun Login Pegawai</h3>
                                    <p class="text-body-sm text-on-surface-variant">Akses aplikasi pegawai menggunakan NIP</p>
                                </div>
                            </div>
                            @can('manageAccount', $selectedEmployee)
                                <div class="flex flex-wrap gap-2">
                                    @if ($selectedEmployee->user)
                                        <button type="button" wire:click="openManageAccount" class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low">Ubah Email</button>
                                        <button type="button" wire:click="openResetPassword" class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low">Reset Password</button>
                                        <button type="button" wire:click="toggleAccountStatus({{ $selectedEmployee->id }})" wire:confirm="{{ $selectedEmployee->user->is_active ? 'Nonaktifkan akun login pegawai ini?' : 'Aktifkan akun login pegawai ini?' }}" class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low">{{ $selectedEmployee->user->is_active ? 'Nonaktifkan Akun' : 'Aktifkan Akun' }}</button>
                                        <button type="button" wire:click="detachAccount({{ $selectedEmployee->id }})" wire:confirm="Lepas hubungan akun? Akun akan dinonaktifkan agar tidak dapat login tanpa relasi pegawai." class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl border border-error px-3 py-2 text-label-md text-error hover:bg-error-container">Lepas Akun</button>
                                    @else
                                        <button type="button" wire:click="openCreateAccount" class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl bg-primary px-4 py-2 text-label-md text-on-primary">Buat Akun</button>
                                        <button type="button" wire:click="openLinkAccount" class="inline-flex min-h-10 items-center whitespace-nowrap rounded-xl border border-outline-variant px-4 py-2 text-label-md text-on-surface hover:bg-surface-container-low">Hubungkan Akun Existing</button>
                                    @endif
                                </div>
                            @else
                                <p class="text-body-sm text-on-surface-variant">Kredensial hanya dapat dikelola oleh Super Admin atau Admin Kepegawaian.</p>
                            @endcan
                        </div>
                        <dl class="mt-3 grid grid-cols-1 gap-3 border-t border-outline-variant pt-3 sm:grid-cols-2">
                            <div class="rounded-lg bg-surface-container-low px-3.5 py-3"><dt class="text-label-sm text-on-surface-variant">Username (NIP)</dt><dd class="mt-1 font-numeric-data text-body-md font-semibold text-on-surface">{{ $selectedEmployee->employee_number ?: '—' }}</dd></div>
                            <div class="rounded-lg bg-surface-container-low px-3.5 py-3"><dt class="text-label-sm text-on-surface-variant">Status Akun</dt><dd class="mt-1"><span class="inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm {{ $selectedEmployee->user?->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $selectedEmployee->user ? ($selectedEmployee->user->is_active ? 'Terhubung dan Aktif' : 'Terhubung, Nonaktif') : 'Belum Terhubung' }}</span></dd></div>
                        </dl>
                        @error('account') <p class="mt-3 rounded-lg border border-error/20 bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p> @enderror
                    </div>
                </section>
                @if ($canManageBiodata)
                    <section x-show="tab === 'biodata'" x-cloak class="space-y-4">
                        <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                            <div class="mb-2 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">person</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Identitas Pribadi</h3>
                                    <p class="text-body-sm text-on-surface-variant">Identitas dasar pegawai</p>
                                </div>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">NIK</dt><dd class="mt-1 font-numeric-data text-body-md font-semibold text-on-surface">{{ $selectedEmployee->national_id_number ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Jenis Kelamin</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->gender?->label() ?? '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Tempat Lahir</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->birth_place ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Tanggal Lahir</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $formatDate($selectedEmployee->birth_date) }}</dd></div>
                            </dl>
                        </div>

                        <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                            <div class="mb-2 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-secondary-fixed text-on-secondary-fixed"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">school</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Pendidikan</h3>
                                    <p class="text-body-sm text-on-surface-variant">Pendidikan terakhir pegawai</p>
                                </div>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Pendidikan Terakhir</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->education_level?->label() ?? '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Jurusan</dt><dd class="mt-1 break-words text-body-md font-semibold text-on-surface">{{ $selectedEmployee->education_major ?: '—' }}</dd></div>
                            </dl>
                        </div>

                        <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                            <div class="mb-2 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-surface-container-high text-on-surface-variant"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">family_restroom</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Informasi Keluarga</h3>
                                    <p class="text-body-sm text-on-surface-variant">Status dan anggota keluarga</p>
                                </div>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Status Pernikahan</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->marital_status?->label() ?? '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Nama Suami/Istri</dt><dd class="mt-1 break-words text-body-md font-semibold text-on-surface">{{ $selectedEmployee->spouse_name ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Jumlah Anak</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->children_count === null ? '—' : (string) $selectedEmployee->children_count }}</dd></div>
                            </dl>
                        </div>

                        <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                            <div class="mb-2 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-tertiary-fixed text-on-tertiary-fixed"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">contact_mail</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Kontak dan Alamat</h3>
                                    <p class="text-body-sm text-on-surface-variant">Kontak pribadi dan domisili</p>
                                </div>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Nomor HP Pribadi</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->personal_phone ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Email Pribadi</dt><dd class="mt-1 break-words text-body-md font-semibold text-on-surface">{{ $selectedEmployee->personal_email ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3 sm:col-span-2"><dt class="text-label-sm text-on-surface-variant">Alamat Domisili</dt><dd class="mt-1 whitespace-pre-line break-words text-body-md font-semibold leading-relaxed text-on-surface">{{ $selectedEmployee->domicile_address ?: '—' }}</dd></div>
                            </dl>
                        </div>

                        <div class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                            <div class="mb-2 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700"><span class="material-symbols-outlined text-[19px]" aria-hidden="true">emergency</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Kontak Darurat</h3>
                                    <p class="text-body-sm text-on-surface-variant">Kontak utama saat darurat</p>
                                </div>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Nama Kontak</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->emergency_contact_name ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Hubungan</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->emergency_contact_relationship ?: '—' }}</dd></div>
                                <div class="border-b border-outline-variant/70 py-3"><dt class="text-label-sm text-on-surface-variant">Nomor Telepon</dt><dd class="mt-1 text-body-md font-semibold text-on-surface">{{ $selectedEmployee->emergency_phone ?: '—' }}</dd></div>
                            </dl>
                        </div>
                    </section>
                @endif
                @if ($canManagePayroll)
                    <section x-show="tab === 'payroll'" x-cloak>
                        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                            <div class="mb-4 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">account_balance_wallet</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Konfigurasi Payroll</h3>
                                    <p class="text-body-sm text-on-surface-variant">Komponen gaji aktif pegawai</p>
                                </div>
                            </div>

                            @php
                                $earningRows = $detailPayrollComponents->filter(fn (array $row): bool => $row['component']->type->value === 'earning');
                                $deductionRows = $detailPayrollComponents->filter(fn (array $row): bool => $row['component']->type->value === 'deduction');
                            @endphp

                            @if ($detailPayrollComponents->isEmpty())
                                <div class="flex flex-col items-center justify-center rounded-xl border border-dashed border-outline-variant bg-surface-container-low px-4 py-10 text-center">
                                    <span class="material-symbols-outlined text-[32px] text-on-surface-variant" aria-hidden="true">payments</span>
                                    <p class="mt-3 text-body-md font-label-lg text-on-surface">Belum ada komponen Payroll aktif.</p>
                                    <p class="mt-1 text-body-sm text-on-surface-variant">Konfigurasi komponen akan muncul setelah ditambahkan pada halaman konfigurasi.</p>
                                </div>
                            @else
                                <div class="space-y-4">
                                    @foreach ([['label' => 'Pendapatan', 'description' => 'Komponen penambah penghasilan', 'rows' => $earningRows, 'icon' => 'trending_up', 'iconClass' => 'bg-green-100 text-green-700'], ['label' => 'Potongan', 'description' => 'Komponen pengurang penghasilan', 'rows' => $deductionRows, 'icon' => 'trending_down', 'iconClass' => 'bg-rose-100 text-rose-700']] as $group)
                                        <div class="overflow-hidden rounded-xl border border-outline-variant">
                                            <div class="flex items-center gap-3 border-b border-outline-variant bg-surface-container-low/60 px-3.5 py-3">
                                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $group['iconClass'] }}"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">{{ $group['icon'] }}</span></span>
                                                <div><h4 class="text-title-sm font-semibold text-on-surface">{{ $group['label'] }}</h4><p class="text-body-sm text-on-surface-variant">{{ $group['description'] }}</p></div>
                                            </div>
                                            <div class="overflow-x-auto">
                                                <table class="w-full min-w-[760px] table-auto text-left">
                                                    <thead class="bg-surface-container-low text-label-sm uppercase tracking-wider text-on-surface-variant">
                                                        <tr><th class="w-12 px-3 py-2.5 text-center">No</th><th class="px-3 py-2.5">Komponen</th><th class="px-3 py-2.5">Metode Perhitungan</th><th class="px-3 py-2.5 text-right">Tarif / Nominal</th></tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-outline-variant">
                                                        @forelse ($group['rows'] as $row)
                                                            @php
                                                                $component = $row['component'];
                                                                $configuration = $row['configuration'];
                                                                $usesRate = $component->calculation_method->usesQuantity();
                                                                $value = $configuration ? ($usesRate ? $configuration->rate : $configuration->fixed_amount) : null;
                                                            @endphp
                                                            <tr wire:key="detail-payroll-{{ $component->id }}" class="transition-colors hover:bg-surface-container-low/50">
                                                                <td class="px-3 py-2.5 text-center font-numeric-data text-body-sm text-on-surface-variant">{{ $loop->iteration }}</td>
                                                                <td class="px-3 py-2.5 text-body-md font-semibold text-on-surface">{{ $component->name }}</td>
                                                                <td class="px-3 py-2.5"><span class="inline-flex whitespace-nowrap rounded-full bg-surface-container-high px-2.5 py-1 text-label-sm text-on-surface-variant">{{ $component->calculation_method->label() }}</span></td>
                                                                <td class="px-3 py-2.5 text-right font-numeric-data text-body-md font-semibold {{ $value === null ? 'text-on-surface-variant' : 'text-on-surface' }}"><span class="inline-block whitespace-nowrap text-right">{{ $formatMoney($value) }}</span></td>
                                                            </tr>
                                                        @empty
                                                            <tr><td colspan="4" class="px-4 py-6 text-center text-body-md text-on-surface-variant">Tidak ada komponen pada grup ini.</td></tr>
                                                        @endforelse
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            <p class="mt-4 flex items-start gap-2 rounded-lg bg-primary-fixed px-3.5 py-3 text-body-sm text-on-primary-fixed"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">info</span><span>Informasi ini merupakan konfigurasi gaji pegawai, bukan hasil penggajian bulanan.</span></p>
                        </div>
                    </section>

                @endif
                @if ($canManageBankAccount)
                    <section x-show="tab === 'bank'" x-cloak>
                        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                            <div class="mb-4 flex items-center gap-3 border-b border-outline-variant pb-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-fixed text-primary"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">account_balance</span></span>
                                <div>
                                    <h3 class="text-title-md font-semibold text-on-surface">Rekening Bank</h3>
                                    <p class="text-body-sm text-on-surface-variant">Informasi rekening pembayaran gaji</p>
                                </div>
                            </div>

                            @if ($detailBankAccount)
                                <div class="relative max-w-2xl overflow-hidden rounded-2xl bg-slate-900 p-5 text-white shadow-lg sm:p-6">
                                    <div class="pointer-events-none absolute -right-12 -top-16 h-44 w-44 rounded-full border-[28px] border-white/5" aria-hidden="true"></div>
                                    <div class="pointer-events-none absolute -bottom-16 right-20 h-32 w-32 rounded-full bg-white/[0.03]" aria-hidden="true"></div>
                                    <div class="relative flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div class="flex items-center gap-3">
                                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/10 text-white ring-1 ring-white/15"><span class="material-symbols-outlined text-[22px]" aria-hidden="true">account_balance</span></span>
                                            <div>
                                                <p class="text-label-sm font-semibold uppercase tracking-[0.14em] text-slate-300">Rekening Penggajian</p>
                                                <h4 class="mt-0.5 text-title-md font-semibold text-white">{{ $detailBankAccount->bank_name ?: '—' }}</h4>
                                            </div>
                                        </div>
                                        <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm {{ $detailBankAccount->is_active ? 'bg-emerald-400/15 text-emerald-200 ring-1 ring-emerald-300/25' : 'bg-white/10 text-slate-200 ring-1 ring-white/15' }}">{{ $detailBankAccount->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                    </div>
                                    <dl class="relative mt-8">
                                        <div><dt class="text-label-sm font-semibold uppercase tracking-[0.12em] text-slate-400">Nomor Rekening</dt><dd class="mt-1.5 break-all font-numeric-data text-title-lg font-bold tracking-[0.08em] text-white">{{ $detailBankAccount->account_number ?: '—' }}</dd></div>
                                        <div class="mt-6 border-t border-white/10 pt-4"><dt class="text-label-sm text-slate-400">Nama Pemilik Rekening</dt><dd class="mt-1 text-body-lg font-semibold uppercase tracking-wide text-white">{{ $detailBankAccount->account_holder_name ?: '—' }}</dd></div>
                                    </dl>
                                </div>
                            @else
                                <div class="flex max-w-xl items-center gap-4 rounded-xl border border-dashed border-outline-variant bg-surface-container-low px-4 py-5">
                                    <span class="flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-surface-container-high text-on-surface-variant"><span class="material-symbols-outlined block shrink-0 text-[24px] leading-none" aria-hidden="true">account_balance</span></span>
                                    <div><p class="text-body-md font-semibold text-on-surface">Rekening bank belum ditambahkan.</p>
                                    <p class="mt-1 text-body-sm text-on-surface-variant">Rekening pembayaran gaji akan tampil di sini setelah ditambahkan.</p>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </section>
                @endif
            </div>
        </div>

        <div class="sticky bottom-0 z-10 flex flex-col-reverse gap-3 border-t border-outline-variant bg-surface-container-lowest px-5 py-4 sm:flex-row sm:items-center sm:justify-end sm:px-6">
            <button type="button" wire:click="closeDetail" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">close</span>
                <span>Tutup</span>
            </button>
            @can('update', $selectedEmployee)
                <button type="button" wire:click="editFromDetail" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90">
                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">edit</span>
                    <span>Edit Pegawai</span>
                </button>
            @endcan
        </div>
    </div>
</div>
