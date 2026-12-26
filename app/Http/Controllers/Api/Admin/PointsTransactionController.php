<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Admin\PointsTransactionResource;
use App\Models\PointsTransaction;
use App\Support\KuwaitPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PointsTransactionController extends BaseApiController
{
    /**
     * Display a listing of points transactions with pagination and filters.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'type' => 'nullable|in:points_to_wallet,points_earned,wallet_charge_bonus,points_redeemed,points_refunded',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = PointsTransaction::query()
            ->with('customer')
            ->orderBy('created_at', 'desc');

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }

        if ($request->filled('search')) {
            $this->applySearch($query, (string) $request->input('search'));
        }

        $perPage = $request->input('per_page', 15);
        $transactions = $query->paginate($perPage);

        $response = [
            'success' => true,
            'message' => 'Points transactions retrieved successfully',
            'data' => PointsTransactionResource::collection($transactions->items()),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
                'from' => $transactions->firstItem(),
                'to' => $transactions->lastItem(),
            ],
        ];

        $filters = [
            'customer_id' => $request->input('customer_id'),
            'type' => $request->input('type'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'search' => $request->input('search'),
        ];
        $filters = array_filter($filters, fn ($value) => $value !== null && $value !== '');

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Search by description, customer name, email, or phone
     * (phone supports local / +965 formats).
     */
    protected function applySearch(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        $phoneTerms = $this->phoneSearchTerms($search);

        $query->where(function (Builder $q) use ($search, $phoneTerms) {
            $q->where('description', 'LIKE', "%{$search}%")
                ->orWhereHas('customer', function (Builder $customerQuery) use ($search, $phoneTerms) {
                    $customerQuery->where(function (Builder $inner) use ($search, $phoneTerms) {
                        $inner->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('email', 'LIKE', "%{$search}%");

                        foreach ($phoneTerms as $term) {
                            $inner->orWhere('phone', 'LIKE', '%' . $term . '%');
                        }
                    });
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
}
