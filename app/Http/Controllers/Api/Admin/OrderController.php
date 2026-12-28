<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\PendingOnlineInvoiceException;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\Concerns\DownloadsOrderInvoice;
use App\Http\Controllers\Concerns\HandlesOrderCheckouts;    
use App\Http\Requests\Admin\BulkUpdateOrderStatusRequest;
use App\Http\Requests\Admin\CancelOrderRequest;
use App\Http\Requests\Admin\RecreateCashOrderRequest;
use App\Http\Requests\Admin\StoreOrderRequest;
use App\Http\Requests\Admin\UpdateOrderRequest;
use App\Http\Resources\Admin\OrderResource;
use App\Http\Resources\Admin\RefundRequestResource;
use App\Http\Resources\CheckoutAsOrderResource;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderCheckout;
use App\Repositories\Orders\OrderRepositoryInterface;
use App\Services\Orders\OrderCancellationService;
use App\Services\Orders\OrderService;
use App\Services\ERP\ErpOrderService;
use App\Services\Points\OrderPointsService;
use App\Services\Referral\ReferralRewardService;
use App\Services\Payment\RefundRequestService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class OrderController extends BaseApiController
{
    use DownloadsOrderInvoice;
    use HandlesOrderCheckouts;

    protected $orderRepository;
    protected $orderService;
    protected $orderCancellationService;
    protected RefundRequestService $refundRequestService;
    protected ErpOrderService $erpOrderService;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        OrderService $orderService,
        OrderCancellationService $orderCancellationService,
        RefundRequestService $refundRequestService,
        ErpOrderService $erpOrderService
    ) {
        $this->orderRepository = $orderRepository;
        $this->orderService = $orderService;
        $this->orderCancellationService = $orderCancellationService;
        $this->refundRequestService = $refundRequestService;
        $this->erpOrderService = $erpOrderService;
    }

    /**
     * Display a listing of the orders with pagination, search and filters.
     */
    public function index(Request $request): JsonResponse
    {
        // Validate filter parameters
        $request->validate([
            'search' => 'nullable|string|max:1000',
            'status' => 'nullable|in:pending,processing,completed,cancelled,refund,rejected',
            'payment_method' => 'nullable|in:cash,wallet,online_link,credit',
            'delivery_type' => 'nullable|in:pickup,delivery',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        // Prepare filters
        $filters = [
            'search' => $request->input('search'),
            'status' => $request->input('status'),
            'payment_method' => $request->input('payment_method'),
            'delivery_type' => $request->input('delivery_type'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
        ];

        // Remove empty filters
        $filters = array_filter($filters, function ($value) {
            return $value !== null && $value !== '';
        });

        $perPage = $request->input('per_page', 15);
        $orders = $this->orderRepository->getAllPaginated($filters, $perPage);

        // Transform orders using resource
        $transformedOrders = OrderResource::collection($orders->items());

        // Create a custom response with pagination and filters
        $response = [
            'success' => true,
            'message' => 'Orders retrieved successfully',
            'data' => $transformedOrders,
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
                'from' => $orders->firstItem(),
                'to' => $orders->lastItem(),
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Store a newly created order in storage.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        try {
            $orderData = $request->validated();
            $orderData['source'] = $orderData['source'] ?? 'call_center';

            $admin = $request->user();
            if ($admin instanceof Admin) {
                $orderData['acting_admin_id'] = $admin->id;
            }

            $result = $this->orderService->createOrder($orderData);

            if (!empty($result['is_checkout'])) {
                $checkout = $result['checkout'];
                $checkout->load('customer');
                logAdminActivity('created', 'OrderCheckout', $checkout->id);

                return $this->createdResponse(new CheckoutAsOrderResource($checkout), 'Order created successfully');
            }

            logAdminActivity('created', 'Order', $result['order']->id);

            if (isset($result['payment_link'])) {
                Log::info('Payment link found in result for order ' . $result['order']->id . ': ' . $result['payment_link']);
                $result['order']->payment_link = $result['payment_link'];
            } else {
                Log::info('Payment link NOT found in result for order ' . $result['order']->id . '. Result keys: ' . implode(', ', array_keys($result)));
            }

            return $this->createdResponse(new OrderResource($result['order']), 'Order created successfully');
        } catch (PendingOnlineInvoiceException $e) {
            return $this->pendingOnlineInvoiceResponse($e, $request, $e->getMessage());
        } catch (\Exception $e) {
            $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
            return $this->errorResponse($e->getMessage(), $code);
        }
    }

    /**
     * Cancel a cash-on-delivery order by order number and create a new order with the same creator.
     */
    public function recreateCash(RecreateCashOrderRequest $request): JsonResponse
    {
        try {
            $orderData = $request->validated();
            $orderNumber = $orderData['order_number'];
            $reason = $orderData['reason'] ?? null;
            unset($orderData['order_number'], $orderData['reason']);

            $result = $this->orderService->recreateCashOrder($orderNumber, $orderData, $reason);

            if (!$result['success']) {
                $code = in_array($result['message'], ['Order not found'], true) ? 404 : 400;
                return $this->errorResponse($result['message'], $code);
            }

            if (!empty($result['is_checkout'])) {
                $checkout = $result['checkout'];
                $checkout->load('customer');
                logAdminActivity('recreated cash order as checkout', 'OrderCheckout', $checkout->id, [
                    'cancelled_order_id' => $result['cancelled_order']?->id,
                    'cancelled_order_number' => $orderNumber,
                ]);

                return $this->createdResponse([
                    'cancelled_order' => $result['cancelled_order']
                        ? new OrderResource($result['cancelled_order'])
                        : null,
                    'order' => new CheckoutAsOrderResource($checkout),
                ], $result['message']);
            }

            logAdminActivity('recreated cash order', 'Order', $result['order']->id, [
                'cancelled_order_id' => $result['cancelled_order']?->id,
                'cancelled_order_number' => $orderNumber,
            ]);

            return $this->createdResponse([
                'cancelled_order' => $result['cancelled_order']
                    ? new OrderResource($result['cancelled_order'])
                    : null,
                'order' => new OrderResource($result['order']),
            ], $result['message']);
        } catch (PendingOnlineInvoiceException $e) {
            return $this->pendingOnlineInvoiceResponse($e, $request, $e->getMessage());
        } catch (\Exception $e) {
            $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
            return $this->errorResponse($e->getMessage(), $code);
        }
    }

    /**
     * Display the specified order.
     */
    public function show(int $id): JsonResponse
    {
        $entity = $this->checkoutResolver()->resolveCheckoutOrOrder($id);

        if (!$entity) {
            return $this->notFoundResponse('Order not found');
        }

        if ($entity instanceof OrderCheckout) {
            $entity->load(['customer']);

            return $this->resourceResponse(new CheckoutAsOrderResource($entity), 'Order retrieved successfully');
        }

        $entity->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy', 'pendingEdit']);

        return $this->resourceResponse(new OrderResource($entity), 'Order retrieved successfully');
    }

    /**
     * Download the order invoice and line items as a PDF.
     */
    public function downloadInvoice(int $id): Response|JsonResponse
    {
        $order = $this->orderRepository->findById($id);

        if (!$order) {
            return $this->notFoundResponse('Order not found');
        }

        return $this->downloadCompletedOrderInvoice($order);
    }

    /**
     * Drop an edit that is still waiting for the customer payment; the order stays unchanged.
     */
    public function cancelPendingEdit(int $id): JsonResponse
    {
        $result = $this->orderService->cancelPendingEdit($id);

        if (!$result['success']) {
            $code = $result['message'] === 'Order not found.' ? 404 : 400;
            return $this->errorResponse($result['message'], $code);
        }

        logAdminActivity('cancelled pending edit', 'Order', $id);

        return $this->successResponse([
            'order' => new OrderResource($result['order']),
        ], $result['message']);
    }

    /**
     * Update the specified order in storage.
     */
    public function update(UpdateOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orderRepository->findById($id);

        if (!$order) {
            return $this->notFoundResponse('Order not found');
        }

        $newStatus = $request->input('status');
        if ($newStatus === 'cancelled' && $order->status !== 'cancelled') {
            try {
                $result = $this->orderCancellationService->cancelOrder($id, $request->input('reason'));

                if (!$result['success']) {
                    return $this->errorResponse($result['message'], 400);
                }

                logAdminActivity('cancelled', 'Order', $id);

                $response = [
                    'order' => new OrderResource($this->orderRepository->findById($id)),
                ];

                if (isset($result['refund_request']) && $result['refund_request']) {
                    $response['refund_request'] = new RefundRequestResource($result['refund_request']);
                }

                return $this->updatedResponse($response, $result['message']);
            } catch (\Exception $e) {
                $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
                return $this->errorResponse($e->getMessage(), $code);
            }
        }

        if ($newStatus === 'refund' && $order->status !== 'refund') {
            try {
                $result = $this->refundRequestService->requestForPaidOrder($id, $request->input('reason'));

                if (!$result['success']) {
                    return $this->errorResponse($result['message'], 400);
                }

                logAdminActivity('requested refund', 'Order', $id);

                $response = [
                    'order' => new OrderResource($result['order']),
                ];

                if (!empty($result['refund_request'])) {
                    $response['refund_request'] = new RefundRequestResource($result['refund_request']);
                }

                return $this->updatedResponse($response, $result['message']);
            } catch (\Exception $e) {
                $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
                return $this->errorResponse($e->getMessage(), $code);
            }
        }

        try {
            $result = $this->orderService->updateOrder($id, $request->validated());

            $adjustment = $result['payment_adjustment'] ?? null;
            $editPendingPayment = (bool) ($adjustment['edit_pending_payment'] ?? false);
            $editPending = (bool) ($adjustment['edit_pending'] ?? false);

            logAdminActivity(
                match (true) {
                    $editPendingPayment => 'requested edit pending payment',
                    $editPending => 'requested edit pending refund decision',
                    default => 'updated',
                },
                'Order',
                $id,
                $editPending ? ['pending_edit_id' => $adjustment['pending_edit_id'] ?? null] : []
            );

            return response()->json([
                'success' => true,
                'message' => match (true) {
                    $editPendingPayment => 'Order edit is waiting for the customer payment',
                    $editPending => 'Order edit is waiting for the refund decision',
                    default => 'Order updated successfully',
                },
                'data' => new OrderResource($result['order']),
                // Tells the dashboard what to do next: ask about a refund, or show the new payment link.
                'payment_adjustment' => $adjustment,
            ], 200);
        } catch (\Exception $e) {
            $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
            return $this->errorResponse($e->getMessage(), $code);
        }
    }

    /**
     * After editing an online order to a lower total: either send a refund request for the
     * difference to Finance (create_refund_request = true) or return it to the customer wallet.
     */
    public function refundDifference(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'create_refund_request' => 'required|boolean',
            'reason' => 'nullable|string|max:1000',
        ]);

        try {
            $createRefundRequest = $request->boolean('create_refund_request');
            $result = $this->refundRequestService->resolveOrderEditOverpayment(
                $id,
                $createRefundRequest,
                $validated['reason'] ?? null
            );

            if (!$result['success']) {
                $code = $result['message'] === 'Order not found' ? 404 : 400;
                return $this->errorResponse($result['message'], $code);
            }

            logAdminActivity(
                $createRefundRequest ? 'requested refund for order difference' : 'returned order difference to wallet',
                'Order',
                $id
            );

            return $this->updatedResponse([
                'order' => new OrderResource($result['order']),
                'refund_request' => new RefundRequestResource($result['refund_request']),
                'amount' => $result['amount'],
                'refunded_to' => $createRefundRequest ? 'finance' : 'wallet',
            ], $result['message']);
        } catch (\Exception $e) {
            $code = is_numeric($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 500;
            return $this->errorResponse($e->getMessage(), $code);
        }
    }

    /**
     * Cancel the specified order.
     */
    public function cancel(CancelOrderRequest $request, int $id): JsonResponse
    {
        $reason = $request->validated('reason');

        $checkout = $this->checkoutResolver()->findCheckout($id);
        if ($checkout && !$checkout->order_id) {
            try {
                $result = $this->checkoutResolver()->cancel($id, $reason);
                if (!$result['success']) {
                    return $this->errorResponse($result['message'], 400);
                }

                logAdminActivity('cancelled', 'OrderCheckout', $id);

                return $this->successResponse([
                    'success' => true,
                    'message' => $result['message'],
                    'order' => new CheckoutAsOrderResource($result['checkout']),
                ], $result['message']);
            } catch (\Exception $e) {
                return $this->errorResponse($e->getMessage(), 500);
            }
        }

        $order = $this->orderRepository->findById($id);

        if (!$order) {
            return $this->notFoundResponse('Order not found');
        }

        try {
            $result = $this->orderCancellationService->cancelOrder($id, $reason);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], 400);
            }

            logAdminActivity('cancelled', 'Order', $id);

            $response = [
                'success' => true,
                'message' => $result['message'],
                'order' => new OrderResource($this->orderRepository->findById($id)),
            ];
            if (isset($result['refund_request'])) {
                $response['refund_request'] = new RefundRequestResource($result['refund_request']);
            }
            return $this->successResponse($response, $result['message']);
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }

    /**
     * Remove the specified order from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $deleted = $this->orderRepository->delete($id);

        if (!$deleted) {
            return $this->notFoundResponse('Order not found');
        }

        // Log activity
        logAdminActivity('deleted', 'Order', $id);

        return $this->deletedResponse('Order deleted successfully');
    }

    /**
     * Regenerate payment link for an order (online_link payment method only).
     */
    public function regeneratePaymentLink(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'src' => 'nullable|string|in:knet,cc,apple_pay',
        ]);

        $result = $this->orderService->regeneratePaymentLink($id, $validated['src'] ?? null);

        if (!$result['success']) {
            $code = in_array($result['message'], ['Order not found.'], true) ? 404 : 400;
            return $this->errorResponse($result['message'], $code);
        }

        logAdminActivity('regenerated payment link', 'Order', $id);

        return $this->successResponse([
            'payment_link' => $result['payment_link'],
        ], $result['message']);
    }

    /**
     * Poll Ottu and apply payment when webhook cannot reach this server (e.g. local dev).
     * Set require_gateway_status to false to record the payment even when Ottu reports cancelled or cannot be reached.
     */
    public function syncPayment(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'nullable|string|max:128',
            'require_gateway_status' => 'sometimes|boolean',
        ]);

        $requireGatewayStatus = $request->boolean('require_gateway_status', true);

        $result = $this->orderService->syncOttuPaymentStatus(
            $id,
            $validated['session_id'] ?? null,
            $requireGatewayStatus
        );

        if (!$result['success']) {
            $code = in_array($result['message'], ['Order not found.'], true) ? 404 : 400;

            return $this->errorResponse($result['message'], $code, $result);
        }

        logAdminActivity('synced ottu payment', 'Order', $id);

        $order = $result['order'] ?? null;
        if (!$order instanceof Order) {
            $resolved = $this->checkoutResolver()->resolveCheckoutOrOrder($id);
            if ($resolved instanceof Order) {
                $order = $resolved;
            }
        }

        if ($order) {
            $order->load(['invoice', 'items.product', 'items.variant', 'customer', 'invoice.payments', 'invoice.refundRequests']);
        }

        return $this->successResponse([
            'order' => $order ? new OrderResource($order) : null,
            'invoice_status' => $result['invoice_status'] ?? null,
            'payment_status' => $result['payment_status'] ?? null,
            'gateway_status_required' => $result['gateway_status_required'] ?? $requireGatewayStatus,
            'gateway_status_ignored' => $result['gateway_status_ignored'] ?? false,
            'gateway_status_raw' => $result['gateway_status_raw'] ?? null,
        ], $result['message']);
    }

    /**
     * Resend an order to ERP when the initial automatic send failed.
     */
    public function resendToErp(int $id): JsonResponse
    {
        $result = $this->orderService->resendOrderToErp($id);

        if (!$result['success']) {
            $code = in_array($result['message'], ['Order not found.'], true) ? 404 : 400;

            if (array_key_exists('erp_response', $result)) {
                return $this->errorResponse(
                    $result['message'],
                    $result['erp_status'] ?? 502,
                    [
                        'erp_response' => $result['erp_response'],
                        'erp_status' => $result['erp_status'] ?? null,
                    ]
                );
            }

            return $this->errorResponse($result['message'], $code);
        }

        logAdminActivity('resent order to ERP', 'Order', $id);

        $order = $result['order'] ?? $this->orderRepository->findById($id);
        if ($order) {
            $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy']);
        }

        return $this->successResponse([
            'order' => $order ? new OrderResource($order) : null,
            'erp_response' => $result['erp_response'] ?? null,
            'erp_status' => $result['erp_status'] ?? null,
        ], $result['message']);
    }

    /**
     * Get order status from ERP (does not update local status).
     */
    public function getErpStatus(int $id): JsonResponse
    {
        $order = $this->orderRepository->findById($id);

        if (!$order) {
            return $this->notFoundResponse('Order not found');
        }

        $result = $this->erpOrderService->getOrderStatus($order->order_number);

        if (!$result['success']) {
            return $this->errorResponse(
                $result['error'] ?? 'Failed to fetch order status from ERP',
                $result['status'] ?? 502,
                [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'local_status' => $order->status,
                    'erp_status' => $result['erp_status'] ?? null,
                    'mapped_status' => $result['local_status'] ?? null,
                    'erp_response' => $result['body'] ?? null,
                ]
            );
        }

        return $this->successResponse([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'local_status' => $order->status,
            'erp_status' => $result['erp_status'],
            'mapped_status' => $result['local_status'],
            'erp_response' => $result['body'],
        ], 'ERP order status retrieved successfully');
    }

    /**
     * Fetch status from ERP and update the local order when it differs.
     */
    public function syncErpStatus(int $id): JsonResponse
    {
        $order = $this->orderRepository->findById($id);

        if (!$order) {
            return $this->notFoundResponse('Order not found');
        }

        $result = $this->erpOrderService->syncOrderStatusFromErp($order);

        if (!$result['success']) {
            return $this->errorResponse(
                $result['message'],
                $result['erp_http_status'] ?? 400,
                [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'previous_status' => $result['previous_status'] ?? $order->status,
                    'erp_status' => $result['erp_status'] ?? null,
                    'mapped_status' => $result['local_status'] ?? null,
                    'erp_response' => $result['erp_response'] ?? null,
                ]
            );
        }

        if ($result['updated']) {
            logAdminActivity('synced status from ERP', 'Order', $id, [
                'previous_status' => $result['previous_status'] ?? null,
                'erp_status' => $result['erp_status'] ?? null,
                'local_status' => $result['local_status'] ?? null,
            ]);
        }

        $fresh = $result['order'] ?? $this->orderRepository->findById($id);
        if ($fresh) {
            $fresh->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress', 'createdBy']);
        }

        return $this->successResponse([
            'updated' => $result['updated'],
            'previous_status' => $result['previous_status'] ?? null,
            'erp_status' => $result['erp_status'] ?? null,
            'mapped_status' => $result['local_status'] ?? null,
            'order' => $fresh ? new OrderResource($fresh) : null,
            'erp_response' => $result['erp_response'] ?? null,
        ], $result['message']);
    }

    /**
     * Sync ERP-sent regular and subscription orders from ERP.
     * Same as orders:sync-erp-status. Limited per run (default 50 each type).
     */
    public function syncAllErpStatuses(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:200',
        ]);

        $summary = $this->erpOrderService->syncPendingAndProcessingOrderStatuses(
            $validated['limit'] ?? null
        );

        logAdminActivity('bulk synced statuses from ERP', 'Order', null, [
            'checked' => $summary['checked'],
            'updated' => $summary['updated'],
            'unchanged' => $summary['unchanged'],
            'failed' => $summary['failed'],
            'limit' => $summary['limit'],
            'eligible_total' => $summary['eligible_total'],
            'orders_checked' => $summary['orders']['checked'] ?? 0,
            'subscription_orders_checked' => $summary['subscription_orders']['checked'] ?? 0,
        ]);

        return $this->successResponse([
            'checked' => $summary['checked'],
            'updated' => $summary['updated'],
            'unchanged' => $summary['unchanged'],
            'failed' => $summary['failed'],
            'limit' => $summary['limit'],
            'eligible_total' => $summary['eligible_total'],
            'orders' => $summary['orders'],
            'subscription_orders' => $summary['subscription_orders'],
            'results' => $summary['results'],
        ], 'ERP-sent orders synced from ERP');
    }

    /**
     * Switch cash-on-delivery order to online payment and return a new payment link.
     */
    public function switchToPaymentLink(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'src' => 'required|string|in:knet,cc,apple_pay',
        ]);

        $result = $this->orderService->switchCashOrderToOnlinePayment($id, $validated['src']);

        if (!$result['success']) {
            $code = in_array($result['message'], ['Order not found.'], true) ? 404 : 400;
            return $this->errorResponse($result['message'], $code);
        }

        $order = $result['order'];
        if ($order && isset($result['payment_link'])) {
            $order->payment_link = $result['payment_link'];
        }

        logAdminActivity('switched order to online payment link', 'Order', $id);

        return $this->successResponse([
            'order' => new OrderResource($order),
            'payment_link' => $result['payment_link'],
        ], $result['message']);
    }

    /**
     * Bulk update order statuses.
     */
    public function bulkUpdateStatus(BulkUpdateOrderStatusRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $orderIds = $validated['order_ids'];
        $status = $validated['status'];
        $reason = $validated['reason'] ?? null;

        $existingOrderIds = Order::query()
            ->whereIn('id', $orderIds)
            ->pluck('id')
            ->all();

        $notFoundOrderIds = array_values(array_diff($orderIds, $existingOrderIds));

        $skippedOrderIds = Order::query()
            ->whereIn('id', $existingOrderIds)
            ->whereIn('status', ['completed', 'cancelled', 'refund'])
            ->pluck('id')
            ->all();

        $updatableOrderIds = array_values(array_diff($existingOrderIds, $skippedOrderIds));

        $updatedCount = 0;
        $updatedOrderIds = [];
        $failedOrderIds = [];
        $refundRequestIds = [];

        if ($status === 'cancelled') {
            foreach ($updatableOrderIds as $orderId) {
                try {
                    $result = $this->orderCancellationService->cancelOrder($orderId, $reason);

                    if (!$result['success']) {
                        $failedOrderIds[] = $orderId;
                        continue;
                    }

                    $updatedCount++;
                    $updatedOrderIds[] = $orderId;

                    if (isset($result['refund_request']) && $result['refund_request']) {
                        $refundRequestIds[] = $result['refund_request']->id;
                    }
                } catch (\Exception $e) {
                    $failedOrderIds[] = $orderId;
                }
            }
        } elseif ($status === 'refund') {
            foreach ($updatableOrderIds as $orderId) {
                try {
                    $result = $this->refundRequestService->requestForPaidOrder($orderId, $reason);

                    if (!$result['success']) {
                        $failedOrderIds[] = $orderId;
                        continue;
                    }

                    $updatedCount++;
                    $updatedOrderIds[] = $orderId;

                    if (!empty($result['refund_request'])) {
                        $refundRequestIds[] = $result['refund_request']->id;
                    }
                } catch (\Exception $e) {
                    $failedOrderIds[] = $orderId;
                }
            }
        } elseif (!empty($updatableOrderIds)) {
            $updatedCount = Order::query()
                ->whereIn('id', $updatableOrderIds)
                ->update(['status' => $status]);
            $updatedOrderIds = $updatableOrderIds;

            if ($status === 'completed' && $updatedCount > 0) {
                $this->awardReferralPointsForOrders($updatedOrderIds);
                $this->awardOrderPointsForOrders($updatedOrderIds);
            }
        }

        logAdminActivity('bulk updated status', 'Order', null, [
            'requested_order_ids' => $orderIds,
            'status' => $status,
            'reason' => $reason,
            'updated_count' => $updatedCount,
            'updated_order_ids' => $updatedOrderIds,
            'skipped_order_ids' => $skippedOrderIds,
            'not_found_order_ids' => $notFoundOrderIds,
            'failed_order_ids' => $failedOrderIds,
            'refund_request_ids' => $refundRequestIds,
        ]);

        return $this->successResponse([
            'status' => $status,
            'requested_count' => count($orderIds),
            'updated_count' => $updatedCount,
            'updated_order_ids' => $updatedOrderIds,
            'skipped_count' => count($skippedOrderIds),
            'skipped_order_ids' => $skippedOrderIds,
            'not_found_count' => count($notFoundOrderIds),
            'not_found_order_ids' => $notFoundOrderIds,
            'failed_count' => count($failedOrderIds),
            'failed_order_ids' => $failedOrderIds,
            'refund_request_count' => count($refundRequestIds),
            'refund_request_ids' => $refundRequestIds,
        ], 'Orders status updated successfully');
    }

    /**
     * Bulk status updates skip model events, so check referral rewards explicitly.
     *
     * @param  array<int, int>  $orderIds
     */
    private function awardReferralPointsForOrders(array $orderIds): void
    {
        $customerIds = Order::query()
            ->whereIn('id', $orderIds)
            ->whereNotNull('customer_id')
            ->distinct()
            ->pluck('customer_id');

        $referralRewardService = app(ReferralRewardService::class);

        foreach ($customerIds as $customerId) {
            try {
                $referralRewardService->awardIfQualified((int) $customerId);
            } catch (\Throwable $e) {
                Log::warning('Failed to award referral points after bulk order completion', [
                    'customer_id' => $customerId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Bulk status updates skip model events, so award spend points explicitly.
     *
     * @param  array<int, int>  $orderIds
     */
    private function awardOrderPointsForOrders(array $orderIds): void
    {
        $orderPointsService = app(OrderPointsService::class);

        foreach ($orderIds as $orderId) {
            try {
                $orderPointsService->awardIfQualified((int) $orderId);
            } catch (\Throwable $e) {
                Log::warning('Failed to award order points after bulk order completion', [
                    'order_id' => $orderId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

}

