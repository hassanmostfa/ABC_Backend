<?php

namespace App\Services\Payment;

use App\Models\Payment;

/**
 * Browser-return outcome for an Ottu payment: paid, pending, or failed.
 *
 * Ottu always sends the payer back to the same redirect_url, including after a
 * failed attempt (state "attempted"). The success page is allowed only when
 * this payment session is actually paid. An already-paid invoice is not enough
 * on its own: edit-order payment links leave the original invoice paid while
 * the extra amount is still outstanding.
 */
class PaymentCallbackOutcomeResolver
{
    /**
     * @param  array{is_success?: bool, is_failed?: bool, is_attempted?: bool, gateway_status_raw?: mixed, requested_order_id?: string|null}|null  $statusResult
     * @param  array{processed?: bool, payment_status?: string}|null  $processResult
     */
    public function resolve(
        bool $invoicePaid,
        bool $editPaymentStillDue,
        bool $sessionPaymentCompleted,
        bool $hasInvoice,
        ?array $statusResult,
        ?array $processResult,
        string $sessionId,
        ?string $redirectResult,
        ?string $redirectState,
        bool $gatewayOrderMatches
    ): string {
        if ($sessionPaymentCompleted) {
            return 'paid';
        }

        $gatewayPaid = $statusResult !== null
            && ($statusResult['is_success'] ?? false)
            && !($statusResult['is_failed'] ?? false);

        if ($gatewayPaid && $gatewayOrderMatches) {
            return 'paid';
        }

        // Original invoice already settled, and this return is not collecting
        // an extra edit-order payment.
        if ($invoicePaid && !$editPaymentStillDue) {
            return 'paid';
        }

        if (!$hasInvoice) {
            if ($sessionPaymentCompleted) {
                return 'paid';
            }

            if (($processResult['processed'] ?? false)
                && ($processResult['payment_status'] ?? null) === Payment::STATUS_COMPLETED) {
                return 'paid';
            }
        }

        if (($processResult['payment_status'] ?? null) === Payment::STATUS_COMPLETED) {
            return 'pending';
        }

        if ($statusResult !== null && ($statusResult['is_success'] ?? false)) {
            return 'pending';
        }

        if ($this->gatewayAttemptFailed($statusResult, $redirectResult, $redirectState)) {
            return 'failed';
        }

        $result = strtolower(trim((string) ($redirectResult ?? '')));
        $state = strtolower(trim((string) ($redirectState ?? '')));
        $successValues = ['success', 'paid', 'captured', 'completed', 'approved'];

        if (in_array($result, $successValues, true) || in_array($state, $successValues, true)) {
            return 'pending';
        }

        return $sessionId !== '' ? 'pending' : 'failed';
    }

    /**
     * @param  array{is_failed?: bool, is_attempted?: bool, gateway_status_raw?: mixed}|null  $statusResult
     */
    public function gatewayAttemptFailed(?array $statusResult, ?string $redirectResult, ?string $redirectState): bool
    {
        if ($statusResult !== null && (($statusResult['is_failed'] ?? false) || ($statusResult['is_attempted'] ?? false))) {
            return true;
        }

        $raw = strtolower(trim((string) ($statusResult['gateway_status_raw'] ?? '')));
        $gatewayState = strtolower(trim((string) ($statusResult['gateway_state'] ?? '')));
        $result = strtolower(trim((string) ($redirectResult ?? '')));
        $state = strtolower(trim((string) ($redirectState ?? '')));

        $failedValues = [
            'failed',
            'canceled',
            'cancelled',
            'error',
            'declined',
            'voided',
            'expired',
            'attempted',
            'rejected',
            'invalided',
        ];

        return in_array($raw, $failedValues, true)
            || in_array($gatewayState, $failedValues, true)
            || in_array($result, $failedValues, true)
            || in_array($state, $failedValues, true);
    }
}
