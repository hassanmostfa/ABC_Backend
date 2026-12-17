<?php

namespace App\Http\Controllers\Api\Admin;

use App\Jobs\DispatchErpOrderJob;
use App\Jobs\ProcessOttuWalletChargeWebhookJob;
use App\Jobs\ProcessOttuWebhookJob;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Admin\StorePaymentRequest;
use App\Http\Requests\Admin\UpdatePaymentRequest;
use App\Http\Resources\Admin\PaymentResource;
use App\Repositories\Payments\PaymentRepositoryInterface;
use App\Repositories\Invoices\InvoiceRepositoryInterface;
use App\Repositories\Orders\OrderRepositoryInterface;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderCheckout;
use App\Models\Payment;
use App\Models\PaymentGatewayEvent;
use App\Models\Wallet;
use App\Services\Payment\OttuPaymentProcessor;
use App\Services\Payment\OttuService;
use App\Services\Wallet\WalletChargeService;
use App\Support\PaymentCreatorResolver;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends BaseApiController
{
    protected $paymentRepository;
    protected $invoiceRepository;
    protected $orderRepository;
    protected $walletChargeService;
    protected $ottuService;
    protected $ottuPaymentProcessor;

    public function __construct(
        PaymentRepositoryInterface $paymentRepository,
        InvoiceRepositoryInterface $invoiceRepository,
        OrderRepositoryInterface $orderRepository,
        WalletChargeService $walletChargeService,
        OttuService $ottuService,
        OttuPaymentProcessor $ottuPaymentProcessor
    ) {
        $this->paymentRepository = $paymentRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->orderRepository = $orderRepository;
        $this->walletChargeService = $walletChargeService;
        $this->ottuService = $ottuService;
        $this->ottuPaymentProcessor = $ottuPaymentProcessor;
    }

    /**
     * Display a listing of payments.
     */
    public function index(Request $request): JsonResponse
    {
        // Validate filter parameters
        $request->validate([
            'search' => 'nullable|string|max:1000',
            'status' => 'nullable|in:pending,completed,failed,refunded,cancelled',
            'method' => 'nullable|in:cash,card,online,bank_transfer,wallet',
            'type' => ['nullable', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail): void {
                if (!is_string($value) || trim($value) === '') {
                    return;
                }

                if ($this->resolvePaymentTypeFilter($value) === null) {
                    $fail('The type must be wallet, subscription, or both separated by a comma.');
                }
            }],
            'source' => 'nullable|in:app,web,call_center,website,calls,cals',
            'invoice_id' => 'nullable|integer|exists:invoices,id',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        // Prepare filters
        $filters = [
            'search' => $request->input('search'),
            'status' => $request->input('status'),
            'method' => $request->input('method'),
            'type' => $request->filled('type')
                ? $this->resolvePaymentTypeFilter((string) $request->input('type'))
                : null,
            'source' => $request->input('source'),
            'invoice_id' => $request->input('invoice_id'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
        ];

        // Remove empty filters
        $filters = array_filter($filters, function ($value) {
            return $value !== null && $value !== '';
        });

        $perPage = $request->input('per_page', 15);
        $payments = $this->paymentRepository->getAllPaginated($filters, $perPage);

        // Transform payments using resource
        $transformedPayments = PaymentResource::collection($payments->items());

        // Create a custom response with pagination and filters
        $response = [
            'success' => true,
            'message' => 'Payments retrieved successfully',
            'data' => $transformedPayments,
            'pagination' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
                'from' => $payments->firstItem(),
                'to' => $payments->lastItem(),
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * @return list<string>|null Null when the filter contains an unknown type.
     */
    private function resolvePaymentTypeFilter(string $value): ?array
    {
        $aliases = [
            'wallet' => Payment::TYPE_WALLET_CHARGE,
            'wallet_charge' => Payment::TYPE_WALLET_CHARGE,
            'subscription' => Payment::TYPE_SUBSCRIPTION,
            'subscriptions' => Payment::TYPE_SUBSCRIPTION,
        ];

        $resolved = [];
        foreach (explode(',', $value) as $part) {
            $key = strtolower(trim($part));
            if ($key === '') {
                continue;
            }

            if (!isset($aliases[$key])) {
                return null;
            }

            $resolved[] = $aliases[$key];
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Store a newly created payment in storage.
     */
    public function store(StorePaymentRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            // Get invoice to calculate amount if not provided
            $invoice = $this->invoiceRepository->findById($request->input('invoice_id'));
            if (!$invoice) {
                DB::rollBack();
                return $this->errorResponse('Invoice not found', 404);
            }

            // Check if invoice is already paid
            if ($invoice->status === 'paid') {
                DB::rollBack();
                return $this->errorResponse('This invoice is already paid. Cannot create additional payments.', 400);
            }

            // Calculate payment amount from invoice amount_due if not provided
            $paymentData = $request->validated();
            if (!isset($paymentData['amount']) || $paymentData['amount'] === null) {
                // Calculate remaining amount due (amount_due - sum of completed payments)
                $totalPaid = Payment::where('invoice_id', $invoice->id)
                    ->where('status', 'completed')
                    ->sum('amount');
                $remainingAmount = max(0, $invoice->amount_due - $totalPaid);
                $paymentData['amount'] = $remainingAmount;
            }

            // Validate wallet balance if payment method is wallet
            if (isset($paymentData['method']) && $paymentData['method'] === 'wallet') {
                // Load invoice with order and customer
                $invoice->load('order.customer');
                
                if (!$invoice->order || !$invoice->order->customer) {
                    DB::rollBack();
                    return $this->errorResponse('Invoice does not have an associated customer', 400);
                }

                $customer = $invoice->order->customer;
                $wallet = Wallet::where('customer_id', $customer->id)->first();

                if (!$wallet) {
                    DB::rollBack();
                    return $this->errorResponse('Customer wallet not found', 404);
                }

                // Check if wallet has enough balance
                if ($wallet->balance < $paymentData['amount']) {
                    DB::rollBack();
                    return $this->errorResponse(
                        'Insufficient wallet balance. Available: ' . number_format($wallet->balance, 2) . ', Required: ' . number_format($paymentData['amount'], 2),
                        400
                    );
                }
            }

            // Generate payment number
            $paymentNumber = $this->generatePaymentNumber();
            $paymentData['payment_number'] = $paymentNumber;

            // Set payment status to 'completed' by default if not provided
            if (!isset($paymentData['status'])) {
                $paymentData['status'] = 'completed';
            }

            // If status is 'completed', set paid_at timestamp in Kuwait timezone
            if ($paymentData['status'] === 'completed') {
                $paymentData['paid_at'] = now('Asia/Kuwait');
            }

            $paymentData = array_merge($paymentData, PaymentCreatorResolver::resolve());

            $payment = $this->paymentRepository->create($paymentData);

            // Deduct amount from wallet if payment method is wallet and payment is completed
            if ($paymentData['status'] === 'completed' && isset($paymentData['method']) && $paymentData['method'] === 'wallet') {
                // Load invoice with order and customer if not already loaded
                if (!$invoice->relationLoaded('order')) {
                    $invoice->load('order.customer');
                }
                
                if ($invoice->order && $invoice->order->customer) {
                    $customer = $invoice->order->customer;
                    $wallet = Wallet::where('customer_id', $customer->id)->first();
                    
                    if ($wallet) {
                        // Deduct payment amount from wallet balance
                        $newBalance = max(0, $wallet->balance - $paymentData['amount']);
                        $wallet->update(['balance' => $newBalance]);
                    }
                }
            }

            // Update invoice and order if payment is completed and invoice is fully paid
            if ($paymentData['status'] === 'completed') {
                // Calculate total paid including this new payment
                $totalPaid = Payment::where('invoice_id', $invoice->id)
                    ->where('status', 'completed')
                    ->sum('amount');
                
                // If total paid equals or exceeds amount_due, mark invoice as paid
                if ($totalPaid >= $invoice->amount_due) {
                    // Update invoice status and paid_at in Kuwait timezone
                    $this->invoiceRepository->update($invoice->id, [
                        'paid_at' => now('Asia/Kuwait'),
                        'status' => 'paid',
                    ]);
                }
            }

            DB::commit();

            // ERP: online_link orders when invoice becomes fully paid (e.g. admin-recorded payment)
            $invoiceAfter = $this->invoiceRepository->findById($invoice->id);
            if ($invoiceAfter && $invoiceAfter->status === 'paid') {
                $invoiceAfter->load('order');
                if ($invoiceAfter->order && $invoiceAfter->order->payment_method === 'online_link') {
                    DispatchErpOrderJob::dispatchAfterResponse($invoiceAfter->order->id);
                }
                if ($invoiceAfter->customer_subscription_id) {
                    app(\App\Services\Subscription\SubscriptionPurchaseService::class)->activateFromPaidInvoice($invoiceAfter);
                }
            }

            // Reload with relationships
            $payment = $this->paymentRepository->findById($payment->id);
            $payment->load([
                'invoice.order.customer',
                'invoice.order.charity',
                'invoice.order.items.product',
                'invoice.order.items.variant',
                'creator',
            ]);

            // Log activity
            logAdminActivity('created', 'Payment', $payment->id);

            return $this->createdResponse(new PaymentResource($payment), 'Payment created successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse('Failed to create payment: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified payment.
     */
    public function show(int $id): JsonResponse
    {
        $payment = $this->paymentRepository->findById($id);

        if (!$payment) {
            return $this->notFoundResponse('Payment not found');
        }

        // Load all relationships
        $payment->load([
            'invoice.order.customer',
            'invoice.order.charity',
            'invoice.order.offer',
            'invoice.order.items.product',
            'invoice.order.items.variant',
            'invoice.order.customerAddress',
            'creator',
        ]);

        return $this->resourceResponse(new PaymentResource($payment), 'Payment retrieved successfully');
    }

    /**
     * Update the specified payment in storage.
     */
    public function update(UpdatePaymentRequest $request, int $id): JsonResponse
    {
        $payment = $this->paymentRepository->findById($id);

        if (!$payment) {
            return $this->notFoundResponse('Payment not found');
        }

        try {
            DB::beginTransaction();

            $updateData = $request->validated();

            // Handle wallet balance changes when payment status changes
            $oldStatus = $payment->status;
            $paymentMethod = $updateData['method'] ?? $payment->method;
            
            // If status is being updated to 'completed', set paid_at timestamp in Kuwait timezone
            if (isset($updateData['status']) && $updateData['status'] === 'completed' && $payment->status !== 'completed') {
                $updateData['paid_at'] = now('Asia/Kuwait');
            } elseif (isset($updateData['status']) && $updateData['status'] !== 'completed' && $payment->status === 'completed') {
                // If status is changed from 'completed' to something else, clear paid_at
                $updateData['paid_at'] = null;
            }

            $payment = $this->paymentRepository->update($id, $updateData);

            if (!$payment) {
                DB::rollBack();
                return $this->errorResponse('Failed to update payment', 500);
            }

            // Handle wallet balance deduction/refund when payment method is wallet
            if ($paymentMethod === 'wallet') {
                $invoice = $this->invoiceRepository->findById($payment->invoice_id);
                if ($invoice) {
                    $invoice->load('order.customer');
                    
                    if ($invoice->order && $invoice->order->customer) {
                        $customer = $invoice->order->customer;
                        $wallet = Wallet::where('customer_id', $customer->id)->first();
                        
                        if ($wallet) {
                            // If payment status changed to 'completed', deduct amount
                            if (isset($updateData['status']) && $updateData['status'] === 'completed' && $oldStatus !== 'completed') {
                                $newBalance = max(0, $wallet->balance - $payment->amount);
                                $wallet->update(['balance' => $newBalance]);
                            }
                            // If payment status changed from 'completed' to something else, refund amount
                            elseif (isset($updateData['status']) && $updateData['status'] !== 'completed' && $oldStatus === 'completed') {
                                $newBalance = $wallet->balance + $payment->amount;
                                $wallet->update(['balance' => $newBalance]);
                            }
                        }
                    }
                }
            }

            // Update invoice and order if payment status is completed and invoice is fully paid
            if (isset($updateData['status']) && $updateData['status'] === 'completed') {
                $invoice = $this->invoiceRepository->findById($payment->invoice_id);
                if ($invoice) {
                    // Calculate total paid including this payment
                    $totalPaid = Payment::where('invoice_id', $invoice->id)
                        ->where('status', 'completed')
                        ->sum('amount');
                    
                    // If total paid equals or exceeds amount_due, mark invoice as paid
                    if ($totalPaid >= $invoice->amount_due) {
                        // Update invoice status and paid_at in Kuwait timezone
                        $this->invoiceRepository->update($invoice->id, [
                            'paid_at' => now('Asia/Kuwait'),
                            'status' => 'paid',
                        ]);
                    }
                }
            }

            DB::commit();

            $paymentJustCompleted = isset($updateData['status']) && $updateData['status'] === 'completed' && $oldStatus !== 'completed';

            // ERP: online_link when this update marks payment completed and invoice is fully paid
            if ($paymentJustCompleted) {
                $paymentForInvoice = $this->paymentRepository->findById($id);
                if ($paymentForInvoice) {
                    $invoiceAfter = $this->invoiceRepository->findById($paymentForInvoice->invoice_id);
                    if ($invoiceAfter && $invoiceAfter->status === 'paid') {
                        $invoiceAfter->load('order');
                        if ($invoiceAfter->order && $invoiceAfter->order->payment_method === 'online_link') {
                            DispatchErpOrderJob::dispatchAfterResponse($invoiceAfter->order->id);
                        }
                        if ($invoiceAfter->customer_subscription_id) {
                            app(\App\Services\Subscription\SubscriptionPurchaseService::class)->activateFromPaidInvoice($invoiceAfter);
                        }
                    }
                }
            }

            // Reload with relationships
            $payment = $this->paymentRepository->findById($id);
            $payment->load([
                'invoice.order.customer',
                'invoice.order.charity',
                'invoice.order.offer',
                'invoice.order.items.product',
                'invoice.order.items.variant',
                'invoice.order.customerAddress',
                'creator',
            ]);

            // Log activity
            logAdminActivity('updated', 'Payment', $id);

            return $this->updatedResponse(new PaymentResource($payment), 'Payment updated successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse('Failed to update payment: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Remove the specified payment from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $deleted = $this->paymentRepository->delete($id);

        if (!$deleted) {
            return $this->notFoundResponse('Payment not found');
        }

        // Log activity
        logAdminActivity('deleted', 'Payment', $id);

        return $this->deletedResponse('Payment deleted successfully');
    }

    /**
     * Cancel a pending payment.
     * Only payments with 'pending' status can be cancelled.
     * When the payment has an Ottu session, cancel it on the gateway first.
     */
    public function cancelPayment(int $id): JsonResponse
    {
        $payment = $this->paymentRepository->findById($id);

        if (!$payment) {
            return $this->notFoundResponse('Payment not found');
        }

        if ($payment->status !== Payment::STATUS_PENDING) {
            return $this->errorResponse(
                'Only pending payments can be cancelled. Current status: ' . $payment->status,
                400
            );
        }

        try {
            $sessionId = trim((string) ($payment->track_id ?? ''));
            $gateway = strtolower((string) ($payment->gateway ?? ''));

            if ($sessionId !== '' && ($gateway === '' || $gateway === 'ottu')) {
                $gatewayResult = $this->ottuService->cancelPaymentSession($sessionId);

                if (!$gatewayResult['success']) {
                    return $this->errorResponse(
                        'Failed to cancel payment on gateway: ' . ($gatewayResult['error'] ?? 'Unknown error'),
                        400
                    );
                }
            }

            DB::beginTransaction();

            $payment = $this->paymentRepository->update($id, [
                'status' => Payment::STATUS_CANCELLED,
                'payment_link' => null,
            ]);

            if (!$payment) {
                DB::rollBack();
                return $this->errorResponse('Failed to cancel payment', 500);
            }

            DB::commit();

            // Reload with relationships
            $payment = $this->paymentRepository->findById($id);
            $payment->load([
                'invoice.order.customer',
                'invoice.order.charity',
                'invoice.order.items.product',
                'invoice.order.items.variant',
                'creator',
            ]);

            // Log activity
            logAdminActivity('cancelled', 'Payment', $id);

            return $this->updatedResponse(new PaymentResource($payment), 'Payment cancelled successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse('Failed to cancel payment: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Handle payment success redirect from Ottu (browser callback).
     * Never trust the redirect alone: verify HMAC when present and always
     * check the transaction status with the Ottu API. The success page is
     * shown only when the gateway confirms the transaction is paid (see
     * resolvePaymentOutcomeState); a verified payment is applied to the
     * invoice before that, and any application failure is logged for
     * webhook/admin-sync follow-up.
     */
    public function success(Request $request): JsonResponse|View|RedirectResponse
    {
        $sessionId = trim((string) ($request->query('session_id') ?? $request->input('session_id') ?? ''));
        $orderNo = $request->query('order_no') ?? $request->input('order_no');
        $redirectParams = $request->query();

        Log::info('Ottu success redirect received', [
            'session_id' => $sessionId,
            'order_no' => $orderNo,
            'has_signature' => array_key_exists('signature', $redirectParams),
        ]);

        if ($sessionId === '') {
            Log::warning('Ottu success redirect: missing session_id');

            // No session to verify with Ottu, but the webhook may already have
            // marked the invoice paid — resolve the order so DB state decides.
            $order = $this->resolveOrderFromCallback($request);
            $order?->load('invoice');
            $outcome = $this->resolvePaymentOutcomeState($request, $order, null, null);

            if ($this->isWebsiteOrderNumber($orderNo) && !$request->expectsJson()) {
                return redirect()->away($this->websitePaymentRedirectUrl($outcome === 'paid', $request, $orderNo));
            }

            return $this->renderPaymentCallbackResponse($request, $order, $outcome);
        }

        if (!$this->ottuService->verifyRedirectParams($redirectParams)) {
            Log::warning('Ottu success redirect: invalid HMAC signature (will still verify via Ottu API)', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
            ]);
        }

        $processedOrder = null;
        $statusResult = null;
        $processResult = null;

        try {
            $statusResult = $this->ottuService->getPaymentStatusWithRetries($sessionId);
            if ($statusResult['is_success']) {
                $effectiveOrderNo = $statusResult['requested_order_id'] ?? $orderNo;
                $receiptId = is_array($redirectParams['pg_params'] ?? null)
                    ? ($redirectParams['pg_params']['receipt_no'] ?? null)
                    : null;

                $referenceNumber = $request->query('reference_number') ?? $request->input('reference_number');
                if (is_string($referenceNumber) && trim($referenceNumber) !== '') {
                    $statusResult['reference_number'] = trim($referenceNumber);
                    if (empty($statusResult['payment_id'])) {
                        $statusResult['payment_id'] = trim($referenceNumber);
                    }
                }

                $processResult = $this->ottuPaymentProcessor->processVerifiedPayment(
                    $sessionId,
                    $statusResult,
                    $receiptId,
                    $effectiveOrderNo
                );
                $processedOrder = $processResult['order'] ?? null;

                if (!($processResult['processed'] ?? false)) {
                    Log::error('Ottu success redirect: gateway success but payment not applied', [
                        'session_id' => $sessionId,
                        'order_no' => $orderNo,
                        'reason' => $processResult['reason'] ?? null,
                    ]);
                }
            } else {
                Log::info('Ottu success redirect: payment not successful at gateway', [
                    'session_id' => $sessionId,
                    'order_no' => $orderNo,
                    'gateway_status_raw' => $statusResult['gateway_status_raw'] ?? null,
                    'is_failed' => $statusResult['is_failed'] ?? false,
                ]);
            }
        } catch (\Exception $e) {
            Log::warning('Ottu success redirect: payment verification failed', [
                'session_id' => $sessionId,
                'order_no' => $orderNo,
                'message' => $e->getMessage(),
            ]);
        }

        $order = $processedOrder ?? $this->resolveOrderFromCallback($request);

        if (!$order && $orderNo) {
            $fulfilledCheckout = OrderCheckout::query()
                ->where('order_number', $orderNo)
                ->whereNotNull('order_id')
                ->first();
            if ($fulfilledCheckout) {
                $order = $this->orderRepository->findById((int) $fulfilledCheckout->order_id);
            }
        }

        $orderNumber = $order?->order_number ?? $orderNo;

        if (!$order) {
            $outcome = $this->resolvePaymentOutcomeState($request, null, $statusResult, $processResult);

            if ($this->isWebsiteOrderNumber($orderNumber) && !$request->expectsJson()) {
                return redirect()->away($this->websitePaymentRedirectUrl($outcome === 'paid', $request, $orderNumber));
            }

            if ($request->expectsJson() && $outcome !== 'paid') {
                return $this->errorResponse('Order not found', 404);
            }

            return $this->renderPaymentCallbackResponse($request, null, $outcome);
        }

        $order->load('invoice');
        $outcome = $this->resolvePaymentOutcomeState(
            $request,
            $order,
            $statusResult ?? null,
            $processResult
        );

        return $this->renderPaymentCallbackResponse($request, $order, $outcome);
    }

    /**
     * Decide the browser-redirect outcome: 'paid', 'pending' or 'failed'.
     * 'paid' (success page) requires confirmation from the payment gateway
     * itself: either the invoice is already paid in our DB, or the Ottu API
     * status check for this session confirms the transaction is paid
     * ($statusResult comes from getPaymentStatusWithRetries, never from the
     * redirect). Redirect params alone can never produce 'paid'. If Ottu
     * confirms paid but local processing has not applied it yet, the customer
     * still sees success — the webhook/admin sync applies it — and the
     * failure is logged by the caller. If Ottu does not confirm paid, the
     * outcome is 'pending' (confirmation may still arrive via webhook) or
     * 'failed'.
     *
     * @param  array{is_success?: bool, is_failed?: bool, requested_order_id?: string|null}|null  $statusResult
     * @param  array{processed?: bool, payment_status?: string}|null  $processResult
     */
    protected function resolvePaymentOutcomeState(
        Request $request,
        ?Order $order,
        ?array $statusResult = null,
        ?array $processResult = null
    ): string {
        if ($order && !$order->relationLoaded('invoice')) {
            $order->load('invoice');
        }

        // Database state is the strongest signal.
        if ($order?->invoice?->status === 'paid') {
            return 'paid';
        }

        // Payment-gateway check: Ottu's API confirms this transaction is paid
        // (and does not also report it failed). This is the customer's money
        // outcome, so show the success page even if local processing is still
        // catching up (webhook/admin sync will settle the invoice; any
        // processing failure was already logged in success()). When the API
        // names its order, it must be this order (allowing the -P… suffix
        // Ottu links carry) — a paid session for another order must not show
        // success for this one.
        $gatewayPaid = $statusResult !== null
            && ($statusResult['is_success'] ?? false)
            && !($statusResult['is_failed'] ?? false);
        if ($gatewayPaid) {
            $gatewayOrderNo = $statusResult['requested_order_id'] ?? null;
            if (!$gatewayOrderNo || !$order || $this->isSameOrderNumber((string) $gatewayOrderNo, $order->order_number)) {
                return 'paid';
            }
        }

        // When an (unpaid) invoice exists, a completed payment row / process
        // result is not enough: the invoice is only settled once its amount
        // due is covered, so fall through to 'pending' below.
        $hasUnpaidInvoice = $order !== null && $order->invoice !== null;

        $sessionId = trim((string) ($request->query('session_id') ?? $request->input('session_id') ?? ''));

        if (!$hasUnpaidInvoice) {
            if ($sessionId !== '') {
                $referenceNumber = $request->query('reference_number') ?? $request->input('reference_number');
                $payment = $this->ottuPaymentProcessor->findOttuPayment(
                    $sessionId,
                    is_string($referenceNumber) ? $referenceNumber : null
                );
                if ($payment && $payment->status === Payment::STATUS_COMPLETED) {
                    return 'paid';
                }
            }

            // processResult indicates we successfully applied the payment
            // (subscription/service/checkout flows resolved without an order).
            if (($processResult['processed'] ?? false)
                && ($processResult['payment_status'] ?? null) === Payment::STATUS_COMPLETED) {
                return 'paid';
            }
        }

        // Gateway did not confirm paid for this order/session. A recorded
        // completed payment that does not cover the invoice, an ambiguous
        // gateway status (success and failed reported together), or an
        // inconclusive verification (API lagging behind the redirect) is
        // 'pending' — the webhook or an admin sync-payment may still apply
        // it. Telling the customer to pay again here risks a double charge.
        if (($processResult['payment_status'] ?? null) === Payment::STATUS_COMPLETED) {
            return 'pending';
        }

        if ($statusResult !== null && ($statusResult['is_success'] ?? false)) {
            return 'pending';
        }

        if ($statusResult !== null && ($statusResult['is_failed'] ?? false)) {
            return 'failed';
        }

        // Verification was inconclusive (no/pending gateway status, API error,
        // missing session). Redirect params may only downgrade to 'failed' or
        // keep 'pending' — they can never upgrade to 'paid'.
        $result = strtolower(trim((string) ($request->query('result') ?? $request->input('result') ?? '')));
        $state = strtolower(trim((string) ($request->query('state') ?? $request->input('state') ?? '')));

        $successValues = ['success', 'paid', 'captured', 'completed', 'approved'];
        $failedValues = ['failed', 'canceled', 'cancelled', 'error', 'declined', 'voided', 'expired'];

        if (in_array($result, $failedValues, true) || in_array($state, $failedValues, true)) {
            return 'failed';
        }

        if (in_array($result, $successValues, true) || in_array($state, $successValues, true)) {
            return 'pending';
        }

        // With a session the gateway may still confirm via webhook; without
        // any signal there is nothing to confirm against.
        return $sessionId !== '' ? 'pending' : 'failed';
    }

    /**
     * Whether an Ottu order_no refers to a local order number, allowing for
     * the `-P{YmdHis}{random}` suffix appended to Ottu order numbers when a
     * payment link is generated (e.g. CALS-2026-017453-P20261217103100AB12).
     */
    protected function isSameOrderNumber(string $gatewayOrderNo, string $orderNumber): bool
    {
        $normalize = static fn (string $number): string => preg_replace('/-P[A-Za-z0-9]+$/', '', trim($number)) ?? trim($number);

        return $normalize($gatewayOrderNo) === $normalize($orderNumber);
    }

    /**
     * Render payment redirect UI/JSON from invoice state (webhook + API are source of truth).
     * $outcome is 'paid' | 'pending' | 'failed' (see resolvePaymentOutcomeState).
     */
    protected function renderPaymentCallbackResponse(Request $request, ?\App\Models\Order $order, string $outcome): JsonResponse|View|RedirectResponse
    {
        $orderNumber = $order?->order_number
            ?? $request->query('order_no')
            ?? $request->input('order_no');

        if ($this->isWebsiteOrderNumber($orderNumber) && !$request->expectsJson()) {
            return redirect()->away($this->websitePaymentRedirectUrl($outcome === 'paid', $request, $orderNumber));
        }

        $invoiceStatus = $order?->invoice?->status ?? 'pending';

        if (!$request->expectsJson()) {
            return match ($outcome) {
                'paid' => view('payment-success', ['order_number' => $orderNumber]),
                'pending' => view('payment-pending', ['order_number' => $orderNumber]),
                default => view('payment-failed', ['order_number' => $orderNumber]),
            };
        }

        return response()->json([
            'success' => $outcome === 'paid',
            'status' => $outcome === 'paid' ? 'paid' : 'pending',
            'order_number' => $orderNumber,
            'invoice_status' => $invoiceStatus,
            'message' => match ($outcome) {
                'paid' => 'Payment completed successfully.',
                'pending' => 'Payment is being confirmed. Please do not pay again; your order will update shortly. Contact support if you were charged and it does not update.',
                default => 'Payment not confirmed. Please wait or contact support if you were charged.',
            },
        ], 200);
    }

    protected function isWebsiteOrderNumber(?string $orderNumber): bool
    {
        $orderNumber = strtoupper(trim((string) ($orderNumber ?? '')));

        return $orderNumber !== '' && str_starts_with($orderNumber, 'WEB-');
    }

    protected function websitePaymentRedirectUrl(bool $showSuccess, Request $request, ?string $orderNumber = null): string
    {
        $baseUrl = $showSuccess
            ? (string) config('services.ottu.website_return_url', '')
            : (string) config('services.ottu.website_cancel_url', '');

        if ($baseUrl === '') {
            return url('/');
        }

        $query = array_filter([
            'order_no' => $orderNumber ?? $request->query('order_no') ?? $request->input('order_no'),
            'session_id' => $request->query('session_id') ?? $request->input('session_id'),
            'status' => $showSuccess ? 'paid' : 'failed',
        ], static fn ($value) => $value !== null && $value !== '');

        if ($query === []) {
            return $baseUrl;
        }

        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl . $separator . http_build_query($query);
    }

    /**
     * Handle payment cancellation callback from Ottu (UI-only: never create/update Payment or mark invoice paid).
     * When opened in browser (no JSON Accept), returns HTML failed page; otherwise JSON.
     */
    public function cancel(Request $request): JsonResponse|View|RedirectResponse
    {
        $order = $this->resolveOrderFromCallback($request);
        $orderNumber = $order?->order_number
            ?? $request->query('order_no')
            ?? $request->input('order_no');

        if ($this->isWebsiteOrderNumber($orderNumber) && !$request->expectsJson()) {
            return redirect()->away($this->websitePaymentRedirectUrl(false, $request, $orderNumber));
        }

        if (!$order) {
            if (!$request->expectsJson()) {
                return view('payment-failed', ['order_number' => null]);
            }
            return $this->errorResponse('Order not found', 404);
        }
        $order->load('invoice');
        $invoice = $order->invoice;
        $invoiceStatus = $invoice ? $invoice->status : 'pending';

        if (!$request->expectsJson()) {
            return view('payment-failed', ['order_number' => $order->order_number]);
        }
        return $this->successResponse([
            'success' => true,
            'status' => 'failed',
            'order_number' => $order->order_number,
            'invoice_status' => $invoiceStatus,
        ]);
    }

    /**
     * Handle payment notification/webhook from Ottu.
     * Verifies HMAC signature, persists raw payload, verifies via getPaymentStatus, then updates Payment/Invoice.
     * Must return HTTP 200 for Ottu to redirect the customer to redirect_url.
     */
    public function notification(Request $request): JsonResponse
    {
        $payload = $request->all();
        $sessionId = $payload['session_id'] ?? null;
        $orderNo = $payload['order_no'] ?? null;
        $result = $payload['result'] ?? null;
        $state = $payload['state'] ?? null;

        Log::info('Ottu webhook received', [
            'session_id' => $sessionId,
            'order_no' => $orderNo,
            'result' => $result,
            'state' => $state,
        ]);

        // Ottu only redirects the payer to redirect_url when this endpoint returns HTTP 200 quickly.
        // Success already works; failed/canceled needs the same fast ACK + async processing.
        ProcessOttuWebhookJob::dispatch($payload)->afterResponse();

        return response()->json(['message' => 'Webhook acknowledged'], 200);
    }

    /**
     * Resolve order from callback params (success/cancel). Used only to read status; never trust to update DB.
     */
    protected function resolveOrderFromCallback(Request $request): ?\App\Models\Order
    {
        $orderNumber = $request->query('order_no') ?? $request->input('order_no')
            ?? $request->query('requested_order_id') ?? $request->input('requested_order_id');
        $orderIdParam = $request->query('order_id') ?? $request->input('order_id');
        $sessionId = $request->query('session_id') ?? $request->input('session_id');

        if ($orderNumber) {
            $order = $this->orderRepository->findByOrderNumber($orderNumber);
            if ($order) {
                return $order;
            }

            $checkout = OrderCheckout::query()
                ->where('order_number', $orderNumber)
                ->whereNotNull('order_id')
                ->first();
            if ($checkout?->order_id) {
                return $this->orderRepository->findById((int) $checkout->order_id);
            }
        }
        if ($orderIdParam && is_numeric($orderIdParam) && (int) $orderIdParam > 0 && (int) $orderIdParam < 100000) {
            $order = $this->orderRepository->findById((int) $orderIdParam);
            if ($order) {
                return $order;
            }

            $checkout = OrderCheckout::query()->find((int) $orderIdParam);
            if ($checkout?->order_id) {
                return $this->orderRepository->findById((int) $checkout->order_id);
            }
        }
        if ($sessionId) {
            $referenceNumber = $request->query('reference_number') ?? $request->input('reference_number');
            $payment = $this->ottuPaymentProcessor->findOttuPayment(
                $sessionId,
                is_string($referenceNumber) ? $referenceNumber : null
            );
            if ($payment) {
                if ($payment->order_checkout_id) {
                    $checkout = OrderCheckout::query()->find($payment->order_checkout_id);
                    if ($checkout?->order_id) {
                        return $this->orderRepository->findById((int) $checkout->order_id);
                    }
                }

                if ($payment->invoice_id) {
                    $invoice = $this->invoiceRepository->findById($payment->invoice_id);
                    if ($invoice && $invoice->order_id) {
                        return $this->orderRepository->findById($invoice->order_id);
                    }
                }
            }
        }
        return null;
    }

    /**
     * Handle wallet charge payment success callback from Ottu.
     * When opened in browser, returns HTML success page; otherwise JSON.
     * SECURITY: Requires session_id and verifies payment status before crediting wallet.
     */
    public function walletChargeSuccess(Request $request): JsonResponse|View
    {
        $reference = $request->query('order_no')
            ?? $request->query('requested_order_id')
            ?? $this->extractWalletChargeReference($request->query('reference'));

        $sessionId = $request->query('session_id');

        Log::info('Wallet charge success callback received', ['reference' => $reference, 'session_id' => $sessionId, 'all_params' => $request->query()]);

        // SECURITY: Require session_id to prevent unauthorized wallet top-ups
        if (!$sessionId) {
            Log::warning('Wallet charge success: missing session_id - rejecting request', ['reference' => $reference]);
            if (!$request->expectsJson()) {
                return view('payment-failed', ['order_number' => null]);
            }
            return $this->errorResponse('Payment verification failed: missing session_id', 400);
        }

        $payment = $this->walletChargeService->findByReference($reference ?? '');
        if (!$payment) {
            if (!$request->expectsJson()) {
                return view('payment-failed', ['order_number' => null]);
            }
            return $this->errorResponse('Wallet charge not found', 404);
        }

        // SECURITY: Always verify payment status with gateway before crediting
        // wallet (poll briefly — the API can lag behind the browser redirect).
        // The success page is shown only when the gateway confirms paid.
        try {
            $statusResult = $this->ottuService->getPaymentStatusWithRetries($sessionId);
            if ($statusResult['is_success']) {
                $this->walletChargeService->processSuccess($payment);
            } else {
                Log::warning('Wallet charge success: payment not successful according to gateway', [
                    'session_id' => $sessionId,
                    'reference' => $reference,
                    'gateway_status' => $statusResult['gateway_status_raw'] ?? null,
                ]);
                if (!$request->expectsJson()) {
                    return view('payment-failed', ['order_number' => $payment->reference]);
                }
                return $this->errorResponse('Payment was not successful', 400);
            }
        } catch (\Exception $e) {
            Log::error('Wallet charge success: payment verification failed - NOT crediting wallet', [
                'session_id' => $sessionId,
                'reference' => $reference,
                'message' => $e->getMessage(),
            ]);
            if (!$request->expectsJson()) {
                return view('payment-failed', ['order_number' => $payment->reference]);
            }
            return $this->errorResponse('Payment verification failed: ' . $e->getMessage(), 500);
        }

        if (!$request->expectsJson()) {
            return view('payment-success', ['order_number' => $payment->reference]);
        }
        return $this->successResponse([
            'reference' => $payment->reference,
            'status' => $payment->fresh()->status,
            'message' => 'Wallet charge processed successfully',
        ], 'Payment processed successfully');
    }

    /**
     * Handle wallet charge payment cancellation callback from Ottu.
     * When opened in browser, returns HTML failed page; otherwise JSON.
     */
    public function walletChargeCancel(Request $request): JsonResponse|View
    {
        $reference = $request->query('order_no')
            ?? $request->query('requested_order_id')
            ?? $this->extractWalletChargeReference($request->query('reference'));

        Log::info('Wallet charge cancel callback received', ['reference' => $reference]);

        $payment = $this->walletChargeService->findByReference($reference ?? '');
        if ($payment) {
            $this->walletChargeService->processCancel($payment);
        }

        if (!$request->expectsJson()) {
            return view('payment-failed', ['order_number' => $reference]);
        }
        return $this->successResponse([
            'reference' => $reference,
            'message' => 'Wallet charge was cancelled',
        ], 'Payment was cancelled');
    }

    /**
     * Handle wallet charge payment notification/webhook from Ottu.
     * Verifies HMAC signature and processes wallet charge based on result/state.
     */
    public function walletChargeNotification(Request $request): JsonResponse
    {
        $payload = $request->all();

        Log::info('Ottu wallet charge webhook received', [
            'order_no' => $payload['order_no'] ?? null,
            'result' => $payload['result'] ?? null,
            'state' => $payload['state'] ?? null,
        ]);

        ProcessOttuWalletChargeWebhookJob::dispatch($payload)->afterResponse();

        return response()->json(['message' => 'Webhook acknowledged'], 200);
    }

    /**
     * Extract clean wallet charge reference (WCH-YYYY-NNNNNN) from param that may have ? or & appended by gateway
     */
    protected function extractWalletChargeReference(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }
        $cleaned = preg_split('/[?&]/', $value)[0] ?? $value;
        return trim($cleaned) ?: null;
    }

    /**
     * Generate unique payment number
     *
     * @return string
     */
    protected function generatePaymentNumber(): string
    {
        $year = date('Y');
        $pattern = 'PAY-' . $year . '-%';
        
        // Find the last payment number with this pattern
        $lastPayment = Payment::where('payment_number', 'LIKE', $pattern)
            ->orderBy('payment_number', 'desc')
            ->first();
        
        // Extract sequence number from last payment
        $sequence = 1;
        if ($lastPayment) {
            // Extract the sequence part (last 6 digits after the year)
            $parts = explode('-', $lastPayment->payment_number);
            if (count($parts) === 3 && isset($parts[2])) {
                $sequence = (int) $parts[2] + 1;
            }
        }
        
        // Format: PAY-YEAR-000001 (6 digits with leading zeros)
        return sprintf('PAY-%s-%06d', $year, $sequence);
    }
}

