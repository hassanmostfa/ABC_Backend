<?php

namespace App\Repositories\Offers;

use App\Models\Offer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Carbon\Carbon;

class OfferRepository implements OfferRepositoryInterface
{
    protected $model;

    public function __construct(Offer $offer)
    {
        $this->model = $offer;
    }

    /**
     * Get all offers with pagination, search and filters
     */
    public function getAllPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->model->with([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers'
        ]);

        // Filter by active offers only (for mobile API)
        if (isset($filters['active_only']) && $filters['active_only'] === true) {
            $query->active();
        }

        // Exclude subscription offers (for mobile and web APIs)
        if (isset($filters['exclude_subscription']) && $filters['exclude_subscription'] === true) {
            $query->where('is_subscription', false);
        }

        // Filter by subscription offers (for admin API)
        if (isset($filters['is_subscription']) && is_bool($filters['is_subscription'])) {
            $query->where('is_subscription', $filters['is_subscription']);
        }

        // Exclude dashboard-only offers (for mobile and website APIs)
        if (isset($filters['exclude_dashboard_only']) && $filters['exclude_dashboard_only'] === true) {
            $query->visibleOnStorefront();
        }

        // Filter by dashboard-only offers (for admin API)
        if (isset($filters['is_dashboard_only']) && is_bool($filters['is_dashboard_only'])) {
            $query->where('is_dashboard_only', $filters['is_dashboard_only']);
        }

        // Exclude customer-specific offers (for admin API)
        if (isset($filters['exclude_customer_offers']) && $filters['exclude_customer_offers'] === true) {
            $query->whereDoesntHave('customers');
        }

        // Search functionality
        if (isset($filters['search']) && !empty(trim($filters['search']))) {
            $search = trim($filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title_en', 'LIKE', "%{$search}%")
                  ->orWhere('title_ar', 'LIKE', "%{$search}%")
                  ->orWhere('description_en', 'LIKE', "%{$search}%")
                  ->orWhere('description_ar', 'LIKE', "%{$search}%");
            });
        }

        // Filter by type
        if (isset($filters['type']) && !empty(trim($filters['type']))) {
            $type = trim($filters['type']);
            $query->where('type', $type);
        }

        // Filter by category_id (through condition products only)
        if (isset($filters['category_id']) && is_numeric($filters['category_id'])) {
            $categoryId = (int) $filters['category_id'];
            $query->whereHas('conditions.product', function ($productQuery) use ($categoryId) {
                $productQuery->where('category_id', $categoryId);
            });
        }

        // Filter by subcategory_id (through condition products only)
        if (isset($filters['subcategory_id']) && is_numeric($filters['subcategory_id'])) {
            $subcategoryId = (int) $filters['subcategory_id'];
            $query->whereHas('conditions.product', function ($productQuery) use ($subcategoryId) {
                $productQuery->where('subcategory_id', $subcategoryId);
            });
        }

        // Filter by product_packaging_id (through condition variants only)
        if (isset($filters['product_packaging_id']) && is_numeric($filters['product_packaging_id'])) {
            $packagingId = (int) $filters['product_packaging_id'];
            $query->whereHas('conditions.productVariant', function ($variantQuery) use ($packagingId) {
                $variantQuery->where('product_packaging_id', $packagingId);
            });
        }

        // Filter by stock availability of offer line items (conditions + product rewards)
        if (isset($filters['stock_status']) && in_array($filters['stock_status'], ['in_stock', 'out_of_stock'], true)) {
            $query->stockStatus($filters['stock_status']);
        }

        if (!empty($filters['sort_by_price'])) {
            return $this->paginateSortedByPrice($query, $perPage);
        }

        // Default sorting by created_at desc
        $query->orderBy('created_at', 'desc');

        return $query->paginate($perPage);
    }

    /**
     * Get all offers
     */
    public function getAll(): Collection
    {
        return $this->model->with([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers'
        ])->get();
    }

    /**
     * Get offer by ID
     */
    public function findById(int $id): ?Offer
    {
        return $this->model->with([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers'
        ])->find($id);
    }

    /**
     * Create a new offer
     */
    public function create(array $data): Offer
    {
        return $this->model->create($data);
    }

    /**
     * Update offer
     */
    public function update(int $id, array $data): ?Offer
    {
        $offer = $this->model->find($id);
        
        if (!$offer) {
            return null;
        }

        $offer->update($data);
        return $offer->load([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers'
        ]);
    }

    /**
     * Delete offer
     */
    public function delete(int $id): bool
    {
        $offer = $this->model->find($id);
        
        if (!$offer) {
            return false;
        }

        return $offer->delete();
    }

    /**
     * Get offers related to a product variant (where variant appears in conditions only).
     * Matches only the specific variant ID.
     */
    public function getByProductVariantId(int $productVariantId, bool $activeOnly = true, bool $excludeSubscription = true, bool $excludeDashboardOnly = true): Collection
    {
        $query = $this->model->with([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers'
        ])->whereHas('conditions', function ($subQuery) use ($productVariantId) {
            $subQuery->where('product_variant_id', $productVariantId);
        });

        if ($activeOnly) {
            $query->active();
        }

        if ($excludeSubscription) {
            $query->where('is_subscription', false);
        }

        if ($excludeDashboardOnly) {
            $query->visibleOnStorefront();
        }

        return $query->get()
            ->sortBy(fn (Offer $offer) => $offer->priceAfterDiscount())
            ->values();
    }

    /**
     * Get offers assigned to a specific customer.
     */
    public function getByCustomerId(int $customerId, bool $activeOnly = false): Collection
    {
        $query = $this->model->with([
            'conditions.product',
            'conditions.productVariant',
            'rewards.product',
            'rewards.productVariant',
            'charity',
            'customers',
        ])->whereHas('customers', function ($customerQuery) use ($customerId) {
            $customerQuery->where('customers.id', $customerId);
        });

        if ($activeOnly) {
            $query->active();
        }

        return $query->orderBy('created_at', 'desc')->get();
    }

    /**
     * Paginate offers after sorting by payable price (price_after_discount), lowest first.
     */
    private function paginateSortedByPrice($query, int $perPage): LengthAwarePaginator
    {
        $offers = $query->get()
            ->sortBy(fn (Offer $offer) => $offer->priceAfterDiscount())
            ->values();

        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $offers->forPage($page, $perPage)->values(),
            $offers->count(),
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]
        );
    }

}
