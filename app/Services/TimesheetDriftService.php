<?php

namespace App\Services;

use App\Models\MonthlyOTEntry;
use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Detects OT hours and transactions that a client changed AFTER a timesheet
 * (PayrollSubmission) was already generated for a period, and re-syncs the
 * generated timesheet back to the live OT entry data.
 *
 * Background: a timesheet snapshots the live MonthlyOTEntry data into
 * PayrollWorker / PayrollWorkerTransaction rows at generation time. If a
 * contractor's entry window is later re-opened, the client can change OT hours
 * or add transactions that never flow back into the generated timesheet — this
 * service surfaces and reconciles that drift.
 *
 * Scope: only pre-payment submissions ('submitted', 'approved') are considered.
 * Once payment has started (pending_payment / overdue / paid) the period is
 * settled and late OT must be handled as next-month backpay.
 */
class TimesheetDriftService
{
    /**
     * Submission statuses that are still safe to re-sync (before payment).
     */
    public const CHECKABLE_STATUSES = ['submitted', 'approved'];

    /**
     * The OT entry period for a given payroll period.
     * OT for payroll month M is entered the previous month (entry_month = M-1).
     *
     * @return array{0:int,1:int} [entryMonth, entryYear]
     */
    public function otEntryPeriod(int $payrollMonth, int $payrollYear): array
    {
        $entryMonth = $payrollMonth - 1;
        $entryYear = $payrollYear;
        if ($entryMonth < 1) {
            $entryMonth = 12;
            $entryYear--;
        }

        return [$entryMonth, $entryYear];
    }

    /**
     * Build a normalized comparable key for a transaction
     * (type|amount|remarks, plus the NPL per-month breakdown).
     *
     * The breakdown is part of the key because it decides the NPL charge: days
     * moved between months keep the same total but change the amount, and an
     * NPL copied without its breakdown is revalued at the legacy rate.
     */
    protected function txnKey($txn): string
    {
        return $txn->type.'|'.number_format((float) $txn->amount, 2, '.', '').'|'.trim((string) $txn->remarks)
            .'|'.$this->nplBreakdown($txn)
                ->map(fn ($detail) => $detail->month_key.':'.number_format((float) $detail->npl_days, 2, '.', ''))
                ->implode(',');
    }

    /**
     * Human-readable label for a transaction, for the before/after preview.
     */
    protected function txnLabel($txn): string
    {
        $label = ucwords(str_replace('_', ' ', $txn->type)).': RM '.number_format((float) $txn->amount, 2);
        $remarks = trim((string) $txn->remarks);

        $months = $this->nplBreakdown($txn)
            ->map(fn ($detail) => $detail->short_month_label.' '.rtrim(rtrim(number_format((float) $detail->npl_days, 2), '0'), '.').'d')
            ->implode(', ');

        if ($months !== '') {
            $label .= " [{$months}]";
        }

        return $remarks !== '' ? "{$label} ({$remarks})" : $label;
    }

    /**
     * A transaction's NPL per-month rows in month order (empty for non-NPL).
     */
    protected function nplBreakdown($txn): Collection
    {
        return $txn->type === 'npl'
            ? $txn->nplDetails->sortBy('month_key')->values()
            : collect();
    }

    /**
     * Compare one generated worker against its live OT entry.
     * Returns null when nothing drifted, otherwise the list of changes.
     */
    public function diffWorker(PayrollWorker $worker, MonthlyOTEntry $entry): ?array
    {
        $changes = [];

        foreach (['ot_normal_hours', 'ot_rest_hours', 'ot_public_hours'] as $field) {
            $before = round((float) $worker->$field, 2);
            $after = round((float) $entry->$field, 2);

            if ($before !== $after) {
                $changes[$field] = ['before' => $before, 'after' => $after];
            }
        }

        // Only client-entered transactions are comparable. In the snapshot these
        // are the rows with description = NULL; auto-applied configured deductions
        // always set a description and must be ignored here.
        $snapshotTxns = $worker->transactions->whereNull('description');

        $liveKeys = $entry->transactions
            ->map(fn ($t) => $this->txnKey($t))
            ->sort()->values()->all();
        $snapshotKeys = $snapshotTxns
            ->map(fn ($t) => $this->txnKey($t))
            ->sort()->values()->all();

        if ($liveKeys !== $snapshotKeys) {
            $changes['transactions'] = [
                'before' => $snapshotTxns
                    ->map(fn ($t) => $this->txnLabel($t))
                    ->values()->all(),
                'after' => $entry->transactions
                    ->map(fn ($t) => $this->txnLabel($t))
                    ->values()->all(),
            ];
        }

        return empty($changes) ? null : [
            'worker_id' => $worker->worker_id,
            'worker_name' => $worker->worker_name,
            'worker_passport' => $worker->worker_passport,
            'changes' => $changes,
        ];
    }

