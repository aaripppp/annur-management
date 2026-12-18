<div class="emp-page emp-home" data-employee-chrome="forest" x-data="employeeAttendanceCapture({{ (int) config('attendance.selfie.max_size_bytes') }})">
    @php
        $attendanceSchedule = $attendanceOverview['schedule'] ?? null;
        $attendanceRecord = $attendanceOverview['attendance'] ?? null;
        $attendanceStatus = $attendanceOverview['status'];
        $attendanceAction = $attendanceOverview['action'] ?? null;
        $shiftOptions = $attendanceOverview['shift_options'] ?? [];
        $selectedShiftOption = collect($shiftOptions)->firstWhere('shift_id', $selectedShiftId);
        $selectedShiftSelectable = is_array($selectedShiftOption) && ($selectedShiftOption['selectable'] ?? false) === true;
        $employeeName = trim((string) ($employee->name ?? 'Pegawai'));
        $nameParts = preg_split('/\s+/u', $employeeName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = collect($nameParts)->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
        $initials = $initials !== '' ? $initials : 'A';
        $serverNowRaw = $attendanceOverview['server_now'] ?? null;
        $serverNow = filled($serverNowRaw)
            ? \Illuminate\Support\Carbon::parse($serverNowRaw)->timezone(config('attendance.timezone', config('app.timezone')))
            : null;
        $clockTimezone = (string) config('app.timezone', 'Asia/Jakarta');
        $isDaytime = $serverNow ? (int) $serverNow->format('H') >= 5 && (int) $serverNow->format('H') < 18 : true;
        $metaParts = collect([$employee->position])->filter(fn ($value) => filled($value) && $value !== '-')->values();
        $metaLine = $metaParts->isNotEmpty() ? $metaParts->implode(' • ') : null;
        $statusCode = $attendanceStatus['code'] ?? null;
        $statusTone = match ($statusCode) {
            'checked_out' => 'success',
            'checked_in', 'ready_check_in', 'ready_check_out' => 'active',
            'before_window', 'after_window', 'no_schedule', 'day_off', 'unavailable' => 'muted',
            default => 'muted',
        };
        $statusIsWarning = in_array($statusCode, ['before_window', 'after_window', 'no_schedule', 'day_off', 'unavailable'], true);
        $showActionButton = $attendanceAction && (($attendanceAction === 'check_out') || ($selectedShiftId === null || $selectedShiftSelectable));
        $actionLabel = $attendanceAction === 'check_out' ? 'Absen Pulang' : 'Absen Masuk';
        $scheduleSource = $attendanceSchedule['source'] ?? null;
        $scheduleLabel = match ($scheduleSource) {
            'selected_shift' => 'Shift',
            'regular_schedule' => 'Reguler',
            default => 'Jadwal',
        };
        $primaryUnitName = $primaryAssignment?->schoolUnit?->name;
        $locationLabel = $primaryUnitName;
        $activeUnitCount = $activeAssignments->count();
        $timeLabel = static fn ($value): string => filled($value) ? (string) $value : '--:--';

        $dailyHadiths = collect(config('daily_hadiths', []))
            ->filter(fn ($item) => is_array($item)
                && filled($item['text'] ?? null)
                && filled($item['source'] ?? null))
            ->values();
        $dailyHadith = null;

        if ($dailyHadiths->isNotEmpty()) {
            $anchorDate = \Illuminate\Support\Carbon::create(2026, 1, 1, 0, 0, 0, config('attendance.timezone', config('app.timezone')))->startOfDay();
            $todayDate = \Illuminate\Support\Carbon::now(config('attendance.timezone', config('app.timezone')))->startOfDay();
            $dayIndex = (int) $anchorDate->diffInDays($todayDate, false);
            $hadithIndex = (($dayIndex % $dailyHadiths->count()) + $dailyHadiths->count()) % $dailyHadiths->count();
            $dailyHadith = $dailyHadiths[$hadithIndex];

        $source = (string) ($dailyHadith['source'] ?? '');
        $sourceLabel = trim((string) preg_replace('/\s+no\.?\s+.*$/i', '', $source));
        $sourceLabel = match (true) {
            str_contains(strtolower($source), 'bukhari') && str_contains(strtolower($source), 'muslim') => 'HR. Bukhari dan Muslim',
            $sourceLabel !== '' => $sourceLabel,
            default => $source,
        };
        $dailyHadith['source_label'] = $sourceLabel;
    }
    @endphp

    <section class="emp-home-hero">
        <div class="emp-home-hero__inner">
            <div class="emp-home-hero__top">
                <div class="emp-home-hero__brand">
                    <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur" class="emp-home-hero__logo">
                    <div class="emp-home-hero__brand-text">
                        <div class="emp-home-hero__brand-name">annur<span class="emp-home-hero__brand-dot">.</span></div>
                        <div class="emp-home-hero__brand-sub">EMPLOYEE SPACE</div>
                    </div>
                </div>
                <div class="emp-home-hero__avatar" aria-label="Inisial pegawai">{{ $initials }}</div>
            </div>

            <div class="emp-home-hero__greeting">
                <p class="emp-home-hero__salam">Assalamu'alaikum,</p>
                <h1 class="emp-home-hero__name">{{ $employee->name }}</h1>
                <p class="emp-home-hero__meta">
                    @if($metaLine)
                        <span>{{ $metaLine }}</span>
                    @endif
                    @if($metaLine && $primaryUnitName)
                        <span class="emp-home-hero__meta-sep" aria-hidden="true">•</span>
                    @endif
                    @if($primaryUnitName)
                        <span>{{ $primaryUnitName }}</span>
                    @endif
                </p>
                <div class="emp-home-hero__chips">
                    @if($employee->employee_number)
                        <span class="emp-home-chip">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="14" x="3" y="5" rx="2"/><path d="M3 10h18"/></svg>
                            <span>NIP {{ $employee->employee_number }}</span>
                        </span>
                    @endif
                    @if($activeUnitCount > 0)
                        <span class="emp-home-chip">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18Z"/><path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/><path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"/><path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/></svg>
                            <span>{{ $activeUnitCount }} unit aktif</span>
                        </span>
                    @endif
                </div>
            </div>

            <div
                class="emp-schedule-card"
                x-data="employeeRealtimeClock(@js($serverNowRaw), @js($clockTimezone))"
                x-effect="synchronize($wire.attendanceOverview.server_now)"
            >
                <div class="emp-schedule-card__head">
                    <p class="emp-schedule-card__eyebrow">JADWAL HARI INI</p>
                    <span class="emp-badge emp-badge--on-dark" title="{{ $attendanceSchedule['name'] ?? $scheduleLabel }}">{{ $scheduleLabel }}</span>
                </div>
                <div class="emp-schedule-card__time-row">
                    <div>
                        <p class="emp-schedule-card__clock" aria-label="Waktu server saat ini">
                            <span x-text="`${hours}:${minutes}`">{{ $serverNow?->format('H:i') ?? '--:--' }}</span><span class="emp-schedule-card__seconds" x-text="seconds">{{ $serverNow?->format('s') ?? '--' }}</span>
                        </p>
                        <p class="emp-schedule-card__date" x-text="dateLabel">{{ $serverNow?->translatedFormat('l, d F Y') }}</p>
                    </div>
                    <div class="emp-schedule-card__dayicon" aria-hidden="true">
                        <svg x-show="isDaytime" @if(! $isDaytime) style="display: none" @endif xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                        <svg x-show="!isDaytime" @if($isDaytime) style="display: none" @endif xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                    </div>
                </div>
                <div class="emp-schedule-card__divider"></div>
                <div class="emp-schedule-card__hours">
                    <div class="emp-schedule-card__hour">
                        <span class="emp-schedule-card__hour-label">Masuk</span>
                        <span class="emp-schedule-card__hour-value">{{ $timeLabel($attendanceSchedule['start_label'] ?? null) }}</span>
                    </div>
                    <div class="emp-schedule-card__hour emp-schedule-card__hour--right">
                        <span class="emp-schedule-card__hour-label">Pulang</span>
                        <span class="emp-schedule-card__hour-value">
                            {{ $timeLabel($attendanceSchedule['end_label'] ?? null) }}
                            @if($attendanceSchedule && filled($attendanceSchedule['start_at'] ?? null) && filled($attendanceSchedule['end_at'] ?? null) && \Illuminate\Support\Carbon::parse($attendanceSchedule['end_at'])->isAfter(\Illuminate\Support\Carbon::parse($attendanceSchedule['start_at'])->endOfDay()))
                                <span class="emp-schedule-card__nextday">+1 hari</span>
                            @endif
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    @if($dailyHadith)
        <section class="emp-daily-hadith" aria-label="Hadis hari ini" data-testid="employee-daily-hadith">
            <div class="emp-card emp-daily-hadith__card">
                <div class="emp-daily-hadith__head">
                    <span class="emp-daily-hadith__icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 7v14"/><path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/></svg>
                    </span>
                    <div class="emp-daily-hadith__heading">
                        <p class="emp-daily-hadith__eyebrow">Daily Reminder</p>
                        <p class="emp-daily-hadith__title">One Day, One Hadith</p>
                    </div>
                </div>
                <p class="emp-daily-hadith__text">{{ $dailyHadith['text'] }}</p>
                <div class="emp-daily-hadith__footer">
                    <span class="emp-daily-hadith__source-pill">{{ $dailyHadith['source_label'] ?? $dailyHadith['source'] }}</span>
                    <span class="emp-daily-hadith__reflection">Renungan hari ini</span>
                </div>
                <span class="emp-daily-hadith__quote" aria-hidden="true">“</span>
                <span class="emp-daily-hadith__accent" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120" fill="none">
                        <path d="M118 2C118 66.065 66.065 118 2 118" stroke="currentColor" stroke-width="1.2"/>
                        <path d="M118 34C118 80.3919 80.3919 118 34 118" stroke="currentColor" stroke-width="1"/>
                        <path d="M118 66C118 94.7188 94.7188 118 66 118" stroke="currentColor" stroke-width="0.9"/>
                    </svg>
                </span>
            </div>
        </section>
    @endif

    <section class="emp-attendance-section">
        <div class="emp-attendance-section__head">
            <div>
                <h2 class="emp-section-title">Absensi hari ini</h2>
                <p class="emp-section-subtitle">Konfirmasi kehadiran Anda dengan aman.</p>
            </div>
            <div class="emp-attendance-section__head-actions">
                <span class="emp-badge {{ $statusTone === 'success' ? 'emp-badge--success' : ($statusTone === 'active' ? 'emp-badge--active' : 'emp-badge--neutral') }}">
                    {{ $attendanceStatus['label'] }}
                </span>
                <button
                    type="button"
                    wire:click="refreshAttendanceOverview"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-70 cursor-wait"
                    class="emp-refresh-btn"
                    aria-label="Muat ulang status absensi"
                    title="Muat ulang"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" wire:loading.class="animate-spin" wire:target="refreshAttendanceOverview"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
                </button>
            </div>
        </div>

        @if(($attendanceOverview['expired_attendance'] ?? null) !== null)
            <div class="emp-alert emp-alert--warning" role="status">
                <span class="emp-alert__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                </span>
                <div>
                    <p class="emp-alert__title">Sesi sebelumnya belum check-out</p>
                    <p class="emp-alert__message">Ada sesi absensi yang masih terbuka dan belum ditutup. Hubungi admin bila perlu koreksi.</p>
                </div>
            </div>
        @endif

        @if($attendanceOverview['shift_configuration_notice'] ?? null)
            <div class="emp-alert emp-alert--info" role="status">
                <span class="emp-alert__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                </span>
                <div>
                    <p class="emp-alert__title">Konfigurasi shift perlu perhatian</p>
                    <p class="emp-alert__message">{{ $attendanceOverview['shift_configuration_notice'] }}</p>
                </div>
            </div>
        @endif

        <div class="emp-card emp-attendance-card">
            <div class="emp-attendance-card__grid">
                <div class="emp-attendance-card__col">
                    <div class="emp-attendance-card__iconbox" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" x2="3" y1="12" y2="12"/></svg>
                    </div>
                    <p class="emp-attendance-card__label">Masuk</p>
                    <p class="emp-attendance-card__time">{{ $timeLabel($attendanceRecord['check_in_label'] ?? null) }}</p>
                    <p class="emp-attendance-card__sub">{{ filled($attendanceRecord['check_in_at'] ?? null) ? 'Tercatat' : 'Belum tercatat' }}</p>
                </div>
                <div class="emp-attendance-card__col emp-attendance-card__col--right">
                    <div class="emp-attendance-card__iconbox" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                    </div>
                    <p class="emp-attendance-card__label">Pulang</p>
                    <p class="emp-attendance-card__time">{{ $timeLabel($attendanceRecord['check_out_label'] ?? null) }}</p>
                    <p class="emp-attendance-card__sub">{{ filled($attendanceRecord['check_out_at'] ?? null) ? 'Tercatat' : 'Belum tercatat' }}</p>
                </div>
            </div>

            @if(filled($attendanceSchedule['name'] ?? null) && ($attendanceSchedule['source'] ?? null) === 'selected_shift')
                <div class="emp-attendance-card__shift-note">
                    <span class="emp-badge emp-badge--neutral">Shift: {{ $attendanceSchedule['name'] }}</span>
                </div>
            @endif

            <div class="emp-attendance-card__status">
                <div class="emp-attendance-card__status-row">
                    <span class="emp-attendance-card__status-label">Status</span>
                    <span class="emp-badge {{ $statusTone === 'success' ? 'emp-badge--success' : ($statusTone === 'active' ? 'emp-badge--active' : 'emp-badge--neutral') }}">{{ $attendanceStatus['label'] }}</span>
                </div>
                <p class="emp-attendance-card__status-message">{{ $attendanceStatus['message'] }}</p>
            </div>

            @if($attendanceSchedule)
                <div class="emp-attendance-card__meta">
                    <span class="emp-attendance-card__meta-item">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        <span>Jadwal {{ $timeLabel($attendanceSchedule['start_label'] ?? null) }} – {{ $timeLabel($attendanceSchedule['end_label'] ?? null) }}</span>
                    </span>
                    @if($locationLabel)
                        <span class="emp-attendance-card__meta-item">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/></svg>
                            <span>{{ $locationLabel }}</span>
                        </span>
                    @endif
                </div>
            @endif

            @if(($attendanceOverview['mode'] ?? 'regular') === 'shift' && $attendanceAction === 'check_in')
                <div class="emp-shift-picker" data-testid="employee-shift-picker">
                    <div class="emp-shift-picker__head">
                        <div>
                            <p class="emp-shift-picker__title">Pilih shift</p>
                            <p class="emp-shift-picker__sub">Pilih shift yang akan Anda jalani sebelum check-in.</p>
                        </div>
                        @if($selectedShiftOption && ($selectedShiftOption['ends_next_day'] ?? false))
                            <span class="emp-badge emp-badge--neutral">Lintas hari</span>
                        @endif
                    </div>

                    @if($shiftOptions !== [])
                        <div class="emp-shift-picker__list" data-testid="employee-shift-card-grid">
                            @foreach($shiftOptions as $shiftOption)
                                @php
                                    $shiftId = $shiftOption['shift_id'];
                                    $isSelectedShift = $selectedShiftId === $shiftId;
                                    $isSelectableShift = (bool) ($shiftOption['selectable'] ?? false);
                                    $optionTone = match ($shiftOption['status']['code'] ?? '') {
                                        'available' => 'available',
                                        'already_recorded', 'expired' => 'muted',
                                        default => 'warn',
                                    };
                                @endphp
                                <button
                                    type="button"
                                    wire:key="selected-shift-{{ $shiftId }}"
                                    wire:click="selectShift({{ $shiftId }})"
                                    @disabled(! $isSelectableShift)
                                    class="emp-shift-option {{ $isSelectedShift ? 'is-selected' : '' }} {{ $isSelectableShift ? '' : 'is-disabled' }}"
                                >
                                    <div class="emp-shift-option__top">
                                        <div class="emp-shift-option__name-wrap">
                                            <span class="emp-shift-option__radio" aria-hidden="true">
                                                @if($isSelectedShift)
                                                    <span class="emp-shift-option__radio-dot"></span>
                                                @endif
                                            </span>
                                            <div data-testid="employee-shift-details">
                                                <p class="emp-shift-option__name" data-testid="employee-shift-name">{{ $shiftOption['name'] }}</p>
                                                <p class="emp-shift-option__time" data-testid="employee-shift-time-row">{{ $timeLabel($shiftOption['start_label'] ?? null) }} – {{ $timeLabel($shiftOption['end_label'] ?? null) }}</p>
                                            </div>
                                        </div>
                                        <span class="emp-badge {{ $isSelectedShift ? 'emp-badge--active' : ($optionTone === 'available' ? 'emp-badge--neutral' : ($optionTone === 'muted' ? 'emp-badge--neutral' : 'emp-badge--warn')) }}">
                                            {{ $shiftOption['status']['label'] ?? 'Tidak Tersedia' }}
                                        </span>
                                    </div>
                                    <div class="emp-shift-option__meta">
                                        <span data-testid="employee-shift-unit">{{ $shiftOption['unit_label'] }}</span>
                                        <span aria-hidden="true">•</span>
                                        <span data-testid="employee-shift-work-date">{{ $shiftOption['work_date_label'] }}</span>
                                        @if($shiftOption['ends_next_day'])
                                            <span aria-hidden="true">•</span>
                                            <span>Lintas hari</span>
                                        @endif
                                    </div>
                                    @if(! empty($shiftOption['status']['message']))
                                        <p class="emp-shift-option__reason" data-testid="employee-shift-status-message">{{ $shiftOption['status']['message'] }}</p>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    @else
                        <p class="emp-shift-picker__empty" data-testid="employee-shift-empty">Belum ada shift yang dapat dipilih untuk hari ini.</p>
                    @endif
                </div>
            @endif

            <div class="emp-attendance-card__action">
                @if($attendanceAction)
                    <button
                        type="button"
                        x-on:click="openCapture('{{ $attendanceAction }}')"
                        @disabled($attendanceAction === 'check_in' && $selectedShiftId !== null && ! $selectedShiftSelectable)
                        data-testid="{{ $attendanceAction === 'check_out' ? 'employee-check-out' : 'employee-check-in' }}"
                        class="emp-btn-attendance"
                    >
                        <span class="emp-btn-attendance__left">
                            <span class="emp-btn-attendance__icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><path d="M9 9h.01"/><path d="M15 9h.01"/></svg>
                            </span>
                            <span class="emp-btn-attendance__label">{{ $actionLabel }}</span>
                        </span>
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </button>
                    <p class="emp-attendance-card__action-note">
                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/></svg>
                        <span>Lokasi akan diminta saat konfirmasi absensi{{ $locationLabel ? ' (area '.$locationLabel.')' : '' }}.</span>
                    </p>
                @else
                    <div class="emp-attendance-card__no-action">
                        <span class="emp-attendance-card__no-action-icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        </span>
                        <span>{{ $attendanceStatus['message'] }}</span>
                    </div>
                @endif
            </div>
        </div>
    </section>

    <section class="emp-services-section">
        <h2 class="emp-section-title">Layanan Anda</h2>
        <a href="{{ route('employee.payslips.index') }}" wire:navigate class="emp-service-card">
            <span class="emp-service-card__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
            </span>
            <span class="emp-service-card__body">
                <span class="emp-service-card__title">Slip Gaji</span>
                <span class="emp-service-card__subtitle">Penghasilan bulanan</span>
            </span>
            <span class="emp-service-card__arrow" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 7h10v10"/><path d="M7 17 17 7"/></svg>
            </span>
        </a>
    </section>

    <section class="emp-install-section" aria-label="Instal aplikasi">
        <button
            id="pwa-install-button"
            type="button"
            hidden
            class="emp-install-btn"
        >
            <span class="emp-install-btn__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
            </span>
            <span class="emp-install-btn__text">
                <span class="emp-install-btn__title">Pasang aplikasi Annur</span>
                <span class="emp-install-btn__sub">Akses lebih cepat dari layar utama</span>
            </span>
        </button>
        <p id="pwa-ios-guide" hidden class="emp-install-ios">
            <span class="emp-install-ios__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
            </span>
            <span>Di iPhone/iPad: buka menu <strong>Bagikan</strong>, lalu pilih <strong>Add to Home Screen</strong>.</span>
        </p>
    </section>

    <div
        x-show="open"
        x-cloak
        wire:ignore
        class="emp-capture-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="attendance-capture-title"
        @keydown.escape.window="!busy && closeCapture()"
    >
        <div class="emp-capture-modal__backdrop" aria-hidden="true"></div>
        <div class="emp-capture-modal__panel">
            <div class="emp-capture-modal__header">
                <div class="emp-capture-modal__header-copy">
                    <p class="emp-capture-modal__eyebrow">Konfirmasi Kehadiran</p>
                    <h2 id="attendance-capture-title" class="emp-capture-modal__title" x-text="action === 'check_out' ? 'Selfie Check-out' : 'Selfie Check-in'"></h2>
                    <p class="emp-capture-modal__subtitle">Kamera depan dan lokasi digunakan hanya untuk konfirmasi ini.</p>
                </div>
                <button type="button" @click="closeCapture()" :disabled="busy" class="emp-capture-modal__close" aria-label="Tutup kamera">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>

            <div class="emp-capture-modal__body">
                <div class="emp-capture-modal__camera">
                    <video x-ref="video" x-show="!photoUrl" autoplay muted playsinline class="emp-capture-modal__media emp-capture-modal__media--mirror"></video>
                    <img x-show="photoUrl" :src="photoUrl" alt="Preview selfie yang baru diambil" class="emp-capture-modal__media emp-capture-modal__media--mirror">
                    <div x-show="cameraLoading" class="emp-capture-modal__camera-loading">
                        <div class="emp-capture-modal__camera-loading-inner">
                            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="animate-spin" aria-hidden="true"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
                            <p>Membuka kamera depan…</p>
                        </div>
                    </div>
                    <div class="emp-capture-modal__camera-badge" x-show="!photoUrl">
                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
                        <span>Kamera depan</span>
                    </div>
                </div>

                <p x-show="message" x-text="message" class="emp-alert emp-alert--danger" role="alert"></p>
                <p x-show="locationMessage" x-text="locationMessage" class="emp-alert emp-alert--info" role="status"></p>

                <template x-if="!photoUrl">
                    <button type="button" @click="capturePhoto()" :disabled="cameraLoading || !stream" class="emp-btn-attendance emp-btn-attendance--capture">
                        <span class="emp-btn-attendance__left">
                            <span class="emp-btn-attendance__icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
                            </span>
                            <span class="emp-btn-attendance__label">Ambil Foto</span>
                        </span>
                    </button>
                </template>

                <div x-show="photoUrl" class="emp-capture-modal__actions">
                    <button type="button" @click="retakePhoto()" :disabled="busy" class="emp-btn emp-btn--secondary emp-btn--block">Ulangi Foto</button>
                    <button type="button" @click="confirmAttendance()" :disabled="busy" data-testid="confirm-employee-attendance" class="emp-btn emp-btn--primary emp-btn--block emp-capture-modal__confirm">
                        <span x-show="busy" class="emp-capture-modal__spinner" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="animate-spin"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
                        </span>
                        <span x-text="busy ? `Memproses ${uploadProgress}%` : 'Konfirmasi'"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
