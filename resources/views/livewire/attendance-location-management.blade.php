<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Master Lokasi Absensi</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola koordinat, radius, dan unit sekolah yang dapat menggunakan lokasi absensi.</p>
        </div>
        <button type="button" wire:click="openCreate" class="inline-flex w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary transition-colors hover:bg-primary/90">
            <span class="material-symbols-outlined text-[20px]">add_location_alt</span>
            Tambah Lokasi
        </button>
    </div>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="border-b border-outline-variant p-4 sm:p-5">
            <label for="attendance-location-search" class="sr-only">Cari lokasi absensi</label>
            <div class="relative max-w-md">
                <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-on-surface-variant">search</span>
                <input id="attendance-location-search" type="search" wire:model.live.debounce.300ms="search" class="w-full rounded-xl border-outline-variant pl-10 focus:border-primary focus:ring-primary" placeholder="Cari nama lokasi...">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[1050px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-5 py-3">Nama Lokasi</th>
                        <th class="px-5 py-3">Koordinat</th>
                        <th class="px-5 py-3 text-center">Radius</th>
                        <th class="px-5 py-3">Unit Terkait</th>
                        <th class="px-5 py-3 text-center">Status</th>
                        <th class="px-5 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($locations as $location)
                        <tr wire:key="attendance-location-{{ $location->id }}" class="hover:bg-surface-container-low/50">
                            <td data-testid="attendance-location-row-number-{{ $location->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $locations->firstItem() + $loop->index }}</td>
                            <td class="px-5 py-4 font-label-lg text-on-surface">{{ $location->name }}</td>
                            <td class="whitespace-nowrap px-5 py-4 font-numeric-data text-body-sm text-on-surface">{{ $location->latitude }}, {{ $location->longitude }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-center font-numeric-data text-on-surface">{{ number_format($location->radius_meters, 0, ',', '.') }} m</td>
                            <td class="px-5 py-4">
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($location->schoolUnits as $unit)
                                        <span class="rounded-full bg-secondary-container px-2.5 py-1 text-label-sm text-on-secondary-container">{{ $unit->displayLabel() }}</span>
                                    @endforeach
                                </div>
                            </td>
                            <td class="px-5 py-4 text-center">
                                <span class="inline-flex rounded-full px-3 py-1 text-label-sm font-label-sm {{ $location->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $location->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex justify-end gap-1">
                                    <button type="button" wire:click="edit({{ $location->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Edit lokasi"><span class="material-symbols-outlined text-[20px]">edit</span></button>
                                    <button type="button" x-on:click="window.captureAnnurDialogTrigger?.($event)" wire:click="requestToggleActive({{ $location->id }})" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="{{ $location->is_active ? 'Nonaktifkan' : 'Aktifkan' }}"><span class="material-symbols-outlined text-[20px]">{{ $location->is_active ? 'toggle_off' : 'toggle_on' }}</span></button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-5 py-12 text-center text-on-surface-variant">Tidak ada lokasi absensi ditemukan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $locations->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isFormOpen)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-on-surface/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true">
            <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-center justify-between border-b border-outline-variant px-6 py-4">
                    <h2 class="text-headline-sm font-headline-sm text-on-surface">{{ $attendanceLocationId === null ? 'Tambah Lokasi Absensi' : 'Edit Lokasi Absensi' }}</h2>
                    <button type="button" wire:click="closeForm" class="rounded-lg p-1 text-on-surface-variant hover:text-error"><span class="material-symbols-outlined">close</span></button>
                </div>
                <form wire:submit="save" class="space-y-5 p-6">
                    <div>
                        <label for="location-name" class="mb-1 block text-label-md font-label-md text-on-surface">Nama Lokasi <span class="text-error">*</span></label>
                        <input id="location-name" type="text" wire:model="name" maxlength="255" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Contoh: Kampus Utama">
                        @error('name') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="location-latitude" class="mb-1 block text-label-md font-label-md text-on-surface">Latitude <span class="text-error">*</span></label>
                            <input id="location-latitude" type="number" step="0.0000001" wire:model="latitude" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-primary focus:ring-primary" placeholder="-6.2000000">
                            @error('latitude') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="location-longitude" class="mb-1 block text-label-md font-label-md text-on-surface">Longitude <span class="text-error">*</span></label>
                            <input id="location-longitude" type="number" step="0.0000001" wire:model="longitude" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-primary focus:ring-primary" placeholder="106.8166667">
                            @error('longitude') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label for="location-radius" class="mb-1 block text-label-md font-label-md text-on-surface">Radius (meter) <span class="text-error">*</span></label>
                        <input id="location-radius" type="number" min="1" max="10000" step="1" wire:model="radiusMeters" class="w-full rounded-lg border-outline-variant font-numeric-data focus:border-primary focus:ring-primary">
                        @error('radiusMeters') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </div>
                    <fieldset>
                        <legend class="mb-2 text-label-md font-label-md text-on-surface">Unit Sekolah <span class="text-error">*</span></legend>
                        <div class="grid max-h-52 grid-cols-1 gap-2 overflow-y-auto rounded-xl border border-outline-variant p-3 sm:grid-cols-2">
                            @foreach ($schoolUnits as $unit)
                                <label class="flex items-start gap-3 rounded-lg p-2 hover:bg-surface-container-low">
                                    <input type="checkbox" wire:model="schoolUnitIds" value="{{ $unit->id }}" class="mt-0.5 rounded border-outline-variant text-primary focus:ring-primary">
                                    <span><span class="block text-body-md text-on-surface">{{ $unit->displayLabel() }}</span>@unless($unit->is_active)<span class="text-body-sm text-on-surface-variant">Unit nonaktif</span>@endunless</span>
                                </label>
                            @endforeach
                        </div>
                        @error('schoolUnitIds') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                        @error('schoolUnitIds.*') <p class="mt-1 text-body-sm text-error">{{ $message }}</p> @enderror
                    </fieldset>
                    <label class="flex items-center gap-3">
                        <input type="checkbox" wire:model="isActive" class="rounded border-outline-variant text-primary focus:ring-primary">
                        <span class="text-body-md text-on-surface">Lokasi aktif</span>
                    </label>
                    <div class="flex justify-end gap-3 border-t border-outline-variant pt-5">
                        <button type="button" wire:click="closeForm" class="rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-xl bg-primary px-6 py-2.5 font-label-lg text-on-primary disabled:opacity-60"><span wire:loading.remove wire:target="save">Simpan</span><span wire:loading wire:target="save">Menyimpan...</span></button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isStatusConfirmationOpen && $statusConfirmationSummary !== [])
        <div class="fixed inset-0 z-[90] overflow-y-auto bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="location-status-confirmation-title" wire:click.self="cancelStatusConfirmation" data-testid="attendance-location-status-modal">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-lg rounded-2xl border border-outline-variant bg-surface-container-lowest p-5 shadow-2xl sm:p-6">
                    <h2 id="location-status-confirmation-title" class="text-headline-sm text-on-surface">{{ $statusConfirmationSummary['is_active'] ? 'Nonaktifkan Lokasi Absensi?' : 'Aktifkan Lokasi Absensi?' }}</h2>
                    <p class="mt-2 text-body-md text-on-surface-variant">{{ $statusConfirmationSummary['name'] }}</p>
                    <p class="mt-4 text-body-md text-on-surface-variant">{{ $statusConfirmationSummary['is_active'] ? 'Lokasi ini tidak akan memenuhi validasi GPS sampai diaktifkan kembali.' : 'Lokasi ini akan dapat digunakan kembali untuk validasi GPS.' }}</p>
                    <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                        <button type="button" wire:click="cancelStatusConfirmation" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 text-label-lg text-on-surface">Batal</button>
                        <button type="button" wire:click="confirmToggleActive" wire:loading.attr="disabled" wire:target="confirmToggleActive" class="min-h-11 rounded-xl px-5 py-2.5 text-label-lg disabled:opacity-60 {{ $statusConfirmationSummary['is_active'] ? 'bg-error text-on-error' : 'bg-primary text-on-primary' }}">{{ $statusConfirmationSummary['is_active'] ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
