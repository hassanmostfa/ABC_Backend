<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RefundRequest extends Model
{
    use HasFactory;

    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';

    /** Whole order is refunded and cancelled on approval. */
    const TYPE_FULL = 'full';
    /** Only the overpaid difference after an order edit; the order stays active. */
    const TYPE_DIFFERENCE = 'difference';

    /** Finance pays the customer back manually. */
    const METHOD_FINANCE = 'finance';
    /** Difference was credited straight to the customer wallet. */
    const METHOD_WALLET = 'wallet';

    protected $fillable = [
        'order_id',
        'invoice_id',
        'order_pending_edit_id',
        'customer_id',
        'customer_subscription_id',
        'amount',
        'refund_type',
        'refund_method',
        'status',
        'reason',
        'admin_notes',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'amount' => 'decimal:3',
        'approved_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function orderPendingEdit()
    {
        return $this->belongsTo(OrderPendingEdit::class);
    }

    public function customerSubscription()
    {
        return $this->belongsTo(CustomerSubscription::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(Admin::class, 'approved_by');
    }

    public function isSubscriptionRefund(): bool
    {
        return !is_null($this->customer_subscription_id);
    }

    public function isDifferenceRefund(): bool
    {
        return $this->refund_type === self::TYPE_DIFFERENCE;
    }
}
