<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Slider extends Model
{
    use HasFactory;

    static string $STORAGE_DIR = "images/sliders";

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'image',
        'image_ar',
        'image_en',
        'is_published',
        'target_type',
        'target_value',
    ];

    /**
     * Banner path for the requested locale, falling back to the other language then the legacy image.
     */
    public function imageForLocale(string $locale): ?string
    {
        if ($locale === 'ar') {
            return $this->image_ar ?: ($this->image_en ?: $this->image);
        }

        return $this->image_en ?: ($this->image_ar ?: $this->image);
    }

    /**
     * Language from LANG, then Accept-Language, then X-Language. Defaults to English.
     */
    public static function localeFromRequest(Request $request): string
    {
        $raw = strtolower((string) (
            $request->header('LANG')
            ?? $request->header('Accept-Language')
            ?? $request->header('X-Language')
            ?? 'en'
        ));
        $primary = trim(explode(';', explode(',', $raw)[0])[0]);

        return str_starts_with($primary, 'ar') ? 'ar' : 'en';
    }

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_published' => 'boolean',
        'target_value' => 'json',
    ];
}
