<?php

namespace App\Services;

use App\Enums\BillFrequency;
use App\Enums\SchoolLevel;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentAcademicEnrollment;
use App\Models\StudentCategory;
use App\Models\StudentEligibilityConfig;
use App\Models\User;
use Illuminate\Support\Collection;

class StudentExamEligibilityReportService
{
    private const FALLBACK_NOTE = 'Tidak ada tagihan belum terpenuhi';

    private const MISSING_BILL_NOTE = 'Tagihan belum tersedia';

    /**
     * Komponen tagihan bulanan yang digabung menjadi satu baris "SPP".
     * Identitas memakai nama jenis pembayaran yang dinormalisasi (lowercase),
     * selaras dengan StudentBillStatementService dan BillDisplayOrder.
     */
    private const SPP_GROUP_PAYMENT_TYPES = [
        'spp' => true,
        'ekskul' => true,
        'osis' => true,
    ];

    private const SPP_GROUP_LABEL = 'SPP';

    /**
     * @return array<string, mixed>
     */
    public function generate(
        User $user,
        string $search,
        string $levelValue,
        ?int $classId,
        string $categoryCode,
        string $status,
        ?int $academicYearId,
    ): array {
        $activeAcademicYear = AcademicYear::active();
        $academicYear = $this->resolveAcademicYear($academicYearId, $activeAcademicYear);

        $levelLabel = $levelValue === '' ? 'Semua Jenjang' : $levelValue;
        $classLabel = $classId === null
            ? 'Semua Kelas'
            : (SchoolClass::query()->find($classId)?->name ?? 'Semua Kelas');
        $categoryLabel = $this->categoryLabel($categoryCode);
        $statusLabel = match ($status) {
            'eligible' => 'Memenuhi',
            'not_eligible' => 'Belum Memenuhi',
            default => 'Semua Status',
        };

        $report = [
            'academic_year' => $academicYear?->year,
            'academic_year_label' => $academicYear?->year ?? '-',
            'level_label' => $levelLabel,
            'class_label' => $classLabel,
            'category_label' => $categoryLabel,
            'status_label' => $statusLabel,
            'search' => $search,
            'rows' => [],
            'grand_total_cents' => 0,
        ];

        if (! $academicYear) {
            return $report;
        }

        $configurations = StudentEligibilityConfig::query()
            ->with(['requirements.paymentType', 'requirements.pooledPaymentTypes'])
            ->get()
            ->keyBy(fn (StudentEligibilityConfig $config): string => $config->school_level->value);
        $criteriaRequirements = $configurations->flatMap(
            fn (StudentEligibilityConfig $config): Collection => $config->requirements
        )->values();
        $hasActiveCriteria = $criteriaRequirements->where('is_active', true)->isNotEmpty();

        if (! $hasActiveCriteria) {
            return $report;
        }

        $students = $this->queryStudents($academicYear, $search, $levelValue, $classId, $categoryCode, $user);

        if ($students->isEmpty()) {
            return $report;
        }

        $enrollmentsByStudentId = $students
            ->mapWithKeys(function (Student $student): array {
                $enrollment = $student->enrollments->first();

                return $enrollment instanceof StudentAcademicEnrollment ? [$student->id => $enrollment] : [];
            });

        $details = app(StudentExamEligibilityService::class)->criteriaDetails(
            $academicYear,
            $criteriaRequirements,
            $students,
            $enrollmentsByStudentId,
        );

        if ($status !== '') {
            $students = $students->filter(function (Student $student) use ($details, $status): bool {
                $summary = $details[$student->id] ?? [];

                return match ($status) {
                    'eligible' => (bool) ($summary['is_eligible'] ?? false),
                    'not_eligible' => ! ($summary['is_eligible'] ?? false),
                    default => true,
                };
            })->values();
        }

        $students = $this->sortStudents($students);

        $rows = [];
        $grandTotalCents = 0;
        $number = 0;

        foreach ($students as $student) {
            $summary = $details[$student->id] ?? [];
            $detailRows = $this->buildDetailRows($summary);

            $totalCents = 0;

            foreach ($detailRows as $detailRow) {
                if ($detailRow['remaining_cents'] !== null) {
                    $totalCents += $detailRow['remaining_cents'];
                }
            }

            $number++;
            $grandTotalCents += $totalCents;
            $categoryLabels = $student->categoryDisplayLabels();

            $rows[] = [
                'no' => $number,
                'name' => (string) $student->nama_lengkap,
                'class' => (string) ($summary['class_name'] ?? $student->schoolClass?->name ?? '—'),
                'category' => $categoryLabels->isNotEmpty() ? $categoryLabels->implode(', ') : 'Siswa Normal',
                'details' => $detailRows,
                'total_cents' => $totalCents,
            ];
        }

        $report['rows'] = $rows;
        $report['grand_total_cents'] = $grandTotalCents;

        return $report;
    }

