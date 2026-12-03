<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Support\Money;
use App\Support\Shop;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A buyer's checkout.
 *
 * Payment (Paystack, App\Services\PaymentService) is tracked by
 * requires_payment / payment_status / paid_at. An order placed while Paystack
 * was not configured has requires_payment = false: it is "pending, unpaid" in
 * the old sense, nothing was ever asked of the buyer, and sellers can fulfil
 * it as before. An order that requires payment is not fulfillable by sellers
 * until payment_status says Paystack confirmed the money.
 *
 * `currency` is the ISO code the order was placed in; every amount on the
 * order (and its lines) is in it, whatever the storefront uses today.
 *
 * The money columns always describe the order *as it stands now*: cancelled
 * lines are excluded from subtotal / discount_amount / total (see
 * App\Services\OrderPricing).
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'status', 'currency', 'subtotal', 'promo_code', 'promo_code_id', 'promo_store_id',
        'promo_discount_type', 'promo_discount_value', 'promo_released_at', 'promo_free_shipping',
        'discount_amount', 'delivery_total', 'vat_total', 'total', 'shipping_name', 'shipping_address',
        'shipping_phone', 'shipping_snapshot', 'idempotency_key', 'requires_payment', 'payment_status', 'paid_at',
        'delivered_at', 'guest_email', 'buyer_ip_hash', 'buyer_session_hash',
    ];

    // The guest token columns are never mass-assignable: only App\Services\Guests\GuestOrderAccess writes them.
    protected $hidden = ['guest_token_hash'];

    protected $casts = [
        'status' => OrderStatus::class,
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'promo_discount_value' => 'decimal:2',
        'promo_released_at' => 'datetime',
        'requires_payment' => 'boolean',
        'payment_status' => PaymentStatus::class,
        'paid_at' => 'datetime',
        'delivered_at' => 'datetime',
        'promo_free_shipping' => 'boolean',
        'delivery_total' => 'decimal:2',
        'vat_total' => 'decimal:2',
        'shipping_snapshot' => 'array',
        'guest_token_expires_at' => 'datetime',
        'guest_attached_at' => 'datetime',
    ];

    /**
     * Every order is stamped with the storefront currency in force when it
     * is created, however it is created, and keeps it for life.
     */
    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (! Shop::isCode($order->currency)) {
                $order->currency = Shop::currency();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * An amount in this order's own currency, never the storefront's today.
     */
    public function money(int $cents): string
    {
        return Shop::money($cents, $this->currencyCode());
    }

    /**
     * Same, for a stored decimal (an order or line total).
     */
    public function amount(string|int|float|null $decimal): string
    {
        return Shop::amount($decimal, $this->currencyCode());
    }

    public function currencyCode(): string
    {
        return Shop::isCode($this->currency) ? $this->currency : Shop::currency();
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(OrderGroup::class)->orderBy('id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderBy('id');
    }

    public function isGuest(): bool
    {
        return $this->user_id === null && $this->guest_email !== null;
    }

    /** Where this order's e-mail goes: the account's address, or the guest's. */
    public function buyerEmail(): ?string
    {
        return $this->user_id !== null ? $this->user?->email : $this->guest_email;
    }

    public function deliveryCents(): int
    {
        return Money::toCents($this->delivery_total);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Whether a seller may pack, ship or deliver this order. Orders that
     * never required payment (placed before Paystack was configured) always
     * can; the rest only once Paystack confirmed payment.
     */
    public function isFulfillable(): bool
    {
        return ! $this->requires_payment || $this->payment_status->isSettled();
    }

    public function isAwaitingPayment(): bool
    {
        return $this->requires_payment && ! $this->payment_status->isSettled();
    }

    /**
     * The buyer can still be asked for money: payment is required, not
     * settled, and the order has not been cancelled out from under it.
     */
    public function isPayable(): bool
    {
        return $this->requires_payment
            && $this->payment_status->isOpen()
            && $this->status !== OrderStatus::Cancelled;
    }

    public function totalCents(): int
    {
        return Money::toCents($this->total);
    }

    /**
     * Orders a seller can act on: no payment needed, or payment confirmed.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeFulfillable(Builder $query): void
    {
        $query->where(function (Builder $q) {
            $q->where('orders.requires_payment', false)
                ->orWhereIn('orders.payment_status', [
                    PaymentStatus::Paid->value,
                    PaymentStatus::PartiallyRefunded->value,
                    PaymentStatus::Refunded->value,
                ]);
        });
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * Zero-padded order reference, shown to buyers and sellers alike.
     */
    public function reference(): string
    {
        return '#'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
