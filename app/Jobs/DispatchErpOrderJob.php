<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\ERP\ErpOrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DispatchErpOrderJob
{
    use Dispatchable, Queueable, SerializesModels;

    public function __construct(public int $orderId)
    {
    }

    public function handle(ErpOrderService $erpOrderService): void
    {
        $order = Order::find($this->orderId);
        if (!$order) {
            return;
        }

        $order->loadMissing(['items.variant', 'invoice', 'customer', 'charity']);

        try {
            // Recreate-cash and normal cancel: tell ERP the old order is cancelled (OrderStatusID 13).
            if ($order->status === 'cancelled') {
                $erpOrderService->dispatchAfterOrderCancelled($order);

                return;
            }

            if (in_array($order->payment_method, ['cash', 'wallet', 'credit'], true)) {
                $erpOrderService->dispatchAfterCashOrWalletOrderCreated($order);
                return;
            }

            if ($order->payment_method === 'online_link') {
                $erpOrderService->dispatchAfterOnlineInvoicePaid($order);
            }
        } catch (\Throwable $e) {
            Log::warning('DispatchErpOrderJob failed', [
                'order_id' => $this->orderId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
