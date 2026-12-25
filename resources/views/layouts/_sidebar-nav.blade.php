@php
    $isStaffingActive = ($isStaffingActive ?? false) || request()->routeIs('employees.*', 'school-units.*', 'attendance-locations.*', 'daily-attendance-monitoring.*', 'attendance-recap.*', 'attendance-report.*', 'attendance-selfie-maintenance.*', 'employee-schedules.*', 'attendance-group-work-schedules.*', 'attendance-group-calendar.*', 'work-shifts.*', 'schedule-templates.*', 'bulk-schedule-assignments.*');
    $isPayrollActive = ($isPayrollActive ?? false) || request()->routeIs('payroll-dashboard.*', 'payroll-components.*', 'payroll-employee-configuration.*', 'monthly-payroll.*', 'payroll-fix.*', 'payroll-quantity-input.*', 'payroll-report.*', 'thr-management.*');
@endphp

<!-- Sidebar header -->
<div class="flex items-center gap-3 mb-5 px-2">
    <img src="{{ asset('images/annur_logo2.png') }}" alt="Annur" class="h-11 w-auto max-w-12 object-contain shrink-0">
    <div>
        <h1 class="text-headline-md font-headline-md text-on-primary">YPI Nurrahim An-nur</h1>
        <p class="text-body-sm font-body-sm text-on-primary-container">Management System</p>
        @if (auth()->user()->isTuUnit())
            <p class="text-label-sm font-label-sm text-on-primary-container">TU Unit {{ auth()->user()->school_level?->value ?? '-' }}</p>
        @elseif (auth()->user()->isEmployee())
            <p class="text-label-sm font-label-sm text-on-primary-container">Portal Pegawai</p>
        @elseif (auth()->user()->isAdminKepegawaian())
            <p class="text-label-sm font-label-sm text-on-primary-container">Admin Kepegawaian</p>
        @elseif (auth()->user()->isAdminPayroll())
            <p class="text-label-sm font-label-sm text-on-primary-container">Admin Payroll</p>
        @endif
    </div>
</div>

