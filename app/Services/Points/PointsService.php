<?php

namespace App\Services\Points;

use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Models\Setting;
use Illuminate\Validation\ValidationException;

class PointsService
{
    protected $customerRepository;

    public function __construct(CustomerRepositoryInterface $customerRepository)
    {
        $this->customerRepository = $customerRepository;
    }

    /**
     * Calculate points discount
     *
     * @param int $requestedPoints
     * @param float $totalAmount
     * @param float $offerDiscount
     * @return array
     */
    public function calculateDiscount(
        int $requestedPoints,
        float $totalAmount,
        float $offerDiscount,
        float $couponsDiscount = 0.00,
        bool $rejectIfExceedsOrderTotal = false
    ): array {
        if ($requestedPoints <= 0) {
            return [
                'usedPoints' => 0,
                'pointsDiscount' => 0.00
            ];
        }

        $minPointsToConvert = Setting::minPointsToConvert();
        if ($requestedPoints < $minPointsToConvert) {
            throw ValidationException::withMessages([
                'used_points' => ["Minimum points to convert is {$minPointsToConvert}."],
            ]);
        }

        // Get one point money value from settings (used for discount calculation)
        $onePointDiscount = (float) Setting::getValue('one_point_money_value', Setting::getValue('one_point_dicount'));
        if ($onePointDiscount <= 0) {
            return [
                'usedPoints' => 0,
                'pointsDiscount' => 0.00,
            ];
        }

        // Calculate discount: points * one_point_discount
        $requestedDiscount = round($requestedPoints * $onePointDiscount, 3);

        // Remaining order total after offer and coupon discounts.
        $remainingAmount = max(0, round($totalAmount - $offerDiscount - $couponsDiscount, 3));

        if ($rejectIfExceedsOrderTotal && $requestedDiscount > $remainingAmount) {
            throw new \Exception(
                'Points discount cannot exceed the order total. Points discount is '
                . number_format($requestedDiscount, 3) . ' and order total is '
                . number_format($remainingAmount, 3) . '.',
                422
            );
        }

        $pointsDiscount = min($requestedDiscount, $remainingAmount);

        // Recalculate actual points used based on capped discount
        $usedPoints = (int) ($pointsDiscount / $onePointDiscount);

        return [
            'usedPoints' => $usedPoints,
            'pointsDiscount' => $pointsDiscount
        ];
    }

    /**
     * Deduct points from customer
     *
     * @param int $customerId
     * @param int $points
     * @return void
     */
    public function deductPoints(int $customerId, int $points): void
    {
        if ($points <= 0 || !$customerId) {
            return;
        }

        $customer = $this->customerRepository->findById($customerId);
        if ($customer) {
            $currentPoints = $customer->points ?? 0;
            $newPoints = max(0, $currentPoints - $points);
            $this->customerRepository->update($customer->id, [
                'points' => $newPoints
            ]);
        }
    }

    /**
     * Add points to customer
     */
    public function addPoints(int $customerId, int $points): void
    {
        if ($points <= 0 || !$customerId) {
            return;
        }

        $customer = $this->customerRepository->findById($customerId);
        if ($customer) {
            $currentPoints = $customer->points ?? 0;
            $this->customerRepository->update($customer->id, [
                'points' => $currentPoints + $points
            ]);
        }
    }

    /**
     * Refund points to customer
     *
     * @param int $customerId
     * @param int $points
     * @return void
     */
    public function refundPoints(int $customerId, int $points): void
    {
        $this->addPoints($customerId, $points);
    }

    /**
     * Handle points discount for update orders
     *
     * @param array $data
     * @param int $orderCustomerId
     * @param int $oldUsedPoints
     * @param float $totalAmount
     * @param float $offerDiscount
     * @param float|null $existingPointsDiscount
     * @return array
     */
    public function handlePointsUpdate(
        array $data,
        ?int $orderCustomerId,
        int $oldUsedPoints,
        float $totalAmount,
        float $offerDiscount,
        ?float $existingPointsDiscount = null,
        float $couponsDiscount = 0.00
    ): array {
        $usedPoints = 0;
        $pointsDiscount = 0.00;

        if (isset($data['used_points'])) {
            $requestedPoints = $data['used_points'] ?? 0;

            // Handle new points if provided
            if ($requestedPoints > 0) {
                $result = $this->calculateDiscount(
                    $requestedPoints,
                    $totalAmount,
                    $offerDiscount,
                    $couponsDiscount,
                    true
                );
                $usedPoints = $result['usedPoints'];
                $pointsDiscount = $result['pointsDiscount'];
            }

            // Refund old points to customer after the new discount is accepted
            if ($oldUsedPoints > 0 && $orderCustomerId) {
                $this->refundPoints($orderCustomerId, $oldUsedPoints);
            }

            if ($requestedPoints > 0 && $orderCustomerId && $usedPoints > 0) {
                $this->deductPoints($orderCustomerId, $usedPoints);
            }
        } else {
            // Keep old points if not provided
            $usedPoints = $oldUsedPoints;
            $pointsDiscount = $existingPointsDiscount ?? 0.00;
        }

        return [
            'usedPoints' => $usedPoints,
            'pointsDiscount' => $pointsDiscount
        ];
    }
}

