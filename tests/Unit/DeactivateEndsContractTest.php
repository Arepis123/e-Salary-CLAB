<?php

use App\Models\ContractWorker;
use App\Models\InactiveWorker;
use App\Services\ContractTerminationService;
use App\Services\SalaryProratingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Deactivating a worker at a contractor ends the worker's contract(s) with
 * that contractor (con_end_new) and hides them there only. CLAB later gives
 * the worker a new contract with another contractor, which must bill them
 * normally.
 */

uses(Tests\TestCase::class);

beforeEach(function () {
    fakePayrollDatabases();
});

function contractEndNew(int $contractId): ?string
{
    return DB::connection('worker_db')->table('contract_worker')->where('con_id', $contractId)->value('con_end_new');
}

test('deactivating ends only the worker\'s contracts with that contractor', function () {
    $expiredBefore = addContract('CLAB-A', 1, '2025-12-05', '2026-12-05');
    $renewal = addContract('CLAB-A', 1, '2026-12-03', '2027-12-02');
    $notStarted = addContract('CLAB-A', 1, '2026-12-20', '2027-12-19');
    $laterEndNew = addContract('CLAB-A', 1, '2026-12-01', '2027-11-30', '2026-12-31');
    $otherContractor = addContract('CLAB-B', 1, '2026-12-14', '2027-12-13');
    $otherWorker = addContract('CLAB-A', 2, '2026-01-01', '2027-01-01');

    $ended = app(ContractTerminationService::class)->endContractsAtContractor(1, 'CLAB-A', '2026-12-13');

    expect(collect($ended)->sortBy('con_id')->values()->all())->toBe([
        ['con_id' => $renewal, 'previous_con_end_new' => null],
        ['con_id' => $notStarted, 'previous_con_end_new' => null],
        ['con_id' => $laterEndNew, 'previous_con_end_new' => '2026-12-31'],
    ]);

    expect(contractEndNew($renewal))->toBe('2026-12-13')
        ->and(contractEndNew($notStarted))->toBe('2026-12-13')
        ->and(contractEndNew($laterEndNew))->toBe('2026-12-13')
        // Already over by then, another contractor, another worker: untouched
        ->and(contractEndNew($expiredBefore))->toBeNull()
        ->and(contractEndNew($otherContractor))->toBeNull()
        ->and(contractEndNew($otherWorker))->toBeNull();
});

test('reactivating puts the end dates back unless SKIM changed them since', function () {
    $renewal = addContract('CLAB-A', 1, '2026-12-03', '2027-12-02');
    $laterEndNew = addContract('CLAB-A', 1, '2026-12-01', '2027-11-30', '2026-12-31');
    $changedSince = addContract('CLAB-A', 1, '2026-12-20', '2027-12-19');

    $service = app(ContractTerminationService::class);
    $ended = $service->endContractsAtContractor(1, 'CLAB-A', '2026-12-13');

    // The managing system moves one of them afterwards: its value wins
    DB::connection('worker_db')->table('contract_worker')->where('con_id', $changedSince)->update(['con_end_new' => '2026-12-25']);

    $result = $service->restoreContracts($ended, '2026-12-13', 'CLAB-A');

    expect($result['restored'])->toEqualCanonicalizing([$renewal, $laterEndNew])
        ->and($result['skipped'])->toBe([$changedSince])
        ->and(contractEndNew($renewal))->toBeNull()
        ->and(contractEndNew($laterEndNew))->toBe('2026-12-31')
        ->and(contractEndNew($changedSince))->toBe('2026-12-25');
});

test('a contract that ends before it starts never runs', function () {
    // Worker left on 13/12; the renewal due on 17/12 was ended before it began
    addContract('CLAB-A', 1, '2025-12-19', '2026-12-19', '2026-12-13');
    $cancelled = addContract('CLAB-A', 1, '2026-12-17', '2027-12-16', '2026-12-13');

    $december = ContractWorker::where('con_wkr_id', 1)
        ->endsOnOrAfter('2026-12-01')
        ->where('con_start', '<=', '2026-12-31')
        ->get();

    expect($december->pluck('con_id')->all())->not->toContain($cancelled);

    $pay = app(SalaryProratingService::class)->calculateProratedSalaryForContracts(
        ContractWorker::where('con_wkr_id', 1)->get(),
        12,
        2026,
        1700
    );

    expect($pay['days_worked'])->toBe(13)
        ->and($pay['pro_rated_salary'])->toBe(round(1700 / 31 * 13, 2));
});

