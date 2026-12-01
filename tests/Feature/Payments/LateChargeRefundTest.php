<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\OrderLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

/**
 * EA-2 / F-05. A charge that lands after the order was cancelled (by the buyer, the seller or the unpaid-order sweep) cannot be
 * applied: the stock is back on sale. The payment stays in the operator's review queue as before, and the buyer's money is sent
 * back automatically through the normal refund path, once, however often the charge is replayed.
 */
class LateChargeRefundTest extends TestCase
{
    use BuildsMarketplace;
    use BuildsPayments;
    use RefreshDatabase;

    private Order $order;

    private Payment $payment;

    private $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $seller = $this->makeSeller();
        $this->listing = $this->makeListing($seller, ['price' => 80, 'stock' => 9]);
        $this->order = $this->enablePaystackAndPlace($this->makeBuyer(), [[$this->listing, 2]]);
        $this->payment = $this->startAttempt($this->order);

        foreach ($this->order->items as $line) {
            app(OrderLifecycle::class)->cancelItem($line);
        }
        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);
        $this->assertSame(9, $this->listing->fresh()->stock);
    }

    private function refundsAccepted()
    {
        return $this->fakeHttp([
            'api.paystack.co/refund?*' => Http::response(['status' => true, 'data' => []], 200),
            'api.paystack.co/refund' => fn () => Http::response(['status' => true, 'message' => 'queued', 'data' => ['id' => 880001, 'status' => 'pending']], 200),
        ]);
    }

    public function test_a_charge_after_cancellation_is_refunded_in_full_automatically_and_stays_in_review(): void
    {
        $http = $this->refundsAccepted();

        $this->postWebhook($this->chargeSuccessPayload($this->payment))->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(PaymentAttemptStatus::NeedsReview, $payment->status, 'still in front of an operator');
        $refund = Refund::query()->where('payment_id', $payment->id)->sole();
        $this->assertSame('late_charge', $refund->kind);
        $this->assertSame(16000, $refund->amount_cents);
        $this->assertSame(RefundStatus::Submitted, $refund->status);
        $http->assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data()['transaction'] === $payment->reference && $r->data()['amount'] === 16000);
        $this->assertSame(9, $this->listing->fresh()->stock, 'stock is not taken again');
        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);

        $operator = User::factory()->create(['is_platform_operator' => true]);
        $this->actingAs($operator)->get(route('operator.payments.index'))
            ->assertOk()
            ->assertSee('Payment received for a cancelled order')
            ->assertSee('full refund was started automatically');
    }

    public function test_replaying_the_late_charge_never_refunds_twice(): void
    {
        $http = $this->refundsAccepted();

        $this->postWebhook($this->chargeSuccessPayload($this->payment))->assertOk();
        $this->postWebhook($this->chargeSuccessPayload($this->payment))->assertOk();

        $this->assertSame(1, Refund::query()->where('payment_id', $this->payment->id)->count());
        $this->assertCount(1, $http->recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/refund')));
    }

    public function test_a_paystack_outage_leaves_the_refund_owed_and_visible_and_the_webhook_still_answers(): void
    {
        $this->fakeHttp(['api.paystack.co/refund' => fn () => throw new ConnectionException('down')]);

        $this->postWebhook($this->chargeSuccessPayload($this->payment))->assertOk();

        $refund = Refund::query()->where('payment_id', $this->payment->id)->sole();
        $this->assertSame(RefundStatus::Pending, $refund->status);

        $operator = User::factory()->create(['is_platform_operator' => true]);
        $this->actingAs($operator)->get(route('operator.payments.index'))->assertSee('Refund required');
    }

    public function test_other_review_reasons_do_not_start_a_refund(): void
    {
        // An amount mismatch on a live order: the operator decides, nothing is refunded automatically.
        $order = $this->placeOrder($this->makeBuyer(), [[$this->makeListing($this->makeSeller(), ['price' => 50]), 1]]);
        $attempt = $this->startAttempt($order);
        $http = $this->refundsAccepted();

        $this->postWebhook($this->chargeSuccessPayload($attempt, ['amount' => 100]))->assertOk();

        $this->assertSame(0, Refund::query()->where('payment_id', $attempt->id)->count());
        $http->assertNothingSent();
    }
}
