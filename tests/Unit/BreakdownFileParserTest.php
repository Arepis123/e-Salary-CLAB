<?php

use App\Exceptions\BreakdownFileParseException;
use App\Services\BreakdownFileParser;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The parser's total becomes admin_final_amount, the figure the client is
 * billed, so these tests pin its arithmetic against a realistic breakdown
 * file: a title above the headers, worker and employer EPF/SOCSO columns
 * sharing a name, negative deduction columns and a totals row of formulas.
 */
function writeBreakdownFile(array $headers, array $rows): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'PAYROLL BREAKDOWN NOVEMBER 2026');
    $sheet->fromArray($headers, null, 'A3');
    $sheet->fromArray($rows, null, 'A4');

    // Totals row: a SUM formula under every numeric column, as the real files have.
    $firstDataRow = 4;
    $lastDataRow = $firstDataRow + count($rows) - 1;
    $totalsRow = $lastDataRow + 1;
    $sheet->setCellValue('A'.$totalsRow, 'TOTAL');

    foreach (array_keys($headers) as $offset) {
        if ($offset < 2) {
            continue; // No. and Name columns
        }

        $column = PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($offset + 1);
        $sheet->setCellValue($column.$totalsRow, "=SUM({$column}{$firstDataRow}:{$column}{$lastDataRow})");
    }

    $path = tempnam(sys_get_temp_dir(), 'breakdown').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    return $path;
}

it('reads the billed total and its parts from the totals row', function () {
    $headers = [
        'No', 'Name', 'Basic', 'Basic (After Unpaid Leaves)', 'Overtime', 'General Allowance',
        'Gross Salary', 'EPF', 'SOCSO', 'SKBBK', 'EPF', 'SOCSO', 'EIS', 'HRDF', 'Backpay',
        'Custom Advance Salary', 'Custom Npl',
    ];

    // Worker shares of EPF and SOCSO come first, employer shares second.
    $rows = [
        [1, 'Worker A', 1700, 1700, 100.50, 50, 1850.50, 37.00, 9.25, 15, 37.00, 32.35, 3.70, 18.50, 0, -200, 0],
        [2, 'Worker B', 1800, 1740, 0, 0, 1740.00, 34.80, 8.75, 15, 34.80, 30.35, 3.50, 17.40, 120, 0, -60],
    ];

    $path = writeBreakdownFile($headers, $rows);

    try {
        $result = (new BreakdownFileParser)->parse($path);
    } finally {
        @unlink($path);
    }

    expect($result['gross_salary'])->toEqualWithDelta(3590.50, 0.001)
        ->and($result['epf'])->toEqualWithDelta(71.80, 0.001)          // employer share
        ->and($result['socso'])->toEqualWithDelta(62.70, 0.001)        // employer share
        ->and($result['eis'])->toEqualWithDelta(7.20, 0.001)
        ->and($result['hrdf'])->toEqualWithDelta(35.90, 0.001)
        ->and($result['backpay'])->toEqualWithDelta(120.00, 0.001)
        ->and($result['skbbk'])->toEqualWithDelta(30.00, 0.001)
        ->and($result['custom_advance_salary'])->toEqualWithDelta(200.00, 0.001)
        ->and($result['custom_accomodation'])->toEqualWithDelta(0.00, 0.001)
        ->and($result['custom_npl'])->toEqualWithDelta(60.00, 0.001)
        // (3590.50 + 71.80 + 62.70 + 7.20 + 35.90) - (200 + 60); backpay and SKBBK excluded
        ->and($result['total'])->toEqualWithDelta(3508.10, 0.001)
        ->and($result['earnings']['basic'])->toEqualWithDelta(3440.00, 0.001)
        ->and($result['earnings']['overtime'])->toEqualWithDelta(100.50, 0.001)
        ->and($result['earnings']['allowances'])->toEqualWithDelta(50.00, 0.001);
});

it('rejects a file that is missing a required column', function () {
    $path = writeBreakdownFile(
        ['No', 'Name', 'Gross Salary', 'EPF', 'SOCSO', 'HRDF'],
        [[1, 'Worker A', 1850.50, 37.00, 32.35, 18.50]],
    );

    try {
        (new BreakdownFileParser)->parse($path);
    } finally {
        @unlink($path);
    }
})->throws(BreakdownFileParseException::class);
