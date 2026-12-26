<?php

namespace App\Support;

use App\Http\Resources\Mobile\SubscriptionResource;
use App\Models\Category;
use App\Models\Offer;
use App\Models\ProductVariant;
use App\Models\Slider;
use App\Models\Subcategory;
use App\Models\Subscription;
use App\Traits\ManagesFileUploads;
use Illuminate\Http\Request;

class SliderTarget
{
    use ManagesFileUploads;

    public const TYPE_PRODUCT_VARIANT = 'product_variant';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_SUBCATEGORY = 'subcategory';
    public const TYPE_OFFER = 'offer';
    public const TYPE_SUBSCRIPTION = 'subscription';
    public const TYPE_EXTERNAL_URL = 'external_url';

    public const TYPES = [
        self::TYPE_PRODUCT_VARIANT,
        self::TYPE_CATEGORY,
        self::TYPE_SUBCATEGORY,
        self::TYPE_OFFER,
        self::TYPE_SUBSCRIPTION,
        self::TYPE_EXTERNAL_URL,
    ];

    public const ID_TYPES = [
        self::TYPE_PRODUCT_VARIANT,
        self::TYPE_CATEGORY,
        self::TYPE_SUBCATEGORY,
        self::TYPE_OFFER,
        self::TYPE_SUBSCRIPTION,
    ];

    /**
     * Decode form-data JSON strings and empty values before validation.
     */
    public static function decodeIncomingValue(mixed $value): mixed
    {
        if ($value === '' || $value === 'null') {
            return null;
        }

        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (
            (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}'))
            || (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))
        ) {
            $decoded = json_decode($trimmed, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $value;
    }

    /**
     * Persist a compact target_value: IDs for linked records, URL string for links.
     */
    public static function normalizeForStorage(?string $type, mixed $value): mixed
    {
        if ($type === null || $type === '') {
            return null;
        }

        if ($type === self::TYPE_EXTERNAL_URL) {
            return is_string($value) ? trim($value) : $value;
        }

        return self::extractId($type, $value);
    }

    public static function extractId(?string $type, mixed $value): ?int
    {
        $value = self::decodeIncomingValue($value);

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Present target_value for API responses.
     * product_variant and subscription return objects; other types return the stored id/url.
     */
    public static function present(Slider $slider, Request $request): mixed
    {
        $type = $slider->target_type;
        $stored = $slider->target_value;

        if ($type === null || $stored === null || $stored === '') {
            return null;
        }

        return match ($type) {
            self::TYPE_PRODUCT_VARIANT => self::presentProductVariant((int) $stored),
            self::TYPE_SUBSCRIPTION => self::presentSubscription((int) $stored, $request),
            self::TYPE_CATEGORY, self::TYPE_SUBCATEGORY, self::TYPE_OFFER => (int) $stored,
            self::TYPE_EXTERNAL_URL => (string) $stored,
            default => $stored,
        };
    }

    public static function presentProductVariant(int $id): ?array
    {
        $variant = ProductVariant::query()
            ->with(['product.category', 'product.subcategory', 'productPackaging'])
            ->find($id);

        if (!$variant || !$variant->product) {
            return null;
        }

        $product = $variant->product;
        $helper = new self();

        return [
            'id' => $variant->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'name_en' => $product->name_en,
            'name_ar' => $product->name_ar,
            'description_en' => $product->description_en,
            'description_ar' => $product->description_ar,
            'product_sku' => $product->sku,
            'variant_sku' => $variant->sku,
            'size' => $variant->size,
            'short_item' => $variant->short_item,
            'product_packaging' => $variant->packagingSummary(),
            'quantity' => (int) $variant->quantity,
            'in_stock' => ((int) $variant->quantity > 0 && (bool) $variant->is_active),
            'price' => Money::format($variant->price),
            'image' => $variant->image
                ? $helper->getFileUrl($variant->image, 'public', 'no-image.png')
                : null,
            'is_active' => (bool) $variant->is_active,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name_ar' => $product->category->name_ar,
                'name_en' => $product->category->name_en,
            ] : null,
            'subcategory' => $product->subcategory ? [
                'id' => $product->subcategory->id,
                'name_ar' => $product->subcategory->name_ar,
                'name_en' => $product->subcategory->name_en,
            ] : null,
        ];
    }

    public static function presentSubscription(int $id, Request $request): ?array
    {
        $subscription = Subscription::query()
            ->with([
                'offer.conditions.product',
                'offer.conditions.productVariant',
                'offer.rewards.product',
                'offer.rewards.productVariant',
                'offer.charity',
            ])
            ->find($id);

        if (!$subscription) {
            return null;
        }

        return (new SubscriptionResource($subscription))->toArray($request);
    }

    public static function recordExists(string $type, int $id): bool
    {
        return match ($type) {
            self::TYPE_PRODUCT_VARIANT => ProductVariant::query()->whereKey($id)->exists(),
            self::TYPE_CATEGORY => Category::query()->whereKey($id)->exists(),
            self::TYPE_SUBCATEGORY => Subcategory::query()->whereKey($id)->exists(),
            self::TYPE_OFFER => Offer::query()->whereKey($id)->exists(),
            self::TYPE_SUBSCRIPTION => Subscription::query()->whereKey($id)->exists(),
            default => false,
        };
    }
}
