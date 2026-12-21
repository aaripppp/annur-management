<div class="space-y-6">
    <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Kalender Bersama</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Atur tanggal masuk atau libur bersama untuk kelompok pegawai reguler.</p>
        </div>
        @if ($selectedGroup && $selectedGroup->schedule_mode->value === 'regular' && $selectedGroup->is_attendance_required)
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="openAction('holiday')" @disabled($selectedDates === []) class="min-h-11 rounded-xl border border-outline-variant px-4 py-2.5 text-label-lg text-on-surface disabled:cursor-not-allowed disabled:opacity-50">
                    Atur Libur
                </button>
                <button type="button" wire:click="openAction('working')" @disabled($selectedDates === []) class="min-h-11 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-50">
                    Atur Masuk
                </button>
            </div>
        @endif
    </header>

    <div class="grid gap-6 xl:grid-cols-[20rem_minmax(0,1fr)]">
        <aside class="self-start overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest xl:sticky xl:top-24">
            <div class="border-b border-outline-variant bg-surface-container-low px-4 py-3">
                <h2 class="text-title-md font-title-md text-on-surface">Kelompok Pegawai</h2>
            </div>
            <div class="divide-y divide-outline-variant">
                @forelse ($groups as $group)
                    @php($eligible = $group->schedule_mode->value === 'regular' && $group->is_attendance_required)
                    <button type="button" wire:key="calendar-group-{{ $group->id }}" wire:click="selectGroup({{ $group->id }})" class="w-full px-4 py-3 text-left transition-colors {{ $selectedGroupId === $group->id ? 'bg-secondary-container text-on-secondary-container' : 'text-on-surface hover:bg-surface-container-low' }}">
                        <span class="block text-label-lg font-label-lg">{{ $group->name }}</span>
                        <span class="mt-0.5 block text-body-sm {{ $selectedGroupId === $group->id ? 'text-on-secondary-container' : 'text-on-surface-variant' }}">
                            {{ $eligible ? 'Kalender reguler' : ($group->schedule_mode->value === 'shift' ? 'Jadwal shift individual' : 'Tidak wajib absensi') }}
                        </span>
                    </button>
                @empty
                    <p class="px-4 py-6 text-center text-body-sm text-on-surface-variant">Belum ada kelompok aktif.</p>
                @endforelse
            </div>
        </aside>

        <section class="min-w-0 overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
            @if (! $selectedGroup)
                <div class="p-8 text-center text-body-md text-on-surface-variant">Pilih kelompok untuk melihat kalender.</div>
            @elseif ($selectedGroup->schedule_mode->value !== 'regular' || ! $selectedGroup->is_attendance_required)
                <div class="p-8 text-center">
                    <span class="material-symbols-outlined text-4xl text-on-surface-variant" data-icon="event_busy">event_busy</span>
                    <h2 class="mt-3 text-title-lg font-title-lg text-on-surface">Kalender Bersama tidak tersedia</h2>
                    <p class="mt-1 text-body-md text-on-surface-variant">{{ $selectedGroup->schedule_mode->value === 'shift' ? 'Kelompok ini mengikuti jadwal shift individual.' : 'Kelompok ini tidak diwajibkan melakukan absensi.' }}</p>
                </div>
            @else
                <div class="flex flex-col gap-3 border-b border-outline-variant bg-surface-container-low px-4 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
                        <div class="w-full sm:w-auto">
                            <label for="calendar-scope" class="mb-1 block text-label-md text-on-surface">Berlaku untuk</label>
                            <select id="calendar-scope" wire:change="selectSchoolUnit($event.target.value === '' ? null : $event.target.value)" class="min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-on-surface sm:w-48">
                                <option value="" @selected($schoolUnitId === null)>Semua Unit</option>
                                @foreach ($units as $unit)
                                    <option value="{{ $unit->id }}" @selected($schoolUnitId === $unit->id)>{{ $unit->displayLabel() }}</option>
                                @endforeach
                            </select>
                            @error('school_unit_id') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <h2 class="text-title-lg font-title-lg text-on-surface">{{ $selectedGroup->name }}</h2>
                            <p class="text-body-sm text-on-surface-variant">{{ count($selectedDates) }} tanggal dipilih · maksimal {{ \App\Services\AttendanceGroupDateRuleService::MAX_DATES }} · {{ $selectedScopeLabel }}</p>
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-2 sm:justify-end">
                        <button type="button" wire:click="previousMonth" aria-label="Bulan sebelumnya" class="grid size-11 place-items-center rounded-xl border border-outline-variant text-on-surface hover:bg-surface-container">
                            <span class="material-symbols-outlined" data-icon="chevron_left">chevron_left</span>
                        </button>
                        <span class="min-w-36 text-center text-title-md font-title-md text-on-surface">{{ $calendarTitle }}</span>
                        <button type="button" wire:click="nextMonth" aria-label="Bulan berikutnya" class="grid size-11 place-items-center rounded-xl border border-outline-variant text-on-surface hover:bg-surface-container">
                            <span class="material-symbols-outlined" data-icon="chevron_right">chevron_right</span>
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <div class="min-w-[44rem] p-3 sm:p-4">
                        <div class="grid grid-cols-7 gap-1 text-center text-label-sm text-on-surface-variant sm:gap-2">
                            @foreach (['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $weekday)
                                <div class="py-2">{{ $weekday }}</div>
                            @endforeach
                        </div>
                        <div class="grid grid-cols-7 gap-1 sm:gap-2">
                            @foreach ($calendarDays as $day)
                                @php($selectable = $day['in_month'] && ! $day['is_historic'])
                                <button
                                    type="button"
                                    wire:key="calendar-date-{{ $day['date'] }}"
                                    @if($selectable) wire:click="selectDate('{{ $day['date'] }}')" @endif
                                    @disabled(! $selectable)
                                    class="relative min-h-28 rounded-xl border p-2 text-left transition-colors {{ ! $day['in_month'] ? 'border-transparent bg-surface-container-low/50 opacity-40' : ($day['is_selected'] ? 'border-primary bg-white text-on-surface ring-2 ring-primary/20 shadow-sm' : 'border-outline-variant bg-surface-container-lowest text-on-surface hover:bg-surface-container-low') }} {{ $day['is_historic'] ? 'cursor-not-allowed opacity-60' : '' }}"
                                >
                                    <span class="flex h-7 w-7 items-center justify-center rounded-full text-label-md {{ $day['is_selected'] || $day['date'] === now(config('app.timezone'))->toDateString() ? 'bg-primary text-white shadow-sm' : 'text-on-surface' }}">{{ $day['day'] }}</span>
                                    @if ($day['in_month'])
                                        <span class="mt-2 inline-flex rounded-full px-2 py-0.5 text-label-sm {{ $day['status'] === 'Masuk' ? 'bg-primary-fixed text-on-primary-fixed' : ($day['status'] === 'Libur' ? 'bg-surface-container-high text-on-surface-variant' : 'bg-transparent text-on-surface-variant') }}">{{ $day['status'] }}</span>
                                        @if ($day['shift'])
                                            <span class="mt-0.5 block text-[11px] leading-4 text-on-surface-variant">{{ substr((string) $day['shift']->start_time, 0, 5) }}–{{ substr((string) $day['shift']->end_time, 0, 5) }}</span>
                                        @endif
                                        @if ($day['is_special'])
                                            <span class="mt-1 inline-flex rounded-full bg-secondary-container px-2 py-0.5 text-[10px] font-bold text-on-secondary-container">{{ $day['scope_caption'] }}</span>
                                        @elseif ($day['source_caption'])
                                            <span class="mt-0.5 block text-[11px] leading-4 text-on-surface-variant">{{ $day['source_caption'] }}</span>
                                        @endif
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-4 border-t border-outline-variant px-4 py-3 text-body-sm text-on-surface-variant">
                    <span class="rounded-full bg-primary-fixed px-2.5 py-1 text-on-primary-fixed">Masuk</span>
                    <span class="rounded-full bg-surface-container-high px-2.5 py-1 text-on-surface-variant">Libur</span>
                    <span class="rounded-full bg-secondary-container px-2.5 py-1 text-on-secondary-container">Aturan Bersama</span>
                    <span class="rounded-full bg-transparent px-2.5 py-1 text-on-surface-variant">Tidak Ada Jadwal</span>
                    <span>Tanggal lampau hanya dapat dilihat.</span>
                </div>
            @endif
        </section>
    </div>

    @if ($isActionModalOpen && ! $isConfirmationOpen)
        <div class="fixed inset-0 z-[80] overflow-y-auto bg-on-surface/50 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="group-calendar-action-title" wire:click.self="closeAction">
            <div class="mx-auto my-8 max-h-[calc(100vh-4rem)] w-full max-w-xl overflow-y-auto rounded-2xl bg-surface-container-lowest p-5 shadow-2xl sm:p-6">
                <h2 id="group-calendar-action-title" class="text-headline-sm font-headline-sm text-on-surface">{{ $actionType === 'holiday' ? 'Atur Libur Bersama' : 'Atur Masuk Bersama' }}</h2>
                <p class="mt-1 text-body-sm text-on-surface-variant">{{ $selectedGroup?->name }} · Berlaku untuk: {{ $selectedScopeLabel }} · {{ count($selectedDates) }} tanggal dipilih</p>

                <form wire:submit="preview" class="mt-5 space-y-4">
                    <div class="max-h-28 overflow-y-auto rounded-xl border border-outline-variant bg-surface-container-low p-3">
                        <div class="flex flex-wrap gap-2">
                            @foreach ($selectedDates as $date)
                                <span class="rounded-full bg-secondary-container px-3 py-1 text-label-sm text-on-secondary-container">{{ \Carbon\CarbonImmutable::parse($date)->translatedFormat('d M Y') }}</span>
                            @endforeach
                        </div>
                    </div>

                    @if ($actionType === 'working')
                        <div>
                            <label for="calendar-shift" class="mb-1 block text-label-md text-on-surface">Shift kerja</label>
                            <select id="calendar-shift" wire:model="workShiftId" class="min-h-11 w-full rounded-xl border-outline-variant bg-surface-container-lowest text-on-surface">
                                <option value="">Pilih shift yang tersedia</option>
                                @foreach ($shiftOptions as $option)
                                    <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                                @endforeach
                            </select>
                            @error('workShiftId') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <div>
                        <label for="calendar-reason" class="mb-1 block text-label-md text-on-surface">Alasan perubahan</label>
                        <textarea id="calendar-reason" wire:model="reason" rows="3" maxlength="1000" class="w-full rounded-xl border-outline-variant bg-surface-container-lowest text-on-surface" placeholder="Contoh: Libur kegiatan yayasan"></textarea>
                        @error('reason') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('dates') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('attendance_group_id') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('school_unit_id') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="rounded-xl border border-outline-variant bg-surface-container-low p-3 text-body-sm text-on-surface-variant">
                        Jadwal khusus perorangan tetap memiliki prioritas tertinggi. Jadwal rutin individual dapat tertimpa secara prioritas, tetapi tidak dihapus.
                    </div>

                    <div class="flex justify-end gap-3">
                        <button type="button" wire:click="closeAction" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2.5 text-label-lg text-on-surface">Batal</button>
                        <button type="submit" class="min-h-11 rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary">Lihat Dampak</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isConfirmationOpen && $confirmationSummary !== [])
        @php($dateLabels = collect($confirmationSummary['dates'])->pluck('label')->all())
        @php($dateSummary = $confirmationSummary['date_count'] === 1 ? ($dateLabels[0] ?? '-') : $confirmationSummary['date_count'].' tanggal · '.implode(', ', $dateLabels))
        @php($shiftTimes = explode('–', (string) ($confirmationSummary['shift_time'] ?? '')))
        @php($overnight = str_contains((string) ($confirmationSummary['shift_time'] ?? ''), 'Lintas Hari'))
        <div class="fixed inset-0 z-[90] overflow-y-auto bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="group-calendar-confirmation-title" wire:click.self="cancelConfirmation">
            <div class="mx-auto my-8 max-h-[calc(100vh-4rem)] w-full max-w-3xl overflow-y-auto rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start gap-3 border-b border-outline-variant bg-surface-container-lowest px-5 py-4">
                    <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary-fixed/60 text-primary" aria-hidden="true">
                        <span class="material-symbols-outlined text-[22px]">calendar_month</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h2 id="group-calendar-confirmation-title" class="text-headline-sm font-headline-sm text-on-surface">Konfirmasi {{ $confirmationSummary['rule_label'] }} Bersama</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Pastikan pengaturan sudah sesuai sebelum menyimpan.</p>
                    </div>
                    <button type="button" wire:click="cancelConfirmation" class="shrink-0 rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40" aria-label="Tutup konfirmasi">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>

                <div class="space-y-5 px-5 py-5">
                    <section>
                        <div class="mb-2.5 flex items-center gap-2">
                            <span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">tune</span>
                            <h3 class="text-label-md font-semibold text-on-surface">Ringkasan Pengaturan</h3>
                        </div>
                        <dl class="grid grid-cols-1 overflow-hidden rounded-xl border border-outline-variant/70 bg-surface-container-low/60 sm:grid-cols-2">
                            <div class="flex min-w-0 items-start gap-2.5 border-b border-outline-variant/70 px-3.5 py-3 sm:border-r">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-primary-fixed/60 text-primary" aria-hidden="true"><span class="material-symbols-outlined text-[16px]">groups</span></span>
                                <div class="min-w-0">
                                    <dt class="text-label-sm text-on-surface-variant">Kelompok</dt>
                                    <dd class="mt-0.5 break-words text-body-md font-semibold text-on-surface">{{ $confirmationSummary['group_name'] }}</dd>
                                </div>
                            </div>
                            <div class="flex min-w-0 items-start gap-2.5 border-b border-outline-variant/70 px-3.5 py-3">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-primary-fixed/60 text-primary" aria-hidden="true"><span class="material-symbols-outlined text-[16px]">domain</span></span>
                                <div class="min-w-0">
                                    <dt class="text-label-sm text-on-surface-variant">Berlaku untuk</dt>
                                    <dd class="mt-0.5 break-words text-body-md font-semibold text-on-surface">{{ $confirmationScopeLabel }}</dd>
                                </div>
                            </div>
                            <div class="flex min-w-0 items-start gap-2.5 border-b border-outline-variant/70 px-3.5 py-3 sm:border-b-0 sm:border-r">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-primary-fixed/60 text-primary" aria-hidden="true"><span class="material-symbols-outlined text-[16px]">calendar_today</span></span>
                                <div class="min-w-0">
                                    <dt class="text-label-sm text-on-surface-variant">Tanggal</dt>
                                    <dd class="mt-0.5 break-words text-body-md font-semibold text-on-surface">{{ $dateSummary }}</dd>
                                </div>
                            </div>
                            <div class="flex min-w-0 items-start gap-2.5 px-3.5 py-3">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-primary-fixed/60 text-primary" aria-hidden="true"><span class="material-symbols-outlined text-[16px]">person</span></span>
                                <div class="min-w-0">
                                    <dt class="text-label-sm text-on-surface-variant">Jumlah Pegawai</dt>
                                    <dd class="mt-0.5 break-words text-body-md font-semibold text-on-surface">{{ $confirmationSummary['member_count'] }} orang</dd>
                                </div>
                            </div>
                        </dl>
                    </section>

                    @if ($confirmationSummary['shift_label'])
                        <section class="rounded-xl border border-primary-fixed bg-primary-fixed/25 p-3.5">
                            <div class="mb-3 flex items-center gap-2 text-primary">
                                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">schedule</span>
                                <h3 class="text-label-md font-semibold">Detail Shift</h3>
                            </div>
                            <dl class="grid grid-cols-1 overflow-hidden rounded-lg bg-surface-container-lowest/70 sm:grid-cols-3">
                                <div class="min-w-0 border-b border-outline-variant/60 px-3 py-2 sm:border-b-0 sm:border-r">
                                    <dt class="text-label-sm text-on-surface-variant">Nama shift</dt>
                                    <dd class="mt-0.5 break-words text-body-md text-on-surface">{{ $confirmationSummary['shift_label'] }}</dd>
                                </div>
                                <div class="min-w-0 border-b border-outline-variant/60 px-3 py-2 sm:border-b-0 sm:border-r">
                                    <dt class="text-label-sm text-on-surface-variant">Jam masuk</dt>
                                    <dd class="mt-0.5 break-words text-body-md text-on-surface">{{ $shiftTimes[0] ?? '-' }}</dd>
                                </div>
                                <div class="min-w-0 px-3 py-2">
                                    <dt class="text-label-sm text-on-surface-variant">Jam pulang</dt>
                                    <dd class="mt-0.5 break-words text-body-md text-on-surface">
                                        {{ trim(str_replace('· Lintas Hari', '', (string) ($shiftTimes[1] ?? '-'))) }}
                                        @if ($overnight)
                                            <span class="ml-1 rounded-full bg-primary-fixed px-1.5 py-0.5 text-label-sm text-on-primary-fixed">besok</span>
                                        @endif
                                    </dd>
                                </div>
                            </dl>
                        </section>
                    @endif

                    <section>
                        <div class="mb-2 flex items-center gap-2">
                            <span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">description</span>
                            <h3 class="text-label-md font-semibold text-on-surface">Alasan</h3>
                        </div>
                        <div class="flex items-start gap-2.5 rounded-xl border border-outline-variant/70 bg-surface-container-low/60 p-3">
                            <p class="min-w-0 break-words text-body-md text-on-surface"><span class="font-semibold">Alasan:</span> {{ $confirmationSummary['reason'] }}</p>
                        </div>
                    </section>

                    <div class="flex items-start gap-2.5 rounded-xl border border-primary-fixed bg-primary-fixed/50 px-3.5 py-2.5 text-on-primary-fixed" role="status">
                        <span class="material-symbols-outlined mt-0.5 shrink-0 text-[18px]" aria-hidden="true">info</span>
                        <p class="text-body-sm">Jadwal khusus perorangan tetap berlaku jika ada.</p>
                    </div>

                    <section>
                        <div class="mb-2 flex items-center gap-2">
                            <span class="material-symbols-outlined text-[18px] text-primary" aria-hidden="true">fact_check</span>
                            <h3 class="text-label-md font-semibold text-on-surface">Perubahan yang akan diterapkan</h3>
                        </div>
                        <div class="max-h-60 overflow-y-auto rounded-xl border border-outline-variant">
                            @foreach ($confirmationSummary['dates'] as $item)
                                @php($isUnchanged = $item['before'] === $item['after'])
                                @php($isHolidayAfter = $item['after'] === 'Libur')
                                <div class="grid gap-2 border-b border-outline-variant px-3.5 py-3 last:border-b-0 sm:grid-cols-[8.5rem_minmax(0,1fr)_minmax(0,1fr)] sm:items-center sm:gap-4">
                                    <div class="min-w-0">
                                        <span class="text-label-sm text-on-surface-variant">Tanggal</span>
                                        <p class="mt-0.5 text-label-md font-semibold text-on-surface">{{ $item['label'] }}</p>
                                    </div>
                                    <div class="min-w-0">
                                        <span class="text-label-sm text-on-surface-variant">Sebelum</span>
                                        <p class="mt-0.5 break-words text-body-sm text-on-surface-variant">{{ $item['before'] }}</p>
                                    </div>
                                    <div class="min-w-0">
                                        <span class="text-label-sm text-on-surface-variant">Sesudah</span>
                                        <p class="mt-0.5 break-words rounded-lg px-2 py-1 text-body-sm font-semibold {{ $isHolidayAfter ? 'bg-secondary-container/15 text-secondary' : 'bg-primary-fixed/60 text-on-primary-fixed' }}">{{ $item['after'] }}</p>
                                        @if ($isUnchanged)
                                            <p class="mt-1 text-label-sm text-on-surface-variant">Tidak ada perubahan jadwal</p>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>

                    @error('confirmation') <p class="rounded-lg bg-error-container px-3 py-2 text-body-sm text-on-error-container">{{ $message }}</p> @enderror
                </div>

                <div class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant bg-surface-container-lowest px-5 py-4 sm:flex-row sm:justify-end">
                    <button type="button" wire:click="cancelConfirmation" class="min-h-11 rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-2.5 text-label-md font-semibold text-on-surface transition hover:bg-surface-container-low">Batal</button>
                    <button type="button" wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm" class="min-h-11 rounded-xl bg-primary px-5 py-2.5 text-label-md font-semibold text-on-primary shadow-sm transition hover:bg-primary/90 disabled:opacity-60">
                        Konfirmasi {{ $confirmationSummary['rule_type'] === 'holiday' ? 'Libur' : 'Masuk' }}
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
