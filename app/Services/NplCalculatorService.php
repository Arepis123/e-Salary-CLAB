<?php

namespace App\Services;

use App\Models\PayrollWorker;
use Carbon\Carbon;

/**
 * No-Pay Leave (NPL) calculation.
 *
 * NPL is charged against the month the leave was actually taken, using that
 * month's own daily rate:
 *
 *     NPL Deduction = (Monthly Salary / Days in NPL Month) x NPL Days
 *
 * capped at the monthly salary, so a whole month of NPL costs exactly one
 * month's salary.
 *
 * The divisor is the real length of that calendar month (28/29/30/31), so the
 * same single day of leave costs more in February than in March. Deliberately
 * NOT the payroll month: a January payroll run may carry NPL for February.
 *
 * Legacy NPL transactions (those with no per-month breakdown) predate this rule
 * and are still valued at the old flat "salary / 26" rate. See
 * PayrollWorker::getTotalNplAttribute().
 */
class NplCalculatorService
{
    /**
     * Divisor used by NPL transactions recorded before the per-month rule.
     */
    public const LEGACY_DIVISOR = 26;

    /**
     * How many months back a user may charge NPL against.
     */
    public const LOOKBACK_MONTHS = 6;

    /**
     * Fallback monthly salary (statutory minimum for foreign construction
     * workers) when payroll history has nothing to offer.
     */
    public const DEFAULT_MONTHLY_SALARY = 1700.0;

    /**
     * Actual number of days in the given month (handles leap years).
     */
    public function daysInMonth(int $year, int $month): int
    {
        return (int) Carbon::create($year, $month, 1)->daysInMonth;
    }

    /**
     * Daily rate for one NPL month, rounded to sen.
     */
    public function dailyRate(float $monthlySalary, int $year, int $month): float
    {
        $days = $this->daysInMonth($year, $month);

        if ($days <= 0) {
            return 0.0;
        }

        return round($monthlySalary / $days, 2);
    }

    /**
     * Calculate one month's NPL deduction.
     *
     * @return array{npl_year:int, npl_month:int, month_label:string, days_in_month:int, npl_days:float, monthly_salary:float, daily_rate:float, amount:float}
     */
    public function calculateMonth(float $monthlySalary, int $year, int $month, float $nplDays): array
    {
        $daysInMonth = $this->daysInMonth($year, $month);
        $dailyRate = $this->dailyRate($monthlySalary, $year, $month);

        // The daily rate is rounded to sen, so multiplying it back up drifts a
        // few sen off the salary: for RM 1,700, 56.67 x 30 = 1,700.10 and
        // 60.71 x 28 = 1,699.88. A whole month of NPL costs exactly that
        // month's salary, and no month may ever cost more than the salary.
        $monthlySalary = round($monthlySalary, 2);
        $amount = $nplDays >= $daysInMonth
            ? $monthlySalary
            : min(round($dailyRate * $nplDays, 2), $monthlySalary);

        return [
            'npl_year' => $year,
            'npl_month' => $month,
            'month_label' => Carbon::create($year, $month, 1)->format('F Y'),
            'days_in_month' => $daysInMonth,
            'npl_days' => round($nplDays, 1),
            'monthly_salary' => $monthlySalary,
            'daily_rate' => $dailyRate,
            // Round per month before summing, so the stored per-month figures
            // always add up to the displayed total.
            'amount' => $amount,
        ];
    }

    /**
     * Calculate a full multi-month NPL transaction.
     *
     * @param  array<string, float|string>  $daysByMonth  keyed "YYYY-MM" => days
     * @return array{rows:array<int, array>, total_days:float, total_amount:float}
     */
    public function calculate(float $monthlySalary, array $daysByMonth): array
    {
        $rows = [];

        ksort($daysByMonth);

        foreach ($daysByMonth as $monthKey => $days) {
            $days = (float) $days;

            if ($days <= 0) {
                continue;
            }

            [$year, $month] = $this->parseMonthKey($monthKey);

            if ($year === null) {
                continue;
            }

            $rows[] = $this->calculateMonth($monthlySalary, $year, $month, $days);
        }

        return [
            'rows' => $rows,
            'total_days' => round(array_sum(array_column($rows, 'npl_days')), 1),
            'total_amount' => round(array_sum(array_column($rows, 'amount')), 2),
        ];
    }

