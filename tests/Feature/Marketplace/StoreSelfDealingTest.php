<?php

namespace Tests\Feature\Marketplace;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Cart\CartManager;
use App\Services\Cart\CartProblem;
use App\Services\CheckoutException;
use App\Services\Discovery\CountedOrders;
use App\Services\PaymentService;
use App\Services\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

/**
 * EA-1 F-02: a store's own people do not buy from it or review it, and an order that cost nothing is not a "verified
 * purchase" and is not a sale that lifts the listing in search.
 */
class StoreSelfDealingTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use BuildsPayments;
    use RefreshDatabase;

    private User $seller;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = $this->makeSeller();
        $this->withDelivery($this->seller, ['price' => 0]);
        $this->product = $this->makeListing($this->seller, ['price' => 100, 'stock' => 50]);
    }

    private function joinStoreTeam(User $user): void
    {
        $team = $this->seller->ownedTeams()->first() ?? $this->seller->currentTeam;
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function review(User $user): TestResponse
    {
        return $this->actingAs($user)->post(route('reviews.store', $this->product), ['rating' => 5, 'body' => 'Excellent, would buy again.']);
    }

    public function test_a_store_team_member_cannot_put_the_stores_items_in_a_cart(): void
    {
        $staff = $this->makeBuyer();
        $this->joinStoreTeam($staff);

        $this->expectException(CartProblem::class);
        $this->expectExceptionMessage('you cannot buy it');
        app(CartManager::class)->add($staff, $this->product->defaultVariant()->first(), 1);
    }

    public function test_a_store_team_member_cannot_check_out_the_stores_items_already_in_their_cart(): void
    {
        $staff = $this->makeBuyer();
        $this->joinStoreTeam($staff);
        $stock = $this->product->defaultVariant()->first()->stock;

        try {
            $this->placeOrder($staff, [[$this->product, 1]]);
            $this->fail('a store member must not buy from their own store');
        } catch (CheckoutException $e) {
            $this->assertStringContainsString('you cannot buy from it', $e->getMessage());
        }

        $this->assertSame($stock, $this->product->defaultVariant()->first()->stock);
        $this->assertSame(0, $staff->orders()->count());
    }

    public function test_a_store_team_member_cannot_review_the_stores_products_even_with_a_delivered_order(): void
    {
        $staff = $this->makeBuyer();
        $this->deliver($this->placeOrder($staff, [[$this->product, 1]])); // bought before joining the team
        $this->joinStoreTeam($staff);

        $this->review($staff)->assertForbidden();
        $this->actingAs($staff)->get(route('products.show', $this->product))->assertSee('team that runs this store');
        $this->assertDatabaseCount('reviews', 0);
    }

    public function test_an_order_that_cost_nothing_is_not_a_verified_purchase_and_not_a_sale(): void
    {
        $this->enablePaystack();
        PromoCode::factory()->create(['store_id' => $this->seller->store->id, 'code' => 'FREE', 'discount_type' => 'percent', 'discount_value' => 100, 'free_shipping' => true]);
        $buyer = $this->makeBuyer();

        $order = $this->placeOrder($buyer, [[$this->product, 3]], ['promo_code' => 'FREE']);
        $this->assertSame(0, $order->totalCents());
        app(PaymentService::class)->startPayment($order);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status, 'a zero total settles without a charge');
        $this->deliver($order->fresh());

        $this->assertFalse(app(ReviewService::class)->hasPurchased($buyer, $this->product));
        $this->review($buyer)->assertForbidden();
        $this->assertArrayNotHasKey($this->product->id, app(CountedOrders::class)->unitsSoldByProduct());
    }

    public function test_a_paid_order_still_verifies_a_review_and_counts_as_a_sale(): void
    {
        $buyer = $this->makeBuyer();
        $order = $this->enablePaystackAndPlace($buyer, [[$this->product, 2]]);
        $this->payOrder($order);
        $this->deliver($order->fresh());

        $this->assertTrue(app(ReviewService::class)->hasPurchased($buyer, $this->product));
        $this->review($buyer)->assertRedirect();
        $this->assertDatabaseHas('reviews', ['user_id' => $buyer->id, 'verified_purchase' => true]);
        $this->assertSame(2, app(CountedOrders::class)->unitsSoldByProduct()[$this->product->id] ?? 0);
    }

    public function test_an_unpaid_order_marked_delivered_is_not_a_verified_purchase(): void
    {
        $buyer = $this->makeBuyer();
        $order = $this->enablePaystackAndPlace($buyer, [[$this->product, 1]]);
        $order->items()->update(['status' => OrderStatus::Delivered->value]);

        $this->assertFalse(app(ReviewService::class)->hasPurchased($buyer, $this->product));
    }
}
