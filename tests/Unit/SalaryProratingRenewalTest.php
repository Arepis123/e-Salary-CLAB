<?php

use App\Models\ContractWorker;
use App\Services\SalaryProratingService;

/**
 * A contract renewal is a NEW contract row: the old contract ends mid-month and
 * the new one starts mid-month (often overlapping by a few days). Payroll used
 * to pro-rate against one of the two rows only, so a worker who worked the whole
 * renewal month was billed for part of it (Dec 2026: 24 of 31 days).
 *
 * Contracts are built in memory: these tests never touch a database.
 */
function contract(string $start, string $end, ?string $endNew = null, string $worker = '140281', string $clab = 'CLAB000137'): ContractWorker
{
    return new ContractWorker([
        'con_ctr_clab_no' => $clab,
        'con_wkr_id' => $worker,
        'con_start' => $start,
        'con_end' => $end,
        'con_end_new' => $endNew,
    ]);
}

it('bills the full renewal month when the new contract overlaps the old one', function () {
    // Real Dec 2026 pattern: old ends 10 Dec, new starts 8 Dec
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        contract('2025-12-10', '2026-12-10'),
        contract('2026-12-08', '2027-12-07'),
    ], 12, 2026);

    expect($result['pro_rated_salary'])->toBe(1700.0)
        ->and($result['days_worked'])->toBe(31)
        ->and($result['is_pro_rated'])->toBeFalse()
        ->and($result['notes'])->toBe('Full month salary');
});

it('bills the full renewal month when the new contract starts the day after the old one ends', function () {
    // Real Nov 2026 pattern: old ends 25 Nov, new starts 26 Nov
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        contract('2026-11-26', '2027-11-25'),
        contract('2025-12-01', '2026-11-25'),
    ], 11, 2026);

    expect($result['pro_rated_salary'])->toBe(1700.0)
        ->and($result['days_worked'])->toBe(30);
});

it('still leaves a real gap between contracts unpaid', function () {
    // Old ends 9 Dec, new starts 20 Dec: 10-19 Dec not covered (10 days)
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        contract('2025-12-10', '2026-12-09'),
        contract('2026-12-20', '2027-12-19'),
    ], 12, 2026);

    expect($result['days_worked'])->toBe(21)
        ->and($result['pro_rated_salary'])->toBe(round(1700 / 31 * 21, 2))
        ->and($result['is_pro_rated'])->toBeTrue()
        ->and($result['notes'])->toBe('Ended 09/12/2026, Started 20/12/2026 (21 of 31 days)');
});

it('matches the single-contract calculation when there is no renewal', function (string $start, string $end) {
    $service = new SalaryProratingService;

    expect($service->calculateProratedSalaryForContracts([contract($start, $end)], 12, 2026))
        ->toBe($service->calculateProratedSalary(
            \Carbon\Carbon::parse($start),
            \Carbon\Carbon::parse($end),
            12,
            2026
        ));
})->with([
    'full month' => ['2026-01-01', '2027-01-01'],
    'starts mid-month' => ['2026-12-08', '2027-12-07'],
    'ends mid-month' => ['2025-12-10', '2026-12-10'],
]);

it('uses the early end date and ignores contracts outside the month', function () {
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        contract('2025-01-01', '2025-12-31'),              // last year, ignored
        contract('2026-01-01', '2026-12-31', '2026-12-15'), // transferred out on the 15th
    ], 12, 2026);

    expect($result['days_worked'])->toBe(15);
});

it('reports no salary when no contract touches the month', function () {
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        contract('2027-01-08', '2028-01-07'), // renewal entered in advance
    ], 12, 2026);

    expect($result['pro_rated_salary'])->toBe(0.0)
        ->and($result['days_worked'])->toBe(0);
});

it('accepts plain query rows as well as models', function () {
    $result = (new SalaryProratingService)->calculateProratedSalaryForContracts([
        (object) ['con_start' => '2025-12-17', 'con_end' => '2026-12-17', 'con_end_new' => null],
        (object) ['con_start' => '2026-12-15', 'con_end' => '2027-12-14', 'con_end_new' => null],
    ], 12, 2026);

    expect($result['days_worked'])->toBe(31);
});

it('does not waive a renewal month when the new contract starts after the cut-off', function () {
    $service = new SalaryProratingService;

    // New contract starts on the 20th, but the old one covers the 1st-19th
    $renewal = [contract('2025-12-20', '2026-12-19'), contract('2026-12-20', '2027-12-19')];

    expect($service->isFirstMonthWaivedForContracts($renewal, 12, 2026))->toBeFalse()
        // ...while a genuinely new worker starting on the 20th is still waived
        ->and($service->isFirstMonthWaivedForContracts([contract('2026-12-20', '2027-12-19')], 12, 2026))->toBeTrue();
});

it('lists waived workers per worker, not per contract row', function () {
    $ids = (new SalaryProratingService)->firstMonthWaivedWorkerIds(collect([
        // Renewed worker: new row starts after the cut-off, old row covers the month
        contract('2025-12-20', '2026-12-19', null, '1'),
        contract('2026-12-20', '2027-12-19', null, '1'),
        // New worker starting after the cut-off
        contract('2026-12-18', '2027-12-17', null, '2'),
        // Same worker ID under another contractor that started earlier does not
        // stop this contractor's first month from being waived
        contract('2026-12-18', '2027-12-17', null, '3', 'CLAB_A'),
        contract('2026-01-01', '2027-01-01', null, '3', 'CLAB_B'),
    ]), 12, 2026);

    expect($ids->all())->toBe(['2', '3']);
});
