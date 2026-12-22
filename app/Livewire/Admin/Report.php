<?php

namespace App\Livewire\Admin;

use App\Exports\OTTransactionExport;
use App\Exports\PaymentSummaryExport;
use App\Exports\PayrollSubmissionsExport;
use App\Exports\TimesheetExport;
use App\Models\MonthlyOTEntry;
use App\Models\PayrollPayment;
use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use Flux\Flux;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class Report extends Component
{
    public $reportType = '';

    public $period = '';

    public $clientFilter = '';

    /** Selected PIC (admin) user ids — empty means every PIC */
    public $picFilter = [];

    public $selectedMonth;

    public $selectedYear;

    public $stats = [];

    public $clientPayments = [];

    public $topWorkers = [];

    public $chartData = [];

    public $availableMonths = [];

    public $reportGenerated = false;

    public $taxInvoices = [];

    public $selectedInvoices = [];

    public $selectAll = false;

    public $downloadingReceipts = false;

    public $downloadCount = 0;

    public $timesheetData = [];

    public $otTransactionData = [];

    public $paidPayrollData = [];

    public $unpaidPayrollData = [];

    public $phoneDeductionData = [];

    // Phone Deduction report: when true, show the full history across all
    // periods instead of a single selected month.
    public $phoneAllPeriods = false;

    public function updatedSelectAll($value)
    {
        if ($value) {
            $this->selectedInvoices = collect($this->taxInvoices)->pluck('id')->toArray();
        } else {
            $this->selectedInvoices = [];
        }
    }

    public function updatedSelectedInvoices()
    {
        $this->selectAll = count($this->selectedInvoices) === count($this->taxInvoices);
    }

    public function updatedPicFilter()
    {
        // Drop a client that the newly selected PIC(s) do not manage
        if (filled($this->clientFilter) && ! empty($this->picFilter)) {
            $picClabs = \App\Models\UserContractorAssignment::clabNosForUsers(
                array_map('intval', $this->picFilter)
            );

            $stillVisible = \App\Models\User::where('role', 'client')
                ->whereIn('contractor_clab_no', $picClabs)
                ->get()
                ->contains(fn ($u) => ($u->company_name ?: $u->name) === $this->clientFilter);

            if (! $stillVisible) {
                $this->clientFilter = '';
            }
        }

        $this->reportGenerated = false;
    }

    public function updatedReportType()
    {
        // Reset report when report type changes
        $this->reportGenerated = false;
        $this->initializeEmptyData();

        // The "All Periods" option only exists for the phone deduction report.
        // Leaving it selected for another report would give an invalid period,
        // so fall back to the last real month.
        if ($this->reportType !== 'phone_deduction' && $this->period === 'all') {
            $this->phoneAllPeriods = false;
            $this->period = \Carbon\Carbon::create($this->selectedYear, $this->selectedMonth)->format('Y-m');
        }
    }

    public function mount()
    {
        // Set default to current month/year
        $this->selectedMonth = now()->month;
        $this->selectedYear = now()->year;

        // Generate available months (last 12 months)
        $this->generateAvailableMonths();

        // Initialize empty data
        $this->initializeEmptyData();
    }

    protected function initializeEmptyData()
    {
        $this->stats = [
            'total_paid' => 0,
            'pending_amount' => 0,
            'average_salary' => 0,
            'completed_payments' => 0,
            'pending_payments' => 0,
        ];

        $this->clientPayments = [];
        $this->topWorkers = [];
        $this->chartData = [
            'trend' => ['labels' => [], 'data' => []],
            'distribution' => ['labels' => [], 'data' => []],
        ];
        $this->taxInvoices = [];
        $this->selectedInvoices = [];
        $this->selectAll = false;
        $this->timesheetData = [];
        $this->otTransactionData = [];
        $this->paidPayrollData = [];
        $this->unpaidPayrollData = [];
        $this->phoneDeductionData = [];
    }

    protected function generateAvailableMonths()
    {
        $months = [];
        $startOfMonth = now()->startOfMonth();
        for ($i = 0; $i < 12; $i++) {
            $date = $startOfMonth->copy()->subMonths($i);
            $months[] = [
                'value' => $date->format('Y-m'),
                'label' => $date->format('F Y'),
                'month' => $date->month,
                'year' => $date->year,
            ];
        }
        $this->availableMonths = $months;
    }

    public function updatedSelectedMonth()
    {
        if ($this->reportGenerated) {
            $this->generateReport();
        }
    }

    public function updatedSelectedYear()
    {
        if ($this->reportGenerated) {
            $this->generateReport();
        }
    }

    public function filterByMonthYear($monthYear)
    {
        // "All Periods" (phone deduction report only): show the full history.
        if ($monthYear === 'all') {
            $this->phoneAllPeriods = true;

            if ($this->reportGenerated && $this->reportType === 'phone_deduction') {
                $this->loadPhoneDeductionData();
            }

            return;
        }

        $this->phoneAllPeriods = false;

        [$year, $month] = explode('-', $monthYear);
        $this->selectedYear = (int) $year;
        $this->selectedMonth = (int) $month;

        if ($this->reportGenerated) {
            $this->loadClientPayments();
            $this->loadTopWorkers();

            if ($this->reportType === 'phone_deduction') {
                $this->loadPhoneDeductionData();
            }
        }
    }

    /**
     * Resolve the selected client-name filter to the matching contractor CLAB number(s).
     * Returns null when no client filter is active (so callers can skip the constraint).
     */
    protected function filteredClabNos(): ?array
    {
        $clientClabs = null;

        if (filled($this->clientFilter)) {
            $clientClabs = \App\Models\User::where('role', 'client')
                ->get()
                ->filter(fn ($u) => ($u->company_name ?: $u->name) === $this->clientFilter)
                ->pluck('contractor_clab_no')
                ->filter()
                ->values()
                ->all();
        }

        // Contractors managed by the selected PIC(s)
        $picClabs = null;

        if (! empty($this->picFilter)) {
            $picClabs = \App\Models\UserContractorAssignment::clabNosForUsers(
                array_map('intval', $this->picFilter)
            );
        }

        if ($clientClabs === null) {
            return $picClabs;
        }

        if ($picClabs === null) {
            return $clientClabs;
        }

        // Both filters set: only contractors that satisfy each of them
        return array_values(array_intersect($clientClabs, $picClabs));
    }

    protected function loadStats()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;
        $clabs = $this->filteredClabNos();

        // Total paid for selected month
        $totalPaid = PayrollPayment::where('status', 'completed')
            ->whereYear('completed_at', $selectedYear)
            ->whereMonth('completed_at', $selectedMonth)
            ->when($clabs, fn ($q) => $q->whereHas('payrollSubmission', fn ($s) => $s->whereIn('contractor_clab_no', $clabs)))
            ->sum('amount');

        // Pending amount for selected month
        $pendingAmount = PayrollSubmission::whereIn('status', ['pending_payment', 'overdue'])
            ->where('year', $selectedYear)
            ->where('month', $selectedMonth)
            ->when($clabs, fn ($q) => $q->whereIn('contractor_clab_no', $clabs))
            ->sum('total_with_penalty');

        // Average salary (from all paid submissions)
        $totalWorkers = PayrollWorker::whereHas('submission', function ($query) use ($selectedYear, $selectedMonth, $clabs) {
            $query->where('year', $selectedYear)
                ->where('month', $selectedMonth)
                ->when($clabs, fn ($s) => $s->whereIn('contractor_clab_no', $clabs));
        })->count();

        $averageSalary = $totalWorkers > 0
            ? PayrollWorker::whereHas('submission', function ($query) use ($selectedYear, $selectedMonth, $clabs) {
                $query->where('year', $selectedYear)
                    ->where('month', $selectedMonth)
                    ->when($clabs, fn ($s) => $s->whereIn('contractor_clab_no', $clabs));
            })->avg('net_salary')
            : 0;

        // Completed and pending payments for selected month
        $completedPayments = PayrollPayment::where('status', 'completed')
            ->whereYear('completed_at', $selectedYear)
            ->whereMonth('completed_at', $selectedMonth)
            ->when($clabs, fn ($q) => $q->whereHas('payrollSubmission', fn ($s) => $s->whereIn('contractor_clab_no', $clabs)))
            ->count();

        $pendingPayments = PayrollSubmission::whereIn('status', ['pending_payment', 'overdue'])
            ->where('year', $selectedYear)
            ->where('month', $selectedMonth)
            ->when($clabs, fn ($q) => $q->whereIn('contractor_clab_no', $clabs))
            ->count();

        $this->stats = [
            'total_paid' => $totalPaid,
            'pending_amount' => $pendingAmount,
            'average_salary' => round($averageSalary, 2),
            'completed_payments' => $completedPayments,
            'pending_payments' => $pendingPayments,
        ];
    }

    protected function loadClientPayments()
    {
        // Use selected month/year or default to current
        $currentMonth = $this->selectedMonth ?? now()->month;
        $currentYear = $this->selectedYear ?? now()->year;

        // Get all submissions for selected month/year grouped by contractor
        $clabs = $this->filteredClabNos();
        $submissions = PayrollSubmission::where('month', $currentMonth)
            ->where('year', $currentYear)
            ->when($clabs, fn ($q) => $q->whereIn('contractor_clab_no', $clabs))
            ->with(['workers', 'user'])
            ->get()
            ->groupBy('contractor_clab_no');

        $clientPayments = [];

        foreach ($submissions as $clabNo => $contractorSubmissions) {
            $firstSubmission = $contractorSubmissions->first();
            $clientName = $firstSubmission->user
                ? ($firstSubmission->user->company_name ?? $firstSubmission->user->name)
                : 'Contractor '.$clabNo;

            // Aggregate data across all submissions for this contractor
            $totalWorkers = $contractorSubmissions->sum(function ($submission) {
                return $submission->workers->count();
            });

            $totalBasicSalary = $contractorSubmissions->sum(function ($submission) {
                return $submission->workers->sum('basic_salary');
            });

            $totalOvertime = $contractorSubmissions->sum(function ($submission) {
                return $submission->workers->sum(function ($worker) {
                    return $worker->ot_normal_pay + $worker->ot_rest_pay + $worker->ot_public_pay;
                });
            });

            $totalAllowances = $contractorSubmissions->sum(function ($submission) {
                return $submission->workers->sum('allowance');
            });

            $totalDeductions = $contractorSubmissions->sum(function ($submission) {
                return $submission->workers->sum(function ($worker) {
                    return $worker->epf_employee + $worker->socso_employee + $worker->other_deductions;
                });
            });

            $totalAmount = $contractorSubmissions->sum(function ($submission) {
                return ($submission->admin_final_amount ?? 0) + ($submission->total_with_penalty ?? 0);
            });

            // Determine status based on submissions
            $paidCount = $contractorSubmissions->filter(function ($submission) {
                return $submission->status === 'paid';
            })->count();

            $pendingCount = $contractorSubmissions->filter(function ($submission) {
                return in_array($submission->status, ['pending_payment', 'overdue', 'pending_review', 'submitted']);
            })->count();

            $totalSubmissions = $contractorSubmissions->count();

            if ($paidCount === $totalSubmissions) {
                $status = 'Paid';
            } elseif ($paidCount > 0 && $pendingCount > 0) {
                $status = 'Partially Paid';
            } else {
                $status = 'Pending';
            }

            $clientPayments[] = [
                'client' => $clientName,
                'workers' => $totalWorkers,
                'basic_salary' => round($totalBasicSalary, 2),
                'overtime' => round($totalOvertime, 2),
                'allowances' => round($totalAllowances, 2),
                'deductions' => round($totalDeductions, 2),
                'total' => round($totalAmount, 2),
                'status' => $status,
            ];
        }

        // Sort by total amount descending
        usort($clientPayments, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });

        $this->clientPayments = $clientPayments;
    }

    protected function loadTopWorkers()
    {
        // Use selected month/year or default to current
        $currentMonth = $this->selectedMonth ?? now()->month;
        $currentYear = $this->selectedYear ?? now()->year;

        // Get top 5 workers by total salary (including overtime) for selected month
        $clabs = $this->filteredClabNos();
        $topWorkers = PayrollWorker::whereHas('payrollSubmission', function ($query) use ($currentMonth, $currentYear, $clabs) {
            $query->where('month', $currentMonth)
                ->where('year', $currentYear)
                ->when($clabs, fn ($s) => $s->whereIn('contractor_clab_no', $clabs));
        })
            ->with(['payrollSubmission.user', 'worker'])
            ->get()
            ->map(function ($worker) {
                $totalEarned = $worker->gross_salary;

                return [
                    'worker_id' => $worker->worker_id,
                    'name' => $worker->worker_name ?? ($worker->worker ? $worker->worker->wkr_name : 'Worker '.$worker->worker_id),
                    'position' => 'General Worker',
                    'client' => $worker->payrollSubmission && $worker->payrollSubmission->user
                        ? ($worker->payrollSubmission->user->company_name ?? $worker->payrollSubmission->user->name)
                        : 'N/A',
                    'earned' => round($totalEarned, 2),
                ];
            })
            ->sortByDesc('earned')
            ->take(5)
            ->values();

        // Add rank
        $this->topWorkers = $topWorkers->map(function ($worker, $index) {
            $worker['rank'] = $index + 1;

            return $worker;
        })->toArray();
    }

    protected function loadChartData()
    {
        // Monthly trend: Get last 6 months of payment data
        $trendLabels = [];
        $trendData = [];

        $clabs = $this->filteredClabNos();
        $startOfMonth = now()->startOfMonth();
        for ($i = 5; $i >= 0; $i--) {
            $date = $startOfMonth->copy()->subMonths($i);
            $month = $date->month;
            $year = $date->year;

            $trendLabels[] = $date->format('M');

            $total = PayrollSubmission::where('month', $month)
                ->where('year', $year)
                ->when($clabs, fn ($q) => $q->whereIn('contractor_clab_no', $clabs))
                ->sum('total_with_penalty');

            $trendData[] = round($total, 2);
        }

        // Client distribution: Get current month data grouped by client
        $currentMonth = now()->month;
        $currentYear = now()->year;

        $distributionLabels = [];
        $distributionData = [];

        foreach ($this->clientPayments as $client) {
            $distributionLabels[] = $client['client'];
            $distributionData[] = $client['total'];
        }

        $this->chartData = [
            'trend' => [
                'labels' => $trendLabels,
                'data' => $trendData,
            ],
            'distribution' => [
                'labels' => $distributionLabels,
                'data' => $distributionData,
            ],
        ];
    }

    public function generateReport()
    {
        // Reset all data before loading
        $this->initializeEmptyData();

        // Load data based on report type
        switch ($this->reportType) {
            case 'payment':
                $this->loadStats();
                $this->loadChartData();
                break;
            case 'worker':
                $this->loadTopWorkers();
                break;
            case 'client':
                $this->loadClientPayments();
                break;
            case 'tax':
                $this->loadTaxInvoices();
                break;
            case 'timesheet':
                $this->loadTimesheetData();
                break;
            case 'ot_transaction':
                $this->loadOTTransactionData();
                break;
            case 'paid_payroll':
                $this->loadPaidPayrollData();
                break;
            case 'unpaid_payroll':
                $this->loadUnpaidPayrollData();
                break;
            case 'phone_deduction':
                $this->loadPhoneDeductionData();
                break;
            default: // All Reports
                $this->loadStats();
                $this->loadClientPayments();
                $this->loadTopWorkers();
                $this->loadChartData();
                break;
        }

        $this->reportGenerated = true;

        Flux::toast(variant: 'success', text: 'Report generated successfully!');
    }

    public function exportClientPayments()
    {
        if (empty($this->clientPayments)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate a report first.');

            return;
        }

        $filename = 'client_payment_summary_'.\Carbon\Carbon::create($this->selectedYear, $this->selectedMonth)->format('Y_m').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ];

        $callback = function () {
            $file = fopen('php://output', 'w');

            // Add BOM for Excel UTF-8 support
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            // Headers
            fputcsv($file, [
                'Client Name',
                'Total Workers',
                'Basic Salary (RM)',
                'Overtime (RM)',
                'Allowances (RM)',
                'Deductions (RM)',
                'Total Amount (RM)',
                'Status',
            ]);

            // Data rows
            foreach ($this->clientPayments as $client) {
                fputcsv($file, [
                    $client['client'],
                    $client['workers'],
                    number_format($client['basic_salary'], 2, '.', ''),
                    number_format($client['overtime'], 2, '.', ''),
                    number_format($client['allowances'], 2, '.', ''),
                    number_format($client['deductions'], 2, '.', ''),
                    number_format($client['total'], 2, '.', ''),
                    $client['status'],
                ]);
            }

            // Totals row
            fputcsv($file, [
                'TOTAL',
                collect($this->clientPayments)->sum('workers'),
                number_format(collect($this->clientPayments)->sum('basic_salary'), 2, '.', ''),
                number_format(collect($this->clientPayments)->sum('overtime'), 2, '.', ''),
                number_format(collect($this->clientPayments)->sum('allowances'), 2, '.', ''),
                number_format(collect($this->clientPayments)->sum('deductions'), 2, '.', ''),
                number_format(collect($this->clientPayments)->sum('total'), 2, '.', ''),
                '',
            ]);

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportPaymentSummary()
    {
        if (! $this->reportGenerated) {
            Flux::toast(
                variant: 'warning',
                heading: 'No data to export',
                text: 'Please generate a report first.'
            );

            return;
        }

        // Generate filename with current date
        $period = \Carbon\Carbon::create($this->selectedYear, $this->selectedMonth)->format('Y_m');
        $filename = 'payment_summary_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        // Return Excel download
        return Excel::download(
            new PaymentSummaryExport(
                $this->stats,
                $this->clientPayments,
                $this->topWorkers,
                $this->chartData,
                $this->selectedMonth,
                $this->selectedYear
            ),
            $filename
        );
    }

    public function exportAllReports()
    {
        if (! $this->reportGenerated) {
            Flux::toast(
                variant: 'warning',
                heading: 'No data to export',
                text: 'Please generate a report first.'
            );

            return;
        }

        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Count submissions first
        $submissionCount = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->count();

        // Check if there are submissions to export
        if ($submissionCount === 0) {
            Flux::toast(
                variant: 'warning',
                heading: 'No data to export',
                text: 'No payroll submissions found for the selected period.'
            );

            return;
        }

        // Increase memory limit and execution time for large exports
        ini_set('memory_limit', '512M');
        set_time_limit(300); // 5 minutes

        // Get all submissions for selected period with optimized loading
        $submissions = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->with([
                'user',
                'payment',
                'workers',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        // Prepare filter information for export
        $filters = [
            'period' => \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('F Y'),
            'contractor' => $this->clientFilter ?? null,
        ];

        // Generate filename with period
        $period = \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('Y_m');
        $filename = 'payroll_submissions_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        // Return Excel download with memory optimization
        return Excel::download(new PayrollSubmissionsExport($submissions, $filters), $filename);
    }

    protected function loadTaxInvoices()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get paid submissions with tax invoices for the selected period
        $invoices = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->where('status', 'paid')
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->with(['user', 'payment', 'workers'])
            ->orderBy('created_at', 'desc')
            ->get();

        $this->taxInvoices = $invoices->map(function ($invoice) {
            // Generate tax invoice number if not exists
            if (! $invoice->hasTaxInvoice()) {
                $invoice->generateTaxInvoiceNumber();
                $invoice->refresh();
            }

            return [
                'id' => $invoice->id,
                'tax_invoice_number' => $invoice->tax_invoice_number,
                'contractor' => $invoice->user ? ($invoice->user->company_name ?? $invoice->user->name) : 'N/A',
                'contractor_clab_no' => $invoice->contractor_clab_no,
                'total_amount' => $invoice->total_with_penalty + ($invoice->admin_final_amount ?? 0),
                'paid_date' => $invoice->payment ? $invoice->payment->completed_at : null,
                'total_workers' => $invoice->workers->count(),
                'month_year' => $invoice->month_year,
            ];
        })->toArray();
    }

    public function downloadAllReceipts()
    {
        if (empty($this->taxInvoices)) {
            Flux::toast(variant: 'error', text: 'No receipts to download. Please generate the report first.');

            return;
        }

        $this->downloadReceipts(collect($this->taxInvoices)->pluck('id')->toArray());
    }

    public function downloadSelectedReceipts()
    {
        if (empty($this->selectedInvoices)) {
            Flux::toast(variant: 'warning', text: 'Please select at least one receipt to download.');

            return;
        }

        $this->downloadReceipts($this->selectedInvoices);
    }

    protected function downloadReceipts($invoiceIds)
    {
        // Set loading state
        $this->downloadingReceipts = true;
        $this->downloadCount = count($invoiceIds);

        // Redirect to controller route with invoice IDs as form data
        $this->dispatch('download-receipts', [
            'invoices' => $invoiceIds,
            'month' => $this->selectedMonth,
            'year' => $this->selectedYear,
        ]);
    }

    /**
     * Map of inactive worker IDs grouped by contractor CLAB number.
     * A worker marked inactive for a contractor is excluded from that
     * contractor's timesheet rows (both the on-screen report and the export).
     *
     * @param  array<int, string>  $clabNos
     * @return array<string, array<int, string>>
     */
    protected function inactiveWorkerIdsByContractor(array $clabNos): array
    {
        return \App\Models\InactiveWorker::whereIn('contractor_clab_no', $clabNos)
            ->get(['worker_id', 'contractor_clab_no'])
            ->groupBy('contractor_clab_no')
            ->map(fn ($rows) => $rows->pluck('worker_id')->all())
            ->toArray();
    }

    /**
     * Workers left out of each contractor's timesheet rows for the month:
     * those marked inactive there, and those paused from that payroll month by
     * admin (Payroll Exception). The payroll leaves both out, so the report
     * (on screen and the export) must too.
     *
     * @param  array<int, string>  $clabNos
     * @return array<string, array<int, string>>
     */
    protected function timesheetExcludedWorkerIds(array $clabNos, int $month, int $year): array
    {
        $excluded = $this->inactiveWorkerIdsByContractor($clabNos);

        \App\Models\PayrollException::where('month', $month)
            ->where('year', $year)
            ->whereIn('contractor_clab_no', $clabNos)
            ->get(['worker_id', 'contractor_clab_no'])
            ->each(function ($exception) use (&$excluded) {
                $excluded[$exception->contractor_clab_no][] = $exception->worker_id;
            });

        return $excluded;
    }

    /**
     * Active contract workers for the timesheet and phone deduction reports,
     * ONE row per worker per contractor.
     *
     * A contract renewal is a new contract row, and the old row stays active
     * until its end date passes, so a renewed worker has two active rows for a
     * while (sometimes the other system also holds two contracts for the same
     * worker). Listing rows instead of workers showed them twice.
     *
     * @param  array<int, string>|null  $clabs  Contractor filter (null = all)
     */
    protected function activeContractWorkersForReport(?array $clabs): \Illuminate\Support\Collection
    {
        return \App\Models\ContractWorker::active()
            ->when($clabs, fn ($q) => $q->whereIn('con_ctr_clab_no', $clabs))
            ->with(['worker', 'contractor'])
            ->orderBy('con_ctr_clab_no')
            ->orderBy('con_start', 'desc')
            ->get()
            ->unique(fn ($contract) => $contract->con_ctr_clab_no.'|'.$contract->con_wkr_id)
            ->values();
    }

    /**
     * Ringgit value of a worker's No-Pay Leave for the timesheet report.
     *
     * Once payroll is submitted, the payroll worker's own NPL transactions are
     * the source of truth (same figure as PayrollWorker::total_npl, which is
     * what is deducted from net salary). Before submission, the client's OT
     * entry transactions are valued the same way.
     */
    protected function timesheetNplAmount($payrollWorker, $otEntry, float $salary): float
    {
        if ($payrollWorker) {
            $transactions = $payrollWorker->transactions;
            $salary = (float) $payrollWorker->basic_salary;
        } else {
            $transactions = $otEntry ? $otEntry->transactions : collect();
        }

        return round(
            $transactions->where('type', 'npl')->sum(fn ($transaction) => $transaction->nplAmount($salary)),
            2
        );
    }

    protected function loadTimesheetData()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all contractors with active workers from ContractWorker
        $clabs = $this->filteredClabNos();
        $allContractWorkers = $this->activeContractWorkersForReport($clabs);

        if ($allContractWorkers->isEmpty()) {
            $this->timesheetData = [];

            return;
        }

        // Get unique contractor CLAB numbers
        $allClabNos = $allContractWorkers->pluck('con_ctr_clab_no')->unique()->toArray();

        // Inactive and payroll-excepted workers (per contractor) are excluded from the report
        $excludedByContractor = $this->timesheetExcludedWorkerIds($allClabNos, (int) $selectedMonth, (int) $selectedYear);

        // Get all payroll submissions for the period (to check who submitted)
        $submissions = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->with(['user', 'workers.transactions.nplDetails'])
            ->get()
            ->keyBy('contractor_clab_no');

        $submittedClabNos = $submissions->keys()->toArray();

        // Get contractor users for contractor info
        $contractors = \App\Models\User::whereIn('contractor_clab_no', $allClabNos)
            ->get()
            ->keyBy('contractor_clab_no');

        // Get OT entries with transactions for this submission period
        $otEntries = MonthlyOTEntry::with('transactions.nplDetails')
            ->where('submission_month', $selectedMonth)
            ->where('submission_year', $selectedYear)
            ->whereIn('contractor_clab_no', $allClabNos)
            ->whereIn('status', ['draft', 'submitted', 'locked'])
            ->get()
            ->groupBy(function ($entry) {
                return $entry->contractor_clab_no.'_'.$entry->worker_id;
            });

        // Get all active deduction templates
        $deductionTemplates = \App\Models\DeductionTemplate::active()
            ->orderBy('name')
            ->get();

        // Get contractor deductions (for contractor-level deductions)
        $contractorConfigs = \App\Models\ContractorConfiguration::whereIn('contractor_clab_no', $allClabNos)
            ->with('deductions')
            ->get()
            ->keyBy('contractor_clab_no');

        // Get all worker IDs
        $allWorkerIds = $allContractWorkers->pluck('con_wkr_id')->unique()->toArray();

        // Get worker deductions (for worker-level deductions)
        $workerDeductions = \App\Models\WorkerDeduction::whereIn('worker_id', $allWorkerIds)
            ->with('deductionTemplate')
            ->get()
            ->groupBy('worker_id');

        // Get worker emails from worker_db
        $workerEmails = \App\Models\Worker::whereIn('wkr_id', $allWorkerIds)
            ->pluck('wkr_email', 'wkr_id');

        // Get payroll period counts for workers (for period-based deductions)
        $workerDeductionService = app(\App\Services\WorkerDeductionService::class);
        $workerPeriodCounts = [];

        // Build timesheet data
        $timesheetData = [];

        // Group contract workers by contractor
        $workersByContractor = $allContractWorkers->groupBy('con_ctr_clab_no');

        foreach ($workersByContractor as $clabNo => $contractWorkers) {
            $contractor = $contractors[$clabNo] ?? null;
            $submission = $submissions[$clabNo] ?? null;
            $isSubmitted = $submission !== null;

            $contractorConfig = $contractorConfigs[$clabNo] ?? null;
            $contractorDeductionIds = $contractorConfig
                ? $contractorConfig->deductions->pluck('id')->toArray()
                : [];

            // Get PayrollWorker data if submitted (keyed by worker_id)
            $payrollWorkers = $isSubmitted
                ? $submission->workers->keyBy('worker_id')
                : collect();

            // Get period counts for this contractor's workers
            $contractorWorkerIds = $contractWorkers->pluck('con_wkr_id')->toArray();
            if (! isset($workerPeriodCounts[$clabNo])) {
                $workerPeriodCounts[$clabNo] = $workerDeductionService->getPeriodNumbersForMonth(
                    $contractorWorkerIds,
                    $clabNo,
                    $selectedYear,
                    $selectedMonth
                );
            }

            foreach ($contractWorkers as $contractWorker) {
                $worker = $contractWorker->worker;
                if (! $worker) {
                    continue;
                }

                $workerId = $worker->wkr_id;

                // Skip workers marked inactive for this contractor, or excepted from this payroll month
                if (in_array($workerId, $excludedByContractor[$clabNo] ?? [])) {
                    continue;
                }

                // Get data from PayrollWorker if submitted, otherwise from Worker model
                $payrollWorker = $payrollWorkers[$workerId] ?? null;

                // Get OT entry for this worker
                $otKey = $clabNo.'_'.$workerId;
                $otEntry = isset($otEntries[$otKey]) ? $otEntries[$otKey]->first() : null;

                // Get all transaction types from OT entry transactions
                $allowance = 0;
                $backpay = 0;
                $advanceSalary = 0;
                $clientDeduction = 0;
                $npl = 0;
                // NPL is recorded in days; this carries the months the leave
                // was actually taken (the ringgit value is worked out below).
                $nplMonths = [];
                $accommodation = 0;
                $medicalClaim = 0;

                // Use PayrollWorker data if submitted, otherwise Worker data
                $salary = $payrollWorker ? $payrollWorker->basic_salary : $worker->wkr_salary;

                if ($otEntry) {
                    foreach ($otEntry->transactions as $transaction) {
                        if ($transaction->type === 'allowance') {
                            $allowance += $transaction->amount;
                        } elseif ($transaction->type === 'backpay') {
                            $backpay += $transaction->amount;
                        } elseif ($transaction->type === 'advance_payment') {
                            $advanceSalary += $transaction->amount;
                        } elseif ($transaction->type === 'deduction') {
                            $clientDeduction += $transaction->amount;
                        } elseif ($transaction->type === 'npl') {
                            $npl += $transaction->amount;
                            foreach ($transaction->nplDetails as $detail) {
                                $nplMonths[] = $detail->short_month_label;
                            }
                        } elseif ($transaction->type === 'accommodation') {
                            $accommodation += $transaction->amount;
                        } elseif ($transaction->type === 'medical_claim') {
                            $medicalClaim += $transaction->amount;
                        }
                    }
                }

                $nplAmount = $this->timesheetNplAmount($payrollWorker, $otEntry, (float) $salary);

                // Get admin template deductions for this worker
                $workerDeductionsList = $workerDeductions[$workerId] ?? collect();
                $currentPeriod = $workerPeriodCounts[$clabNo][$workerId] ?? 0;

                $templateDeductions = [];
                foreach ($deductionTemplates as $template) {
                    $hasDeduction = false;

                    if ($template->type === 'contractor') {
                        $hasDeduction = in_array($template->id, $contractorDeductionIds);
                        if ($hasDeduction && ! empty($template->apply_periods)) {
                            $hasDeduction = $template->shouldApplyInPeriod($currentPeriod);
                        }
                    } else {
                        $hasDeduction = $workerDeductionsList->contains(function ($deduction) use ($template) {
                            return $deduction->deduction_template_id === $template->id;
                        });
                        if ($hasDeduction && ! empty($template->apply_periods)) {
                            $hasDeduction = $template->shouldApplyInPeriod($currentPeriod);
                        }
                    }

                    if ($hasDeduction) {
                        $templateDeductions[] = [
                            'name' => $template->name,
                            'amount' => $template->amount,
                        ];
                    }
                }

                $otNormal = $payrollWorker ? $payrollWorker->ot_normal_hours : ($otEntry ? $otEntry->ot_normal_hours : 0);
                $otRest = $payrollWorker ? $payrollWorker->ot_rest_hours : ($otEntry ? $otEntry->ot_rest_hours : 0);
                $otPublic = $payrollWorker ? $payrollWorker->ot_public_hours : ($otEntry ? $otEntry->ot_public_hours : 0);

                // Remarks: 'Submit' if contractor has submitted timesheet, 'Not Submit' otherwise
                $remarks = $isSubmitted ? 'Submit' : 'Not Submit';

                $timesheetData[] = [
                    'worker_id' => $workerId,
                    'worker_email' => $workerEmails[$workerId] ?? '',
                    'worker_name' => $payrollWorker ? $payrollWorker->worker_name : $worker->wkr_name,
                    'contractor_name' => $contractor ? $contractor->name : 'Unknown',
                    'contractor_state' => $contractor->state ?? '',
                    'salary' => $salary,
                    'allowance' => $allowance,
                    'backpay' => $backpay,
                    'advance_salary' => $advanceSalary,
                    'client_deduction' => $clientDeduction,
                    'npl' => $npl,
                    'npl_amount' => $nplAmount,
                    'npl_months' => array_values(array_unique($nplMonths)),
                    'accommodation' => $accommodation,
                    'medical_claim' => $medicalClaim,
                    'template_deductions' => $templateDeductions,
                    'ot_normal' => $otNormal,
                    'ot_rest' => $otRest,
                    'ot_public' => $otPublic,
                    'ot_total' => $otNormal + $otRest + $otPublic,
                    'status' => $isSubmitted ? $submission->status : '-',
                    'remarks' => $remarks,
                ];
            }
        }

        // Sort by contractor name then worker name
        usort($timesheetData, function ($a, $b) {
            $contractorCompare = strcmp($a['contractor_name'], $b['contractor_name']);
            if ($contractorCompare !== 0) {
                return $contractorCompare;
            }

            return strcmp($a['worker_name'], $b['worker_name']);
        });

        $this->timesheetData = $timesheetData;
    }

    /**
     * Phone Topup deduction report for workers under contractors that have the
     * (contractor-level) phone deduction enabled.
     *
     * Two modes:
     *  - Single month (default): a roster of every eligible worker with their
     *    payroll period for the selected month and whether it is charged that
     *    month (period matches a target period).
     *  - All periods ($phoneAllPeriods): the full history â€” one row per month
     *    where the deduction was actually charged across the worker's payroll
     *    record.
     */
    protected function loadPhoneDeductionData()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;
        $allPeriods = $this->phoneAllPeriods;

        // Active phone deduction template(s) â€” the contractor-level "Phone Topup"
        $phoneTemplates = \App\Models\DeductionTemplate::active()
            ->where('name', 'like', '%phone%')
            ->get();

        if ($phoneTemplates->isEmpty()) {
            $this->phoneDeductionData = [];

            return;
        }

        // Active contract workers (optionally client-filtered)
        $clabs = $this->filteredClabNos();
        $allContractWorkers = $this->activeContractWorkersForReport($clabs);

        if ($allContractWorkers->isEmpty()) {
            $this->phoneDeductionData = [];

            return;
        }

        $allClabNos = $allContractWorkers->pluck('con_ctr_clab_no')->unique()->toArray();

        // Inactive workers (per contractor) are excluded
        $inactiveByContractor = $this->inactiveWorkerIdsByContractor($allClabNos);

        // Contractor info (name) keyed by CLAB
        $contractors = \App\Models\User::whereIn('contractor_clab_no', $allClabNos)
            ->get()
            ->keyBy('contractor_clab_no');

        // Contractor-level deduction assignments (which contractors enabled the phone template)
        $contractorConfigs = \App\Models\ContractorConfiguration::whereIn('contractor_clab_no', $allClabNos)
            ->with('deductions')
            ->get()
            ->keyBy('contractor_clab_no');

        $workerDeductionService = app(\App\Services\WorkerDeductionService::class);

        $rows = [];
        $workersByContractor = $allContractWorkers->groupBy('con_ctr_clab_no');

        foreach ($workersByContractor as $clabNo => $contractWorkers) {
            $contractorConfig = $contractorConfigs[$clabNo] ?? null;
            $contractorDeductionIds = $contractorConfig
                ? $contractorConfig->deductions->pluck('id')->toArray()
                : [];

            // Phone templates this contractor actually has enabled
            $enabledPhoneTemplates = $phoneTemplates->whereIn('id', $contractorDeductionIds);
            if ($enabledPhoneTemplates->isEmpty()) {
                continue; // contractor has no phone deduction
            }

            $contractor = $contractors[$clabNo] ?? null;
            $contractorWorkerIds = $contractWorkers->pluck('con_wkr_id')->toArray();

            // Period data for this contractor's workers:
            //  - all periods: the full ordered payroll-month history per worker
            //  - single month: the period number for the selected month
            $monthsByWorker = $allPeriods
                ? $workerDeductionService->getWorkerPayrollMonths($contractorWorkerIds, $clabNo)
                : [];
            $periods = $allPeriods
                ? []
                : $workerDeductionService->getPeriodNumbersForMonth($contractorWorkerIds, $clabNo, $selectedYear, $selectedMonth);

            foreach ($contractWorkers as $contractWorker) {
                $worker = $contractWorker->worker;
                if (! $worker) {
                    continue;
                }

                $workerId = $worker->wkr_id;

                if (in_array($workerId, $inactiveByContractor[$clabNo] ?? [])) {
                    continue;
                }

                foreach ($enabledPhoneTemplates as $template) {
                    $baseRow = [
                        'worker_id' => $workerId,
                        'worker_name' => $worker->wkr_name,
                        'passport' => $worker->wkr_passno ?? '',
                        'contractor_name' => $contractor->name ?? 'Unknown',
                        'contractor_clab_no' => $clabNo,
                        'deduction_name' => $template->name,
                        'amount' => (float) $template->amount,
                        'target_periods' => $template->apply_periods ?? [],
                    ];

                    if ($allPeriods) {
                        // One row per month where this deduction was actually charged.
                        foreach (($monthsByWorker[$workerId] ?? []) as $index => $ym) {
                            $period = $index + 1;
                            $monthOk = empty($template->apply_months) || $template->shouldApplyInMonth($ym['month']);

                            if ($monthOk && $template->shouldApplyInPeriod($period)) {
                                $rows[] = $baseRow + [
                                    'period' => $period,
                                    'period_year' => $ym['year'],
                                    'period_month' => $ym['month'],
                                    'charged' => true,
                                ];
                            }
                        }
                    } else {
                        $currentPeriod = $periods[$workerId] ?? 1;
                        $monthOk = empty($template->apply_months) || $template->shouldApplyInMonth($selectedMonth);
                        $charged = $monthOk && $template->shouldApplyInPeriod($currentPeriod);

                        $rows[] = $baseRow + [
                            'period' => $currentPeriod,
                            'period_year' => $selectedYear,
                            'period_month' => $selectedMonth,
                            'charged' => $charged,
                        ];
                    }
                }
            }
        }

        // Sort: charged first (single-month view), then contractor, worker, month
        usort($rows, function ($a, $b) {
            if ($a['charged'] !== $b['charged']) {
                return ($b['charged'] ? 1 : 0) <=> ($a['charged'] ? 1 : 0);
            }
            $contractorCompare = strcmp($a['contractor_name'], $b['contractor_name']);
            if ($contractorCompare !== 0) {
                return $contractorCompare;
            }
            $nameCompare = strcmp($a['worker_name'], $b['worker_name']);
            if ($nameCompare !== 0) {
                return $nameCompare;
            }

            return ($a['period_year'] * 100 + $a['period_month']) <=> ($b['period_year'] * 100 + $b['period_month']);
        });

        $this->phoneDeductionData = $rows;
    }

    public function exportPhoneDeductionReport()
    {
        if (empty($this->phoneDeductionData)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate the Phone Deduction Report first.');

            return;
        }

        $filename = 'phone_deduction_'.\Carbon\Carbon::create($this->selectedYear, $this->selectedMonth)->format('Y_m').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ];

        $callback = function () {
            $file = fopen('php://output', 'w');

            // BOM for Excel UTF-8 support
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($file, [
                'Worker ID',
                'Name',
                'Passport',
                'Contractor',
                'Month',
                'Deduction',
                'Amount (RM)',
                'Payroll Period',
                'Target Periods',
                'Charged',
            ]);

            foreach ($this->phoneDeductionData as $row) {
                fputcsv($file, [
                    $row['worker_id'],
                    $row['worker_name'],
                    $row['passport'],
                    $row['contractor_name'],
                    \Carbon\Carbon::create($row['period_year'], $row['period_month'])->format('M Y'),
                    $row['deduction_name'],
                    number_format($row['amount'], 2, '.', ''),
                    $row['period'],
                    implode(', ', $row['target_periods']),
                    $row['charged'] ? 'Yes' : 'No',
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportTimesheetReport()
    {
        if (empty($this->timesheetData)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate the Timesheet Report first.');

            return;
        }

        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all contractors with active workers from ContractWorker
        $clabs = $this->filteredClabNos();
        $allContractWorkers = $this->activeContractWorkersForReport($clabs);

        // Get unique contractor CLAB numbers
        $allClabNos = $allContractWorkers->pluck('con_ctr_clab_no')->unique()->toArray();

        // Inactive and payroll-excepted workers (per contractor) are excluded from the export
        $excludedByContractor = $this->timesheetExcludedWorkerIds($allClabNos, (int) $selectedMonth, (int) $selectedYear);

        // Get all payroll submissions for the period (to check who submitted)
        $submissions = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->with(['user', 'workers.transactions.nplDetails'])
            ->get()
            ->keyBy('contractor_clab_no');

        // Get contractor users for contractor info
        $contractors = \App\Models\User::whereIn('contractor_clab_no', $allClabNos)
            ->get()
            ->keyBy('contractor_clab_no');

        // Get OT entries with transactions for this submission period
        $otEntries = MonthlyOTEntry::with('transactions.nplDetails')
            ->where('submission_month', $selectedMonth)
            ->where('submission_year', $selectedYear)
            ->whereIn('contractor_clab_no', $allClabNos)
            ->whereIn('status', ['draft', 'submitted', 'locked'])
            ->get()
            ->groupBy(function ($entry) {
                return $entry->contractor_clab_no.'_'.$entry->worker_id;
            });

        // Get all worker IDs
        $allWorkerIds = $allContractWorkers->pluck('con_wkr_id')->unique()->toArray();

        // Get worker emails from worker_db
        $workerEmails = \App\Models\Worker::whereIn('wkr_id', $allWorkerIds)
            ->pluck('wkr_email', 'wkr_id');

        // Get payroll period counts for workers (for period-based deductions)
        $workerDeductionService = app(\App\Services\WorkerDeductionService::class);
        $workerPeriodCounts = [];

        // Build entries collection for export with all required data
        $entries = collect();

        // Group contract workers by contractor
        $workersByContractor = $allContractWorkers->groupBy('con_ctr_clab_no');

        foreach ($workersByContractor as $clabNo => $contractWorkers) {
            $contractor = $contractors[$clabNo] ?? null;
            $submission = $submissions[$clabNo] ?? null;
            $isSubmitted = $submission !== null;

            // Get PayrollWorker data if submitted (keyed by worker_id)
            $payrollWorkers = $isSubmitted
                ? $submission->workers->keyBy('worker_id')
                : collect();

            // Get period counts for this contractor's workers
            $contractorWorkerIds = $contractWorkers->pluck('con_wkr_id')->toArray();
            if (! isset($workerPeriodCounts[$clabNo])) {
                $workerPeriodCounts[$clabNo] = $workerDeductionService->getPeriodNumbersForMonth(
                    $contractorWorkerIds,
                    $clabNo,
                    $selectedYear,
                    $selectedMonth
                );
            }

            foreach ($contractWorkers as $contractWorker) {
                $worker = $contractWorker->worker;
                if (! $worker) {
                    continue;
                }

                $workerId = $worker->wkr_id;

                // Skip workers marked inactive for this contractor, or excepted from this payroll month
                if (in_array($workerId, $excludedByContractor[$clabNo] ?? [])) {
                    continue;
                }

                $payrollWorker = $payrollWorkers[$workerId] ?? null;

                // Get OT entry for this worker
                $otKey = $clabNo.'_'.$workerId;
                $otEntry = isset($otEntries[$otKey]) ? $otEntries[$otKey]->first() : null;

                // Use PayrollWorker data if submitted, otherwise Worker data
                $salary = $payrollWorker ? $payrollWorker->basic_salary : $worker->wkr_salary;
                $otNormal = $payrollWorker ? $payrollWorker->ot_normal_hours : ($otEntry ? $otEntry->ot_normal_hours : 0);
                $otRest = $payrollWorker ? $payrollWorker->ot_rest_hours : ($otEntry ? $otEntry->ot_rest_hours : 0);
                $otPublic = $payrollWorker ? $payrollWorker->ot_public_hours : ($otEntry ? $otEntry->ot_public_hours : 0);

                // Remarks: 'Submit' if contractor has submitted timesheet, 'Not Submit' otherwise
                $remarks = $isSubmitted ? 'Submit' : 'Not Submit';

                // Create an object with all required properties for TimesheetExport
                $entry = (object) [
                    'worker_id' => $workerId,
                    'worker_email' => $workerEmails[$workerId] ?? '',
                    'worker_name' => $payrollWorker ? $payrollWorker->worker_name : $worker->wkr_name,
                    'worker_passport' => $worker->wkr_passno ?? '',
                    'contractor_clab_no' => $clabNo,
                    'contractor_name' => $contractor ? $contractor->name : 'Unknown',
                    'contractor_state' => $contractor->state ?? '',
                    'worker_salary' => $salary,
                    'period_count' => $workerPeriodCounts[$clabNo][$workerId] ?? 0,
                    'ot_normal_hours' => $otNormal,
                    'ot_rest_hours' => $otRest,
                    'ot_public_hours' => $otPublic,
                    'transactions' => $otEntry ? $otEntry->transactions : collect(),
                    'npl_amount' => $this->timesheetNplAmount($payrollWorker, $otEntry, (float) $salary),
                    'remarks' => $remarks,
                ];

                $entries->push($entry);
            }
        }

        // Sort by contractor name then worker name
        $entries = $entries->sortBy([
            ['contractor_name', 'asc'],
            ['worker_name', 'asc'],
        ])->values();

        $period = \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('Y_m');
        $filename = 'timesheet_report_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        return Excel::download(
            new TimesheetExport($entries, ['month' => $selectedMonth, 'year' => $selectedYear]),
            $filename
        );
    }

    protected function loadOTTransactionData()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all OT entries for the selected period (with their transactions)
        // This shows OT entries where entry_month/year matches the selected period
        // Include draft, submitted, and locked statuses
        $entries = MonthlyOTEntry::with('transactions.nplDetails')
            ->where('entry_month', $selectedMonth)
            ->where('entry_year', $selectedYear)
            ->whereIn('status', ['draft', 'submitted', 'locked'])
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->orderBy('contractor_clab_no')
            ->orderBy('worker_name')
            ->get();

        if ($entries->isEmpty()) {
            $this->otTransactionData = [];

            return;
        }

        // Get contractor information
        $clabNos = $entries->pluck('contractor_clab_no')->unique()->toArray();
        $contractors = \App\Models\User::whereIn('contractor_clab_no', $clabNos)
            ->get()
            ->keyBy('contractor_clab_no');

        // Get worker emails from worker_db
        $workerIds = $entries->pluck('worker_id')->unique()->toArray();
        $workerEmails = \App\Models\Worker::whereIn('wkr_id', $workerIds)
            ->pluck('wkr_email', 'wkr_id');

        // Get worker salary information from worker_db
        $workerSalaries = \App\Models\Worker::whereIn('wkr_id', $workerIds)
            ->pluck('wkr_salary', 'wkr_id');

        // Map entries with additional data
        $this->otTransactionData = $entries->map(function ($entry) use ($contractors, $workerEmails, $workerSalaries) {
            $contractor = $contractors[$entry->contractor_clab_no] ?? null;

            // Get all transaction types
            $allowance = 0;
            $backpay = 0;
            $advanceSalary = 0;
            $deduction = 0;
            $npl = 0;
            // NPL is recorded in days; these carry the ringgit value and the
            // months the leave was actually taken.
            $nplAmount = 0;
            $nplMonths = [];
            $accommodation = 0;
            $medicalClaim = 0;
            $entrySalary = (float) ($workerSalaries[$entry->worker_id] ?? 0);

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
                        $nplMonths[] = $detail->short_month_label;
                    }
                } elseif ($transaction->type === 'accommodation') {
                    $accommodation += $transaction->amount;
                } elseif ($transaction->type === 'medical_claim') {
                    $medicalClaim += $transaction->amount;
                }
            }

            return [
                'id' => $entry->id,
                'worker_id' => $entry->worker_id,
                'worker_email' => $workerEmails[$entry->worker_id] ?? '',
                'worker_name' => $entry->worker_name,
                'contractor_clab_no' => $entry->contractor_clab_no,
                'contractor_name' => $contractor ? $contractor->name : 'Unknown',
                'contractor_state' => $contractor->state ?? '',
                'salary' => $workerSalaries[$entry->worker_id] ?? '',
                'entry_month' => $entry->entry_month,
                'entry_year' => $entry->entry_year,
                'entry_period' => $entry->entry_period,
                'allowance' => $allowance,
                'backpay' => $backpay,
                'advance_salary' => $advanceSalary,
                'deduction' => $deduction,
                'npl' => $npl,
                'npl_amount' => $nplAmount,
                'npl_months' => array_values(array_unique($nplMonths)),
                'accommodation' => $accommodation,
                'medical_claim' => $medicalClaim,
                'ot_normal' => $entry->ot_normal_hours,
                'ot_rest' => $entry->ot_rest_hours,
                'ot_public' => $entry->ot_public_hours,
                'status' => $entry->status,
                'submitted_at' => $entry->submitted_at,
            ];
        })->toArray();
    }

    public function exportOTTransactionReport()
    {
        if (empty($this->otTransactionData)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate the OT & Transaction Report first.');

            return;
        }

        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all OT entries for the selected period (include draft, submitted, locked)
        $entries = MonthlyOTEntry::with('transactions.nplDetails')
            ->where('entry_month', $selectedMonth)
            ->where('entry_year', $selectedYear)
            ->whereIn('status', ['draft', 'submitted', 'locked'])
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->orderBy('contractor_clab_no')
            ->orderBy('worker_name')
            ->get();

        // Get contractor information
        $clabNos = $entries->pluck('contractor_clab_no')->unique()->toArray();
        $contractors = \App\Models\User::whereIn('contractor_clab_no', $clabNos)
            ->get()
            ->keyBy('contractor_clab_no');

        // Get worker emails and salaries from worker_db
        $workerIds = $entries->pluck('worker_id')->unique()->toArray();
        $workers = \App\Models\Worker::whereIn('wkr_id', $workerIds)
            ->get()
            ->keyBy('wkr_id');

        // Add contractor and worker info to entries
        $entries = $entries->map(function ($entry) use ($contractors, $workers) {
            $contractor = $contractors[$entry->contractor_clab_no] ?? null;
            $worker = $workers[$entry->worker_id] ?? null;

            $entry->contractor_name = $contractor ? $contractor->name : 'Unknown';
            $entry->contractor_state = $contractor->state ?? '';
            $entry->worker_email = $worker->wkr_email ?? '';
            $entry->worker_salary = $worker->wkr_salary ?? '';
            $entry->worker_passport = $worker->wkr_passno ?? '';

            return $entry;
        });

        $period = \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('Y_m');
        $filename = 'ot_transaction_report_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        return Excel::download(
            new OTTransactionExport($entries, ['month' => $selectedMonth, 'year' => $selectedYear]),
            $filename
        );
    }

    protected function loadPaidPayrollData()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all paid submissions for the selected period with workers
        $submissions = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->where('status', 'paid')
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->with(['user', 'workers', 'payment', 'payments'])
            ->orderBy('contractor_clab_no')
            ->get();

        if ($submissions->isEmpty()) {
            $this->paidPayrollData = [];

            return;
        }

        // Build paid payroll data grouped by contractor
        $this->paidPayrollData = $submissions->map(function ($submission) {
            $contractor = $submission->user;

            // Calculate totals
            $totalBasicSalary = $submission->workers->sum('basic_salary');
            $totalOTPay = $submission->workers->sum('total_ot_pay');
            $totalDeductions = $submission->workers->sum('total_deductions');
            $totalNetSalary = $submission->workers->sum('net_salary');

            return [
                'submission_id' => $submission->id,
                'contractor_clab_no' => $submission->contractor_clab_no,
                'contractor_name' => $contractor ? $contractor->name : 'Unknown',
                'contractor_email' => $contractor ? $contractor->email : '',
                'total_workers' => $submission->workers->count(),
                'total_basic_salary' => $totalBasicSalary,
                'total_ot_pay' => $totalOTPay,
                'total_deductions' => $totalDeductions,
                'total_net_salary' => $totalNetSalary,
                'admin_final_amount' => $submission->admin_final_amount ?? 0,
                'service_charge' => $submission->service_charge ?? 0,
                'sst' => $submission->sst ?? 0,
                'penalty' => $submission->penalty_amount ?? 0,
                'total_paid' => $submission->total_due ?? ($submission->admin_final_amount + $submission->service_charge + $submission->sst + ($submission->penalty_amount ?? 0)),
                'tax_invoice_number' => $submission->tax_invoice_number,
                'paid_at' => $submission->paid_at,
                'transaction_id' => $this->getTransactionId($submission),
                'workers' => $submission->workers->map(function ($worker) {
                    return [
                        'worker_id' => $worker->worker_id,
                        'worker_name' => $worker->worker_name,
                        'worker_passport' => $worker->worker_passport,
                        'basic_salary' => $worker->basic_salary,
                        'ot_normal_hours' => $worker->ot_normal_hours,
                        'ot_rest_hours' => $worker->ot_rest_hours,
                        'ot_public_hours' => $worker->ot_public_hours,
                        'total_ot_pay' => $worker->total_ot_pay,
                        'gross_salary' => $worker->gross_salary,
                        'total_deductions' => $worker->total_deductions,
                        'net_salary' => $worker->net_salary,
                    ];
                })->toArray(),
            ];
        })->toArray();
    }

    protected function getTransactionId($submission)
    {
        // First try to get from completed payment in payments collection
        if ($submission->payments && $submission->payments->count() > 0) {
            $completedPayment = $submission->payments->firstWhere('status', 'completed');
            if ($completedPayment && $completedPayment->transaction_id) {
                return $completedPayment->transaction_id;
            }
            // Fallback to billplz_bill_id if transaction_id is not set
            if ($completedPayment && $completedPayment->billplz_bill_id) {
                return $completedPayment->billplz_bill_id;
            }
        }

        // Fallback to single payment relationship
        if ($submission->payment) {
            if ($submission->payment->transaction_id) {
                return $submission->payment->transaction_id;
            }
            if ($submission->payment->billplz_bill_id) {
                return $submission->payment->billplz_bill_id;
            }
        }

        return null;
    }

    public function exportPaidPayrollReport()
    {
        if (empty($this->paidPayrollData)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate the Paid Payroll Report first.');

            return;
        }

        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        $period = \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('Y_m');
        $filename = 'paid_payroll_report_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        return Excel::download(
            new \App\Exports\PaidPayrollExport($this->paidPayrollData, ['month' => $selectedMonth, 'year' => $selectedYear]),
            $filename
        );
    }

    protected function loadUnpaidPayrollData()
    {
        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        // Get all unpaid submissions for the selected period (pending_payment, overdue, submitted, approved)
        $submissions = PayrollSubmission::where('month', $selectedMonth)
            ->where('year', $selectedYear)
            ->whereIn('status', ['submitted', 'approved', 'pending_payment', 'overdue'])
            ->when($this->filteredClabNos(), fn ($q, $clabs) => $q->whereIn('contractor_clab_no', $clabs))
            ->with(['user', 'workers'])
            ->orderBy('contractor_clab_no')
            ->get();

        if ($submissions->isEmpty()) {
            $this->unpaidPayrollData = [];

            return;
        }

        // Build unpaid payroll data grouped by contractor
        $this->unpaidPayrollData = $submissions->map(function ($submission) {
            $contractor = $submission->user;

            // Calculate totals
            $totalBasicSalary = $submission->workers->sum('basic_salary');
            $totalOTPay = $submission->workers->sum('total_ot_pay');
            $totalDeductions = $submission->workers->sum('total_deductions');
            $totalNetSalary = $submission->workers->sum('net_salary');

            return [
                'submission_id' => $submission->id,
                'contractor_clab_no' => $submission->contractor_clab_no,
                'contractor_name' => $contractor ? $contractor->name : 'Unknown',
                'contractor_email' => $contractor ? $contractor->email : '',
                'total_workers' => $submission->workers->count(),
                'total_basic_salary' => $totalBasicSalary,
                'total_ot_pay' => $totalOTPay,
                'total_deductions' => $totalDeductions,
                'total_net_salary' => $totalNetSalary,
                'admin_final_amount' => $submission->admin_final_amount ?? 0,
                'service_charge' => $submission->service_charge ?? 0,
                'sst' => $submission->sst ?? 0,
                'penalty' => $submission->penalty_amount ?? 0,
                'total_due' => $submission->total_due ?? ($submission->admin_final_amount + $submission->service_charge + $submission->sst + ($submission->penalty_amount ?? 0)),
                'status' => $submission->status,
                'payment_deadline' => $submission->payment_deadline,
                'submitted_at' => $submission->submitted_at,
                'workers' => $submission->workers->map(function ($worker) {
                    return [
                        'worker_id' => $worker->worker_id,
                        'worker_name' => $worker->worker_name,
                        'worker_passport' => $worker->worker_passport,
                        'basic_salary' => $worker->basic_salary,
                        'ot_normal_hours' => $worker->ot_normal_hours,
                        'ot_rest_hours' => $worker->ot_rest_hours,
                        'ot_public_hours' => $worker->ot_public_hours,
                        'total_ot_pay' => $worker->total_ot_pay,
                        'gross_salary' => $worker->gross_salary,
                        'total_deductions' => $worker->total_deductions,
                        'net_salary' => $worker->net_salary,
                    ];
                })->toArray(),
            ];
        })->toArray();
    }

    public function exportUnpaidPayrollReport()
    {
        if (empty($this->unpaidPayrollData)) {
            Flux::toast(variant: 'error', text: 'No data to export. Please generate the Unpaid Payroll Report first.');

            return;
        }

        $selectedMonth = $this->selectedMonth ?? now()->month;
        $selectedYear = $this->selectedYear ?? now()->year;

        $period = \Carbon\Carbon::create($selectedYear, $selectedMonth)->format('Y_m');
        $filename = 'unpaid_payroll_report_'.$period.'_'.now()->format('Ymd_His').'.xlsx';

        return Excel::download(
            new \App\Exports\UnpaidPayrollExport($this->unpaidPayrollData, ['month' => $selectedMonth, 'year' => $selectedYear]),
            $filename
        );
    }

    public function render()
    {
        // Full list of client names for the Client filter dropdown, shown regardless of
        // whether a report has been generated yet. Uses company name (falling back to the
        // account name) to match the labels used in the generated report rows.
        $clients = \App\Models\User::where('role', 'client')->get();

        // When PICs are selected, the client list narrows to the contractors they manage
        if (! empty($this->picFilter)) {
            $picClabs = \App\Models\UserContractorAssignment::clabNosForUsers(
                array_map('intval', $this->picFilter)
            );

            $clients = $clients->whereIn('contractor_clab_no', $picClabs);
        }

        $allClients = $clients
            ->map(fn ($u) => $u->company_name ?: $u->name)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        // Admins / super admins that can be picked as PIC
        $allPics = \App\Models\User::personsInCharge()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
            ->toArray();

        return view('livewire.admin.report', [
            'allClients' => $allClients,
            'allPics' => $allPics,
        ]);
    }
}
