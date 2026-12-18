<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Models\AttendanceGroup;
use App\Models\SchoolUnit;
use DateTimeImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use ZipArchive;

class EmployeeImportSpreadsheet
{
    public const MAX_ROWS = 2000;

    /** @var list<string> */
    public const HEADERS = [
        'NIP',
        'Nama',
        'Jenis Kepegawaian',
        'Jabatan',
        'Tanggal Bergabung',
        'Tanggal Berakhir',
        'Kode Unit Utama',
        'Kode Unit Tambahan',
        'Kelompok Absensi',
    ];

    /** @var list<string> */
    private const OUTDATED_HEADERS = [
        'NIP',
        'Nama',
        'Jenis Kepegawaian',
        'Jabatan',
        'Tanggal Bergabung',
        'Tanggal Berakhir',
        'Kode Unit Utama',
        'Kode Unit Tambahan',
        'Tanggal Mulai Penempatan',
        'Kelompok Absensi',
    ];

    /** @return list<array<string, mixed>> */
    public function read(string $path): array
    {
        $hiddenRows = $this->hiddenRowNumbers($path);
        $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($sheet->getName() !== 'DATA PEGAWAI') {
                    continue;
                }

                $rows = [];
                $format = null;

                foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                    if ($format === null) {
                        $format = $this->headerFormat($row);

                        continue;
                    }

                    $config = $this->formatConfig($format);

                    if ($config['unified'] && isset($hiddenRows[$rowNumber])) {
                        continue;
                    }

                    if ($this->isDataRowEmpty($row, $config['headerCount'], $config['offset'])) {
                        continue;
                    }

                    if (count($rows) >= self::MAX_ROWS) {
                        throw new RuntimeException('File melebihi batas maksimal 2.000 data pegawai.');
                    }

                    $rows[] = $config['unified']
                        ? $this->parseUnifiedRow($row, (int) $rowNumber, $config['offset'], $format)
                        : $this->parseLegacyRow($row, (int) $rowNumber);
                }

                if ($format === null) {
                    throw new RuntimeException('Sheet DATA PEGAWAI kosong dan tidak memiliki header.');
                }

