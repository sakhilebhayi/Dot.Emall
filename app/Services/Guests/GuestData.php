<?php

namespace App\Services\Guests;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EA-8 S-2 (POPIA): a guest has no account to download from or close, so the same two rights are served by address.
 *
 *  - export(): everything held against one e-mail address (orders with lines, delivery details, parcels, refunds, messages), as plain data.
 *  - erase(): the contact details leave. The address becomes an unresolvable placeholder, the phone and the order link go, and the delivery
 *    snapshot stays because the sellers' and the shop's records of the sale need it (the same decision as AccountEraser, one owner item to revisit
 *    with a lawyer). An order that is still open (waiting for payment, or not yet delivered) is left alone and listed: nothing is half-erased.
 *  - redactOlderThan(): the retention rule, off until the owner sets `emall.privacy.guest_contact_days`.
 */
class GuestData
{
    public const PLACEHOLDER_DOMAIN = 'deleted.invalid';

    /** @return array<string, mixed> */
    public function export(string $email): array
    {
        $email = mb_strtolower(trim($email));

        $orders = Order::query()->whereNull('user_id')->where('guest_email', $email)->with(['items', 'groups', 'refunds'])->orderBy('id')->get();

        return [
            'exported_at' => now()->toIso8601String(),
            'about' => 'Everything Dot.Emall holds against this e-mail address from orders placed without an account.',
            'email' => $email,
            'orders' => $orders->map(fn (Order $o) => $this->row($o))->all(),
            'messages' => DB::table('order_messages')->whereIn('order_id', $orders->pluck('id'))->whereNull('sender_id')->orderBy('id')->get(['order_id', 'kind', 'body', 'created_at'])->map(fn ($m) => (array) $m)->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(Order $o): array
    {
        /** @var Collection<int, OrderGroup> $groups */
        $groups = $o->groups;
        /** @var Collection<int, OrderItem> $items */
        $items = $o->items;
        /** @var Collection<int, Refund> $refunds */
        $refunds = $o->refunds;

        return [
            'number' => $o->reference(), 'placed_at' => $o->created_at->toIso8601String(), 'status' => $o->status->value, 'payment_status' => $o->payment_status->value,
            'currency' => $o->currencyCode(), 'total' => $o->total,
            'delivered_to' => $o->shipping_snapshot ?? ['name' => $o->shipping_name, 'address' => $o->shipping_address, 'phone' => $o->shipping_phone],
            'parcels' => $groups->map(fn (OrderGroup $g) => ['seller' => $g->store_name, 'delivery_method' => $g->method_name])->all(),
            'items' => $items->map(fn (OrderItem $i) => ['name' => $i->displayName(), 'seller' => $i->displayStoreName(), 'quantity' => $i->quantity, 'total' => $i->total, 'status' => $i->status->value])->all(),
            'refunds' => $refunds->map(fn (Refund $r) => ['amount' => $r->amount_cents / 100, 'status' => $r->status->value])->all(),
        ];
    }

    /**
     * @return array{erased: int, left: list<string>} how many orders lost their contact details, and the references of the open ones left alone
     */
    public function erase(string $email): array
    {
        $email = mb_strtolower(trim($email));
        $erased = 0;
        $left = [];

        Order::query()->whereNull('user_id')->where('guest_email', $email)->with('items')->orderBy('id')->get()->each(function (Order $order) use (&$erased, &$left) {
            if ($this->isOpen($order)) {
                $left[] = $order->reference();

                return;
            }

            $this->redact($order);
            $erased++;
        });

        return ['erased' => $erased, 'left' => $left];
    }

    /** Orders placed without an account, finished, and older than the retention period lose their contact details. Returns how many. */
    public function redactOlderThan(int $days): int
    {
        $count = 0;

        Order::query()->whereNull('user_id')->whereNotNull('guest_email')->where('guest_email', 'not like', '%@'.self::PLACEHOLDER_DOMAIN)
            ->where('created_at', '<', now()->subDays($days))->with('items')->orderBy('id')->chunkById(200, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    if (! $this->isOpen($order)) {
                        $this->redact($order);
                        $count++;
                    }
                }
            });

        return $count;
    }

    private function isOpen(Order $order): bool
    {
        if ($order->isAwaitingPayment()) {
            return true;
        }

        $open = [OrderStatus::Pending, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::ReadyForCollection];

        /** @var Collection<int, OrderItem> $items */
        $items = $order->items;

        return $items->contains(fn (OrderItem $item) => in_array($item->status, $open, true));
    }

    private function redact(Order $order): void
    {
        $order->forceFill([
            'guest_email' => 'former-guest-'.$order->id.'-'.Str::lower((string) Str::ulid()).'@'.self::PLACEHOLDER_DOMAIN,
            'guest_token_hash' => null,
            'shipping_phone' => null,
        ])->save();

        DB::table('order_messages')->where('order_id', $order->id)->whereNull('sender_id')->update(['sender_name' => 'Former guest', 'sender_email' => 'former-guest-'.$order->id.'@'.self::PLACEHOLDER_DOMAIN]);
    }
}
