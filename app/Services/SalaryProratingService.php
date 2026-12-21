<?php

namespace App\Services;

use App\Models\ContractWorker;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Service for calculating pro-rated basic salary for workers
 * based on contract start and end dates within a payroll period.
 *
 * Uses calendar days (not working days) for calculations.
 */
class SalaryProratingService
{
    /**
     * Minimum basic salary for foreign construction workers in Malaysia.
     */
    public const MINIMUM_SALARY = 1700.00;

    /**
     * Day of the month used as the payroll cut-off (matches the monthly
     * auto-submit on the 16th). A worker whose contract starts on or after
     * this day has their first partial month waived — see isFirstMonthWaived().
     */
    public const FIRST_MONTH_CUTOFF_DAY = 16;

    /**
     * Whether a worker's contract-start month should be waived from the payroll
     * queue. When a contract starts on or after the monthly cut-off day, the
     * partial first month is not treated as its own required payroll period;
     * the contractor pays those days within the following month's payroll.
     *
     * Only applies to the contract-start month itself — every later month is
     * a normal required period.
     *
     * @param  Carbon  $contractStart  Contract start date
     * @param  int  $month  Payroll month being checked (1-12)
     * @param  int  $year  Payroll year being checked
     */
    public function isFirstMonthWaived(Carbon $contractStart, int $month, int $year): bool
    {
        return $contractStart->year === $year
            && $contractStart->month === $month
            && $contractStart->day >= self::FIRST_MONTH_CUTOFF_DAY;
    }

    /**
     * isFirstMonthWaived() for a worker who may have several contracts with the
     * same contractor (a renewal is a new contract row, not an extended one).
     *
     * Pass the worker's contracts with ONE contractor that overlap the payroll
     * month. The month is waived only when the earliest of them starts in that
     * month on or after the cut-off. A renewal starting on the 20th therefore
     * does not waive the month: the previous contract also overlaps it, so the
     * worker was already employed before the cut-off.
     *
     * @param  iterable  $contracts  Contract rows with a con_start
     */
    public function isFirstMonthWaivedForContracts(iterable $contracts, int $month, int $year): bool
    {
        $earliest = null;

        foreach ($contracts as $contract) {
            if (empty($contract->con_start)) {
                continue;
            }

            $start = Carbon::parse($contract->con_start)->startOfDay();
            $earliest = $earliest === null || $start->lessThan($earliest) ? $start : $earliest;
        }

        return $earliest !== null && $this->isFirstMonthWaived($earliest, $month, $year);
    }

    /**
     * Worker IDs whose payroll month is waived (see isFirstMonthWaivedForContracts),
     * from a list of contract rows that overlap the month. Rows are grouped per
     * worker and contractor, so a renewed worker is judged on all their contracts.
     *
     * @param  iterable  $contracts  Contract rows with con_wkr_id and con_start
     */
    public function firstMonthWaivedWorkerIds(iterable $contracts, int $month, int $year): Collection
    {
        return collect($contracts)
            ->groupBy(fn ($contract) => ($contract->con_ctr_clab_no ?? '').'|'.$contract->con_wkr_id)
            ->filter(fn ($group) => $this->isFirstMonthWaivedForContracts($group, $month, $year))
            ->map(fn ($group) => $group->first()->con_wkr_id)
            ->unique()
            ->values();
    }

    /**
     * calculateProratedSalary() over every contract a worker has with one
     * contractor, so the renewal month is billed for the whole period worked.
     *
     * A renewal is a new contract row: old contract ends on the 9th, new one
     * starts on the 10th (or overlaps by a few days). Pro-rating against one of
     * them alone would bill only 9 or 22 days of a month the worker fully worked.
     * Overlapping and back-to-back contracts are merged into one period; a real
     * gap between contracts is still left unpaid.
     *
     * Contracts that do not touch the month are ignored, so a caller may pass all
     * of the worker's contracts with the contractor.
     *
     * @param  iterable  $contracts  The worker's contracts with ONE contractor
     * @return array Same shape as calculateProratedSalary()
     */
    public function calculateProratedSalaryForContracts(
        iterable $contracts,
        int $month,
        int $year,
        float $baseSalary = self::MINIMUM_SALARY
    ): array {
        $periods = array_values(array_filter(
            $this->mergeContractPeriods($contracts),
            fn ($period) => $this->wasWorkerActiveInMonth($period['start'], $period['end'], $month, $year)
        ));

        $totalDays = Carbon::create($year, $month, 1)->daysInMonth;

        if ($periods === []) {
            return [
                'pro_rated_salary' => 0.00,
                'days_worked' => 0,
                'total_days' => $totalDays,
                'is_pro_rated' => false,
                'notes' => 'Worker not active during this payroll period',
            ];
        }

        // The usual case: one continuous period, renewed or not.
        if (count($periods) === 1) {
            return $this->calculateProratedSalary($periods[0]['start'], $periods[0]['end'], $month, $year, $baseSalary);
        }

        // A real gap between two contracts inside the month: pay the days covered.
        $daysWorked = 0;
        $notes = [];

        foreach ($periods as $period) {
            $part = $this->calculateProratedSalary($period['start'], $period['end'], $month, $year, $baseSalary);
            $daysWorked += $part['days_worked'];
            $notes[] = preg_replace('/ \(\d+ of \d+ days\)$/', '', $part['notes']);
        }

        $daysWorked = min($daysWorked, $totalDays);

        return [
            'pro_rated_salary' => round($baseSalary / $totalDays * $daysWorked, 2),
            'days_worked' => $daysWorked,
            'total_days' => $totalDays,
            'is_pro_rated' => $daysWorked < $totalDays,
            'notes' => implode(', ', $notes).sprintf(' (%d of %d days)', $daysWorked, $totalDays),
        ];
    }