<!-- Main Nav -->
<nav class="flex-1 flex flex-col gap-1 overflow-y-auto" x-data="sidebarScrollPosition()" @scroll.passive="onScroll()">
    @if (auth()->user()->isEmployee())
        <a class="{{ request()->routeIs('employee.home') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200" href="{{ route('employee.home') }}">
            <span class="material-symbols-outlined" data-icon="home">home</span>
            Beranda Pegawai
        </a>
        <a class="{{ request()->routeIs('employee.profile.*', 'profile.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200" href="{{ route('employee.profile.edit') }}">
            <span class="material-symbols-outlined" data-icon="person">person</span>
            Profil Saya
        </a>
    @elseif (auth()->user()->isTuUnit())
        @php
            $isTuStudentDataActive = request()->routeIs(
                'siswa.index',
                'siswa.show',
                'siswa.biodata',
                'siswa.bills.pdf',
            );
            $isTuProspectiveStudentActive = request()->routeIs(
                'calon-siswa.index',
                'calon-siswa.show',
                'calon-siswa.biodata',
                'calon-siswa.biodata.pdf',
                'calon-siswa.biodata-recap.export',
                'calon-siswa.update',
            );
            $isTuReportActive = request()->routeIs('laporan.*');
        @endphp
        <!-- Siswa -->
        <div class="flex flex-col gap-1" x-data="sidebarMenu('siswa', true)">
            <button
                type="button"
                id="nav-student-toggle"
                aria-controls="nav-student-panel"
                :aria-expanded="siswaOpen ? 'true' : 'false'"
                @click="toggle()"
                class="w-full text-left text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
            >
                <span class="flex items-center gap-3">
                    <span class="material-symbols-outlined" data-icon="group">group</span>
                    <span>Siswa</span>
                </span>
                <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="siswaOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
            </button>
            <div id="nav-student-panel" role="region" aria-labelledby="nav-student-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="siswaOpen" x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
                <a class="{{ $isTuStudentDataActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('siswa.index') }}">
                    <span class="material-symbols-outlined text-[20px]" data-icon="person">person</span>
                    Data Siswa
                </a>
                <a class="{{ $isTuProspectiveStudentActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('calon-siswa.index') }}">
                    <span class="material-symbols-outlined text-[20px]" data-icon="person_add">person_add</span>
                    Calon Siswa
                </a>
                <a class="{{ $isTuReportActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('laporan.index', ['tab' => 'class']) }}">
                    <span class="material-symbols-outlined text-[20px]" data-icon="assessment">assessment</span>
                    Laporan
                </a>
            </div>
        </div>
        <div class="mt-1 flex flex-col gap-1" x-data="sidebarMenu('staffing', @json($isStaffingActive))">
            <button type="button" id="nav-staffing-toggle" aria-controls="nav-staffing-panel" :aria-expanded="staffingOpen ? 'true' : 'false'" @click="toggle()" class="w-full text-left {{ $isStaffingActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200">
                <span class="flex items-center gap-3"><span class="material-symbols-outlined" data-icon="badge">badge</span><span>Kepegawaian</span></span>
                <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="staffingOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
            </button>
            <div id="nav-staffing-panel" role="region" aria-labelledby="nav-staffing-toggle" class="ml-4 flex flex-col gap-1 border-l-2 border-on-primary-fixed-variant/50 pl-3" x-show="staffingOpen" x-transition>
                <a class="{{ request()->routeIs('daily-attendance-monitoring.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('daily-attendance-monitoring.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="fact_check">fact_check</span>
                    <span>Monitoring Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-recap.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_view_month">calendar_view_month</span>
                    <span>Rekap Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-report.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="assessment">assessment</span>
                    <span>Laporan Absensi</span>
                </a>
            </div>
        </div>
        @can('input-payroll-quantity')
            <div class="mt-1 flex flex-col gap-1" x-data="sidebarMenu('payroll', @json($isPayrollActive))">
                <button type="button" id="nav-payroll-toggle" aria-controls="nav-payroll-panel" :aria-expanded="payrollOpen ? 'true' : 'false'" @click="toggle()" class="w-full text-left {{ $isPayrollActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200">
                    <span class="flex items-center gap-3"><span class="material-symbols-outlined" data-icon="payments">payments</span><span>Penggajian</span></span>
                    <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="payrollOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
                </button>
                <div id="nav-payroll-panel" role="region" aria-labelledby="nav-payroll-toggle" class="ml-4 flex flex-col gap-1 border-l-2 border-on-primary-fixed-variant/50 pl-3" x-show="payrollOpen" x-transition>
                    <a class="{{ request()->routeIs('payroll-quantity-input.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-quantity-input.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="edit_note">edit_note</span>
                        <span>Input Data Payroll</span>
                    </a>
                </div>
            </div>
        @endcan
    @elseif (auth()->user()->isAdminKepegawaian())
        <!-- Kepegawaian -->
        <div class="flex flex-col gap-1" x-data="sidebarMenu('staffing', @json($isStaffingActive))">
            <button
                type="button"
                id="nav-staffing-toggle"
                aria-controls="nav-staffing-panel"
                :aria-expanded="staffingOpen ? 'true' : 'false'"
                @click="toggle()"
                class="w-full text-left {{ $isStaffingActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
            >
                <span class="flex items-center gap-3">
                    <span class="material-symbols-outlined" data-icon="badge">badge</span>
                    <span>Kepegawaian</span>
                </span>
                <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="staffingOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
            </button>
            <div id="nav-staffing-panel" role="region" aria-labelledby="nav-staffing-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="staffingOpen" x-transition>
                <a class="{{ request()->routeIs('employees.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('employees.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="group">group</span>
                    <span>Data Pegawai</span>
                </a>
                <a class="{{ request()->routeIs('school-units.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('school-units.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="apartment">apartment</span>
                    <span>Unit Sekolah</span>
                </a>
                <a class="{{ request()->routeIs('attendance-locations.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-locations.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="location_on">location_on</span>
                    <span>Lokasi Absensi</span>
                </a>
                <a class="{{ request()->routeIs('daily-attendance-monitoring.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('daily-attendance-monitoring.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="fact_check">fact_check</span>
                    <span>Monitoring Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-recap.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_view_month">calendar_view_month</span>
                    <span>Rekap Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-report.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="assessment">assessment</span>
                    <span>Laporan Absensi</span>
                </a>
                @can('manage-attendance-selfie-retention')
                    <a class="{{ request()->routeIs('attendance-selfie-maintenance.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-selfie-maintenance.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="cleaning_services">cleaning_services</span>
                        <span>Pembersihan Foto Absensi</span>
                    </a>
                @endcan
                <a class="{{ request()->routeIs('employee-schedules.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('employee-schedules.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_month">calendar_month</span>
                    <span>Jadwal Kerja</span>
                </a>
                <a class="{{ request()->routeIs('attendance-group-work-schedules.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-group-work-schedules.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="schedule">schedule</span>
                    <span>Pengaturan Jam Kerja</span>
                </a>
                <a class="{{ request()->routeIs('attendance-group-calendar.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-group-calendar.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="event_available">event_available</span>
                    <span>Kalender Bersama</span>
                </a>
                <a class="{{ request()->routeIs('work-shifts.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('work-shifts.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="schedule">schedule</span>
                    <span>Master Shift</span>
                </a>
                <a class="{{ request()->routeIs('schedule-templates.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('schedule-templates.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="event_repeat">event_repeat</span>
                    <span>Template Jadwal</span>
                </a>
                <a class="{{ request()->routeIs('bulk-schedule-assignments.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('bulk-schedule-assignments.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="group_add">group_add</span>
                    <span>Terapkan Jadwal Massal</span>
                </a>
            </div>
        </div>
    @elseif (auth()->user()->isAdminPayroll())
        <!-- Absensi -->
        <div class="flex flex-col gap-1" x-data="sidebarMenu('staffing', @json($isStaffingActive))">
            <button
                type="button"
                id="nav-staffing-toggle"
                aria-controls="nav-staffing-panel"
                :aria-expanded="staffingOpen ? 'true' : 'false'"
                @click="toggle()"
                class="w-full text-left {{ $isStaffingActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
            >
                <span class="flex items-center gap-3">
                    <span class="material-symbols-outlined" data-icon="badge">badge</span>
                    <span>Absensi</span>
                </span>
                <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="staffingOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
            </button>
            <div id="nav-staffing-panel" role="region" aria-labelledby="nav-staffing-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="staffingOpen" x-transition>
                <a class="{{ request()->routeIs('daily-attendance-monitoring.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('daily-attendance-monitoring.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="fact_check">fact_check</span>
                    <span>Monitoring Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-recap.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_view_month">calendar_view_month</span>
                    <span>Rekap Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-report.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="assessment">assessment</span>
                    <span>Laporan Absensi</span>
                </a>
            </div>
        </div>

        @can('manage-payroll')
            <!-- Penggajian -->
            <div class="mt-1 flex flex-col gap-1" x-data="sidebarMenu('payroll', @json($isPayrollActive))">
                <button
                    type="button"
                    id="nav-payroll-toggle"
                    aria-controls="nav-payroll-panel"
                    :aria-expanded="payrollOpen ? 'true' : 'false'"
                    @click="toggle()"
                    class="w-full text-left {{ $isPayrollActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
                >
                    <span class="flex items-center gap-3">
                        <span class="material-symbols-outlined" data-icon="payments">payments</span>
                        <span>Penggajian</span>
                    </span>
                    <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="payrollOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
                </button>
                <div id="nav-payroll-panel" role="region" aria-labelledby="nav-payroll-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="payrollOpen" x-transition>
                    <a class="{{ request()->routeIs('payroll-dashboard.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-dashboard.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="dashboard">dashboard</span>
                        <span>Dashboard Payroll</span>
                    </a>
                    <a class="{{ request()->routeIs('payroll-components.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-components.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="tune">tune</span>
                        <span>Master Komponen Gaji</span>
                    </a>
                    <a class="{{ request()->routeIs('payroll-employee-configuration.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-employee-configuration.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="badge">badge</span>
                        <span>Konfigurasi Payroll Pegawai</span>
                    </a>
                    <a class="{{ request()->routeIs('payroll-quantity-input.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-quantity-input.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="edit_note">edit_note</span>
                        <span>Input Data Payroll</span>
                    </a>
                    <a class="{{ request()->routeIs('monthly-payroll.*', 'payroll-fix.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('monthly-payroll.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_month">calendar_month</span>
                        <span>Penggajian Bulanan</span>
                    </a>
                    <a class="{{ request()->routeIs('payroll-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-report.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="summarize">summarize</span>
                        <span>Laporan Payroll</span>
                    </a>
                    <a class="{{ request()->routeIs('thr-management.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('thr-management.index') }}">
                        <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="redeem">redeem</span>
                        <span>Pengelolaan THR</span>
                    </a>
                </div>
            </div>
        @endcan
    @else
    <a class="{{ request()->routeIs('dashboard') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200" href="{{ route('dashboard') }}">
        <span class="material-symbols-outlined" data-icon="dashboard">dashboard</span>
        Dashboard
    </a>

    <!-- Siswa -->
    <div class="flex flex-col gap-1" x-data="sidebarMenu('siswa', @json($isStudentActive))">
        <button
            type="button"
            id="nav-student-toggle"
            aria-controls="nav-student-panel"
            :aria-expanded="siswaOpen ? 'true' : 'false'"
            @click="toggle()"
            class="w-full text-left {{ $isStudentActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
        >
            <span class="flex items-center gap-3">
                <span class="material-symbols-outlined" data-icon="group">group</span>
                <span>Siswa</span>
            </span>
            <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="siswaOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
        </button>
        <div id="nav-student-panel" role="region" aria-labelledby="nav-student-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="siswaOpen" x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <a class="{{ $isStudentDataActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('siswa.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="person">person</span>
                Data Siswa
            </a>
            <a class="{{ $isCalonSiswaActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('calon-siswa.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="person_add">person_add</span>
                Calon Siswa
            </a>
            <a class="{{ $isStudentExamActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('siswa.exam-eligibility') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="fact_check">fact_check</span>
                Kelayakan Ujian
            </a>
            <a class="{{ $isStudentPaymentActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('pembayaran.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="payments">payments</span>
                Pembayaran
            </a>
            <a class="{{ $isStudentReportActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('laporan.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="assessment">assessment</span>
                Laporan
            </a>
        </div>
    </div>

    <!-- Jemputan -->
    <div class="flex flex-col gap-1" x-data="sidebarMenu('jemputan', @json($isJemputanActive))">
        <button
            type="button"
            id="nav-jemputan-toggle"
            aria-controls="nav-jemputan-panel"
            :aria-expanded="jemputanOpen ? 'true' : 'false'"
            @click="toggle()"
            class="w-full text-left {{ $isJemputanActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
        >
            <span class="flex items-center gap-3">
                <span class="material-symbols-outlined" data-icon="airport_shuttle">airport_shuttle</span>
                <span>Jemputan</span>
            </span>
            <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="jemputanOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
        </button>
        <div id="nav-jemputan-panel" role="region" aria-labelledby="nav-jemputan-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="jemputanOpen" x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <a class="{{ request()->routeIs('jemputan.drivers.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('jemputan.drivers.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="groups">groups</span>
                Kelompok Sopir
            </a>
            <a class="{{ request()->routeIs('jemputan.recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('jemputan.recap.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="table_view">table_view</span>
                Rekap Jemputan
            </a>
            <a class="{{ request()->routeIs('jemputan.salary.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('jemputan.salary.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="payments">payments</span>
                Gaji Sopir
            </a>
            <a class="{{ request()->routeIs('jemputan.semester-recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('jemputan.semester-recap.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="calendar_view_month">calendar_view_month</span>
                Rekap 6 Bulan
            </a>
        </div>
    </div>

    <!-- Daycare -->
    <div class="flex flex-col gap-1" x-data="sidebarMenu('daycare', @json($isDaycareActive))">
        <button
            type="button"
            id="nav-daycare-toggle"
            aria-controls="nav-daycare-panel"
            :aria-expanded="daycareOpen ? 'true' : 'false'"
            @click="toggle()"
            class="w-full text-left {{ $isDaycareActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
        >
            <span class="flex items-center gap-3">
                <span class="material-symbols-outlined" data-icon="child_care">child_care</span>
                <span>Daycare</span>
            </span>
            <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="daycareOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
        </button>
        <div id="nav-daycare-panel" role="region" aria-labelledby="nav-daycare-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="daycareOpen" x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <a class="{{ $isDaycareDataActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('daycare.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="group">group</span>
                Data Daycare
            </a>
            <a class="{{ $isDaycarePaymentActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('daycare.payment.entry') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="receipt_long">receipt_long</span>
                Pembayaran
            </a>
            <a class="{{ $isDaycareReportActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('daycare.report.daily') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="description">description</span>
                Laporan
            </a>
        </div>
    </div>

    <!-- Master Data -->
    <div class="flex flex-col gap-1" x-data="sidebarMenu('masterData', @json($isMasterDataActive))">
        <button
            type="button"
            id="nav-master-data-toggle"
            aria-controls="nav-master-data-panel"
            :aria-expanded="masterDataOpen ? 'true' : 'false'"
            @click="toggle()"
            class="w-full text-left {{ $isMasterDataActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
        >
            <span class="flex items-center gap-3">
                <span class="material-symbols-outlined" data-icon="database">database</span>
                <span>Master Data</span>
            </span>
            <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="masterDataOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
        </button>
        <div id="nav-master-data-panel" role="region" aria-labelledby="nav-master-data-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="masterDataOpen" x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <a class="{{ request()->routeIs('bank.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('bank.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="account_balance">account_balance</span>
                Bank
            </a>
            <a class="{{ request()->routeIs('jenis-pembayaran.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('jenis-pembayaran.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="tune">tune</span>
                Jenis Bayar
            </a>
            <a class="{{ request()->routeIs('kategori-siswa.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('kategori-siswa.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="label">label</span>
                Kategori Siswa
            </a>
            <a class="{{ request()->routeIs('tarif-pembayaran.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('tarif-pembayaran.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="request_quote">request_quote</span>
                Tarif SPP
            </a>
            <a class="{{ request()->routeIs('kelas.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('kelas.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="class">class</span>
                Kelas
            </a>
            <a class="{{ request()->routeIs('tahun-ajaran.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('tahun-ajaran.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="calendar_today">calendar_today</span>
                Tahun Ajaran
            </a>
            <a class="{{ request()->routeIs('aturan-kenaikan-kelas.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('aturan-kenaikan-kelas.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="rule">rule</span>
                Aturan Kelas
            </a>
            <a class="{{ request()->routeIs('ppdb.default-class-mappings.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('ppdb.default-class-mappings.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="tune">tune</span>
                Kelas Default PPDB
            </a>
            <a class="{{ request()->routeIs('ppdb.academic-year-settings.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-1.5 transition-colors duration-200" href="{{ route('ppdb.academic-year-settings.index') }}">
                <span class="material-symbols-outlined text-[20px]" data-icon="event_available">event_available</span>
                Tahun Ajaran PPDB
            </a>
        </div>
    </div>

    <!-- Kepegawaian -->
    <div class="flex flex-col gap-1" x-data="sidebarMenu('staffing', @json($isStaffingActive))">
        <button
            type="button"
            id="nav-staffing-toggle"
            aria-controls="nav-staffing-panel"
            :aria-expanded="staffingOpen ? 'true' : 'false'"
            @click="toggle()"
            class="w-full text-left {{ $isStaffingActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
        >
            <span class="flex items-center gap-3">
                <span class="material-symbols-outlined" data-icon="badge">badge</span>
                <span>Kepegawaian</span>
            </span>
            <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="staffingOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
        </button>
        <div id="nav-staffing-panel" role="region" aria-labelledby="nav-staffing-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="staffingOpen" x-transition>
            <a class="{{ request()->routeIs('employees.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('employees.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="group">group</span>
                <span>Data Pegawai</span>
            </a>
            <a class="{{ request()->routeIs('school-units.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('school-units.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="apartment">apartment</span>
                <span>Unit Sekolah</span>
            </a>
            @if (auth()->user()->isSuperAdmin())
                <a class="{{ request()->routeIs('attendance-locations.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-locations.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="location_on">location_on</span>
                    <span>Lokasi Absensi</span>
                </a>
            @endif
            @can('view-daily-attendance-monitoring')
                <a class="{{ request()->routeIs('daily-attendance-monitoring.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('daily-attendance-monitoring.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="fact_check">fact_check</span>
                    <span>Monitoring Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-recap.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-recap.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_view_month">calendar_view_month</span>
                    <span>Rekap Absensi</span>
                </a>
                <a class="{{ request()->routeIs('attendance-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-report.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="assessment">assessment</span>
                    <span>Laporan Absensi</span>
                </a>
            @endcan
            @can('manage-attendance-selfie-retention')
                <a class="{{ request()->routeIs('attendance-selfie-maintenance.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-selfie-maintenance.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="cleaning_services">cleaning_services</span>
                    <span>Pembersihan Foto Absensi</span>
                </a>
            @endcan
            <a class="{{ request()->routeIs('employee-schedules.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('employee-schedules.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_month">calendar_month</span>
                <span>Jadwal Kerja</span>
            </a>
            <a class="{{ request()->routeIs('attendance-group-work-schedules.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-group-work-schedules.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="schedule">schedule</span>
                <span>Pengaturan Jam Kerja</span>
            </a>
            <a class="{{ request()->routeIs('attendance-group-calendar.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('attendance-group-calendar.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="event_available">event_available</span>
                <span>Kalender Bersama</span>
            </a>
            <a class="{{ request()->routeIs('work-shifts.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('work-shifts.index') }}">
                <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="schedule">schedule</span>
                <span>Master Shift</span>
            </a>
        </div>
    </div>

    @can('manage-payroll')
        <!-- Penggajian -->
        <div class="mt-1 flex flex-col gap-1" x-data="sidebarMenu('payroll', @json($isPayrollActive))">
            <button
                type="button"
                id="nav-payroll-toggle"
                aria-controls="nav-payroll-panel"
                :aria-expanded="payrollOpen ? 'true' : 'false'"
                @click="toggle()"
                class="w-full text-left {{ $isPayrollActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center justify-between gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200"
            >
                <span class="flex items-center gap-3">
                    <span class="material-symbols-outlined" data-icon="payments">payments</span>
                    <span>Penggajian</span>
                </span>
                <span class="material-symbols-outlined text-[20px] transition-transform duration-200" :class="payrollOpen ? 'rotate-180' : ''" data-icon="expand_more">expand_more</span>
            </button>
            <div id="nav-payroll-panel" role="region" aria-labelledby="nav-payroll-toggle" class="ml-4 pl-3 border-l-2 border-on-primary-fixed-variant/50 flex flex-col gap-1" x-show="payrollOpen" x-transition>
                <a class="{{ request()->routeIs('payroll-dashboard.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-dashboard.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="dashboard">dashboard</span>
                    <span>Dashboard Payroll</span>
                </a>
                <a class="{{ request()->routeIs('payroll-components.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-components.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="tune">tune</span>
                    <span>Master Komponen Gaji</span>
                </a>
                <a class="{{ request()->routeIs('payroll-employee-configuration.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-employee-configuration.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="badge">badge</span>
                    <span>Konfigurasi Payroll Pegawai</span>
                </a>
                <a class="{{ request()->routeIs('payroll-quantity-input.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-quantity-input.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="edit_note">edit_note</span>
                    <span>Input Data Payroll</span>
                </a>
                <a class="{{ request()->routeIs('monthly-payroll.*', 'payroll-fix.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('monthly-payroll.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="calendar_month">calendar_month</span>
                    <span>Penggajian Bulanan</span>
                </a>
                <a class="{{ request()->routeIs('payroll-report.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('payroll-report.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="summarize">summarize</span>
                    <span>Laporan Payroll</span>
                </a>
                <a class="{{ request()->routeIs('thr-management.*') ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} flex items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-body-sm transition-colors duration-200" href="{{ route('thr-management.index') }}">
                    <span class="material-symbols-outlined shrink-0 text-[20px]" data-icon="redeem">redeem</span>
                    <span>Pengelolaan THR</span>
                </a>
            </div>
        </div>
    @endcan
    @endif
</nav>

<!-- Footer Nav -->
<div class="mt-auto pt-3 border-t border-on-primary-fixed-variant flex flex-col gap-1">
    @if (! auth()->user()->isTuUnit() && ! auth()->user()->isEmployee() && ! auth()->user()->isAdminKepegawaian() && ! auth()->user()->isAdminPayroll())
        <a class="text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200" href="#">
            <span class="material-symbols-outlined" data-icon="settings">settings</span>
            Pengaturan
        </a>
        @if (auth()->user()->isSuperAdmin())
            <a class="{{ $isAccountActive ? 'bg-secondary-container text-on-secondary-container font-bold' : 'text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary' }} rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200" href="{{ route('akun.index') }}">
                <span class="material-symbols-outlined" data-icon="manage_accounts">manage_accounts</span>
                Manajemen Akun
            </a>
        @endif
    @endif
    <form method="POST" action="{{ route(auth()->user()->isEmployee() ? 'employee.logout' : 'logout') }}">
        @csrf
        <button type="submit" class="w-full text-on-primary-container hover:bg-on-primary-fixed-variant hover:text-on-primary rounded-lg flex items-center gap-3 px-3 py-2 scale-95 active:scale-90 transition-transform transition-colors duration-200 cursor-pointer">
            <span class="material-symbols-outlined" data-icon="logout">logout</span>
            Keluar
        </button>
    </form>
</div>
