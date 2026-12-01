<?php

namespace App\Services;

use App\Models\PayrollPayment;
use Illuminate\Support\Facades\Log;

/**
 * Brings one pending or cancelled Billplz payment in line with Billplz.
 *
 * Used by the "Sync Pending Payments" / "Sync Cancelled Payments" buttons and
 * the payment:sync-all-pending command, and follows the same rules as the
 * Billplz callback: only the Billplz API is trusted, the bill must be paid in
 * full, and markAsCompleted() refuses to mark a payroll paid twice.
 */
class PaymentSyncService
{
    /** Unpaid bills older than this are closed. */
    public const EXPIRY_DAYS = 30;

    public function __construct(protected BillplzService $billplz) {}

    /**
     * @return array{status: string, message: string}
     *                                                status is one of:
     *                                                completed  bill paid in full, payroll marked paid
     *                                                duplicate  bill paid but the payroll was already paid — refund required
     *                                                pending    still open on Billplz, left as is
     *                                                cancelled  bill closed on Billplz and the payment marked cancelled
     *                                                unpaid     (cancelled payments) confirmed unpaid
     *                                                error      could not decide; nothing changed
     */
    public function sync(PayrollPayment $payment, bool $dryRun = false): array
    {
        $submission = $payment->payrollSubmission;

        if (! $submission) {
            return $this->result('error', "Submission not found for payment {$payment->id}");
        }

        $bill = $this->billplz->getBill($payment->billplz_bill_id);

        if (! $bill || ($bill['id'] ?? null) !== $payment->billplz_bill_id) {
            return $this->result('error', 'Failed to retrieve bill from Billplz API');
        }

        if (($bill['paid'] ?? false) === true) {
            return $this->recordPaidBill($payment, $bill, $dryRun);
        }

        if ($payment->status !== 'pending') {
            return $this->result('unpaid', 'Cancelled payment confirmed unpaid on Billplz');
        }

        // An open bill must not stay payable once the payroll is paid by
        // another bill (it would let the client pay twice), or once it expires.
        $reason = match (true) {
            $submission->status === 'paid' => 'Payroll already paid by another payment',
            $payment->created_at->lt(now()->subDays(self::EXPIRY_DAYS)) => 'Older than '.self::EXPIRY_DAYS.' days',
            default => null,
        };

        if ($reason === null) {
            return $this->result('pending', 'Payment still pending on Billplz');
        }

        if ($dryRun) {
            return $this->result('cancelled', "[DRY RUN] Would close bill — {$reason}");
        }

        $closed = $this->billplz->closeUnpaidBill($payment->billplz_bill_id);

        if ($closed['status'] === 'paid') {
            // Paid between our two API calls; the next sync or callback records it.
            return $this->result('error', 'Bill was paid just now — run the sync again');
        }

        if ($closed['status'] !== 'closed') {
            return $this->result('error', 'Could not close bill on Billplz — left pending');
        }

        $payment->update([
            'status' => 'cancelled',
            'payment_response' => json_encode([
                'reason' => "Bill closed during sync: {$reason}",
                'cancelled_at' => now()->toDateTimeString(),
            ]),
        ]);

        Log::info('Billplz bill closed during payment sync', [
            'payment_id' => $payment->id,
            'bill_id' => $payment->billplz_bill_id,
            'submission_id' => $submission->id,
            'reason' => $reason,
        ]);

        return $this->result('cancelled', "Bill closed — {$reason}");
    }

    protected function recordPaidBill(PayrollPayment $payment, array $bill, bool $dryRun): array
    {
        $submission = $payment->payrollSubmission;

        if (! $this->billplz->isBillPaidInFull($bill, (float) $payment->amount)) {
            Log::critical('Payment sync: Billplz bill paid with an amount that does not match the payment record', [
                'payment_id' => $payment->id,
                'bill_id' => $payment->billplz_bill_id,
                'expected_amount' => $payment->amount,
                'paid_amount_sen' => $bill['paid_amount'] ?? null,
            ]);

            return $this->result('error', 'Bill paid but not in full (RM '.number_format(((int) ($bill['paid_amount'] ?? 0)) / 100, 2).' of RM '.number_format((float) $payment->amount, 2).') — check manually');
        }

        if ($dryRun) {
            return $this->result('completed', "[DRY RUN] Would mark completed for {$submission->month_year}");
        }

        $firstPayment = $payment->markAsCompleted(['verified_bill' => $bill], [
            'completed_at' => $bill['paid_at'] ?? now(),
            'transaction_id' => $payment->billplz_bill_id,
        ]);

        if (! $firstPayment) {
            return $this->result('duplicate', "DUPLICATE: payroll {$submission->month_year} was already paid — refund required");
        }

        $submission->refresh();

        if (! $submission->hasTaxInvoice()) {
            $submission->generateTaxInvoiceNumber();
        }

        Log::info('Payment completed during payment sync', [
            'payment_id' => $payment->id,
            'bill_id' => $payment->billplz_bill_id,
            'submission_id' => $submission->id,
        ]);

        return $this->result('completed', "Payment completed for submission {$submission->month_year}");
    }

    protected function result(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message];
    }
}
