<?php

namespace Tests\Feature\Commerce;

use App\Enums\OrderStatus;
use App\Models\LedgerEntry;
use App\Models\OperatorAccessEntry;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentEvent;
use App\Models\ReconcileRun;
use App\Models\ReturnRequest;
use App\Services\Ledger\LedgerService;
use App\Services\OrderLifecycle;
use App\Services\Returns\ReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSellerDesk;
use Tests\TestCase;

/** EA-2: F-07, F-08, F-10, D-03, D-04. */
class MoneyPathGuardsTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use BuildsPayments;
    use BuildsSellerDesk;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: mixed, 1: mixed, 2: Order} a paid, delivered order of one seller */
    private function deliveredPaid(): array
    {
        $this->enablePaystack();
        $seller = $this->makeSeller();
        $buyer = $this->makeBuyer();
        $order = $this->placeOrder($buyer, [[$this->makeListing($seller, ['price' => 100]), 1]]);
        $this->payOrder($order);

        return [$seller, $buyer, $this->deliver($order->fresh())];
    }

    // ---- F-07 --------------------------------------------------------------------------------------------------------------

    public function test_a_return_opened_between_the_check_and_the_release_holds_the_release_back(): void
    {
        // A return window longer than the release wait is what makes the window real; with equal defaults it is the last instant.
        config(['emall.returns.window_days' => 14]);
        [, $buyer, $order] = $this->deliveredPaid();
        Carbon::setTestNow(now()->addDays(8));

        // The buyer opens a return in the window after releaseDue() looked for open returns and before it wrote the release.
        $opened = false;
        DB::listen(function ($query) use (&$opened, $order, $buyer) {
            if (! $opened && str_contains($query->sql, 'sum(') && str_contains($query->sql, 'net_cents')) {
                $opened = true;
                app(ReturnService::class)->request($order->items->first(), $buyer, 'faulty');
            }
        });

        $result = app(LedgerService::class)->releaseDue();

        $this->assertTrue($opened, 'the race was exercised');
        $this->assertSame(1, ReturnRequest::query()->count());
        $this->assertSame(0, $result['released']);
        $this->assertSame(1, $result['skipped_open_returns']);
        $this->assertSame('held', LedgerEntry::query()->where('order_id', $order->id)->value('status'));
    }

    // ---- F-08 --------------------------------------------------------------------------------------------------------------

    public function test_one_bad_order_does_not_stop_the_unpaid_sweep(): void
    {
        Carbon::setTestNow('2026-10-18 10:00:00');
        $this->enablePaystack();
        $seller = $this->makeSeller();
        $orders = collect(range(1, 3))->map(fn () => $this->placeOrder($this->makeBuyer(), [[$this->makeListing($seller, ['price' => 50, 'stock' => 5]), 1]]));
        $bad = $orders[1]->id;

        $real = app(OrderLifecycle::class);
        $this->mock(OrderLifecycle::class, fn ($mock) => $mock->shouldReceive('cancelUnpaidOrder')->andReturnUsing(
            fn (Order $order) => $order->id === $bad ? throw new RuntimeException('broken row') : $real->cancelUnpaidOrder($order)
        ));

        Carbon::setTestNow('2026-10-18 11:01:00');
        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 2 unpaid orders')
            ->expectsOutputToContain('1 could not be cancelled')
            ->assertFailed();

        $this->assertSame(OrderStatus::Cancelled, $orders[0]->fresh()->status);
        $this->assertNotSame(OrderStatus::Cancelled, $orders[1]->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $orders[2]->fresh()->status);
    }

    // ---- F-10 --------------------------------------------------------------------------------------------------------------

    public function test_the_seller_ledger_only_claims_reconciliation_when_it_has_run_recently(): void
    {
        [$seller] = $this->shippingSeller([], ['price' => 200]);

        $this->actingAs($seller)->get(route('seller.ledger'))->assertOk()
            ->assertSee('is not running at the moment')
            ->assertDontSee('Emall checks orders, payments, refunds and this ledger against each other');

        ReconcileRun::query()->create(['ran_at' => now()->subDays(5), 'checked' => 1, 'mismatch_count' => 0, 'mismatches' => [], 'trigger' => 'command']);
        $this->get(route('seller.ledger'))->assertSee('is not running at the moment');

        ReconcileRun::query()->create(['ran_at' => now()->subHours(3), 'checked' => 1, 'mismatch_count' => 0, 'mismatches' => [], 'trigger' => 'command']);
        $this->get(route('seller.ledger'))
            ->assertSee('Emall checks orders, payments, refunds and this ledger against each other')
            ->assertDontSee('is not running at the moment');
    }

    // ---- D-03 --------------------------------------------------------------------------------------------------------------

    public function test_an_operator_opening_an_order_page_is_written_to_the_access_log(): void
    {
        [, $buyer, $order] = $this->deliveredPaid();
        $operator = $this->operator();

        $this->actingAs($operator)->get(route('orders.show', $order))->assertOk();

        $entry = OperatorAccessEntry::query()->sole();
        $this->assertSame($operator->id, $entry->actor_id);
        $this->assertSame('order', $entry->subject_type);
        $this->assertSame($order->id, $entry->subject_id);

        // The buyer and the seller are not operators reading someone else's data: nothing is logged for them.
        $this->actingAs($buyer)->get(route('orders.show', $order))->assertOk();
        $this->assertSame(1, OperatorAccessEntry::query()->count());
    }

    // ---- D-04 --------------------------------------------------------------------------------------------------------------

    public function test_payment_events_and_status_history_are_append_only(): void
    {
        [, , $order] = $this->deliveredPaid();
        $event = PaymentEvent::query()->firstOrFail();
        $history = OrderStatusHistory::query()->where('order_id', $order->id)->firstOrFail();

        foreach ([fn () => $event->update(['outcome' => 'x']), fn () => $event->delete(), fn () => $history->update(['note' => 'x']), fn () => $history->delete()] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("Write {$i} should have been refused.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function test_ledger_amounts_are_immutable_but_the_status_still_moves(): void
    {
        [, , $order] = $this->deliveredPaid();
        $entry = LedgerEntry::query()->where('order_id', $order->id)->firstOrFail();

        foreach (['gross_cents' => 1, 'net_cents' => 1, 'commission_cents' => 1, 'seller_id' => 999, 'order_id' => 999, 'kind' => 'reversal', 'currency' => 'USD'] as $column => $value) {
            try {
                $entry->fresh()->update([$column => $value]);
                $this->fail("{$column} should be immutable.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        try {
            $entry->fresh()->delete();
            $this->fail('A ledger entry is never deleted.');
        } catch (LogicException) {
        }

        $entry->fresh()->update(['status' => 'released', 'released_at' => now()]);
        $this->assertSame('released', $entry->fresh()->status);
    }
}
