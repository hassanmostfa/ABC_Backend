<?php

namespace App\Http\Resources\Mobile;

use App\Support\Money;
use App\Support\SubscriptionSize;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Traits\ManagesFileUploads;

class OfferResource extends JsonResource
{
    use ManagesFileUploads;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Get language from request header
        $lang = $this->getLanguageFromHeader($request);
        
        // Calculate total price of all condition products
        $conditionProductsTotal = 0.00;
        foreach ($this->conditions as $condition) {
            $variant = $condition->productVariant;
            $product = $condition->product;
            
            if ($variant) {
                $unitPrice = (float) $variant->price;
            } elseif ($product) {
                $unitPrice = (float) $product->price;
            } else {
                $unitPrice = 0.00;
            }
            
            $quantity = (int) $condition->quantity;
            $conditionProductsTotal += $unitPrice * $quantity;
        }
        
        // Calculate total price of all reward products
        $rewardProductsTotal = 0.00;
        foreach ($this->rewards as $reward) {
            $variant = $reward->productVariant;
            $product = $reward->product;
            
            if ($variant) {
                $unitPrice = (float) $variant->price;
            } elseif ($product) {
                $unitPrice = (float) $product->price;
            } else {
                $unitPrice = 0.00;
            }
            
            $quantity = (int) $reward->quantity;
            $rewardProductsTotal += $unitPrice * $quantity;
        }
        
        // Calculate price_before_discount and price_after_discount based on reward_type
        if ($this->reward_type === 'products') {
            // For product rewards: before = conditions + rewards, after = conditions only (rewards are free)
            $priceBeforeDiscount = $conditionProductsTotal + $rewardProductsTotal;
            $priceAfterDiscount = $conditionProductsTotal;
            
        } elseif ($this->reward_type === 'discount') {
            // For discount rewards: before = conditions only, after = conditions - discount
            $priceBeforeDiscount = $conditionProductsTotal;
            
            // Calculate total discount from all rewards
            $totalDiscount = 0.00;
            foreach ($this->rewards as $reward) {
                if ($reward->discount_amount && $reward->discount_type) {
                    if ($reward->discount_type === 'percentage') {
                        // Percentage discount on total price
                        $discount = ($priceBeforeDiscount * (float) $reward->discount_amount) / 100;
                        $totalDiscount += $discount;
                    } else {
                        // Fixed discount amount
                        $totalDiscount += (float) $reward->discount_amount;
                    }
                }
            }
            // Don't allow discount to exceed total price
            $totalDiscount = min($totalDiscount, $priceBeforeDiscount);
            $priceAfterDiscount = max(0.00, $priceBeforeDiscount - $totalDiscount);
            
        } else {
            // No reward type or unknown type: before = after = conditions only
            $priceBeforeDiscount = $conditionProductsTotal;
            $priceAfterDiscount = $conditionProductsTotal;
        }
        
