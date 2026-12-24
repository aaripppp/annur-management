import { createPpdbBiodataAccordions } from './ppdb-biodata-accordions';

const sidebarStorageKeys = {
    siswa: 'sidebar.siswa.open',
    jemputan: 'sidebar.jemputan.open',
    daycare: 'sidebar.daycare.open',
    masterData: 'sidebar.masterData.open',
    staffing: 'sidebar.staffing.open',
    payroll: 'sidebar.payroll.open',
};

function clearSidebarState() {
    if (typeof window === 'undefined') {
        return;
    }

    Object.values(sidebarStorageKeys).forEach((storageKey) => {
        try {
            window.localStorage.removeItem(storageKey);
        } catch (error) {
            // localStorage unavailable - nothing to clear.
        }
    });

    try {
        window.sessionStorage.removeItem('sidebar.scrollTop');
    } catch (error) {
        // sessionStorage unavailable - nothing to clear.
    }
}

if (typeof document !== 'undefined' && document.querySelector('meta[name="sidebar-reset"]')) {
    clearSidebarState();
}

function readSidebarState(key) {
    const storageKey = sidebarStorageKeys[key];

    if (storageKey === undefined || typeof window === 'undefined') {
        return null;
    }

    try {
        const value = window.localStorage.getItem(storageKey);

        return value === null ? null : value === 'true';
    } catch (error) {
        return null;
    }
}

function writeSidebarState(key, open) {
    const storageKey = sidebarStorageKeys[key];

    if (storageKey === undefined || typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(storageKey, String(open));
    } catch (error) {
        // localStorage unavailable (private mode, full storage) - fall back to route-aware defaults.
    }
}

window.sidebarMenu = (key, activeOnLoad) => ({
    [`${key}Open`]: Boolean(activeOnLoad || readSidebarState(key)),
    toggle() {
        this[`${key}Open`] = !this[`${key}Open`];
        writeSidebarState(key, this[`${key}Open`]);
    },
});

window.sidebarDrawer = () => ({
    sidebarOpen: false,
    open() {
        this.sidebarOpen = true;
    },
    close() {
        this.sidebarOpen = false;
    },
    toggleDrawer() {
        this.sidebarOpen = !this.sidebarOpen;
    },
    init() {
        const desktopQuery = window.matchMedia('(min-width: 1024px)');

        desktopQuery.addEventListener('change', () => {
            if (desktopQuery.matches) {
                this.close();
            }
        });
    },
});

let annurDialogTrigger = null;

window.captureAnnurDialogTrigger = (event) => {
    annurDialogTrigger = event?.currentTarget ?? document.activeElement;
};

window.addEventListener('annur-restore-dialog-focus', () => {
    window.requestAnimationFrame(() => {
        annurDialogTrigger?.focus?.();
        annurDialogTrigger = null;
    });
});

const sidebarScrollStorageKey = 'sidebar.scrollTop';

function readSidebarScrollPosition() {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        const value = window.sessionStorage.getItem(sidebarScrollStorageKey);

        if (value === null || value === '') {
            return null;
        }

        const parsed = Number(value);

        return Number.isFinite(parsed) && parsed >= 0 ? Math.floor(parsed) : null;
    } catch (error) {
        return null;
    }
}

function writeSidebarScrollPosition(scrollTop) {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.sessionStorage.setItem(sidebarScrollStorageKey, String(Math.max(0, Math.floor(scrollTop))));
    } catch (error) {
        // sessionStorage unavailable (private mode, full storage) - sidebar stays usable without it.
    }
}

window.sidebarScrollPosition = () => ({
    lastSaved: -1,
    init() {
        const saved = readSidebarScrollPosition();

        if (saved === null) {
            return;
        }

        // Apply after the submenu open states have been restored via their own
        // Alpine components, so the nav height is final before we scroll.
        this.$nextTick(() => {
            this.$el.scrollTop = saved;
            this.lastSaved = this.$el.scrollTop;
            writeSidebarScrollPosition(this.lastSaved);
        });
    },
    onScroll() {
        const scrollTop = this.$el.scrollTop;

        if (scrollTop === this.lastSaved) {
            return;
        }

        this.lastSaved = scrollTop;
        writeSidebarScrollPosition(scrollTop);
    },
});

const examFiltersStorageKey = 'annur.examEligibility.filters';

