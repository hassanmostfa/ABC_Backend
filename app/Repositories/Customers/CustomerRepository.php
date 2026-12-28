<?php

namespace App\Repositories\Customers;

use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class CustomerRepository implements CustomerRepositoryInterface
{
    protected $model;

    public function __construct(Customer $customer)
    {
        $this->model = $customer;
    }

    /**
     * Get all customers with pagination, search and filters
     */
    public function getAllPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->withCompletedReferralsCount($this->model->with($this->customerRelations()));

        // Search functionality
        if (isset($filters['search']) && !empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('phone', 'LIKE', "%{$search}%")
                  ->orWhere('email', 'LIKE', "%{$search}%")
                  ->orWhere('app_version', 'LIKE', "%{$search}%");
            });
        }

        // Filter by status
        if (isset($filters['status']) && $filters['status'] !== '') {
            if ($filters['status'] === 'active') {
                $query->where('is_active', true);
            } elseif ($filters['status'] === 'inactive') {
                $query->where('is_active', false);
            }
        }

        // Filter by mobile platform
        if (isset($filters['platform']) && $filters['platform'] !== '') {
            $query->where('device_platform', $filters['platform']);
        }

        // Filter by account completion
        if (isset($filters['is_completed'])) {
            $query->where('is_completed', (bool) $filters['is_completed']);
        }

        // Customers with money in their wallet
        if (!empty($filters['has_wallet_balance'])) {
            $query->whereHas('wallet', function ($walletQuery) {
                $walletQuery->where('balance', '>', 0);
            });
        }

        // Customers who have at least one completed referral
        if (!empty($filters['has_referrals'])) {
            $query->whereHas('referrals', function ($referralsQuery) {
                $referralsQuery->where('is_completed', true);
            });
        }

        // Filter by points range
        if (isset($filters['min_points']) && is_numeric($filters['min_points'])) {
            $query->where('points', '>=', $filters['min_points']);
        }

        if (isset($filters['max_points']) && is_numeric($filters['max_points'])) {
            $query->where('points', '<=', $filters['max_points']);
        }

        // Sort functionality
        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortOrder = $filters['sort_order'] ?? 'desc';
        
        // Validate sort fields
        $allowedSortFields = ['name', 'phone', 'email', 'points', 'is_active', 'created_at', 'updated_at'];
        if (!in_array($sortBy, $allowedSortFields)) {
            $sortBy = 'created_at';
        }
        
        $allowedSortOrders = ['asc', 'desc'];
        if (!in_array($sortOrder, $allowedSortOrders)) {
            $sortOrder = 'desc';
        }

        $query->orderBy($sortBy, $sortOrder);

        return $query->paginate($perPage);
    }

    /**
     * Eager-load the number of completed customers referred by each customer
     * as `referrals_count` (same definition as Customer::getReferralCountAttribute()).
     */
    protected function withCompletedReferralsCount($query)
    {
        return $query->withCount([
            'referrals as referrals_count' => fn ($referralsQuery) => $referralsQuery->where('is_completed', true),
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    protected function customerRelations(): array
    {
        return [
            'wallet',
            'addresses.country',
            'addresses.governorate',
            'addresses.area',
            'payments' => function ($query) {
                $query->where(function ($walletQuery) {
                    $walletQuery
                        ->where(function ($topUpQuery) {
                            $topUpQuery->where('type', Payment::TYPE_WALLET_CHARGE)
                                ->whereIn('status', [
                                    Payment::STATUS_COMPLETED,
                                    Payment::STATUS_REFUNDED,
                                ]);
                        })
                        ->orWhere(function ($spendQuery) {
                            $spendQuery->where('method', 'wallet')
                                ->where('type', '!=', Payment::TYPE_WALLET_CHARGE)
                                ->whereIn('status', [
                                    Payment::STATUS_COMPLETED,
                                    Payment::STATUS_REFUNDED,
                                ]);
                        });
                })
                    ->orderByDesc('paid_at')
                    ->orderByDesc('created_at');
            },
            'walletPaidOrders' => function ($query) {
                $query->with(['invoice:id,order_id,amount_due,status,paid_at'])
                    ->orderByDesc('created_at');
            },
            'pointsWalletConversions',
        ];
    }

    /**
     * Get all customers
     */
    public function getAll(): Collection
    {
        return $this->model->with($this->customerRelations())->get();
    }

    /**
     * Get customer by ID
     */
    public function findById(int $id): ?Customer
    {
        return $this->withCompletedReferralsCount($this->model->with($this->customerRelations()))->find($id);
    }

    /**
     * Create a new customer
     */
    public function create(array $data): Customer
    {
        return $this->model->create($data);
    }

    /**
     * Update customer
     */
    public function update(int $id, array $data): ?Customer
    {
        $customer = $this->findById($id);
        
        if ($customer) {
            $customer->update($data);
            return $customer->fresh($this->customerRelations());
        }

        return null;
    }

    /**
     * Delete customer
     */
    public function delete(int $id): bool
    {
        $customer = $this->findById($id);
        
        if ($customer) {
            return $customer->delete();
        }

        return false;
    }

    /**
     * Get active customers only
     */
    public function getActive(): Collection
    {
        return $this->model->with($this->customerRelations())->active()->get();
    }

    /**
     * Get inactive customers only
     */
    public function getInactive(): Collection
    {
        return $this->model->with($this->customerRelations())->inactive()->get();
    }
}
