<?php

namespace App\Http\Resources\Admin;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Feedback;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Traits\CustomerUnreadNotificationsCountTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    use CustomerUnreadNotificationsCountTrait;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'customer_address' => $this->whenLoaded('customerAddress', function () {
                $addr = $this->customerAddress;
                return [
                    'id' => $addr->id,
                    'type' => $addr->type ?? 'house',
                    'formatted_address' => $addr->formatted_address ?? null,
                    'lat' => $addr->lat ? (float) $addr->lat : null,
                    'lng' => $addr->lng ? (float) $addr->lng : null,
                    'phone_number' => $addr->phone_number,
                    'block' => $addr->block,
                    'street' => $addr->street,
                    'house' => $addr->house,
                    'building_name' => $addr->building_name,
                    'apartment_number' => $addr->apartment_number,
                    'company' => $addr->company,
                    'floor' => $addr->floor,
                    'additional_directions' => $addr->additional_directions,
                    'country' => $addr->country?->name_en,
                    'governorate' => $addr->governorate?->name_en,
                    'area' => $addr->area?->name_en,
                ];
            }),
            'charity_id' => $this->charity_id,
            'address' => $this->address,
            'note' => $this->note,
            'type' => $this->charity_id ? 'charity' : ($this->customer_id ? 'customer' : null),
            'payment_method' => $this->payment_method,
            'src' => $this->payment_gateway_src,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'cancellation_reason' => $this->cancellation_reason,
            'feedback_submited' => $this->hasSubmittedFeedback(),
            'is_sent_to_erp' => (bool) $this->is_sent_to_erp,
            'erp_invoice_no' => $this->erp_invoice_no,
            'created_by_type' => $this->created_by_type ? strtolower(class_basename($this->created_by_type)) : null,
            'total_amount' => (float) $this->total_amount,
            'offer_snapshot' => $this->offer_snapshot,
            'delivery_type' => $this->delivery_type,
            'delivery_date' => $this->delivery_date ? \format_date_app_tz($this->delivery_date) : null,
            'delivery_time' => $this->delivery_time
                ? \Carbon\Carbon::parse($this->delivery_time)->format('H:i')
                : null,
            'customer' => $this->whenLoaded('customer', function () {
                return [
                    'id' => $this->customer->id,
                    'name' => $this->customer->name,
                    'phone' => $this->customer->phone,
                    'email' => $this->customer->email,
                    'points' => (int) ($this->customer->points ?? 0),
                    'unread_notifications_count' => $this->getUnreadNotificationsCount($this->customer->id),
                    'is_active' => (bool) $this->customer->is_active,
                ];
            }),
            'charity' => $this->whenLoaded('charity', function () {
                return [
                    'id' => $this->charity->id,
                    'name_ar' => $this->charity->name_ar,
                    'name_en' => $this->charity->name_en,
                    'phone' => $this->charity->phone,
                ];
            }),
            'created_by' => $this->resolveCreatedBy(),
            'offers' => $this->whenLoaded('offers', function () {
                return $this->offers->map(function ($offer) {
                    return [
                        'id' => $offer->id,
                        'quantity' => (int) ($offer->pivot->quantity ?? 1),
                        'reward_type' => $offer->reward_type,
                        'points' => (int) ($offer->points ?? 0),
                        'offer_start_date' => \format_date_app_tz($offer->offer_start_date),
                        'offer_end_date' => \format_date_app_tz($offer->offer_end_date),
                        'is_active' => (bool) $offer->is_active,
                    ];
                });
            }),
            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item) {
                    // Merge product and variant into one object
                    $productVariant = null;
                    
                    if (($item->relationLoaded('product') && $item->product) || 
                        ($item->relationLoaded('variant') && $item->variant)) {
                        $productVariant = [];
                        
                        // Add product data
                        if ($item->relationLoaded('product') && $item->product) {
                            $productVariant['product_id'] = $item->product->id;
                            $productVariant['product_name_ar'] = $item->product->name_ar;
                            $productVariant['product_name_en'] = $item->product->name_en;
                            $productVariant['product_sku'] = $item->product->sku;
                        }
                        
                        // Add variant data
                        if ($item->relationLoaded('variant') && $item->variant) {
                            $productVariant['variant_id'] = $item->variant->id;
                            $productVariant['variant_size'] = $item->variant->size;
                            $productVariant['variant_sku'] = $item->variant->sku;
                            $productVariant['variant_price'] = (float) $item->variant->price;
                            $productVariant['variant_is_active'] = (bool) $item->variant->is_active;
                        }
                    }
                    
                    return [
                        'id' => $item->id,
                        'order_id' => $item->order_id,
                        'product_id' => $item->product_id,
                        'variant_id' => $item->variant_id,
                        'name' => $item->name,
                        'sku' => $item->sku,
                        'quantity' => (int) $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'total_price' => (float) $item->total_price,
                        'tax' => (float) ($item->tax ?? 0),
                        'discount' => (float) ($item->discount ?? 0),
                        'is_offer' => (bool) $item->is_offer,
                        'offer_line_kind' => $item->offer_line_kind,
                        'product_variant' => $productVariant,
                    ];
                });
            }),
            'invoice' => $this->whenLoaded('invoice', function () {
                // Calculate total before discounts (sum of all order items)
                $totalBeforeDiscounts = (float) $this->total_amount;
                
                // Get payment_link from invoice or from order's temporary attribute (for backward compatibility)
                $paymentLink = $this->invoice->payment_link ?? ($this->payment_link ?? null);
                
                return [
                    'id' => $this->invoice->id,
                    'invoice_number' => $this->invoice->invoice_number,
                    'total_before_discounts' => $totalBeforeDiscounts,
                    'tax_amount' => (float) $this->invoice->tax_amount,
                    'delivery_fee' => (float) ($this->invoice->delivery_fee ?? 0),
                    'offer_discount' => (float) $this->invoice->offer_discount,
                    'coupons_discount' => (float) ($this->invoice->coupons_discount ?? 0),
                    'coupon_code' => $this->invoice->coupon_code,
                    'special_discount' => (float) ($this->invoice->special_discount ?? 0),
                    'used_points' => (int) $this->invoice->used_points,
                    'points_discount' => (float) $this->invoice->points_discount,
                    'total_discount' => (float) $this->invoice->total_discount,
                    'amount_due' => (float) $this->invoice->amount_due,
                    'status' => $this->invoice->status,
                    'paid_at' => \format_datetime_app_tz($this->invoice->paid_at),
                    'payment_link' => $paymentLink,
                ];
            }),
            'payments' => $this->when(
                $this->relationLoaded('invoice')
                && $this->invoice
                && in_array($this->invoice->status, ['paid', 'refunded'], true),
                fn () => $this->resolvePaymentsForOrderDetails()
            ),
            // Every payment link opened for the order (original + any extra link created by an edit), oldest first.
            'payment_links' => $this->when(
                $this->relationLoaded('invoice') && $this->invoice,
                fn () => $this->resolvePaymentLinks()
            ),
            'delivery' => $this->whenLoaded('delivery', function () {
                return [
                    'id' => $this->delivery->id,
                    'payment_method' => $this->delivery->payment_method,
                    'delivery_address' => $this->delivery->delivery_address,
                    'block' => $this->delivery->block,
                    'street' => $this->delivery->street,
                    'house_number' => $this->delivery->house_number,
                    'delivery_datetime' => \format_datetime_app_tz($this->delivery->delivery_datetime),
                    'received_datetime' => \format_datetime_app_tz($this->delivery->received_datetime),
                    'delivery_status' => $this->delivery->delivery_status,
                    'notes' => $this->delivery->notes,
                ];
            }),
            'payment_link' => $this->when(
                !empty($this->payment_link ?? null),
                $this->payment_link ?? null
            ),
            // Edit waiting for its payment link; the fields above still show the order before that edit.
            'pending_edit' => $this->whenLoaded('pendingEdit', function () {
                $edit = $this->pendingEdit;
                if (!$edit) {
                    return null;
                }

                return [
                    'id' => $edit->id,
                    'status' => $edit->status,
                    'previous_payment_method' => $edit->previous_payment_method,
                    'previous_amount_due' => (float) $edit->previous_amount_due,
                    'new_amount_due' => (float) $edit->new_amount_due,
                    'amount_to_pay' => (float) $edit->amount_to_pay,
                    'payment_gateway_src' => $edit->payment_gateway_src,
                    'payment_link' => $edit->payment_link,
                    'failure_reason' => $edit->failure_reason,
                    'paid_at' => \format_datetime_app_tz($edit->paid_at),
                    'created_at' => \format_datetime_app_tz($edit->created_at),
                ];
            }),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }

    /**
     * Gateway payments plus approved order refund requests (wallet or Finance).
     *
     * @return list<array<string, mixed>>
     */
    private function resolvePaymentsForOrderDetails(): array
    {
        $payments = $this->invoice->relationLoaded('payments')
            ? $this->invoice->payments
            : $this->invoice->payments()->get();

        $rows = $payments->map(function (Payment $payment) {
            return [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'gateway' => $payment->gateway,
                'method' => $payment->method,
                'amount' => (float) $payment->amount,
                'bonus_amount' => (float) ($payment->bonus_amount ?? 0),
                'total_amount' => isset($payment->total_amount) ? (float) $payment->total_amount : null,
                'status' => $payment->status,
                'paid_at' => \format_datetime_app_tz($payment->paid_at),
                'track_id' => $payment->track_id,
                'tran_id' => $payment->tran_id,
                'receipt_id' => $payment->receipt_id,
                'kind' => $payment->order_pending_edit_id ? 'edit' : 'payment',
                'order_pending_edit_id' => $payment->order_pending_edit_id,
                'refund_request_id' => null,
                '_sort_at' => $payment->paid_at ?? $payment->created_at,
            ];
        });

        $refundRequests = $this->invoice->relationLoaded('refundRequests')
            ? $this->invoice->refundRequests
            : $this->invoice->refundRequests()->get();

        foreach ($refundRequests as $refund) {
            if (!$this->isApprovedOrderRefundForPayments($refund)) {
                continue;
            }

            $rows->push($this->formatRefundRequestAsPaymentRow($refund));
        }

        return $rows
            ->sortBy(fn (array $row) => [
                ($row['_sort_at'] ?? null)?->getTimestamp() ?? 0,
                (int) ($row['id'] ?? 0),
            ])
            ->map(function (array $row) {
                unset($row['_sort_at']);

                return $row;
            })
            ->values()
            ->all();
    }

    private function isApprovedOrderRefundForPayments(RefundRequest $refund): bool
    {
        if ($refund->status !== RefundRequest::STATUS_APPROVED) {
            return false;
        }

        if ($refund->customer_subscription_id !== null) {
            return false;
        }

        return (int) $refund->order_id === (int) $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRefundRequestAsPaymentRow(RefundRequest $refund): array
    {
        $eventAt = $refund->approved_at ?? $refund->created_at;
        $isWallet = $refund->refund_method === RefundRequest::METHOD_WALLET;

        $kind = match ($refund->refund_type) {
            RefundRequest::TYPE_FULL => 'order_refund',
            RefundRequest::TYPE_DIFFERENCE => $isWallet ? 'edit_wallet_refund' : 'edit_finance_refund',
            default => 'order_refund',
        };

        return [
            'id' => $refund->id,
            'payment_number' => null,
            'gateway' => $isWallet ? 'wallet' : 'finance',
            'method' => $isWallet ? 'wallet' : (string) ($refund->refund_method ?: RefundRequest::METHOD_FINANCE),
            'amount' => (float) $refund->amount,
            'bonus_amount' => 0.0,
            'total_amount' => (float) $refund->amount,
            'status' => Payment::STATUS_REFUNDED,
            'paid_at' => \format_datetime_app_tz($eventAt),
            'track_id' => null,
            'tran_id' => null,
            'receipt_id' => null,
            'kind' => $kind,
            'refund_type' => $refund->refund_type,
            'refund_method' => $refund->refund_method,
            'order_pending_edit_id' => $refund->order_pending_edit_id,
            'refund_request_id' => $refund->id,
            '_sort_at' => $eventAt,
        ];
    }

    /**
     * Online payment links of the order. Cancelled (replaced) links are left out.
     *
     * @return list<array<string, mixed>>
     */
    private function resolvePaymentLinks(): array
    {
        $payments = $this->invoice->relationLoaded('payments')
            ? $this->invoice->payments
            : $this->invoice->payments()->get();

        return $payments
            ->filter(fn ($payment) => $payment->gateway === 'ottu'
                && $payment->status !== \App\Models\Payment::STATUS_CANCELLED
                && !empty($payment->payment_link))
            ->sortBy('id')
            ->values()
            ->map(fn ($payment, $index) => [
                'sequence' => $index + 1,
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                // initial = the link created with the order; edit = link created by an order edit
                'kind' => $payment->order_pending_edit_id ? 'edit' : 'initial',
                'order_pending_edit_id' => $payment->order_pending_edit_id,
                'payment_link' => $payment->payment_link,
                'payment_gateway_src' => $payment->payment_gateway_src,
                'amount' => (float) $payment->amount,
                'status' => $payment->status,
                'track_id' => $payment->track_id,
                'paid_at' => \format_datetime_app_tz($payment->paid_at),
                'created_at' => \format_datetime_app_tz($payment->created_at),
            ])
            ->all();
    }

    private function resolveCreatedBy(): ?array
    {
        if (empty($this->created_by_id) || empty($this->created_by_type)) {
            return null;
        }

        $creator = $this->createdBy;
        if (!$creator) {
            $creator = $this->findCreatorByTypeAndId();
        }

        if (!$creator) {
            return null;
        }

        $creatorData = [
            'id' => $creator->id,
            'type' => class_basename($this->created_by_type),
            'name' => $creator->name ?? null,
            'email' => $creator->email ?? null,
        ];

        if ($this->created_by_type === Customer::class) {
            $creatorData['phone'] = $creator->phone ?? null;
        }

        if ($this->created_by_type === Admin::class) {
            $creatorData['admin_id'] = $creator->admin_id ?? null;
            $creatorData['employee_code'] = $creator->employee_code ?? null;
            $creatorData['phone'] = $creator->phone ?? null;
        }

        return $creatorData;
    }

    private function findCreatorByTypeAndId(): ?object
    {
        if ($this->created_by_type === Admin::class) {
            return Admin::query()->find($this->created_by_id);
        }

        if ($this->created_by_type === Customer::class) {
            return Customer::query()->find($this->created_by_id);
        }

        if (class_exists($this->created_by_type)) {
            return $this->created_by_type::query()->find($this->created_by_id);
        }

        return null;
    }

    private function hasSubmittedFeedback(): bool
    {
        if (!$this->customer_id) {
            return false;
        }

        return Feedback::query()
            ->where('order_id', $this->id)
            ->where('customer_id', $this->customer_id)
            ->exists();
    }
}

