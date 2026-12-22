<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Master Komponen Gaji</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Kelola komponen pendapatan dan potongan pegawai.</p>
        </div>
        @if (! $isFormOpen)
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" wire:click="openOrderModal" wire:loading.attr="disabled" wire:target="openOrderModal" data-testid="payroll-component-order" class="inline-flex min-h-11 w-fit items-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary hover:bg-primary-fixed disabled:opacity-60">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">reorder</span>Atur Urutan
                </button>
                <button type="button" wire:click="openCreate" data-testid="payroll-component-create" class="inline-flex min-h-11 w-fit items-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add</span>Tambah Komponen
                </button>
            </div>
        @endif
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN<input type="search" wire:model.live.debounce.300ms="search" data-testid="payroll-component-search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau kode komponen..."></label>
            <label class="text-label-sm text-on-surface-variant">JENIS<select wire:model.live="typeFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Semua Jenis</option>@foreach ($types as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
            <label class="text-label-sm text-on-surface-variant">STATUS<select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary"><option value="">Semua Status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-[1000px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-5 py-3">Nama Komponen</th>
                        <th class="px-5 py-3">Jenis</th>
                        <th class="px-5 py-3">Metode Perhitungan</th>
                        <th class="px-5 py-3 text-center">Input TU Unit</th>
                        <th class="px-5 py-3 text-center">Status</th>
                        <th class="px-5 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($components as $component)
                        <tr wire:key="payroll-component-{{ $component->id }}" class="hover:bg-surface-container-low/50">
                            <td data-testid="payroll-component-row-number-{{ $component->id }}" class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $components->firstItem() + $loop->index }}</td>
                            <td class="px-5 py-4">
                                <p class="font-label-lg text-on-surface">{{ $component->name }}</p>
                                <p class="text-body-sm text-on-surface-variant">{{ $component->code }}</p>
                            </td>
                            <td class="px-5 py-4">
                                <span class="rounded-full px-3 py-1 text-label-sm {{ $component->type === \App\Enums\PayrollComponentType::Earning ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-error-container text-on-error-container' }}">{{ $component->type->label() }}</span>
                            </td>
                            <td class="px-5 py-4 text-body-md text-on-surface">{{ $component->calculation_method->label() }}</td>
                            <td class="px-5 py-4 text-center text-body-md text-on-surface">{{ $component->tu_can_input_quantity ? 'Ya' : 'Tidak' }}</td>
                            <td class="px-5 py-4 text-center">
                                <span class="rounded-full px-3 py-1 text-label-sm {{ $component->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $component->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex flex-nowrap justify-end gap-1">
                                    <button type="button" wire:click="edit({{ $component->id }})" data-testid="payroll-component-edit-{{ $component->id }}" class="rounded-lg p-2 text-on-surface-variant hover:bg-primary/10 hover:text-primary" title="Edit komponen" aria-label="Edit {{ $component->name }}"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">edit</span></button>
                                    <button type="button" wire:click="openDeleteConfirmation({{ $component->id }})" data-testid="payroll-component-delete-{{ $component->id }}" class="rounded-lg p-2 text-error hover:bg-error/10" title="Hapus komponen" aria-label="Hapus {{ $component->name }}"><span class="material-symbols-outlined text-[20px]" aria-hidden="true">delete</span></button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-12 text-center text-on-surface-variant">Belum ada komponen gaji yang sesuai filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $components->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isOrderModalOpen)
        <div
            class="fixed inset-0 z-[90] flex items-center justify-center overflow-hidden bg-on-surface/60 p-3 backdrop-blur-sm sm:p-5"
            role="dialog"
            aria-modal="true"
            aria-labelledby="payroll-component-order-title"
            wire:click.self="closeOrderModal"
            data-testid="payroll-component-order-modal"
            x-data="{
                earningItems: @js($earningOrderComponents),
                deductionItems: @js($deductionOrderComponents),
                dragging: null,
                move(group, index, direction) {
                    const items = group === 'earning' ? this.earningItems : this.deductionItems;
                    const target = index + direction;
                    if (target < 0 || target >= items.length) return;
                    [items[index], items[target]] = [items[target], items[index]];
                },
                orderNumber(group, index) {
                    return group === 'earning' ? index + 1 : this.earningItems.length + index + 1;
                },
                startDrag(group, index, event) {
                    this.dragging = { group, index };
                    event.dataTransfer.effectAllowed = 'move';
                },
                dropAt(group, index) {
                    if (!this.dragging || this.dragging.group !== group) return;
                    const items = group === 'earning' ? this.earningItems : this.deductionItems;
                    const [item] = items.splice(this.dragging.index, 1);
                    items.splice(index, 0, item);
                    this.dragging = null;
                }
            }"
            @keydown.escape.window="$wire.closeOrderModal()"
        >
            <div class="flex max-h-[92vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex shrink-0 items-start justify-between gap-4 border-b border-outline-variant bg-surface-container-low px-5 py-4 sm:px-6">
                    <div>
                        <h2 id="payroll-component-order-title" class="text-headline-sm font-headline-sm text-on-surface">Atur Urutan Komponen Gaji</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">Urutan baru berlaku untuk konfigurasi dan payroll Draft. Payroll Final tidak berubah.</p>
                    </div>
                    <button type="button" wire:click="closeOrderModal" wire:loading.attr="disabled" wire:target="saveOrder" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error disabled:opacity-60" aria-label="Tutup modal atur urutan"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="$wire.saveOrder(earningItems.map(item => item.id), deductionItems.map(item => item.id))">
                    <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-5 py-5 sm:px-6">
                        @error('component_order')
                            <p class="rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p>
                        @enderror

                        @foreach ([['key' => 'earning', 'label' => 'Pendapatan'], ['key' => 'deduction', 'label' => 'Potongan']] as $orderGroup)
                            <section class="overflow-hidden rounded-xl border border-outline-variant" aria-labelledby="payroll-order-{{ $orderGroup['key'] }}-title">
                                <header class="border-b border-outline-variant bg-surface-container-low px-4 py-3">
                                    <h3 id="payroll-order-{{ $orderGroup['key'] }}-title" class="font-label-lg text-on-surface">{{ $orderGroup['label'] }}</h3>
                                </header>
                                <ol class="divide-y divide-outline-variant" data-testid="payroll-order-{{ $orderGroup['key'] }}-list">
                                    <template x-for="(item, index) in {{ $orderGroup['key'] }}Items" :key="item.id">
                                        <li class="flex items-center gap-3 px-3 py-3 sm:px-4" @dragover.prevent @drop.prevent="dropAt('{{ $orderGroup['key'] }}', index)">
                                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary-fixed font-numeric-data text-label-md text-on-primary-fixed" x-text="orderNumber('{{ $orderGroup['key'] }}', index)"></span>
                                            <button type="button" draggable="true" @dragstart="startDrag('{{ $orderGroup['key'] }}', index, $event)" @dragend="dragging = null" class="inline-flex h-10 w-10 shrink-0 cursor-grab items-center justify-center rounded-lg text-on-surface-variant hover:bg-surface-container-high active:cursor-grabbing" :aria-label="`Geser ${item.name}`">
                                                <span class="material-symbols-outlined" aria-hidden="true">drag_indicator</span>
                                            </button>
                                            <div class="min-w-0 flex-1">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="font-label-md text-on-surface" x-text="item.name"></span>
                                                    <span x-show="!item.is_active" class="rounded-full bg-surface-container-high px-2 py-0.5 text-label-sm text-on-surface-variant">Nonaktif</span>
                                                </div>
                                                <p class="mt-0.5 font-numeric-data text-body-sm text-on-surface-variant" x-text="item.code"></p>
                                            </div>
                                            <div class="flex shrink-0 gap-1">
                                                <button type="button" @click="move('{{ $orderGroup['key'] }}', index, -1)" :disabled="index === 0" class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-40" :aria-label="`Naikkan ${item.name}`"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_upward</span></button>
                                                <button type="button" @click="move('{{ $orderGroup['key'] }}', index, 1)" :disabled="index === {{ $orderGroup['key'] }}Items.length - 1" class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-outline-variant text-on-surface-variant hover:bg-surface-container-low disabled:cursor-not-allowed disabled:opacity-40" :aria-label="`Turunkan ${item.name}`"><span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_downward</span></button>
                                            </div>
                                        </li>
                                    </template>
                                </ol>
                            </section>
                        @endforeach
                    </div>

                    <div class="flex shrink-0 flex-col-reverse gap-3 border-t border-outline-variant bg-surface-container-lowest px-5 py-4 sm:flex-row sm:justify-end sm:px-6">
                        <button type="button" wire:click="closeOrderModal" wire:loading.attr="disabled" wire:target="saveOrder" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveOrder" data-testid="save-payroll-component-order" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-6 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="saveOrder">Simpan Urutan</span>
                            <span wire:loading wire:target="saveOrder" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="saveOrder">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isDeleteConfirmationOpen)
        <div
            class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="payroll-component-delete-title"
            aria-describedby="payroll-component-delete-description"
            data-testid="payroll-component-delete-modal"
            x-data
            @keydown.escape.window="$wire.closeDeleteConfirmation()"
        >
            <div class="my-auto w-full max-w-lg overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-5 py-5 sm:px-6">
                    <div>
                        <h2 id="payroll-component-delete-title" class="text-headline-sm font-headline-sm text-error">Hapus Komponen Gaji?</h2>
                        <p id="payroll-component-delete-description" class="mt-1 text-body-sm text-on-surface-variant">Apakah Anda yakin ingin menghapus komponen {{ $deletingComponentName }}?</p>
                    </div>
                    <button type="button" wire:click="closeDeleteConfirmation" wire:loading.attr="disabled" wire:target="deleteComponent" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error disabled:opacity-60" aria-label="Tutup konfirmasi hapus komponen gaji"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <form wire:submit="deleteComponent" class="space-y-5 p-5 sm:p-6">
                    @error('deletion') <p class="rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</p> @enderror

                    <div class="rounded-xl border border-outline-variant bg-surface-container-low p-4" data-testid="payroll-component-delete-impact">
                        <h3 class="font-label-lg text-on-surface">Dampak Penghapusan</h3>
                        <dl class="mt-3 space-y-2 text-body-sm">
                            <div class="flex items-center justify-between gap-4">
                                <dt class="text-on-surface-variant">Konfigurasi Pegawai</dt>
                                <dd class="font-numeric-data text-on-surface" data-testid="delete-employee-configuration-count">{{ $deletingEmployeeConfigurationCount }} data</dd>
                            </div>
                            <div class="flex items-center justify-between gap-4">
                                <dt class="text-on-surface-variant">Transaksi Payroll</dt>
                                <dd class="font-numeric-data text-on-surface" data-testid="delete-payroll-item-count">{{ $deletingPayrollItemCount }} data</dd>
                            </div>
                        </dl>
                    </div>

                    @if ($deletingPayrollItemCount > 0)
                        <p class="rounded-xl border border-error bg-error-container px-4 py-3 text-body-sm text-on-error-container">Komponen ini masih digunakan dalam transaksi payroll dan tidak dapat dihapus. Silakan nonaktifkan melalui menu Edit.</p>
                    @elseif ($deletingEmployeeConfigurationCount > 0)
                        <p class="rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container">Komponen beserta {{ $deletingEmployeeConfigurationCount }} konfigurasi pegawai terkait akan dihapus secara permanen. Data yang dihapus tidak dapat dikembalikan.</p>
                    @else
                        <p class="rounded-xl border border-outline-variant px-4 py-3 text-body-sm text-on-surface-variant">Komponen akan dihapus secara permanen. Data yang dihapus tidak dapat dikembalikan.</p>
                    @endif

                    <div class="flex flex-col-reverse gap-3 border-t border-outline-variant pt-5 sm:flex-row sm:justify-end">
                        <button type="button" wire:click="closeDeleteConfirmation" wire:loading.attr="disabled" wire:target="deleteComponent" x-init="$nextTick(() => $el.focus())" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="deleteComponent" @disabled($deletingPayrollItemCount > 0) data-testid="confirm-payroll-component-delete" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="deleteComponent">Hapus Komponen</span>
                            <span wire:loading wire:target="deleteComponent" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="deleteComponent">Menghapus...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($isFormOpen)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-on-surface/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="payroll-component-form-title" x-data @keydown.escape.window="$wire.closeForm()">
            <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-6 py-4">
                    <div>
                        <h2 id="payroll-component-form-title" class="text-headline-sm font-headline-sm text-on-surface">{{ $componentId ? 'Edit Komponen Gaji' : 'Tambah Komponen Gaji' }}</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">{{ $componentId ? 'Perubahan nama tidak mengubah kode komponen.' : 'Kode komponen dibuat otomatis dari nama.' }}</p>
                    </div>
                    <button type="button" wire:click="closeForm" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error" aria-label="Tutup form komponen gaji"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <form wire:submit="save" class="space-y-5 p-6">
                    @if ($componentId)
                        <div>
                            <label class="mb-1 block text-label-md text-on-surface">Kode Komponen</label>
                            <input type="text" value="{{ $code }}" readonly data-testid="payroll-component-code" class="w-full rounded-lg border-outline-variant bg-surface-container-low font-numeric-data text-on-surface-variant">
                            <p class="mt-1 text-body-sm text-on-surface-variant">Kode tidak dapat diubah setelah komponen dibuat.</p>
                        </div>
                    @endif

                    <div>
                        <label for="payroll-component-name" class="mb-1 block text-label-md text-on-surface">Nama Komponen</label>
                        <input id="payroll-component-name" type="text" wire:model="name" maxlength="150" data-testid="payroll-component-name" x-init="$nextTick(() => $el.focus())" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                        @error('name')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="payroll-component-type" class="mb-1 block text-label-md text-on-surface">Jenis Komponen</label>
                            <select id="payroll-component-type" wire:model="type" data-testid="payroll-component-type" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                @foreach ($types as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('type')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="payroll-component-method" class="mb-1 block text-label-md text-on-surface">Metode Perhitungan</label>
                            <select id="payroll-component-method" wire:model.live="calculationMethod" data-testid="payroll-component-method" class="w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                                @foreach ($calculationMethods as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('calculationMethod')<p class="mt-1 text-body-sm text-error">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div class="space-y-4 rounded-xl border border-outline-variant px-4 py-4">
                        <div class="flex items-start justify-between gap-4">
                            <span id="payroll-component-tu-label" class="min-w-0">
                                <span class="block text-body-md text-on-surface">Boleh Diinput TU Unit</span>
                                <span class="mt-0.5 block text-body-sm text-on-surface-variant">Berlaku untuk metode berbasis quantity dan Nominal Manual.</span>
                            </span>
                            <label for="payroll-component-tu-quantity" class="inline-flex shrink-0 items-center {{ $this->calculationMethodSupportsTuInput() ? 'cursor-pointer' : 'cursor-not-allowed opacity-60' }}">
                                <input id="payroll-component-tu-quantity" type="checkbox" wire:model="tuCanInputQuantity" data-testid="payroll-component-tu-quantity" aria-labelledby="payroll-component-tu-label" @disabled(! $this->calculationMethodSupportsTuInput()) class="peer sr-only">
                                <span class="relative h-7 w-12 rounded-full bg-surface-container-highest transition-colors after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-white after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-5 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-primary peer-disabled:bg-surface-container-high"></span>
                                <span class="sr-only">Boleh diinput TU Unit</span>
                            </label>
                        </div>
                        @error('tuCanInputQuantity')<p class="text-body-sm text-error">{{ $message }}</p>@enderror

                        <div class="flex items-center justify-between gap-4">
                            <span id="payroll-component-active-label" class="text-body-md text-on-surface">Status Aktif</span>
                            <label for="payroll-component-active" class="inline-flex shrink-0 cursor-pointer items-center">
                                <input id="payroll-component-active" type="checkbox" wire:model="isActive" data-testid="payroll-component-active" aria-labelledby="payroll-component-active-label" class="peer sr-only">
                                <span class="relative h-7 w-12 rounded-full bg-surface-container-highest transition-colors after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-white after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-5 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-primary"></span>
                                <span class="sr-only">Status aktif</span>
                            </label>
                        </div>
                        @error('isActive')<p class="text-body-sm text-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="flex justify-end gap-3 border-t border-outline-variant pt-5">
                        <button type="button" wire:click="closeForm" wire:loading.attr="disabled" wire:target="save" class="min-h-11 rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant disabled:opacity-60">Batal</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="save" data-testid="payroll-component-save" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-6 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="save">{{ $componentId ? 'Simpan Perubahan' : 'Simpan' }}</span>
                            <span wire:loading wire:target="save" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
