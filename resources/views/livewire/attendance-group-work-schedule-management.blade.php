<div class="space-y-6">
    @php($scopeBadgeClass = fn (string $badge): string => $badge === 'Default' ? 'bg-secondary-container text-on-secondary-container' : 'bg-primary-fixed text-on-primary-fixed-variant')
    @php($statusBadgeClass = fn (string $status): string => match ($status) {
        'Aktif' => 'bg-primary-fixed text-on-primary-fixed',
        'Akan Berlaku' => 'bg-tertiary-fixed text-on-tertiary-fixed',
        default => 'bg-surface-container-high text-on-surface-variant',
    })
    @php($shiftOptionLabel = fn ($shift): string => $shift->name.' · '.substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' (besok)' : ''))
    @php($shiftTimeLabel = fn ($shift): string => substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).($shift->ends_next_day ? ' · Lintas Hari' : ''))
    @php($shiftScopeLabel = fn ($shift): string => $shift->schoolUnit?->displayLabel() ?? 'Semua Unit')

    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Pengaturan Jam Kerja</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Atur jadwal kerja rutin pegawai berdasarkan kelompok dan unit.</p>
        </div>
        @if ($eligible && ! $isFormOpen)
            <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openForm" data-testid="add-rule-button" class="inline-flex min-h-11 w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary transition-colors hover:bg-primary/90">
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add</span><span>Tambah Aturan</span>
            </button>
        @endif
    </header>

    @foreach (['attendance_group_id', 'actor', 'school_unit_id', 'deletion'] as $errorKey)
        @error($errorKey)
            <div class="rounded-xl bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
        @enderror
    @endforeach

    <div class="grid items-start gap-5 xl:grid-cols-4">
        <aside class="self-start overflow-hidden rounded-xl border-y border-r border-outline-variant bg-white pb-4 xl:col-span-1 xl:sticky xl:top-24" aria-labelledby="group-picker-title">
            <div class="border-b border-outline-variant px-4 py-3">
                <h2 id="group-picker-title" class="text-title-md font-title-md text-on-surface">Kelompok Pegawai</h2>
            </div>
            @if ($groups->isNotEmpty())
                <div class="divide-y divide-outline-variant" style="border-left: 4px solid #BFC3CB;">
                    @foreach ($groups as $group)
                        <button type="button" wire:key="group-{{ $group->id }}" wire:click="selectGroup({{ $group->id }})" data-testid="group-option-{{ $group->id }}" class="w-full px-4 py-3 text-left text-gray-900 transition-colors focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary {{ $selectedGroupId === $group->id ? 'bg-slate-200 font-semibold' : 'bg-white font-normal hover:bg-surface-container-low' }}" aria-current="{{ $selectedGroupId === $group->id ? 'true' : 'false' }}">
                            <span class="block font-label-lg">{{ $group->name }}</span>
                        </button>
                    @endforeach
                </div>
            @else
                <p class="px-4 py-5 text-body-md text-on-surface-variant">Belum ada kelompok absensi aktif.</p>
            @endif
        </aside>

        <main class="min-w-0 xl:col-span-3">
            @if ($selectedGroup)
                <div class="mb-5">
                    <h2 id="selected-group-title" class="text-headline-sm text-on-surface">{{ $selectedGroup->name }}</h2>
                    <p class="mt-1 text-body-md text-on-surface-variant">
                        @if (! $selectedGroup->is_attendance_required)
                            Tidak diwajibkan melakukan absensi.
                        @elseif ($selectedGroup->schedule_mode->value === 'shift')
                            Mengikuti jadwal shift pegawai.
                        @else
                            Aturan jam kerja untuk kelompok {{ $selectedGroup->name }}.
                        @endif
                    </p>
                </div>

                @if ($eligible)
                    <div class="divide-y divide-outline-variant overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
                        <section class="p-4 sm:p-5" aria-labelledby="rule-list-title">
                            <div class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                <h3 id="rule-list-title" class="text-title-lg font-title-lg text-on-surface">Aturan Jam Kerja</h3>
                                <p class="text-body-sm text-on-surface-variant">Ringkasan jam kerja efektif per hari.</p>
                            </div>

                            @if ($globalCard && $globalCard['summary'] === [] && ! $globalCard['has_history'])
                                <p data-testid="global-rules-empty" class="mt-4 rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">Belum ada pengaturan jam kerja untuk kelompok ini.</p>
                            @endif

                            <div class="mt-4 grid gap-3 md:grid-cols-2">
                                @foreach ($ruleCards as $card)
                                    <article wire:key="rule-{{ $card['scope_key'] }}" data-testid="{{ $card['scope_key'] === 'global' ? 'rule-card-global' : 'rule-card-unit-'.$card['unit_id'] }}" class="flex h-full min-w-0 flex-col rounded-xl border border-outline-variant bg-surface-container-lowest p-3.5 sm:p-4">
                                        <div class="flex flex-wrap items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <h4 class="truncate text-title-md font-title-md text-on-surface">{{ $card['scope_label'] }}</h4>
                                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                                    <span class="rounded-full px-2.5 py-1 text-label-sm {{ $scopeBadgeClass($card['scope_badge']) }}">{{ $card['scope_badge'] }}</span>
                                                    <span class="rounded-full px-2.5 py-1 text-label-sm {{ $statusBadgeClass($card['status']) }}">{{ $card['status'] }}</span>
                                                    @if ($card['is_inactive_unit'])
                                                        <span class="rounded-full bg-surface-container-high px-2.5 py-1 text-label-sm text-on-surface-variant">Nonaktif · Riwayat</span>
                                                    @endif
                                                </div>
                                                <p class="mt-2 text-body-sm text-on-surface-variant">Mulai berlaku {{ $card['effective_from'] }}</p>
                                            </div>
                                            <div class="flex shrink-0 flex-wrap justify-end gap-2">
                                                <x-secondary-button
                                                    type="button"
                                                    class="bg-white"
                                                    x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                                    wire:click="openDetail({{ $card['unit_id'] === null ? 'null' : $card['unit_id'] }})"
                                                    data-testid="rule-detail-button"
                                                >Detail</x-secondary-button>
                                                @if ($card['can_edit'])
                                                    <x-secondary-button
                                                        type="button"
                                                        class="bg-white"
                                                        x-on:click="window.captureAnnurDialogTrigger?.($event)"
                                                        wire:click="openScopeForm({{ $card['unit_id'] === null ? 'null' : $card['unit_id'] }})"
                                                        data-testid="rule-edit-button"
                                                    >Edit</x-secondary-button>
                                                @endif
                                            </div>
                                        </div>

                                        @if ($card['summary'] !== [])
                                            <div class="mt-3 space-y-1 rounded-xl bg-surface-container-low p-3">
                                                @foreach ($card['summary'] as $segment)
                                                    <p class="text-body-sm text-on-surface"><span class="font-label-md">{{ $segment['label'] }}</span> · {{ $segment['value'] }}</p>
                                                @endforeach
                                            </div>
                                        @else
                                            <p class="mt-3 rounded-xl bg-surface-container-low p-3 text-body-sm text-on-surface-variant">Belum ada jadwal efektif pada tanggal acuan.</p>
                                        @endif
                                    </article>
                                @endforeach
                            </div>

                            @if ($ruleCards->where('scope_badge', 'Khusus Unit')->isEmpty())
                                <p data-testid="unit-rules-empty" class="mt-3 rounded-xl border border-dashed border-outline-variant p-4 text-body-md text-on-surface-variant">
                                    {{ $hasGlobalSchedule ? 'Belum ada aturan khusus unit. Semua unit mengikuti jadwal default kelompok.' : 'Belum ada aturan khusus unit.' }}
                                </p>
                            @endif
                        </section>

                        <section class="p-4 sm:p-5" aria-labelledby="history-title">
                            <div class="flex flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                <h3 id="history-title" class="text-title-lg font-title-lg text-on-surface">Riwayat Perubahan</h3>
                                <p class="text-body-sm text-on-surface-variant">Jejak perubahan aturan berdasarkan waktu efektif.</p>
                            </div>
                            <div class="mt-3 overflow-hidden rounded-lg border border-outline-variant bg-surface-container-lowest">
                                @if ($historyEntries->isNotEmpty())
                                    <div class="hidden grid-cols-12 gap-4 border-b border-outline-variant bg-surface-container-low px-4 py-2 text-label-sm uppercase tracking-wide text-on-surface-variant md:grid" aria-hidden="true">
                                        <span class="col-span-4">Aturan &amp; Periode</span>
                                        <span class="col-span-4">Perubahan</span>
                                        <span class="col-span-2 text-center">Status</span>
                                        <span class="col-span-2 text-center">Aksi</span>
                                    </div>

                                    <div class="divide-y divide-outline-variant">
                                        @foreach ($historyEntries as $entry)
                                            <article wire:key="history-{{ $entry['revision_key'] }}" data-testid="history-{{ $entry['revision_key'] }}" class="grid min-w-0 gap-3 px-3.5 py-3 transition-colors hover:bg-surface-container-low/70 md:grid-cols-12 md:items-start md:gap-4 md:px-4">
                                                <div class="min-w-0 md:col-span-4">
                                                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                                                        <h4 class="min-w-0 font-label-lg text-on-surface">{{ $entry['scope_label'] }}</h4>
                                                        <span class="shrink-0 rounded-full px-2 py-0.5 text-label-sm {{ $scopeBadgeClass($entry['scope_badge']) }}">{{ $entry['scope_badge'] }}</span>
                                                        @if ($entry['is_inactive_unit'])
                                                            <span class="shrink-0 rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">Unit Nonaktif</span>
                                                        @endif
                                                    </div>
                                                    <p class="mt-1.5 flex min-w-0 items-center gap-1.5 text-body-sm text-on-surface-variant">
                                                        <span class="material-symbols-outlined shrink-0 text-[17px]" aria-hidden="true">calendar_month</span>
                                                        <span class="min-w-0">{{ $entry['effective_from'] }} — {{ $entry['effective_until'] }}</span>
                                                    </p>
                                                </div>

                                                <div class="min-w-0 border-t border-outline-variant/60 pt-2.5 md:col-span-4 md:border-l md:border-t-0 md:py-0 md:pl-4">
                                                    <p class="flex min-w-0 items-center gap-1.5 text-body-sm font-medium text-on-surface">
                                                        <span class="material-symbols-outlined shrink-0 text-[17px] text-on-surface-variant" aria-hidden="true">person</span>
                                                        <span class="truncate">{{ $entry['actor'] }}</span>
                                                    </p>
                                                    <p class="mt-1 break-words text-body-sm leading-relaxed text-on-surface-variant">{{ $entry['reason'] }}</p>
                                                </div>

                                                <div class="flex min-w-0 items-center justify-between gap-2 border-t border-outline-variant/60 pt-2.5 md:col-span-2 md:justify-center md:border-l md:border-t-0 md:py-0 md:pl-4">
                                                    <span class="text-label-sm text-on-surface-variant md:hidden">Status</span>
                                                    <span class="shrink-0 rounded-full px-2 py-0.5 text-label-sm {{ $statusBadgeClass($entry['status']) }}">{{ $entry['status'] }}</span>
                                                </div>

                                                <div class="flex min-w-0 items-center justify-between gap-2 border-t border-outline-variant/60 pt-2.5 md:col-span-2 md:justify-center md:border-l md:border-t-0 md:py-0 md:pl-4">
                                                    <span class="text-label-sm text-on-surface-variant md:hidden">Aksi</span>
                                                    @if ($entry['can_delete'])
                                                        <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openDeleteConfirmation('{{ $entry['revision_key'] }}')" wire:loading.attr="disabled" wire:target="openDeleteConfirmation" data-testid="delete-future-schedule-{{ $entry['revision_key'] }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-error transition-colors hover:bg-error-container focus:outline-none focus-visible:ring-2 focus-visible:ring-error disabled:opacity-60" title="Hapus Permanen" aria-label="Hapus Permanen">
                                                            <span wire:loading.remove wire:target="openDeleteConfirmation" class="material-symbols-outlined text-[19px]" aria-hidden="true">delete</span>
                                                            <span wire:loading wire:target="openDeleteConfirmation" class="material-symbols-outlined animate-spin text-[19px]" aria-hidden="true">progress_activity</span>
                                                        </button>
                                                    @else
                                                        <span class="text-body-md text-outline" aria-label="Tidak ada aksi">—</span>
                                                    @endif
                                                </div>
                                            </article>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="px-4 py-5 text-body-md text-on-surface-variant">Belum ada riwayat perubahan.</p>
                                @endif
                            </div>
                        </section>
                    </div>
                @elseif ($selectedGroup->schedule_mode->value === 'shift')
                    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest" data-testid="allowed-shift-panel" aria-labelledby="allowed-shift-title">
                        <div class="flex flex-col gap-3 border-b border-outline-variant bg-surface-container-low px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-5">
                            <div>
                                <h3 id="allowed-shift-title" class="text-title-lg font-title-lg text-on-surface">Shift yang Diizinkan</h3>
                                <p class="mt-1 text-body-sm text-on-surface-variant">Pilih Master Shift yang boleh dipilih pegawai kelompok {{ $selectedGroup->name }}.</p>
                            </div>
                            @can('update', $selectedGroup)
                                <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="openAllowedShiftForm" data-testid="manage-allowed-shifts-button" class="inline-flex min-h-11 w-fit shrink-0 items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary transition-colors hover:bg-primary/90 focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary">
                                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">tune</span><span>Atur Shift</span>
                                </button>
                            @endcan
                        </div>

                        @error('allowed_shifts')
                            <div class="border-b border-outline-variant bg-error-container px-4 py-3 text-body-sm text-on-error-container sm:px-5" role="alert">{{ $message }}</div>
                        @enderror

                        <div class="px-4 py-4 sm:px-5">
                            @if ($allowedShiftConfig->isEmpty())
                                <p data-testid="allowed-shift-empty" class="rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">Belum ada shift yang diizinkan untuk kelompok ini. Tanpa konfigurasi ini pegawai kelompok ini tidak memiliki shift yang dapat dipilih pada PWA.</p>
                            @else
                                <ul class="flex flex-wrap gap-2" data-testid="allowed-shift-list">
                                    @foreach ($allowedShiftConfig as $shift)
                                        <li wire:key="allowed-shift-{{ $shift->id }}" class="inline-flex max-w-full flex-wrap items-center gap-2 rounded-xl border border-outline-variant bg-white px-3 py-2">
                                            <span class="whitespace-nowrap rounded-full bg-secondary-container px-2 py-0.5 text-label-sm text-on-secondary-container">{{ $shift->code }}</span>
                                            <span class="min-w-0 truncate text-body-sm text-on-surface">{{ $shift->name }}</span>
                                            <span class="whitespace-nowrap text-label-sm text-on-surface-variant">{{ $shiftTimeLabel($shift) }}</span>
                                            <span class="whitespace-nowrap rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">{{ $shiftScopeLabel($shift) }}</span>
                                            @unless ($shift->is_active)
                                                <span class="whitespace-nowrap rounded-full bg-error-container px-2 py-0.5 text-label-sm text-on-error-container">Nonaktif</span>
                                            @endunless
                                        </li>
                                    @endforeach
                                </ul>
                                <p class="mt-3 text-body-sm text-on-surface-variant">Perubahan konfigurasi tidak mengubah histori absensi maupun jadwal yang sudah tersimpan.</p>
                            @endif
                        </div>
                    </section>
                @else
                    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
                        <p class="text-body-md text-on-surface-variant">Kelompok ini tidak memerlukan pengaturan jadwal reguler.</p>
                    </section>
                @endif
            @else
                <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
                    <p class="text-body-md text-on-surface-variant">Belum ada kelompok absensi aktif yang dapat diatur.</p>
                </section>
            @endif
        </main>
    </div>

    @if ($isFormOpen && $selectedGroup)
        <div class="fixed inset-0 z-[80] overflow-y-auto bg-on-surface/50 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="group-schedule-form-title" wire:click.self="closeForm" data-testid="schedule-form-modal" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.effectiveFrom?.focus())" @keydown.escape.window="$wire.closeForm()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="flex max-h-full w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="flex shrink-0 items-start justify-between gap-3 border-b border-outline-variant bg-surface-container-low px-5 py-3">
                        <div>
                            <h2 id="group-schedule-form-title" class="text-headline-sm text-on-surface">{{ $isRevisionForm ? 'Edit Aturan Jam Kerja' : 'Tambah Aturan Jam Kerja' }}</h2>
                            <p class="mt-0.5 text-body-sm text-on-surface-variant">{{ $isRevisionForm ? 'Perbarui jadwal scope ini. Riwayat aturan tetap dipertahankan.' : 'Tentukan scope, tanggal berlaku, dan jadwal tujuh hari.' }}</p>
                        </div>
                        <button type="button" wire:click="closeForm" class="rounded-lg p-1 text-on-surface-variant hover:text-error focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary" aria-label="Tutup form">
                            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span>
                        </button>
                    </div>

                    <form wire:submit="preview" class="min-h-0 flex-1 overflow-y-auto px-5 py-4">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <p class="text-label-md text-on-surface">Kelompok Pegawai</p>
                                <p class="mt-1 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface">{{ $selectedGroup->name }}</p>
                            </div>
                            <label class="text-label-md text-on-surface">Unit Sekolah
                                <select wire:model.live="formUnitId" data-testid="scope-select" class="mt-1 block w-full rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface focus:border-primary focus:ring-2 focus:ring-primary">
                                    <option value="">Semua Unit</option>
                                    @foreach ($activeUnits as $unit)
                                        <option value="{{ $unit->id }}" @selected((string) $formUnitId === (string) $unit->id)>{{ $unit->displayLabel() }}</option>
                                    @endforeach
                                </select>
                                @error('formUnitId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </label>
                        </div>

                        @if ($scopeNotice !== '')
                            <p class="mt-3 rounded-lg bg-tertiary-fixed px-3 py-2 text-body-sm text-on-tertiary-fixed" role="status">{{ $scopeNotice }}</p>
                        @endif

                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <label class="text-label-md text-on-surface">Tanggal Mulai Berlaku
                                <input x-ref="effectiveFrom" type="date" wire:model="effectiveFrom" min="{{ $today }}" class="mt-1 block w-full rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface focus:border-primary focus:ring-2 focus:ring-primary">
                                @error('effectiveFrom')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                                @error('effective_from')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </label>
                            <label class="text-label-md text-on-surface">Alasan Perubahan
                                <input type="text" wire:model="changeReason" maxlength="1000" class="mt-1 block w-full rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface placeholder:text-outline focus:border-primary focus:ring-2 focus:ring-primary" placeholder="Contoh: Penetapan awal jam kerja">
                                @error('changeReason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                                @error('change_reason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                            </label>
                        </div>

                        <section class="mt-4 border-t border-outline-variant pt-4" data-testid="seven-day-section">
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h3 class="text-headline-sm text-on-surface">Pengaturan Tujuh Hari</h3>
                                    <p class="mt-0.5 text-body-sm text-on-surface-variant">Atur jadwal kerja setiap hari. Sabtu dan Minggu bisa berbeda.</p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" wire:click="copyMondayToWeekdays" wire:loading.attr="disabled" wire:target="copyMondayToWeekdays" data-testid="copy-weekday-button" class="inline-flex items-center rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60">
                                        <span wire:loading.remove wire:target="copyMondayToWeekdays">Salin Jam Senin–Jumat</span>
                                        <span wire:loading wire:target="copyMondayToWeekdays">Menyalin...</span>
                                    </button>
                                    @if ($formUnitId !== null)
                                        <button type="button" wire:click="copyFromGlobal" wire:loading.attr="disabled" wire:target="copyFromGlobal" data-testid="copy-global-button" class="inline-flex items-center rounded-lg border border-secondary px-3 py-2 text-label-md text-secondary hover:bg-surface-container-low focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60">
                                            <span wire:loading.remove wire:target="copyFromGlobal">Salin dari Semua Unit</span>
                                            <span wire:loading wire:target="copyFromGlobal">Menyalin...</span>
                                        </button>
                                    @endif
                                </div>
                            </div>

                            @if ($copyMessage !== '')
                                <p class="mt-3 rounded-lg bg-secondary-container px-3 py-2 text-body-sm text-on-secondary-container" role="status">{{ $copyMessage }}</p>
                            @endif
                            @error('days')<p class="mt-3 rounded-lg bg-error-container px-3 py-2 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                            @error('work_shift_id')<p class="mt-2 rounded-lg bg-error-container px-3 py-2 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror

                            <div class="mt-3 hidden px-3 pb-2 text-xs font-medium uppercase tracking-wide text-on-surface-variant sm:flex sm:items-center sm:gap-2" aria-hidden="true" data-testid="day-row-header">
                                <span class="w-16 shrink-0">HARI</span>
                                <span class="w-24 shrink-0">STATUS</span>
                                <span class="min-w-0 flex-1">SHIFT</span>
                            </div>

                            <div class="space-y-1.5">
                                @foreach ($days as $index => $day)
                                    <div wire:key="schedule-day-{{ $day['weekday'] }}" data-testid="form-day-{{ $day['weekday'] }}" class="flex flex-col gap-2 rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 sm:flex-row sm:items-center sm:gap-2">
                                        <div class="flex w-16 shrink-0 items-center">
                                            <p class="text-body-md font-medium text-on-surface">{{ $weekdayLabels[$day['weekday']] }}</p>
                                            <input type="hidden" wire:model="days.{{ $index }}.weekday">
                                        </div>
                                        <label class="flex w-24 shrink-0 items-center gap-2 text-body-md text-on-surface">
                                            <input type="checkbox" wire:model.live="days.{{ $index }}.is_working_day" class="rounded border-outline-variant text-primary focus:ring-primary">
                                            <span>{{ $day['is_working_day'] ? 'Masuk' : 'Libur' }}</span>
                                        </label>
                                        <div class="min-w-0 flex-1">
                                            <select wire:model.live="days.{{ $index }}.work_shift_id" @disabled(! $day['is_working_day']) class="block w-full rounded-lg border border-outline-variant bg-surface-container-lowest px-3 py-2 text-body-md text-on-surface disabled:bg-surface-container-low disabled:text-on-surface-variant" aria-label="Shift {{ $weekdayLabels[$day['weekday']] }}">
                                                <option value="">{{ $day['is_working_day'] ? 'Pilih shift' : '—' }}</option>
                                                @foreach ($formShifts as $shift)
                                                    <option value="{{ $shift->id }}" @selected((string) $day['work_shift_id'] === (string) $shift->id)>{{ $shiftOptionLabel($shift) }}</option>
                                                @endforeach
                                            </select>
                                            @error("days.$index.work_shift_id")<p class="mt-0.5 text-body-sm text-error">{{ $message }}</p>@enderror
                                            @php($selectedShift = $day['work_shift_id'] === '' ? null : $formShifts->firstWhere('id', (int) $day['work_shift_id']))
                                            @if ($day['is_working_day'] && $selectedShift)
                                                <p class="mt-1 text-body-sm text-on-surface-variant" data-testid="day-tolerance-{{ $day['weekday'] }}">Toleransi: {{ $selectedShift->late_tolerance_minutes }} menit</p>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <p class="mt-3 rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface-variant">Butuh jam baru? <a href="{{ route('work-shifts.index') }}" class="font-label-md text-primary underline">Buka Master Shift</a> dan buat shift aktif untuk scope ini. Shift yang sudah digunakan tidak akan diubah.</p>
                        </section>

                        <div class="sticky bottom-0 z-10 mt-4 flex flex-col-reverse gap-2 border-t border-outline-variant bg-surface-container-lowest py-3 sm:flex-row sm:justify-end" data-testid="form-footer">
                            <button type="button" wire:click="closeForm" wire:loading.attr="disabled" class="rounded-lg border border-outline-variant px-4 py-2 text-label-md text-on-surface hover:bg-surface-container-low disabled:opacity-60">Batal</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="preview" @disabled($isConfirmationOpen) class="inline-flex items-center justify-center rounded-lg bg-primary px-4 py-2 font-label-md text-on-primary disabled:opacity-60">
                                <span wire:loading.remove wire:target="preview">Simpan &amp; Preview</span>
                                <span wire:loading wire:target="preview">Menyiapkan pratinjau...</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if ($isAllowedShiftFormOpen && $selectedGroup)
        @php($allowedShiftHistory = $allowedShiftConfig->where('is_active', false)->values())
        <div class="fixed inset-0 z-[90] overflow-y-auto bg-on-surface/50 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="allowed-shift-form-title" wire:click.self="closeAllowedShiftForm" data-testid="allowed-shift-modal" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.close?.focus())" @keydown.escape.window="$wire.closeAllowedShiftForm()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="flex max-h-full w-full max-w-4xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="flex shrink-0 items-start justify-between gap-3 border-b border-outline-variant bg-surface-container-low px-5 py-4">
                        <div>
                            <h2 id="allowed-shift-form-title" class="text-headline-sm text-on-surface">Atur Shift yang Diizinkan</h2>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <span class="whitespace-nowrap rounded-full bg-secondary-container px-2.5 py-1 text-label-sm text-on-secondary-container">{{ $selectedGroup->name }}</span>
                                <span class="whitespace-nowrap rounded-full bg-primary-fixed px-2.5 py-1 text-label-sm text-on-primary-fixed">Mode Shift</span>
                            </div>
                            <p class="mt-2 text-body-sm text-on-surface-variant">Centang shift yang boleh dipilih pegawai kelompok ini. Daftar ini menjadi sumber izin eksplisit, bukan berdasarkan nama shift.</p>
                        </div>
                        <button x-ref="close" type="button" wire:click="closeAllowedShiftForm" class="rounded-lg p-1 text-on-surface-variant hover:text-error focus:outline-none ring-inset focus-visible:ring-2 focus-visible:ring-primary" aria-label="Tutup form Atur Shift">
                            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span>
                        </button>
                    </div>

                    <form wire:submit="saveAllowedShifts" class="min-h-0 flex-1 overflow-y-auto px-5 py-4">
                        <section aria-labelledby="allowed-shift-order-title" data-testid="allowed-shift-order-section">
                            <div class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                <h3 id="allowed-shift-order-title" class="text-title-md font-title-md text-on-surface">Urutan Shift PWA</h3>
                                <p class="text-body-sm text-on-surface-variant">Gunakan tombol Naik/Turun. Perubahan tersimpan hanya setelah menekan Simpan.</p>
                            </div>

                            @if ($orderedAllowedShiftOptions->isEmpty())
                                <p class="mt-3 rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant" data-testid="allowed-shift-order-empty">Belum ada shift yang dipilih. Pilih Master Shift aktif dari daftar di bawah.</p>
                            @else
                                <ol class="mt-3 divide-y divide-outline-variant overflow-hidden rounded-xl border border-outline-variant" data-testid="allowed-shift-order-list">
                                    @foreach ($orderedAllowedShiftOptions as $shift)
                                        @php($isReleased = in_array((string) $shift->id, $releasedAllowedShiftIds, true))
                                        <li wire:key="ordered-allowed-shift-{{ $shift->id }}" data-testid="ordered-allowed-shift-{{ $shift->id }}" class="flex flex-col gap-3 px-3 py-3 sm:flex-row sm:items-center sm:px-4">
                                            <div class="flex min-w-0 flex-1 items-start gap-3">
                                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary-fixed font-numeric-data text-label-md text-on-primary-fixed" aria-label="Posisi {{ $loop->iteration }}">{{ $loop->iteration }}</span>
                                                @if ($shift->is_active)
                                                    <input type="checkbox" wire:model.live="allowedShiftIds" value="{{ $shift->id }}" data-testid="allowed-shift-checkbox-{{ $shift->id }}" class="mt-1 shrink-0 rounded border-outline-variant text-primary focus:ring-primary" aria-label="Izinkan {{ $shift->name }}">
                                                @endif
                                                <div class="min-w-0 flex-1">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span class="break-words font-label-md text-on-surface">{{ $shift->name }}</span>
                                                        <span class="inline-flex shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-label-sm {{ $shift->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">{{ $shift->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                                        @if ($isReleased)
                                                            <span class="inline-flex shrink-0 whitespace-nowrap rounded-full bg-tertiary-fixed px-2 py-0.5 text-label-sm text-on-tertiary-fixed">Akan dilepas</span>
                                                        @endif
                                                    </div>
                                                    <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                                        <span class="inline-flex shrink-0 whitespace-nowrap rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">{{ $shiftScopeLabel($shift) }}</span>
                                                        <span class="shrink-0 whitespace-nowrap text-label-sm text-on-surface-variant">{{ $shiftTimeLabel($shift) }}</span>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="grid shrink-0 grid-cols-2 gap-2 sm:flex" aria-label="Ubah posisi {{ $shift->name }}">
                                                <button type="button" wire:click="moveAllowedShiftUp({{ $shift->id }})" wire:loading.attr="disabled" @disabled($loop->first) data-testid="move-allowed-shift-up-{{ $shift->id }}" class="inline-flex min-h-10 items-center justify-center gap-1 whitespace-nowrap rounded-lg border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-40">
                                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_upward</span>Naik
                                                </button>
                                                <button type="button" wire:click="moveAllowedShiftDown({{ $shift->id }})" wire:loading.attr="disabled" @disabled($loop->last) data-testid="move-allowed-shift-down-{{ $shift->id }}" class="inline-flex min-h-10 items-center justify-center gap-1 whitespace-nowrap rounded-lg border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-40">
                                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_downward</span>Turun
                                                </button>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif
                        </section>

                        <section class="mt-5 border-t border-outline-variant pt-4" aria-labelledby="active-allowed-shift-title">
                            <div class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                <h3 id="active-allowed-shift-title" class="text-title-md font-title-md text-on-surface">Master Shift Aktif Belum Dipilih</h3>
                                <p class="text-body-sm text-on-surface-variant">Shift yang dipilih akan ditambahkan pada posisi terakhir.</p>
                            </div>

                            @if ($activeShiftOptions->isEmpty())
                                <p class="mt-3 rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">Belum ada Master Shift aktif. Tambahkan shift terlebih dahulu melalui halaman Master Shift.</p>
                            @elseif ($unselectedActiveShiftOptions->isEmpty())
                                <p class="mt-3 rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">Semua Master Shift aktif sudah dipilih.</p>
                            @else
                                <div class="mt-3 divide-y divide-outline-variant rounded-xl border border-outline-variant" data-testid="unselected-allowed-shift-list">
                                    @foreach ($unselectedActiveShiftOptions as $shift)
                                        <label wire:key="allowed-shift-option-{{ $shift->id }}" class="flex cursor-pointer items-start gap-3 px-3 py-3 hover:bg-surface-container-low sm:px-4">
                                            <input type="checkbox" wire:model.live="allowedShiftIds" value="{{ $shift->id }}" data-testid="allowed-shift-checkbox-{{ $shift->id }}" class="mt-0.5 shrink-0 rounded border-outline-variant text-primary focus:ring-primary">
                                            <span class="min-w-0 flex-1">
                                                <span class="flex flex-wrap items-center gap-1.5">
                                                    <span class="inline-flex shrink-0 whitespace-nowrap rounded-full bg-secondary-container px-2 py-0.5 text-label-sm text-on-secondary-container">{{ $shift->code }}</span>
                                                    <span class="min-w-0 break-words font-label-md text-on-surface">{{ $shift->name }}</span>
                                                    <span class="inline-flex shrink-0 whitespace-nowrap rounded-full bg-primary-fixed px-2 py-0.5 text-label-sm text-on-primary-fixed">Aktif</span>
                                                </span>
                                                <span class="mt-1 flex flex-wrap items-center gap-1.5">
                                                    <span class="inline-flex shrink-0 whitespace-nowrap rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">{{ $shiftScopeLabel($shift) }}</span>
                                                    <span class="shrink-0 whitespace-nowrap text-label-sm text-on-surface-variant">{{ $shiftTimeLabel($shift) }}</span>
                                                </span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif

                            @error('allowedShiftIds.*')
                                <p class="mt-2 rounded-lg bg-error-container px-3 py-2 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>
                            @enderror
                            @error('orderedAllowedShiftIds.*')
                                <p class="mt-2 rounded-lg bg-error-container px-3 py-2 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>
                            @enderror
                        </section>

                        @if ($allowedShiftHistory->isNotEmpty())
                            <section class="mt-5 border-t border-outline-variant pt-4" aria-labelledby="historical-allowed-shift-title" data-testid="allowed-shift-history">
                                <div class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                    <h3 id="historical-allowed-shift-title" class="text-title-md font-title-md text-on-surface">Riwayat Shift Nonaktif</h3>
                                    <p class="text-body-sm text-on-surface-variant">Tetap tersimpan agar konfigurasi historis dikenali. Lepaskan hanya jika memang tidak diperlukan.</p>
                                </div>
                                <div class="mt-3 divide-y divide-outline-variant rounded-xl border border-outline-variant">
                                    @foreach ($allowedShiftHistory as $shift)
                                        @php($isReleased = in_array((string) $shift->id, $releasedAllowedShiftIds, true))
                                        <div wire:key="historical-allowed-shift-{{ $shift->id }}" class="flex flex-col gap-2 px-3 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-4">
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="whitespace-nowrap rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">{{ $shift->code }}</span>
                                                    <span class="min-w-0 truncate font-label-md text-on-surface">{{ $shift->name }}</span>
                                                    <span class="whitespace-nowrap rounded-full bg-error-container px-2 py-0.5 text-label-sm text-on-error-container">Nonaktif</span>
                                                    @if ($isReleased)
                                                        <span class="whitespace-nowrap rounded-full bg-tertiary-fixed px-2 py-0.5 text-label-sm text-on-tertiary-fixed">Akan dilepas</span>
                                                    @endif
                                                </div>
                                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                                    <span class="whitespace-nowrap rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">{{ $shiftScopeLabel($shift) }}</span>
                                                    <span class="whitespace-nowrap text-label-sm text-on-surface-variant">{{ $shiftTimeLabel($shift) }}</span>
                                                </div>
                                            </div>
                                            <button type="button" wire:click="toggleAllowedShiftRelease({{ $shift->id }})" wire:loading.attr="disabled" data-testid="toggle-release-allowed-shift-{{ $shift->id }}" class="inline-flex min-h-10 w-fit shrink-0 items-center rounded-lg border px-3 py-1.5 text-label-md {{ $isReleased ? 'border-primary text-primary hover:bg-surface-container-low' : 'border-outline-variant text-on-surface hover:bg-surface-container-low' }} disabled:opacity-60">
                                                {{ $isReleased ? 'Batalkan Lepas' : 'Lepaskan' }}
                                            </button>
                                        </div>
                                    @endforeach
                                </div>
                            </section>
                        @endif

                        @error('allowed_shifts')
                            <p class="mt-3 rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>
                        @enderror

                        <div class="sticky bottom-0 z-10 mt-4 flex flex-col-reverse gap-2 border-t border-outline-variant bg-surface-container-lowest py-3 sm:flex-row sm:justify-end" data-testid="allowed-shift-form-footer">
                            <button type="button" wire:click="closeAllowedShiftForm" wire:loading.attr="disabled" class="rounded-lg border border-outline-variant px-4 py-2 text-label-md text-on-surface hover:bg-surface-container-low disabled:opacity-60">Batal</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveAllowedShifts" data-testid="save-allowed-shifts-button" class="inline-flex items-center justify-center rounded-lg bg-primary px-4 py-2 font-label-md text-on-primary disabled:opacity-60">
                                <span wire:loading.remove wire:target="saveAllowedShifts">Simpan</span>
                                <span wire:loading wire:target="saveAllowedShifts">Menyimpan...</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if ($isDetailOpen && $selectedGroup)
        <div class="fixed inset-0 z-[85] overflow-y-auto bg-on-surface/50 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="group-schedule-detail-title" wire:click.self="closeDetail" data-testid="schedule-detail-modal" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.close?.focus())" @keydown.escape.window="$wire.closeDetail()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="flex max-h-full w-full max-w-4xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="flex shrink-0 items-start justify-between gap-3 border-b border-outline-variant bg-surface-container-low px-5 py-4">
                        <div>
                            <h2 id="group-schedule-detail-title" class="text-headline-sm text-on-surface">Detail Jadwal · {{ $detail['scope_label'] }}</h2>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <span class="rounded-full px-2.5 py-1 text-label-sm {{ $scopeBadgeClass($detail['scope_badge']) }}">{{ $detail['scope_badge'] }}</span>
                                <span class="rounded-full px-2.5 py-1 text-label-sm {{ $statusBadgeClass($detail['status']) }}">{{ $detail['status'] }}</span>
                                <span class="text-body-sm text-on-surface-variant">{{ $selectedGroup->name }} · Mulai {{ $detail['effective_from'] }}</span>
                            </div>
                        </div>
                        <button x-ref="close" type="button" wire:click="closeDetail" class="rounded-lg p-1 text-on-surface-variant hover:text-error" aria-label="Tutup detail">
                            <span class="material-symbols-outlined" aria-hidden="true">close</span>
                        </button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
                        @if ($detail['days'] !== [])
                            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($detail['days'] as $day)
                                    <article data-testid="modal-detail-day-{{ $day['weekday'] }}" class="rounded-xl border p-3 {{ $day['weekday'] === 6 ? 'border-secondary bg-secondary-container/40' : ($day['weekday'] === 7 ? 'border-outline-variant bg-surface-container-low' : 'border-outline-variant') }}">
                                        <div class="flex items-center justify-between gap-2">
                                            <h3 class="font-label-lg text-on-surface">{{ $day['day'] }}</h3>
                                            <span class="rounded-full px-2 py-0.5 text-label-sm {{ $day['is_working_day'] ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $day['is_working_day'] ? 'Masuk' : 'Libur' }}</span>
                                        </div>
                                        @if ($day['is_working_day'])
                                            <p class="mt-2 font-label-lg text-on-surface">{{ $day['time'] }}</p>
                                            <p class="truncate text-body-sm text-on-surface-variant">{{ $day['shift'] }}</p>
                                            <p class="text-body-sm text-on-surface-variant">Toleransi {{ $day['late_tolerance_minutes'] }} menit</p>
                                        @else
                                            <p class="mt-2 text-body-sm text-on-surface-variant">Tidak ada jam kerja.</p>
                                        @endif
                                        @if ($day['note'] !== '')
                                            <p class="mt-1 text-body-sm text-on-surface-variant">{{ $day['note'] }}</p>
                                        @endif
                                    </article>
                                @endforeach
                            </div>
                        @else
                            <p class="rounded-xl bg-surface-container-low p-4 text-body-md text-on-surface-variant">Belum ada jadwal efektif untuk scope ini pada tanggal acuan.</p>
                        @endif

                        @if ($detail['history'] !== [])
                            <section>
                                <h3 class="text-title-md font-title-md text-on-surface">Riwayat Perubahan</h3>
                                <div class="mt-3 divide-y divide-outline-variant rounded-xl border border-outline-variant">
                                    @foreach ($detail['history'] as $entry)
                                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                                            <div>
                                                <p class="font-label-md text-on-surface">{{ $entry['effective_from'] }}</p>
                                                <p class="text-body-sm text-on-surface-variant">{{ $entry['reason'] }}</p>
                                            </div>
                                            <span class="rounded-full px-2.5 py-1 text-label-sm {{ $statusBadgeClass($entry['status']) }}">{{ $entry['status'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </section>
                        @endif
                    </div>
                    <div class="shrink-0 border-t border-outline-variant px-5 py-4">
                        <button type="button" wire:click="closeDetail" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg text-on-surface">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isDeleteConfirmationOpen && $deleteConfirmationSummary !== [])
        <div class="fixed inset-0 z-[95] overflow-y-auto bg-inverse-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="delete-future-schedule-title" wire:click.self="cancelDeleteConfirmation" data-testid="delete-future-schedule-modal" x-data x-init="$nextTick(() => $refs.cancel.focus())" @keydown.escape.window="$wire.cancelDeleteConfirmation()">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-lg overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="border-b border-outline-variant px-5 py-4">
                        <h2 id="delete-future-schedule-title" class="text-headline-sm text-on-surface">Hapus Aturan Masa Depan</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">{{ $deleteConfirmationSummary['scope_label'] }} · Mulai {{ $deleteConfirmationSummary['effective_from'] }}</p>
                    </div>
                    <div class="p-5">
                        <p class="text-body-md text-on-surface">Hapus permanen aturan jam kerja ini? Jadwal yang belum berlaku akan dihapus dan tidak dapat dikembalikan.</p>
                        @error('deletion')<p class="mt-3 rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant px-5 py-4 sm:flex-row sm:justify-end">
                        <button x-ref="cancel" type="button" wire:click="cancelDeleteConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg text-on-surface disabled:opacity-60">Batal</button>
                        <button type="button" wire:click="confirmPermanentDeletion" wire:loading.attr="disabled" wire:target="confirmPermanentDeletion" data-testid="confirm-delete-future-schedule" class="min-h-11 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error disabled:opacity-60">
                            <span wire:loading.remove wire:target="confirmPermanentDeletion">Hapus Permanen</span>
                            <span wire:loading wire:target="confirmPermanentDeletion">Menghapus...</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($isConfirmationOpen && $confirmationSummary !== [])
        @php($confirmScopeId = $confirmationSummary['school_unit_id'] ?? null)
        @php($confirmScopeLabel = $confirmScopeId === null ? 'Semua Unit' : ($units->get($confirmScopeId)?->displayLabel() ?? 'Unit'))
        <div class="fixed inset-0 z-[90] overflow-y-auto bg-inverse-surface/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="group-schedule-confirmation-title" wire:click.self="cancelConfirmation" data-testid="schedule-confirmation-modal" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.cancel.focus())" @keydown.escape.window="$wire.cancelConfirmation()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="flex max-h-full w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
                    <div class="shrink-0 border-b border-outline-variant px-5 py-4">
                        <h2 id="group-schedule-confirmation-title" class="text-headline-sm text-on-surface">Konfirmasi Jam Kerja</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">{{ $confirmationSummary['group_name'] }} · {{ $confirmScopeLabel }} · Mulai {{ $confirmationSummary['effective_from'] }}</p>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded-full px-2.5 py-1 text-label-sm {{ $scopeBadgeClass($confirmScopeId === null ? 'Default' : 'Khusus Unit') }}">{{ $confirmScopeId === null ? 'Default' : 'Khusus Unit' }}</span>
                            <span class="rounded-full px-2.5 py-1 text-label-sm {{ $statusBadgeClass(($confirmationSummary['is_revision'] ?? false) ? 'Aktif' : 'Belum Diatur') }}">{{ ($confirmationSummary['is_revision'] ?? false) ? 'Revisi' : 'Penetapan Awal' }}</span>
                        </div>
                        <div class="divide-y divide-outline-variant rounded-xl border border-outline-variant">
                            @foreach ($confirmationSummary['days'] as $day)
                                <div class="flex flex-col justify-between gap-1 px-4 py-3 sm:flex-row">
                                    <span class="font-label-md text-on-surface">{{ $day['day'] }}</span>
                                    <span class="text-body-sm text-on-surface-variant">{{ $day['shift'] }} · {{ $day['time'] }}{{ $day['is_working_day'] ? ' · Toleransi '.$day['late_tolerance_minutes'].' menit' : '' }}</span>
                                </div>
                            @endforeach
                        </div>
                        @error('confirmation')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant px-5 py-4 sm:flex-row sm:justify-end">
                        <button x-ref="cancel" type="button" wire:click="cancelConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg text-on-surface disabled:opacity-60">Batal</button>
                        <button type="button" wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm" data-testid="confirm-button" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:opacity-60">
                            <span wire:loading.remove wire:target="confirm">Konfirmasi</span>
                            <span wire:loading wire:target="confirm">Menyimpan...</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
