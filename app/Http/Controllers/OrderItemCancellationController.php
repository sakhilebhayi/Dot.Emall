<?php

namespace App\Http\Controllers;

use App\Models\OrderItem;
use App\Notifications\OrderItemStatusUpdatedNotification;
use App\Notifications\OrderLineCancelledNotification;
use App\Services\Community\StoreMembers;
use App\Services\Notifications\OrderNotifier;
use App\Services\OrderLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

/**
 * Cancel one line of an order -- the buyer who placed it, or the seller who
 * owns the line, until it ships. Restocking, re-pricing and giving the
 * promo use back all happen in App\Services\OrderLifecycle::cancelItem().
 */
class OrderItemCancellationController extends Controller
{
    public function __invoke(OrderItem $orderItem, OrderLifecycle $lifecycle): RedirectResponse
    {
        Gate::authorize('cancel', $orderItem);

        $wasCancelled = $orderItem->isCancelled();
        $actor = auth()->user();

        try {
            $lifecycle->cancelItem($orderItem, $actor);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        $orderItem->refresh();

        if (! $wasCancelled) {
            // Tell the party who did not click. A notice failing (mail down) must not fail the cancellation.
            try {
                if ($actor->id === $orderItem->order->user_id) {
                    Notification::send(app(StoreMembers::class)->peopleOf((int) $orderItem->seller_id), new OrderLineCancelledNotification($orderItem));
                } else {
                    app(OrderNotifier::class)->buyer($orderItem->order)?->notify(new OrderItemStatusUpdatedNotification($orderItem));
                }
            } catch (\Throwable $e) {
                Log::warning('A cancellation notice could not be sent.', ['order_item_id' => $orderItem->id, 'error' => class_basename($e)]);
            }
        }

        return back()->with('status', 'Order item cancelled.');
    }
}
