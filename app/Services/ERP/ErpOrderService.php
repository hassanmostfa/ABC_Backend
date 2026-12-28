<?php

namespace App\Services\ERP;

use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Setting;
use App\Models\SubscriptionOrder;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ErpOrderService
{
    public const DEFAULT_EMPLOYEE_CODE = '200992';

    private const ERP_PRICE_DECIMALS = 6;

    /** OrderStatusID values accepted by /API/Order/EditOrder. */
    private const ERP_ORDER_STATUS_PENDING = 2;
    private const ERP_ORDER_STATUS_PROCESSING = 3;
    private const ERP_ORDER_STATUS_CANCELLED = 13;

    /** @var list<string> */
    private const ERP_PRICE_FIELDS = ['DeliveryValue', 'NetTotal', 'GrossTotal', 'TotalTax', 'TotalDiscount', 'price', 'discountAmount', 'taxAmount'];

    private string $baseUrl;
    private string $username;
    private string $password;
    private int $timeout;
    private int $connectTimeout;
    private int $retries;
    private int $retrySleepMs;
    private bool $logFailedPayload;
    private string $driver;
    private string $curlPath;

    public function __construct()
    {
        $this->baseUrl  = rtrim(config('services.erp.url', ''), '/');
        $this->username = config('services.erp.username', '');
        $this->password = config('services.erp.password', '');
        $this->timeout  = (int) config('services.erp.timeout', 30);
        $this->connectTimeout = (int) config('services.erp.connect_timeout', 10);
        $this->retries = (int) config('services.erp.retries', 2);
        $this->retrySleepMs = (int) config('services.erp.retry_sleep_ms', 1000);
        $this->logFailedPayload = (bool) config('services.erp.log_failed_payload', false);
        $this->driver = (string) config('services.erp.driver', 'stream');
        $this->curlPath = (string) config('services.erp.curl_path', 'curl');
    }

    /**
     * Send an order to the ERP via POST /API/Order/SendOrder (same URL as configured ERP base; order data as JSON body).
     *
     * @param  Order  $order  Must have items.variant and invoice loaded (or will be eager-loaded here).
     * @return array  ['success' => bool, 'status' => int|null, 'body' => mixed, 'error' => string|null]
     */
    public function sendOrder(Order $order): array
    {
        if (!$order->relationLoaded('items')) {
            $order->load('items.variant');
        } elseif ($order->items->isNotEmpty() && !$order->items->first()->relationLoaded('variant')) {
            $order->load('items.variant');
        }

        if (!$order->relationLoaded('invoice')) {
            $order->load('invoice');
        }

        if (!$order->relationLoaded('customer')) {
            $order->load('customer');
        }

        if (!$order->relationLoaded('charity')) {
            $order->load('charity');
        }

        $order->loadMissing([
            'invoice.payments',
            'customerAddress.country',
            'customerAddress.governorate',
            'customerAddress.area',
            'createdBy',
        ]);

        $payload  = $this->normalizeOrderPayloadPrices($this->buildPayload($order));
        $endpoint = $this->buildEndpoint('/API/Order/SendOrder');

        return $this->request($endpoint, $this->buildSendOrderRequestOptions($payload, [
            'action'       => 'SendOrder',
            'order_number' => $order->order_number,
            'items_count'  => is_array($payload['allItems'] ?? null) ? count($payload['allItems']) : 0,
        ]));
    }

    /**
     * Send a subscription order to the ERP via POST /API/Order/SendOrder.
     *
     * @param  SubscriptionOrder  $order  Must have items.productVariant and customerSubscription loaded.
     * @return array  ['success' => bool, 'status' => int|null, 'body' => mixed, 'error' => string|null]
     */
    public function sendSubscriptionOrder(SubscriptionOrder $order): array
    {
        if (!$order->relationLoaded('items')) {
            $order->load('items.productVariant');
        } elseif ($order->items->isNotEmpty() && !$order->items->first()->relationLoaded('productVariant')) {
            $order->load('items.productVariant');
        }

        if (!$order->relationLoaded('customer')) {
            $order->load('customer');
        }

        if (!$order->relationLoaded('customerSubscription')) {
            $order->load('customerSubscription.subscription.offer.charity');
        }

        $order->loadMissing('customerSubscription.invoice.payments');

        $payload  = $this->normalizeOrderPayloadPrices($this->buildSubscriptionOrderPayload($order));
        $endpoint = $this->buildEndpoint('/API/Order/SendOrder');

        return $this->request($endpoint, $this->buildSendOrderRequestOptions($payload, [
            'action'       => 'SendSubscriptionOrder',
            'order_number' => $order->order_number,
            'items_count'  => is_array($payload['allItems'] ?? null) ? count($payload['allItems']) : 0,
        ]));
    }

    /**
     * Send a raw order payload directly to ERP SendOrder endpoint.
     *
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, status: int|null, body: mixed, error: string|null}
     */
    public function sendRawOrder(array $payload): array
    {
        $endpoint = $this->buildEndpoint('/API/Order/SendOrder');
        $payload = $this->normalizeOrderPayloadPrices($payload);

        return $this->request($endpoint, $this->buildSendOrderRequestOptions($payload, [
            'action'       => 'SendOrderRaw',
            'order_number' => $payload['OrderNumber'] ?? null,
            'items_count'  => is_array($payload['allItems'] ?? null) ? count($payload['allItems']) : 0,
        ]));
    }

    /**
     * After a new order is created: send to ERP for cash on delivery or wallet only.
     * Logs on failure; does not throw.
     */
    public function dispatchAfterCashOrWalletOrderCreated(Order $order): void
    {
        if (!in_array($order->payment_method, ['cash', 'wallet', 'credit'], true)) {
            return;
        }

        $order->loadMissing(['items.variant', 'invoice', 'customer', 'charity']);

        $result = $this->pushOrder($order);
        if (!$result['success']) {
            Log::channel('erp')->warning('ERP push failed after cash/wallet order created or edited', [
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'action'       => $result['action'] ?? null,
                'error'        => $result['error'],
                'http_status'  => $result['status'],
            ]);
        } else {
            $order->update(['is_sent_to_erp' => true]);
        }
    }

    /**
     * Send a new order (SendOrder) or, when the ERP already has it, push the edit (EditOrder).
     *
     * @return array{success: bool, status: int|null, body: mixed, error: string|null, action: string}
     */
    public function pushOrder(Order $order): array
    {
        if ($order->is_sent_to_erp) {
            return array_merge($this->editOrder($order), ['action' => 'EditOrder']);
        }

        return array_merge($this->sendOrder($order), ['action' => 'SendOrder']);
    }

    /**
     * Update an order the ERP already has via POST /API/Order/EditOrder.
     *
     * @param  Order  $order  Must have items.variant and invoice loaded (or will be eager-loaded here).
     * @return array{success: bool, status: int|null, body: mixed, error: string|null}
     */
    public function editOrder(Order $order): array
    {
        $order->loadMissing(['items.variant', 'invoice.payments', 'customer', 'customerAddress.country', 'customerAddress.governorate', 'customerAddress.area']);

        $statusId = $this->resolveErpOrderStatusIdForEdit($order);
        if ($statusId === null) {
            return [
                'success' => false,
                'status'  => null,
                'body'    => null,
                'error'   => 'Order status "' . $order->status . '" has no ERP status id for EditOrder.',
            ];
        }

        $payload  = $this->normalizeOrderPayloadPrices($this->buildEditPayload($order, $statusId));
        $endpoint = $this->buildEndpoint('/API/Order/EditOrder');

        return $this->request($endpoint, $this->buildSendOrderRequestOptions($payload, [
            'action'       => 'EditOrder',
            'order_number' => $order->order_number,
            'items_count'  => is_array($payload['allItems'] ?? null) ? count($payload['allItems']) : 0,
        ]));
    }

    /**
     * Payload for /API/Order/EditOrder.
     *
     * @return array<string, mixed>
     */
    private function buildEditPayload(Order $order, int $statusId): array
    {
        return [
            'OrderNumber'         => $order->order_number,
            'LPO'                 => $this->resolveLpo($order),
            'Notes'               => $this->resolveNotes($order),
            'PaymentMethodTypeID' => $this->resolvePaymentMethodTypeId($order),
            'Salesmode'           => $this->resolveSalesMode($order),
            'OrderStatusID'       => $statusId,
            ...$this->resolveOrderHeaderTotals($order),
            'allItems'            => $this->buildItems($order),
        ];
    }

    /**
     * ERP OrderStatusID for EditOrder: pending 2, processing 3, cancelled 13.
     */
    private function resolveErpOrderStatusId(Order $order): ?int
    {
        return match (strtolower(trim((string) $order->status))) {
            'pending'    => self::ERP_ORDER_STATUS_PENDING,
            'processing' => self::ERP_ORDER_STATUS_PROCESSING,
            'cancelled'  => self::ERP_ORDER_STATUS_CANCELLED,
            default      => null,
        };
    }

    /**
     * Prefer the device's live pending/processing status when pushing EditOrder so item
     * edits do not overwrite the ERP workflow. Cancelled always uses local status.
     */
    private function resolveErpOrderStatusIdForEdit(Order $order): ?int
    {
        if (strtolower(trim((string) $order->status)) === 'cancelled') {
            return self::ERP_ORDER_STATUS_CANCELLED;
        }

        try {
            $result = $this->getOrderStatus((string) $order->order_number);
            $erpLocalStatus = $result['local_status'] ?? null;
            if (($result['success'] ?? false) && in_array($erpLocalStatus, ['pending', 'processing'], true)) {
                if ($order->status !== $erpLocalStatus) {
                    $order->status = $erpLocalStatus;
                    $order->save();
                }

                return $erpLocalStatus === 'processing'
                    ? self::ERP_ORDER_STATUS_PROCESSING
                    : self::ERP_ORDER_STATUS_PENDING;
            }
        } catch (\Throwable $e) {
            Log::channel('erp')->warning('Failed to fetch ERP status before EditOrder', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'message' => $e->getMessage(),
            ]);
        }

        return $this->resolveErpOrderStatusId($order);
    }

    /**
     * After a local order is cancelled: if it was already on the device, push EditOrder with OrderStatusID 13.
     * Used by recreate-cash (cancel old order) and normal cancel. Logs on failure; does not throw.
     */
    public function dispatchAfterOrderCancelled(Order $order): void
    {
        if ($order->status !== 'cancelled') {
            return;
        }

        if (!$order->is_sent_to_erp) {
            return;
        }

        $order->loadMissing([
            'items.variant',
            'invoice.payments',
            'customer',
            'customerAddress.country',
            'customerAddress.governorate',
            'customerAddress.area',
        ]);

        $result = $this->editOrder($order);
        if (!$result['success']) {
            Log::channel('erp')->warning('ERP EditOrder failed after order cancelled', [
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'error'        => $result['error'],
                'http_status'  => $result['status'],
            ]);
        }
    }

    /**
     * Manually resend an order to ERP (e.g. after automatic send failed).
     *
     * @return array{success: bool, message: string, order?: Order, erp_status?: int|null, erp_response?: mixed, error?: string|null}
     */
    public function resendOrder(Order $order): array
    {
        $validation = $this->validateOrderForErpSend($order);
        if (!$validation['eligible']) {
            return ['success' => false, 'message' => $validation['message']];
        }

        $order->loadMissing(['items.variant', 'invoice', 'customer', 'charity']);

        $result = $this->sendOrder($order);

        if (!$result['success']) {
            Log::channel('erp')->warning('ERP SendOrder failed on manual resend', [
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'error'        => $result['error'],
                'http_status'  => $result['status'],
            ]);

            return [
                'success'      => false,
                'message'      => $result['error'] ?? 'Failed to send order to ERP',
                'erp_status'   => $result['status'],
                'erp_response' => $result['body'],
                'error'        => $result['error'],
            ];
        }

        $order->update(['is_sent_to_erp' => true]);

        return [
            'success'      => true,
            'message'      => 'Order sent to ERP successfully',
            'order'        => $order->fresh(),
            'erp_status'   => $result['status'],
            'erp_response' => $result['body'],
        ];
    }

    /**
     * After an online_link order's invoice is fully paid: send to ERP.
     * Logs on failure; does not throw.
     */
    public function dispatchAfterOnlineInvoicePaid(Order $order): void
    {
        if ($order->payment_method !== 'online_link') {
            return;
        }

        $order->loadMissing(['items.variant', 'invoice', 'customer', 'charity']);

        $invoice = $order->invoice;
        if (!$invoice || $invoice->status !== 'paid') {
            return;
        }

        $result = $this->pushOrder($order);
        if (!$result['success']) {
            Log::channel('erp')->warning('ERP push failed after online invoice paid', [
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'action'       => $result['action'] ?? null,
                'error'        => $result['error'],
                'http_status'  => $result['status'],
            ]);
        } else {
            $order->update(['is_sent_to_erp' => true]);
        }
    }

    /**
     * GET request to the ERP API (same base URL and Basic Auth as SendOrder).
     *
     * @param  string  $path  Path after base URL, e.g. "/API/Order/SomeEndpoint" or "API/Order/SomeEndpoint"
     * @param  array<string, scalar|array|null>  $query  Query string parameters
     * @return array{success: bool, status: int|null, body: mixed, error: string|null}
     */
    public function get(string $path, array $query = []): array
    {
        $endpoint = $this->buildEndpoint($path);

        return $this->request($endpoint, [
            'query' => $query,
            'log_context' => [
                'action' => 'GET',
                'path'   => $path,
                'query'  => $query,
            ],
        ]);
    }

    /**
     * ERP → local order status mapping.
     *
     * @var array<string, string>
     */
    public const ERP_STATUS_MAP = [
        'scheduled' => 'processing',
        'delivered' => 'completed',
        'cancelled' => 'cancelled',
        'canceled'  => 'cancelled',
        'pending'   => 'pending',
        'rejected'  => 'rejected',
    ];

    /**
     * ERP → local subscription_orders.status mapping.
     *
     * @var array<string, string>
     */
    public const SUBSCRIPTION_ERP_STATUS_MAP = [
        'scheduled' => 'processing',
        'shipped'   => 'shipped',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
        'canceled'  => 'cancelled',
        'pending'   => 'pending',
        'rejected'  => 'rejected',
    ];

    /**
     * Fetch order status from ERP: GET /API/Order/GetOrderStatus?OrderNumber=...
     *
     * @return array{
     *   success: bool,
     *   status: int|null,
     *   body: mixed,
     *   error: string|null,
     *   erp_status: string|null,
     *   local_status: string|null
     * }
     */
    public function getOrderStatus(string $orderNumber, ?array $statusMap = null): array
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return [
                'success' => false,
                'status' => null,
                'body' => null,
                'error' => 'Order number is required',
                'erp_status' => null,
                'local_status' => null,
            ];
        }

        $result = $this->get('/API/Order/GetOrderStatus', [
            'OrderNumber' => $orderNumber,
        ]);

        $erpStatus = $this->extractErpOrderStatus($result['body'] ?? null, $statusMap, $orderNumber);
        $localStatus = $this->mapErpStatusToLocal($erpStatus, $statusMap);
        // GetOrderStatus returns the delivery status as a string in "status".
        // evaluateErpBusinessResponse treats non-numeric status as success when HTTP is OK.
        if ($result['success'] && $erpStatus === null) {
            return [
                'success' => false,
                'status' => $result['status'],
                'body' => $result['body'],
                'error' => 'ERP response did not include a recognized order status',
                'erp_status' => null,
                'local_status' => null,
            ];
        }

        return array_merge($result, [
            'erp_status' => $erpStatus,
            'local_status' => $localStatus,
        ]);
    }

    /**
     * Map ERP status string to a local status value.
     *
     * @param  array<string, string>|null  $statusMap
     */
    public function mapErpStatusToLocal(?string $erpStatus, ?array $statusMap = null): ?string
    {
        if ($erpStatus === null || trim($erpStatus) === '') {
            return null;
        }

        $key = strtolower(trim($erpStatus));
        $map = $statusMap ?? self::ERP_STATUS_MAP;

        return $map[$key] ?? null;
    }

    /**
     * Sync a single local order status from ERP.
     *
     * @return array{
     *   success: bool,
     *   message: string,
     *   updated: bool,
     *   order?: Order,
     *   previous_status?: string,
     *   erp_status?: string|null,
     *   local_status?: string|null,
     *   erp_response?: mixed,
     *   erp_http_status?: int|null
     * }
     */
    public function syncOrderStatusFromErp(Order $order): array
    {
        try {
            $result = $this->getOrderStatus($order->order_number);

            if (!$result['success']) {
                return [
                    'success' => false,
                    'message' => $result['error'] ?? 'Failed to fetch order status from ERP',
                    'updated' => false,
                    'erp_status' => $result['erp_status'] ?? null,
                    'local_status' => $result['local_status'] ?? null,
                    'erp_response' => $result['body'] ?? null,
                    'erp_http_status' => $result['status'] ?? null,
                ];
            }

            $erpStatus = $result['erp_status'];
            $localStatus = $result['local_status'];

            if ($localStatus === null) {
                return [
                    'success' => false,
                    'message' => 'Unsupported ERP status: ' . ($erpStatus ?? 'unknown'),
                    'updated' => false,
                    'order' => $order,
                    'previous_status' => $order->status,
                    'erp_status' => $erpStatus,
                    'local_status' => null,
                    'erp_response' => $result['body'],
                    'erp_http_status' => $result['status'],
                ];
            }

            $previousStatus = $order->status;
            $erpData = $this->extractErpOrderPayloadData($result['body'] ?? null);

            $updateData = $this->buildOrderUpdateFromErpData($order, $localStatus, $erpData);

            if ($updateData === []) {
                return [
                    'success' => true,
                    'message' => 'Order already up to date with ERP',
                    'updated' => false,
                    'order' => $order,
                    'previous_status' => $previousStatus,
                    'erp_status' => $erpStatus,
                    'local_status' => $localStatus,
                    'erp_response' => $result['body'],
                    'erp_http_status' => $result['status'],
                ];
            }

            $order->update($updateData);

            Log::channel('erp')->info('Order synced from ERP', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'previous_status' => $previousStatus,
                'erp_status' => $erpStatus,
                'local_status' => $localStatus,
                'updated_fields' => array_keys($updateData),
            ]);

            $statusChanged = array_key_exists('status', $updateData);

            return [
                'success' => true,
                'message' => $statusChanged
                    ? 'Order status updated from ERP'
                    : 'Order delivery details updated from ERP',
                'updated' => true,
                'order' => $order->fresh(),
                'previous_status' => $previousStatus,
                'erp_status' => $erpStatus,
                'local_status' => $localStatus,
                'erp_response' => $result['body'],
                'erp_http_status' => $result['status'],
            ];
        } finally {
            $this->markErpStatusSynced($order);
        }
    }

    /**
     * Build local order fields to update from ERP GetOrderStatus payload.
     *
     * @param  array<string, mixed>  $erpData
     * @return array<string, mixed>
     */
    private function buildOrderUpdateFromErpData(Order $order, string $localStatus, array $erpData): array
    {
        $updateData = [];

        if (!$order->is_sent_to_erp) {
            $updateData['is_sent_to_erp'] = true;
        }

        if ($order->status !== $localStatus) {
            $updateData['status'] = $localStatus;
        }

        // Only update delivery when ERP provides a valid scheduleDate; otherwise keep current values.
        $schedule = $this->parseErpScheduleDate($erpData['scheduleDate'] ?? $erpData['schedule_date'] ?? null);
        if ($schedule !== null) {
            if ((string) ($order->delivery_date?->format('Y-m-d') ?? '') !== $schedule['date']) {
                $updateData['delivery_date'] = $schedule['date'];
            }
            if ((string) ($order->delivery_time ?? '') !== $schedule['time']) {
                $updateData['delivery_time'] = $schedule['time'];
            }
        }

        $invoiceNo = $erpData['invoiceNo'] ?? $erpData['invoice_no'] ?? null;
        if (is_string($invoiceNo) || is_numeric($invoiceNo)) {
            $invoiceNo = trim((string) $invoiceNo);
            if ($invoiceNo !== '' && (string) ($order->erp_invoice_no ?? '') !== $invoiceNo) {
                $updateData['erp_invoice_no'] = $invoiceNo;
            }
        }

        return $updateData;
    }

    /**
     * Build subscription order fields to update from ERP GetOrderStatus payload.
     *
     * @param  array<string, mixed>  $erpData
     * @return array<string, mixed>
     */
    private function buildSubscriptionOrderUpdateFromErpData(
        SubscriptionOrder $order,
        string $localStatus,
        array $erpData
    ): array {
        $updateData = [];

        if ($order->status !== $localStatus) {
            $updateData['status'] = $localStatus;
        }

        $schedule = $this->parseErpScheduleDate($erpData['scheduleDate'] ?? $erpData['schedule_date'] ?? null);
        if ($schedule !== null) {
            if ((string) ($order->scheduled_delivery_date?->format('Y-m-d') ?? '') !== $schedule['date']) {
                $updateData['scheduled_delivery_date'] = $schedule['date'];
            }
        }

        return $updateData;
    }

    public function syncSubscriptionOrderStatusFromErp(SubscriptionOrder $order): array
    {
        try {
            $result = $this->getOrderStatus($order->order_number, self::SUBSCRIPTION_ERP_STATUS_MAP);

            if (!$result['success']) {
                return [
                    'success' => false,
                    'message' => $result['error'] ?? 'Failed to fetch order status from ERP',
                    'updated' => false,
                    'erp_status' => $result['erp_status'] ?? null,
                    'local_status' => $result['local_status'] ?? null,
                    'erp_response' => $result['body'] ?? null,
                    'erp_http_status' => $result['status'] ?? null,
                ];
            }

            $erpStatus = $result['erp_status'];
            $localStatus = $result['local_status'];

            if ($localStatus === null) {
                return [
                    'success' => false,
                    'message' => 'Unsupported ERP status: ' . ($erpStatus ?? 'unknown'),
                    'updated' => false,
                    'order' => $order,
                    'previous_status' => $order->status,
                    'erp_status' => $erpStatus,
                    'local_status' => null,
                    'erp_response' => $result['body'],
                    'erp_http_status' => $result['status'],
                ];
            }

            $previousStatus = $order->status;
            $erpData = $this->extractErpOrderPayloadData($result['body'] ?? null);

            $updateData = $this->buildSubscriptionOrderUpdateFromErpData($order, $localStatus, $erpData);

            if ($updateData === []) {
                return [
                    'success' => true,
                    'message' => 'Subscription order already up to date with ERP',
                    'updated' => false,
                    'order' => $order,
                    'previous_status' => $previousStatus,
                    'erp_status' => $erpStatus,
                    'local_status' => $localStatus,
                    'erp_response' => $result['body'],
                    'erp_http_status' => $result['status'],
                ];
            }

            $order->update($updateData);

            Log::channel('erp')->info('Subscription order synced from ERP', [
                'subscription_order_id' => $order->id,
                'order_number' => $order->order_number,
                'previous_status' => $previousStatus,
                'erp_status' => $erpStatus,
                'local_status' => $localStatus,
                'updated_fields' => array_keys($updateData),
            ]);

            $statusChanged = array_key_exists('status', $updateData);

            return [
                'success' => true,
                'message' => $statusChanged
                    ? 'Subscription order status updated from ERP'
                    : 'Subscription order delivery details updated from ERP',
                'updated' => true,
                'order' => $order->fresh(),
                'previous_status' => $previousStatus,
                'erp_status' => $erpStatus,
                'local_status' => $localStatus,
                'erp_response' => $result['body'],
                'erp_http_status' => $result['status'],
            ];
        } finally {
            $this->markErpStatusSynced($order);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractErpOrderPayloadData(mixed $body): array
    {
        if (!is_array($body)) {
            return [];
        }

        if (isset($body['data']) && is_array($body['data'])) {
            return $body['data'];
        }

        return $body;
    }

    /**
     * @return array{date: string, time: string}|null
     */
    private function parseErpScheduleDate(mixed $scheduleDate): ?array
    {
        if (!is_string($scheduleDate) || trim($scheduleDate) === '') {
            return null;
        }

        $scheduleDate = trim($scheduleDate);

        try {
            $parsed = \Carbon\Carbon::parse($scheduleDate);
        } catch (\Throwable) {
            return null;
        }

        // Ignore ERP placeholder dates.
        if ((int) $parsed->year < 2000) {
            return null;
        }

        return [
            'date' => $parsed->format('Y-m-d'),
            'time' => $parsed->format('H:i:s'),
        ];
    }

    /**
     * Sync ERP-sent regular and subscription orders from ERP.
     * Regular & subscription: pending/processing only.
     * Eligible regular orders: is_sent_to_erp or erp_invoice_no set.
     *
     * @return array{
     *   checked: int,
     *   updated: int,
     *   unchanged: int,
     *   failed: int,
     *   limit: int,
     *   eligible_total: int,
     *   orders: array<string, mixed>,
     *   subscription_orders: array<string, mixed>,
     *   results: list<array<string, mixed>>
     * }
     */
    public function syncPendingAndProcessingOrderStatuses(?int $limit = null): array
    {
        $orders = $this->syncRegularOrderStatusesFromErp($limit);
        $subscriptionOrders = $this->syncSubscriptionOrderStatusesFromErp($limit);

        return [
            'checked' => $orders['checked'] + $subscriptionOrders['checked'],
            'updated' => $orders['updated'] + $subscriptionOrders['updated'],
            'unchanged' => $orders['unchanged'] + $subscriptionOrders['unchanged'],
            'failed' => $orders['failed'] + $subscriptionOrders['failed'],
            'limit' => $orders['limit'],
            'eligible_total' => $orders['eligible_total'] + $subscriptionOrders['eligible_total'],
            'orders' => $orders,
            'subscription_orders' => $subscriptionOrders,
            'results' => array_merge(
                array_map(
                    fn (array $row) => array_merge($row, ['order_type' => 'order']),
                    $orders['results']
                ),
                array_map(
                    fn (array $row) => array_merge($row, ['order_type' => 'subscription_order']),
                    $subscriptionOrders['results']
                ),
            ),
        ];
    }

    /**
     * @return array{
     *   checked: int,
     *   updated: int,
     *   unchanged: int,
     *   failed: int,
     *   limit: int,
     *   eligible_total: int,
     *   results: list<array<string, mixed>>
     * }
     */
    private function syncRegularOrderStatusesFromErp(?int $limit = null): array
    {
        $limit = max(1, $limit ?? (int) config('services.erp.status_sync_limit', 50));

        $baseQuery = Order::query()
            ->where(function ($query) {
                $query->where('is_sent_to_erp', true)
                    ->orWhereNotNull('erp_invoice_no');
            })
            ->whereIn('status', ['pending', 'processing']);

        return $this->runErpStatusSyncBatch(
            $this->fetchNextErpStatusSyncOrders($baseQuery, $limit),
            fn (Order $order) => $this->syncOrderStatusFromErp($order),
            $limit,
            (clone $baseQuery)->count()
        );
    }

    /**
     * @return array{
     *   checked: int,
     *   updated: int,
     *   unchanged: int,
     *   failed: int,
     *   limit: int,
     *   eligible_total: int,
     *   results: list<array<string, mixed>>
     * }
     */
    private function syncSubscriptionOrderStatusesFromErp(?int $limit = null): array
    {
        $limit = max(1, $limit ?? (int) config('services.erp.status_sync_limit', 50));

        $baseQuery = SubscriptionOrder::query()
            ->whereNotNull('sent_to_erp_at')
            ->whereIn('status', ['pending', 'processing']);

        return $this->runErpStatusSyncBatch(
            $this->fetchNextErpStatusSyncOrders($baseQuery, $limit),
            fn (SubscriptionOrder $order) => $this->syncSubscriptionOrderStatusFromErp($order),
            $limit,
            (clone $baseQuery)->count()
        );
    }

    private function runErpStatusSyncBatch(
        iterable $orders,
        callable $syncCallback,
        int $limit,
        int $eligibleTotal
    ): array {
        $summary = [
            'checked' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'failed' => 0,
            'limit' => $limit,
            'eligible_total' => $eligibleTotal,
            'results' => [],
        ];

        foreach ($orders as $order) {
            $summary['checked']++;
            $result = $syncCallback($order);

            $entry = [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'success' => $result['success'],
                'updated' => $result['updated'],
                'previous_status' => $result['previous_status'] ?? $order->status,
                'erp_status' => $result['erp_status'] ?? null,
                'local_status' => $result['local_status'] ?? null,
                'message' => $result['message'],
            ];

            $summary['results'][] = $entry;

            if (!$result['success']) {
                $summary['failed']++;
                continue;
            }

            if ($result['updated']) {
                $summary['updated']++;
            } else {
                $summary['unchanged']++;
            }
        }

        return $summary;
    }

    private function fetchNextErpStatusSyncOrders($baseQuery, int $limit)
    {
        return (clone $baseQuery)
            ->orderByRaw('erp_status_synced_at IS NULL DESC')
            ->orderBy('erp_status_synced_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Record that an ERP status sync attempt ran for this order.
     */
    private function markErpStatusSynced(Order|SubscriptionOrder $order): void
    {
        $now = now();

        if ($order->erp_status_synced_at && $order->erp_status_synced_at->gte($now->copy()->subMinute())) {
            return;
        }

        $order->forceFill(['erp_status_synced_at' => $now])->saveQuietly();
    }

    /**
     * Pull ERP order status string from response body.
     */
    private function extractErpOrderStatus(mixed $body, ?array $statusMap = null, ?string $orderNumber = null): ?string
    {
        if (!is_array($body)) {
            return null;
        }

        $candidates = [
            $body['status'] ?? null,
            $body['Status'] ?? null,
            $body['orderStatus'] ?? null,
            $body['OrderStatus'] ?? null,
            $body['data']['status'] ?? null,
            $body['data']['Status'] ?? null,
            $body['result']['status'] ?? null,
            $body['Result']['status'] ?? null,
        ];

        $unrecognized = [];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) && !is_numeric($candidate)) {
                continue;
            }

            $value = trim((string) $candidate);
            if ($value === '' || is_numeric($value)) {
                // Numeric business codes (e.g. -1 / 0) are not delivery statuses.
                continue;
            }

            if ($this->mapErpStatusToLocal($value, $statusMap) !== null) {
                return $value;
            }

            $unrecognized[strtolower($value)] = $value;
        }

        if ($unrecognized !== []) {
            Log::channel('erp')->warning('Unrecognized ERP order status (not in status map)', [
                'order_number' => $orderNumber,
                'erp_statuses' => array_values($unrecognized),
                'known_statuses' => array_keys($statusMap ?? self::ERP_STATUS_MAP),
                'body' => $body,
            ]);
        }

        return null;
    }


    private function request(string $url, array $options = []): array
    {
        $method = strtoupper($options['method'] ?? 'GET');
        $logContext = array_merge(['method' => $method, 'url' => $url], $options['log_context'] ?? []);
        unset($options['log_context']);

        $query       = $options['query'] ?? [];
        $json        = $options['json'] ?? null;
        $body        = $options['body'] ?? null;
        $logPayload  = $options['log_payload'] ?? $json;
        unset($options['method'], $options['query'], $options['json'], $options['body'], $options['log_payload']);

        // Laravel HTTP client often hangs against this ERP host on GET.
        // Prefer stream/curl (same approach as WarehouseStockService).
        if ($method === 'GET') {
            if ($this->driver === 'curl') {
                return $this->finalizeDriverResponse(
                    $this->requestUsingCurlBinary($url, $query, $logContext),
                    $logContext
                );
            }

            if ($this->driver === 'stream') {
                return $this->finalizeDriverResponse(
                    $this->requestUsingPhpStream($url, $query, $logContext),
                    $logContext
                );
            }
        }

        $maxAttempts = max(1, $this->retries + 1);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $requestStats = [];

            try {
                if ($this->shouldLogFailedPayload($method, $logPayload, $body)) {
                    Log::channel('erp')->info('ERP outbound payload', array_merge($logContext, [
                        'attempt'      => $attempt,
                        'max_attempts' => $maxAttempts,
                        'payload'      => $logPayload,
                        'payload_wire' => is_string($body) ? $body : null,
                    ]));
                }

                $pending = Http::withBasicAuth($this->username, $this->password)
                    ->connectTimeout($this->connectTimeout)
                    ->timeout($this->timeout)
                    ->withHeaders([
                        'Connection' => 'close',
                        'Expect' => '',
                    ])
                    ->withOptions([
                        'version' => 1.1,
                        'curl' => [
                            CURLOPT_FORBID_REUSE => true,
                            CURLOPT_FRESH_CONNECT => true,
                        ],
                        'on_stats' => function (TransferStats $stats) use (&$requestStats): void {
                            $handlerStats = $stats->getHandlerStats();

                            $requestStats = [
                                'effective_uri'      => (string) $stats->getEffectiveUri(),
                                'total_time_sec'     => $stats->getTransferTime(),
                                'primary_ip'         => $handlerStats['primary_ip'] ?? null,
                                'primary_port'       => $handlerStats['primary_port'] ?? null,
                                'local_ip'           => $handlerStats['local_ip'] ?? null,
                                'local_port'         => $handlerStats['local_port'] ?? null,
                                'connect_time_sec'   => $handlerStats['connect_time'] ?? null,
                                'starttransfer_sec'  => $handlerStats['starttransfer_time'] ?? null,
                                'pretransfer_sec'    => $handlerStats['pretransfer_time'] ?? null,
                                'uploaded_bytes'     => $handlerStats['size_upload'] ?? null,
                                'downloaded_bytes'   => $handlerStats['size_download'] ?? null,
                            ];
                        },
                    ])
                    ->acceptJson();

                if ($method === 'POST' && is_string($body)) {
                    $response = $pending->withBody($body, 'application/json')->post($url);
                } elseif ($method === 'POST' && is_array($json)) {
                    $response = $pending->asJson()->post($url, $json);
                } else {
                    $response = $pending->get($url, $query);
                }

                $responseBody = $response->json() ?? $response->body();
                $businessResult = $this->evaluateErpBusinessResponse($response->status(), $responseBody);
                $success = $businessResult['success'];

                Log::channel('erp')->info('ERP ' . ($logContext['action'] ?? 'GET'), array_merge($logContext, [
                    'http_status'   => $response->status(),
                    'success'       => $success,
                    'attempt'       => $attempt,
                    'max_attempts'  => $maxAttempts,
                    'stats'         => $requestStats,
                    'response'      => $responseBody,
                ]));

                return [
                    'success' => $success,
                    'status'  => $response->status(),
                    'body'    => $responseBody,
                    'error'   => $businessResult['error'],
                ];
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $isLastAttempt = $attempt >= $maxAttempts;

                Log::channel('erp')->{$isLastAttempt ? 'error' : 'warning'}(
                    $isLastAttempt ? 'ERP connection error' : 'ERP connection error, retrying',
                    array_merge($logContext, [
                        'attempt'      => $attempt,
                        'max_attempts' => $maxAttempts,
                        'stats'        => $requestStats,
                        'message'      => $e->getMessage(),
                    ])
                );

                if ($isLastAttempt) {
                    if ($this->shouldLogFailedPayload($method, $logPayload, $body)) {
                        Log::channel('erp')->warning('ERP final failed payload', array_merge($logContext, [
                            'attempt'      => $attempt,
                            'max_attempts' => $maxAttempts,
                            'payload'      => $logPayload,
                            'payload_wire' => is_string($body) ? $body : null,
                        ]));
                    }

                    return [
                        'success' => false,
                        'status'  => null,
                        'body'    => null,
                        'error'   => 'ERP connection error: ' . $e->getMessage(),
                    ];
                }

                if ($this->retrySleepMs > 0) {
                    usleep($this->retrySleepMs * 1000);
                }
            } catch (\Throwable $e) {
                Log::channel('erp')->error('ERP request error', array_merge($logContext, [
                    'attempt'      => $attempt,
                    'max_attempts' => $maxAttempts,
                    'stats'        => $requestStats,
                    'message'      => $e->getMessage(),
                ]));

                return [
                    'success' => false,
                    'status'  => null,
                    'body'    => null,
                    'error'   => $e->getMessage(),
                ];
            }
        }

        return [
            'success' => false,
            'status'  => null,
            'body'    => null,
            'error'   => 'ERP request failed unexpectedly before execution.',
        ];
    }

    /**
     * @param  array{success: bool, status: int|null, body: mixed, error: string|null}  $result
     * @param  array<string, mixed>  $logContext
     * @return array{success: bool, status: int|null, body: mixed, error: string|null}
     */
    private function finalizeDriverResponse(array $result, array $logContext): array
    {
        if (!$result['success']) {
            return $result;
        }

        $businessResult = $this->evaluateErpBusinessResponse(
            (int) ($result['status'] ?? 0),
            $result['body']
        );

        if (!$businessResult['success']) {
            Log::channel('erp')->warning('ERP business rejection', array_merge($logContext, [
                'http_status' => $result['status'],
                'error' => $businessResult['error'],
                'response' => $result['body'],
            ]));
        }

        return [
            'success' => $businessResult['success'],
            'status' => $result['status'],
            'body' => $result['body'],
            'error' => $businessResult['error'],
        ];
    }

    /**
     * @param  array<string, scalar|array|null>  $query
     * @param  array<string, mixed>  $logContext
     * @return array{success: bool, status: int|null, body: mixed, error: string|null}
     */
    private function requestUsingCurlBinary(string $url, array $query, array $logContext): array
    {
        if (!function_exists('exec')) {
            return [
                'success' => false,
                'status' => null,
                'body' => null,
                'error' => 'PHP exec function is disabled; cannot run curl binary.',
            ];
        }

        $fullUrl = $url;
        if ($query !== []) {
            $fullUrl .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $command = implode(' ', [
            escapeshellcmd($this->curlPath),
            '-sS',
            '--connect-timeout',
            escapeshellarg((string) $this->connectTimeout),
            '--max-time',
            escapeshellarg((string) $this->timeout),
            '-H',
            escapeshellarg('Accept: application/json'),
            '-u',
            escapeshellarg($this->username . ':' . $this->password),
            '-w',
            escapeshellarg("\n%{http_code}"),
            escapeshellarg($fullUrl),
        ]);

        $startedAt = microtime(true);
        $output = [];
        $exitCode = 0;

        exec($command . ' 2>&1', $output, $exitCode);

        $durationMs = round((microtime(true) - $startedAt) * 1000, 2);
        $statusLine = array_pop($output);
        $rawBody = trim(implode("\n", $output));
        $status = is_numeric($statusLine) ? (int) $statusLine : null;
        $body = json_decode($rawBody, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $body = $rawBody !== '' ? $rawBody : null;
        }

        $success = $exitCode === 0 && $status !== null && $status >= 200 && $status < 300;

        Log::channel('erp')->info('ERP GET curl', array_merge($logContext, [
            'http_status' => $status,
            'success' => $success,
            'exit_code' => $exitCode,
            'duration_ms' => $durationMs,
            'query' => $query,
            'response' => $body,
        ]));

        return [
            'success' => $success,
            'status' => $status,
            'body' => $body,
            'error' => $success ? null : 'ERP curl request failed with exit code ' . $exitCode,
        ];
    }

    private function requestUsingPhpStream(string $url, array $query, array $logContext): array
    {
        if (!ini_get('allow_url_fopen')) {
            return [
                'success' => false,
                'status' => null,
                'body' => null,
                'error' => 'PHP allow_url_fopen is disabled; cannot run stream request.',
            ];
        }

        $fullUrl = $url;
        if ($query !== []) {
            $fullUrl .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($this->username . ':' . $this->password),
            'Connection: close',
        ];

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                'protocol_version' => 1.1,
            ],
        ]);

        $startedAt = microtime(true);
        $rawBody = @file_get_contents($fullUrl, false, $context);
        $durationMs = round((microtime(true) - $startedAt) * 1000, 2);
        $status = $this->resolveStreamStatus($http_response_header ?? []);

        if ($rawBody === false) {
            $error = error_get_last();

            Log::channel('erp')->error('ERP GET stream failed', array_merge($logContext, [
                'http_status' => $status,
                'duration_ms' => $durationMs,
                'query' => $query,
                'error' => $error['message'] ?? 'Unknown stream request error',
            ]));

            return [
                'success' => false,
                'status' => $status,
                'body' => null,
                'error' => $error['message'] ?? 'Unknown stream request error',
            ];
        }

        $body = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $body = $rawBody !== '' ? $rawBody : null;
        }

        $success = $status !== null && $status >= 200 && $status < 300;

        Log::channel('erp')->info('ERP GET stream', array_merge($logContext, [
            'http_status' => $status,
            'success' => $success,
            'duration_ms' => $durationMs,
            'query' => $query,
            'response' => $body,
        ]));

        return [
            'success' => $success,
            'status' => $status,
            'body' => $body,
            'error' => $success ? null : 'ERP stream request failed with HTTP ' . ($status ?? 'unknown'),
        ];
    }

    /**
     * @param  array<int, string>  $headers
     */
    private function resolveStreamStatus(array $headers): ?int
    {
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    private function shouldLogFailedPayload(string $method, mixed $payload, ?string $body = null): bool
    {
        return $this->logFailedPayload && $method === 'POST' && (is_array($payload) || is_string($body));
    }

    private function buildSendOrderRequestOptions(array $payload, array $logContext): array
    {
        $body = $this->encodeOrderPayloadJson($payload);

        return [
            'method'      => 'POST',
            'body'        => $body,
            'log_payload' => $payload,
            'log_context' => array_merge($logContext, [
                'payload_bytes' => strlen($body),
            ]),
        ];
    }

    /**
     * Encode order payload so price fields appear as JSON numbers with 4 decimals (e.g. 0.7500).
     *
     * @param  array<string, mixed>  $payload
     */
    private function encodeOrderPayloadJson(array $payload): string
    {
        return $this->encodeJsonValue($payload);
    }

    private function encodeJsonValue(mixed $value, ?string $key = null): string
    {
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }

            if (array_is_list($value)) {
                return '[' . implode(',', array_map(fn ($item) => $this->encodeJsonValue($item), $value)) . ']';
            }

            $pairs = [];
            foreach ($value as $entryKey => $entryValue) {
                $pairs[] = json_encode((string) $entryKey, JSON_UNESCAPED_UNICODE)
                    . ':' . $this->encodeJsonValue($entryValue, (string) $entryKey);
            }

            return '{' . implode(',', $pairs) . '}';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if ($key !== null && in_array($key, self::ERP_PRICE_FIELDS, true) && is_numeric($value)) {
            return number_format(round((float) $value, self::ERP_PRICE_DECIMALS), self::ERP_PRICE_DECIMALS, '.', '');
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE) ?: 'null';
    }

    private function buildEndpoint(string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return $this->baseUrl . $path;
    }

    /**
     * @return array{eligible: bool, message: string}
     */
    private function validateOrderForErpSend(Order $order): array
    {
        if ($order->status === 'cancelled') {
            return ['eligible' => false, 'message' => 'Cancelled orders cannot be sent to ERP.'];
        }

        if ($order->is_sent_to_erp) {
            return ['eligible' => false, 'message' => 'Order was already sent to ERP.'];
        }

        if (!in_array($order->payment_method, ['cash', 'wallet', 'online_link', 'credit'], true)) {
            return ['eligible' => false, 'message' => 'Order payment method is not supported for ERP.'];
        }

        if ($order->payment_method === 'online_link') {
            $order->loadMissing('invoice');
            if (!$order->invoice || $order->invoice->status !== 'paid') {
                return ['eligible' => false, 'message' => 'Online orders can only be sent to ERP after the invoice is paid.'];
            }
        }

        $order->loadMissing('items');
        if ($order->items->isEmpty()) {
            return ['eligible' => false, 'message' => 'Order has no items.'];
        }

        return ['eligible' => true, 'message' => ''];
    }

    /**
     * Build the ERP payload from the order.
     */
    private function buildPayload(Order $order): array
    {
        $orderDate    = $order->created_at ? $order->created_at->toDateString() : now()->toDateString();
        $deliveryDate = $order->delivery_date ? $order->delivery_date->toDateString() : $orderDate;

        return [
            'OrderNumber'   => $order->order_number,
            'OrderDate'     => $orderDate,
            'DeliveryDate'  => $deliveryDate,
            'CustomerCode'  => $this->resolveCustomerCode($order),
            'EmployeeCode'  => $this->resolveEmployeeCode($order),
            'LPO'           => $this->resolveLpo($order),
            'Notes'         => $this->resolveNotes($order),
            'PaymentMethodTypeID' => $this->resolvePaymentMethodTypeId($order),
            'Salesmode'     => $this->resolveSalesMode($order),
            ...$this->resolveOrderHeaderTotals($order),
            'allItems'      => $this->buildItems($order),
        ];
    }

    /**
     * Header totals from the order invoice (SendOrder and EditOrder).
     *
     * @return array{DeliveryValue: float, NetTotal: float, GrossTotal: float, TotalTax: float, TotalDiscount: float}
     */
    private function resolveOrderHeaderTotals(Order $order): array
    {
        $invoice     = $order->invoice;
        $deliveryFee = $invoice ? (float) $invoice->delivery_fee : 0.00;
        $amountDue   = $invoice ? (float) $invoice->amount_due : 0.00;
        $taxAmount   = $invoice ? (float) $invoice->tax_amount : 0.00;

        return [
            'DeliveryValue' => $this->formatErpPrice($deliveryFee),
            'NetTotal'      => $this->formatErpPrice($amountDue - $taxAmount),
            'GrossTotal'    => $this->formatErpPrice($amountDue),
            'TotalTax'      => $this->formatErpPrice($taxAmount),
            'TotalDiscount' => $this->formatErpPrice(0),
        ];
    }

    /**
     * Build the ERP payload from a subscription order.
     */
    private function buildSubscriptionOrderPayload(SubscriptionOrder $order): array
    {
        $orderDate    = $order->created_at ? $order->created_at->toDateString() : now()->toDateString();
        $deliveryDate = $order->scheduled_delivery_date 
            ? $order->scheduled_delivery_date->toDateString() 
            : $orderDate;

        $totalAmount = $this->resolveSubscriptionErpOrderTotal($order);
        $deliveryFee = 0.00; // Subscription orders typically don't have delivery fees

        return [
            'OrderNumber'   => $order->order_number,
            'OrderDate'     => $orderDate,
            'DeliveryDate'  => $deliveryDate,
            'DeliveryValue' => $this->formatErpPrice($deliveryFee),
            'CustomerCode'  => $this->resolveSubscriptionCustomerCode($order),
            'EmployeeCode'  => '1000', // Subscription orders use app employee code
            'LPO'           => $this->resolveSubscriptionLpo($order),
            'Notes'         => $this->resolveSubscriptionNotes($order),
            'NetTotal'      => $this->formatErpPrice($totalAmount),
            'GrossTotal'    => $this->formatErpPrice($totalAmount),
            'TotalTax'      => $this->formatErpPrice(0),
            'TotalDiscount' => $this->formatErpPrice(0),
            'allItems'      => $this->buildSubscriptionItems($order, $totalAmount),
        ];
    }

    private function resolveSubscriptionErpOrderTotal(SubscriptionOrder $order): float
    {
        $resolved = $order->resolvedTotalAmount();
        $order->loadMissing('customerSubscription.subscription');

        $customerSubscription = $order->customerSubscription;
        $subscription = $customerSubscription?->subscription;

        if (!$customerSubscription || !$subscription || $subscription->discount_type !== 'free_months') {
            return $resolved;
        }

        $freeMonths = (int) ($subscription->discount_free_months ?? 0);
        if ($freeMonths <= 0) {
            return $resolved;
        }

        $totalOrders = (int) ($customerSubscription->total_orders ?? 0);
        $paidTotal = round((float) ($customerSubscription->total_amount ?? 0), 3);
        if ($totalOrders <= 0 || $paidTotal <= 0) {
            return $resolved;
        }

        $baseOrderAmount = round($paidTotal / $totalOrders, 3);
        $orderSequence = (int) ($order->order_sequence ?? 0);

        if ($orderSequence === $totalOrders) {
            $remainder = round($paidTotal - ($baseOrderAmount * max(0, $totalOrders - 1)), 3);
            return max(0.0, $remainder);
        }

        return max(0.0, $baseOrderAmount);
    }

    /**
     * ERP LPO: payment track_id when the invoice is paid (e.g. gateway track ID).
     */
    private function resolveLpo(Order $order): string
    {
        $invoice = $order->invoice;
        if (!$invoice || $invoice->status !== 'paid') {
            return '';
        }

        $payments = $invoice->relationLoaded('payments')
            ? $invoice->payments
            : $invoice->payments()->get();

        // An order paid through more than one link (e.g. extra payment after an edit) sends every
        // reference oldest first, separated by spaces only (no hyphen).
        $trackIds = $payments
            ->where('status', 'completed')
            ->sortBy('id')
            ->map(fn ($p) => trim((string) ($p->track_id ?? '')))
            ->filter(fn (string $t) => $t !== '')
            ->unique()
            ->values();

        return $trackIds->implode(' ');
    }

    /**
     * ERP EmployeeCode: admin employee_code when order was created by an admin;
     * app orders use 1000; website orders use 2000.
     */
    private function resolveEmployeeCode(Order $order): string
    {
        $adminId = $this->resolveAdminIdForOrder($order);
        if ($adminId !== null) {
            return $this->getEmployeeCodeByAdminId($adminId);
        }

        $orderNumber = strtoupper(trim((string) ($order->order_number ?? '')));

        if (str_starts_with($orderNumber, 'APP-')) {
            return '1000';
        }

        if (str_starts_with($orderNumber, 'WEB-')) {
            return '2000';
        }

        return self::DEFAULT_EMPLOYEE_CODE;
    }

    private function resolveAdminIdForOrder(Order $order): ?int
    {
        if ($order->created_by_id && $this->isAdminCreatorType($order->created_by_type)) {
            return (int) $order->created_by_id;
        }

        $order->loadMissing('createdBy');
        if ($order->createdBy instanceof Admin) {
            return (int) $order->createdBy->id;
        }

        return null;
    }

    private function isAdminCreatorType(?string $type): bool
    {
        if ($type === null || $type === '') {
            return false;
        }

        return $type === Admin::class || str_ends_with($type, '\\Admin');
    }

    /**
     * Look up the ERP employee code for the given admin ID.
     * Returns the default fallback code when the admin is not found or has no code set.
     */
    public function getEmployeeCodeByAdminId(int $adminId): string
    {
        $admin = Admin::find($adminId);
        $employeeCode = trim((string) ($admin?->employee_code ?? ''));

        return $employeeCode !== '' ? $employeeCode : self::DEFAULT_EMPLOYEE_CODE;
    }

    /**
     * ERP Notes: one field per line (LTR-friendly, no Unicode bidi marks).
     */
    private function resolveNotes(Order $order): string
    {
        $order->loadMissing('customer');
        $customerName = trim((string) ($order->customer?->name ?? ''));

        $parts = [];
        if ($customerName !== '') {
            $parts[] = $this->noteField('الاسم', $customerName);
        }

        $direct = trim((string) ($order->address ?? ''));
        if ($direct !== '') {
            $parts[] = $this->noteField('العنوان', $direct);
            return $this->formatNotes($parts, $order);
        }

        $order->loadMissing('customerAddress.country', 'customerAddress.governorate', 'customerAddress.area');
        $addr = $order->customerAddress;
        if ($addr) {
            if ($governorateName = $this->localizedArabicName($addr->governorate)) {
                $parts[] = $this->noteField('محافظة', $governorateName);
            }
            if ($areaName = $this->localizedArabicName($addr->area)) {
                $parts[] = $this->noteField('منطقة', $areaName);
            }
            if (!empty($addr->block)) {
                $parts[] = $this->noteField('قطعة', (string) $addr->block);
            }
            if (!empty($addr->street)) {
                $parts[] = $this->noteField('شارع', (string) $addr->street);
            }
            if (!empty($addr->building_name)) {
                $parts[] = $this->noteField('مبنى', (string) $addr->building_name);
            }
            if (!empty($addr->apartment_number)) {
                $parts[] = $this->noteField('شقة', (string) $addr->apartment_number);
            }
            if (!empty($addr->house)) {
                $parts[] = $this->noteField('منزل', (string) $addr->house);
            }
            if (!empty($addr->company)) {
                $parts[] = $this->noteField('شركة', (string) $addr->company);
            }
            if ($addressLabel = trim((string) ($addr->address_label ?? ''))) {
                $parts[] = $this->noteField('التسمية', $addressLabel);
            }
            if ($directions = trim((string) ($addr->additional_directions ?? ''))) {
                $parts[] = $this->noteField('التوجيهات', $directions);
            }
        }

        $customerPhone = trim((string) ($order->customer?->phone ?? ''));
        if ($customerPhone !== '') {
            $parts[] = $this->noteField('الهاتف', $customerPhone);
        }

        return $this->formatNotes($parts, $order);
    }

    /**
     * @param  list<string>  $parts
     */
    private function formatNotes(array $parts, Order $order): string
    {
        $userNote = trim((string) ($order->note ?? ''));
        if ($userNote !== '') {
            $userNote = $this->rewriteCashOnDeliveryToOnlinePaymentWordingForErp($userNote, $order);
            if ($userNote !== '') {
                $parts[] = $this->noteField('ملاحظة', $userNote);
            }
        }

        if (strtolower(trim((string) ($order->payment_method ?? ''))) === 'online_link') {
            $parts = $this->stripErpPaymentLinesFromNoteParts($parts);
        }

        $paymentType = $this->resolvePaymentType($order);
        if ($paymentType !== '') {
            $parts[] = $this->noteField('الدفع', $paymentType);
        }

        $notes = implode("\n", array_filter($parts));

        return $this->rewriteCashOnDeliveryToOnlinePaymentWordingForErp($notes, $order);
    }

    /**
     * ERP Notes only: cash-on-delivery wording → online payment link after method changes to online_link.
     */
    private function rewriteCashOnDeliveryToOnlinePaymentWordingForErp(string $text, Order $order): string
    {
        if (strtolower(trim((string) ($order->payment_method ?? ''))) !== 'online_link') {
            return $text;
        }

        $text = trim($text);
        if ($text === '') {
            return $text;
        }

        $online = $this->resolvePaymentType($order);
        if ($online === '') {
            return $text;
        }

        $onlinePaymentLine = 'الدفع: ' . $online;

        $patterns = [
            '/^الدفع\s*:\s*نقدي\s*$/mu' => $onlinePaymentLine,
            '/^الدفع\s*:\s*نقداً\s*$/mu' => $onlinePaymentLine,
            '/^الدفع\s*:\s*إلكتروني\s*$/mu' => $onlinePaymentLine,
            '/cash\s*on\s*delivery/iu' => $online,
            '/\bcod\b/iu' => $online,
            '/\bcash\b/iu' => $online,
            '/كاش/u' => $online,
            '/نقداً/u' => $online,
            '/الدفع\s*عند\s*الاستلام/u' => $online,
            '/الدفع\s*عند\s*التوصيل/u' => $online,
            '/نقد\s*عند\s*الاستلام/u' => $online,
            '/نقد\s*عند\s*التوصيل/u' => $online,
            '/الدفع\s*:\s*نقدي/u' => $onlinePaymentLine,
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return trim($text);
    }

    /**
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function stripErpPaymentLinesFromNoteParts(array $parts): array
    {
        return array_values(array_filter(
            $parts,
            fn (string $part) => !preg_match('/^الدفع\s*:/u', trim($part))
        ));
    }

    private function noteField(string $label, string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return $label . ': ' . $value;
    }

    public const PAYMENT_METHOD_TYPE_CASH = 2;
    public const PAYMENT_METHOD_TYPE_ONLINE = 4;
    public const PAYMENT_METHOD_TYPE_CREDIT = 5;

    public const SALES_MODE_CASH = 1;
    public const SALES_MODE_CREDIT = 2;

    private function isCreditCustomerOrder(Order $order): bool
    {
        if (strtolower(trim((string) ($order->payment_method ?? ''))) === 'credit') {
            return true;
        }

        if (!$order->relationLoaded('customer')) {
            $order->load('customer');
        }

        return (bool) ($order->customer?->is_credit ?? false);
    }

    /**
     * ERP PaymentMethodTypeID: 5 credit, 4 online/wallet, 2 cash.
     */
    private function resolvePaymentMethodTypeId(Order $order): int
    {
        $method = strtolower(trim((string) ($order->payment_method ?? '')));

        if ($method === 'online_link' || $method === 'wallet') {
            return self::PAYMENT_METHOD_TYPE_ONLINE;
        }

        if ($this->isCreditCustomerOrder($order)) {
            return self::PAYMENT_METHOD_TYPE_CREDIT;
        }

        return self::PAYMENT_METHOD_TYPE_CASH;
    }

    /**
     * ERP Salesmode: 2 for credit customer, 1 for cash / online / wallet.
     */
    private function resolveSalesMode(Order $order): int
    {
        $method = strtolower(trim((string) ($order->payment_method ?? '')));

        if ($method === 'wallet' || $method === 'online_link' || $method === 'cash') {
            return self::SALES_MODE_CASH;
        }

        return $this->isCreditCustomerOrder($order)
            ? self::SALES_MODE_CREDIT
            : self::SALES_MODE_CASH;
    }

    private function resolvePaymentType(Order $order): string
    {
        $method = strtolower(trim((string) ($order->payment_method ?? '')));

        if ($method === 'cash') {
            return 'نقدي';
        }

        if ($method === 'wallet') {
            return 'محفظة';
        }

        if ($method === 'online_link') {
            return 'دفع إلكتروني';
        }

        if ($method === 'credit') {
            return 'آجل';
        }

        return '';
    }

    private function localizedArabicName(?object $model): string
    {
        if ($model === null) {
            return '';
        }

        $arabic = trim((string) ($model->name_ar ?? ''));

        return $arabic !== '' ? $arabic : trim((string) ($model->name_en ?? ''));
    }

    /**
     * Build the allItems array from order items.
     * Paid units and fully free offer units of the same item stay on separate rows
     * so a free reward does not pull the paid price down to an average ERP will ignore.
     */
    private function buildItems(Order $order): array
    {
        $grouped = [];

        foreach ($order->items as $item) {
            $itemCode = $item->variant?->sku ?? '';
            $uom = $item->variant?->short_item ?? '';
            $quantity = (int) $item->quantity;
            $netLineTotal = max(0, (float) $item->total_price - (float) $item->discount);
            $taxAmount = (float) $item->tax;
            $isFoc = $quantity > 0 && $netLineTotal <= 0.0000005;
            $key = $itemCode . '|' . $uom . '|' . ($isFoc ? 'foc' : 'paid');

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'itemCode' => $itemCode,
                    'uom' => $uom,
                    'quantity' => 0,
                    'netLineTotal' => 0.0,
                    'taxAmount' => 0.0,
                    'isFOC' => $isFoc,
                ];
            }

            $grouped[$key]['quantity'] += $quantity;
            $grouped[$key]['netLineTotal'] += $netLineTotal;
            $grouped[$key]['taxAmount'] += $taxAmount;
        }

        $items = collect($grouped)->map(function (array $row) {
            $quantity = (int) $row['quantity'];
            $netLineTotal = $this->formatErpPrice($row['netLineTotal']);
            $isFoc = (bool) $row['isFOC'] || $netLineTotal <= 0.0000005;
            $unitPriceAfterDiscount = (!$isFoc && $quantity > 0)
                ? $this->formatErpPrice($netLineTotal / $quantity)
                : 0.0;

            return [
                'itemCode'       => $row['itemCode'],
                'uom'            => $row['uom'],
                'price'          => $unitPriceAfterDiscount,
                'quantity'       => $quantity,
                'isFOC'          => $isFoc,
                'discountAmount' => $this->formatErpPrice(0),
                'taxAmount'      => $this->formatErpPrice($row['taxAmount']),
            ];
        })->values()->all();

        return $this->alignErpItemsToHeader($items, $order);
    }

    /**
     * EditOrder leaves the device order unchanged when line totals do not match the header.
     * Offer lines (3-decimal tax) and the invoice (2-decimal tax) drift on mixed orders.
     * Move that rounding difference onto paid lines so price × quantity and tax match the header.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function alignErpItemsToHeader(array $items, Order $order): array
    {
        if ($items === [] || !$order->invoice) {
            return $items;
        }

        $header = $this->resolveOrderHeaderTotals($order);
        $targetNet = round((float) $header['NetTotal'] - (float) $header['DeliveryValue'], self::ERP_PRICE_DECIMALS);
        $targetTax = round((float) $header['TotalTax'], self::ERP_PRICE_DECIMALS);

        $netSum = 0.0;
        $taxSum = 0.0;
        foreach ($items as $item) {
            $netSum += (float) $item['price'] * (int) $item['quantity'];
            $taxSum += (float) $item['taxAmount'];
        }

        $remainingNet = round($targetNet - $netSum, self::ERP_PRICE_DECIMALS);
        $remainingTax = round($targetTax - $taxSum, self::ERP_PRICE_DECIMALS);

        if (abs($remainingNet) < 0.0000005 && abs($remainingTax) < 0.0000005) {
            return $items;
        }

        // Only absorb rounding (invoice is 2 decimals, lines are 3). A larger gap is a real
        // discount and must not be pushed into one item's price.
        if (abs($remainingNet) > 0.05) {
            $remainingNet = 0.0;
        }
        if (abs($remainingTax) > 0.05) {
            $remainingTax = 0.0;
        }

        for ($i = count($items) - 1; $i >= 0 && abs($remainingNet) >= 0.0000005; $i--) {
            if (!empty($items[$i]['isFOC']) || (int) $items[$i]['quantity'] <= 0) {
                continue;
            }

            $quantity = (int) $items[$i]['quantity'];
            $currentNet = (float) $items[$i]['price'] * $quantity;
            $newNet = round($currentNet + $remainingNet, self::ERP_PRICE_DECIMALS);
            if ($newNet < 0) {
                $remainingNet = $newNet;
                $newNet = 0.0;
            } else {
                $remainingNet = 0.0;
            }

            $price = $quantity > 0 ? $this->formatErpPrice($newNet / $quantity) : 0.0;
            $items[$i]['price'] = $price;
            if ($price <= 0.0000005) {
                $items[$i]['isFOC'] = true;
                $items[$i]['price'] = 0.0;
            }
        }

        for ($i = count($items) - 1; $i >= 0 && abs($remainingTax) >= 0.0000005; $i--) {
            $newTax = round((float) $items[$i]['taxAmount'] + $remainingTax, self::ERP_PRICE_DECIMALS);
            if ($newTax < 0) {
                $remainingTax = $newTax;
                $newTax = 0.0;
            } else {
                $remainingTax = 0.0;
            }
            $items[$i]['taxAmount'] = $this->formatErpPrice($newTax);
        }

        return $items;
    }

    /**
     * Build the allItems array from subscription order items (one row per itemCode + uom).
     */
    private function buildSubscriptionItems(SubscriptionOrder $order, ?float $targetTotal = null): array
    {
        $grouped = [];

        foreach ($order->items as $item) {
            $variant = $item->productVariant;
            $itemCode = $variant?->sku ?? '';
            $uom = $variant?->short_item ?? '';
            $key = $itemCode . '|' . $uom;
            $quantity = (int) $item->quantity;
            $netLineTotal = max(0, (float) $item->total_price - (float) $item->discount);
            $taxAmount = (float) $item->tax;

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'itemCode' => $itemCode,
                    'uom' => $uom,
                    'quantity' => 0,
                    'netLineTotal' => 0.0,
                    'taxAmount' => 0.0,
                ];
            }

            $grouped[$key]['quantity'] += $quantity;
            $grouped[$key]['netLineTotal'] += $netLineTotal;
            $grouped[$key]['taxAmount'] += $taxAmount;
        }

        if ($targetTotal !== null && $targetTotal > 0 && !empty($grouped)) {
            $currentTotal = array_reduce($grouped, function (float $carry, array $row) {
                return $carry + (float) ($row['netLineTotal'] ?? 0);
            }, 0.0);

            if ($currentTotal > 0.0) {
                $targetTotal = round($targetTotal, self::ERP_PRICE_DECIMALS);
                $allocated = 0.0;
                $keys = array_keys($grouped);
                $lastKey = end($keys);

                foreach ($grouped as $key => &$row) {
                    if ($key === $lastKey) {
                        $scaled = round($targetTotal - $allocated, self::ERP_PRICE_DECIMALS);
                    } else {
                        $ratio = (float) $row['netLineTotal'] / $currentTotal;
                        $scaled = round($targetTotal * $ratio, self::ERP_PRICE_DECIMALS);
                        $allocated += $scaled;
                    }

                    $row['netLineTotal'] = max(0.0, $scaled);
                }
                unset($row);
            }
        }

        return collect($grouped)->map(function (array $row) {
            $quantity = (int) $row['quantity'];
            $netLineTotal = $this->formatErpPrice($row['netLineTotal']);
            $unitPriceAfterDiscount = $quantity > 0
                ? $this->formatErpPrice($netLineTotal / $quantity)
                : 0.0;

            return [
                'itemCode'       => $row['itemCode'],
                'uom'            => $row['uom'],
                'price'          => $unitPriceAfterDiscount,
                'quantity'       => $quantity,
                'isFOC'          => false,
                'discountAmount' => $this->formatErpPrice(0),
                'taxAmount'      => $this->formatErpPrice($row['taxAmount']),
            ];
        })->values()->toArray();
    }

    /**
     * Resolve customer code for subscription order
     */
    private function resolveSubscriptionCustomerCode(SubscriptionOrder $order): string
    {
        $order->loadMissing('customer');

        if ($order->customer) {
            $customerCode = $order->customer->resolveErpCustomerCode();
            if ($customerCode !== '') {
                return $customerCode;
            }
        }

        return $this->getSettingValue('cash_customer_code', 'CASH');
    }

    /**
     * Resolve LPO for subscription order from payment track_id.
     */
    private function resolveSubscriptionLpo(SubscriptionOrder $order): string
    {
        $order->loadMissing('customerSubscription.invoice.payments');
        $invoice = $order->customerSubscription?->invoice;

        if ($invoice && $invoice->status === 'paid') {
            $payments = $invoice->relationLoaded('payments')
                ? $invoice->payments
                : $invoice->payments()->get();

            $completed = $payments->where('status', 'completed')->sortByDesc('id');
            $withTrackId = $completed->first(function ($p) {
                $t = $p->track_id ?? null;
                return $t !== null && trim((string) $t) !== '';
            });

            if ($withTrackId) {
                return (string) $withTrackId->track_id;
            }

            $latest = $completed->first();
            if ($latest && $latest->track_id !== null && trim((string) $latest->track_id) !== '') {
                return (string) $latest->track_id;
            }
        }

        $metadata = is_array($order->customerSubscription?->metadata)
            ? $order->customerSubscription->metadata
            : [];

        $fallbackTrackId = trim((string) ($metadata['payment_track_id'] ?? ''));
        return $fallbackTrackId;
    }

    /**
     * Resolve notes for subscription order
     */
    private function resolveSubscriptionNotes(SubscriptionOrder $order): string
    {
        $parts = [];
        $order->loadMissing('customer', 'customerSubscription');

        $customerName = trim((string) ($order->customer?->name ?? ''));
        if ($customerName !== '') {
            $parts[] = $this->noteField('الاسم', $customerName);
        }

        $address = $this->resolveSubscriptionCustomerAddress($order);
        if ($address) {
            if ($governorateName = $this->localizedArabicName($address->governorate)) {
                $parts[] = $this->noteField('محافظة', $governorateName);
            }
            if ($areaName = $this->localizedArabicName($address->area)) {
                $parts[] = $this->noteField('منطقة', $areaName);
            }
            if (!empty($address->block)) {
                $parts[] = $this->noteField('قطعة', (string) $address->block);
            }
            if (!empty($address->street)) {
                $parts[] = $this->noteField('شارع', (string) $address->street);
            }
            if (!empty($address->building_name)) {
                $parts[] = $this->noteField('مبنى', (string) $address->building_name);
            }
            if (!empty($address->apartment_number)) {
                $parts[] = $this->noteField('شقة', (string) $address->apartment_number);
            }
            if (!empty($address->house)) {
                $parts[] = $this->noteField('منزل', (string) $address->house);
            }
            if (!empty($address->company)) {
                $parts[] = $this->noteField('شركة', (string) $address->company);
            }
            if ($addressLabel = trim((string) ($address->address_label ?? ''))) {
                $parts[] = $this->noteField('التسمية', $addressLabel);
            }
            if ($directions = trim((string) ($address->additional_directions ?? ''))) {
                $parts[] = $this->noteField('التوجيهات', $directions);
            }
        }

        $customerPhone = trim((string) ($order->customer?->phone ?? ''));
        if ($customerPhone !== '') {
            $parts[] = $this->noteField('الهاتف', $customerPhone);
        }

        $userNote = trim((string) ($order->notes ?? ''));
        if ($userNote !== '') {
            $parts[] = $this->noteField('ملاحظة', $userNote);
        }

        $paymentType = $this->resolveSubscriptionPaymentType($order);
        if ($paymentType !== '') {
            $parts[] = $this->noteField('الدفع', $paymentType);
        }

        return implode("\n", array_filter($parts));
    }

    private function resolveSubscriptionCustomerAddress(SubscriptionOrder $order): ?CustomerAddress
    {
        $order->loadMissing('customerSubscription');
        $metadata = is_array($order->customerSubscription?->metadata)
            ? $order->customerSubscription->metadata
            : [];

        $addressId = (int) ($metadata['customer_address_id'] ?? 0);
        if ($addressId <= 0) {
            return null;
        }

        $address = CustomerAddress::query()
            ->with(['country', 'governorate', 'area'])
            ->find($addressId);

        if (!$address) {
            return null;
        }

        if ((int) $address->customer_id !== (int) $order->customer_id) {
            return null;
        }

        return $address;
    }

    private function resolveSubscriptionPaymentType(SubscriptionOrder $order): string
    {
        $order->loadMissing('customerSubscription');
        $metadata = is_array($order->customerSubscription?->metadata)
            ? $order->customerSubscription->metadata
            : [];

        $src = strtolower(trim((string) ($metadata['payment_gateway_src'] ?? '')));

        if ($src === 'wallet') {
            return 'محفظة';
        }

        if (in_array($src, ['knet', 'cc', 'credit_card', 'apple_pay'], true)) {
            return 'إلكتروني';
        }

        return '';
    }

    /**
     * ERP may return HTTP 200 with a business status (e.g. status: -1) indicating failure.
     *
     * @return array{success: bool, error: string|null}
     */
    private function evaluateErpBusinessResponse(int $httpStatus, mixed $responseBody): array
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return [
                'success' => false,
                'error' => 'ERP responded with HTTP ' . $httpStatus,
            ];
        }

        if (!is_array($responseBody) || !array_key_exists('status', $responseBody)) {
            return ['success' => true, 'error' => null];
        }

        $businessStatus = $responseBody['status'];
        if (is_numeric($businessStatus) && (int) $businessStatus < 0) {
            $message = is_string($responseBody['message'] ?? null) && $responseBody['message'] !== ''
                ? $responseBody['message']
                : 'ERP returned status ' . $businessStatus;

            return [
                'success' => false,
                'error' => 'ERP rejected request: ' . $message,
            ];
        }

        return ['success' => true, 'error' => null];
    }

    /**
     * Round monetary values to 6 decimal places for ERP payloads.
     * Must be a JSON number (not string) — ERP deserializes to System.Decimal.
     */
    private function formatErpPrice(float|int|string|null $value): float
    {
        return round((float) $value, self::ERP_PRICE_DECIMALS);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function normalizeOrderPayloadPrices(array $payload): array
    {
        foreach (['DeliveryValue', 'NetTotal', 'GrossTotal', 'TotalTax', 'TotalDiscount'] as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = $this->formatErpPrice($payload[$field]);
            }
        }

        if (!isset($payload['allItems']) || !is_array($payload['allItems'])) {
            return $payload;
        }

        foreach ($payload['allItems'] as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            foreach (['price', 'discountAmount', 'taxAmount'] as $field) {
                if (array_key_exists($field, $item)) {
                    $payload['allItems'][$index][$field] = $this->formatErpPrice($item[$field]);
                }
            }
        }

        return $payload;
    }

    /**
     * ERP CustomerCode: customer.customer_code when set, otherwise phone without country code.
     * Falls back to payment-method settings when neither is available.
     */
    private function resolveCustomerCode(Order $order): string
    {
        $order->loadMissing('customer');

        if ($order->customer) {
            $customerCode = $order->customer->resolveErpCustomerCode();
            if ($customerCode !== '') {
                return $customerCode;
            }
        }

        $method = $order->payment_method;
        $src    = $order->payment_gateway_src ?? '';

        if ($method === 'online_link') {
            $settingKey = str_contains(strtolower($src), 'knet')
                ? 'knet_customer_code'
                : 'credit_card_customer_code';
        } elseif ($method === 'wallet') {
            $settingKey = 'wallet_customer_code';
        } else {
            $settingKey = 'cash_customer_code';
        }

        return (string) Setting::getValue($settingKey, '');
    }
}
