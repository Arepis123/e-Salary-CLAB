<?php

use App\Services\ExitedWorkerService;
use App\Services\MissingSubmissionService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * A worker SKIM records as gone (COM, death, runaway-VDR) is left out of every
 * contractor's payroll from the month it happened; CLAB pays that month
 * manually.
 */

uses(Tests\TestCase::class);

beforeEach(function () {
    fakePayrollDatabases();
});

function addSkimWorker(int $id, string $name, ?int $transtatus, ?string $incidentDate = null, ?string $keyInDate = null): void
{
    DB::connection('worker_db')->table('workers')->insert([
        'wkr_id' => $id,
        'wkr_name' => $name,
        'wkr_passno' => 'P'.$id,
        'wkr_transtatus' => $transtatus,
        'wkr_salary' => 1700,
    ]);

    if ($incidentDate !== null || $keyInDate !== null) {
        DB::connection('worker_db')->table('wkr_statushistory')->insert([
            'hist_wkrid' => $id,
            'hist_transtatus' => (string) $transtatus,
            'hist_incidentdate' => $incidentDate ?? '0000-00-00',
            'hist_keyindate' => $keyInDate ?? '0000-00-00',
        ]);
    }
}

test('a gone worker is left out from the month SKIM dates it', function () {
    addSkimWorker(1, 'COM 18 DEC', 10, '2026-12-18', '2026-12-17');
    addSkimWorker(2, 'COM-REPATRIASI 5 NOV', 32, '2026-11-05');
    addSkimWorker(3, 'COM NO DATE', 10);
    addSkimWorker(4, 'HIRED AGAIN', 7);
    DB::connection('worker_db')->table('wkr_statushistory')->insert([
        'hist_wkrid' => 4, 'hist_transtatus' => '10', 'hist_incidentdate' => '2026-03-01', 'hist_keyindate' => '2026-03-01',
    ]);
    addSkimWorker(5, 'COM NEVER CONTRACTED HERE', 10, '2026-06-01');
    addSkimWorker(6, 'DEATH 13 DEC', 11, '2026-12-13', '2026-12-15');
    // Runaway keyed in late November with no incident date: the key-in date counts
    addSkimWorker(7, 'RUNAWAY-VDR', 30, null, '2026-11-26');
    // SKIM sets PERMIT EXPIRED automatically even when the permit is being renewed
    addSkimWorker(8, 'PERMIT EXPIRED', 12, '2026-12-11', '2026-12-11');

    foreach ([1, 2, 3, 4, 6, 7, 8] as $workerId) {
        addContract('CLAB-A', $workerId, '2026-01-01', '2027-01-01');
    }

    $exited = app(ExitedWorkerService::class);

    expect($exited->idsForPeriod(10, 2026))->toEqualCanonicalizing(['3'])
        ->and($exited->idsForPeriod(11, 2026))->toEqualCanonicalizing(['2', '3', '7'])
        ->and($exited->idsForPeriod(12, 2026))->toEqualCanonicalizing(['1', '2', '3', '6', '7'])
        ->and($exited->idsForPeriod(1, 2027))->toEqualCanonicalizing(['1', '2', '3', '6', '7'])
        ->and($exited->statusLabel(6))->toBe('DEATH')
        ->and($exited->statusLabel(8))->toBeNull();
});

test('auto-submit skips a worker COM this month at every contractor', function () {
    DB::table('users')->insert(['name' => 'CLAB-A', 'role' => 'client', 'contractor_clab_no' => 'CLAB-A']);

    // Moved to CLAB-A on 10/12 and sent home on 18/12, with no inactive mark
    addSkimWorker(1, 'COM WORKER', 10, '2026-12-18');
    addContract('CLAB-A', 1, '2026-12-10', '2027-12-10');
    // Sent home next month: still billed for December
    addSkimWorker(2, 'COM NEXT MONTH', 10, '2027-01-05');
    addContract('CLAB-A', 2, '2026-09-16', '2027-09-16');
    addSkimWorker(3, 'WORKING', 7);
    addContract('CLAB-A', 3, '2026-09-16', '2027-09-16');

    Artisan::call('payroll:auto-submit', ['--month' => 12, '--year' => 2026, '--contractor' => 'CLAB-A', '--dry-run' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Skipped COM/DEPORTED worker: COM WORKER (P1)')
        ->and($output)->toContain('Would submit CLAB-A with 2 worker(s)')
        ->and($output)->toContain('COM NEXT MONTH: RM 1700')
        ->and($output)->toContain('WORKING: RM 1700')
        ->and($output)->not->toContain('COM WORKER: RM');
});

test('submit on behalf leaves out a gone worker', function () {
    addSkimWorker(1, 'COM WORKER', 10, '2026-12-18');
    addContract('CLAB-A', 1, '2026-12-10', '2027-12-10');
    addSkimWorker(2, 'WORKING', 7);
    addContract('CLAB-A', 2, '2026-09-16', '2027-09-16');

    $missing = app(MissingSubmissionService::class);

    expect($missing->inactiveWorkerIds(12, 2026, 'CLAB-A'))->toBe(['1'])
        ->and($missing->inactiveWorkerIds(11, 2026, 'CLAB-A'))->toBe([]);
});
