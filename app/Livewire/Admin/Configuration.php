<?php

namespace App\Livewire\Admin;

use App\Models\ContractWorker;
use App\Models\InactiveWorker;
use App\Models\SalaryAdjustment;
use App\Models\Worker;
use App\Services\ContractorWindowService;
use App\Services\ContractTerminationService;
use App\Services\WorkerService;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Configuration extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url]
    public $countryFilter = '';

    #[Url]
    public $positionFilter = '';

    #[Url]
    public $sortBy = 'name';

    #[Url]
    public $sortDirection = 'asc';

    public $showEditModal = false;

    public $editingWorkerId = null;

    public $editingWorkerName = '';

    public $editingWorkerPassport = '';

    public $editingBasicSalary = '';

    public $remarks = '';

    public $stats = [];

    public $showHistory = false;

    public $showDeactivatedWorkers = false;

    // Window management properties
    public $activeTab = 'contractor-settings';

    public $showWindowModal = false;

    public $selectedContractorClab = '';

    public $selectedContractorName = '';

    public $windowAction = '';

    public $windowRemarks = '';

    public $windowStats = [];

    // OT entry window filter (applies to the merged contractor settings table)
    public $windowStatusFilter = ''; // '', 'open', or 'closed'

    // PIC (person in charge) assignment properties
    public $picSearch = '';

    public $picRoleFilter = '';

    public $showPicAssignmentModal = false;

    public $assigningUserId = null;

    public $assigningUserName = '';

    public $picSelectedClabs = [];

    public $picContractorSearch = '';

    public $picSelectAll = false;

    /** contractor_clab_no => name of the PIC already managing it (excluding the one being edited) */
    public $picTakenClabs = [];

    // PIC acronym (short tag shown on the salary list)
    public $showPicAcronymModal = false;

    public $acronymUserId = null;

    public $acronymUserName = '';

    public $picAcronym = '';

    // Contractor configuration properties
    public $contractorConfigs = [];

    public $showConfigHistory = false;

    // Per-contractor change history (timeline modal)
    public $showContractorHistoryModal = false;

    public $historyContractorClab = '';

    public $historyContractorName = '';

    public $contractorChangeHistory = [];

    // Contractor-specific settings filters
    public $configSearch = '';

    public $configContractorFilter = '';

    public $configOverrideFilter = ''; // '', 'with', or 'without'

    public $editingContractorClab = '';

    public $editingContractorName = '';

    public $editServiceChargeExempt = false;

    public $editPenaltyExempt = false;

    public $editPaymentEnabled = true;

    public $editEnabledDeductions = []; // Array of deduction template IDs

    // Payment lock confirmation modal
    public $togglePaymentClab = '';

    public $togglePaymentName = '';

    public $togglePaymentCurrentlyEnabled = true;

    // Deduction template management
    public $deductionTemplates = [];

    public $showTemplateModal = false;

    public $editingTemplateId = null;

    public $templateName = '';

    public $templateDescription = '';

    public $templateAmount = '';

    public $templateType = 'contractor'; // 'contractor' or 'worker'

    public $templateMonths = [];

    public $templatePeriods = []; // Target payroll periods for worker-level deductions

    public $templateIsActive = true;

    // Worker assignment modal properties
    public $showWorkerAssignmentModal = false;

    public $selectedTemplateId = null;

    public $selectedTemplateName = '';

    public $workerFilterContractor = '';

    public $workerFilterPeriods = [];

    public $availableWorkers = [];

    public $assignedWorkers = [];

    public $selectedWorkerIds = [];

    public $assignmentNotes = '';

    // Contractor assignment modal properties
    public $showContractorAssignmentModal = false;

    public $selectedContractorIds = [];

    public $selectAllContractors = false;

    protected WorkerService $workerService;

    protected ContractorWindowService $windowService;

    protected \App\Services\ContractorConfigurationService $configService;

    protected \App\Services\BillplzService $billplzService;

    // Payment sync properties
    public $isSyncingPayments = false;

    public $syncResults = [];

    // Cancelled payment sync properties
    public $isSyncingCancelledPayments = false;

    public $cancelledSyncResults = [];

    public $cancelledSyncMonth;

    public $cancelledSyncYear;

    // Worker settings properties
    public $workerSearch = '';

    public $workerContractorFilter = '';

    public $workerStatusFilter = '';

    public $workersPerPage = 15;

    public $showDeactivateModal = false;

    public $deactivatingWorkerId = '';

    public $deactivatingWorkerName = '';

    public $deactivatingWorkerPassport = '';

    public $deactivatingContractorClab = '';

    public $deactivateReason = '';

    // Last working day at the contractor: written to con_end_new of the
    // worker's contract(s) with that contractor
    public $deactivateEndDate = '';

    public $showRemoveFromPayrollModal = false;

    public $payrollSubmissionToRemove = null;  // ['id', 'month_year', 'status']

    // Payroll exception (pause worker from payroll for up to 3 months)
    public $showPayrollExceptionModal = false;

    public $exceptionWorker = [];  // ['id', 'name', 'passport', 'contractor_clab']

    public $exceptionMonths = [];  // selected 'Y-m' keys

    public $exceptionRemarks = '';

    public $exceptionBlockedMonths = [];  // 'Y-m' keys where client already entered OT/transactions

    public $exceptionConflictMonths = [];  // saved exception months that nevertheless have OT/transactions

    // Uploads (document management) properties
    public $uploadedDocuments = [];

    public $uploadKey = 'faq';

    public $uploadTitle = '';

    public $uploadDescription = '';

    public $uploadFile;

    public function boot(
        WorkerService $workerService,
        ContractorWindowService $windowService,
        \App\Services\ContractorConfigurationService $configService,
        \App\Services\BillplzService $billplzService
    ) {
        $this->workerService = $workerService;
        $this->windowService = $windowService;
        $this->configService = $configService;
        $this->billplzService = $billplzService;
    }

    public function mount()
    {
        // Check if user is super admin
        if (! auth()->user()->isSuperAdmin()) {
            abort(403, 'Unauthorized access. Only Super Admin can access this page.');
        }

        // Set default cancelled sync month/year to current
        $this->cancelledSyncMonth = now()->month;
        $this->cancelledSyncYear = now()->year;

        $this->loadStats();
        $this->loadWindowStats();
        $this->loadContractorConfigs();
        $this->loadDeductionTemplates();
        $this->loadUploadedDocuments();
    }

    // Uploads (document management) methods
    public function loadUploadedDocuments()
    {
        $this->uploadedDocuments = \App\Models\UploadedDocument::with('uploadedBy')
            ->latest()
            ->get();
    }

    public function uploadDocument()
    {
        $this->validate([
            'uploadKey' => 'required|string|in:faq,general',
            'uploadTitle' => 'required|string|max:255',
            'uploadDescription' => 'nullable|string|max:1000',
            'uploadFile' => 'required|file|mimes:pdf|max:10240', // PDF, 10MB max
        ], [], [
            'uploadFile' => 'document',
        ]);

        try {
            $extension = $this->uploadFile->getClientOriginalExtension();
            $fileName = \Illuminate\Support\Str::slug($this->uploadTitle).'_'.now()->format('YmdHis').'.'.$extension;
            $filePath = $this->uploadFile->storeAs('documents', $fileName, 'local');

            // Only the latest FAQ should be active (clients see the most recent active FAQ).
            // Deactivate any previously active FAQ so the admin isn't confused by multiple active ones.
            if ($this->uploadKey === 'faq') {
                \App\Models\UploadedDocument::where('key', 'faq')
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }

            \App\Models\UploadedDocument::create([
                'key' => $this->uploadKey,
                'title' => $this->uploadTitle,
                'description' => $this->uploadDescription,
                'file_path' => $filePath,
                'file_name' => $this->uploadFile->getClientOriginalName(),
                'file_size' => $this->uploadFile->getSize(),
                'mime_type' => $this->uploadFile->getMimeType(),
                'uploaded_by' => auth()->id(),
                'is_active' => true,
            ]);

            Flux::toast(
                variant: 'success',
                heading: 'Document Uploaded',
                text: "\"{$this->uploadTitle}\" has been uploaded successfully."
            );

            $this->reset(['uploadTitle', 'uploadDescription', 'uploadFile']);
            $this->uploadKey = 'faq';
            $this->loadUploadedDocuments();

            // Clear the native file input's visible filename (Livewire cannot reset it server-side)
            $this->dispatch('document-uploaded');
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Upload Failed',
                text: 'Failed to upload document: '.$e->getMessage()
            );
        }
    }

    public function removeUploadFile()
    {
        $this->reset('uploadFile');

        // Clear the native receiver input so the same file can be re-selected
        $this->dispatch('document-uploaded');
    }

    public function toggleDocument(int $documentId)
    {
        try {
            $document = \App\Models\UploadedDocument::findOrFail($documentId);
            $activating = ! $document->is_active;

            // Activating a FAQ deactivates any other active FAQ — only the latest FAQ should be active.
            if ($activating && $document->key === 'faq') {
                \App\Models\UploadedDocument::where('key', 'faq')
                    ->where('id', '!=', $document->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }

            $document->update(['is_active' => $activating]);

            Flux::toast(
                variant: 'success',
                heading: 'Status Updated',
                text: "\"{$document->title}\" is now ".($document->is_active ? 'active' : 'inactive').'.'
            );

            $this->loadUploadedDocuments();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to update document: '.$e->getMessage()
            );
        }
    }

    public function deleteDocument(int $documentId)
    {
        try {
            $document = \App\Models\UploadedDocument::findOrFail($documentId);
            $title = $document->title;

            // Remove the physical file from storage
            if ($document->file_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($document->file_path)) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($document->file_path);
            }

            $document->delete();

            Flux::toast(
                variant: 'success',
                heading: 'Document Deleted',
                text: "\"{$title}\" has been deleted."
            );

            $this->loadUploadedDocuments();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to delete document: '.$e->getMessage()
            );
        }
    }

    public function loadStats()
    {
        // Get worker IDs that have contracts
        $contractedWorkerIds = \App\Models\ContractWorker::pluck('con_wkr_id')->unique();

        $this->stats = [
            'total_workers' => Worker::whereIn('wkr_id', $contractedWorkerIds)->count(),
            'active_workers' => Worker::whereIn('wkr_id', $contractedWorkerIds)->active()->count(),
            'avg_salary' => Worker::whereIn('wkr_id', $contractedWorkerIds)->active()->avg('wkr_salary') ?? 0,
            'total_salary_cost' => Worker::whereIn('wkr_id', $contractedWorkerIds)->active()->sum('wkr_salary') ?? 0,
        ];
    }

    public function updatedCountryFilter()
    {
        $this->resetPage('workersPage');
    }

    public function updatedPositionFilter()
    {
        $this->resetPage('workersPage');
    }

    public function sortByColumn($column)
    {
        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }
        $this->resetPage('workersPage');
    }

    public function openEditModal($workerId)
    {
        $worker = Worker::find($workerId);

        if (! $worker) {
            Flux::toast(variant: 'danger', text: 'Worker not found.');

            return;
        }

        $this->editingWorkerId = $worker->wkr_id;
        $this->editingWorkerName = $worker->wkr_name;
        $this->editingWorkerPassport = $worker->wkr_passno;
        $this->editingBasicSalary = number_format($worker->wkr_salary, 2, '.', '');
        $this->remarks = '';
        $this->showEditModal = true;
    }

    public function closeEditModal()
    {
        $this->showEditModal = false;
        $this->editingWorkerId = null;
        $this->editingWorkerName = '';
        $this->editingWorkerPassport = '';
        $this->editingBasicSalary = '';
        $this->remarks = '';
    }

    public function toggleHistory()
    {
        $this->showHistory = ! $this->showHistory;
    }

    public function toggleDeactivatedWorkers()
    {
        $this->showDeactivatedWorkers = ! $this->showDeactivatedWorkers;
    }

    public function updateBasicSalary()
    {
        $this->validate([
            'editingBasicSalary' => 'required|numeric|min:0|max:99999.99',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            // Update in second database (worker_db)
            $worker = Worker::find($this->editingWorkerId);

            if (! $worker) {
                Flux::toast(variant: 'danger', text: 'Worker not found.');

                return;
            }

            $oldSalary = $worker->wkr_salary;
            $newSalary = $this->editingBasicSalary;

            // Only update if salary changed
            if ($oldSalary == $newSalary) {
                Flux::toast(variant: 'warning', text: 'Salary has not changed.');

                return;
            }

            // Update the worker salary in the second database
            DB::connection('worker_db')
                ->table('workers')
                ->where('wkr_id', $this->editingWorkerId)
                ->update([
                    'wkr_salary' => $newSalary,
                ]);

            // Log the adjustment in our main database
            SalaryAdjustment::create([
                'worker_id' => $this->editingWorkerId,
                'worker_name' => $this->editingWorkerName,
                'worker_passport' => $this->editingWorkerPassport,
                'old_salary' => $oldSalary,
                'new_salary' => $newSalary,
                'adjusted_by' => auth()->id(),
                'remarks' => $this->remarks,
            ]);

            // Clear cache for this worker
            \Cache::forget("worker:{$this->editingWorkerId}");
            \Cache::forget('contract_workers:active');

            Flux::toast(
                variant: 'success',
                heading: 'Salary Updated!',
                text: "Basic salary for {$this->editingWorkerName} updated from RM ".number_format($oldSalary, 2).' to RM '.number_format($newSalary, 2)
            );

            $this->closeEditModal();
            $this->loadStats();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Update Failed',
                text: 'Failed to update basic salary: '.$e->getMessage()
            );
        }
    }

    // Window management methods
    public function loadWindowStats()
    {
        $this->windowStats = $this->windowService->getWindowStatistics();
    }

    public function switchTab(string $tab)
    {
        $this->activeTab = $tab;
    }

    public function openWindowModal(string $clabNo, string $contractorName, string $action)
    {
        $this->selectedContractorClab = $clabNo;
        $this->selectedContractorName = $contractorName;
        $this->windowAction = $action;
        $this->windowRemarks = '';
        $this->showWindowModal = true;
    }

    public function closeWindowModal()
    {
        $this->showWindowModal = false;
        $this->selectedContractorClab = '';
        $this->selectedContractorName = '';
        $this->windowAction = '';
        $this->windowRemarks = '';
    }

    public function confirmWindowAction()
    {
        $this->validate([
            'windowRemarks' => 'nullable|string|max:500',
        ]);

        try {
            if ($this->windowAction === 'open') {
                $setting = $this->windowService->openWindow(
                    $this->selectedContractorClab,
                    auth()->id(),
                    $this->windowRemarks
                );

                Flux::toast(
                    variant: 'success',
                    heading: 'Window Opened',
                    text: "OT entry and transaction window opened for {$this->selectedContractorName}. Locked entries have been unlocked."
                );
            } else {
                $setting = $this->windowService->closeWindow(
                    $this->selectedContractorClab,
                    auth()->id(),
                    $this->windowRemarks
                );

                Flux::toast(
                    variant: 'success',
                    heading: 'Window Closed',
                    text: "OT entry and transaction window closed for {$this->selectedContractorName}."
                );
            }

            $this->closeWindowModal();
            $this->loadWindowStats();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to update window: '.$e->getMessage()
            );
        }
    }

    // PIC (person in charge) assignment methods
    public function updatedPicSearch()
    {
        $this->resetPage('picPage');
    }

    public function updatedPicRoleFilter()
    {
        $this->resetPage('picPage');
    }

    public function clearPicFilters()
    {
        $this->picSearch = '';
        $this->picRoleFilter = '';
        $this->resetPage('picPage');
    }

    /**
     * Open the contractor picker for one admin / super admin.
     */
    public function openPicAssignmentModal(int $userId)
    {
        $user = \App\Models\User::personsInCharge()->find($userId);

        if (! $user) {
            Flux::toast(variant: 'danger', text: 'User not found.');

            return;
        }

        // Inactive admins release their contractors, so they cannot be given new ones
        if (! $user->canBePersonInCharge()) {
            Flux::toast(
                variant: 'warning',
                heading: 'User Inactive',
                text: $user->name.' is inactive. Re-activate the account before assigning contractors.'
            );

            return;
        }

        $this->assigningUserId = $user->id;
        $this->assigningUserName = $user->name;
        $this->picSelectedClabs = $user->assignedClabNos();
        $this->picContractorSearch = '';
        $this->picTakenClabs = $this->loadTakenClabs($user->id);
        $this->picSelectAll = count($this->picSelectedClabs) === count($this->availablePicClabs())
            && ! empty($this->availablePicClabs());
        $this->showPicAssignmentModal = true;
    }

    public function closePicAssignmentModal()
    {
        $this->showPicAssignmentModal = false;
        $this->assigningUserId = null;
        $this->assigningUserName = '';
        $this->picSelectedClabs = [];
        $this->picContractorSearch = '';
        $this->picTakenClabs = [];
        $this->picSelectAll = false;
    }

    /**
     * Contractors already managed by a different PIC — one contractor has one PIC.
     *
     * @return array<string, string> clab no => PIC name
     */
    protected function loadTakenClabs(int $exceptUserId): array
    {
        return \App\Models\UserContractorAssignment::with('user')
            ->where('user_id', '!=', $exceptUserId)
            ->get()
            ->mapWithKeys(fn ($assignment) => [
                $assignment->contractor_clab_no => $assignment->user->name ?? 'another admin',
            ])
            ->toArray();
    }

    /**
     * CLAB numbers the PIC being edited is allowed to tick.
     *
     * @return array<string>
     */
    protected function availablePicClabs(): array
    {
        return collect($this->contractorConfigs)
            ->pluck('contractor_clab_no')
            ->filter()
            ->reject(fn ($clab) => isset($this->picTakenClabs[$clab]))
            ->values()
            ->toArray();
    }

    public function updatedPicSelectAll($value)
    {
        // Only contractors that are free (or already this PIC's) can be ticked
        $this->picSelectedClabs = $value ? $this->availablePicClabs() : [];
    }

    public function updatedPicSelectedClabs()
    {
        // Defensive: a contractor managed by someone else can never stay ticked
        $this->picSelectedClabs = array_values(array_filter(
            $this->picSelectedClabs,
            fn ($clab) => ! isset($this->picTakenClabs[$clab])
        ));

        $available = count($this->availablePicClabs());
        $this->picSelectAll = $available > 0 && count($this->picSelectedClabs) === $available;
    }

    /**
     * Replace the contractor list this PIC manages with the ticked selection.
     */
    public function savePicAssignments()
    {
        if (! $this->assigningUserId) {
            return;
        }

        $user = \App\Models\User::find($this->assigningUserId);

        if (! $user || ! $user->canBePersonInCharge()) {
            Flux::toast(
                variant: 'danger',
                heading: 'Cannot Assign',
                text: 'Only active admins can manage contractors.'
            );

            $this->closePicAssignmentModal();

            return;
        }

        try {
            $existing = \App\Models\UserContractorAssignment::where('user_id', $this->assigningUserId)
                ->pluck('contractor_clab_no')
                ->all();

            $selected = array_values(array_unique($this->picSelectedClabs));

            // Skip anything claimed by another PIC in the meantime
            $taken = $this->loadTakenClabs($this->assigningUserId);
            $rejected = array_values(array_intersect($selected, array_keys($taken)));
            $selected = array_values(array_diff($selected, $rejected));

            $toRemove = array_diff($existing, $selected);
            $toAdd = array_diff($selected, $existing);

            if (! empty($toRemove)) {
                \App\Models\UserContractorAssignment::where('user_id', $this->assigningUserId)
                    ->whereIn('contractor_clab_no', $toRemove)
                    ->delete();
            }

            foreach ($toAdd as $clabNo) {
                \App\Models\UserContractorAssignment::create([
                    'user_id' => $this->assigningUserId,
                    'contractor_clab_no' => $clabNo,
                    'assigned_by' => auth()->id(),
                ]);
            }

            if (! empty($rejected)) {
                Flux::toast(
                    variant: 'warning',
                    heading: 'Some Contractors Skipped',
                    text: count($rejected).' contractor(s) are already managed by another PIC and were not assigned.'
                );
            }

            Flux::toast(
                variant: 'success',
                heading: 'Contractors Assigned',
                text: $this->assigningUserName.' now manages '.count($selected).' contractor(s).'
            );

            $this->closePicAssignmentModal();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to save assignments: '.$e->getMessage()
            );
        }
    }

    /**
     * Open the acronym editor for one admin / super admin.
     */
    public function openPicAcronymModal(int $userId)
    {
        $user = \App\Models\User::personsInCharge()->find($userId);

        if (! $user) {
            Flux::toast(variant: 'danger', text: 'User not found.');

            return;
        }

        $this->acronymUserId = $user->id;
        $this->acronymUserName = $user->name;
        $this->picAcronym = (string) $user->pic_acronym;
        $this->resetValidation('picAcronym');
        $this->showPicAcronymModal = true;
    }

    public function closePicAcronymModal()
    {
        $this->showPicAcronymModal = false;
        $this->acronymUserId = null;
        $this->acronymUserName = '';
        $this->picAcronym = '';
        $this->resetValidation('picAcronym');
    }

    /**
     * Save the acronym (1-3 letters, unique). Blank clears it.
     */
    public function savePicAcronym()
    {
        $user = \App\Models\User::personsInCharge()->find($this->acronymUserId);

        if (! $user) {
            $this->closePicAcronymModal();

            return;
        }

        $this->picAcronym = strtoupper(trim($this->picAcronym));

        $this->validate([
            'picAcronym' => [
                'nullable',
                'regex:/^[A-Z]{1,3}$/',
                \Illuminate\Validation\Rule::unique('users', 'pic_acronym')->ignore($user->id),
            ],
        ], [
            'picAcronym.regex' => 'Use 1 to 3 letters only.',
            'picAcronym.unique' => 'This acronym is already used by another admin.',
        ]);

        $user->update(['pic_acronym' => $this->picAcronym !== '' ? $this->picAcronym : null]);

        Flux::toast(
            variant: 'success',
            heading: 'Acronym Saved',
            text: $this->picAcronym !== ''
                ? $user->name.' is now shown as '.$this->picAcronym.'.'
                : 'Acronym removed for '.$user->name.'.'
        );

        $this->closePicAcronymModal();
    }

    /**
     * Admin / super admin rows for the PIC tab, with their assigned contractors.
     */
    protected function getPicData(): array
    {
        $contractorNames = collect($this->contractorConfigs)
            ->pluck('contractor_name', 'contractor_clab_no');

        $assignedClabs = \App\Models\UserContractorAssignment::pluck('contractor_clab_no')->unique();

        $query = \App\Models\User::personsInCharge()->with('contractorAssignments');

        if ($this->picSearch !== '') {
            $term = '%'.$this->picSearch.'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term));
        }

        if ($this->picRoleFilter !== '') {
            $query->where('role', $this->picRoleFilter);
        }

        $picUsers = $query->orderBy('name')
            ->paginate(15, ['*'], 'picPage')
            ->through(function ($user) use ($contractorNames) {
                $clabs = $user->contractorAssignments->pluck('contractor_clab_no');

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'acronym' => $user->pic_acronym,
                    'role' => $user->role,
                    'is_active' => (bool) $user->is_active,
                    'assigned_count' => $clabs->count(),
                    'assigned_names' => $clabs->map(fn ($clab) => $contractorNames[$clab] ?? $clab)->sort()->values()->toArray(),
                ];
            });

        return [
            'picUsers' => $picUsers,
            'picStats' => [
                'total' => \App\Models\User::personsInCharge()->count(),
                'assigned' => \App\Models\UserContractorAssignment::distinct('user_id')->count('user_id'),
                'contractors' => collect($this->contractorConfigs)->count(),
                // Contractors nobody has picked yet
                'unassigned' => collect($this->contractorConfigs)
                    ->reject(fn ($config) => $assignedClabs->contains($config->contractor_clab_no))
                    ->count(),
            ],
        ];
    }

    // Contractor configuration methods
    public function loadContractorConfigs()
    {
        $this->contractorConfigs = $this->configService->getAllContractorConfigurations();
    }

    public function loadDeductionTemplates()
    {
        // Eager load relationships for template table display
        $this->deductionTemplates = \App\Models\DeductionTemplate::with(['contractors', 'workerAssignments'])
            ->orderBy('name')
            ->get();
    }

    // Contractor-specific settings filter methods
    public function updatedConfigSearch()
    {
        $this->resetPage('configsPage');
    }

    public function updatedConfigContractorFilter()
    {
        $this->resetPage('configsPage');
    }

    public function updatedConfigOverrideFilter()
    {
        $this->resetPage('configsPage');
    }

    public function updatedWindowStatusFilter()
    {
        $this->resetPage('configsPage');
    }

    public function toggleConfigHistory()
    {
        $this->showConfigHistory = ! $this->showConfigHistory;
    }

    /**
     * Open the timeline of everything that was changed for one contractor:
     * deductions, service charge, penalty and payment settings, plus every OT
     * entry window open/close. Changes saved together (same second, same admin,
     * same remarks) share a timeline entry, newest first.
     */
    public function openContractorHistoryModal(string $clabNo, string $contractorName)
    {
        $this->historyContractorClab = $clabNo;
        $this->historyContractorName = $contractorName;

        // Configuration changes. OT window rows are skipped here — the window log
        // below is the fuller record of the same events (it keeps re-opens too).
        $entries = \App\Models\ContractorConfigChange::with('changedBy')
            ->forContractor($clabNo)
            ->where('setting', '!=', \App\Models\ContractorConfigChange::SETTING_OT_WINDOW)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(100)
            ->get()
            ->groupBy(fn ($change) => $change->created_at->format('Y-m-d H:i:s').'|'.$change->changed_by.'|'.$change->remarks)
            ->map(fn ($group) => [
                'timestamp' => $group->first()->created_at->timestamp,
                'date' => $group->first()->created_at->format('d M Y, h:i A'),
                'user' => $group->first()->changedBy->name ?? 'Unknown',
                'user_color' => $this->userBadgeColor($group->first()->changed_by, $group->first()->changedBy->name ?? 'Unknown'),
                'remarks' => $group->first()->remarks,
                // Within one save, keep the order the changes were written in
                'changes' => $group->sortBy('id')->map(fn ($change) => [
                    'label' => $change->setting_label,
                    'old' => $change->old_value ?: '-',
                    'new' => $change->new_value ?: '-',
                ])->values()->toArray(),
            ])
            ->values();

        // OT entry window actions, walked oldest first so each entry knows the state it replaced
        $windowState = 'Closed';
        $windowEntries = collect();

        foreach ($this->windowService->getContractorHistory($clabNo)->reverse() as $log) {
            $newState = $log->action === 'opened' ? 'Open' : 'Closed';

            $windowEntries->push([
                'timestamp' => $log->created_at->timestamp,
                'date' => $log->created_at->format('d M Y, h:i A'),
                'user' => $log->changedBy->name ?? 'Unknown',
                'user_color' => $this->userBadgeColor($log->changed_by, $log->changedBy->name ?? 'Unknown'),
                'remarks' => $log->remarks,
                'changes' => [[
                    'label' => 'OT Entry Window',
                    'old' => $windowState,
                    'new' => $newState,
                ]],
            ]);

            $windowState = $newState;
        }

        $this->contractorChangeHistory = $entries
            ->concat($windowEntries)
            ->sortByDesc('timestamp')
            ->values()
            ->take(50)
            ->toArray();

        $this->showContractorHistoryModal = true;
    }

    /**
     * Stable badge colour per admin, so each person keeps the same colour
     * everywhere in the timeline. Green is reserved for the "Latest" badge.
     */
    protected function userBadgeColor(?int $userId, string $name): string
    {
        $palette = ['amber', 'blue', 'purple', 'pink', 'teal', 'indigo', 'orange', 'cyan', 'violet', 'rose'];

        $seed = $userId ?? crc32($name);

        return $palette[abs($seed) % count($palette)];
    }

    public function closeContractorHistoryModal()
    {
        $this->showContractorHistoryModal = false;
        $this->historyContractorClab = '';
        $this->historyContractorName = '';
        $this->contractorChangeHistory = [];
    }

    public function clearConfigFilters()
    {
        $this->configSearch = '';
        $this->configContractorFilter = '';
        $this->configOverrideFilter = '';
        $this->windowStatusFilter = '';
        $this->resetPage('configsPage');
    }

    public function openContractorEditModal(string $clabNo)
    {
        $config = $this->configService->getContractorConfiguration($clabNo);

        $this->editingContractorClab = $config->contractor_clab_no;
        $this->editingContractorName = $config->contractor_name;
        $this->editServiceChargeExempt = $config->service_charge_exempt;
        $this->editPenaltyExempt = $config->penalty_exempt;
        $this->editPaymentEnabled = $config->payment_enabled;

        // Load currently enabled deduction template IDs
        $this->editEnabledDeductions = $config->deductions->pluck('id')->toArray();

        Flux::modal('edit-contractor-config')->show();
    }

    public function closeContractorEditModal()
    {
        Flux::modal('edit-contractor-config')->close();
        $this->editingContractorClab = '';
        $this->editingContractorName = '';
        $this->editServiceChargeExempt = false;
        $this->editPenaltyExempt = false;
        $this->editPaymentEnabled = true;
        $this->editEnabledDeductions = [];
    }

    public function saveContractorConfig()
    {
        $this->validate([
            'editEnabledDeductions' => 'array',
            'editEnabledDeductions.*' => 'integer|exists:deduction_templates,id',
        ]);

        try {
            // Update service charge and penalty exemption + payment lock
            $this->configService->updateConfiguration(
                $this->editingContractorClab,
                $this->editServiceChargeExempt,
                $this->editPenaltyExempt,
                $this->editPaymentEnabled
            );

            // Update enabled deductions
            $this->configService->enableDeductions(
                $this->editingContractorClab,
                $this->editEnabledDeductions
            );

            Flux::toast(
                variant: 'success',
                heading: 'Configuration Updated',
                text: "Settings updated for {$this->editingContractorName}"
            );

            $this->closeContractorEditModal();
            $this->loadContractorConfigs();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to update configuration: '.$e->getMessage()
            );
        }
    }

    /**
     * Open the confirmation modal for locking/unlocking a contractor's payments.
     */
    public function openPaymentToggleModal(string $clabNo)
    {
        $config = $this->configService->getContractorConfiguration($clabNo);

        $this->togglePaymentClab = $config->contractor_clab_no;
        $this->togglePaymentName = $config->contractor_name;
        $this->togglePaymentCurrentlyEnabled = $config->payment_enabled;

        Flux::modal('confirm-payment-toggle')->show();
    }

    public function closePaymentToggleModal()
    {
        Flux::modal('confirm-payment-toggle')->close();
        $this->togglePaymentClab = '';
        $this->togglePaymentName = '';
        $this->togglePaymentCurrentlyEnabled = true;
    }

    /**
     * Toggle a contractor's payment lock (confirmed from the modal) —
     * lets admin block/unblock payments fast while a wrong payroll is regenerated.
     */
    public function toggleContractorPayment()
    {
        try {
            $clabNo = $this->togglePaymentClab;
            $config = $this->configService->getContractorConfiguration($clabNo);
            $config = $this->configService->setPaymentEnabled($clabNo, ! $config->payment_enabled);

            Flux::toast(
                variant: $config->payment_enabled ? 'success' : 'warning',
                heading: 'Payment '.($config->payment_enabled ? 'Enabled' : 'Disabled'),
                text: $config->payment_enabled
                    ? "{$config->contractor_name} can now make payments again."
                    : "{$config->contractor_name} is now blocked from making payments."
            );

            $this->closePaymentToggleModal();
            $this->loadContractorConfigs();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to update payment status: '.$e->getMessage()
            );
        }
    }

    // Deduction template management methods
    public function openTemplateModal(?int $templateId = null)
    {
        if ($templateId) {
            $template = \App\Models\DeductionTemplate::find($templateId);
            if ($template) {
                $this->editingTemplateId = $template->id;
                $this->templateName = $template->name;
                $this->templateDescription = $template->description ?? '';
                $this->templateAmount = number_format($template->amount, 2, '.', '');
                $this->templateType = $template->type ?? 'contractor';
                $this->templateMonths = $template->apply_months ?? [];
                $this->templatePeriods = $template->apply_periods ?? [];
                $this->templateIsActive = $template->is_active;
            }
        } else {
            $this->resetTemplateForm();
        }

        $this->showTemplateModal = true;
    }

    public function closeTemplateModal()
    {
        $this->showTemplateModal = false;
        $this->resetTemplateForm();
    }

    protected function resetTemplateForm()
    {
        $this->editingTemplateId = null;
        $this->templateName = '';
        $this->templateDescription = '';
        $this->templateAmount = '';
        $this->templateType = 'contractor';
        $this->templateMonths = [];
        $this->templatePeriods = [];
        $this->templateIsActive = true;
    }

    public function saveTemplate()
    {
        $rules = [
            'templateName' => 'required|string|max:255',
            'templateDescription' => 'nullable|string|max:500',
            'templateAmount' => 'required|numeric|min:0|max:9999.99',
            'templateType' => 'required|in:contractor,worker',
            'templateMonths' => 'nullable|array',
            'templateMonths.*' => 'integer|min:1|max:12',
            'templatePeriods' => 'nullable|array',
            'templatePeriods.*' => 'integer|min:1|max:100',
        ];

        // Ensure at least one criteria is specified (months or periods)
        $this->validate($rules);

        // Custom validation: at least months or periods must be specified (both types)
        if (empty($this->templateMonths) && empty($this->templatePeriods)) {
            $this->addError('templateMonths', 'Please select at least one month or one target period.');
            $this->addError('templatePeriods', 'Please select at least one month or one target period.');

            return;
        }

        try {
            $data = [
                'name' => $this->templateName,
                'description' => $this->templateDescription,
                'amount' => $this->templateAmount,
                'type' => $this->templateType,
                'apply_months' => $this->templateMonths,
                'apply_periods' => $this->templatePeriods, // Save for both contractor and worker level
                'is_active' => $this->templateIsActive,
            ];

            if ($this->editingTemplateId) {
                $this->configService->updateDeductionTemplate($this->editingTemplateId, $data);
                $message = 'Deduction template updated successfully';
            } else {
                $this->configService->createDeductionTemplate($data);
                $message = 'Deduction template created successfully';
            }

            Flux::toast(
                variant: 'success',
                heading: 'Success',
                text: $message
            );

            $this->closeTemplateModal();
            $this->loadDeductionTemplates();
            $this->loadContractorConfigs(); // Reload to refresh deduction relationships
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to save template: '.$e->getMessage()
            );
        }
    }

    public function deleteTemplate(int $templateId)
    {
        try {
            $this->configService->deleteDeductionTemplate($templateId);

            Flux::toast(
                variant: 'success',
                heading: 'Template Deleted',
                text: 'Deduction template deleted successfully'
            );

            $this->loadDeductionTemplates();
            $this->loadContractorConfigs();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to delete template: '.$e->getMessage()
            );
        }
    }

    public function toggleTemplate(int $templateId)
    {
        try {
            $template = $this->configService->toggleDeductionTemplate($templateId);

            Flux::toast(
                variant: 'success',
                heading: 'Status Updated',
                text: "Template {$template->name} is now ".($template->is_active ? 'active' : 'inactive')
            );

            $this->loadDeductionTemplates();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to update template status: '.$e->getMessage()
            );
        }
    }

    // Worker assignment modal methods
    public function openWorkerAssignmentModal(int $templateId)
    {
        $template = \App\Models\DeductionTemplate::find($templateId);

        if (! $template || ! $template->isWorkerLevel()) {
            Flux::toast(variant: 'danger', text: 'Invalid template or not a worker-level template');

            return;
        }

        $this->selectedTemplateId = $templateId;
        $this->selectedTemplateName = $template->name;
        $this->workerFilterContractor = '';
        $this->workerFilterPeriods = $template->apply_periods ?? [];
        $this->availableWorkers = [];
        $this->assignedWorkers = [];
        $this->selectedWorkerIds = [];
        $this->assignmentNotes = '';
        $this->showWorkerAssignmentModal = true;
    }

    public function closeWorkerAssignmentModal()
    {
        $this->showWorkerAssignmentModal = false;
        $this->selectedTemplateId = null;
        $this->selectedTemplateName = '';
        $this->workerFilterContractor = '';
        $this->workerFilterPeriods = [];
        $this->availableWorkers = [];
        $this->assignedWorkers = [];
        $this->selectedWorkerIds = [];
        $this->assignmentNotes = '';
    }

    public function loadAvailableWorkers()
    {
        if (empty($this->workerFilterContractor)) {
            Flux::toast(variant: 'warning', text: 'Please select a contractor');

            return;
        }

        try {
            $workerDeductionService = app(\App\Services\WorkerDeductionService::class);

            // Load ALL workers under contractor (no period filtering)
            // Deduction will apply when they REACH the target periods in the future
            $this->availableWorkers = $workerDeductionService->filterWorkersByPeriods(
                $this->workerFilterContractor,
                [] // Empty array = show all workers regardless of current period
            )->toArray();

            // Load currently assigned workers for this template
            $this->assignedWorkers = $workerDeductionService->getAssignedWorkers(
                $this->selectedTemplateId,
                $this->workerFilterContractor
            )->toArray();

            // Pre-select already assigned workers
            $this->selectedWorkerIds = collect($this->assignedWorkers)
                ->pluck('worker_id')
                ->toArray();

            if (empty($this->availableWorkers)) {
                Flux::toast(
                    variant: 'info',
                    text: 'No workers found under this contractor'
                );
            }
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to load workers: '.$e->getMessage()
            );
        }
    }

    public function saveWorkerAssignments()
    {
        $this->validate([
            'selectedWorkerIds' => 'required|array|min:1',
            'assignmentNotes' => 'nullable|string|max:500',
        ]);

        try {
            $workerDeductionService = app(\App\Services\WorkerDeductionService::class);

            // Get currently assigned worker IDs
            $currentlyAssigned = collect($this->assignedWorkers)->pluck('worker_id')->toArray();

            // Determine adds and removes
            $toAdd = array_diff($this->selectedWorkerIds, $currentlyAssigned);
            $toRemove = array_diff($currentlyAssigned, $this->selectedWorkerIds);

            // Add new assignments
            if (! empty($toAdd)) {
                $workerDeductionService->assignDeductionToWorkers(
                    $this->selectedTemplateId,
                    $toAdd,
                    $this->workerFilterContractor,
                    $this->assignmentNotes
                );
            }

            // Remove unselected assignments
            if (! empty($toRemove)) {
                $workerDeductionService->removeDeductionFromWorkers(
                    $this->selectedTemplateId,
                    $toRemove,
                    $this->workerFilterContractor
                );
            }

            Flux::toast(
                variant: 'success',
                heading: 'Workers Updated',
                text: 'Deduction template assignments saved successfully'
            );

            $this->closeWorkerAssignmentModal();
            $this->loadDeductionTemplates();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to save assignments: '.$e->getMessage()
            );
        }
    }

    // Contractor assignment modal methods
    public function openContractorAssignmentModal(int $templateId)
    {
        $template = \App\Models\DeductionTemplate::find($templateId);

        if (! $template || ! $template->isContractorLevel()) {
            Flux::toast(variant: 'danger', text: 'Invalid template or not a contractor-level template');

            return;
        }

        $this->selectedTemplateId = $templateId;
        $this->selectedTemplateName = $template->name;

        // Get contractors that have this template enabled
        $enabledContractors = $this->configService->getContractorsWithDeduction($templateId);
        $this->selectedContractorIds = $enabledContractors->pluck('id')->toArray();

        $this->selectAllContractors = false;
        $this->showContractorAssignmentModal = true;
    }

    public function closeContractorAssignmentModal()
    {
        $this->showContractorAssignmentModal = false;
        $this->selectedTemplateId = null;
        $this->selectedTemplateName = '';
        $this->selectedContractorIds = [];
        $this->selectAllContractors = false;
    }

    public function updatedSelectAllContractors($value)
    {
        if ($value) {
            // Select all contractors
            $allContractors = $this->configService->getAllContractorConfigurations();
            $this->selectedContractorIds = $allContractors->pluck('id')->toArray();
        } else {
            // Deselect all
            $this->selectedContractorIds = [];
        }
    }

    public function updatedSelectedContractorIds()
    {
        // Update selectAllContractors checkbox state based on selection
        $allContractors = $this->configService->getAllContractorConfigurations();
        $this->selectAllContractors = count($this->selectedContractorIds) === $allContractors->count() && $allContractors->count() > 0;
    }

    public function saveContractorAssignments()
    {
        $this->validate([
            'selectedContractorIds' => 'nullable|array',
        ]);

        try {
            // Get current contractors with this template
            $currentlyEnabled = $this->configService->getContractorsWithDeduction($this->selectedTemplateId)
                ->pluck('id')
                ->toArray();

            // Determine adds and removes
            $toEnable = array_diff($this->selectedContractorIds, $currentlyEnabled);
            $toDisable = array_diff($currentlyEnabled, $this->selectedContractorIds);

            // Enable for new contractors
            foreach ($toEnable as $contractorId) {
                $this->configService->enableDeductionForContractor($contractorId, $this->selectedTemplateId);
            }

            // Disable for removed contractors
            foreach ($toDisable as $contractorId) {
                $this->configService->disableDeductionForContractor($contractorId, $this->selectedTemplateId);
            }

            Flux::toast(
                variant: 'success',
                heading: 'Contractors Updated',
                text: 'Deduction template applied to '.count($this->selectedContractorIds).' contractor(s)'
            );

            $this->closeContractorAssignmentModal();
            $this->loadContractorConfigs();
            $this->loadDeductionTemplates();
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to save contractor assignments: '.$e->getMessage()
            );
        }
    }

    public function fixMissingReceipts()
    {
        // Check if user is super admin
        if (! auth()->user()->isSuperAdmin()) {
            Flux::toast(variant: 'danger', text: 'Unauthorized access.');

            return;
        }

        try {
            // Find all paid submissions to check for missing data
            $submissions = \App\Models\PayrollSubmission::where('status', 'paid')
                ->with(['payments' => function ($q) {
                    $q->where('status', 'completed');
                }])
                ->get();

            if ($submissions->isEmpty()) {
                Flux::toast(
                    variant: 'info',
                    heading: 'No Paid Submissions',
                    text: 'There are no paid submissions to check.'
                );

                return;
            }

            $fixedReceipts = 0;
            $fixedDates = 0;
            $fixedTransactions = 0;

            foreach ($submissions as $submission) {
                $changes = [];

                // Fix missing tax invoice number
                if (! $submission->tax_invoice_number) {
                    $submission->generateTaxInvoiceNumber();
                    $fixedReceipts++;
                    $changes[] = 'tax_invoice_number';
                }

                // Fix missing paid_at date from payment record
                $completedPayment = $submission->payments->first();
                if (! $submission->paid_at && $completedPayment) {
                    $paidAt = $completedPayment->completed_at;

                    // Try to get paid_at from payment_response if completed_at is null
                    if (! $paidAt && $completedPayment->payment_response) {
                        // Handle both array (already cast) and string (JSON) formats
                        $response = is_array($completedPayment->payment_response)
                            ? $completedPayment->payment_response
                            : json_decode($completedPayment->payment_response, true);
                        if (isset($response['paid_at'])) {
                            $paidAt = $response['paid_at'];
                        }
                    }

                    if ($paidAt) {
                        $submission->update(['paid_at' => $paidAt]);
                        $fixedDates++;
                        $changes[] = 'paid_at';
                    }
                }

                // Fix missing transaction_id on payment record
                if ($completedPayment && ! $completedPayment->transaction_id) {
                    // Try to get transaction_id from payment_response
                    if ($completedPayment->payment_response) {
                        // Handle both array (already cast) and string (JSON) formats
                        $response = is_array($completedPayment->payment_response)
                            ? $completedPayment->payment_response
                            : json_decode($completedPayment->payment_response, true);
                        if (isset($response['id'])) {
                            $completedPayment->update(['transaction_id' => $response['id']]);
                            $fixedTransactions++;
                            $changes[] = 'transaction_id';
                        }
                    }
                    // If still no transaction_id, use billplz_bill_id
                    if (! $completedPayment->transaction_id && $completedPayment->billplz_bill_id) {
                        $completedPayment->update(['transaction_id' => $completedPayment->billplz_bill_id]);
                        $fixedTransactions++;
                        $changes[] = 'transaction_id';
                    }
                }

                if (! empty($changes)) {
                    \Log::info('Fixed missing submission data', [
                        'submission_id' => $submission->id,
                        'fixed_fields' => $changes,
                        'tax_invoice_number' => $submission->tax_invoice_number,
                        'paid_at' => $submission->paid_at,
                        'fixed_by' => auth()->user()->name,
                    ]);
                }
            }

            $messages = [];
            if ($fixedReceipts > 0) {
                $messages[] = "{$fixedReceipts} receipt number(s)";
            }
            if ($fixedDates > 0) {
                $messages[] = "{$fixedDates} paid date(s)";
            }
            if ($fixedTransactions > 0) {
                $messages[] = "{$fixedTransactions} transaction ID(s)";
            }

            if (empty($messages)) {
                Flux::toast(
                    variant: 'info',
                    heading: 'All Data Complete',
                    text: 'All paid submissions already have complete data.'
                );

                return;
            }

            Flux::toast(
                variant: 'success',
                heading: 'Data Fixed',
                text: 'Generated: '.implode(', ', $messages)
            );
        } catch (\Exception $e) {
            \Log::error('Failed to fix missing receipts', [
                'error' => $e->getMessage(),
                'fixed_by' => auth()->user()->name,
            ]);

            Flux::toast(
                variant: 'danger',
                heading: 'Fix Failed',
                text: 'Failed to fix missing data: '.$e->getMessage()
            );
        }
    }

    public function syncAllPendingPayments()
    {
        // Check if user is super admin
        if (! auth()->user()->isSuperAdmin()) {
            Flux::toast(variant: 'danger', text: 'Unauthorized access.');

            return;
        }

        $this->isSyncingPayments = true;
        $this->syncResults = [];

        try {
            // Find all pending payments with Billplz bill IDs
            $pendingPayments = \App\Models\PayrollPayment::where('status', 'pending')
                ->whereNotNull('billplz_bill_id')
                ->with('payrollSubmission')
                ->get();

            if ($pendingPayments->isEmpty()) {
                Flux::toast(
                    variant: 'info',
                    heading: 'No Pending Payments',
                    text: 'There are no pending payments to sync.'
                );
                $this->isSyncingPayments = false;

                return;
            }

            $totalPending = $pendingPayments->count();
            $updated = 0;
            $cancelled = 0;
            $failed = 0;
            $stillPending = 0;

            $syncService = app(\App\Services\PaymentSyncService::class);

            foreach ($pendingPayments as $payment) {
                try {
                    $outcome = $syncService->sync($payment);
                } catch (\Exception $e) {
                    $outcome = ['status' => 'error', 'message' => $e->getMessage()];

                    \Log::error('Failed to sync payment', [
                        'payment_id' => $payment->id,
                        'bill_id' => $payment->billplz_bill_id,
                        'error' => $e->getMessage(),
                    ]);
                }

                match ($outcome['status']) {
                    'completed' => $updated++,
                    'pending' => $stillPending++,
                    'cancelled' => $cancelled++,
                    default => $failed++, // error, duplicate
                };

                $this->syncResults[] = [
                    'payment_id' => $payment->id,
                    'bill_id' => $payment->billplz_bill_id,
                    'submission_id' => $payment->payroll_submission_id,
                    'status' => match ($outcome['status']) {
                        'completed' => 'success',
                        'duplicate' => 'error',
                        default => $outcome['status'],
                    },
                    'message' => $outcome['message'],
                ];
            }

            // Show summary toast
            Flux::toast(
                variant: $updated > 0 ? 'success' : 'warning',
                heading: 'Sync Complete',
                text: "Synced {$totalPending} payments: {$updated} updated, {$stillPending} still pending, {$cancelled} cancelled (expired or already paid), {$failed} failed/need attention"
            );

            // Auto-fix any missing receipts, paid dates, or transaction IDs on paid submissions
            $this->fixMissingReceipts();
        } catch (\Exception $e) {
            \Log::error('Bulk payment sync failed', [
                'error' => $e->getMessage(),
                'synced_by' => auth()->user()->name,
            ]);

            Flux::toast(
                variant: 'danger',
                heading: 'Sync Failed',
                text: 'Failed to sync payments: '.$e->getMessage()
            );
        } finally {
            $this->isSyncingPayments = false;
        }
    }

    public function syncCancelledPayments()
    {
        // Check if user is super admin
        if (! auth()->user()->isSuperAdmin()) {
            Flux::toast(variant: 'danger', text: 'Unauthorized access.');

            return;
        }

        $this->isSyncingCancelledPayments = true;
        $this->cancelledSyncResults = [];

        try {
            // Build period filter based on selected month/year
            $periodStart = \Carbon\Carbon::create($this->cancelledSyncYear, $this->cancelledSyncMonth, 1)->startOfMonth();
            $periodEnd = $periodStart->copy()->endOfMonth();

            // Find all cancelled payments with Billplz bill IDs for the selected month
            $cancelledPayments = \App\Models\PayrollPayment::where('status', 'cancelled')
                ->whereNotNull('billplz_bill_id')
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->with('payrollSubmission')
                ->get();

            if ($cancelledPayments->isEmpty()) {
                Flux::toast(
                    variant: 'info',
                    heading: 'No Cancelled Payments',
                    text: 'There are no cancelled payments to check for '.$periodStart->format('F Y').'.'
                );
                $this->isSyncingCancelledPayments = false;

                return;
            }

            $totalCancelled = $cancelledPayments->count();
            $updated = 0;
            $failed = 0;
            $stillUnpaid = 0;

            $syncService = app(\App\Services\PaymentSyncService::class);

            foreach ($cancelledPayments as $payment) {
                try {
                    $outcome = $syncService->sync($payment);
                } catch (\Exception $e) {
                    $outcome = ['status' => 'error', 'message' => $e->getMessage()];

                    \Log::error('Failed to sync cancelled payment', [
                        'payment_id' => $payment->id,
                        'bill_id' => $payment->billplz_bill_id,
                        'error' => $e->getMessage(),
                    ]);
                }

                match ($outcome['status']) {
                    'completed' => $updated++,
                    'unpaid' => $stillUnpaid++,
                    default => $failed++, // error, duplicate
                };

                $this->cancelledSyncResults[] = [
                    'payment_id' => $payment->id,
                    'bill_id' => $payment->billplz_bill_id,
                    'submission_id' => $payment->payroll_submission_id,
                    'status' => match ($outcome['status']) {
                        'completed' => 'success',
                        'duplicate' => 'error',
                        default => $outcome['status'],
                    },
                    'message' => $outcome['status'] === 'completed'
                        ? 'Cancelled payment was actually PAID! '.$outcome['message']
                        : $outcome['message'],
                ];
            }

            // Show summary toast
            $variant = $updated > 0 ? 'success' : ($failed > 0 ? 'danger' : 'info');
            Flux::toast(
                variant: $variant,
                heading: 'Cancelled Payment Sync Complete',
                text: "Checked {$totalCancelled} cancelled payments for {$periodStart->format('F Y')}: {$updated} found paid, {$stillUnpaid} confirmed unpaid, {$failed} failed"
            );
        } catch (\Exception $e) {
            \Log::error('Cancelled payment sync failed', [
                'error' => $e->getMessage(),
                'month' => $this->cancelledSyncMonth,
                'year' => $this->cancelledSyncYear,
                'synced_by' => auth()->user()->name,
            ]);

            Flux::toast(
                variant: 'danger',
                heading: 'Sync Failed',
                text: 'Failed to sync cancelled payments: '.$e->getMessage()
            );
        } finally {
            $this->isSyncingCancelledPayments = false;
        }
    }

    // Worker settings methods
    public function updatedWorkerSearch()
    {
        $this->resetPage('workersPage');
    }

    public function updatedWorkerContractorFilter()
    {
        $this->resetPage('workersPage');
    }

    public function updatedWorkerStatusFilter()
    {
        $this->resetPage('workersPage');
    }

    public function clearWorkerFilters()
    {
        $this->workerSearch = '';
        $this->workerContractorFilter = '';
        $this->workerStatusFilter = '';
        $this->countryFilter = '';
        $this->positionFilter = '';
        $this->resetPage('workersPage');
    }

    public function openDeactivateModal(string $workerId, string $workerName, string $passport, string $contractorClab)
    {
        $this->deactivatingWorkerId = $workerId;
        $this->deactivatingWorkerName = $workerName;
        $this->deactivatingWorkerPassport = $passport;
        $this->deactivatingContractorClab = $contractorClab;
        $this->deactivateReason = '';
        $this->deactivateEndDate = now()->toDateString();
        $this->showDeactivateModal = true;
    }

    public function closeDeactivateModal()
    {
        $this->showDeactivateModal = false;
        $this->resetDeactivateState();
    }

    /**
     * The contracts with this contractor that deactivating will end: every one
     * still running after the chosen last working day (shown in the modal).
     */
    public function getDeactivatingContractsProperty()
    {
        if (! $this->showDeactivateModal || ! $this->deactivatingWorkerId || ! $this->deactivatingContractorClab) {
            return collect();
        }

        try {
            $endDate = \Carbon\Carbon::parse($this->deactivateEndDate ?: now())->toDateString();
        } catch (\Exception $e) {
            return collect();
        }

        return ContractWorker::where('con_wkr_id', $this->deactivatingWorkerId)
            ->where('con_ctr_clab_no', $this->deactivatingContractorClab)
            ->whereRaw(ContractWorker::effectiveEndSql().' > ?', [$endDate])
            ->orderBy('con_start')
            ->get();
    }

    public function confirmDeactivate()
    {
        $this->validate([
            'deactivateEndDate' => 'required|date',
        ], [], [
            'deactivateEndDate' => 'last working day',
        ]);

        $clabNo = $this->deactivatingContractorClab;

        if (! $clabNo) {
            Flux::toast(
                variant: 'danger',
                heading: 'No Contractor',
                text: "{$this->deactivatingWorkerName} has no current contractor, so there is no contract to end."
            );

            return;
        }

        if (InactiveWorker::isInactiveAt($this->deactivatingWorkerId, $clabNo)) {
            Flux::toast(
                variant: 'warning',
                heading: 'Already Deactivated',
                text: "{$this->deactivatingWorkerName} is already deactivated at {$clabNo}."
            );

            return;
        }

        $endDate = \Carbon\Carbon::parse($this->deactivateEndDate)->toDateString();
        $terminations = app(ContractTerminationService::class);

        try {
            $ended = $terminations->endContractsAtContractor($this->deactivatingWorkerId, $clabNo, $endDate);

            try {
                InactiveWorker::deactivate(
                    $this->deactivatingWorkerId,
                    $this->deactivatingWorkerName,
                    $this->deactivatingWorkerPassport,
                    $clabNo,
                    $this->deactivateReason,
                    auth()->id(),
                    $endDate,
                    $ended
                );
            } catch (\Exception $e) {
                // Keep the two databases in step: undo the contract end
                $terminations->restoreContracts($ended, $endDate, $clabNo);

                throw $e;
            }

            $endText = \Carbon\Carbon::parse($endDate)->format('d/m/Y');
            $contractText = $ended
                ? ' Contract '.collect($ended)->pluck('con_id')->map(fn ($id) => "#{$id}")->implode(', ')." with {$clabNo} now ends on {$endText}."
                : " There was no contract with {$clabNo} running past {$endText} to end.";

            Flux::toast(
                variant: 'success',
                heading: 'Worker Deactivated',
                text: "{$this->deactivatingWorkerName} has been set as inactive at {$clabNo}.".$contractText
            );

            $this->showDeactivateModal = false;

            // Offer to remove the worker from this contractor's current-month payroll
            $offered = $this->offerRemoveFromPayroll(
                $this->deactivatingWorkerId,
                $this->deactivatingWorkerName,
                $clabNo,
                [[now()->month, now()->year]]
            );

            if (! $offered) {
                $this->resetDeactivateState();
            }
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to deactivate worker: '.$e->getMessage()
            );
        }
    }

    public function confirmRemoveFromPayroll()
    {
        try {
            if (! $this->payrollSubmissionToRemove) {
                return;
            }

            $target = $this->payrollSubmissionToRemove;
            $submission = \App\Models\PayrollSubmission::where('id', $target['id'])
                ->where('contractor_clab_no', $target['contractor_clab_no'])
                ->first();
            $wasApproved = $submission?->status === 'approved';

            $removed = $submission
                && app(\App\Services\PayrollService::class)->removeWorkerFromSubmission($submission, $target['worker_id']);

            if (! $removed) {
                Flux::toast(
                    variant: 'warning',
                    heading: 'Nothing Removed',
                    text: "{$this->deactivatingWorkerName} is no longer in the {$target['month_year']} payroll for {$target['contractor_clab_no']}."
                );

                return;
            }

            Flux::toast(
                variant: 'success',
                heading: 'Worker Removed from Payroll',
                text: "{$this->deactivatingWorkerName} has been removed from the {$target['month_year']} payroll for {$target['contractor_clab_no']}."
                    .($wasApproved ? ' The payroll has gone back for review, so its final amount must be confirmed again.' : '')
            );
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to remove worker from payroll: '.$e->getMessage()
            );
        } finally {
            $this->showRemoveFromPayrollModal = false;
            $this->resetDeactivateState();
        }
    }

    /**
     * Ask whether to remove a worker from the given contractor's unpaid
     * payroll for one of the periods. Only that contractor's payroll is
     * offered: a worker who moved between contractors can be in two payrolls
     * for the same month, and the other one is still valid.
     *
     * @param  array<int, array{0: int, 1: int}>  $periods  [month, year] pairs
     * @return bool true when the question is shown
     */
    protected function offerRemoveFromPayroll(string $workerId, string $workerName, ?string $clabNo, array $periods): bool
    {
        $payrollService = app(\App\Services\PayrollService::class);
        $submission = $payrollService->findUnpaidPayrollForWorker($workerId, $clabNo ?: null, $periods);

        if (! $submission) {
            return false;
        }

        if (! $payrollService->canRemoveWorkersFrom($submission)) {
            Flux::toast(
                variant: 'warning',
                heading: 'Payroll Already in Payment',
                text: "{$workerName} is still in the {$submission->month_year} payroll for {$submission->contractor_clab_no}, which the client has started paying. Adjust that payroll manually."
            );

            return false;
        }

        $this->payrollSubmissionToRemove = [
            'id' => $submission->id,
            'worker_id' => $workerId,
            'contractor_clab_no' => $submission->contractor_clab_no,
            'month_year' => $submission->month_year,
            'status' => $submission->status,
        ];
        $this->showRemoveFromPayrollModal = true;

        return true;
    }

    public function skipRemoveFromPayroll()
    {
        $this->showRemoveFromPayrollModal = false;
        $this->resetDeactivateState();
    }

    protected function resetDeactivateState()
    {
        $this->deactivatingWorkerId = '';
        $this->deactivatingWorkerName = '';
        $this->deactivatingWorkerPassport = '';
        $this->deactivatingContractorClab = '';
        $this->deactivateReason = '';
        $this->deactivateEndDate = '';
        $this->payrollSubmissionToRemove = null;
    }

    /**
     * Undo a deactivation: put back the contract end dates it wrote, then
     * remove the mark. Marks made before deactivation ended contracts carry no
     * record of them, so their contracts are left as they are.
     */
    public function reactivateWorker(int $markId)
    {
        try {
            $mark = InactiveWorker::find($markId);

            if (! $mark) {
                Flux::toast(variant: 'warning', heading: 'Not Found', text: 'This worker is no longer deactivated.');

                return;
            }

            $result = ['restored' => [], 'skipped' => []];

            if (! empty($mark->ended_contracts) && $mark->contract_end_date) {
                $result = app(ContractTerminationService::class)->restoreContracts(
                    $mark->ended_contracts,
                    $mark->contract_end_date->toDateString(),
                    (string) $mark->contractor_clab_no
                );
            }

            $mark->delete();

            $text = "{$mark->worker_name} has been set as active at {$mark->contractor_clab_no}.";

            if ($result['restored']) {
                $text .= ' Contract '.collect($result['restored'])->map(fn ($id) => "#{$id}")->implode(', ').' end date put back.';
            }

            if ($result['skipped']) {
                $text .= ' Contract '.collect($result['skipped'])->map(fn ($id) => "#{$id}")->implode(', ')
                    .' was changed in SKIM since, so its end date was left as it is.';
            } elseif (empty($mark->ended_contracts)) {
                $text .= ' Its contract end date in SKIM was not changed.';
            }

            Flux::toast(
                variant: $result['skipped'] ? 'warning' : 'success',
                heading: 'Worker Reactivated',
                text: $text
            );
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to reactivate worker: '.$e->getMessage()
            );
        }
    }

    /**
     * Payroll months the admin can pick for an exception: current month + next 5
     */
    public function getExceptionMonthOptions(): array
    {
        $options = [];
        $start = now()->startOfMonth();

        for ($i = 0; $i < 6; $i++) {
            $date = $start->copy()->addMonths($i);
            $options[$date->format('Y-m')] = $date->format('M Y');
        }

        return $options;
    }

    public function openPayrollExceptionModal(string $workerId, string $workerName, string $passport, string $contractorClab)
    {
        $this->resetErrorBag();
        $this->exceptionWorker = [
            'id' => $workerId,
            'name' => $workerName,
            'passport' => $passport,
            'contractor_clab' => $contractorClab,
        ];

        $existing = \App\Models\PayrollException::where('worker_id', $workerId)
            ->upcoming()
            ->orderBy('year')
            ->orderBy('month')
            ->get();

        $this->exceptionMonths = $existing
            ->toBase()
            ->map(fn ($e) => sprintf('%04d-%02d', $e->year, $e->month))
            ->intersect(array_keys($this->getExceptionMonthOptions()))
            ->values()
            ->all();
        $this->exceptionRemarks = $existing->last()?->remarks ?? '';
        $this->exceptionBlockedMonths = \App\Models\PayrollException::monthsWithOTData($workerId);
        $this->exceptionConflictMonths = array_values(array_intersect($this->exceptionMonths, $this->exceptionBlockedMonths));
        $this->showPayrollExceptionModal = true;
    }

    public function toggleExceptionMonth(string $key)
    {
        if (in_array($key, $this->exceptionMonths)) {
            $this->exceptionMonths = array_values(array_diff($this->exceptionMonths, [$key]));
            $this->resetErrorBag('exceptionMonths');

            return;
        }

        // Conflict months were already excepted, so re-selecting one after unticking is allowed
        if (in_array($key, $this->exceptionBlockedMonths) && ! in_array($key, $this->exceptionConflictMonths)) {
            $this->addError('exceptionMonths', 'The client has already entered OT or transactions for this payroll month.');

            return;
        }

        $max = \App\Models\PayrollException::MAX_MONTHS;
        if (count($this->exceptionMonths) >= $max) {
            $this->addError('exceptionMonths', "You can select up to {$max} months only.");

            return;
        }

        $this->resetErrorBag('exceptionMonths');
        $this->exceptionMonths[] = $key;
        sort($this->exceptionMonths);
    }

    public function closePayrollExceptionModal()
    {
        $this->showPayrollExceptionModal = false;
        $this->exceptionWorker = [];
        $this->exceptionMonths = [];
        $this->exceptionRemarks = '';
        $this->exceptionBlockedMonths = [];
        $this->exceptionConflictMonths = [];
        $this->resetErrorBag();
    }

    public function savePayrollException()
    {
        $options = $this->getExceptionMonthOptions();
        $selected = array_values(array_intersect($this->exceptionMonths, array_keys($options)));
        $max = \App\Models\PayrollException::MAX_MONTHS;

        $existingCount = \App\Models\PayrollException::where('worker_id', $this->exceptionWorker['id'] ?? '')
            ->upcoming()
            ->count();

        if (empty($selected) && $existingCount === 0) {
            $this->addError('exceptionMonths', 'Please select at least one payroll month.');

            return;
        }

        if (count($selected) > $max) {
            $this->addError('exceptionMonths', "You can select up to {$max} months only.");

            return;
        }

        // Months the client already filled OT/transactions for can't be newly excepted
        $alreadyExcepted = \App\Models\PayrollException::where('worker_id', $this->exceptionWorker['id'] ?? '')
            ->upcoming()
            ->get()
            ->map(fn ($e) => sprintf('%04d-%02d', $e->year, $e->month))
            ->all();
        $blocked = array_diff(
            array_intersect($selected, \App\Models\PayrollException::monthsWithOTData($this->exceptionWorker['id'] ?? '')),
            $alreadyExcepted
        );
        if (! empty($blocked)) {
            $this->addError('exceptionMonths', 'The client has already entered OT or transactions for '.collect($blocked)->map(fn ($k) => $options[$k])->join(', ').'.');

            return;
        }

        if (! empty($selected)) {
            $this->validate(
                ['exceptionRemarks' => 'required|string|max:1000'],
                ['exceptionRemarks.required' => 'Please enter remarks for this exception.']
            );
        }

        try {
            DB::transaction(function () use ($options, $selected) {
                // Remove exceptions for offered months that were unselected
                foreach (array_diff(array_keys($options), $selected) as $key) {
                    [$year, $month] = array_map('intval', explode('-', $key));
                    \App\Models\PayrollException::where('worker_id', $this->exceptionWorker['id'])
                        ->where('month', $month)
                        ->where('year', $year)
                        ->delete();
                }

                foreach ($selected as $key) {
                    [$year, $month] = array_map('intval', explode('-', $key));
                    \App\Models\PayrollException::updateOrCreate(
                        ['worker_id' => $this->exceptionWorker['id'], 'month' => $month, 'year' => $year],
                        [
                            'worker_name' => $this->exceptionWorker['name'],
                            'worker_passport' => $this->exceptionWorker['passport'],
                            'contractor_clab_no' => $this->exceptionWorker['contractor_clab'],
                            'remarks' => trim($this->exceptionRemarks),
                            'created_by' => auth()->id(),
                        ]
                    );

                    // Drop the empty draft OT row auto-created for this worker, so it
                    // doesn't linger in OT reports (rows with data are blocked above)
                    \App\Models\MonthlyOTEntry::where('worker_id', $this->exceptionWorker['id'])
                        ->where('submission_month', $month)
                        ->where('submission_year', $year)
                        ->where('ot_normal_hours', 0)
                        ->where('ot_rest_hours', 0)
                        ->where('ot_public_hours', 0)
                        ->whereDoesntHave('transactions')
                        ->delete();
                }
            });

            $workerName = $this->exceptionWorker['name'];
            $workerId = $this->exceptionWorker['id'];
            $workerClab = $this->exceptionWorker['contractor_clab'] ?? null;

            Flux::toast(
                variant: 'success',
                heading: empty($selected) ? 'Payroll Exception Removed' : 'Payroll Exception Saved',
                text: empty($selected)
                    ? "{$workerName} will be included in payroll as usual."
                    : "{$workerName} is excluded from payroll for ".collect($selected)->map(fn ($k) => $options[$k])->join(', ').'.'
            );

            $this->closePayrollExceptionModal();

            // If the worker is already in an unpaid submission for an excepted month, offer to remove them
            // (only the payroll of the contractor the exception was saved for)
            if (! empty($selected)) {
                $periods = array_map(function ($key) {
                    [$year, $month] = array_map('intval', explode('-', $key));

                    return [$month, $year];
                }, $selected);

                $this->deactivatingWorkerId = $workerId;
                $this->deactivatingWorkerName = $workerName;

                if (! $this->offerRemoveFromPayroll($workerId, $workerName, $workerClab, $periods)) {
                    $this->resetDeactivateState();
                }
            }
        } catch (\Exception $e) {
            Flux::toast(
                variant: 'danger',
                heading: 'Error',
                text: 'Failed to save payroll exception: '.$e->getMessage()
            );
        }
    }

    protected function getWorkersData(): array
    {
        // Deactivation marks, keyed "workerId|clabNo" => mark id. A worker shows
        // as inactive when marked at their current contractor (wkr_currentemp).
        $marks = InactiveWorker::whereNotNull('contractor_clab_no')
            ->get(['id', 'worker_id', 'contractor_clab_no']);
        $markIdsByPair = $marks->mapWithKeys(
            fn ($mark) => [InactiveWorker::pairKey($mark->worker_id, $mark->contractor_clab_no) => $mark->id]
        )->all();
        $whereMarked = function ($query, bool $marked) use ($marks) {
            if ($marks->isEmpty()) {
                return $marked ? $query->whereRaw('1 = 0') : $query;
            }

            $tuples = implode(', ', array_fill(0, $marks->count(), '(?, ?)'));
            $bindings = $marks->flatMap(fn ($mark) => [(string) $mark->worker_id, $mark->contractor_clab_no])->all();

            return $query->whereRaw(
                '(CAST(wkr_id AS CHAR), COALESCE(wkr_currentemp, \'\')) '.($marked ? 'IN' : 'NOT IN')." ({$tuples})",
                $bindings
            );
        };

        // Get contracted worker IDs
        $contractedWorkerIds = \App\Models\ContractWorker::pluck('con_wkr_id')->unique();

        // Build query
        $query = Worker::query()
            ->with(['country', 'workTrade', 'contractor'])
            ->whereIn('wkr_id', $contractedWorkerIds);

        // Apply search filter
        if ($this->workerSearch) {
            $query->where(function ($q) {
                $q->where('wkr_name', 'like', '%'.$this->workerSearch.'%')
                    ->orWhere('wkr_passno', 'like', '%'.$this->workerSearch.'%')
                    ->orWhere('wkr_id', 'like', '%'.$this->workerSearch.'%');
            });
        }

        // Apply contractor filter
        if ($this->workerContractorFilter) {
            $query->where('wkr_currentemp', $this->workerContractorFilter);
        }

        // Apply country filter
        if ($this->countryFilter) {
            $query->where('wkr_country', $this->countryFilter);
        }

        // Apply position filter
        if ($this->positionFilter) {
            $query->where('wkr_wtrade', $this->positionFilter);
        }

        // Apply status filter
        if ($this->workerStatusFilter === 'inactive') {
            $whereMarked($query, true);
        } elseif ($this->workerStatusFilter === 'active') {
            $whereMarked($query, false);
        }

        // Apply sorting
        switch ($this->sortBy) {
            case 'salary':
                $query->orderBy('wkr_salary', $this->sortDirection);
                break;
            case 'country':
                $query->orderBy('wkr_country', $this->sortDirection);
                break;
            default:
                $query->orderBy('wkr_name', $this->sortDirection);
        }

        // Paginate (named page so it does not collide with the other tab paginators)
        // Upcoming payroll exceptions keyed by worker, e.g. ['123' => ['Oct 2026', 'Nov 2026']]
        $exceptionMonthsByWorker = \App\Models\PayrollException::upcomingMonthsByWorker();
        $exceptionConflictsByWorker = \App\Models\PayrollException::upcomingConflictsByWorker();

        $workersList = $query->paginate($this->workersPerPage, ['*'], 'workersPage')
            ->through(function ($worker) use ($markIdsByPair, $exceptionMonthsByWorker, $exceptionConflictsByWorker) {
                $markId = $markIdsByPair[InactiveWorker::pairKey($worker->wkr_id, $worker->wkr_currentemp)] ?? null;

                return [
                    'id' => $worker->wkr_id,
                    'name' => $worker->wkr_name,
                    'passport' => $worker->wkr_passno,
                    'country' => $worker->country?->cty_desc ?? $worker->wkr_country ?? '-',
                    // Add spaces around & symbol for better readability
                    'position' => preg_replace('/\s*&\s*/', ' & ', $worker->workTrade?->trade_desc ?? $worker->wkr_wtrade ?? '-'),
                    'salary' => $worker->wkr_salary,
                    'contractor_clab' => $worker->wkr_currentemp,
                    'contractor_name' => $worker->contractor?->ctr_comp_name ?? $worker->wkr_currentemp,
                    'is_inactive' => $markId !== null,
                    'inactive_mark_id' => $markId,
                    'exception_months' => $exceptionMonthsByWorker[$worker->wkr_id] ?? [],
                    'exception_conflicts' => $exceptionConflictsByWorker[$worker->wkr_id] ?? [],
                ];
            });

        // Get contractors for filter dropdown
        $workerContractors = \App\Models\User::where('role', 'client')
            ->whereNotNull('contractor_clab_no')
            ->orderBy('name')
            ->get(['contractor_clab_no', 'name'])
            ->map(fn ($u) => ['clab_no' => $u->contractor_clab_no, 'name' => $u->name])
            ->toArray();

        // Get distinct countries for filter (only from contracted workers) with their descriptions
        $countryCodes = Worker::whereIn('wkr_id', $contractedWorkerIds)
            ->select('wkr_country')
            ->distinct()
            ->whereNotNull('wkr_country')
            ->where('wkr_country', '!=', '')
            ->pluck('wkr_country')
            ->unique();

        $countries = \App\Models\Country::whereIn('cty_id', $countryCodes)
            ->orderBy('cty_desc')
            ->pluck('cty_desc', 'cty_id');

        // Get distinct positions for filter (only from contracted workers) with their descriptions
        $positionCodes = Worker::whereIn('wkr_id', $contractedWorkerIds)
            ->select('wkr_wtrade')
            ->distinct()
            ->whereNotNull('wkr_wtrade')
            ->where('wkr_wtrade', '!=', '')
            ->pluck('wkr_wtrade')
            ->unique();

        $positions = \App\Models\WorkTrade::whereIn('trade_id', $positionCodes)
            ->orderBy('trade_desc')
            ->pluck('trade_desc', 'trade_id');

        // Stats
        $totalWorkers = Worker::whereIn('wkr_id', $contractedWorkerIds)->count();
        $inactiveCount = $whereMarked(Worker::whereIn('wkr_id', $contractedWorkerIds), true)->count();

        return [
            'workersList' => $workersList,
            'workerContractors' => $workerContractors,
            'countries' => $countries,
            'positions' => $positions,
            'workerStats' => [
                'total' => $totalWorkers,
                'active' => $totalWorkers - $inactiveCount,
                'inactive' => $inactiveCount,
            ],
            // Salary adjustments, newest first (paginated, 15 per page)
            'salaryHistory' => SalaryAdjustment::with('adjustedBy')
                ->orderBy('created_at', 'desc')
                ->paginate(15, ['*'], 'historyPage'),
            'inactiveWorkersList' => InactiveWorker::with('deactivatedBy')
                ->orderBy('deactivated_at', 'desc')
                ->paginate($this->workersPerPage, ['*'], 'inactivePage'),
        ];
    }

    /**
     * Paginate an in-memory collection so it can be rendered with the Flux pagination component.
     * Uses Livewire's WithPagination page resolver via the given page name.
     */
    protected function paginateCollection($items, int $perPage, string $pageName): \Illuminate\Pagination\LengthAwarePaginator
    {
        $items = $items instanceof \Illuminate\Support\Collection ? $items : collect($items);
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage($pageName);

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]
        );
    }

    public function render()
    {
        // Get contractor configurations if on contractor-settings tab.
        // NOTE: the paginated tables use dedicated variable names ($contractorConfigsPaginated,
        // $templatesPaginated) because $contractorConfigs and $deductionTemplates are public
        // Livewire properties — passing a paginator under those names would be shadowed by the
        // public property (a Collection) in the view, breaking <flux:pagination>.
        $contractorConfigsPaginated = [];
        $templatesPaginated = [];
        $allContractors = []; // For worker assignment modal and contractor assignment modal
        $configChanges = [];
        if ($this->activeTab === 'contractor-settings') {
            // Contractor configuration change history, newest first (paginated, 15 per page)
            $configChanges = \App\Models\ContractorConfigChange::with('changedBy')
                ->orderBy('created_at', 'desc')
                ->paginate(15, ['*'], 'configHistoryPage');

            // OT entry window state per contractor, merged into each configuration row
            $windowSettings = $this->windowService->getAllContractorSettings()->keyBy('contractor_clab_no');

            $filteredConfigs = collect($this->contractorConfigs)->map(function ($config) use ($windowSettings) {
                $window = $windowSettings->get($config->contractor_clab_no);

                return [
                    'id' => $config->id,
                    'contractor_clab_no' => $config->contractor_clab_no,
                    'contractor_name' => $config->contractor_name,
                    'deductions' => $config->deductions->pluck('name')->values(),
                    'service_charge_exempt' => (bool) $config->service_charge_exempt,
                    'penalty_exempt' => (bool) $config->penalty_exempt,
                    'payment_enabled' => (bool) $config->payment_enabled,
                    'has_overrides' => (bool) ($config->service_charge_exempt || $config->penalty_exempt || ! $config->payment_enabled),
                    'is_window_open' => (bool) ($window['is_window_open'] ?? false),
                    'window_changed_at' => $window['last_changed_at'] ?? null,
                    'window_changed_by' => $window['last_changed_by']->name ?? null,
                ];
            });

            if ($this->configContractorFilter !== '') {
                $filteredConfigs = $filteredConfigs->where('contractor_clab_no', $this->configContractorFilter);
            }

            if ($this->configSearch !== '') {
                $term = mb_strtolower($this->configSearch);
                $filteredConfigs = $filteredConfigs->filter(function ($config) use ($term) {
                    return str_contains(mb_strtolower((string) $config['contractor_name']), $term)
                        || str_contains(mb_strtolower((string) $config['contractor_clab_no']), $term);
                });
            }

            if ($this->windowStatusFilter !== '') {
                $wantOpen = $this->windowStatusFilter === 'open';
                $filteredConfigs = $filteredConfigs->filter(fn ($config) => $config['is_window_open'] === $wantOpen);
            }

            if ($this->configOverrideFilter !== '') {
                $wantOverrides = $this->configOverrideFilter === 'with';
                $filteredConfigs = $filteredConfigs->filter(fn ($config) => $config['has_overrides'] === $wantOverrides);
            }

            // Sort: contractors needing attention (an active override or an open OT window)
            // float to the top, then alphabetically by company name.
            $filteredConfigs = $filteredConfigs->sort(function ($a, $b) {
                $aFlagged = ($a['has_overrides'] || $a['is_window_open']) ? 1 : 0;
                $bFlagged = ($b['has_overrides'] || $b['is_window_open']) ? 1 : 0;

                if ($aFlagged !== $bFlagged) {
                    return $bFlagged <=> $aFlagged; // flagged first
                }

                return strcasecmp((string) $a['contractor_name'], (string) $b['contractor_name']);
            });

            // Paginated view of the contractor-settings table
            $contractorConfigsPaginated = $this->paginateCollection($filteredConfigs->values(), 15, 'configsPage');
            // Paginated view of the deduction-templates table
            // (the full $deductionTemplates collection is still available via the public property for modal lookups)
            $templatesPaginated = $this->paginateCollection($this->deductionTemplates, 10, 'templatesPage');
            // Get all contractor configurations (needed for both modals and the filter dropdown)
            $allContractors = $this->configService->getAllContractorConfigurations();
        }

        // Get worker settings data if on workers tab
        $workersData = [];
        if ($this->activeTab === 'workers') {
            $workersData = $this->getWorkersData();
        }

        // Admin / super admin rows for the PIC assignment tab
        $picData = [];
        if ($this->activeTab === 'pic') {
            $picData = $this->getPicData();
        }

        // Paginate uploaded documents for the uploads tab
        $uploadedDocumentsPaginated = [];
        if ($this->activeTab === 'uploads') {
            $uploadedDocumentsPaginated = $this->paginateCollection($this->uploadedDocuments, 10, 'uploadsPage');
        }

        return view('livewire.admin.configuration', array_merge([
            'stats' => $this->stats,
            'windowStats' => $this->windowStats,
            'contractorConfigsPaginated' => $contractorConfigsPaginated,
            'configChanges' => $configChanges,
            'templatesPaginated' => $templatesPaginated,
            'allContractors' => $allContractors,
            'uploadedDocumentsPaginated' => $uploadedDocumentsPaginated,
        ], $workersData, $picData))->layout('components.layouts.app', ['title' => __('Configuration')]);
    }
}
