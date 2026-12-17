<?php

namespace App\Exports;

use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OTTransactionExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles, WithTitle
{
    protected $entries;

    protected $period;

    public function __construct($entries, $period = null)
    {
        $this->entries = $entries;
        $this->period = $period;
    }

    public function collection(): Enumerable
    {
        return $this->entries;
    }

    public function title(): string
    {
        return 'OT & Transaction Report';
    }

    public function headings(): array
    {
        return [
            'Employee ID',
            'Employee Email',
            'Employee Name',
            'Passport No',
            'Location',
            'Department',
            'Salary',
            'OT Period',
            'Normal OT (hrs)',
            'Rest Day OT (hrs)',
            'Public Holiday OT (hrs)',
            'Total OT (hrs)',
            'Allowance',
            'Backpay',
            'Advance Salary',
            'Deduction',
            // NPL is reported per the month the leave was taken, matching the
            // NPL Month / NPL Days columns used on import.
            'NPL Month',
            'NPL Days',
            'NPL Amount (RM)',
            'Accommodation',
            'Medical Claim',
            'Status',
            'Submitted At',
        ];
    }

    public function map($entry): array
    {
        // Get allowance, backpay, advance, deduction, NPL, and accommodation from transactions
        $allowance = 0;
        $backpay = 0;
        $advanceSalary = 0;
        $deduction = 0;
        $npl = 0;
        $nplAmount = 0;
        $nplMonths = [];
        $accommodation = 0;
        $medicalClaim = 0;
        $entrySalary = (float) ($entry->worker_salary ?? 0);

        if ($entry->transactions) {
            foreach ($entry->transactions as $transaction) {
                if ($transaction->type === 'allowance') {
                    $allowance += $transaction->amount;
                } elseif ($transaction->type === 'backpay') {
                    $backpay += $transaction->amount;
                } elseif ($transaction->type === 'advance_payment') {
                    $advanceSalary += $transaction->amount;
                } elseif ($transaction->type === 'deduction') {
                    $deduction += $transaction->amount;
                } elseif ($transaction->type === 'npl') {
                    $npl += $transaction->amount;
                    $nplAmount += $transaction->nplAmount($entrySalary);
                    foreach ($transaction->nplDetails as $detail) {
                        $nplMonths[] = $detail->month_label;
                    }
                } elseif ($transaction->type === 'accommodation') {
                    $accommodation += $transaction->amount;
                } elseif ($transaction->type === 'medical_claim') {
                    $medicalClaim += $transaction->amount;
                }
            }
        }

        $totalOT = $entry->ot_normal_hours + $entry->ot_rest_hours + $entry->ot_public_hours;

        return [
            $entry->worker_id,
            $entry->worker_email ?? '',
            $entry->worker_name,
            $entry->worker_passport ?? '',
            $entry->contractor_state ?? '',
            $entry->contractor_name ?? '',
            $entry->worker_salary ?? '',
            $entry->entry_period ?? '',
            $entry->ot_normal_hours > 0 ? $entry->ot_normal_hours : '',
            $entry->ot_rest_hours > 0 ? $entry->ot_rest_hours : '',
            $entry->ot_public_hours > 0 ? $entry->ot_public_hours : '',
            $totalOT > 0 ? $totalOT : '',
            $allowance > 0 ? $allowance : '',
            $backpay > 0 ? $backpay : '',
            $advanceSalary > 0 ? $advanceSalary : '',
            $deduction > 0 ? $deduction : '',
            ! empty($nplMonths) ? implode(', ', array_unique($nplMonths)) : '',
            $npl > 0 ? $npl : '',
            $nplAmount > 0 ? round($nplAmount, 2) : '',
            $accommodation > 0 ? $accommodation : '',
            $medicalClaim > 0 ? $medicalClaim : '',
            ucfirst($entry->status),
            $entry->submitted_at ? $entry->submitted_at->format('d/m/Y H:i') : '',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 11]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 15, // Employee ID
            'B' => 30, // Employee Email
            'C' => 30, // Employee Name
            'D' => 18, // Passport No
            'E' => 20, // Location
            'F' => 30, // Department
            'G' => 15, // Salary
            'H' => 18, // OT Period
            'I' => 15, // Normal OT
            'J' => 15, // Rest Day OT
            'K' => 18, // Public Holiday OT
            'L' => 15, // Total OT
            'M' => 15, // Allowance
            'N' => 15, // Backpay
            'O' => 15, // Advance Salary
            'P' => 15, // Deduction
            'Q' => 24, // NPL Month
            'R' => 12, // NPL Days
            'S' => 18, // NPL Amount (RM)
            'T' => 15, // Accommodation
            'U' => 15, // Medical Claim
            'V' => 12, // Status
            'W' => 18, // Submitted At
        ];
    }
}
