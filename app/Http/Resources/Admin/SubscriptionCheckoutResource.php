<?php

namespace App\Http\Resources\Admin;

use App\Models\Subscription;
use App\Support\SubscriptionPricing;
use App\Traits\CustomerUnreadNotificationsCountTrait;
use App\Traits\ManagesFileUploads;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionCheckoutResource extends JsonResource
{
    use CustomerUnreadNotificationsCountTrait;
    use ManagesFileUploads;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $draft = $this->draft();
        $invoiceAmounts = $draft['invoice_amounts'] ?? [];
        $pricing = SubscriptionPricing::forCheckout($this->resource);
        $subscription = Subscription::query()
            ->with('offer')
            ->find($draft['subscription_id'] ?? null);

        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'customer_address_id' => $draft['customer_address_id'] ?? null,
            'checkout_number' => $this->checkout_number,
            'status' => $this->status,
            'is_checkout' => true,
            'src' => $this->payment_gateway_src,
            'payment_method' => $pricing['payment_method'],
            'source' => $this->source ?: ($draft['source'] ?? 'call_center'),
            'total_before_price' => $pricing['total_before_price'],
            'total_after_price' => $pricing['total_after_price'],
            'amount_due' => (float) $this->amount_due,
            'payment_link' => $this->payment_link,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'subscription_id' => $draft['subscription_id'] ?? null,
            'customer' => $this->whenLoaded('customer', function () {
                return [
                    'id' => $this->customer->id,
                    'name' => $this->customer->name,
                    'phone' => $this->customer->phone,
                    'email' => $this->customer->email,
                    'customer_code' => $this->customer->customer_code,
                    'points' => (int) ($this->customer->points ?? 0),
                    'is_active' => (bool) $this->customer->is_active,
                    'unread_notifications_count' => $this->getUnreadNotificationsCount($this->customer->id),
                ];
            }),
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'period' => $subscription->period,
                'period_in_months' => (int) $subscription->period,
                'delivery_period_months' => $subscription->getDeliveryPeriodInMonths(),
                'points' => (int) $subscription->points,
                'discount_type' => $subscription->discount_type,
                'discount_value' => $subscription->discount_value ? (float) $subscription->discount_value : null,
                'discount_free_months' => $subscription->discount_free_months ? (int) $subscription->discount_free_months : null,
                'has_discount' => $subscription->hasDiscount(),
                'is_active' => (bool) $subscription->is_active,
                'offer' => $subscription->offer ? [
                    'id' => $subscription->offer->id,
                    'title_en' => $subscription->offer->title_en,
                    'title_ar' => $subscription->offer->title_ar,
                    'image' => $this->getFileUrl($subscription->offer->image, 'public', 'no-image.png'),
                    'reward_type' => $subscription->offer->reward_type,
                    'is_subscription' => (bool) $subscription->offer->is_subscription,
                ] : null,
            ] : null,
            'orders_per_month' => (int) ($draft['orders_per_month'] ?? 0),
            'start_date' => $draft['start_date'] ?? null,
            'end_date' => $draft['end_date'] ?? null,
            'total_orders' => (int) ($draft['total_orders'] ?? 0),
            'delivery_schedule' => $draft['monthly_delivery_template'] ?? [],
            'invoice' => [
                'id' => null,
                'invoice_number' => null,
                'amount_due' => (float) $this->amount_due,
                'tax_amount' => (float) ($invoiceAmounts['taxAmount'] ?? 0),
                'delivery_fee' => (float) ($invoiceAmounts['deliveryFee'] ?? 0),
                'subscription_discount' => (float) ($draft['subscription_discount'] ?? 0),
                'subtotal_before_discount' => (float) ($draft['subtotal_before_discount'] ?? 0),
                'status' => 'pending',
                'payment_link' => $this->payment_link,
                'paid_at' => null,
            ],
            'created_at' => \format_datetime_app_tz($this->created_at),
        ];
    }
}
