<?php

namespace App\Livewire;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\StudentExamRequirement;
use App\Services\StudentExamEligibilityService;
use App\Services\StudentUnitScope;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class StudentExamEligibilityDetail extends Component
{
    /** @var array<string, mixed> */
    public array $detail = [];

    public int $detailStudentId = 0;

    public function load(int $studentId, ?int $academicYearId = null): void
    {
        $this->detail = [];
        $this->detailStudentId = $studentId;

        $user = auth()->user();

        if (! $user) {
            $this->detail = [];

            return;
        }

        Gate::authorize('viewAny', Student::class);

        $activeAcademicYear = AcademicYear::active();
        $academicYear = $this->resolveAcademicYear($academicYearId, $activeAcademicYear);

        if (! $academicYear) {
            $this->detail = [];

            return;
        }

        $studentQuery = Student::query()->whereKey($studentId);
        app(StudentUnitScope::class)->applyForUser($studentQuery, $user, $activeAcademicYear);
        $student = $studentQuery->first();

        if (! $student) {
            $this->detail = [];

            return;
        }

        Gate::authorize('view', $student);

        $requirements = $this->criteriaRequirements();

        if ($requirements->where('is_active', true)->isEmpty()) {
            $this->detail = [];

            return;
        }

        $this->detail = app(StudentExamEligibilityService::class)->evaluateCriteria($academicYear, $requirements, $student);
        $this->detailStudentId = $student->id;
    }

    /** @return Collection<int, StudentExamRequirement> */
    private function criteriaRequirements(): Collection
    {
        return StudentExamRequirement::query()
            ->whereNotNull('student_eligibility_config_id')
            ->with(['paymentType', 'pooledPaymentTypes'])
            ->get();
    }

    private function resolveAcademicYear(?int $academicYearId, ?AcademicYear $activeAcademicYear): ?AcademicYear
    {
        if ($academicYearId === null || $academicYearId <= 0) {
            return $activeAcademicYear;
        }

        return AcademicYear::query()->find($academicYearId) ?? $activeAcademicYear;
    }

    public function render(): View
    {
        return view('livewire.student-exam-eligibility-detail');
    }
}