function writeExamFilters(filters) {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(examFiltersStorageKey, JSON.stringify({
            search: typeof filters.search === 'string' ? filters.search : '',
            jenjang: typeof filters.jenjang === 'string' ? filters.jenjang : '',
            kelas: typeof filters.kelas === 'string' ? filters.kelas : '',
            status: typeof filters.status === 'string' ? filters.status : '',
            kategori: typeof filters.kategori === 'string' ? filters.kategori : '',
            tahun: typeof filters.tahun === 'string' ? filters.tahun : '',
        }));
    } catch (error) {
        // localStorage unavailable (private mode, full storage) - filters simply do not persist.
    }
}

window.addEventListener('livewire:init', () => {
    Livewire.on('examFiltersPersist', (filters) => {
        writeExamFilters(filters);
    });
});

// Keeps the sticky clone of the Rekap Per Kelas header aligned with the real
// table: the clone only mirrors the horizontal scroll position and copies the
// real column widths so both stay pixel-identical while the page scrolls.
window.classRecapStickyHeader = () => ({
    measureFrame: null,
    cleanupHandlers: null,
    init() {
        this.syncWidths();
        this.cleanupHandlers = this.trackLayout();
    },
    trackLayout() {
        const scroller = this.$refs.recapScroller;
        const stopScrollSync = this.syncHorizontalScroll(scroller);
        const onResize = () => this.scheduleMeasure();
        const onPageLoad = () => this.syncWidths();
        window.addEventListener('resize', onResize);
        window.addEventListener('load', onPageLoad);
        const observer = new MutationObserver(() => this.scheduleMeasure());
        observer.observe(this.$el, { childList: true, subtree: true });

        return () => {
            stopScrollSync();
            window.removeEventListener('resize', onResize);
            window.removeEventListener('load', onPageLoad);
            observer.disconnect();
        };
    },
    syncHorizontalScroll(scroller) {
        if (!scroller) {
            return () => {};
        }

        const onScroll = () => {
            const cloneScroller = this.$refs.cloneScroller;

            if (cloneScroller && scroller.scrollLeft !== cloneScroller.scrollLeft) {
                cloneScroller.scrollLeft = scroller.scrollLeft;
            }
        };
        scroller.addEventListener('scroll', onScroll, { passive: true });

        return () => scroller.removeEventListener('scroll', onScroll);
    },
    scheduleMeasure() {
        if (this.measureFrame !== null) {
            return;
        }

        this.measureFrame = requestAnimationFrame(() => {
            this.measureFrame = null;
            this.syncWidths();
        });
    },
    syncWidths() {
        const realTable = this.$refs.recapTable;
        const cloneTable = this.$el.querySelector('.recap-clone-table');

        if (!realTable || !cloneTable) {
            return;
        }

        const realWidth = realTable.offsetWidth;
        cloneTable.style.width = `${realWidth}px`;
        cloneTable.style.minWidth = `${realWidth}px`;

        const realCells = realTable.querySelectorAll('thead tr:last-child th');
        const cloneCells = cloneTable.querySelectorAll('thead tr:last-child th');
        realCells.forEach((cell, index) => {
            const cloneCell = cloneCells[index];

            if (!cloneCell) {
                return;
            }

            const width = cell.getBoundingClientRect().width;
            cloneCell.style.width = `${width}px`;
            cloneCell.style.minWidth = `${width}px`;
        });
    },
    destroy() {
        if (this.cleanupHandlers) {
            this.cleanupHandlers();
        }

        if (this.measureFrame !== null) {
            cancelAnimationFrame(this.measureFrame);
        }
    },
});

window.ppdbDetailTabs = () => ({
    activeDetailTab: 'biodata',
    detailTabs: ['biodata', 'documents', 'finance'],
    selectDetailTab(tab) {
        if (this.detailTabs.includes(tab)) {
            this.activeDetailTab = tab;
        }
    },
    moveDetailTab(direction) {
        const currentIndex = this.detailTabs.indexOf(this.activeDetailTab);
        const nextIndex = (currentIndex + direction + this.detailTabs.length) % this.detailTabs.length;
        const nextTab = this.detailTabs[nextIndex];

        this.activeDetailTab = nextTab;
        this.$nextTick(() => this.$refs[`${nextTab}Tab`]?.focus());
    },
});

window.ppdbBiodataAccordions = createPpdbBiodataAccordions;

