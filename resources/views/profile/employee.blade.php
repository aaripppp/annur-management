<x-app-layout>
    @php
        $profileErrors = new \Illuminate\Support\MessageBag(array_merge_recursive(
            $errors->getBag('updateProfile')->toArray(),
            session('employee_profile_email_errors', []),
        ));
        $passwordErrors = new \Illuminate\Support\MessageBag(array_merge_recursive(
            $errors->getBag('updatePassword')->toArray(),
            session('employee_profile_password_errors', []),
        ));
        $biodataErrors = new \Illuminate\Support\MessageBag(array_merge_recursive(
            $errors->getBag('employeeBiodata')->toArray(),
            session('employee_biodata_errors', []),
        ));
        $initialSheet = session('employee_profile_sheet')
            ?? ($biodataErrors->any() ? 'biodata' : ($passwordErrors->any() ? 'password' : ($profileErrors->any() ? 'email' : null)));
        $initialBiodataEditing = (bool) session('employee_biodata_editing', $biodataErrors->any());
        $emptyLabel = 'Belum diisi';
        $displayValue = static function (mixed $value) use ($emptyLabel): mixed {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                return $emptyLabel;
            }

            return $value;
        };
        $nameParts = preg_split('/\s+/u', trim($employee->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = collect($nameParts)->take(2)->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
        $employmentTypeLabel = $employee->employment_type?->label();
        $primaryUnitName = $primaryAssignment?->schoolUnit?->name;
        $additionalUnits = $activeAssignments
            ->filter(fn ($assignment): bool => ! $assignment->is_primary && $assignment->schoolUnit !== null)
            ->map(fn ($assignment): string => $assignment->schoolUnit->name)
            ->values();
        $isActive = $user->isActive() && $employee->is_active;
        $indonesianShortMonths = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
        $joinedAtLabel = $employee->joined_at === null
            ? '-'
            : $employee->joined_at->format('j').' '.($indonesianShortMonths[$employee->joined_at->month] ?? $employee->joined_at->format('M')).' '.$employee->joined_at->format('Y');
    @endphp

    <div
        class="emp-profile"
        data-employee-chrome="canvas"
        x-data="employeeProfileSheets(@js($initialSheet))"
        @keydown.escape.window="close()"
        @keydown.tab.window="trapFocus($event)"
    >
        <header class="emp-profile__header">
            <div>
                <h1 class="emp-profile__title">Akun Saya</h1>
                <p class="emp-profile__subtitle">Profil dan informasi kepegawaian.</p>
            </div>
            <span class="emp-profile__header-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
            </span>
        </header>

        <section class="emp-id-card" aria-label="Kartu identitas pegawai digital">
            <div class="emp-id-card__top">
                <div class="emp-id-card__brand">
                    <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur" class="emp-id-card__logo">
                    <div>
                        <p class="emp-id-card__brand-name">annur<span>.</span></p>
                        <p class="emp-id-card__eyebrow">EMPLOYEE ID</p>
                    </div>
                </div>
                <span class="emp-id-card__status {{ $isActive ? 'is-active' : 'is-inactive' }}">
                    <span class="emp-id-card__status-dot" aria-hidden="true"></span>
                    {{ $isActive ? 'Aktif' : 'Tidak Aktif' }}
                </span>
            </div>

            <div class="emp-id-card__identity">
                <div class="emp-id-card__avatar">{{ $initials !== '' ? $initials : 'A' }}</div>
                <div class="emp-id-card__identity-copy">
                    <h2>{{ $employee->name }}</h2>
                    <p>{{ $displayValue($employee->position ?: $employmentTypeLabel) }}</p>
                </div>
            </div>

            <div class="emp-id-card__divider"></div>
            <dl class="emp-id-card__details">
                <div>
                    <dt>NIP</dt>
                    <dd>{{ $displayValue($employee->employee_number) }}</dd>
                </div>
                <div class="emp-id-card__details-right">
                    <dt>Unit Utama</dt>
                    <dd>{{ $displayValue($primaryUnitName) }}</dd>
                </div>
            </dl>
            <svg class="emp-id-card__curve" viewBox="0 0 380 90" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-8 72C80 20 157 101 246 50C298 20 343 17 392 35" stroke="currentColor" stroke-width="1.2"/><path d="M-12 88C72 42 163 112 252 66C311 36 351 33 394 48" stroke="currentColor" stroke-width="0.8"/></svg>
        </section>

        <section class="emp-profile-summary" aria-label="Ringkasan kepegawaian">
            <article class="emp-summary-card">
                <span class="emp-summary-card__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="M8 14h.01"/><path d="M12 14h.01"/><path d="M16 14h.01"/><path d="M8 18h.01"/><path d="M12 18h.01"/></svg>
                </span>
                <p class="emp-summary-card__label">Masa Kerja</p>
                <p class="emp-summary-card__value">{{ $employee->tenure_label }}</p>
            </article>
            <article class="emp-summary-card">
                <span class="emp-summary-card__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>
                </span>
                <p class="emp-summary-card__label">Bergabung Sejak</p>
                <p class="emp-summary-card__value">{{ $joinedAtLabel }}</p>
            </article>
        </section>

        <section class="emp-profile-section">
            <div class="emp-profile-section__head">
                <h2>Informasi Pribadi</h2>
                <p>Data resmi yang tercatat pada bagian kepegawaian.</p>
            </div>
            <div class="emp-profile-menu">
                <button type="button" class="emp-profile-menu__item" @click="open('biodata', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 2v2"/><path d="M17.915 22a6 6 0 0 0-12 0"/><path d="M8 2v2"/><circle cx="12" cy="12" r="4"/><rect x="3" y="4" width="18" height="18" rx="2"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Biodata Saya</strong><small>Identitas, pendidikan, dan kontak</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
                <button type="button" class="emp-profile-menu__item" @click="open('employment', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22V8"/><path d="M3 10v12"/><path d="M21 10v12"/><path d="m3 10 9-6 9 6"/><path d="M6 14h.01"/><path d="M6 18h.01"/><path d="M18 14h.01"/><path d="M18 18h.01"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Kepegawaian</strong><small>Jenis pegawai, jabatan, dan penempatan unit</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
                <button type="button" class="emp-profile-menu__item" @click="open('bank', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 10 9-7 9 7"/><path d="M4 10h16"/><path d="M5 10v8"/><path d="M9 10v8"/><path d="M15 10v8"/><path d="M19 10v8"/><path d="M3 18h18"/><path d="M2 22h20"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Rekening Bank</strong><small>Informasi rekening penerimaan</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
            </div>
        </section>

        <section class="emp-profile-section">
            <div class="emp-profile-section__head">
                <h2>Keamanan Akun</h2>
                <p>Kelola email akun, password, dan sesi Anda.</p>
            </div>
            <div class="emp-profile-menu">
                <button type="button" class="emp-profile-menu__item" @click="open('email', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Email Akun</strong><small>Alamat email untuk pengelolaan akun</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
                <button type="button" class="emp-profile-menu__item" @click="open('password', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Ubah Password</strong><small>Perbarui password keamanan akun</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
                <button type="button" class="emp-profile-menu__item emp-profile-menu__item--danger" @click="open('logout', $event)">
                    <span class="emp-profile-menu__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg></span>
                    <span class="emp-profile-menu__copy"><strong>Keluar dari Akun</strong><small>Akhiri sesi pada perangkat ini</small></span>
                    <svg class="emp-profile-menu__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
            </div>
        </section>

        @include('profile.partials.employee-profile-sheets')
    </div>
</x-app-layout>
