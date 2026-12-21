<?php

namespace App\Services;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

class PayrollBankTransferSpreadsheet
{
    public const SHEET_NAME = 'Transfer Gaji';

    public const HEADER_ROW = 7;

    public const DATA_START_ROW = 8;

    private const COLUMN_COUNT = 9;

    private const BORDER_COLOR = 'B7C9D6';

    /** @param array<string,mixed> $report */
    public function create(array $report): string
    {
        $path = tempnam(sys_get_temp_dir(), 'annur-payroll-transfer-');

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file transfer bank sementara.');
        }

        $options = new Options;
        $writer = new Writer($options);

        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(self::SHEET_NAME);
            $this->configureSheet($options, $sheet, count($report['rows']));
            $this->writeReport($writer, $report);
            $writer->close();
        } catch (Throwable $exception) {
            $writer->close();

            if (is_file($path)) {
                @unlink($path);
            }

            throw $exception;
        }

        return $path;
    }

    private function configureSheet(Options $options, Sheet $sheet, int $rowCount): void
    {
        $sheet->setColumnWidth(7, 1);
        $sheet->setColumnWidth(18, 2);
        $sheet->setColumnWidth(30, 3);
        $sheet->setColumnWidth(24, 4);
        $sheet->setColumnWidth(18, 5);
        $sheet->setColumnWidth(24, 6);
        $sheet->setColumnWidth(30, 7);
        $sheet->setColumnWidth(20, 8);
        $sheet->setColumnWidth(20, 9);
        $sheet->setPrintTitleRows(self::HEADER_ROW.':'.self::HEADER_ROW);
        $sheet->setSheetView((new SheetView)->withFreezeRow(self::DATA_START_ROW)->withTopLeftCell('A1'));
        $lastDataRow = self::DATA_START_ROW + max(0, $rowCount - 1);
        $sheet->setAutoFilter(new AutoFilter(0, self::HEADER_ROW, self::COLUMN_COUNT - 1, $lastDataRow));
        $options->mergeCells(0, 1, self::COLUMN_COUNT - 1, 1, $sheet->getIndex());
        $options->mergeCells(0, 2, self::COLUMN_COUNT - 1, 2, $sheet->getIndex());
    }

    /** @param array<string,mixed> $report */
    private function writeReport(Writer $writer, array $report): void
    {
        $writer->addRow($this->stretchedRow('DAFTAR TRANSFER GAJI', $this->titleStyle()));
        $writer->addRow($this->stretchedRow('SIT ANNUR NURRAHIM', $this->subtitleStyle()));
        $writer->addRow(Row::fromValues(['Periode', $report['period_label']]));
        $writer->addRow(Row::fromValues(['Tanggal periode', $report['period_date_label']]));
        $writer->addRow(Row::fromValues(['Status pembayaran', $report['payment_status_label']]));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValuesWithStyle([
            'NO',
            'NIP',
            'NAMA PEGAWAI',
            'UNIT',
            'NAMA BANK',
            'NOMOR REKENING',
            'NAMA PEMILIK REKENING',
            'NOMINAL TRANSFER',
            'STATUS PEMBAYARAN',
        ], $this->headerStyle(), 26));

        foreach ($report['rows'] as $index => $row) {
            $writer->addRow($this->dataRow($row, $index + 1));
        }

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Jumlah pegawai', $report['row_count'], ''], $this->summaryStyle()));
        $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Total nominal', (float) $report['total_net_amount'], ''], $this->totalStyle()));

        if ($report['payment_filter'] === PayrollBankTransferExportService::FILTER_ALL) {
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Jumlah belum dibayar', $report['unpaid_count'], ''], $this->summaryStyle()));
            $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Total belum dibayar', (float) $report['unpaid_total'], ''], $this->totalStyle()));
            $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Jumlah sudah dibayar', $report['paid_count'], ''], $this->summaryStyle()));
            $writer->addRow(Row::fromValuesWithStyle(['', '', '', '', '', '', 'Total sudah dibayar', (float) $report['paid_total'], ''], $this->totalStyle()));
        }
    }

    /** @param array<string,mixed> $row */
    private function dataRow(array $row, int $number): Row
    {
        $bodyStyle = $this->bodyStyle();
        $statusStyle = $row['payment_status'] === 'Sudah Dibayar' ? $this->paidStyle() : $this->unpaidStyle();

        return new Row([
            Cell::fromValue($number, $this->numberStyle()),
            new StringCell((string) $row['employee_number'], $bodyStyle),
            new StringCell((string) $row['employee_name'], $bodyStyle),
            new StringCell((string) $row['primary_unit_name'], $bodyStyle),
            new StringCell((string) $row['bank_name'], $bodyStyle),
            new StringCell((string) $row['bank_account_number'], $bodyStyle),
            new StringCell((string) $row['bank_account_holder_name'], $bodyStyle),
            Cell::fromValue((float) $row['net_amount'], $this->moneyStyle()),
            new StringCell((string) $row['payment_status'], $statusStyle),
        ], 22);
    }

    private function stretchedRow(string $value, Style $style): Row
    {
        return Row::fromValuesWithStyle([$value, '', '', '', '', '', '', '', ''], $style, 25);
    }

    private function titleStyle(): Style
    {
        return new Style(fontBold: true, fontSize: 16, fontColor: Color::WHITE, backgroundColor: '005E6A', cellAlignment: CellAlignment::CENTER);
    }

    private function subtitleStyle(): Style
    {
        return new Style(fontBold: true, fontSize: 12, fontColor: '005E6A', cellAlignment: CellAlignment::CENTER);
    }

    private function headerStyle(): Style
    {
        return new Style(fontBold: true, fontColor: Color::WHITE, backgroundColor: '4472C4', cellAlignment: CellAlignment::CENTER, shouldWrapText: true, border: $this->border());
    }

    private function bodyStyle(): Style
    {
        return new Style(border: $this->border());
    }

    private function numberStyle(): Style
    {
        return new Style(cellAlignment: CellAlignment::CENTER, border: $this->border());
    }

    private function moneyStyle(): Style
    {
        return new Style(cellAlignment: CellAlignment::RIGHT, border: $this->border(), format: '#,##0.##');
    }

    private function paidStyle(): Style
    {
        return new Style(fontBold: true, fontColor: '166534', backgroundColor: 'DCFCE7', cellAlignment: CellAlignment::CENTER, border: $this->border());
    }

    private function unpaidStyle(): Style
    {
        return new Style(fontBold: true, fontColor: '92400E', backgroundColor: 'FEF3C7', cellAlignment: CellAlignment::CENTER, border: $this->border());
    }

    private function summaryStyle(): Style
    {
        return new Style(fontBold: true, backgroundColor: 'E2F0D9');
    }

    private function totalStyle(): Style
    {
        return new Style(fontBold: true, backgroundColor: 'E2F0D9', cellAlignment: CellAlignment::RIGHT, format: '#,##0.##');
    }

    private function border(): Border
    {
        return new Border(
            new BorderPart(BorderName::TOP, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::RIGHT, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::BOTTOM, self::BORDER_COLOR, BorderWidth::THIN),
            new BorderPart(BorderName::LEFT, self::BORDER_COLOR, BorderWidth::THIN),
        );
    }
}
