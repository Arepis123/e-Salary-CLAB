<?php

use App\Exports\TimesheetExport;
use App\Livewire\Admin\Report;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

/*
 * A worker paused from a payroll month by admin (Payroll Exception) is not in
 * that month's payroll, so the Timesheet Report (on screen and the export)
 * leaves him out at that contractor too.
 */

uses(Tests\TestCase::class);

beforeEach(function () {
    fakePayrollDatabases();

    // Extra columns and tables the Timesheet Report reads
    Schema::connection('worker_db')->table('workers', fn (Blueprint $table) => $table->string('wkr_email')->nullable());
    Schema::connection('worker_db')->create('contractors', function (Blueprint $table) {
        $table->string('ctr_clab_no')->primary();
    });
    Schema::table('monthly_ot_entries', function (Blueprint $table) {
        $table->integer('submission_month')->nullable();
        $table->integer('submission_year')->nullable();
    });
    Schema::create('deduction_templates', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->decimal('amount', 10, 2)->default(0);
        $table->string('type')->default('worker');
        $table->json('apply_months')->nullable();
        $table->json('apply_periods')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });
    Schema::create('contractor_configurations', function (Blueprint $table) {
        $table->id();
        $table->string('contractor_clab_no');
        $table->timestamps();
    });
    Schema::create('worker_deductions', function (Blueprint $table) {
        $table->id();
        $table->string('worker_id');
        $table->unsignedBigInteger('deduction_template_id');
        $table->timestamps();
    });

    $this->travelTo('2026-12-22 10:00:00');

    DB::table('users')->insert([
        ['name' => 'CONTRACTOR A', 'role' => 'client', 'contractor_clab_no' => 'CLAB-A'],
        ['name' => 'CONTRACTOR B', 'role' => 'client', 'contractor_clab_no' => 'CLAB-B'],
    ]);
    DB::connection('worker_db')->table('workers')->insert([
        ['wkr_id' => 1, 'wkr_name' => 'ON LEAVE', 'wkr_passno' => 'P1', 'wkr_salary' => 1700],
        ['wkr_id' => 2, 'wkr_name' => 'WORKING', 'wkr_passno' => 'P2', 'wkr_salary' => 1700],
    ]);

    addContract('CLAB-A', 1, '2026-04-24', '2027-04-24');
    addContract('CLAB-A', 2, '2026-01-01', '2027-12-31');
    // The same worker also under another contractor, where he is not excepted
    addContract('CLAB-B', 1, '2026-04-24', '2027-04-24');

    // Paused from the Dec 2026 and Jan 2027 payrolls at CLAB-A
    foreach ([[12, 2026], [1, 2027]] as [$month, $year]) {
        DB::table('payroll_exceptions')->insert([
            'worker_id' => '1',
            'contractor_clab_no' => 'CLAB-A',
            'month' => $month,
            'year' => $year,
        ]);
    }

    // CLAB-A already submitted December without him
    DB::table('payroll_submissions')->insert(['contractor_clab_no' => 'CLAB-A', 'month' => 12, 'year' => 2026, 'status' => 'submitted']);
});

function timesheetRows(int $month, int $year): array
{
    $report = new Report;
    $report->selectedMonth = $month;
    $report->selectedYear = $year;

    (fn () => $this->loadTimesheetData())->call($report);

    return array_map(
        fn ($row) => $row['contractor_name'].' | '.$row['worker_name'].' | '.$row['remarks'],
        $report->timesheetData
    );
}

test('an excepted worker is left out of the timesheet report for that month at that contractor', function () {
    expect(timesheetRows(12, 2026))->toBe([
        'CONTRACTOR A | WORKING | Submit',
        'CONTRACTOR B | ON LEAVE | Not Submit',
    ]);

    expect(timesheetRows(1, 2027))->toBe([
        'CONTRACTOR A | WORKING | Not Submit',
        'CONTRACTOR B | ON LEAVE | Not Submit',
    ]);

    // Months outside the exception still list him
    expect(timesheetRows(11, 2026))->toBe([
        'CONTRACTOR A | ON LEAVE | Not Submit',
        'CONTRACTOR A | WORKING | Not Submit',
        'CONTRACTOR B | ON LEAVE | Not Submit',
    ]);
});

test('the timesheet export leaves the excepted worker out too', function () {
    Excel::fake();

    $report = new Report;
    $report->selectedMonth = 12;
    $report->selectedYear = 2026;
    (fn () => $this->loadTimesheetData())->call($report);

    $report->exportTimesheetReport();

    Excel::assertDownloaded('timesheet_report_2026_12_20261222_100000.xlsx', function (TimesheetExport $export) {
        return $export->collection()
            ->map(fn ($entry) => $entry->contractor_name.' | '.$entry->worker_name)
            ->all() === ['CONTRACTOR A | WORKING', 'CONTRACTOR B | ON LEAVE'];
    });
});
