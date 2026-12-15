<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Livewire\Livewire;
use PDOException;
use Throwable;

/**
 * Turns "the worker database can't be reached" into a notice instead of a 500.
 *
 * Worker, contractor and contract records live on a separate server (the
 * worker_db connection). When that server refuses us, times out or rejects our
 * login, every page that reads those records would otherwise crash. Pages that
 * only use the main database are unaffected and keep working.
 */
final class WorkerDatabaseUnavailable
{
    public const CONNECTION = 'worker_db';

    public const MESSAGE = 'Worker records are temporarily unavailable. Please try again in a few minutes.';

    /**
     * MySQL/MariaDB error codes that mean we never got to run the query,
     * as opposed to a mistake in the query itself.
     */
    private const UNAVAILABLE_ERROR_CODES = [
        1040, // Too many connections
        1045, // Access denied for user
        1129, // Host is blocked because of many connection errors
        1130, // Host is not allowed to connect
        1203, // User has exceeded max_user_connections
        2002, // Can't connect: connection refused, timed out or host not found
        2003, // Can't connect to server on host
        2005, // Unknown server host
        2006, // Server has gone away
        2013, // Lost connection to server during query
    ];

    /**
     * Whether the exception, or anything it wraps, is a worker_db connection failure.
     *
     * Errors thrown while a Blade view renders arrive wrapped in a ViewException,
     * so the whole chain of previous exceptions is checked.
     */
    public static function causedBy(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof QueryException && $current->getConnectionName() === self::CONNECTION) {
                return in_array(self::driverErrorCode($current), self::UNAVAILABLE_ERROR_CODES, true);
            }
        }

        return false;
    }

    /**
     * The notice, shaped for whoever asked.
     *
     * Full page loads (including wire:navigate) keep the app layout so the menu
     * still works. Livewire actions show a failed response in a modal, so they
     * get the notice on its own. API clients get JSON.
     */
    public static function response(Request $request): Response|JsonResponse
    {
        $isLivewireAction = Livewire::isLivewireRequest();

        if (! $isLivewireAction && $request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE, 'error' => 'worker_data_unavailable'], 503);
        }

        if (! $isLivewireAction && auth()->check()) {
            try {
                return response()->view('errors.worker-db-unavailable', ['withLayout' => true], 503);
            } catch (Throwable) {
                // The layout itself failed to render; show the notice on its own instead.
            }
        }

        return response()->view('errors.worker-db-unavailable', ['withLayout' => false], 503);
    }

    private static function driverErrorCode(QueryException $e): ?int
    {
        $pdo = $e->getPrevious();

        if ($pdo instanceof PDOException && isset($pdo->errorInfo[1])) {
            return (int) $pdo->errorInfo[1];
        }

        // Without errorInfo the code still sits in the message: "SQLSTATE[HY000] [2002] Connection refused".
        return preg_match('/^SQLSTATE\[\w+\] \[(\d+)\]/', $e->getMessage(), $m) ? (int) $m[1] : null;
    }
}
