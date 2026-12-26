<?php

namespace App\Http\Resources\Admin;

use App\Support\SubscriptionPricing;
use App\Traits\CustomerUnreadNotificationsCountTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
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
            'order_id' => $this->order_id,
            'customer_subscription_id' => $this->customer_subscription_id,
            'invoice_number' => $this->invoice_number,
            'total_before_discounts' => (float) (
                $this->order?->total_amount
                ?? $this->customerSubscription?->total_amount
                ?? 0
            ),
            'amount_due' => (float) $this->amount_due,
            'tax_amount' => (float) $this->tax_amount,
            'delivery_fee' => (float) ($this->delivery_fee ?? 0),
            'offer_discount' => (float) $this->offer_discount,
            'coupons_discount' => (float) ($this->coupons_discount ?? 0),
            'coupon_code' => $this->coupon_code,
            'used_points' => (int) $this->used_points,
            'points_discount' => (float) $this->points_discount,
            'total_discount' => (float) $this->total_discount,
            'status' => $this->status,
            'paid_at' => \format_datetime_app_tz($this->paid_at),
            'order' => $this->whenLoaded('order', function () {
                if (!$this->order) {
                    return null;
                }

                return [
                    'id' => $this->order->id,
                    'order_number' => $this->order->order_number,
                    'payment_method' => $this->order->payment_method,
                    'status' => $this->order->status,
                    'total_amount' => (float) $this->order->total_amount,
                    'delivery_type' => $this->order->delivery_type,
                    'customer' => $this->when($this->order->relationLoaded('customer') && $this->order->customer, function () {
                        return [
                            'id' => $this->order->customer->id,
                            'name' => $this->order->customer->name,
                            'phone' => $this->order->customer->phone,
                            'email' => $this->order->customer->email,
                            'unread_notifications_count' => $this->getUnreadNotificationsCount($this->order->customer->id),
                        ];
                    }),
                    'charity' => $this->when($this->order->relationLoaded('charity') && $this->order->charity, function () {
                        return [
                            'id' => $this->order->charity->id,
                            'name_ar' => $this->order->charity->name_ar,
                            'name_en' => $this->order->charity->name_en,
                            'phone' => $this->order->charity->phone,
                        ];
                    }),
                    'items' => $this->when($this->order->relationLoaded('items'), function () {
                        return $this->order->items->map(function ($item) {
                            return [
                                'id' => $item->id,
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
                            ];
                        });
                    }),
                    'customer_address' => $this->when($this->order->relationLoaded('customerAddress') && $this->order->customerAddress, function () {
                        $addr = $this->order->customerAddress;
                        return [
                            'id' => $addr->id,
                            'type' => $addr->type ?? 'house',
                            'formatted_address' => $addr->formatted_address ?? null,
                            'phone_number' => $addr->phone_number,
                            'street' => $addr->street,
                            'house' => $addr->house,
                            'block' => $addr->block,
                            'floor' => $addr->floor,
                            'building_name' => $addr->building_name,
                            'apartment_number' => $addr->apartment_number,
                            'company' => $addr->company,
                            'country' => $this->when($addr->relationLoaded('country') && $addr->country, fn () => [
                                'id' => $addr->country->id,
                                'name_ar' => $addr->country->name_ar,
                                'name_en' => $addr->country->name_en,
                            ]),
                            'governorate' => $this->when($addr->relationLoaded('governorate') && $addr->governorate, fn () => [
                                'id' => $addr->governorate->id,
                                'name_ar' => $addr->governorate->name_ar,
                                'name_en' => $addr->governorate->name_en,
                            ]),
                            'area' => $this->when($addr->relationLoaded('area') && $addr->area, fn () => [
                                'id' => $addr->area->id,
                                'name_ar' => $addr->area->name_ar,
                                'name_en' => $addr->area->name_en,
                            ]),
                        ];
                    }),
                    'created_at' => $this->order->created_at?->toISOString(),
                ];
            }),
            'customer_subscription' => $this->whenLoaded('customerSubscription', function () {
                if (!$this->customerSubscription) {
                    return null;
                }

                $subscription = $this->customerSubscription;
                $customer = $subscription->relationLoaded('customer') ? $subscription->customer : null;
                $pricing = SubscriptionPricing::forCustomerSubscription($subscription);

                return [
                    'id' => $subscription->id,
                    'status' => $subscription->status,
                    'total_amount' => (float) $subscription->total_amount,
                    'total_before_price' => $pricing['total_before_price'],
                    'total_after_price' => $pricing['total_after_price'],
                    'payment_method' => $pricing['payment_method'],
                    'source' => $subscription->source ?: 'app',
                    'total_orders' => (int) $subscription->total_orders,
                    'start_date' => \format_date_app_tz($subscription->start_date),
                    'end_date' => \format_date_app_tz($subscription->end_date),
                    'customer' => $customer ? [
                        'id' => $customer->id,
                        'name' => $customer->name,
                        'phone' => $customer->phone,
                        'email' => $customer->email,
                        'unread_notifications_count' => $this->getUnreadNotificationsCount($customer->id),
                    ] : null,
                ];
            }),
            'payments' => $this->whenLoaded('payments', function () {
                return $this->payments->map(function ($payment) {
                    return [
                        'id' => $payment->id,
                        'payment_number' => $payment->payment_number,
                        'amount' => (float) $payment->amount,
                        'method' => $payment->method,
                        'status' => $payment->status,
                        'paid_at' => \format_datetime_app_tz($payment->paid_at),
                        'created_at' => \format_datetime_app_tz($payment->created_at),
                    ];
                });
            }),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}

