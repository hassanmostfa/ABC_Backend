<?php

namespace App\Services\Orders;

use App\Models\OrderPendingEdit;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Services\Payment\OttuService;

class OrderPendingEditService
{
    public function __construct(
        protected OttuService $ottuService,
    ) {}

    public function findOpen(int $orderId): ?OrderPendingEdit
    {
        return OrderPendingEdit::query()
            ->where('order_id', $orderId)
            ->whereIn('status', OrderPendingEdit::OPEN_STATUSES)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Edit that is collecting (or just received) its payment link payment.
     */
    public function findAwaitingPayment(int $orderId): ?OrderPendingEdit
    {
        return OrderPendingEdit::query()
            ->where('order_id', $orderId)
            ->whereIn('status', OrderPendingEdit::PAYMENT_STATUSES)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Cancel the order's open pending edits and their unpaid Ottu sessions.
     * A paid-but-unapplied edit keeps its payment on the invoice; only the edit itself is dropped.
     *
     * @param  list<string>  $statuses
     * @return list<int> cancelled pending edit ids
     * @throws \Exception when a payment link cannot be cancelled (it may still be payable)
     */
    public function cancelOpen(int $orderId, string $reason, array $statuses = OrderPendingEdit::OPEN_STATUSES): array
    {
        $edits = OrderPendingEdit::query()
            ->where('order_id', $orderId)
            ->whereIn('status', $statuses)
            ->lockForUpdate()
            ->get();

        $cancelledIds = [];

        foreach ($edits as $edit) {
            $openPayments = Payment::query()
                ->where('order_pending_edit_id', $edit->id)
                ->where('gateway', 'ottu')
                ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_FAILED])
                ->get();

            foreach ($openPayments as $payment) {
                if ($payment->track_id) {
                    $result = $this->ottuService->cancelPaymentSession((string) $payment->track_id);
                    if (!$result['success']) {
                        throw new \Exception(
                            'Could not cancel the payment link of the pending edit: ' . ($result['error'] ?? 'unknown error')
                        );
                    }
                }

                $payment->update(['status' => Payment::STATUS_CANCELLED, 'paid_at' => null]);
            }

            // The edit will never apply, so the refund request that was waiting on it has nothing left to approve.
            RefundRequest::query()
                ->where('order_pending_edit_id', $edit->id)
                ->where('status', RefundRequest::STATUS_PENDING)
                ->update([
                    'status' => RefundRequest::STATUS_REJECTED,
                    'admin_notes' => $reason,
                ]);

            $edit->update([
                'status' => OrderPendingEdit::STATUS_CANCELLED,
                'failure_reason' => $reason,
            ]);

            $cancelledIds[] = $edit->id;
        }

        return $cancelledIds;
    }
}
