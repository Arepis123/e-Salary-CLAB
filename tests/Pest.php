<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * In-memory stand-ins for the payroll tables and the SKIM worker database
 * (worker_db) used by payroll tests. Never let these tests reach the real
 * worker database: the local .env points at production.
 */
function fakePayrollDatabases(): void
{
    // Default connection is in-memory SQLite (phpunit.xml)
    expect(DB::connection()->getDriverName())->toBe('sqlite');

    config()->set('database.connections.worker_db', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    DB::purge('worker_db');

    Schema::connection('worker_db')->create('contract_worker', function (Blueprint $table) {
        $table->increments('con_id');
        $table->string('con_ctr_clab_no');
        $table->integer('con_wkr_id');
        $table->string('con_wkr_passno')->nullable();
        $table->date('con_start');
        $table->date('con_end');
        $table->date('con_end_new')->nullable();
        $table->dateTime('con_created_at')->nullable();
    });
    Schema::connection('worker_db')->create('workers', function (Blueprint $table) {
        $table->integer('wkr_id')->primary();
        $table->string('wkr_name');
        $table->string('wkr_passno')->nullable();
        $table->string('wkr_status')->default('1');
        $table->integer('wkr_transtatus')->nullable();
        $table->string('wkr_currentemp')->nullable();
        $table->string('wkr_country')->nullable();
        $table->string('wkr_wtrade')->nullable();
        $table->decimal('wkr_salary', 10, 2)->nullable();
    });
    Schema::connection('worker_db')->create('wkr_statushistory', function (Blueprint $table) {
        $table->integer('hist_wkrid');
        $table->string('hist_transtatus');
        $table->date('hist_incidentdate')->nullable();
        $table->date('hist_keyindate')->nullable();
    });
    Schema::connection('worker_db')->create('mst_countries', function (Blueprint $table) {
        $table->string('cty_id')->primary();
        $table->string('cty_desc')->nullable();
    });
    Schema::connection('worker_db')->create('mst_worktrade', function (Blueprint $table) {
        $table->string('trade_id')->primary();
        $table->string('trade_desc')->nullable();
    });

    Schema::create('inactive_workers', function (Blueprint $table) {
        $table->id();
        $table->string('worker_id');
        $table->string('worker_name');
        $table->string('worker_passport')->nullable();
        $table->string('contractor_clab_no')->nullable();
        $table->string('reason')->nullable();
        $table->date('contract_end_date')->nullable();
        $table->json('ended_contracts')->nullable();
        $table->unsignedBigInteger('deactivated_by');
        $table->timestamp('deactivated_at');
        $table->timestamps();
        $table->unique(['worker_id', 'contractor_clab_no']);
    });
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->string('role')->nullable();
        $table->string('contractor_clab_no')->nullable();
        $table->timestamps();
    });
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
        $table->timestamps();
    });
    Schema::create('payroll_exceptions', function (Blueprint $table) {
        $table->id();
        $table->string('worker_id');
        $table->string('contractor_clab_no')->nullable();
        $table->integer('month');
        $table->integer('year');
        $table->timestamps();
    });
    Schema::create('monthly_ot_entries', function (Blueprint $table) {
        $table->id();
        $table->string('worker_id');
        $table->string('contractor_clab_no');
        $table->integer('entry_month');
        $table->integer('entry_year');
        $table->string('status')->default('draft');
        $table->decimal('ot_normal_hours', 8, 2)->default(0);
        $table->decimal('ot_rest_hours', 8, 2)->default(0);
        $table->decimal('ot_public_hours', 8, 2)->default(0);
        $table->timestamps();
    });
}

function addContract(string $clabNo, int $workerId, string $start, string $end, ?string $endNew = null): int
{
    return DB::connection('worker_db')->table('contract_worker')->insertGetId([
        'con_ctr_clab_no' => $clabNo,
        'con_wkr_id' => $workerId,
        'con_start' => $start,
        'con_end' => $end,
        'con_end_new' => $endNew,
    ]);
}
