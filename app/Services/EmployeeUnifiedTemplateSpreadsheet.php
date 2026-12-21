<?php

namespace App\Services;

use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentStatus;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmploymentType;
use App\Models\AttendanceGroup;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeUnit;
use App\Models\SchoolUnit;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Validation\CellReference;
use OpenSpout\Writer\XLSX\Validation\Rules\ListValidationRule;
use OpenSpout\Writer\XLSX\Validation\ValidationDisplay;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use ZipArchive;

class EmployeeUnifiedTemplateSpreadsheet
{
    public const MAX_ROWS = EmployeeImportSpreadsheet::MAX_ROWS;

    public const DATA_SHEET = 'DATA PEGAWAI';

    /** @var list<string> */
    public const HEADERS_WITHOUT_NUMBER = [
        'NIP',
        'Nama Lengkap',
        'Jenis Pegawai',
        'Jabatan',
        'Status Keaktifan',
        'TMT',
        'Unit Utama',
        'Unit Tambahan',
        'Kelompok Absensi',
        'NIK',
        'Jenis Kelamin',
        'Tempat Lahir',
        'Tanggal Lahir',
        'Status Kepegawaian',
        'Pendidikan Terakhir',
        'Jurusan',
        'Status Pernikahan',
        'Nama Suami/Istri',
        'Jumlah Anak',
        'No. HP',
        'Email Pribadi',
        'Alamat Domisili',
        'Nama Kontak Darurat',
        'Hubungan',
        'No. HP Darurat',
        'Nama Bank',
        'Nomor Rekening',
        'Nama Pemilik Rekening',
        'Status Rekening',
    ];

    /** @var list<string> */
    public const HEADERS = [
        'NO',
        ...self::HEADERS_WITHOUT_NUMBER,
    ];

    private const FIRST_DATA_ROW = 2;

    private const LAST_DATA_ROW = self::MAX_ROWS + 1;

    private const REFERENCE_START_ROW = self::LAST_DATA_ROW + 2;

    /** @var list<int> */
    private const TEXT_COLUMN_INDEXES = [1, 10, 20, 25, 27];

    /** @var array<int, float> */
    private const COLUMN_WIDTHS = [
        1 => 8, 2 => 18, 3 => 28, 4 => 17, 5 => 24, 6 => 18, 7 => 15, 8 => 20, 9 => 30, 10 => 24,
        11 => 20, 12 => 18, 13 => 20, 14 => 17, 15 => 20, 16 => 21, 17 => 24, 18 => 21, 19 => 26,
        20 => 15, 21 => 18, 22 => 28, 23 => 36, 24 => 26, 25 => 20, 26 => 18, 27 => 20, 28 => 22,
        29 => 28, 30 => 18,
    ];

    public function createEmpty(User $actor): string
    {
        return $this->create($actor, includeEmployees: false);
    }

    public function createFilled(User $actor, ?SchoolUnit $primaryUnit = null): string
    {
        return $this->create($actor, includeEmployees: true, primaryUnit: $primaryUnit);
    }

