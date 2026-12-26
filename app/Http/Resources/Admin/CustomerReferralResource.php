<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerReferralResource extends JsonResource
{
    /**
     * One customer referred by the dashboard customer, with order/payment
     * aggregates attached by CustomerReferralDetailsService.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ordersByStatus = array_merge([
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'rejected' => 0,
            'refund' => 0,
        ], (array) ($this->getAttribute('orders_by_status') ?? []));

        foreach ($ordersByStatus as $status => $count) {
            $ordersByStatus[$status] = (int) $count;
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'customer_code' => $this->customer_code,
            'is_active' => (bool) $this->is_active,
            'is_completed' => (bool) $this->is_completed,
            'points' => (int) ($this->points ?? 0),
            'wallet_balance' => (float) (
                $this->relationLoaded('wallet')
                    ? ($this->wallet->balance ?? 0)
                    : 0
            ),
            'device_platform' => $this->device_platform,
            'app_version' => $this->app_version,
            'is_rewarded' => $this->referral_rewarded_at !== null,
            'referral_rewarded_at' => \format_datetime_app_tz($this->referral_rewarded_at),
            'orders_count' => (int) ($this->getAttribute('orders_count') ?? 0),
            'orders_by_status' => $ordersByStatus,
            'completed_orders_count' => (int) ($ordersByStatus['completed'] ?? 0),
            'cancelled_orders_count' => (int) ($ordersByStatus['cancelled'] ?? 0),
            'total_order_amount' => round((float) ($this->getAttribute('total_order_amount') ?? 0), 3),
            'paid_invoices_count' => (int) ($this->getAttribute('paid_invoices_count') ?? 0),
            'total_paid_amount' => round((float) ($this->getAttribute('total_paid_amount') ?? 0), 3),
            'completed_payments_count' => (int) ($this->getAttribute('completed_payments_count') ?? 0),
            'completed_payments_amount' => round((float) ($this->getAttribute('completed_payments_amount') ?? 0), 3),
            'subscriptions_count' => (int) ($this->getAttribute('subscriptions_count') ?? 0),
            'active_subscriptions_count' => (int) ($this->getAttribute('active_subscriptions_count') ?? 0),
            'last_order_at' => \format_datetime_app_tz($this->getAttribute('last_order_at')),
            'last_paid_at' => \format_datetime_app_tz($this->getAttribute('last_paid_at')),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}
