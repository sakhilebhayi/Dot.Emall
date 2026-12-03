<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Product;
use App\Services\CheckoutException;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsShopFlows;
use Tests\TestCase;

/**
 * EA-1 F-01: an unpaid guest order holds stock, so how much a guest can hold is capped by more than the e-mail they type:
 * per client address, per browser session, and per variant.
 */
class GuestStockHoldTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use BuildsPayments;
    use BuildsShopFlows;
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enablePaystack();
        config([
            'emall.checkout.max_unpaid_guest_orders_per_ip' => 3,
            'emall.checkout.max_unpaid_guest_orders_per_session' => 2,
            'emall.checkout.max_held_per_variant' => 20,
        ]);
        $this->product = $this->makeListing($this->makeSeller(), ['price' => 10, 'stock' => 400]);
    }

    private function guest(string $email, int $quantity = 1, ?string $ip = '203.0.113.7', ?string $session = null, ?Product $product = null): Order
    {
        $variant = ($product ?? $this->product)->defaultVariant()->first();

        return app(CheckoutService::class)->placeAsGuest(
            $email,
            [['variant_id' => $variant->id, 'quantity' => $quantity]],
            ['shipping_address' => '1 Test Street, Cape Town, 8001', 'shipping_name' => 'Guest'],
            (string) Str::uuid(),
            $ip,
            $session ?? Str::random(40),
        );
    }

    private function assertRefused(callable $place, string $fragment): void
    {
        try {
            $place();
            $this->fail('the order should have been refused');
        } catch (CheckoutException $e) {
            $this->assertStringContainsString($fragment, $e->getMessage());
        }
    }

    public function test_fresh_e_mail_addresses_from_one_client_address_share_one_allowance(): void
    {
        foreach (range(1, 3) as $n) {
            $this->guest("buyer{$n}@example.test");
        }

        $stockBefore = $this->product->defaultVariant()->first()->stock;
        $this->assertRefused(fn () => $this->guest('buyer4@example.test'), 'waiting for payment');
        $this->assertSame($stockBefore, $this->product->defaultVariant()->first()->stock, 'a refused order holds nothing');

        // Another address is not affected.
        $this->guest('buyer5@example.test', 1, '198.51.100.9');
        $this->assertSame(4, Order::query()->count());
    }

    public function test_one_browser_session_has_its_own_smaller_allowance(): void
    {
        $session = Str::random(40);
        $this->guest('a@example.test', 1, '203.0.113.1', $session);
        $this->guest('b@example.test', 1, '203.0.113.2', $session);

        $this->assertRefused(fn () => $this->guest('c@example.test', 1, '203.0.113.3', $session), 'waiting for payment');
    }

    public function test_a_guest_cannot_hold_more_than_the_cap_of_one_variant(): void
    {
        $this->assertRefused(fn () => $this->guest('big@example.test', 21), 'at most 20');

        $this->guest('first@example.test', 15);
        $this->assertRefused(fn () => $this->guest('second@example.test', 6), 'at most 20');

        // Another variant is its own allowance, and the cap is per client.
        $other = $this->makeListing($this->makeSeller(), ['price' => 10, 'stock' => 50]);
        $this->guest('third@example.test', 5, product: $other);
        $this->guest('fourth@example.test', 20, '198.51.100.20');
    }

    public function test_paid_and_cancelled_orders_free_the_allowance(): void
    {
        foreach (range(1, 3) as $n) {
            $orders[] = $this->guest("buyer{$n}@example.test");
        }

        $this->payOrder($orders[0]);
        $orders[1]->forceFill(['status' => 'cancelled'])->save();

        $this->guest('buyer4@example.test');
        $this->guest('buyer5@example.test');
        $this->assertSame(5, Order::query()->count());
    }

    public function test_signed_in_buyers_on_the_same_address_check_out_as_before(): void
    {
        foreach (range(1, 3) as $n) {
            $this->guest("buyer{$n}@example.test");
        }

        $buyer = $this->makeBuyer();
        $order = $this->enablePaystackAndPlace($buyer, [[$this->product, 30]]);

        $this->assertSame($buyer->id, $order->user_id);
        $this->assertNull($order->buyer_ip_hash, 'a signed-in order keeps no client address marker');
    }

    public function test_the_markers_are_keyed_hashes_never_the_raw_address(): void
    {
        $order = $this->guest('marker@example.test', 1, '203.0.113.7', 'session-token-123456789012345');

        $this->assertNotNull($order->buyer_ip_hash);
        $this->assertNotNull($order->buyer_session_hash);
        $this->assertStringNotContainsString('203.0.113.7', (string) $order->buyer_ip_hash);
        $this->assertSame(32, strlen($order->buyer_ip_hash));
    }

    public function test_the_checkout_page_passes_the_client_address_and_session(): void
    {
        $seller = $this->makeSeller();
        $this->withDelivery($seller, ['price' => 0]);
        $product = $this->makeListing($seller, ['price' => 100, 'stock' => 50]);
        $this->fakeHttp(['api.paystack.co/transaction/initialize' => $this->initializeResponse()]);

        foreach (range(1, 2) as $n) {
            $this->addToCart(null, $product, 1);
            $this->post(route('checkout.delivery'), ['email' => "web{$n}@example.test", 'address_id' => 'new', 'address' => $this->address()]);
            $this->post(route('checkout.place'), $this->payForm(10000, ['email' => "web{$n}@example.test"]))->assertRedirect();
        }

        $this->assertSame(2, Order::query()->whereNotNull('buyer_session_hash')->whereNotNull('buyer_ip_hash')->count());

        $this->addToCart(null, $product, 1);
        $this->post(route('checkout.delivery'), ['email' => 'web3@example.test', 'address_id' => 'new', 'address' => $this->address()]);
        $this->post(route('checkout.place'), $this->payForm(10000, ['email' => 'web3@example.test']))
            ->assertRedirect(route('checkout.show'))->assertSessionHas('error', fn ($m) => str_contains($m, 'waiting for payment'));
        $this->assertSame(2, Order::query()->count());
    }
}