    /**
     * Merge contracts into continuous employment periods. A contract that starts
     * on or before the day after the previous one ends continues the same period.
     *
     * @param  iterable  $contracts  Contract rows with con_start and an end date
     * @return array<int, array{start: Carbon, end: Carbon|null}> Sorted by start; end null = open-ended
     */
    public function mergeContractPeriods(iterable $contracts): array
    {
        $periods = [];

        foreach ($contracts as $contract) {
            if (empty($contract->con_start)) {
                continue;
            }

            $end = $this->contractEffectiveEnd($contract);
            $start = Carbon::parse($contract->con_start)->startOfDay();
            $end = $end ? Carbon::parse($end)->startOfDay() : null;

            // Ended before it started (a renewal cancelled before it began): never ran
            if ($end !== null && $end->lessThan($start)) {
                continue;
            }

            $periods[] = [
                'start' => $start,
                'end' => $end,
            ];
        }

        usort($periods, fn ($a, $b) => $a['start'] <=> $b['start']);

        $merged = [];

        foreach ($periods as $period) {
            $last = count($merged) - 1;

            if ($last >= 0 && ($merged[$last]['end'] === null
                || $period['start']->lessThanOrEqualTo($merged[$last]['end']->copy()->addDay()))) {
                if ($merged[$last]['end'] !== null
                    && ($period['end'] === null || $period['end']->greaterThan($merged[$last]['end']))) {
                    $merged[$last]['end'] = $period['end'];
                }

                continue;
            }

            $merged[] = $period;
        }

        return $merged;
    }

    /**
     * The effective end of a contract row: con_end_new (early termination) when
     * set, otherwise con_end. Works for ContractWorker models and plain query rows.
     */
    private function contractEffectiveEnd(object $contract): mixed
    {
        if ($contract instanceof ContractWorker) {
            return $contract->effective_end;
        }

        return $contract->effective_end ?? $contract->con_end_new ?? $contract->con_end ?? null;
    }

    /**
     * Calculate pro-rated basic salary for a worker in a specific payroll month.
     *
     * Formula: (baseSalary / daysInMonth) × daysWorked
     *
     * Examples:
     * - Worker starts 15/12/2025 in December (31 days): (1700 / 31) × 17 = RM 933.87
     * - Worker ends 15/11/2025 in November (30 days): (1700 / 30) × 15 = RM 850.00
     * - Worker works full month: No pro-rating, returns full salary
     *
     * @param  Carbon  $contractStart  Contract start date
     * @param  Carbon|null  $contractEnd  Contract end date (null if ongoing)
     * @param  int  $month  Payroll month (1-12)
     * @param  int  $year  Payroll year
     * @param  float  $baseSalary  Full monthly salary (default: RM 1,700)
     * @return array ['pro_rated_salary' => float, 'days_worked' => int, 'total_days' => int, 'is_pro_rated' => bool, 'notes' => string]
     */
    public function calculateProratedSalary(
        Carbon $contractStart,
        ?Carbon $contractEnd,
        int $month,
        int $year,
        float $baseSalary = self::MINIMUM_SALARY
    ): array {
        // Check if worker was active during the payroll period
        if (! $this->wasWorkerActiveInMonth($contractStart, $contractEnd, $month, $year)) {
            return [
                'pro_rated_salary' => 0.00,
                'days_worked' => 0,
                'total_days' => Carbon::create($year, $month, 1)->daysInMonth,
                'is_pro_rated' => false,
                'notes' => 'Worker not active during this payroll period',
            ];
        }

        // Get month boundaries
        $boundaries = $this->getMonthBoundaries($month, $year);
        $monthStart = $boundaries['start'];
        $monthEnd = $boundaries['end'];
        $totalDaysInMonth = $monthStart->daysInMonth;

        // Calculate days worked in the month
        $daysWorked = $this->calculateDaysWorkedInMonth($contractStart, $contractEnd, $month, $year);

        // Determine if pro-rating is needed
        $isProRated = $daysWorked < $totalDaysInMonth;

        // Calculate pro-rated salary
        $dailyRate = $baseSalary / $totalDaysInMonth;
        $proratedSalary = round($dailyRate * $daysWorked, 2);

        // Generate human-readable notes
        $notes = $this->generateProratingNotes($contractStart, $contractEnd, $monthStart, $monthEnd, $daysWorked, $totalDaysInMonth);

        return [
            'pro_rated_salary' => $proratedSalary,
            'days_worked' => $daysWorked,
            'total_days' => $totalDaysInMonth,
            'is_pro_rated' => $isProRated,
            'notes' => $notes,
        ];
    }

