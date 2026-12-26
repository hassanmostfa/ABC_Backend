<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Subscription;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionOrder;
use App\Http\Requests\Admin\StoreCustomerSubscriptionRequest;
use App\Http\Requests\Admin\SubscriptionRequest;
use App\Http\Resources\Admin\SubscriptionCheckoutResource;
use App\Http\Resources\Admin\SubscriptionResource;
use App\Http\Resources\Admin\CustomerSubscriptionResource;
use App\Http\Resources\Admin\SubscriptionOrderResource;
use App\Http\Resources\Admin\RefundRequestResource;
use App\Services\Payment\RefundRequestService;
use App\Services\Subscription\SubscriptionPurchaseService;
use App\Support\SubscriptionPricing;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

class SubscriptionController extends BaseApiController
{
    public function __construct(
        protected RefundRequestService $refundRequestService,
        protected SubscriptionPurchaseService $purchaseService
    ) {}

    /**
     * Display a listing of subscriptions with pagination and filters.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $request->merge([
                'category_id' => $this->normalizeOptionalId($request->input('category_id') ?? $request->input('category')),
                'subcategory_id' => $this->normalizeOptionalId($request->input('subcategory_id') ?? $request->input('subcategory')),
                'product_packaging_id' => $this->normalizeOptionalId(
                    $request->input('product_packaging_id') ?? $request->input('packaging_id') ?? $request->input('packaging')
                ),
                'stock_status' => $request->input('stock_status') ?? $request->input('stock'),
            ]);

            $request->validate([
                'offer_id' => 'nullable|integer|min:1',
                'period' => 'nullable|in:3,6,12',
                'is_active' => 'nullable|in:true,false,1,0',
                'search' => 'nullable|string|max:255',
                'category_id' => 'nullable|integer|min:1',
                'subcategory_id' => 'nullable|integer|min:1',
                'stock_status' => 'nullable|in:in_stock,out_of_stock',
                'product_packaging_id' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:100',
            ]);

            $perPage = $request->input('per_page', 15);
            $packagingId = $request->input('product_packaging_id');
            $categoryId = $request->input('category_id');
            $subcategoryId = $request->input('subcategory_id');
            $stockStatus = $request->input('stock_status');
            $isActive = $request->filled('is_active')
                ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
                : null;
            
            $query = Subscription::with([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity'
            ]);

            // Filter by offer_id
            if ($request->has('offer_id') && $request->offer_id) {
                $query->where('offer_id', $request->offer_id);
            }

            // Filter by period
            if ($request->has('period') && $request->period) {
                $query->where('period', $request->period);
            }

            // Filter by active status (accepts true/false/1/0)
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }

            // Search by offer title
            if ($request->has('search') && $request->search) {
                $search = $request->search;
                $query->whereHas('offer', function ($q) use ($search) {
                    $q->where('title_en', 'LIKE', "%{$search}%")
                      ->orWhere('title_ar', 'LIKE', "%{$search}%");
                });
            }

            // Filter by category (through offer condition products)
            if ($categoryId !== null && is_numeric($categoryId)) {
                $categoryId = (int) $categoryId;
                $query->whereHas('offer.conditions.product', function ($productQuery) use ($categoryId) {
                    $productQuery->where('category_id', $categoryId);
                });
            }

            // Filter by subcategory (through offer condition products)
            if ($subcategoryId !== null && is_numeric($subcategoryId)) {
                $subcategoryId = (int) $subcategoryId;
                $query->whereHas('offer.conditions.product', function ($productQuery) use ($subcategoryId) {
                    $productQuery->where('subcategory_id', $subcategoryId);
                });
            }

            // Filter by stock availability of related offer line items
            if (in_array($stockStatus, ['in_stock', 'out_of_stock'], true)) {
                $query->whereHas('offer', function ($offerQuery) use ($stockStatus) {
                    $offerQuery->stockStatus($stockStatus);
                });
            }

            // Filter by product_packaging_id (through offer condition variants)
            if ($packagingId !== null && is_numeric($packagingId)) {
                $packagingId = (int) $packagingId;
                $query->whereHas('offer.conditions.productVariant', function ($variantQuery) use ($packagingId) {
                    $variantQuery->where('product_packaging_id', $packagingId);
                });
            }

            $sorted = $query->get()
                ->sortBy(fn (Subscription $subscription) => (int) $subscription->id)
                ->sortBy(fn (Subscription $subscription) => (int) $subscription->period)
                ->sortBy(fn (Subscription $subscription) => (int) round(
                    SubscriptionPricing::forPlan($subscription)['total_after_price'] * 1000
                ))
                ->values();

            $page = LengthAwarePaginator::resolveCurrentPage();
            $subscriptions = new LengthAwarePaginator(
                $sorted->forPage($page, $perPage)->values(),
                $sorted->count(),
                $perPage,
                $page,
                [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                    'query' => $request->query(),
                ]
            );

            $transformedSubscriptions = SubscriptionResource::collection($subscriptions->items());

            $response = [
                'success' => true,
                'message' => 'Subscriptions retrieved successfully',
                'data' => $transformedSubscriptions,
                'pagination' => [
                    'current_page' => $subscriptions->currentPage(),
                    'last_page' => $subscriptions->lastPage(),
                    'per_page' => $subscriptions->perPage(),
                    'total' => $subscriptions->total(),
                    'from' => $subscriptions->firstItem(),
                    'to' => $subscriptions->lastItem(),
                ]
            ];

            $filters = array_filter([
                'offer_id' => $request->input('offer_id'),
                'period' => $request->input('period'),
                'is_active' => $isActive,
                'search' => $request->input('search'),
                'category_id' => $categoryId,
                'subcategory_id' => $subcategoryId,
                'stock_status' => in_array($stockStatus, ['in_stock', 'out_of_stock'], true) ? $stockStatus : null,
                'product_packaging_id' => $packagingId,
            ], fn ($value) => $value !== null && $value !== '');

            if (!empty($filters)) {
                $response['filters'] = $filters;
            }

            return response()->json($response);
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving subscriptions: ' . $e->getMessage());
        }
    }

    /**
     * Store a newly created subscription in storage.
     */
    public function store(SubscriptionRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            
            $subscription = Subscription::create($validatedData);
            $subscription->load([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity'
            ]);

            logAdminActivity('created', 'Subscription', $subscription->id);

            return $this->createdResponse(
                new SubscriptionResource($subscription),
                'Subscription created successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to create subscription: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified subscription.
     */
    public function show(int $id): JsonResponse
    {
        try {
            $subscription = Subscription::with([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity'
            ])->find($id);

            if (!$subscription) {
                return $this->notFoundResponse('Subscription not found');
            }

            return $this->successResponse(
                new SubscriptionResource($subscription),
                'Subscription retrieved successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving the subscription: ' . $e->getMessage());
        }
    }

    /**
     * Update the specified subscription in storage.
     */
    public function update(SubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $subscription = Subscription::find($id);

            if (!$subscription) {
                return $this->notFoundResponse('Subscription not found');
            }

            $validatedData = $request->validated();
            $subscription->update($validatedData);
            $subscription->load([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity'
            ]);

            logAdminActivity('updated', 'Subscription', $subscription->id);

            return $this->updatedResponse(
                new SubscriptionResource($subscription),
                'Subscription updated successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to update subscription: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified subscription from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $subscription = Subscription::find($id);

            if (!$subscription) {
                return $this->notFoundResponse('Subscription not found');
            }

            $subscription->delete();

            logAdminActivity('deleted', 'Subscription', $id);

            return $this->deletedResponse('Subscription deleted successfully');
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to delete subscription: ' . $e->getMessage());
        }
    }

    /**
     * Toggle the is_active status of the specified subscription.
     */
    public function toggleActive(int $id): JsonResponse
    {
        try {
            $subscription = Subscription::with([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity'
            ])->find($id);

            if (!$subscription) {
                return $this->notFoundResponse('Subscription not found');
            }

            // Toggle the is_active status
            $subscription->is_active = !$subscription->is_active;
            $subscription->save();

            logAdminActivity('toggled_active', 'Subscription', $subscription->id, [
                'is_active' => $subscription->is_active
            ]);

            return $this->successResponse(
                new SubscriptionResource($subscription),
                'Subscription status updated successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to toggle subscription status: ' . $e->getMessage());
        }
    }

    /**
     * Get available subscription periods.
     */
    public function periods(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Available subscription periods retrieved successfully',
            'data' => [
                ['value' => '3', 'label_en' => '3 Months', 'label_ar' => '3 أشهر'],
                ['value' => '6', 'label_en' => '6 Months', 'label_ar' => '6 أشهر'],
                ['value' => '12', 'label_en' => '12 Months', 'label_ar' => '12 شهر'],
            ]
        ]);
    }

