<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OfferListFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'category_id' => $this->normalizeOptionalId($this->input('category_id') ?? $this->input('category')),
            'subcategory_id' => $this->normalizeOptionalId($this->input('subcategory_id') ?? $this->input('subcategory')),
            'product_packaging_id' => $this->normalizeOptionalId(
                $this->input('product_packaging_id') ?? $this->input('packaging_id') ?? $this->input('packaging')
            ),
        ]);
    }

    public function rules(): array
    {
        return [
            'per_page' => 'nullable|integer|min:1|max:100',
            'type' => 'nullable|in:normal,charity',
            'category_id' => 'nullable|integer|min:1',
            'subcategory_id' => 'nullable|integer|min:1',
            'product_packaging_id' => 'nullable|integer|min:1',
            'stock_status' => 'nullable|in:in_stock,out_of_stock',
            'search' => 'nullable|string|max:1000',
            'is_subscription' => 'nullable|boolean',
            'is_dashboard_only' => 'nullable|boolean',
            'exclude_customer_offers' => 'nullable|boolean',
            'active_only' => 'nullable|boolean',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function offerFilters(bool $activeOnly = false): array
    {
        $filters = [
            'type' => $this->input('type'),
            'category_id' => $this->input('category_id'),
            'subcategory_id' => $this->input('subcategory_id'),
            'product_packaging_id' => $this->input('product_packaging_id'),
            'stock_status' => $this->input('stock_status'),
            'search' => $this->input('search'),
            'is_subscription' => $this->input('is_subscription') !== null ? $this->boolean('is_subscription') : null,
            'is_dashboard_only' => $this->input('is_dashboard_only') !== null ? $this->boolean('is_dashboard_only') : null,
            'exclude_customer_offers' => $this->input('exclude_customer_offers') !== null ? $this->boolean('exclude_customer_offers') : null,
        ];

        if ($activeOnly || $this->boolean('active_only')) {
            $filters['active_only'] = true;
        }

        return array_filter($filters, function ($value, $key) {
            if ($key === 'active_only' || $key === 'is_subscription' || $key === 'is_dashboard_only' || $key === 'exclude_customer_offers') {
                return $value !== null;
            }

            return $value !== null && $value !== '';
        }, ARRAY_FILTER_USE_BOTH);
    }

    private function normalizeOptionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'null' || $value === 'undefined' || $value === 'all') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
