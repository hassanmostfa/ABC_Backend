<?php

namespace App\Repositories\Offers;

use App\Models\Offer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface OfferRepositoryInterface
{
    /**
     * Get all offers with pagination, search and filters
     */
    public function getAllPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator;

    /**
     * Get all offers
     */
    public function getAll(): Collection;

    /**
     * Get offer by ID
     */
    public function findById(int $id): ?Offer;

    /**
     * Create a new offer
     */
    public function create(array $data): Offer;

    /**
     * Update offer
     */
    public function update(int $id, array $data): ?Offer;

    /**
     * Delete offer
     */
    public function delete(int $id): bool;

    /**
     * Get offers related to a product variant (where variant appears in conditions only)
     */
    public function getByProductVariantId(int $productVariantId, bool $activeOnly = true, bool $excludeSubscription = true, bool $excludeDashboardOnly = true): Collection;

    /**
     * Get offers assigned to a specific customer.
     */
    public function getByCustomerId(int $customerId, bool $activeOnly = false): Collection;
}
