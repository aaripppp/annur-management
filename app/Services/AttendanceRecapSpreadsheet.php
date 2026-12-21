<?php

namespace App\Services;

use App\Support\AttendanceRecapPeriod;
use Carbon\CarbonImmutable;
use JsonException;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\PageMargin;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

class AttendanceRecapSpreadsheet
{
    public const GENERAL_SHEET = 'GURU & STAFF';

    public const SECURITY_SHEET = 'SATPAM';

    public const TEMP_PREFIX = 'annur-attendance-report-';

    private const HEADER_ROW = 7;

    private const DATA_START_ROW = 9;

    private const MAX_COLUMNS = 16384;

    /**
     * @param  array{
     *   period:array{start_date:string,end_date:string,label:string,dates:list<array{date:string,day:string,month:string}>},
     *   filter_unit:array{id:int,code:string,name:string}|null,
     *   all_units:bool,
     *   employee_count:int,
     *   chunks:iterable<int,list<array<string,mixed>>>
     * }  $projection
     */
    public function create(array $projection): string
    {
        $spools = $this->spoolRows($projection['chunks']);
        $path = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX);

        if ($path === false) {
            $this->deleteSpools($spools);
            throw new RuntimeException('Tidak dapat membuat file laporan absensi sementara.');
        }

        $options = new Options(
            pageMargin: new PageMargin(top: 0.35, right: 0.2, bottom: 0.35, left: 0.2, header: 0.1, footer: 0.1),
            pageSetup: new PageSetup(
                pageOrientation: PageOrientation::LANDSCAPE,
                paperSize: PaperSize::Folio,
                fitToHeight: 0,
                fitToWidth: 1,
            ),
        );
        $writer = new Writer($options);
        $opened = false;

