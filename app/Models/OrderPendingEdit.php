<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order edit waiting for its payment link to be paid before it is applied to the order.
 *
 * pending           => payment link sent, order unchanged
 * paid              => payment recorded, edit not applied yet (failure_reason tells why)
 * awaiting_decision => new total is lower than paid; agent must pick wallet or refund request
 * awaiting_refund   => refund request sent to Finance; edit applies on approval, is dropped on rejection
 * applied           => order updated and sent to ERP
 * cancelled         => replaced by a newer edit, cancelled by an agent, rejected, or the order was cancelled
 */
class OrderPendingEdit extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_AWAITING_DECISION = 'awaiting_decision';
    public const STATUS_AWAITING_REFUND = 'awaiting_refund';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_CANCELLED = 'cancelled';

    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAID,
        self::STATUS_AWAITING_DECISION,
        self::STATUS_AWAITING_REFUND,
    ];

    /** Edits whose payment link is still being collected or just got paid. */
    public const PAYMENT_STATUSES = [self::STATUS_PENDING, self::STATUS_PAID];

    /** Edits an agent may still drop (nothing has been paid for them). */
    public const CANCELLABLE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_AWAITING_DECISION,
        self::STATUS_AWAITING_REFUND,
    ];

    protected $fillable = [
        'order_id',
        'invoice_id',
        'payload',
        'previous_payment_method',
        'previous_amount_due',
        'new_amount_due',
        'amount_to_pay',
        'payment_gateway_src',
        'payment_link',
        'ottu_session_id',
        'status',
        'failure_reason',
        'paid_at',
        'applied_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'previous_amount_due' => 'decimal:3',
        'new_amount_due' => 'decimal:3',
        'amount_to_pay' => 'decimal:3',
        'paid_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }
}
