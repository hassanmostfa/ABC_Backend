<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Admin\RefundRequestResource;
use App\Models\RefundRequest;
use App\Services\Payment\RefundRequestService;
use App\Support\KuwaitPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class RefundRequestController extends BaseApiController
{
    public function __construct(
        protected RefundRequestService $refundRequestService
    ) {}

    /**
     * List refund requests with pagination
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,approved,rejected',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = RefundRequest::with(['order', 'customer', 'customerSubscription'])->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $this->applyCustomerNameOrPhoneSearch($query, (string) $request->input('search'));
        }

        $perPage = $request->input('per_page', 15);
        $refundRequests = $query->paginate($perPage);

        return $this->paginatedResponse(
            $refundRequests->through(fn ($r) => new RefundRequestResource($r)),
            'Refund requests retrieved successfully'
        );
    }

    /**
     * Restrict refund requests to ones whose customer name or phone matches the search.
     */
    protected function applyCustomerNameOrPhoneSearch(Builder $query, string $search): void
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
     * Show single refund request
     */
    public function show(int $id): JsonResponse
    {
        $refundRequest = RefundRequest::with(['order', 'customer', 'invoice', 'customerSubscription'])->find($id);

        if (!$refundRequest) {
            return $this->notFoundResponse('Refund request not found');
        }

        return $this->successResponse(new RefundRequestResource($refundRequest), 'Refund request retrieved');
    }

    /**
     * Approve refund request. The amount is refunded manually and is not added to the customer wallet.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        try {
            $result = $this->refundRequestService->approve($id, $request->input('admin_notes'));

            if (!$result['success']) {
                return $this->errorResponse($result['message'], 400);
            }

            logAdminActivity('approved', 'RefundRequest', $id);

            return $this->successResponse(
                new RefundRequestResource($result['refund_request']),
                $result['message']
            );
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }

    /**
     * Reject refund request
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $result = $this->refundRequestService->reject($id, $request->input('admin_notes'));

        if (!$result['success']) {
            return $this->errorResponse($result['message'], 400);
        }

        logAdminActivity('rejected', 'RefundRequest', $id);

        return $this->successResponse(
            new RefundRequestResource($result['refund_request']),
            $result['message']
        );
    }
}
