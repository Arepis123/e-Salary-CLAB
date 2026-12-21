<?php

namespace App\Services;

use App\Models\ContractWorker;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ends a worker's contracts with ONE contractor by writing the early
 * termination date (con_end_new) into the worker database.
 *
 * This is the only place the payroll system writes to contract_worker. It is
 * used when an admin deactivates a worker: the worker goes back to CLAB, which
 * later gives them a new contract with another contractor. Contracts with any
 * other contractor are never touched.
 */
class ContractTerminationService
{
    /**
     * Set con_end_new = $endDate on every contract the worker has with
     * $clabNo that would otherwise run past $endDate. That includes a renewal
     * that has not started yet: it ends before it starts, which the payroll
     * treats as a contract that never ran.
     *
     * @return array<int, array{con_id: int, previous_con_end_new: ?string}> what was changed, for undo
     */
    public function endContractsAtContractor(int|string $workerId, string $clabNo, string $endDate): array
    {
        $endDate = Carbon::parse($endDate)->toDateString();

        $ended = DB::connection('worker_db')->transaction(function () use ($workerId, $clabNo, $endDate) {
            $contracts = DB::connection('worker_db')->table('contract_worker')
                ->where('con_wkr_id', $workerId)
                ->where('con_ctr_clab_no', $clabNo)
                ->whereRaw(ContractWorker::effectiveEndSql().' > ?', [$endDate])
                ->lockForUpdate()
                ->get(['con_id', 'con_end_new']);

            $ended = [];

            foreach ($contracts as $contract) {
                DB::connection('worker_db')->table('contract_worker')
                    ->where('con_id', $contract->con_id)
                    ->update(['con_end_new' => $endDate]);

                $ended[] = [
                    'con_id' => (int) $contract->con_id,
                    'previous_con_end_new' => $this->dateOrNull($contract->con_end_new),
                ];
            }

            return $ended;
        });

        $this->forgetContractorCache($clabNo, array_column($ended, 'con_id'));

        return $ended;
    }

    /**
     * Undo endContractsAtContractor(). A contract is put back only while it
     * still carries the date written then: if the managing system has changed
     * it since, its value wins and the contract is reported as skipped.
     *
     * @param  array<int, array{con_id: int, previous_con_end_new: ?string}>  $ended
     * @return array{restored: int[], skipped: int[]} contract ids
     */
    public function restoreContracts(array $ended, string $endDate, string $clabNo): array
    {
        $endDate = Carbon::parse($endDate)->toDateString();
        $restored = [];
        $skipped = [];

        DB::connection('worker_db')->transaction(function () use ($ended, $endDate, &$restored, &$skipped) {
            foreach ($ended as $contract) {
                $updated = DB::connection('worker_db')->table('contract_worker')
                    ->where('con_id', $contract['con_id'])
                    ->where('con_end_new', $endDate)
                    ->update(['con_end_new' => $contract['previous_con_end_new'] ?? null]);

                if ($updated === 1) {
                    $restored[] = (int) $contract['con_id'];
                } else {
                    $skipped[] = (int) $contract['con_id'];
                }
            }
        });

        $this->forgetContractorCache($clabNo, $restored);

        return ['restored' => $restored, 'skipped' => $skipped];
    }

    protected function dateOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '' || str_starts_with((string) $value, '0000-00-00')) {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }

    /**
     * Contract lists are cached per contractor (ContractWorkerService).
     */
    protected function forgetContractorCache(string $clabNo, array $contractIds = []): void
    {
        foreach ($contractIds as $contractId) {
            Cache::forget("contract_worker:{$contractId}");
        }

        Cache::forget("contracted_workers:contractor:{$clabNo}");
        Cache::forget("contracted_workers:contractor:{$clabNo}:active_only");
        Cache::forget("contract_workers:contractor:{$clabNo}");
        Cache::forget("contract_workers:contractor:{$clabNo}:active");
        Cache::forget('contract_workers:active');
        Cache::forget('contract_workers:statistics');
        Cache::forget('contracted_contractors:active');
    }
}
