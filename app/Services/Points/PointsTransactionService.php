<?php

namespace App\Services\Points;

use App\Models\PointsTransaction;
use App\Models\Setting;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Facades\DB;

class PointsTransactionService
{
    public function __construct(
        protected CustomerRepositoryInterface $customerRepository,
        protected PointsService $pointsService,
        protected WalletService $walletService
    ) {}

    /**
     * Convert points to wallet balance using one_point_money_value setting
     *
     * @param int $customerId
     * @param int $points
     * @return array{success: bool, amount: float, points: int, message?: string}
     */
    public function convertPointsToWallet(int $customerId, int $points): array
    {
        if ($points <= 0 || !$customerId) {
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => 'Points must be greater than zero.',
            ];
        }

        $minPointsToConvert = max(0, (int) Setting::getValue('min_points_to_convert', 10));
        if ($points < $minPointsToConvert) {
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => "Minimum points to convert is {$minPointsToConvert}.",
            ];
        }

        $customer = $this->customerRepository->findById($customerId);
        if (!$customer) {
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => 'Customer not found.',
            ];
        }

        $currentPoints = $customer->points ?? 0;
        if ($currentPoints < $points) {
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => 'Insufficient points. Available: ' . $currentPoints,
            ];
        }

        $amount = $this->moneyValueForPoints($points);

        if ($amount <= 0) {
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => 'Minimum conversion amount not met.',
            ];
        }

        try {
            DB::beginTransaction();

            // Deduct points
            $this->pointsService->deductPoints($customerId, $points);

            // Add to wallet
            $this->walletService->addBalance($customerId, $amount);

            // Record transaction
            PointsTransaction::create([
                'customer_id' => $customerId,
                'type' => PointsTransaction::TYPE_POINTS_TO_WALLET,
                'amount' => $amount,
                'points' => $points,
                'description' => "Converted {$points} points to " . number_format($amount, 2) . " in wallet",
            ]);

            DB::commit();

            return [
                'success' => true,
                'amount' => $amount,
                'points' => $points,
                'message' => "Successfully converted {$points} points to " . number_format($amount, 2),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            return [
                'success' => false,
                'amount' => 0.00,
                'points' => 0,
                'message' => 'Conversion failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Money value of points at the current one_point_money_value rate.
     */
    public function moneyValueForPoints(int $points): float
    {
        if ($points <= 0) {
            return 0.0;
        }

        return round($points * $this->onePointMoneyValue(), 3);
    }

    /**
     * Convert a wallet-charge bonus that is stored as money into points.
     * Uses one_point_money_value so a 5 KWD bonus keeps the same money value as points.
     */
    public function pointsForBonusAmount(float $bonusAmount): int
    {
        if ($bonusAmount <= 0) {
            return 0;
        }

        $onePointValue = $this->onePointMoneyValue();
        if ($onePointValue <= 0) {
            return 0;
        }

        return (int) round($bonusAmount / $onePointValue);
    }

    protected function onePointMoneyValue(): float
    {
        return (float) Setting::getValue('one_point_money_value', Setting::getValue('one_point_dicount', 1));
    }

    /**
     * Credit wallet-charge offer bonus as points and record the transaction.
     */
    public function awardWalletChargeBonusPoints(
        int $customerId,
        float $bonusAmount,
        int $paymentId,
        ?string $reference = null
    ): ?PointsTransaction {
        $points = $this->pointsForBonusAmount($bonusAmount);
        if ($points <= 0 || !$customerId) {
            return null;
        }

        $this->pointsService->addPoints($customerId, $points);

        $bonusLabel = number_format($bonusAmount, 3);
        $referenceLabel = $reference ?: ('payment #' . $paymentId);

        return PointsTransaction::create([
            'customer_id' => $customerId,
            'type' => PointsTransaction::TYPE_WALLET_CHARGE_BONUS,
            'amount' => round($bonusAmount, 3),
            'points' => $points,
            'description' => "Wallet charge bonus {$bonusLabel} KWD added as {$points} points ({$referenceLabel})",
            'reference_type' => \App\Models\Payment::class,
            'reference_id' => $paymentId,
            'metadata' => [
                'payment_id' => $paymentId,
                'reference' => $reference,
                'bonus_amount' => round($bonusAmount, 3),
            ],
        ]);
    }

    /**
     * Record points earned transaction (e.g. from order completion)
     */
    public function recordPointsEarned(int $customerId, int $points, ?int $orderId = null, ?string $description = null): ?PointsTransaction
    {
        if ($points <= 0 || !$customerId) {
            return null;
        }

        $amount = $this->moneyValueForPoints($points);

        return PointsTransaction::create([
            'customer_id' => $customerId,
            'type' => PointsTransaction::TYPE_POINTS_EARNED,
            'amount' => $amount,
            'points' => $points,
            'description' => $description ?? "Earned {$points} points",
            'reference_type' => $orderId ? 'App\Models\Order' : null,
            'reference_id' => $orderId,
            'metadata' => $orderId ? ['order_id' => $orderId] : null,
        ]);
    }

    /**
     * Record points spent as an order discount.
     */
    public function recordPointsRedeemed(
        int $customerId,
        int $points,
        ?int $orderId = null,
        ?float $amount = null,
        ?string $description = null
    ): ?PointsTransaction {
        if ($points <= 0 || !$customerId) {
            return null;
        }

        $moneyValue = $amount !== null ? round($amount, 3) : $this->moneyValueForPoints($points);

        return PointsTransaction::create([
            'customer_id' => $customerId,
            'type' => PointsTransaction::TYPE_POINTS_REDEEMED,
            'amount' => $moneyValue,
            'points' => $points,
            'description' => $description ?? "Redeemed {$points} points for {$moneyValue} KWD order discount",
            'reference_type' => $orderId ? \App\Models\Order::class : null,
            'reference_id' => $orderId,
            'metadata' => $orderId ? ['order_id' => $orderId] : null,
        ]);
    }

    /**
     * Record points returned after an order edit or cancellation.
     */
    public function recordPointsRefunded(
        int $customerId,
        int $points,
        ?int $orderId = null,
        ?float $amount = null,
        ?string $description = null,
        array $metadata = []
    ): ?PointsTransaction {
        if ($points <= 0 || !$customerId) {
            return null;
        }

        $moneyValue = $amount !== null ? round($amount, 3) : $this->moneyValueForPoints($points);
        $payload = $orderId ? array_merge(['order_id' => $orderId], $metadata) : ($metadata ?: null);

        return PointsTransaction::create([
            'customer_id' => $customerId,
            'type' => PointsTransaction::TYPE_POINTS_REFUNDED,
            'amount' => $moneyValue,
            'points' => $points,
            'description' => $description ?? "Refunded {$points} points ({$moneyValue} KWD)",
            'reference_type' => $orderId ? \App\Models\Order::class : null,
            'reference_id' => $orderId,
            'metadata' => $payload,
        ]);
    }

    /**
     * Get points transactions for a customer.
     * When $perPage is null, every matching transaction is returned.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator|\Illuminate\Database\Eloquent\Collection<int, PointsTransaction>
     */
    public function getCustomerTransactions(int $customerId, array $filters = [], ?int $perPage = null)
    {
        $query = PointsTransaction::where('customer_id', $customerId)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if ($perPage !== null) {
            return $query->paginate($perPage);
        }

        return $query->get();
    }
}
