<?php

namespace App\Services\Wallet;

use App\Models\Payment;
use App\Models\Setting;
use App\Models\WalletChargeOffer;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Repositories\Payments\PaymentRepositoryInterface;
use App\Repositories\WalletChargeOffers\WalletChargeOfferRepositoryInterface;
use App\Services\Payment\OttuService;
use App\Services\Points\PointsTransactionService;
use App\Support\PaymentCreatorResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WalletChargeService
{
    public function __construct(
        protected CustomerRepositoryInterface $customerRepository,
        protected WalletService $walletService,
        protected OttuService $ottuService,
        protected PaymentRepositoryInterface $paymentRepository,
        protected WalletChargeOfferRepositoryInterface $walletChargeOfferRepository,
        protected PointsTransactionService $pointsTransactionService
    ) {}

    /**
     * Create wallet charge and generate payment link (stored as Payment with type=wallet_charge)
     */
    public function createCharge(int $customerId, float $amount, ?string $paymentGatewaySrc = null, ?int $offerId = null): array
    {
        if (!$customerId) {
            return [
                'success' => false,
                'message' => 'Customer not found.',
            ];
        }

        $customer = $this->customerRepository->findById($customerId);
        if (!$customer) {
            return [
                'success' => false,
                'message' => 'Customer not found.',
            ];
        }

        $resolved = $this->resolveChargeAmounts($amount, $offerId);
        if (!$resolved['success']) {
            return $resolved;
        }

        $amount = $resolved['amount'];
        $bonusAmount = $resolved['bonus_amount'];
        $totalAmount = $resolved['total_amount'];
        $offer = $resolved['offer'];

        $payment = null;

        try {
            // Committed before calling Ottu: once an order_no reaches Ottu it can never be reused,
            // so a failed attempt must keep its reference instead of rolling it back.
            $payment = DB::transaction(fn () => $this->paymentRepository->create(array_merge([
                'invoice_id' => null,
                'customer_id' => $customerId,
                'wallet_charge_offer_id' => $offer?->id,
                'reference' => $this->generateReference(),
                'type' => Payment::TYPE_WALLET_CHARGE,
                'payment_number' => $this->generatePaymentNumber(),
                'amount' => $amount,
                'bonus_amount' => $bonusAmount,
                'total_amount' => $totalAmount,
                'method' => 'online',
                'status' => 'pending',
                'payment_gateway_src' => $paymentGatewaySrc,
            ], PaymentCreatorResolver::forCustomer($customerId))));

            $paymentLink = $this->ottuService->createWalletChargePayment($payment, $amount, $paymentGatewaySrc);

            $payment->update(['payment_link' => $paymentLink]);

            return [
                'success' => true,
                'payment' => $payment->fresh(['walletChargeOffer']),
                'payment_link' => $paymentLink,
                'amount' => $amount,
                'bonus_amount' => $bonusAmount,
                'total_amount' => $totalAmount,
                'offer' => $offer,
            ];
        } catch (\Exception $e) {
            $payment?->update(['status' => 'failed']);
            Log::error('Wallet charge creation failed', [
                'payment_id' => $payment?->id,
                'reference' => $payment?->reference,
                'customer_id' => $customerId,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);
            return [
                'success' => false,
                'message' => 'Failed to create payment link: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Process successful wallet charge.
     * The paid amount goes to the wallet. Offer/gift bonus stays a money value
     * but is credited as points, not as wallet balance.
     */
    public function processSuccess(Payment $payment): bool
    {
        if ($payment->status === 'completed') {
            return true;
        }

        if ($payment->type !== Payment::TYPE_WALLET_CHARGE) {
            return false;
        }

        try {
            DB::beginTransaction();

            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (!$lockedPayment || $lockedPayment->type !== Payment::TYPE_WALLET_CHARGE) {
                DB::rollBack();
                return false;
            }
            if ($lockedPayment->status === 'completed') {
                DB::commit();
                return true;
            }

            $chargedAmount = (float) $lockedPayment->amount;
            $bonusAmount = (float) ($lockedPayment->bonus_amount ?? 0);
            $bonusPoints = $this->pointsTransactionService->pointsForBonusAmount($bonusAmount);

            $this->walletService->addBalance($lockedPayment->customer_id, $chargedAmount);

            if ($bonusPoints > 0) {
                $this->pointsTransactionService->awardWalletChargeBonusPoints(
                    (int) $lockedPayment->customer_id,
                    $bonusAmount,
                    (int) $lockedPayment->id,
                    $lockedPayment->reference
                );
            }

            $this->paymentRepository->update($lockedPayment->id, [
                'status' => 'completed',
                'paid_at' => now(),
            ]);

            DB::commit();

            $payment = $lockedPayment->fresh() ?? $lockedPayment;

            try {
                sendNotification(
                    null,
                    $payment->customer_id,
                    'Wallet Charged',
                    "Your wallet was charged successfully with {$payment->amount}. Bonus {$payment->bonus_amount} KWD added as {$bonusPoints} points.",
                    'payment',
                    [
                        'payment_id' => $payment->id,
                        'reference' => $payment->reference,
                        'amount' => $payment->amount,
                        'bonus_amount' => $payment->bonus_amount,
                        'bonus_points' => $bonusPoints,
                        'total_amount' => $payment->total_amount,
                    ],
                    'تم شحن المحفظة',
                    "تم شحن محفظتك بنجاح بمبلغ {$payment->amount} مع إضافة بونص {$payment->bonus_amount} د.ك على شكل {$bonusPoints} نقطة."
                );
            } catch (\Exception $e) {
                Log::warning('Failed to dispatch wallet charge notification', [
                    'payment_id' => $payment->id,
                    'message' => $e->getMessage(),
                ]);
            }

            return true;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Wallet charge success processing failed', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Mark wallet charge payment as cancelled
     */
    public function processCancel(Payment $payment): void
    {
        if ($payment->status === 'pending' && $payment->type === Payment::TYPE_WALLET_CHARGE) {
            $this->paymentRepository->update($payment->id, ['status' => 'failed']);
        }
    }

    /**
     * Resolve payable amount, bonus, and credited total.
     * Selected active offer wins; otherwise wallet_charge_gift is applied as a percentage.
     *
     * @return array{success: bool, message?: string, amount?: float, bonus_amount?: float, total_amount?: float, offer?: WalletChargeOffer|null}
     */
    protected function resolveChargeAmounts(float $amount, ?int $offerId): array
    {
        if ($offerId) {
            $offer = $this->walletChargeOfferRepository->findActiveById($offerId);
            if (!$offer) {
                return [
                    'success' => false,
                    'message' => 'Selected charge offer is not available.',
                ];
            }

            $chargeAmount = round((float) $offer->charge_amount, 3);
            $totalAmount = round((float) $offer->get_amount, 3);

            if ($chargeAmount <= 0) {
                return [
                    'success' => false,
                    'message' => 'Amount must be greater than zero.',
                ];
            }

            return [
                'success' => true,
                'amount' => $chargeAmount,
                'bonus_amount' => round($totalAmount - $chargeAmount, 3),
                'total_amount' => $totalAmount,
                'offer' => $offer,
            ];
        }

        if ($amount <= 0) {
            return [
                'success' => false,
                'message' => 'Amount must be greater than zero.',
            ];
        }

        $giftPercent = (float) Setting::getValue('wallet_charge_gift', 5);
        $bonusAmount = round($amount * ($giftPercent / 100), 3);

        return [
            'success' => true,
            'amount' => round($amount, 3),
            'bonus_amount' => $bonusAmount,
            'total_amount' => round($amount + $bonusAmount, 3),
            'offer' => null,
        ];
    }

    /**
     * Generate unique reference (e.g. WCH-2026-000001)
     */
    protected function generateReference(): string
    {
        $year = date('Y');
        $pattern = "WCH-{$year}-%";
        $lastPayment = Payment::walletCharge()
            ->where('reference', 'LIKE', "WCH-{$year}-%")
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        $seq = $lastPayment ? (int) substr($lastPayment->reference, -6) + 1 : 1;
        return sprintf("WCH-%s-%06d", $year, min($seq, 999999));
    }

    /**
     * Generate unique payment number
     */
    protected function generatePaymentNumber(): string
    {
        $year = date('Y');
        $lastPayment = Payment::where('payment_number', 'LIKE', 'PAY-' . $year . '-%')
            ->orderBy('payment_number', 'desc')
            ->lockForUpdate()
            ->first();

        $seq = 1;
        if ($lastPayment) {
            $parts = explode('-', $lastPayment->payment_number);
            if (count($parts) === 3 && isset($parts[2])) {
                $seq = (int) $parts[2] + 1;
            }
        }
        return sprintf('PAY-%s-%06d', $year, $seq);
    }

    /**
     * Find wallet charge payment by reference
     */
    public function findByReference(string $reference): ?Payment
    {
        return Payment::walletCharge()->where('reference', $reference)->first();
    }
}
