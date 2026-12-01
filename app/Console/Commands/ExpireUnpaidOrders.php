<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Notifications\UnpaidOrderCancelledNotification;
use App\Services\Notifications\OrderNotifier;
use App\Services\OrderLifecycle;
use App\Services\PaymentService;
use App\Services\Paystack\PaystackConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives up orders that asked for payment and never got it, so their stock
 * and promo use are not held forever. Scheduled every ten minutes.
 *
 * An order qualifies when it requires payment, is not paid (unpaid, pending
 * or failed), is not already cancelled, and is older than
 * paystack.unpaid_window_minutes (default 30, D-4), or since its latest open payment attempt (never more than twice that). Before cancelling, any
 * attempt still open at Paystack is checked, so a buyer who paid a moment
 * ago is not cancelled; and the cancel itself re-checks under the order lock
 * (OrderLifecycle::cancelUnpaidOrder). Orders placed without Paystack and
 * paid orders are never selected. Running it again does nothing new.
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel (and restock) orders that required payment and were not paid within the window';

    public function handle(OrderLifecycle $lifecycle, PaymentService $payments, PaystackConfig $config): int
    {
        $window = $config->unpaidWindowMinutes();
        $cutoff = now()->subMinutes($window);
        $hardCutoff = now()->subMinutes($window * max(1, (int) config('emall.checkout.hold_extension_cap', 2)));
        $cancelled = 0;
        $failed = 0;

        Order::query()
            ->where('requires_payment', true)
            ->whereIn('payment_status', ['unpaid', 'pending', 'failed'])
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($lifecycle, $payments, $cutoff, $hardCutoff, &$cancelled, &$failed) {
                foreach ($orders as $order) {
                    // EA-2 / F-08: one order that cannot be handled is reported and skipped; the rest of the sweep still runs.
                    try {
                        if ($this->expire($order, $lifecycle, $payments, $cutoff, $hardCutoff)) {
                            $cancelled++;
                        }
                    } catch (Throwable $e) {
                        $failed++;
                        report($e);
                        Log::error('An unpaid order could not be expired.', ['order_id' => $order->id, 'error' => class_basename($e)]);
                    }
                }
            });

        $this->info("Cancelled {$cancelled} unpaid ".($cancelled === 1 ? 'order' : 'orders').'.');

        if ($failed > 0) {
            $this->error("{$failed} could not be cancelled; see the error log. They are tried again on the next run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return bool whether the order was cancelled now */
    private function expire(Order $order, OrderLifecycle $lifecycle, PaymentService $payments, Carbon $cutoff, Carbon $hardCutoff): bool
    {
        // D-4: stock is held for the window measured from the order, and while a payment attempt is open from the
        // attempt (the buyer is at Paystack right now), but never longer than the cap.
        if ($order->created_at->gt($hardCutoff) && $order->payments()->where('status', 'pending')->where('created_at', '>', $cutoff)->exists()) {
            return false;
        }

        $payments->verifyOpenAttempts($order);

        if (! $lifecycle->cancelUnpaidOrder($order)) {
            return false;
        }

        try {
            app(OrderNotifier::class)->buyer($order->refresh())?->notify(new UnpaidOrderCancelledNotification($order));
        } catch (Throwable $e) {
            Log::warning('An expiry notice could not be sent.', ['order_id' => $order->id, 'error' => class_basename($e)]);
        }

        return true;
    }
}