                return $rows;
            }
        } finally {
            $reader->close();
        }

        throw new RuntimeException('Workbook wajib memiliki sheet DATA PEGAWAI.');
    }

    /** @return array<int, true> */
    private function hiddenRowNumbers(string $path): array
    {
        $hidden = [];
        $archive = new ZipArchive;

        if ($archive->open($path) !== true) {
            return $hidden;
        }

        try {
            // The DATA PEGAWAI sheet is always the first worksheet in both template formats.
            $sheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');

            if (! is_string($sheetXml)) {
                return $hidden;
            }

            preg_match_all('/<row\s+[^>]*>/', $sheetXml, $rowMatches);

            foreach ($rowMatches[0] as $rowTag) {
                if (str_contains($rowTag, 'hidden="1"') && preg_match('/\br="(\d+)"/', $rowTag, $matches) === 1) {
                    $hidden[(int) $matches[1]] = true;
                }
            }

            return $hidden;
        } finally {
            $archive->close();
        }
    }

    public function createTemplate(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'annur-employee-import-');

        if ($path === false) {
            throw new RuntimeException('Gagal menyiapkan file template import pegawai.');
        }

        $writer = new Writer;
        $writer->openToFile($path);

        try {
            $writer->getCurrentSheet()->setName('DATA PEGAWAI');
            $writer->addRow($this->stringRow(self::HEADERS));

            $nipTextStyle = (new Style)->withFormat('@');

            for ($row = 0; $row < self::MAX_ROWS; $row++) {
                $writer->addRow(new Row([new StringCell('', $nipTextStyle)]));
            }

            $unitSheet = $writer->addNewSheetAndMakeItCurrent();
            $unitSheet->setName('REFERENSI UNIT');
            $writer->addRow($this->stringRow(['Kode Unit', 'Nama Unit', 'Status']));

            SchoolUnit::query()->ordered()->get()->each(function (SchoolUnit $unit) use ($writer): void {
                $writer->addRow($this->stringRow([
                    $unit->code,
                    $unit->displayLabel(),
                    $unit->is_active ? 'Aktif' : 'Nonaktif',
                ]));
            });

            $groupSheet = $writer->addNewSheetAndMakeItCurrent();
            $groupSheet->setName('REFERENSI KELOMPOK');
            $writer->addRow($this->stringRow(['Kode Kelompok', 'Nama Kelompok', 'Status']));

            AttendanceGroup::query()->orderBy('name')->get()->each(function (AttendanceGroup $group) use ($writer): void {
                $writer->addRow($this->stringRow([
                    $group->code,
                    $group->name,
                    $group->is_active ? 'Aktif' : 'Nonaktif',
                ]));
            });

            $guideSheet = $writer->addNewSheetAndMakeItCurrent();
            $guideSheet->setName('PANDUAN');
            $guideRows = [
                ['PANDUAN IMPORT PEGAWAI BARU'],
                [],
                ['KOLOM WAJIB', 'NIP', 'Nama', 'Jenis Kepegawaian', 'Tanggal Bergabung', 'Kode Unit Utama'],
                ['KOLOM OPSIONAL', 'Jabatan', 'Tanggal Berakhir', 'Kode Unit Tambahan', 'Kelompok Absensi'],
                ['NIP', 'Wajib berupa TEXT. Contoh leading zero: 00123. Jangan memakai angka, formula, atau scientific notation.'],
                ['Jenis Kepegawaian', collect(EmploymentType::cases())->map->label()->implode(' / ')],
                ['Tanggal', 'Gunakan format YYYY-MM-DD. Tanggal mulai penempatan unit dan kelompok absensi ditentukan otomatis oleh sistem saat import.'],
                ['Tanggal Penempatan', 'Untuk pegawai lama, tanggal penempatan dimulai dari tanggal import, bukan tanggal historis bergabung.'],
                ['Tanggal Penempatan', 'Tanggal penempatan paling awal adalah tanggal hari ini atau tanggal bergabung jika lebih akhir.'],
                ['Unit', 'Gunakan kode aktif dari REFERENSI UNIT. Pisahkan beberapa Kode Unit Tambahan dengan koma.'],
                ['Kelompok Absensi', 'Opsional. Gunakan kode aktif dari REFERENSI KELOMPOK. OB dan Satpam adalah kelompok absensi, bukan jenis kepegawaian.'],
                ['KEAMANAN', 'Jangan memasukkan formula atau nilai teks yang diawali =, +, -, atau @.'],
                ['AKUN LOGIN', 'Template tidak memuat password. Akun login otomatis dibuat saat import berhasil.'],
            ];

            foreach ($guideRows as $guideRow) {
                $writer->addRow($this->stringRow($guideRow));
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    private function headerFormat(Row $row): string
    {
        $allHeaders = array_map(
            fn (Cell $cell): string => trim((string) $cell->getValue()),
            $row->cells,
        );

        if (array_slice($allHeaders, 0, count(self::OUTDATED_HEADERS)) === self::OUTDATED_HEADERS) {
            throw new RuntimeException('Template Import Pegawai sudah diperbarui. Silakan unduh template terbaru.');
        }

        if ($allHeaders === EmployeeUnifiedTemplateSpreadsheet::HEADERS) {
            return 'unified_numbered';
        }

        if ($allHeaders === EmployeeUnifiedTemplateSpreadsheet::HEADERS_WITHOUT_NUMBER) {
            return 'unified';
        }

        if ($allHeaders === EmployeeUnifiedTemplateSpreadsheet::LEGACY_HEADERS) {
            return 'legacy_unified_numbered';
        }

        if ($allHeaders === EmployeeUnifiedTemplateSpreadsheet::LEGACY_HEADERS_WITHOUT_NUMBER) {
            return 'legacy_unified';
        }

        $headers = array_map(
            fn (Cell $cell): string => trim((string) $cell->getValue()),
            array_slice($row->cells, 0, count(self::HEADERS)),
        );
        $nonEmptyHeaders = array_values(array_filter($headers, fn (string $header): bool => $header !== ''));

        if (count($nonEmptyHeaders) !== count(array_unique($nonEmptyHeaders))) {
            throw new RuntimeException('Header file mengandung nama kolom duplikat.');
        }

        $extraHeaders = array_filter(
            array_slice($row->cells, count(self::HEADERS)),
            fn (Cell $cell): bool => trim((string) $cell->getValue()) !== '',
        );

        if ($headers !== self::HEADERS || $extraHeaders !== []) {
            throw new RuntimeException('Header file tidak sesuai template Import Pegawai 9 kolom maupun template terpadu 30/31 kolom.');
        }

        return 'legacy';
    }

    /** @return array{offset:int, headerCount:int, unified:bool} */
    private function formatConfig(string $format): array
    {
        return match ($format) {
            'unified_numbered' => ['offset' => 1, 'headerCount' => count(EmployeeUnifiedTemplateSpreadsheet::HEADERS), 'unified' => true],
            'unified' => ['offset' => 0, 'headerCount' => count(EmployeeUnifiedTemplateSpreadsheet::HEADERS_WITHOUT_NUMBER), 'unified' => true],
            'legacy_unified_numbered' => ['offset' => 1, 'headerCount' => count(EmployeeUnifiedTemplateSpreadsheet::LEGACY_HEADERS), 'unified' => true],
            'legacy_unified' => ['offset' => 0, 'headerCount' => count(EmployeeUnifiedTemplateSpreadsheet::LEGACY_HEADERS_WITHOUT_NUMBER), 'unified' => true],
            default => ['offset' => 0, 'headerCount' => count(self::HEADERS), 'unified' => false],
        };
    }

    private function isDataRowEmpty(Row $row, int $headerCount, int $dataOffset = 0): bool
    {
        foreach (array_slice($row->cells, $dataOffset, $headerCount - $dataOffset) as $cell) {
            if ($cell instanceof FormulaCell || trim((string) $cell->getValue()) !== '') {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function parseLegacyRow(Row $row, int $rowNumber): array
    {
        $values = [];
        $cellErrors = [];

        foreach (self::HEADERS as $index => $label) {
            $cell = $row->cells[$index] ?? new EmptyCell('');
            $values[$index] = $this->cellValue($cell, $label, $index === 0, $cellErrors);
        }

        if (! is_string($values[7]) && $values[7] !== '') {
            $cellErrors[] = 'Kode Unit Tambahan harus berupa teks.';
        }

        $additionalUnits = is_string($values[7])
            ? collect(preg_split('/[,;]/', $values[7]) ?: [])->map(fn (string $code): string => strtoupper(trim($code)))->filter()->values()->all()
            : [];

        $employmentType = is_string($values[2]) ? EmploymentType::tryFromImportValue($values[2]) : null;

        return [
            'row_number' => $rowNumber,
            'employee_number' => is_string($values[0]) ? strtoupper(trim($values[0])) : $values[0],
            'name' => $values[1],
            'employment_type' => $employmentType?->value ?? (is_string($values[2]) ? strtolower(trim($values[2])) : $values[2]),
            'position' => $values[3],
            'joined_at' => $this->dateValue($values[4], self::HEADERS[4], $cellErrors),
            'ended_at' => $this->dateValue($values[5], self::HEADERS[5], $cellErrors),
            'primary_unit_code' => is_string($values[6]) ? strtoupper(trim($values[6])) : $values[6],
            'additional_unit_codes' => $additionalUnits,
            'attendance_group_code' => is_string($values[8]) ? strtolower(trim($values[8])) : $values[8],
            'source_format' => 'legacy',
            ...$this->emptyUnifiedValues(),
            'cell_errors' => $cellErrors,
        ];
    }

    /** @return array<string, mixed> */
    private function parseUnifiedRow(Row $row, int $rowNumber, int $dataOffset, string $format): array
    {
        $isLegacy = str_starts_with($format, 'legacy_');
        $columns = $isLegacy
            ? EmployeeUnifiedTemplateSpreadsheet::LEGACY_FIELD_COLUMNS
            : EmployeeUnifiedTemplateSpreadsheet::FIELD_COLUMNS;
        $headers = $isLegacy
            ? EmployeeUnifiedTemplateSpreadsheet::LEGACY_HEADERS_WITHOUT_NUMBER
            : EmployeeUnifiedTemplateSpreadsheet::HEADERS_WITHOUT_NUMBER;
        $textColumns = $isLegacy
            ? EmployeeUnifiedTemplateSpreadsheet::LEGACY_TEXT_COLUMN_INDEXES
            : EmployeeUnifiedTemplateSpreadsheet::TEXT_COLUMN_INDEXES;

        $values = [];
        $cellErrors = [];

        foreach ($columns as $field => $index) {
            if ($field === 'tenure') {
                continue;
            }

            $cell = $row->cells[$index + $dataOffset] ?? new EmptyCell('');
            $values[$field] = $this->cellValue($cell, $headers[$index], in_array($index, $textColumns, true), $cellErrors);
        }

        $values['joined_at'] = $this->dateValue($values['joined_at'], $headers[$columns['joined_at']], $cellErrors);
        $values['birth_date'] = $this->dateValue($values['birth_date'], $headers[$columns['birth_date']], $cellErrors);
        $values['additional_unit_codes'] = $this->commaSeparatedValues($values['additional_unit_codes'], $headers[$columns['additional_unit_codes']], $cellErrors);

        $employmentType = is_string($values['employment_type']) ? EmploymentType::tryFromImportValue($values['employment_type']) : null;

        return [
            'row_number' => $rowNumber,
            'employee_number' => is_string($values['employee_number']) ? strtoupper(trim($values['employee_number'])) : $values['employee_number'],
            'name' => $values['name'],
            'employment_type' => $employmentType?->value ?? (is_string($values['employment_type']) ? strtolower(trim($values['employment_type'])) : $values['employment_type']),
            'position' => $values['position'],
            'is_active_label' => $values['is_active'],
            'joined_at' => $values['joined_at'],
            'ended_at' => '',
            'primary_unit_code' => $values['primary_unit_code'],
            'additional_unit_codes' => $values['additional_unit_codes'],
            'attendance_group_code' => $values['attendance_group_code'],
            'national_id_number' => $values['national_id_number'],
            'gender' => $values['gender'],
            'birth_place' => $values['birth_place'],
            'birth_date' => $values['birth_date'],
            'employment_status' => $values['employment_status'],
            'education_level' => $values['education_level'],
            'education_major' => $values['education_major'],
            'marital_status' => $values['marital_status'],
            'spouse_name' => $values['spouse_name'],
            'children_count' => $values['children_count'],
            'personal_phone' => $values['personal_phone'],
            'personal_email' => $values['personal_email'],
            'domicile_address' => $values['domicile_address'],
            'emergency_contact_name' => $values['emergency_contact_name'],
            'emergency_contact_relationship' => $values['emergency_contact_relationship'],
            'emergency_phone' => $values['emergency_phone'],
            'bank_name' => $values['bank_name'],
            'bank_account_number' => $values['bank_account_number'],
            'bank_account_holder_name' => $values['bank_account_holder_name'],
            'bank_is_active_label' => $values['bank_is_active'],
            'source_format' => 'unified',
            'cell_errors' => $cellErrors,
        ];
    }

    /** @param list<string> $errors */
    private function cellValue(Cell $cell, string $label, bool $requiresText, array &$errors): mixed
    {
        if ($cell instanceof FormulaCell) {
            $errors[] = "{$label} tidak boleh berisi formula.";

            return '';
        }

        if ($cell instanceof ErrorCell) {
            $errors[] = "{$label} berisi nilai Excel yang tidak valid.";

            return '';
        }

        if ($requiresText && ! $cell instanceof StringCell && ! $cell instanceof EmptyCell) {
            $errors[] = "{$label} wajib disimpan sebagai TEXT agar seluruh digit dan leading zero tetap utuh.";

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

    /** @param list<string> $errors */
    private function dateValue(mixed $value, string $label, array &$errors): mixed
    {
        if ($value === '') {
            return '';
        }

        if (! is_string($value)) {
            $errors[] = "{$label} harus berupa tanggal Excel atau teks berformat DD/MM/YYYY.";

            return '';
        }

        foreach (['!Y-m-d', '!d/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, trim($value));
            $lastErrors = DateTimeImmutable::getLastErrors();

            if ($date !== false && ($lastErrors === false || ($lastErrors['warning_count'] === 0 && $lastErrors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        $errors[] = "{$label} tidak valid. Gunakan DD/MM/YYYY.";

        return '';
    }

    /** @param list<string> $errors
     * @return list<string>
     */
    private function commaSeparatedValues(mixed $value, string $label, array &$errors): array
    {
        if ($value === '') {
            return [];
        }

        if (! is_string($value)) {
            $errors[] = "{$label} harus berupa teks yang dipisahkan dengan koma.";

            return [];
        }

        return collect(explode(',', $value))
            ->map(fn (string $item): string => trim($item))
            ->filter()
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function emptyUnifiedValues(): array
    {
        return [
            'is_active_label' => '',
            'national_id_number' => '',
            'gender' => '',
            'birth_place' => '',
            'birth_date' => '',
            'employment_status' => '',
            'education_level' => '',
            'education_major' => '',
            'marital_status' => '',
            'spouse_name' => '',
            'children_count' => '',
            'personal_phone' => '',
            'personal_email' => '',
            'domicile_address' => '',
            'emergency_contact_name' => '',
            'emergency_contact_relationship' => '',
            'emergency_phone' => '',
            'bank_name' => '',
            'bank_account_number' => '',
            'bank_account_holder_name' => '',
            'bank_is_active_label' => '',
        ];
    }

    /** @param list<string> $values */
    private function stringRow(array $values): Row
    {
        return new Row(array_map(fn (string $value): StringCell|EmptyCell => $value === ''
            ? new EmptyCell('')
            : new StringCell($value), $values));
    }
}
