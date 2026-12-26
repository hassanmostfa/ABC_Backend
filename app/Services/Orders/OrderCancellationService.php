<?php

namespace App\Services\Orders;

use App\Jobs\DispatchErpOrderJob;
use App\Models\OrderPendingEdit;
use App\Models\PointsTransaction;
use App\Repositories\Orders\OrderRepositoryInterface;
use App\Repositories\Invoices\InvoiceRepositoryInterface;
use App\Services\ERP\ErpOrderService;
use App\Services\Payment\InvoiceService;
use App\Services\Wallet\WalletService;
use App\Services\Points\PointsService;
use App\Services\Points\PointsTransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderCancellationService
{
    public function __construct(
        protected OrderRepositoryInterface $orderRepository,
        protected InvoiceRepositoryInterface $invoiceRepository,
        protected InvoiceService $invoiceService,
        protected WalletService $walletService,
        protected PointsService $pointsService,
        protected PointsTransactionService $pointsTransactionService
    ) {}

    /**
     * Cancel an order.
     *
     * Paid online/wallet orders cannot be cancelled directly — move them to refund status first.
     * Cash on delivery orders can be cancelled even when the invoice is paid.
     * After a refund request is approved, call with $fromRefundApproval = true.
     * For cash recreate flows, call with $allowPaidCancel = true.
     *
     * @return array{success: bool, message: string}
     * @throws \Exception
     */
    public function cancelOrder(
        int $orderId,
        ?string $reason = null,
        bool $fromRefundApproval = false,
        bool $allowPaidCancel = false
    ): array
    {
        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found'];
        }

        if ($order->status === 'cancelled') {
            return ['success' => false, 'message' => 'Order is already cancelled'];
        }

        $completedOnErp = $this->rejectCancelIfCompletedOnErp($order);
        if ($completedOnErp !== null) {
            return $completedOnErp;
        }

        $invoice = $this->invoiceRepository->getByOrder($orderId);
        $isPaid = $invoice && $invoice->status === 'paid';
        $invoiceAlreadyRefunded = $invoice && $invoice->status === 'refunded';
        $isCashOnDelivery = $order->payment_method === 'cash';

        if ($isPaid && !$fromRefundApproval && !$allowPaidCancel && !$isCashOnDelivery) {
            return [
                'success' => false,
                'message' => 'Cannot cancel a paid order. Set status to refund instead.',
            ];
        }

        if ($order->status === 'refund' && !$fromRefundApproval) {
            return [
                'success' => false,
                'message' => 'Order has a pending refund. Approve or reject the refund request instead.',
            ];
        }

        try {
            app(OrderPendingEditService::class)->cancelOpen(
                $orderId,
                'Order cancelled.',
                OrderPendingEdit::CANCELLABLE_STATUSES
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to cancel pending edit while cancelling order', [
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);
        }

        try {
            DB::beginTransaction();

            // Restore redeemed order points on cancel and on approved full refund.
            $this->restoreRedeemedOrderPoints($order, $invoice, $fromRefundApproval);

            if ($fromRefundApproval) {
                // Invoice is marked refunded by RefundRequestService::approve.
                // The refund is paid manually, so the customer wallet is left unchanged.
                if ($invoice && !$invoiceAlreadyRefunded && $invoice->status !== 'cancelled') {
                    $this->invoiceService->markAsCancelled($invoice->id);
                }
            } elseif ($invoice) {
                // Unpaid invoice, cash on delivery, or paid cancel allowed (e.g. cash recreate): cancel invoice only
                $this->invoiceService->markAsCancelled($invoice->id);
            }

            $updateData = ['status' => 'cancelled'];
            if ($reason !== null && $reason !== '') {
                $updateData['cancellation_reason'] = $reason;
            }

            $this->orderRepository->update($orderId, $updateData);

            DB::commit();

            $order = $this->orderRepository->findById($orderId);

            // Recreate-cash / cancel: if the order was already on the device, EditOrder with OrderStatusID 13.
            if ($order && $order->is_sent_to_erp) {
                try {
                    DispatchErpOrderJob::dispatchAfterResponse($order->id);
                } catch (\Throwable $e) {
                    Log::warning('Failed to dispatch ERP cancel sync', [
                        'order_id' => $orderId,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            try {
                if ($order && $order->customer_id) {
                    sendNotification(
                        null,
                        $order->customer_id,
                        'Order Cancelled',
                        "Your order {$order->order_number} has been cancelled.",
                        'order',
                        ['order_id' => $order->id, 'order_number' => $order->order_number, 'status' => 'cancelled'],
                        'تم إلغاء الطلب',
                        "تم إلغاء طلبك رقم {$order->order_number}."
                    );
                }

                if ($order) {
                    sendNotification(
                        null,
                        null,
                        'Order Cancelled',
                        "Order {$order->order_number} was cancelled.",
                        'order',
                        ['order_id' => $order->id, 'order_number' => $order->order_number, 'status' => 'cancelled'],
                        'تم إلغاء الطلب',
                        "تم إلغاء الطلب رقم {$order->order_number}."
                    );
                }
            } catch (\Exception $e) {
                Log::warning('Failed to dispatch cancellation notifications', [
                    'order_id' => $orderId,
                    'message' => $e->getMessage(),
                ]);
            }

            return [
                'success' => true,
                'message' => 'Order cancelled successfully',
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Give back points used on this order, once, when the order is cancelled
     * or a full refund is approved.
     */
    protected function restoreRedeemedOrderPoints($order, $invoice, bool $fromRefundApproval): void
    {
        if (!$invoice || !$order->customer_id) {
            return;
        }

        $usedPoints = (int) ($invoice->used_points ?? 0);
        if ($usedPoints <= 0) {
            return;
        }

        $alreadyRestored = PointsTransaction::query()
            ->where('customer_id', $order->customer_id)
            ->where('type', PointsTransaction::TYPE_POINTS_REFUNDED)
            ->where('reference_type', \App\Models\Order::class)
            ->where('reference_id', $order->id)
            ->where('metadata->restored_on_order_close', true)
            ->exists();

        if ($alreadyRestored) {
            return;
        }

        $this->pointsService->refundPoints((int) $order->customer_id, $usedPoints);

        $reason = $fromRefundApproval
            ? "Refunded {$usedPoints} points after approved refund of order {$order->order_number}"
            : "Refunded {$usedPoints} points after cancelling order {$order->order_number}";

        $this->pointsTransactionService->recordPointsRefunded(
            (int) $order->customer_id,
            $usedPoints,
            (int) $order->id,
            (float) ($invoice->points_discount ?? 0),
            $reason,
            ['restored_on_order_close' => true]
        );
    }

    /**
     * If the device already shows the order as completed, block cancel/refund-cancel
     * and do not push EditOrder cancellation to ERP.
     *
     * @return array{success: bool, message: string}|null
     */
    protected function rejectCancelIfCompletedOnErp($order): ?array
    {
        if (!$order->is_sent_to_erp && empty($order->erp_invoice_no)) {
            return null;
        }

        try {
            $result = app(ErpOrderService::class)->getOrderStatus((string) $order->order_number);
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch ERP status before cancel', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        if (!($result['success'] ?? false)) {
            Log::warning('ERP status check failed before cancel', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'error' => $result['error'] ?? null,
            ]);

            return null;
        }

        if (($result['local_status'] ?? null) !== 'completed') {
            return null;
        }

        if ($order->status !== 'completed') {
            try {
                $this->orderRepository->update($order->id, ['status' => 'completed']);
            } catch (\Throwable $e) {
                Log::warning('Failed to sync local status to completed from ERP', [
                    'order_id' => $order->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'success' => false,
            'message' => 'This order is completed and cannot be updated.',
        ];
    }
}
