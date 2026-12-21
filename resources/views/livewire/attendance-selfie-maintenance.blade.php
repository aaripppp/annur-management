<div class="space-y-6">
    <header class="flex flex-col gap-2">
        <h1 class="text-display-sm font-display-sm text-on-surface">Pembersihan Foto Absensi</h1>
        <p class="max-w-3xl text-body-md text-on-surface-variant">
            Foto selfie absensi disimpan selama {{ number_format($retentionHours, 0, ',', '.') }} jam (30 hari).
            Penghapusan foto tidak menghapus riwayat absensi, GPS, atau koreksi.
        </p>
    </header>

    <section class="grid gap-gutter sm:grid-cols-2">
        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
            <p class="text-label-sm uppercase tracking-wider text-on-surface-variant">Masa Penyimpanan</p>
            <p class="mt-2 font-headline-sm text-headline-sm text-on-surface">{{ number_format($retentionHours, 0, ',', '.') }} jam</p>
            <p class="mt-1 text-body-sm text-on-surface-variant">Sekitar 30 hari sejak foto diambil.</p>
        </div>
        <div class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
            <p class="text-label-sm uppercase tracking-wider text-on-surface-variant">Metode</p>
            <p class="mt-2 font-headline-sm text-headline-sm text-on-surface">Manual dengan konfirmasi</p>
            <p class="mt-1 text-body-sm text-on-surface-variant">Pratinjau membaca data terlebih dahulu; penghapusan dijalankan terpisah setelah konfirmasi.</p>
        </div>
    </section>

    <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5">
        <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div>
                <h2 class="font-headline-sm text-headline-sm text-on-surface">Cek Foto Kedaluwarsa</h2>
                <p class="mt-1 text-body-sm text-on-surface-variant">Jalankan pratinjau untuk melihat perkiraan foto selfie yang memenuhi masa penyimpanan.</p>
            </div>
            <button
                type="button"
                wire:click="checkExpiredSelfies"
                wire:loading.attr="disabled"
                wire:target="checkExpiredSelfies"
                data-testid="attendance-selfie-maintenance-preview-button"
                class="inline-flex w-fit items-center justify-center gap-2 rounded-xl bg-primary px-5 py-2.5 font-label-lg text-on-primary transition-colors hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <span wire:loading.remove wire:target="checkExpiredSelfies" class="material-symbols-outlined text-[20px]">travel_explore</span>
                <span wire:loading wire:target="checkExpiredSelfies" class="material-symbols-outlined animate-spin text-[20px]">progress_activity</span>
                <span wire:loading.remove wire:target="checkExpiredSelfies">{{ $errorMessage !== '' ? 'Cek Ulang Foto Kedaluwarsa' : 'Cek Foto Kedaluwarsa' }}</span>
                <span wire:loading wire:target="checkExpiredSelfies">Memeriksa...</span>
            </button>
        </div>

        @if ($errorMessage !== '')
            <div
                role="alert"
                data-testid="attendance-selfie-maintenance-error"
                class="mt-5 rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container"
            >
                <p class="font-label-lg">Pemeriksaan foto belum berhasil.</p>
                <p class="mt-1">{{ $errorMessage }}</p>
                <p class="mt-1">Gunakan tombol Cek Ulang Foto Kedaluwarsa untuk mencoba kembali.</p>
            </div>
        @endif

        @if ($lastCheckedAt !== '' && $preview !== [])
            @php
                $summaryCards = [
                    ['key' => 'scanned', 'label' => 'Diperiksa', 'value' => $preview['scanned']],
                    ['key' => 'candidates', 'label' => 'Kandidat Kedaluwarsa', 'value' => $preview['candidates']],
                    ['key' => 'would_delete', 'label' => 'Akan Dihapus', 'value' => $preview['would_delete']],
                    ['key' => 'would_reconcile', 'label' => 'File Hilang / Rekonsiliasi', 'value' => $preview['would_reconcile']],
                    ['key' => 'skipped', 'label' => 'Dilewati', 'value' => $preview['skipped']],
                    ['key' => 'failed', 'label' => 'Gagal', 'value' => $preview['failed']],
                ];
            @endphp

            <div class="mt-5 space-y-4" data-testid="attendance-selfie-maintenance-preview">
                @if (! $previewFresh)
                    <div
                        role="status"
                        data-testid="attendance-selfie-maintenance-status-stale"
                        class="rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container"
                    >
                        <p class="font-label-lg">Pratinjau sudah kedaluwarsa.</p>
                        <p class="mt-1">Silakan cek foto kembali.</p>
                    </div>
                @elseif ($candidateCount < 1)
                    <div
                        role="status"
                        data-testid="attendance-selfie-maintenance-status-empty"
                        class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant"
                    >
                        <p class="font-label-lg text-on-surface">Tidak ada foto kedaluwarsa.</p>
                        <p class="mt-1">Saat ini belum ada foto selfie yang memenuhi syarat penghapusan {{ number_format($retentionHours, 0, ',', '.') }} jam.</p>
                    </div>
                @else
                    <div
                        role="status"
                        data-testid="attendance-selfie-maintenance-status-candidates"
                        class="rounded-xl border border-primary/30 bg-primary-container px-4 py-3 text-body-sm text-on-primary-container"
                    >
                        <p class="font-label-lg">Ditemukan foto kedaluwarsa.</p>
                        <p class="mt-1">Tinjau ringkasan berikut sebelum melanjutkan ke konfirmasi penghapusan.</p>
                    </div>
                @endif

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-body-sm text-on-surface-variant">
                        Terakhir dicek:
                        <span data-testid="attendance-selfie-maintenance-checked-at" class="font-label-lg text-on-surface">{{ $lastCheckedAt }}</span>
                    </p>
                    <span class="rounded-full bg-secondary-container px-3 py-1 text-label-sm text-on-secondary-container">Pratinjau</span>
                </div>

                <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($summaryCards as $card)
                        <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                            <dt class="text-label-sm text-on-surface-variant">{{ $card['label'] }}</dt>
                            <dd
                                data-testid="attendance-selfie-maintenance-{{ $card['key'] }}"
                                class="mt-1 font-numeric-data text-headline-sm text-on-surface"
                            >{{ number_format($card['value'], 0, ',', '.') }}</dd>
                        </div>
                    @endforeach
                </dl>

                <p class="text-body-sm text-on-surface-variant">Jumlah dapat berubah ketika pemeriksaan berikutnya dijalankan.</p>
            </div>
        @elseif ($errorMessage === '')
            <div
                role="status"
                data-testid="attendance-selfie-maintenance-status-unchecked"
                class="mt-5 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3 text-body-sm text-on-surface-variant"
            >
                <p class="font-label-lg text-on-surface">Belum ada pemeriksaan foto.</p>
                <p class="mt-1">Klik Cek Foto Kedaluwarsa untuk mengetahui jumlah foto yang sudah mencapai {{ number_format($retentionHours, 0, ',', '.') }} jam.</p>
            </div>
        @endif
    </section>

    <section class="rounded-xl border border-error/30 bg-surface-container-lowest p-5" data-testid="attendance-selfie-maintenance-cleanup-panel">
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
            <div class="max-w-2xl space-y-1">
                <h2 class="font-headline-sm text-headline-sm text-on-surface">Hapus Foto Kedaluwarsa</h2>
                <p class="text-body-sm text-on-surface-variant">
                    Penghapusan hanya menghapus file selfie yang sudah melewati masa penyimpanan.
                    Data absensi, GPS, jam kerja, koreksi, dan rekap tetap tersimpan.
                </p>
            </div>
            <button
                type="button"
                wire:click="openConfirmation"
                wire:loading.attr="disabled"
                wire:target="openConfirmation,executeCleanup"
                @disabled(! $canCleanup)
                data-testid="attendance-selfie-maintenance-delete-button"
                class="inline-flex w-fit items-center justify-center gap-2 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error transition-colors hover:bg-error/90 disabled:cursor-not-allowed disabled:opacity-60"
            >
                <span wire:loading.remove wire:target="openConfirmation,executeCleanup" class="material-symbols-outlined text-[20px]">delete_forever</span>
                <span wire:loading wire:target="openConfirmation,executeCleanup" class="material-symbols-outlined animate-spin text-[20px]">progress_activity</span>
                <span wire:loading.remove wire:target="openConfirmation,executeCleanup">Hapus Foto Kedaluwarsa</span>
                <span wire:loading wire:target="openConfirmation,executeCleanup">Memproses...</span>
            </button>
        </div>

        @if ($errorMessage !== '')
            <p class="mt-4 text-body-sm text-error">Tombol hapus dinonaktifkan. Cek ulang foto untuk memastikan kondisi terbaru sebelum mencoba kembali.</p>
        @elseif ($preview === [])
            <p class="mt-4 text-body-sm text-on-surface-variant">Tombol hapus belum aktif karena foto belum diperiksa. Jalankan pratinjau terlebih dahulu.</p>
        @elseif (! $previewFresh)
            <p class="mt-4 text-body-sm text-error">Pratinjau sudah kedaluwarsa. Silakan cek foto kembali.</p>
        @elseif ($candidateCount < 1)
            <p class="mt-4 text-body-sm text-on-surface-variant">Tombol hapus tidak aktif karena tidak ada kandidat yang perlu dihapus atau direkonsiliasi.</p>
        @else
            <p class="mt-4 text-body-sm text-on-surface-variant">Tombol hapus aktif. Konfirmasi tetap diperlukan sebelum pembersihan dijalankan.</p>
        @endif
    </section>

    @if ($confirmationOpen)
        <div
            class="fixed inset-0 z-50 flex items-end justify-center bg-black/50 p-4 sm:items-center"
            role="dialog"
            aria-modal="true"
            aria-labelledby="attendance-selfie-cleanup-confirmation-title"
            data-testid="attendance-selfie-maintenance-confirmation-modal"
        >
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl border border-outline-variant bg-surface p-5 shadow-xl">
                <h2 id="attendance-selfie-cleanup-confirmation-title" class="font-headline-sm text-headline-sm text-on-surface">
                    Konfirmasi Hapus Foto Kedaluwarsa
                </h2>

                <dl class="mt-4 space-y-2 text-body-sm">
                    <div class="flex items-start justify-between gap-4">
                        <dt class="text-on-surface-variant">Akan dihapus</dt>
                        <dd class="font-label-lg text-on-surface" data-testid="attendance-selfie-maintenance-confirm-would-delete">{{ number_format($preview['would_delete'] ?? 0, 0, ',', '.') }} foto</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4">
                        <dt class="text-on-surface-variant">File hilang direkonsiliasi</dt>
                        <dd class="font-label-lg text-on-surface" data-testid="attendance-selfie-maintenance-confirm-would-reconcile">{{ number_format($preview['would_reconcile'] ?? 0, 0, ',', '.') }} file</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4">
                        <dt class="text-on-surface-variant">Waktu pratinjau</dt>
                        <dd class="font-label-lg text-on-surface">{{ $lastCheckedAt }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-4">
                        <dt class="text-on-surface-variant">Masa penyimpanan</dt>
                        <dd class="font-label-lg text-on-surface">{{ number_format($retentionHours, 0, ',', '.') }} jam</dd>
                    </div>
                </dl>

                <div class="mt-4 rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container">
                    File foto akan dihapus permanen dan tidak dapat dipulihkan. Data absensi, GPS, jam kerja, koreksi, dan rekap tidak dihapus.
                </div>

                <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        wire:click="cancelConfirmation"
                        data-testid="attendance-selfie-maintenance-cancel-button"
                        class="inline-flex items-center justify-center rounded-xl border border-outline-variant px-5 py-2.5 font-label-lg text-on-surface transition-colors hover:bg-surface-container disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        wire:click="executeCleanup"
                        wire:loading.attr="disabled"
                        wire:target="executeCleanup"
                        data-testid="attendance-selfie-maintenance-confirm-button"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-error px-5 py-2.5 font-label-lg text-on-error transition-colors hover:bg-error/90 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="executeCleanup" class="material-symbols-outlined text-[20px]">delete_forever</span>
                        <span wire:loading wire:target="executeCleanup" class="material-symbols-outlined animate-spin text-[20px]">progress_activity</span>
                        <span wire:loading.remove wire:target="executeCleanup">Ya, Hapus Foto Kedaluwarsa</span>
                        <span wire:loading wire:target="executeCleanup">Menghapus...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif

    @if ($lastResult !== [])
        <section class="rounded-xl border border-outline-variant bg-surface-container-lowest p-5" data-testid="attendance-selfie-maintenance-result">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <h2 class="font-headline-sm text-headline-sm text-on-surface">Hasil Pembersihan</h2>
                <p class="text-body-sm text-on-surface-variant">Selesai: <span class="font-label-lg text-on-surface">{{ $lastResult['finished_at'] }}</span></p>
            </div>

            <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                    <dt class="text-label-sm text-on-surface-variant">Berhasil Dihapus</dt>
                    <dd class="mt-1 font-numeric-data text-headline-sm text-on-surface" data-testid="attendance-selfie-maintenance-result-deleted">{{ number_format($lastResult['deleted'], 0, ',', '.') }}</dd>
                </div>
                <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                    <dt class="text-label-sm text-on-surface-variant">File Hilang Direkonsiliasi</dt>
                    <dd class="mt-1 font-numeric-data text-headline-sm text-on-surface" data-testid="attendance-selfie-maintenance-result-reconciled">{{ number_format($lastResult['reconciled'], 0, ',', '.') }}</dd>
                </div>
                <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                    <dt class="text-label-sm text-on-surface-variant">Dilewati</dt>
                    <dd class="mt-1 font-numeric-data text-headline-sm text-on-surface" data-testid="attendance-selfie-maintenance-result-skipped">{{ number_format($lastResult['skipped'], 0, ',', '.') }}</dd>
                </div>
                <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                    <dt class="text-label-sm text-on-surface-variant">Gagal</dt>
                    <dd class="mt-1 font-numeric-data text-headline-sm text-on-surface" data-testid="attendance-selfie-maintenance-result-failed">{{ number_format($lastResult['failed'], 0, ',', '.') }}</dd>
                </div>
                <div class="rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3">
                    <dt class="text-label-sm text-on-surface-variant">Waktu Eksekusi</dt>
                    <dd class="mt-1 font-numeric-data text-headline-sm text-on-surface" data-testid="attendance-selfie-maintenance-result-duration">{{ number_format($lastResult['duration_seconds'], 1, ',', '.') }} detik</dd>
                </div>
            </dl>

            @if ($lastResult['failed'] > 0)
                <div
                    role="alert"
                    data-testid="attendance-selfie-maintenance-result-warning"
                    class="mt-4 rounded-xl border border-error/40 bg-error-container px-4 py-3 text-body-sm text-on-error-container"
                >
                    Sebagian foto gagal diproses. Data foto yang gagal tidak dihapus. Jalankan pratinjau ulang untuk memeriksa sisa kandidat.
                </div>
            @elseif ($lastResult['deleted'] > 0)
                <p class="mt-4 text-body-sm text-on-surface-variant">Pembersihan foto kedaluwarsa selesai. Jumlah aktual dapat berbeda dari pratinjau.</p>
            @elseif ($lastResult['reconciled'] > 0)
                <p class="mt-4 text-body-sm text-on-surface-variant">Tidak ada file foto yang berhasil dihapus. File hilang berhasil direkonsiliasi.</p>
            @else
                <p class="mt-4 text-body-sm text-on-surface-variant">Tidak ada foto yang berhasil dihapus atau direkonsiliasi pada eksekusi ini.</p>
            @endif

            <p class="mt-2 text-body-sm text-on-surface-variant">Data absensi, GPS, jam kerja, koreksi, dan rekap tidak diubah.</p>
        </section>
    @endif
</div>