    /**
     * Create a customer subscription from the admin dashboard (call center).
     */
    public function storeCustomerSubscription(StoreCustomerSubscriptionRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $customer = Customer::findOrFail($validated['customer_id']);

            $validated['source'] = 'call_center';

            $admin = $request->user();
            if ($admin instanceof Admin) {
                $validated['acting_admin_id'] = $admin->id;
            }

            $result = $this->purchaseService->purchase($customer, $validated);

            if (empty($result['is_checkout'])) {
                $customerSubscription = $result['customer_subscription']->load([
                    'customer',
                    'subscription.offer.conditions.product',
                    'subscription.offer.conditions.productVariant',
                    'subscription.offer.rewards.product',
                    'subscription.offer.rewards.productVariant',
                    'invoice.payments',
                    'orders' => fn ($q) => $q->orderBy('order_sequence'),
                    'orders.items.product',
                    'orders.items.productVariant',
                    'refundRequests' => fn ($q) => $q->orderBy('created_at', 'desc'),
                ])->loadCount([
                    'orders as completed_orders_count' => fn ($q) => $q->where('status', 'delivered'),
                    'orders as pending_orders_count' => fn ($q) => $q->where('status', 'pending'),
                    'orders as cancelled_orders_count' => fn ($q) => $q->where('status', 'cancelled'),
                ]);

                logAdminActivity('created', 'CustomerSubscription', $customerSubscription->id, [
                    'customer_id' => $customer->id,
                    'subscription_id' => $customerSubscription->subscription_id,
                    'source' => 'call_center',
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Customer subscription created successfully.',
                    'data' => new CustomerSubscriptionResource($customerSubscription),
                    'payment_link' => null,
                    'is_checkout' => false,
                ], 201);
            }

            $checkout = $result['checkout'];
            logAdminActivity('created', 'SubscriptionCheckout', $checkout->id, [
                'customer_id' => $customer->id,
                'subscription_id' => $validated['subscription_id'],
                'source' => 'call_center',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Complete payment to create the customer subscription.',
                'data' => new SubscriptionCheckoutResource($checkout),
                'payment_link' => $result['payment_link'],
                'is_checkout' => true,
            ], 201);
        } catch (\Exception $e) {
            $code = (int) $e->getCode();
            if ($code >= 400 && $code < 500) {
                return $this->errorResponse($e->getMessage(), $code);
            }

            return $this->serverErrorResponse('Failed to create customer subscription: ' . $e->getMessage());
        }
    }

    /**
     * List all purchased customer subscriptions with filters.
     */
    public function customerSubscriptionsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending_payment,active,paused,cancelled,completed,pending_cancellation',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'subscription_id' => 'nullable|integer|exists:subscriptions,id',
            'source' => 'nullable|in:app,web,call_center',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            $query = CustomerSubscription::with([
                'customer',
                'subscription.offer.conditions.product',
                'subscription.offer.conditions.productVariant',
                'subscription.offer.rewards.product',
                'subscription.offer.rewards.productVariant',
                'invoice.payments',
            ])
                ->withCount([
                    'orders as completed_orders_count' => fn ($q) => $q->where('status', 'delivered'),
                    'orders as pending_orders_count' => fn ($q) => $q->where('status', 'pending'),
                    'orders as cancelled_orders_count' => fn ($q) => $q->where('status', 'cancelled'),
                ])
                ->orderBy('created_at', 'desc');

            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            if ($request->filled('customer_id')) {
                $query->where('customer_id', $request->input('customer_id'));
            }

            if ($request->filled('subscription_id')) {
                $query->where('subscription_id', $request->input('subscription_id'));
            }

            if ($request->filled('source')) {
                $query->where('source', $request->input('source'));
            }

            if ($request->filled('date_from')) {
                $query->whereDate('start_date', '>=', $request->input('date_from'));
            }

            if ($request->filled('date_to')) {
                $query->whereDate('start_date', '<=', $request->input('date_to'));
            }

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->whereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('phone', 'LIKE', "%{$search}%")
                            ->orWhere('email', 'LIKE', "%{$search}%")
                            ->orWhere('customer_code', 'LIKE', "%{$search}%");
                    })->orWhereHas('subscription.offer', function ($offerQuery) use ($search) {
                        $offerQuery->where('title_en', 'LIKE', "%{$search}%")
                            ->orWhere('title_ar', 'LIKE', "%{$search}%");
                    });
                });
            }

            $perPage = $request->input('per_page', 15);
            $subscriptions = $query->paginate($perPage);

            $response = [
                'success' => true,
                'message' => 'Customer subscriptions retrieved successfully',
                'data' => CustomerSubscriptionResource::collection($subscriptions->items()),
                'pagination' => [
                    'current_page' => $subscriptions->currentPage(),
                    'last_page' => $subscriptions->lastPage(),
                    'per_page' => $subscriptions->perPage(),
                    'total' => $subscriptions->total(),
                    'from' => $subscriptions->firstItem(),
                    'to' => $subscriptions->lastItem(),
                ],
            ];

            $filters = array_filter([
                'search' => $request->input('search'),
                'status' => $request->input('status'),
                'customer_id' => $request->input('customer_id'),
                'subscription_id' => $request->input('subscription_id'),
                'source' => $request->input('source'),
                'date_from' => $request->input('date_from'),
                'date_to' => $request->input('date_to'),
            ], fn ($value) => $value !== null && $value !== '');

            if (!empty($filters)) {
                $response['filters'] = $filters;
            }

            return response()->json($response);
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving customer subscriptions: ' . $e->getMessage());
        }
    }

    /**
     * Show a purchased customer subscription with orders and items.
     */
    public function customerSubscriptionShow(int $id): JsonResponse
    {
        try {
            $subscription = CustomerSubscription::with([
                'customer',
                'subscription.offer.conditions.product',
                'subscription.offer.conditions.productVariant',
                'subscription.offer.rewards.product',
                'subscription.offer.rewards.productVariant',
                'invoice.payments',
                'orders' => fn ($q) => $q->orderBy('order_sequence'),
                'orders.items.product',
                'orders.items.productVariant',
                'refundRequests' => fn ($q) => $q->orderBy('created_at', 'desc'),
            ])
                ->withCount([
                    'orders as completed_orders_count' => fn ($q) => $q->where('status', 'delivered'),
                    'orders as pending_orders_count' => fn ($q) => $q->where('status', 'pending'),
                    'orders as cancelled_orders_count' => fn ($q) => $q->where('status', 'cancelled'),
                ])
                ->find($id);

            if (!$subscription) {
                return $this->notFoundResponse('Customer subscription not found');
            }

            return $this->successResponse(
                new CustomerSubscriptionResource($subscription),
                'Customer subscription retrieved successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving the customer subscription: ' . $e->getMessage());
        }
    }

    /**
     * Cancel a customer's purchased subscription (admin only).
     * Creates a refund request for remaining pending orders cost.
     * Wallet is credited only after refund approval.
     */
    public function cancelCustomerSubscription(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        try {
            $result = $this->refundRequestService->requestForCustomerSubscription(
                $id,
                $request->input('reason')
            );

            if (!$result['success']) {
                return $this->errorResponse($result['message'], 400);
            }

            $customerSubscription = $result['customer_subscription']->load([
                'customer',
                'subscription.offer.conditions.product',
                'subscription.offer.conditions.productVariant',
                'subscription.offer.rewards.product',
                'subscription.offer.rewards.productVariant',
                'invoice.payments',
                'orders' => fn ($q) => $q->orderBy('order_sequence'),
                'orders.items.product',
                'orders.items.productVariant',
                'refundRequests' => fn ($q) => $q->orderBy('created_at', 'desc'),
            ])->loadCount([
                'orders as completed_orders_count' => fn ($q) => $q->where('status', 'delivered'),
                'orders as pending_orders_count' => fn ($q) => $q->where('status', 'pending'),
                'orders as cancelled_orders_count' => fn ($q) => $q->where('status', 'cancelled'),
            ]);

            logAdminActivity('requested cancellation refund', 'CustomerSubscription', $id);

            return $this->successResponse([
                'customer_subscription' => new CustomerSubscriptionResource($customerSubscription),
                'refund_request' => $result['refund_request']
                    ? new RefundRequestResource($result['refund_request'])
                    : null,
            ], $result['message']);
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to cancel customer subscription: ' . $e->getMessage());
        }
    }

    /**
     * List all subscription orders with filters.
     */
    public function subscriptionOrdersIndex(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,processing,shipped,delivered,cancelled,rejected',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_subscription_id' => 'nullable|integer|exists:customer_subscriptions,id',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            $query = SubscriptionOrder::with([
                'customer',
                'customerSubscription.subscription.offer.conditions.product',
                'customerSubscription.subscription.offer.conditions.productVariant',
                'customerSubscription.subscription.offer.rewards.product',
                'customerSubscription.subscription.offer.rewards.productVariant',
                'customerSubscription.invoice.payments',
                'items.product',
                'items.productVariant',
            ])->orderBy('created_at', 'desc');

            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            if ($request->filled('customer_id')) {
                $query->where('customer_id', $request->input('customer_id'));
            }

            if ($request->filled('customer_subscription_id')) {
                $query->where('customer_subscription_id', $request->input('customer_subscription_id'));
            }

            if ($request->filled('date_from')) {
                $query->whereDate('scheduled_delivery_date', '>=', $request->input('date_from'));
            }

            if ($request->filled('date_to')) {
                $query->whereDate('scheduled_delivery_date', '<=', $request->input('date_to'));
            }

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('order_number', 'LIKE', "%{$search}%")
                        ->orWhereHas('customer', function ($customerQuery) use ($search) {
                            $customerQuery->where('name', 'LIKE', "%{$search}%")
                                ->orWhere('phone', 'LIKE', "%{$search}%")
                                ->orWhere('email', 'LIKE', "%{$search}%")
                                ->orWhere('customer_code', 'LIKE', "%{$search}%");
                        });
                });
            }

            $perPage = $request->input('per_page', 15);
            $orders = $query->paginate($perPage);

            $response = [
                'success' => true,
                'message' => 'Subscription orders retrieved successfully',
                'data' => SubscriptionOrderResource::collection($orders->items()),
                'pagination' => [
                    'current_page' => $orders->currentPage(),
                    'last_page' => $orders->lastPage(),
                    'per_page' => $orders->perPage(),
                    'total' => $orders->total(),
                    'from' => $orders->firstItem(),
                    'to' => $orders->lastItem(),
                ],
            ];

            $filters = array_filter([
                'search' => $request->input('search'),
                'status' => $request->input('status'),
                'customer_id' => $request->input('customer_id'),
                'customer_subscription_id' => $request->input('customer_subscription_id'),
                'date_from' => $request->input('date_from'),
                'date_to' => $request->input('date_to'),
            ], fn ($value) => $value !== null && $value !== '');

            if (!empty($filters)) {
                $response['filters'] = $filters;
            }

            return response()->json($response);
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving subscription orders: ' . $e->getMessage());
        }
    }

    /**
     * Show a single subscription order with customer, subscription, items, and payment details.
     */
    public function subscriptionOrderShow(int $id): JsonResponse
    {
        try {
            $order = SubscriptionOrder::with([
                'customer',
                'customerSubscription.subscription.offer.conditions.product',
                'customerSubscription.subscription.offer.conditions.productVariant',
                'customerSubscription.subscription.offer.rewards.product',
                'customerSubscription.subscription.offer.rewards.productVariant',
                'customerSubscription.invoice.payments',
                'items.product',
                'items.productVariant',
            ])->find($id);

            if (!$order) {
                return $this->notFoundResponse('Subscription order not found');
            }

            return $this->successResponse(
                new SubscriptionOrderResource($order),
                'Subscription order retrieved successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving subscription order: ' . $e->getMessage());
        }
    }

    private function normalizeOptionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'null' || $value === 'undefined' || $value === 'all') {
            return null;
        }

        if (!is_numeric($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
