<div class="space-y-6">
    @php
        $scheduleModalMode = match (true) {
            $isConfirmationOpen && $confirmationAction === 'weekly' => 'weekly-confirmation',
            $isWeeklyFormOpen => 'weekly-form',
            $isConfirmationOpen && $confirmationAction === 'end' => 'end-confirmation',
            $isEndFormOpen => 'end-form',
            $isConfirmationOpen && $confirmationAction === 'cancel' => 'cancel-confirmation',
            $isCancelFormOpen => 'cancel-form',
            $isConfirmationOpen && $confirmationAction === 'exception' => 'confirmation',
            $isExceptionFormOpen => 'exception-form',
            $isConfirmationOpen && $confirmationAction === 'void' => 'confirmation',
            $isVoidFormOpen => 'void-form',
            $isConfirmationOpen => 'confirmation',
            default => 'none',
        };
        $scheduleModalTitle = match ($scheduleModalMode) {
            'weekly-form' => $editingRevisionKey === null ? 'Atur Jadwal Rutin' : 'Edit Jadwal Rutin',
            'weekly-confirmation' => $confirmationSummary['title'] ?? 'Simpan Jadwal Rutin?',
            'end-form', 'end-confirmation' => 'Akhiri Jadwal Rutin?',
            'cancel-form', 'cancel-confirmation' => 'Hapus Jadwal Rutin?',
            'exception-form' => $editingExceptionId !== null
                ? 'Edit Jadwal Khusus'
                : match($exceptionType) {
                    'additional' => 'Masuk Khusus',
                    'replace' => 'Ganti Shift',
                    'day_off' => 'Libur Khusus',
                    default => 'Atur Jadwal Khusus',
                },
            'void-form' => 'Batalkan Jadwal Khusus',
            default => $confirmationSummary['title'] ?? 'Konfirmasi Jadwal',
        };
        $scheduleModalSubtitle = match ($scheduleModalMode) {
            'weekly-form' => $editingRevisionKey === null
                ? 'Tentukan pola kerja tujuh hari dan periode berlakunya.'
                : 'Perbarui pola kerja tanpa mengubah riwayat jadwal lama.',
            'weekly-confirmation' => 'Periksa perubahan sebelum disimpan.',
            'end-form' => 'Jadwal tetap berlaku sampai sehari sebelum tanggal berhenti.',
            'cancel-form' => 'Jadwal ini belum berlaku. Seluruh penetapan jadwal akan dibatalkan. Riwayat tetap disimpan.',
            'exception-form' => 'Atur jadwal khusus untuk '.($selectedEmployee?->name ?? 'pegawai terpilih').'.',
            'void-form' => 'Periksa jadwal yang dibatalkan dan sumber jadwal setelah pembatalan.',
            default => 'Periksa kembali perubahan sebelum disimpan.',
        };
        $scheduleModalWide = in_array($scheduleModalMode, ['weekly-form', 'weekly-confirmation'], true);
    @endphp

    <header class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Jadwal Kerja Pegawai</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola jadwal kerja dan jadwal khusus pegawai.</p>
        </div>
        <label class="w-full text-label-sm text-on-surface-variant sm:w-56">
            BULAN KALENDER
            <input type="month" wire:model.live="calendarMonth" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
            @error('calendarMonth') <p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p> @enderror
        </label>
    </header>

    {{-- Schedule feedback is rendered inside the single modal shell or the inline exception form. --}}

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <label class="text-label-sm text-on-surface-variant">
                CARI PEGAWAI
                <input type="search" wire:model.live.debounce.300ms="search" class="mt-1 w-full rounded-lg border-outline-variant" placeholder="Nama atau nomor pegawai...">
            </label>
            <label class="text-label-sm text-on-surface-variant">
                UNIT SEKOLAH
                <select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant">
                    <option value="">Semua Unit</option>
                    @foreach($schoolUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">
                JENIS PEGAWAI
                <select wire:model.live="employmentTypeFilter" class="mt-1 w-full rounded-lg border-outline-variant">
                    <option value="">Semua Jenis</option>
                    @foreach($employmentTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">
                STATUS PEGAWAI
                <select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant">
                    <option value="">Semua Status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
            </label>
        </div>
    </section>

    <div class="grid gap-5 lg:grid-cols-[17rem_minmax(0,1fr)] xl:grid-cols-[18rem_minmax(0,1fr)]">
        <aside class="self-start overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest lg:sticky lg:top-24">
            <div class="border-b border-outline-variant bg-surface-container-low px-4 py-3">
                <h2 class="text-title-md font-title-md text-on-surface">Daftar Pegawai</h2>
                <p class="text-body-sm text-on-surface-variant">{{ $employees->total() }} pegawai ditemukan</p>
            </div>
            <div class="max-h-[38rem] space-y-1 overflow-y-auto p-2">
                @forelse($employees as $employee)
                    @php($primary = $employee->unitAssignments->firstWhere('is_primary', true) ?? $employee->unitAssignments->first())
                    @php($employeeMetadata = collect([$employee->employee_number, $employee->employment_type->label(), $primary?->schoolUnit?->name])->filter(fn ($value) => filled($value))->implode(' · '))
                    <button
                        type="button"
                        wire:key="schedule-employee-{{ $employee->id }}"
                        wire:click="selectEmployee({{ $employee->id }})"
                        data-testid="employee-list-item"
                        class="group flex w-full items-center gap-3 rounded-xl border-l-4 px-3 py-2.5 text-left transition-colors focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-1 {{ $selectedEmployeeId === $employee->id ? 'border-primary bg-primary-fixed text-on-primary-fixed' : 'border-transparent hover:bg-surface-container-low' }}"
                        aria-pressed="{{ $selectedEmployeeId === $employee->id ? 'true' : 'false' }}"
                    >
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $selectedEmployeeId === $employee->id ? 'bg-primary text-on-primary' : 'bg-surface-container-high text-primary' }}">
                            <span class="material-symbols-outlined text-[21px]" aria-hidden="true">person</span>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center gap-2">
                                <span class="block min-w-0 flex-1 truncate font-label-lg">{{ $employee->name }}</span>
                                <span class="h-2 w-2 shrink-0 rounded-full {{ $employee->is_active ? 'bg-primary' : 'bg-outline' }}" title="{{ $employee->is_active ? 'Aktif' : 'Nonaktif' }}" aria-label="{{ $employee->is_active ? 'Aktif' : 'Nonaktif' }}"></span>
                            </span>
                            @if($employeeMetadata !== '')
                                <span class="mt-0.5 block truncate text-body-sm {{ $selectedEmployeeId === $employee->id ? 'text-on-primary-fixed/75' : 'text-on-surface-variant' }}">{{ $employeeMetadata }}</span>
                            @endif
                        </span>
                        <span class="material-symbols-outlined shrink-0 text-[19px] {{ $selectedEmployeeId === $employee->id ? 'text-primary' : 'text-on-surface-variant opacity-0 transition-opacity group-hover:opacity-100 group-focus:opacity-100' }}" aria-hidden="true">chevron_right</span>
                    </button>
                @empty
                    <div class="px-5 py-10 text-center text-body-md text-on-surface-variant">Tidak ada pegawai sesuai filter.</div>
                @endforelse
            </div>
            <div class="border-t border-outline-variant p-3">{{ $employees->links(data: ['scrollTo' => false]) }}</div>
        </aside>

        <main class="min-w-0 space-y-5">
            @if(!$selectedEmployee)
                <section class="flex min-h-[28rem] flex-col items-center justify-center rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest px-6 text-center">
                    <span class="material-symbols-outlined text-5xl text-primary" aria-hidden="true">calendar_month</span>
                    <h2 class="mt-4 text-headline-sm text-on-surface">Pilih pegawai untuk melihat kalender</h2>
                    <p class="mt-2 max-w-md text-body-md text-on-surface-variant">Kalender akan menampilkan Jadwal Rutin dan Jadwal Khusus untuk satu pegawai tanpa menggandakan jadwal pegawai multi-unit.</p>
                </section>
            @else
                <section class="rounded-xl border border-outline-variant bg-surface-container-lowest">
                    @php($selectedPrimary = $selectedEmployee->unitAssignments->firstWhere('is_primary', true) ?? $selectedEmployee->unitAssignments->first())
                    <div class="flex flex-col gap-4 border-b border-outline-variant p-4 sm:p-5 xl:flex-row xl:items-center xl:justify-between">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-primary-fixed text-primary">
                                <span class="material-symbols-outlined text-[26px]" aria-hidden="true">person</span>
                            </span>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="truncate text-headline-sm text-on-surface">{{ $selectedEmployee->name }}</h2>
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-label-sm {{ $selectedEmployee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $selectedEmployee->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                </div>
                                @if(filled($selectedEmployee->employee_number))
                                    <p class="mt-1 truncate text-body-sm text-on-surface-variant">{{ $selectedEmployee->employee_number }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="relative" data-testid="special-schedule-menu" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                                <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu" aria-controls="advanced-schedule-menu" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl border border-outline-variant px-4 py-2 text-label-lg text-on-surface hover:bg-surface-container-low">
                                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">edit_calendar</span>
                                    Jadwal Khusus
                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">expand_more</span>
                                </button>
                                <div id="advanced-schedule-menu" x-cloak x-show="open" x-transition role="menu" class="absolute left-0 z-30 mt-2 w-[min(22rem,calc(100vw-2rem))] rounded-xl border border-outline-variant bg-surface-container-lowest p-2 shadow-lg sm:left-auto sm:right-0">
                                    <p class="px-3 pb-1 pt-2 text-label-sm uppercase tracking-wide text-on-surface-variant" role="presentation">Jadwal Khusus</p>
                                    <button type="button" role="menuitem" data-testid="special-schedule-routine" @click="open = false" wire:click="setActiveSection('routine')" class="flex min-h-14 w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-on-surface hover:bg-surface-container-low focus:bg-surface-container-low focus:outline-none">
                                        <span class="material-symbols-outlined shrink-0 text-[20px] text-primary" aria-hidden="true">date_range</span>
                                        <span class="min-w-0"><span class="block font-label-lg">Jadwal Rutin</span><span class="block text-body-sm text-on-surface-variant">Atur pola mingguan berulang.</span></span>
                                    </button>
                                    <div class="my-2 border-t border-outline-variant" role="separator"></div>
                                    <p class="px-3 pb-1 pt-2 text-label-sm uppercase tracking-wide text-on-surface-variant" role="presentation">Alat Bantu Jadwal Rutin</p>
                                    <a role="menuitem" data-testid="routine-tool-template" href="{{ route('schedule-templates.index') }}" class="flex min-h-14 items-center gap-3 rounded-lg px-3 py-2 text-on-surface hover:bg-surface-container-low focus:bg-surface-container-low focus:outline-none">
                                        <span class="material-symbols-outlined shrink-0 text-[20px] text-primary" aria-hidden="true">event_repeat</span>
                                        <span class="min-w-0"><span class="block font-label-lg">Template Jadwal</span><span class="block text-body-sm text-on-surface-variant">Simpan pola untuk digunakan lagi.</span></span>
                                    </a>
                                    <a role="menuitem" data-testid="routine-tool-bulk" href="{{ route('bulk-schedule-assignments.index') }}" class="flex min-h-14 items-center gap-3 rounded-lg px-3 py-2 text-on-surface hover:bg-surface-container-low focus:bg-surface-container-low focus:outline-none">
                                        <span class="material-symbols-outlined shrink-0 text-[20px] text-primary" aria-hidden="true">group_add</span>
                                        <span class="min-w-0"><span class="block font-label-lg">Terapkan ke Banyak Pegawai</span><span class="block text-body-sm text-on-surface-variant">Terapkan template ke beberapa pegawai.</span></span>
                                    </a>
                                </div>
                            </div>
                            <button type="button" wire:click="closeDetail" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-outline-variant px-4 py-2 text-label-lg text-on-surface hover:bg-surface-container-low">
                                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">person_search</span>
                                Ganti Pegawai
                            </button>
                        </div>
                    </div>
                    <dl class="grid gap-3 border-b border-outline-variant bg-surface-container-low px-4 py-3 sm:grid-cols-3 sm:px-5" data-testid="selected-employee-metadata">
                        <div class="min-w-0"><dt class="text-label-sm text-on-surface-variant">JENIS PEGAWAI</dt><dd class="mt-0.5 truncate font-label-md text-on-surface">{{ $selectedEmployee->employment_type->label() }}</dd></div>
                        <div class="min-w-0"><dt class="text-label-sm text-on-surface-variant">UNIT UTAMA</dt><dd class="mt-0.5 truncate font-label-md text-on-surface">{{ $selectedPrimary?->schoolUnit?->name ?? 'Belum ditetapkan' }}</dd></div>
                        <div class="min-w-0"><dt class="text-label-sm text-on-surface-variant">KELOMPOK ABSENSI</dt><dd class="mt-0.5 truncate font-label-md text-on-surface">{{ $selectedAttendanceGroup?->name ?? 'Belum ditetapkan' }}</dd></div>
                    </dl>
                    @if($selectedAttendanceGroup?->schedule_mode?->value === 'regular' && $selectedPreview && $selectedPreview['source_type'] === 'none')
                        <p class="border-b border-amber-200 bg-amber-50 px-4 py-3 text-body-sm text-amber-800 sm:px-5">Kelompok Absensi {{ $selectedAttendanceGroup->name }} belum memiliki Jadwal Kelompok efektif pada tanggal terpilih.</p>
                    @endif

                    <nav class="flex gap-1 overflow-x-auto border-b border-outline-variant px-3 pt-2" aria-label="Bagian jadwal pegawai" data-testid="primary-schedule-tabs">
                        @foreach(['calendar' => ['calendar_month', 'Kalender'], 'history' => ['history', 'Riwayat']] as $section => [$icon, $label])
                            <button type="button" wire:click="setActiveSection('{{ $section }}')" data-testid="primary-schedule-tab" class="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-t-lg border-b-2 px-4 py-2 text-label-lg transition-colors {{ $activeSection === $section ? 'border-primary text-primary' : 'border-transparent text-on-surface-variant hover:bg-surface-container-low' }}" aria-current="{{ $activeSection === $section ? 'page' : 'false' }}">
                                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $icon }}</span>{{ $label }}
                            </button>
                        @endforeach
                    </nav>

                    @if($activeSection === 'calendar')
                        <div class="p-4 sm:p-5">
                            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                                <div class="flex items-center gap-2">
                                    <button type="button" wire:click="previousMonth" class="flex h-11 w-11 items-center justify-center rounded-xl border border-outline-variant hover:bg-surface-container-low" aria-label="Bulan sebelumnya"><span class="material-symbols-outlined" aria-hidden="true">chevron_left</span></button>
                                    <h3 class="min-w-40 text-center text-title-lg font-title-lg text-on-surface">{{ $calendarTitle }}</h3>
                                    <button type="button" wire:click="nextMonth" class="flex h-11 w-11 items-center justify-center rounded-xl border border-outline-variant hover:bg-surface-container-low" aria-label="Bulan berikutnya"><span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button>
                                </div>
                                <div class="flex flex-wrap gap-2 text-label-sm">
                                    <span data-testid="calendar-status-legend-badge" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-primary-fixed px-2.5 py-1 text-on-primary-fixed">Masuk</span>
                                    <span data-testid="calendar-status-legend-badge" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-surface-container-high px-2.5 py-1 text-on-surface-variant">Libur</span>
                                    <span data-testid="calendar-status-legend-badge" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-amber-50 px-2.5 py-1 text-amber-700">Belum Dijadwalkan</span>
                                </div>
                            </div>

                            <div wire:loading.flex wire:target="previousMonth,nextMonth,selectCalendarDate,selectEmployee" class="mb-3 items-center gap-2 rounded-lg bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant" role="status">
                                <span class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>Memuat kalender...
                            </div>

                            <div class="hidden md:block">
                                <div class="grid grid-cols-7 border-b border-outline-variant bg-surface-container-low text-center text-label-sm text-on-surface-variant">
                                    @foreach($weekdayLabels as $weekdayLabel)<div class="px-2 py-3">{{ $weekdayLabel }}</div>@endforeach
                                </div>
                                <div class="grid grid-cols-7 gap-1 sm:gap-2">
                                    @foreach($calendarDays as $calendarDay)
                                        @php($resolved = $calendarDay['resolved'])
                                        @php($isSpecial = is_array($resolved) && in_array($resolved['source_type'], ['additional', 'replace', 'day_off'], true))
                                        @php($isGroup = is_array($resolved) && in_array($resolved['source_type'], ['group_schedule', 'group_date_rule'], true))
                                        <button
                                            type="button"
                                            wire:key="calendar-day-{{ $calendarDay['date'] }}"
                                            wire:click="selectCalendarDate('{{ $calendarDay['date'] }}')"
                                            class="min-h-28 rounded-xl border p-2 text-left transition-colors {{ !$calendarDay['in_month'] ? 'border-transparent bg-surface-container-low/50 opacity-40' : ($calendarDay['is_selected'] ? 'border-primary bg-white text-on-surface ring-2 ring-primary/20 shadow-sm' : 'border-outline-variant bg-surface-container-lowest text-on-surface hover:bg-surface-container-low') }}"
                                            aria-label="{{ $calendarDay['date'] }}: {{ $calendarDay['status_label'] }}"
                                            aria-pressed="{{ $calendarDay['is_selected'] ? 'true' : 'false' }}"
                                        >
                                            <span class="flex items-center justify-between">
                                                <span class="flex h-7 w-7 items-center justify-center rounded-full text-label-md {{ $calendarDay['is_selected'] || $calendarDay['is_today'] ? 'bg-primary text-white shadow-sm' : 'text-on-surface' }}">{{ $calendarDay['day'] }}</span>
                                                @if($isSpecial)<span class="h-2.5 w-2.5 rounded-full bg-tertiary" title="Jadwal Khusus"></span>@endif
                                            </span>
                                            <span data-testid="calendar-status-badge" class="mt-2 inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] leading-4 xl:px-2 xl:text-label-sm {{ match($calendarDay['status_key']) { 'working' => 'bg-primary-fixed text-on-primary-fixed', 'unscheduled' => 'bg-amber-50 text-amber-700', default => 'bg-surface-container-high text-on-surface-variant' } }}">{{ $calendarDay['status_label'] }}</span>
                                            <span class="mt-1 block truncate text-[10px] font-bold {{ $isSpecial ? 'text-tertiary' : ($isGroup ? 'text-primary' : 'text-on-surface-variant') }}">{{ $calendarDay['source_label'] }}</span>
                                            @if($calendarDay['shift'])
                                                <span class="mt-1.5 block truncate text-label-md text-on-surface">{{ $calendarDay['shift']->code }} · {{ $calendarDay['shift']->name }}</span>
                                                <span class="block text-body-sm text-on-surface-variant">{{ $resolved['scheduled_start_at']->format('H:i') }}–{{ $resolved['scheduled_end_at']->format('H:i') }} @if($calendarDay['shift']->ends_next_day)<span class="font-label-md text-primary">Lintas Hari</span>@endif</span>
                                            @elseif(is_array($resolved) && $resolved['is_working_day'])
                                                <span class="mt-1.5 block text-body-sm text-on-surface-variant">{{ $resolved['scheduled_start_at']->format('H:i') }}–{{ $resolved['scheduled_end_at']->format('H:i') }} @if(!$resolved['scheduled_start_at']->isSameDay($resolved['scheduled_end_at']))<span class="font-label-md text-primary">Lintas Hari</span>@endif</span>
                                            @endif
                                        </button>
                                    @endforeach
                                </div>
                            </div>

                            <div class="space-y-2 md:hidden">
                                @foreach($calendarDays->where('in_month', true) as $calendarDay)
                                    @php($resolved = $calendarDay['resolved'])
                                    @php($isSpecial = is_array($resolved) && in_array($resolved['source_type'], ['additional', 'replace', 'day_off'], true))
                                    <button type="button" wire:key="agenda-day-{{ $calendarDay['date'] }}" wire:click="selectCalendarDate('{{ $calendarDay['date'] }}')" class="flex min-h-14 w-full items-center gap-3 rounded-xl border p-3 text-left {{ $calendarDay['is_selected'] ? 'border-primary bg-white text-on-surface ring-1 ring-primary/20 shadow-sm' : 'border-outline-variant bg-surface-container-lowest text-on-surface' }}">
                                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $calendarDay['is_selected'] || $calendarDay['is_today'] ? 'bg-primary text-white shadow-sm' : 'bg-surface-container-high text-on-surface' }}">{{ $calendarDay['day'] }}</span>
                                        <span class="min-w-0 flex-1"><span data-testid="agenda-status-badge" class="inline-flex items-center whitespace-nowrap font-label-lg {{ $calendarDay['status_key'] === 'unscheduled' ? 'text-amber-700' : ($isSpecial ? 'text-tertiary' : 'text-on-surface') }}">{{ $calendarDay['status_label'] }}</span><span class="block truncate text-body-sm text-on-surface-variant">{{ $calendarDay['source_label'] }}</span></span>
                                        <span class="material-symbols-outlined text-on-surface-variant" aria-hidden="true">chevron_right</span>
                                    </button>
                                @endforeach
                            </div>

                            @if($selectedPreview)
                                @php($selectedShift = $selectedPreview['work_shift_id'] ? $calendarShifts->get($selectedPreview['work_shift_id']) : null)
                                @php($selectedUnit = $selectedPreview['school_unit_id'] ? $calendarUnits->get($selectedPreview['school_unit_id']) : null)
                                @php($isExceptionSource = in_array($selectedPreview['source_type'], ['additional', 'replace', 'day_off'], true))
                                @php($isGroupSource = in_array($selectedPreview['source_type'], ['group_schedule', 'group_date_rule'], true))
                                @php($selectedCalendarDay = $calendarDays->firstWhere('date', $selectedDate))
                                @php($effectiveStatus = $selectedCalendarDay['status_label'] ?? 'Belum Dijadwalkan')
                                @php($effectiveStatusKey = $selectedCalendarDay['status_key'] ?? 'unscheduled')
                                @php($sourceLabel = $selectedCalendarDay['source_label'] ?? 'Belum Dijadwalkan')
                                @php($resolvedGroupMatches = $selectedAttendanceGroup && ($selectedPreview['attendance_group_id'] ?? null) === $selectedAttendanceGroup->id)
                                @if($isGroupSource && $resolvedGroupMatches)
                                    @php($sourceLabel .= ' · '.$selectedAttendanceGroup->name)
                                @endif
                                <section class="mt-5 rounded-xl border border-outline-variant bg-surface-container-low p-4" aria-labelledby="selected-date-title" data-testid="compact-date-detail">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-start justify-between gap-3">
                                            <div><p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Tanggal terpilih</p><h3 id="selected-date-title" class="mt-1 text-title-lg font-title-lg text-on-surface">{{ Carbon\CarbonImmutable::parse($selectedDate)->translatedFormat('l, d F Y') }}</h3></div>
                                            <span data-testid="selected-date-status-badge" class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-3 py-1 text-label-md {{ match($effectiveStatusKey) { 'working' => 'bg-primary-fixed text-on-primary-fixed', 'unscheduled' => 'bg-amber-50 text-amber-700', default => 'bg-surface-container-high text-on-surface-variant' } }}">{{ $effectiveStatus }}</span>
                                        </div>
                                        <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                            <div><dt class="text-label-sm text-on-surface-variant">SUMBER JADWAL</dt><dd class="mt-1"><span class="inline-flex rounded-full px-2.5 py-1 text-label-sm {{ $selectedPreview['source_type'] === 'none' ? 'bg-amber-50 text-amber-700' : ($isExceptionSource ? 'bg-tertiary-fixed text-on-tertiary-fixed' : ($isGroupSource ? 'bg-secondary-container text-on-secondary-container' : 'bg-surface-container-high text-on-surface-variant')) }}">{{ $sourceLabel }}</span></dd></div>
                                            @if($selectedPreview['is_working_day'])
                                                <div><dt class="text-label-sm text-on-surface-variant">JAM KERJA</dt><dd class="mt-1 font-label-md text-on-surface">{{ $selectedPreview['scheduled_start_at']->format('H:i') }}–{{ $selectedPreview['scheduled_end_at']->format('H:i') }}{{ !$selectedPreview['scheduled_start_at']->isSameDay($selectedPreview['scheduled_end_at']) ? ' · Lintas Hari' : '' }}</dd></div>
                                                <div><dt class="text-label-sm text-on-surface-variant">SHIFT</dt><dd class="mt-1 font-label-md text-on-surface">{{ $selectedShift?->name ?? 'Jam khusus' }}</dd></div>
                                                @if($selectedUnit)<div><dt class="text-label-sm text-on-surface-variant">UNIT</dt><dd class="mt-1 font-label-md text-on-surface">{{ $selectedUnit->displayLabel() }}</dd></div>@endif
                                            @endif
                                        </dl>
                                        @if($isExceptionSource)
                                            <p class="mt-3 text-body-sm text-on-surface-variant">Jadwal khusus ini hanya berlaku untuk {{ $selectedEmployee->name }}.</p>
                                        @endif
                                    </div>

                                    <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-outline-variant pt-4">
                                            @if(Carbon\CarbonImmutable::parse($selectedDate)->lt(Carbon\CarbonImmutable::today(config('app.timezone'))))
                                                <p class="w-full text-body-sm text-on-surface-variant">Jadwal historis hanya dapat dilihat.</p>
                                            @elseif($selectedPreview['source_type'] === 'none')
                                                <p class="w-full text-body-sm text-on-surface-variant">Atur Jadwal Rutin terlebih dahulu sebelum membuat Jadwal Khusus.</p>
                                                <button type="button" wire:click="openWeeklyEditor" class="min-h-11 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary">Atur Jadwal Rutin</button>
                                            @elseif($isExceptionSource)
                                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="editException({{ $selectedPreview['source_id'] }})" wire:loading.attr="disabled" wire:target="editException({{ $selectedPreview['source_id'] }})" aria-label="Edit Jadwal Khusus" title="Edit Jadwal Khusus" class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-secondary-container px-4 py-2.5 text-label-lg text-on-secondary-container disabled:opacity-60"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">edit</span>Edit Jadwal Khusus</button>
                                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="requestVoidException({{ $selectedPreview['source_id'] }})" wire:loading.attr="disabled" wire:target="requestVoidException({{ $selectedPreview['source_id'] }})" aria-label="Batalkan Jadwal Khusus" title="Batalkan Jadwal Khusus" class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-error px-4 py-2.5 text-label-lg text-error hover:bg-error-container disabled:opacity-60"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">event_busy</span>Batalkan</button>
                                            @elseif($selectedPreview['is_working_day'])
                                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openExceptionEditor('replace')" class="min-h-11 rounded-xl bg-secondary-container px-4 py-2.5 text-label-lg text-on-secondary-container">Ganti Shift</button>
                                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openExceptionEditor('day_off')" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2.5 text-label-lg text-on-surface">Libur Khusus</button>
                                            @else
                                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openExceptionEditor('additional')" class="min-h-11 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary">Masuk Khusus</button>
                                            @endif
                                            @if($isGroupSource)
                                                <a href="{{ route($selectedPreview['source_type'] === 'group_date_rule' ? 'attendance-group-calendar.index' : 'attendance-group-work-schedules.index') }}" class="inline-flex min-h-11 items-center rounded-xl border border-outline-variant px-4 py-2.5 text-label-lg text-on-surface">Lihat Kelompok</a>
                                            @endif
                                    </div>
                                    @error('selectedDate') <p class="mt-3 text-body-sm text-error" role="alert">{{ $message }}</p> @enderror
                                </section>
                            @endif
                        </div>
                    @endif

                    @if($activeSection === 'routine')
                        <div class="space-y-5 p-4 sm:p-5">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h3 class="text-title-lg font-title-lg text-on-surface">Jadwal Rutin</h3>
                                    <p class="mt-1 text-body-sm text-on-surface-variant">Pola kerja Senin sampai Minggu yang berlaku pada suatu periode.</p>
                                </div>
                                <button
                                    type="button"
                                    x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                    wire:click="openWeeklyEditor"
                                    wire:loading.attr="disabled"
                                    wire:target="openWeeklyEditor"
                                    class="inline-flex min-h-11 w-fit items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary disabled:opacity-60"
                                >
                                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add</span>
                                    <span wire:loading.remove wire:target="openWeeklyEditor">Atur Jadwal Rutin</span>
                                    <span wire:loading wire:target="openWeeklyEditor">Membuka...</span>
                                </button>
                            </div>

                            @error('managedRevision')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror

                            @if($routineRevisions->isNotEmpty())
                                <div class="grid gap-4 xl:grid-cols-2">
                                    @foreach($routineRevisions as $revision)
                                        <article wire:key="routine-revision-{{ $revision['revision_key'] }}" data-testid="routine-card" class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                                            <div class="flex flex-wrap items-start justify-between gap-3">
                                                <div class="min-w-0 flex-1">
                                                    <p class="text-label-sm uppercase tracking-wide text-on-surface-variant">Mulai {{ $revision['start_label'] }}</p>
                                                    <h4 class="mt-1 break-words text-title-lg font-title-lg text-on-surface">{{ $revision['period'] }}</h4>
                                                    <p class="mt-0.5 text-body-sm text-on-surface-variant">{{ $revision['end_label'] }}</p>
                                                </div>
                                                <span class="shrink-0 whitespace-nowrap rounded-full px-3 py-1 text-label-sm {{ $revision['status_badge_class'] }}">{{ $revision['status'] }}</span>
                                            </div>

                                            <div class="mt-4 grid gap-2 sm:grid-cols-2">
                                                @foreach($revision['day_groups'] as $group)
                                                    <div class="min-w-0 rounded-lg border border-outline-variant bg-surface-container-low p-3">
                                                        <p class="font-label-md text-on-surface">{{ $group['label'] }}</p>
                                                        <p class="mt-1 break-words text-body-sm {{ $group['is_working_day'] ? 'text-on-surface' : 'text-on-surface-variant' }}">{{ $group['detail'] }}</p>
                                                        <p class="mt-0.5 break-words text-body-sm text-on-surface-variant">{{ $group['hint'] }}</p>
                                                    </div>
                                                @endforeach
                                            </div>

                                            <div class="mt-4 flex flex-col gap-3 border-t border-outline-variant pt-4 sm:flex-row sm:items-end sm:justify-between">
                                                <div class="min-w-0 space-y-1">
                                                    <p class="break-words text-body-sm text-on-surface-variant"><span class="font-label-md text-on-surface">Alasan:</span> {{ $revision['reason'] }}</p>
                                                    <p class="break-words text-body-sm text-on-surface-variant">Dibuat oleh {{ $revision['creator_label'] }}</p>
                                                    @if($revision['cancellation_reason'])
                                                        <p class="break-words text-body-sm text-on-surface-variant"><span class="font-label-md text-on-surface">Keterangan:</span> {{ $revision['cancellation_reason'] }}</p>
                                                    @endif
                                                </div>
                                                <div class="flex shrink-0 items-center gap-2" data-testid="routine-actions">
                                                    @if($revision['can_edit'])
                                                        <button
                                                            type="button"
                                                            x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                                            wire:click="editRevision('{{ $revision['revision_key'] }}')"
                                                            wire:loading.attr="disabled"
                                                            wire:target="editRevision('{{ $revision['revision_key'] }}')"
                                                            data-testid="routine-action-edit"
                                                            aria-label="Edit jadwal {{ $revision['period'] }}"
                                                            title="Edit Jadwal"
                                                            class="flex size-11 items-center justify-center rounded-xl border border-outline-variant text-on-surface hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            <span class="material-symbols-outlined text-[20px]" wire:loading.remove wire:target="editRevision('{{ $revision['revision_key'] }}')" aria-hidden="true">edit</span>
                                                            <span class="material-symbols-outlined animate-spin text-[20px]" wire:loading wire:target="editRevision('{{ $revision['revision_key'] }}')" aria-hidden="true">progress_activity</span>
                                                        </button>
                                                    @endif
                                                    @if($revision['can_end'])
                                                        <button
                                                            type="button"
                                                            x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                                            wire:click="openEndEditor('{{ $revision['revision_key'] }}')"
                                                            wire:loading.attr="disabled"
                                                            wire:target="openEndEditor('{{ $revision['revision_key'] }}')"
                                                            data-testid="routine-action-end"
                                                            aria-label="Akhiri jadwal {{ $revision['period'] }}"
                                                            title="Akhiri Jadwal"
                                                            class="flex size-11 items-center justify-center rounded-xl border border-outline-variant text-on-surface hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            <span class="material-symbols-outlined text-[20px]" wire:loading.remove wire:target="openEndEditor('{{ $revision['revision_key'] }}')" aria-hidden="true">event_busy</span>
                                                            <span class="material-symbols-outlined animate-spin text-[20px]" wire:loading wire:target="openEndEditor('{{ $revision['revision_key'] }}')" aria-hidden="true">progress_activity</span>
                                                        </button>
                                                    @endif
                                                    @if($revision['can_cancel'])
                                                        <button
                                                            type="button"
                                                            x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                                            wire:click="openCancelEditor('{{ $revision['revision_key'] }}')"
                                                            wire:loading.attr="disabled"
                                                            wire:target="openCancelEditor('{{ $revision['revision_key'] }}')"
                                                            data-testid="routine-action-cancel"
                                                            aria-label="Hapus jadwal {{ $revision['period'] }}"
                                                            title="Hapus Jadwal"
                                                            class="flex size-11 items-center justify-center rounded-xl border border-error text-error hover:bg-error-container disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            <span class="material-symbols-outlined text-[20px]" wire:loading.remove wire:target="openCancelEditor('{{ $revision['revision_key'] }}')" aria-hidden="true">delete</span>
                                                            <span class="material-symbols-outlined animate-spin text-[20px]" wire:loading wire:target="openCancelEditor('{{ $revision['revision_key'] }}')" aria-hidden="true">progress_activity</span>
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>
                                        </article>
                                    @endforeach
                                </div>
                            @else
                                <div class="rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest p-8 text-center text-on-surface-variant">
                                    <span class="material-symbols-outlined text-4xl text-primary" aria-hidden="true">calendar_month</span>
                                    <p class="mt-3 text-body-md">Belum ada Jadwal Rutin. Gunakan “Atur Jadwal Rutin” untuk membuat pola kerja tujuh hari.</p>
                                </div>
                            @endif
                        </div>
                    @endif

                    @if($activeSection === 'special')
                        <div class="space-y-5 p-4 sm:p-5">
                            <div><h3 class="text-title-lg font-title-lg text-on-surface">Jadwal Individu</h3><p class="text-body-sm text-on-surface-variant">Perubahan untuk satu tanggal, seperti Jadwal Tambahan, Ganti Shift, atau Libur Khusus.</p></div>
                            <div class="rounded-xl border border-dashed border-outline-variant p-8 text-center"><p class="text-body-md text-on-surface-variant">Pilih tanggal pada tab Kalender, lalu gunakan tindakan pada panel detail tanggal.</p><button type="button" wire:click="setActiveSection('calendar')" class="mt-4 min-h-11 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary">Pilih Tanggal di Kalender</button></div>
                        </div>
                    @endif

                    @if($activeSection === 'history')
                        <div class="space-y-6 p-4 sm:p-5">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><h3 class="text-title-lg font-title-lg text-on-surface">Riwayat Perubahan</h3><p class="text-body-sm text-on-surface-variant">Menampilkan maksimal 10 perubahan Jadwal Rutin terbaru dan 50 Jadwal Khusus pada bulan terpilih.</p></div><label class="text-label-sm text-on-surface-variant">BULAN JADWAL KHUSUS<input type="month" wire:model.live="historyMonth" class="mt-1 block rounded-lg border-outline-variant"></label></div>

                            <section><h4 class="text-title-md font-title-md text-on-surface">Perubahan Jadwal Rutin</h4><div class="mt-3 space-y-3">
                                @forelse($scheduleHistory->groupBy('revision_key') as $revisionKey => $rows)
                                    @php($first = $rows->first())
                                    @php($revisionStatus = $first->cancelled_at ? 'Dibatalkan' : ($first->effective_until && $first->effective_until->lte(Carbon\CarbonImmutable::parse($selectedDate)) ? 'Berakhir' : ($first->effective_from->gt(Carbon\CarbonImmutable::parse($selectedDate)) ? 'Akan Datang' : 'Aktif')))
                                    <details class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4"><summary class="cursor-pointer list-none"><div class="flex flex-wrap items-center justify-between gap-2"><span class="font-label-lg text-on-surface">{{ $first->effective_from->format('d-m-Y') }} — {{ $first->effective_until?->format('d-m-Y') ?? 'seterusnya' }}</span><span class="rounded-full bg-surface-container-high px-2.5 py-1 text-label-sm">{{ $revisionStatus }}</span></div><p class="mt-1 text-body-sm text-on-surface-variant">{{ $first->change_reason }} · {{ $first->createdBy?->name ?? 'Sistem' }} · {{ $first->created_at->format('d-m-Y H:i') }}</p></summary><div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">@foreach($rows->sortBy('weekday') as $row)<div class="rounded-lg bg-surface-container-low p-3"><p class="font-label-md">{{ $weekdayLabels[$row->weekday] }}</p><p class="text-body-sm text-on-surface-variant">{{ $row->is_working_day ? ($row->workShift?->name ?? 'Shift tidak tersedia') : 'Libur Reguler' }}</p></div>@endforeach</div></details>
                                @empty<p class="rounded-xl border border-dashed border-outline-variant p-8 text-center text-on-surface-variant">Belum ada Perubahan Jadwal.</p>@endforelse
                            </div></section>

                            <section><h4 class="text-title-md font-title-md text-on-surface">Riwayat Jadwal Khusus</h4><div class="mt-3 space-y-2">
                                @forelse($exceptionHistory as $exception)
                                    <article class="flex flex-col gap-3 rounded-xl border border-outline-variant p-4 sm:flex-row sm:items-center sm:justify-between"><div><p class="font-label-lg text-on-surface">{{ $exception->work_date->format('d-m-Y') }} · {{ match($exception->exception_type->value) { 'additional' => 'Jadwal Tambahan', 'replace' => 'Ganti Shift', 'day_off' => 'Libur Khusus' } }}</p><p class="mt-1 text-body-sm text-on-surface-variant">{{ $exception->reason }} · {{ $exception->createdBy?->name ?? 'Sistem' }} · {{ $exception->created_at->format('d-m-Y H:i') }}</p></div><span class="w-fit rounded-full px-2.5 py-1 text-label-sm {{ $exception->voided_at ? 'bg-surface-container-high text-on-surface-variant' : 'bg-primary-fixed text-on-primary-fixed' }}">{{ $exception->voided_at ? 'Dibatalkan' : 'Aktif' }}</span></article>
                                @empty<p class="rounded-xl border border-dashed border-outline-variant p-8 text-center text-on-surface-variant">Tidak ada Jadwal Khusus pada bulan ini.</p>@endforelse
                            </div></section>
                        </div>
                    @endif
                </section>
            @endif
        </main>
    </div>

    @if($scheduleModalMode !== 'none')
        <div
            class="fixed inset-0 z-[9999] overflow-y-auto bg-inverse-surface/60 p-0 backdrop-blur-sm sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="schedule-modal-title"
            data-testid="schedule-modal"
            wire:click.self="closeScheduleModal"
            x-data="{
                focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex=\'-1\'])')] },
                trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } }
            }"
            x-init="$nextTick(() => $refs.close.focus())"
            @keydown.escape.window="$wire.closeScheduleModal()"
            @keydown.tab="trap($event)"
        >
            <div class="flex min-h-full items-center justify-center" wire:click.self="closeScheduleModal">
                <div
                    x-ref="dialog"
                    wire:key="schedule-modal-{{ $scheduleModalMode }}"
                    class="flex h-[100dvh] max-h-[100dvh] w-full flex-col overflow-hidden border-outline-variant bg-surface-container-lowest shadow-2xl sm:h-auto sm:max-h-[calc(100dvh-2rem)] sm:rounded-2xl sm:border {{ $scheduleModalWide ? 'sm:max-w-6xl' : 'sm:max-w-3xl' }}"
                >
                    <div class="flex shrink-0 items-start justify-between gap-3 border-b border-outline-variant px-4 py-4 sm:px-5">
                        <div class="min-w-0">
                            <h2 id="schedule-modal-title" class="text-headline-sm text-on-surface">{{ $scheduleModalTitle }}</h2>
                            <p class="mt-1 break-words text-body-sm text-on-surface-variant">{{ $scheduleModalSubtitle }}</p>
                        </div>
                        <button x-ref="close" type="button" wire:click="closeScheduleModal" class="flex size-11 shrink-0 items-center justify-center rounded-xl border border-outline-variant text-on-surface hover:bg-surface-container-low" aria-label="Tutup dialog jadwal" title="Tutup">
                            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span>
                        </button>
                    </div>

                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto overflow-x-hidden p-4 sm:p-5" data-testid="schedule-modal-body">
                        @if($scheduleModalMode === 'exception-form')
                            @php($modalResolved = $selectedPreview)
                            @php($modalSource = match($modalResolved['source_type'] ?? 'none') { 'group_date_rule' => 'Kalender Bersama'.($selectedAttendanceGroup ? ' ('.$selectedAttendanceGroup->name.')' : ''), 'group_schedule' => 'Jadwal Kelompok'.($selectedAttendanceGroup ? ' ('.$selectedAttendanceGroup->name.')' : ''), 'weekly_schedule' => 'Jadwal Rutin Individual', 'additional', 'replace', 'day_off' => 'Jadwal Khusus Perorangan', default => 'Belum ada sumber jadwal' })
                            @php($selectedExceptionShift = $exceptionShiftId === '' ? null : $activeShifts->firstWhere('id', (int) $exceptionShiftId))
                            <div class="rounded-xl border border-outline-variant bg-surface-container-low p-4">
                                <dl class="grid gap-3 sm:grid-cols-2">
                                    <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $selectedEmployee->name }} ({{ $selectedEmployee->employee_number }})</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">TANGGAL</dt><dd class="mt-1 font-label-lg text-on-surface">{{ Carbon\CarbonImmutable::parse($exceptionDate)->translatedFormat('l, d F Y') }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">STATUS EFEKTIF</dt><dd class="mt-1 text-body-md text-on-surface">{{ ($modalResolved['is_working_day'] ?? false) ? 'Hari kerja' : 'Hari libur' }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">SUMBER JADWAL</dt><dd class="mt-1 text-body-md text-on-surface">{{ $modalSource }}</dd></div>
                                </dl>
                                <p class="mt-3 rounded-lg bg-primary-fixed px-3 py-2.5 text-body-sm text-on-primary-fixed">Perubahan ini hanya berlaku untuk {{ $selectedEmployee->name }} dan tidak mengubah jadwal pegawai lain.</p>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <label class="text-label-md text-on-surface">Tanggal Kerja<input type="date" wire:model="exceptionDate" disabled class="mt-1 w-full rounded-lg border-outline-variant bg-surface-container-low">@error('exceptionDate')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror @error('work_date')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                <label class="text-label-md text-on-surface">Jenis Perubahan<select wire:model.live="exceptionType" class="mt-1 w-full rounded-lg border-outline-variant">@foreach($exceptionTypes as $value => $label)<option value="{{ $value }}">{{ $value === 'additional' ? 'Masuk Khusus' : $label }}</option>@endforeach</select>@error('exception_type')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <label class="text-label-md text-on-surface">Unit Bertugas<select wire:model.live="exceptionUnitId" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Unit</option>@foreach($schoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select>@error('exceptionUnitId')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror @error('school_unit_id')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                @if($exceptionType !== 'day_off' && !$exceptionUsesCustomTime)
                                    <label class="text-label-md text-on-surface">Shift Kerja<select wire:model.live="exceptionShiftId" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Pilih shift</option>@foreach($exceptionShifts as $shift)<option value="{{ $shift->id }}">{{ $shift->code }} · {{ $shift->name }} · {{ substr($shift->start_time,0,5) }}–{{ substr($shift->end_time,0,5) }}{{ $shift->ends_next_day ? ' · Lintas Hari' : '' }}{{ $shift->schoolUnit ? ' ['.$shift->schoolUnit->displayLabel().']' : ' [Semua Unit]' }}</option>@endforeach</select>@error('exceptionShiftId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('work_shift_id')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                                @endif
                            </div>

                            @if($exceptionType !== 'day_off')
                                @if($selectedExceptionShift && !$exceptionUsesCustomTime)
                                    <p class="rounded-lg bg-surface-container-low px-3 py-2.5 text-body-sm text-on-surface-variant">Jam aktual: <span class="font-label-md text-on-surface">{{ substr($selectedExceptionShift->start_time, 0, 5) }}–{{ substr($selectedExceptionShift->end_time, 0, 5) }}{{ $selectedExceptionShift->ends_next_day ? ' · Lintas Hari' : '' }}</span></p>
                                @endif
                                <label class="flex min-h-11 items-center gap-3 rounded-lg bg-surface-container-low px-4 py-2"><input type="checkbox" wire:model.live="exceptionUsesCustomTime" class="rounded border-outline-variant text-primary"><span class="text-body-md">Gunakan jam khusus untuk tanggal ini</span></label>
                                @if($exceptionUsesCustomTime)
                                    <div class="grid gap-4 sm:grid-cols-2"><label class="text-label-md">Jam Masuk<input type="time" wire:model="exceptionStartTime" class="mt-1 w-full rounded-lg border-outline-variant">@error('exceptionStartTime')<p class="text-body-sm text-error">{{ $message }}</p>@enderror</label><label class="text-label-md">Jam Pulang<input type="time" wire:model="exceptionEndTime" class="mt-1 w-full rounded-lg border-outline-variant">@error('exceptionEndTime')<p class="text-body-sm text-error">{{ $message }}</p>@enderror</label></div>
                                    <label class="flex min-h-11 items-center gap-3"><input type="checkbox" wire:model="exceptionEndsNextDay" class="rounded border-outline-variant text-primary"><span>Lintas Hari</span></label>
                                @endif
                            @endif

                            <label class="block text-label-md text-on-surface">Alasan<textarea wire:model="exceptionReason" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant"></textarea>@error('exceptionReason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('reason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                            @error('confirmation')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                        @elseif($scheduleModalMode === 'void-form')
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee'] }}</dd></div>
                                <div><dt class="text-label-sm text-on-surface-variant">TANGGAL</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div>
                            </dl>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-surface-container-low p-3"><p class="text-label-sm text-on-surface-variant">JADWAL YANG DIBATALKAN</p><p class="mt-1 break-words text-body-sm text-on-surface">{{ $confirmationSummary['before'] }}</p></div>
                                <div class="rounded-xl bg-primary-fixed p-3 text-on-primary-fixed"><p class="text-label-sm">SETELAH PEMBATALAN</p><p class="mt-1 break-words text-body-sm">{{ $confirmationSummary['after'] }}</p></div>
                            </div>
                            <label class="block text-label-md text-on-surface">Alasan Pembatalan<textarea wire:model.live.debounce.300ms="voidReason" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant"></textarea>@error('voidReason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @error('reason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                        @elseif($scheduleModalMode === 'weekly-form')
                            <div class="grid gap-4 lg:grid-cols-3">
                                <label class="min-w-0 text-label-md text-on-surface">Mulai Berlaku<input type="date" wire:model.live.blur="effectiveFrom" class="mt-1 w-full rounded-lg border-outline-variant">@error('effectiveFrom')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror @error('effective_from')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                <label class="min-w-0 text-label-md text-on-surface">Berakhir Berlaku <span class="text-on-surface-variant">(opsional)</span><input type="date" wire:model.live.blur="effectiveUntil" class="mt-1 w-full rounded-lg border-outline-variant">@error('effectiveUntil')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror @error('effective_until')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                <label class="min-w-0 text-label-md text-on-surface">Alasan Perubahan<input wire:model="weeklyReason" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant">@error('weeklyReason')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                            </div>

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" data-testid="weekly-day-grid">
                                @foreach($weeklyDays as $index => $day)
                                    @php($dayShifts = $activeShifts->filter(fn($shift) => $shift->school_unit_id === null || ($day['school_unit_id'] !== '' && $shift->school_unit_id === (int) $day['school_unit_id'])))
                                    <article wire:key="weekly-day-{{ $day['weekday'] }}" class="min-w-0 rounded-xl border border-outline-variant bg-surface-container-low p-3 {{ $day['is_working_day'] ? '' : 'opacity-80' }}">
                                        <div class="flex items-center justify-between gap-2">
                                            <h3 class="text-title-md font-title-md text-on-surface">{{ $weekdayLabels[$day['weekday']] }}</h3>
                                            <label class="inline-flex cursor-pointer items-center gap-2 text-label-md"><input type="checkbox" wire:model.live="weeklyDays.{{ $index }}.is_working_day" class="rounded border-outline-variant text-primary focus:ring-primary"><span>{{ $day['is_working_day'] ? 'Hari Kerja' : 'Libur' }}</span></label>
                                        </div>
                                        <label class="mt-3 block min-w-0 text-label-sm text-on-surface-variant">UNIT BERTUGAS<select wire:key="weekly-unit-select-{{ $day['weekday'] }}-{{ $day['school_unit_id'] === '' ? 'global' : $day['school_unit_id'] }}" data-testid="weekly-unit-{{ $day['weekday'] }}" wire:model.live="weeklyDays.{{ $index }}.school_unit_id" @disabled(!$day['is_working_day']) class="mt-1 w-full min-w-0 rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="" @selected($day['school_unit_id'] === '')>Semua Unit</option>@foreach($weeklyUnits as $unit)<option value="{{ $unit->id }}" @selected((string) $day['school_unit_id'] === (string) $unit->id)>{{ $unit->displayLabel() }}</option>@endforeach</select></label>
                                        @error("weeklyDays.$index.school_unit_id")<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror

                                        <label class="mt-3 block min-w-0 text-label-sm text-on-surface-variant">SHIFT KERJA<select wire:key="weekly-shift-select-{{ $day['weekday'] }}-{{ $day['school_unit_id'] === '' ? 'global' : $day['school_unit_id'] }}-{{ $day['work_shift_id'] === '' ? 'empty' : $day['work_shift_id'] }}" data-testid="weekly-shift-{{ $day['weekday'] }}" wire:model="weeklyDays.{{ $index }}.work_shift_id" @disabled(!$day['is_working_day']) class="mt-1 w-full min-w-0 rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="" @selected($day['work_shift_id'] === '')>Pilih shift</option>@foreach($dayShifts as $shift)<option value="{{ $shift->id }}" @selected((string) $day['work_shift_id'] === (string) $shift->id)>{{ $shift->code }} · {{ $shift->name }} · {{ substr($shift->start_time, 0, 5) }}–{{ substr($shift->end_time, 0, 5) }}{{ $shift->ends_next_day ? ' · Lintas Hari' : '' }}{{ $shift->schoolUnit ? ' ['.$shift->schoolUnit->displayLabel().']' : ' [Semua Unit]' }}</option>@endforeach</select></label>
                                        @error("weeklyDays.$index.work_shift_id")<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror

                                        @if(!$day['is_working_day'])
                                            <p class="mt-2 text-body-sm text-on-surface-variant">Unit dan shift tidak diterapkan karena hari ini Libur.</p>
                                        @elseif($day['school_unit_id'] === '')
                                            <p class="mt-2 text-body-sm text-on-surface-variant">Pilih unit terlebih dahulu untuk melihat shift unit yang tersedia. Shift global tetap dapat dipilih.</p>
                                        @endif
                                        @if($day['is_working_day'] && $dayShifts->isEmpty())
                                            <p class="mt-2 rounded-lg bg-surface-container-lowest px-3 py-2 text-body-sm text-on-surface-variant">Tidak ada Shift Kerja yang kompatibel untuk Unit Bertugas ini.</p>
                                        @endif
                                        @if(isset($weeklyDayNotices[$index]))
                                            <p class="mt-2 rounded-lg bg-tertiary-fixed px-3 py-2 text-body-sm text-on-tertiary-fixed" role="status">{{ $weeklyDayNotices[$index] }}</p>
                                        @endif

                                        <button type="button" wire:click="copyWeeklyDayToWorkingDays({{ $index }})" wire:loading.attr="disabled" wire:target="copyWeeklyDayToWorkingDays({{ $index }})" @disabled(!$day['is_working_day']) class="mt-3 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-50">
                                            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">content_copy</span>
                                            <span wire:loading.remove wire:target="copyWeeklyDayToWorkingDays({{ $index }})">Salin ke Semua Hari Kerja</span>
                                            <span wire:loading wire:target="copyWeeklyDayToWorkingDays({{ $index }})">Menyalin...</span>
                                        </button>
                                    </article>
                                @endforeach
                            </div>

                            @if($weeklyCopyMessage !== '')
                                <p class="rounded-lg bg-primary-fixed px-4 py-3 text-body-sm text-on-primary-fixed" role="status">{{ $weeklyCopyMessage }}</p>
                            @endif

                            @foreach(['weeklyDays', 'days', 'work_shift_id', 'school_unit_id'] as $errorKey)
                                @error($errorKey)<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                            @endforeach
                        @elseif($scheduleModalMode === 'weekly-confirmation')
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee'] }}</dd></div>
                                <div><dt class="text-label-sm text-on-surface-variant">TANGGAL / PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div>
                            </dl>
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">MULAI BERLAKU</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['effective_from'] }}</dd></div>
                                <div class="rounded-xl bg-surface-container-low p-3"><dt class="text-label-sm text-on-surface-variant">BERAKHIR BERLAKU</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['effective_until'] }}</dd></div>
                            </dl>
                            <section aria-labelledby="weekly-confirmation-details">
                                <h3 id="weekly-confirmation-details" class="text-title-md font-title-md text-on-surface">Rincian Senin–Minggu</h3>
                                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                                    @foreach($confirmationSummary['details'] as $detail)
                                        <article class="min-w-0 rounded-xl border border-outline-variant p-3">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <h4 class="font-label-lg text-on-surface">{{ $detail['day'] }}</h4>
                                                @if($detail['changed'])<span class="shrink-0 rounded-full bg-primary-fixed px-2.5 py-1 text-label-sm text-on-primary-fixed">Berubah</span>@endif
                                            </div>
                                            <div class="mt-2 grid gap-2">
                                                <div class="rounded-lg bg-surface-container-low p-2.5"><p class="text-label-sm text-on-surface-variant">SEBELUM</p><p class="mt-1 break-words text-body-sm text-on-surface">{{ $detail['before'] }}</p></div>
                                                <div class="rounded-lg bg-primary-fixed p-2.5 text-on-primary-fixed"><p class="text-label-sm">SESUDAH</p><p class="mt-1 break-words text-body-sm">{{ $detail['after'] }}</p></div>
                                            </div>
                                        </article>
                                    @endforeach
                                </div>
                            </section>
                            <div class="rounded-xl border border-outline-variant p-3"><p class="text-label-sm text-on-surface-variant">ALASAN</p><p class="mt-1 break-words text-body-md text-on-surface">{{ $confirmationSummary['reason'] }}</p></div>
                        @elseif($scheduleModalMode === 'end-form')
                            @if($managedRevisionDetails)
                                <dl class="grid gap-3 sm:grid-cols-2">
                                    <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $managedRevisionDetails['employee'] }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">JADWAL YANG DIAKHIRI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $managedRevisionDetails['period'] }}</dd></div>
                                </dl>
                                <p class="rounded-lg bg-surface-container-low px-3 py-2.5 text-body-sm text-on-surface-variant">{{ $managedRevisionDetails['pattern'] }}</p>
                                <p class="rounded-lg bg-primary-fixed px-3 py-2.5 text-body-sm text-on-primary-fixed">Jadwal tetap berlaku sampai sehari sebelum tanggal berhenti.</p>
                                <p class="rounded-lg bg-tertiary-fixed px-3 py-2.5 text-body-sm text-on-tertiary-fixed" role="status">{{ $managedRevisionDetails['exception_notice'] }}</p>
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <label class="min-w-0 text-label-md text-on-surface">Berhenti Mulai<input type="date" wire:model="endEffectiveUntil" class="mt-1 w-full rounded-lg border-outline-variant">@error('endEffectiveUntil')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                    <label class="min-w-0 text-label-md text-on-surface">Alasan Pengakhiran<textarea wire:model="endReason" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant"></textarea>@error('endReason')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                                </div>
                            @else
                                <p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">Jadwal yang dipilih tidak tersedia. Silakan muat ulang halaman.</p>
                            @endif
                        @elseif($scheduleModalMode === 'end-confirmation')
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee'] }}</dd></div>
                                <div><dt class="text-label-sm text-on-surface-variant">TANGGAL / PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div>
                            </dl>
                            <p class="rounded-xl bg-primary-fixed px-4 py-3 text-body-md text-on-primary-fixed">Berhenti mulai {{ $confirmationSummary['stop_date'] }}</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-surface-container-low p-3"><p class="text-label-sm text-on-surface-variant">JADWAL SAAT INI</p><p class="mt-1 break-words text-body-sm text-on-surface">{{ $confirmationSummary['before'] }}</p></div>
                                <div class="rounded-xl bg-primary-fixed p-3 text-on-primary-fixed"><p class="text-label-sm">SETELAH TINDAKAN</p><p class="mt-1 break-words text-body-sm">{{ $confirmationSummary['after'] }}</p></div>
                            </div>
                            <p class="rounded-lg bg-tertiary-fixed px-3 py-2.5 text-body-sm text-on-tertiary-fixed">{{ $confirmationSummary['exception_notice'] }}</p>
                            <div class="rounded-xl border border-outline-variant p-3"><p class="text-label-sm text-on-surface-variant">ALASAN</p><p class="mt-1 break-words text-body-md text-on-surface">{{ $confirmationSummary['reason'] }}</p></div>
                        @elseif($scheduleModalMode === 'cancel-form')
                            @if($managedRevisionDetails)
                                <p class="rounded-xl bg-error-container px-4 py-3 text-body-md text-on-error-container">Jadwal ini belum berlaku. Seluruh penetapan jadwal akan dibatalkan. Riwayat tetap disimpan.</p>
                                <dl class="grid gap-3 sm:grid-cols-2">
                                    <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $managedRevisionDetails['employee'] }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $managedRevisionDetails['period'] }}</dd></div>
                                </dl>
                                <p class="rounded-lg bg-surface-container-low px-3 py-2.5 text-body-sm text-on-surface-variant">{{ $managedRevisionDetails['pattern'] }}</p>
                                <p class="rounded-lg bg-tertiary-fixed px-3 py-2.5 text-body-sm text-on-tertiary-fixed" role="status">{{ $managedRevisionDetails['exception_notice'] }}</p>
                                <label class="block min-w-0 text-label-md text-on-surface">Alasan Penghapusan<textarea wire:model="cancelReason" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant"></textarea>@error('cancelReason')<p class="mt-1 text-body-sm text-error" role="alert">{{ $message }}</p>@enderror</label>
                            @else
                                <p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">Jadwal yang dipilih tidak tersedia. Silakan muat ulang halaman.</p>
                            @endif
                        @elseif($scheduleModalMode === 'cancel-confirmation')
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee'] }}</dd></div>
                                <div><dt class="text-label-sm text-on-surface-variant">TANGGAL / PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div>
                            </dl>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-surface-container-low p-3"><p class="text-label-sm text-on-surface-variant">JADWAL SAAT INI</p><p class="mt-1 break-words text-body-sm text-on-surface">{{ $confirmationSummary['before'] }}</p></div>
                                <div class="rounded-xl bg-primary-fixed p-3 text-on-primary-fixed"><p class="text-label-sm">SETELAH TINDAKAN</p><p class="mt-1 break-words text-body-sm">{{ $confirmationSummary['after'] }}</p></div>
                            </div>
                            <p class="rounded-lg bg-tertiary-fixed px-3 py-2.5 text-body-sm text-on-tertiary-fixed">{{ $confirmationSummary['exception_notice'] }}</p>
                            <div class="rounded-xl border border-outline-variant p-3"><p class="text-label-sm text-on-surface-variant">ALASAN PENGHAPUSAN</p><p class="mt-1 break-words text-body-md text-on-surface">{{ $confirmationSummary['reason'] }}</p></div>
                        @else
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div><dt class="text-label-sm text-on-surface-variant">PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee'] }}</dd></div>
                                <div><dt class="text-label-sm text-on-surface-variant">TANGGAL / PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div>
                            </dl>
                            @if($confirmationAction === 'exception')
                                <dl class="grid gap-3 sm:grid-cols-3">
                                    <div><dt class="text-label-sm text-on-surface-variant">JENIS PERUBAHAN</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['change_type'] }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">UNIT BERTUGAS</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['unit'] }}</dd></div>
                                    <div><dt class="text-label-sm text-on-surface-variant">SHIFT KERJA</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['shift'] }}</dd></div>
                                </dl>
                            @endif
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-surface-container-low p-3"><p class="text-label-sm text-on-surface-variant">{{ $confirmationAction === 'void' ? 'JADWAL YANG DIBATALKAN' : 'SEBELUM' }}</p><p class="mt-1 break-words text-body-sm text-on-surface">{{ $confirmationSummary['before'] }}</p></div>
                                <div class="rounded-xl bg-primary-fixed p-3 text-on-primary-fixed"><p class="text-label-sm">{{ $confirmationAction === 'void' ? 'SETELAH PEMBATALAN' : 'SESUDAH' }}</p><p class="mt-1 break-words text-body-sm">{{ $confirmationSummary['after'] }}</p></div>
                            </div>
                            @if(isset($confirmationSummary['impact']))<p class="rounded-lg bg-primary-fixed px-3 py-2.5 text-body-sm text-on-primary-fixed">{{ $confirmationSummary['impact'] }}</p>@endif
                            <div class="rounded-xl border border-outline-variant p-3"><p class="text-label-sm text-on-surface-variant">ALASAN</p><p class="mt-1 break-words text-body-md text-on-surface">{{ $confirmationSummary['reason'] }}</p></div>
                        @endif

                        @error('confirmation')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }} Gunakan kembali tombol simpan atau konfirmasi untuk membuat pratinjau baru.</p>@enderror
                        @if(in_array($scheduleModalMode, ['end-form', 'end-confirmation', 'cancel-form', 'cancel-confirmation'], true))
                            @error('managedRevision')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                        @endif
                    </div>

                    <div class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant bg-surface-container-lowest px-4 py-4 sm:flex-row sm:justify-end sm:px-5">
                        @if($scheduleModalMode === 'exception-form')
                            <button type="button" wire:click="closeExceptionEditor" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewException" wire:loading.attr="disabled" wire:target="previewException" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="previewException">Preview</span><span wire:loading wire:target="previewException">Menyiapkan preview...</span></button>
                        @elseif($scheduleModalMode === 'void-form')
                            <button type="button" wire:click="closeScheduleModal" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewVoidException" wire:loading.attr="disabled" wire:target="previewVoidException" class="min-h-11 rounded-xl bg-error px-5 py-2.5 text-label-lg text-on-error disabled:opacity-60"><span wire:loading.remove wire:target="previewVoidException">Preview Pembatalan</span><span wire:loading wire:target="previewVoidException">Menyiapkan preview...</span></button>
                        @elseif($scheduleModalMode === 'weekly-form')
                            <button type="button" wire:click="closeWeeklyEditor" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewWeekly" wire:loading.attr="disabled" wire:target="previewWeekly" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="previewWeekly">Simpan Jadwal</span><span wire:loading wire:target="previewWeekly">Menyiapkan konfirmasi...</span></button>
                        @elseif($scheduleModalMode === 'weekly-confirmation')
                            <button type="button" wire:click="cancelConfirmation" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="saveWeekly" wire:loading.attr="disabled" wire:target="saveWeekly" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="saveWeekly">Simpan Jadwal</span><span wire:loading wire:target="saveWeekly">Menyimpan...</span></button>
                        @elseif($scheduleModalMode === 'end-form')
                            <button type="button" wire:click="closeEndEditor" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewEnd" wire:loading.attr="disabled" wire:target="previewEnd" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="previewEnd">Akhiri Jadwal</span><span wire:loading wire:target="previewEnd">Menyiapkan konfirmasi...</span></button>
                        @elseif($scheduleModalMode === 'end-confirmation')
                            <button type="button" wire:click="cancelConfirmation" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="confirmEnd" wire:loading.attr="disabled" wire:target="confirmEnd" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="confirmEnd">Akhiri Jadwal</span><span wire:loading wire:target="confirmEnd">Menyimpan...</span></button>
                        @elseif($scheduleModalMode === 'cancel-form')
                            <button type="button" wire:click="closeCancelEditor" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewCancel" wire:loading.attr="disabled" wire:target="previewCancel" class="min-h-11 rounded-xl bg-error px-5 py-2.5 text-label-lg text-on-error disabled:opacity-60"><span wire:loading.remove wire:target="previewCancel">Hapus Jadwal</span><span wire:loading wire:target="previewCancel">Menyiapkan konfirmasi...</span></button>
                        @elseif($scheduleModalMode === 'cancel-confirmation')
                            <button type="button" wire:click="cancelConfirmation" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="confirmCancel" wire:loading.attr="disabled" wire:target="confirmCancel" class="min-h-11 rounded-xl bg-error px-5 py-2.5 text-label-lg text-on-error disabled:opacity-60"><span wire:loading.remove wire:target="confirmCancel">Hapus Jadwal</span><span wire:loading wire:target="confirmCancel">Menyimpan...</span></button>
                        @else
                            <button type="button" wire:click="cancelConfirmation" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg">Batal</button>
                            @if($confirmationAction === 'exception')
                                <button type="button" wire:click="saveException" wire:loading.attr="disabled" wire:target="saveException" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="saveException">Simpan Jadwal</span><span wire:loading wire:target="saveException">Menyimpan...</span></button>
                            @elseif($confirmationAction === 'void')
                                <button type="button" wire:click="confirmVoidException" wire:loading.attr="disabled" wire:target="confirmVoidException" class="min-h-11 rounded-xl bg-error px-5 py-2.5 text-label-lg text-on-error disabled:opacity-60"><span wire:loading.remove wire:target="confirmVoidException">Batalkan Jadwal</span><span wire:loading wire:target="confirmVoidException">Menyimpan...</span></button>
                            @endif
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
