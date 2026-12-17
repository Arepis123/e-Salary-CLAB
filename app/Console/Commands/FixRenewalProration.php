<?php

namespace App\Console\Commands;

use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use App\Models\Worker;
use App\Services\ContractWorkerService;
use App\Services\SalaryProratingService;
use App\Services\TimesheetDriftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-prices payroll rows generated before the renewal-month fix.
 *
 * A contract renewal is a new contract row. In the renewal month a worker has
 * two contracts with the contractor (old one ends mid-month, new one starts
 * mid-month), but payroll used to pro-rate against only one of them, so a
 * worker who worked the whole month was billed for part of it.
 *
 * Only rows of workers with two or more contracts in the month are touched,
 * and only in submissions whose payment has not started (draft / submitted /
 * approved). An approved submission goes back to admin review.
 */
class FixRenewalProration extends Command
{
    /**
     * @var string
     */
    protected $signature = 'payroll:fix-renewal-proration
                            {--month= : Payroll month (defaults to current month)}
                            {--year= : Payroll year (defaults to current year)}
                            {--submission= : Only check a specific submission ID}
                            {--apply : Write the changes (default is a dry run)}';

    /**
     * @var string
     */
    protected $description = 'Re-price payroll rows that were pro-rated against only one contract in a contract renewal month';

    /**
     * Statuses still safe to change: payment has not started.
     */
    public const FIXABLE_STATUSES = ['draft', 'submitted', 'approved'];

