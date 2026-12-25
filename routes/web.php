<?php

use App\Http\Controllers\AttendanceReportExportController;
use App\Http\Controllers\AttendanceReportPdfController;
use App\Http\Controllers\AttendanceSelfieController;
use App\Http\Controllers\Auth\EmployeeAuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\DaycareDailyReportExportController;
use App\Http\Controllers\DaycareDailyReportHistoryPdfController;
use App\Http\Controllers\DaycareDailyReportPdfController;
use App\Http\Controllers\DaycareMonthlyReportExportController;
use App\Http\Controllers\DaycareMonthlyReportPdfController;
use App\Http\Controllers\EmployeePayrollSlipPdfController;
use App\Http\Controllers\EmployeePwaAssetController;
use App\Http\Controllers\EmployeeThrSlipPdfController;
use App\Http\Controllers\JemputanDriverRecapExportController;
use App\Http\Controllers\JemputanDriverSalaryExportController;
use App\Http\Controllers\JemputanDriverSemesterRecapExportController;
use App\Http\Controllers\PayrollReportExportController;
use App\Http\Controllers\PayrollSlipPdfController;
use App\Http\Controllers\PpdbBiodataPdfController;
use App\Http\Controllers\PpdbBiodataRecapExportController;
use App\Http\Controllers\PpdbDocumentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReceiptPrintController;
use App\Http\Controllers\SchoolBankRecapExportController;
use App\Http\Controllers\SchoolBankRecapPdfController;
use App\Http\Controllers\SchoolDailyReportExportController;
use App\Http\Controllers\SchoolDailyReportHistoryPdfController;
use App\Http\Controllers\SchoolDailyReportPdfController;
use App\Http\Controllers\SchoolMonthlyAllUnitsReportExportController;
use App\Http\Controllers\SchoolMonthlyAllUnitsReportPdfController;
use App\Http\Controllers\SchoolMonthlyByLevelReportExportController;
use App\Http\Controllers\SchoolMonthlyByLevelReportPdfController;
use App\Http\Controllers\SchoolMonthlyReportExportController;
use App\Http\Controllers\SchoolMonthlyReportPdfController;
use App\Http\Controllers\StudentBillsPdfController;
use App\Http\Controllers\StudentClassPaymentRecapExportController;
use App\Http\Controllers\StudentExamEligibilityExportController;
use App\Http\Controllers\StudentTargetArrearsReportExportController;
use App\Http\Controllers\StudentTargetArrearsReportPdfController;
use App\Http\Controllers\StudentUnitClassPaymentRecapExportController;
use App\Http\Controllers\ThrSlipPdfController;
use App\Http\Middleware\AddPrivateResponseHeaders;
use App\Http\Middleware\RestrictEmployeeAccess;
use App\Http\Middleware\RestrictTuUnitAccess;
use App\Livewire\AcademicYearManagement;
use App\Livewire\AccountManagement;
use App\Livewire\AttendanceGroupCalendarManagement;
use App\Livewire\AttendanceGroupWorkScheduleManagement;
use App\Livewire\AttendanceLocationManagement;
use App\Livewire\AttendanceRecap;
use App\Livewire\AttendanceReport;
use App\Livewire\AttendanceSelfieMaintenance;
use App\Livewire\BankManagement;
use App\Livewire\BulkScheduleAssignmentManagement;
use App\Livewire\ClassPromotionRuleManagement;
use App\Livewire\DailyAttendanceMonitoring;
use App\Livewire\Dashboard;
use App\Livewire\DaycareBulkUpdate;
use App\Livewire\DaycareDailyReport;
use App\Livewire\DaycareDetail;
use App\Livewire\DaycareImport;
use App\Livewire\DaycareManagement;
use App\Livewire\DaycarePaymentCreate;
use App\Livewire\DaycarePaymentEdit;
use App\Livewire\DaycarePaymentEntry;
use App\Livewire\DaycarePaymentShow;
use App\Livewire\EmployeeBulkUpdate;
use App\Livewire\EmployeeHome;
use App\Livewire\EmployeeImport;
use App\Livewire\EmployeeManagement;
use App\Livewire\EmployeePayslips;
use App\Livewire\EmployeePayslipShow;
use App\Livewire\EmployeeThrSlipShow;
use App\Livewire\EmployeeWorkScheduleManagement;
use App\Livewire\JemputanDriverManagement;
use App\Livewire\JemputanDriverRecap;
use App\Livewire\JemputanDriverSalary;
use App\Livewire\JemputanDriverSemesterRecap;
use App\Livewire\MonthlyPayrollManagement;
use App\Livewire\PaymentCorrection;
use App\Livewire\PaymentCreate;
use App\Livewire\PaymentEdit;
use App\Livewire\PaymentIndex;
use App\Livewire\PaymentRateManagement;
use App\Livewire\PaymentShow;
use App\Livewire\PaymentTypeManagement;
use App\Livewire\PayrollComponentManagement;
use App\Livewire\PayrollDashboard;
use App\Livewire\PayrollEmployeeConfiguration;
use App\Livewire\PayrollFix;
use App\Livewire\PayrollQuantityInput;
use App\Livewire\PayrollReport;
use App\Livewire\PpdbAcademicYearSettingsManagement;
use App\Livewire\PpdbDefaultClassMappingManagement;
use App\Livewire\PpdbPublicRegistration;
use App\Livewire\PpdbPublicRegistrationSuccess;
use App\Livewire\ProspectivePaymentCreate;
use App\Livewire\ProspectivePaymentEdit;
use App\Livewire\ProspectivePaymentShow;
use App\Livewire\ProspectivePaymentWorkspace;
use App\Livewire\ProspectiveStudentBulkUpdate;
use App\Livewire\ProspectiveStudentDetail;
use App\Livewire\ProspectiveStudentImport;
use App\Livewire\ProspectiveStudentManagement;
use App\Livewire\ScheduleTemplateManagement;
use App\Livewire\SchoolClassManagement;
use App\Livewire\SchoolDailyReport;
use App\Livewire\SchoolUnitManagement;
use App\Livewire\StudentBulkUpdate;
use App\Livewire\StudentCategoryManagement;
use App\Livewire\StudentDetail;
use App\Livewire\StudentExamEligibility;
use App\Livewire\StudentImport;
use App\Livewire\StudentManagement;
use App\Livewire\StudentManualPaymentEdit;
use App\Livewire\StudentPaymentSettings;
use App\Livewire\ThrManagement;
use App\Livewire\TuProspectiveStudentBiodata;
use App\Livewire\TuStudentBiodata;
use App\Livewire\WorkShiftManagement;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\JemputanDriver;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\WorkShift;
use App\Services\AttendanceRecapService;
use App\Services\DailyAttendanceMonitoringService;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::controller(EmployeePwaAssetController::class)
    ->prefix('pegawai')
    ->name('employee.pwa.')
    ->group(function (): void {
        Route::get('/manifest.webmanifest', 'manifest')->name('manifest');
        Route::get('/sw.js', 'serviceWorker')->name('service-worker');
        Route::get('/offline.html', 'offline')->name('offline');
        Route::get('/icons/{filename}', 'icon')
            ->where('filename', 'icon-192\.png|icon-512\.png|icon-maskable-512\.png|apple-touch-icon\.png')
            ->name('icon');
    });

