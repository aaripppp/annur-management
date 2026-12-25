<?php

namespace App\Providers;

use App\Http\Middleware\AddPrivateResponseHeaders;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureCredentialSessionIsCurrent;
use App\Http\Middleware\RestrictAdminKepegawaianAccess;
use App\Http\Middleware\RestrictAdminPayrollAccess;
use App\Http\Middleware\RestrictEmployeeAccess;
use App\Http\Middleware\RestrictTuUnitAccess;
use App\Livewire\AttendanceSelfieMaintenance;
use App\Models\AttendanceGroup;
use App\Models\AttendanceGroupDateRule;
use App\Models\AttendanceGroupWorkSchedule;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\JemputanDriver;
use App\Models\PpdbDocument;
use App\Models\ProspectiveStudent;
use App\Models\ScheduleException;
use App\Models\ScheduleTemplate;
use App\Models\SchoolUnit;
use App\Models\Student;
use App\Models\User;
use App\Models\WorkShift;
use App\Policies\AttendanceGroupDateRulePolicy;
use App\Policies\AttendanceGroupPolicy;
use App\Policies\AttendanceGroupWorkSchedulePolicy;
use App\Policies\AttendanceLocationPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\EmployeeWorkSchedulePolicy;
use App\Policies\JemputanDriverPolicy;
use App\Policies\PpdbDocumentPolicy;
use App\Policies\ProspectiveStudentPolicy;
use App\Policies\ScheduleExceptionPolicy;
use App\Policies\ScheduleTemplatePolicy;
use App\Policies\SchoolUnitPolicy;
use App\Policies\StudentPolicy;
use App\Policies\WorkShiftPolicy;
use App\Services\AttendanceCorrectionService;
use App\Services\DailyAttendanceMonitoringService;
use App\Services\EmployeeAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        RateLimiter::for('ppdb-public-register', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        RateLimiter::for('ppdb-public-success', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        Livewire::addPersistentMiddleware(AddPrivateResponseHeaders::class);
        Livewire::addPersistentMiddleware(EnsureCredentialSessionIsCurrent::class);
        Livewire::addPersistentMiddleware(EnsureActiveUser::class);
        Livewire::addPersistentMiddleware(RestrictTuUnitAccess::class);
        Livewire::addPersistentMiddleware(RestrictEmployeeAccess::class);
        Livewire::addPersistentMiddleware(RestrictAdminKepegawaianAccess::class);
        Livewire::addPersistentMiddleware(RestrictAdminPayrollAccess::class);

        Event::listen(Login::class, function (Login $event): void {
            if (! request()->hasSession()) {
                return;
            }

            EnsureCredentialSessionIsCurrent::storeFingerprint(
                request(),
                app(AuthFactory::class),
                $event->guard,
            );
        });

        Gate::policy(PpdbDocument::class, PpdbDocumentPolicy::class);
        Gate::policy(JemputanDriver::class, JemputanDriverPolicy::class);
        Gate::policy(ProspectiveStudent::class, ProspectiveStudentPolicy::class);
        Gate::policy(Student::class, StudentPolicy::class);
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(AttendanceGroupWorkSchedule::class, AttendanceGroupWorkSchedulePolicy::class);
        Gate::policy(AttendanceGroup::class, AttendanceGroupPolicy::class);
        Gate::policy(AttendanceGroupDateRule::class, AttendanceGroupDateRulePolicy::class);
        Gate::policy(AttendanceLocation::class, AttendanceLocationPolicy::class);
        Gate::policy(EmployeeWorkSchedule::class, EmployeeWorkSchedulePolicy::class);
        Gate::policy(SchoolUnit::class, SchoolUnitPolicy::class);
        Gate::policy(ScheduleException::class, ScheduleExceptionPolicy::class);
        Gate::policy(ScheduleTemplate::class, ScheduleTemplatePolicy::class);
        Gate::policy(WorkShift::class, WorkShiftPolicy::class);
        Gate::define('manage-accounts', static fn (User $user): bool => $user->isSuperAdmin());
        Gate::define('manage-payroll', static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminPayroll()));
        Gate::define('manage-thr', static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminPayroll()));
        Gate::define('manage-employee-bank-account', static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminPayroll() || $user->isAdminKepegawaian()));
        Gate::define('input-payroll-quantity', static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin()
                || $user->isAdminPayroll()
                || ($user->isTuUnit() && $user->school_level !== null)));
        Gate::define(AttendanceSelfieMaintenance::ABILITY, static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminKepegawaian()));
        Gate::define(DailyAttendanceMonitoringService::ABILITY, static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminKepegawaian() || $user->isAdminPayroll() || ($user->isTuUnit() && $user->school_level !== null)));
        Gate::define(AttendanceCorrectionService::ABILITY, static fn (User $user): bool => $user->isActive()
            && ($user->isSuperAdmin() || $user->isAdminKepegawaian() || $user->isAdminPayroll()));
        Gate::define('access-employee-portal', static fn (User $user): bool => $user->isEmployee()
            && app(EmployeeAccessService::class)->allows($user));
        Gate::define('change-student-status', static fn (User $user): bool => $user->isAdmin()
            || $user->isSuperAdmin()
            || ($user->isTuUnit() && $user->school_level !== null));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => null);
    }
}
