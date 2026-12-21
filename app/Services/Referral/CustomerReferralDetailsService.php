<?php

namespace App\Services\Referral;

use App\Models\Customer;
use App\Models\CustomerSubscription;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Pagination\LengthAwarePaginator;

class CustomerReferralDetailsService
{
    /**
     * Aggregates for one referred customer. Keys are attached to the
     * customer model and read by Admin\CustomerReferralResource.
     *
     * @return array<string, mixed>
     */
    protected function emptyAggregate(): array
    {
        return [
            'orders_count' => 0,
            'orders_by_status' => [
                'pending' => 0,
                'processing' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'rejected' => 0,
                'refund' => 0,
            ],
            'total_order_amount' => 0.0,
            'last_order_at' => null,
            'paid_invoices_count' => 0,
            'total_paid_amount' => 0.0,
            'completed_payments_count' => 0,
            'completed_payments_amount' => 0.0,
            'subscriptions_count' => 0,
            'active_subscriptions_count' => 0,
            'last_paid_at' => null,
        ];
    }

    /**
     * Detailed referral data for one customer (the referrer).
     *
     * The summary always covers **all** customers referred by this customer.
     * The referrals list is paginated (newest first) and can optionally be
     * filtered by registration completion (`is_completed`).
     *
     * @return array{summary: array<string, mixed>, referrals: LengthAwarePaginator}
     */
    public function details(Customer $referrer, ?bool $isCompletedFilter = null, int $perPage = 15): array
    {
        $allReferrals = Customer::query()
            ->where('referred_by', $referrer->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'is_completed', 'referral_rewarded_at', 'created_at']);

        $ids = $allReferrals
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $aggregates = $this->buildAggregates($ids);
        $summary = $this->buildSummary($allReferrals, $aggregates);

        $listQuery = Customer::query()
            ->where('referred_by', $referrer->id)
            ->with('wallet');

        if ($isCompletedFilter !== null) {
            $listQuery->where('is_completed', $isCompletedFilter);
        }

        $referrals = $listQuery
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        foreach ($referrals->items() as $referral) {
            $aggregate = $aggregates[(int) $referral->id] ?? $this->emptyAggregate();
            foreach ($aggregate as $key => $value) {
                $referral->setAttribute($key, $value);
            }
        }

