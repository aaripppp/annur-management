<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

class PayrollReportSpreadsheet
{
    private const SHEET_NAME = 'Laporan Payroll';

    private const HEADER_TOP_ROW = 6;

    private const HEADER_ROW = 7;

    private const DATA_START_ROW = 8;

    private const BORDER_COLOR = 'D7DBDF';

    private const EARNING_HEADER_BG = 'DCEFE3';

    private const EARNING_HEADER_TEXT = '2E6B3E';

    private const DEDUCTION_HEADER_BG = 'F7DFDD';

    private const DEDUCTION_HEADER_TEXT = '8E3A34';

    private const META_LABEL_COLOR = '5F6368';

    /**
     * @param  array<string,mixed>  $report
     */
    public function create(array $report): string
    {
        $path = tempnam(sys_get_temp_dir(), 'annur-payroll-report-');

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file laporan payroll sementara.');
        }

        $options = new Options;
        $writer = new Writer($options);

        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(self::SHEET_NAME);

            $this->configureSheet($options, $sheet, $report);
            $this->writeMetaRows($writer, $report);
            $this->writeHeaderRows($writer, $report);
            $this->writeDataRows($writer, $report);

            $writer->close();

            return $path;
        } catch (Throwable $exception) {
            try {
                $writer->close();
            } catch (Throwable) {
                // Ignore close errors while surfacing the original failure.
            }

            @unlink($path);

            throw $exception;
        }
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function configureSheet(Options $options, Sheet $sheet, array $report): void
    {
        $columns = $this->columns($report);
        $count = count($columns);
        $freezeColumn = $this->columnLetter(6); // Freeze through "Unit" (6th identity column)

        $sheet->setColumnWidth(6, 1); // NO
        $sheet->setColumnWidth(30, 2); // Nama
        $sheet->setColumnWidth(24, 3); // Jabatan
        $sheet->setColumnWidth(14, 4); // TMT
        $sheet->setColumnWidth(16, 5); // Masa Kerja
        $sheet->setColumnWidth(18, 6); // Unit
        $index = 7;
        if ($report['show_status']) {
            $sheet->setColumnWidth(18, $index);
            $index++;
        }
        foreach ($report['components']['earnings'] as $component) {
            $sheet->setColumnWidth($this->columnWidth($component['component_name']), $index);
            $index++;
        }
        $sheet->setColumnWidth(18, $index++); // Jumlah Pendapatan
        foreach ($report['components']['deductions'] as $component) {
            $sheet->setColumnWidth($this->columnWidth($component['component_name']), $index);
            $index++;
        }
        $sheet->setColumnWidth(18, $index++); // Jumlah Potongan
        $sheet->setColumnWidth(18, $index); // Gaji Bersih

        $sheet->setSheetView(
            (new SheetView)
                ->withFreezeRow(self::DATA_START_ROW)
                ->withFreezeColumn($freezeColumn)
                ->withTopLeftCell($this->columnLetter(7).self::DATA_START_ROW)
        );

        // Merge title/meta rows across full width.
        for ($row = 1; $row <= 4; $row++) {
            $options->mergeCells(0, $row, max(0, $count - 1), $row, $sheet->getIndex());
        }

        $this->mergeHeaderCells($options, $sheet, $report);
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function mergeHeaderCells(Options $options, Sheet $sheet, array $report): void
    {
        $sheetIndex = $sheet->getIndex();
        $identityCount = $this->identityColumnCount($report);

        // Identity columns span both header rows.
        for ($col = 0; $col < $identityCount; $col++) {
            $options->mergeCells($col, self::HEADER_TOP_ROW, $col, self::HEADER_ROW, $sheetIndex);
        }

        $col = $identityCount;
        $earningsCount = count($report['components']['earnings']);
        $earningsSpan = $earningsCount + 1;
        $options->mergeCells($col, self::HEADER_TOP_ROW, $col + $earningsSpan - 1, self::HEADER_TOP_ROW, $sheetIndex);
        $col += $earningsSpan;

        $deductionsCount = count($report['components']['deductions']);
        $deductionsSpan = $deductionsCount + 1;
        $options->mergeCells($col, self::HEADER_TOP_ROW, $col + $deductionsSpan - 1, self::HEADER_TOP_ROW, $sheetIndex);
        $col += $deductionsSpan;

        // Gaji Bersih
        $options->mergeCells($col, self::HEADER_TOP_ROW, $col, self::HEADER_ROW, $sheetIndex);
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function writeMetaRows(Writer $writer, array $report): void
    {
        $period = $report['period'];
        $showStatus = (bool) $report['show_status'];

        $writer->addRow($this->metaTitleRow('Laporan Penggajian Pegawai', true, 13));
        $writer->addRow($this->metaTitleRow('Periode: '.$period['label'], false, 11));
        $writer->addRow($this->metaTitleRow(
            'Rentang Periode: '.CarbonImmutable::parse($period['start_date'])->translatedFormat('d F Y')
            .' - '.CarbonImmutable::parse($period['end_date'])->translatedFormat('d F Y'),
            false,
            10,
            self::META_LABEL_COLOR
        ));
        $writer->addRow($this->metaTitleRow(
            $showStatus ? 'Status: Semua (Draft dan Final dibedakan pada kolom Status)' : 'Status: Final (termasuk Belum Dibayar dan Dibayar)',
            false,
            10,
            self::META_LABEL_COLOR
        ));
        $writer->addRow(Row::fromValues([''])); // spacer
    }

    private function metaTitleRow(string $value, bool $bold, int $fontSize, string $fontColor = '1F2937'): Row
    {
        $style = new Style(
            fontSize: $fontSize,
            fontBold: $bold,
            fontColor: $fontColor,
            fontName: 'Arial',
            shouldWrapText: false,
        );

        return new Row([Cell::fromValue($value, $style)]);
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function writeHeaderRows(Writer $writer, array $report): void
    {
        $showStatus = (bool) $report['show_status'];
        $identityHeaders = ['NO.', 'Nama Pegawai', 'Jabatan', 'TMT', 'Masa Kerja', 'Unit'];
        if ($showStatus) {
            $identityHeaders[] = 'Status';
        }

        $top = [];
        $bottom = [];

        foreach ($identityHeaders as $header) {
            $top[] = $header;
            $bottom[] = $header;
        }

        $earningCount = count($report['components']['earnings']);
        $earningSpan = $earningCount + 1;
        for ($i = 0; $i < $earningSpan; $i++) {
            $top[] = $i === 0 ? 'Pendapatan' : '';
        }
        foreach ($report['components']['earnings'] as $component) {
            $bottom[] = $component['component_name'];
        }
        $bottom[] = 'Jumlah Pendapatan';

        $deductionCount = count($report['components']['deductions']);
        $deductionSpan = $deductionCount + 1;
        for ($i = 0; $i < $deductionSpan; $i++) {
            $top[] = $i === 0 ? 'Potongan' : '';
        }
        foreach ($report['components']['deductions'] as $component) {
            $bottom[] = $component['component_name'];
        }
        $bottom[] = 'Jumlah Potongan';

        $top[] = 'Gaji Bersih';
        $bottom[] = 'Gaji Bersih';

        $identityCount = $this->identityColumnCount($report);
        $earningStart = $identityCount;
        $earningEnd = $earningStart + $earningSpan - 1;
        $deductionStart = $earningEnd + 1;
        $deductionEnd = $deductionStart + $deductionSpan - 1;
        $netIndex = $deductionEnd + 1;

        $topStyles = [];
        $bottomStyles = [];
        $totalCols = count($bottom);

        for ($col = 0; $col < $totalCols; $col++) {
            [$bg, $font, $align] = $this->headerPalette($col, $identityCount, $earningStart, $earningEnd, $deductionStart, $deductionEnd, $netIndex);
            $topStyles[$col] = $this->headerStyle($bg, $font, $align);
            $bottomStyles[$col] = $this->headerStyle($bg, $font, $align);
        }

        $writer->addRow($this->styledRow($top, $topStyles));
        $writer->addRow($this->styledRow($bottom, $bottomStyles));
    }

    /**
     * @return array{0:string,1:string,2:CellAlignment}
     */
    private function headerPalette(int $col, int $identityCount, int $earningStart, int $earningEnd, int $deductionStart, int $deductionEnd, int $netIndex): array
    {
        if ($col < $identityCount) {
            return ['EEF2F6', '334155', CellAlignment::CENTER];
        }

        if ($col >= $earningStart && $col <= $earningEnd) {
            return [self::EARNING_HEADER_BG, self::EARNING_HEADER_TEXT, CellAlignment::CENTER];
        }

        if ($col >= $deductionStart && $col <= $deductionEnd) {
            return [self::DEDUCTION_HEADER_BG, self::DEDUCTION_HEADER_TEXT, CellAlignment::CENTER];
        }

        return ['DBEAFE', '1D4ED8', CellAlignment::CENTER];
    }

    private function headerStyle(string $bg, string $fontColor, CellAlignment $alignment): Style
    {
        return new Style(
            fontBold: true,
            fontSize: 10,
            fontColor: $fontColor,
            fontName: 'Arial',
            backgroundColor: $bg,
            cellAlignment: $alignment,
            shouldWrapText: false,
            border: $this->thinBorder(),
        );
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function writeDataRows(Writer $writer, array $report): void
    {
        $showStatus = (bool) $report['show_status'];
        $components = $report['components'];

        foreach ($report['rows'] as $row) {
            $writer->addRow($this->dataRow($row, $components, $showStatus));
        }

        $writer->addRow($this->totalRow($report));
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array{earnings:list<array<string,mixed>>,deductions:list<array<string,mixed>>}  $components
     */
    private function dataRow(array $row, array $components, bool $showStatus): Row
    {
        $cells = [];
        $numberStyle = $this->cellStyle(CellAlignment::CENTER);
        $textStyle = $this->cellStyle(CellAlignment::LEFT);
        $moneyStyle = $this->moneyStyle(false);
        $moneyStrongStyle = $this->moneyStyle(true);
        $dateStyle = new Style(
            fontSize: 10,
            fontName: 'Arial',
            cellAlignment: CellAlignment::CENTER,
            shouldWrapText: false,
            border: $this->thinBorder(),
            format: 'dd mmm yyyy',
        );

        $cells[] = Cell::fromValue($row['number'], $numberStyle);
        $cells[] = Cell::fromValue($row['employee_name'], $textStyle);
        $cells[] = Cell::fromValue($row['position'], $textStyle);

        if (! empty($row['joined_at'])) {
            $cells[] = Cell::fromValue(CarbonImmutable::parse($row['joined_at'])->startOfDay()->toDateTime(), $dateStyle);
        } else {
            $cells[] = Cell::fromValue('-', $numberStyle);
        }

        $cells[] = Cell::fromValue($row['tenure'], $textStyle);
        $cells[] = Cell::fromValue($row['unit_name'], $textStyle);

        if ($showStatus) {
            $cells[] = Cell::fromValue($row['status_label'], $textStyle);
        }

        foreach ($components['earnings'] as $component) {
            $cells[] = Cell::fromValue((float) ($row['components'][$component['key']] ?? '0.00'), $moneyStyle);
        }
        $cells[] = Cell::fromValue((float) $row['total_earnings'], $moneyStrongStyle);

        foreach ($components['deductions'] as $component) {
            $cells[] = Cell::fromValue((float) ($row['components'][$component['key']] ?? '0.00'), $moneyStyle);
        }
        $cells[] = Cell::fromValue((float) $row['total_deductions'], $moneyStrongStyle);
        $cells[] = Cell::fromValue((float) $row['net_amount'], $moneyStrongStyle);

        return new Row($cells);
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function totalRow(array $report): Row
    {
        $showStatus = (bool) $report['show_status'];
        $components = $report['components'];
        $totals = $report['totals'];

        $cells = [];
        $labelStyle = new Style(
            fontBold: true,
            fontSize: 10,
            fontName: 'Arial',
            backgroundColor: 'FFF7ED',
            cellAlignment: CellAlignment::LEFT,
            shouldWrapText: false,
            border: $this->thinBorder(),
        );
        $blankCenter = $this->totalBlankStyle(CellAlignment::CENTER);
        $blankLeft = $this->totalBlankStyle(CellAlignment::LEFT);
        $moneyStyle = $this->totalMoneyStyle(false);
        $moneyStrongStyle = $this->totalMoneyStyle(true);

        $identityValues = ['', 'TOTAL', '', '-', '', ''];
        if ($showStatus) {
            $identityValues[] = '';
        }

        foreach ($identityValues as $i => $value) {
            if ($i === 1) {
                $cells[] = Cell::fromValue($value, $labelStyle);
            } else {
                $cells[] = Cell::fromValue($value, $i === 0 ? $blankCenter : $blankLeft);
            }
        }

        foreach ($components['earnings'] as $component) {
            $cells[] = Cell::fromValue((float) ($totals['components'][$component['key']] ?? '0.00'), $moneyStyle);
        }
        $cells[] = Cell::fromValue((float) $totals['total_earnings'], $moneyStrongStyle);

        foreach ($components['deductions'] as $component) {
            $cells[] = Cell::fromValue((float) ($totals['components'][$component['key']] ?? '0.00'), $moneyStyle);
        }
        $cells[] = Cell::fromValue((float) $totals['total_deductions'], $moneyStrongStyle);
        $cells[] = Cell::fromValue((float) $totals['net_amount'], $moneyStrongStyle);

        return new Row($cells);
    }

    private function cellStyle(CellAlignment $alignment, bool $bold = false): Style
    {
        return new Style(
            fontBold: $bold,
            fontSize: 10,
            fontName: 'Arial',
            cellAlignment: $alignment,
            shouldWrapText: false,
            border: $this->thinBorder(),
        );
    }

    private function moneyStyle(bool $strong): Style
    {
        return new Style(
            fontBold: $strong,
            fontSize: 10,
            fontName: 'Arial',
            cellAlignment: CellAlignment::RIGHT,
            shouldWrapText: false,
            border: $this->thinBorder(),
            format: '#,##0.##',
        );
    }

    private function totalBlankStyle(CellAlignment $alignment): Style
    {
        return new Style(
            fontSize: 10,
            fontName: 'Arial',
            backgroundColor: 'FFF7ED',
            cellAlignment: $alignment,
            shouldWrapText: false,
            border: $this->thinBorder(),
        );
    }

    private function totalMoneyStyle(bool $strong): Style
    {
        return new Style(
            fontBold: $strong,
            fontSize: 10,
            fontName: 'Arial',
            backgroundColor: 'FFF7ED',
            cellAlignment: CellAlignment::RIGHT,
            shouldWrapText: false,
            border: $this->thinBorder(),
            format: '#,##0.##',
        );
    }

    private function thinBorder(): Border
    {
        return new Border(
            new BorderPart(BorderName::TOP, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::RIGHT, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::BOTTOM, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::LEFT, self::BORDER_COLOR, BorderWidth::THIN),
        );
    }

    /**
     * @param  list<mixed>  $values
     * @param  array<int,Style>  $styles
     */
    private function styledRow(array $values, array $styles): Row
    {
        $cells = [];

        foreach (array_values($values) as $index => $value) {
            $cells[] = Cell::fromValue($value, $styles[$index] ?? null);
        }

        return new Row($cells);
    }

    /**
     * @param  array<string,mixed>  $report
     * @return list<string>
     */
    private function columns(array $report): array
    {
        $columns = ['NO.', 'Nama Pegawai', 'Jabatan', 'TMT', 'Masa Kerja', 'Unit'];
        if ($report['show_status']) {
            $columns[] = 'Status';
        }
        foreach ($report['components']['earnings'] as $component) {
            $columns[] = $component['component_name'];
        }
        $columns[] = 'Jumlah Pendapatan';
        foreach ($report['components']['deductions'] as $component) {
            $columns[] = $component['component_name'];
        }
        $columns[] = 'Jumlah Potongan';
        $columns[] = 'Gaji Bersih';

        return $columns;
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function identityColumnCount(array $report): int
    {
        return 6 + (($report['show_status'] ?? false) ? 1 : 0);
    }

    private function columnWidth(string $name): float
    {
        $length = max(14, mb_strlen($name) + 2);

        return min(34.0, (float) $length);
    }

    private function columnLetter(int $columnNumber): string
    {
        $letter = '';

        while ($columnNumber > 0) {
            $mod = ($columnNumber - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $columnNumber = intdiv($columnNumber - $mod, 26);
        }

        return $letter;
    }
}