    public function createExport(User $actor, Builder $employeeQuery): string
    {
        Gate::forUser($actor)->authorize('export', Employee::class);
        $path = tempnam(sys_get_temp_dir(), 'annur-employee-export-');

        if ($path === false) {
            throw new RuntimeException('Gagal menyiapkan file export data pegawai.');
        }

        chmod($path, 0600);
        $writer = new Writer(new Options);

        try {
            $writer->openToFile($path);

            try {
                $sheet = $writer->getCurrentSheet();
                $sheet->setName(self::DATA_SHEET);
                $sheet->setSheetView((new SheetView)->withFreezeRow(2)->withFreezeColumn('D'));

                foreach (self::COLUMN_WIDTHS as $column => $width) {
                    $sheet->setColumnWidth($width, $column);
                }

                $writer->addRow($this->headerRow());
                $exportedRows = 0;
                $today = Date::now()->toDateString();
                $query = clone $employeeQuery;
                $query
                    ->select($this->employeeExportColumns())
                    ->chunk(500, function (Collection $employees) use ($actor, $today, $writer, &$exportedRows): void {
                        foreach ($this->employeeDataRows($employees, $actor, $today) as $employeeData) {
                            $exportedRows++;
                            $writer->addRow($this->employeeRow($employeeData, $exportedRows));
                        }
                    });

                $sheet->setAutoFilter(new AutoFilter(0, 1, count(self::HEADERS) - 1, max(1, $exportedRows + 1)));
            } finally {
                $writer->close();
            }
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return $path;
    }

    private function create(User $actor, bool $includeEmployees, ?SchoolUnit $primaryUnit = null): string
    {
        Gate::forUser($actor)->authorize('import', Employee::class);

        $activeUnits = SchoolUnit::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'code', 'name'])
            ->map(fn (SchoolUnit $unit): string => $unit->displayLabel())
            ->unique()
            ->values();
        $activeGroups = AttendanceGroup::query()
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name')
            ->filter(fn (?string $name): bool => filled($name))
            ->unique()
            ->values();

        if ($activeUnits->isEmpty() || $activeGroups->isEmpty()) {
            throw new RuntimeException('Template memerlukan minimal satu unit dan kelompok absensi aktif untuk dropdown.');
        }

        $employees = $includeEmployees ? $this->employeeRows($actor, $primaryUnit) : collect();
        $path = tempnam(sys_get_temp_dir(), 'annur-employee-unified-template-');

        if ($path === false) {
            throw new RuntimeException('Gagal menyiapkan file template terpadu pegawai.');
        }

        chmod($path, 0600);
        $options = new Options;
        $this->configureValidations($options, $activeUnits, $activeGroups);
        $writer = new Writer($options);

