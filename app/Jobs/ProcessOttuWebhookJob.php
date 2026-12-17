<?php

namespace App\Jobs;

use App\Models\PaymentGatewayEvent;
use App\Services\Payment\OttuPaymentProcessor;
use App\Services\Payment\OttuService;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessOttuWebhookJob
{
    use Dispatchable, Queueable, SerializesModels;

    /** The Ottu API status check below polls briefly; allow it room to finish. */
    public int $timeout = 120;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload)
    {
    }

    public function handle(OttuService $ottuService, OttuPaymentProcessor $ottuPaymentProcessor): void
    {
        $payload = $this->payload;
        $sessionId = $payload['session_id'] ?? null;
        $orderNo = $payload['order_no'] ?? null;

        if (!$sessionId) {
            Log::warning('Ottu webhook: missing session_id, cannot process', [
                'order_no' => $orderNo,
            ]);

            return;
        }

        $pgParams = is_array($payload['pg_params'] ?? null) ? $payload['pg_params'] : [];

        // Persist first, whatever happens next, so a dropped/mis-verified
        // webhook still leaves an audit trail that can be replayed.
        try {
            PaymentGatewayEvent::create([
                'provider' => 'ottu',
                'event_type' => 'webhook',
                'track_id' => $sessionId,
                'receipt_id' => $pgParams['receipt_no'] ?? null,
                'payload' => $payload,
                'received_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Ottu webhook: failed to persist gateway event', [
                'session_id' => $sessionId,
                'message' => $e->getMessage(),
            ]);
        }

        $signatureValid = $ottuService->verifySignature($payload);

        if (!$signatureValid) {
            Log::warning('Ottu webhook: signature verification failed, verifying session via Ottu API instead of trusting payload', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
            ]);
        }

        // Always check the transaction status with the payment gateway
        // (Ottu API, authenticated with our API key). A terminal API result
        // (paid or failed) is authoritative and wins over the webhook
        // payload. Only when the API has not reached a final state yet do we
        // fall back to the payload — and only if its signature verified.
        $statusResult = null;
        try {
            $apiStatusResult = $ottuService->getPaymentStatusWithRetries((string) $sessionId);

            if (($apiStatusResult['is_success'] ?? false) || ($apiStatusResult['is_failed'] ?? false)) {
                $statusResult = $apiStatusResult;
            } elseif ($signatureValid) {
                Log::info('Ottu webhook: gateway API status not final yet, using signed webhook payload', [
                    'session_id' => $sessionId,
                    'order_no' => $orderNo,
                    'gateway_status_raw' => $apiStatusResult['gateway_status_raw'] ?? null,
                ]);
            } else {
                // Unverified payload + inconclusive API: process the API
                // result as-is (records the payment as pending for retry).
                $statusResult = $apiStatusResult;
            }
        } catch (\Throwable $e) {
            Log::warning('Ottu webhook: gateway API status check failed', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
                'message' => $e->getMessage(),
            ]);
        }

        if ($statusResult === null) {
            if (!$signatureValid) {
                Log::error('Ottu webhook: cannot verify payment (bad signature and gateway API unavailable), not processing', [
                    'session_id' => $sessionId,
                    'order_no' => $orderNo,
                ]);

                return;
            }

            $statusResult = $ottuService->buildStatusResultFromWebhook($payload, $sessionId);
        }

        if (($statusResult['requested_order_id'] ?? null) === null && $orderNo !== null) {
            $statusResult['requested_order_id'] = $orderNo;
        }

        // Only trust payload fields when the signature verified; otherwise the
        // API result above is the sole source.
        $referenceNumber = $signatureValid
            ? ($payload['reference_number'] ?? ($statusResult['reference_number'] ?? null))
            : ($statusResult['reference_number'] ?? null);
        if (is_string($referenceNumber) && trim($referenceNumber) !== '') {
            $statusResult['reference_number'] = trim($referenceNumber);
            if (empty($statusResult['payment_id'])) {
                $statusResult['payment_id'] = trim($referenceNumber);
            }
        }

        try {
            $processResult = $ottuPaymentProcessor->processVerifiedPayment(
                $sessionId,
                $statusResult,
                $signatureValid
                    ? ($pgParams['receipt_no'] ?? ($statusResult['receipt_id'] ?? null))
                    : ($statusResult['receipt_id'] ?? null),
                $orderNo
            );

            Log::info('Ottu webhook processed (async)', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
                'processed' => $processResult['processed'] ?? false,
                'outcome' => $processResult['payment_status'] ?? ($processResult['reason'] ?? null),
                'is_failed' => $statusResult['is_failed'] ?? false,
            ]);
        } catch (\Throwable $e) {
            Log::error('Ottu webhook async processing failed', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
