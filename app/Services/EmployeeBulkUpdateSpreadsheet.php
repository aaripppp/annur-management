<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Models\Employee;
use App\Models\EmployeeAttendanceGroupAssignment;
use App\Models\EmployeeUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use JsonException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

class EmployeeBulkUpdateSpreadsheet
{
    public const MAX_ROWS = 2000;

    public const MAX_FILE_SIZE = 12 * 1024 * 1024;

    public const DATA_SHEET = 'DATA PEGAWAI';

    /** @var list<string> */
    public const HEADERS = [
        'ID Sistem',
        'Token Integritas',
        'NIP',
        'Nama',
        'Jenis Kepegawaian',
        'Jabatan',
        'Tanggal Bergabung',
        'Tanggal Berakhir',
        'Status Aktif',
        'Unit Utama',
        'Unit Tambahan',
        'Kelompok Absensi',
    ];

    /** @var list<string> */
    public const EDITABLE_HEADERS = [
        'NIP',
        'Nama',
        'Jenis Kepegawaian',
        'Jabatan',
    ];

    /** @var list<string> */
    public const READONLY_HEADERS = [
        'ID Sistem',
        'Token Integritas',
        'Tanggal Bergabung',
        'Tanggal Berakhir',
        'Status Aktif',
        'Unit Utama',
        'Unit Tambahan',
        'Kelompok Absensi',
    ];

    public function create(User $actor): string
    {
        Gate::forUser($actor)->authorize('bulkUpdate', Employee::class);
        $path = tempnam(sys_get_temp_dir(), 'annur-employee-bulk-update-');

        if ($path === false) {
            throw new RuntimeException('Gagal menyiapkan file Bulk Update Pegawai.');
        }

        $writer = new Writer;
        $writer->openToFile($path);

        try {
            $writer->getCurrentSheet()->setName(self::DATA_SHEET);
            $writer->addRow($this->stringRow(self::HEADERS));
            $nipStyle = (new Style)->withFormat('@');

            foreach ($this->employeesForExport() as $employee) {
                $references = $this->referenceSnapshot($employee);
                $writer->addRow(new Row([
                    new NumericCell($employee->id),
                    new StringCell($this->integrityToken($employee, $references)),
                    new StringCell($this->formulaSafeText($employee->employee_number), $nipStyle),
                    new StringCell($this->formulaSafeText($employee->name)),
                    new StringCell($employee->employment_type->label()),
                    $this->optionalStringCell($employee->position),
                    new StringCell($employee->joined_at->toDateString()),
                    $this->optionalStringCell($employee->ended_at?->toDateString()),
                    new StringCell($employee->is_active ? 'Aktif' : 'Nonaktif'),
                    $this->optionalStringCell($references['primary_unit']),
                    $this->optionalStringCell($references['additional_units']),
                    $this->optionalStringCell($references['attendance_group']),
                ]));
            }

            $this->addGuideSheet($writer);
        } finally {
            $writer->close();
        }

        return $path;
    }

    /** @return list<array<string, mixed>> */
    public function read(string $path, User $actor): array
    {
        Gate::forUser($actor)->authorize('bulkUpdate', Employee::class);

        $fileSize = filesize($path);
        if ($fileSize === false || $fileSize > self::MAX_FILE_SIZE) {
            throw new RuntimeException('Ukuran file maksimal 12 MB.');
        }

        $reader = new Reader;
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($sheet->getName() !== self::DATA_SHEET) {
                    continue;
                }

                $rows = [];
                $headerRead = false;

                foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                    if (! $headerRead) {
                        $this->validateHeaders($row);
                        $headerRead = true;

                        continue;
                    }

                    if ($this->isDataRowEmpty($row)) {
                        continue;
                    }

                    if (count($rows) >= self::MAX_ROWS) {
                        throw new RuntimeException('File melebihi batas maksimal 2.000 data pegawai.');
                    }

                    $rows[] = $this->parseRow($row, (int) $rowNumber);
                }

                if (! $headerRead) {
                    throw new RuntimeException('Sheet DATA PEGAWAI kosong dan tidak memiliki header.');
                }