    /**
     * @return Collection<int, Student>
     */
    private function queryStudents(
        AcademicYear $academicYear,
        string $search,
        string $levelValue,
        ?int $classId,
        string $categoryCode,
        User $user,
    ): Collection {
        $query = Student::query()
            ->select([
                'students.id',
                'students.nama_lengkap',
                'students.nis',
                'students.class_id',
                'students.status',
                'students.entry_date',
                'students.created_at',
            ])
            ->whereHas('enrollments', fn ($enrollmentQuery) => $enrollmentQuery
                ->where('academic_year_id', $academicYear->id)
                ->where('status', 'active'))
            ->when($academicYear->is_active, fn ($studentQuery) => $studentQuery
                ->where('students.status', StudentStatus::Active->value))
            ->with([
                'categories',
                'enrollments' => fn ($enrollmentQuery) => $enrollmentQuery
                    ->where('academic_year_id', $academicYear->id)
                    ->where('status', 'active')
                    ->with('schoolClass:id,name,level'),
            ]);

        if ($search !== '') {
            $searchTerm = '%'.$search.'%';
            $query->where(function ($studentQuery) use ($searchTerm, $academicYear): void {
                $studentQuery
                    ->where('nama_lengkap', 'like', $searchTerm)
                    ->orWhere('nis', 'like', $searchTerm)
                    ->orWhereHas('enrollments', fn ($enrollmentQuery) => $enrollmentQuery
                        ->where('academic_year_id', $academicYear->id)
                        ->whereHas('schoolClass', fn ($classQuery) => $classQuery->where('name', 'like', $searchTerm)));
            });
        }

        if ($level = SchoolLevel::tryFrom($levelValue)) {
            $query->whereHas('enrollments', fn ($enrollmentQuery) => $enrollmentQuery
                ->where('academic_year_id', $academicYear->id)
                ->whereHas('schoolClass', fn ($classQuery) => $classQuery->whereIn('level', $level->classLevels())));
        }

        if ($classId !== null) {
            $query->whereHas('enrollments', fn ($enrollmentQuery) => $enrollmentQuery
                ->where('academic_year_id', $academicYear->id)
                ->where('school_class_id', $classId));
        }

        if ($categoryCode !== '' && $categoryCode !== 'normal') {
            $query->whereHas('categories', fn ($categoryQuery) => $categoryQuery
                ->where('student_categories.code', $categoryCode)
                ->where('student_categories.is_active', true));
        } elseif ($categoryCode === 'normal') {
            $query->whereDoesntHave('categories');
        }

        app(StudentUnitScope::class)->applyForUser($query, $user, AcademicYear::active());

        return $query->orderBy('nama_lengkap')->get();
    }

    /**
     * Urutkan siswa export: jenjang TK, SD, SMP, SMA; lalu kelas menaik
     * (level numerik ascending, lalu nama kelas natural); lalu nama A-Z.
     *
     * @param  Collection<int, Student>  $students
     * @return Collection<int, Student>
     */
    private function sortStudents(Collection $students): Collection
    {
        return $students
            ->sort(function (Student $left, Student $right): int {
                $leftClass = $this->studentSchoolClass($left);
                $rightClass = $this->studentSchoolClass($right);

                $jenjang = $this->schoolLevelOrder($leftClass?->school_level)
                    <=> $this->schoolLevelOrder($rightClass?->school_level);

                if ($jenjang !== 0) {
                    return $jenjang;
                }

                $classLevel = (int) ($leftClass?->level ?? 0) <=> (int) ($rightClass?->level ?? 0);

                if ($classLevel !== 0) {
                    return $classLevel;
                }

                $className = strnatcasecmp((string) ($leftClass?->name ?? ''), (string) ($rightClass?->name ?? ''));

                if ($className !== 0) {
                    return $className;
                }

                $classId = (int) ($leftClass?->id ?? 0) <=> (int) ($rightClass?->id ?? 0);

                if ($classId !== 0) {
                    return $classId;
                }

                return strcasecmp($left->nama_lengkap, $right->nama_lengkap);
            })
            ->values();
    }

