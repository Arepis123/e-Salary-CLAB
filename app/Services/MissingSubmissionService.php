<?php

namespace App\Services;

use App\Models\ContractWorker;
use App\Models\InactiveWorker;
use App\Models\PayrollException;
use App\Models\PayrollWorker;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Single source of truth for "which contractors still have workers missing
 * from payroll" in a period.
 *
 * Used by the No Submissions page and the admin dashboard's Pending
 * Submissions card, so the two can never disagree.
 *
 * A worker counts for a period when their contract overlaps the month, the
 * worker record is active (wkr_status = 1), they are not deactivated at that
 * contractor, they have no payroll exception that month, and SKIM does not
 * record them as gone (COM, death, runaway) by the month's end. A worker whose contract
 * starts on/after the cutoff day is paid with next month's payroll, so their
 * absence this month is expected and not counted.
 */
class MissingSubmissionService
{
    /** Day of the month the auto-submit scheduler runs (see routes/console.php). */
    public const AUTO_SUBMIT_DAY = 16;

    /** @var array<string, array<int, string>>|null worker ids deactivated, keyed by CLAB no */
    protected ?array $deactivatedIdsByContractor = null;

    protected array $inactiveIdsCache = [];

    protected array $payrollWorkerIdsCache = [];

    public function __construct(
        protected SalaryProratingService $proratingService,
        protected ExitedWorkerService $exitedWorkerService
    ) {}

    /**
     * Before auto-submit runs, the current month's submission window is still
     * open, so its "not submitted" list is not meaningful yet.
     */
    public function isWindowOpen(int $month, int $year): bool
    {
        return $month === now()->month
            && $year === now()->year
            && now()->day < self::AUTO_SUBMIT_DAY;
    }

    /**
     * Raw SQL condition restricting contract_worker rows to active worker records.
     */
    public function activeWorkerCondition(): string
    {
        $workerDb = config('database.connections.worker_db.database');

        return "EXISTS (SELECT 1 FROM `{$workerDb}`.`workers` WHERE `{$workerDb}`.`workers`.`wkr_id` = `contract_worker`.`con_wkr_id` AND `{$workerDb}`.`workers`.`wkr_status` = '1')";
    }

    /**
     * Worker IDs to leave out of one contractor's payroll period: workers
     * deactivated at that contractor, workers with a payroll exception for
     * that month, and workers gone (COM, death, runaway) by the month's end.
     */
    public function inactiveWorkerIds(int $month, int $year, string $clabNo): array
    {
        $key = "{$clabNo}|{$year}-{$month}";

        return $this->inactiveIdsCache[$key] ??= array_values(array_unique(array_merge(
            $this->deactivatedIdsByContractor()[$clabNo] ?? [],
            PayrollException::getExceptedWorkerIds($month, $year),
            $this->exitedWorkerService->idsForPeriod($month, $year)
        )));
    }

    /**
     * @return array<string, array<int, string>> worker ids keyed by CLAB no
     */
    protected function deactivatedIdsByContractor(): array
    {
        return $this->deactivatedIdsByContractor ??= InactiveWorker::whereNotNull('contractor_clab_no')
            ->get(['worker_id', 'contractor_clab_no'])
            ->groupBy('contractor_clab_no')
            ->map(fn ($marks) => $marks->pluck('worker_id')->map(fn ($id) => (string) $id)->all())
            ->all();
    }

    /**
     * Worker IDs on payroll for a period, grouped by contractor and split into
     * paid and not-yet-paid. Scoped per contractor so a worker who transferred
     * mid-month is judged only by the submissions of the contractor being
     * checked, and a paid record wins over another unpaid one.
     *
     * @return array{paid: Collection, unpaid: Collection}
     */
    public function payrollWorkerIdsByContractor(int $month, int $year): array
    {
        $key = "{$year}-{$month}";

        if (isset($this->payrollWorkerIdsCache[$key])) {
            return $this->payrollWorkerIdsCache[$key];
        }

        $rows = PayrollWorker::join('payroll_submissions', 'payroll_submissions.id', '=', 'payroll_workers.payroll_submission_id')
            ->where('payroll_submissions.month', $month)
            ->where('payroll_submissions.year', $year)
            ->get(['payroll_workers.worker_id', 'payroll_submissions.contractor_clab_no', 'payroll_submissions.status']);

        $paid = $rows->where('status', 'paid')
            ->groupBy('contractor_clab_no')
            ->map(fn ($group) => $group->pluck('worker_id')->unique()->values());

        $unpaid = $rows->where('status', '!=', 'paid')
            ->groupBy('contractor_clab_no')
            ->map(fn ($group, $clabNo) => $group->pluck('worker_id')->unique()
                ->diff($paid->get($clabNo, collect()))
                ->values());

        return $this->payrollWorkerIdsCache[$key] = ['paid' => $paid, 'unpaid' => $unpaid];
    }

    /**
     * Workers whose partial first month is paid with next month's payroll.
     * A renewed worker (old + new contract both in the month) is never waived.
     */
    public function firstMonthWaivedWorkerIds($contracts, int $month, int $year): Collection
    {
        return $this->proratingService->firstMonthWaivedWorkerIds($contracts, $month, $year);
    }

    /**
     * Payroll status of every contractor with counted workers in the period.
     *
     * @return Collection<string, array{total_workers:int, not_submitted:int, submitted_not_paid:int}>
     *                                                                                                 keyed by CLAB no
     */
    public function contractorStatus(int $month, int $year): Collection
    {
        $periodStart = Carbon::create($year, $month, 1)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();

        $contracts = ContractWorker::where('con_start', '<=', $periodEnd->toDateString())
            ->endsOnOrAfter($periodStart->toDateString())
            ->whereRaw($this->activeWorkerCondition())
            ->whereNotIn('con_wkr_id', array_merge(
                PayrollException::getExceptedWorkerIds($month, $year),
                $this->exitedWorkerService->idsForPeriod($month, $year)
            ))
            ->get(['con_ctr_clab_no', 'con_wkr_id', 'con_start'])
            // Deactivated workers only drop out at the contractor they were deactivated at
            ->reject(fn ($contract) => in_array(
                (string) $contract->con_wkr_id,
                $this->deactivatedIdsByContractor()[$contract->con_ctr_clab_no] ?? [],
                true
            ));

        $payrollWorkerIds = $this->payrollWorkerIdsByContractor($month, $year);

        return $contracts->groupBy('con_ctr_clab_no')->map(function ($activeContracts, $clabNo) use ($payrollWorkerIds, $month, $year) {
            // A renewed worker has two contract rows in the month: count workers, not rows
            $activeWorkerIds = $activeContracts->pluck('con_wkr_id')->unique()->values();
            $paidIds = $payrollWorkerIds['paid']->get($clabNo, collect());
            $unpaidIds = $payrollWorkerIds['unpaid']->get($clabNo, collect());

            return [
                'total_workers' => $activeWorkerIds->count(),
                'not_submitted' => $activeWorkerIds->diff($paidIds)
                    ->diff($unpaidIds)
                    ->diff($this->firstMonthWaivedWorkerIds($activeContracts, $month, $year))
                    ->count(),
                'submitted_not_paid' => $activeWorkerIds->intersect($unpaidIds)->count(),
            ];
        });
    }
}