Route::controller(EmployeeAuthenticatedSessionController::class)
    ->prefix('pegawai')
    ->name('employee.')
    ->middleware(AddPrivateResponseHeaders::class)
    ->group(function (): void {
        Route::get('/', 'entry')->name('entry');
        Route::get('/login', 'create')->name('login');
        Route::post('/login', 'store')->name('login.store');
    });

Route::get('/ppdb/daftar', PpdbPublicRegistration::class)
    ->middleware(AddPrivateResponseHeaders::class, 'throttle:ppdb-public-register')
    ->name('ppdb.public.register');

Route::get('/ppdb/berhasil/{reference}', PpdbPublicRegistrationSuccess::class)
    ->middleware(AddPrivateResponseHeaders::class, 'throttle:ppdb-public-success')
    ->where('reference', '[a-f0-9]{64}')
    ->name('ppdb.public.success');

Route::get('/ppdb/documents/{ppdbDocument}/preview', [PpdbDocumentController::class, 'preview'])
    ->middleware(['auth', AddPrivateResponseHeaders::class])
    ->name('ppdb.documents.preview');

Route::get('/ppdb/documents/{ppdbDocument}/download', [PpdbDocumentController::class, 'download'])
    ->middleware(['auth', AddPrivateResponseHeaders::class])
    ->name('ppdb.documents.download');

