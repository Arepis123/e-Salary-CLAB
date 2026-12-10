<?php

use App\Models\MonthlyOTEntryTransaction;
use App\Models\PayrollWorkerTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Restate full-month NPL rows saved before NplCalculatorService capped them.
 *
 * A whole month of NPL was valued as rounded daily rate x days, which drifts a
 * few sen off the salary (RM 1,700 over a 30-day month: 56.67 x 30 = 1,700.10).
 * It now costs exactly the monthly salary.
 *
 * Only rows whose payroll has not been approved or paid are corrected, so no
 * figure a client has already been billed for changes. An OT entry row and its
 * payroll copy follow the same rule, so they stay in step and raise no drift.
 */
return new class extends Migration
{
    /**
     * Payroll statuses whose figures are still open to change.
     */
    private const OPEN_STATUSES = ['draft', 'submitted'];

    public function up(): void
    {
        $rows = DB::table('npl_month_details')
            ->whereColumn('npl_days', '>=', 'days_in_month')
            ->whereColumn('amount', '<>', 'monthly_salary')
            ->get();

        foreach ($rows as $row) {
            if (! $this->isOpen($row)) {
                continue;
            }

            DB::table('npl_month_details')
                ->where('id', $row->id)
                ->update(['amount' => $row->monthly_salary, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Data correction only: the old amounts were wrong and are not restored.
    }

    /**
     * Whether the payroll this NPL row belongs to is still open to change.
     */
    private function isOpen(object $row): bool
    {
        if ($row->nplable_type === PayrollWorkerTransaction::class) {
            $status = DB::table('payroll_worker_transactions as t')
                ->join('payroll_workers as w', 'w.id', '=', 't.payroll_worker_id')
                ->join('payroll_submissions as s', 's.id', '=', 'w.payroll_submission_id')
                ->where('t.id', $row->nplable_id)
                ->value('s.status');

            return in_array($status, self::OPEN_STATUSES, true);
        }

        if ($row->nplable_type === MonthlyOTEntryTransaction::class) {
            $entry = DB::table('monthly_ot_entry_transactions as t')
                ->join('monthly_ot_entries as e', 'e.id', '=', 't.monthly_ot_entry_id')
                ->where('t.id', $row->nplable_id)
                ->select('e.status', 'e.contractor_clab_no', 'e.submission_month', 'e.submission_year')
                ->first();

            if (! $entry) {
                return false;
            }

            if ($entry->status === 'draft') {
                return true;
            }

            // Submitted entries were copied into the payroll they are paid in.
            $status = DB::table('payroll_submissions')
                ->where('contractor_clab_no', $entry->contractor_clab_no)
                ->where('month', $entry->submission_month)
                ->where('year', $entry->submission_year)
                ->value('status');

            return $status === null || in_array($status, self::OPEN_STATUSES, true);
        }

        return false;
    }
};