    private function studentSchoolClass(Student $student): ?SchoolClass
    {
        $enrollment = $student->enrollments->first();

        return $enrollment instanceof StudentAcademicEnrollment ? $enrollment->schoolClass : null;
    }

    private function schoolLevelOrder(?SchoolLevel $level): int
    {
        return match ($level) {
            SchoolLevel::TK => 0,
            SchoolLevel::SD => 1,
            SchoolLevel::SMP => 2,
            SchoolLevel::SMA => 3,
            default => 4,
        };
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<array{payment_type: string, period: string, remaining_cents: ?int, note: ?string}>
     */
    private function buildDetailRows(array $summary): array
    {
        $rows = [];
        $seen = [];

        foreach ($summary['requirements'] ?? [] as $evaluation) {
            $isPooled = (bool) ($evaluation['is_pooled'] ?? false);
            $billingFrequency = (string) ($evaluation['billing_frequency'] ?? '');
            $periodKey = (string) ($evaluation['period_key'] ?? '');
            $periodLabel = (string) ($evaluation['period_label'] ?? '');

            if ($isPooled) {
                if (($evaluation['status'] ?? '') === StudentExamEligibilityService::STATUS_MISSING_BILL) {
                    foreach ($evaluation['member_results'] ?? [] as $member) {
                        if (($member['status'] ?? '') !== StudentExamEligibilityService::STATUS_MISSING_BILL) {
                            continue;
                        }

                        $key = 'pooled-missing|'.$evaluation['requirement_id'].'|'.$evaluation['period_key'].'|'.$member['payment_type_id'];
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;

                        $paymentTypeName = (string) ($member['payment_type_name'] ?? '');
                        $rows[] = [
                            'payment_type' => $paymentTypeName,
                            'payment_type_key' => $this->paymentTypeKey($paymentTypeName),
                            'period' => $periodLabel,
                            'period_key' => $periodKey,
                            'billing_frequency' => $billingFrequency,
                            'remaining_cents' => null,
                            'note' => self::MISSING_BILL_NOTE,
                        ];
                    }

                    continue;
                }

                if (($evaluation['status'] ?? '') !== StudentExamEligibilityService::STATUS_FAIL) {
                    continue;
                }

                $key = 'pooled|'.$evaluation['requirement_id'].'|'.$evaluation['period_key'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $shortfall = max(0.0, (float) ($evaluation['required_amount'] ?? 0) - (float) ($evaluation['paid'] ?? 0));
                $paymentTypeName = (string) ($evaluation['payment_type_name'] ?? '');

                $rows[] = [
                    'payment_type' => $paymentTypeName,
                    'payment_type_key' => $this->paymentTypeKey($paymentTypeName),
                    'period' => $periodLabel,
                    'period_key' => $periodKey,
                    'billing_frequency' => $billingFrequency,
                    'remaining_cents' => (int) round($shortfall * 100),
                    'note' => null,
                ];

                continue;
            }

            if (($evaluation['is_aggregated'] ?? false) === true) {
                if (($evaluation['status'] ?? '') !== StudentExamEligibilityService::STATUS_FAIL) {
                    continue;
                }

                $shortfall = max(0.0, (float) ($evaluation['required_amount'] ?? 0) - (float) ($evaluation['paid'] ?? 0));
                $rows[] = [
                    'payment_type' => (string) ($evaluation['payment_type_name'] ?? ''),
                    'payment_type_key' => $this->paymentTypeKey((string) ($evaluation['payment_type_name'] ?? '')),
                    'period' => (string) ($evaluation['period_label'] ?? ''),
                    'period_key' => (string) ($evaluation['period_key'] ?? ''),
                    'billing_frequency' => $billingFrequency,
                    'remaining_cents' => (int) round($shortfall * 100),
                    'note' => null,
                ];

                continue;
            }

            if (($evaluation['status'] ?? '') === StudentExamEligibilityService::STATUS_MISSING_BILL) {
                $key = 'missing|'.$evaluation['payment_type_id'].'|'.$evaluation['period_key'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $paymentTypeName = (string) ($evaluation['payment_type_name'] ?? '');
                $rows[] = [
                    'payment_type' => $paymentTypeName,
                    'payment_type_key' => $this->paymentTypeKey($paymentTypeName),
                    'period' => $periodLabel,
                    'period_key' => $periodKey,
                    'billing_frequency' => $billingFrequency,
                    'remaining_cents' => null,
                    'note' => self::MISSING_BILL_NOTE,
                ];

                continue;
            }

            if (($evaluation['status'] ?? '') !== StudentExamEligibilityService::STATUS_FAIL) {
                continue;
            }

            $billId = (int) ($evaluation['bill_id'] ?? 0);
            if ($billId > 0) {
                $key = 'bill|'.$billId;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }

            $remaining = (float) ($evaluation['target'] ?? 0) - (float) ($evaluation['paid'] ?? 0);

            if ($remaining <= 0) {
                continue;
            }

            $paymentTypeName = (string) ($evaluation['payment_type_name'] ?? '');
            $rows[] = [
                'payment_type' => $paymentTypeName,
                'payment_type_key' => $this->paymentTypeKey($paymentTypeName),
                'period' => $periodLabel,
                'period_key' => $periodKey,
                'billing_frequency' => $billingFrequency,
                'remaining_cents' => (int) round($remaining * 100),
                'note' => null,
            ];
        }

        if ($rows === []) {
            $rows[] = [
                'payment_type' => self::FALLBACK_NOTE,
                'payment_type_key' => $this->paymentTypeKey(self::FALLBACK_NOTE),
                'period' => '',
                'period_key' => '',
                'billing_frequency' => '',
                'remaining_cents' => 0,
                'note' => null,
            ];
        }

        return $this->compactSppRows($rows);
    }

    /**
     * Gabungkan komponen SPP/Ekskul/OSIS bulanan (nominal) menjadi satu baris
     * "SPP" per bulan, urutkan kronologis, dan tempatkan sebelum tagihan lain.
     * Baris missing-bill dan tagihan selain SPP/Ekskul/OSIS tidak digabung.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{payment_type: string, period: string, remaining_cents: ?int, note: ?string}>
     */
    private function compactSppRows(array $rows): array
    {
        $sppGroups = [];
        $others = [];

        foreach ($rows as $row) {
            $isSppComponent = $row['billing_frequency'] === BillFrequency::Monthly->value
                && $row['note'] === null
                && isset(self::SPP_GROUP_PAYMENT_TYPES[$row['payment_type_key']]);

            if ($isSppComponent) {
                $key = $row['period_key'];

                $sppGroups[$key] ??= [
                    'payment_type' => self::SPP_GROUP_LABEL,
                    'period' => $row['period'],
                    'remaining_cents' => 0,
                    'note' => null,
                ];
                $sppGroups[$key]['remaining_cents'] += $row['remaining_cents'];

                continue;
            }

            $others[] = [
                'payment_type' => $row['payment_type'],
                'period' => $row['period'],
                'remaining_cents' => $row['remaining_cents'],
                'note' => $row['note'],
            ];
        }

        ksort($sppGroups);

        return [...array_values($sppGroups), ...$others];
    }

    private function paymentTypeKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    private function resolveAcademicYear(?int $academicYearId, ?AcademicYear $activeAcademicYear): ?AcademicYear
    {
        if (! $activeAcademicYear) {
            return null;
        }

        if ($academicYearId === null || $academicYearId === (int) $activeAcademicYear->id) {
            return $activeAcademicYear;
        }

        return AcademicYear::query()->find($academicYearId) ?? $activeAcademicYear;
    }

    private function categoryLabel(string $categoryCode): string
    {
        return match ($categoryCode) {
            '' => 'Semua Kategori',
            'normal' => 'Siswa Normal',
            default => StudentCategory::query()->where('code', $categoryCode)->where('is_active', true)->value('name') ?? 'Semua Kategori',
        };
    }
}
