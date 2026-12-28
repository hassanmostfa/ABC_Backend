<?php

namespace App\Services\Orders;

use App\Repositories\Orders\OrderRepositoryInterface;
use App\Repositories\Invoices\InvoiceRepositoryInterface;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Models\Order;
use App\Models\Invoice;
use App\Models\Offer;
use App\Models\OrderCheckout;
use App\Models\OrderPendingEdit;
use App\Models\Payment;
use App\Models\SpecialOrder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Payment\OttuPaymentProcessor;
use App\Services\Payment\OttuService;
use App\Services\Payment\InvoiceService;
use App\Services\Wallet\WalletService;
use App\Services\Points\PointsService;
use App\Services\Points\PointsTransactionService;
use App\Services\ERP\ErpOrderService;
use App\Jobs\DispatchErpOrderJob;
use App\Jobs\SendOrderCreatedNotificationsJob;
use App\Jobs\SendPaymentLinkSmsJob;
use App\Support\DeviceId;
use App\Support\PaymentCreatorResolver;

class OrderService
{
    protected $orderRepository;
    protected $invoiceRepository;
    protected $orderItemService;
    protected $offerService;
    protected $invoiceService;
    protected $walletService;
    protected $pointsService;
    protected PointsTransactionService $pointsTransactionService;
    protected $customerRepository;
    protected $ottuService;
    protected $ottuPaymentProcessor;
    protected $couponService;
    protected OrderCancellationService $orderCancellationService;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        InvoiceRepositoryInterface $invoiceRepository,
        OrderItemService $orderItemService,
        OfferService $offerService,
        InvoiceService $invoiceService,
        WalletService $walletService,
        PointsService $pointsService,
        PointsTransactionService $pointsTransactionService,
        CustomerRepositoryInterface $customerRepository,
        OttuService $ottuService,
        OttuPaymentProcessor $ottuPaymentProcessor,
        CouponService $couponService,
        OrderCancellationService $orderCancellationService
    ) {
        $this->orderRepository = $orderRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->orderCancellationService = $orderCancellationService;
        $this->orderItemService = $orderItemService;
        $this->offerService = $offerService;
        $this->invoiceService = $invoiceService;
        $this->walletService = $walletService;
        $this->pointsService = $pointsService;
        $this->pointsTransactionService = $pointsTransactionService;
        $this->customerRepository = $customerRepository;
        $this->ottuService = $ottuService;
        $this->ottuPaymentProcessor = $ottuPaymentProcessor;
        $this->couponService = $couponService;
    }

    /**
     * Create a new order
     *
     * @param array $data
     * @return array
     * @throws \Exception
     */
    public function createOrder(array $data): array
    {
        $paymentMethod = $data['payment_method'] ?? null;

        if ($paymentMethod === 'online_link') {
            return app(OrderCheckoutService::class)->initiateCheckout($data);
        }

        $draft = $this->prepareOrderDraft($data);

        DB::beginTransaction();

        try {
            $order = $this->createOrderFromDraft($draft);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice', 'customerAddress']);

        if (in_array($order->payment_method, ['cash', 'wallet', 'credit'], true)) {
            DispatchErpOrderJob::dispatchAfterResponse($order->id);
        }

        $orderSource = $draft->source;
        if (
            $orderSource === 'call_center'
            && $order->customer_id
            && in_array($order->payment_method, ['cash', 'wallet', 'credit'], true)
        ) {
            SendOrderCreatedNotificationsJob::dispatch($order->id)->afterResponse();
        }

        return [
            'success' => true,
            'order' => $order,
        ];
    }

    /**
     * Validate and compute order data without persisting (no stock/points/coupon side effects).
     *
     * @throws \Exception
     */
    public function prepareOrderDraft(array $data): OrderDraft
    {
        $offersData = [];
        if (isset($data['offers']) && is_array($data['offers'])) {
            foreach ($data['offers'] as $offerData) {
                if (isset($offerData['offer_id'])) {
                    $offersData[] = [
                        'offer_id' => $offerData['offer_id'],
                        'quantity' => isset($offerData['quantity']) ? (int) $offerData['quantity'] : 1,
                    ];
                }
            }
        } elseif (isset($data['offer_ids']) && is_array($data['offer_ids'])) {
            foreach ($data['offer_ids'] as $offerId) {
                $offersData[] = [
                    'offer_id' => $offerId,
                    'quantity' => 1,
                ];
            }
        }

        $offersToProcess = [];
        $offersToAttach = [];

        foreach ($offersData as $offerData) {
            $offer = $this->offerService->validateOffer($offerData['offer_id'], $data['customer_id'] ?? null, $data['source'] ?? null);
            if ($offer) {
                $quantity = $offerData['quantity'];
                for ($i = 0; $i < $quantity; $i++) {
                    $offersToProcess[] = $offer;
                }
                $offersToAttach[$offer->id] = ['quantity' => $quantity];
            }
        }

        $items = $data['items'] ?? [];
        $totalAmount = 0;
        $orderItemsData = [];

        if (!empty($items)) {
            $result = $this->orderItemService->processItems($items);
            $orderItemsData = $result['orderItemsData'];
            $totalAmount = $result['totalAmount'];
        }

        $offerDiscount = 0.00;
        foreach ($offersToProcess as $offer) {
            $offerResult = $this->offerService->processOfferRewards($offer, $orderItemsData, $totalAmount);
            $orderItemsData = $offerResult['orderItemsData'];
            $totalAmount = $offerResult['totalAmount'];
            $offerDiscount += $offerResult['offerDiscount'];
        }

        $this->orderItemService->assertSufficientStock($orderItemsData);

        $couponResolution = $this->resolveCouponsDiscountForOrder($data, $totalAmount, $offerDiscount, $orderItemsData);
        $couponsDiscount = $couponResolution['coupons_discount'];
        $appliedCouponCode = $couponResolution['coupon_code'];
        $this->orderItemService->applyCouponDiscountToLines(
            $orderItemsData,
            $couponsDiscount,
            $totalAmount,
            $offerDiscount,
            $couponResolution['eligible_variant_ids']
        );

        $requestedPoints = $data['used_points'] ?? 0;
        $pointsResult = $this->pointsService->calculateDiscount(
            $requestedPoints,
            $totalAmount,
            $offerDiscount,
            $couponsDiscount,
            true
        );
        $usedPoints = $pointsResult['usedPoints'];
        $pointsDiscount = $pointsResult['pointsDiscount'];

        $finalAmountAfterAllDiscounts = $totalAmount - $offerDiscount - $couponsDiscount - $pointsDiscount;

        $deliveryType = $data['delivery_type'] ?? null;
        if (!$deliveryType && isset($data['customer_address_id']) && $data['customer_address_id']) {
            $deliveryType = 'delivery';
        } elseif (!$deliveryType) {
            $deliveryType = 'pickup';
        }

        $specialDiscount = $this->resolveSpecialDiscount(
            $data['special_final_price'] ?? null,
            $finalAmountAfterAllDiscounts,
            $orderItemsData,
            $deliveryType
        );
        $this->orderItemService->applySpecialDiscountToLines($orderItemsData, $specialDiscount);
        $this->orderItemService->applyLineTax($orderItemsData);

        $charityId = $data['charity_id'] ?? null;
        $customerId = $data['customer_id'] ?? null;

        // Minimums are judged on the order's real value; a special order's approved discount is a
        // deliberate concession and must not trip them.
        if ($charityId) {
            $minimumCharityOrder = (float) \App\Models\Setting::getValue('minimum_charity_order', 13);
            if ($finalAmountAfterAllDiscounts < $minimumCharityOrder) {
                throw new \Exception("Minimum charity order amount is {$minimumCharityOrder}. Current order amount after discounts is {$finalAmountAfterAllDiscounts}.");
            }
        } elseif ($customerId) {
            $minimumHomeOrder = (float) \App\Models\Setting::getValue('minimum_home_order', 5);
            if ($finalAmountAfterAllDiscounts < $minimumHomeOrder) {
                throw new \Exception("Minimum home order amount is {$minimumHomeOrder}. Current order amount after discounts is {$finalAmountAfterAllDiscounts}.");
            }
        }

        $invoiceAmounts = $this->invoiceService->calculateAmounts(
            $totalAmount,
            $offerDiscount,
            $couponsDiscount,
            $pointsDiscount,
            $deliveryType,
            $specialDiscount
        );
        $amountDue = $invoiceAmounts['amountDue'];

        $paymentMethod = $data['payment_method'] ?? null;
        $paymentGatewaySrc = $data['src'] ?? null;
        $isWalletPayment = ($paymentMethod === 'wallet');

        if ($isWalletPayment) {
            if (!$customerId) {
                throw new \Exception('Customer ID is required for wallet payment');
            }
            $this->walletService->validateBalance($customerId, $amountDue);
        }

        if ($paymentMethod === 'credit') {
            if (!$customerId) {
                throw new \Exception('Customer ID is required for credit payment');
            }
            $creditCustomer = $this->customerRepository->findById((int) $customerId);
            if (!$creditCustomer || !$creditCustomer->is_credit) {
                throw new \Exception('Credit payment is only available for credit customers.');
            }
        }

        $source = $data['source'] ?? 'call_center';
        $orderData = Arr::except($data, [
            'items',
            'source',
            'offer_ids',
            'offers',
            'src',
            'coupons_discount',
            'coupon_code',
            'device_id',
            'acting_admin_id',
            'created_by_id',
            'created_by_type',
            'order_number',
            'reason',
            'special_final_price',
        ]);

        if (isset($orderData['delivery_type']) && $orderData['delivery_type'] === 'delivery') {
            unset($orderData['delivery_type']);
        }

        $orderData['total_amount'] = $totalAmount;

        if (!isset($orderData['delivery_type']) || $orderData['delivery_type'] === null) {
            if (isset($data['customer_address_id']) && $data['customer_address_id']) {
                $orderData['delivery_type'] = 'delivery';
            } else {
                $orderData['delivery_type'] = 'pickup';
            }
        }

        if ($paymentMethod && in_array($paymentMethod, ['cash', 'wallet', 'online_link', 'credit'], true)) {
            $orderData['payment_method'] = $paymentMethod;
        }
        if ($paymentGatewaySrc !== null && $paymentGatewaySrc !== '') {
            $orderData['payment_gateway_src'] = $paymentGatewaySrc;
        }

        $explicitCreatorId = isset($data['created_by_id']) ? (int) $data['created_by_id'] : null;
        $explicitCreatorType = $data['created_by_type'] ?? null;
        if (
            $explicitCreatorId > 0
            && is_string($explicitCreatorType)
            && in_array($explicitCreatorType, [\App\Models\Admin::class, \App\Models\Customer::class], true)
        ) {
            $orderData['created_by_id'] = $explicitCreatorId;
            $orderData['created_by_type'] = $explicitCreatorType;
        } else {
            $actingAdminId = isset($data['acting_admin_id']) ? (int) $data['acting_admin_id'] : null;
            $creator = PaymentCreatorResolver::resolveForOrder(
                $customerId ? (int) $customerId : null,
                $source,
                $actingAdminId > 0 ? $actingAdminId : null
            );
            if ($creator['creator_id'] !== null && $creator['creator_type'] !== null) {
                $orderData['created_by_id'] = $creator['creator_id'];
                $orderData['created_by_type'] = $creator['creator_type'];
            }
        }

        if (array_key_exists('note', $orderData)) {
            $note = trim((string) $orderData['note']);
            $orderData['note'] = $note !== '' ? $note : null;
        }

        return new OrderDraft(
            requestData: $data,
            offersData: $offersData,
            offersToProcess: $offersToProcess,
            offersToAttach: $offersToAttach,
            orderItemsData: $orderItemsData,
            totalAmount: $totalAmount,
            offerDiscount: $offerDiscount,
            couponsDiscount: $couponsDiscount,
            appliedCouponCode: $appliedCouponCode,
            usedPoints: $usedPoints,
            pointsDiscount: $pointsDiscount,
            deliveryType: $deliveryType,
            invoiceAmounts: $invoiceAmounts,
            orderData: $orderData,
            source: $source,
            paymentMethod: $paymentMethod,
            paymentGatewaySrc: $paymentGatewaySrc,
            specialDiscount: $specialDiscount,
        );
    }

    /**
     * Back-solve the discount that lands the invoice exactly on a special order's agreed final price:
     * amountDue = (netAmount - specialDiscount) * (1 + taxRate) + deliveryFee.
     *
     * @param  array<int, array<string, mixed>>  $orderItemsData
     * @throws \Exception
     */
    protected function resolveSpecialDiscount(
        float|int|string|null $finalPrice,
        float $netAmountBeforeSpecial,
        array $orderItemsData,
        string $deliveryType
    ): float {
        if ($finalPrice === null || $finalPrice === '') {
            return 0.00;
        }

        $finalPrice = (float) $finalPrice;
        if ($finalPrice < 0) {
            throw new \Exception('Special order final price cannot be negative.');
        }

        $taxRate = (float) \App\Models\Setting::getValue('tax', 0.15);
        $deliveryFee = $deliveryType === 'delivery'
            ? (float) \App\Models\Setting::getValue('delivery_price', 0)
            : 0.00;

        if ($finalPrice < $deliveryFee) {
            throw new \Exception("Special order final price must at least cover the delivery fee of {$deliveryFee}.");
        }

        $targetNetAmount = ($finalPrice - $deliveryFee) / (1 + $taxRate);
        $specialDiscount = round($netAmountBeforeSpecial - $targetNetAmount, 3);

        if ($specialDiscount <= 0) {
            throw new \Exception('Special order final price must be lower than the normal order total.');
        }

        // Lines carry the discount for ERP, so it can never exceed what the lines can absorb.
        $lineNetSubtotal = 0.00;
        foreach ($orderItemsData as $row) {
            $lineNetSubtotal += max(0, (float) ($row['total_price'] ?? 0) - (float) ($row['discount'] ?? 0));
        }

        if ($specialDiscount > round(min($netAmountBeforeSpecial, $lineNetSubtotal), 3)) {
            throw new \Exception('Special order final price is too low for the items on this order.');
        }

        return $specialDiscount;
    }

    /**
     * Persist order, items, invoice, and side effects from a prepared draft.
     *
     * @throws \Exception
     */
    public function createOrderFromDraft(OrderDraft $draft, bool $markInvoicePaid = false, ?string $reservedOrderNumber = null): Order
    {
        $orderNumber = $reservedOrderNumber ?? $this->generateOrderNumber($draft->source);
        $orderData = $draft->orderData;
        $orderData['order_number'] = $orderNumber;

        $order = $this->orderRepository->create($orderData);

        if (!empty($draft->offersToAttach)) {
            $order->offers()->attach($draft->offersToAttach);
        }

        $this->orderItemService->createOrderItems($order->id, $draft->orderItemsData);

        if ($draft->usedPoints > 0 && $order->customer_id) {
            $this->pointsService->deductPoints($order->customer_id, $draft->usedPoints);
            $this->pointsTransactionService->recordPointsRedeemed(
                (int) $order->customer_id,
                (int) $draft->usedPoints,
                (int) $order->id,
                (float) $draft->pointsDiscount,
                "Redeemed {$draft->usedPoints} points on order {$order->order_number}"
            );
        }

        if ($draft->appliedCouponCode) {
            $deviceId = DeviceId::normalize($draft->requestData['device_id'] ?? null);
            $recorded = $this->couponService->incrementCouponUsage(
                $draft->appliedCouponCode,
                $deviceId,
                $order->customer_id ? (int) $order->customer_id : null,
                $order->id
            );
            if (!$recorded) {
                throw new \InvalidArgumentException('Invalid coupon code.');
            }
        }

        $invoiceAmounts = $draft->invoiceAmounts;
        $isWalletPayment = ($draft->paymentMethod === 'wallet');
        $shouldMarkInvoicePaid = $markInvoicePaid || in_array($draft->paymentMethod, ['wallet', 'cash', 'credit'], true);

        $this->invoiceService->createOrGetInvoice(
            $order->id,
            $order->order_number,
            $invoiceAmounts['amountDue'],
            $invoiceAmounts['taxAmount'],
            $invoiceAmounts['deliveryFee'],
            $draft->offerDiscount,
            $draft->couponsDiscount,
            $draft->usedPoints,
            $draft->pointsDiscount,
            $invoiceAmounts['totalDiscount'],
            $shouldMarkInvoicePaid,
            $draft->specialDiscount,
            $draft->appliedCouponCode
        );

        if ($isWalletPayment) {
            $this->walletService->deductBalance($order->customer_id, $draft->amountDue());
        }

        return $order;
    }

    /**
     * Update an existing order.
     *
     * Edits that need an extra online payment (cash switched to a payment link, or a paid online order
     * edited above what was paid) are not applied: they are parked as a pending edit with its own link
     * and replayed through here with $applyingEdit once that link is paid.
     *
     * @param int $id
     * @param array $data
     * @return array
     * @throws \Exception
     */
    public function updateOrder(int $id, array $data, ?OrderPendingEdit $applyingEdit = null): array
    {
        $requestedData = $data;

        DB::beginTransaction();

        try {
            $order = $this->orderRepository->findById($id);
            if (!$order) {
                DB::rollBack();
                throw new \Exception('Order not found');
            }

            $applyPaidDeferredEdit = $applyingEdit !== null;

            // Get current order state
            $currentOrder = $this->orderRepository->findById($id);
            $oldStatus = $currentOrder ? $currentOrder->status : null;
            $currentInvoice = $this->invoiceRepository->getByOrder($id);
            $oldUsedPoints = $currentInvoice ? $currentInvoice->used_points : 0;

            // If the device already has this order as pending/processing, keep that status on edit.
            $this->preserveErpPendingOrProcessingStatus($currentOrder, $data);

            $customerId = $data['customer_id'] ?? $currentOrder->customer_id;

            // Get payment method from root level
            $paymentMethod = $data['payment_method'] ?? null;
            // Normalize payment method to allowed values for orders table
            if ($paymentMethod === 'credit' && !$applyPaidDeferredEdit) {
                $resolvedCustomerId = (int) ($customerId ?? 0);
                $creditCustomer = $resolvedCustomerId > 0
                    ? $this->customerRepository->findById($resolvedCustomerId)
                    : null;
                if (!$creditCustomer || !$creditCustomer->is_credit) {
                    DB::rollBack();
                    throw new \Exception('Credit payment is only available for credit customers.');
                }
            }

            $paymentMethodForOrder = ($paymentMethod && in_array($paymentMethod, ['cash', 'wallet', 'online_link', 'credit'], true))
                ? $paymentMethod
                : null;
            
            // Update the order (excluding items, total_amount, offer_ids, and offers)
            $orderData = Arr::except($data, ['items', 'total_amount', 'used_points', 'offer_ids', 'offers', 'src', 'coupon_code', 'coupons_discount']);
            // Add payment_method to order data if it's a valid value
            if ($paymentMethodForOrder) {
                $orderData['payment_method'] = $paymentMethodForOrder;
            }
            // Gateway chosen by the agent for the extra payment link (online orders only).
            $requestedGatewaySrc = isset($data['src']) && $data['src'] !== '' ? (string) $data['src'] : null;
            if ($requestedGatewaySrc !== null) {
                $orderData['payment_gateway_src'] = $requestedGatewaySrc;
            }
            if (!empty($orderData)) {
                $order = $this->orderRepository->update($id, $orderData);
            } else {
                $order = $currentOrder;
            }

            // Check if order status changed to "completed" and add offer points
            $newStatus = $orderData['status'] ?? $oldStatus;
            if ($order && $oldStatus !== 'completed' && $newStatus === 'completed') {
                $order = $this->orderRepository->findById($id);
                $this->offerService->addOfferPointsToCustomer($order, $this->customerRepository);
            }

            // Sync offers first when provided so line rebuild uses the final offer set.
            $offersProvided = array_key_exists('offers', $data) || array_key_exists('offer_ids', $data);
            if ($offersProvided) {
                $offersToSync = $this->resolveOffersToSync($data, $customerId, $applyingEdit === null, $currentOrder->source);
                $order->offers()->sync($offersToSync);
                $order->unsetRelation('offers');
            }

            // Replace order lines when items and/or offers are sent: rebuild like create so offer
            // condition products are included in the total (not only reward lines).
            $recalculatedTotalAmount = null;
            $calculatedOfferDiscount = null;
            $itemsProvided = array_key_exists('items', $data);
            $cartUpdateRequested = $itemsProvided || $offersProvided;
            if ($cartUpdateRequested) {
                if ($itemsProvided) {
                    if (empty($data['items'])) {
                        $hasOffersInRequest = $this->requestIncludesOffers($data);
                        $hasOffersOnOrder = $order->offers()->exists();
                        if (!$hasOffersInRequest && !$hasOffersOnOrder) {
                            DB::rollBack();
                            throw new \Exception('Items are required when no offers are provided.');
                        }
                        $baseItems = [];
                    } else {
                        // The edit form sends every saved line. Offer lines are rebuilt below,
                        // so they must not be priced a second time as normal products.
                        $baseItems = $this->cartItemsExcludingOfferLines($data['items'], $order);
                    }
                } elseif ($offersProvided) {
                    // Cart edit sent offers but no items key: treat as no normal products (same as items: []).
                    $baseItems = [];
                }

                $this->orderItemService->clearOrderItems($id);

                $orderItemsData = [];
                $recalculatedTotalAmount = 0.0;
                if (!empty($baseItems)) {
                    $result = $this->orderItemService->processItems($baseItems, $applyPaidDeferredEdit);
                    $orderItemsData = $result['orderItemsData'];
                    $recalculatedTotalAmount = (float) $result['totalAmount'];
                }

                $calculatedOfferDiscount = 0.00;
                $offersToProcess = $order->offers()->get();
                foreach ($offersToProcess as $currentOffer) {
                    $quantity = max(1, (int) ($currentOffer->pivot->quantity ?? 1));
                    for ($i = 0; $i < $quantity; $i++) {
                        $offerResult = $this->offerService->processOfferRewards(
                            $currentOffer,
                            $orderItemsData,
                            $recalculatedTotalAmount,
                            $applyPaidDeferredEdit
                        );
                        $orderItemsData = $offerResult['orderItemsData'];
                        $recalculatedTotalAmount = (float) $offerResult['totalAmount'];
                        $calculatedOfferDiscount += (float) $offerResult['offerDiscount'];
                    }
                }

                if ($orderItemsData === [] && !$applyPaidDeferredEdit) {
                    DB::rollBack();
                    throw new \Exception('Order must include at least one product or offer.');
                }

                if (!$applyPaidDeferredEdit) {
                    $this->orderItemService->assertSufficientStock($orderItemsData);
                }
                $this->orderItemService->applyLineTax($orderItemsData);
                $this->orderItemService->createOrderItems($id, $orderItemsData);
                $this->orderRepository->update($id, ['total_amount' => $recalculatedTotalAmount]);
            }

            // Handle points discount update
            $pointsResult = $this->pointsService->handlePointsUpdate(
                $data,
                $order->customer_id,
                $oldUsedPoints,
                $recalculatedTotalAmount ?? $order->total_amount ?? 0,
                $calculatedOfferDiscount ?? ($currentInvoice ? ($currentInvoice->offer_discount ?? 0.00) : 0.00),
                $currentInvoice ? ($currentInvoice->points_discount ?? null) : null,
                $currentInvoice ? (float) ($currentInvoice->coupons_discount ?? 0.00) : 0.00
            );
            $usedPoints = $pointsResult['usedPoints'];
            $pointsDiscount = $pointsResult['pointsDiscount'];
            if ($order->customer_id && array_key_exists('used_points', $data) && (int) $usedPoints !== (int) $oldUsedPoints) {
                if ((int) $oldUsedPoints > 0) {
                    $this->pointsTransactionService->recordPointsRefunded(
                        (int) $order->customer_id,
                        (int) $oldUsedPoints,
                        (int) $id,
                        (float) ($currentInvoice->points_discount ?? 0),
                        "Refunded {$oldUsedPoints} points after editing order {$order->order_number}"
                    );
                }
                if ((int) $usedPoints > 0) {
                    $this->pointsTransactionService->recordPointsRedeemed(
                        (int) $order->customer_id,
                        (int) $usedPoints,
                        (int) $id,
                        (float) $pointsDiscount,
                        "Redeemed {$usedPoints} points on order {$order->order_number}"
                    );
                }
            }
            $offerDiscount = $calculatedOfferDiscount ?? ($currentInvoice ? ($currentInvoice->offer_discount ?? 0.00) : 0.00);
            $currentTotalAmount = $recalculatedTotalAmount ?? ($order->total_amount ?? 0);
            $couponResolution = $this->resolveCouponsDiscountForOrderUpdate(
                $id,
                $data,
                $order,
                $currentTotalAmount,
                $offerDiscount,
                $currentInvoice,
                $applyPaidDeferredEdit,
                $cartUpdateRequested
            );
            $couponsDiscount = $couponResolution['coupons_discount'];
            $appliedCouponCode = $couponResolution['coupon_code'];

            // Keep the resolved discount in the payload parked with a deferred edit, so applying
            // it after payment reuses this exact amount instead of the pre-edit invoice discount.
            $requestedData['coupons_discount'] = $couponsDiscount;
            $requestedData['coupon_code'] = $appliedCouponCode;

            // Same basis as create: minimums use the payable value after offer/coupon/points discounts.
            $finalAmountAfterAllDiscounts = max(
                0,
                (float) $currentTotalAmount - (float) $offerDiscount - (float) $couponsDiscount - (float) $pointsDiscount
            );
            $charityId = $data['charity_id'] ?? $order->charity_id;
            $customerId = $data['customer_id'] ?? $order->customer_id;

            if (!$applyPaidDeferredEdit) {
                if ($charityId) {
                    $minimumCharityOrder = (float) \App\Models\Setting::getValue('minimum_charity_order', 13);
                    if ($finalAmountAfterAllDiscounts < $minimumCharityOrder) {
                        DB::rollBack();
                        throw new \Exception("Minimum charity order amount is {$minimumCharityOrder}. Current order amount is {$finalAmountAfterAllDiscounts}.");
                    }
                } elseif ($customerId) {
                    $minimumHomeOrder = (float) \App\Models\Setting::getValue('minimum_home_order', 5);
                    if ($finalAmountAfterAllDiscounts < $minimumHomeOrder) {
                        DB::rollBack();
                        throw new \Exception("Minimum home order amount is {$minimumHomeOrder}. Current order amount is {$finalAmountAfterAllDiscounts}.");
                    }
                }
            }

            // Determine delivery type for invoice calculation
            $deliveryType = $data['delivery_type'] ?? $order->delivery_type ?? null;
            if (!$deliveryType && isset($data['customer_address_id']) && $data['customer_address_id']) {
                $deliveryType = 'delivery';
            } elseif (!$deliveryType) {
                $deliveryType = 'pickup';
            }

            // An approved special order keeps its granted discount across edits; re-processed items
            // come back with zeroed line discounts, so spread it over the lines again for ERP.
            $specialDiscount = (float) ($currentInvoice->special_discount ?? 0);
            if ($specialDiscount > 0 && $recalculatedTotalAmount !== null) {
                $this->orderItemService->reallocateSpecialDiscountForOrder($id, $specialDiscount);
            }

            // Cart rebuild recreates lines with offer discounts only; put the coupon back on the lines
            // so invoice totals, ERP, and the dashboard stay aligned.
            if ($cartUpdateRequested) {
                $this->orderItemService->reallocateCouponDiscountForOrder(
                    $id,
                    $couponsDiscount,
                    (float) $currentTotalAmount,
                    (float) $offerDiscount,
                    $couponResolution['eligible_variant_ids']
                );
            }

            // Calculate invoice amounts (includes delivery fee if delivery)
            $invoiceAmounts = $this->invoiceService->calculateAmounts(
                $currentTotalAmount,
                $offerDiscount,
                $couponsDiscount,
                $pointsDiscount,
                $deliveryType,
                $specialDiscount
            );
            $newAmountDue = $invoiceAmounts['amountDue'];

            // Get payment method from root level or existing order payment method
            $paymentMethod = $paymentMethodForOrder ?? $currentOrder->payment_method ?? null;
            $isWalletPayment = ($paymentMethod === 'wallet');
            
            // Get old payment method from order
            $oldOrderPaymentMethod = $currentOrder->payment_method ?? null;
            $oldPaymentMethod = $oldOrderPaymentMethod ?? null;
            
            // Check payment method changes
            $paymentMethodChangedToWallet = ($isWalletPayment && $oldPaymentMethod !== 'wallet');
            $paymentMethodChangedFromWallet = (!$isWalletPayment && $oldPaymentMethod === 'wallet');

            if ($applyingEdit === null) {
                $overpaidBeforeEdit = $this->resolveOverpaymentBeforeEdit(
                    $currentInvoice,
                    $oldPaymentMethod,
                    $paymentMethod,
                    $newAmountDue,
                    $order->customer_id
                );

                if ($overpaidBeforeEdit !== null) {
                    // Wallet or Finance refund is chosen first; the order is not touched until then.
                    DB::rollBack();

                    return $this->deferOrderEditUntilRefundDecision(
                        $id,
                        $requestedData,
                        $oldPaymentMethod,
                        (float) $currentInvoice->amount_due,
                        $newAmountDue,
                        $overpaidBeforeEdit
                    );
                }

                $amountToCollect = $this->resolveAmountToCollectBeforeEdit(
                    $currentInvoice,
                    $oldPaymentMethod,
                    $paymentMethod,
                    $newAmountDue,
                    $order->customer_id
                );

                if ($amountToCollect !== null) {
                    // Nothing of this edit is kept until the customer pays.
                    DB::rollBack();

                    return $this->deferOrderEditUntilPaid(
                        $id,
                        $requestedData,
                        $oldPaymentMethod,
                        (float) $currentInvoice->amount_due,
                        $newAmountDue,
                        $amountToCollect,
                        $requestedGatewaySrc
                    );
                }
            }

            // Handle wallet balance adjustments
            if ($order->customer_id && $currentInvoice) {
                $oldAmountDue = $currentInvoice->amount_due ?? 0;
                $wasPaidWithWallet = ($currentInvoice->status === 'paid' && $currentInvoice->paid_at && $oldPaymentMethod === 'wallet');
                
                if ($wasPaidWithWallet) {
                    // Invoice was already paid with wallet - calculate paid amount and compare with new price
                    if ($isWalletPayment) {
                        // Still wallet payment - always adjust balance (refund old, deduct new)
                        $this->walletService->adjustBalance(
                            $order->customer_id,
                            $oldAmountDue,
                            $newAmountDue
                        );
                    } else {
                        // Payment method changed from wallet - refund the old paid amount
                        $this->walletService->addBalance($order->customer_id, $oldAmountDue);
                        // Mark invoice as unpaid
                        $this->invoiceService->markAsUnpaid($currentInvoice->id);
                    }
                } elseif ($paymentMethodChangedToWallet) {
                    // Payment method changed to wallet - validate and deduct new amount
                    if (!$applyPaidDeferredEdit) {
                        $this->walletService->validateBalance($order->customer_id, $newAmountDue);
                    }
                    $this->walletService->deductBalance($order->customer_id, $newAmountDue);
                } elseif ($isWalletPayment && !$wasPaidWithWallet) {
                    // Already wallet payment but wasn't paid yet - validate and deduct
                    if (!$applyPaidDeferredEdit) {
                        $this->walletService->validateBalance($order->customer_id, $newAmountDue);
                    }
                    $this->walletService->deductBalance($order->customer_id, $newAmountDue);
                }
            }

            // Update invoice (mark as paid if wallet payment)
            if ($currentInvoice) {
                $this->invoiceService->updateInvoice(
                    $currentInvoice->id,
                    $invoiceAmounts['amountDue'],
                    $invoiceAmounts['taxAmount'],
                    $invoiceAmounts['deliveryFee'],
                    $offerDiscount,
                    $couponsDiscount,
                    $usedPoints,
                    $pointsDiscount,
                    $invoiceAmounts['totalDiscount'],
                    $isWalletPayment, // Pass isPaid flag
                    $specialDiscount,
                    $appliedCouponCode,
                    true
                );
            }

            // Online (payment link) orders: settle the difference between what was paid and the new total.
            // Done last so a failure still rolls the whole edit back.
            $paymentAdjustment = $this->emptyPaymentAdjustment($newAmountDue, $newAmountDue);

            if ($applyingEdit !== null) {
                $applyingEdit->update([
                    'status' => OrderPendingEdit::STATUS_APPLIED,
                    'applied_at' => now('Asia/Kuwait'),
                    'failure_reason' => null,
                ]);
            } else {
                // A link sent for an earlier edit no longer matches the order the agent is editing now.
                app(OrderPendingEditService::class)->cancelOpen($id, 'Replaced by a newer edit.');
            }

            if (
                $currentInvoice
                && $paymentMethod === 'online_link'
                && ($oldPaymentMethod === 'online_link' || $applyingEdit !== null)
                && $order->customer_id
            ) {
                $paymentAdjustment = $this->reconcileOnlinePaymentAfterEdit(
                    $id,
                    $currentInvoice->id,
                    (float) $currentInvoice->amount_due,
                    $newAmountDue,
                    $requestedGatewaySrc
                );
            }

            DB::commit();

            // Reload order with relationships
            $order = $this->orderRepository->findById($id);
            $order->load([
                'customer',
                'charity',
                'offers',
                'items.product',
                'items.variant',
                'invoice.payments',
                'invoice.refundRequests',
                'customerAddress',
                'pendingEdit',
            ]);

            if ($paymentAdjustment['type'] === 'payment_required') {
                $this->dispatchPaymentLinkSmsForOrder($id);
            }

            $this->dispatchErpAfterOrderEdit($order, $data, $currentInvoice, $newAmountDue, $paymentAdjustment);

            $this->notifyCustomerOfOrderUpdate($order, $oldStatus);

            return [
                'success' => true,
                'order' => $order,
                'payment_adjustment' => $paymentAdjustment,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * @return array{type: string, amount: float, previous_amount_due: float, new_amount_due: float, paid_amount: float, payment_link: ?string, requires_refund_decision: bool, edit_pending_payment: bool, pending_edit_id: ?int, message: string}
     */
    protected function emptyPaymentAdjustment(float $previousAmountDue, float $newAmountDue, float $paidAmount = 0.0): array
    {
        return [
            'type' => 'none',
            'amount' => 0.0,
            'previous_amount_due' => round($previousAmountDue, 3),
            'new_amount_due' => round($newAmountDue, 3),
            'paid_amount' => round($paidAmount, 3),
            'payment_link' => null,
            'requires_refund_decision' => false,
            'edit_pending_payment' => false,
            'edit_pending' => false,
            'pending_edit_id' => null,
            'message' => '',
        ];
    }

    /**
     * Amount the customer must pay online before this edit may touch the order, or null when the
     * edit can be applied right away:
     *  - cash order switched to a payment link => the whole new total
     *  - online order with money already paid, edited above that amount => the difference
     * An online order that was never paid keeps the old flow (the edit applies and its link is replaced).
     */
    protected function resolveAmountToCollectBeforeEdit(
        ?Invoice $currentInvoice,
        ?string $oldPaymentMethod,
        ?string $newPaymentMethod,
        float $newAmountDue,
        ?int $customerId
    ): ?float {
        if (!$currentInvoice || !$customerId || $newPaymentMethod !== 'online_link') {
            return null;
        }

        $netPaid = $currentInvoice->netPaidAmount();

        $needsPayment = $oldPaymentMethod === 'cash'
            || ($oldPaymentMethod === 'online_link' && $netPaid > 0.0005);

        if (!$needsPayment) {
            return null;
        }

        $amountToCollect = round($newAmountDue - $netPaid, 3);

        return $amountToCollect > 0.0005 ? $amountToCollect : null;
    }

    /**
     * Amount already paid above the new total of an edited online order, or null when it is not overpaid.
     * Only orders that are online before and after the edit qualify (cash edits never refund).
     */
    protected function resolveOverpaymentBeforeEdit(
        ?Invoice $currentInvoice,
        ?string $oldPaymentMethod,
        ?string $newPaymentMethod,
        float $newAmountDue,
        ?int $customerId
    ): ?float {
        if (
            !$currentInvoice
            || !$customerId
            || $oldPaymentMethod !== 'online_link'
            || $newPaymentMethod !== 'online_link'
        ) {
            return null;
        }

        $overpaid = round($currentInvoice->netPaidAmount() - $newAmountDue, 3);

        return $overpaid > 0.0005 ? $overpaid : null;
    }

    /**
     * Park an edit that lowers the total of a paid online order until the agent picks how the
     * difference goes back (wallet: applied at once; refund request: applied when Finance approves).
     *
     * @param array<string, mixed> $requestedData
     * @return array{success: bool, order: Order, payment_adjustment: array<string, mixed>, pending_edit: OrderPendingEdit}
     * @throws \Exception
     */
    protected function deferOrderEditUntilRefundDecision(
        int $orderId,
        array $requestedData,
        ?string $previousPaymentMethod,
        float $previousAmountDue,
        float $newAmountDue,
        float $overpaid
    ): array {
        $order = Order::with('invoice')->find($orderId);
        $invoice = $order?->invoice;
        if (!$order || !$invoice) {
            throw new \Exception('Order or invoice not found.');
        }

        DB::beginTransaction();
        try {
            app(OrderPendingEditService::class)->cancelOpen($orderId, 'Replaced by a newer edit.');

            $pendingEdit = OrderPendingEdit::create([
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'payload' => $requestedData,
                'previous_payment_method' => $previousPaymentMethod,
                'previous_amount_due' => $previousAmountDue,
                'new_amount_due' => $newAmountDue,
                'amount_to_pay' => 0,
                'status' => OrderPendingEdit::STATUS_AWAITING_DECISION,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        $order = $this->orderRepository->findById($orderId);
        $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice', 'customerAddress', 'pendingEdit']);

        return [
            'success' => true,
            'order' => $order,
            'pending_edit' => $pendingEdit,
            'payment_adjustment' => array_merge(
                $this->emptyPaymentAdjustment($previousAmountDue, $newAmountDue, $invoice->netPaidAmount()),
                [
                    'type' => 'refund_available',
                    'amount' => round($overpaid, 3),
                    'requires_refund_decision' => true,
                    'edit_pending_payment' => false,
                    'edit_pending' => true,
                    'pending_edit_id' => $pendingEdit->id,
                    'message' => 'The new total is lower than the amount paid. The edit is not applied yet: choose to return the difference to the customer wallet (applied now) or send a refund request to Finance (applied when approved).',
                ]
            ),
        ];
    }

    /**
     * Park the requested edit and send the customer a link for the amount it needs.
     * The order, its items and invoice stay exactly as they are until that link is paid.
     *
     * @param array<string, mixed> $requestedData
     * @return array{success: bool, order: Order, payment_adjustment: array<string, mixed>, pending_edit: OrderPendingEdit}
     * @throws \Exception
     */
    protected function deferOrderEditUntilPaid(
        int $orderId,
        array $requestedData,
        ?string $previousPaymentMethod,
        float $previousAmountDue,
        float $newAmountDue,
        float $amountToPay,
        ?string $requestedGatewaySrc
    ): array {
        $order = Order::with(['customer', 'items', 'invoice'])->find($orderId);
        $invoice = $order?->invoice;
        if (!$order || !$invoice) {
            throw new \Exception('Order or invoice not found.');
        }

        $src = $requestedGatewaySrc ?: $order->payment_gateway_src;
        if ($src === null || $src === '') {
            throw new \Exception('A payment gateway (src) is required to create the payment link for this edit.');
        }

        $netPaid = $invoice->netPaidAmount();

        DB::beginTransaction();
        try {
            app(OrderPendingEditService::class)->cancelOpen($orderId, 'Replaced by a newer edit.');

            $pendingEdit = OrderPendingEdit::create([
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'payload' => $requestedData,
                'previous_payment_method' => $previousPaymentMethod,
                'previous_amount_due' => $previousAmountDue,
                'new_amount_due' => $newAmountDue,
                'amount_to_pay' => $amountToPay,
                'payment_gateway_src' => $src,
                'status' => OrderPendingEdit::STATUS_PENDING,
            ]);

            $paymentLink = $this->generatePaymentLink($order, $invoice, $amountToPay, 25, $src);
            $sessionId = $this->ottuService->getLastCheckoutSessionId();
            if (!$paymentLink || $sessionId === null) {
                throw new \Exception('Failed to generate the payment link for this edit.');
            }

            $payment = $this->ottuService->ensurePendingOrderPayment(
                $invoice,
                $order,
                $sessionId,
                $amountToPay,
                $src,
                $paymentLink
            );
            $payment->update(['order_pending_edit_id' => $pendingEdit->id]);

            $pendingEdit->update([
                'payment_link' => $paymentLink,
                'ottu_session_id' => $sessionId,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        SendPaymentLinkSmsJob::dispatch(pendingEditId: $pendingEdit->id)->afterResponse();

        $order = $this->orderRepository->findById($orderId);
        $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice', 'customerAddress', 'pendingEdit']);

        $message = $previousPaymentMethod === 'cash'
            ? 'A payment link was sent to the customer. The order switches to online payment and the edit is applied once it is paid.'
            : 'The new total is higher than the amount paid. A payment link for the difference was sent; the edit is applied once it is paid.';

        return [
            'success' => true,
            'order' => $order,
            'pending_edit' => $pendingEdit->fresh(),
            'payment_adjustment' => array_merge(
                $this->emptyPaymentAdjustment($previousAmountDue, $newAmountDue, $netPaid),
                [
                    'type' => 'payment_required',
                    'amount' => round($amountToPay, 3),
                    'payment_link' => $paymentLink,
                    'edit_pending_payment' => true,
                    'edit_pending' => true,
                    'pending_edit_id' => $pendingEdit->id,
                    'message' => $message,
                ]
            ),
        ];
    }

    /**
     * Apply a pending edit, then push it to ERP (done by updateOrder).
     * By default only an edit whose payment was recorded; the refund flow passes the awaiting_* statuses.
     *
     * @param list<string> $allowedStatuses
     * @return array{success: bool, message: string, idempotent?: bool, order?: Order, payment_adjustment?: array<string, mixed>}
     */
    public function applyPendingEdit(int $pendingEditId, array $allowedStatuses = [OrderPendingEdit::STATUS_PAID]): array
    {
        $result = null;

        try {
            DB::beginTransaction();

            $edit = OrderPendingEdit::query()->whereKey($pendingEditId)->lockForUpdate()->first();
            if (!$edit) {
                DB::rollBack();

                return ['success' => false, 'message' => 'Pending edit not found.'];
            }

            if ($edit->status === OrderPendingEdit::STATUS_APPLIED) {
                DB::commit();

                return [
                    'success' => true,
                    'idempotent' => true,
                    'message' => 'The edit was already applied.',
                    'order' => $this->orderRepository->findById($edit->order_id),
                ];
            }

            if (!in_array($edit->status, $allowedStatuses, true)) {
                DB::rollBack();

                return ['success' => false, 'message' => 'The edit is not ready to be applied (status: ' . $edit->status . ').'];
            }

            $result = $this->updateOrder((int) $edit->order_id, $edit->payload ?? [], $edit);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            OrderPendingEdit::query()->whereKey($pendingEditId)->update(['failure_reason' => $e->getMessage()]);
            Log::error('Paid order edit could not be applied', [
                'pending_edit_id' => $pendingEditId,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'The payment was received but the edit could not be applied: ' . $e->getMessage(),
            ];
        }

        return [
            'success' => true,
            'message' => 'The edit was applied to the order.',
            'order' => $result['order'],
            'payment_adjustment' => $result['payment_adjustment'],
        ];
    }

    /**
     * Agent drops the edit that is still waiting for payment; the order stays as it is.
     *
     * @return array{success: bool, message: string, order?: Order}
     */
    public function cancelPendingEdit(int $orderId): array
    {
        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found.'];
        }

        DB::beginTransaction();
        try {
            $cancelled = app(OrderPendingEditService::class)->cancelOpen(
                $orderId,
                'Cancelled by agent.',
                OrderPendingEdit::CANCELLABLE_STATUSES
            );
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return ['success' => false, 'message' => $e->getMessage()];
        }

        if (empty($cancelled)) {
            return ['success' => false, 'message' => 'This order has no edit waiting for payment or a refund decision.'];
        }

        $order = $this->orderRepository->findById($orderId);
        $order->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice', 'customerAddress', 'pendingEdit']);

        return [
            'success' => true,
            'message' => 'The pending edit was cancelled and the order was left unchanged.',
            'order' => $order,
        ];
    }

    /**
     * Settle an edited online-payment order against what the customer already paid.
     *
     *  - new total lower  => invoice stays paid, the agent is asked whether to open a refund request
     *  - new total same   => invoice stays paid, nothing to collect
     *  - new total higher => invoice goes back to pending and a payment link is created for the difference
     *
     * Must run inside the update transaction.
     *
     * @return array{type: string, amount: float, previous_amount_due: float, new_amount_due: float, paid_amount: float, payment_link: ?string, requires_refund_decision: bool, message: string}
     * @throws \Exception
     */
    protected function reconcileOnlinePaymentAfterEdit(
        int $orderId,
        int $invoiceId,
        float $oldAmountDue,
        float $newAmountDue,
        ?string $requestedGatewaySrc = null
    ): array {
        $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
        if (!$invoice) {
            return $this->emptyPaymentAdjustment($oldAmountDue, $newAmountDue);
        }

        $wasPaid = $invoice->status === 'paid';
        $netPaid = $invoice->netPaidAmount();
        $amountChanged = abs($newAmountDue - $oldAmountDue) >= 0.0005;
        $adjustment = $this->emptyPaymentAdjustment($oldAmountDue, $newAmountDue, $netPaid);

        // Still waiting on the first payment and the total did not move: the existing link stays valid.
        if (!$wasPaid && !$amountChanged) {
            return $adjustment;
        }

        // Any link opened for the previous total is obsolete now.
        $this->voidStaleOnlinePayments($invoice);

        $difference = round($newAmountDue - $netPaid, 3);

        if ($difference > 0.0005) {
            $order = Order::with(['customer', 'items'])->find($orderId);
            $src = $requestedGatewaySrc ?: $order?->payment_gateway_src;
            if ($src === null || $src === '') {
                throw new \Exception('A payment gateway (src) is required to create the payment link for the extra amount.');
            }

            if ($wasPaid) {
                $this->invoiceService->markAsUnpaid($invoice->id);
            }

            $paymentLink = $this->generatePaymentLink($order, $invoice, $difference, 25, $src);
            if (!$paymentLink) {
                throw new \Exception('Failed to generate the payment link for the extra amount.');
            }

            $this->invoiceRepository->update($invoice->id, ['payment_link' => $paymentLink]);
            $this->recordOttuPendingPayment($invoice, $order, $difference, $src, $paymentLink);

            return array_merge($adjustment, [
                'type' => 'payment_required',
                'amount' => $difference,
                'payment_link' => $paymentLink,
                'message' => 'The new total is higher than the amount paid. A payment link was created for the difference.',
            ]);
        }

        // Covered by what was already paid.
        if (!$wasPaid) {
            $this->invoiceService->markAsPaid($invoice->id);
        }

        if ($difference < -0.0005) {
            $overpaid = round(-$difference, 3);

            return array_merge($adjustment, [
                'type' => 'refund_available',
                'amount' => $overpaid,
                'requires_refund_decision' => true,
                'message' => 'The new total is lower than the amount paid. Choose whether to create a refund request for the difference; otherwise it is returned to the customer wallet.',
            ]);
        }

        return $adjustment;
    }

    /**
     * Cancel unpaid/failed Ottu sessions of an invoice and mark their payment rows cancelled.
     *
     * @throws \Exception when a session cannot be cancelled (it may still be payable at the old amount)
     */
    protected function voidStaleOnlinePayments(Invoice $invoice): void
    {
        $stalePayments = Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('gateway', 'ottu')
            ->whereNull('order_pending_edit_id')
            ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_FAILED])
            ->get();

        foreach ($stalePayments as $payment) {
            if ($payment->track_id) {
                $result = $this->ottuService->cancelPaymentSession((string) $payment->track_id);
                if (!$result['success']) {
                    throw new \Exception(
                        'Could not cancel the previous payment link: ' . ($result['error'] ?? 'unknown error')
                    );
                }
            }

            $payment->update(['status' => Payment::STATUS_CANCELLED, 'paid_at' => null]);
        }
    }

    /**
     * Whether the update payload includes at least one offer (offers or offer_ids).
     *
     * @param  array<string, mixed>  $data
     */
    protected function requestIncludesOffers(array $data): bool
    {
        if (isset($data['offer_ids']) && is_array($data['offer_ids']) && count($data['offer_ids']) > 0) {
            return true;
        }

        if (!isset($data['offers']) || !is_array($data['offers'])) {
            return false;
        }

        foreach ($data['offers'] as $offerData) {
            if (!is_array($offerData)) {
                continue;
            }
            if (!empty($offerData['offer_id'] ?? $offerData['id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normal products to price before offer conditions and rewards are applied again.
     * Lines already saved as offer lines (or flagged is_offer) are not normal purchases.
     * Quantity above the offer's own quantity on that variant is kept.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{variant_id: int, quantity: int}>
     */
    protected function cartItemsExcludingOfferLines(array $items, Order $order): array
    {
        $offerLineIds = $order->items()
            ->where('is_offer', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $offerQtyByVariant = $this->offerVariantQuantities($order);
        $submittedByVariant = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $variantId = (int) ($item['variant_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($variantId <= 0 || $quantity <= 0) {
                continue;
            }

            $lineId = isset($item['id']) ? (int) $item['id'] : 0;
            $flagged = filter_var($item['is_offer'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || in_array($item['offer_line_kind'] ?? null, ['condition', 'reward'], true)
                || ($lineId > 0 && $offerLineIds->has($lineId));

            if (!isset($submittedByVariant[$variantId])) {
                $submittedByVariant[$variantId] = [
                    'normal' => 0,
                    'offer' => 0,
                    'plain' => 0,
                    'saw_offer_line' => false,
                ];
            }

            if ($flagged) {
                $submittedByVariant[$variantId]['offer'] += $quantity;
                $submittedByVariant[$variantId]['saw_offer_line'] = true;
            } elseif ($lineId > 0 || array_key_exists('is_offer', $item)) {
                $submittedByVariant[$variantId]['normal'] += $quantity;
            } else {
                // No line id and no offer flag: same shape as create, so do not subtract offer qty.
                $submittedByVariant[$variantId]['plain'] += $quantity;
            }
        }

        $base = [];
        foreach ($submittedByVariant as $variantId => $qty) {
            $normalQty = $qty['normal'] + $qty['plain'];
            if ($qty['saw_offer_line']) {
                $defined = (int) ($offerQtyByVariant[$variantId] ?? 0);
                if ($defined > 0) {
                    $normalQty += max(0, $qty['offer'] - $defined);
                }
            }

            if ($normalQty > 0) {
                $base[] = [
                    'variant_id' => (int) $variantId,
                    'quantity' => $normalQty,
                ];
            }
        }

        return $base;
    }

    /**
     * Units the synced offers themselves add (condition and product-reward variants).
     *
     * @return array<int, int>
     */
    protected function offerVariantQuantities(Order $order): array
    {
        $map = [];
        $offers = $order->offers()->with(['activeConditions', 'activeRewards'])->get();

        foreach ($offers as $offer) {
            $times = max(1, (int) ($offer->pivot->quantity ?? 1));

            foreach ($offer->activeConditions as $condition) {
                $variantId = (int) ($condition->product_variant_id ?? 0);
                if ($variantId <= 0) {
                    continue;
                }
                $map[$variantId] = ($map[$variantId] ?? 0) + ((int) $condition->quantity * $times);
            }

            if ($offer->reward_type !== 'products') {
                continue;
            }

            foreach ($offer->activeRewards as $reward) {
                $variantId = (int) ($reward->product_variant_id ?? 0);
                if ($variantId <= 0) {
                    continue;
                }
                $map[$variantId] = ($map[$variantId] ?? 0) + ((int) $reward->quantity * $times);
            }
        }

        return $map;
    }

    /**
     * Build offers pivot payload for sync from offers / offer_ids request fields.
     * Empty arrays clear all offers on the order.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{quantity: int}>
     */
    protected function resolveOffersToSync(array $data, mixed $customerId, bool $requireActiveOffers = true, ?string $source = null): array
    {
        $offersData = [];

        if (isset($data['offers']) && is_array($data['offers'])) {
            foreach ($data['offers'] as $offerData) {
                if (!is_array($offerData)) {
                    continue;
                }
                // Order details return the offer as "id". Create/update clients send "offer_id".
                $offerId = $offerData['offer_id'] ?? $offerData['id'] ?? null;
                if ($offerId) {
                    $offersData[] = [
                        'offer_id' => $offerId,
                        'quantity' => isset($offerData['quantity']) ? (int) $offerData['quantity'] : 1,
                    ];
                }
            }
        } elseif (isset($data['offer_ids']) && is_array($data['offer_ids'])) {
            foreach ($data['offer_ids'] as $offerId) {
                $offersData[] = [
                    'offer_id' => $offerId,
                    'quantity' => 1,
                ];
            }
        }

        $offersToSync = [];
        foreach ($offersData as $offerData) {
            $offer = $requireActiveOffers
                ? $this->offerService->validateOffer($offerData['offer_id'], $customerId, $source)
                : $this->offerService->validateOfferForDeferredEditApply($offerData['offer_id'], $customerId);
            if ($offer) {
                $offersToSync[$offer->id] = ['quantity' => max(1, (int) $offerData['quantity'])];
            }
        }

        return $offersToSync;
    }

    /**
     * Notify the customer that their order was updated.
     * Only sends when the customer has at least one device token (app install / push enabled).
     */
    protected function notifyCustomerOfOrderUpdate(Order $order, ?string $oldStatus): void
    {
        try {
            if ($order->customer_id) {
                $customer = $order->relationLoaded('customer')
                    ? $order->customer
                    : $order->customer()->first();

                if ($customer && $customer->hasDeviceTokens()) {
                    $newStatus = $order->status;
                    $statusChanged = $oldStatus !== null && $oldStatus !== $newStatus;

                    if ($statusChanged) {
                        sendNotification(
                            null,
                            $order->customer_id,
                            'Order Status Updated',
                            "Your order {$order->order_number} status changed from {$oldStatus} to {$newStatus}.",
                            'order',
                            [
                                'order_id' => $order->id,
                                'order_number' => $order->order_number,
                                'old_status' => $oldStatus,
                                'new_status' => $newStatus,
                            ],
                            'تم تحديث حالة الطلب',
                            "تم تغيير حالة طلبك رقم {$order->order_number} من {$oldStatus} إلى {$newStatus}."
                        );
                    } else {
                        sendNotification(
                            null,
                            $order->customer_id,
                            'Order Updated',
                            "Your order {$order->order_number} has been updated.",
                            'order',
                            [
                                'order_id' => $order->id,
                                'order_number' => $order->order_number,
                                'status' => $newStatus,
                            ],
                            'تم تحديث الطلب',
                            "تم تحديث طلبك رقم {$order->order_number}."
                        );
                    }
                }
            }

            $newStatus = $order->status;
            if ($oldStatus !== null && $oldStatus !== $newStatus) {
                sendNotification(
                    null,
                    null,
                    'Order Updated',
                    "Order {$order->order_number} status changed from {$oldStatus} to {$newStatus}.",
                    'order',
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                    ],
                    'تم تحديث الطلب',
                    "تم تغيير حالة الطلب رقم {$order->order_number} من {$oldStatus} إلى {$newStatus}."
                );
            }
        } catch (\Exception $e) {
            Log::warning('Failed to dispatch order update notifications', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * When editing an order already on the device, adopt ERP pending/processing so local
     * status (and the later EditOrder push) stay aligned with the device workflow.
     * Explicit terminal status changes in the request are left alone.
     *
     * @param  array<string, mixed>  $data
     */
    protected function preserveErpPendingOrProcessingStatus(Order $order, array &$data): void
    {
        if (!$order->is_sent_to_erp && empty($order->erp_invoice_no)) {
            return;
        }

        $requestedStatus = isset($data['status'])
            ? strtolower(trim((string) $data['status']))
            : null;
        if (in_array($requestedStatus, ['cancelled', 'completed', 'refund', 'rejected'], true)) {
            return;
        }

        try {
            $result = app(ErpOrderService::class)->getOrderStatus((string) $order->order_number);
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch ERP status while editing order', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        if (!($result['success'] ?? false)) {
            Log::warning('ERP status check failed while editing order', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'error' => $result['error'] ?? null,
            ]);

            return;
        }

        $erpLocalStatus = $result['local_status'] ?? null;
        if (!in_array($erpLocalStatus, ['pending', 'processing'], true)) {
            return;
        }

        $data['status'] = $erpLocalStatus;
    }

    /**
     * Push an edited order to the ERP (device) once it is ready for delivery:
     * cash/wallet/credit immediately, online orders only when the invoice is fully covered.
     *
     * @param array<string, mixed> $requestData
     * @param array{type: string} $paymentAdjustment
     */
    protected function dispatchErpAfterOrderEdit(
        Order $order,
        array $requestData,
        ?Invoice $previousInvoice,
        float $newAmountDue,
        array $paymentAdjustment
    ): void {
        if (in_array($order->status, ['cancelled', 'completed', 'refund', 'rejected'], true)) {
            return;
        }

        $orderContentKeys = [
            'items', 'offers', 'offer_ids', 'coupon_code', 'used_points', 'customer_id', 'charity_id',
            'customer_address_id', 'delivery_type', 'delivery_date', 'delivery_time', 'note', 'address',
            'payment_method',
        ];
        $contentChanged = count(array_intersect($orderContentKeys, array_keys($requestData))) > 0
            || ($previousInvoice && abs($newAmountDue - (float) $previousInvoice->amount_due) >= 0.0005);

        if (!$contentChanged) {
            return;
        }

        if ($order->payment_method === 'online_link') {
            // Case 2.3: never push EditOrder until the customer pays the difference (invoice fully covered).
            if (($paymentAdjustment['type'] ?? 'none') === 'payment_required') {
                return;
            }

            $order->loadMissing('invoice.payments');
            $invoice = $order->invoice;
            if (!$invoice || $invoice->status !== 'paid') {
                return;
            }

            $amountDue = (float) $invoice->amount_due;
            $netPaid = $invoice->netPaidAmount();
            if ($netPaid + 0.0005 < $amountDue) {
                return;
            }
        } elseif (!in_array($order->payment_method, ['cash', 'wallet', 'credit'], true)) {
            return;
        }

        try {
            DispatchErpOrderJob::dispatchAfterResponse($order->id);
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch ERP sync after order edit', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
            ]);
        }
    }


    /**
     * @param int $timeoutSeconds Timeout for payment API (default from config). Use lower value (e.g. 12) when creating order to avoid long waits.
     * @param string|null $pgCode Ottu pg_code (e.g. cyber-source-nbk for cc, knet, apple_pay); null uses config fallback.
     */
    protected function generatePaymentLink(Order $order, Invoice $invoice, float $amount, ?int $timeoutSeconds = null, ?string $pgCode = null): ?string
    {
        $lastException = null;

        // Retry with a fresh Ottu order_no if Ottu still reports a uniqueness clash.
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $ottuOrderNo = $this->nextOttuOrderNo($order, $invoice);
                $paymentUrl = $this->ottuService->createPayment($order, $amount, $timeoutSeconds, $pgCode, $ottuOrderNo);
                Log::info('Payment link generated successfully for order ' . $order->id, [
                    'ottu_order_no' => $ottuOrderNo,
                    'amount' => $amount,
                    'attempt' => $attempt,
                ]);

                return $paymentUrl;
            } catch (\Exception $e) {
                $lastException = $e;
                $message = $e->getMessage();
                $isOrderNoUnique = str_contains($message, 'order_no') && str_contains($message, 'unique');
                if (!$isOrderNoUnique || $attempt >= 3) {
                    throw $e;
                }

                Log::warning('Ottu order_no clash, retrying with a new order_no', [
                    'order_id' => $order->id,
                    'attempt' => $attempt,
                    'message' => $message,
                ]);
                usleep(100000);
            }
        }

        throw $lastException ?? new \Exception('Failed to generate payment link.');
    }

    /**
     * Always-unique Ottu order_no for this order.
     * Ottu keeps order_no unique forever (even after cancel), and a failed local save
     * can leave an Ottu-side reservation — so a counter like -P2 can collide on retry.
     * Format: {order_number}-P{YmdHis}{random} e.g. CALS-2026-000571-P202604101945321A3F
     */
    protected function nextOttuOrderNo(Order $order, Invoice $invoice): string
    {
        $base = (string) $order->order_number;
        $suffix = now('Asia/Kuwait')->format('YmdHis') . strtoupper(bin2hex(random_bytes(2)));

        return $base . '-P' . $suffix;
    }

    /**
     * Poll Ottu and mark invoice paid when the gateway shows success (for when webhook cannot reach the server).
     * When $requireGatewayStatus is false, a cancelled or unreachable gateway status still records the payment.
     *
     * @return array{success: bool, message: string, invoice_status?: string, payment_status?: string, gateway_status_raw?: mixed, gateway_status_required?: bool, gateway_status_ignored?: bool}
     */
    public function syncOttuPaymentStatus(int $orderId, ?string $sessionId = null, bool $requireGatewayStatus = true): array
    {
        $checkout = OrderCheckout::query()->find($orderId);
        if ($checkout) {
            return app(OrderCheckoutService::class)->syncCheckoutPayment($checkout, $sessionId, $requireGatewayStatus);
        }

        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found.'];
        }

        return $this->ottuPaymentProcessor->syncOrderPayment($order, $sessionId, $requireGatewayStatus);
    }

    /**
     * Manually resend a failed ERP order submission.
     *
     * @return array{success: bool, message: string, order?: Order, erp_status?: int|null, erp_response?: mixed, error?: string|null}
     */
    public function resendOrderToErp(int $orderId): array
    {
        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found.'];
        }

        return app(ErpOrderService::class)->resendOrder($order);
    }

    protected function recordOttuPendingPayment(
        Invoice $invoice,
        Order $order,
        float $amount,
        ?string $paymentGatewaySrc = null,
        ?string $paymentLink = null
    ): void {
        $sessionId = $this->ottuService->getLastCheckoutSessionId();
        if ($sessionId === null) {
            return;
        }

        $this->ottuService->ensurePendingOrderPayment(
            $invoice,
            $order,
            $sessionId,
            $amount,
            $paymentGatewaySrc,
            $paymentLink
        );
    }

    /**
     * Regenerate payment link for an order (online_link only). Uses remaining amount due.
     *
     * @return array{success: bool, message: string, payment_link?: string}
     */
    public function regeneratePaymentLink(int $orderId, ?string $paymentGatewaySrc = null): array
    {
        $checkout = OrderCheckout::query()->find($orderId);
        if ($checkout) {
            return app(OrderCheckoutService::class)->regeneratePaymentLink($checkout, $paymentGatewaySrc);
        }

        $order = $this->orderRepository->findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found.'];
        }

        $order->load('invoice.payments');

        if ($order->payment_method !== 'online_link') {
            return ['success' => false, 'message' => 'Order payment method is not online link.'];
        }

        $invoice = $order->invoice;
        if (!$invoice) {
            return ['success' => false, 'message' => 'Order has no invoice.'];
        }

        if ($invoice->status === 'paid') {
            return ['success' => false, 'message' => 'Invoice is already paid.'];
        }

        $totalPaid = $invoice->netPaidAmount();
        $amountDue = (float) $invoice->amount_due;
        $remainingAmount = round(max(0, $amountDue - $totalPaid), 3);
        if ($remainingAmount <= 0) {
            return ['success' => false, 'message' => 'No amount due for this order.'];
        }

        $effectiveSrc = ($paymentGatewaySrc !== null && $paymentGatewaySrc !== '')
            ? $paymentGatewaySrc
            : $order->payment_gateway_src;
        if ($effectiveSrc === null || $effectiveSrc === '') {
            return ['success' => false, 'message' => 'No payment gateway source (src) is stored for this order; create the order with src or pass src when regenerating the link.'];
        }

        $reusable = $this->ottuService->findReusablePaymentForInvoice($invoice, $effectiveSrc);
        if ($reusable) {
            Log::info('Reusing existing payment link for order ' . $order->id);

            return [
                'success' => true,
                'message' => 'Existing payment link is still valid. You can retry payment using the same link.',
                'payment_link' => $reusable['payment_link'],
                'reused' => true,
            ];
        }

        try {
            $paymentLink = $this->generatePaymentLink($order, $invoice, $remainingAmount, null, $effectiveSrc);
            if ($paymentLink) {
                $this->invoiceRepository->update($invoice->id, ['payment_link' => $paymentLink]);
                $this->recordOttuPendingPayment($invoice, $order, $remainingAmount, $effectiveSrc, $paymentLink);
                if ($paymentGatewaySrc !== null && $paymentGatewaySrc !== '') {
                    $this->orderRepository->update($order->id, ['payment_gateway_src' => $paymentGatewaySrc]);
                }
                Log::info('Payment link regenerated for order ' . $order->id);
                $this->dispatchPaymentLinkSmsForOrder($order->id);

                return ['success' => true, 'message' => 'Payment link regenerated successfully.', 'payment_link' => $paymentLink];
            }
        } catch (\Exception $e) {
            Log::error('Failed to regenerate payment link for order ' . $order->id . ': ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to generate payment link: ' . $e->getMessage()];
        }

        return ['success' => false, 'message' => 'Failed to generate payment link.'];
    }

    /**
     * Admin: switch a cash-on-delivery order to online payment (payment link) and generate Upayments URL.
     *
     * @return array{success: bool, message: string, payment_link?: string, order?: Order}
     */
    /**
     * Cancel a cash-on-delivery order by order number and create a replacement with the same creator.
     *
     * @param array<string, mixed> $newOrderData
     * @return array{success: bool, message: string, cancelled_order?: Order, order?: Order, is_checkout?: bool, checkout?: mixed}
     */
    public function recreateCashOrder(string $orderNumber, array $newOrderData, ?string $reason = null): array
    {
        $existingOrder = $this->orderRepository->findByOrderNumber($orderNumber);
        if (!$existingOrder) {
            return ['success' => false, 'message' => 'Order not found'];
        }

        if ($existingOrder->payment_method !== 'cash') {
            return ['success' => false, 'message' => 'Only cash on delivery orders can be recreated'];
        }

        if ($existingOrder->status === 'cancelled') {
            return ['success' => false, 'message' => 'Order is already cancelled'];
        }

        if ($existingOrder->status === 'completed') {
            return ['success' => false, 'message' => 'Completed orders cannot be recreated'];
        }

        $creator = PaymentCreatorResolver::fromOrder($existingOrder);
        $existingOrderId = $existingOrder->id;

        $cancelResult = $this->orderCancellationService->cancelOrder(
            $existingOrderId,
            $reason ?? 'Order recreated with new data',
            false,
            true // allow paid cash cancel for recreate only
        );

        if (!$cancelResult['success']) {
            return ['success' => false, 'message' => $cancelResult['message']];
        }

        $this->orderItemService->restoreStockForOrder($existingOrderId);

        $newOrderData['source'] = $newOrderData['source'] ?? $this->inferSourceFromOrderNumber($orderNumber);
        $newOrderData['payment_method'] = $newOrderData['payment_method'] ?? 'cash';

        if ($creator['creator_id'] !== null && $creator['creator_type'] !== null) {
            $newOrderData['created_by_id'] = $creator['creator_id'];
            $newOrderData['created_by_type'] = $creator['creator_type'];
        }

        // Do not let the current admin override the original creator.
        unset($newOrderData['acting_admin_id']);

        $createResult = $this->createOrder($newOrderData);

        $cancelledOrder = $this->orderRepository->findById($existingOrderId);
        if ($cancelledOrder) {
            $cancelledOrder->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice', 'customerAddress', 'createdBy']);
        }

        if (!empty($createResult['is_checkout'])) {
            return [
                'success' => true,
                'message' => 'Cash order cancelled and replacement checkout created',
                'cancelled_order' => $cancelledOrder,
                'is_checkout' => true,
                'checkout' => $createResult['checkout'],
            ];
        }

        return [
            'success' => true,
            'message' => 'Cash order cancelled and recreated successfully',
            'cancelled_order' => $cancelledOrder,
            'order' => $createResult['order'],
        ];
    }

    protected function inferSourceFromOrderNumber(string $orderNumber): string
    {
        if (str_starts_with($orderNumber, 'APP-')) {
            return 'app';
        }
        if (str_starts_with($orderNumber, 'WEB-')) {
            return 'web';
        }

        return 'call_center';
    }

    public function switchCashOrderToOnlinePayment(int $orderId, string $paymentGatewaySrc): array
    {
        $order = Order::with(['invoice.payments', 'items', 'customer'])->find($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found.'];
        }
        if ($order->payment_method !== 'cash') {
            return ['success' => false, 'message' => 'Order payment method is not cash on delivery.'];
        }
        if ($order->status === 'cancelled') {
            return ['success' => false, 'message' => 'Cannot change payment method for a cancelled order.'];
        }

        $invoice = $order->invoice;
        if (!$invoice) {
            return ['success' => false, 'message' => 'Order has no invoice.'];
        }
        if ($invoice->status === 'paid') {
            return ['success' => false, 'message' => 'Invoice is already paid.'];
        }

        $totalPaid = (float) $invoice->payments()->where('status', 'completed')->sum('amount');
        $remainingAmount = max(0, (float) $invoice->amount_due - $totalPaid);
        if ($remainingAmount <= 0) {
            return ['success' => false, 'message' => 'No amount due for this order.'];
        }

        DB::beginTransaction();
        try {
            $this->orderRepository->update($orderId, [
                'payment_method' => 'online_link',
                'payment_gateway_src' => $paymentGatewaySrc,
            ]);

            $order = Order::with(['customer', 'items', 'invoice'])->find($orderId);
            if (!$order || !$order->invoice) {
                DB::rollBack();
                return ['success' => false, 'message' => 'Order or invoice not found after update.'];
            }
            $invoice = $order->invoice;

            $paymentLink = $this->generatePaymentLink($order, $invoice, $remainingAmount, 25, $paymentGatewaySrc);
            if (!$paymentLink) {
                DB::rollBack();
                return ['success' => false, 'message' => 'Failed to generate payment link.'];
            }

            $this->invoiceRepository->update($invoice->id, ['payment_link' => $paymentLink]);
            $this->recordOttuPendingPayment($invoice, $order, $remainingAmount, $paymentGatewaySrc, $paymentLink);

            DB::commit();

            $this->dispatchPaymentLinkSmsForOrder($orderId);

            $fresh = $this->orderRepository->findById($orderId);
            if ($fresh) {
                $fresh->load(['customer', 'charity', 'offers', 'items.product', 'items.variant', 'invoice.payments', 'invoice.refundRequests', 'customerAddress']);
            }

            return [
                'success' => true,
                'message' => 'Payment method updated to online payment. Payment link generated.',
                'payment_link' => $paymentLink,
                'order' => $fresh,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('switchCashOrderToOnlinePayment failed', [
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Failed to generate payment link: ' . $e->getMessage()];
        }
    }

    protected function dispatchPaymentLinkSmsForOrder(int $orderId): void
    {
        SendPaymentLinkSmsJob::dispatch(orderId: $orderId)->afterResponse();
    }

    /**
     * Resolve coupon discount from coupon_code only (never trust client coupons_discount).
     *
     * @return array{coupons_discount: float, coupon_code: ?string, eligible_variant_ids: ?array<int>}
     */
    protected function resolveCouponsDiscountForOrder(
        array $data,
        float $totalAmount,
        float $offerDiscount,
        array $orderItemsData
    ): array {
        $couponCode = isset($data['coupon_code']) ? trim((string) $data['coupon_code']) : '';
        if ($couponCode === '') {
            return [
                'coupons_discount' => 0.0,
                'coupon_code' => null,
                'eligible_variant_ids' => null,
            ];
        }

        $variantIds = [];
        foreach ($orderItemsData as $row) {
            if (!empty($row['variant_id'])) {
                $variantIds[] = (int) $row['variant_id'];
            }
        }

        $orderAmountAfterOffers = max(0, $totalAmount - $offerDiscount);
        $source = $data['source'] ?? 'call_center';
        $deviceId = DeviceId::normalize($data['device_id'] ?? null);

        $resolved = $this->couponService->resolveDiscountForOrder(
            $couponCode,
            $orderAmountAfterOffers,
            isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            [
                'variant_ids' => array_values(array_unique($variantIds)),
                'order_items' => $orderItemsData,
            ],
            $deviceId,
            false
        );

        return [
            'coupons_discount' => $resolved['coupons_discount'],
            'coupon_code' => $resolved['coupon_code'],
            'eligible_variant_ids' => $resolved['eligible_variant_ids'],
        ];
    }

    /**
     * Resolve coupon discount on order update so the invoice amount due and any payment
     * link / refund generated for the edit always match the new cart:
     *  - a deferred edit being applied reuses the discount resolved when it was parked;
     *  - an explicit coupon_code is applied or removed;
     *  - otherwise the coupon already stored on the invoice is recalculated against the
     *    new order total (percentage, max cap, minimum order, product eligibility);
     *  - legacy orders with only a discount amount keep that amount, capped at the new total.
     *
     * @return array{coupons_discount: float, coupon_code: ?string, eligible_variant_ids: ?array<int>}
     */
    protected function resolveCouponsDiscountForOrderUpdate(
        int $orderId,
        array $data,
        Order $order,
        float $totalAmount,
        float $offerDiscount,
        ?Invoice $currentInvoice,
        bool $applyPaidDeferredEdit = false,
        bool $cartUpdateRequested = false
    ): array {
        $postOfferTotal = max(0.0, $totalAmount - $offerDiscount);
        $storedCode = $this->normalizeCouponCode($currentInvoice->coupon_code ?? null);
        $fallbackDiscount = min((float) ($currentInvoice->coupons_discount ?? 0.00), $postOfferTotal);

        if ($applyPaidDeferredEdit) {
            $parkedDiscount = array_key_exists('coupons_discount', $data) && is_numeric($data['coupons_discount'])
                ? min(max(0.0, (float) $data['coupons_discount']), $postOfferTotal)
                : $fallbackDiscount;
            $parkedCode = array_key_exists('coupon_code', $data)
                ? $this->normalizeCouponCode($data['coupon_code'] ?? null)
                : $storedCode;

            return [
                'coupons_discount' => $parkedDiscount,
                'coupon_code' => $parkedDiscount > 0 ? ($parkedCode ?: $storedCode) : $parkedCode,
                'eligible_variant_ids' => null,
            ];
        }

        $order->load('items');
        $orderItemsData = $order->items
            ->map(fn ($item) => [
                'variant_id' => $item->variant_id,
                'total_price' => $item->total_price,
                'discount' => $item->discount,
            ])
            ->all();
        $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : ($order->customer_id ? (int) $order->customer_id : null);

        if (array_key_exists('coupon_code', $data)) {
            $couponCode = $this->normalizeCouponCode($data['coupon_code'] ?? null);
            if ($couponCode === null) {
                return [
                    'coupons_discount' => 0.0,
                    'coupon_code' => null,
                    'eligible_variant_ids' => null,
                ];
            }

            if ($storedCode !== null && strcasecmp($storedCode, $couponCode) === 0) {
                return $this->recalculateStoredCouponDiscount(
                    $couponCode,
                    $totalAmount,
                    $offerDiscount,
                    $customerId,
                    $orderItemsData,
                    $fallbackDiscount
                );
            }

            $resolution = $this->resolveCouponsDiscountForOrder(
                [
                    'coupon_code' => $couponCode,
                    'customer_id' => $customerId,
                ],
                $totalAmount,
                $offerDiscount,
                $orderItemsData
            );

            return [
                'coupons_discount' => $resolution['coupons_discount'],
                'coupon_code' => $resolution['coupon_code'],
                'eligible_variant_ids' => $resolution['eligible_variant_ids'],
            ];
        }

        if ($storedCode !== null && $cartUpdateRequested) {
            return $this->recalculateStoredCouponDiscount(
                $storedCode,
                $totalAmount,
                $offerDiscount,
                $customerId,
                $orderItemsData,
                $fallbackDiscount
            );
        }

        if (array_key_exists('coupons_discount', $data) && is_numeric($data['coupons_discount'])) {
            return [
                'coupons_discount' => min(max(0.0, (float) $data['coupons_discount']), $postOfferTotal),
                'coupon_code' => null,
                'eligible_variant_ids' => null,
            ];
        }

        return [
            'coupons_discount' => $fallbackDiscount,
            'coupon_code' => $storedCode,
            'eligible_variant_ids' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $orderItemsData
     * @return array{coupons_discount: float, coupon_code: ?string, eligible_variant_ids: ?array<int>}
     */
    protected function recalculateStoredCouponDiscount(
        string $couponCode,
        float $totalAmount,
        float $offerDiscount,
        ?int $customerId,
        array $orderItemsData,
        float $fallbackDiscount
    ): array {
        $recalculated = $this->couponService->recalculateDiscountForExistingOrder(
            $couponCode,
            max(0.0, $totalAmount - $offerDiscount),
            $customerId,
            [
                'variant_ids' => array_values(array_unique(array_filter(array_map(
                    fn ($row) => (int) ($row['variant_id'] ?? 0),
                    $orderItemsData
                )))),
                'order_items' => $orderItemsData,
            ]
        );

        if (!$recalculated['found']) {
            return [
                'coupons_discount' => $fallbackDiscount,
                'coupon_code' => $couponCode,
                'eligible_variant_ids' => null,
            ];
        }

        return [
            'coupons_discount' => $recalculated['coupons_discount'],
            'coupon_code' => $recalculated['coupon_code'],
            'eligible_variant_ids' => $recalculated['eligible_variant_ids'],
        ];
    }

    protected function normalizeCouponCode(mixed $couponCode): ?string
    {
        $normalized = strtoupper(trim((string) ($couponCode ?? '')));

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * Generate unique order number based on source
     */
    public function generateOrderNumber(string $source): string
    {
        $prefixes = [
            'app' => 'APP',
            'web' => 'WEB',
            'call_center' => 'CALS',
        ];

        $prefix = $prefixes[$source] ?? 'CALS';
        $year = date('Y');
        $pattern = $prefix . '-' . $year . '-%';

        $lastOrder = Order::where('order_number', 'LIKE', $pattern)
            ->orderBy('order_number', 'desc')
            ->first();

        $lastCheckout = OrderCheckout::where('order_number', 'LIKE', $pattern)
            ->orderBy('order_number', 'desc')
            ->first();

        $lastSpecialOrder = SpecialOrder::where('order_number', 'LIKE', $pattern)
            ->orderBy('order_number', 'desc')
            ->first();

        $sequence = 1;
        foreach ([$lastOrder?->order_number, $lastCheckout?->order_number, $lastSpecialOrder?->order_number] as $orderNumber) {
            if (!$orderNumber) {
                continue;
            }
            $parts = explode('-', $orderNumber);
            if (count($parts) === 3 && isset($parts[2])) {
                $sequence = max($sequence, (int) $parts[2] + 1);
            }
        }

        return sprintf('%s-%s-%06d', $prefix, $year, $sequence);
    }
}

