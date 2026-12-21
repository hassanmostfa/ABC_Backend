<?php

namespace App\Services\Payment;

use App\Jobs\DispatchErpOrderJob;
use App\Models\CustomerSubscription;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderCheckout;
use App\Models\OrderPendingEdit;
use App\Models\Payment;
use App\Models\ServiceCheckout;
use App\Models\ServiceVoucher;
use App\Models\SubscriptionCheckout;
use App\Repositories\Orders\OrderRepositoryInterface;
use App\Services\Orders\OrderCheckoutService;
use App\Services\Orders\OrderPendingEditService;
use App\Services\Orders\OrderService;
use App\Services\Services\ServicePurchaseService;
use App\Services\Subscription\SubscriptionPurchaseService;
use App\Support\PaymentCreatorResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OttuPaymentProcessor
{
    public function __construct(
        protected OrderRepositoryInterface $orderRepository,
        protected OttuService $ottuService,
    ) {}

    /**
     * Poll Ottu and apply payment + invoice updates for an order (use when webhook cannot reach the server).
     * When $requireGatewayStatus is false, a cancelled or unreachable gateway status still records the payment.
     *
     * @return array{success: bool, message: string, invoice_status?: string, payment_status?: string, gateway_status_raw?: mixed, gateway_status_required?: bool, gateway_status_ignored?: bool}
     */
    public function syncOrderPayment(Order $order, ?string $sessionIdOverride = null, bool $requireGatewayStatus = true): array
    {
        $order->load(['invoice.payments']);

        // An edit waiting for its own link takes priority: the order (possibly still cash) is untouched until it is paid.
        $pendingEdit = app(OrderPendingEditService::class)->findAwaitingPayment($order->id);
        if ($pendingEdit) {
            return $this->syncPendingEditPayment($order, $pendingEdit, $sessionIdOverride, $requireGatewayStatus);
        }

        if ($order->payment_method !== 'online_link') {
            return ['success' => false, 'message' => 'Order is not an online payment order.'];
        }

        $invoice = $order->invoice;
        if (!$invoice) {
            return ['success' => false, 'message' => 'Order has no invoice.'];
        }

        if ($invoice->status === 'paid') {
            return [
                'success' => true,
                'message' => 'Invoice is already paid.',
                'invoice_status' => 'paid',
                'payment_status' => 'completed',
                'gateway_status_required' => $requireGatewayStatus,
                'gateway_status_ignored' => false,
            ];
        }

        $sessionId = $sessionIdOverride ?? $this->resolveSessionIdForOrder($order);
        $gatewayStatusIgnored = false;

        if ($sessionId === null || $sessionId === '') {
            if ($requireGatewayStatus) {
                return ['success' => false, 'message' => 'No Ottu session found for this order. Regenerate the payment link and try again.'];
            }

            $sessionId = 'admin-sync-' . $order->id;
            $statusResult = $this->forceGatewaySuccess([
                'gateway_status_raw' => null,
                'is_success' => false,
                'is_failed' => false,
                'amount' => (float) $invoice->amount_due,
                'track_id' => $sessionId,
                'requested_order_id' => $order->order_number,
            ]);
            $gatewayStatusIgnored = true;
        } else {
            try {
                $statusResult = $this->ottuService->getPaymentStatusWithRetries($sessionId);
            } catch (\Exception $e) {
                Log::warning('Ottu syncOrderPayment: getPaymentStatus failed', [
                    'order_id' => $order->id,
                    'session_id' => $sessionId,
                    'message' => $e->getMessage(),
                ]);

                if ($requireGatewayStatus) {
                    return ['success' => false, 'message' => 'Could not verify payment with Ottu: ' . $e->getMessage()];
                }

                $statusResult = $this->forceGatewaySuccess([
                    'gateway_status_raw' => $e->getMessage(),
                    'is_success' => false,
                    'is_failed' => true,
                    'amount' => (float) $invoice->amount_due,
                    'track_id' => $sessionId,
                    'requested_order_id' => $order->order_number,
                ]);
                $gatewayStatusIgnored = true;
            }
        }

        if (!$gatewayStatusIgnored && !($statusResult['is_success'] ?? false)) {
            if ($requireGatewayStatus) {
                return [
                    'success' => false,
                    'message' => ($statusResult['is_failed'] ?? false)
                        ? 'Payment was not completed. You can retry using the same payment link.'
                        : 'Payment is not completed at Ottu yet.',
                    'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
                    'invoice_status' => $invoice->status,
                    'payment_status' => $this->resolvePaymentStatus($statusResult),
                    'gateway_status_required' => true,
                    'gateway_status_ignored' => false,
                ];
            }

            Log::warning('Syncing order payment despite unsuccessful Ottu status', [
                'order_id' => $order->id,
                'session_id' => $sessionId,
                'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
            ]);
            $statusResult = $this->forceGatewaySuccess($statusResult, (float) $invoice->amount_due);
            $gatewayStatusIgnored = true;
        }

        try {
            $processResult = $this->processVerifiedPayment(
                $sessionId,
                $statusResult,
                null,
                $order->order_number
            );
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Failed to record payment: ' . $e->getMessage()];
        }

        if (!$processResult['processed']) {
            return [
                'success' => false,
                'message' => 'Payment verified at Ottu but could not be applied: ' . ($processResult['reason'] ?? 'unknown'),
            ];
        }

        $order->refresh();
        $order->load('invoice');

        return [
            'success' => true,
            'message' => $gatewayStatusIgnored
                ? 'Payment synced successfully without a successful gateway status.'
                : 'Payment synced successfully.',
            'invoice_status' => $order->invoice?->status ?? 'pending',
            'payment_status' => $processResult['payment_status'] ?? 'completed',
            'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
            'gateway_status_required' => $requireGatewayStatus,
            'gateway_status_ignored' => $gatewayStatusIgnored,
        ];
    }

    /**
     * Poll Ottu for the link of an edit that is waiting for payment; when paid, record it and apply the edit.
     * A paid edit that could not be applied earlier is retried.
     *
     * @return array{success: bool, message: string, invoice_status?: string, payment_status?: string, pending_edit_status?: string, gateway_status_raw?: mixed, gateway_status_required?: bool, gateway_status_ignored?: bool}
     */
    protected function syncPendingEditPayment(
        Order $order,
        OrderPendingEdit $pendingEdit,
        ?string $sessionIdOverride,
        bool $requireGatewayStatus
    ): array {
        if ($pendingEdit->isPaid()) {
            $applyResult = app(OrderService::class)->applyPendingEdit($pendingEdit->id);

            return [
                'success' => $applyResult['success'],
                'message' => $applyResult['message'],
                'invoice_status' => $order->invoice?->fresh()?->status,
                'payment_status' => Payment::STATUS_COMPLETED,
                'pending_edit_status' => $pendingEdit->fresh()?->status,
                'gateway_status_required' => $requireGatewayStatus,
                'gateway_status_ignored' => false,
            ];
        }

        $payment = Payment::query()
            ->where('order_pending_edit_id', $pendingEdit->id)
            ->where('status', '!=', Payment::STATUS_CANCELLED)
            ->orderByDesc('id')
            ->first();
        if (!$payment) {
            return ['success' => false, 'message' => 'No payment link found for the pending edit of this order.'];
        }

        $sessionId = $sessionIdOverride ?: ($pendingEdit->ottu_session_id ?: $payment->track_id);
        $fallbackAmount = (float) $pendingEdit->amount_to_pay;
        $gatewayStatusIgnored = false;

        if ($sessionId === null || $sessionId === '') {
            if ($requireGatewayStatus) {
                return ['success' => false, 'message' => 'No Ottu session found for the pending edit of this order.'];
            }

            $sessionId = (string) $payment->track_id;
            $statusResult = $this->forceGatewaySuccess([
                'gateway_status_raw' => null,
                'is_success' => false,
                'is_failed' => false,
                'amount' => $fallbackAmount,
                'track_id' => $sessionId,
                'requested_order_id' => $order->order_number,
            ], $fallbackAmount);
            $gatewayStatusIgnored = true;
        } else {
            try {
                $statusResult = $this->ottuService->getPaymentStatusWithRetries((string) $sessionId);
            } catch (\Exception $e) {
                if ($requireGatewayStatus) {
                    return ['success' => false, 'message' => 'Could not verify payment with Ottu: ' . $e->getMessage()];
                }

                $statusResult = $this->forceGatewaySuccess([
                    'gateway_status_raw' => $e->getMessage(),
                    'is_success' => false,
                    'is_failed' => true,
                    'amount' => $fallbackAmount,
                    'track_id' => $sessionId,
                    'requested_order_id' => $order->order_number,
                ], $fallbackAmount);
                $gatewayStatusIgnored = true;
            }
        }

        if (!$gatewayStatusIgnored && !($statusResult['is_success'] ?? false)) {
            if ($requireGatewayStatus) {
                return [
                    'success' => false,
                    'message' => ($statusResult['is_failed'] ?? false)
                        ? 'The payment for the edit was not completed. The customer can retry using the same link.'
                        : 'The payment for the edit is not completed at Ottu yet.',
                    'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
                    'invoice_status' => $order->invoice?->status,
                    'payment_status' => $this->resolvePaymentStatus($statusResult),
                    'pending_edit_status' => $pendingEdit->status,
                    'gateway_status_required' => true,
                    'gateway_status_ignored' => false,
                ];
            }

            Log::warning('Syncing pending edit payment despite unsuccessful Ottu status', [
                'order_id' => $order->id,
                'pending_edit_id' => $pendingEdit->id,
                'session_id' => $sessionId,
                'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
            ]);
            $statusResult = $this->forceGatewaySuccess($statusResult, $fallbackAmount);
            $gatewayStatusIgnored = true;
        }

        try {
            $processResult = $this->processVerifiedPendingEditPayment($payment, (string) $sessionId, $statusResult);
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Failed to record payment: ' . $e->getMessage()];
        }

        if (!$processResult['processed']) {
            return [
                'success' => false,
                'message' => 'Payment verified at Ottu but could not be applied: ' . ($processResult['reason'] ?? 'unknown'),
            ];
        }

        $pendingEdit->refresh();
        [$success, $message] = match ($pendingEdit->status) {
            OrderPendingEdit::STATUS_APPLIED => [true, 'Payment synced and the edit was applied to the order.'],
            OrderPendingEdit::STATUS_CANCELLED => [true, 'Payment synced. The edit had been cancelled, so the order was not changed.'],
            default => [false, 'Payment synced but the edit could not be applied: ' . ($pendingEdit->failure_reason ?? 'unknown error')],
        };

        return [
            'success' => $success,
            'message' => $message,
            'invoice_status' => $order->invoice?->fresh()?->status,
            'payment_status' => $processResult['payment_status'] ?? Payment::STATUS_COMPLETED,
            'pending_edit_status' => $pendingEdit->status,
            'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
            'gateway_status_required' => $requireGatewayStatus,
            'gateway_status_ignored' => $gatewayStatusIgnored,
        ];
    }

    /**
     * Record the payment of a pending edit's link and, once paid, apply the edit to the order.
     * The payment is committed first so a failing edit never loses the customer's money.
     *
     * @return array{processed: bool, idempotent?: bool, order?: Order, payment_status?: string, pending_edit_status?: string, reason?: string}
     */
    public function processVerifiedPendingEditPayment(
        Payment $payment,
        string $trackId,
        array $statusResult,
        ?string $receiptId = null
    ): array {
        $pendingEdit = OrderPendingEdit::query()->find($payment->order_pending_edit_id);
        $order = $pendingEdit ? Order::query()->find($pendingEdit->order_id) : null;
        if (!$pendingEdit || !$order) {
            return ['processed' => false, 'reason' => 'pending_edit_not_found'];
        }

        if (!($statusResult['is_success'] ?? false)) {
            $newStatus = $this->resolvePaymentStatus($statusResult);
            if (!in_array($payment->status, [Payment::STATUS_COMPLETED, Payment::STATUS_CANCELLED], true)) {
                $payment->update(['status' => $newStatus, 'paid_at' => null]);
            }

            return [
                'processed' => true,
                'order' => $order,
                'payment_status' => $payment->status === Payment::STATUS_COMPLETED ? Payment::STATUS_COMPLETED : $newStatus,
                'pending_edit_status' => $pendingEdit->status,
            ];
        }

        $justCompleted = false;

        DB::beginTransaction();
        try {
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if ($lockedPayment && $lockedPayment->status !== Payment::STATUS_COMPLETED) {
                $gatewayAmount = (float) ($statusResult['amount'] ?? 0);
                $amount = $gatewayAmount > 0 ? $gatewayAmount : (float) $lockedPayment->amount;

                $lockedPayment->update([
                    'track_id' => $this->resolveStoredTrackId($statusResult, $trackId),
                    'status' => Payment::STATUS_COMPLETED,
                    'paid_at' => now('Asia/Kuwait'),
                    'amount' => $amount,
                    'total_amount' => $amount,
                    'tran_id' => $statusResult['tran_id'] ?? $lockedPayment->tran_id,
                    'payment_id' => $statusResult['payment_id'] ?? $lockedPayment->payment_id,
                    'receipt_id' => $statusResult['receipt_id'] ?? $lockedPayment->receipt_id ?? $receiptId,
                ]);
                $justCompleted = true;
            }

            $lockedEdit = OrderPendingEdit::query()->whereKey($pendingEdit->id)->lockForUpdate()->first();
            if ($lockedEdit && $lockedEdit->isPending()) {
                $lockedEdit->update([
                    'status' => OrderPendingEdit::STATUS_PAID,
                    'paid_at' => now('Asia/Kuwait'),
                ]);
            } elseif ($lockedEdit && $lockedEdit->status === OrderPendingEdit::STATUS_CANCELLED && $justCompleted) {
                Log::warning('Payment received for a cancelled order edit; the order was not changed', [
                    'order_id' => $order->id,
                    'pending_edit_id' => $lockedEdit->id,
                    'payment_id' => $payment->id,
                ]);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Ottu pending edit payment: exception', [
                'track_id' => $trackId,
                'pending_edit_id' => $pendingEdit->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }

        $pendingEdit->refresh();
        if ($pendingEdit->isPaid()) {
            app(OrderService::class)->applyPendingEdit($pendingEdit->id);
            $pendingEdit->refresh();
        }

        if ($justCompleted) {
            $this->notifyPendingEditPaid($order, $payment);
        }

        return [
            'processed' => true,
            'idempotent' => !$justCompleted,
            'order' => $order->fresh(),
            'payment_status' => Payment::STATUS_COMPLETED,
            'pending_edit_status' => $pendingEdit->status,
        ];
    }

    protected function notifyPendingEditPaid(Order $order, Payment $payment): void
    {
        if (!$order->customer_id) {
            return;
        }

        try {
            sendNotification(
                null,
                $order->customer_id,
                'Payment Successful',
                "Payment for order {$order->order_number} was completed successfully.",
                'payment',
                [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'invoice_id' => $payment->invoice_id,
                    'payment_id' => $payment->id,
                    'status' => Payment::STATUS_COMPLETED,
                ],
                'تم الدفع بنجاح',
                "تمت عملية الدفع للطلب {$order->order_number} بنجاح."
            );
        } catch (\Exception $e) {
            Log::warning('Failed to send pending edit payment notification', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Treat a gateway result as paid so local payment recording can proceed.
     *
     * @param array<string, mixed> $statusResult
     * @return array<string, mixed>
     */
    public function forceGatewaySuccess(array $statusResult, ?float $fallbackAmount = null): array
    {
        $statusResult['is_success'] = true;
        $statusResult['is_failed'] = false;
        $statusResult['forced_success'] = true;

        $amount = $statusResult['amount'] ?? null;
        if (($amount === null || (float) $amount <= 0) && $fallbackAmount !== null && $fallbackAmount > 0) {
            $statusResult['amount'] = $fallbackAmount;
        }

        return $statusResult;
    }

    public function resolveSessionIdForOrder(Order $order): ?string
    {
        $invoice = $order->invoice;
        if (!$invoice) {
            return null;
        }

        if (!$order->relationLoaded('payments')) {
            $order->load('invoice.payments');
        }

        $pending = Payment::query()
            ->where('gateway', 'ottu')
            ->where('invoice_id', $invoice->id)
            ->whereNull('order_pending_edit_id')
            ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_FAILED])
            ->whereNotNull('track_id')
            ->orderByDesc('id')
            ->first();

        if ($pending?->track_id) {
            if ($pending->status === Payment::STATUS_FAILED) {
                $pending->update(['status' => Payment::STATUS_PENDING, 'paid_at' => null]);
            }

            return (string) $pending->track_id;
        }

        if (is_string($invoice->payment_link) && $invoice->payment_link !== '') {
            return $this->ottuService->extractSessionIdFromUrl($invoice->payment_link);
        }

        return null;
    }

    /**
     * Find an Ottu payment by session id and/or gateway reference_number.
     * Pending rows use session_id as track_id; completed rows store reference_number as track_id.
     */
    public function findOttuPayment(string $sessionId, ?string $referenceNumber = null): ?Payment
    {
        $payment = Payment::query()
            ->where('gateway', 'ottu')
            ->where('track_id', $sessionId)
            ->first();

        if ($payment) {
            return $payment;
        }

        $referenceNumber = is_string($referenceNumber) ? trim($referenceNumber) : '';
        if ($referenceNumber === '') {
            return null;
        }

        return Payment::query()
            ->where('gateway', 'ottu')
            ->where(function ($q) use ($referenceNumber) {
                $q->where('track_id', $referenceNumber)
                    ->orWhere('payment_id', $referenceNumber);
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Prefer Ottu reference_number as stored track_id once payment succeeds.
     */
    protected function resolveStoredTrackId(array $statusResult, string $sessionId): string
    {
        $referenceNumber = $statusResult['reference_number'] ?? null;
        if (is_string($referenceNumber) && trim($referenceNumber) !== '') {
            return trim($referenceNumber);
        }

        return $sessionId;
    }

    /**
     * @return array{processed: bool, idempotent?: bool, order?: Order, payment_status?: string, reason?: string}
     */
    public function processVerifiedCheckoutPayment(string $trackId, array $statusResult): array
    {
        $referenceNumber = isset($statusResult['reference_number']) ? (string) $statusResult['reference_number'] : null;
        $payment = $this->findOttuPayment($trackId, $referenceNumber);

        if (!$payment || $payment->type !== Payment::TYPE_ORDER_CHECKOUT) {
            $checkout = null;
            if ($payment?->order_checkout_id) {
                $checkout = OrderCheckout::query()->find($payment->order_checkout_id);
            } else {
                $orderNumber = $statusResult['requested_order_id'] ?? null;
                if ($orderNumber) {
                    $checkout = OrderCheckout::query()->where('order_number', $orderNumber)->first();
                }
            }

            if (!$checkout) {
                return ['processed' => false, 'reason' => 'checkout_not_found'];
            }

            if (!$payment) {
                $payment = Payment::firstOrCreate(
                    ['gateway' => 'ottu', 'track_id' => $trackId],
                    array_merge([
                        'invoice_id' => null,
                        'order_checkout_id' => $checkout->id,
                        'customer_id' => $checkout->customer_id,
                        'reference' => $checkout->order_number . '-' . substr($trackId, 0, 12),
                        'type' => Payment::TYPE_ORDER_CHECKOUT,
                        'payment_number' => $this->generatePaymentNumber(),
                        'payment_gateway_src' => $checkout->payment_gateway_src,
                        'amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                        'bonus_amount' => 0,
                        'total_amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                        'method' => 'online',
                        'payment_link' => $checkout->payment_link,
                        'status' => 'pending',
                    ], PaymentCreatorResolver::resolve($checkout->customer_id))
                );
            }
        } else {
            $checkout = OrderCheckout::query()->find($payment->order_checkout_id);
        }

        if (!$checkout) {
            return ['processed' => false, 'reason' => 'checkout_not_found'];
        }

        if ($payment && $payment->status === 'completed' && $checkout->order_id) {
            $order = Order::query()->with('invoice')->find($checkout->order_id);

            return [
                'processed' => true,
                'idempotent' => true,
                'order' => $order,
                'payment_status' => 'completed',
            ];
        }

        if (!($statusResult['is_success'] ?? false)) {
            if ($this->shouldAllowPaymentRetry()) {
                if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                    $payment->update(['status' => Payment::STATUS_PENDING, 'paid_at' => null]);
                }

                return [
                    'processed' => true,
                    'payment_status' => Payment::STATUS_PENDING,
                ];
            }

            if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                $payment->update(['status' => Payment::STATUS_FAILED]);
            }
            if ($checkout->isPending()) {
                $checkout->update(['status' => OrderCheckout::STATUS_FAILED]);
            }

            return [
                'processed' => true,
                'payment_status' => Payment::STATUS_FAILED,
            ];
        }

        if ($checkout->status === OrderCheckout::STATUS_FAILED) {
            $checkout->update(['status' => OrderCheckout::STATUS_PENDING]);
            $checkout->refresh();
        }

        return app(OrderCheckoutService::class)->fulfillCheckout($checkout, $payment, $statusResult);
    }

    /**
     * @return array{processed: bool, idempotent?: bool, order?: Order, payment_status?: string, reason?: string}
     */
    public function processVerifiedPayment(
        string $trackId,
        array $statusResult,
        ?string $receiptId = null,
        ?string $fallbackOrderNumber = null
    ): array {
        $referenceNumber = isset($statusResult['reference_number']) ? (string) $statusResult['reference_number'] : null;
        $existingPayment = $this->findOttuPayment($trackId, $referenceNumber);

        if ($existingPayment && $existingPayment->type === Payment::TYPE_SUBSCRIPTION) {
            return $this->processVerifiedSubscriptionPayment($trackId, $statusResult, $receiptId);
        }

        if ($existingPayment && $existingPayment->type === Payment::TYPE_SERVICE) {
            return $this->processVerifiedServicePayment($trackId, $statusResult, $receiptId);
        }

        if ($existingPayment && $existingPayment->type === Payment::TYPE_ORDER_CHECKOUT) {
            return $this->processVerifiedCheckoutPayment($trackId, $statusResult);
        }

        if ($existingPayment && $existingPayment->order_pending_edit_id) {
            return $this->processVerifiedPendingEditPayment($existingPayment, $trackId, $statusResult, $receiptId);
        }

        $orderNumber = $statusResult['requested_order_id'] ?? $fallbackOrderNumber;
        $checkoutByNumber = $orderNumber
            ? OrderCheckout::query()->where('order_number', $orderNumber)->first()
            : null;

        if ($checkoutByNumber && !$checkoutByNumber->order_id) {
            return $this->processVerifiedCheckoutPayment($trackId, $statusResult);
        }

        // Prefer order from the pending payment row (works when Ottu order_no has a -P{n} suffix).
        $order = null;
        if ($existingPayment?->invoice_id) {
            $invoiceFromPayment = Invoice::query()->with('order')->find($existingPayment->invoice_id);
            $order = $invoiceFromPayment?->order;
        }

        if (!$order && $orderNumber) {
            $order = $this->orderRepository->findByOrderNumber($orderNumber)
                ?? $this->findOrderByOttuOrderNo($orderNumber);
        }

        if (!$order) {
            $subscriptionCheckout = $orderNumber
                ? SubscriptionCheckout::query()->where('checkout_number', $orderNumber)->first()
                : null;

            if ($subscriptionCheckout) {
                return $this->processVerifiedSubscriptionPayment($trackId, $statusResult, $receiptId);
            }

            $subscriptionInvoice = $orderNumber
                ? Invoice::query()->where('invoice_number', $orderNumber)->whereNotNull('customer_subscription_id')->first()
                : null;

            if ($subscriptionInvoice) {
                return $this->processVerifiedSubscriptionPayment($trackId, $statusResult, $receiptId);
            }

            $serviceCheckout = $orderNumber
                ? ServiceCheckout::query()->where('checkout_number', $orderNumber)->first()
                : null;

            if ($serviceCheckout) {
                return $this->processVerifiedServicePayment($trackId, $statusResult, $receiptId);
            }

            return ['processed' => false, 'reason' => 'order_not_found'];
        }
        $order->load('invoice');
        $invoice = $order->invoice;
        if (!$invoice) {
            return ['processed' => false, 'reason' => 'invoice_not_found'];
        }

        if (!($statusResult['is_success'] ?? false) && $this->shouldAllowPaymentRetry()) {
            $existingPayment = $this->findOttuPayment($trackId, $referenceNumber);

            if ($existingPayment && $existingPayment->status === Payment::STATUS_COMPLETED) {
                return [
                    'processed' => true,
                    'idempotent' => true,
                    'order' => $order,
                    'payment_status' => Payment::STATUS_COMPLETED,
                ];
            }

            if ($existingPayment && $existingPayment->status !== Payment::STATUS_COMPLETED) {
                $existingPayment->update(['status' => Payment::STATUS_PENDING, 'paid_at' => null]);
            }

            return [
                'processed' => true,
                'order' => $order,
                'payment_status' => Payment::STATUS_PENDING,
            ];
        }

        $gateway = 'ottu';
        $newStatus = $this->resolvePaymentStatus($statusResult);
        $amount = $statusResult['amount'] ?? (float) $invoice->amount_due;
        $orderFields = $this->orderPaymentFields($order, $invoice, $amount, $statusResult, $receiptId);
        $storedTrackId = $newStatus === Payment::STATUS_COMPLETED
            ? $this->resolveStoredTrackId($statusResult, $trackId)
            : $trackId;

        DB::beginTransaction();
        try {
            $payment = $this->findOttuPayment($trackId, $referenceNumber);
            if ($payment) {
                if ($payment->status === 'completed') {
                    DB::commit();

                    return [
                        'processed' => true,
                        'idempotent' => true,
                        'order' => $order,
                        'payment_status' => 'completed',
                    ];
                }
                $payment->update(array_merge($orderFields, [
                    'track_id' => $storedTrackId,
                    'status' => $newStatus,
                    'paid_at' => $newStatus === 'completed' ? now('Asia/Kuwait') : null,
                    'tran_id' => $statusResult['tran_id'] ?? $payment->tran_id,
                    'payment_id' => $statusResult['payment_id'] ?? $payment->payment_id,
                    'receipt_id' => $statusResult['receipt_id'] ?? $payment->receipt_id ?? $receiptId,
                    'payment_link' => $payment->payment_link ?? $orderFields['payment_link'],
                ]));
            } else {
                $payment = Payment::create(array_merge($orderFields, [
                    'payment_number' => $this->generatePaymentNumber(),
                    'gateway' => $gateway,
                    'track_id' => $storedTrackId,
                    'status' => $newStatus,
                    'paid_at' => $newStatus === 'completed' ? now('Asia/Kuwait') : null,
                ]));
            }

            if ($newStatus === 'completed') {
                $invoiceLocked = Invoice::where('id', $invoice->id)->lockForUpdate()->first();
                if ($invoiceLocked && $invoiceLocked->status !== 'paid') {
                    // Net of any "difference" refunds so an edited order is only paid once the new total is covered.
                    $totalPaid = $invoiceLocked->netPaidAmount();
                    if ($totalPaid + 0.0005 >= (float) $invoiceLocked->amount_due) {
                        $invoiceLocked->update([
                            'paid_at' => now('Asia/Kuwait'),
                            'status' => 'paid',
                        ]);
                    } else {
                        Log::warning('Ottu payment completed but net paid does not cover invoice amount due; invoice left unpaid', [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'invoice_id' => $invoiceLocked->id,
                            'amount_due' => (float) $invoiceLocked->amount_due,
                            'net_paid' => $totalPaid,
                            'this_payment_amount' => $amount,
                            'track_id' => $storedTrackId,
                        ]);
                    }
                }
            }

            DB::commit();

            if ($newStatus === 'completed') {
                try {
                    $order->refresh();
                    $order->load('invoice');
                    DispatchErpOrderJob::dispatchAfterResponse($order->id);
                } catch (\Exception $e) {
                    Log::warning('Ottu payment recorded but post-payment dispatch failed', [
                        'track_id' => $storedTrackId,
                        'order_id' => $order->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            try {
                if ($newStatus === 'completed' && $order->customer_id) {
                    sendNotification(
                        null,
                        $order->customer_id,
                        'Payment Successful',
                        "Payment for order {$order->order_number} was completed successfully.",
                        'payment',
                        [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'invoice_id' => $invoice->id,
                            'payment_id' => $payment->id,
                            'status' => $newStatus,
                        ],
                        'تم الدفع بنجاح',
                        "تمت عملية الدفع للطلب {$order->order_number} بنجاح."
                    );
                } elseif ($newStatus === 'failed' && $order->customer_id) {
                    sendNotification(
                        null,
                        $order->customer_id,
                        'Payment Failed',
                        "Payment for order {$order->order_number} failed. Please try again.",
                        'payment',
                        [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'invoice_id' => $invoice->id,
                            'payment_id' => $payment->id,
                            'status' => $newStatus,
                        ],
                        'فشل الدفع',
                        "فشلت عملية الدفع للطلب {$order->order_number}. يرجى المحاولة مرة أخرى."
                    );
                }
            } catch (\Exception $e) {
                Log::warning('Failed to dispatch verified payment notification', [
                    'track_id' => $storedTrackId,
                    'order_number' => $orderNumber,
                    'message' => $e->getMessage(),
                ]);
            }

            return [
                'processed' => true,
                'order' => $order->fresh(),
                'payment_status' => $newStatus,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Ottu processVerifiedPayment: exception', [
                'track_id' => $trackId,
                'requested_order_id' => $orderNumber,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * @return array{processed: bool, idempotent?: bool, customer_subscription?: CustomerSubscription, payment_status?: string, reason?: string}
     */
    public function processVerifiedSubscriptionPayment(
        string $trackId,
        array $statusResult,
        ?string $receiptId = null
    ): array {
        $referenceNumber = isset($statusResult['reference_number']) ? (string) $statusResult['reference_number'] : null;
        $payment = $this->findOttuPayment($trackId, $referenceNumber);

        $checkout = null;
        if ($payment?->subscription_checkout_id) {
            $checkout = SubscriptionCheckout::query()->find($payment->subscription_checkout_id);
        }

        if (!$checkout) {
            $orderNumber = $statusResult['requested_order_id'] ?? null;
            if ($orderNumber) {
                $checkout = SubscriptionCheckout::query()->where('checkout_number', $orderNumber)->first();
            }
        }

        if (!$checkout && $payment?->invoice_id) {
            $invoice = Invoice::query()->find($payment->invoice_id);
            if ($invoice?->customer_subscription_id) {
                app(SubscriptionPurchaseService::class)->activateFromPaidInvoice($invoice);

                return [
                    'processed' => true,
                    'customer_subscription' => CustomerSubscription::query()->find($invoice->customer_subscription_id),
                    'payment_status' => $payment->status === Payment::STATUS_COMPLETED
                        ? Payment::STATUS_COMPLETED
                        : $this->resolvePaymentStatus($statusResult),
                ];
            }
        }

        if (!$checkout) {
            return ['processed' => false, 'reason' => 'subscription_checkout_not_found'];
        }

        if (!$payment) {
            $draft = $checkout->draft();
            $actingAdminId = isset($draft['acting_admin_id']) && is_numeric($draft['acting_admin_id'])
                ? (int) $draft['acting_admin_id']
                : null;
            $creator = $actingAdminId
                ? PaymentCreatorResolver::forAdmin($actingAdminId)
                : PaymentCreatorResolver::forCustomer((int) $checkout->customer_id);

            $payment = Payment::firstOrCreate(
                ['gateway' => 'ottu', 'track_id' => $trackId],
                array_merge([
                    'invoice_id' => null,
                    'subscription_checkout_id' => $checkout->id,
                    'customer_id' => $checkout->customer_id,
                    'reference' => $checkout->checkout_number,
                    'type' => Payment::TYPE_SUBSCRIPTION,
                    'payment_number' => $this->generatePaymentNumber(),
                    'payment_gateway_src' => $checkout->payment_gateway_src,
                    'amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                    'bonus_amount' => 0,
                    'total_amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                    'method' => 'online',
                    'payment_link' => $checkout->payment_link,
                    'status' => Payment::STATUS_PENDING,
                ], $creator)
            );
        }

        if ($payment && $payment->status === Payment::STATUS_COMPLETED && $checkout->customer_subscription_id) {
            $customerSubscription = CustomerSubscription::query()
                ->with(['subscription.offer', 'orders', 'invoice'])
                ->find($checkout->customer_subscription_id);

            return [
                'processed' => true,
                'idempotent' => true,
                'customer_subscription' => $customerSubscription,
                'payment_status' => Payment::STATUS_COMPLETED,
            ];
        }

        if (!($statusResult['is_success'] ?? false)) {
            if ($this->shouldAllowPaymentRetry()) {
                if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                    $payment->update(['status' => Payment::STATUS_PENDING, 'paid_at' => null]);
                }

                return [
                    'processed' => true,
                    'payment_status' => Payment::STATUS_PENDING,
                ];
            }

            if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                $payment->update(['status' => Payment::STATUS_FAILED]);
            }
            if ($checkout->isPending()) {
                $checkout->update(['status' => SubscriptionCheckout::STATUS_FAILED]);
            }

            return [
                'processed' => true,
                'payment_status' => Payment::STATUS_FAILED,
            ];
        }

        if ($checkout->status === SubscriptionCheckout::STATUS_FAILED) {
            $checkout->update(['status' => SubscriptionCheckout::STATUS_PENDING]);
            $checkout->refresh();
        }

        if ($receiptId && empty($statusResult['receipt_id'])) {
            $statusResult['receipt_id'] = $receiptId;
        }

        return app(SubscriptionPurchaseService::class)->fulfillCheckout($checkout, $payment, $statusResult);
    }

    /**
     * @return array{processed: bool, idempotent?: bool, voucher?: ServiceVoucher, payment_status?: string, reason?: string}
     */
    public function processVerifiedServicePayment(
        string $trackId,
        array $statusResult,
        ?string $receiptId = null
    ): array {
        $referenceNumber = isset($statusResult['reference_number']) ? (string) $statusResult['reference_number'] : null;
        $payment = $this->findOttuPayment($trackId, $referenceNumber);

        $checkout = null;
        if ($payment?->service_checkout_id) {
            $checkout = ServiceCheckout::query()->find($payment->service_checkout_id);
        }

        if (!$checkout) {
            $orderNumber = $statusResult['requested_order_id'] ?? null;
            if ($orderNumber) {
                $checkout = ServiceCheckout::query()->where('checkout_number', $orderNumber)->first();
            }
        }

        if (!$checkout) {
            return ['processed' => false, 'reason' => 'service_checkout_not_found'];
        }

        if (!$payment) {
            $payment = Payment::firstOrCreate(
                ['gateway' => 'ottu', 'track_id' => $trackId],
                array_merge([
                    'invoice_id' => null,
                    'service_checkout_id' => $checkout->id,
                    'customer_id' => $checkout->customer_id,
                    'reference' => $checkout->checkout_number,
                    'type' => Payment::TYPE_SERVICE,
                    'payment_number' => $this->generatePaymentNumber(),
                    'payment_gateway_src' => $checkout->payment_gateway_src,
                    'amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                    'bonus_amount' => 0,
                    'total_amount' => $statusResult['amount'] ?? (float) $checkout->amount_due,
                    'method' => 'online',
                    'payment_link' => $checkout->payment_link,
                    'status' => Payment::STATUS_PENDING,
                ], PaymentCreatorResolver::forCustomer((int) $checkout->customer_id))
            );
        }

        if ($payment && $payment->status === Payment::STATUS_COMPLETED && $checkout->service_voucher_id) {
            $voucher = ServiceVoucher::query()
                ->with(['service', 'customer'])
                ->find($checkout->service_voucher_id);

            return [
                'processed' => true,
                'idempotent' => true,
                'voucher' => $voucher,
                'payment_status' => Payment::STATUS_COMPLETED,
            ];
        }

        if (!($statusResult['is_success'] ?? false)) {
            if ($this->shouldAllowPaymentRetry()) {
                if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                    $payment->update(['status' => Payment::STATUS_PENDING, 'paid_at' => null]);
                }

                return [
                    'processed' => true,
                    'payment_status' => Payment::STATUS_PENDING,
                ];
            }

            if ($payment && $payment->status !== Payment::STATUS_COMPLETED) {
                $payment->update(['status' => Payment::STATUS_FAILED]);
            }
            if ($checkout->isPending()) {
                $checkout->update(['status' => ServiceCheckout::STATUS_FAILED]);
            }

            return [
                'processed' => true,
                'payment_status' => Payment::STATUS_FAILED,
            ];
        }

        if ($checkout->status === ServiceCheckout::STATUS_FAILED) {
            $checkout->update(['status' => ServiceCheckout::STATUS_PENDING]);
            $checkout->refresh();
        }

        if ($receiptId && empty($statusResult['receipt_id'])) {
            $statusResult['receipt_id'] = $receiptId;
        }

        return app(ServicePurchaseService::class)->fulfillCheckout($checkout, $payment, $statusResult);
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderPaymentFields(
        Order $order,
        Invoice $invoice,
        float $amount,
        array $statusResult,
        ?string $receiptId
    ): array {
        // payments.reference is UNIQUE — never reuse the bare order_number when multiple
        // Ottu payments exist for the same order (original + difference after edit).
        $uniqueKey = (string) ($statusResult['track_id']
            ?? $statusResult['reference_number']
            ?? $statusResult['payment_id']
            ?? uniqid('p', true));
        $reference = $order->order_number . '-' . substr(preg_replace('/\W+/', '', $uniqueKey) ?: uniqid(), 0, 12);

        return array_merge([
            'invoice_id' => $invoice->id,
            'customer_id' => $order->customer_id,
            'reference' => $reference,
            'type' => Payment::TYPE_ORDER,
            'payment_gateway_src' => $order->payment_gateway_src,
            'amount' => $amount,
            'bonus_amount' => 0,
            'total_amount' => $amount,
            'method' => 'online',
            'payment_link' => $invoice->payment_link,
            'tran_id' => $statusResult['tran_id'] ?? null,
            'payment_id' => $statusResult['payment_id'] ?? null,
            'receipt_id' => $statusResult['receipt_id'] ?? $receiptId,
        ], PaymentCreatorResolver::fromOrder($order));
    }

    protected function generatePaymentNumber(): string
    {
        $year = date('Y');
        $pattern = 'PAY-' . $year . '-%';

        $lastPayment = Payment::where('payment_number', 'LIKE', $pattern)
            ->orderBy('payment_number', 'desc')
            ->first();

        $sequence = 1;
        if ($lastPayment) {
            $parts = explode('-', $lastPayment->payment_number);
            if (count($parts) === 3 && isset($parts[2])) {
                $sequence = (int) $parts[2] + 1;
            }
        }

        return sprintf('PAY-%s-%06d', $year, $sequence);
    }

    protected function shouldAllowPaymentRetry(): bool
    {
        return (bool) config('services.ottu.enable_pending_status', true);
    }

    /**
     * Resolve a local order from an Ottu order_no that may include a -P… payment attempt suffix.
     * Supports both -P{n} and -P{YmdHis}{hex} forms.
     */
    protected function findOrderByOttuOrderNo(string $orderNumber): ?Order
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return null;
        }

        // Strip trailing -P… attempt suffix added for Ottu uniqueness.
        if (preg_match('/^(.*)-P[A-Za-z0-9]+$/', $orderNumber, $matches) === 1) {
            $base = $matches[1];
            $order = $this->orderRepository->findByOrderNumber($base);
            if ($order) {
                return $order;
            }
        }

        return null;
    }

    public function resolvePaymentStatus(array $statusResult): string
    {
        if ($statusResult['is_success'] ?? false) {
            return Payment::STATUS_COMPLETED;
        }

        if ($this->shouldAllowPaymentRetry()) {
            return Payment::STATUS_PENDING;
        }

        return Payment::STATUS_FAILED;
    }
}
