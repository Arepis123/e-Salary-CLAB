<?php

namespace App\Services;

use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PayrollService
{
    /**
     * Get current month's latest draft payroll submission for a contractor
     * Returns the latest draft submission or null (does NOT create)
     * Note: This method is deprecated - use direct queries instead
     */
    public function getCurrentMonthSubmission(string $clabNo): ?PayrollSubmission
    {
        $now = now();
        $month = $now->month;
        $year = $now->year;

        // Find the latest draft submission for this month
        return PayrollSubmission::where('contractor_clab_no', $clabNo)
            ->where('month', $month)
            ->where('year', $year)
            ->where('status', 'draft')
            ->latest('created_at')
            ->first();
    }

    /**
     * Get payroll submission for specific month/year
     */
    public function getSubmissionForMonth(string $clabNo, int $month, int $year): ?PayrollSubmission
    {
        return PayrollSubmission::byContractor($clabNo)
            ->forMonth($month, $year)
            ->first();
    }

    /**
     * Save payroll as DRAFT (not submitted for payment yet)
     * Draft submissions can be edited later before final submission
     *
     * NEW SYSTEM: Contractor enters PREVIOUS month's OT hours in current month's payroll
     * Example: In November payroll, contractor enters October's OT hours
     * The OT is calculated and paid in the same month (November)
     */
    public function savePayrollDraft(string $clabNo, array $workersData, ?int $month = null, ?int $year = null): PayrollSubmission
    {
        // Create a NEW draft submission
        // Use provided month/year or default to current month
        $month = $month ?? now()->month;
        $year = $year ?? now()->year;
        // Deadline is the last day of the payroll month
        $deadline = Carbon::create($year, $month, 1)->endOfMonth();

        $submission = PayrollSubmission::create([
            'contractor_clab_no' => $clabNo,
            'month' => $month,
            'year' => $year,
            'payment_deadline' => $deadline,
            'status' => 'draft',
            'submitted_at' => null,  // Not submitted yet
        ]);

        $totalAmount = 0;

        // Create payroll workers and calculate totals
        foreach ($workersData as $workerData) {
            $payrollWorker = new PayrollWorker($workerData);
            $payrollWorker->payroll_submission_id = $submission->id;

            // Save worker first (without final calculations)
            $payrollWorker->save();

            // Save transactions BEFORE calculating salary
            if (isset($workerData['transactions']) && is_array($workerData['transactions'])) {
                foreach ($workerData['transactions'] as $transaction) {
                    $payrollTransaction = $payrollWorker->transactions()->create([
                        'type' => $transaction['type'],
                        'amount' => $transaction['amount'],
                        'remarks' => $transaction['remarks'],
                    ]);

                    // Carry the per-month NPL breakdown across so the payroll
                    // record can be valued and explained on its own.
                    app(NplCalculatorService::class)
                        ->syncDetails($payrollTransaction, $transaction['npl_details'] ?? []);
                }
            }

            // Calculate salary with OT included THIS MONTH (no deferral)
            // The OT hours entered are for PREVIOUS month and paid THIS month
            // Only calculate if auto-calculation is enabled (disabled in admin review workflow)
            if (config('payroll.use_auto_calculations', false)) {
                $payrollWorker->calculateSalary(0); // No previous month OT to add, it's already in the hours
                $payrollWorker->save();
            } else {
                // Just save inputs, no calculations (admin will enter final amount)
                $payrollWorker->save();
            }

            // Total amount is what the system collects (Gross + Employer contributions)
            $totalAmount += $payrollWorker->total_payment;
        }

        // Apply all configured deductions for this month
        $this->applyConfiguredDeductions($submission);

        // Calculate service charge, SST, and grand total
        // Only charge service fee for active workers (exclude workers with ended contracts)
        $activeWorkersCount = count(array_filter($workersData, function ($worker) {
            return ! ($worker['contract_ended'] ?? false);
        }));
        $serviceCharge = $activeWorkersCount * 200; // RM200 per active worker only
        $sst = $serviceCharge * 0.08; // 8% SST on service charge

        // Update submission totals
        $submission->update([
            'total_workers' => count($workersData),
            'admin_final_amount' => $totalAmount, // Set payroll amount
            'service_charge' => $serviceCharge,
            'sst' => $sst,
            // Note: total_amount, grand_total, total_with_penalty are deprecated
        ]);

        return $submission->fresh(['workers']);
    }

    /**
     * Create or update payroll submission with workers data
     *
     * Payment Calculation (based on FORMULA PENGIRAAN GAJI DAN OVERTIME.csv):
     * - System collects: Basic Salary + Employer Contributions (EPF + SOCSO) + OT
     * - Worker receives: Basic Salary - Worker Deductions (EPF + SOCSO) + OT
     *
     * NEW SYSTEM: Contractor enters PREVIOUS month's OT hours in current month's payroll
     * Example: In November payroll, contractor enters October's OT hours
     * The OT is calculated and paid in the same month (November)
     */
    public function savePayrollSubmission(string $clabNo, array $workersData, ?int $month = null, ?int $year = null): PayrollSubmission
    {
        // Create a NEW submission for this batch of workers
        // Use provided month/year or default to current month
        $month = $month ?? now()->month;
        $year = $year ?? now()->year;
        // Deadline is the last day of the payroll month
        $deadline = Carbon::create($year, $month, 1)->endOfMonth();

        $submission = PayrollSubmission::create([
            'contractor_clab_no' => $clabNo,
            'month' => $month,
            'year' => $year,
            'payment_deadline' => $deadline,
            'status' => 'submitted', // Changed from 'pending_payment' for admin review workflow
            'submitted_at' => now(),
        ]);

        $totalAmount = 0;

        // Create payroll workers and calculate totals
        foreach ($workersData as $workerData) {
            $payrollWorker = new PayrollWorker($workerData);
            $payrollWorker->payroll_submission_id = $submission->id;

            // Save worker first (without final calculations)
            $payrollWorker->save();

            // Save transactions BEFORE calculating salary
            if (isset($workerData['transactions']) && is_array($workerData['transactions'])) {
                foreach ($workerData['transactions'] as $transaction) {
                    $payrollTransaction = $payrollWorker->transactions()->create([
                        'type' => $transaction['type'],
                        'amount' => $transaction['amount'],
                        'remarks' => $transaction['remarks'],
                    ]);

                    // Carry the per-month NPL breakdown across so the payroll
                    // record can be valued and explained on its own.
                    app(NplCalculatorService::class)
                        ->syncDetails($payrollTransaction, $transaction['npl_details'] ?? []);
                }
            }

            // Calculate salary with OT included THIS MONTH (no deferral)
            // The OT hours entered are for PREVIOUS month and paid THIS month
            // Only calculate if auto-calculation is enabled (disabled in admin review workflow)
            if (config('payroll.use_auto_calculations', false)) {
                $payrollWorker->calculateSalary(0); // No previous month OT to add, it's already in the hours
                $payrollWorker->save();
            } else {
                // Just save inputs, no calculations (admin will enter final amount)
                $payrollWorker->save();
            }

            // Total amount is what the system collects (Gross + Employer contributions)
            $totalAmount += $payrollWorker->total_payment;
        }

        // Apply all configured deductions for this month
        $this->applyConfiguredDeductions($submission);

        // Calculate service charge, SST, and grand total
        // Only charge service fee for active workers (exclude workers with ended contracts)
        $activeWorkersCount = count(array_filter($workersData, function ($worker) {
            return ! ($worker['contract_ended'] ?? false);
        }));
        $serviceCharge = $activeWorkersCount * 200; // RM200 per active worker only
        $sst = $serviceCharge * 0.08; // 8% SST on service charge

        // Update submission totals
        $submission->update([
            'total_workers' => count($workersData),
            'admin_final_amount' => $totalAmount, // Set payroll amount
            'service_charge' => $serviceCharge,
            'sst' => $sst,
            // Note: total_amount, grand_total, total_with_penalty are deprecated
        ]);

        return $submission->fresh(['workers']);
    }

    /**
     * Get all submissions for a contractor
     */
    public function getContractorSubmissions(string $clabNo): Collection
    {
        return PayrollSubmission::byContractor($clabNo)
            ->with(['workers', 'payment'])
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->get();
    }

    /**
     * Check and update penalties for overdue submissions
     */
    public function updateOverduePenalties(string $clabNo): void
    {
        $overdueSubmissions = PayrollSubmission::byContractor($clabNo)
            ->overdue()
            ->get();

        foreach ($overdueSubmissions as $submission) {
            $submission->updatePenalty();
        }
    }

    /**
     * Get payroll statistics for contractor
     */
    public function getContractorStatistics(string $clabNo, ?int $unsubmittedWorkersCount = null): array
    {
        $submissions = PayrollSubmission::byContractor($clabNo)->get();

        return [
            'total_submissions' => $submissions->count(),
            'paid_submissions' => $submissions->where('status', 'paid')->count(),
            'pending_submissions' => $submissions->whereIn('status', ['submitted', 'approved'])->count(),
            'overdue_submissions' => $submissions->where('status', 'overdue')->count(),
            'total_paid_amount' => $submissions->where('status', 'paid')->sum('total_with_penalty'),
            'total_pending_amount' => $submissions->whereIn('status', ['submitted', 'approved', 'overdue'])->sum('total_with_penalty'),
            'unsubmitted_workers' => $unsubmittedWorkersCount ?? 0,
        ];
    }

    /**
     * Calculate what the current month's payroll would be based on contracted workers
     */
    public function calculateEstimatedPayroll(string $clabNo, ContractWorkerService $contractWorkerService): array
    {
        $workers = $contractWorkerService->getContractedWorkers($clabNo);
        $calculator = app(PaymentCalculatorService::class);

        $estimatedTotal = 0;
        $workerEstimates = [];

        foreach ($workers as $worker) {
            $basicSalary = $worker->basic_salary ?? 1700;

            // Calculate total payment to CLAB (Basic + Employer contributions)
            $totalPayment = $calculator->calculateTotalPaymentToCLAB($basicSalary);

            $workerEstimates[] = [
                'worker_id' => $worker->wkr_id,
                'worker_name' => $worker->name,
                'basic_salary' => $basicSalary,
                'estimated_payment' => $totalPayment,
            ];

            $estimatedTotal += $totalPayment;
        }

        return [
            'total_workers' => $workers->count(),
            'estimated_total' => $estimatedTotal,
            'workers' => $workerEstimates,
        ];
    }

    /**
     * Get current month and year for payroll
     */
    public function getCurrentPayrollPeriod(): array
    {
        $now = now();
        $deadline = Carbon::create($now->year, $now->month, 1)->endOfMonth();

        return [
            'month' => $now->month,
            'year' => $now->year,
            'month_name' => $now->format('F'),
            'deadline' => $deadline,
            'days_until_deadline' => (int) now()->diffInDays($deadline, false),
        ];
    }

    /**
     * Apply all enabled deductions for this contractor and month
     * Applies both contractor-level (all workers) and worker-level (specific workers) deductions
     */
    public function applyConfiguredDeductions(PayrollSubmission $submission): void
    {
        $configService = app(\App\Services\ContractorConfigurationService::class);
        $workerDeductionService = app(\App\Services\WorkerDeductionService::class);

        // Get all deductions for this month
        $deductions = $configService->getDeductionsForMonth($submission->contractor_clab_no, $submission->month);
        $contractorDeductions = $deductions->filter(fn ($d) => $d->isContractorLevel());

        // Process each worker
        foreach ($submission->workers as $worker) {
            // Calculate current payroll period for this worker.
            // Month-anchored so an unpaid/late prior month can't collide with
            // this month and double-apply a period-targeted deduction.
            $currentPeriod = $workerDeductionService->getPeriodNumberForMonth(
                $worker->worker_id,
                $submission->contractor_clab_no,
                $submission->year,
                $submission->month
            );

            // 1. Apply CONTRACTOR-LEVEL deductions (check period for each worker)
            foreach ($contractorDeductions as $deduction) {
                // Check if deduction applies to this worker's current period
                if ($deduction->shouldApplyInPeriod($currentPeriod)) {
                    $this->createDeductionTransaction(
                        $worker,
                        $deduction,
                        "Contractor-level deduction (Period: {$currentPeriod})"
                    );
                }
            }

            // 2. Apply WORKER-LEVEL deductions for this specific worker
            $workerDeductions = $workerDeductionService->getApplicableDeductionsForWorker(
                $worker->worker_id,
                $submission->contractor_clab_no,
                $submission->month,
                $currentPeriod
            );

            foreach ($workerDeductions as $deduction) {
                $this->createDeductionTransaction(
                    $worker,
                    $deduction,
                    "Worker-level deduction (Period: {$currentPeriod})"
                );
            }
        }
    }

    /**
     * Helper method to create deduction transaction (avoids duplicates)
     */
    protected function createDeductionTransaction(
        $worker,
        $deduction,
        string $context
    ): void {
        // Check if this deduction already exists for this worker
        $existingDeduction = $worker->transactions()
            ->where('type', 'deduction')
            ->where('description', $deduction->name)
            ->first();

        // Only create if doesn't exist yet
        if (! $existingDeduction) {
            $worker->transactions()->create([
                'type' => 'deduction',
                'amount' => $deduction->amount,
                'description' => $deduction->name,
                'remarks' => "Auto-applied: {$context}",
            ]);
        }
    }

    /**
     * Find the payroll a worker can be removed from for one contractor.
     *
     * A worker who moved to another contractor can sit in two payrolls for the
     * same month (old contractor up to the move, new one after it), so the
     * contractor decides which payroll is meant. Without a contractor the
     * payroll is only returned when there is exactly one candidate.
     *
     * @param  array<int, array{0: int, 1: int}>  $periods  [month, year] pairs
     */
    public function findUnpaidPayrollForWorker(string $workerId, ?string $clabNo, array $periods): ?PayrollSubmission
    {
        if (empty($periods)) {
            return null;
        }

        $candidates = PayrollSubmission::where('status', '!=', 'paid')
            ->whereHas('workers', fn ($q) => $q->where('worker_id', $workerId))
            ->where(function ($q) use ($periods) {
                foreach ($periods as [$month, $year]) {
                    $q->orWhere(fn ($q) => $q->where('month', $month)->where('year', $year));
                }
            })
            ->when($clabNo, fn ($q) => $q->where('contractor_clab_no', $clabNo))
            ->orderBy('year')
            ->orderBy('month')
            ->get();

        if (! $clabNo && $candidates->count() > 1) {
            return null;
        }

        return $candidates->first();
    }

    /**
     * Whether workers can still be removed from this payroll. Once the client
     * has started paying (or paid), the amount is fixed and must be adjusted
     * manually instead.
     */
    public function canRemoveWorkersFrom(PayrollSubmission $submission): bool
    {
        return in_array($submission->status, PayrollSubmission::WORKER_REMOVABLE_STATUSES, true);
    }

    /**
     * Remove a worker from a payroll that has not gone to payment, and bring
     * the payroll's stored totals back in line with the rows that remain.
     *
     * Removing from an approved payroll withdraws the approval: the admin's
     * final amount and breakdown still include the removed worker, so the
     * payroll goes back for review.
     *
     * @return bool false when the worker is not in the payroll
     *
     * @throws \RuntimeException when the payroll has gone to payment
     */
    public function removeWorkerFromSubmission(PayrollSubmission $submission, string $workerId): bool
    {
        return DB::transaction(function () use ($submission, $workerId) {
            $submission = PayrollSubmission::lockForUpdate()->findOrFail($submission->id);

            if (! $this->canRemoveWorkersFrom($submission)) {
                throw new \RuntimeException(
                    "The {$submission->month_year} payroll for {$submission->contractor_clab_no} is {$submission->status}, so workers can no longer be removed from it."
                );
            }

            $rows = PayrollWorker::where('payroll_submission_id', $submission->id)
                ->where('worker_id', $workerId)
                ->with('transactions')
                ->get();

            if ($rows->isEmpty()) {
                return false;
            }

            foreach ($rows as $row) {
                // NPL details attach polymorphically, so they don't cascade
                foreach ($row->transactions as $transaction) {
                    $transaction->nplDetails()->delete();
                }
                $row->transactions()->delete();
                $row->delete();
            }

            if ($submission->status === 'approved') {
                $submission->withdrawApproval();
            }

            $this->refreshSubmissionTotals($submission);

            return true;
        });
    }

    /**
     * Re-derive a payroll's stored worker count, service charge and SST from
     * its rows (and the payroll amount when auto-calculation is on), then save.
     */
    public function refreshSubmissionTotals(PayrollSubmission $submission): void
    {
        $submission->unsetRelation('workers');
        $workers = $submission->workers()->get();

        $serviceCharge = $submission->calculated_service_charge;

        $submission->total_workers = $workers->count();
        $submission->service_charge = $serviceCharge;
        $submission->sst = $serviceCharge * 0.08;

        if (config('payroll.use_auto_calculations', false)) {
            $submission->admin_final_amount = $workers->sum('total_payment');
        }

        $submission->save();
    }
}
