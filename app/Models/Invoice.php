<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'customer_subscription_id',
        'invoice_number',
        'amount_due',
        'tax_amount',
        'delivery_fee',
        'offer_discount',
        'coupons_discount',
        'coupon_code',
        'special_discount',
        'used_points',
        'points_discount',
        'total_discount',
        'payment_link',
        'status',
        'paid_at',
    ];

    protected $casts = [
        'amount_due' => 'decimal:3',
        'tax_amount' => 'decimal:3',
        'delivery_fee' => 'decimal:3',
        'offer_discount' => 'decimal:3',
        'coupons_discount' => 'decimal:3',
        'special_discount' => 'decimal:3',
        'used_points' => 'integer',
        'points_discount' => 'decimal:3',
        'total_discount' => 'decimal:3',
        'paid_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function customerSubscription()
    {
        return $this->belongsTo(CustomerSubscription::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function refundRequests()
    {
        return $this->hasMany(RefundRequest::class);
    }

    /**
     * Sum of completed gateway/wallet payments recorded on this invoice.
     */
    public function completedPaymentsTotal(): float
    {
        return round((float) $this->payments()
            ->where('status', Payment::STATUS_COMPLETED)
            ->sum('amount'), 3);
    }

    /**
     * Part of the payments already handed back (or queued to be) because the order was edited down.
     * Rejected requests are excluded: that money is still held against the order.
     */
    public function differenceRefundsTotal(): float
    {
        return round((float) $this->refundRequests()
            ->where('refund_type', RefundRequest::TYPE_DIFFERENCE)
            ->whereIn('status', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED])
            ->sum('amount'), 3);
    }

    /**
     * What the customer has effectively paid towards the current amount due.
     */
    public function netPaidAmount(): float
    {
        return round(max(0, $this->completedPaymentsTotal() - $this->differenceRefundsTotal()), 3);
    }
}
