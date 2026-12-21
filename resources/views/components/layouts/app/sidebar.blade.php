<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-zinc-50 dark:bg-zinc-800">
        <flux:sidebar sticky collapsible class="bg-white dark:bg-zinc-900 border-r border-zinc-200 dark:border-zinc-700">
            <flux:sidebar.header>
                <flux:sidebar.brand
                    href="{{ route('dashboard') }}"
                    wire:navigate
                    logo="{{ asset('logo-clab.png') }}"
                    logo:dark="{{ asset('logo-clab.png') }}"
                    name="e-Salary CLAB"
                />

                <flux:sidebar.collapse class="in-data-flux-sidebar-on-desktop:not-in-data-flux-sidebar-collapsed-desktop:-mr-2" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                @php
                    // Management is a read-only oversight role: it gets the dashboard and
                    // nothing else, so it is excluded from every operational nav item below.
                    $isManagement = auth()->user()->isManagement();
                @endphp
                <div class="px-3 py-2 mt-4 in-data-flux-sidebar-collapsed-desktop:hidden">
                    <h3 class="text-xs font-semibold text-gray-400 dark:text-gray-400 uppercase tracking-wider">{{ __('MAIN') }}</h3>
                </div>
                <flux:sidebar.item icon="house" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>{{ __('Dashboard') }}</flux:sidebar.item>

                @if(auth()->user()->role === 'client')
                    <flux:sidebar.item icon="clock" :href="route('ot-entry')" :current="request()->routeIs('ot-entry')" wire:navigate>{{ __('OT Entry') }}</flux:sidebar.item>
                @endif

                @if(!auth()->user()->isFinance() && !$isManagement)
                    <flux:sidebar.item icon="users" :href="route('workers')" :current="request()->routeIs('workers')" wire:navigate>{{ __('Worker') }}</flux:sidebar.item>
                    <flux:sidebar.item icon="building-office" :href="route('contractors')" :current="request()->routeIs('contractors')" wire:navigate>{{ __('Contractors') }}</flux:sidebar.item>
                @endif

                @if(in_array(auth()->user()->role, ['admin', 'super_admin', 'finance']))
                    @if(auth()->user()->isFinance())
                        {{-- Finance users see simplified payroll menu --}}
                        <flux:sidebar.item icon="wallet" :href="route('payroll')" :current="request()->routeIs('payroll')" wire:navigate>{{ __('Payroll') }}</flux:sidebar.item>
                    @else
                        {{-- Admin/Super admin see expanded payroll menu --}}
                        @php
                            // The "No submissions" count is only meaningful after auto-submit
                            // runs on the 16th — before then contractors are still within their
                            // submission window, so suppress it (and skip the queries entirely).
                            $missingCount = 0;
                            if (now()->day >= \App\Livewire\Admin\MissingSubmissions::AUTO_SUBMIT_DAY) {
                                $month = now()->month;
                                $year = now()->year;
                                $periodStart = now()->startOfMonth()->toDateString();
                                $periodEnd = now()->endOfMonth()->toDateString();

                                // Deactivated workers only drop out at the contractor they were deactivated at
                                $markedPairs = \App\Models\InactiveWorker::markedPairs();

                                $submittedWorkerIds = \App\Models\PayrollWorker::whereHas('payrollSubmission', function ($q) use ($month, $year) {
                                    $q->where('month', $month)->where('year', $year);
                                })->pluck('worker_id')->unique()->all();

                                // The menu is on every admin page: if the worker database is
                                // unreachable, drop this part of the badge rather than break them all.
                                try {
                                    $missingCount = \App\Models\ContractWorker::where('con_start', '<=', $periodEnd)
                                        ->endsOnOrAfter($periodStart)
                                        ->whereNotIn('con_wkr_id', $submittedWorkerIds)
                                        ->get(['con_wkr_id', 'con_ctr_clab_no'])
                                        ->reject(fn ($contract) => isset($markedPairs[\App\Models\InactiveWorker::pairKey($contract->con_wkr_id, $contract->con_ctr_clab_no)]))
                                        ->pluck('con_ctr_clab_no')
                                        ->unique()
                                        ->count();
                                } catch (\Illuminate\Database\QueryException $e) {
                                    if (! \App\Exceptions\WorkerDatabaseUnavailable::causedBy($e)) {
                                        throw $e;
                                    }
                                }
                            }

                            // Out of Sync drift (timesheets that diverged from live OT data) is
                            // meaningful at any time a submission exists, so it's counted regardless
                            // of the 16th. The drift scan is the heaviest query on this page, so the
                            // sidebar (which renders on every navigation) reads a short-lived cache
                            // instead of rescanning each time; the page itself always recomputes live.
                            $missingCount += \Illuminate\Support\Facades\Cache::remember(
                                'sidebar_out_of_sync_count_'.now()->format('Y_m'),
                                now()->addSeconds(60),
                                fn () => app(\App\Services\TimesheetDriftService::class)
                                    ->getDriftedContractors(now()->month, now()->year)
                                    ->count()
                            );
                        @endphp
                        <flux:sidebar.group expandable icon="wallet" heading="Payroll" class="grid">
                            <flux:sidebar.item :href="route('payroll')" :current="request()->routeIs('payroll')" wire:navigate>All submissions</flux:sidebar.item>
                            <flux:sidebar.item :href="route('ot-transactions')" :current="request()->routeIs('ot-transactions')" wire:navigate>OT & Transactions</flux:sidebar.item>
                            <flux:sidebar.item :href="route('missing-submissions')" :current="request()->routeIs('missing-submissions')" wire:navigate>
                                <span class="flex items-center w-full">
                                    No submissions
                                    @if($missingCount > 0)
                                        <flux:badge color="red" rounded size="sm" class="ml-auto">{{ $missingCount }}</flux:badge>
                                    @endif
                                </span>
                            </flux:sidebar.item>
                        </flux:sidebar.group>                        
                        {{-- <flux:sidebar.item icon="envelope" :href="route('email-logs')" :current="request()->routeIs('email-logs')" wire:navigate>{{ __('Email Logs') }}</flux:sidebar.item> --}}
                    @endif
                @endif

                @unless($isManagement)
                    <flux:sidebar.item icon="document-text" :href="route('invoices')" :current="request()->routeIs('invoices')" wire:navigate>{{ __('Invoices') }}</flux:sidebar.item>
                @endunless
                @if(!auth()->user()->isFinance() && !$isManagement)
                    <flux:sidebar.item icon="bell" :href="route('notifications')" :current="request()->routeIs('notifications')" wire:navigate>{{ __('Reminders') }}</flux:sidebar.item>
                    <flux:sidebar.item icon="newspaper" :href="route('news')" :current="request()->routeIs('news')" wire:navigate>{{ __('News') }}</flux:sidebar.item>
                @endif

                @if(auth()->user()->isSuperAdmin() || auth()->user()->isAdmin() || auth()->user()->isFinance())
                    <div class="px-3 py-2 mt-4 in-data-flux-sidebar-collapsed-desktop:hidden">
                        <h3 class="text-xs font-semibold text-gray-400 dark:text-gray-400 uppercase tracking-wider">{{ auth()->user()->isSuperAdmin() ? __('SUPER ADMIN') : __('REPORTS') }}</h3>
                    </div>
                    <flux:sidebar.item icon="file-text" :href="route('report')" :current="request()->routeIs('report')" wire:navigate>{{ __('Report') }}</flux:sidebar.item>
                @endif

                @if(auth()->user()->isSuperAdmin())
                    <flux:sidebar.item icon="cog" :href="route('configuration')" :current="request()->routeIs('configuration')" wire:navigate>{{ __('Configuration') }}</flux:sidebar.item>
                    <flux:sidebar.item icon="clipboard-document-list" :href="route('activity-logs')" :current="request()->routeIs('activity-logs')" wire:navigate>{{ __('Activity Logs') }}</flux:sidebar.item>
                    <flux:sidebar.item icon="users" :href="route('users')" :current="request()->routeIs('users')" wire:navigate>{{ __('Users') }}</flux:sidebar.item>
                @endif
            </flux:sidebar.nav>

            <flux:sidebar.spacer />

            <flux:sidebar.nav>
                {{-- <flux:sidebar.item icon="book-open" :href="route('user-manual')" wire:navigate>
                    {{ __('User Manual') }}
                </flux:sidebar.item> --}}
                <flux:sidebar.item icon="settings" :href="route('settings.profile')" wire:navigate>
                    {{ __('Settings') }}
                </flux:sidebar.item>
            </flux:sidebar.nav>

            <!-- Desktop User Menu -->
            <flux:dropdown position="top" align="start" class="max-lg:hidden">
                <flux:sidebar.profile
                    :name="auth()->user()->name ? preg_replace('/\s+(BIN|BINTI)\b.*/i', '', auth()->user()->name) : 'N/A'"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar name="{{ auth()->user() ? preg_replace('/\s+(BIN|BINTI)\b.*/i', '', auth()->user()->name) : 'N/A' }}" />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <span class="truncate font-semibold">{{ auth()->user()->name ? preg_replace('/\s+(BIN|BINTI)\b.*/i', '', auth()->user()->name) : 'N/A' }}</span>
                                    <span class="truncate text-xs">{{ auth()->user()->email }}</span>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">
                            {{ __('Log Out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="start">
                <flux:profile
                    :initials="auth()->user()
                        ? collect(explode(' ', preg_replace('/\s+(BIN|BINTI)\b.*/i', '', auth()->user()->name)))
                            ->map(fn($part) => strtoupper(substr($part, 0, 1)))
                            ->implode('')
                        : 'NA'"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                                    <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                                        <flux:avatar class="flex h-full w-full items-center justify-center" name="{{ auth()->user() ? preg_replace('/\s+(BIN|BINTI)\b.*/i', '', auth()->user()->name) : 'N/A' }}" />
                                    </span>
                                </span>

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <span class="truncate font-semibold">{{ auth()->user()->name }}</span>
                                    <span class="truncate text-xs">{{ auth()->user()->email }}</span>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">
                            {{ __('Log Out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        <flux:toast />

        @fluxScripts
    </body>
</html>
