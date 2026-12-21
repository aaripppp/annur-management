<div class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            <h1 class="text-display-sm font-display-sm text-on-surface">Konfigurasi Payroll Pegawai</h1>
            <p class="mt-1 text-body-md text-on-surface-variant">Seluruh komponen gaji aktif otomatis berlaku untuk semua pegawai. Atur tarif, nominal, dan default quantity per pegawai.</p>
        </div>
    </div>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-4 sm:p-5">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <label class="text-label-sm text-on-surface-variant">PENCARIAN
                <input type="search" wire:model.live.debounce.300ms="search" data-testid="payroll-employee-search" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary" placeholder="Nama atau NIP pegawai...">
            </label>
            <label class="text-label-sm text-on-surface-variant">UNIT UTAMA
                <select wire:model.live="unitFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Unit</option>
                    @foreach ($schoolUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->displayLabel() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-label-sm text-on-surface-variant">STATUS PEGAWAI
                <select wire:model.live="statusFilter" class="mt-1 w-full rounded-lg border-outline-variant focus:border-primary focus:ring-primary">
                    <option value="">Semua Status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
            </label>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest">
        <div class="max-w-full overflow-x-auto">
            <table class="w-full min-w-[1100px] text-left">
                <thead class="border-b border-outline-variant bg-surface-container-low">
                    <tr class="text-label-sm uppercase tracking-wider text-on-surface-variant">
                        <th class="w-16 px-4 py-3 text-center">No</th>
                        <th class="px-5 py-3">NIP</th>
                        <th class="px-5 py-3">Nama Pegawai</th>
                        <th class="px-5 py-3">Unit Utama</th>
                        <th class="px-5 py-3">Status Pegawai</th>
                        <th class="px-5 py-3">Status Konfigurasi Payroll</th>
                        <th class="px-5 py-3">Status Rekening</th>
                        <th class="px-5 py-3 text-right">Aksi Kelola</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse ($employees as $employee)
                        @php($summary = $configurationSummary[$employee->id])
                        @php($primaryAssignment = $employee->unitAssignments->first())
                        <tr wire:key="payroll-employee-{{ $employee->id }}" class="hover:bg-surface-container-low/50">
                            <td class="whitespace-nowrap px-4 py-4 text-center font-numeric-data text-on-surface-variant">{{ $employees->firstItem() + $loop->index }}</td>
                            <td class="whitespace-nowrap px-5 py-4 font-numeric-data text-body-md text-on-surface">{{ $employee->employee_number }}</td>
                            <td class="px-5 py-4">
                                <p class="font-label-lg text-on-surface">{{ $employee->name }}</p>
                                <p class="text-body-sm text-on-surface-variant">{{ $employee->position ?: 'Tanpa jabatan' }}</p>
                            </td>
                            <td class="px-5 py-4 text-body-md text-on-surface">{{ $primaryAssignment?->schoolUnit?->displayLabel() ?? '—' }}</td>
                            <td class="px-5 py-4">
                                <span class="rounded-full px-3 py-1 text-label-sm {{ $employee->is_active ? 'bg-primary-fixed text-on-primary-fixed' : 'bg-surface-container-high text-on-surface-variant' }}">{{ $employee->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                            </td>
                            <td class="px-5 py-4">
                                <p class="font-label-md text-on-surface">{{ $summary['configured'] }} dari {{ $summary['required'] }} terisi</p>
                                @if ($summary['pending'] > 0)
                                    <span class="mt-1 inline-block rounded-full bg-error-container px-2.5 py-0.5 text-label-sm text-on-error-container">{{ $summary['pending'] }} perlu diisi</span>
                                @elseif ($summary['required'] > 0)
                                    <span class="mt-1 inline-block rounded-full bg-primary-fixed px-2.5 py-0.5 text-label-sm text-on-primary-fixed">Lengkap</span>
                                @else
                                    <span class="text-body-sm text-on-surface-variant">Tidak ada komponen ber-nominal</span>
                                @endif
                            </td>
                            <td class="px-5 py-4">
                                @if ($employee->has_active_bank_account)
                                    <span class="rounded-full bg-primary-fixed px-3 py-1 text-label-sm text-on-primary-fixed">Aktif</span>
                                @elseif ($employee->has_bank_account)
                                    <span class="rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant">Nonaktif</span>
                                @else
                                    <span class="rounded-full bg-surface-container-high px-3 py-1 text-label-sm text-on-surface-variant">Belum Ada</span>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-right">
                                <button type="button" wire:click="openPanel({{ $employee->id }})" data-testid="payroll-employee-manage-{{ $employee->id }}" class="inline-flex items-center gap-2 rounded-xl border border-outline-variant px-4 py-2 font-label-md text-on-surface hover:bg-surface-container-low">
                                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">edit</span>Kelola
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-5 py-12 text-center text-on-surface-variant">Belum ada pegawai yang sesuai filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-outline-variant p-4">{{ $employees->links(data: ['scrollTo' => false]) }}</div>
    </section>

    @if ($isPayrollPanelOpen)
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-on-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="payroll-employee-panel-title" x-data x-init="$nextTick(() => $refs.payrollPanelClose.focus())" @keydown.escape.window="$wire.closePayrollPanel()">
            <div class="my-auto w-full max-w-4xl overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-outline-variant px-5 py-5 sm:px-6">
                    <div>
                        <h2 id="payroll-employee-panel-title" class="text-headline-sm font-headline-sm text-on-surface">Informasi Payroll dan Bank</h2>
                        <p class="mt-1 text-body-sm text-on-surface-variant">{{ $payrollEmployeeLabel }}</p>
                    </div>
                    <button x-ref="payrollPanelClose" type="button" wire:click="closePayrollPanel" class="rounded-lg p-1 text-on-surface-variant hover:bg-surface-container-high hover:text-error" aria-label="Tutup konfigurasi payroll pegawai"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
                </div>

                <div class="max-h-[70vh] space-y-6 overflow-y-auto px-5 py-5 sm:px-6">
                    <form wire:submit="savePayroll" class="space-y-4">
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 class="text-title-md font-title-md text-on-surface">Informasi Payroll</h3>
                                <p class="text-body-sm text-on-surface-variant">Komponen aktif otomatis berlaku. Kosongkan nilai untuk menghapus konfigurasi komponen tersebut.</p>
                            </div>
                            <button type="submit" wire:loading.attr="disabled" wire:target="savePayroll" data-testid="save-payroll-employee-payroll" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary disabled:cursor-not-allowed disabled:opacity-60">
                                <span wire:loading.remove wire:target="savePayroll">Simpan Payroll</span>
                                <span wire:loading wire:target="savePayroll" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                                <span wire:loading wire:target="savePayroll">Menyimpan...</span>
                            </button>
                        </div>

                        @include('livewire.payroll.partials.payroll-information-fields')
                    </form>

                    <form wire:submit="saveBank" class="space-y-4 border-t border-outline-variant pt-6">
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 class="text-title-md font-title-md text-on-surface">Informasi Bank</h3>
                                <p class="text-body-sm text-on-surface-variant">Perubahan payroll tidak mengubah data maupun status rekening.</p>
                            </div>
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveBank" data-testid="save-payroll-employee-bank" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-primary px-5 py-2.5 font-label-lg text-primary disabled:cursor-not-allowed disabled:opacity-60">
                                <span wire:loading.remove wire:target="saveBank">Simpan Bank</span>
                                <span wire:loading wire:target="saveBank" class="material-symbols-outlined animate-spin text-[20px]" aria-hidden="true">progress_activity</span>
                                <span wire:loading wire:target="saveBank">Menyimpan...</span>
                            </button>
                        </div>

                        @include('livewire.payroll.partials.bank-account-fields')
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>
