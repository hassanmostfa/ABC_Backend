<?php

namespace App\Http\Controllers\Api\Mobile\points_transactions;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Mobile\CalculatePointsDiscountRequest;
use App\Http\Resources\Mobile\CustomerResource;
use App\Http\Resources\Mobile\PointsTransactionResource;
use App\Models\Customer;
use App\Models\Setting;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Services\Points\PointsService;
use App\Services\Points\PointsTransactionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class PointsTransactionController extends BaseApiController
{
    public function __construct(
        protected PointsTransactionService $pointsTransactionService,
        protected PointsService $pointsService,
        protected CustomerRepositoryInterface $customerRepository
    ) {}

    /**
     * Get points convert settings (one_point_money_value, min_points_to_convert).
     * Public so the app can show rate and minimum before convert.
     */
    public function convertSettings(): JsonResponse
    {
        $onePointMoneyValue = (float) Setting::getValue('one_point_money_value', Setting::getValue('one_point_dicount'));
        $minPointsToConvert = (int) Setting::getValue('min_points_to_convert', 10);

        return $this->successResponse([
            'one_point_money_value' => $onePointMoneyValue,
            'min_points_to_convert' => $minPointsToConvert,
        ], 'Points convert settings retrieved successfully');
    }

    /**
     * Return the order discount for a given number of points.
     * Uses the same one_point_money_value rate as checkout.
     * If order_amount is sent, the discount is capped the same way as order create.
     */
    public function calculateDiscount(CalculatePointsDiscountRequest $request): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();

        if (!$user) {
            return $this->unauthorizedResponse('Unauthenticated. Please provide a valid token.');
        }

        $points = (int) $request->validated('points');
        $onePointMoneyValue = (float) Setting::getValue('one_point_money_value', Setting::getValue('one_point_dicount', 1));
        $discount = $this->pointsTransactionService->moneyValueForPoints($points);
        $usedPoints = $points;

        if ($request->filled('order_amount')) {
            $result = $this->pointsService->calculateDiscount(
                $points,
                (float) $request->validated('order_amount'),
                (float) ($request->validated('offer_discount') ?? 0)
            );
            $usedPoints = (int) $result['usedPoints'];
            $discount = round((float) $result['pointsDiscount'], 3);
        }

        $data = [
            'points' => $points,
            'used_points' => $usedPoints,
            'discount' => $discount,
            'one_point_money_value' => $onePointMoneyValue,
        ];

        if ($user instanceof Customer) {
            $data['available_points'] = (int) ($user->points ?? 0);
        }

        return $this->successResponse($data, 'Points discount calculated successfully');
    }

    /**
     * Convert points to wallet balance
     *
     * Temporarily disabled: this endpoint always returns service unavailable
     * until the feature is turned back on. To re-enable, remove the guard
     * below and restore the ConvertPointsToWalletRequest type-hint.
     */
    public function convertPoints(Request $request): JsonResponse
    {
        return $this->serviceUnavailableResponse('This service is unavailable for now.');

        $customer = Auth::guard('sanctum')->user();

        if (!$customer) {
            return $this->unauthorizedResponse('No authenticated customer found');
        }

        $points = (int) $request->validated('points');
        $result = $this->pointsTransactionService->convertPointsToWallet($customer->id, $points);

        if (!$result['success']) {
            return $this->errorResponse($result['message'] ?? 'Conversion failed', 400);
        }

        // Reload customer with wallet for updated balance and points
        $updatedCustomer = $this->customerRepository->findById($customer->id);

        return $this->successResponse([
            'customer' => new CustomerResource($updatedCustomer),
            'conversion' => [
                'points_converted' => $result['points'],
                'amount_added' => $result['amount'],
            ],
        ], $result['message']);
    }

    /**
     * Get points transaction history
     */
    public function transactions(Request $request): JsonResponse
    {
        $customer = Auth::guard('sanctum')->user();

        if (!$customer) {
            return $this->unauthorizedResponse('No authenticated customer found');
        }

        $request->validate([
            'type' => 'nullable|in:points_to_wallet,points_earned,wallet_charge_bonus,points_redeemed,points_refunded',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $filters = array_filter([
            'type' => $request->input('type'),
        ]);
        $perPage = $request->filled('per_page') ? (int) $request->input('per_page') : null;

        $transactions = $this->pointsTransactionService->getCustomerTransactions(
            (int) $customer->id,
            $filters,
            $perPage
        );

        if ($perPage !== null) {
            $transactions->through(fn ($t) => new PointsTransactionResource($t));

            return $this->paginatedResponse($transactions, 'Transactions retrieved successfully');
        }

        return $this->successResponse(
            PointsTransactionResource::collection($transactions)->resolve(),
            'Transactions retrieved successfully'
        );
    }
}
