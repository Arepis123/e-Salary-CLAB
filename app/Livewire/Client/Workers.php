<?php

namespace App\Livewire\Client;

use App\Exports\WorkersExport;
use App\Models\InactiveWorker;
use App\Services\ContractWorkerService;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;

class Workers extends Component
{
    use WithPagination;

    protected ContractWorkerService $contractWorkerService;

    #[Url]
    public $search = '';

    #[Url]
    public $status = 'all';

    #[Url]
    public $country = 'all';

    #[Url]
    public $position = 'all';

    #[Url]
    public $expiryStatus = 'all';

    #[Url]
    public $sortBy = 'status';

    #[Url]
    public $sortDirection = 'asc';

    public function boot(ContractWorkerService $contractWorkerService)
    {
        $this->contractWorkerService = $contractWorkerService;
    }

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function updatedStatus()
    {
        $this->resetPage();
    }

    public function updatedCountry()
    {
        $this->resetPage();
    }

    public function updatedPosition()
    {
        $this->resetPage();
    }

    public function updatedExpiryStatus()
    {
        $this->resetPage();
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->status = 'all';
        $this->country = 'all';
        $this->position = 'all';
        $this->expiryStatus = 'all';
        $this->resetPage();
    }

    public function sortByColumn($column)
    {
        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }
        $this->resetPage();
    }

    public function export()
    {
        $clabNo = auth()->user()->contractor_clab_no ?? auth()->user()->username;

        if (! $clabNo) {
            return;
        }

        // Get all contracted workers with current filters applied
        $allWorkers = $this->contractWorkerService->getContractedWorkers($clabNo);

        $manuallyInactiveIds = InactiveWorker::idsForContractor($clabNo);
        $isActive = fn ($worker) => $worker->contract_info && $worker->contract_info->isActive() && ! in_array($worker->wkr_id, $manuallyInactiveIds);

        // Apply the same filters as in render()
        if ($this->search) {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return str_contains(strtolower($worker->name), strtolower($this->search)) ||
                       str_contains(strtolower($worker->ic_number), strtolower($this->search)) ||
                       str_contains(strtolower($worker->wkr_id), strtolower($this->search));
            });
        }

        if ($this->status && $this->status !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) use ($isActive) {
                if ($this->status === 'active') {
                    return $isActive($worker);
                } elseif ($this->status === 'inactive') {
                    return ! $isActive($worker);
                }

                return true;
            });
        }

        if ($this->country && $this->country !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return $worker->country && $worker->country->cty_code === $this->country;
            });
        }

        if ($this->position && $this->position !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return $worker->workTrade && $worker->workTrade->trade_code === $this->position;
            });
        }

        if ($this->expiryStatus && $this->expiryStatus !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                $passportExpired = $worker->wkr_passexp && $worker->wkr_passexp->isPast();
                $passportExpiringSoon = $worker->wkr_passexp && $worker->wkr_passexp->isFuture() && now()->diffInDays($worker->wkr_passexp, false) <= 60;
                $permitExpired = $worker->wkr_permitexp && $worker->wkr_permitexp->isPast();
                $permitExpiringSoon = $worker->wkr_permitexp && $worker->wkr_permitexp->isFuture() && now()->diffInDays($worker->wkr_permitexp, false) <= 30;

                return match ($this->expiryStatus) {
                    'expired' => $passportExpired || $permitExpired,
                    'expiring_soon' => ($passportExpiringSoon || $permitExpiringSoon) && ! $passportExpired && ! $permitExpired,
                    'valid' => ! $passportExpired && ! $permitExpired && ! $passportExpiringSoon && ! $permitExpiringSoon,
                    default => true,
                };
            });
        }

        // Name the file after the client's registered company so a downloaded
        // export is identifiable without opening it.
        $companyName = \App\Models\Contractor::where('ctr_clab_no', $clabNo)->value('ctr_comp_name')
            ?: (auth()->user()->name ?: $clabNo);

        $fileName = $this->sanitiseFileName($companyName).'_Workers_'.now()->format('Y-m-d').'.xlsx';

        return Excel::download(new WorkersExport($allWorkers, $clabNo), $fileName);
    }

    /**
     * Reduce a company name to something safe for a download filename:
     * no path separators or characters Windows/Excel reject.
     */
    protected function sanitiseFileName(string $name): string
    {
        $name = preg_replace('/[\\/:*?"<>|]+/', ' ', $name);
        $name = preg_replace('/\s+/', ' ', trim((string) $name));

        return $name !== '' ? str_replace(' ', '_', $name) : 'Workers';
    }

    public function render()
    {
        $clabNo = auth()->user()->contractor_clab_no ?? auth()->user()->username;

        if (! $clabNo) {
            return view('livewire.client.workers', [
                'workers' => new LengthAwarePaginator([], 0, 10, 1, ['path' => request()->url()]),
                'stats' => [
                    'total_workers' => 0,
                    'active_workers' => 0,
                    'inactive_workers' => 0,
                    'average_salary' => 0,
                ],
                'countries' => collect([]),
                'positions' => collect([]),
            ]);
        }

        // Get all contracted workers
        $allWorkers = $this->contractWorkerService->getContractedWorkers($clabNo);

        // Pull the current bank record for every worker in one query rather than
        // lazy-loading it per row while sorting/rendering.
        $allWorkers->load('latestBank');

        $manuallyInactiveIds = InactiveWorker::idsForContractor($clabNo);
        $isActive = fn ($worker) => $worker->contract_info && $worker->contract_info->isActive() && ! in_array($worker->wkr_id, $manuallyInactiveIds);

        // Get unique countries and positions for filters
        $countries = $allWorkers->pluck('country')->filter()->unique('cty_code')->sortBy('cty_desc')->values();
        $positions = $allWorkers->pluck('workTrade')->filter()->unique('trade_code')->sortBy('trade_desc')->values();

        // Apply search filter
        if ($this->search) {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return str_contains(strtolower($worker->name), strtolower($this->search)) ||
                       str_contains(strtolower($worker->ic_number), strtolower($this->search)) ||
                       str_contains(strtolower($worker->wkr_id), strtolower($this->search));
            });
        }

        // Apply status filter
        if ($this->status && $this->status !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) use ($isActive) {
                if ($this->status === 'active') {
                    return $isActive($worker);
                } elseif ($this->status === 'inactive') {
                    return ! $isActive($worker);
                }

                return true;
            });
        }

        // Apply country filter
        if ($this->country && $this->country !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return $worker->country && $worker->country->cty_code === $this->country;
            });
        }

        // Apply position filter
        if ($this->position && $this->position !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                return $worker->workTrade && $worker->workTrade->trade_code === $this->position;
            });
        }

        // Apply expiry status filter
        if ($this->expiryStatus && $this->expiryStatus !== 'all') {
            $allWorkers = $allWorkers->filter(function ($worker) {
                $passportExpired = $worker->wkr_passexp && $worker->wkr_passexp->isPast();
                $passportExpiringSoon = $worker->wkr_passexp && $worker->wkr_passexp->isFuture() && now()->diffInDays($worker->wkr_passexp, false) <= 60;
                $permitExpired = $worker->wkr_permitexp && $worker->wkr_permitexp->isPast();
                $permitExpiringSoon = $worker->wkr_permitexp && $worker->wkr_permitexp->isFuture() && now()->diffInDays($worker->wkr_permitexp, false) <= 30;

                return match ($this->expiryStatus) {
                    'expired' => $passportExpired || $permitExpired,
                    'expiring_soon' => ($passportExpiringSoon || $permitExpiringSoon) && ! $passportExpired && ! $permitExpired,
                    'valid' => ! $passportExpired && ! $permitExpired && ! $passportExpiringSoon && ! $permitExpiringSoon,
                    default => true,
                };
            });
        }

        // Apply sorting
        $allWorkers = $allWorkers->sort(function ($a, $b) use ($isActive) {
            $primaryA = match ($this->sortBy) {
                'wkr_id' => $a->wkr_id,
                'name' => strtolower($a->name),
                'ic_number' => $a->ic_number,
                'passport_expiry' => $a->wkr_passexp ? $a->wkr_passexp->timestamp : 0,
                'permit_expiry' => $a->wkr_permitexp ? $a->wkr_permitexp->timestamp : 0,
                'country' => strtolower($a->country->cty_desc ?? ''),
                'position' => strtolower($a->workTrade->trade_desc ?? ''),
                'basic_salary' => $a->basic_salary ?? 0,
                'bank_name' => strtolower($a->latestBank->bank_name ?? ''),
                'account_no' => strtolower($a->latestBank->account_no ?? ''),
                'status' => $isActive($a) ? 0 : 1,
                default => $a->wkr_id,
            };

            $primaryB = match ($this->sortBy) {
                'wkr_id' => $b->wkr_id,
                'name' => strtolower($b->name),
                'ic_number' => $b->ic_number,
                'passport_expiry' => $b->wkr_passexp ? $b->wkr_passexp->timestamp : 0,
                'permit_expiry' => $b->wkr_permitexp ? $b->wkr_permitexp->timestamp : 0,
                'country' => strtolower($b->country->cty_desc ?? ''),
                'position' => strtolower($b->workTrade->trade_desc ?? ''),
                'basic_salary' => $b->basic_salary ?? 0,
                'bank_name' => strtolower($b->latestBank->bank_name ?? ''),
                'account_no' => strtolower($b->latestBank->account_no ?? ''),
                'status' => $isActive($b) ? 0 : 1,
                default => $b->wkr_id,
            };

            // Primary sort comparison
            $comparison = $primaryA <=> $primaryB;

            // If primary values are equal, sort by name as secondary
            if ($comparison === 0) {
                $comparison = strtolower($a->name) <=> strtolower($b->name);
            }

            // Apply sort direction
            return $this->sortDirection === 'desc' ? -$comparison : $comparison;
        })->values();

        // Calculate statistics
        $activeWorkers = $allWorkers->filter(fn ($worker) => $isActive($worker));

        $totalSalary = $allWorkers->sum(function ($worker) {
            return $worker->basic_salary ?? 0;
        });

        $averageSalary = $allWorkers->count() > 0
            ? $totalSalary / $allWorkers->count()
            : 0;

        $stats = [
            'total_workers' => $allWorkers->count(),
            'active_workers' => $activeWorkers->count(),
            'inactive_workers' => $allWorkers->count() - $activeWorkers->count(),
            'average_salary' => $averageSalary,
        ];

        // Pagination
        $perPage = 10;
        $currentPage = $this->getPage();
        $workers = new LengthAwarePaginator(
            $allWorkers->slice(($currentPage - 1) * $perPage, $perPage)->values(),
            $allWorkers->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url()]
        );

        return view('livewire.client.workers', [
            'workers' => $workers,
            'stats' => $stats,
            'countries' => $countries,
            'positions' => $positions,
            'manuallyInactiveIds' => $manuallyInactiveIds,
            'exceptionMonthsByWorker' => \App\Models\PayrollException::upcomingMonthsByWorker($clabNo),
        ])->layout('components.layouts.app', ['title' => __('My Workers')]);
    }
}
