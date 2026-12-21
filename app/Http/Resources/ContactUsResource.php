<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContactUsResource extends JsonResource
{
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
            'phone_code' => $this->phone_code,
            'phone' => $this->phone,
            'message' => $this->message,
            'is_read' => (bool) $this->is_read,
            'is_replied' => $this->reply !== null && $this->reply !== '',
            'reply' => $this->reply,
            'replied_at' => \format_datetime_app_tz($this->replied_at),
            'replied_by' => $this->whenLoaded('repliedBy', function () {
                if (!$this->repliedBy) {
                    return null;
                }

                return [
                    'id' => $this->repliedBy->id,
                    'name' => $this->repliedBy->name,
                    'email' => $this->repliedBy->email,
                ];
            }),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}
