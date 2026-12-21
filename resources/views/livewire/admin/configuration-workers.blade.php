<!-- Worker Settings Tab -->
<div class="space-y-6">

    <!-- Stats Cards -->
    <div class="grid gap-4 md:grid-cols-3 xl:grid-cols-5">
        <flux:card class="space-y-2 p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Total Workers</p>
                    <p class="text-xl font-bold text-zinc-900 dark:text-zinc-100">{{ $workerStats['total'] ?? 0 }}</p>
                </div>
                <div class="rounded-full bg-blue-100 dark:bg-blue-900/30 p-3">
                    <flux:icon.users class="size-6 text-blue-600 dark:text-blue-400" />
                </div>
            </div>
        </flux:card>

        <flux:card class="space-y-2 p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Active Workers</p>
                    <p class="text-xl font-bold text-zinc-900 dark:text-zinc-100">{{ $workerStats['active'] ?? 0 }}</p>
                </div>
                <div class="rounded-full bg-green-100 dark:bg-green-900/30 p-3">
                    <flux:icon.check-circle class="size-6 text-green-600 dark:text-green-400" />
                </div>
            </div>
        </flux:card>

        <flux:card class="space-y-2 p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Inactive Workers</p>
                    <p class="text-xl font-bold text-zinc-900 dark:text-zinc-100">{{ $workerStats['inactive'] ?? 0 }}</p>
                </div>
                <div class="rounded-full bg-red-100 dark:bg-red-900/30 p-3">
                    <flux:icon.x-circle class="size-6 text-red-600 dark:text-red-400" />
                </div>
            </div>
        </flux:card>

        <flux:card class="space-y-2 p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Average Salary</p>
                    <p class="text-xl font-bold text-zinc-900 dark:text-zinc-100">RM {{ number_format($stats['avg_salary'] ?? 0, 2) }}</p>
                </div>
                <div class="rounded-full bg-orange-100 dark:bg-orange-900/30 p-3">
                    <flux:icon.currency-dollar class="size-6 text-orange-600 dark:text-orange-400" />
                </div>
            </div>
        </flux:card>

        <flux:card class="space-y-2 p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Total Salary Cost</p>
                    <p class="text-xl font-bold text-zinc-900 dark:text-zinc-100">RM {{ number_format($stats['total_salary_cost'] ?? 0, 2) }}</p>
                </div>
                <div class="rounded-full bg-purple-100 dark:bg-purple-900/30 p-3">
                    <flux:icon.banknotes class="size-6 text-purple-600 dark:text-purple-400" />
                </div>
            </div>
        </flux:card>
    </div>

    <!-- Filters -->
    <flux:card class="p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between mb-4">
            <div>
                <h3 class="text-lg font-semibold text-zinc-900 dark:text-zinc-100">Manage Workers</h3>
                <p class="text-xs text-zinc-600 dark:text-zinc-400 mt-1">Basic salary and active status for workers with contracts</p>
            </div>
        </div>

        <div class="grid gap-4 md:grid-cols-3 xl:grid-cols-5 mb-4">
            <div>
                <flux:input
                    wire:model.live.debounce.300ms="workerSearch"
                    placeholder="Search by name or passport..."
                    icon="magnifying-glass"
                    size="sm"
                />
            </div>
            <div>
                <flux:select wire:model.live="workerContractorFilter" variant="listbox" searchable placeholder="Filter by Contractor" size="sm">
                    <flux:select.option value="">All Contractors</flux:select.option>
                    @foreach($workerContractors as $contractor)
                        <flux:select.option value="{{ $contractor['clab_no'] }}">{{ $contractor['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div>
                <flux:select wire:model.live="countryFilter" variant="listbox" searchable placeholder="Filter by Country" size="sm">
                    <flux:select.option value="">All Countries</flux:select.option>
                    @foreach($countries as $code => $countryName)
                        <flux:select.option value="{{ $code }}">{{ $countryName }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div>
                <flux:select wire:model.live="positionFilter" variant="listbox" searchable placeholder="Filter by Position" size="sm">
                    <flux:select.option value="">All Positions</flux:select.option>
                    @foreach($positions as $code => $positionName)
                        @php
                            // Add spaces around & symbol for better readability
                            $formattedPosition = preg_replace('/\s*&\s*/', ' & ', $positionName);
                        @endphp
                        <flux:select.option value="{{ $code }}">{{ $formattedPosition }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="flex gap-2">
                <flux:select wire:model.live="workerStatusFilter" variant="listbox" placeholder="Filter by Status" size="sm">
                    <flux:select.option value="">All Status</flux:select.option>
                    <flux:select.option value="active">Active Only</flux:select.option>
                    <flux:select.option value="inactive">Inactive Only</flux:select.option>
                </flux:select>
                <flux:button wire:click="clearWorkerFilters" variant="filled" size="sm" icon="x-mark" icon-variant="outline">
                    Clear
                </flux:button>
            </div>
        </div>

        <!-- Workers Table -->
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">#</span></flux:table.column>
                    <flux:table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sortByColumn('name')">
                        <span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Worker</span>
                    </flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Passport</span></flux:table.column>
                    <flux:table.column sortable :sorted="$sortBy === 'country'" :direction="$sortDirection" wire:click="sortByColumn('country')">
                        <span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Country</span>
                    </flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Position</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Contractor</span></flux:table.column>
                    <flux:table.column sortable :sorted="$sortBy === 'salary'" :direction="$sortDirection" wire:click="sortByColumn('salary')">
                        <span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Basic Salary</span>
                    </flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Status</span></flux:table.column>
                    <flux:table.column><span class="text-center text-xs font-medium text-zinc-600 dark:text-zinc-400">Actions</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse($workersList as $worker)
                        <flux:table.row :key="$worker['id']">
                            <flux:table.cell>
                                {{ $workersList->firstItem() + $loop->index }}
                            </flux:table.cell>

                            <flux:table.cell variant="strong">
                                <div class="flex items-center gap-3">
                                    <flux:avatar size="sm" :name="$worker['name']" color="auto"/>
                                    <div>
                                        <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $worker['name'] }}</p>
                                        <p class="text-xs text-zinc-600 dark:text-zinc-400">ID: {{ $worker['id'] }}</p>
                                    </div>
                                </div>
                            </flux:table.cell>

                            <flux:table.cell>
                                {{ $worker['passport'] }}
                            </flux:table.cell>

                            <flux:table.cell>
                                {{ $worker['country'] }}
                            </flux:table.cell>

                            <flux:table.cell>
                                {{ $worker['position'] }}
                            </flux:table.cell>

                            <flux:table.cell>
                                <div class="flex flex-col">
                                    <span class="truncate max-w-xs">{{ $worker['contractor_name'] }}</span>
                                    <span class="text-xs text-zinc-500">{{ $worker['contractor_clab'] }}</span>
                                </div>
                            </flux:table.cell>

                            <flux:table.cell variant="strong">
                                <span class="font-semibold text-blue-600 dark:text-blue-400">
                                    RM {{ number_format($worker['salary'], 2) }}
                                </span>
                            </flux:table.cell>

                            <flux:table.cell>
                                @if($worker['is_inactive'])
                                    <flux:badge color="red" size="sm">Inactive</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm">Active</flux:badge>
                                    @if(!empty($worker['exception_conflicts']))
                                        <flux:tooltip content="Excluded from payroll: {{ implode(', ', $worker['exception_months']) }} — but client has OT / transactions for {{ implode(', ', $worker['exception_conflicts']) }}">
                                            <flux:badge color="red" size="sm" icon="exclamation-triangle" class="mt-1">Exception</flux:badge>
                                        </flux:tooltip>
                                    @elseif(!empty($worker['exception_months']))
                                        <flux:tooltip content="Excluded from payroll: {{ implode(', ', $worker['exception_months']) }}">
                                            <flux:badge color="amber" size="sm" icon="pause-circle" class="mt-1">Exception</flux:badge>
                                        </flux:tooltip>
                                    @endif
                                @endif
                            </flux:table.cell>

                            <flux:table.cell>
                                <div class="flex justify-center">
                                    <flux:dropdown align="end">
                                        <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" />

                                        <flux:menu>
                                            <flux:menu.item
                                                icon="pencil"
                                                wire:click="openEditModal('{{ $worker['id'] }}')"
                                            >
                                                Edit Salary
                                            </flux:menu.item>

                                            @unless($worker['is_inactive'])
                                                <flux:menu.item
                                                    icon="pause-circle"
                                                    wire:click="openPayrollExceptionModal('{{ $worker['id'] }}', '{{ addslashes($worker['name']) }}', '{{ $worker['passport'] }}', '{{ $worker['contractor_clab'] }}')"
                                                >
                                                    Payroll Exception
                                                </flux:menu.item>
                                            @endunless

                                            <flux:menu.separator />

                                            @if($worker['is_inactive'])
                                                <flux:menu.item
                                                    icon="check-circle"
                                                    wire:click="reactivateWorker({{ $worker['inactive_mark_id'] }})"
                                                    wire:confirm="Reactivate {{ addslashes($worker['name']) }} at {{ $worker['contractor_clab'] }}? The contract end date set when they were deactivated will be put back."
                                                >
                                                    Reactivate
                                                </flux:menu.item>
                                            @else
                                                <flux:menu.item
                                                    variant="danger"
                                                    icon="x-circle"
                                                    wire:click="openDeactivateModal('{{ $worker['id'] }}', '{{ addslashes($worker['name']) }}', '{{ $worker['passport'] }}', '{{ $worker['contractor_clab'] }}')"
                                                >
                                                    Deactivate
                                                </flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="9" class="text-center py-8">
                                <div class="flex flex-col items-center gap-2">
                                    <flux:icon.users class="size-8 text-zinc-400" />
                                    <p class="text-zinc-600 dark:text-zinc-400">No workers found matching your filters.</p>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        <!-- Pagination -->
        <flux:pagination :paginator="$workersList" class="mt-4" />
    </flux:card>

    <!-- Salary Adjustment History -->
    <flux:card class="p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="text-lg font-semibold text-zinc-900 dark:text-zinc-100">Salary Adjustment History</h3>
                <p class="text-xs text-zinc-600 dark:text-zinc-400 mt-1">{{ number_format($salaryHistory->total()) }} salary change(s), newest first</p>
            </div>
            <flux:button variant="ghost" size="sm" wire:click="toggleHistory" icon="{{ $showHistory ? 'chevron-up' : 'chevron-down' }}" icon-variant="outline">
                {{ $showHistory ? 'Hide' : 'Show' }} History
            </flux:button>
        </div>

        @if($showHistory)
            <div class="overflow-x-auto" x-data x-transition>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Date</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Worker</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Old Salary</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">New Salary</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Change</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Adjusted By</span></flux:table.column>
                        <flux:table.column><span class="text-left text-xs font-medium text-zinc-600 dark:text-zinc-400">Remarks</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse($salaryHistory as $history)
                            <flux:table.row :key="$history->id">
                                <flux:table.cell variant="strong">
                                    <div class="text-xs">
                                        {{ $history->created_at->format('d M Y') }}<br>
                                        <span class="text-zinc-500 dark:text-zinc-400">{{ $history->created_at->format('H:i') }}</span>
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    <div>
                                        <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $history->worker_name }}</p>
                                        <p class="text-xs text-zinc-600 dark:text-zinc-400">{{ $history->worker_passport }}</p>
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    <span class="text-zinc-600 dark:text-zinc-400">RM {{ number_format($history->old_salary, 2) }}</span>
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    <span class="text-blue-600 dark:text-blue-400 font-semibold">RM {{ number_format($history->new_salary, 2) }}</span>
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    @php
                                        $difference = $history->new_salary - $history->old_salary;
                                        $isIncrease = $difference > 0;
                                    @endphp
                                    <div class="text-xs">
                                        <span class="{{ $isIncrease ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}">
                                            {{ $isIncrease ? '+' : '' }}RM {{ number_format(abs($difference), 2) }}
                                        </span>
                                        <br>
                                        <span class="text-zinc-500 dark:text-zinc-400">
                                            ({{ $isIncrease ? '+' : '' }}{{ number_format($history->percentage_change, 1) }}%)
                                        </span>
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    {{ $history->adjustedBy->name ?? 'Unknown' }}
                                </flux:table.cell>

                                <flux:table.cell variant="strong">
                                    <span class="text-xs text-zinc-600 dark:text-zinc-400">{{ $history->remarks ?: '-' }}</span>
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="7">
                                    <div class="py-8 text-center">
                                        <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100 mb-2">No History Yet</p>
                                        <p class="text-xs text-zinc-600 dark:text-zinc-400">
                                            Salary adjustments will appear here after you make changes.
                                        </p>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>

                <!-- Pagination -->
                <flux:pagination :paginator="$salaryHistory" class="mt-4" />
            </div>
        @endif
    </flux:card>

    <!-- Inactive Workers History -->
    @if($inactiveWorkersList->total() > 0)
        <flux:card class="p-4 sm:p-6 dark:bg-zinc-900 rounded-lg">
            <div class="mb-4 flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-900 dark:text-zinc-100">Deactivated Workers</h3>
                    <p class="text-xs text-zinc-600 dark:text-zinc-400 mt-1">{{ number_format($inactiveWorkersList->total()) }} worker(s) currently deactivated</p>
                </div>
                <flux:button variant="ghost" size="sm" wire:click="toggleDeactivatedWorkers" icon="{{ $showDeactivatedWorkers ? 'chevron-up' : 'chevron-down' }}" icon-variant="outline">
                    {{ $showDeactivatedWorkers ? 'Hide' : 'Show' }} List
                </flux:button>
            </div>

            @if($showDeactivatedWorkers)
            <div class="overflow-x-auto" x-data x-transition>
            <flux:table>
                <flux:table.columns>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Worker</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Contractor</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Reason</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Deactivated By</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Date</span></flux:table.column>
                    <flux:table.column><span class="text-xs font-medium text-zinc-600 dark:text-zinc-400">Contract Ended</span></flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach($inactiveWorkersList as $inactive)
                        <flux:table.row :key="$inactive->id">
                            <flux:table.cell variant="strong">
                                <div class="flex flex-col">
                                    <span>{{ $inactive->worker_name }}</span>
                                    <span class="text-xs text-zinc-500">{{ $inactive->worker_passport }}</span>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $inactive->contractor_clab_no }}</flux:table.cell>
                            <flux:table.cell>{{ $inactive->reason ?: '-' }}</flux:table.cell>
                            <flux:table.cell>{{ $inactive->deactivatedBy->name ?? 'Unknown' }}</flux:table.cell>
                            <flux:table.cell>{{ $inactive->deactivated_at->format('d M Y H:i') }}</flux:table.cell>
                            <flux:table.cell>{{ $inactive->contract_end_date?->format('d/m/Y') ?? '-' }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="check-circle"
                                    wire:click="reactivateWorker({{ $inactive->id }})"
                                    wire:confirm="Reactivate {{ addslashes($inactive->worker_name) }} at {{ $inactive->contractor_clab_no }}?{{ $inactive->ended_contracts ? ' The contract end date set when they were deactivated will be put back.' : '' }}"
                                >
                                    Reactivate
                                </flux:button>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            <!-- Pagination -->
            <flux:pagination :paginator="$inactiveWorkersList" class="mt-4" />
            </div>
            @endif
        </flux:card>
    @endif
</div>

<!-- Edit Salary Modal -->
@if($showEditModal)
    <flux:modal name="edit-salary" class="md:w-96 space-y-6" wire:model="showEditModal">
        <div>
            <flux:heading size="lg">Edit Basic Salary</flux:heading>
            <flux:subheading>Update basic salary for {{ $editingWorkerName }}</flux:subheading>
        </div>

        <flux:input
            wire:model="editingBasicSalary"
            label="Basic Salary (RM)"
            type="number"
            step="0.01"
            min="0"
            max="99999.99"
            placeholder="0.00"
        />

        <flux:textarea
            wire:model="remarks"
            label="Remarks (Optional)"
            rows="3"
            placeholder="Reason for salary adjustment..."
        />

        <div class="flex gap-2 justify-end">
            <flux:button variant="ghost" wire:click="closeEditModal">Cancel</flux:button>
            <flux:button variant="primary" wire:click="updateBasicSalary">
                Save Changes
            </flux:button>
        </div>
    </flux:modal>
@endif

<!-- Remove from Payroll Modal -->
<flux:modal name="remove-from-payroll" class="md:w-96 space-y-6" wire:model="showRemoveFromPayrollModal">
    <div>
        <flux:heading size="lg">Remove from Current Payroll?</flux:heading>
        <flux:subheading>{{ $deactivatingWorkerName }}</flux:subheading>
    </div>

    @if($payrollSubmissionToRemove)
    <div class="rounded-lg bg-blue-50 dark:bg-blue-950 p-4 border border-blue-200 dark:border-blue-800">
        <div class="flex gap-3">
            <flux:icon.information-circle class="size-5 text-blue-600 dark:text-blue-400 flex-shrink-0 mt-0.5" />
            <div class="text-sm text-blue-900 dark:text-blue-100">
                <p>This worker is currently included in the <strong>{{ $payrollSubmissionToRemove['month_year'] }}</strong> payroll for <strong>{{ $payrollSubmissionToRemove['contractor_clab_no'] ?? '' }}</strong> (status: <strong>{{ $payrollSubmissionToRemove['status'] }}</strong>).</p>
                @if(($payrollSubmissionToRemove['status'] ?? null) === 'approved')
                    <p class="mt-2">This payroll is already approved. Removing the worker sends it back for review, so its final amount must be confirmed again.</p>
                @endif
                <p class="mt-2">Do you want to remove <strong>{{ $deactivatingWorkerName }}</strong> from this payroll?</p>
            </div>
        </div>
    </div>
    @endif

    <div class="flex gap-2 justify-end">
        <flux:button variant="ghost" wire:click="skipRemoveFromPayroll">No, Keep in Payroll</flux:button>
        <flux:button variant="danger" wire:click="confirmRemoveFromPayroll">
            Yes, Remove from Payroll
        </flux:button>
    </div>
</flux:modal>

<!-- Payroll Exception Modal -->
<flux:modal name="payroll-exception" class="md:w-[28rem] space-y-6" wire:model="showPayrollExceptionModal" @close="closePayrollExceptionModal">
    <div>
        <flux:heading size="lg">Payroll Exception</flux:heading>
        <flux:subheading>{{ $exceptionWorker['name'] ?? '' }} &middot; {{ $exceptionWorker['passport'] ?? '' }}</flux:subheading>
    </div>

    <div class="rounded-lg bg-amber-50 dark:bg-amber-950 p-4 border border-amber-200 dark:border-amber-800">
        <div class="flex gap-3">
            <flux:icon.information-circle class="size-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" />
            <div class="text-sm text-amber-900 dark:text-amber-100">
                The worker stays active but is excluded from payroll submissions and OT / transaction entry
                for the selected months. They return to payroll automatically afterwards.
            </div>
        </div>
    </div>

    <div>
        <div class="flex items-center justify-between mb-2">
            <flux:label>Payroll Months</flux:label>
            <span class="text-xs text-zinc-500">{{ count($exceptionMonths) }} / {{ \App\Models\PayrollException::MAX_MONTHS }} selected</span>
        </div>
        <div class="grid grid-cols-3 gap-2">
            @foreach($this->getExceptionMonthOptions() as $key => $label)
                @php
                    $isSelected = in_array($key, $exceptionMonths);
                    $isConflict = in_array($key, $exceptionConflictMonths);
                    $isBlocked = !$isSelected && !$isConflict && in_array($key, $exceptionBlockedMonths);
                @endphp
                <button
                    type="button"
                    wire:click="toggleExceptionMonth('{{ $key }}')"
                    wire:key="exception-month-{{ $key }}"
                    @disabled($isBlocked)
                    @if($isBlocked) title="Client already entered OT / transactions for this payroll month" @endif
                    @if($isConflict) title="Excepted, but client has OT / transactions for this payroll month" @endif
                    @class([
                        'rounded-lg border px-3 py-2 text-sm font-medium transition',
                        'border-amber-500 bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100' => $isSelected && !$isConflict,
                        'border-red-500 bg-red-50 text-red-800 dark:bg-red-950 dark:text-red-200' => $isSelected && $isConflict,
                        'border-dashed border-red-300 text-red-600 hover:bg-red-50 dark:border-red-800 dark:text-red-400 dark:hover:bg-red-950' => !$isSelected && $isConflict,
                        'cursor-not-allowed border-dashed border-zinc-200 text-zinc-400 line-through dark:border-zinc-700 dark:text-zinc-600' => $isBlocked,
                        'border-zinc-200 text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800' => !$isSelected && !$isBlocked && !$isConflict,
                    ])
                >
                    @if($isConflict)
                        <flux:icon.exclamation-triangle variant="micro" class="inline size-4 -mt-0.5" />
                    @endif
                    {{ $label }}
                </button>
            @endforeach
        </div>
        <flux:error name="exceptionMonths" />
        @if(!empty(array_diff($exceptionBlockedMonths, $exceptionMonths, $exceptionConflictMonths)))
            <p class="mt-2 text-xs text-zinc-500">Crossed-out months can't be selected because the client already entered OT or transactions for them.</p>
        @endif
    </div>

    @if(!empty($exceptionConflictMonths))
        <div class="rounded-lg bg-red-50 dark:bg-red-950 p-4 border border-red-200 dark:border-red-800">
            <div class="flex gap-3">
                <flux:icon.exclamation-triangle class="size-5 text-red-600 dark:text-red-400 flex-shrink-0 mt-0.5" />
                <div class="text-sm text-red-900 dark:text-red-100">
                    <strong>OT / transactions found in excepted {{ count($exceptionConflictMonths) > 1 ? 'months' : 'month' }}:</strong>
                    {{ collect($exceptionConflictMonths)->map(fn ($k) => $this->getExceptionMonthOptions()[$k] ?? $k)->join(', ') }}
                    <p class="mt-1">The client entered OT or transactions for this worker even though they are excluded from that payroll. These amounts will not be paid while the exception stays. Untick the month to include the worker (and their OT) in payroll, or ask the client to clear the entries.</p>
                </div>
            </div>
        </div>
    @endif

    <flux:textarea
        wire:model="exceptionRemarks"
        label="Remarks"
        rows="3"
        placeholder="e.g. Worker on home leave, returning in December"
    />

    <div class="flex gap-2 justify-end">
        <flux:button variant="ghost" wire:click="closePayrollExceptionModal">Cancel</flux:button>
        <flux:button variant="primary" wire:click="savePayrollException">
            Save Exception
        </flux:button>
    </div>
</flux:modal>

<!-- Deactivate Worker Modal -->
<flux:modal name="deactivate-worker" class="md:w-96 space-y-6" wire:model="showDeactivateModal">
    <div>
        <flux:heading size="lg">Deactivate Worker</flux:heading>
        <flux:subheading>{{ $deactivatingWorkerName }} at {{ $deactivatingContractorClab ?: 'no contractor' }}</flux:subheading>
    </div>

    <div class="rounded-lg bg-yellow-50 dark:bg-yellow-950 p-4 border border-yellow-200 dark:border-yellow-800">
        <div class="flex gap-3">
            <flux:icon.exclamation-triangle class="size-5 text-yellow-600 dark:text-yellow-400 flex-shrink-0 mt-0.5" />
            <div class="text-sm text-yellow-900 dark:text-yellow-100">
                <strong>At {{ $deactivatingContractorClab }} only, this will:</strong>
                <ul class="list-disc ml-5 mt-2">
                    <li>End the worker's contract on the last working day below (in SKIM)</li>
                    <li>Hide this worker from the contractor's timesheets and OT entry</li>
                    <li>Exclude the worker from the contractor's payroll, including this month's</li>
                </ul>
                <p class="mt-2">The worker can still be paid by another contractor that CLAB gives them a new contract with.</p>
            </div>
        </div>
    </div>

    <flux:input
        wire:model.live="deactivateEndDate"
        type="date"
        label="Last working day at {{ $deactivatingContractorClab }}"
    />

    <div class="text-sm text-zinc-600 dark:text-zinc-400">
        @forelse($this->deactivatingContracts as $contract)
            <div>Contract #{{ $contract->con_id }}: {{ $contract->con_start?->format('d/m/Y') }} – {{ $contract->effective_end?->format('d/m/Y') }} will end on {{ $deactivateEndDate ? \Carbon\Carbon::parse($deactivateEndDate)->format('d/m/Y') : '-' }}</div>
        @empty
            <div>No contract with {{ $deactivatingContractorClab }} runs past this date, so no contract will change.</div>
        @endforelse
    </div>

    <flux:textarea
        wire:model="deactivateReason"
        label="Reason (Optional)"
        rows="3"
        placeholder="Why is this worker being deactivated?"
    />

    <div class="flex gap-2 justify-end">
        <flux:button variant="ghost" wire:click="closeDeactivateModal">Cancel</flux:button>
        <flux:button variant="danger" wire:click="confirmDeactivate">
            Deactivate Worker
        </flux:button>
    </div>
</flux:modal>
