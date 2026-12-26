<?php

namespace App\Services\Orders;

use App\Models\Coupon;
use App\Models\CouponDeviceUsage;
use App\Models\Customer;
use App\Models\Setting;
use App\Repositories\Coupons\CouponRepositoryInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CouponService
{
    public function __construct(protected CouponRepositoryInterface $couponRepository)
    {
    }

    public function validateAndCalculate(string $code, float $orderAmount, ?int $customerId = null): array
    {
        if ($orderAmount <= 0) {
            return [
                'success' => false,
                'message' => 'Order amount must be greater than zero.',
            ];
        }

        $coupon = $this->couponRepository->findByCode($code);
        if (!$coupon) {
            return [
                'success' => false,
                'message' => 'Invalid coupon code.',
            ];
        }

        if (!$coupon->is_active) {
            return [
                'success' => false,
                'message' => 'Coupon is inactive.',
            ];
        }

        if ($coupon->customer_id !== null) {
            if ($customerId === null || (int) $coupon->customer_id !== (int) $customerId) {
                return [
                    'success' => false,
                    'message' => 'This coupon is not valid for your account.',
                ];
            }
        }

        $now = now();
        if ($coupon->starts_at && $now->lt($coupon->starts_at)) {
            return [
                'success' => false,
                'message' => 'Coupon is not active yet.',
            ];
        }

        if ($coupon->expires_at && $now->gt($coupon->expires_at)) {
            return [
                'success' => false,
                'message' => 'Coupon has expired.',
            ];
        }

        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            return [
                'success' => false,
                'message' => 'Coupon usage limit reached.',
            ];
        }

        if ($orderAmount < (float) $coupon->minimum_order_amount) {
            return [
                'success' => false,
                'message' => 'Order amount does not meet the minimum required for this coupon.',
                'minimum_order_amount' => (float) $coupon->minimum_order_amount,
            ];
        }

        $discount = $this->calculateDiscount($coupon, $orderAmount);
        $finalAmount = max(0, $orderAmount - $discount);

        return [
            'success' => true,
            'message' => 'Coupon applied successfully.',
            'coupon' => $coupon,
            'discount_value' => round($discount, 3),
            'order_amount' => round($orderAmount, 3),
            'final_amount' => round($finalAmount, 3),
        ];
    }

    /**
     * Validate coupon by code for apply endpoint (date window + usage limit + optional customer and min order).
     *
     * @param  array{variant_ids?: int[]}  $orderContext  Optional: variant_ids for product_variant coupon, order_amount for min check
     */
    public function validateForApplyCode(
        string $code,
        ?int $customerId = null,
        ?float $orderAmount = null,
        array $orderContext = [],
        ?string $deviceId = null,
        bool $requireDevice = false
    ): array {
        return DB::transaction(function () use ($code, $customerId, $orderAmount, $orderContext, $deviceId, $requireDevice) {
            $coupon = Coupon::query()
                ->with('productVariants')
                ->where('code', strtoupper(trim($code)))
                ->lockForUpdate()
                ->first();

            if (!$coupon) {
                return [
                    'success' => false,
                    'message' => 'Invalid coupon code.',
                ];
            }

            if (!$coupon->is_active) {
                return [
                    'success' => false,
                    'message' => 'Coupon is inactive.',
                ];
            }

            if ($coupon->customer_id !== null) {
                if ($customerId === null || (int) $coupon->customer_id !== (int) $customerId) {
                    return [
                        'success' => false,
                        'message' => 'This coupon is not valid for your account.',
                    ];
                }
            }

            $now = now();
            if ($coupon->starts_at && $now->lt($coupon->starts_at)) {
                return [
                    'success' => false,
                    'message' => 'Coupon is not active yet.',
                ];
            }

            if ($coupon->expires_at && $now->gt($coupon->expires_at)) {
                return [
                    'success' => false,
                    'message' => 'Coupon has expired.',
                ];
            }

            if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
                return [
                    'success' => false,
                    'message' => 'Coupon usage limit reached.',
                ];
            }

            if ($orderAmount !== null && $orderAmount > 0 && $orderAmount < (float) $coupon->minimum_order_amount) {
                return [
                    'success' => false,
                    'message' => 'Order amount does not meet the minimum required for this coupon.',
                    'minimum_order_amount' => (float) $coupon->minimum_order_amount,
                ];
            }

            if ($coupon->type === Coupon::TYPE_PRODUCT_VARIANT) {
                $variantIds = $orderContext['variant_ids'] ?? [];
                $allowedIds = $coupon->productVariants->pluck('id')->all();
                if (!empty($allowedIds) && empty(array_intersect($variantIds, $allowedIds))) {
                    return [
                        'success' => false,
                        'message' => 'This coupon applies only to specific products. Add an eligible product to your cart.',
                    ];
                }
            }

            $deviceError = $this->deviceUsageError($coupon, $deviceId, $requireDevice);
            if ($deviceError !== null) {
                return $deviceError;
            }

            // Note: used_count is NOT incremented here - it will be incremented when order is successfully created
            return [
                'success' => true,
                'message' => 'Coupon is valid.',
                'coupon' => $coupon,
            ];
        });
    }

    /**
     * Validate coupon and compute discount for order placement (never trust client coupons_discount).
     * For product_variant coupons, discount is based only on eligible line nets (not full cart).
     *
     * @param  array{variant_ids?: int[], order_items?: array<int, array{variant_id?: int, total_price?: float|int|string, discount?: float|int|string}>}  $orderContext
     * @return array{coupons_discount: float, coupon: Coupon, coupon_code: string, eligible_variant_ids: ?array<int>}
     *
     * @throws \InvalidArgumentException
     */
    public function resolveDiscountForOrder(
        string $couponCode,
        float $orderAmountAfterOffers,
        ?int $customerId = null,
        array $orderContext = [],
        ?string $deviceId = null,
        bool $requireDevice = false
    ): array {
        if ($orderAmountAfterOffers <= 0) {
            throw new \InvalidArgumentException('Order amount must be greater than zero to apply a coupon.');
        }

        $validation = $this->validateForApplyCode(
            $couponCode,
            $customerId,
            $orderAmountAfterOffers,
            $orderContext,
            $deviceId,
            $requireDevice
        );

        if (!$validation['success']) {
            throw new \InvalidArgumentException($validation['message']);
        }

        $coupon = $validation['coupon'];
        $computed = $this->computeDiscountForCoupon($coupon, $orderAmountAfterOffers, $orderContext);
        if ($computed['coupons_discount'] <= 0 && $coupon->type === Coupon::TYPE_PRODUCT_VARIANT) {
            throw new \InvalidArgumentException(
                'This coupon applies only to specific products. Add an eligible product to your cart.'
            );
        }

        return [
            'coupons_discount' => $computed['coupons_discount'],
            'coupon' => $coupon,
            'coupon_code' => $coupon->code,
            'eligible_variant_ids' => $computed['eligible_variant_ids'],
        ];
    }

    /**
     * Recalculate an already-redeemed coupon against a new cart.
     * Usage, device, expiry, and active checks are skipped so an edit cannot
     * fail just because the original redemption already consumed the coupon.
     * Minimum order and product eligibility still apply to the new cart.
     *
     * @param  array{variant_ids?: int[], order_items?: array<int, array{variant_id?: int, total_price?: float|int|string, discount?: float|int|string}>}  $orderContext
     * @return array{found: bool, coupons_discount: float, coupon_code: ?string, eligible_variant_ids: ?array<int>}
     */
    public function recalculateDiscountForExistingOrder(
        string $couponCode,
        float $orderAmountAfterOffers,
        ?int $customerId = null,
        array $orderContext = []
    ): array {
        $normalized = strtoupper(trim($couponCode));
        $empty = [
            'found' => false,
            'coupons_discount' => 0.0,
            'coupon_code' => $normalized !== '' ? $normalized : null,
            'eligible_variant_ids' => null,
        ];

        if ($normalized === '') {
            return $empty;
        }

        $coupon = Coupon::query()
            ->with('productVariants')
            ->where('code', $normalized)
            ->first();

        if (!$coupon) {
            return $empty;
        }

        $kept = [
            'found' => true,
            'coupons_discount' => 0.0,
            'coupon_code' => $coupon->code,
            'eligible_variant_ids' => null,
        ];

        if ($coupon->customer_id !== null) {
            if ($customerId === null || (int) $coupon->customer_id !== (int) $customerId) {
                return $kept;
            }
        }

        if ($orderAmountAfterOffers <= 0) {
            return $kept;
        }

        if ($orderAmountAfterOffers < (float) $coupon->minimum_order_amount) {
            return $kept;
        }

        $computed = $this->computeDiscountForCoupon($coupon, $orderAmountAfterOffers, $orderContext);

        return [
            'found' => true,
            'coupons_discount' => $computed['coupons_discount'],
            'coupon_code' => $coupon->code,
            'eligible_variant_ids' => $computed['eligible_variant_ids'],
        ];
    }

    /**
     * @param  array{variant_ids?: int[], order_items?: array<int, array{variant_id?: int, total_price?: float|int|string, discount?: float|int|string}>}  $orderContext
     * @return array{coupons_discount: float, eligible_variant_ids: ?array<int>}
     */
    private function computeDiscountForCoupon(Coupon $coupon, float $orderAmountAfterOffers, array $orderContext): array
    {
        $eligibleVariantIds = null;
        $discountBase = $orderAmountAfterOffers;

        if ($coupon->type === Coupon::TYPE_PRODUCT_VARIANT) {
            $allowedIds = $coupon->productVariants->pluck('id')->map(fn ($id) => (int) $id)->all();
            $eligibleVariantIds = $allowedIds;
            $discountBase = 0.0;

            foreach ($orderContext['order_items'] ?? [] as $row) {
                $variantId = (int) ($row['variant_id'] ?? 0);
                if ($variantId <= 0 || !in_array($variantId, $allowedIds, true)) {
                    continue;
                }
                $lineTotal = (float) ($row['total_price'] ?? 0);
                $lineDiscount = (float) ($row['discount'] ?? 0);
                $discountBase += max(0, $lineTotal - $lineDiscount);
            }
        }

        if ($discountBase <= 0) {
            return [
                'coupons_discount' => 0.0,
                'eligible_variant_ids' => $eligibleVariantIds,
            ];
        }

        $discount = $this->calculateDiscount($coupon, $discountBase);
        $discount = min($discount, $discountBase);

        return [
            'coupons_discount' => round($discount, 3),
            'eligible_variant_ids' => $eligibleVariantIds,
        ];
    }

    /**
     * Increment coupon usage count (call within order creation transaction after order is successfully created).
     * When a device id is present, also record that this device redeemed the coupon.
     */
    public function incrementCouponUsage(
        string $code,
        ?string $deviceId = null,
        ?int $customerId = null,
        ?int $orderId = null
    ): bool {
        $coupon = Coupon::where('code', strtoupper(trim($code)))
            ->lockForUpdate()
            ->first();

        if (!$coupon) {
            return false;
        }

        if ($deviceId !== null && $deviceId !== '') {
            CouponDeviceUsage::query()
                ->where('device_id', $deviceId)
                ->lockForUpdate()
                ->get();

            $deviceError = $this->deviceUsageError($coupon, $deviceId, false);
            if ($deviceError !== null) {
                throw new \InvalidArgumentException($deviceError['message']);
            }

            try {
                CouponDeviceUsage::create([
                    'coupon_id' => $coupon->id,
                    'customer_id' => $customerId,
                    'order_id' => $orderId,
                    'device_id' => $deviceId,
                    'device_scope' => CouponDeviceUsage::scopeFor($coupon),
                ]);
            } catch (QueryException $e) {
                if ((string) $e->getCode() === '23000') {
                    throw new \InvalidArgumentException($this->deviceReuseMessage($coupon));
                }

                throw $e;
            }
        }

        $coupon->increment('used_count');
        return true;
    }

    /**
     * @return array{success: false, message: string}|null
     */
    private function deviceUsageError(Coupon $coupon, ?string $deviceId, bool $requireDevice): ?array
    {
        if ($deviceId === null || $deviceId === '') {
            if (!$requireDevice) {
                return null;
            }

            return [
                'success' => false,
                'message' => 'A valid device id is required to use this coupon.',
            ];
        }

        $alreadyUsed = CouponDeviceUsage::query()
            ->where('device_id', $deviceId)
            ->where('device_scope', CouponDeviceUsage::scopeFor($coupon))
            ->exists();

        if (!$alreadyUsed) {
            return null;
        }

        return [
            'success' => false,
            'message' => $this->deviceReuseMessage($coupon),
        ];
    }

    private function deviceReuseMessage(Coupon $coupon): string
    {
        if ($coupon->type === Coupon::TYPE_WELCOME) {
            return 'A welcome coupon has already been used on this device.';
        }

        return 'This coupon has already been used on this device.';
    }

    /**
     * Create a welcome coupon for a newly registered customer (valid for one month, one-time use).
     * Returns null if welcome coupon is disabled in settings.
     */
    public function createWelcomeCouponForCustomer(Customer $customer): ?Coupon
    {
        $enabled = Setting::getValue('welcome_coupon_enabled', '1');
        if ($enabled !== '1' && $enabled !== 1) {
            return null;
        }

        $code = 'WELCOME' . strtoupper(Str::random(6));
        while (Coupon::where('code', $code)->exists()) {
            $code = 'WELCOME' . strtoupper(Str::random(6));
        }

        $discountType = Setting::getValue('welcome_coupon_discount_type', 'percentage');
        $discountValue = (float) Setting::getValue('welcome_coupon_discount_value', '10');
        $minimumOrderAmount = (float) Setting::getValue('welcome_coupon_minimum_order_amount', '0');
        $maximumDiscountAmount = $this->welcomeCouponMaximumDiscountAmount();
        if (! in_array($discountType, ['percentage', 'fixed'], true)) {
            $discountType = 'percentage';
        }

        $coupon = $this->couponRepository->create([
            'code' => $code,
            'type' => Coupon::TYPE_WELCOME,
            'name' => 'Welcome coupon - ' . $customer->name,
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'minimum_order_amount' => $minimumOrderAmount,
            'maximum_discount_amount' => $maximumDiscountAmount,
            'usage_limit' => 1,
            'used_count' => 0,
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'is_active' => true,
            'customer_id' => $customer->id,
        ]);

        $discountText = $discountType === 'percentage'
            ? $discountValue . '%'
            : $discountValue . ' KWD';
        if ($maximumDiscountAmount !== null) {
            $discountText .= ' (max ' . $maximumDiscountAmount . ' KWD)';
        }
        $expiresAt = $coupon->expires_at?->format('Y-m-d') ?? '';

        $messageEn = 'Your welcome coupon code: ' . $coupon->code . '. Discount: ' . $discountText . '. Valid for one month. Use it at checkout!';
        $messageAr = 'كود كوبون الترحيب الخاص بك: ' . $coupon->code . '. الخصم: ' . $discountText . '. صالح لمدة شهر. استخدمه عند الدفع!';

        sendNotification(
            null,
            $customer->id,
            'Welcome coupon',
            $messageEn,
            'welcome_coupon',
            [
                'coupon_code' => $coupon->code,
                'coupon_id' => (string) $coupon->id,
                'discount_type' => $discountType,
                'discount_value' => (string) $discountValue,
                'maximum_discount_amount' => $maximumDiscountAmount !== null ? (string) $maximumDiscountAmount : '',
                'expires_at' => $expiresAt,
            ],
            'كوبون الترحيب',
            $messageAr,
            'Welcome coupon',
            $messageEn,
            'Copy coupon',
            'نسخ الكوبون',
            $coupon->code
        );

        return $coupon;
    }

    /**
     * Cap for a welcome coupon, from settings. Blank or zero means no cap.
     */
    private function welcomeCouponMaximumDiscountAmount(): ?float
    {
        $raw = Setting::getValue('welcome_coupon_maximum_discount_amount', '');
        if (! is_numeric($raw) || (float) $raw <= 0) {
            return null;
        }

        return round((float) $raw, 3);
    }

    public function calculateDiscount(Coupon $coupon, float $orderAmount): float
    {
        if ($coupon->discount_type === 'percentage') {
            $discount = ($orderAmount * (float) $coupon->discount_value) / 100;
        } else {
            $discount = (float) $coupon->discount_value;
        }

        if ($coupon->maximum_discount_amount !== null) {
            $discount = min($discount, (float) $coupon->maximum_discount_amount);
        }

        return min($discount, $orderAmount);
    }

    /**
     * Backend-calculated final discount for the coupon apply endpoint, so
     * the frontend does not need to compute it (including the coupon's
     * maximum_discount_amount cap when one is set).
     *
     * The discount base is $orderAmount (total after offer discounts),
     * except for product_variant coupons where only eligible items count:
     * there the caller must provide $eligibleOrderAmount (net amount of the
     * eligible cart lines). When the needed base is missing or not positive,
     * the calculated values are null (coupon is still validated/applied).
     *
     * `final_amount` is discount_base_amount - final_discount, i.e. before
     * points discount, tax, and delivery fee (apply does not know those).
     *
     * @return array{discount_base_amount: ?float, final_discount: ?float, final_amount: ?float, is_maximum_discount_applied: bool}
     */
    public function calculateFinalDiscount(Coupon $coupon, ?float $orderAmount, ?float $eligibleOrderAmount = null): array
    {
        $base = $coupon->type === Coupon::TYPE_PRODUCT_VARIANT ? $eligibleOrderAmount : $orderAmount;

        if ($base === null || $base <= 0) {
            return [
                'discount_base_amount' => null,
                'final_discount' => null,
                'final_amount' => null,
                'is_maximum_discount_applied' => false,
            ];
        }

        $base = round((float) $base, 3);

        $uncappedDiscount = $coupon->discount_type === 'percentage'
            ? ($base * (float) $coupon->discount_value) / 100
            : (float) $coupon->discount_value;

        $maximumDiscount = $coupon->maximum_discount_amount !== null
            ? (float) $coupon->maximum_discount_amount
            : null;

        $finalDiscount = round(min($this->calculateDiscount($coupon, $base), $base), 3);

        return [
            'discount_base_amount' => $base,
            'final_discount' => $finalDiscount,
            'final_amount' => round(max(0, $base - $finalDiscount), 3),
            'is_maximum_discount_applied' => $maximumDiscount !== null && $uncappedDiscount > $maximumDiscount,
        ];
    }
}
