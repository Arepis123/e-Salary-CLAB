{{-- Shown instead of a 500 when the worker database can't be reached. See App\Exceptions\WorkerDatabaseUnavailable. --}}
@if ($withLayout ?? false)
    <x-layouts.app :title="__('Worker records unavailable')">
        @include('errors.partials.worker-db-unavailable-notice', ['withLayout' => true])
    </x-layouts.app>
@else
    <!DOCTYPE html>
    <html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
        <head>
            @include('partials.head')
        </head>
        <body class="min-h-screen bg-white dark:bg-zinc-900">
            @include('errors.partials.worker-db-unavailable-notice', ['withLayout' => false])
            @fluxScripts
        </body>
    </html>
@endif
