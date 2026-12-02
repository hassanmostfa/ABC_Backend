<?php

namespace App\Http\Resources\Web;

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
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'points' => $this->points,
            'current_language' => $this->current_language ?? 'en',
            'unread_notifications_count' => $this->getUnreadNotificationsCount($this->id),
            'is_active' => $this->is_active,
            'is_completed' => $this->is_completed,
            'is_credit' => (bool) $this->is_credit,
            'referral_code' => $this->referral_code,
            'referral_count' => $this->referral_count,
            'email_verified_at' => \format_datetime_app_tz($this->email_verified_at),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}
