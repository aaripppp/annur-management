<div class="space-y-6">
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Template Jadwal Kerja</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola pola Senin–Minggu yang dapat digunakan ulang tanpa mengubah jadwal pegawai.</p>
        </div>
        @if(!$isFormOpen)
            <button type="button" wire:click="openCreate" class="inline-flex min-h-11 w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add</span>Buat Template
            </button>
        @endif
    </header>

    @if(session('success'))
        <div class="rounded-xl bg-primary-fixed px-4 py-3 text-body-md text-on-primary-fixed" role="status">{{ session('success') }}</div>
    @endif
    @error('confirmation')
        <div class="rounded-xl bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
    @enderror

    @if($isFormOpen)
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest" aria-labelledby="template-form-title">
            <div class="flex flex-col gap-3 border-b border-outline-variant p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
                <div>
                    <h2 id="template-form-title" class="text-headline-sm text-on-surface">{{ $isReadOnly ? 'Detail Template Jadwal' : ($scheduleTemplateId ? 'Edit Template Jadwal' : 'Buat Template Jadwal') }}</h2>
                    <p class="mt-1 text-body-sm text-on-surface-variant">Template adalah pola reusable. Jadwal pegawai tidak dibuat pada halaman ini.</p>
                </div>
                <button type="button" wire:click="closeForm" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-outline-variant px-4 py-2 text-label-lg hover:bg-surface-container-low"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span>Tutup</button>
            </div>

            <div class="space-y-5 p-4 sm:p-5">
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <label class="text-label-md text-on-surface">Nama Template<input wire:model="name" maxlength="255" @disabled($isReadOnly) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low" placeholder="Contoh: Guru Reguler">@error('name')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                    <label class="text-label-md text-on-surface">Unit Sekolah <span class="text-on-surface-variant">(opsional)</span><select wire:model="schoolUnitId" @disabled($isReadOnly) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="">Semua Unit</option>@foreach($schoolUnits->where('is_active', true) as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select>@error('schoolUnitId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                    <label class="text-label-md text-on-surface">Jenis Pegawai <span class="text-on-surface-variant">(opsional)</span><select wire:model="employmentType" @disabled($isReadOnly) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="">Semua jenis pegawai</option>@foreach($employmentTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>@error('employmentType')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                    <label class="text-label-md text-on-surface">Keterangan Posisi <span class="text-on-surface-variant">(opsional)</span><input wire:model="positionHint" maxlength="255" @disabled($isReadOnly) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low" placeholder="Contoh: Wali kelas">@error('positionHint')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                </div>

                <div class="flex flex-col gap-1 border-t border-outline-variant pt-5">
                    <h3 class="text-title-lg font-title-lg text-on-surface">Pola Tujuh Hari</h3>
                    <p class="text-body-sm text-on-surface-variant">Pilih Unit Bertugas sebelum Shift Kerja. Shift global tersedia untuk semua unit.</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
                    @foreach($days as $index => $day)
                        @php($dayShifts = $activeShifts->filter(fn($shift) => $shift->school_unit_id === null || ($day['school_unit_id'] !== '' && $shift->school_unit_id === (int) $day['school_unit_id'])))
                        <article wire:key="template-day-{{ $day['weekday'] }}" class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 {{ $day['is_working_day'] ? '' : 'opacity-80' }}">
                            <div class="flex items-center justify-between gap-3">
                                <h4 class="text-title-md font-title-md text-on-surface">{{ $weekdayLabels[$day['weekday']] }}</h4>
                                <label class="inline-flex items-center gap-2 text-label-md"><input type="checkbox" wire:model.live="days.{{ $index }}.is_working_day" @disabled($isReadOnly) class="rounded border-outline-variant text-primary focus:ring-primary"><span>{{ $day['is_working_day'] ? 'Hari Kerja' : 'Libur' }}</span></label>
                            </div>

                            <label class="mt-4 block text-label-sm text-on-surface-variant">UNIT BERTUGAS<select wire:key="template-unit-{{ $day['weekday'] }}-{{ $day['school_unit_id'] === '' ? 'global' : $day['school_unit_id'] }}" data-testid="template-unit-{{ $day['weekday'] }}" wire:model.live="days.{{ $index }}.school_unit_id" @disabled($isReadOnly || !$day['is_working_day']) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="" @selected($day['school_unit_id'] === '')>Semua Unit</option>@foreach($schoolUnits->where('is_active', true) as $unit)<option value="{{ $unit->id }}" @selected((string) $day['school_unit_id'] === (string) $unit->id)>{{ $unit->displayLabel() }}</option>@endforeach</select></label>
                            @error("days.$index.school_unit_id")<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror

                            <label class="mt-3 block text-label-sm text-on-surface-variant">SHIFT KERJA<select wire:key="template-shift-{{ $day['weekday'] }}-{{ $day['school_unit_id'] === '' ? 'global' : $day['school_unit_id'] }}-{{ $day['work_shift_id'] === '' ? 'empty' : $day['work_shift_id'] }}" data-testid="template-shift-{{ $day['weekday'] }}" wire:model="days.{{ $index }}.work_shift_id" @disabled($isReadOnly || !$day['is_working_day']) class="mt-1 w-full rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="" @selected($day['work_shift_id'] === '')>Pilih shift</option>@foreach($dayShifts as $shift)<option value="{{ $shift->id }}" @selected((string) $day['work_shift_id'] === (string) $shift->id)>{{ $shift->code }} · {{ $shift->name }} · {{ substr($shift->start_time, 0, 5) }}–{{ substr($shift->end_time, 0, 5) }}{{ $shift->ends_next_day ? ' · Lintas Hari' : '' }}{{ $shift->schoolUnit ? ' ['.$shift->schoolUnit->displayLabel().']' : ' [Semua Unit]' }}</option>@endforeach</select></label>
                            @error("days.$index.work_shift_id")<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror

                            @if(isset($dayNotices[$index]))<p class="mt-2 rounded-lg bg-tertiary-fixed px-3 py-2 text-body-sm text-on-tertiary-fixed">{{ $dayNotices[$index] }}</p>@endif
                            @if(!$day['is_working_day'])<p class="mt-2 text-body-sm text-on-surface-variant">Tidak ada shift efektif pada Hari Libur.</p>@endif

                            @if(!$isReadOnly)
                                <button type="button" wire:click="copyDayToWorkingDays({{ $index }})" wire:loading.attr="disabled" wire:target="copyDayToWorkingDays({{ $index }})" @disabled(!$day['is_working_day']) class="mt-4 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-outline-variant px-3 py-2 text-label-md hover:bg-surface-container-low disabled:opacity-50"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">content_copy</span><span wire:loading.remove wire:target="copyDayToWorkingDays({{ $index }})">Salin ke Semua Hari Kerja</span><span wire:loading wire:target="copyDayToWorkingDays({{ $index }})">Menyalin...</span></button>
                            @endif
                        </article>
                    @endforeach
                </div>

                @if($copyMessage !== '')<p class="rounded-lg bg-primary-fixed px-4 py-3 text-body-sm text-on-primary-fixed" role="status">{{ $copyMessage }}</p>@endif
                @foreach(['days', 'school_unit_id', 'work_shift_id'] as $errorKey)@error($errorKey)<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p>@enderror @endforeach

                <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                    <button type="button" wire:click="closeForm" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5">{{ $isReadOnly ? 'Tutup' : 'Batal' }}</button>
                    @if(!$isReadOnly)
                        <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="previewSave" wire:loading.attr="disabled" wire:target="previewSave" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="previewSave">Simpan Template</span><span wire:loading wire:target="previewSave">Menyiapkan konfirmasi...</span></button>
                    @endif
                </div>
            </div>
        </section>
    @else
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <label class="text-label-sm text-on-surface-variant">PENCARIAN<input type="search" wire:model.live.debounce.300ms="search" class="mt-1 w-full rounded-lg border-outline-variant" placeholder="Nama atau posisi..."></label>
                <label class="text-label-sm text-on-surface-variant">UNIT<select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Unit</option><option value="global">Tanpa unit khusus</option>@foreach($schoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select></label>
                <label class="text-label-sm text-on-surface-variant">JENIS PEGAWAI<select wire:model.live="employmentTypeFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Jenis</option>@foreach($employmentTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
                <label class="text-label-sm text-on-surface-variant">STATUS<select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
            </div>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            @forelse($templates as $template)
                @php($workingDays = $template->days->where('is_working_day', true)->pluck('weekday')->map(fn($weekday) => $weekdayLabels[$weekday])->implode(', '))
                <article wire:key="schedule-template-{{ $template->id }}" class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0"><h2 class="truncate text-title-lg font-title-lg text-on-surface">{{ $template->name }}</h2><p class="mt-1 text-body-sm text-on-surface-variant">{{ $template->schoolUnit?->displayLabel() ?? 'Semua Unit' }} · {{ $template->employment_type?->label() ?? 'Semua jenis pegawai' }}</p></div>
                        <span class="shrink-0 rounded-full px-3 py-1 text-label-sm {{ $template->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $template->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                    </div>
                    <dl class="mt-4 grid gap-3 sm:grid-cols-2">
                        <div><dt class="text-label-sm text-on-surface-variant">HARI KERJA</dt><dd class="mt-1 text-body-md text-on-surface">{{ $workingDays !== '' ? $workingDays : 'Tidak ada' }}</dd></div>
                        <div><dt class="text-label-sm text-on-surface-variant">KETERANGAN POSISI</dt><dd class="mt-1 text-body-md text-on-surface">{{ $template->position_hint ?: 'Tidak dibatasi' }}</dd></div>
                    </dl>
                    <div class="mt-4 flex flex-wrap justify-end gap-2 border-t border-outline-variant pt-4">
                        <button type="button" wire:click="viewTemplate({{ $template->id }})" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2 text-label-md hover:bg-surface-container-low">Lihat Detail</button>
                        <button type="button" wire:click="edit({{ $template->id }})" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2 text-label-md hover:bg-surface-container-low">Edit</button>
                        <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="requestToggleActive({{ $template->id }})" class="min-h-11 rounded-xl px-4 py-2 text-label-md {{ $template->is_active ? 'border border-error text-error hover:bg-error-container' : 'bg-secondary-container text-on-secondary-container' }}">{{ $template->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                    </div>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest p-10 text-center lg:col-span-2"><span class="material-symbols-outlined text-5xl text-primary" aria-hidden="true">calendar_add_on</span><h2 class="mt-3 text-title-lg text-on-surface">Belum ada Template Jadwal</h2><p class="mt-1 text-body-md text-on-surface-variant">Buat pola jadwal pertama untuk digunakan pada proses penerapan berikutnya.</p></div>
            @endforelse
        </section>
        <div>{{ $templates->links(data: ['scrollTo' => false]) }}</div>
    @endif

    @if($isConfirmationOpen)
        <div class="fixed inset-0 z-[9999] overflow-y-auto bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="template-confirmation-title" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.cancel.focus())" @keydown.escape.window="$wire.cancelConfirmation()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="flex max-h-[calc(100dvh-2rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="border-b border-outline-variant px-5 py-4"><h2 id="template-confirmation-title" class="text-headline-sm text-on-surface">{{ $confirmationSummary['title'] }}</h2><p class="mt-1 text-body-sm text-on-surface-variant">Periksa data sebelum melanjutkan.</p></div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto overflow-x-hidden p-5">
                        @if($confirmationAction === 'save')
                            <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"><div><dt class="text-label-sm text-on-surface-variant">NAMA TEMPLATE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['name'] }}</dd></div><div><dt class="text-label-sm text-on-surface-variant">UNIT</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['unit'] }}</dd></div><div><dt class="text-label-sm text-on-surface-variant">JENIS PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employment_type'] }}</dd></div><div><dt class="text-label-sm text-on-surface-variant">POSISI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['position_hint'] }}</dd></div></dl>
                            <section><h3 class="text-title-md font-title-md text-on-surface">Ringkasan Senin–Minggu</h3><div class="mt-3 grid gap-2 sm:grid-cols-2">@foreach($confirmationSummary['details'] as $detail)<article class="rounded-xl border border-outline-variant p-3"><div class="flex items-center justify-between gap-2"><h4 class="font-label-lg text-on-surface">{{ $detail['day'] }}</h4><span class="rounded-full px-2.5 py-1 text-label-sm {{ $detail['is_working_day'] ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $detail['is_working_day'] ? 'Hari Kerja' : 'Libur' }}</span></div><p class="mt-2 text-body-sm text-on-surface">{{ $detail['unit'] }} · {{ $detail['shift'] }}</p><p class="text-body-sm text-on-surface-variant">{{ $detail['time'] }}</p></article>@endforeach</div></section>
                        @else
                            <p class="text-title-md font-title-md text-on-surface">{{ $confirmationSummary['name'] }}</p><p class="rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">{{ $confirmationSummary['description'] }}</p>
                        @endif
                    </div>
                    <div class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant px-5 py-4 sm:flex-row sm:justify-end"><button x-ref="cancel" type="button" wire:click="cancelConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5">Batal</button>@if($confirmationAction === 'save')<button type="button" wire:click="confirmSave" wire:loading.attr="disabled" wire:target="confirmSave" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="confirmSave">Simpan Template</span><span wire:loading wire:target="confirmSave">Menyimpan...</span></button>@else<button type="button" wire:click="confirmToggleActive" wire:loading.attr="disabled" wire:target="confirmToggleActive" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="confirmToggleActive">Lanjutkan</span><span wire:loading wire:target="confirmToggleActive">Menyimpan...</span></button>@endif</div>
                </div>
            </div>
        </div>
    @endif
</div>