        try {
            $writer->openToFile($path);

            try {
                $sheet = $writer->getCurrentSheet();
                $sheet->setName(self::DATA_SHEET);
                $sheet->setSheetView((new SheetView)->withFreezeRow(2)->withFreezeColumn('D'));
                $sheet->setAutoFilter(new AutoFilter(0, 1, count(self::HEADERS) - 1, self::LAST_DATA_ROW));

                foreach (self::COLUMN_WIDTHS as $column => $width) {
                    $sheet->setColumnWidth($width, $column);
                }

                $writer->addRow($this->headerRow());

                for ($index = 0; $index < self::MAX_ROWS; $index++) {
                    $writer->addRow($employees->has($index)
                        ? $this->employeeRow($employees->get($index), $index + 1)
                        : $this->emptyDataRow());
                }

                $writer->addRow(new Row([]));
                $referenceRows = max($activeUnits->count(), $activeGroups->count());

                for ($index = 0; $index < $referenceRows; $index++) {
                    $writer->addRow(new Row([
                        $this->optionalStringCell($activeUnits->get($index)),
                        $this->optionalStringCell($activeGroups->get($index)),
                    ]));
                }
            } finally {
                $writer->close();
            }
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        $this->hideReferenceRows($path);

        return $path;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function employeeRows(User $actor, ?SchoolUnit $primaryUnit): Collection
    {
        $today = Date::now()->toDateString();
        $employees = Employee::query()
            ->when($primaryUnit !== null, function ($query) use ($primaryUnit, $today): void {
                $query->whereHas('unitAssignments', function ($assignmentQuery) use ($primaryUnit, $today): void {
                    $assignmentQuery
                        ->where('school_unit_id', $primaryUnit->id)
                        ->where('is_primary', true)
                        ->whereDate('effective_from', '<=', $today)
                        ->where(function ($periodQuery) use ($today): void {
                            $periodQuery->whereNull('effective_until')
                                ->orWhereDate('effective_until', '>', $today);
                        });
                });
            })
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS + 1)
            ->get($this->employeeExportColumns());

        if ($employees->count() > self::MAX_ROWS) {
            throw new RuntimeException('Jumlah pegawai melebihi batas maksimal 2.000 baris template terpadu.');
        }

        if ($employees->isEmpty()) {
            return collect();
        }

        return $this->employeeDataRows($employees, $actor, $today);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return Collection<int, array<string, mixed>>
     */
    private function employeeDataRows(Collection $employees, User $actor, string $today): Collection
    {
        if ($employees->isEmpty()) {
            return collect();
        }

        $employeeIds = $employees->pluck('id')->all();
        $units = EmployeeUnit::query()
            ->join('school_units', 'school_units.id', '=', 'employee_units.school_unit_id')
            ->whereIn('employee_units.employee_id', $employeeIds)
            ->whereDate('employee_units.effective_from', '<=', $today)
            ->where(function ($query) use ($today): void {
                $query->whereNull('employee_units.effective_until')
                    ->orWhereDate('employee_units.effective_until', '>', $today);
            })
            ->orderByDesc('employee_units.is_primary')
            ->orderByDesc('employee_units.effective_from')
            ->orderByDesc('employee_units.id')
            ->get([
                'employee_units.id', 'employee_units.employee_id', 'employee_units.school_unit_id',
                'employee_units.is_primary', 'school_units.code', 'school_units.name', 'school_units.is_active',
            ])
            ->groupBy('employee_id');
        $groups = EmployeeAttendanceGroupAssignment::query()
            ->join('attendance_groups', 'attendance_groups.id', '=', 'employee_attendance_group_assignments.attendance_group_id')
            ->whereIn('employee_attendance_group_assignments.employee_id', $employeeIds)
            ->activeOn($today)
            ->orderByDesc('employee_attendance_group_assignments.effective_from')
            ->orderByDesc('employee_attendance_group_assignments.id')
            ->get([
                'employee_attendance_group_assignments.id', 'employee_attendance_group_assignments.employee_id',
                'attendance_groups.name', 'attendance_groups.is_active',
            ])
            ->groupBy('employee_id');
        $bankAccounts = Gate::forUser($actor)->allows('manage-employee-bank-account')
            ? EmployeeBankAccount::query()
                ->whereIn('employee_id', $employeeIds)
                ->get(['employee_id', 'bank_name', 'account_number', 'account_holder_name', 'is_active'])
                ->keyBy('employee_id')
            : collect();

        return $employees->values()->map(function (Employee $employee) use ($units, $groups, $bankAccounts): array {
            $employeeUnits = $units->get($employee->id, collect());
            $primary = $employeeUnits->firstWhere('is_primary', true);
            $primaryUnitId = $primary?->school_unit_id;
            $additionalUnits = $employeeUnits
                ->reject(fn (EmployeeUnit $assignment): bool => (bool) $assignment->is_primary || $assignment->school_unit_id === $primaryUnitId)
                ->map(fn (EmployeeUnit $assignment): string => $assignment->name ?: $assignment->code)
                ->filter()
                ->unique()
                ->values()
                ->implode(', ');
            $group = $groups->get($employee->id, collect())->first();
            $bank = $bankAccounts->get($employee->id);

            return [
                'employee' => $employee,
                'primary_unit' => $primary?->name ?: $primary?->code,
                'additional_units' => $additionalUnits,
                'attendance_group' => $group?->name,
                'bank' => $bank,
            ];
        });
    }

    /** @return list<string> */
    private function employeeExportColumns(): array
    {
        return [
            'id', 'employee_number', 'name', 'employment_type', 'position', 'is_active', 'joined_at',
            'national_id_number', 'gender', 'birth_place', 'birth_date', 'employment_status',
            'education_level', 'education_major', 'marital_status', 'spouse_name', 'children_count',
            'personal_phone', 'personal_email', 'domicile_address', 'emergency_contact_name',
            'emergency_contact_relationship', 'emergency_phone', 'created_at',
        ];
    }

    /** @param array{employee: Employee, primary_unit: ?string, additional_units: string, attendance_group: ?string, bank: ?EmployeeBankAccount} $data */
    private function employeeRow(array $data, int $number): Row
    {
        $employee = $data['employee'];
        $bank = $data['bank'];

        return new Row([
            new NumericCell($number, new Style(cellAlignment: CellAlignment::CENTER)),
            $this->textCell($employee->employee_number),
            $this->stringCell($employee->name),
            $this->stringCell($employee->employment_type->label()),
            $this->optionalStringCell($employee->position),
            $this->stringCell($employee->is_active ? 'Aktif' : 'Nonaktif'),
            $this->dateCell($employee->joined_at),
            $this->optionalStringCell($data['primary_unit']),
            $this->optionalStringCell($data['additional_units']),
            $this->optionalStringCell($data['attendance_group']),
            $this->optionalTextCell($employee->national_id_number),
            $this->optionalStringCell($employee->gender?->label()),
            $this->optionalStringCell($employee->birth_place),
            $this->optionalDateCell($employee->birth_date),
            $this->optionalStringCell($employee->employment_status?->label()),
            $this->optionalStringCell($employee->education_level?->label()),
            $this->optionalStringCell($employee->education_major),
            $this->optionalStringCell($employee->marital_status?->label()),
            $this->optionalStringCell($employee->spouse_name),
            $employee->children_count === null ? new EmptyCell('') : new NumericCell($employee->children_count),
            $this->optionalTextCell($employee->personal_phone),
            $this->optionalStringCell($employee->personal_email),
            $this->optionalStringCell($employee->domicile_address),
            $this->optionalStringCell($employee->emergency_contact_name),
            $this->optionalStringCell($employee->emergency_contact_relationship),
            $this->optionalTextCell($employee->emergency_phone),
            $this->optionalStringCell($bank?->bank_name),
            $this->optionalTextCell($bank?->account_number),
            $this->optionalStringCell($bank?->account_holder_name),
            $this->optionalStringCell($bank === null ? null : ($bank->is_active ? 'Aktif' : 'Nonaktif')),
        ]);
    }

    private function configureValidations(Options $options, Collection $activeUnits, Collection $activeGroups): void
    {
        $validations = [
            3 => array_values(array_map(fn (EmploymentType $type): string => $type->label(), EmploymentType::cases())),
            5 => ['Aktif', 'Nonaktif'],
            11 => array_values(array_map(fn (EmployeeGender $gender): string => $gender->label(), EmployeeGender::cases())),
            14 => array_values(array_map(fn (EmployeeEmploymentStatus $status): string => $status->label(), EmployeeEmploymentStatus::cases())),
            15 => array_values(array_map(fn (EmployeeEducationLevel $level): string => $level->label(), EmployeeEducationLevel::cases())),
            17 => array_values(array_map(fn (EmployeeMaritalStatus $status): string => $status->label(), EmployeeMaritalStatus::cases())),
            29 => ['Aktif', 'Nonaktif'],
        ];
        $display = new ValidationDisplay(
            promptTitle: 'Pilih nilai',
            prompt: 'Gunakan pilihan yang tersedia.',
            errorTitle: 'Nilai tidak valid',
            error: 'Pilih salah satu nilai dari dropdown.',
        );

        foreach ($validations as $column => $values) {
            $options->addValidation($column, self::FIRST_DATA_ROW, $column, self::LAST_DATA_ROW, new ListValidationRule($values), $display);
        }

        $options->addValidation(
            7,
            self::FIRST_DATA_ROW,
            7,
            self::LAST_DATA_ROW,
            new ListValidationRule(new CellReference(0, self::REFERENCE_START_ROW, 0, self::REFERENCE_START_ROW + $activeUnits->count() - 1)),
            $display,
        );
        $options->addValidation(
            9,
            self::FIRST_DATA_ROW,
            9,
            self::LAST_DATA_ROW,
            new ListValidationRule(new CellReference(1, self::REFERENCE_START_ROW, 1, self::REFERENCE_START_ROW + $activeGroups->count() - 1)),
            $display,
        );
    }

    private function headerRow(): Row
    {
        $colors = [
            ...array_fill(0, 10, '17365D'),
            ...array_fill(0, 5, '1F4E78'),
            ...array_fill(0, 2, '0F6B78'),
            ...array_fill(0, 3, '5B3F8C'),
            ...array_fill(0, 3, '2F6B4F'),
            ...array_fill(0, 3, 'A64B00'),
            ...array_fill(0, 4, '374151'),
        ];

        return new Row(array_map(
            fn (string $header, int $index): StringCell => new StringCell($header, new Style(
                fontBold: true,
                fontColor: Color::WHITE,
                cellAlignment: CellAlignment::CENTER,
                cellVerticalAlignment: CellVerticalAlignment::CENTER,
                shouldWrapText: true,
                backgroundColor: $colors[$index],
            )),
            self::HEADERS,
            array_keys(self::HEADERS),
        ), 34);
    }

    private function emptyDataRow(): Row
    {
        $textStyle = $this->textStyle();
        $dateStyle = $this->dateStyle();
        $cells = [];

        foreach (array_keys(self::HEADERS) as $index) {
            $cells[] = new StringCell('', in_array($index, self::TEXT_COLUMN_INDEXES, true)
                ? $textStyle
                : (in_array($index, [6, 13], true) ? $dateStyle : null));
        }

        return new Row($cells);
    }

    private function textCell(string $value): StringCell
    {
        return new StringCell($this->formulaSafeText($value), $this->textStyle());
    }

    private function optionalTextCell(?string $value): StringCell
    {
        return blank($value) ? new StringCell('', $this->textStyle()) : $this->textCell($value);
    }

    private function stringCell(string $value): StringCell
    {
        return new StringCell($this->formulaSafeText($value));
    }

    private function optionalStringCell(?string $value): StringCell|EmptyCell
    {
        return blank($value) ? new EmptyCell('') : $this->stringCell($value);
    }

    private function dateCell(DateTimeInterface $value): DateTimeCell
    {
        return new DateTimeCell($value, $this->dateStyle());
    }

    private function optionalDateCell(?DateTimeInterface $value): DateTimeCell|StringCell
    {
        return $value === null ? new StringCell('', $this->dateStyle()) : $this->dateCell($value);
    }

    private function textStyle(): Style
    {
        return new Style(format: '@');
    }

    private function dateStyle(): Style
    {
        return new Style(format: 'dd/mm/yyyy');
    }

    private function formulaSafeText(string $value): string
    {
        return $value !== '' && str_contains('=+-@', $value[0]) ? "'{$value}" : $value;
    }

    private function hideReferenceRows(string $path): void
    {
        $archive = new ZipArchive;

        if ($archive->open($path) !== true) {
            @unlink($path);

            throw new RuntimeException('Gagal memfinalisasi referensi dropdown template pegawai.');
        }

        try {
            $sheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');

            if (! is_string($sheetXml)) {
                throw new RuntimeException('Worksheet template pegawai tidak ditemukan.');
            }

            $updatedXml = preg_replace_callback(
                '/<row r="(\d+)"([^>]*)>/',
                static function (array $matches): string {
                    if ((int) $matches[1] < self::REFERENCE_START_ROW || str_contains($matches[2], ' hidden=')) {
                        return $matches[0];
                    }

                    return '<row r="'.$matches[1].'" hidden="1"'.$matches[2].'>';
                },
                $sheetXml,
            );

            if (! is_string($updatedXml) || ! $archive->addFromString('xl/worksheets/sheet1.xml', $updatedXml)) {
                throw new RuntimeException('Gagal menyembunyikan referensi dropdown template pegawai.');
            }
        } catch (\Throwable $exception) {
            @unlink($path);

            throw $exception;
        } finally {
            $archive->close();
        }
    }
}
