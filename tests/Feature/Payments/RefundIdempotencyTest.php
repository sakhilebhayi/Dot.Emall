<?php

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\OrderLifecycle;
use App\Services\RefundService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

/**
 * EA-2 / F-06. Paystack's POST /refund takes no idempotency key, so a refund request that timed out may or may not have been
 * accepted. Every refund request carries a deterministic marker in merchant_note ("Dot.Emall refund #<id> "), and a refund that
 * was sent before is never sent again until Paystack's refund list for the transaction shows no live refund with that marker.
 * emall:refunds-recheck settles pending and submitted refunds from that list.
 */
class RefundIdempotencyTest extends TestCase
{
    use BuildsMarketplace;
    use BuildsPayments;
    use RefreshDatabase;

    private User $buyer;

    private Order $order;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $seller = $this->makeSeller();
        $this->buyer = $this->makeBuyer();
        $a = $this->makeListing($seller, ['price' => 40, 'stock' => 9]);
        $b = $this->makeListing($seller, ['price' => 60, 'stock' => 9]);
        $this->order = $this->enablePaystackAndPlace($this->buyer, [[$a, 1], [$b, 1]]);
        $this->payment = $this->payOrder($this->order);
    }

    /** Cancels a line while Paystack times out, leaving one refund_pending row that WAS sent once. */
    private function timedOutRefund(): Refund
    {
        $this->fakeHttp(['api.paystack.co/refund' => fn () => throw new ConnectionException('timed out')]);
        app(OrderLifecycle::class)->cancelItem($this->order->items->firstWhere('total', '40.00'));

        $refund = Refund::query()->firstOrFail();
        $this->assertSame(RefundStatus::Pending, $refund->status);
        $this->assertSame(1, $refund->attempts);

        return $refund;
    }

    /** @param  array<int, array<string, mixed>>  $listed */
    private function paystack(array $listed, ?callable $create = null)
    {
        return $this->fakeHttp([
            'api.paystack.co/refund?*' => Http::response(['status' => true, 'message' => 'Refunds retrieved', 'data' => $listed], 200),
            'api.paystack.co/refund' => $create ?? fn () => Http::response(['status' => true, 'message' => 'queued', 'data' => ['id' => 777001, 'status' => 'pending']], 200),
        ]);
    }

    private function posts($http): int
    {
        return count($http->recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/refund')));
    }

    public function test_every_refund_request_carries_a_deterministic_marker(): void
    {
        $http = $this->paystack([]);
        app(OrderLifecycle::class)->cancelItem($this->order->items->firstWhere('total', '40.00'));
        $refund = Refund::query()->firstOrFail();

        $http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_starts_with((string) ($r->data()['merchant_note'] ?? ''), "Dot.Emall refund #{$refund->id} "));
        $this->assertSame(1, $this->posts($http), 'a first request needs no lookup');
    }

    public function test_a_retry_after_a_timeout_adopts_the_refund_paystack_already_accepted_and_sends_nothing(): void
    {
        $refund = $this->timedOutRefund();
        $http = $this->paystack([
            ['id' => 555123, 'status' => 'processing', 'amount' => 4000, 'merchant_note' => "Dot.Emall refund #{$refund->id} for {$this->order->reference()}"],
        ]);

        $operator = User::factory()->create(['is_platform_operator' => true]);
        $this->actingAs($operator)->post(route('operator.refunds.retry', $refund))->assertRedirect();

        $refund->refresh();
        $this->assertSame(0, $this->posts($http), 'no second refund request: Paystack already has one');
        $this->assertSame(RefundStatus::Submitted, $refund->status);
        $this->assertSame('555123', $refund->provider_refund_id);
        $http->assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'transaction=4099260516'));
    }

    public function test_a_retry_sends_again_only_when_paystack_shows_no_live_refund_with_the_marker(): void
    {
        $refund = $this->timedOutRefund();
        // A failed earlier request for the same refund, and someone else's refund of another amount: neither blocks.
        $http = $this->paystack([
            ['id' => 555100, 'status' => 'failed', 'amount' => 4000, 'merchant_note' => "Dot.Emall refund #{$refund->id} for {$this->order->reference()}"],
            ['id' => 555101, 'status' => 'processed', 'amount' => 999, 'merchant_note' => null],
            ['id' => 555102, 'status' => 'processed', 'amount' => 4000, 'merchant_note' => 'Dot.Emall refund #'.($refund->id + 10).' for another'],
        ]);

        $this->assertSame(RefundStatus::Submitted, app(RefundService::class)->submit($refund)->status);
        $this->assertSame(1, $this->posts($http));
        $this->assertSame('777001', $refund->fresh()->provider_refund_id);
    }

    public function test_a_retry_is_refused_when_paystack_cannot_be_asked(): void
    {
        $refund = $this->timedOutRefund();
        $http = $this->fakeHttp([
            'api.paystack.co/refund?*' => fn () => throw new ConnectionException('down'),
            'api.paystack.co/refund' => fn () => Http::response(['status' => true, 'data' => ['id' => 1, 'status' => 'pending']], 200),
        ]);

        $after = app(RefundService::class)->submit($refund);

        $this->assertSame(0, $this->posts($http));
        $this->assertSame(RefundStatus::Pending, $after->status);
        $this->assertStringContainsString('not sent again', (string) $after->last_error);
    }

    public function test_an_unmarked_refund_of_the_same_amount_is_treated_as_in_doubt(): void
    {
        $refund = $this->timedOutRefund();
        $http = $this->paystack([['id' => 555200, 'status' => 'pending', 'amount' => 4000]]);

        $after = app(RefundService::class)->submit($refund);

        $this->assertSame(0, $this->posts($http));
        $this->assertSame(RefundStatus::Pending, $after->status);
        $this->assertStringContainsString('Paystack dashboard', (string) $after->last_error);
    }

    public function test_the_recheck_command_settles_a_timed_out_refund_that_paystack_processed_and_tells_the_buyer(): void
    {
        $refund = $this->timedOutRefund();
        $this->travel(10)->minutes();
        $http = $this->paystack([
            ['id' => 555300, 'status' => 'processed', 'amount' => 4000, 'merchant_note' => "Dot.Emall refund #{$refund->id} for {$this->order->reference()}"],
        ]);

        $this->artisan('emall:refunds-recheck')->assertSuccessful();

        $refund->refresh();
        $this->assertSame(0, $this->posts($http));
        $this->assertSame(RefundStatus::Refunded, $refund->status);
        $this->assertSame('555300', $refund->provider_refund_id);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $this->order->fresh()->payment_status);
        $this->assertSame(1, $this->buyer->fresh()->notifications->filter(fn ($n) => ($n->data['type'] ?? null) === 'order_refunded')->count());
    }

    public function test_the_recheck_command_settles_a_submitted_refund_from_paystacks_list(): void
    {
        $this->paystack([]);
        app(OrderLifecycle::class)->cancelItem($this->order->items->firstWhere('total', '40.00'));
        $refund = Refund::query()->firstOrFail();
        $this->assertSame(RefundStatus::Submitted, $refund->status);
        $this->travel(2)->hours();

        $http = $this->paystack([['id' => 777001, 'status' => 'processed', 'amount' => 4000, 'merchant_note' => "Dot.Emall refund #{$refund->id} x"]]);
        $this->artisan('emall:refunds-recheck')->assertSuccessful();
        $this->artisan('emall:refunds-recheck')->assertSuccessful();

        $this->assertSame(RefundStatus::Refunded, $refund->fresh()->status);
        $this->assertSame(0, $this->posts($http));
        $this->assertSame(1, $this->buyer->fresh()->notifications->filter(fn ($n) => ($n->data['type'] ?? null) === 'order_refunded')->count(), 'told once');
    }

    public function test_the_recheck_command_sends_a_refund_that_was_never_sent_and_stops_retrying_after_the_cap(): void
    {
        $refund = $this->timedOutRefund();
        $refund->forceFill(['attempts' => RefundService::MAX_AUTOMATIC_ATTEMPTS])->save();
        $this->travel(10)->minutes();
        $http = $this->paystack([]);

        $this->artisan('emall:refunds-recheck')->assertSuccessful();

        $this->assertSame(0, $this->posts($http), 'past the cap only an operator retries');
        $this->assertSame(RefundStatus::Pending, $refund->fresh()->status);

        $refund->forceFill(['attempts' => 0])->save();
        $this->travel(10)->minutes();
        $this->artisan('emall:refunds-recheck')->assertSuccessful();
        $this->assertSame(1, $this->posts($http));
        $this->assertSame(RefundStatus::Submitted, $refund->fresh()->status);
    }

    public function test_the_recheck_command_is_scheduled(): void
    {
        $scheduled = collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'emall:refunds-recheck'));

        $this->assertTrue($scheduled);
    }
}
