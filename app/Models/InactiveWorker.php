<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * InactiveWorker Model
 *
 * A worker deactivated at ONE contractor. The worker goes back to CLAB, which
 * may later contract them to another contractor, so a mark only hides the
 * worker at the contractor it was made for — never at another one.
 *
 * Deactivating also ends the worker's contract with that contractor
 * (con_end_new, see ContractTerminationService); contract_end_date and
 * ended_contracts record what was written there so Reactivate can undo it.
 * Marks made before that change have neither.
 */
class InactiveWorker extends Model
{
    protected $fillable = [
        'worker_id',
        'worker_name',
        'worker_passport',
        'contractor_clab_no',
        'reason',
        'contract_end_date',
        'ended_contracts',
        'deactivated_by',
        'deactivated_at',
    ];

    protected $casts = [
        'deactivated_at' => 'datetime',
        'contract_end_date' => 'date',
        'ended_contracts' => 'array',
    ];

    /**
     * Get the user who deactivated this worker
     */
    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deactivated_by');
    }

    /**
     * Whether the worker is deactivated at this contractor.
     */
    public static function isInactiveAt(string $workerId, ?string $clabNo): bool
    {
        return $clabNo !== null && $clabNo !== ''
            && self::where('worker_id', $workerId)->where('contractor_clab_no', $clabNo)->exists();
    }

    /**
     * Worker IDs deactivated at one contractor.
     *
     * @return array<int, string>
     */
    public static function idsForContractor(?string $clabNo): array
    {
        if ($clabNo === null || $clabNo === '') {
            return [];
        }

        return self::where('contractor_clab_no', $clabNo)->pluck('worker_id')->all();
    }

    /**
     * Every (worker, contractor) mark, keyed "workerId|clabNo" for quick lookups
     * when one list spans several contractors. Use pairKey() to build the key.
     *
     * @return array<string, true>
     */
    public static function markedPairs(): array
    {
        return self::query()
            ->get(['worker_id', 'contractor_clab_no'])
            ->mapWithKeys(fn ($mark) => [self::pairKey($mark->worker_id, $mark->contractor_clab_no) => true])
            ->all();
    }

    public static function pairKey(mixed $workerId, ?string $clabNo): string
    {
        return $workerId.'|'.$clabNo;
    }

    /**
     * Deactivate a worker at one contractor.
     */
    public static function deactivate(
        string $workerId,
        string $workerName,
        ?string $workerPassport,
        ?string $contractorClabNo,
        ?string $reason,
        int $deactivatedBy,
        ?string $contractEndDate = null,
        array $endedContracts = []
    ): self {
        return self::create([
            'worker_id' => $workerId,
            'worker_name' => $workerName,
            'worker_passport' => $workerPassport,
            'contractor_clab_no' => $contractorClabNo,
            'reason' => $reason,
            'contract_end_date' => $contractEndDate,
            'ended_contracts' => $endedContracts,
            'deactivated_by' => $deactivatedBy,
            'deactivated_at' => now(),
        ]);
    }
}