        return [
            'summary' => $summary,
            'referrals' => $referrals,
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    protected function buildAggregates(array $ids): array
    {
        $aggregates = [];
        foreach ($ids as $id) {
            $aggregates[$id] = $this->emptyAggregate();
        }

        if (empty($ids)) {
            return $aggregates;
        }

        // Orders: count and amount grouped by customer + status.
        $orderRows = Order::query()
            ->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, status, COUNT(*) AS orders_count, COALESCE(SUM(total_amount), 0) AS total_amount')
            ->groupBy('customer_id', 'status')
            ->get();

        foreach ($orderRows as $row) {
            $customerId = (int) $row->getAttribute('customer_id');
            if (!isset($aggregates[$customerId])) {
                continue;
            }

            $count = (int) $row->getAttribute('orders_count');
            $status = (string) $row->getAttribute('status');

            $aggregates[$customerId]['orders_count'] += $count;
            $aggregates[$customerId]['orders_by_status'][$status] = ($aggregates[$customerId]['orders_by_status'][$status] ?? 0) + $count;
            $aggregates[$customerId]['total_order_amount'] += (float) $row->getAttribute('total_amount');
        }

        $orderDateRows = Order::query()
            ->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, MAX(created_at) AS last_order_at')
            ->groupBy('customer_id')
            ->get();

        foreach ($orderDateRows as $row) {
            $customerId = (int) $row->getAttribute('customer_id');
            if (isset($aggregates[$customerId])) {
                $aggregates[$customerId]['last_order_at'] = $row->getAttribute('last_order_at');
            }
        }

        // Money paid in the system: sum of paid invoices (same definition as
        // dashboard total_revenue) for orders placed by referred customers.
        $orderInvoiceRows = Invoice::query()
            ->join('orders', 'invoices.order_id', '=', 'orders.id')
            ->where('invoices.status', 'paid')
            ->whereIn('orders.customer_id', $ids)
            ->selectRaw('orders.customer_id AS customer_id, COUNT(*) AS paid_invoices_count, COALESCE(SUM(invoices.amount_due), 0) AS paid_amount, MAX(invoices.paid_at) AS last_paid_at')
            ->groupBy('orders.customer_id')
            ->get();

        foreach ($orderInvoiceRows as $row) {
            $this->mergePaidInvoiceAggregate($aggregates, (int) $row->getAttribute('customer_id'), $row);
        }

        // Paid subscription invoices for referred customers.
        $subscriptionInvoiceRows = Invoice::query()
            ->join('customer_subscriptions', 'invoices.customer_subscription_id', '=', 'customer_subscriptions.id')
            ->where('invoices.status', 'paid')
            ->whereIn('customer_subscriptions.customer_id', $ids)
            ->selectRaw('customer_subscriptions.customer_id AS customer_id, COUNT(*) AS paid_invoices_count, COALESCE(SUM(invoices.amount_due), 0) AS paid_amount, MAX(invoices.paid_at) AS last_paid_at')
            ->groupBy('customer_subscriptions.customer_id')
            ->get();

        foreach ($subscriptionInvoiceRows as $row) {
            $this->mergePaidInvoiceAggregate($aggregates, (int) $row->getAttribute('customer_id'), $row);
        }

        // Completed payment rows (basket-checkout, wallet top-ups, subscriptions, ...).
        $paymentRows = Payment::query()
            ->whereIn('customer_id', $ids)
            ->where('status', Payment::STATUS_COMPLETED)
            ->selectRaw('customer_id, COUNT(*) AS payments_count, COALESCE(SUM(amount), 0) AS payments_amount, MAX(paid_at) AS last_paid_at')
            ->groupBy('customer_id')
            ->get();

        foreach ($paymentRows as $row) {
            $customerId = (int) $row->getAttribute('customer_id');
            if (!isset($aggregates[$customerId])) {
                continue;
            }

            $aggregates[$customerId]['completed_payments_count'] += (int) $row->getAttribute('payments_count');
            $aggregates[$customerId]['completed_payments_amount'] += (float) $row->getAttribute('payments_amount');
            $aggregates[$customerId]['last_paid_at'] = $this->laterDate(
                $aggregates[$customerId]['last_paid_at'],
                $row->getAttribute('last_paid_at')
            );
        }

        // Purchased subscriptions.
        $subscriptionRows = CustomerSubscription::query()
            ->whereIn('customer_id', $ids)
            ->selectRaw("customer_id, COUNT(*) AS subscriptions_count, COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active_subscriptions_count")
            ->groupBy('customer_id')
            ->get();

        foreach ($subscriptionRows as $row) {
            $customerId = (int) $row->getAttribute('customer_id');
            if (!isset($aggregates[$customerId])) {
                continue;
            }

            $aggregates[$customerId]['subscriptions_count'] = (int) $row->getAttribute('subscriptions_count');
            $aggregates[$customerId]['active_subscriptions_count'] = (int) $row->getAttribute('active_subscriptions_count');
        }

        foreach ($aggregates as $customerId => $aggregate) {
            $aggregates[$customerId]['total_order_amount'] = round((float) $aggregate['total_order_amount'], 3);
            $aggregates[$customerId]['total_paid_amount'] = round((float) $aggregate['total_paid_amount'], 3);
            $aggregates[$customerId]['completed_payments_amount'] = round((float) $aggregate['completed_payments_amount'], 3);
        }

        return $aggregates;
    }

    /**
     * @param  array<int, array<string, mixed>>  $aggregates
     */
    protected function mergePaidInvoiceAggregate(array &$aggregates, int $customerId, $row): void
    {
        if (!isset($aggregates[$customerId])) {
            return;
        }

        $aggregates[$customerId]['paid_invoices_count'] += (int) $row->getAttribute('paid_invoices_count');
        $aggregates[$customerId]['total_paid_amount'] += (float) $row->getAttribute('paid_amount');
        $aggregates[$customerId]['last_paid_at'] = $this->laterDate(
            $aggregates[$customerId]['last_paid_at'],
            $row->getAttribute('last_paid_at')
        );
    }

    protected function laterDate(?string $current, $candidate): ?string
    {
        if ($candidate === null || $candidate === '') {
            return $current;
        }

        $candidate = (string) $candidate;

        return $current === null || $candidate > $current ? $candidate : $current;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Customer>  $allReferrals
     * @param  array<int, array<string, mixed>>  $aggregates
     * @return array<string, mixed>
     */
    protected function buildSummary($allReferrals, array $aggregates): array
    {
        $totalReferrals = $allReferrals->count();
        $completedReferrals = $allReferrals->filter(fn ($customer) => (bool) $customer->is_completed)->count();
        $rewardedReferrals = $allReferrals->filter(fn ($customer) => $customer->referral_rewarded_at !== null)->count();
        $pendingRewardReferrals = $allReferrals
            ->filter(fn ($customer) => (bool) $customer->is_completed && $customer->referral_rewarded_at === null)
            ->count();

        $pointsPerReferral = max(0, (int) Setting::getValue('referral_points', 10));

        $totalOrders = 0;
        $completedOrders = 0;
        $cancelledOrders = 0;
        $totalOrderAmount = 0.0;
        $paidInvoicesCount = 0;
        $totalPaidAmount = 0.0;
        $completedPaymentsCount = 0;
        $completedPaymentsAmount = 0.0;
        $totalSubscriptions = 0;
        $activeSubscriptions = 0;
        $referralsWithOrders = 0;
        $referralsWithPaidInvoices = 0;

        foreach ($aggregates as $aggregate) {
            $totalOrders += (int) $aggregate['orders_count'];
            $completedOrders += (int) ($aggregate['orders_by_status']['completed'] ?? 0);
            $cancelledOrders += (int) ($aggregate['orders_by_status']['cancelled'] ?? 0);
            $totalOrderAmount += (float) $aggregate['total_order_amount'];
            $paidInvoicesCount += (int) $aggregate['paid_invoices_count'];
            $totalPaidAmount += (float) $aggregate['total_paid_amount'];
            $completedPaymentsCount += (int) $aggregate['completed_payments_count'];
            $completedPaymentsAmount += (float) $aggregate['completed_payments_amount'];
            $totalSubscriptions += (int) $aggregate['subscriptions_count'];
            $activeSubscriptions += (int) $aggregate['active_subscriptions_count'];

            if ((int) $aggregate['orders_count'] > 0) {
                $referralsWithOrders++;
            }
            if ((int) $aggregate['paid_invoices_count'] > 0) {
                $referralsWithPaidInvoices++;
            }
        }

        $firstReferralAt = $allReferrals->min('created_at');
        $lastReferralAt = $allReferrals->max('created_at');

        return [
            'total_referrals' => $totalReferrals,
            'completed_referrals' => $completedReferrals,
            'incomplete_referrals' => $totalReferrals - $completedReferrals,
            'rewarded_referrals' => $rewardedReferrals,
            'pending_reward_referrals' => $pendingRewardReferrals,
            'points_per_referral' => $pointsPerReferral,
            'total_points_earned' => $rewardedReferrals * $pointsPerReferral,
            'referrals_with_orders' => $referralsWithOrders,
            'referrals_with_paid_invoices' => $referralsWithPaidInvoices,
            'total_orders' => $totalOrders,
            'completed_orders' => $completedOrders,
            'cancelled_orders' => $cancelledOrders,
            'total_order_amount' => round($totalOrderAmount, 3),
            'paid_invoices_count' => $paidInvoicesCount,
            'total_paid_amount' => round($totalPaidAmount, 3),
            'completed_payments_count' => $completedPaymentsCount,
            'completed_payments_amount' => round($completedPaymentsAmount, 3),
            'total_subscriptions' => $totalSubscriptions,
            'active_subscriptions' => $activeSubscriptions,
            'average_orders_per_referral' => $totalReferrals > 0 ? round($totalOrders / $totalReferrals, 2) : 0,
            'average_paid_per_referral' => $totalReferrals > 0 ? round($totalPaidAmount / $totalReferrals, 3) : 0,
            'first_referral_at' => \format_datetime_app_tz($firstReferralAt),
            'last_referral_at' => \format_datetime_app_tz($lastReferralAt),
        ];
    }
}
