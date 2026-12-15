<?php

use App\Exceptions\WorkerDatabaseUnavailable;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewException;

/**
 * When the worker database can't be reached, pages show a notice (HTTP 503)
 * instead of a generic 500.
 *
 * The outage is real: worker_db is pointed at a closed local port, so PDO
 * raises the same "SQLSTATE[HY000] [2002] Connection refused" that production
 * logged. Like the other unit tests, these boot the app via Tests\TestCase but
 * avoid RefreshDatabase: the migrations are MySQL-only and can't run on sqlite.
 */
uses(Tests\TestCase::class);

beforeEach(function () {
    config([
        'database.connections.worker_db.host' => '127.0.0.1',
        'database.connections.worker_db.port' => 1, // nothing listens here
    ]);
    DB::purge('worker_db');

    Route::middleware('web')->get('/_test/worker-records', fn () => DB::connection('worker_db')->table('workers')->count());
});

function refusedWorkerDbQuery(): QueryException
{
    try {
        DB::connection('worker_db')->table('workers')->count();
    } catch (QueryException $e) {
        return $e;
    }

    throw new RuntimeException('Expected the worker database connection to be refused.');
}

it('recognises a refused worker database connection', function () {
    expect(WorkerDatabaseUnavailable::causedBy(refusedWorkerDbQuery()))->toBeTrue();
});

it('recognises it when the failure happened while a view was rendering', function () {
    $wrapped = new ViewException('Error rendering view', 0, 1, __FILE__, __LINE__, refusedWorkerDbQuery());

    expect(WorkerDatabaseUnavailable::causedBy($wrapped))->toBeTrue();
});

it('ignores the same failure on the main database', function () {
    $onMain = new QueryException('mariadb', 'select 1', [], refusedWorkerDbQuery()->getPrevious());

    expect(WorkerDatabaseUnavailable::causedBy($onMain))->toBeFalse();
});

it('ignores mistakes in the query itself', function () {
    $pdo = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'skimlegacy.nope' doesn't exist");
    $pdo->errorInfo = ['42S02', 1146, "Table 'skimlegacy.nope' doesn't exist"];

    expect(WorkerDatabaseUnavailable::causedBy(new QueryException('worker_db', 'select * from nope', [], $pdo)))->toBeFalse();
});

it('shows the notice instead of a 500 when a page loads', function () {
    $this->get('/_test/worker-records')
        ->assertStatus(503)
        ->assertSee('Worker records are temporarily unavailable')
        ->assertSee('Try again');
});

it('shows the notice on its own to Livewire actions, which display it in a modal', function () {
    $this->withHeader('X-Livewire', 'true')
        ->get('/_test/worker-records')
        ->assertStatus(503)
        ->assertSee('Worker records are temporarily unavailable')
        ->assertDontSee('Use the menu to open them');
});

it('answers API clients with JSON', function () {
    $this->getJson('/_test/worker-records')
        ->assertStatus(503)
        ->assertJson(['error' => 'worker_data_unavailable', 'message' => WorkerDatabaseUnavailable::MESSAGE]);
});

it('still shows the notice when the app layout itself cannot render', function () {
    // No tables exist here, so the admin menu's own queries fail too.
    $admin = (new User)->forceFill(['role' => 'admin', 'is_active' => true]);

    $this->actingAs($admin)
        ->get('/_test/worker-records')
        ->assertStatus(503)
        ->assertSee('Worker records are temporarily unavailable');
});

it('leaves other errors alone', function () {
    Route::middleware('web')->get('/_test/other-error', fn () => throw new RuntimeException('Something else broke'));

    $this->get('/_test/other-error')->assertStatus(500);
});
