<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Master Shift Kerja</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola shift global dan shift khusus unit tanpa mengubah histori jam kerja.</p>
        </div>
        <button type="button" wire:click="openCreate" class="inline-flex w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90"><span class="material-symbols-outlined text-[20px]">add</span>Tambah Shift</button>
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN<input type="search" wire:model.live.debounce.300ms="search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Kode atau nama shift..."></label>
            <label class="text-label-sm text-on-surface-variant">UNIT<select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Semua Unit</option><option value="global">Shift Global</option>@foreach ($schoolUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select></label>
            <label class="text-label-sm text-on-surface-variant">STATUS<select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Semua Status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="max-w-full overflow-x-auto"><table class="w-full min-w-[1000px] text-left">
            <thead class="border-b border-outline-variant bg-surface-container-low"><tr class="text-label-sm uppercase tracking-wider text-on-surface-variant"><th class="w-16 px-4 py-3 text-center">No</th><th class="px-5 py-3">Shift</th><th class="px-5 py-3">Scope</th><th class="px-5 py-3">Jam Kerja</th><th class="px-5 py-3 text-center">Toleransi</th><th class="px-5 py-3 text-center">Pemakaian</th><th class="px-5 py-3 text-center">Status</th><th class="px-5 py-3 text-right">Aksi</th></tr></thead>
            <tbody class="divide-y divide-outline-variant">
                @forelse ($shifts as $shift)
                    <tr wire:key="work-shift-{{ $shift->id }}" class="hover:bg-surface-container-low/50">
                        <td data-testid="work-shift-row-number-{{ $shift->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $shifts->firstItem() + $loop->index }}</td>
                        <td class="px-5 py-4"><p class="font-label-lg text-on-surface">{{ $shift->name }}</p><p class="text-body-sm text-on-surface-variant">{{ $shift->code }}</p></td>
                        <td class="px-5 py-4 text-body-md text-on-surface">{{ $shift->schoolUnit?->displayLabel() ?? 'Semua Unit' }}</td>
                        <td class="px-5 py-4 text-body-md text-on-surface">{{ substr($shift->start_time, 0, 5) }}–{{ substr($shift->end_time, 0, 5) }} @if($shift->ends_next_day)<span class="text-body-sm text-primary">(+1 hari)</span>@endif</td>
                        <td class="whitespace-nowrap px-5 py-4 text-center font-numeric-data text-body-md text-on-surface">{{ $shift->late_tolerance_minutes }} menit</td>
                        <td class="px-5 py-4 text-center text-body-md text-on-surface">{{ $shift->work_schedules_count + $shift->schedule_exceptions_count }}</td>
                        <td class="px-5 py-4 text-center"><span class="rounded-full px-3 py-1 text-label-sm {{ $shift->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $shift->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                        <td class="px-5 py-4"><div class="flex justify-end gap-1"><button type="button" wire:click="edit({{ $shift->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Edit metadata"><span class="material-symbols-outlined text-[20px]">edit</span></button><button type="button" wire:click="openStatusConfirmation({{ $shift->id }})" data-testid="work-shift-status-action-{{ $shift->id }}" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="{{ $shift->is_active ? 'Nonaktifkan shift' : 'Aktifkan shift' }}" aria-label="{{ $shift->is_active ? 'Nonaktifkan' : 'Aktifkan' }} {{ $shift->name }}"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $shift->is_active ? 'toggle_off' : 'toggle_on' }}</span></button></div></td>
                    </tr>
                @empty <tr><td colspan="8" class="px-5 py-12 text-center text-on-surface-variant">Belum ada shift yang sesuai filter.</td></tr> @endforelse
            </tbody>
        </table></div>
        <div class="border-t border-outline-variant p-4">{{ $shifts->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isStatusConfirmationOpen && $statusShift)
        @php($willActivateShift = ! $statusExpectedActive)
        <div
            class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="work-shift-status-title"
            aria-describedby="work-shift-status-description"
            data-testid="work-shift-status-modal"
            x-data
            x-init="$nextTick(() => $refs.cancelShiftStatus.focus())"
            @keydown.escape.window="$wire.closeStatusConfirmation()"
        >
            <div class="my-auto w-full max-w-lg overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-5 py-5 sm:px-6">
                    <div>
                        <h2 id="work-shift-status-title" class="text-headline-sm font-headline-sm {{ $willActivateShift ? 'text-primary' : 'text-error' }}">{{ $willActivateShift ? 'Aktifkan Shift' : 'Nonaktifkan Shift' }}</h2>
                        <p id="work-shift-status-description" class="mt-1 text-body-sm text-on-surface-variant">
                            {{ $willActivateShift ? 'Shift ini akan diaktifkan kembali dan dapat digunakan sesuai aturan existing.' : 'Shift ini akan dinonaktifkan. Riwayat penggunaan shift tetap tersimpan.' }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeStatusConfirmation" wire:loading.attr="disabled" wire:target="confirmStatusChange" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error disabled:opacity-60" aria-label="Tutup konfirmasi status shift"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <form wire:submit="confirmStatusChange" class="space-y-5 p-5 sm:p-6">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-2"><dt class="text-label-sm text-on-surface-variant">Nama Shift</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $statusShift->name }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4"><dt class="text-label-sm text-on-surface-variant">Status Saat Ini</dt><dd class="mt-1 font-label-lg text-on-surface">{{ $statusExpectedActive ? 'Aktif' : 'Nonaktif' }}</dd></div>
                        <div class="rounded-xl bg-surface-container-low p-4 sm:col-span-3"><dt class="text-label-sm text-on-surface-variant">Kode Shift</dt><dd class="mt-1 font-numeric-data text-on-surface">{{ $statusShift->code }}</dd></div>
                    </dl>

                    @error('status') <p class="rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p> @enderror
                    @error('school_unit_id') <p class="rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">{{ $message }}</p> @enderror

                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button x-ref="cancelShiftStatus" type="button" wire:click="closeStatusConfirmation" wire:loading.attr="disabled" wire:target="confirmStatusChange" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="confirmStatusChange" data-testid="confirm-work-shift-status" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-5 py-2.5 font-label-lg disabled:cursor-not-allowed disabled:opacity-60 {{ $willActivateShift ? 'bg-primary text-on-primary' : 'bg-error text-on-error' }}">
                            <span wire:loading.remove wire:target="confirmStatusChange">{{ $willActivateShift ? 'Aktifkan Shift' : 'Nonaktifkan Shift' }}</span>
                            <span wire:loading wire:target="confirmStatusChange" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="confirmStatusChange">Memproses...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isFormOpen)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-on-surface/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true">
            <div class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-center justify-between border-b border-outline-variant px-6 py-4"><h2 class="text-headline-sm text-on-surface">{{ $workShiftId ? 'Edit Metadata Shift' : 'Tambah Shift Kerja' }}</h2><button type="button" wire:click="closeForm"><span class="material-symbols-outlined">close</span></button></div>
                <form wire:submit="save" class="space-y-5 p-6">
                    <div><label class="mb-1 block text-label-md text-on-surface">Unit Sekolah</label><select wire:model="schoolUnitId" @disabled($workShiftId !== null) class="w-full rounded-lg border-outline-variant disabled:bg-surface-container-low"><option value="">Semua Unit</option>@foreach($schoolUnits->where('is_active', true) as $unit)<option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>@endforeach</select>@error('schoolUnitId')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div>
                    <div><label class="mb-1 block text-label-md">Nama Shift</label><input wire:model="name" maxlength="255" class="w-full rounded-lg border-outline-variant">@error('name')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror @if(!$workShiftId)<p class="mt-1 text-body-sm text-on-surface-variant">Kode shift dibuat otomatis dari nama.</p>@endif</div>
                    @if($workShiftId)
                        <div><label class="mb-1 block text-label-md">Kode Shift</label><input wire:model="code" maxlength="30" data-testid="work-shift-code-input" class="w-full rounded-lg border-outline-variant">@error('code')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror<p class="mt-1 text-body-sm text-on-surface-variant">Kode maksimal 30 karakter, menggunakan huruf, angka, dan tanda hubung. Kode disimpan huruf kapital dan harus unik dalam unit.</p></div>
                    @endif
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="mb-1 block text-label-md">Jam Masuk</label><input type="time" wire:model="startTime" @disabled($workShiftId !== null) class="w-full rounded-lg border-outline-variant disabled:bg-surface-container-low">@error('startTime')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div><div><label class="mb-1 block text-label-md">Jam Pulang</label><input type="time" wire:model="endTime" @disabled($workShiftId !== null) class="w-full rounded-lg border-outline-variant disabled:bg-surface-container-low">@error('endTime')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror</div></div>
                    <div>
                        <label for="late-tolerance-minutes" class="mb-1 block text-label-md text-on-surface">Toleransi Terlambat (menit)</label>
                        <input id="late-tolerance-minutes" type="number" min="0" max="1440" step="1" inputmode="numeric" wire:model="lateToleranceMinutes" data-testid="work-shift-late-tolerance-input" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                        @error('lateToleranceMinutes')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                    </div>
                    <label class="flex items-center gap-3"><input type="checkbox" wire:model="endsNextDay" @disabled($workShiftId !== null) class="rounded border-outline-variant text-primary focus:ring-primary"><span class="text-body-md">Jam pulang berada pada hari berikutnya</span></label>
                    @if($workShiftId)<p class="rounded-lg bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant">Scope dan jam shift dikunci untuk menjaga histori. Nonaktifkan shift ini lalu buat shift baru jika jam berubah.</p>@endif
                    <div class="flex justify-end gap-3 border-t border-outline-variant pt-5"><button type="button" wire:click="closeForm" class="rounded-xl border border-outline-variant px-5 py-2.5">Batal</button><button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-xl bg-primary px-6 py-2.5 text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="save">Simpan</span><span wire:loading wire:target="save">Menyimpan...</span></button></div>
                </form>
            </div>
        </div>
    @endif
</div>
