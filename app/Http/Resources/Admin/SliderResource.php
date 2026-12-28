<?php

namespace App\Http\Resources\Admin;

use App\Support\SliderTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Traits\ManagesFileUploads;

class SliderResource extends JsonResource
{
    use ManagesFileUploads;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'image' => $this->getFileUrl($this->imageForLocale('en'), 'public', 'no-image.png'),
            'image_ar' => $this->getFileUrl($this->image_ar ?: $this->image, 'public', 'no-image.png'),
            'image_en' => $this->getFileUrl($this->image_en ?: $this->image, 'public', 'no-image.png'),
            'is_published' => (bool) $this->is_published,
            'target_type' => $this->target_type,
            'target_value' => SliderTarget::present($this->resource, $request),
            'created_at' => \format_datetime_app_tz($this->created_at),
            'updated_at' => \format_datetime_app_tz($this->updated_at),
        ];
    }
}

