<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Workers SKIM records as no longer working in Malaysia: sent home (COM),
 * dead, or run away (VDR).
 *
 * SKIM keeps a worker's current sub-status in workers.wkr_transtatus (codes
 * from mst_wkr_availability) and when it happened in wkr_statushistory. Such
 * a worker is left out of every contractor's payroll from the month of that
 * date: CLAB pays their last month manually.
 */
class ExitedWorkerService
{
    /** mst_wkr_availability codes => labels */
    public const EXIT_STATUSES = [
        10 => 'COM/DEPORTED',
        25 => 'COM-RUNAWAY',
        26 => 'COM-UNFIT',
        27 => 'COM-VDR',
        32 => 'COM-REPATRIASI',
        11 => 'DEATH',
        30 => 'RUNAWAY-VDR',
    ];

    /** @var array<string, array{status: int, date: ?string}>|null keyed by worker id */
    protected ?array $exits = null;

    /**
     * Workers to leave out of a payroll month: their exit date is on or before
     * the month's last day. A worker with no recorded date is left out of
     * every month.
     *
     * @return array<int, string>
     */
    public function idsForPeriod(int $month, int $year): array
    {
        $monthEnd = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        return array_map('strval', array_keys(array_filter(
            $this->exits(),
            fn (array $exit) => $exit['date'] === null || $exit['date'] <= $monthEnd
        )));
    }

    /**
     * The worker's exit status label, e.g. COM/DEPORTED, or null if none.
     */
    public function statusLabel(int|string $workerId): ?string
    {
        $exit = $this->exits()[(string) $workerId] ?? null;

        return $exit ? self::EXIT_STATUSES[$exit['status']] : null;
    }

    /**
     * Each exited worker's current exit status and the date it took effect:
     * the incident date of that status in SKIM's history, or the date it was
     * keyed in when no incident date was recorded. Read once per instance: one
     * run covers many contractors.
     *
     * @return array<string, array{status: int, date: ?string}>
     */
    public function exits(): array
    {
        if ($this->exits !== null) {
            return $this->exits;
        }

        $db = DB::connection('worker_db');
        $codes = array_keys(self::EXIT_STATUSES);

        // Only workers who have had a contract here matter; SKIM holds tens of
        // thousands of older records.
        $statuses = $db->table('workers')
            ->whereIn('wkr_transtatus', $codes)
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('contract_worker')
                ->whereColumn('contract_worker.con_wkr_id', 'workers.wkr_id'))
            ->pluck('wkr_transtatus', 'wkr_id')
            ->all();

        $history = $statuses === [] ? collect() : $db->table('wkr_statushistory')
            ->whereIn('hist_wkrid', array_keys($statuses))
            ->whereIn('hist_transtatus', array_map('strval', $codes))
            ->get(['hist_wkrid', 'hist_transtatus', 'hist_incidentdate', 'hist_keyindate'])
            ->groupBy(fn ($row) => (string) $row->hist_wkrid);

        $this->exits = [];
        foreach ($statuses as $workerId => $status) {
            $dates = $history->get((string) $workerId, collect())
                ->filter(fn ($row) => (int) $row->hist_transtatus === (int) $status)
                ->map(fn ($row) => self::validDate($row->hist_incidentdate) ?? self::validDate($row->hist_keyindate))
                ->filter();

            $this->exits[(string) $workerId] = [
                'status' => (int) $status,
                'date' => $dates->max(),
            ];
        }

        return $this->exits;
    }

    /** Y-m-d, or null for SKIM's empty 0000-00-00 dates. */
    protected static function validDate(mixed $value): ?string
    {
        $date = substr((string) $value, 0, 10);

        return $date > '1971-01-01' ? $date : null;
    }
}
