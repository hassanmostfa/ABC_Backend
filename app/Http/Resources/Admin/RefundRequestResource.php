<?php

namespace App\Http\Resources\Admin;

use App\Support\SubscriptionPricing;
use App\Traits\CustomerUnreadNotificationsCountTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RefundRequestResource extends JsonResource
{
    use CustomerUnreadNotificationsCountTrait;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'invoice_id' => $this->invoice_id,
            'customer_id' => $this->customer_id,
            'customer_subscription_id' => $this->customer_subscription_id,
            'amount' => (float) $this->amount,
            'refund_type' => $this->refund_type ?? 'full',
            'refund_method' => $this->refund_method,
            'status' => $this->status,
            'reason' => $this->reason,
            'admin_notes' => $this->admin_notes,
            'approved_by' => $this->approved_by,
            'approved_at' => \format_datetime_app_tz($this->approved_at),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'type' => $this->customer_subscription_id ? 'subscription' : 'order',
            'order' => $this->whenLoaded('order', fn () => $this->order ? [
                'id' => $this->order->id,
                'order_number' => $this->order->order_number,
                'status' => $this->order->status,
            ] : null),
            'customer_subscription' => $this->whenLoaded('customerSubscription', function () {
                if (!$this->customerSubscription) {
                    return null;
                }

                $pricing = SubscriptionPricing::forCustomerSubscription($this->customerSubscription);

                return [
                    'id' => $this->customerSubscription->id,
                    'status' => $this->customerSubscription->status,
                    'total_amount' => (float) $this->customerSubscription->total_amount,
                    'total_before_price' => $pricing['total_before_price'],
                    'total_after_price' => $pricing['total_after_price'],
                    'payment_method' => $pricing['payment_method'],
                    'source' => $this->customerSubscription->source ?: 'app',
                    'total_orders' => $this->customerSubscription->total_orders,
                ];
            }),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
                'unread_notifications_count' => $this->getUnreadNotificationsCount($this->customer->id),
            ] : null),
        ];
    }
}
