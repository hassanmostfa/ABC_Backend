<?php

namespace App\Http\Requests\Mobile;

use App\Models\Customer;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;

class CalculatePointsDiscountRequest extends MobileFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $minPoints = max(1, Setting::minPointsToConvert());
        $user = Auth::guard('sanctum')->user();
        $availablePoints = $user instanceof Customer ? (int) ($user->points ?? 0) : null;
        $request = $this;

        return [
            'points' => [
                'required',
                'integer',
                'min:' . $minPoints,
                function ($attribute, $value, $fail) use ($availablePoints, $request) {
                    if ($availablePoints === null) {
                        return;
                    }

                    if ((int) $value > $availablePoints) {
                        $fail($request->msg(
                            'The customer does not have enough points. Available: ' . $availablePoints,
                            'العميل لا يملك نقاطاً كافية. المتاح: ' . $availablePoints
                        ));
                    }
                },
            ],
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
