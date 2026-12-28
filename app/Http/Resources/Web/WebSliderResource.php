<?php

namespace App\Http\Resources\Web;

use App\Support\SliderTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Traits\ManagesFileUploads;

class WebSliderResource extends JsonResource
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
            'image' => $this->getFileUrl(
                $this->imageForLocale(\App\Models\Slider::localeFromRequest($request)),
                'public',
                'no-image.png'
            ),
            'target_type' => $this->target_type,
            'target_value' => SliderTarget::present($this->resource, $request),
        ];
    }
}

