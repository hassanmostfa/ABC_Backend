<?php

namespace App\Http\Resources\Admin;

use App\Services\Wallet\CustomerWalletTransactionLedger;
use App\Traits\CustomerUnreadNotificationsCountTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    use CustomerUnreadNotificationsCountTrait;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $walletLedger = app(CustomerWalletTransactionLedger::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'customer_code' => $this->customer_code,
            'email' => $this->email,
            'points' => (int) ($this->points ?? 0),
            'referral_count' => (int) ($this->referrals_count ?? $this->referral_count),
            'wallet_balance' => (float) (
                $this->relationLoaded('wallet')
                    ? ($this->wallet->balance ?? 0)
                    : 0
            ),
            'current_language' => $this->current_language ?? 'en',
            'device_platform' => $this->device_platform,
            'app_version' => $this->app_version,
            'unread_notifications_count' => $this->getUnreadNotificationsCount($this->id),
            'is_active' => (bool) $this->is_active,
            'is_credit' => (bool) $this->is_credit,
            'wallet' => $this->whenLoaded('wallet', function () {
                return [
                    'id' => $this->wallet->id,
                    'balance' => (float) $this->wallet->balance,
                ];
            }),
            'wallet_transactions' => $this->when(
                $walletLedger->relationsLoaded($this->resource),
                fn () => $walletLedger->forCustomer($this->resource)
            ),
            'addresses' => $this->whenLoaded('addresses', function () {
                return CustomerAddressResource::collection($this->addresses);
            }),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}