    /**
     * Months a user may charge NPL against: the anchor month itself plus the
     * previous LOOKBACK_MONTHS, newest first.
     *
     * @return array<int, array{key:string, year:int, month:int, label:string, days_in_month:int}>
     */
    public function selectableMonths(?Carbon $anchor = null, ?int $lookback = null): array
    {
        $anchor = ($anchor ?? Carbon::now())->copy()->startOfMonth();
        $lookback = $lookback ?? self::LOOKBACK_MONTHS;

        $months = [];

        for ($i = 0; $i <= $lookback; $i++) {
            $date = $anchor->copy()->subMonths($i);

            $months[] = [
                'key' => $date->format('Y-m'),
                'year' => (int) $date->year,
                'month' => (int) $date->month,
                'label' => $date->format('F Y'),
                'days_in_month' => (int) $date->daysInMonth,
            ];
        }

        return $months;
    }

    /**
     * Resolve a worker's FULL monthly salary from their payroll history,
     * falling back to the statutory minimum.
     *
     * NPL is priced at salary / days in the leave month, so this must be a
     * whole month's pay. A pro-rated row (a joiner, a leaver, a renewal month)
     * holds only part of it, and pricing against one charged leave at a
     * fraction of the real rate: Dec 2026 NPL was priced off a 10-of-31-day
     * row, RM 18.28 a day instead of RM 56.67. So use the latest full-month
     * row; a worker with only pro-rated history has their latest pro-rated
     * row scaled back up to a full month.
     */
    public function resolveMonthlySalary(int $workerId, ?string $clabNo = null): float
    {
        $history = fn () => PayrollWorker::query()
            ->where('worker_id', $workerId)
            ->where('basic_salary', '>', 0)
            ->when($clabNo, function ($query) use ($clabNo) {
                $query->whereHas('payrollSubmission', function ($q) use ($clabNo) {
                    $q->where('contractor_clab_no', $clabNo);
                });
            })
            ->latest('id');

        $fullMonth = $history()
            ->where(fn ($q) => $q->where('is_pro_rated', false)->orWhereNull('is_pro_rated'))
            ->value('basic_salary');

        if ($fullMonth !== null) {
            return (float) $fullMonth;
        }

        $proRated = $history()
            ->where('is_pro_rated', true)
            ->where('days_worked', '>', 0)
            ->where('total_days_in_month', '>', 0)
            ->first(['basic_salary', 'days_worked', 'total_days_in_month']);

        if ($proRated !== null) {
            // The pro-rated pay was rounded to sen, so scaling it back drifts a
            // few sen (548.39 x 31 / 10 = 1,700.01). Monthly salaries are whole
            // ringgit (RM 1,700 or RM 2,500), so round to the ringgit.
            return round(
                (float) $proRated->basic_salary * $proRated->total_days_in_month / $proRated->days_worked
            );
        }

        return self::DEFAULT_MONTHLY_SALARY;
    }

    /**
     * A transaction's per-month breakdown in the shape syncDetails() accepts,
     * so it can be carried across when the transaction is copied (OT entry →
     * payroll, or one payroll record → another). Non-NPL transactions and
     * legacy NPL without a breakdown yield no rows.
     */
    public function detailRows($transaction): array
    {
        if ($transaction->type !== 'npl') {
            return [];
        }

        return $transaction->nplDetails->map(fn ($detail) => [
            'npl_year' => $detail->npl_year,
            'npl_month' => $detail->npl_month,
            'days_in_month' => $detail->days_in_month,
            'npl_days' => (float) $detail->npl_days,
            'monthly_salary' => (float) $detail->monthly_salary,
            'daily_rate' => (float) $detail->daily_rate,
            'amount' => (float) $detail->amount,
        ])->all();
    }

    /**
     * Replace a transaction's per-month breakdown with the given rows.
     *
     * Accepts either MonthlyOTEntryTransaction or PayrollWorkerTransaction (both
     * use the HasNplMonthDetails trait). Passing no rows leaves the transaction
     * with no breakdown, which is how legacy NPL records are represented.
     *
     * @param  array<int, array>  $rows  as produced by calculate()
     */
    public function syncDetails($transaction, array $rows): void
    {
        if ($transaction->type !== 'npl') {
            return;
        }

        $transaction->nplDetails()->delete();

        foreach ($rows as $row) {
            if (empty($row['npl_year']) || empty($row['npl_month'])) {
                continue;
            }

            $transaction->nplDetails()->create([
                'npl_year' => $row['npl_year'],
                'npl_month' => $row['npl_month'],
                'days_in_month' => $row['days_in_month'],
                'npl_days' => $row['npl_days'],
                'monthly_salary' => $row['monthly_salary'],
                'daily_rate' => $row['daily_rate'],
                'amount' => $row['amount'],
            ]);
        }
    }

