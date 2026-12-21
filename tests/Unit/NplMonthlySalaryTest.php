<?php

use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use App\Services\NplCalculatorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * NPL is priced at the worker's FULL monthly salary / days in the leave month.
 *
 * Dec 2026: NPL keyed in on 16 Dec was priced off that day's December payroll
 * row, which was pro-rated 10 of 31 days (RM 548.39), so one day of November
 * leave cost RM 18.28 instead of RM 56.67.
 */

uses(Tests\TestCase::class);

beforeEach(function () {
    // The default connection is in-memory SQLite (phpunit.xml). The full
    // migrations use MariaDB-only SQL, so build just the tables needed here.
    expect(DB::connection()->getDriverName())->toBe('sqlite');

    Schema::create('payroll_submissions', function (Blueprint $table) {
        $table->id();
        $table->string('contractor_clab_no');
        $table->integer('month');
        $table->integer('year');
        $table->string('status')->default('draft');
        $table->timestamps();
    });
    Schema::create('payroll_workers', function (Blueprint $table) {
        $table->id();
        $table->foreignId('payroll_submission_id');
        $table->string('worker_id');
        $table->string('worker_name')->default('');
        $table->string('worker_passport')->default('');
        $table->decimal('basic_salary', 10, 2)->default(0);
        $table->boolean('is_pro_rated')->nullable();
        $table->integer('days_worked')->nullable();
        $table->integer('total_days_in_month')->nullable();
        $table->timestamps();
    });
});

function nplPayrollRow(string $clabNo, int $month, float $basic, ?bool $proRated = false, ?int $days = null, ?int $total = null): void
{
    $submission = PayrollSubmission::forceCreate([
        'contractor_clab_no' => $clabNo,
        'month' => $month,
        'year' => 2026,
    ]);

    PayrollWorker::forceCreate([
        'payroll_submission_id' => $submission->id,
        'worker_id' => '140719',
        'basic_salary' => $basic,
        'is_pro_rated' => $proRated,
        'days_worked' => $days,
        'total_days_in_month' => $total,
    ]);
}

it('skips a newer pro-rated row and uses the last full month', function () {
    nplPayrollRow('CLAB004023', 11, 1700, false, 30, 30);
    nplPayrollRow('CLAB004023', 12, 548.39, true, 10, 31);

    $calc = new NplCalculatorService;
    $salary = $calc->resolveMonthlySalary(140719, 'CLAB004023');

    expect($salary)->toBe(1700.0)
        ->and($calc->calculateMonth($salary, 2026, 11, 1)['amount'])->toBe(56.67);
});

it('keeps a salary above the minimum', function () {
    nplPayrollRow('CLAB004023', 11, 2500, false, 30, 30);
    nplPayrollRow('CLAB004023', 12, 806.45, true, 10, 31);

    expect((new NplCalculatorService)->resolveMonthlySalary(140719, 'CLAB004023'))->toBe(2500.0);
});

it('treats a legacy row with no pro-rating flag as a full month', function () {
    nplPayrollRow('CLAB004023', 11, 1700, null);

    expect((new NplCalculatorService)->resolveMonthlySalary(140719, 'CLAB004023'))->toBe(1700.0);
});

it('scales a new joiner\'s only pro-rated row back up to a full month', function (float $basic, int $days, int $total, float $expected) {
    nplPayrollRow('CLAB004933', 10, $basic, true, $days, $total);

    expect((new NplCalculatorService)->resolveMonthlySalary(140719, 'CLAB004933'))->toBe($expected);
})->with([
    'RM 1,700, 18 of 31 days' => [987.10, 18, 31, 1700.0],
    'RM 1,700, 10 of 31 days' => [548.39, 10, 31, 1700.0],
    'RM 1,700, 1 of 31 days' => [54.84, 1, 31, 1700.0],
    'RM 2,500, 3 of 31 days' => [241.94, 3, 31, 2500.0],
]);

it('falls back to the statutory minimum with no history', function () {
    expect((new NplCalculatorService)->resolveMonthlySalary(140719, 'CLAB004023'))
        ->toBe(NplCalculatorService::DEFAULT_MONTHLY_SALARY);
});