                return $rows;
            }
        } finally {
            $reader->close();
        }

        throw new RuntimeException('Workbook wajib memiliki sheet DATA PEGAWAI.');
    }

    /**
     * @param  array{primary_unit: string, additional_units: string, attendance_group: string}  $references
     */
    public function integrityToken(Employee $employee, array $references): string
    {
        try {
            $payload = json_encode([
                'id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'name' => $employee->name,
                'employment_type' => $employee->employment_type->value,
                'position' => $employee->position ?? '',
                'joined_at' => $employee->joined_at->toDateString(),
                'ended_at' => $employee->ended_at?->toDateString() ?? '',
                'is_active' => $employee->is_active,
                ...$references,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Gagal membuat token integritas data pegawai.', previous: $exception);
        }

        return hash_hmac('sha256', $payload, $this->integrityKey());
    }

    /** @return array{primary_unit: string, additional_units: string, attendance_group: string} */
    public function referenceSnapshot(Employee $employee): array
    {
        /** @var Collection<int, EmployeeUnit> $units */
        $units = $employee->unitAssignments;
        $primary = $units->firstWhere('is_primary', true);
        $additional = $units
            ->reject(fn (EmployeeUnit $assignment): bool => $assignment->is_primary)
            ->map(fn (EmployeeUnit $assignment): string => $assignment->schoolUnit?->code ?? '')
            ->filter()
            ->sort()
            ->values()
            ->implode(', ');
        /** @var EmployeeAttendanceGroupAssignment|null $groupAssignment */
        $groupAssignment = $employee->attendanceGroupAssignments->first();

        return [
            'primary_unit' => $primary?->schoolUnit?->code ?? '',
            'additional_units' => $additional,
            'attendance_group' => $groupAssignment?->attendanceGroup?->code ?? '',
        ];
    }

    /** @return Collection<int, Employee> */
    public function employeesForIds(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return $this->employeeQuery()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /** @return Collection<int, Employee> */
    private function employeesForExport(): Collection
    {
        $employees = $this->employeeQuery()
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS + 1)
            ->get();

        if ($employees->count() > self::MAX_ROWS) {
            throw new RuntimeException('Jumlah pegawai melebihi batas 2.000 row untuk satu file Bulk Update.');
        }

        return $employees;
    }

    /** @return Builder<Employee> */
    private function employeeQuery(): Builder
    {
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Jakarta'))->toDateString();

        return Employee::query()->with([
            'unitAssignments' => fn ($query) => $query
                ->whereDate('effective_from', '<=', $today)
                ->where(fn (Builder $periodQuery) => $periodQuery
                    ->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $today))
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->with('schoolUnit:id,code,name'),
            'attendanceGroupAssignments' => fn ($query) => $query
                ->activeOn($today)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->with('attendanceGroup:id,code,name'),
        ]);
    }

    private function addGuideSheet(Writer $writer): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('PANDUAN');
        $guideRows = [
            ['PANDUAN BULK UPDATE PEGAWAI'],
            [],
            ['KOLOM BOLEH DIEDIT', implode(', ', self::EDITABLE_HEADERS)],
            ['KOLOM READONLY', implode(', ', self::READONLY_HEADERS)],
            ['ID Sistem', 'Jangan diubah. Sistem hanya mencocokkan pegawai berdasarkan ID Sistem.'],
            ['Token Integritas', 'Jangan diubah. Token bukan password dan dipakai untuk mendeteksi pertukaran ID atau file kedaluwarsa secara data.'],
            ['Sel Kosong', 'Sel kosong berarti mempertahankan nilai lama, bukan menghapus data.'],
            ['NIP', 'Wajib tetap berupa TEXT agar leading zero tidak hilang. Mengubah NIP tidak mereset password atau email akun.'],
            ['Jenis Kepegawaian', collect(EmploymentType::cases())->map->label()->implode(' / ')],
            ['Tanggal dan Status', 'Readonly pada versi ini karena terkait histori masa kerja dan jadwal.'],
            ['Unit dan Kelompok', 'Hanya referensi assignment aktif saat file diekspor. Perubahan pada kolom ini akan diblokir.'],
            ['Keamanan', 'Jangan memasukkan formula atau teks yang diawali =, +, -, atau @.'],
            ['Tahap I.4', 'Upload hanya menghasilkan preview. Data pegawai belum diperbarui.'],
        ];

        foreach ($guideRows as $guideRow) {
            $writer->addRow($this->stringRow($guideRow));
        }
    }

    private function validateHeaders(Row $row): void
    {
        $headers = array_map(
            fn (Cell $cell): string => trim((string) $cell->getValue()),
            array_slice($row->cells, 0, count(self::HEADERS)),
        );
        $nonEmpty = array_values(array_filter($headers, fn (string $header): bool => $header !== ''));

        if (count($nonEmpty) !== count(array_unique($nonEmpty))) {
            throw new RuntimeException('Header file mengandung nama kolom duplikat.');
        }

        $extraHeaders = array_filter(
            array_slice($row->cells, count(self::HEADERS)),
            fn (Cell $cell): bool => trim((string) $cell->getValue()) !== '',
        );

        if ($headers !== self::HEADERS || $extraHeaders !== []) {
            throw new RuntimeException('Header file tidak sesuai export Bulk Update Pegawai terbaru.');
        }
    }

    private function isDataRowEmpty(Row $row): bool
    {
        foreach (array_slice($row->cells, 0, count(self::HEADERS)) as $cell) {
            if ($cell instanceof FormulaCell || trim((string) $cell->getValue()) !== '') {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function parseRow(Row $row, int $rowNumber): array
    {
        $values = [];
        $errors = [];

        foreach (self::HEADERS as $index => $label) {
            $cell = $row->cells[$index] ?? new EmptyCell('');
            $values[$index] = $this->cellValue($cell, $label, $index === 2, $errors);
        }

        $id = $values[0];

        if (is_float($id) || (is_int($id) && $id < 1)) {
            $errors[] = 'ID Sistem harus berupa bilangan bulat positif.';
        }

        return [
            'row_number' => $rowNumber,
            'id_sistem' => is_int($id) || is_string($id) ? trim((string) $id) : '',
            'integrity_token' => is_string($values[1]) ? trim($values[1]) : '',
            'employee_number' => is_string($values[2]) ? strtoupper(trim($values[2])) : $values[2],
            'name' => $values[3],
            'employment_type' => is_string($values[4])
                ? (EmploymentType::tryFromImportValue($values[4])?->value ?? strtolower(trim($values[4])))
                : $values[4],
            'position' => $values[5],
            'joined_at' => $this->dateString($values[6]),
            'ended_at' => $this->dateString($values[7]),
            'is_active_label' => $values[8],
            'primary_unit' => is_string($values[9]) ? strtoupper(trim($values[9])) : $values[9],
            'additional_units' => is_string($values[10]) ? $this->normalizedCodes($values[10]) : $values[10],
            'attendance_group' => is_string($values[11]) ? strtolower(trim($values[11])) : $values[11],
            'cell_errors' => array_values(array_unique($errors)),
        ];
    }

    /** @param list<string> $errors */
    private function cellValue(Cell $cell, string $label, bool $isNip, array &$errors): mixed
    {
        if ($cell instanceof FormulaCell) {
            $errors[] = "{$label} tidak boleh berisi formula.";

            return '';
        }

        if ($cell instanceof ErrorCell) {
            $errors[] = "{$label} berisi nilai Excel yang tidak valid.";

            return '';
        }

        if ($isNip && ! $cell instanceof StringCell && ! $cell instanceof EmptyCell) {
            $errors[] = 'NIP wajib disimpan sebagai TEXT agar leading zero tidak hilang.';

            return '';
        }

        $value = $cell->getValue();

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value !== '' && str_contains('=+-@', $value[0])) {
                $errors[] = "{$label} tidak boleh diawali karakter formula (=, +, -, @).";

                return '';
            }
        }

        return $value ?? '';
    }

    private function dateString(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    private function normalizedCodes(string $value): string
    {
        return collect(preg_split('/[,;]/', $value) ?: [])
            ->map(fn (string $code): string => strtoupper(trim($code)))
            ->filter()
            ->sort()
            ->values()
            ->implode(', ');
    }

    private function integrityKey(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded !== false) {
                return $decoded;
            }
        }

        if ($key === '') {
            throw new RuntimeException('APP_KEY wajib tersedia untuk Bulk Update Pegawai.');
        }

        return $key;
    }

    /** @param list<string> $values */
    private function stringRow(array $values): Row
    {
        return new Row(array_map(fn (string $value): StringCell|EmptyCell => $value === ''
            ? new EmptyCell('')
            : new StringCell($value), $values));
    }

    private function optionalStringCell(?string $value): StringCell|EmptyCell
    {
        return $value === null || $value === '' ? new EmptyCell('') : new StringCell($this->formulaSafeText($value));
    }

    private function formulaSafeText(string $value): string
    {
        return $value !== '' && str_contains('=+-@', $value[0]) ? "'{$value}" : $value;
    }
}