window.ppdbDocumentPreview = () => ({
    previewOpen: false,
    previewUrl: '',
    downloadUrl: '',
    previewLabel: '',
    previewMime: '',
    previewLoading: false,
    previewError: false,
    previousOverflow: '',
    triggerElement: null,
    openPreview(event, previewUrl, downloadUrl, label, mimeType) {
        this.triggerElement = event.currentTarget;
        this.previewUrl = previewUrl;
        this.downloadUrl = downloadUrl;
        this.previewLabel = label;
        this.previewMime = mimeType;
        this.previewLoading = true;
        this.previewError = false;
        this.previousOverflow = document.documentElement.style.overflow;
        document.documentElement.style.overflow = 'hidden';
        this.previewOpen = true;
        this.$nextTick(() => this.$refs.previewClose?.focus());
    },
    closePreview() {
        if (!this.previewOpen) {
            return;
        }

        this.previewOpen = false;
        this.previewUrl = '';
        this.previewLoading = false;
        document.documentElement.style.overflow = this.previousOverflow;
        this.$nextTick(() => this.triggerElement?.focus());
    },
    previewLoaded() {
        this.previewLoading = false;
    },
    previewFailed() {
        this.previewLoading = false;
        this.previewError = true;
    },
    trapPreviewFocus(event) {
        const focusable = [...this.$refs.previewDialog.querySelectorAll(
            'button:not([disabled]), a[href], iframe, [tabindex]:not([tabindex="-1"])',
        )];

        if (focusable.length === 0) {
            event.preventDefault();

            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    },
    destroy() {
        if (this.previewOpen) {
            document.documentElement.style.overflow = this.previousOverflow;
        }
    },
});

window.employeeProfileSheets = (initialSheet = null) => ({
    activeSheet: initialSheet,
    trigger: null,
    previousOverflow: '',
    init() {
        if (this.activeSheet) {
            this.lockScroll();
            this.focusSheet();
        }
    },
    open(sheet, event = null) {
        this.trigger = event?.currentTarget ?? document.activeElement;
        this.activeSheet = sheet;
        this.lockScroll();
        this.focusSheet();
    },
    close() {
        if (!this.activeSheet) {
            return;
        }

        this.activeSheet = null;
        document.documentElement.style.overflow = this.previousOverflow;
        this.$nextTick(() => {
            this.trigger?.focus?.();
            this.trigger = null;
        });
    },
    lockScroll() {
        this.previousOverflow = document.documentElement.style.overflow;
        document.documentElement.style.overflow = 'hidden';
    },
    focusSheet() {
        this.$nextTick(() => {
            const activeDialog = this.$root.querySelector('[role="dialog"]:not([style*="display: none"])');
            const target = activeDialog?.querySelector('[data-sheet-close], input, button, [href], [tabindex]:not([tabindex="-1"])');
            target?.focus?.();
        });
    },
    trapFocus(event) {
        if (!this.activeSheet) {
            return;
        }

        const activeDialog = this.$root.querySelector('[role="dialog"]:not([style*="display: none"])');
        const focusable = [...(activeDialog?.querySelectorAll(
            'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])',
        ) ?? [])].filter((element) => element.offsetParent !== null);

        if (focusable.length === 0) {
            event.preventDefault();

            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    },
    destroy() {
        if (this.activeSheet) {
            document.documentElement.style.overflow = this.previousOverflow;
        }
    },
});

window.employeeRealtimeClock = (initialServerNow, timeZone = 'Asia/Jakarta') => ({
    initialServerNow,
    timeZone,
    synchronizedServerNow: null,
    serverEpochMs: null,
    clientEpochMs: null,
    intervalId: null,
    visibilityHandler: null,
    pageShowHandler: null,
    timeFormatter: null,
    dateFormatter: null,
    hours: '--',
    minutes: '--',
    seconds: '--',
    dateLabel: '',
    isDaytime: true,
    init() {
        this.timeFormatter = new Intl.DateTimeFormat('id-ID', {
            timeZone: this.timeZone,
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        });
        this.dateFormatter = new Intl.DateTimeFormat('id-ID', {
            timeZone: this.timeZone,
            weekday: 'long',
            day: '2-digit',
            month: 'long',
            year: 'numeric',
        });
        this.synchronize(this.initialServerNow);
        this.visibilityHandler = () => {
            if (!document.hidden) {
                this.tick();
            }
        };
        this.pageShowHandler = () => this.tick();
        document.addEventListener('visibilitychange', this.visibilityHandler);
        window.addEventListener('pageshow', this.pageShowHandler);
    },
    synchronize(serverNow) {
        if (serverNow === this.synchronizedServerNow) {
            return;
        }

        this.stop();
        this.synchronizedServerNow = serverNow;

        const parsedEpochMs = typeof serverNow === 'string' ? Date.parse(serverNow) : Number.NaN;

        if (!Number.isFinite(parsedEpochMs)) {
            this.serverEpochMs = null;
            this.clientEpochMs = null;
            this.hours = '--';
            this.minutes = '--';
            this.seconds = '--';
            this.dateLabel = '';

            return;
        }

        this.serverEpochMs = parsedEpochMs;
        this.clientEpochMs = Date.now();
        this.tick();
        this.intervalId = window.setInterval(() => this.tick(), 1000);
    },
    tick() {
        if (this.serverEpochMs === null || this.clientEpochMs === null) {
            return;
        }

        const currentTime = new Date(this.serverEpochMs + (Date.now() - this.clientEpochMs));
        const timeParts = this.timeFormatter.formatToParts(currentTime);
        const part = (type) => timeParts.find((item) => item.type === type)?.value ?? '--';

        this.hours = part('hour');
        this.minutes = part('minute');
        this.seconds = part('second');
        this.isDaytime = Number(this.hours) >= 5 && Number(this.hours) < 18;

        const formattedDate = this.dateFormatter.format(currentTime);
        this.dateLabel = formattedDate.charAt(0).toUpperCase() + formattedDate.slice(1);
    },
    stop() {
        if (this.intervalId !== null) {
            window.clearInterval(this.intervalId);
            this.intervalId = null;
        }
    },
    destroy() {
        this.stop();

        if (this.visibilityHandler) {
            document.removeEventListener('visibilitychange', this.visibilityHandler);
        }

        if (this.pageShowHandler) {
            window.removeEventListener('pageshow', this.pageShowHandler);
        }
    },
});

window.employeeAttendanceCapture = (maxSelfieSizeBytes = 1572864) => ({
    open: false,
    action: null,
    stream: null,
    cameraRequestId: 0,
    photoBlob: null,
    photoUrl: '',
    cameraLoading: false,
    busy: false,
    uploadProgress: 0,
    message: '',
    locationMessage: '',
    pageHideHandler: null,
    visibilityHandler: null,
    init() {
        this.pageHideHandler = () => this.stopCamera();
        this.visibilityHandler = () => {
            if (document.hidden) {
                this.stopCamera();
            }
        };
        window.addEventListener('pagehide', this.pageHideHandler);
        document.addEventListener('visibilitychange', this.visibilityHandler);
    },
    async openCapture(action) {
        if (!['check_in', 'check_out'].includes(action) || this.busy) {
            return;
        }

        this.action = action;
        this.open = true;
        this.message = '';
        this.locationMessage = '';
        this.clearPhoto();
        document.documentElement.style.overflow = 'hidden';
        await this.startCamera();
    },
    async startCamera() {
        this.stopCamera();
        const cameraRequestId = this.cameraRequestId;
        this.cameraLoading = true;
        this.message = '';

        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
            this.cameraLoading = false;
            this.message = 'Kamera memerlukan HTTPS dan browser yang mendukung akses kamera.';

            return;
        }

        let stream = null;

        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'user' },
                    width: { ideal: 960 },
                    height: { ideal: 1280 },
                },
                audio: false,
            });

            if (cameraRequestId !== this.cameraRequestId || !this.open) {
                stream.getTracks().forEach((track) => track.stop());

                return;
            }

            this.stream = stream;

            const videoTrack = stream.getVideoTracks?.()[0];
            const userAgent = navigator.userAgent || '';
            const platform = navigator.userAgentData?.platform || navigator.platform || '';
            const isAndroid = /Android/i.test(userAgent) || /^Android$/i.test(platform);

            if (isAndroid && videoTrack?.getCapabilities && videoTrack?.applyConstraints) {
                try {
                    const capabilities = videoTrack.getCapabilities();
                    const resizeModes = Array.from(capabilities.resizeMode || []);

                    if (resizeModes.includes('none')) {
                        await videoTrack.applyConstraints({
                            facingMode: { ideal: 'user' },
                            resizeMode: { exact: 'none' },
                        });
                    }
                } catch (constraintError) {
                    // Keep the original stream when Android does not accept the adaptive constraint.
                }
            }

            if (cameraRequestId !== this.cameraRequestId || !this.open || this.stream !== stream) {
                stream.getTracks().forEach((track) => track.stop());

                return;
            }

            this.$refs.video.srcObject = stream;
            await this.$refs.video.play();
        } catch (error) {
            if (cameraRequestId === this.cameraRequestId) {
                this.stopCamera();
                this.message = error?.name === 'NotAllowedError'
                    ? 'Izin kamera ditolak. Izinkan kamera pada pengaturan browser lalu coba lagi.'
                    : 'Kamera depan tidak dapat dibuka. Pastikan kamera tidak sedang digunakan aplikasi lain.';
            } else {
                stream?.getTracks().forEach((track) => track.stop());
            }
        } finally {
            if (cameraRequestId === this.cameraRequestId) {
                this.cameraLoading = false;
            }
        }
    },
    async capturePhoto() {
        const video = this.$refs.video;

        if (!this.stream || !video?.videoWidth || !video?.videoHeight) {
            this.message = 'Preview kamera belum siap. Tunggu sebentar lalu coba lagi.';

            return;
        }

        const maxWidth = 960;
        const scale = Math.min(1, maxWidth / video.videoWidth);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
        canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
        const context = canvas.getContext('2d', { alpha: false });

        if (!context) {
            this.message = 'Foto gagal diproses oleh browser.';

            return;
        }

        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));

        if (!(blob instanceof Blob) || blob.size === 0) {
            this.message = 'Selfie gagal dibuat. Silakan ulangi foto.';

            return;
        }

        if (blob.size > maxSelfieSizeBytes) {
            this.message = 'Ukuran selfie terlalu besar. Silakan ulangi foto dengan pencahayaan yang lebih baik.';

            return;
        }

        this.clearPhoto();
        this.photoBlob = blob;
        this.photoUrl = URL.createObjectURL(blob);
        this.stopCamera();
        this.message = '';
    },
    async retakePhoto() {
        if (this.busy) {
            return;
        }

        this.clearPhoto();
        await this.startCamera();
    },
    async confirmAttendance() {
        if (this.busy || !(this.photoBlob instanceof Blob)) {
            this.message = 'Ambil selfie terlebih dahulu sebelum konfirmasi.';

            return;
        }

        this.busy = true;
        this.uploadProgress = 0;
        this.message = '';
        this.locationMessage = 'Mengambil lokasi GPS terbaru…';

        let submitStarted = false;

        try {
            const position = await this.getFreshPosition();
            const { latitude, longitude, accuracy } = position.coords;

            if (!Number.isFinite(accuracy) || accuracy <= 0 || accuracy > 100) {
                throw new Error('GPS_ACCURACY');
            }

            this.locationMessage = `Lokasi ditemukan dengan akurasi ${Math.round(accuracy)} meter. Mengirim absensi…`;
            const selfie = new File(
                [this.photoBlob],
                `attendance-${Date.now()}.jpg`,
                { type: 'image/jpeg', lastModified: Date.now() },
            );
            try {
                await this.uploadSelfie(selfie);
            } catch (uploadError) {
                this.message = 'Upload selfie gagal. Periksa koneksi dan ukuran foto, lalu coba kembali.';
                this.locationMessage = '';

                return;
            }

            submitStarted = true;
            const result = await this.$wire.submitAttendance(
                this.action,
                latitude,
                longitude,
                accuracy,
            );

            if (result?.success === true) {
                this.busy = false;
                this.closeCapture();

                return;
            }

            this.message = result?.message || 'Absensi ditolak oleh server. Periksa status terbaru sebelum mencoba lagi.';
            this.locationMessage = '';
        } catch (error) {
            this.message = submitStarted
                ? 'Koneksi terputus atau status permintaan belum diketahui. Status absensi telah dimuat ulang; periksa sebelum mencoba lagi.'
                : this.browserErrorMessage(error);
            this.locationMessage = '';

            if (submitStarted) {
                try {
                    await this.$wire.refreshAttendanceOverview();
                } catch (refreshError) {
                    // The visible unknown-status message remains authoritative while offline.
                }
            }
        } finally {
            this.busy = false;
            this.uploadProgress = 0;
        }
    },
    getFreshPosition() {
        return new Promise((resolve, reject) => {
            if (!window.isSecureContext || !navigator.geolocation) {
                reject(new Error('GPS_UNAVAILABLE'));

                return;
            }

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    if (!Number.isFinite(position.timestamp) || Date.now() - position.timestamp > 30000) {
                        reject(new Error('GPS_STALE'));

                        return;
                    }

                    resolve(position);
                },
                reject,
                {
                    enableHighAccuracy: true,
                    timeout: 15000,
                    maximumAge: 0,
                },
            );
        });
    },
    uploadSelfie(file) {
        return new Promise((resolve, reject) => {
            this.$wire.upload(
                'selfie',
                file,
                resolve,
                reject,
                (event) => {
                    this.uploadProgress = Number.isFinite(event?.detail?.progress)
                        ? Math.round(event.detail.progress)
                        : 0;
                },
            );
        });
    },
    browserErrorMessage(error) {
        if (error?.message === 'GPS_ACCURACY') {
            return 'Akurasi GPS lebih dari 100 meter. Pindah ke area terbuka lalu coba lagi.';
        }

        if (error?.message === 'GPS_UNAVAILABLE') {
            return 'GPS tidak tersedia. Gunakan HTTPS dan aktifkan layanan lokasi perangkat.';
        }

        if (error?.message === 'GPS_STALE') {
            return 'Lokasi yang diterima sudah tidak fresh. Silakan konfirmasi kembali.';
        }

        if (error?.code === 1) {
            return 'Izin lokasi ditolak. Izinkan lokasi pada pengaturan browser lalu coba lagi.';
        }

        if (error?.code === 2) {
            return 'Posisi GPS tidak tersedia. Pastikan layanan lokasi aktif dan coba di area terbuka.';
        }

        if (error?.code === 3) {
            return 'Pengambilan lokasi terlalu lama. Silakan coba lagi.';
        }

        return 'Koneksi terputus atau status permintaan belum diketahui. Status absensi telah dimuat ulang; periksa sebelum mencoba lagi.';
    },
    stopCamera() {
        this.cameraRequestId++;
        this.stream?.getTracks().forEach((track) => track.stop());
        this.stream = null;

        if (this.$refs.video) {
            this.$refs.video.srcObject = null;
        }
    },
    clearPhoto() {
        if (this.photoUrl) {
            URL.revokeObjectURL(this.photoUrl);
        }

        this.photoUrl = '';
        this.photoBlob = null;
    },
    closeCapture() {
        if (this.busy) {
            return;
        }

        this.stopCamera();
        this.clearPhoto();
        this.open = false;
        this.action = null;
        this.message = '';
        this.locationMessage = '';
        document.documentElement.style.overflow = '';
        this.$wire.clearSelfie();
    },
    destroy() {
        this.stopCamera();
        this.clearPhoto();
        document.documentElement.style.overflow = '';
        window.removeEventListener('pagehide', this.pageHideHandler);
        document.removeEventListener('visibilitychange', this.visibilityHandler);
    },
});

