<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Master Unit Sekolah</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola unit sekolah tanpa menghapus riwayat penempatan pegawai.</p>
        </div>
        <button type="button" wire:click="openCreate" class="inline-flex w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary transition-colors hover:bg-primary/90">
            <span class="material-symbols-outlined text-[20px]">add</span>
            Tambah Unit
        </button>
    </div>

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
            <p class="text-body-md text-on-surface-variant">Total Unit</p>
            <p class="mt-1 text-headline-md font-headline-md text-on-surface">{{ number_format($totalUnits, 0, ',', '.') }}</p>
        </div>
        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
            <p class="text-body-md text-on-surface-variant">Unit Aktif</p>
            <p class="mt-1 text-headline-md font-headline-md text-on-surface">{{ number_format($activeUnits, 0, ',', '.') }}</p>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="border-b border-outline-variant p-4 sm:p-5">
            <label for="unit-search" class="sr-only">Cari unit</label>
            <div class="relative max-w-md">
                <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-on-surface-variant">search</span>
                <input id="unit-search" type="search" wire:model.live.debounce.300ms="search" class="w-full rounded-xl border-outline-variant pl-10 focus:border-primary focus:ring-primary" placeholder="Cari kode atau nama unit...">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-5 py-3">Kode</th>
                        <th class="px-5 py-3">Nama Unit</th>
                        <th class="px-5 py-3 text-center">Pegawai Aktif</th>
                        <th class="px-5 py-3 text-center">Status</th>
                        <th class="px-5 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($units as $unit)
                        <tr wire:key="school-unit-{{ $unit->id }}" class="hover:bg-surface-container-low/50">
                            <td data-testid="school-unit-row-number-{{ $unit->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $units->firstItem() + $loop->index }}</td>
                            <td class="px-5 py-4 font-label-lg text-on-surface">{{ $unit->code }}</td>
                            <td class="px-5 py-4 text-body-md text-on-surface">{{ $unit->name }}</td>
                            <td class="px-5 py-4 text-center text-body-md text-on-surface">{{ $unit->active_employees_count }}</td>
                            <td class="px-5 py-4 text-center">
                                <span class="inline-flex rounded-full px-3 py-1 text-label-sm font-label-sm {{ $unit->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">
                                    {{ $unit->is_active ? 'Aktif' : 'Nonaktif' }}
                                </span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex justify-end gap-1">
                                    <button type="button" wire:click="edit({{ $unit->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Edit unit">
                                        <span class="material-symbols-outlined text-[20px]">edit</span>
                                    </button>
                                    <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="requestToggleActive({{ $unit->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="{{ $unit->is_active ? 'Nonaktifkan' : 'Aktifkan' }}">
                                        <span class="material-symbols-outlined text-[20px]">{{ $unit->is_active ? 'toggle_off' : 'toggle_on' }}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-10 text-center text-on-surface-variant">Tidak ada unit sekolah ditemukan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $units->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isFormOpen)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-on-surface/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true">
            <div class="w-full max-w-lg overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-center justify-between border-b border-outline-variant px-6 py-4">
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">{{ $unitId === null ? 'Tambah Unit Sekolah' : 'Edit Unit Sekolah' }}</h2>
                    <button type="button" wire:click="closeForm" class="rounded-lg p-1 text-on-surface-variant hover:text-error"><span class="material-symbols-outlined">close</span></button>
                </div>
                <form wire:submit="save" class="space-y-5 p-6">
                    <div>
                        <label for="unit-code" class="mb-1 block text-label-md font-label-md text-on-surface">Kode Unit <span class="text-error">*</span></label>
                        <input id="unit-code" type="text" wire:model="code" maxlength="30" class="w-full rounded-lg border-outline-variant uppercase focus:border-primary focus:ring-primary" placeholder="Contoh: SD">
                        @error('code') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="unit-name" class="mb-1 block text-label-md font-label-md text-on-surface">Nama Unit <span class="text-error">*</span></label>
                        <input id="unit-name" type="text" wire:model="name" maxlength="255" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Contoh: Sekolah Dasar">
                        @error('name') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="unit-sort-order" class="mb-1 block text-label-md font-label-md text-on-surface">Urutan</label>
                        <input id="unit-sort-order" type="number" min="1" wire:model="sortOrder" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Contoh: 1">
                        @error('sortOrder') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-3 border-t border-outline-variant pt-5">
                        <button type="button" wire:click="closeForm" class="rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-xl bg-primary px-6 py-2.5 font-label-lg text-on-primary disabled:opacity-60">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isStatusConfirmationOpen && $statusConfirmationSummary !== [])
        <div class="fixed inset-0 z-[90] overflow-y-auto bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="unit-status-confirmation-title" wire:click.self="cancelStatusConfirmation" x-data="{ focusable() { return [...$refs.dialog.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex=\'-1\'])')] }, trap(event) { const items = this.focusable(); if (!items.length) return; const first = items[0]; const last = items[items.length - 1]; if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); } } }" x-init="$nextTick(() => $refs.cancel.focus())" @keydown.escape.window="$wire.cancelStatusConfirmation()" @keydown.tab="trap($event)" data-testid="school-unit-status-modal">
            <div class="flex min-h-full items-center justify-center">
                <div x-ref="dialog" class="w-full max-w-lg rounded-2xl border border-outline-variant bg-surface-container-lowest p-5 shadow-2xl sm:p-6">
                    <div class="flex items-start gap-3">
                        <span class="flex size-11 shrink-0 items-center justify-center rounded-full {{ $statusConfirmationSummary['is_active'] ? 'bg-error-container text-error' : 'bg-primary-fixed text-primary' }}"><span class="material-symbols-outlined" aria-hidden="true">{{ $statusConfirmationSummary['is_active'] ? 'domain_disabled' : 'domain_add' }}</span></span>
                        <div><h2 id="unit-status-confirmation-title" class="text-headline-sm text-on-surface">{{ $statusConfirmationSummary['is_active'] ? 'Nonaktifkan Unit Sekolah?' : 'Aktifkan Unit Sekolah?' }}</h2><p class="mt-1 text-body-sm text-on-surface-variant">Periksa perubahan status sebelum melanjutkan.</p></div>
                    </div>
                    <dl class="mt-5 rounded-xl border border-outline-variant bg-surface-container-low p-4"><dt class="text-label-sm uppercase tracking-wide text-on-surface-variant">Unit</dt><dd class="mt-1 text-title-md font-title-md text-on-surface">{{ $statusConfirmationSummary['label'] }}</dd></dl>
                    <p class="mt-4 text-body-md text-on-surface-variant">{{ $statusConfirmationSummary['is_active'] ? 'Unit ini tidak akan tersedia untuk penempatan baru. Data penempatan pegawai dan riwayat lama tetap disimpan.' : 'Unit ini akan tersedia kembali untuk penempatan baru.' }}</p>
                    <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button x-ref="cancel" type="button" wire:click="cancelStatusConfirmation" wire:loading.attr="disabled" wire:target="confirmToggleActive" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg text-on-surface disabled:opacity-60">Batal</button>
                        <button type="button" wire:click="confirmToggleActive" wire:loading.attr="disabled" wire:target="confirmToggleActive" class="min-h-11 rounded-xl px-5 py-2.5 text-label-lg disabled:opacity-60 {{ $statusConfirmationSummary['is_active'] ? 'bg-error text-on-error' : 'bg-primary text-on-primary' }}"><span wire:loading.remove wire:target="confirmToggleActive">{{ $statusConfirmationSummary['is_active'] ? 'Nonaktifkan' : 'Aktifkan' }}</span><span wire:loading wire:target="confirmToggleActive">Menyimpan...</span></button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
