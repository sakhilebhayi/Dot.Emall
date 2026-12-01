<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** The audit trail of the order state machine: who moved which line from what to what, and when. Append-only. */
class OrderStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'order_item_id', 'from_status', 'to_status', 'actor_id', 'actor_role', 'note'];

    protected $casts = ['created_at' => 'datetime'];

    /** EA-2 / D-04: append-only at the Eloquent level, like the operator audit log. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The order status history is append-only.'));
        static::deleting(fn () => throw new LogicException('The order status history is append-only.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
