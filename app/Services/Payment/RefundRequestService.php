<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\OrderPendingEdit;
use App\Models\RefundRequest;
use App\Repositories\Invoices\InvoiceRepositoryInterface;
use App\Repositories\Orders\OrderRepositoryInterface;
use App\Models\Invoice;
use App\Services\Orders\OrderCancellationService;
use App\Services\Orders\OrderService;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RefundRequestService
{
    public function __construct(
        protected InvoiceService $invoiceService,
        protected OrderRepositoryInterface $orderRepository,
        protected InvoiceRepositoryInterface $invoiceRepository,
        protected OrderCancellationService $orderCancellationService,
        protected WalletService $walletService
    ) {}

    /**
     * After an online order was edited to a lower total, settle the overpaid difference.
     *
     * - $createRefundRequest = true:  pending refund request for the difference, sent to Finance.
     * - $createRefundRequest = false: the difference is credited to the customer wallet.
     *
     * The order itself is not cancelled or moved to refund status.
     *
     * @return array{success: bool, message: string, order?: Order, refund_request?: RefundRequest, amount?: float}
     */
    public function resolveOrderEditOverpayment(int $orderId, bool $createRefundRequest, ?string $reason = null): array
    {
        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found'];
        }

        if ($order->payment_method !== 'online_link') {
            return ['success' => false, 'message' => 'Only online payment orders can have an overpaid difference refunded.'];
        }

        if (in_array($order->status, ['cancelled', 'refund'], true)) {
            return ['success' => false, 'message' => 'Cannot refund a difference on a ' . $order->status . ' order.'];
        }

        if (!$order->customer_id) {
            return ['success' => false, 'message' => 'Order has no customer to refund.'];
        }

        // An edit parked for this decision: nothing was changed yet.
        $pendingEdit = OrderPendingEdit::query()
            ->where('order_id', $orderId)
            ->whereIn('status', [OrderPendingEdit::STATUS_AWAITING_DECISION, OrderPendingEdit::STATUS_AWAITING_REFUND])
            ->orderByDesc('id')
            ->first();

        if ($pendingEdit?->status === OrderPendingEdit::STATUS_AWAITING_REFUND) {
            return ['success' => false, 'message' => 'A refund request for this edit is already waiting for approval.'];
        }

        if ($pendingEdit && $createRefundRequest) {
            return $this->requestRefundForPendingEdit($order, $pendingEdit, $reason);
        }

        if ($pendingEdit) {
            // Wallet: the edit applies now, then the difference below is credited to the wallet.
            $applied = app(OrderService::class)->applyPendingEdit(
                $pendingEdit->id,
                [OrderPendingEdit::STATUS_AWAITING_DECISION]
            );
            if (!$applied['success']) {
                return ['success' => false, 'message' => $applied['message']];
            }
        }

        try {
            DB::beginTransaction();

            // Lock the invoice so a double click cannot refund the same difference twice.
            $invoice = Invoice::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if (!$invoice || $invoice->status !== 'paid') {
                DB::rollBack();

                return ['success' => false, 'message' => 'There is no overpaid amount to refund for this order.'];
            }

            $overpaid = round($invoice->netPaidAmount() - (float) $invoice->amount_due, 3);
            if ($overpaid <= 0.0005) {
                DB::rollBack();

                return ['success' => false, 'message' => 'There is no overpaid amount to refund for this order.'];
            }

            if ($createRefundRequest) {
                $refundRequest = RefundRequest::create([
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $order->customer_id,
                    'amount' => $overpaid,
                    'refund_type' => RefundRequest::TYPE_DIFFERENCE,
                    'refund_method' => RefundRequest::METHOD_FINANCE,
                    'status' => RefundRequest::STATUS_PENDING,
                    'reason' => $reason ?: 'Order edited: new total is lower than the amount paid.',
                ]);
            } else {
                $this->walletService->addBalance((int) $order->customer_id, $overpaid);

                $refundRequest = RefundRequest::create([
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $order->customer_id,
                    'amount' => $overpaid,
                    'refund_type' => RefundRequest::TYPE_DIFFERENCE,
                    'refund_method' => RefundRequest::METHOD_WALLET,
                    'status' => RefundRequest::STATUS_APPROVED,
                    'reason' => $reason ?: 'Order edited: new total is lower than the amount paid.',
                    'admin_notes' => 'Difference returned to the customer wallet.',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                ]);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        $refundRequest->load(['order', 'customer']);

        if ($createRefundRequest) {
            $this->notifyRefundRequestCreated($refundRequest);
        } else {
            $this->notifyDifferenceReturnedToWallet($refundRequest);
        }

        $order = $this->orderRepository->findById($orderId);
        $order?->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy']);

        return [
            'success' => true,
            'message' => $createRefundRequest
                ? 'Refund request for the difference was sent to Finance.'
                : 'The difference was returned to the customer wallet.',
            'order' => $order,
            'refund_request' => $refundRequest,
            'amount' => $overpaid,
        ];
    }

    /**
     * Send the overpaid difference to Finance and keep the edit parked: it is applied when the
     * request is approved and dropped when it is rejected.
     *
     * @return array{success: bool, message: string, order?: Order, refund_request?: RefundRequest, amount?: float}
     */
    protected function requestRefundForPendingEdit(Order $order, OrderPendingEdit $pendingEdit, ?string $reason): array
    {
        try {
            DB::beginTransaction();

            $invoice = Invoice::query()->where('order_id', $order->id)->lockForUpdate()->first();
            $lockedEdit = OrderPendingEdit::query()->whereKey($pendingEdit->id)->lockForUpdate()->first();

            if (!$invoice || !$lockedEdit || $lockedEdit->status !== OrderPendingEdit::STATUS_AWAITING_DECISION) {
                DB::rollBack();

                return ['success' => false, 'message' => 'There is no edit waiting for a refund decision on this order.'];
            }

            $overpaid = round($invoice->netPaidAmount() - (float) $lockedEdit->new_amount_due, 3);
            if ($overpaid <= 0.0005) {
                DB::rollBack();

                return ['success' => false, 'message' => 'There is no overpaid amount to refund for this order.'];
            }

            $refundRequest = RefundRequest::create([
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'order_pending_edit_id' => $lockedEdit->id,
                'customer_id' => $order->customer_id,
                'amount' => $overpaid,
                'refund_type' => RefundRequest::TYPE_DIFFERENCE,
                'refund_method' => RefundRequest::METHOD_FINANCE,
                'status' => RefundRequest::STATUS_PENDING,
                'reason' => $reason ?: 'Order edited: new total is lower than the amount paid.',
            ]);

            $lockedEdit->update(['status' => OrderPendingEdit::STATUS_AWAITING_REFUND]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        $refundRequest->load(['order', 'customer']);
        $this->notifyRefundRequestCreated($refundRequest);

        $order = $this->orderRepository->findById($order->id);
        $order?->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy', 'pendingEdit']);

        return [
            'success' => true,
            'message' => 'Refund request for the difference was sent to Finance. The order edit is applied once it is approved; if it is rejected the order stays as it is.',
            'order' => $order,
            'refund_request' => $refundRequest,
            'amount' => $overpaid,
        ];
    }

    protected function notifyDifferenceReturnedToWallet(RefundRequest $refundRequest): void
    {
        try {
            if (!$refundRequest->customer_id) {
                return;
            }

            $amount = number_format((float) $refundRequest->amount, 3);
            $orderNumber = $refundRequest->order?->order_number;

            sendNotification(
                null,
                $refundRequest->customer_id,
                'Refund Added To Wallet',
                "{$amount} KWD from order {$orderNumber} was returned to your wallet.",
                'payment',
                [
                    'refund_request_id' => $refundRequest->id,
                    'order_id' => $refundRequest->order_id,
                    'amount' => $refundRequest->amount,
                ],
                'تمت إضافة المبلغ إلى المحفظة',
                "تمت إعادة {$amount} د.ك من الطلب {$orderNumber} إلى محفظتك."
            );
        } catch (\Exception $e) {
            Log::warning('Failed to dispatch wallet refund notification', [
                'refund_request_id' => $refundRequest->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Move a paid order to refund status and create a pending refund request.
     *
     * @return array{success: bool, message: string, order?: Order, refund_request?: RefundRequest}
     */
    public function requestForPaidOrder(int $orderId, ?string $reason = null): array
    {
        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found'];
        }

        if (in_array($order->status, ['cancelled', 'completed'], true)) {
            return ['success' => false, 'message' => 'Cannot request refund for a ' . $order->status . ' order'];
        }

        if ($order->status === 'refund') {
            $existing = RefundRequest::where('order_id', $order->id)
                ->where('refund_type', RefundRequest::TYPE_FULL)
                ->where('status', RefundRequest::STATUS_PENDING)
                ->first();

            return [
                'success' => true,
                'message' => 'Order is already in refund status',
                'order' => $order->fresh(['customer', 'invoice', 'createdBy']),
                'refund_request' => $existing,
            ];
        }

        $invoice = $this->invoiceRepository->getByOrder($orderId);
        if (!$invoice || $invoice->status !== 'paid') {
            return ['success' => false, 'message' => 'Only paid orders can be moved to refund status'];
        }

        try {
            DB::beginTransaction();

            $refundRequest = RefundRequest::where('order_id', $order->id)
                ->where('invoice_id', $invoice->id)
                ->where('refund_type', RefundRequest::TYPE_FULL)
                ->where('status', RefundRequest::STATUS_PENDING)
                ->first();

            if (!$refundRequest) {
                $refundRequest = RefundRequest::create([
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $order->customer_id,
                    'amount' => $invoice->amount_due,
                    'status' => RefundRequest::STATUS_PENDING,
                    'reason' => $reason,
                ]);
            } elseif ($reason && !$refundRequest->reason) {
                $refundRequest->update(['reason' => $reason]);
            }

            $this->orderRepository->update($orderId, ['status' => 'refund']);

            DB::commit();

            $refundRequest->load(['order', 'customer']);
            $this->notifyRefundRequestCreated($refundRequest);

            $order = $this->orderRepository->findById($orderId);
            if ($order) {
                $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy']);
            }

            return [
                'success' => true,
                'message' => 'Order moved to refund status. Refund request is pending approval.',
                'order' => $order,
                'refund_request' => $refundRequest,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Create a pending refund request for remaining pending subscription orders.
     * Sets customer subscription to pending_cancellation until approved/rejected.
     *
     * @return array{success: bool, message: string, customer_subscription?: CustomerSubscription, refund_request?: RefundRequest}
     */
    public function requestForCustomerSubscription(int $customerSubscriptionId, ?string $reason = null): array
    {
        $customerSubscription = \App\Models\CustomerSubscription::with('orders')->find($customerSubscriptionId);
        if (!$customerSubscription) {
            return ['success' => false, 'message' => 'Customer subscription not found'];
        }

        if (in_array($customerSubscription->status, ['cancelled', 'completed', 'pending_payment'], true)) {
            return ['success' => false, 'message' => 'Cannot request refund for a ' . $customerSubscription->status . ' subscription'];
        }

        if ($customerSubscription->status === 'pending_cancellation') {
            $existing = RefundRequest::where('customer_subscription_id', $customerSubscription->id)
                ->where('status', RefundRequest::STATUS_PENDING)
                ->first();

            return [
                'success' => true,
                'message' => 'Subscription cancellation refund is already pending approval',
                'customer_subscription' => $customerSubscription,
                'refund_request' => $existing,
            ];
        }

        $pendingOrders = $customerSubscription->orders->where('status', 'pending');
        $refundAmount = round((float) $pendingOrders->sum(
            fn ($order) => $order->resolvedTotalAmount()
        ), 3);

        if ($refundAmount <= 0 || $pendingOrders->isEmpty()) {
            return [
                'success' => false,
                'message' => 'No pending subscription orders to refund',
            ];
        }

        try {
            DB::beginTransaction();

            $refundRequest = RefundRequest::create([
                'order_id' => null,
                'invoice_id' => null,
                'customer_id' => $customerSubscription->customer_id,
                'customer_subscription_id' => $customerSubscription->id,
                'amount' => $refundAmount,
                'status' => RefundRequest::STATUS_PENDING,
                'reason' => $reason ?? 'Subscription cancellation - refund remaining pending orders',
            ]);

            $customerSubscription->update(['status' => 'pending_cancellation']);

            DB::commit();

            $refundRequest->load(['customer', 'customerSubscription']);
            $this->notifySubscriptionRefundRequestCreated($refundRequest);

            return [
                'success' => true,
                'message' => 'Subscription cancellation refund request created. Pending approval.',
                'customer_subscription' => $customerSubscription->fresh(['subscription.offer', 'orders']),
                'refund_request' => $refundRequest,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Approve refund request. The amount is refunded manually, so it is not added to the customer wallet.
     * Order refunds: mark invoice refunded and cancel the order.
     * Subscription refunds: cancel pending subscription orders and mark the subscription cancelled.
     */
    public function approve(int $refundRequestId, ?string $adminNotes = null): array
    {
        $refundRequest = RefundRequest::with(['order', 'invoice', 'customer', 'customerSubscription.orders'])->find($refundRequestId);
        if (!$refundRequest) {
            return ['success' => false, 'message' => 'Refund request not found'];
        }

        if ($refundRequest->status !== RefundRequest::STATUS_PENDING) {
            return ['success' => false, 'message' => 'Refund request is already processed'];
        }

        // The order edit held back for this request is applied first; if it cannot be, the request stays pending.
        $editApplied = false;
        if ($refundRequest->isDifferenceRefund() && $refundRequest->order_pending_edit_id) {
            $applied = app(OrderService::class)->applyPendingEdit(
                (int) $refundRequest->order_pending_edit_id,
                [OrderPendingEdit::STATUS_AWAITING_REFUND]
            );
            if (!$applied['success']) {
                return ['success' => false, 'message' => $applied['message']];
            }
            $editApplied = true;
        }

        try {
            DB::beginTransaction();

            if ($refundRequest->isSubscriptionRefund()) {
                $customerSubscription = $refundRequest->customerSubscription;
                if ($customerSubscription) {
                    $customerSubscription->orders()
                        ->where('status', 'pending')
                        ->update(['status' => 'cancelled']);

                    $customerSubscription->update(['status' => 'cancelled']);
                }
            } elseif ($refundRequest->isDifferenceRefund()) {
                // Only the overpaid difference is paid back; the order and its invoice stay active.
            } else {
                // Full order refund: cancelOrder blocks when ERP status is completed (no ERP cancel push).
                if ($refundRequest->invoice_id) {
                    $this->invoiceService->markAsRefunded($refundRequest->invoice_id);
                }

                $cancelResult = $this->orderCancellationService->cancelOrder(
                    $refundRequest->order_id,
                    $refundRequest->reason,
                    true
                );

                if (!$cancelResult['success']) {
                    DB::rollBack();

                    return [
                        'success' => false,
                        'message' => $cancelResult['message'],
                    ];
                }
            }

            $refundRequest->update([
                'status' => RefundRequest::STATUS_APPROVED,
                'admin_notes' => $adminNotes ?? $refundRequest->admin_notes,
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            DB::commit();

            $this->notifyCustomerRefundStatus($refundRequest, RefundRequest::STATUS_APPROVED);

            return [
                'success' => true,
                'message' => match (true) {
                    $refundRequest->isSubscriptionRefund() => 'Subscription refund approved. Pending orders cancelled. Refund the amount manually.',
                    $refundRequest->isDifferenceRefund() && $editApplied => 'Refund of the order difference approved and the order edit was applied. Refund the amount manually.',
                    $refundRequest->isDifferenceRefund() => 'Refund of the order difference approved. Refund the amount manually.',
                    default => 'Refund approved and order cancelled. Refund the amount manually.',
                },
                'refund_request' => $refundRequest->fresh(['order', 'invoice', 'customer', 'customerSubscription']),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Reject refund request.
     * For order refunds: return order to pending.
     * For subscription refunds: restore subscription to active.
     */
    public function reject(int $refundRequestId, ?string $adminNotes = null): array
    {
        $refundRequest = RefundRequest::with(['order', 'customerSubscription'])->find($refundRequestId);
        if (!$refundRequest) {
            return ['success' => false, 'message' => 'Refund request not found'];
        }

        if ($refundRequest->status !== RefundRequest::STATUS_PENDING) {
            return ['success' => false, 'message' => 'Refund request is already processed'];
        }

        try {
            DB::beginTransaction();

            $refundRequest->update([
                'status' => RefundRequest::STATUS_REJECTED,
                'admin_notes' => $adminNotes ?? $refundRequest->admin_notes,
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            if ($refundRequest->isSubscriptionRefund()) {
                $customerSubscription = $refundRequest->customerSubscription;
                if ($customerSubscription && $customerSubscription->status === 'pending_cancellation') {
                    $customerSubscription->update(['status' => 'active']);
                }
            } elseif ($refundRequest->isDifferenceRefund()) {
                // Rejected: the held-back edit is dropped and the order stays exactly as it was.
                if ($refundRequest->order_pending_edit_id) {
                    OrderPendingEdit::query()
                        ->whereKey($refundRequest->order_pending_edit_id)
                        ->where('status', OrderPendingEdit::STATUS_AWAITING_REFUND)
                        ->update([
                            'status' => OrderPendingEdit::STATUS_CANCELLED,
                            'failure_reason' => 'Refund request rejected.',
                        ]);
                }
            } else {
                $order = $refundRequest->order;
                if ($order && $order->status === 'refund') {
                    $this->orderRepository->update($order->id, ['status' => 'pending']);
                }
            }

            DB::commit();

            $this->notifyCustomerRefundStatus($refundRequest, RefundRequest::STATUS_REJECTED);

            return [
                'success' => true,
                'message' => match (true) {
                    $refundRequest->isSubscriptionRefund() => 'Subscription refund request rejected. Subscription remains active.',
                    $refundRequest->isDifferenceRefund() => 'Refund request for the order difference rejected. The order is unchanged.',
                    default => 'Refund request rejected. Order returned to pending.',
                },
                'refund_request' => $refundRequest->fresh(['order', 'invoice', 'customer', 'customerSubscription']),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    protected function notifySubscriptionRefundRequestCreated(RefundRequest $refundRequest): void
    {
        try {
            sendNotification(
                null,
                null,
                'Subscription Refund Request Created',
                "Refund request #{$refundRequest->id} was created for customer subscription #{$refundRequest->customer_subscription_id}. Amount: {$refundRequest->amount}",
                'payment',
                [
                    'refund_request_id' => $refundRequest->id,
                    'customer_subscription_id' => $refundRequest->customer_subscription_id,
                    'amount' => $refundRequest->amount,
                ],
                'تم إنشاء طلب استرجاع اشتراك',
                "تم إنشاء طلب استرجاع رقم {$refundRequest->id} للاشتراك رقم {$refundRequest->customer_subscription_id}."
            );
        } catch (\Exception $e) {
            Log::warning('Failed to dispatch subscription refund request created notification', [
                'refund_request_id' => $refundRequest->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function notifyRefundRequestCreated(RefundRequest $refundRequest): void
    {
        try {
            sendNotification(
                null,
                null,
                'Refund Request Created',
                "Refund request #{$refundRequest->id} was created for order {$refundRequest->order?->order_number}.",
                'payment',
                [
                    'refund_request_id' => $refundRequest->id,
                    'order_id' => $refundRequest->order_id,
                    'invoice_id' => $refundRequest->invoice_id,
                ],
                'تم إنشاء طلب استرجاع',
                "تم إنشاء طلب استرجاع رقم {$refundRequest->id} للطلب {$refundRequest->order?->order_number}."
            );
        } catch (\Exception $e) {
            Log::warning('Failed to dispatch refund request created notification', [
                'refund_request_id' => $refundRequest->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify customer when refund request status changes.
     */
    protected function notifyCustomerRefundStatus(RefundRequest $refundRequest, string $status): void
    {
        try {
            $refundRequest->loadMissing(['order', 'customer', 'customerSubscription']);

            $customerId = $refundRequest->customer_id ?: $refundRequest->order?->customer_id;
            if (!$customerId) {
                Log::warning('Refund status notification skipped: customer ID missing', [
                    'refund_request_id' => $refundRequest->id,
                    'status' => $status,
                ]);
                return;
            }

            $isApproved = $status === RefundRequest::STATUS_APPROVED;
            $isSubscription = $refundRequest->isSubscriptionRefund();
            $reference = $isSubscription
                ? ('subscription #' . $refundRequest->customer_subscription_id)
                : ('order ' . ($refundRequest->order?->order_number ?? ''));

            sendNotification(
                null,
                $customerId,
                $isApproved ? 'Refund Approved' : 'Refund Rejected',
                $isApproved
                    ? "Your refund request for {$reference} has been approved."
                    : "Your refund request for {$reference} has been rejected.",
                'payment',
                [
                    'refund_request_id' => $refundRequest->id,
                    'order_id' => $refundRequest->order_id,
                    'invoice_id' => $refundRequest->invoice_id,
                    'customer_subscription_id' => $refundRequest->customer_subscription_id,
                    'amount' => $refundRequest->amount,
                    'status' => $status,
                ],
                $isApproved ? 'تمت الموافقة على الاسترجاع' : 'تم رفض طلب الاسترجاع',
                $isApproved
                    ? "تمت الموافقة على طلب الاسترجاع."
                    : "تم رفض طلب الاسترجاع."
            );
        } catch (\Exception $e) {
            Log::warning('Failed to dispatch refund status notification', [
                'refund_request_id' => $refundRequest->id,
                'status' => $status,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
