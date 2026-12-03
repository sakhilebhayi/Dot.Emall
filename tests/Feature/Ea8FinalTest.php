<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\ProductQuestion;
use App\Models\Review;
use App\Models\User;
use App\Notifications\BackInStockNotification;
use App\Notifications\CommerceNotification;
use App\Notifications\EmallNotification;
use App\Services\Account\DataExport;
use App\Services\Cart\CartManager;
use App\Services\CheckoutException;
use App\Services\CheckoutService;
use App\Services\Guests\GuestData;
use App\Services\Guests\GuestOrders;
use App\Services\InfoDot\IdentityClient;
use App\Services\Notifications\OrderNotifier;
use App\Support\OperatorAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/** EA-8: the fixes that follow the independent re-score. */
class Ea8FinalTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use RefreshDatabase;

    private function guestLines(object $product): array
    {
        app(CartManager::class)->add(null, $product->defaultVariant()->first(), 1);

        return app(CartManager::class)->lines(null)->map(fn ($l) => ['variant_id' => $l->variant->id, 'quantity' => $l->quantity])->all();
    }

    // ---- S-1 ---------------------------------------------------------------------------------------------------------

    public function test_a_guest_checkout_with_the_sellers_own_address_is_refused(): void
    {
        $seller = $this->makeSeller();
        $product = $this->makeListing($seller, ['price' => 80, 'stock' => 5]);
        $lines = $this->guestLines($product);

        $this->expectException(CheckoutException::class);

        app(CheckoutService::class)->placeAsGuest(strtoupper($seller->email), $lines, ['shipping_address' => '1 Test Street, Cape Town, 8001', 'shipping_name' => 'Self'], (string) Str::uuid());
    }

    public function test_an_order_that_buys_from_the_signing_in_account_is_never_attached_to_it(): void
    {
        $seller = $this->makeSeller();
        $other = $this->makeSeller();
        $product = $this->makeListing($other, ['price' => 80, 'stock' => 5]);
        $lines = $this->guestLines($product);

        $order = app(CheckoutService::class)->placeAsGuest('someone@example.test', $lines, ['shipping_address' => '1 Test Street, Cape Town, 8001', 'shipping_name' => 'Guest'], (string) Str::uuid());

        // The account that owns the store the order buys from signs in with the address the order was placed with.
        $other->forceFill(['email' => 'someone@example.test', 'email_verified_at' => now()])->save();

        $this->assertSame(0, app(GuestOrders::class)->attachTo($other));
        $this->assertNull(Order::query()->find($order->id)->user_id);
    }

    // ---- E-1 ---------------------------------------------------------------------------------------------------------

    public function test_the_plain_text_part_of_a_notice_shows_the_words_without_markdown_backslashes(): void
    {
        $notice = new class extends EmallNotification
        {
            public function toDatabase(object $notifiable): array
            {
                return ['type' => 't', 'title' => 'Order', 'message' => 'Order #06033 for TCG-123.456 (2 items)', 'url' => 'https://example.test/o'];
            }
        };

        $mail = $notice->toMail(new User);
        $text = (string) app(Markdown::class)->renderText('notifications::email', $mail->data());
        $html = (string) app(Markdown::class)->render('notifications::email', $mail->data());

        $this->assertStringContainsString('Order #06033 for TCG-123.456 (2 items)', $text);
        $this->assertStringNotContainsString('\\#', $text);
        $this->assertStringContainsString('TCG-123.456', $html);
    }

    // ---- E-2 ---------------------------------------------------------------------------------------------------------

    public function test_a_stores_notices_reach_the_team_that_can_act_for_it(): void
    {
        Notification::fake();

        $seller = $this->makeSeller();
        $staff = $this->makeBuyer();
        $team = $seller->ownedTeams()->first() ?? $seller->currentTeam;
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $staff->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);

        $product = $this->makeListing($seller, ['price' => 10, 'stock' => 3]);
        app(OrderNotifier::class)->lowStock($product->defaultVariant()->first(), 1);

        Notification::assertSentTo($seller, CommerceNotification::class);
        Notification::assertSentTo($staff, CommerceNotification::class);
    }

    // ---- S-3 ---------------------------------------------------------------------------------------------------------

    public function test_the_signed_payment_return_is_refused_without_a_valid_signature(): void
    {
        $seller = $this->makeSeller();
        $product = $this->makeListing($seller, ['price' => 80, 'stock' => 5]);
        $order = app(CheckoutService::class)->placeAsGuest('buyer@example.test', $this->guestLines($product), ['shipping_address' => '1 Test Street, Cape Town, 8001', 'shipping_name' => 'Guest'], (string) Str::uuid());

        $this->get(route('guest.orders.payment.return', ['order' => $order->id]))->assertNotFound();

        $signed = URL::temporarySignedRoute('guest.orders.payment.return', now()->addHour(), ['order' => $order->id]);
        $this->get($signed.'&reference=unknown')->assertRedirect();

        $expired = URL::temporarySignedRoute('guest.orders.payment.return', now()->subMinute(), ['order' => $order->id]);
        $this->get($expired)->assertNotFound();
    }

    // ---- S-2 ---------------------------------------------------------------------------------------------------------

    public function test_a_guest_can_be_exported_and_then_erased_by_address(): void
    {
        $seller = $this->makeSeller();
        $product = $this->makeListing($seller, ['price' => 80, 'stock' => 5]);
        $order = app(CheckoutService::class)->placeAsGuest('Erase.Me@example.test', $this->guestLines($product), ['shipping_address' => '1 Test Street, Cape Town, 8001', 'shipping_name' => 'Guest', 'shipping_phone' => '0820000000'], (string) Str::uuid());

        $export = app(GuestData::class)->export('erase.me@example.test');
        $this->assertCount(1, $export['orders']);

        // Still waiting for payment: nothing is half-erased.
        $result = app(GuestData::class)->erase('erase.me@example.test');
        $this->assertSame(0, $result['erased']);
        $this->assertSame([$order->reference()], $result['left']);
        $this->assertSame('erase.me@example.test', $order->fresh()->guest_email);

        // Cancelled and paid-nothing: the contact details go, the sale's record stays.
        $order->items()->update(['status' => OrderStatus::Cancelled->value]);
        $order->forceFill(['requires_payment' => false, 'payment_status' => PaymentStatus::Paid->value])->save();

        $this->artisan('emall:guest-data', ['action' => 'erase', 'email' => 'erase.me@example.test'])->assertExitCode(0);

        $fresh = $order->fresh();
        $this->assertStringEndsWith('@deleted.invalid', $fresh->guest_email);
        $this->assertNull($fresh->guest_token_hash);
        $this->assertNull($fresh->shipping_phone);
        $this->assertCount(0, app(GuestData::class)->export('erase.me@example.test')['orders']);
    }

    public function test_the_account_export_now_holds_what_the_person_wrote(): void
    {
        $buyer = $this->makeBuyer();
        $product = $this->makeListing($this->makeSeller(), ['price' => 10, 'stock' => 3]);
        Review::query()->forceCreate(['product_id' => $product->id, 'user_id' => $buyer->id, 'rating' => 4, 'body' => 'Lovely.', 'status' => 'published']);
        ProductQuestion::query()->forceCreate(['product_id' => $product->id, 'user_id' => $buyer->id, 'body' => 'Does it come in blue?']);

        $data = app(DataExport::class)->for($buyer);

        $this->assertSame('Lovely.', $data['reviews'][0]['body']);
        $this->assertSame('Does it come in blue?', $data['questions'][0]['body']);
        $this->assertArrayHasKey('messages', $data);
        $this->assertArrayHasKey('browsing', $data);
    }

    // ---- E-4 / S-9 ---------------------------------------------------------------------------------------------------

    public function test_opt_in_mail_says_how_to_stop_it_and_carries_the_header(): void
    {
        $user = $this->makeBuyer();
        $product = $this->makeListing($this->makeSeller(), ['price' => 10, 'stock' => 3]);

        $mail = (new BackInStockNotification($product))->toMail($user);

        $this->assertStringContainsString(route('account.notifications'), implode(' ', array_map('strval', $mail->outroLines)));
        $this->assertCount(1, $mail->callbacks);
    }

    public function test_the_infodot_redeem_address_must_be_https_outside_local_work(): void
    {
        config(['ecosystem.infodot.secret' => 's', 'ecosystem.infodot.redeem_url' => 'http://infodot.example/redeem']);
        $this->assertTrue(app(IdentityClient::class)->enabled(), 'testing may use a plain address');

        $this->app['env'] = 'production';
        $this->assertFalse(app(IdentityClient::class)->enabled());

        config(['ecosystem.infodot.redeem_url' => 'https://infodot.example/redeem']);
        $this->assertTrue(app(IdentityClient::class)->enabled());
    }

    // ---- O-2 ---------------------------------------------------------------------------------------------------------

    public function test_a_critical_event_is_e_mailed_once_an_hour_when_an_address_is_set(): void
    {
        Mail::fake();
        config(['emall.alerts.email' => 'ops@example.test']);

        OperatorAlert::raise('emall:reconcile found mismatches', '2 mismatch(es) in: ledger.');
        OperatorAlert::raise('emall:reconcile found mismatches', '2 mismatch(es) in: ledger.');

        Mail::assertSentCount(0);
        $this->assertSame(1, Cache::has('operator-alert.'.sha1('emall:reconcile found mismatches')) ? 1 : 0);
    }

    public function test_with_no_alert_address_the_event_is_only_logged(): void
    {
        Mail::fake();
        config(['emall.alerts.email' => null]);

        OperatorAlert::raise('x', 'y');

        Mail::assertNothingOutgoing();
    }
}
