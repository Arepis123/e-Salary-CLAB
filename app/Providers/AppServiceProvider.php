<?php

namespace App\Providers;

use App\Auth\ThirdPartyUserProvider;
use App\Mail\Transport\BrevoApiTransport;
use App\Models\PayrollSubmission;
use App\Services\ContractWorkerService;
use Brevo\Brevo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register custom authentication provider for third-party database
        Auth::provider('third_party', function ($app, array $config) {
            return new ThirdPartyUserProvider;
        });

        // Register the Brevo API mail transport (sends via HTTPS API, not SMTP)
        Mail::extend('brevo', function (array $config) {
            return new BrevoApiTransport(
                new Brevo(apiKey: $config['key'] ?? config('services.brevo.api_key'))
            );
        });

        // NOTE: the MessageSent -> LogSentEmail listener is wired automatically
        // via Laravel's event auto-discovery (App\Listeners\LogSentEmail).

        // Share notification counts with client sidebar
        View::composer('components.layouts.app.client-sidebar', function ($view) {
            $pendingNotifications = 0;
            $unpaidInvoicesCount = 0;

            if (auth()->check() && auth()->user()->role === 'client') {
                $clabNo = auth()->user()->contractor_clab_no ?? auth()->user()->username;

                if ($clabNo) {
                    // Check if we're within 7 days before month end
                    $daysUntilMonthEnd = now()->diffInDays(now()->endOfMonth(), false);
                    $isNearMonthEnd = $daysUntilMonthEnd >= 0 && $daysUntilMonthEnd <= 7;

                    // DEBUG MODE: Set to true to always show badge for testing
                    $debugMode = false;

                    if ($isNearMonthEnd || $debugMode) {
                        $currentMonth = now()->month;
                        $currentYear = now()->year;

                        // Get unsubmitted workers count
                        $contractWorkerService = app(ContractWorkerService::class);
                        $activeContracts = $contractWorkerService->getActiveContractsByContractor($clabNo);

                        $allSubmissionsThisMonth = PayrollSubmission::where('contractor_clab_no', $clabNo)
                            ->where('month', $currentMonth)
                            ->where('year', $currentYear)
                            ->with('workers')
                            ->get();

                        $submittedWorkerIds = $allSubmissionsThisMonth->flatMap(function ($submission) {
                            return $submission->workers->pluck('worker_id');
                        })->unique()->toArray();

                        // Exclude workers manually deactivated by admin — the Timesheet
                        // page filters these out, so the badge must match it.
                        $manuallyInactiveIds = \App\Models\InactiveWorker::idsForContractor($clabNo);

                        $unsubmittedWorkersCount = $activeContracts->filter(function ($contract) use ($submittedWorkerIds, $manuallyInactiveIds) {
                            $workerId = $contract->worker->wkr_id ?? null;

                            return $workerId !== null
                                && ! in_array($workerId, $manuallyInactiveIds)
                                && ! in_array($workerId, $submittedWorkerIds);
                        })->count();

                        // Get pending payments count (submissions that need payment)
                        $pendingPaymentsCount = PayrollSubmission::byContractor($clabNo)
                            ->whereIn('status', ['pending_payment', 'overdue'])
                            ->count();

                        // Total pending notifications for Timesheet
                        $pendingNotifications = $unsubmittedWorkersCount + $pendingPaymentsCount;

                        // Unpaid invoices count for Invoices badge
                        $unpaidInvoicesCount = $pendingPaymentsCount;
                    }
                }
            }

            $view->with('pendingNotifications', $pendingNotifications);
            $view->with('unpaidInvoicesCount', $unpaidInvoicesCount);

            // Show the FAQ sidebar item only when a superadmin has uploaded an active FAQ document
            $view->with('faqAvailable', \App\Models\UploadedDocument::active()->where('key', 'faq')->exists());
        });
    }
}
