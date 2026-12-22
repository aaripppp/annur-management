<?php

namespace App\Services;

use OpenSpout\Common\Entity\Cell;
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
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

class StudentExamEligibilityReportSpreadsheet
{
    public const SHEET_NAME = 'Kelayakan Ujian';

    public const TEMP_PREFIX = 'annur-exam-eligibility-';

    private const TITLE_ROW = 1;

    private const INFO_ROW = 2;

    private const STATUS_ROW = 3;

    private const HEADER_ROW = 4;

    private const DATA_START_ROW = 5;

    /** @param array<string, mixed> $report */
    public function create(array $report): string
    {
        $path = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX);

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file laporan sementara.');
        }

        $options = new Options;
        $writer = new Writer($options);
        $styles = $this->styles();
        $opened = false;

        try {
            $writer->openToFile($path);
            $opened = true;
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(self::SHEET_NAME);
            $this->configureSheet($sheet);
            $this->writeHeader($writer, $options, $report, $styles);
            $this->writeData($writer, $options, $report, $styles);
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

            throw new RuntimeException('Gagal membuat workbook laporan kelayakan ujian.', previous: $exception);
        }

        return $path;
    }

    private function configureSheet(Sheet $sheet): void
    {
        $sheet->setColumnWidth(6, 1);
        $sheet->setColumnWidth(30, 2);
        $sheet->setColumnWidth(12, 3);
        $sheet->setColumnWidth(22, 4);
        $sheet->setColumnWidth(32, 5);
        $sheet->setColumnWidth(24, 6);
        $sheet->setColumnWidth(18, 7);
        $sheet->setColumnWidth(18, 8);
        $sheet->setSheetView((new SheetView)->withFreezeRow(self::DATA_START_ROW));
    }

    /**
     * @param  array<string, Style>  $styles
     * @param  array<string, mixed>  $report
     */
    private function writeHeader(Writer $writer, Options $options, array $report, array $styles): void
    {
        $titleCells = [new StringCell('LAPORAN KELAYAKAN UJIAN', $styles['title'])];
        for ($column = 1; $column < 8; $column++) {
            $titleCells[] = new StringCell('', $styles['title']);
        }
        $writer->addRow(new Row($titleCells));
        $options->mergeCells(0, self::TITLE_ROW, 7, self::TITLE_ROW);

        $writer->addRow(new Row([
            new StringCell('Tahun Ajaran: '.$report['academic_year_label'], $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('Jenjang: '.$report['level_label'], $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('Kelas: '.$report['class_label'], $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('Kategori Siswa: '.$report['category_label'], $styles['info']),
            new StringCell('', $styles['info']),
        ]));
        $options->mergeCells(0, self::INFO_ROW, 1, self::INFO_ROW);
        $options->mergeCells(2, self::INFO_ROW, 3, self::INFO_ROW);
        $options->mergeCells(4, self::INFO_ROW, 5, self::INFO_ROW);
        $options->mergeCells(6, self::INFO_ROW, 7, self::INFO_ROW);

        $writer->addRow(new Row([
            new StringCell('Status Kelayakan: '.$report['status_label'], $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('Pencarian: '.($report['search'] !== '' ? $report['search'] : '-'), $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('', $styles['info']),
            new StringCell('', $styles['info']),
        ]));
        $options->mergeCells(0, self::STATUS_ROW, 3, self::STATUS_ROW);
        $options->mergeCells(4, self::STATUS_ROW, 7, self::STATUS_ROW);

        $writer->addRow(new Row([
            new StringCell('NO', $styles['header']),
            new StringCell('NAMA SISWA', $styles['header']),
            new StringCell('KELAS', $styles['header']),
            new StringCell('KATEGORI', $styles['header']),
            new StringCell('TAGIHAN', $styles['header']),
            new StringCell('PERIODE', $styles['header']),
            new StringCell('SISA TAGIHAN', $styles['header']),
            new StringCell('TOTAL', $styles['header']),
        ]));
    }

    /**
     * @param  array<string, Style>  $styles
     * @param  array<string, mixed>  $report
     */
    private function writeData(Writer $writer, Options $options, array $report, array $styles): void
    {
        $excelRow = self::DATA_START_ROW;

        foreach ($report['rows'] as $studentRow) {
            $startRow = $excelRow;
            $details = $studentRow['details'];

            foreach ($details as $index => $detail) {
                $isFirst = $index === 0;

                $writer->addRow(new Row([
                    $isFirst ? new NumericCell((int) $studentRow['no'], $styles['center']) : new StringCell('', $styles['center']),
                    $isFirst ? new StringCell((string) $studentRow['name'], $styles['name']) : new StringCell('', $styles['name']),
                    $isFirst ? new StringCell((string) $studentRow['class'], $styles['centerWrap']) : new StringCell('', $styles['centerWrap']),
                    $isFirst ? new StringCell((string) $studentRow['category'], $styles['text']) : new StringCell('', $styles['text']),
                    new StringCell((string) $detail['payment_type'], $styles['text']),
                    new StringCell((string) $detail['period'], $styles['text']),
                    $this->remainingCell($detail, $styles),
                    $isFirst ? $this->moneyCell((int) $studentRow['total_cents'], $styles['totalWhole'], $styles['totalFraction']) : new StringCell('', $styles['totalWhole']),
                ]));

                $excelRow++;
            }

            $endRow = $excelRow - 1;

            if ($endRow > $startRow) {
                $options->mergeCells(0, $startRow, 0, $endRow);
                $options->mergeCells(1, $startRow, 1, $endRow);
                $options->mergeCells(2, $startRow, 2, $endRow);
                $options->mergeCells(3, $startRow, 3, $endRow);
                $options->mergeCells(7, $startRow, 7, $endRow);
            }
        }

        $writer->addRow(new Row([
            new StringCell('GRAND TOTAL', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            new StringCell('', $styles['grandLabel']),
            $this->moneyCell((int) $report['grand_total_cents'], $styles['grandWhole'], $styles['grandFraction']),
        ]));
        $options->mergeCells(0, $excelRow, 6, $excelRow);
    }

    /**
     * @param  array{payment_type: string, period: string, remaining_cents: ?int, note: ?string}  $detail
     * @param  array<string, Style>  $styles
     */
    private function remainingCell(array $detail, array $styles): Cell
    {
        if ($detail['note'] !== null) {
            return new StringCell((string) $detail['note'], $styles['note']);
        }

        return $this->moneyCell((int) $detail['remaining_cents'], $styles['moneyWhole'], $styles['moneyFraction']);
    }

    private function moneyCell(int $cents, Style $wholeStyle, Style $fractionStyle): NumericCell
    {
        $value = $cents / 100;

        if ($cents % 100 === 0) {
            return new NumericCell((int) $value, $wholeStyle);
        }

        return new NumericCell($value, $fractionStyle);
    }

    /** @return array<string, Style> */
    private function styles(): array
    {
        $border = $this->border();

        return [
            'title' => new Style(fontBold: true, fontSize: 16, fontColor: 'FFFFFF', backgroundColor: '005E6A', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER),
            'info' => new Style(fontSize: 11, backgroundColor: 'EAF2F5', cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true),
            'header' => new Style(fontBold: true, fontSize: 10, fontColor: '1F3864', backgroundColor: 'D9E2F3', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'center' => new Style(cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, border: $border),
            'centerWrap' => new Style(cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'name' => new Style(cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'text' => new Style(cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'note' => new Style(cellAlignment: CellAlignment::LEFT, cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true, border: $border),
            'moneyWhole' => new Style(cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, border: $border, format: '#,##0'),
            'moneyFraction' => new Style(cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, border: $border, format: '#,##0.00'),
            'totalWhole' => new Style(fontBold: true, cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, border: $border, format: '#,##0'),
            'totalFraction' => new Style(fontBold: true, cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, border: $border, format: '#,##0.00'),
            'grandLabel' => new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: '005E6A', cellAlignment: CellAlignment::CENTER, cellVerticalAlignment: CellVerticalAlignment::CENTER),
            'grandWhole' => new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: '005E6A', cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, format: '#,##0'),
            'grandFraction' => new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: '005E6A', cellAlignment: CellAlignment::RIGHT, cellVerticalAlignment: CellVerticalAlignment::CENTER, format: '#,##0.00'),
        ];
    }

    private function border(): Border
    {
        return new Border(
            new BorderPart(BorderName::TOP, 'B7C9D6', BorderWidth::THIN),
            new BorderPart(BorderName::RIGHT, 'B7C9D6', BorderWidth::THIN),
            new BorderPart(BorderName::BOTTOM, 'B7C9D6', BorderWidth::THIN),
            new BorderPart(BorderName::LEFT, 'B7C9D6', BorderWidth::THIN),
        );
    }
}
