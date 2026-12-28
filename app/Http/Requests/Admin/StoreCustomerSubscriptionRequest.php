<?php

namespace App\Http\Requests\Admin;

use App\Models\CustomerAddress;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreCustomerSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422)
        );
    }

    public function rules(): array
    {
        $rules = [
            'customer_id' => 'required|integer|exists:customers,id',
            'subscription_id' => 'required|integer|exists:subscriptions,id',
            'customer_address_id' => ['required', 'integer', 'exists:customer_addresses,id'],
            'orders_per_month' => 'required|integer|min:1|max:4',
            'start_date' => 'nullable|date|after_or_equal:today',
            'delivery_schedule' => 'required|array',
            'delivery_schedule.*' => 'required|date',
            'payment_method' => 'nullable|string|in:wallet,online_link',
            'src' => [
                'required_unless:payment_method,wallet',
                'nullable',
                'string',
                'in:knet,cc,apple_pay,wallet',
                function ($attribute, $value, $fail) {
                    if ($this->input('payment_method') === 'online_link' && $value === 'wallet') {
                        $fail('Payment source (src) must be knet, cc, or apple_pay for online payment.');
                    }
                },
            ],
        ];

        if ($this->filled('customer_id') && is_numeric($this->input('customer_id'))) {
            $customerId = (int) $this->input('customer_id');
            $rules['customer_address_id'][] = function ($attribute, $value, $fail) use ($customerId) {
                $address = CustomerAddress::find($value);
                if ($address && (int) $address->customer_id !== $customerId) {
                    $fail('The selected delivery address does not belong to this customer.');
                }
            };
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'customer_id.required' => 'Customer ID is required.',
            'customer_id.integer' => 'Customer ID must be a valid integer.',
            'customer_id.exists' => 'The selected customer does not exist.',
            'subscription_id.required' => 'Subscription ID is required.',
            'subscription_id.integer' => 'Subscription ID must be a valid integer.',
            'subscription_id.exists' => 'The selected subscription does not exist.',
            'customer_address_id.required' => 'Customer delivery address is required.',
            'customer_address_id.integer' => 'Customer address ID must be a valid integer.',
            'customer_address_id.exists' => 'The selected customer address does not exist.',
            'orders_per_month.required' => 'Orders per month is required.',
            'orders_per_month.min' => 'Orders per month must be at least 1.',
            'orders_per_month.max' => 'Orders per month must not exceed 4.',
            'start_date.date' => 'Start date must be a valid date.',
            'start_date.after_or_equal' => 'Start date must be today or a future date.',
            'delivery_schedule.required' => 'Delivery schedule is required.',
            'delivery_schedule.array' => 'Delivery schedule must be an array.',
            'delivery_schedule.*.required' => 'Each delivery date is required.',
            'delivery_schedule.*.date' => 'Each delivery date must be a valid date.',
            'payment_method.in' => 'Payment method must be wallet or online_link.',
            'src.required_unless' => 'Payment gateway source (src) is required for online payment.',
            'src.in' => 'Payment gateway source must be knet, cc, apple_pay, or wallet.',
        ];
    }

    /**
     * Validate monthly delivery template (one month only, repeated for subscription period).
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if (!$this->has('orders_per_month') || !is_array($this->delivery_schedule)) {
                return;
            }

            $ordersPerMonth = (int) $this->orders_per_month;
            $providedDates = $this->delivery_schedule;

            if (count($providedDates) !== $ordersPerMonth) {
                $validator->errors()->add(
                    'delivery_schedule',
                    "Please provide exactly {$ordersPerMonth} delivery date(s) for one month. They will repeat for the full subscription period."
                );

                return;
            }

            try {
                $original = collect($providedDates)
                    ->map(fn ($date) => Carbon::parse($date)->format('Y-m-d'))
                    ->values()
                    ->all();
            } catch (\Throwable) {
                return;
            }

            $sorted = collect($original)->sort()->values()->all();

            if ($sorted !== $original) {
                $validator->errors()->add(
                    'delivery_schedule',
                    'Delivery schedule dates must be sorted in ascending order within the month.'
                );
            }
        });
    }
}