        try {
            $writer->openToFile($path);
            $opened = true;
            $generalSheet = $writer->getCurrentSheet();
            $generalSheet->setName(self::GENERAL_SHEET);
            $this->writeSheet(
                $writer,
                $options,
                $generalSheet,
                $projection,
                'Guru & Karyawan',
                $spools[AttendanceRecapService::EXPORT_CATEGORY_GENERAL],
            );

            $securitySheet = $writer->addNewSheetAndMakeItCurrent();
            $securitySheet->setName(self::SECURITY_SHEET);
            $this->writeSheet(
                $writer,
                $options,
                $securitySheet,
                $projection,
                'Satpam',
                $spools[AttendanceRecapService::EXPORT_CATEGORY_SECURITY],
            );
            $writer->close();
            $opened = false;
        } catch (Throwable $exception) {
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable) {
                }
            }

            if (is_file($path)) {
                @unlink($path);
            }

            throw new RuntimeException('Gagal membuat workbook laporan absensi.', previous: $exception);
        } finally {
            $this->deleteSpools($spools);
        }

        return $path;
    }

    /**
     * @param  iterable<int,list<array<string,mixed>>>  $chunks
     * @return array<string,array{path:string,count:int,max_lines:int}>
     */
    private function spoolRows(iterable $chunks): array
    {
        $spools = [
            AttendanceRecapService::EXPORT_CATEGORY_GENERAL => $this->createSpool(),
            AttendanceRecapService::EXPORT_CATEGORY_SECURITY => $this->createSpool(),
        ];
        $handles = [];

        try {
            foreach ($spools as $category => $spool) {
                $handle = fopen($spool['path'], 'wb');

                if ($handle === false) {
                    throw new RuntimeException("Tidak dapat membuka spool kategori {$category}.");
                }

                $handles[$category] = $handle;
            }

            foreach ($chunks as $chunk) {
                foreach ($chunk as $row) {
                    $category = $row['export_category'] ?? null;

                    if (! is_string($category) || ! isset($spools[$category])) {
                        throw new RuntimeException('Kategori export pada projection tidak valid.');
                    }

                    $spools[$category]['count']++;
                    $spools[$category]['max_lines'] = max(
                        $spools[$category]['max_lines'],
                        $this->maximumSessionLines($row),
                    );
                    $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

                    if (fwrite($handles[$category], $encoded."\n") === false) {
                        throw new RuntimeException("Gagal menulis spool kategori {$category}.");
                    }
                }
            }
        } catch (Throwable $exception) {
            foreach ($handles as $handle) {
                fclose($handle);
            }

            $this->deleteSpools($spools);

            throw new RuntimeException('Gagal menyiapkan data streaming laporan absensi.', previous: $exception);
        }

        foreach ($handles as $handle) {
            fclose($handle);
        }

        return $spools;
    }

    /** @return array{path:string,count:int,max_lines:int} */
    private function createSpool(): array
    {
        $path = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX.'spool-');

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat spool laporan absensi.');
        }

        return ['path' => $path, 'count' => 0, 'max_lines' => 1];
    }

    /** @param array<string,mixed> $row */
    private function maximumSessionLines(array $row): int
    {
        $maxLines = 1;

        foreach (($row['cells'] ?? []) as $cell) {
            if (! is_array($cell)) {
                continue;
            }

            $indicator = (string) ($cell['indicator'] ?? '');
            $sessions = is_array($cell['sessions'] ?? null) ? $cell['sessions'] : [];
            $hasActualTime = collect($sessions)->contains(
                fn (mixed $session): bool => is_array($session)
                    && (($session['check_in_at'] ?? null) !== null || ($session['check_out_at'] ?? null) !== null),
            );
            $reportDisplayLines = is_array($cell['report_display_lines'] ?? null)
                ? $cell['report_display_lines']
                : [];
            $useSessionDisplay = ($row['is_satpam'] ?? false) === true
                && ! (($cell['is_administrative'] ?? false) === true && in_array($indicator, ['I', 'S', 'A'], true))
                && $reportDisplayLines !== [];

            if ($useSessionDisplay) {
                $maxLines = max($maxLines, count($reportDisplayLines));
            } elseif ($indicator === 'H' && $hasActualTime) {
                $maxLines = max($maxLines, count($sessions) * 2);
            }
        }

        return $maxLines;
    }

    /**
     * @param  array<string,mixed>  $projection
     * @param  array{path:string,count:int,max_lines:int}  $spool
     */
    private function writeSheet(
        Writer $writer,
        Options $options,
        Sheet $sheet,
        array $projection,
        string $categoryLabel,
        array $spool,
    ): void {
        $writer->setCurrentSheet($sheet);
        $dates = $projection['period']['dates'];
        $columnCount = 3 + count($dates) + 5;

        if ($columnCount > self::MAX_COLUMNS) {
            throw new RuntimeException('Jumlah kolom laporan absensi melebihi batas XLSX.');
        }

        $this->configureSheet($options, $sheet, $columnCount, $dates);
        $this->writeHeader($writer, $options, $sheet, $projection, $categoryLabel, $columnCount);
        $this->writeSpoolRows($writer, $options, $sheet, $spool, $dates, $columnCount);
    }

    /**
     * @param  list<array{date:string,day:string,month:string}>  $dates
     */
    private function configureSheet(
        Options $options,
        Sheet $sheet,
        int $columnCount,
        array $dates,
    ): void {
        $sheet->setColumnWidth(6, 1);
        $sheet->setColumnWidth(28, 2);
        $sheet->setColumnWidth(14, 3);
        $sheet->setColumnWidthForRange(9, 4, 3 + count($dates));
        $sheet->setColumnWidthForRange(6, $columnCount - 3, $columnCount);
        $sheet->setPrintTitleRows(self::HEADER_ROW.':'.(self::HEADER_ROW + 1));
        $sheet->setSheetView(
            (new SheetView)
                ->withFreezeRow(self::DATA_START_ROW)
                ->withFreezeColumn('D')
                ->withTopLeftCell('D'.self::DATA_START_ROW)
                ->withZoomScale(70)
        );

        foreach (range(1, 5) as $row) {
            $options->mergeCells(0, $row, $columnCount - 1, $row, $sheet->getIndex());
        }
    }

    /**
     * @param  array<string,mixed>  $projection
     */
    private function writeHeader(
        Writer $writer,
        Options $options,
        Sheet $sheet,
        array $projection,
        string $categoryLabel,
        int $columnCount,
    ): void {
        $styles = $this->styles();
        $unitLabel = $projection['all_units']
            ? 'Semua Unit'
            : (($projection['filter_unit']['code'] ?? '').' - '.($projection['filter_unit']['name'] ?? ''));
        $writer->addRow($this->fullWidthRow('SIT ANNUR NURRAHIM', $columnCount, $styles['title'], 24));
        $writer->addRow($this->fullWidthRow('REKAP ABSENSI PEGAWAI', $columnCount, $styles['subtitle'], 22));
        $writer->addRow($this->fullWidthRow('Kategori: '.$categoryLabel, $columnCount, $styles['metadata']));
        $writer->addRow($this->fullWidthRow('Periode: '.$projection['period']['label'], $columnCount, $styles['metadata']));
        $writer->addRow($this->fullWidthRow('Unit: '.trim($unitLabel, ' -'), $columnCount, $styles['metadata']));
        $writer->addRow($this->fullWidthRow('Merah: Hadir terlambat | T: Total Telat', $columnCount, $styles['metadata']));

        $groupCells = [
            new StringCell('NO', $styles['header']),
            new StringCell('NAMA', $styles['header']),
            new StringCell('UNIT', $styles['header']),
        ];
        $detailCells = [
            new StringCell('', $styles['header']),
            new StringCell('', $styles['header']),
            new StringCell('', $styles['header']),
        ];
        $column = 3;

        foreach ($projection['period']['dates'] as $date) {
            $carbonDate = CarbonImmutable::createFromFormat('!Y-m-d', $date['date'], AttendanceRecapPeriod::TIMEZONE)->locale('id');
            $label = strtoupper($carbonDate->translatedFormat('l'))."\n"
                .$carbonDate->format('d').' '.strtoupper($carbonDate->translatedFormat('M'));
            $groupCells[] = new StringCell($label, $styles['header']);
            $detailCells[] = new StringCell('', $styles['header']);
            $options->mergeCells($column, self::HEADER_ROW, $column, self::HEADER_ROW + 1, $sheet->getIndex());
            $column++;
        }

        array_push($groupCells, ...$this->stringCells('TOTAL', 5, $styles['header']));
        foreach (['H', 'I', 'S', 'A', 'T'] as $indicator) {
            $detailCells[] = new StringCell($indicator, $styles['header']);
        }

        foreach (range(0, 2) as $identityColumn) {
            $options->mergeCells($identityColumn, self::HEADER_ROW, $identityColumn, self::HEADER_ROW + 1, $sheet->getIndex());
        }
        $options->mergeCells($column, self::HEADER_ROW, $column + 4, self::HEADER_ROW, $sheet->getIndex());
        $writer->addRow(new Row($groupCells, 28));
        $writer->addRow(new Row($detailCells, 18));
    }

    /**
     * @param  array{path:string,count:int,max_lines:int}  $spool
     * @param  list<array{date:string,day:string,month:string}>  $dates
     */
    private function writeSpoolRows(
        Writer $writer,
        Options $options,
        Sheet $sheet,
        array $spool,
        array $dates,
        int $columnCount,
    ): void {
        $styles = $this->styles();

        if ($spool['count'] === 0) {
            $writer->addRow($this->fullWidthRow('Tidak ada pegawai yang sesuai dengan filter.', $columnCount, $styles['empty'], 24));
            $options->mergeCells(0, self::DATA_START_ROW, $columnCount - 1, self::DATA_START_ROW, $sheet->getIndex());

            return;
        }

        $handle = fopen($spool['path'], 'rb');

        if ($handle === false) {
            throw new RuntimeException('Tidak dapat membaca spool laporan absensi.');
        }

        $number = 0;
        $excelRow = self::DATA_START_ROW;

        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

                if (! is_array($row)) {
                    throw new RuntimeException('Baris spool laporan absensi tidak valid.');
                }

                $number++;
                $writer->addRow($this->dataRow(
                    $row,
                    $number,
                    $dates,
                    $styles,
                ));
                $excelRow++;
            }
        } catch (JsonException $exception) {
            throw new RuntimeException('Spool laporan absensi tidak dapat dibaca.', previous: $exception);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  list<array{date:string,day:string,month:string}>  $dates
     * @param  array<string,Style>  $styles
     */
    private function dataRow(
        array $row,
        int $number,
        array $dates,
        array $styles,
    ): Row {
        $cells = [
            new NumericCell($number, $styles['center']),
            new StringCell((string) ($row['employee']['name'] ?? ''), $styles['name']),
            new StringCell((string) ($row['primary_unit']['code'] ?? 'Tanpa Unit Utama'), $styles['center']),
        ];
        $maxLines = 1;

        foreach ($dates as $date) {
            $cell = $row['cells'][$date['date']] ?? [];
            $indicator = is_array($cell) ? (string) ($cell['indicator'] ?? '—') : '—';
            $sessions = is_array($cell) && is_array($cell['sessions'] ?? null) ? $cell['sessions'] : [];
            $hasActualTime = collect($sessions)->contains(
                fn (mixed $session): bool => is_array($session)
                    && (($session['check_in_at'] ?? null) !== null || ($session['check_out_at'] ?? null) !== null),
            );
            $reportDisplayLines = is_array($cell['report_display_lines'] ?? null)
                ? $cell['report_display_lines']
                : [];
            $useSessionDisplay = ($row['is_satpam'] ?? false) === true
                && ! (($cell['is_administrative'] ?? false) === true && in_array($indicator, ['I', 'S', 'A'], true))
                && $reportDisplayLines !== [];
            $isLate = is_array($cell) && ($cell['is_late'] ?? false) === true;

            if ($useSessionDisplay) {
                $cells[] = new StringCell(implode("\n", $reportDisplayLines), $isLate ? $styles['late'] : $styles['time']);
                $maxLines = max($maxLines, count($reportDisplayLines));
            } elseif (isset(['I' => true, 'S' => true, 'A' => true][$indicator])) {
                $label = ['I' => 'IZIN', 'S' => 'SAKIT', 'A' => 'ALFA'][$indicator];
                $cells[] = new StringCell($label, $styles[$indicator]);
                $maxLines = max($maxLines, 1);
            } elseif ($indicator === 'H' && $hasActualTime) {
                $lines = [];

                foreach ($sessions as $session) {
                    $sessionData = is_array($session) ? $session : [];
                    $lines[] = $this->time($sessionData['check_in_at'] ?? null);
                    $lines[] = $this->time($sessionData['check_out_at'] ?? null);
                }

                $cells[] = new StringCell(implode("\n", $lines), $isLate ? $styles['late'] : $styles['time']);
                $maxLines = max($maxLines, count($lines));
            } else {
                $label = $indicator === 'H' ? 'HADIR' : $indicator;
                $style = $indicator === 'H' ? $styles['H'] : $styles['neutral'];
                $cells[] = new StringCell($label, $style);
                $maxLines = max($maxLines, 1);
            }
        }

        foreach (['report_total_hadir', 'report_total_izin', 'report_total_sakit', 'report_total_alfa', 'report_total_late'] as $totalKey) {
            $cells[] = new NumericCell((int) ($row[$totalKey] ?? 0), $styles['total']);
        }

        return new Row($cells, $this->rowHeight($maxLines));
    }

    private function rowHeight(int $lineCount): float
    {
        return max(24, 10 + ($lineCount * 13));
    }

    private function time(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '-';
        }

        return CarbonImmutable::parse($value)
            ->timezone(AttendanceRecapPeriod::TIMEZONE)
            ->format('H:i');
    }

    /** @return list<StringCell> */
    private function stringCells(string $value, int $count, Style $style): array
    {
        $cells = [new StringCell($value, $style)];

        for ($index = 1; $index < $count; $index++) {
            $cells[] = new StringCell('', $style);
        }

        return $cells;
    }

    private function fullWidthRow(string $value, int $columnCount, Style $style, float $height = 0): Row
    {
        return new Row($this->stringCells($value, $columnCount, $style), $height);
    }

    /** @return array<string,Style> */
    private function styles(): array
    {
        $border = $this->border();

        return [
            'title' => new Style(fontBold: true, fontSize: 16, fontColor: '184D3B', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false),
            'subtitle' => new Style(fontBold: true, fontSize: 14, fontColor: '1F2937', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false),
            'metadata' => new Style(fontBold: true, fontColor: '374151', cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false),
            'header' => new Style(fontBold: true, fontSize: 9, fontColor: '374151', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'F1F5F2'),
            'center' => new Style(cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false, border: $border),
            'name' => new Style(cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'time' => new Style(cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'late' => new Style(fontColor: '9F1239', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'FECDD3'),
            'total' => new Style(fontBold: true, cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false, border: $border, backgroundColor: 'F8FAFC'),
            'H' => new Style(fontBold: true, fontColor: '065F46', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'D1FAE5'),
            'I' => new Style(fontBold: true, fontColor: '1E3A8A', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'DBEAFE'),
            'S' => new Style(fontBold: true, fontColor: '78350F', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'FEF3C7'),
            'A' => new Style(fontBold: true, fontColor: '881337', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'FFE4E6'),
            'neutral' => new Style(fontBold: true, fontColor: '4B5563', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border, backgroundColor: 'F3F4F6'),
            'empty' => new Style(fontItalic: true, fontColor: '6B7280', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: false, border: $border),
        ];
    }

    private function border(): Border
    {
        return new Border(
            new BorderPart(BorderName::TOP, 'D1D5DB', BorderWidth::THIN),
            new BorderPart(BorderName::RIGHT, 'D1D5DB', BorderWidth::THIN),
            new BorderPart(BorderName::BOTTOM, 'D1D5DB', BorderWidth::THIN),
            new BorderPart(BorderName::LEFT, 'D1D5DB', BorderWidth::THIN),
        );
    }

    /** @param array<string,array{path:string,count:int,slot_count:int}> $spools */
    private function deleteSpools(array $spools): void
    {
        foreach ($spools as $spool) {
            if (is_file($spool['path'])) {
                @unlink($spool['path']);
            }
        }
    }
}
