<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Order;
use App\Services\Orders\OrderInvoicePdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

trait DownloadsOrderInvoice
{
    protected function downloadCompletedOrderInvoice(Order $order): Response|JsonResponse
    {
        $invoicePdf = app(OrderInvoicePdfService::class);
        $message = $invoicePdf->unavailableMessage($order);

        if ($message !== null) {
            return $this->errorResponse($message, 422);
        }

        return $invoicePdf->download($order);
    }
}
