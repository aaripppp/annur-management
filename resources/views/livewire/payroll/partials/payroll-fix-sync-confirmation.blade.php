@if ($syncConfirmation !== '')
    <div class="fixed inset-0 z-[110] flex items-center justify-center bg-inverse-surface/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="payroll-sync-confirmation-title" data-testid="payroll-sync-confirmation" x-data @keydown.escape.window="$wire.cancelSynchronization()">
        <div class="w-full max-w-lg overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
            <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                <div class="flex items-start gap-3">
                    <span class="material-symbols-outlined rounded-full bg-primary-fixed p-2 text-primary" aria-hidden="true">{{ $syncConfirmation === 'attendance' ? 'sync' : 'layers' }}</span>
                    <div>
                        <h2 id="payroll-sync-confirmation-title" class="text-title-lg font-bold text-on-surface">
                            {{ $syncConfirmation === 'attendance' ? 'Sinkronisasi Absensi' : 'Sinkronisasi Payroll' }}
                        </h2>
                        @if ($syncConfirmation === 'attendance')
                            <p class="mt-2 text-body-md text-on-surface-variant">Perbarui jumlah kehadiran berdasarkan data absensi terbaru?</p>
                        @else
                            <p class="mt-2 text-body-md text-on-surface-variant">Sinkronisasi akan memperbarui konfigurasi payroll, menambahkan komponen aktif yang belum tersedia, dan menghapus komponen nonaktif dari payroll ini.</p>
                            <p class="mt-1 text-body-sm text-on-surface-variant">Perubahan metode dapat menyesuaikan atau mereset quantity.</p>
                            <p class="mt-1 text-body-sm text-on-surface-variant">Nilai pada komponen yang dihapus tidak dipulihkan jika komponen tersebut diaktifkan kembali.</p>
                            <p class="mt-1 text-body-sm font-semibold text-error">Koreksi tarif dan nominal sebelumnya akan diganti.</p>
                        @endif
                    </div>
                </div>

                @if ($syncDiscardsUnsavedChanges)
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">
                        Perubahan form yang belum disimpan akan dibuang dan diganti dengan data hasil sinkronisasi.
                    </div>
                @endif

                @error('payroll')
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
                @enderror
                @error('payroll_items')
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
                @enderror
            </div>

            <div class="flex flex-col-reverse gap-2 px-5 py-4 sm:flex-row sm:justify-end sm:px-6">
                <button x-ref="cancel" type="button" wire:click="cancelSynchronization" x-init="$nextTick(() => $el.focus())" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low">Batal</button>
                @if ($syncConfirmation === 'attendance')
                    <button type="button" wire:click="synchronizeAttendance" wire:loading.attr="disabled" wire:target="synchronizeAttendance" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="synchronizeAttendance">Sinkronkan Absensi</span>
                        <span wire:loading wire:target="synchronizeAttendance">Menyinkronkan...</span>
                    </button>
                @else
                    <button type="button" wire:click="synchronizePayrollConfiguration" wire:loading.attr="disabled" wire:target="synchronizePayrollConfiguration" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="synchronizePayrollConfiguration">Sinkronkan Payroll</span>
                        <span wire:loading wire:target="synchronizePayrollConfiguration">Menyinkronkan...</span>
                    </button>
                @endif
            </div>
        </div>
    </div>
@endif
