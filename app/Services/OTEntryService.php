<?php

namespace App\Services;

use App\Models\ContractorWindowSetting;
use App\Models\MonthlyOTEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class OTEntryService
{
    /**
     * Check if current date is within OT entry window (1-15)
     */
    public function isWithinEntryWindow(?Carbon $date = null): bool
    {
        $checkDate = $date ?? now();

        return $checkDate->day >= 1 && $checkDate->day <= 15;
    }

    /**
     * Check if contractor window is open (manual override or date-based)
     * This replaces the simple isWithinEntryWindow check
     */
    public function isContractorWindowOpen(string $clabNo, ?Carbon $date = null): bool
    {
        // Check cache first for performance
        return Cache::remember("contractor_window:{$clabNo}", 300, function () use ($clabNo, $date) {
            $setting = ContractorWindowSetting::where('contractor_clab_no', $clabNo)->first();

            // If manual override exists, use it
            if ($setting && $setting->is_window_open) {
                return true;
            }

            // If custom date range exists, check it
            if ($setting && $setting->custom_start_date && $setting->custom_end_date) {
                $checkDate = $date ?? now();

                return $checkDate->between($setting->custom_start_date, $setting->custom_end_date);
            }

            // Fall back to default 1-15 rule
            return $this->isWithinEntryWindow($date);
        });
    }

    /**
     * Get window status for contractor with detailed info
     */
    public function getContractorWindowStatus(string $clabNo): array
    {
        $setting = ContractorWindowSetting::where('contractor_clab_no', $clabNo)->first();
        $isOpen = $this->isContractorWindowOpen($clabNo);
        $defaultWindowOpen = $this->isWithinEntryWindow();

        return [
            'is_open' => $isOpen,
            'is_manually_controlled' => $setting && $setting->is_window_open,
            'is_default_window_open' => $defaultWindowOpen,
            'setting' => $setting,
            'can_enter_ot' => $isOpen,
            'can_submit_transactions' => $isOpen,
        ];
    }

    /**
     * Get the entry period details
     * If today is Dec 5th, entries are for November
     */
    public function getEntryPeriod(?Carbon $date = null): array
    {
        $today = $date ?? now();
        $entryFor = $today->copy()->startOfMonth()->subMonth();

        $windowStart = $today->copy()->startOfMonth();
        $windowEnd = $today->copy()->startOfMonth()->addDays(14)->endOfDay(); // 15th 23:59:59

        $daysRemaining = 0;
        if ($this->isWithinEntryWindow($today)) {
            $daysRemaining = 15 - $today->day + 1;
        }

        return [
            'entry_month' => $entryFor->month,
            'entry_year' => $entryFor->year,
            'entry_month_name' => $entryFor->format('F Y'),
            'submission_month' => $today->month,
            'submission_year' => $today->year,
            'submission_month_name' => $today->format('F Y'),
            'window_start' => $windowStart,
            'window_end' => $windowEnd,
            'days_remaining' => $daysRemaining,
            'is_within_window' => $this->isWithinEntryWindow($today),
            'window_status' => $this->getWindowStatus($today),
        ];
    }

    /**
     * Get window status: 'open', 'closed', or 'upcoming'
     */
    public function getWindowStatus(?Carbon $date = null): string
    {
        $checkDate = $date ?? now();

        if ($this->isWithinEntryWindow($checkDate)) {
            return 'open';
        }

        return 'closed';
    }

    /**
     * Get or create OT entries for a contractor for the current entry period.
     * Only returns entries for workers with active contracts (effective end
     * date >= today, so early-terminated contracts are excluded).
     */
    public function getOrCreateEntriesForContractor(string $clabNo): Collection
    {
        $period = $this->getEntryPeriod();

        // Get IDs of currently active workers for this contractor
        $manuallyInactiveIds = array_merge(
            \App\Models\InactiveWorker::idsForContractor($clabNo),
            // OT entered now is paid in this submission month, so skip workers paused from it
            \App\Models\PayrollException::getExceptedWorkerIds($period['submission_month'], $period['submission_year'])
        );

        $activeWorkerIds = \App\Models\ContractWorker::where('con_ctr_clab_no', $clabNo)
            ->active()
            ->whereNotIn('con_wkr_id', $manuallyInactiveIds)
            ->pluck('con_wkr_id')
            ->unique()
            ->toArray();

        if (empty($activeWorkerIds)) {
            return collect();
        }

        // Get existing entries only for currently active workers
        $existingEntries = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->whereIn('worker_id', $activeWorkerIds)->get();

        // Find active workers who don't yet have an entry for this period
        $existingWorkerIds = $existingEntries->pluck('worker_id')->toArray();
        $missingWorkerIds = array_diff($activeWorkerIds, $existingWorkerIds);

        if (empty($missingWorkerIds)) {
            return $existingEntries;
        }

        // Create entries for active workers not yet in this period
        $workers = \App\Models\Worker::whereIn('wkr_id', $missingWorkerIds)->get();
        $newEntries = collect();

        foreach ($workers as $worker) {
            $entry = MonthlyOTEntry::create([
                'contractor_clab_no' => $clabNo,
                'worker_id' => $worker->wkr_id,
                'worker_name' => $worker->wkr_name,
                'worker_passport' => $worker->wkr_passno ?? 'N/A',
                'entry_month' => $period['entry_month'],
                'entry_year' => $period['entry_year'],
                'submission_month' => $period['submission_month'],
                'submission_year' => $period['submission_year'],
                'ot_normal_hours' => 0,
                'ot_rest_hours' => 0,
                'ot_public_hours' => 0,
                'status' => 'draft',
            ]);

            $newEntries->push($entry);
        }

        return $existingEntries->merge($newEntries);
    }

    /**
     * Create OT entries for all active workers of a contractor
     */
    protected function createEntriesFromWorkers(string $clabNo, array $period): Collection
    {
        // Get active workers through contract_workers relationship
        $workers = \App\Models\ContractWorker::where('con_ctr_clab_no', $clabNo)
            ->active()
            ->with('worker')
            ->get()
            ->pluck('worker')
            ->filter() // Remove null workers
            ->unique('wkr_id'); // Remove duplicates

        $entries = collect();

        foreach ($workers as $worker) {
            $entry = MonthlyOTEntry::create([
                'contractor_clab_no' => $clabNo,
                'worker_id' => $worker->wkr_id,
                'worker_name' => $worker->wkr_name,
                'worker_passport' => $worker->wkr_passno ?? 'N/A',
                'entry_month' => $period['entry_month'],
                'entry_year' => $period['entry_year'],
                'submission_month' => $period['submission_month'],
                'submission_year' => $period['submission_year'],
                'ot_normal_hours' => 0,
                'ot_rest_hours' => 0,
                'ot_public_hours' => 0,
                'status' => 'draft',
            ]);

            $entries->push($entry);
        }

        return $entries;
    }

    /**
     * Save OT entry (update existing or create new)
     */
    public function saveEntry(array $data): MonthlyOTEntry
    {
        $period = $this->getEntryPeriod();
        $clabNo = $data['contractor_clab_no'];

        // Use contractor-specific window check
        if (! $this->isContractorWindowOpen($clabNo)) {
            throw new \Exception('OT entry window is closed for your contractor. Please contact administrator.');
        }

        if (\App\Models\PayrollException::isExcepted((string) $data['worker_id'], $period['submission_month'], $period['submission_year'])) {
            throw new \Exception("{$data['worker_name']} is excluded from the {$period['submission_month_name']} payroll by administrator. OT cannot be entered.");
        }

        // The entry must already exist: getOrCreateEntriesForContractor() creates
        // one per worker under contract with this contractor. Refusing anything
        // else stops a tampered request from adding another company's worker, and
        // the lock is enforced here rather than trusting the browser's flag.
        $entry = MonthlyOTEntry::where('contractor_clab_no', $data['contractor_clab_no'])
            ->where('worker_id', $data['worker_id'])
            ->where('entry_month', $period['entry_month'])
            ->where('entry_year', $period['entry_year'])
            ->first();

        if (! $entry) {
            throw new \Exception('Worker not found for your company in this OT period. Please reload the page.');
        }

        if ($entry->isLocked()) {
            throw new \Exception("OT for {$entry->worker_name} is locked and can no longer be changed.");
        }

        $guard = app(ClientPayrollInputGuard::class);

        $entry->update(
            [
                'submission_month' => $period['submission_month'],
                'submission_year' => $period['submission_year'],
                // Blank counts as zero; anything non-numeric, negative or above
                // 744 hours (a full month) is rejected.
                'ot_normal_hours' => $guard->hours($data['ot_normal_hours'] ?? 0, $entry->worker_name),
                'ot_rest_hours' => $guard->hours($data['ot_rest_hours'] ?? 0, $entry->worker_name),
                'ot_public_hours' => $guard->hours($data['ot_public_hours'] ?? 0, $entry->worker_name),
                'status' => 'draft',
            ]
        );

        return $entry;
    }

    /**
     * Submit all entries for a contractor (mark as submitted)
     */
    public function submitEntries(string $clabNo): bool
    {
        $period = $this->getEntryPeriod();

        // Use contractor-specific window check
        if (! $this->isContractorWindowOpen($clabNo)) {
            throw new \Exception('OT entry window is closed for your contractor. Please contact administrator.');
        }

        $entries = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->drafts()->get();

        foreach ($entries as $entry) {
            $entry->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);
        }

        return true;
    }

    /**
     * Auto-submit all draft entries for a contractor for a specific period.
     * Bypasses the window check — intended for scheduler/admin use only.
     * Returns the number of entries submitted.
     */
    public function autoSubmitDraftEntries(string $clabNo, int $entryMonth, int $entryYear): int
    {
        $entries = MonthlyOTEntry::forContractorPeriod($clabNo, $entryMonth, $entryYear)
            ->drafts()
            ->get();

        if ($entries->isEmpty()) {
            return 0;
        }

        // Only submit entries for workers whose contract with this contractor
        // was still running during the OT month itself. A contract terminated
        // early (con_end_new — typically a transfer to another contractor)
        // stops here, so the previous contractor is never billed for OT covering
        // a period after the worker left.
        $entryMonthStart = Carbon::create($entryYear, $entryMonth, 1)->startOfMonth();
        $eligibleWorkerIds = \App\Models\ContractWorker::where('con_ctr_clab_no', $clabNo)
            ->whereIn('con_wkr_id', $entries->pluck('worker_id')->unique()->all())
            ->endsOnOrAfter($entryMonthStart)
            ->where('con_start', '<=', $entryMonthStart->copy()->endOfMonth()->toDateString())
            ->pluck('con_wkr_id')
            ->all();

        $submitted = 0;

        foreach ($entries as $entry) {
            if (! in_array($entry->worker_id, $eligibleWorkerIds)) {
                continue;
            }

            $entry->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            $submitted++;
        }

        return $submitted;
    }

    /**
     * Lock all entries after 15th (should be run by scheduler)
     */
    public function lockExpiredEntries(): int
    {
        $today = now();

        // Only lock if it's past the 15th
        if ($today->day <= 15) {
            return 0;
        }

        // Get last month's entry period
        $lastMonth = $today->copy()->startOfMonth()->subMonth();

        // Lock all entries for last month that are still in draft or submitted status
        $count = MonthlyOTEntry::where('entry_month', $lastMonth->month)
            ->where('entry_year', $lastMonth->year)
            ->whereIn('status', ['draft', 'submitted'])
            ->update([
                'status' => 'locked',
                'locked_at' => now(),
            ]);

        return $count;
    }

    /**
     * Get entries for a specific contractor and period (for payroll submission)
     */
    public function getEntriesForPayroll(string $clabNo, int $month, int $year): Collection
    {
        return MonthlyOTEntry::forContractorPeriod($clabNo, $month, $year)
            ->submitted()
            ->get();
    }

    /**
     * Check if contractor has submitted entries for current period
     */
    public function hasSubmittedEntries(string $clabNo): bool
    {
        $period = $this->getEntryPeriod();

        $submittedCount = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->submitted()->count();

        return $submittedCount > 0;
    }

    /**
     * Get submission status for contractor
     */
    public function getSubmissionStatus(string $clabNo): array
    {
        $period = $this->getEntryPeriod();

        $totalEntries = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->count();

        $submittedEntries = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->submitted()->count();

        $draftEntries = MonthlyOTEntry::forContractorPeriod(
            $clabNo,
            $period['entry_month'],
            $period['entry_year']
        )->drafts()->count();

        return [
            'total' => $totalEntries,
            'submitted' => $submittedEntries,
            'drafts' => $draftEntries,
            'is_submitted' => $submittedEntries > 0 && $draftEntries === 0,
            'is_partial' => $draftEntries > 0 && $submittedEntries > 0,
        ];
    }
}