test('a mark only hides the worker at the contractor it was made for', function () {
    InactiveWorker::deactivate('1', 'WORKER ONE', 'P1', 'CLAB-A', 'BACK TO TC', 1, '2026-12-13', []);

    expect(InactiveWorker::idsForContractor('CLAB-A'))->toBe(['1'])
        ->and(InactiveWorker::idsForContractor('CLAB-B'))->toBe([])
        ->and(InactiveWorker::isInactiveAt('1', 'CLAB-A'))->toBeTrue()
        ->and(InactiveWorker::isInactiveAt('1', 'CLAB-B'))->toBeFalse()
        ->and(InactiveWorker::markedPairs())->toBe(['1|CLAB-A' => true]);

    // The same worker can later be deactivated at another contractor too
    InactiveWorker::deactivate('1', 'WORKER ONE', 'P1', 'CLAB-B', null, 1, '2027-01-31', []);

    expect(InactiveWorker::isInactiveAt('1', 'CLAB-B'))->toBeTrue();
});

test('a worker deactivated on 13/12 is not in that contractor\'s December payroll, but is in the new contractor\'s', function () {
    foreach (['CLAB-A', 'CLAB-B'] as $clabNo) {
        DB::table('users')->insert(['name' => $clabNo, 'role' => 'client', 'contractor_clab_no' => $clabNo]);
    }

    DB::connection('worker_db')->table('workers')->insert([
        ['wkr_id' => 1, 'wkr_name' => 'MOVED WORKER', 'wkr_passno' => 'P1', 'wkr_currentemp' => 'CLAB-B', 'wkr_salary' => 1700],
        ['wkr_id' => 2, 'wkr_name' => 'STAYING WORKER', 'wkr_passno' => 'P2', 'wkr_currentemp' => 'CLAB-A', 'wkr_salary' => 1700],
    ]);
    addContract('CLAB-A', 1, '2026-09-16', '2027-09-16');
    addContract('CLAB-A', 2, '2026-09-16', '2027-09-16');

    // Admin deactivates MOVED WORKER at CLAB-A, last working day 13/12
    $ended = app(ContractTerminationService::class)->endContractsAtContractor(1, 'CLAB-A', '2026-12-13');

    // Without the mark the end date alone would still bill 1-13 Dec at CLAB-A
    Artisan::call('payroll:auto-submit', ['--month' => 12, '--year' => 2026, '--contractor' => 'CLAB-A', '--dry-run' => true]);
    expect(Artisan::output())->toContain('MOVED WORKER: RM '.round(1700 / 31 * 13, 2));

    InactiveWorker::deactivate('1', 'MOVED WORKER', 'P1', 'CLAB-A', 'BACK TO TC', 1, '2026-12-13', $ended);

    // CLAB later gives the worker a new contract with CLAB-B from 14/12
    addContract('CLAB-B', 1, '2026-12-14', '2027-12-13');

    Artisan::call('payroll:auto-submit', ['--month' => 12, '--year' => 2026, '--contractor' => 'CLAB-A', '--dry-run' => true]);
    $clabA = Artisan::output();

    Artisan::call('payroll:auto-submit', ['--month' => 12, '--year' => 2026, '--contractor' => 'CLAB-B', '--dry-run' => true]);
    $clabB = Artisan::output();

    expect($clabA)->toContain('Would submit CLAB-A with 1 worker(s)')
        ->and($clabA)->toContain('STAYING WORKER: RM 1700')
        ->and($clabA)->not->toContain('MOVED WORKER')
        ->and($clabB)->toContain('Would submit CLAB-B with 1 worker(s)')
        ->and($clabB)->toContain('MOVED WORKER: RM '.round(1700 / 31 * 18, 2));
});
