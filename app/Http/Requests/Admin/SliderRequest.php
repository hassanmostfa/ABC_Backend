<?php

namespace App\Http\Requests\Admin;

use App\Models\Offer;
use App\Models\Subscription;
use App\Support\SliderTarget;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SliderRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $payload = [];

        if ($this->exists('target_type')) {
            $type = $this->input('target_type');
            $payload['target_type'] = ($type === '' || $type === 'null') ? null : $type;
        }

        if ($this->exists('target_value')) {
            $payload['target_value'] = SliderTarget::decodeIncomingValue($this->input('target_value'));
        }

        if ($payload !== []) {
            $this->merge($payload);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $imageRule = 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240'; // 10MB max
        $rules = [
            'image' => $imageRule,
            'image_ar' => $imageRule,
            'image_en' => $imageRule,
            'is_published' => 'boolean',
            'target_type' => ['nullable', 'string', Rule::in(SliderTarget::TYPES)],
            'target_value' => ['nullable', 'required_with:target_type'],
        ];

        // Create requires Arabic and English banners. Legacy `image` still fills both.
        if ($this->isMethod('POST') && $this->route('id') == null) {
            $rules['image'] = 'nullable|required_without_all:image_ar,image_en|image|mimes:jpeg,png,jpg,gif,webp|max:10240';
            $rules['image_ar'] = 'nullable|required_without:image|image|mimes:jpeg,png,jpg,gif,webp|max:10240';
            $rules['image_en'] = 'nullable|required_without:image|image|mimes:jpeg,png,jpg,gif,webp|max:10240';
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (!$this->exists('target_type') && !$this->exists('target_value')) {
                return;
            }

            $type = $this->input('target_type');
            $value = $this->input('target_value');

            if ($type === null || $type === '') {
                if ($value !== null && $value !== '') {
                    $validator->errors()->add('target_type', 'The target type is required when a target value is provided.');
                }
                return;
            }

            if ($value === null || $value === '') {
                $validator->errors()->add('target_value', 'The target value is required for the selected target type.');
                return;
            }

            if ($type === SliderTarget::TYPE_EXTERNAL_URL) {
                if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_URL)) {
                    $validator->errors()->add('target_value', 'The target value must be a valid URL.');
                }
                return;
            }

            if (!is_numeric($value)) {
                $validator->errors()->add('target_value', 'The target value must be a valid id.');
                return;
            }

            $id = SliderTarget::extractId($type, $value);

            if ($id === null || $id < 1) {
                $validator->errors()->add('target_value', 'The target value must be a valid id.');
                return;
            }

            if (!SliderTarget::recordExists($type, $id)) {
                $validator->errors()->add('target_value', 'The selected target does not exist.');
                return;
            }

            if ($type === SliderTarget::TYPE_OFFER) {
                $offer = Offer::query()->find($id);

                if (!$offer || $offer->is_subscription || $offer->isDashboardOnly()) {
                    $validator->errors()->add('target_value', 'The selected offer is not available in the app.');
                }
            }

            if ($type === SliderTarget::TYPE_SUBSCRIPTION) {
                $subscription = Subscription::query()->with('offer')->find($id);

                if (!$subscription || !$subscription->offer || $subscription->offer->isDashboardOnly()) {
                    $validator->errors()->add('target_value', 'The selected subscription is not available in the app.');
                }
            }
        });
    }

    /**
     * Normalized slider attributes, including compact stored target_value.
     *
     * @return array<string, mixed>
     */
    public function sliderAttributes(): array
    {
        $data = $this->validated();
        unset($data['image'], $data['image_ar'], $data['image_en']);

        if ($this->exists('target_type') || $this->exists('target_value')) {
            $type = $this->input('target_type');
            $data['target_type'] = $type ?: null;
            $data['target_value'] = SliderTarget::normalizeForStorage($data['target_type'], $this->input('target_value'));
        }

        return $data;
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'image.required' => 'Image is required.',
            'image.required_without_all' => 'Upload an Arabic banner and an English banner.',
            'image.image' => 'The file must be an image.',
            'image.mimes' => 'The image must be a file of type: jpeg, png, jpg, gif, webp.',
            'image.max' => 'The image must not exceed 10 MB.',
            'image_ar.required_without' => 'The Arabic banner is required.',
            'image_ar.image' => 'The Arabic banner must be an image.',
            'image_ar.mimes' => 'The Arabic banner must be a file of type: jpeg, png, jpg, gif, webp.',
            'image_ar.max' => 'The Arabic banner must not exceed 10 MB.',
            'image_en.required_without' => 'The English banner is required.',
            'image_en.image' => 'The English banner must be an image.',
            'image_en.mimes' => 'The English banner must be a file of type: jpeg, png, jpg, gif, webp.',
            'image_en.max' => 'The English banner must not exceed 10 MB.',
            'is_published.boolean' => 'The is_published field must be true or false.',
            'target_type.in' => 'The target type must be one of: product_variant, category, subcategory, offer, subscription, external_url.',
            'target_value.required_with' => 'The target value is required when a target type is provided.',
        ];
    }
}
