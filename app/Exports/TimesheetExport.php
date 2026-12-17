<?php

namespace App\Exports;

use App\Models\ContractorConfiguration;
use App\Models\DeductionTemplate;
use App\Models\WorkerDeduction;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TimesheetExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles, WithTitle
{
    protected $entries;

    protected $period;

    protected $deductionTemplates;

    protected $workerDeductions;

    protected $contractorDeductions;

    public function __construct($entries, $period = null)
    {
        $this->entries = $entries;
        $this->period = $period;

        // Get all active deduction templates (both contractor and worker level)
        $this->deductionTemplates = DeductionTemplate::active()
            ->orderBy('name')
            ->get();

        // Get all worker deductions for the workers in this export (for worker-level deductions)
        $workerIds = $entries->pluck('worker_id')->unique()->toArray();
        $this->workerDeductions = WorkerDeduction::whereIn('worker_id', $workerIds)
            ->with('deductionTemplate')
            ->get()
            ->groupBy('worker_id');

        // Get contractor deductions for all contractors in this export (for contractor-level deductions)
        $clabNos = $entries->pluck('contractor_clab_no')->unique()->toArray();
        $this->contractorDeductions = ContractorConfiguration::whereIn('contractor_clab_no', $clabNos)
            ->with('deductions')
            ->get()
            ->keyBy('contractor_clab_no');
    }

    public function collection(): Enumerable
    {
        return $this->entries;
    }

    public function title(): string
    {
        return 'Timesheet Report';
    }

    public function headings(): array
    {
        $headings = [
            'Employee ID',
            'Employee Email',
            'Employee Name',
            'Passport No',
            'Location',
            'Department',
            'Salary',
            'Amount this cycle',
            'Salary Type',
            'Worked For (month/day/hour)',
            'General Allowance',
            'BACKPAY',
            'ADVANCE SALARY',
            'ACCOMODATION',
            'MEDICAL CLAIM',
            // NPL is reported as the month the leave was taken plus the day count.
            'NPL MONTH',
            'NPL DAYS',
            'NPL AMOUNT (RM)',
            'Other Deduction',
            'Normal',
            'Rest Day',
            'Public holiday',
            'Total OT',
        ];

        // Add dynamic deduction columns based on template names
        foreach ($this->deductionTemplates as $template) {
            $headings[] = $template->name;
        }

        // Add Remarks column at the end
        $headings[] = 'Remarks';

        return $headings;
    }

    public function map($entry): array
    {
        // Get allowance, backpay, advance, accommodation, NPL, and other deduction from transactions
        $allowance = 0;
        $backpay = 0;
        $advanceSalary = 0;
        $accommodation = 0;
        $medicalClaim = 0;
        $npl = 0;
        $nplMonths = [];
        $otherDeduction = 0;

        if ($entry->transactions) {
            foreach ($entry->transactions as $transaction) {
                if ($transaction->type === 'allowance') {
                    $allowance += $transaction->amount;
                } elseif ($transaction->type === 'backpay') {
                    $backpay += $transaction->amount;
                } elseif ($transaction->type === 'advance_payment') {
                    $advanceSalary += $transaction->amount;
                } elseif ($transaction->type === 'accommodation') {
                    $accommodation += $transaction->amount;
                } elseif ($transaction->type === 'medical_claim') {
                    $medicalClaim += $transaction->amount;
                } elseif ($transaction->type === 'npl') {
                    $npl += $transaction->amount;
                    foreach ($transaction->nplDetails as $detail) {
                        $nplMonths[] = $detail->short_month_label;
                    }
                } elseif ($transaction->type === 'deduction') {
                    $otherDeduction += $transaction->amount;
                }
            }
        }

        $totalOt = ($entry->ot_normal_hours ?? 0) + ($entry->ot_rest_hours ?? 0) + ($entry->ot_public_hours ?? 0);

        $row = [
            $entry->worker_id, // Employee ID
            $entry->worker_email ?? '', // Employee Email from worker_db
            $entry->worker_name, // Employee Name
            $entry->worker_passport ?? '', // Passport No
            $entry->contractor_state ?? '', // Location - contractor's state
            $entry->contractor_name ?? '', // Department - contractor name
            $entry->worker_salary ?? '', // Salary
            '',
            'monthly', // Salary Type
            '',
            $allowance > 0 ? $allowance : '', // General Allowance
            $backpay > 0 ? $backpay : '', // BACKPAY
            $advanceSalary > 0 ? $advanceSalary : '', // ADVANCE SALARY
            $accommodation > 0 ? $accommodation : '', // ACCOMODATION
            $medicalClaim > 0 ? $medicalClaim : '', // MEDICAL CLAIM
            ! empty($nplMonths) ? implode(', ', array_unique($nplMonths)) : '', // NPL MONTH
            $npl > 0 ? $npl : '', // NPL DAYS
            ($entry->npl_amount ?? 0) > 0 ? round((float) $entry->npl_amount, 2) : '', // NPL AMOUNT (RM)
            $otherDeduction > 0 ? $otherDeduction : '', // Other Deduction
            $entry->ot_normal_hours > 0 ? $entry->ot_normal_hours : '', // Normal OT
            $entry->ot_rest_hours > 0 ? $entry->ot_rest_hours : '', // Rest OT
            $entry->ot_public_hours > 0 ? $entry->ot_public_hours : '', // Public holiday OT
            $totalOt > 0 ? $totalOt : '', // Total OT
        ];

        // Add deduction values for each template
        $workerDeductions = $this->workerDeductions[$entry->worker_id] ?? collect();
        $contractorConfig = $this->contractorDeductions[$entry->contractor_clab_no] ?? null;
        $contractorDeductionIds = $contractorConfig
            ? $contractorConfig->deductions->pluck('id')->toArray()
            : [];

        // Get worker's payroll period count for period-based deductions
        $periodCount = $entry->period_count ?? 0;

        foreach ($this->deductionTemplates as $template) {
            $hasDeduction = false;

            if ($template->type === 'contractor') {
                // Contractor-level: check if contractor has this deduction enabled
                $hasDeduction = in_array($template->id, $contractorDeductionIds);
                // Also check period if deduction has period restrictions
                if ($hasDeduction && ! empty($template->apply_periods)) {
                    $hasDeduction = $template->shouldApplyInPeriod($periodCount);
                }
            } else {
                // Worker-level: check if this specific worker has this deduction assigned
                $hasDeduction = $workerDeductions->contains(function ($deduction) use ($template) {
                    return $deduction->deduction_template_id === $template->id;
                });
                // Also check period if deduction has period restrictions
                if ($hasDeduction && ! empty($template->apply_periods)) {
                    $hasDeduction = $template->shouldApplyInPeriod($periodCount);
                }
            }

            // If deduction applies, show the template amount
            $row[] = $hasDeduction ? $template->amount : '';
        }

        // Add Remarks column
        $row[] = $entry->remarks ?? '';

        return $row;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => false, 'size' => 11]],
        ];
    }

    public function columnWidths(): array
    {
        $widths = [
            'A' => 15, // Employee ID
            'B' => 25, // Employee Email
            'C' => 30, // Employee Name
            'D' => 18, // Passport No
            'E' => 20, // Location
            'F' => 30, // Department
            'G' => 15, // Salary
            'H' => 12, // Amount this cycle
            'I' => 15, // Salary Type
            'J' => 18, // Worked For (month/day/hour)
            'K' => 18, // General Allowance
            'L' => 12, // BACKPAY
            'M' => 14, // ADVANCE SALARY
            'N' => 14, // ACCOMODATION
            'O' => 14, // MEDICAL CLAIM
            'P' => 22, // NPL MONTH
            'Q' => 10, // NPL DAYS
            'R' => 16, // NPL AMOUNT (RM)
            'S' => 15, // Other Deduction
            'T' => 12, // Normal
            'U' => 12, // Rest Day
            'V' => 14, // Public holiday
            'W' => 12, // Total OT
        ];

        // Add column widths for deduction templates (starting after the fixed columns at column X)
        $columnIndex = 23; // X = 24th column (0-indexed = 23)
        foreach ($this->deductionTemplates as $template) {
            $columnLetter = $this->getColumnLetter($columnIndex);
            $widths[$columnLetter] = max(15, strlen($template->name) + 2);
            $columnIndex++;
        }

        return $widths;
    }

    /**
     * Convert column index to Excel column letter (0 = A, 1 = B, etc.)
     */
    protected function getColumnLetter(int $index): string
    {
        $letter = '';
        while ($index >= 0) {
            $letter = chr(($index % 26) + 65).$letter;
            $index = intval($index / 26) - 1;
        }

        return $letter;
    }
}
