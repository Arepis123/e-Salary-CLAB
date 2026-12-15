{{--
    $withLayout: true when the app menu is on screen. The bare version is also what
    Livewire shows in a modal (an iframe), so the button reloads the top window.
--}}
<div class="flex min-h-[60vh] w-full flex-col items-center justify-center px-4 py-12">
    <div class="w-full max-w-xl text-center">
        <div class="mx-auto mb-6 flex size-16 items-center justify-center rounded-full bg-amber-100 dark:bg-amber-900/30">
            <flux:icon.server-stack class="size-8 text-amber-600 dark:text-amber-400" />
        </div>

        <flux:heading size="xl" level="1">Worker records are temporarily unavailable</flux:heading>

        <flux:text class="mt-3 text-base">
            We can't load worker and contractor records right now. Your data is safe: nothing has been lost or changed.
        </flux:text>

        <div class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4 text-left text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-100">
            <ul class="space-y-1.5">
                @if ($withLayout)
                    <li>• Pages that don't need worker records still work. Use the menu to open them.</li>
                @endif
                <li>• Please try again in a few minutes.</li>
                <li>• If this keeps happening, please contact support.</li>
            </ul>
        </div>

        <div class="mt-8 flex justify-center">
            <flux:button variant="primary" icon="arrow-path" onclick="window.top.location.reload()">
                Try again
            </flux:button>
        </div>

        <flux:text class="mt-8 text-xs">Error 503 · Worker database unavailable</flux:text>
    </div>
</div>
