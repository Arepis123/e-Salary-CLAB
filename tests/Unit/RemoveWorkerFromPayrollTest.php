<?php

use App\Models\ContractorConfiguration;
use App\Models\PayrollSubmission;
use App\Models\PayrollWorker;
use App\Services\PayrollService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Removing a worker from a payroll (admin "deactivate / payroll exception →
 * remove from payroll"). A worker who moved between contractors can be in two
 * payrolls for the same month: only the chosen contractor's row may go, and
 * the payroll's stored worker count / service charge / SST must follow.
 */

uses(Tests\TestCase::class);

beforeEach(function () {
    // The default connection is in-memory SQLite (phpunit.xml). The full
    // migrations use MariaDB-only SQL, so build just the tables needed here.
    expect(DB::connection()->getDriverName())->toBe('sqlite');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->string('contractor_clab_no')->nullable();
        $table->timestamps();
    });
    Schema::create('contractor_configurations', function (Blueprint $table) {
        $table->id();
        $table->string('contractor_clab_no')->unique();
        $table->string('contractor_name')->nullable();
        $table->boolean('service_charge_exempt')->default(false);
        $table->timestamps();
    });
    Schema::create('deduction_templates', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });
    Schema::create('contractor_deductions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('contractor_configuration_id');
        $table->foreignId('deduction_template_id');
        $table->unsignedBigInteger('enabled_by')->nullable();
        $table->timestamp('enabled_at')->nullable();
        $table->timestamps();
    });
    Schema::create('payroll_submissions', function (Blueprint $table) {
        $table->id();
        $table->string('contractor_clab_no');
        $table->integer('month');
        $table->integer('year');
        $table->date('payment_deadline')->nullable();
        $table->string('status')->default('draft');
        $table->integer('total_workers')->default(0);
        $table->decimal('total_amount', 10, 2)->default(0);
        $table->decimal('service_charge', 10, 2)->default(0);
        $table->decimal('sst', 10, 2)->default(0);
        $table->decimal('grand_total', 10, 2)->default(0);
        $table->decimal('admin_final_amount', 10, 2)->nullable();
        $table->boolean('has_penalty')->default(false);
        $table->decimal('penalty_amount', 10, 2)->default(0);
        $table->decimal('total_with_penalty', 10, 2)->default(0);
        $table->unsignedBigInteger('admin_reviewed_by')->nullable();
        $table->timestamp('admin_reviewed_at')->nullable();
        $table->text('admin_breakdown')->nullable();
        $table->string('breakdown_file_path')->nullable();
        $table->string('breakdown_file_name')->nullable();
        $table->timestamp('submitted_at')->nullable();
        $table->timestamps();
    });
    Schema::create('payroll_workers', function (Blueprint $table) {
        $table->id();
        $table->foreignId('payroll_submission_id');
        $table->string('worker_id');
        $table->string('worker_name');
        $table->string('worker_passport');
        $table->decimal('basic_salary', 10, 2);
        $table->decimal('total_payment', 10, 2)->default(0);
        $table->timestamps();
    });
    Schema::create('payroll_worker_transactions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('payroll_worker_id');
        $table->string('type');
        $table->string('description')->nullable();
        $table->decimal('amount', 10, 2);
        $table->text('remarks')->nullable();
        $table->timestamps();
    });
    Schema::create('npl_month_details', function (Blueprint $table) {
        $table->id();
        $table->morphs('nplable');
        $table->unsignedSmallInteger('npl_year');
        $table->unsignedTinyInteger('npl_month');
        $table->unsignedTinyInteger('days_in_month');
        $table->decimal('npl_days', 5, 1);
        $table->decimal('monthly_salary', 10, 2);
        $table->decimal('daily_rate', 10, 2);
        $table->decimal('amount', 10, 2);
        $table->timestamps();
    });

    // Never let these tests reach the real worker database (the local .env
    // points at production): billable counts look up contracts there.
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
        $table->date('con_start');
        $table->date('con_end');
        $table->date('con_end_new')->nullable();
    });

    config()->set('payroll.use_auto_calculations', false);
    $this->service = app(PayrollService::class);
});

function payrollWithWorkers(string $clabNo, string $status = 'submitted', array $workerIds = ['1', '2', '3']): PayrollSubmission
{
    ContractorConfiguration::firstOrCreate(
        ['contractor_clab_no' => $clabNo],
        ['contractor_name' => $clabNo, 'service_charge_exempt' => false]
    );

    $submission = PayrollSubmission::forceCreate([
        'contractor_clab_no' => $clabNo,
        'month' => 12,
        'year' => 2026,
        'payment_deadline' => '2026-12-31',
        'status' => $status,
        'total_workers' => count($workerIds),
        'service_charge' => count($workerIds) * 200,
        'sst' => count($workerIds) * 200 * 0.08,
        'admin_final_amount' => 0,
    ]);

    foreach ($workerIds as $id) {
        PayrollWorker::forceCreate([
            'payroll_submission_id' => $submission->id,
            'worker_id' => $id,
            'worker_name' => "Worker {$id}",
            'worker_passport' => "P{$id}",
            'basic_salary' => 1700,
        ]);
    }

    return $submission;
}

