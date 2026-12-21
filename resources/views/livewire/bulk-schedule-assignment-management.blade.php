<div class="space-y-6">
    <header>
        <h1 class="text-display-sm font-display-sm text-on-surface">Terapkan Template Jadwal</h1>
        <p class="mt-1 text-body-md text-on-surface-variant">Salin pola template menjadi jadwal rutin milik masing-masing pegawai.</p>
    </header>

    @if(session('success'))
        <div class="rounded-xl bg-primary-fixed px-4 py-3 text-body-md text-on-primary-fixed" role="status">{{ session('success') }}</div>
    @endif
    @foreach(['confirmation', 'employees'] as $errorKey)
        @error($errorKey)<div class="rounded-xl bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>@enderror
    @endforeach

    <nav class="grid grid-cols-2 gap-2 rounded-xl border border-outline-variant bg-surface-container-lowest p-2 sm:grid-cols-4" aria-label="Tahapan penerapan jadwal">
        @foreach([1 => 'Pilih Template', 2 => 'Pilih Pegawai', 3 => 'Periode', 4 => 'Periksa & Terapkan'] as $number => $label)
            <button type="button" wire:click="goToStep({{ $number }})" @disabled($number > $step) class="flex min-h-12 items-center gap-2 rounded-lg px-3 py-2 text-left {{ $step === $number ? 'bg-primary text-on-primary' : ($number < $step ? 'bg-primary-fixed text-on-primary-fixed' : 'text-on-surface-variant') }} disabled:cursor-not-allowed disabled:opacity-50">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full {{ $step === $number ? 'bg-on-primary text-primary' : 'bg-surface-container-high' }}">{{ $number }}</span>
                <span class="text-label-md">{{ $label }}</span>
            </button>
        @endforeach
    </nav>

    @if($step === 1)
        <section class="space-y-4" aria-labelledby="step-template-title">
            <div><h2 id="step-template-title" class="text-headline-sm text-on-surface">Pilih Template Aktif</h2><p class="mt-1 text-body-sm text-on-surface-variant">Template hanya menjadi sumber pola. Perubahan template berikutnya tidak mengubah jadwal yang telah diterapkan.</p></div>
            @error('scheduleTemplateId')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p>@enderror
            <div class="grid gap-4 lg:grid-cols-2">
                @forelse($templates as $template)
                    @php($workingDays = $template->days->where('is_working_day', true))
                    <article wire:key="bulk-template-{{ $template->id }}" class="rounded-xl border bg-surface-container-lowest p-4 sm:p-5 {{ (string) $template->id === $scheduleTemplateId ? 'border-primary ring-2 ring-primary/20' : 'border-outline-variant' }}">
                        <div class="flex items-start justify-between gap-3"><div><h3 class="text-title-lg font-title-lg text-on-surface">{{ $template->name }}</h3><p class="mt-1 text-body-sm text-on-surface-variant">{{ $template->schoolUnit?->displayLabel() ?? 'Semua Unit' }} · {{ $template->employment_type?->label() ?? 'Semua jenis pegawai' }}</p></div><span class="rounded-full bg-primary-fixed px-3 py-1 text-label-sm text-on-primary-fixed">Aktif</span></div>
                        <div class="mt-4 grid grid-cols-7 gap-1">
                            @foreach($template->days as $day)
                                <div class="rounded-lg px-1 py-2 text-center {{ $day->is_working_day ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}"><p class="text-label-sm">{{ mb_substr($weekdayLabels[$day->weekday], 0, 3) }}</p><p class="mt-1 truncate text-[11px]">{{ $day->is_working_day ? $day->workShift?->code : 'Libur' }}</p></div>
                            @endforeach
                        </div>
                        <p class="mt-3 text-body-sm text-on-surface-variant">{{ $workingDays->count() }} hari kerja · {{ $template->position_hint ?: 'Tanpa batasan posisi' }}</p>
                        <button type="button" wire:click="selectTemplate({{ $template->id }})" wire:loading.attr="disabled" class="mt-4 min-h-11 w-full rounded-xl bg-primary px-4 py-2.5 text-label-lg text-on-primary disabled:opacity-60">Pilih Template Ini</button>
                    </article>
                @empty
                    <div class="rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest p-10 text-center lg:col-span-2"><h3 class="text-title-lg text-on-surface">Tidak ada template aktif</h3><p class="mt-1 text-body-md text-on-surface-variant">Aktifkan atau buat Template Jadwal terlebih dahulu.</p><a href="{{ route('schedule-templates.index') }}" class="mt-4 inline-flex min-h-11 items-center rounded-xl bg-primary px-5 py-2.5 text-on-primary">Buka Template Jadwal</a></div>
                @endforelse
            </div>
        </section>
    @endif

    @if($step === 2)
        <section class="space-y-4" aria-labelledby="step-employees-title">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><h2 id="step-employees-title" class="text-headline-sm text-on-surface">Pilih Pegawai</h2><p class="mt-1 text-body-sm text-on-surface-variant">Pegawai multi-unit tetap tampil satu kali. Maksimal 50 pegawai dalam satu proses.</p></div><div class="rounded-full bg-primary-fixed px-4 py-2 font-label-lg text-on-primary-fixed">{{ count($selectedEmployeeIds) }} pegawai terpilih</div></div>

            <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4">
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <label class="text-label-sm text-on-surface-variant">CARI PEGAWAI<input type="search" wire:model.live.debounce.300ms="search" class="mt-1 w-full rounded-lg border-outline-variant" placeholder="Nama atau NIP pegawai..."></label>
                    <label class="text-label-sm text-on-surface-variant">UNIT<select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Unit</option>@foreach($schoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select></label>
                    <label class="text-label-sm text-on-surface-variant">JENIS PEGAWAI<select wire:model.live="employmentTypeFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Jenis</option>@foreach($employmentTypes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
                    <label class="text-label-sm text-on-surface-variant">POSISI / JABATAN<input type="search" wire:model.live.debounce.300ms="positionFilter" class="mt-1 w-full rounded-lg border-outline-variant" placeholder="Filter teks posisi..."></label>
                    <label class="text-label-sm text-on-surface-variant">STATUS<select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant"><option value="">Semua Status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3"><p class="text-body-sm text-on-surface-variant">{{ $employees->total() }} pegawai ditemukan. “Pilih halaman ini” hanya memilih halaman yang sedang tampil.</p><div class="flex gap-2"><button type="button" wire:click="selectCurrentPage" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2 text-label-md">Pilih Halaman Ini</button><button type="button" wire:click="clearSelection" class="min-h-11 rounded-xl border border-outline-variant px-4 py-2 text-label-md">Hapus Pilihan</button></div></div>
            @error('selectedEmployeeIds')<p class="rounded-lg bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p>@enderror

            <div class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
                <div class="divide-y divide-outline-variant">
                    @forelse($employees as $employee)
                        @php($selected = in_array($employee->id, $selectedEmployeeIds, true))
                        @php($units = $employee->unitAssignments->pluck('schoolUnit')->filter()->unique('id'))
                        <label wire:key="bulk-employee-{{ $employee->id }}" class="flex min-h-16 w-full cursor-pointer items-start gap-3 px-4 py-3 text-left hover:bg-surface-container-low {{ $selected ? 'bg-primary-fixed' : '' }}">
                            <input type="checkbox" wire:key="bulk-employee-checkbox-{{ $employee->id }}" data-testid="bulk-employee-checkbox-{{ $employee->id }}" wire:model.live.number="selectedEmployeeIds" value="{{ $employee->id }}" class="mt-1 rounded border-outline-variant text-primary focus:ring-primary" aria-label="Pilih {{ $employee->name }}">
                            <span class="min-w-0 flex-1"><span class="block font-label-lg text-on-surface">{{ $employee->name }}</span><span class="block text-body-sm text-on-surface-variant">{{ $employee->employee_number }} · {{ $employee->employment_type->label() }} · {{ $employee->position ?: 'Tanpa jabatan' }}</span><span class="mt-1 block text-body-sm text-on-surface-variant">{{ $units->isEmpty() ? 'Tanpa unit aktif' : $units->pluck('code')->implode(', ') }}</span></span>
                            <span class="rounded-full px-2.5 py-1 text-label-sm {{ $employee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $employee->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                        </label>
                    @empty
                        <div class="p-10 text-center text-body-md text-on-surface-variant">Tidak ada pegawai sesuai filter.</div>
                    @endforelse
                </div>
                <div class="border-t border-outline-variant p-3">{{ $employees->links(data: ['scrollTo' => false]) }}</div>
            </div>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between"><button type="button" wire:click="goToStep(1)" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5">Kembali</button><button type="button" wire:click="continueToPeriod" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary">Lanjut ke Periode</button></div>
        </section>
    @endif

    @if($step === 3)
        <section class="mx-auto max-w-3xl space-y-5 rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-6" aria-labelledby="step-period-title">
            <div><h2 id="step-period-title" class="text-headline-sm text-on-surface">Tentukan Periode</h2><p class="mt-1 text-body-sm text-on-surface-variant">Tanggal akhir tidak termasuk dalam periode jadwal. Jadwal yang sudah ada tidak akan diganti otomatis.</p></div>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="text-label-md text-on-surface">Mulai Berlaku<input type="date" wire:model.live.blur="effectiveFrom" class="mt-1 w-full rounded-lg border-outline-variant">@error('effectiveFrom')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
                <label class="text-label-md text-on-surface">Berakhir Berlaku <span class="text-on-surface-variant">(opsional)</span><input type="date" wire:model.live.blur="effectiveUntil" class="mt-1 w-full rounded-lg border-outline-variant">@error('effectiveUntil')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
            </div>
            <label class="block text-label-md text-on-surface">Alasan Penerapan<textarea wire:model="reason" rows="4" maxlength="1000" class="mt-1 w-full rounded-lg border-outline-variant" placeholder="Contoh: Penetapan jadwal guru semester genap"></textarea>@error('reason')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</label>
            <div class="rounded-xl bg-surface-container-low p-4 text-body-sm text-on-surface-variant"><strong class="text-on-surface">{{ count($selectedEmployeeIds) }} pegawai</strong> akan diperiksa. Jadwal hanya dapat diterapkan jika seluruh pegawai memenuhi ketentuan.</div>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between"><button type="button" wire:click="goToStep(2)" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5">Kembali</button><button type="button" wire:click="previewAssignment" wire:loading.attr="disabled" wire:target="previewAssignment" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="previewAssignment">Periksa Jadwal</span><span wire:loading wire:target="previewAssignment">Memeriksa pegawai...</span></button></div>
        </section>
    @endif

    @if($step === 4 && $preview !== [])
        <section class="space-y-5" aria-labelledby="step-preview-title">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><h2 id="step-preview-title" class="text-headline-sm text-on-surface">Periksa Jadwal Pegawai</h2><p class="mt-1 text-body-sm text-on-surface-variant">Pastikan seluruh pegawai dapat menerima jadwal sebelum menerapkannya.</p></div><div class="flex flex-wrap gap-2"><span class="rounded-full bg-surface-container-high px-3 py-1.5 text-label-md text-on-surface">{{ count($preview['employee_ids']) }} Pegawai Dipilih</span><span class="rounded-full bg-primary-fixed px-3 py-1.5 text-label-md text-on-primary-fixed">{{ $preview['ready_count'] }} Pegawai Bisa Diproses</span><span class="rounded-full bg-error-container px-3 py-1.5 text-label-md text-on-error-container">{{ $preview['blocker_count'] }} Pegawai Perlu Diperbaiki</span></div></div>

            <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(18rem,0.7fr)]">
                <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4"><h3 class="text-title-lg font-title-lg text-on-surface">{{ $preview['template']['name'] }}</h3><p class="mt-1 text-body-sm text-on-surface-variant">{{ count($preview['employee_ids']) }} pegawai · {{ Carbon\CarbonImmutable::parse($preview['effective_from'])->format('d-m-Y') }} — {{ $preview['effective_until'] ? Carbon\CarbonImmutable::parse($preview['effective_until'])->format('d-m-Y') : 'seterusnya' }}</p><p class="mt-3 rounded-lg bg-surface-container-low px-3 py-2 text-body-sm text-on-surface">{{ $preview['reason'] }}</p></article>
                <article class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4"><h3 class="text-title-md font-title-md text-on-surface">Pola Senin–Minggu</h3><div class="mt-3 grid grid-cols-7 gap-1">@foreach($preview['pattern_details'] as $detail)<div title="{{ $detail['shift'] }} · {{ $detail['time'] }}" class="rounded-lg px-1 py-2 text-center {{ $detail['is_working_day'] ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}"><p class="text-[11px] font-semibold">{{ mb_substr($detail['day'],0,3) }}</p><p class="mt-1 truncate text-[10px]">{{ $detail['is_working_day'] ? $detail['shift'] : 'Libur' }}</p></div>@endforeach</div></article>
            </div>

            @if(!$preview['can_apply'])
                <div class="rounded-xl border border-error/30 bg-error-container p-4 text-on-error-container"><p class="font-label-lg">Jadwal Belum Bisa Diterapkan</p><p class="mt-1 text-body-sm">Jadwal belum bisa diterapkan karena ada pegawai yang perlu diperbaiki. Perbaiki masalah pegawai tersebut atau keluarkan dari pilihan, lalu periksa kembali.</p></div>
            @endif

            <div class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
                <div class="border-b border-outline-variant bg-surface-container-low px-4 py-3"><h3 class="text-title-md font-title-md text-on-surface">Status Pegawai</h3></div>
                <div class="divide-y divide-outline-variant">
                    @foreach($preview['employees'] as $employee)
                        <article wire:key="preview-employee-{{ $employee['id'] }}" class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-start sm:justify-between"><div class="min-w-0"><p class="font-label-lg text-on-surface">{{ $employee['name'] }} <span class="font-normal text-on-surface-variant">· {{ $employee['employee_number'] }}</span></p><div class="mt-2 flex flex-wrap items-center gap-2"><span class="rounded-full px-3 py-1 text-label-sm {{ $employee['ready'] ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">{{ $employee['status_label'] }}</span><span class="text-label-sm text-on-surface-variant">{{ $employee['operation'] }}</span></div><p class="mt-2 text-body-sm text-on-surface-variant">{{ $employee['message'] }}</p></div>@if($employee['action_url'] !== null)<a href="{{ $employee['action_url'] }}" class="inline-flex min-h-10 shrink-0 items-center justify-center rounded-lg border border-outline-variant px-3 py-2 text-label-md text-on-surface hover:bg-surface-container-low">{{ $employee['action_label'] }}</a>@endif</article>
                    @endforeach
                </div>
            </div>

            @if($applicationResult !== [])
                <div class="rounded-xl border border-primary/30 bg-primary-fixed p-5 text-on-primary-fixed"><h3 class="text-title-lg font-title-lg">Jadwal Berhasil Diterapkan</h3><p class="mt-1 text-body-md">Jadwal berhasil dibuat untuk {{ $applicationResult['employee_count'] }} pegawai.</p></div>
            @endif

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between"><button type="button" wire:click="goToStep(3)" @disabled($applicationResult !== []) class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 disabled:opacity-50">Kembali</button><button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="requestApply" wire:loading.attr="disabled" wire:target="requestApply" @disabled(!$preview['can_apply'] || $applicationResult !== []) class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:cursor-not-allowed disabled:opacity-50"><span wire:loading.remove wire:target="requestApply">Terapkan Jadwal</span><span wire:loading wire:target="requestApply">Memeriksa kembali...</span></button></div>
        </section>
    @endif

    @if($isConfirmationOpen)
        <div class="fixed inset-0 z-[9999] overflow-y-auto bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="bulk-confirmation-title" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.cancel.focus())" @keydown.escape.window="$wire.cancelConfirmation()" @keydown.tab="trap($event)">
            <div class="flex min-h-full items-center justify-center"><div x-ref="dialog" class="w-full max-w-xl overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl"><div class="border-b border-outline-variant px-5 py-4"><h2 id="bulk-confirmation-title" class="text-headline-sm text-on-surface">{{ $confirmationSummary['title'] }}</h2><p class="mt-1 text-body-sm text-on-surface-variant">Jadwal hanya akan diterapkan jika seluruh pegawai tetap memenuhi ketentuan.</p></div><div class="space-y-4 p-5"><dl class="grid gap-3 sm:grid-cols-2"><div><dt class="text-label-sm text-on-surface-variant">TEMPLATE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['template'] }}</dd></div><div><dt class="text-label-sm text-on-surface-variant">JUMLAH PEGAWAI</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['employee_count'] }} pegawai</dd></div><div><dt class="text-label-sm text-on-surface-variant">PERIODE</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $confirmationSummary['period'] }}</dd></div><div><dt class="text-label-sm text-on-surface-variant">TINDAKAN</dt><dd class="mt-1 font-label-lg text-on-surface">Penetapan pertama</dd></div></dl><div class="rounded-xl bg-surface-container-low p-4"><p class="text-label-sm text-on-surface-variant">ALASAN</p><p class="mt-1 text-body-md text-on-surface">{{ $confirmationSummary['reason'] }}</p></div><p class="text-body-sm text-on-surface-variant">{{ $confirmationSummary['operation'] }}</p></div><div class="flex flex-col-reverse gap-3 border-t border-outline-variant px-5 py-4 sm:flex-row sm:justify-end"><button x-ref="cancel" type="button" wire:click="cancelConfirmation" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5">Batal</button><button type="button" wire:click="confirmApply" wire:loading.attr="disabled" wire:target="confirmApply" class="min-h-11 rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="confirmApply">Ya, Terapkan Jadwal</span><span wire:loading wire:target="confirmApply">Menerapkan seluruh jadwal...</span></button></div></div></div>
        </div>
    @endif
</div>
