<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\ManagesFileUploads;
use Carbon\Carbon;

class Offer extends Model
{
    use HasFactory, ManagesFileUploads;

    static string $STORAGE_DIR = "images/offers";

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'title_en',
        'title_ar',
        'description_en',
        'description_ar',
        'offer_start_date',
        'offer_end_date',
        'is_active',
        'is_subscription',
        'is_dashboard_only',
        'image',
        'type',
        'points',
        'charity_id',
        'reward_type',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'offer_start_date' => 'datetime',
        'offer_end_date' => 'datetime',
        'is_active' => 'boolean',
        'is_subscription' => 'boolean',
        'is_dashboard_only' => 'boolean',
        'points' => 'integer',
    ];

    /**
     * Get the offer conditions (target products)
     */
    public function conditions()
    {
        return $this->hasMany(OfferCondition::class);
    }

    /**
     * Get the offer rewards (gift products)
     */
    public function rewards()
    {
        return $this->hasMany(OfferReward::class);
    }

    /**
     * Get active conditions only
     */
    public function activeConditions()
    {
        return $this->hasMany(OfferCondition::class)->where('is_active', true);
    }

    /**
     * Get active rewards only
     */
    public function activeRewards()
    {
        return $this->hasMany(OfferReward::class)->where('is_active', true);
    }

    /**
     * Get the charity associated with this offer (if any)
     */
    public function charity()
    {
        return $this->belongsTo(Charity::class);
    }

    /**
     * Customers this offer is assigned to. Empty means a normal offer.
     */
    public function customers()
    {
        return $this->belongsToMany(Customer::class, 'customer_offer')->withTimestamps();
    }

    /**
     * Check if the offer is currently active based on dates and status
     */
    public function isActive(): bool
    {
        $now = Carbon::now();
        return $this->is_active === true 
            && $this->offer_start_date <= $now 
            && $this->offer_end_date >= $now;
    }

    /**
     * Check if the offer is expired
     */
    public function isExpired(): bool
    {
        return Carbon::now() > $this->offer_end_date;
    }

    /**
     * Check if the offer is not yet started
     */
    public function isNotStarted(): bool
    {
        return Carbon::now() < $this->offer_start_date;
    }

    /**
     * Scope to get only active offers
     */
    public function scopeActive($query)
    {
        $now = Carbon::now();
        return $query->where('is_active', true)
                    ->where('offer_start_date', '<=', $now)
                    ->where('offer_end_date', '>=', $now);
    }

    /**
     * Offers that may appear on mobile and website.
     */
    public function scopeVisibleOnStorefront($query)
    {
        return $query->where('is_dashboard_only', false)
            ->whereDoesntHave('customers');
    }

    /**
     * Offers assigned to one or more specific customers.
     */
    public function scopeCustomerSpecific($query)
    {
        return $query->whereHas('customers');
    }

    /**
     * Whether this offer is limited to the dashboard.
     */
    public function isDashboardOnly(): bool
    {
        return (bool) $this->is_dashboard_only || $this->isCustomerSpecific();
    }

    /**
     * Whether this offer is assigned to specific customers.
     */
    public function isCustomerSpecific(): bool
    {
        if ($this->relationLoaded('customers')) {
            return $this->customers->isNotEmpty();
        }

        return $this->customers()->exists();
    }

    /**
     * Whether this customer-specific offer is assigned to the given customer.
     */
    public function isAssignedToCustomer(?int $customerId): bool
    {
        if (!$customerId) {
            return false;
        }

        if ($this->relationLoaded('customers')) {
            return $this->customers->contains('id', $customerId);
        }

        return $this->customers()->where('customers.id', $customerId)->exists();
    }

    /**
     * Scope to get only expired offers
     */
    public function scopeExpired($query)
    {
        return $query->where('offer_end_date', '<', Carbon::now());
    }

    /**
     * Scope to get only upcoming offers
     */
    public function scopeUpcoming($query)
    {
        return $query->where('offer_start_date', '>', Carbon::now());
    }

    /**
     * Scope offers by stock availability of condition/reward line items.
     * Values: in_stock | out_of_stock
     */
    public function scopeStockStatus($query, string $stockStatus)
    {
        if (!in_array($stockStatus, ['in_stock', 'out_of_stock'], true)) {
            return $query;
        }

        if ($stockStatus === 'in_stock') {
            return $query->whereDoesntHave('conditions', fn ($q) => static::applyActiveLineItemStockFailure($q, 'offer_conditions'))
                ->where(function ($q) {
                    $q->where('reward_type', '!=', 'products')
                        ->orWhereDoesntHave('rewards', fn ($rewardQuery) => static::applyActiveLineItemStockFailure($rewardQuery, 'offer_rewards'));
                });
        }

        return $query->where(function ($q) {
            $q->whereHas('conditions', fn ($conditionQuery) => static::applyActiveLineItemStockFailure($conditionQuery, 'offer_conditions'))
                ->orWhere(function ($rewardScope) {
                    $rewardScope->where('reward_type', 'products')
                        ->whereHas('rewards', fn ($rewardQuery) => static::applyActiveLineItemStockFailure($rewardQuery, 'offer_rewards'));
                });
        });
    }

    /**
     * Active line item whose variant is missing, inactive, or under-stocked.
     */
    private static function applyActiveLineItemStockFailure($query, string $pivotTable): void
    {
        $query->where('is_active', true)
            ->where(function ($q) use ($pivotTable) {
                $q->whereDoesntHave('productVariant')
                    ->orWhereHas('productVariant', function ($variantQuery) use ($pivotTable) {
                        $variantQuery->where('is_active', false)
                            ->orWhereColumn('product_variants.quantity', '<', "{$pivotTable}.quantity");
                    });
            });
    }

    /**
     * Get the image URL for this offer
     */
    public function getImageUrlAttribute(): string
    {
        return $this->getFileUrl($this->image, 'public', 'no-image.png');
    }

    /**
     * Payable offer price (same as price_after_discount in offer list APIs).
     */
    public function priceAfterDiscount(): float
    {
        $conditionTotal = $this->lineItemsTotal($this->conditions);

        if ($this->reward_type === 'products') {
            return round($conditionTotal, 3);
        }

        if ($this->reward_type === 'discount') {
            $priceBeforeDiscount = $conditionTotal;
            $totalDiscount = 0.0;

            foreach ($this->rewards as $reward) {
                if ($reward->discount_amount && $reward->discount_type) {
                    if ($reward->discount_type === 'percentage') {
                        $totalDiscount += ($priceBeforeDiscount * (float) $reward->discount_amount) / 100;
                    } else {
                        $totalDiscount += (float) $reward->discount_amount;
                    }
                }
            }

            $totalDiscount = min($totalDiscount, $priceBeforeDiscount);

            return round(max(0.0, $priceBeforeDiscount - $totalDiscount), 3);
        }

        return round($conditionTotal, 3);
    }

    private function lineItemsTotal($items): float
    {
        $total = 0.0;

        foreach ($items as $item) {
            $variant = $item->productVariant;
            $product = $item->product;

            if ($variant) {
                $unitPrice = (float) $variant->price;
            } elseif ($product) {
                $unitPrice = (float) ($product->price ?? 0);
            } else {
                $unitPrice = 0.0;
            }

            $total += $unitPrice * (int) $item->quantity;
        }

        return $total;
    }

    /**
     * Delete the offer's image file
     */
    public function deleteImage(): bool
    {
        if ($this->image) {
            return $this->deleteFile($this->image, 'public');
        }
        return false;
    }
}