    /**
     * Calculate the number of calendar days a worker was active in a specific month.
     *
     * Accounts for contract start and end dates that fall within or outside the month.
     *
     * @param  Carbon  $contractStart  Contract start date
     * @param  Carbon|null  $contractEnd  Contract end date (null if ongoing)
     * @param  int  $month  Payroll month (1-12)
     * @param  int  $year  Payroll year
     * @return int Number of days worked in the month (1-31)
     */
    private function calculateDaysWorkedInMonth(
        Carbon $contractStart,
        ?Carbon $contractEnd,
        int $month,
        int $year
    ): int {
        $boundaries = $this->getMonthBoundaries($month, $year);
        $monthStart = $boundaries['start'];
        $monthEnd = $boundaries['end'];

        // Determine the actual work start date (later of contract start or month start)
        $workStart = $contractStart->greaterThan($monthStart) ? $contractStart : $monthStart;

        // Determine the actual work end date (earlier of contract end or month end)
        // If contract end is null (ongoing), use month end
        $workEnd = $contractEnd && $contractEnd->lessThan($monthEnd) ? $contractEnd : $monthEnd;

        // Calculate days inclusive (add 1 because both start and end dates are included)
        $daysWorked = $workStart->diffInDays($workEnd) + 1;

        return max(0, $daysWorked);
    }

    /**
     * Get the first and last day of a specific month.
     *
     * @param  int  $month  Month (1-12)
     * @param  int  $year  Year
     * @return array ['start' => Carbon, 'end' => Carbon]
     */
    private function getMonthBoundaries(int $month, int $year): array
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();

        return [
            'start' => $monthStart,
            'end' => $monthEnd,
        ];
    }

    /**
     * Check if a worker was active on any day of the given payroll month.
     *
     * A worker is considered active if their contract overlaps with any part of the month.
     *
     * @param  Carbon  $contractStart  Contract start date
     * @param  Carbon|null  $contractEnd  Contract end date (null if ongoing)
     * @param  int  $month  Payroll month (1-12)
     * @param  int  $year  Payroll year
     * @return bool True if worker was active during the month
     */
    public function wasWorkerActiveInMonth(
        Carbon $contractStart,
        ?Carbon $contractEnd,
        int $month,
        int $year
    ): bool {
        $boundaries = $this->getMonthBoundaries($month, $year);
        $monthStart = $boundaries['start'];
        $monthEnd = $boundaries['end'];

        // Contract must start on or before month end
        $startedBeforeOrDuringMonth = $contractStart->lessThanOrEqualTo($monthEnd);

        // Contract must end on or after month start (or be ongoing)
        $endedDuringOrAfterMonth = $contractEnd === null || $contractEnd->greaterThanOrEqualTo($monthStart);

        return $startedBeforeOrDuringMonth && $endedDuringOrAfterMonth;
    }

    /**
     * Generate human-readable notes explaining the pro-rating calculation.
     *
     * @param  Carbon  $contractStart  Contract start date
     * @param  Carbon|null  $contractEnd  Contract end date
     * @param  Carbon  $monthStart  First day of payroll month
     * @param  Carbon  $monthEnd  Last day of payroll month
     * @param  int  $daysWorked  Days worked in the month
     * @param  int  $totalDays  Total days in the month
     * @return string Human-readable explanation
     */
    private function generateProratingNotes(
        Carbon $contractStart,
        ?Carbon $contractEnd,
        Carbon $monthStart,
        Carbon $monthEnd,
        int $daysWorked,
        int $totalDays
    ): string {
        // Full month worked
        if ($daysWorked === $totalDays) {
            return 'Full month salary';
        }

        $notes = [];

        // Contract started mid-month
        if ($contractStart->greaterThan($monthStart)) {
            $notes[] = 'Started '.$contractStart->format('d/m/Y');
        }

        // Contract ended mid-month
        if ($contractEnd && $contractEnd->lessThan($monthEnd)) {
            $notes[] = 'Ended '.$contractEnd->format('d/m/Y');
        }

        // Build the final note
        if (empty($notes)) {
            return sprintf('Worked %d of %d days', $daysWorked, $totalDays);
        }

        return implode(', ', $notes).sprintf(' (%d of %d days)', $daysWorked, $totalDays);
    }
}
