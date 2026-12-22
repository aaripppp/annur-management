{{-- Biodata --}}
<div
    x-show="activeSheet === 'biodata'"
    x-cloak
    class="emp-sheet"
    role="dialog"
    aria-modal="true"
    aria-labelledby="biodata-sheet-title"
    x-data="{
        editing: @js($initialBiodataEditing),
        submitting: false,
        hadErrors: @js($biodataErrors->any()),
        startEditing() {
            this.editing = true;
            this.$nextTick(() => this.$refs.biodataForm?.querySelector('input, select, textarea')?.focus());
        },
        cancelEditing() {
            if (this.hadErrors) {
                window.location.assign(@js(route('employee.profile.edit')));
                return;
            }

            this.$refs.biodataForm?.reset();
            this.submitting = false;
            this.editing = false;
        },
    }"
>
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-sheet__panel" @click.stop x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="emp-sheet__handle" aria-hidden="true"></div>
        <header class="emp-sheet__header">
            <div><p class="emp-sheet__eyebrow">INFORMASI PRIBADI</p><h2 id="biodata-sheet-title" x-text="editing ? 'Edit Biodata' : 'Biodata Saya'">{{ $initialBiodataEditing ? 'Edit Biodata' : 'Biodata Saya' }}</h2></div>
            <button type="button" class="emp-sheet__close" data-sheet-close @click="close()" aria-label="Tutup biodata"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </header>
        <div x-show="!editing" class="emp-sheet__content">
            <div class="emp-detail-group">
                <h3>Identitas</h3>
                <dl class="emp-detail-list">
                    <div><dt>Nama lengkap</dt><dd>{{ $displayValue($employee->name) }}</dd></div>
                    <div><dt>NIK</dt><dd class="emp-data-mono">{{ $displayValue($employee->national_id_number) }}</dd></div>
                    <div><dt>Jenis kelamin</dt><dd>{{ $displayValue($employee->gender?->label()) }}</dd></div>
                    <div><dt>Tempat lahir</dt><dd>{{ $displayValue($employee->birth_place) }}</dd></div>
                    <div><dt>Tanggal lahir</dt><dd>{{ $employee->birth_date?->format('d/m/Y') ?? $emptyLabel }}</dd></div>
                </dl>
            </div>
            <div class="emp-detail-group">
                <h3>Pendidikan</h3>
                <dl class="emp-detail-list">
                    <div><dt>Pendidikan terakhir</dt><dd>{{ $displayValue($employee->education_level?->label()) }}</dd></div>
                    <div><dt>Jurusan</dt><dd>{{ $displayValue($employee->education_major) }}</dd></div>
                </dl>
            </div>
            <div class="emp-detail-group">
                <h3>Keluarga</h3>
                <dl class="emp-detail-list">
                    <div><dt>Status pernikahan</dt><dd>{{ $displayValue($employee->marital_status?->label()) }}</dd></div>
                    <div><dt>Nama suami/istri</dt><dd>{{ $displayValue($employee->spouse_name) }}</dd></div>
                    <div><dt>Jumlah anak</dt><dd>{{ $employee->children_count === null ? $emptyLabel : $employee->children_count }}</dd></div>
                </dl>
            </div>
            <div class="emp-detail-group">
                <h3>Kontak</h3>
                <dl class="emp-detail-list">
                    <div><dt>Nomor HP</dt><dd class="emp-data-mono">{{ $displayValue($employee->personal_phone) }}</dd></div>
                    <div><dt>Email pribadi</dt><dd class="emp-data-wrap">{{ $displayValue($employee->personal_email) }}</dd></div>
                    <div><dt>Alamat domisili</dt><dd class="emp-data-wrap">{{ $displayValue($employee->domicile_address) }}</dd></div>
                </dl>
            </div>
            <div class="emp-detail-group">
                <h3>Kontak Darurat</h3>
                <dl class="emp-detail-list">
                    <div><dt>Nama kontak</dt><dd>{{ $displayValue($employee->emergency_contact_name) }}</dd></div>
                    <div><dt>Hubungan</dt><dd>{{ $displayValue($employee->emergency_contact_relationship) }}</dd></div>
                    <div><dt>Nomor HP darurat</dt><dd class="emp-data-mono">{{ $displayValue($employee->emergency_phone) }}</dd></div>
                </dl>
            </div>
            <p class="emp-sheet__notice">Pastikan biodata pribadi Anda selalu sesuai dengan data terbaru.</p>
        </div>
        <footer x-show="!editing" class="emp-sheet__footer">
            <button type="button" class="emp-btn emp-btn--primary emp-btn--block" @click="startEditing()">Edit Biodata</button>
        </footer>

        <form
            x-show="editing"
            x-ref="biodataForm"
            method="POST"
            action="{{ route('employee.profile.biodata.update') }}"
            class="emp-biodata-edit"
            @submit="submitting = true"
        >
            @csrf
            @method('PATCH')
            <div class="emp-sheet__content emp-biodata-edit__body">
                <div class="emp-detail-group">
                    <h3>Identitas</h3>
                    <div class="emp-biodata-fields">
                        <div class="emp-readonly-field">
                            <span class="emp-readonly-field__label">Nama lengkap</span>
                            <div class="emp-readonly-field__value">
                                <span>{{ $displayValue($employee->name) }}</span>
                                <span class="emp-readonly-field__lock" aria-label="Dikelola bagian kepegawaian"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="12" x="4" y="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg></span>
                            </div>
                        </div>
                        <div class="emp-field">
                            <label for="biodata-national-id">NIK</label>
                            <input id="biodata-national-id" name="national_id_number" type="text" value="{{ $employee->national_id_number }}" maxlength="16" inputmode="numeric" autocomplete="off" placeholder="Masukkan 16 digit NIK" class="emp-input emp-data-mono {{ $biodataErrors->has('national_id_number') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('national_id_number') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-readonly-field">
                            <span class="emp-readonly-field__label">Jenis kelamin</span>
                            <div class="emp-readonly-field__value">
                                <span>{{ $displayValue($employee->gender?->label()) }}</span>
                                <span class="emp-readonly-field__lock" aria-label="Dikelola bagian kepegawaian"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="12" x="4" y="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg></span>
                            </div>
                        </div>
                        <div class="emp-readonly-field">
                            <span class="emp-readonly-field__label">Tempat lahir</span>
                            <div class="emp-readonly-field__value">
                                <span>{{ $displayValue($employee->birth_place) }}</span>
                                <span class="emp-readonly-field__lock" aria-label="Dikelola bagian kepegawaian"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="12" x="4" y="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg></span>
                            </div>
                        </div>
                        <div class="emp-readonly-field">
                            <span class="emp-readonly-field__label">Tanggal lahir</span>
                            <div class="emp-readonly-field__value">
                                <span>{{ $employee->birth_date?->format('d/m/Y') ?? $emptyLabel }}</span>
                                <span class="emp-readonly-field__lock" aria-label="Dikelola bagian kepegawaian"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="12" x="4" y="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg></span>
                            </div>
                        </div>
                        <p class="emp-biodata-lock-note">Perubahan data yang terkunci dapat diajukan melalui bagian kepegawaian.</p>
                    </div>
                </div>

                <div class="emp-detail-group">
                    <h3>Pendidikan</h3>
                    <div class="emp-biodata-fields">
                        <div class="emp-field">
                            <label for="biodata-education-level">Pendidikan terakhir</label>
                            <select id="biodata-education-level" name="education_level" class="emp-input {{ $biodataErrors->has('education_level') ? 'is-invalid' : '' }}">
                                <option value="">Belum diisi</option>
                                @foreach($employeeEducationLevels as $value => $label)<option value="{{ $value }}" @selected(old('education_level', $employee->education_level?->value) === $value)>{{ $label }}</option>@endforeach
                            </select>
                            @foreach($biodataErrors->get('education_level') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-education-major">Jurusan</label>
                            <input id="biodata-education-major" name="education_major" type="text" value="{{ old('education_major', $employee->education_major) }}" maxlength="150" class="emp-input {{ $biodataErrors->has('education_major') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('education_major') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                    </div>
                </div>

                <div class="emp-detail-group">
                    <h3>Keluarga</h3>
                    <div class="emp-biodata-fields">
                        <div class="emp-field">
                            <label for="biodata-marital-status">Status pernikahan</label>
                            <select id="biodata-marital-status" name="marital_status" class="emp-input {{ $biodataErrors->has('marital_status') ? 'is-invalid' : '' }}">
                                <option value="">Belum diisi</option>
                                @foreach($employeeMaritalStatuses as $value => $label)<option value="{{ $value }}" @selected(old('marital_status', $employee->marital_status?->value) === $value)>{{ $label }}</option>@endforeach
                            </select>
                            @foreach($biodataErrors->get('marital_status') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-spouse-name">Nama suami/istri</label>
                            <input id="biodata-spouse-name" name="spouse_name" type="text" value="{{ $employee->spouse_name }}" maxlength="255" autocomplete="off" class="emp-input {{ $biodataErrors->has('spouse_name') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('spouse_name') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-children-count">Jumlah anak</label>
                            <input id="biodata-children-count" name="children_count" type="number" value="{{ old('children_count', $employee->children_count) }}" min="0" max="65535" inputmode="numeric" class="emp-input {{ $biodataErrors->has('children_count') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('children_count') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                    </div>
                </div>

                <div class="emp-detail-group">
                    <h3>Kontak</h3>
                    <div class="emp-biodata-fields">
                        <div class="emp-field">
                            <label for="biodata-personal-phone">Nomor HP</label>
                            <input id="biodata-personal-phone" name="personal_phone" type="tel" value="{{ $employee->personal_phone }}" maxlength="25" inputmode="tel" autocomplete="tel" class="emp-input {{ $biodataErrors->has('personal_phone') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('personal_phone') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-personal-email">Email pribadi</label>
                            <input id="biodata-personal-email" name="personal_email" type="email" value="{{ $employee->personal_email }}" maxlength="254" autocomplete="email" class="emp-input {{ $biodataErrors->has('personal_email') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('personal_email') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-domicile-address">Alamat domisili</label>
                            <textarea id="biodata-domicile-address" name="domicile_address" rows="4" maxlength="2000" autocomplete="street-address" class="emp-input {{ $biodataErrors->has('domicile_address') ? 'is-invalid' : '' }}">{{ $employee->domicile_address }}</textarea>
                            @foreach($biodataErrors->get('domicile_address') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                    </div>
                </div>

                <div class="emp-detail-group">
                    <h3>Kontak Darurat</h3>
                    <div class="emp-biodata-fields">
                        <div class="emp-field">
                            <label for="biodata-emergency-name">Nama kontak darurat</label>
                            <input id="biodata-emergency-name" name="emergency_contact_name" type="text" value="{{ $employee->emergency_contact_name }}" maxlength="255" autocomplete="off" class="emp-input {{ $biodataErrors->has('emergency_contact_name') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('emergency_contact_name') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-emergency-relationship">Hubungan kontak darurat</label>
                            <input id="biodata-emergency-relationship" name="emergency_contact_relationship" type="text" value="{{ old('emergency_contact_relationship', $employee->emergency_contact_relationship) }}" maxlength="50" class="emp-input {{ $biodataErrors->has('emergency_contact_relationship') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('emergency_contact_relationship') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                        <div class="emp-field">
                            <label for="biodata-emergency-phone">Nomor HP darurat</label>
                            <input id="biodata-emergency-phone" name="emergency_phone" type="tel" value="{{ $employee->emergency_phone }}" maxlength="25" inputmode="tel" autocomplete="off" class="emp-input {{ $biodataErrors->has('emergency_phone') ? 'is-invalid' : '' }}">
                            @foreach($biodataErrors->get('emergency_phone') as $message)<p class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                        </div>
                    </div>
                </div>
            </div>
            <footer class="emp-sheet__footer emp-sheet__footer--split">
                <button type="button" class="emp-btn emp-btn--secondary" :disabled="submitting" @click="cancelEditing()">Batal</button>
                <button type="submit" class="emp-btn emp-btn--primary" :disabled="submitting"><span x-text="submitting ? 'Menyimpan…' : 'Simpan Perubahan'">Simpan Perubahan</span></button>
            </footer>
        </form>
    </section>
</div>

{{-- Kepegawaian --}}
<div x-show="activeSheet === 'employment'" x-cloak class="emp-sheet" role="dialog" aria-modal="true" aria-labelledby="employment-sheet-title">
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-sheet__panel" @click.stop x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="emp-sheet__handle" aria-hidden="true"></div>
        <header class="emp-sheet__header">
            <div><p class="emp-sheet__eyebrow">DATA PEGAWAI</p><h2 id="employment-sheet-title">Kepegawaian</h2></div>
            <button type="button" class="emp-sheet__close" data-sheet-close @click="close()" aria-label="Tutup informasi kepegawaian"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </header>
        <div class="emp-sheet__content">
            <div class="emp-detail-group">
                <dl class="emp-detail-list">
                    <div><dt>NIP</dt><dd class="emp-data-mono">{{ $displayValue($employee->employee_number) }}</dd></div>
                    <div><dt>Jenis pegawai</dt><dd>{{ $displayValue($employmentTypeLabel) }}</dd></div>
                    <div><dt>Status kepegawaian</dt><dd>{{ $displayValue($employee->employment_status?->label()) }}</dd></div>
                    <div><dt>Jabatan</dt><dd>{{ $displayValue($employee->position) }}</dd></div>
                    <div><dt>Status keaktifan</dt><dd><span class="emp-inline-status {{ $isActive ? 'is-active' : 'is-inactive' }}">{{ $isActive ? 'Aktif' : 'Tidak Aktif' }}</span></dd></div>
                    <div><dt>TMT</dt><dd>{{ $employee->joined_at?->format('d/m/Y') ?? $emptyLabel }}</dd></div>
                    <div><dt>Masa kerja</dt><dd>{{ $employee->tenure_label }}</dd></div>
                    <div><dt>Unit utama</dt><dd>{{ $displayValue($primaryUnitName) }}</dd></div>
                    <div>
                        <dt>Unit tambahan aktif</dt>
                        <dd>
                            @if($additionalUnits->isNotEmpty())
                                <span class="emp-unit-list">{{ $additionalUnits->implode(', ') }}</span>
                            @else
                                {{ $emptyLabel }}
                            @endif
                        </dd>
                    </div>
                </dl>
            </div>
            <p class="emp-sheet__notice">Informasi kepegawaian dikelola oleh bagian kepegawaian.</p>
        </div>
    </section>
</div>

{{-- Rekening bank --}}
<div x-show="activeSheet === 'bank'" x-cloak class="emp-sheet" role="dialog" aria-modal="true" aria-labelledby="bank-sheet-title">
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-sheet__panel" @click.stop x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="emp-sheet__handle" aria-hidden="true"></div>
        <header class="emp-sheet__header">
            <div><p class="emp-sheet__eyebrow">INFORMASI PEMBAYARAN</p><h2 id="bank-sheet-title">Rekening Bank</h2></div>
            <button type="button" class="emp-sheet__close" data-sheet-close @click="close()" aria-label="Tutup informasi rekening"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </header>
        <div class="emp-sheet__content">
            @if($bankAccount)
                <article class="emp-bank-card">
                    <div class="emp-bank-card__top">
                        <div><p class="emp-bank-card__label">REKENING PEGAWAI</p><h3>{{ $displayValue($bankAccount->bank_name) }}</h3></div>
                        <span class="emp-bank-card__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 10 9-7 9 7"/><path d="M4 10h16"/><path d="M5 10v8"/><path d="M9 10v8"/><path d="M15 10v8"/><path d="M19 10v8"/><path d="M3 18h18"/><path d="M2 22h20"/></svg></span>
                    </div>
                    <p class="emp-bank-card__number">{{ $displayValue($bankAccount->account_number) }}</p>
                    <div class="emp-bank-card__bottom">
                        <div><span>Nama pemilik</span><strong>{{ $displayValue($bankAccount->account_holder_name) }}</strong></div>
                        <span class="emp-bank-card__status {{ $bankAccount->is_active ? 'is-active' : 'is-inactive' }}">{{ $bankAccount->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                    </div>
                </article>
                <p class="emp-sheet__notice">Rekening bersifat read-only. Hubungi admin berwenang untuk memperbarui informasi rekening.</p>
            @else
                <div class="emp-sheet-empty">
                    <span aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 10 9-7 9 7"/><path d="M4 10h16"/><path d="M5 10v8"/><path d="M19 10v8"/><path d="M3 18h18"/><path d="M2 22h20"/></svg></span>
                    <h3>Rekening belum tersedia</h3>
                    <p>Hubungi admin kepegawaian atau payroll yang berwenang untuk menambahkan rekening Anda.</p>
                </div>
            @endif
        </div>
    </section>
</div>

{{-- Email akun --}}
<div x-show="activeSheet === 'email'" x-cloak class="emp-sheet" role="dialog" aria-modal="true" aria-labelledby="email-sheet-title">
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-sheet__panel" @click.stop x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="emp-sheet__handle" aria-hidden="true"></div>
        <header class="emp-sheet__header">
            <div><p class="emp-sheet__eyebrow">KEAMANAN AKUN</p><h2 id="email-sheet-title">Email Akun</h2></div>
            <button type="button" class="emp-sheet__close" data-sheet-close @click="close()" aria-label="Tutup form email"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </header>
        <div class="emp-sheet__content">
            <p class="emp-form-intro">Email akun berbeda dari email pribadi pada biodata. Password saat ini wajib diisi hanya ketika email diubah.</p>
            <form method="POST" action="{{ route('employee.profile.update') }}" class="emp-profile-form" x-data="{ submitting: false, showCurrent: false }" @submit="submitting = true">
                @csrf
                @method('PATCH')
                <div class="emp-field">
                    <label for="employee-account-email">Email akun</label>
                    <input id="employee-account-email" name="email" type="email" value="{{ old('email', $user->email) }}" required autocomplete="username" class="emp-input {{ $profileErrors->has('email') ? 'is-invalid' : '' }}" aria-describedby="employee-account-email-error">
                    @foreach($profileErrors->get('email') as $message)<p id="employee-account-email-error" class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                </div>
                <div class="emp-field">
                    <label for="employee-profile-current-password">Password saat ini</label>
                    <div class="emp-password-input">
                        <input id="employee-profile-current-password" name="current_password" :type="showCurrent ? 'text' : 'password'" autocomplete="current-password" class="emp-input {{ $profileErrors->has('current_password') ? 'is-invalid' : '' }}" aria-describedby="employee-profile-current-password-error">
                        <button type="button" @click="showCurrent = !showCurrent" :aria-label="showCurrent ? 'Sembunyikan password' : 'Tampilkan password'"><span x-text="showCurrent ? 'Sembunyikan' : 'Lihat'"></span></button>
                    </div>
                    @foreach($profileErrors->get('current_password') as $message)<p id="employee-profile-current-password-error" class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                </div>
                <button type="submit" class="emp-btn emp-btn--primary emp-btn--block" :disabled="submitting"><span x-text="submitting ? 'Menyimpan…' : 'Simpan Email'"></span></button>
            </form>
        </div>
    </section>
</div>

{{-- Password --}}
<div x-show="activeSheet === 'password'" x-cloak class="emp-sheet" role="dialog" aria-modal="true" aria-labelledby="password-sheet-title">
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-sheet__panel" @click.stop x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="emp-sheet__handle" aria-hidden="true"></div>
        <header class="emp-sheet__header">
            <div><p class="emp-sheet__eyebrow">KEAMANAN AKUN</p><h2 id="password-sheet-title">Ubah Password</h2></div>
            <button type="button" class="emp-sheet__close" data-sheet-close @click="close()" aria-label="Tutup form password"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </header>
        <div class="emp-sheet__content">
            <p class="emp-form-intro">Gunakan password yang kuat dan tidak digunakan pada layanan lain.</p>
            <form method="POST" action="{{ route('employee.password.update') }}" class="emp-profile-form" x-data="{ submitting: false, current: false, next: false, confirmation: false }" @submit="submitting = true">
                @csrf
                @method('PUT')
                @foreach([
                    ['id' => 'employee-current-password', 'name' => 'current_password', 'label' => 'Password saat ini', 'state' => 'current', 'autocomplete' => 'current-password'],
                    ['id' => 'employee-new-password', 'name' => 'password', 'label' => 'Password baru', 'state' => 'next', 'autocomplete' => 'new-password'],
                    ['id' => 'employee-password-confirmation', 'name' => 'password_confirmation', 'label' => 'Konfirmasi password baru', 'state' => 'confirmation', 'autocomplete' => 'new-password'],
                ] as $field)
                    <div class="emp-field">
                        <label for="{{ $field['id'] }}">{{ $field['label'] }}</label>
                        <div class="emp-password-input">
                            <input id="{{ $field['id'] }}" name="{{ $field['name'] }}" :type="{{ $field['state'] }} ? 'text' : 'password'" required autocomplete="{{ $field['autocomplete'] }}" class="emp-input {{ $passwordErrors->has($field['name']) ? 'is-invalid' : '' }}" aria-describedby="{{ $field['id'] }}-error">
                            <button type="button" @click="{{ $field['state'] }} = !{{ $field['state'] }}" :aria-label="{{ $field['state'] }} ? 'Sembunyikan password' : 'Tampilkan password'"><span x-text="{{ $field['state'] }} ? 'Sembunyikan' : 'Lihat'"></span></button>
                        </div>
                        @foreach($passwordErrors->get($field['name']) as $message)<p id="{{ $field['id'] }}-error" class="emp-field__error" role="alert">{{ $message }}</p>@endforeach
                    </div>
                @endforeach
                <button type="submit" class="emp-btn emp-btn--primary emp-btn--block" :disabled="submitting"><span x-text="submitting ? 'Menyimpan…' : 'Simpan Password'"></span></button>
            </form>
        </div>
    </section>
</div>

{{-- Logout confirmation --}}
<div x-show="activeSheet === 'logout'" x-cloak class="emp-sheet emp-sheet--dialog" role="dialog" aria-modal="true" aria-labelledby="logout-dialog-title">
    <div class="emp-sheet__backdrop" @click="close()" x-transition.opacity></div>
    <section class="emp-logout-dialog" @click.stop x-transition.scale.origin.bottom>
        <span class="emp-logout-dialog__icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg></span>
        <h2 id="logout-dialog-title">Keluar dari akun?</h2>
        <p>Sesi Anda pada perangkat ini akan diakhiri.</p>
        <div class="emp-logout-dialog__actions">
            <button type="button" class="emp-btn emp-btn--secondary" data-sheet-close @click="close()">Batal</button>
            <form method="POST" action="{{ route('employee.logout') }}">
                @csrf
                <button type="submit" class="emp-btn emp-btn--danger">Keluar</button>
            </form>
        </div>
    </section>
</div>
