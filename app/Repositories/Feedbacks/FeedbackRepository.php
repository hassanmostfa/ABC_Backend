<?php

namespace App\Repositories\Feedbacks;

use App\Models\Feedback;
use App\Support\KuwaitPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class FeedbackRepository implements FeedbackRepositoryInterface
{
    public function __construct(protected Feedback $model)
    {
    }

    /**
     * Get all feedbacks with pagination.
     */
    public function getAllPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->model->newQuery()->with(['customer', 'order']);

        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $this->applyFeedbackSearch($query, (string) $filters['search']);
        }

        if (isset($filters['rating']) && $filters['rating'] !== null) {
            $query->where('rating', (int) $filters['rating']);
        }

        if (isset($filters['order_id']) && $filters['order_id'] !== null) {
            $query->where('order_id', (int) $filters['order_id']);
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    /**
     * Search by customer name or phone (supports local / +965 formats).
     */
    protected function applyFeedbackSearch(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        $phoneTerms = $this->phoneSearchTerms($search);

        $query->whereHas('customer', function (Builder $customerQuery) use ($search, $phoneTerms) {
            $customerQuery->where(function (Builder $q) use ($search, $phoneTerms) {
                $q->where('name', 'LIKE', "%{$search}%");

                foreach ($phoneTerms as $term) {
                    $q->orWhere('phone', 'LIKE', '%' . $term . '%');
                }
            });
        });
    }

    /**
     * @return list<string>
     */
    protected function phoneSearchTerms(string $search): array
    {
        $terms = [trim($search)];
        $digitsOnly = preg_replace('/\D+/', '', $search) ?? '';

        if ($digitsOnly !== '') {
            $terms[] = $digitsOnly;

            $localDigits = KuwaitPhone::withoutCountryCode($digitsOnly);
            if ($localDigits !== '') {
                $terms[] = $localDigits;
                $terms[] = '965' . $localDigits;
                $terms[] = '+965' . $localDigits;
            }
        }

        return array_values(array_unique(array_filter($terms)));
    }

    /**
     * Create feedback.
     */
    public function create(array $data): Feedback
    {
        return $this->model->create($data);
    }
}