function initializeEmployeePwa() {
    const marker = document.querySelector('meta[name="employee-pwa"]');

    if (!marker) {
        return;
    }

    const isStandalone = window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true;
    const installButton = document.getElementById('pwa-install-button');
    const iosGuide = document.getElementById('pwa-ios-guide');
    const isIos = /iphone|ipad|ipod/i.test(window.navigator.userAgent);
    let deferredInstallPrompt = null;

    if (isIos && !isStandalone && iosGuide) {
        iosGuide.hidden = false;
    }

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferredInstallPrompt = event;

        if (!isStandalone && installButton) {
            installButton.hidden = false;
        }
    });

    installButton?.addEventListener('click', async () => {
        if (!deferredInstallPrompt) {
            return;
        }

        installButton.disabled = true;
        await deferredInstallPrompt.prompt();
        await deferredInstallPrompt.userChoice;
        deferredInstallPrompt = null;
        installButton.hidden = true;
        installButton.disabled = false;
    });

    window.addEventListener('appinstalled', () => {
        deferredInstallPrompt = null;

        if (installButton) {
            installButton.hidden = true;
        }

        if (iosGuide) {
            iosGuide.hidden = true;
        }
    });

    const serviceWorkerUrl = document.querySelector('meta[name="employee-pwa-service-worker"]')?.content;

    if ('serviceWorker' in navigator && window.isSecureContext && serviceWorkerUrl) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register(serviceWorkerUrl, { scope: '/pegawai/' }).catch(() => {
                // The portal remains fully network-based if registration is unavailable.
            });
        });
    }
}

if (typeof document !== 'undefined') {
    initializeEmployeePwa();
}
