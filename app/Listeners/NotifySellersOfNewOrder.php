<?php

namespace App\Listeners;

use App\Events\OrderPaid;
use App\Events\OrderPlaced;
use App\Models\Store;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Services\Community\StoreMembers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Tells each seller on a new order, once, that they have something to
 * fulfil. That moment is OrderPlaced for an order that needs no payment, and
 * OrderPaid for one that does: sellers hear nothing about an order the buyer
 * may never pay for. The notice is an in-app row and, by the seller's preferences, an
 * e-mail; it is queued (EA-4), so nothing here waits on the mail server. Runs after the
 * order's transaction has committed (OrderPlaced is dispatched after commit).
 *
 * Sellers are found from the seller_id / store_id snapshot on the order's
 * lines, so exactly one notification is sent per seller no matter how many
 * of their lines the order holds, and the buyer is never notified.
 *
 * Auto-discovered by Laravel from the handle() type-hint; do not also
 * register it by hand or it will fire twice.
 */
class NotifySellersOfNewOrder
{
    public function handle(OrderPlaced|OrderPaid $event): void
    {
        $order = $event->order;

        $lines = $order->items()->whereNotNull('seller_id')->get()->groupBy('seller_id');

        foreach ($lines as $sellerId => $sellerLines) {
            $seller = User::find($sellerId);
            $store = Store::find($sellerLines->first()->store_id);

            if ($seller === null || $store === null) {
                continue;
            }

            // E-mail is now one of the channels: a mail outage must not turn a placed order into an error page.
            try {
                Notification::send(app(StoreMembers::class)->people($store), new NewOrderNotification($order, $store));
            } catch (\Throwable $e) {
                Log::warning('A new-order notice could not be sent.', ['seller_id' => $sellerId, 'error' => class_basename($e)]);
            }
        }
    }
}
