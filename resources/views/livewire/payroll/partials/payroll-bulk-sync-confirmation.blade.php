@if ($bulkSyncConfirmation !== '')
    <div
        class="fixed inset-0 z-[110] flex items-center justify-center bg-inverse-surface/60 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        aria-labelledby="payroll-bulk-sync-confirmation-title"
        data-testid="payroll-bulk-sync-confirmation"
        x-data
        @keydown.escape.window="$wire.cancelBulkSynchronization()"
    >
        <div class="w-full max-w-lg overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl">
            <div class="border-b border-outline-variant px-5 py-5 sm:px-6">
                <div class="flex items-start gap-3">
                    <span class="material-symbols-outlined rounded-full bg-primary-fixed p-2 text-primary" aria-hidden="true">{{ $bulkSyncConfirmation === 'attendance' ? 'sync' : ($bulkSyncConfirmation === 'unit' ? 'apartment' : 'layers') }}</span>
                    <div>
                        <h2 id="payroll-bulk-sync-confirmation-title" class="text-title-lg font-bold text-on-surface">
                            @if ($bulkSyncConfirmation === 'attendance')
                                Sinkronisasi Absensi
                            @elseif ($bulkSyncConfirmation === 'unit')
                                Sinkronisasi Unit
                            @else
                                Sinkronisasi Payroll
                            @endif
                        </h2>
                        @if ($bulkSyncConfirmation === 'unit')
                            <p class="mt-2 text-body-md text-on-surface-variant">
                                Perbarui unit utama pegawai pada payroll Draft berdasarkan penempatan unit terkini?
                            </p>
                            <p class="mt-1 text-body-sm text-on-surface-variant">
                                Proses ini tidak mengubah quantity, tarif, nominal gaji, maupun data absensi. Payroll Final dan Paid tidak akan diubah.
                            </p>
                        @else
                            <p class="mt-2 text-body-md text-on-surface-variant">
                                Hanya payroll Draft dengan status pembayaran Belum Dibayar yang akan diproses.
                            </p>
                            @if ($bulkSyncConfirmation === 'attendance')
                                <p class="mt-1 text-body-sm text-on-surface-variant">Quantity Transport 01 akan diperbarui dari rekap absensi terbaru tanpa mengubah tarif snapshot atau quantity komponen manual.</p>
                            @else
                                <p class="mt-1 text-body-sm font-semibold text-error">Tarif dan nominal payroll Draft akan diperbarui sesuai konfigurasi payroll pegawai terbaru. Penyesuaian tarif dan nominal melalui Fix Gaji dapat tertimpa.</p>
                            @endif
                        @endif
                    </div>
                </div>

                <dl class="mt-5 grid gap-3 rounded-xl bg-surface-container-low p-4 text-body-sm sm:grid-cols-2">
                    <div>
                        <dt class="font-semibold text-on-surface-variant">Periode penggajian</dt>
                        <dd class="mt-1 text-on-surface">{{ $bulkSyncPeriodLabel }}</dd>
                    </div>
                    <div>
                        <dt class="font-semibold text-on-surface-variant">Cakupan unit</dt>
                        <dd class="mt-1 text-on-surface">{{ $bulkSyncUnitLabel }}</dd>
                    </div>
                </dl>

                @error('payroll')
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
                @enderror
                @error('quantities')
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
                @enderror
                @error('unit')
                    <div class="mt-4 rounded-xl border border-error/30 bg-error-container px-4 py-3 text-body-sm text-on-error-container" role="alert">{{ $message }}</div>
                @enderror
            </div>

            <div class="flex flex-col-reverse gap-2 px-5 py-4 sm:flex-row sm:justify-end sm:px-6">
                <button
                    x-ref="cancel"
                    type="button"
                    wire:click="cancelBulkSynchronization"
                    wire:loading.attr="disabled"
                    wire:target="synchronizeAttendance,synchronizePayrollConfiguration,synchronizeUnits"
                    x-init="$nextTick(() => $el.focus())"
                    class="inline-flex min-h-11 items-center justify-center rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface-variant hover:bg-surface-container-low disabled:opacity-60"
                >
                    Batal
                </button>
                @if ($bulkSyncConfirmation === 'attendance')
                    <button type="button" wire:click="synchronizeAttendance" wire:loading.attr="disabled" wire:target="synchronizeAttendance" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="synchronizeAttendance">Sinkronkan Absensi</span>
                        <span wire:loading wire:target="synchronizeAttendance">Menyinkronkan...</span>
                    </button>
                @elseif ($bulkSyncConfirmation === 'unit')
                    <button type="button" wire:click="synchronizeUnits" wire:loading.attr="disabled" wire:target="synchronizeUnits" class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="synchronizeUnits">Sinkronisasi Unit</span>
                        <span wire:loading wire:target="synchronizeUnits">Menyinkronkan...</span>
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
