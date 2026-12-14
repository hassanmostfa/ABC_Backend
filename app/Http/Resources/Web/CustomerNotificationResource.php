<?php

namespace App\Http\Resources\Web;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerNotificationResource extends JsonResource
{
    protected function resolveLocale(Request $request): string
    {
        $customer = $request->user('sanctum');
        return ($customer && $customer->current_language === 'ar') ? 'ar' : 'en';
    }

    /**
     * Language for copy_label: LANG, then Accept-Language, then the customer's saved language.
     */
    protected function resolveCopyLocale(Request $request): string
    {
        $raw = $request->header('LANG') ?? $request->header('Accept-Language') ?? $request->header('X-Language');

        if (is_string($raw) && trim($raw) !== '') {
            $primary = strtolower(trim(explode(';', explode(',', $raw)[0])[0]));

            return str_starts_with($primary, 'ar') ? 'ar' : 'en';
        }

        return $this->resolveLocale($request);
    }

    protected function resolveTranslation(string $locale): ?\App\Models\NotificationTranslation
    {
        if ($this->relationLoaded('translations')) {
            return $this->translations->firstWhere('locale', $locale)
                ?? $this->translations->firstWhere('locale', 'en')
                ?? $this->translations->first();
        }

        return $this->translations()
            ->where('locale', $locale)
            ->orWhere('locale', 'en')
            ->orderByRaw("CASE WHEN locale = ? THEN 0 WHEN locale = 'en' THEN 1 ELSE 2 END", [$locale])
            ->first();
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $locale = $this->resolveLocale($request);
        $translation = $this->resolveTranslation($locale);
        $titleEn = $this->relationLoaded('translations')
            ? optional($this->translations->firstWhere('locale', 'en'))->title
            : optional($this->translations()->where('locale', 'en')->first())->title;
        $messageEn = $this->relationLoaded('translations')
            ? optional($this->translations->firstWhere('locale', 'en'))->message
            : optional($this->translations()->where('locale', 'en')->first())->message;
        $titleAr = $this->relationLoaded('translations')
            ? optional($this->translations->firstWhere('locale', 'ar'))->title
            : optional($this->translations()->where('locale', 'ar')->first())->title;
        $messageAr = $this->relationLoaded('translations')
            ? optional($this->translations->firstWhere('locale', 'ar'))->message
            : optional($this->translations()->where('locale', 'ar')->first())->message;

        return [
            'id' => $this->id,
            'title' => $translation?->title,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'message' => $translation?->message,
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'type' => $this->type,
            'copy_label' => notificationCopyLabel($this->copy_label_en, $this->copy_label_ar, $this->resolveCopyLocale($request)),
            'copy_value' => $this->copy_value,
            'is_read' => (bool) $this->is_read,
            'read_at' => \format_datetime_app_tz($this->read_at),
            'data' => $this->data,
            'created_at' => \format_datetime_app_tz($this->created_at),
        ];
    }
}