    /**
     * Get all drifted workers for a single submission.
     *
     * @return array<int,array> list of per-worker diffs (see diffWorker)
     */
    public function getSubmissionDrift(PayrollSubmission $submission): array
    {
        // Ensure the relations we compare against are loaded.
        $workers = $submission->relationLoaded('workers')
            ? $submission->workers
            : $submission->workers()->with('transactions.nplDetails')->get();

        if ($workers->isEmpty()) {
            return [];
        }

        [$otMonth, $otYear] = $this->otEntryPeriod($submission->month, $submission->year);

        $otEntries = MonthlyOTEntry::with('transactions.nplDetails')
            ->where('contractor_clab_no', $submission->contractor_clab_no)
            ->where('entry_month', $otMonth)
            ->where('entry_year', $otYear)
            ->whereIn('worker_id', $workers->pluck('worker_id')->all())
            ->get()
            ->keyBy('worker_id');

        $drifts = [];
        foreach ($workers as $worker) {
            $entry = $otEntries->get($worker->worker_id);
            if (! $entry) {
                continue; // no live entry to compare against
            }

            $diff = $this->diffWorker($worker, $entry);
            if ($diff !== null) {
                $drifts[] = $diff;
            }
        }

        return $drifts;
    }

    /**
     * Find every contractor whose generated timesheet for the period has drifted
     * from the live OT data.
     *
     * @return Collection<int,array{clab_no:string,submission_id:int,status:string,drifted_workers:int,drifts:array}>
     */
    public function getDriftedContractors(int $month, int $year): Collection
    {
        $submissions = PayrollSubmission::where('month', $month)
            ->where('year', $year)
            ->whereIn('status', self::CHECKABLE_STATUSES)
            ->with('workers.transactions.nplDetails')
            ->get();

        if ($submissions->isEmpty()) {
            return collect();
        }

        // The OT entry period is the same for every submission on this page, so
        // load all relevant entries in ONE query (keyed by "clab|worker") instead
        // of running a separate query per submission.
        [$otMonth, $otYear] = $this->otEntryPeriod($month, $year);

        $otEntries = MonthlyOTEntry::with('transactions.nplDetails')
            ->whereIn('contractor_clab_no', $submissions->pluck('contractor_clab_no')->unique()->all())
            ->where('entry_month', $otMonth)
            ->where('entry_year', $otYear)
            ->get()
            ->keyBy(fn ($entry) => $entry->contractor_clab_no.'|'.$entry->worker_id);

        $result = collect();

        foreach ($submissions as $submission) {
            $drifts = [];

            foreach ($submission->workers as $worker) {
                $entry = $otEntries->get($submission->contractor_clab_no.'|'.$worker->worker_id);
                if (! $entry) {
                    continue;
                }

                $diff = $this->diffWorker($worker, $entry);
                if ($diff !== null) {
                    $drifts[] = $diff;
                }
            }

            if (! empty($drifts)) {
                $result->push([
                    'clab_no' => $submission->contractor_clab_no,
                    'submission_id' => $submission->id,
                    'status' => $submission->status,
                    'drifted_workers' => count($drifts),
                    'drifts' => $drifts,
                ]);
            }
        }

        return $result;
    }

