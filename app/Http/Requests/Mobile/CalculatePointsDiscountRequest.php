<?php

namespace App\Http\Requests\Mobile;

class CalculatePointsDiscountRequest extends MobileFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'points' => 'required|integer|min:1',
            'order_amount' => 'nullable|numeric|min:0',
            'offer_discount' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'points.required' => $this->msg('Points amount is required.', 'مبلغ النقاط مطلوب.'),
            'points.integer' => $this->msg('Points must be a whole number.', 'النقاط يجب أن تكون رقماً صحيحاً.'),
            'points.min' => $this->msg('Points must be at least 1.', 'يجب أن تكون النقاط 1 على الأقل.'),
            'order_amount.numeric' => $this->msg('Order amount must be a number.', 'مبلغ الطلب يجب أن يكون رقماً.'),
            'offer_discount.numeric' => $this->msg('Offer discount must be a number.', 'خصم العرض يجب أن يكون رقماً.'),
        ];
    }
}
