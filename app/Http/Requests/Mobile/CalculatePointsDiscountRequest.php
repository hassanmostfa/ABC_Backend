<?php

namespace App\Http\Requests\Mobile;

use App\Models\Setting;

class CalculatePointsDiscountRequest extends MobileFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $minPoints = max(1, Setting::minPointsToConvert());

        return [
            'points' => 'required|integer|min:' . $minPoints,
            'order_amount' => 'nullable|numeric|min:0',
            'offer_discount' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'points.required' => $this->msg('Points amount is required.', 'مبلغ النقاط مطلوب.'),
            'points.integer' => $this->msg('Points must be a whole number.', 'النقاط يجب أن تكون رقماً صحيحاً.'),
            'points.min' => $this->msg(
                'Minimum points to convert is ' . max(1, Setting::minPointsToConvert()) . '.',
                'الحد الأدنى لتحويل النقاط هو ' . max(1, Setting::minPointsToConvert()) . '.'
            ),
            'order_amount.numeric' => $this->msg('Order amount must be a number.', 'مبلغ الطلب يجب أن يكون رقماً.'),
            'offer_discount.numeric' => $this->msg('Offer discount must be a number.', 'خصم العرض يجب أن يكون رقماً.'),
        ];
    }
}