    /**
     * Delete a transaction relation together with any NPL breakdown rows.
     *
     * A plain `$relation->delete()` is a mass delete: it fires no model events,
     * so the polymorphic detail rows would be left orphaned.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\Relation  $relation
     */
    public function deleteTransactionsWithDetails($relation): void
    {
        foreach ((clone $relation)->where('type', 'npl')->get() as $transaction) {
            $transaction->nplDetails()->delete();
        }

        $relation->delete();
    }

    /**
     * Parse an NPL month as typed into the Excel import.
     *
     * The documented format is "Jul-2025", but spreadsheets are permissive and
     * Excel silently converts month-year text into a real date, so a raw serial
     * number or a full date string can arrive here too.
     *
     * @param  mixed  $value  cell value, already trimmed by the caller
     * @return array{0:?int, 1:?int} [year, month], or [null, null] if unparseable
     */
    public function parseNplMonthInput($value): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }

        // Excel stored it as a date serial (e.g. 45839) rather than text.
        // Bounded to 2000-01-01..2100-01-01 so a bare year like "2026" is not
        // mistaken for a serial (serial 2026 would be July 1905).
        if (is_numeric($value) && (float) $value >= 36526 && (float) $value <= 73051) {
            try {
                $date = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value);

                return [(int) $date->format('Y'), (int) $date->format('n')];
            } catch (\Exception $e) {
                return [null, null];
            }
        }

        $text = trim((string) $value);

        // Normalise separators: "Jul/2025" and "Jul 2025" behave like "Jul-2025".
        $text = preg_replace('/[\s\/\.]+/', '-', $text);

        // Already a "YYYY-MM" key.
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $text, $m)) {
            $month = (int) $m[2];

            return ($month >= 1 && $month <= 12) ? [(int) $m[1], $month] : [null, null];
        }

        // Numeric "MM-YYYY".
        if (preg_match('/^(\d{1,2})-(\d{4})$/', $text, $m)) {
            $month = (int) $m[1];

            return ($month >= 1 && $month <= 12) ? [(int) $m[2], $month] : [null, null];
        }

        // Month name with a 2- or 4-digit year: "Jul-2025", "July-25".
        if (preg_match('/^([A-Za-z]+)-(\d{2,4})$/', $text, $m)) {
            $month = $this->monthNumberFromName($m[1]);

            if ($month === null) {
                return [null, null];
            }

            $year = (int) $m[2];

            if ($year < 100) {
                $year += 2000;
            }

            return [$year, $month];
        }

        // A bare number carries no month ("2026" is a year, not a period), and
        // Carbon would read it as a time. Reject rather than guess.
        if (preg_match('/^\d+$/', $text)) {
            return [null, null];
        }

        // Anything else Carbon can make sense of (e.g. a full date like
        // "01-Jul-2026"). Carbon is too permissive on its own — it reads a bare
        // "Jul" as the current year and a bare "2026" as the time 20:26 — so
        // only trust it when the input actually carried the year it returned.
        try {
            $date = Carbon::parse($text);
        } catch (\Exception $e) {
            return [null, null];
        }

        if (! preg_match('/\d{4}/', $text) || ! str_contains($text, (string) $date->year)) {
            return [null, null];
        }

        return [(int) $date->year, (int) $date->month];
    }

    /**
     * Month number from a month name or abbreviation.
     *
     * Matched on the first three letters, so both the abbreviation and the full
     * name work ("Jul" and "July", "Ogos" and "Ogo"). Bahasa Malaysia names are
     * accepted alongside English, since clients type either.
     */
    protected function monthNumberFromName(string $name): ?int
    {
        $name = strtolower(substr($name, 0, 3));

        $months = [
            // English
            'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
            'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8,
            'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
            // Bahasa Malaysia (only those that differ from the English form)
            'mac' => 3, 'mei' => 5, 'ogo' => 8, 'okt' => 10, 'dis' => 12,
        ];

        return $months[$name] ?? null;
    }

    /**
     * Split a "YYYY-MM" key into its parts.
     *
     * @return array{0:?int, 1:?int}
     */
    public function parseMonthKey(string $monthKey): array
    {
        if (! preg_match('/^(\d{4})-(\d{1,2})$/', $monthKey, $matches)) {
            return [null, null];
        }

        $month = (int) $matches[2];

        if ($month < 1 || $month > 12) {
            return [null, null];
        }

        return [(int) $matches[1], $month];
    }
}