    public function handle(
        SalaryProratingService $prorating,
        ContractWorkerService $contractService,
        TimesheetDriftService $driftService
    ) {
        $month = (int) ($this->option('month') ?? now()->month);
        $year = (int) ($this->option('year') ?? now()->year);
        $apply = (bool) $this->option('apply');

        $submissions = PayrollSubmission::where('month', $month)
            ->where('year', $year)
            ->when($this->option('submission'), fn ($q, $id) => $q->where('id', $id))
            ->with('workers')
            ->orderBy('id')
            ->get();

        if ($submissions->isEmpty()) {
            $this->info("No payroll submissions found for {$month}/{$year}.");

            return 0;
        }

        $salaries = Worker::whereIn('wkr_id', $submissions->flatMap->workers->pluck('worker_id')->unique()->values()->all())
            ->pluck('wkr_salary', 'wkr_id');

        $results = collect();

        foreach ($submissions as $submission) {
            $contractsByWorker = $contractService->contractsForPeriodByWorker(
                $submission->workers->pluck('worker_id'),
                $submission->contractor_clab_no,
                $month,
                $year
            );

            foreach ($submission->workers as $row) {
                $contracts = $contractsByWorker->get((string) $row->worker_id, collect());

                // Only renewal months: a single contract was already priced right
                if ($contracts->count() < 2) {
                    continue;
                }

                $salary = $salaries->get($row->worker_id);
                $baseSalary = $salary === null ? SalaryProratingService::MINIMUM_SALARY : (float) $salary;
                $new = $prorating->calculateProratedSalaryForContracts($contracts, $month, $year, $baseSalary);

                if ((int) $row->days_worked === $new['days_worked']
                    && abs((float) $row->basic_salary - $new['pro_rated_salary']) < 0.01) {
                    continue;
                }

                $result = [
                    'row' => $row,
                    'submission' => $submission,
                    'new' => $new,
                    'decision' => 'fix',
                    'reason' => 'Renewal month billed against one contract',
                ];

                // The monthly salary the row was priced at, worked back from its
                // pro-rating. If the worker's salary changed since, a person
                // should decide which one applies.
                $storedBase = $row->days_worked && $row->total_days_in_month
                    ? (float) $row->basic_salary / $row->days_worked * $row->total_days_in_month
                    : (float) $row->basic_salary;

                if (abs($storedBase - $baseSalary) > 1) {
                    $result['decision'] = 'skip';
                    $result['reason'] = sprintf('Salary changed (priced at RM %.2f, now RM %.2f), review manually', $storedBase, $baseSalary);
                } elseif (! in_array($submission->status, self::FIXABLE_STATUSES, true)) {
                    $result['decision'] = 'locked';
                    $result['reason'] = 'Payment already started ('.$submission->status.'), not changed';
                }

                $results->push($result);
            }
        }

        if ($results->isEmpty()) {
            $this->info("No renewal-month rows to correct for {$month}/{$year}.");

            return 0;
        }

        $this->table(
            ['Row', 'Sub', 'Status', 'Contractor', 'Worker', 'Name', 'Days', 'Basic (RM)', 'Decision', 'Reason'],
            $results->map(fn ($r) => [
                $r['row']->id,
                $r['submission']->id,
                $r['submission']->status,
                $r['submission']->contractor_clab_no,
                $r['row']->worker_id,
                $r['row']->worker_name,
                ($r['row']->days_worked ?? '-').' → '.$r['new']['days_worked'].'/'.$r['new']['total_days'],
                number_format((float) $r['row']->basic_salary, 2).' → '.number_format($r['new']['pro_rated_salary'], 2),
                strtoupper($r['decision']),
                $r['reason'],
            ])
        );

        $toFix = $results->where('decision', 'fix');
        $locked = $results->where('decision', 'locked');
        $increase = $toFix->sum(fn ($r) => $r['new']['pro_rated_salary'] - (float) $r['row']->basic_salary);
        $lockedShortfall = $locked->sum(fn ($r) => $r['new']['pro_rated_salary'] - (float) $r['row']->basic_salary);
        $approved = $toFix->filter(fn ($r) => $r['submission']->status === 'approved')
            ->map(fn ($r) => $r['submission']->id)->unique();

        $this->newLine();
        $this->info(sprintf(
            'To fix: %d rows in %d submissions, basic salary +RM %s',
            $toFix->count(),
            $toFix->map(fn ($r) => $r['submission']->id)->unique()->count(),
            number_format($increase, 2)
        ));

        if ($approved->isNotEmpty()) {
            $this->warn('Approved submissions that will go back to admin review: #'.$approved->implode(', #'));
        }

        $this->line(sprintf('Payment started, not changed: %d rows (basic salary short by RM %s)', $locked->count(), number_format($lockedShortfall, 2)));
        $this->line('Skipped for manual review: '.$results->where('decision', 'skip')->count());

        if (! $apply) {
            $this->newLine();
            $this->warn('Dry run, nothing was changed. Re-run with --apply to write the changes.');

            return 0;
        }

        if ($toFix->isEmpty() || ! $this->confirm("Update {$toFix->count()} payroll worker rows?")) {
            return 0;
        }

        $updated = 0;
        $withdrawn = [];

        foreach ($toFix->groupBy(fn ($r) => $r['submission']->id) as $submissionId => $rows) {
            DB::transaction(function () use ($submissionId, $rows, $driftService, &$updated, &$withdrawn) {
                // Re-check under a lock: a payment started since the dry run
                // must never be changed.
                $submission = PayrollSubmission::lockForUpdate()->find($submissionId);

                if (! $submission || ! in_array($submission->status, self::FIXABLE_STATUSES, true)) {
                    $this->warn("Submission #{$submissionId} is no longer editable, skipped.");

                    return;
                }

                foreach ($rows as $r) {
                    /** @var PayrollWorker $row */
                    $row = $r['row'];
                    $row->basic_salary = $r['new']['pro_rated_salary'];
                    $row->is_pro_rated = $r['new']['is_pro_rated'];
                    $row->days_worked = $r['new']['days_worked'];
                    $row->total_days_in_month = $r['new']['total_days'];
                    $row->prorating_notes = $r['new']['notes'];

                    // A no-op unless payroll.use_auto_calculations is on, in which
                    // case the stored OT, EPF, SOCSO and net columns follow the new salary.
                    $row->calculateSalary(0);
                    $row->save();
                    $updated++;
                }

                $approvalWithdrawn = $submission->status === 'approved';

                if ($approvalWithdrawn || config('payroll.use_auto_calculations', false)) {
                    $submission->admin_final_amount = $submission->workers()->sum('total_payment');
                }

                if ($approvalWithdrawn) {
                    $driftService->withdrawApproval($submission);
                    $withdrawn[] = $submission->id;
                }

                $submission->save();
            });
        }

        $this->info("Updated {$updated} rows.");

        if ($withdrawn !== []) {
            $this->warn('Sent back to admin review: #'.implode(', #', $withdrawn));
        }

        return 0;
    }
}