        return [
            'id' => $this->id,
            'title' => $lang === 'ar' ? $this->title_ar : $this->title_en,
            'description' => $lang === 'ar' ? $this->description_ar : $this->description_en,
            'in_stock' => $this->isOfferInStock(),
            'price_before_discount' => Money::format($priceBeforeDiscount),
            'price_after_discount' => Money::format($priceAfterDiscount),
            'sizes' => SubscriptionSize::fromOffer($this->resource),
            'conditions' => $this->conditions->map(function ($condition) use ($lang) {
                $product = $condition->product;
                $variant = $condition->productVariant;
                
                $originalPrice = $variant ? (float) $variant->price : ($product ? (float) $product->price : null);
                
                return [
                    'id' => $condition->id,
                    'product_id' => $product->id,
                    'product_name' => $lang === 'ar' ? $product->name_ar : $product->name_en,
                    'product_sku' => $product->sku,
                    'variant_id' => $variant ? $variant->id : null,
                    'variant_size' => $variant ? $variant->size : null,
                    'size' => SubscriptionSize::label($variant?->size, $condition->quantity),
                    'variant_short_item' => $variant ? $variant->short_item : null,
                    'variant_sku' => $variant ? $variant->sku : null,
                    'price' => Money::formatOrNull($originalPrice),
                    'available_quantity' => $variant ? $variant->quantity : null,
                    'image' => $variant && $variant->image ? $this->getFileUrl($variant->image, 'public', 'no-image.png') : null,
                    'variant_is_active' => $variant ? (bool) $variant->is_active : null,
                    'required_quantity' => $condition->quantity,
                    'is_active' => (bool) $condition->is_active,
                ];
            }),
            'rewards' => $this->rewards->map(function ($reward) use ($lang) {
                $product = $reward->product;
                $variant = $reward->productVariant;
                
                // Get original price
                $originalPrice = $variant ? (float) $variant->price : ($product ? (float) $product->price : null);
                
                return [
                    'id' => $reward->id,
                    'product_id' => $product ? $product->id : null,
                    'product_name' => $product ? ($lang === 'ar' ? $product->name_ar : $product->name_en) : null,
                    'product_sku' => $product ? $product->sku : null,
                    'variant_id' => $variant ? $variant->id : null,
                    'variant_size' => $variant ? $variant->size : null,
                    'size' => SubscriptionSize::label($variant?->size, $reward->quantity),
                    'variant_short_item' => $variant ? $variant->short_item : null,
                    'variant_sku' => $variant ? $variant->sku : null,
                    'price' => Money::formatOrNull($originalPrice),
                    'available_quantity' => $variant ? $variant->quantity : null,
                    'image' => $variant && $variant->image ? $this->getFileUrl($variant->image, 'public', 'no-image.png') : null,
                    'variant_is_active' => $variant ? (bool) $variant->is_active : null,
                    'reward_quantity' => $reward->quantity,
                    'discount_amount' => $reward->discount_amount ? Money::format($reward->discount_amount) : null,
                    'discount_type' => $reward->discount_type,
                    'is_active' => (bool) $reward->is_active,
                ];
            }),
            'offer_start_date' => \format_date_app_tz($this->offer_start_date),
            'offer_end_date' => \format_date_app_tz($this->offer_end_date),
            'is_active' => (bool) $this->is_active,
            'is_subscription' => (bool) $this->is_subscription,
            'image' => $this->getFileUrl($this->image, 'public', 'no-image.png'),
            'type' => $this->type,
            'points' => (int) $this->points,
            'charity_id' => $this->charity_id,
            'charity' => $this->whenLoaded('charity', function () use ($lang) {
                return [
                    'id' => $this->charity->id,
                    'name' => $lang === 'ar' ? $this->charity->name_ar : $this->charity->name_en,
                    'description' => $lang === 'ar' ? $this->charity->description_ar : $this->charity->description_en,
                ];
            }),
            'reward_type' => $this->reward_type,
            'status' => $this->getOfferStatus(),
            'created_at' => \format_date_app_tz($this->created_at),
            'updated_at' => \format_date_app_tz($this->updated_at),
        ];
    }

    /**
     * Get the offer status based on dates and active state
     */
    private function getOfferStatus(): string
    {
        if (!$this->is_active) {
            return 'inactive';
        }

        $now = now();
        
        if ($this->offer_start_date > $now) {
            return 'upcoming';
        }
        
        if ($this->offer_end_date < $now) {
            return 'expired';
        }
        
        return 'active';
    }

    /**
     * Get language from request header
     */
    private function getLanguageFromHeader(Request $request): string
    {
        $locale = strtolower($request->header('Accept-Language', $request->input('locale', 'ar')));
        return in_array($locale, ['ar', 'en']) ? $locale : 'ar';
    }

    private function isOfferInStock(): bool
    {
        foreach ($this->conditions as $condition) {
            if (!$condition->is_active) {
                continue;
            }

            $variant = $condition->productVariant;

            if (!$variant || !$variant->is_active || (int) $variant->quantity < (int) $condition->quantity) {
                return false;
            }
        }

        if ($this->reward_type === 'products') {
            foreach ($this->rewards as $reward) {
                if (!$reward->is_active) {
                    continue;
                }

                $variant = $reward->productVariant;

                if (!$variant || !$variant->is_active || (int) $variant->quantity < (int) $reward->quantity) {
                    return false;
                }
            }
        }

        return true;
    }
}