    /**
     * Re-sync a generated timesheet to the live OT entry data.
     *
     * Updates OT hours and replaces the client-entered transactions on each
     * drifted worker (preserving auto-applied configured deductions), then puts
     * the submission back into the admin review queue so the final amount is
     * re-confirmed.
     *
     * @return array{synced:int,approval_withdrawn:bool,submission:PayrollSubmission}
     */
    public function resyncSubmission(PayrollSubmission $submission): array
    {
        $npl = app(NplCalculatorService::class);

        return DB::transaction(function () use ($submission, $npl) {
            // Lock the row and re-check the status inside the transaction, so a
            // payment started after the caller loaded the submission is never
            // overwritten with 'submitted'.
            $submission = PayrollSubmission::lockForUpdate()->findOrFail($submission->id);

            if (! in_array($submission->status, self::CHECKABLE_STATUSES, true)) {
                throw new \RuntimeException('This submission can no longer be re-synced because payment has started.');
            }

            $workers = $submission->workers()->with('transactions.nplDetails')->get();

            if ($workers->isEmpty()) {
                return ['synced' => 0, 'approval_withdrawn' => false, 'submission' => $submission];
            }

            [$otMonth, $otYear] = $this->otEntryPeriod($submission->month, $submission->year);

            $otEntries = MonthlyOTEntry::with('transactions.nplDetails')
                ->where('contractor_clab_no', $submission->contractor_clab_no)
                ->where('entry_month', $otMonth)
                ->where('entry_year', $otYear)
                ->whereIn('worker_id', $workers->pluck('worker_id')->all())
                ->get()
                ->keyBy('worker_id');

            $synced = 0;
            foreach ($workers as $worker) {
                $entry = $otEntries->get($worker->worker_id);
                if (! $entry || $this->diffWorker($worker, $entry) === null) {
                    continue;
                }

                // Pull OT hours from the live entry.
                $worker->ot_normal_hours = $entry->ot_normal_hours;
                $worker->ot_rest_hours = $entry->ot_rest_hours;
                $worker->ot_public_hours = $entry->ot_public_hours;

                // Replace only client-entered transactions; keep configured
                // deductions (description IS NOT NULL) intact. NPL carries its
                // per-month breakdown, or it would be revalued at the legacy rate.
                $npl->deleteTransactionsWithDetails($worker->transactions()->whereNull('description'));
                foreach ($entry->transactions as $txn) {
                    $payrollTxn = $worker->transactions()->create([
                        'type' => $txn->type,
                        'amount' => $txn->amount,
                        'remarks' => $txn->remarks,
                    ]);

                    $npl->syncDetails($payrollTxn, $npl->detailRows($txn));
                }

                // No-op unless auto-calculations are enabled.
                $worker->calculateSalary(0);
                $worker->save();

                $synced++;
            }

            if ($synced === 0) {
                return ['synced' => 0, 'approval_withdrawn' => false, 'submission' => $submission];
            }

            $approvalWithdrawn = $submission->status === 'approved';

            // Refresh the payroll amount the same way submission sets it, so a
            // withdrawn approval no longer shows the old approved amount.
            if ($approvalWithdrawn || config('payroll.use_auto_calculations', false)) {
                $submission->admin_final_amount = $submission->workers()->sum('total_payment');
            }

            // Bounce an already-approved timesheet back into the review queue so
            // the admin re-confirms the final amount against the new data.
            if ($approvalWithdrawn) {
                $this->withdrawApproval($submission);
            }

            $submission->save();

            return ['synced' => $synced, 'approval_withdrawn' => $approvalWithdrawn, 'submission' => $submission];
        });
    }

    /**
     * Put an approved submission back into the admin review queue after its
     * payroll rows changed, so the final amount is re-confirmed. Does not save.
     */
    public function withdrawApproval(PayrollSubmission $submission): void
    {
        $submission->status = 'submitted';
        $submission->admin_reviewed_by = null;
        $submission->admin_reviewed_at = null;

        // A late-approval penalty was 8% of the old amount. Clear it so
        // re-approval applies it afresh against the new amount.
        $submission->has_penalty = false;
        $submission->penalty_amount = 0;
        $submission->total_with_penalty = 0;

        // The approved breakdown file and its itemisation describe the
        // old figures. Re-approval requires a new file, so drop the
        // reference (the file stays on disk) to stop clients downloading
        // it and the breakdown backfill restoring it.
        $submission->admin_breakdown = null;
        $submission->breakdown_file_path = null;
        $submission->breakdown_file_name = null;
    }
}