Route::get('/dashboard', Dashboard::class)
    ->middleware('auth')
    ->name('dashboard');

Route::get('/pegawai/beranda', EmployeeHome::class)
    ->middleware(['auth', 'can:access-employee-portal'])
    ->name('employee.home');

Route::middleware(['auth', 'can:access-employee-portal'])
    ->prefix('pegawai')
    ->name('employee.')
    ->group(function (): void {
        Route::get('/password/wajib-ganti', [PasswordController::class, 'changeRequired'])->name('password.change-required');
        Route::get('/slip-gaji', EmployeePayslips::class)->middleware(AddPrivateResponseHeaders::class)->name('payslips.index');
        Route::get('/slip-gaji/{payroll}', EmployeePayslipShow::class)->middleware(AddPrivateResponseHeaders::class)->name('payslips.show');
        Route::get('/slip-gaji/{payroll}/pdf', EmployeePayrollSlipPdfController::class)->middleware(AddPrivateResponseHeaders::class)->name('payslips.pdf');
        Route::get('/slip-thr/{transaction}', EmployeeThrSlipShow::class)->middleware(AddPrivateResponseHeaders::class)->name('thr-slips.show');
        Route::get('/slip-thr/{transaction}/pdf', EmployeeThrSlipPdfController::class)->middleware(AddPrivateResponseHeaders::class)->name('thr-slips.pdf');
        Route::get('/profil', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profil', [ProfileController::class, 'update'])->name('profile.update');
        Route::patch('/profil/biodata', [ProfileController::class, 'updateEmployeeBiodata'])->name('profile.biodata.update');
        Route::put('/password', [PasswordController::class, 'update'])->name('password.update');
        Route::post('/logout', [EmployeeAuthenticatedSessionController::class, 'destroy'])->name('logout');
    });

Route::get('/kepegawaian/pegawai', EmployeeManagement::class)
    ->middleware(['auth', 'can:viewAny,'.Employee::class])
    ->name('employees.index');

Route::get('/kepegawaian/pegawai/import', EmployeeImport::class)
    ->middleware(['auth', 'can:import,'.Employee::class])
    ->withoutMiddleware([RestrictTuUnitAccess::class, RestrictEmployeeAccess::class])
    ->name('employees.import');

Route::get('/kepegawaian/pegawai/bulk-update', EmployeeBulkUpdate::class)
    ->middleware(['auth', 'can:bulkUpdate,'.Employee::class])
    ->withoutMiddleware([RestrictTuUnitAccess::class, RestrictEmployeeAccess::class])
    ->name('employees.bulk-update');

Route::get('/kepegawaian/unit', SchoolUnitManagement::class)
    ->middleware(['auth', 'can:viewAny,'.SchoolUnit::class])
    ->name('school-units.index');

Route::get('/kepegawaian/lokasi-absensi', AttendanceLocationManagement::class)
    ->middleware(['auth', 'can:viewAny,'.AttendanceLocation::class])
    ->name('attendance-locations.index');

Route::get('/kepegawaian/monitoring-absensi', DailyAttendanceMonitoring::class)
    ->middleware(['auth', 'can:'.DailyAttendanceMonitoringService::ABILITY, AddPrivateResponseHeaders::class])
    ->name('daily-attendance-monitoring.index');

Route::get('/kepegawaian/rekap-absensi', AttendanceRecap::class)
    ->middleware(['auth', 'can:'.AttendanceRecapService::ABILITY, AddPrivateResponseHeaders::class])
    ->name('attendance-recap.index');

Route::get('/kepegawaian/laporan-absensi', AttendanceReport::class)
    ->middleware(['auth', 'can:'.AttendanceRecapService::ABILITY, AddPrivateResponseHeaders::class])
    ->name('attendance-report.index');

Route::get('/kepegawaian/laporan-absensi/export', AttendanceReportExportController::class)
    ->middleware(['auth', 'can:'.AttendanceRecapService::ABILITY, AddPrivateResponseHeaders::class])
    ->name('attendance-report.export');

Route::get('/kepegawaian/laporan-absensi/pdf', AttendanceReportPdfController::class)
    ->middleware(['auth', 'can:'.AttendanceRecapService::ABILITY, AddPrivateResponseHeaders::class])
    ->name('attendance-report.pdf');

Route::get('/kepegawaian/pembersihan-foto-absensi', AttendanceSelfieMaintenance::class)
    ->middleware(['auth', 'can:'.AttendanceSelfieMaintenance::ABILITY, AddPrivateResponseHeaders::class])
    ->name('attendance-selfie-maintenance.index');

Route::get('/kepegawaian/monitoring-absensi/selfie/{attendance}/{type}', AttendanceSelfieController::class)
    ->middleware(['auth', 'can:'.DailyAttendanceMonitoringService::ABILITY, AddPrivateResponseHeaders::class])
    ->whereNumber('attendance')
    ->whereIn('type', ['check-in', 'check-out'])
    ->name('daily-attendance-monitoring.selfie');

Route::get('/kepegawaian/jadwal', EmployeeWorkScheduleManagement::class)
    ->middleware(['auth', 'can:viewAny,'.EmployeeWorkSchedule::class])
    ->name('employee-schedules.index');

Route::get('/kepegawaian/pengaturan-jam-kerja', AttendanceGroupWorkScheduleManagement::class)
    ->middleware(['auth', 'can:viewAny,'.AttendanceGroupWorkSchedule::class])
    ->name('attendance-group-work-schedules.index');

Route::get('/kepegawaian/kalender-bersama', AttendanceGroupCalendarManagement::class)
    ->middleware(['auth', 'can:viewAny,'.AttendanceGroupDateRule::class])
    ->name('attendance-group-calendar.index');

Route::get('/kepegawaian/shift', WorkShiftManagement::class)
    ->middleware(['auth', 'can:viewAny,'.WorkShift::class])
    ->name('work-shifts.index');

Route::get('/kepegawaian/template-jadwal', ScheduleTemplateManagement::class)
    ->middleware(['auth', 'can:viewAny,'.ScheduleTemplate::class])
    ->name('schedule-templates.index');

Route::get('/kepegawaian/terapkan-jadwal', BulkScheduleAssignmentManagement::class)
    ->middleware(['auth', 'can:manage,'.EmployeeWorkSchedule::class])
    ->name('bulk-schedule-assignments.index');

Route::get('/penggajian/dashboard', PayrollDashboard::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('payroll-dashboard.index');

Route::get('/penggajian/komponen-gaji', PayrollComponentManagement::class)
    ->middleware(['auth', 'can:manage-payroll'])
    ->name('payroll-components.index');

Route::get('/penggajian/konfigurasi-pegawai', PayrollEmployeeConfiguration::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('payroll-employee-configuration.index');

Route::get('/penggajian/bulanan', MonthlyPayrollManagement::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('monthly-payroll.index');

Route::get('/penggajian/bulanan/{payroll}/slip-gaji.pdf', PayrollSlipPdfController::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->whereNumber('payroll')
    ->name('monthly-payroll.slip-pdf');

Route::get('/penggajian/input-data', PayrollQuantityInput::class)
    ->middleware(['auth', 'can:input-payroll-quantity', AddPrivateResponseHeaders::class])
    ->name('payroll-quantity-input.index');

Route::get('/penggajian/fix-gaji/{payroll}', PayrollFix::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('payroll-fix.edit');

Route::get('/penggajian/laporan', PayrollReport::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('payroll-report.index');

Route::get('/penggajian/thr', ThrManagement::class)
    ->middleware(['auth', 'can:manage-thr', AddPrivateResponseHeaders::class])
    ->name('thr-management.index');

Route::get('/penggajian/thr/{transaction}/slip-thr.pdf', ThrSlipPdfController::class)
    ->middleware(['auth', 'can:manage-thr', AddPrivateResponseHeaders::class])
    ->whereNumber('transaction')
    ->name('thr-management.slip-pdf');

Route::get('/penggajian/laporan/export', PayrollReportExportController::class)
    ->middleware(['auth', 'can:manage-payroll', AddPrivateResponseHeaders::class])
    ->name('payroll-report.export');

Route::view('/tu/access-pending', 'auth.tu-access-pending')
    ->middleware('auth')
    ->name('tu.pending');

Route::get('/siswa', StudentManagement::class)
    ->middleware('auth')
    ->name('siswa.index');

Route::get('/siswa/import', StudentImport::class)
    ->middleware('auth')
    ->name('siswa.import');

Route::get('/siswa/update', StudentBulkUpdate::class)
    ->middleware('auth')
    ->name('siswa.update');

Route::get('/siswa/kelayakan-kartu-ujian', StudentExamEligibility::class)
    ->middleware('auth')
    ->name('siswa.exam-eligibility');

Route::get('/siswa/kelayakan-kartu-ujian/export', StudentExamEligibilityExportController::class)
    ->middleware(['auth', AddPrivateResponseHeaders::class])
    ->name('siswa.exam-eligibility.export');

Route::get('/siswa/{student}/biodata', TuStudentBiodata::class)
    ->middleware('auth')
    ->name('siswa.biodata');

Route::get('/siswa/{student}', StudentDetail::class)
    ->middleware('auth')
    ->name('siswa.show');

Route::get('/siswa/{student}/pembayaran', StudentPaymentSettings::class)
    ->middleware('auth')
    ->name('siswa.payment-settings');

Route::get('/siswa/{student}/tagihan/cetak-pdf', StudentBillsPdfController::class)
    ->middleware('auth')
    ->name('siswa.bills.pdf');

Route::get('/calon-siswa', ProspectiveStudentManagement::class)
    ->middleware('auth')
    ->name('calon-siswa.index');

Route::get('/calon-siswa/import', ProspectiveStudentImport::class)
    ->middleware('auth')
    ->name('calon-siswa.import');

Route::get('/calon-siswa/update', ProspectiveStudentBulkUpdate::class)
    ->middleware('auth')
    ->name('calon-siswa.update');

Route::get('/calon-siswa/biodata-recap/export', PpdbBiodataRecapExportController::class)
    ->middleware(['auth', AddPrivateResponseHeaders::class])
    ->name('calon-siswa.biodata-recap.export');

Route::get('/calon-siswa/{prospectiveStudent}/biodata', TuProspectiveStudentBiodata::class)
    ->middleware('auth')
    ->name('calon-siswa.biodata');

Route::get('/calon-siswa/{prospectiveStudent}', ProspectiveStudentDetail::class)
    ->middleware('auth')
    ->name('calon-siswa.show');

Route::get('/calon-siswa/{prospectiveStudent}/biodata/pdf', PpdbBiodataPdfController::class)
    ->middleware(['auth', AddPrivateResponseHeaders::class])
    ->name('calon-siswa.biodata.pdf');

Route::get('/daycare', DaycareManagement::class)
    ->middleware('auth')
    ->name('daycare.index');

Route::get('/daycare/import', DaycareImport::class)
    ->middleware('auth')
    ->name('daycare.import');

Route::get('/daycare/update', DaycareBulkUpdate::class)
    ->middleware('auth')
    ->name('daycare.update');

Route::get('/daycare/pembayaran', DaycarePaymentEntry::class)
    ->middleware('auth')
    ->name('daycare.payment.entry');

Route::get('/daycare/laporan', DaycareDailyReport::class)
    ->middleware('auth')
    ->name('daycare.report.daily');

Route::get('/daycare/laporan/harian.xlsx', DaycareDailyReportExportController::class)
    ->middleware('auth')
    ->name('daycare.report.daily.export');

Route::get('/daycare/laporan/harian/pdf', DaycareDailyReportPdfController::class)
    ->middleware('auth')
    ->name('daycare.report.daily.pdf');

Route::get('/daycare/laporan/harian/riwayat.pdf', DaycareDailyReportHistoryPdfController::class)
    ->middleware('auth')
    ->name('daycare.report.daily.riwayat.pdf');

Route::get('/daycare/laporan/bulanan.xlsx', DaycareMonthlyReportExportController::class)
    ->middleware('auth')
    ->name('daycare.report.monthly.export');

Route::get('/daycare/laporan/bulanan/pdf', DaycareMonthlyReportPdfController::class)
    ->middleware('auth')
    ->name('daycare.report.monthly.pdf');

Route::get('/daycare/{child}/pembayaran', DaycarePaymentCreate::class)
    ->middleware('auth')
    ->name('daycare.payment.create');

Route::get('/daycare/pembayaran/{payment}/edit', DaycarePaymentEdit::class)
    ->middleware('auth')
    ->name('daycare.payment.edit');

Route::get('/daycare/pembayaran/{payment}/cetak/pdf', [ReceiptPrintController::class, 'daycarePdf'])
    ->middleware('auth')
    ->name('daycare.payment.pdf');

Route::get('/daycare/pembayaran/{payment}/cetak', [ReceiptPrintController::class, 'daycare'])
    ->middleware('auth')
    ->name('daycare.payment.print');

Route::get('/daycare/pembayaran/{payment}', DaycarePaymentShow::class)
    ->middleware('auth')
    ->name('daycare.payment.show');

Route::get('/daycare/{child}', DaycareDetail::class)
    ->middleware('auth')
    ->name('daycare.show');

Route::get('/jemputan/kelompok-sopir', JemputanDriverManagement::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.drivers.index');

Route::get('/jemputan/rekap', JemputanDriverRecap::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.recap.index');

Route::get('/jemputan/gaji', JemputanDriverSalary::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.salary.index');

Route::get('/jemputan/rekap-6-bulan', JemputanDriverSemesterRecap::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.semester-recap.index');

Route::get('/jemputan/rekap-6-bulan.xlsx', JemputanDriverSemesterRecapExportController::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.semester-recap.export');

Route::get('/jemputan/gaji.xlsx', JemputanDriverSalaryExportController::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.salary.export');

Route::get('/jemputan/rekap.xlsx', JemputanDriverRecapExportController::class)
    ->middleware(['auth', 'can:viewAny,'.JemputanDriver::class])
    ->name('jemputan.recap.export');

Route::get('/kelas', SchoolClassManagement::class)
    ->middleware('auth')
    ->name('kelas.index');

Route::get('/tahun-ajaran', AcademicYearManagement::class)
    ->middleware('auth')
    ->name('tahun-ajaran.index');

Route::get('/aturan-kenaikan-kelas', ClassPromotionRuleManagement::class)
    ->middleware('auth')
    ->name('aturan-kenaikan-kelas.index');

Route::get('/pengaturan/ppdb/kelas-default', PpdbDefaultClassMappingManagement::class)
    ->middleware('auth')
    ->name('ppdb.default-class-mappings.index');

Route::get('/pengaturan/ppdb/tahun-ajaran', PpdbAcademicYearSettingsManagement::class)
    ->middleware('auth')
    ->name('ppdb.academic-year-settings.index');

Route::get('/bank', BankManagement::class)
    ->middleware('auth')
    ->name('bank.index');

Route::get('/jenis-pembayaran', PaymentTypeManagement::class)
    ->middleware('auth')
    ->name('jenis-pembayaran.index');

Route::get('/kategori-siswa', StudentCategoryManagement::class)
    ->middleware('auth')
    ->name('kategori-siswa.index');

Route::get('/tarif-pembayaran', PaymentRateManagement::class)
    ->middleware('auth')
    ->name('tarif-pembayaran.index');

Route::get('/pembayaran', PaymentIndex::class)
    ->middleware('auth')
    ->name('pembayaran.index');

Route::get('/pembayaran/tambah', PaymentCreate::class)
    ->middleware('auth')
    ->name('pembayaran.create');

Route::get('/pembayaran/calon-siswa/{prospectiveStudent}', ProspectivePaymentWorkspace::class)
    ->middleware('auth')
    ->name('pembayaran.prospective.workspace');

Route::get('/pembayaran/calon-siswa/{prospectiveStudent}/pembayaran', ProspectivePaymentCreate::class)
    ->middleware('auth')
    ->name('pembayaran.prospective.create');

Route::get('/pembayaran/calon-siswa/pembayaran/{payment}/cetak/pdf', [ReceiptPrintController::class, 'prospectivePdf'])
    ->middleware('auth')
    ->name('pembayaran.prospective.pdf');

Route::get('/pembayaran/calon-siswa/pembayaran/{payment}/cetak', [ReceiptPrintController::class, 'prospective'])
    ->middleware('auth')
    ->name('pembayaran.prospective.print');

Route::get('/pembayaran/calon-siswa/pembayaran/{payment}', ProspectivePaymentShow::class)
    ->middleware('auth')
    ->name('pembayaran.prospective.show');

Route::get('/pembayaran/calon-siswa/pembayaran/{payment}/edit', ProspectivePaymentEdit::class)
    ->middleware('auth')
    ->name('pembayaran.prospective.edit');

Route::get('/pembayaran/{payment}/manual/edit', StudentManualPaymentEdit::class)
    ->middleware('auth')
    ->name('pembayaran.manual.edit');

Route::get('/pembayaran/{payment}/cetak/pdf', [ReceiptPrintController::class, 'studentPdf'])
    ->middleware('auth')
    ->name('pembayaran.pdf');

Route::get('/pembayaran/{payment}/cetak', [ReceiptPrintController::class, 'student'])
    ->middleware('auth')
    ->name('pembayaran.print');

Route::get('/pembayaran/{id}', PaymentShow::class)
    ->middleware('auth')
    ->name('pembayaran.show');

Route::get('/pembayaran/{id}/koreksi', PaymentCorrection::class)
    ->middleware('auth')
    ->name('pembayaran.koreksi');

Route::get('/pembayaran/{id}/edit', PaymentEdit::class)
    ->middleware('auth')
    ->name('pembayaran.edit');

Route::get('/laporan', SchoolDailyReport::class)
    ->middleware('auth')
    ->name('laporan.index');

Route::get('/laporan/harian.xlsx', SchoolDailyReportExportController::class)
    ->middleware('auth')
    ->name('laporan.harian.export');

Route::get('/laporan/harian/pdf', SchoolDailyReportPdfController::class)
    ->middleware('auth')
    ->name('laporan.harian.pdf');

Route::get('/laporan/harian/riwayat.pdf', SchoolDailyReportHistoryPdfController::class)
    ->middleware('auth')
    ->name('laporan.harian.riwayat.pdf');

Route::get('/laporan/bulanan.xlsx', SchoolMonthlyReportExportController::class)
    ->middleware('auth')
    ->name('laporan.bulanan.export');

Route::get('/laporan/bulanan/pdf', SchoolMonthlyReportPdfController::class)
    ->middleware('auth')
    ->name('laporan.bulanan.pdf');

Route::get('/laporan/per-jenjang.xlsx', SchoolMonthlyByLevelReportExportController::class)
    ->middleware('auth')
    ->name('laporan.jenjang.export');

Route::get('/laporan/per-jenjang.pdf', SchoolMonthlyByLevelReportPdfController::class)
    ->middleware('auth')
    ->name('laporan.jenjang.pdf');

Route::get('/laporan/seluruh-unit.xlsx', SchoolMonthlyAllUnitsReportExportController::class)
    ->middleware('auth')
    ->name('laporan.seluruh-unit.export');

Route::get('/laporan/seluruh-unit.pdf', SchoolMonthlyAllUnitsReportPdfController::class)
    ->middleware('auth')
    ->name('laporan.seluruh-unit.pdf');

Route::get('/laporan/rekap-bank.xlsx', SchoolBankRecapExportController::class)
    ->middleware('auth')
    ->name('laporan.bank.export');

Route::get('/laporan/rekap-bank/pdf', SchoolBankRecapPdfController::class)
    ->middleware('auth')
    ->name('laporan.bank.pdf');

Route::get('/laporan/target-tunggakan.xlsx', StudentTargetArrearsReportExportController::class)
    ->middleware('auth')
    ->name('laporan.target.export');

Route::get('/laporan/target-tunggakan.pdf', StudentTargetArrearsReportPdfController::class)
    ->middleware('auth')
    ->name('laporan.target.pdf');

Route::get('/laporan/rekap-kelas.xlsx', StudentClassPaymentRecapExportController::class)
    ->middleware('auth')
    ->name('laporan.kelas.export');

Route::get('/laporan/rekap-kelas/unit.xlsx', StudentUnitClassPaymentRecapExportController::class)
    ->middleware('auth')
    ->name('laporan.kelas.unit.export');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::get('/pengaturan/akun', AccountManagement::class)
    ->middleware(['auth', 'can:manage-accounts'])
    ->name('akun.index');

require __DIR__.'/auth.php';
