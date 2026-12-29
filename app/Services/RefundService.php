<?php

namespace App\Services;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Services\Notifications\OrderNotifier;
use App\Services\Paystack\PaymentGatewayException;
use App\Services\Paystack\PaystackClient;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Money owed back to a buyer when a PAID order shrinks (a line is cancelled
 * before shipping).
 *
 * Two steps, deliberately separate so a Paystack outage can never undo a
 * cancellation or lose the debt:
 *   1. reconcile() runs inside OrderLifecycle's transaction and writes a
 *      `refund_pending` row for whatever is owed: what was paid, less what
 *      the order is now worth, less refunds already recorded. Replays owe
 *      nothing new.
 *   2. submitPending() runs after the commit and asks Paystack to refund
 *      (POST /refund, partial amount). If that works the row becomes
 *      `refund_submitted`; if it fails the row stays `refund_pending` with
 *      the reason, and an operator sees "refund required" and can retry or
 *      refund by hand in the Paystack dashboard.
 *
 * Nothing is called `refunded` until Paystack's refund.processed event says
 * so (or an operator attests they did it by hand).
 */
class RefundService
{
    public function __construct(private readonly PaystackClient $client, private readonly OrderNotifier $notifier) {}

    /**
     * Records what is owed. Call inside the transaction that locked $order
     * and re-priced it.
     */
    public function reconcile(Order $order): ?Refund
    {
        if (! $order->requires_payment
            || ! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return null;
        }

        $payment = $order->payments()
            ->where('status', PaymentAttemptStatus::Success->value)
            ->where('provider', 'paystack')
            ->orderBy('id')
            ->first();

        if ($payment === null) {
            return null;
        }

        $owed = $payment->amount_cents - $order->totalCents();
        // Refunds of RETURNED (delivered) lines are accounted separately: those lines stay in the order's total, so they must
        // not count against what is owed for cancelled lines.
        $recorded = (int) Refund::query()->where('payment_id', $payment->id)->where('kind', '!=', 'return')->sum('amount_cents');
        $delta = $owed - $recorded;

        if ($delta <= 0) {
            return null;
        }

        return Refund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'amount_cents' => $delta,
            'currency' => $payment->currency,
            'status' => RefundStatus::Pending,
            'kind' => 'cancellation',
            'reason' => "Order {$order->reference()}: items cancelled before shipping",
        ]);
    }

    /**
     * Records what a received return is worth back to the buyer: the line's value after its discount share (delivery is not
     * refunded). Nothing to refund (an order that never took payment) returns null. Capped so refunds can never total more
     * than the buyer paid. The Paystack call happens after commit in submitPending(), as for any refund.
     */
    public function refundReturn(ReturnRequest $return): ?Refund
    {
        $order = Order::query()->lockForUpdate()->find($return->order_id);

        if ($order === null || ! $order->requires_payment
            || ! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return null;
        }

        $payment = $order->payments()
            ->where('status', PaymentAttemptStatus::Success->value)
            ->where('provider', 'paystack')
            ->orderBy('id')
            ->first();

        if ($payment === null) {
            return null;
        }

        $already = (int) Refund::query()->where('payment_id', $payment->id)->where('status', '!=', RefundStatus::Failed->value)->sum('amount_cents');
        $amount = min($return->refund_cents, max(0, $payment->amount_cents - $already));

        if ($amount <= 0) {
            return null;
        }

        return Refund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'amount_cents' => $amount,
            'currency' => $payment->currency,
            'status' => RefundStatus::Pending,
            'kind' => 'return',
            'reason' => "Order {$order->reference()}: return of {$return->item->displayName()}",
        ]);
    }

    /**
     * Asks Paystack for every refund of this order that is still only
     * `refund_pending`. Never throws: failures are recorded on the refund.
     */
    public function submitPending(int $orderId): void
    {
        Refund::query()
            ->where('order_id', $orderId)
            ->where('status', RefundStatus::Pending->value)
            ->orderBy('id')
            ->get()
            ->each(fn (Refund $refund) => $this->submit($refund));
    }

    public function submit(Refund $refund): Refund
    {
        $lock = Cache::lock('emall:refund:'.$refund->id, 30);

        if (! $lock->get()) {
            return $refund->refresh();
        }

        try {
            $refund->refresh();

            if ($refund->status !== RefundStatus::Pending) {
                return $refund;
            }

            $payment = Payment::query()->findOrFail($refund->payment_id);
            $order = $refund->order_id !== null ? Order::query()->find($refund->order_id) : null;
            $ref = $order?->reference() ?? 'an order';

            // EA-2 / F-06: Paystack's POST /refund takes no idempotency key. A refund that was sent before (its answer may
            // have been lost to a timeout) is only sent again once Paystack's own list shows no live refund carrying this
            // refund's marker. If Paystack cannot be asked, or shows a refund it cannot be told apart from, nothing is sent.
            if ($refund->attempts > 0) {
                try {
                    $found = $this->findAtGateway($refund, $payment);
                } catch (PaymentGatewayException) {
                    $refund->forceFill(['last_error' => 'Could not check with Paystack whether the earlier request went through, so it was not sent again. Try again later.'])->save();

                    return $refund;
                }

                if ($found === self::IN_DOUBT) {
                    $refund->forceFill(['last_error' => 'Paystack shows a refund of this amount on the payment that Emall cannot match to this one, so it was not sent again. Check the Paystack dashboard, then mark it done by hand if it is the same refund.'])->save();

                    return $refund;
                }

                if (is_array($found)) {
                    return $this->adopt($refund, $found);
                }
            }

            // Counted before the call: if the answer is lost (timeout, crash) the next attempt looks before it sends.
            $refund->forceFill(['attempts' => $refund->attempts + 1])->save();

            try {
                $created = $this->client->createRefund(
                    $payment->reference,
                    $refund->amount_cents,
                    $refund->currency,
                    match ($refund->kind) {
                        'return' => "Refund for {$ref}: returned item",
                        'late_charge' => "Refund for {$ref}: your payment arrived after the order was cancelled",
                        default => "Refund for {$ref}: items cancelled before shipping",
                    },
                    self::marker($refund)."for {$ref}",
                );
            } catch (PaymentGatewayException $e) {
                $refund->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 250)])->save();

                return $refund;
            }

            $refund->forceFill([
                'status' => RefundStatus::Submitted,
                'provider_refund_id' => $created->refundId,
                'last_error' => null,
                'submitted_at' => now(),
            ])->save();

            // Paystack may already report it as processed in the same reply.
            if ($created->status === 'processed') {
                $this->markProcessed($refund);
            }

            return $refund->refresh();
        } finally {
            $lock->release();
        }
    }

    /** How many times emall:refunds-recheck sends a refund on its own before leaving it to an operator. */
    public const MAX_AUTOMATIC_ATTEMPTS = 5;

    private const IN_DOUBT = 'in_doubt';

    /** Paystack's refund states that mean the money is not (and will not be) going back. */
    private const DEAD_AT_GATEWAY = ['failed', 'reversed'];

    /** The deterministic start of every refund's merchant_note: how a request is recognised at Paystack later. */
    public static function marker(Refund $refund): string
    {
        return "Dot.Emall refund #{$refund->id} ";
    }

    /**
     * The live Paystack refund that is this one, IN_DOUBT when Paystack holds an unmarked refund of the same amount that
     * Emall has no record of, or null when there is none.
     *
     * @return array{id: string, status: string, amount: int, merchant_note: ?string}|string|null
     *
     * @throws PaymentGatewayException
     */
    private function findAtGateway(Refund $refund, Payment $payment): array|string|null
    {
        $rows = $this->client->listRefunds((string) ($payment->provider_transaction_id ?: $payment->reference));
        $live = array_values(array_filter($rows, fn (array $r) => ! in_array($r['status'], self::DEAD_AT_GATEWAY, true)));

        foreach ($live as $row) {
            if ($row['merchant_note'] !== null && str_starts_with($row['merchant_note'], self::marker($refund))) {
                return $row;
            }
        }

        $known = Refund::query()->where('payment_id', $payment->id)->whereNotNull('provider_refund_id')->pluck('provider_refund_id')->all();

        foreach ($live as $row) {
            if ($row['merchant_note'] === null && $row['amount'] === $refund->amount_cents && ! in_array($row['id'], $known, true)) {
                return self::IN_DOUBT;
            }
        }

        return null;
    }

    /** @param  array{id: string, status: string, amount: int, merchant_note: ?string}  $row */
    private function adopt(Refund $refund, array $row): Refund
    {
        $refund->forceFill([
            'status' => RefundStatus::Submitted,
            'provider_refund_id' => $row['id'],
            'last_error' => null,
            'submitted_at' => $refund->submitted_at ?? now(),
        ])->save();

        if ($row['status'] === 'processed') {
            $this->markProcessed($refund);
        }

        return $refund->refresh();
    }

    /**
     * EA-2 / F-06, run by emall:refunds-recheck: a refund still owed is sent (or found at Paystack, see submit()) while it is
     * under the automatic cap; a submitted one is settled from Paystack's list when Paystack has processed or failed it, which
     * tells the buyer exactly as the refund.processed webhook would. Never throws for a gateway problem.
     */
    public function recheck(Refund $refund): Refund
    {
        $refund->refresh();

        if ($refund->status === RefundStatus::Pending) {
            return $refund->attempts < self::MAX_AUTOMATIC_ATTEMPTS ? $this->submit($refund) : $refund;
        }

        if ($refund->status !== RefundStatus::Submitted || $refund->provider_refund_id === null) {
            return $refund;
        }

        $payment = Payment::query()->find($refund->payment_id);

        if ($payment === null) {
            return $refund;
        }

        try {
            $rows = $this->client->listRefunds((string) ($payment->provider_transaction_id ?: $payment->reference));
        } catch (PaymentGatewayException) {
            return $refund;
        }

        foreach ($rows as $row) {
            if ($row['id'] === (string) $refund->provider_refund_id) {
                match ($row['status']) {
                    'processed' => $this->markProcessed($refund),
                    'failed' => $this->markFailed($refund),
                    default => null,
                };
            }
        }

        return $refund->refresh();
    }

    /**
     * EA-2 / F-05: a charge that arrived after its order was cancelled is owed back in full. Called inside the transaction
     * that locked the payment and the order and flagged the payment for review; once per payment, however often the charge
     * is replayed. The Paystack call happens after commit (submitLateCharges()).
     */
    public function owedForLateCharge(Payment $payment, Order $order): ?Refund
    {
        if ($payment->provider !== 'paystack' || $payment->amount_cents <= 0 || $payment->refunds()->exists()) {
            return null;
        }

        return Refund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'amount_cents' => $payment->amount_cents,
            'currency' => $payment->currency,
            'status' => RefundStatus::Pending,
            'kind' => 'late_charge',
            'reason' => "Order {$order->reference()}: payment arrived after the order was cancelled",
        ]);
    }

    /** Sends the late-charge refunds of this payment. Never throws: a refund that cannot be sent stays owed and visible. */
    public function submitLateCharges(string $reference): void
    {
        try {
            Refund::query()
                ->where('kind', 'late_charge')
                ->where('status', RefundStatus::Pending->value)
                ->whereIn('payment_id', Payment::query()->where('reference', $reference)->select('id'))
                ->orderBy('id')
                ->get()
                ->each(fn (Refund $refund) => $this->submit($refund));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Applies a refund.* webhook. Returns 'applied', 'unmatched' or 'ignored'.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleRefundEvent(string $event, array $data): string
    {
        $providerId = isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;

        $refund = $providerId !== null
            ? Refund::query()->where('provider_refund_id', $providerId)->first()
            : null;

        if ($refund === null) {
            PaymentEvent::create([
                'source' => 'webhook',
                'event' => mb_substr($event, 0, 64),
                'reference' => isset($data['transaction_reference']) && is_string($data['transaction_reference']) ? mb_substr($data['transaction_reference'], 0, 100) : null,
                'outcome' => 'unmatched',
                'reason' => 'unknown_refund',
                'summary' => PaymentEvent::summarise($data),
            ]);

            return 'unmatched';
        }

        match ($event) {
            'refund.processed' => $this->markProcessed($refund),
            'refund.failed' => $this->markFailed($refund),
            default => null,
        };

        return in_array($event, ['refund.processed', 'refund.failed'], true) ? 'applied' : 'ignored';
    }

    /**
     * An operator did the refund in the Paystack dashboard and says so.
     */
    public function markDoneByOperator(Refund $refund, User $operator, string $note): void
    {
        $this->markProcessed($refund, $operator, $note);
    }

    private function markProcessed(Refund $refund, ?User $operator = null, ?string $note = null): void
    {
        TakeTurns::again(function () use ($refund, $operator, $note) {
            Order::query()->lockForUpdate()->find($refund->order_id);
            $locked = Refund::query()->lockForUpdate()->findOrFail($refund->id);

            if ($locked->status === RefundStatus::Refunded) {
                return;
            }

            $locked->forceFill([
                'status' => RefundStatus::Refunded,
                'processed_at' => now(),
                'last_error' => null,
                'resolved_by' => $operator?->id,
                'resolution_note' => $note,
            ])->save();

            $this->refreshOrderPaymentStatus($locked);

            if ($locked->order_id !== null) {
                $order = Order::query()->find($locked->order_id);
                $amount = $locked->amount_cents;

                if ($order !== null) {
                    DB::afterCommit(fn () => $this->notifier->refundRecorded($order, $amount));
                }
            }
        });
    }

    private function markFailed(Refund $refund): void
    {
        TakeTurns::on($refund, function () use ($refund) {
            $refund->refresh();

            if ($refund->status === RefundStatus::Refunded) {
                return;
            }

            $refund->forceFill([
                'status' => RefundStatus::Failed,
                'last_error' => 'Paystack reported that the refund failed. Refund it in the Paystack dashboard.',
            ])->save();
        }, $refund);
    }

    /**
     * `refunded` only when every paid cent has been confirmed back;
     * otherwise `partially_refunded`.
     */
    private function refreshOrderPaymentStatus(Refund $refund): void
    {
        if ($refund->order_id === null) {
            return;
        }

        $order = Order::query()->lockForUpdate()->find($refund->order_id);
        $payment = Payment::query()->find($refund->payment_id);

        if ($order === null || $payment === null || ! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return;
        }

        $returned = (int) Refund::query()
            ->where('payment_id', $payment->id)
            ->where('status', RefundStatus::Refunded->value)
            ->sum('amount_cents');

        $order->forceFill([
            'payment_status' => $returned >= $payment->amount_cents ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
        ])->save();
    }
}
