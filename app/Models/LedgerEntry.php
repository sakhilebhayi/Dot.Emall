<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What a seller group has earned. Amounts never change after the row is written (a refund or cancellation writes a
 * new, negative `reversal` row); only `status` moves, held to released. There are no payout transfers (D-2).
 */
class LedgerEntry extends Model
{
    protected $fillable = [
        'order_group_id', 'order_id', 'seller_id', 'store_id', 'order_item_id', 'reverses_entry_id', 'kind', 'status',
        'currency', 'gross_cents', 'commission_cents', 'net_cents', 'commission_percent', 'reason', 'release_at',
        'released_at', 'idempotency_key',
    ];

    protected $casts = [
        'gross_cents' => 'integer',
        'commission_cents' => 'integer',
        'net_cents' => 'integer',
        'commission_percent' => 'decimal:2',
        'release_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    /** What a row says it is worth and whose it is: fixed once written (EA-2 / D-04). Only status and its dates move. */
    public const IMMUTABLE = [
        'order_group_id', 'order_id', 'seller_id', 'store_id', 'order_item_id', 'reverses_entry_id', 'kind', 'currency',
        'gross_cents', 'commission_cents', 'net_cents', 'commission_percent', 'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::updating(function (LedgerEntry $entry): void {
            if ($entry->isDirty(self::IMMUTABLE)) {
                throw new LogicException('The ledger is append-only: a correction is a new reversal row, never an edit.');
            }
        });
        static::deleting(fn () => throw new LogicException('The ledger is append-only: entries are never deleted.'));
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(OrderGroup::class, 'order_group_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }
}