it('finds only the chosen contractor\'s payroll when a moved worker is in two', function () {
    $old = payrollWithWorkers('CLAB_OLD', 'submitted', ['1', '2']);
    $new = payrollWithWorkers('CLAB_NEW', 'submitted', ['1', '3']);

    expect($this->service->findUnpaidPayrollForWorker('1', 'CLAB_NEW', [[12, 2026]])->id)->toBe($new->id)
        ->and($this->service->findUnpaidPayrollForWorker('1', 'CLAB_OLD', [[12, 2026]])->id)->toBe($old->id)
        // No contractor and two candidates: don't guess
        ->and($this->service->findUnpaidPayrollForWorker('1', null, [[12, 2026]]))->toBeNull()
        // No contractor but only one candidate: that one
        ->and($this->service->findUnpaidPayrollForWorker('2', null, [[12, 2026]])->id)->toBe($old->id)
        // Other months and paid payrolls are not offered
        ->and($this->service->findUnpaidPayrollForWorker('1', 'CLAB_NEW', [[11, 2026]]))->toBeNull();

    $new->update(['status' => 'paid']);
    expect($this->service->findUnpaidPayrollForWorker('1', 'CLAB_NEW', [[12, 2026]]))->toBeNull();
});

it('removes the worker from one payroll only and refreshes that payroll\'s totals', function () {
    $old = payrollWithWorkers('CLAB_OLD', 'submitted', ['1', '2']);
    $new = payrollWithWorkers('CLAB_NEW', 'submitted', ['1', '3', '4']);

    $row = PayrollWorker::where('payroll_submission_id', $new->id)->where('worker_id', '1')->first();
    $transaction = $row->transactions()->create(['type' => 'npl', 'amount' => 65.38, 'remarks' => 'NPL']);
    $transaction->nplDetails()->forceCreate([
        'npl_year' => 2026, 'npl_month' => 11, 'days_in_month' => 30, 'npl_days' => 1,
        'monthly_salary' => 1700, 'daily_rate' => 65.38, 'amount' => 65.38,
    ]);

    expect($this->service->removeWorkerFromSubmission($new, '1'))->toBeTrue();

    $new->refresh();
    expect($new->workers()->pluck('worker_id')->all())->toBe(['3', '4'])
        ->and($new->total_workers)->toBe(2)
        ->and((float) $new->service_charge)->toBe(400.0)
        ->and((float) $new->sst)->toBe(32.0)
        ->and($new->status)->toBe('submitted')
        ->and(DB::table('payroll_worker_transactions')->where('payroll_worker_id', $row->id)->count())->toBe(0)
        ->and(DB::table('npl_month_details')->count())->toBe(0);

    // The old contractor's payroll is untouched
    $old->refresh();
    expect($old->workers()->pluck('worker_id')->all())->toBe(['1', '2'])
        ->and($old->total_workers)->toBe(2)
        ->and((float) $old->service_charge)->toBe(400.0);
});

it('sends an approved payroll back for review', function () {
    $submission = payrollWithWorkers('CLAB_NEW', 'approved');
    $submission->forceFill([
        'admin_reviewed_by' => 7,
        'admin_reviewed_at' => now(),
        'admin_final_amount' => 5288.55,
        'breakdown_file_path' => 'breakdowns/x.xlsx',
        'breakdown_file_name' => 'x.xlsx',
    ])->save();

    $this->service->removeWorkerFromSubmission($submission, '2');

    $submission->refresh();
    expect($submission->status)->toBe('submitted')
        ->and($submission->admin_reviewed_by)->toBeNull()
        ->and($submission->breakdown_file_path)->toBeNull()
        ->and($submission->total_workers)->toBe(2)
        ->and((float) $submission->service_charge)->toBe(400.0);
});

it('refuses once the client has started paying', function () {
    $submission = payrollWithWorkers('CLAB_NEW', 'pending_payment');

    expect($this->service->canRemoveWorkersFrom($submission))->toBeFalse();
    expect(fn () => $this->service->removeWorkerFromSubmission($submission, '1'))
        ->toThrow(RuntimeException::class);

    expect($submission->workers()->count())->toBe(3)
        ->and($submission->fresh()->total_workers)->toBe(3);
});

it('changes nothing when the worker is not in the payroll', function () {
    $submission = payrollWithWorkers('CLAB_NEW');

    expect($this->service->removeWorkerFromSubmission($submission, '99'))->toBeFalse();
    expect($submission->fresh()->total_workers)->toBe(3)
        ->and((float) $submission->fresh()->service_charge)->toBe(600.0);
});

it('stores no service charge for an exempt contractor', function () {
    $submission = payrollWithWorkers('CLAB_EXEMPT');
    ContractorConfiguration::where('contractor_clab_no', 'CLAB_EXEMPT')->update(['service_charge_exempt' => true]);

    $this->service->removeWorkerFromSubmission($submission, '1');

    expect((float) $submission->fresh()->service_charge)->toBe(0.0)
        ->and((float) $submission->fresh()->sst)->toBe(0.0);
});
