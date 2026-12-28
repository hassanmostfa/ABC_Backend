<?php

namespace App\Http\Requests\Mobile;

use App\Models\Setting;
use Illuminate\Support\Facades\Auth;

class StoreOrderRequest extends MobileFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $customer = Auth::guard('sanctum')->user();
        $request = $this;
        $minPoints = Setting::minPointsToConvert();

        $rules = [
            'charity_id' => 'nullable|integer|exists:charities,id',
            'customer_address_id' => [
                'required',
                'integer',
                'exists:customer_addresses,id',
            ],
            'delivery_type' => 'nullable|in:pickup,delivery',
            'delivery_date' => 'required|date',
            'delivery_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'note' => 'nullable|string|max:1000',
            'payment_method' => [
                'nullable',
                'in:cash,card,online_link,bank_transfer,wallet,credit',
                function ($attribute, $value, $fail) use ($customer, $request) {
                    if ($value !== 'credit') {
                        return;
                    }
                    if (!$customer || !$customer->is_credit) {
                        $fail($request->msg(
                            'Credit payment is only available for credit customers.',
                            'الدفع الآجل متاح لعملاء الائتمان فقط.'
                        ));
                    }
                },
            ],
            'src' => 'required_if:payment_method,online_link|nullable|string|in:knet,cc,apple_pay',
            'offer_ids' => 'nullable|array',
            'offer_ids.*' => 'required_with:offer_ids|integer|exists:offers,id',
            'offers' => 'nullable|array',
            'offers.*.offer_id' => 'required_with:offers|integer|exists:offers,id',
            'offers.*.quantity' => 'required_with:offers.*.offer_id|integer|min:1',
            'offer_snapshot' => 'nullable|array',
            'coupon_code' => 'nullable|string|max:50',
            'used_points' => [
                'nullable',
                'integer',
                'min:' . $minPoints,
                function ($attribute, $value, $fail) use ($customer, $request) {
                    if (!$value) {
                        return;
                    }
                    if ($value && $value % 10 !== 0 && $value > 0) {
                        $fail($request->msg('Points must be a multiple of 10.', 'النقاط يجب أن تكون من مضاعفات 10.'));
                    }
                    if ($value && $customer) {
                        $customerPoints = $customer->points ?? 0;
                        if ($customerPoints < $value) {
                            $fail($request->msg('You do not have enough points. Available: ' . $customerPoints, 'النقاط غير كافية. المتاح: ' . $customerPoints));
                        }
                    } elseif ($value && !$customer) {
                        $fail($request->msg('Customer ID is required when using points.', 'معرف العميل مطلوب عند استخدام النقاط.'));
                    }
                },
            ],
            'items' => [
                'required_without_all:offer_ids,offers',
                'nullable',
                'array',
                function ($attribute, $value, $fail) use ($request) {
                    $offerIds = $request->input('offer_ids');
                    $offers = $request->input('offers');
                    $hasOffers = (!empty($offerIds) && is_array($offerIds) && count($offerIds) > 0)
                               || (!empty($offers) && is_array($offers) && count($offers) > 0);
                    if (!$hasOffers) {
                        if (empty($value) || !is_array($value) || count($value) === 0) {
                            $fail($request->msg('Items are required when no offers are provided.', 'المنتجات مطلوبة عند عدم وجود عروض.'));
                        }
                    }
                },
            ],
            'items.*.variant_id' => 'required_with:items|integer|exists:product_variants,id',
            'items.*.quantity' => 'required_with:items|integer|min:1',
        ];

        // Validate customer_address_id belongs to authenticated customer
        if ($customer) {
            $rules['customer_address_id'][] = function ($attribute, $value, $fail) use ($customer, $request) {
                $address = \App\Models\CustomerAddress::find($value);
                if ($address && $address->customer_id !== $customer->id) {
                    $fail($request->msg('The selected customer address does not belong to you.', 'العنوان المحدد لا ينتمي إليك.'));
                }
            };
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'charity_id.integer' => $this->msg('The charity ID must be a valid integer.', 'معرف الجمعية يجب أن يكون رقماً صحيحاً.'),
            'charity_id.exists' => $this->msg('The selected charity does not exist.', 'الجمعية المحددة غير موجودة.'),
            'customer_address_id.required' => $this->msg('The customer address ID is required.', 'عنوان التوصيل مطلوب.'),
            'customer_address_id.integer' => $this->msg('The customer address ID must be a valid integer.', 'معرف العنوان يجب أن يكون رقماً صحيحاً.'),
            'customer_address_id.exists' => $this->msg('The selected customer address does not exist.', 'العنوان المحدد غير موجود.'),
            'delivery_type.in' => $this->msg('The delivery type must be either pickup or delivery.', 'نوع التوصيل يجب أن يكون استلام أو توصيل.'),
            'delivery_date.required' => $this->msg('Delivery date is required.', 'تاريخ التوصيل مطلوب.'),
            'delivery_date.date' => $this->msg('Delivery date must be a valid date.', 'تاريخ التوصيل يجب أن يكون تاريخاً صالحاً.'),
            'delivery_time.required' => $this->msg('Delivery time is required.', 'وقت التوصيل مطلوب.'),
            'delivery_time.regex' => $this->msg(
                'Delivery time must be a valid time (e.g. 09:30 or 09:30:00).',
                'وقت التوصيل يجب أن يكون وقتاً صالحاً (مثل 09:30 أو 09:30:00).'
            ),
            'payment_method.in' => $this->msg('The payment method is invalid.', 'طريقة الدفع غير صالحة.'),
            'offer_ids.array' => $this->msg('The offer IDs must be an array.', 'معرفات العروض يجب أن تكون مصفوفة.'),
            'offer_ids.*.integer' => $this->msg('Each offer ID must be a valid integer.', 'كل معرف عرض يجب أن يكون رقماً صحيحاً.'),
            'offer_ids.*.exists' => $this->msg('One or more selected offers do not exist.', 'واحد أو أكثر من العروض المحددة غير موجود.'),
            'offers.array' => $this->msg('The offers must be an array.', 'العروض يجب أن تكون مصفوفة.'),
            'offers.*.offer_id.required' => $this->msg('The offer ID is required for each offer.', 'معرف العرض مطلوب لكل عرض.'),
            'offers.*.offer_id.integer' => $this->msg('Each offer ID must be a valid integer.', 'معرف العرض يجب أن يكون رقماً صحيحاً.'),
            'offers.*.offer_id.exists' => $this->msg('One or more selected offers do not exist.', 'واحد أو أكثر من العروض المحددة غير موجود.'),
            'offers.*.quantity.required' => $this->msg('The quantity is required for each offer.', 'الكمية مطلوبة لكل عرض.'),
            'offers.*.quantity.integer' => $this->msg('The quantity must be a valid integer.', 'الكمية يجب أن تكون رقماً صحيحاً.'),
            'offers.*.quantity.min' => $this->msg('The quantity must be at least 1.', 'الكمية يجب أن تكون 1 على الأقل.'),
            'offer_snapshot.array' => $this->msg('The offer snapshot must be an array.', 'لقطة العرض يجب أن تكون مصفوفة.'),
            'items.required' => $this->msg('At least one order item is required.', 'مطلوب منتج واحد على الأقل.'),
            'items.array' => $this->msg('The items must be an array.', 'المنتجات يجب أن تكون مصفوفة.'),
            'items.min' => $this->msg('At least one order item is required.', 'مطلوب منتج واحد على الأقل.'),
            'items.*.variant_id.required' => $this->msg('The variant ID is required for each item.', 'معرف المتغير مطلوب لكل منتج.'),
            'items.*.variant_id.integer' => $this->msg('The variant ID must be a valid integer.', 'معرف المتغير يجب أن يكون رقماً صحيحاً.'),
            'items.*.variant_id.exists' => $this->msg('The selected variant does not exist.', 'المتغير المحدد غير موجود.'),
            'items.*.quantity.required' => $this->msg('The quantity is required for each item.', 'الكمية مطلوبة لكل منتج.'),
            'items.*.quantity.integer' => $this->msg('The quantity must be a valid integer.', 'الكمية يجب أن تكون رقماً صحيحاً.'),
            'items.*.quantity.min' => $this->msg('The quantity must be at least 1.', 'الكمية يجب أن تكون 1 على الأقل.'),
            'used_points.integer' => $this->msg('The used points must be a valid integer.', 'النقاط المستخدمة يجب أن تكون رقماً صحيحاً.'),
            'used_points.min' => $this->msg('The minimum points to use is ' . Setting::minPointsToConvert() . '.', 'الحد الأدنى للنقاط المستخدمة هو ' . Setting::minPointsToConvert() . '.'),
            'src.required_if' => $this->msg('Payment source is required for online payment.', 'مصدر الدفع مطلوب للدفع الإلكتروني.'),
            'src.in' => $this->msg('Payment source must be knet, cc, or apple_pay.', 'مصدر الدفع يجب أن يكون knet أو cc أو apple_pay.'),
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'charity_id' => 'charity',
            'customer_address_id' => 'customer address',
            'delivery_type' => 'delivery type',
            'delivery_date' => 'delivery date',
            'delivery_time' => 'delivery time',
            'note' => 'note',
            'payment_method' => 'payment method',
            'offer_snapshot' => 'offer snapshot',
            'offers' => 'offers',
            'offers.*.offer_id' => 'offer ID',
            'offers.*.quantity' => 'quantity',
            'items' => 'order items',
            'items.*.variant_id' => 'variant',
            'items.*.quantity' => 'quantity',
            'used_points' => 'used points',
            'src' => 'payment source',
        ];
    }
}
