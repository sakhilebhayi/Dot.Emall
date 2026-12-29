<?php

/*
 * Six processes work in the same shop at the same moment. Everybody gets an answer they can understand, nothing is sold twice, nothing is paid
 * or given back twice and nothing is lost. The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Models\Address;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\ReturnRequest;
use App\Models\Review;
use App\Models\Store;
use App\Models\User;
use App\Services\Addresses\AddressBook;
use App\Services\Cart\CartManager;
use App\Services\Cart\CartProblem;
use App\Services\Catalogue\Inventory;
use App\Services\CheckoutException;
use App\Services\CheckoutService;
use App\Services\Community\ContentReports;
use App\Services\Community\ProductQuestions;
use App\Services\Community\ReviewVotes;
use App\Services\Discovery\Wishlists;
use App\Services\Operator\OperatorDecisions;
use App\Services\OrderLifecycle;
use App\Services\PaymentService;
use App\Services\Returns\ReturnService;
use App\Services\ReviewService;
use App\Services\Shipping\ShipmentService;
use App\Services\Stores\StoreOnboarding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
app()->isProduction() && exit('never in production');

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $me = User::findOrFail($id['people'][$n] ?? $id['person']);
    $product = isset($id['product']) ? Product::findOrFail($id['product']) : null;
    $order = isset($id['order']) ? Order::findOrFail($id['order']) : null;
    $buy = fn (?string $token = null, ?string $promo = null) => app(CheckoutService::class)->place($me, ['shipping_address' => '1 Test Street, Testville', 'promo_code' => $promo], $token ?? (string) Str::uuid(), '127.0.0.1');
    $pay = fn () => app(PaymentService::class)->recordSuccessfulCharge($id['reference'], $id['cents'], 'ZAR', $id['reference'].'-tx', ['status' => 'success'], $n % 2 ? 'webhook' : 'callback');
    $do = match ($argv[1]) {
        'buy' => fn () => $buy(null, $id['promo'] ?? null),
        'token' => fn () => $buy($id['token']),
        // Two buy both products, two give up a line they had, two type a new stock number.
        'busy' => fn () => match (intdiv($n, 2)) {
            0 => $buy(),
            1 => app(OrderLifecycle::class)->cancelItem(Order::findOrFail($id['orders'][$n - 2])->items()->orderByDesc('id')->first()),
            2 => app(Inventory::class)->setStock(ProductVariant::findOrFail($id['variants'][$n - 4]), $id['seen'] + 1, $id['seen'], null),
        },
        'pay' => $pay,
        'late' => $n % 2 ? $pay : fn () => app(OrderLifecycle::class)->cancelUnpaidOrder($order),
        'cancel' => fn () => app(OrderLifecycle::class)->cancelItem($order->items()->firstOrFail(), $me),
        'ship' => fn () => app(ShipmentService::class)->ship(OrderGroup::where('order_id', $order->id)->firstOrFail(), $me),
        'cart' => fn () => app(CartManager::class)->add($me, ProductVariant::where('product_id', $product->id)->firstOrFail()),
        'return' => fn () => app(ReturnService::class)->request($order->items()->firstOrFail(), $me, 'faulty', 'It arrived broken'),
        'received' => fn () => app(ReturnService::class)->markReceived(ReturnRequest::findOrFail($id['return']), $me, true),
        'vote' => fn () => app(ReviewVotes::class)->toggle($me, Review::findOrFail($id['review'])),
        'review' => fn () => app(ReviewService::class)->submit($me, Product::findOrFail($id['products'][$n % 2]), 4, "It works well for me, person {$n}"),
        'report' => fn () => app(ContentReports::class)->report($me, 'review', $id['review'], 'spam'),
        'ask' => fn () => app(ProductQuestions::class)->ask($me, $product, 'Does it come in blue?'),
        'answer' => fn () => app(ProductQuestions::class)->answer($me, ProductQuestion::findOrFail($id['question']), "Yes, in blue. Answer {$n}"),
        'save' => fn () => app(Wishlists::class)->add($me, $product),
        'address' => fn () => app(AddressBook::class)->setDefault(Address::findOrFail($id['addresses'][$n])),
        'shop' => fn () => app(StoreOnboarding::class)->create($me, ['name' => "My shop {$n}"]),
        'approve' => fn () => app(OperatorDecisions::class)->approveStore(Store::findOrFail($id['shop']), $me),
        'person' => fn () => app(ProvisionUserFromInfoDot::class)(['user' => ['email' => $id['email'], 'email_verified' => true, 'uuid' => $id['uuid'], 'name' => 'New Person']]),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]], 'current_team_uuid' => $id['uuid']]),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $do();
        echo 'fine';
    } catch (ValidationException|AuthorizationException|InvalidArgumentException|CheckoutException|CartProblem $e) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.4);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)], timeout: 60, env: [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null',
        'EMALL_SELLER_REQUIRES_REVIEW' => 'true',
    ]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr(preg_replace('/ in \/.*/s', '', $p->getErrorOutput().$p->getOutput()), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

$people = fn (int $count = 6) => User::factory()->count($count)->sequence(fn (): array => ['email' => 'race-'.Str::uuid().'@example.test'])->create()->modelKeys(); // never an address the data already has
$cart = function (array $who, array $products): void {
    foreach ($who as $n => $person) {
        foreach ($n % 2 ? array_reverse($products) : $products as $product) {
            CartItem::withoutGlobalScopes()->create(['user_id' => $person, 'product_id' => $product->id, 'variant_id' => ProductVariant::where('product_id', $product->id)->value('id'), 'quantity' => 1]);
        }
    }
};
$order = function (int $buyer, array $products) use ($cart): Order {
    $cart([$buyer], $products);

    return app(CheckoutService::class)->place(User::findOrFail($buyer), ['shipping_address' => '1 Test Street'], (string) Str::uuid());
};
$unpaid = function (Order $order): array {
    $order->forceFill(['requires_payment' => true])->save();
    $cents = $order->refresh()->totalCents();
    $payment = Payment::create(['order_id' => $order->id, 'provider' => 'paystack', 'reference' => 'RACE-'.$order->id, 'amount_cents' => $cents, 'currency' => 'ZAR', 'status' => PaymentAttemptStatus::Pending, 'authorization_url' => 'https://checkout.paystack.com/x']);

    return ['order' => $order->id, 'reference' => $payment->reference, 'cents' => $cents];
};
$stock = fn (Product $product): int => (int) DB::table('product_variants')->where('product_id', $product->id)->sum('stock');

for ($round = 1; $round <= 2; $round++) {
    $seller = User::factory()->create(['email' => 'race-'.Str::uuid().'@example.test']);
    $shop = Store::factory()->create(['owner_id' => $seller->id]);
    $listing = fn (int $stock): Product => Product::factory()->create(['store_id' => $shop->id, 'stock' => $stock, 'price' => '50.00']);
    [$one, $two] = [$listing(100), $listing(100)];
    $buyer = $people(1)[0];

    $last = $listing(1);
    $cart($six = $people(), [$last]);
    $said = six('buy', ['people' => $six]);
    $sold = DB::table('order_items')->where('product_id', $last->id)->count();
    $say('six buyers of the last one', $round, $sold === 1 && $stock($last) === 0, $said, "{$sold} sold, {$stock($last)} left", ['fine' => 1, 'refused' => 5]);

    $six = $people();
    $orders = [$order($six[2], [$one, $two])->id, $order($six[3], [$two, $one])->id];
    $cart(array_slice($six, 0, 2), [$one, $two]);
    $before = $stock($one) + $stock($two);
    $said = six('busy', ['people' => $six, 'orders' => $orders, 'variants' => ProductVariant::whereIn('product_id', [$one->id, $two->id])->orderBy('id')->pluck('id')->all(), 'seen' => 98]);
    $change = $stock($one) + $stock($two) - $before;
    $shown = (int) $one->fresh()->stock + (int) $two->fresh()->stock;
    $moves = (int) DB::table('stock_movements')->whereIn('product_id', [$one->id, $two->id])->sum('delta');
    $say('two buy, two cancel and two correct the stock', $round, $change === 0 && $shown === $before && $moves === $before - 200, $said, "stock changed by {$change}, the listing agrees: ".($shown === $before ? 'yes' : 'no'));

    $cart([$buyer], [$one]);
    $said = six('token', ['person' => $buyer, 'token' => (string) Str::uuid()]);
    $found = DB::table('orders')->where('user_id', $buyer)->count();
    $say('one checkout pressed six times', $round, $found === 1, $said, "{$found} order");

    $promo = PromoCode::factory()->create(['store_id' => $shop->id, 'max_uses' => 1]);
    $cart($six = $people(), [$one]);
    $said = six('buy', ['people' => $six, 'promo' => $promo->code]);
    $found = [DB::table('orders')->where('promo_code_id', $promo->id)->count(), (int) $promo->fresh()->used_count];
    $say('six buyers with a code that has one use left', $round, $found === [1, 1], $said, "used {$found[0]} time, counted {$found[1]}", ['fine' => 1, 'refused' => 5]);

    $ids = $unpaid($order($buyer, [$one]));
    $said = six('pay', $ids + ['person' => $buyer]);
    $found = [DB::table('payment_events')->where('reference', $ids['reference'])->where('outcome', 'applied')->count(), DB::table('ledger_entries')->where('order_id', $ids['order'])->count()];
    $say('one payment reported six times', $round, $found === [1, 1] && Order::find($ids['order'])->payment_status === PaymentStatus::Paid, $said, "applied {$found[0]} time, {$found[1]} line in the books");

    $before = $stock($one);
    $ids = $unpaid($order($buyer, [$one]));
    $said = six('late', $ids + ['person' => $buyer]);
    $late = Order::find($ids['order']);
    $owed = (int) DB::table('refunds')->where('order_id', $late->id)->sum('amount_cents');
    $gone = $late->status === OrderStatus::Cancelled;
    $say('a payment arrives while the order expires', $round, $gone ? $stock($one) === $before && $owed === $ids['cents'] : $stock($one) === $before - 1 && $owed === 0 && $late->payment_status === PaymentStatus::Paid, $said, ($gone ? 'expired' : 'paid').", {$owed} cents to give back");

    $before = $stock($one);
    $mine = $order($buyer, [$one]);
    $said = six('cancel', ['person' => $buyer, 'order' => $mine->id]);
    $found = DB::table('stock_movements')->where('order_id', $mine->id)->where('reason', 'cancellation')->count();
    $say('one line cancelled six times', $round, $found === 1 && $stock($one) === $before, $said, "put back {$found} time");

    $mine = $order($buyer, [$one]);
    $said = six('ship', ['person' => $seller->id, 'order' => $mine->id]);
    $found = DB::table('shipments')->where('order_id', $mine->id)->count();
    $say('one parcel sent six times', $round, $found === 1, $said, "{$found} shipment", ['fine' => 1, 'refused' => 5]);

    $said = six('cart', ['person' => $buyer, 'product' => $two->id]);
    $found = CartItem::withoutGlobalScopes()->where('user_id', $buyer)->pluck('quantity')->map(fn ($q) => (int) $q)->all();
    $say('one person adds the same thing six times', $round, $found === [6], $said, count($found).' line of '.array_sum($found));

    app(OrderLifecycle::class)->advanceItem($mine->items()->firstOrFail(), OrderStatus::Delivered, null, null, 'system');
    $said = six('return', ['person' => $buyer, 'order' => $mine->id]);
    $found = DB::table('return_requests')->where('order_id', $mine->id)->count();
    $say('one return asked for six times', $round, $found === 1, $said, "{$found} return", ['fine' => 1, 'refused' => 5]);

    $before = $stock($one);
    $return = ReturnRequest::where('order_id', $mine->id)->firstOrFail();
    app(ReturnService::class)->approve($return, $seller);
    $said = six('received', ['person' => $seller->id, 'return' => $return->id]);
    $found = $stock($one) - $before;
    $say('one return received six times', $round, $found === 1, $said, "{$found} put back", ['fine' => 1, 'refused' => 5]);

    [$left, $right] = [$listing(5), $listing(5)];
    $said = six('review', ['people' => $people(), 'products' => [$left->id, $right->id]]);
    $found = [(int) $left->fresh()->rating_count, (int) $right->fresh()->rating_count, (int) DB::table('store_rating_aggregates')->where('store_id', $shop->id)->value('review_count')];
    $say('six reviews in one shop', $round, $found === [3, 3, 6], $said, "{$found[0]} and {$found[1]} on the listings, {$found[2]} for the shop");

    $review = Review::where('product_id', $left->id)->orderBy('id')->firstOrFail()->id;
    $said = six('vote', ['people' => $people(), 'review' => $review]);
    $found = (int) Review::find($review)->helpful_count;
    $say('six people find one review helpful', $round, $found === 6, $said, "counted {$found}");

    $said = six('report', ['person' => $buyer, 'review' => $review]);
    $found = DB::table('content_reports')->where('reportable_type', 'review')->where('reportable_id', $review)->count();
    $say('one person reports a review six times', $round, $found === 1, $said, "{$found} report", ['fine' => 1, 'refused' => 5]);

    $said = six('ask', ['person' => $buyer, 'product' => $one->id]);
    $question = DB::table('product_questions')->where('product_id', $one->id)->get();
    $say('one question sent six times', $round, $question->count() === 1, $said, $question->count().' question', ['fine' => 1, 'refused' => 5]);

    $said = six('answer', ['person' => $seller->id, 'question' => $question->first()->id]);
    $found = (int) ProductQuestion::find($question->first()->id)->answers_count;
    $say('six answers to one question', $round, $found === 6, $said, "counted {$found}");

    $said = six('save', ['person' => $buyer, 'product' => $two->id]);
    $found = [DB::table('wishlists')->where('user_id', $buyer)->count(), DB::table('wishlist_items')->where('product_id', $two->id)->count()];
    $say('the first thing saved, on six screens', $round, $found === [1, 1], $said, "{$found[0]} list, {$found[1]} thing on it");

    $addresses = Address::factory()->count(6)->create(['user_id' => $buyer])->modelKeys();
    $said = six('address', ['person' => $buyer, 'addresses' => $addresses]);
    $found = DB::table('addresses')->where('user_id', $buyer)->where('is_default_shipping', true)->count();
    $say('six addresses made the usual one', $round, $found === 1, $said, "{$found} usual address");

    $said = six('shop', ['person' => $buyer]);
    $found = DB::table('stores')->where('owner_id', $buyer)->count();
    $say('one person opens a shop six times', $round, $found === 1, $said, "{$found} shop");

    $new = DB::table('stores')->where('owner_id', $buyer)->min('id');
    DB::table('stores')->where('id', $new)->update(['status' => 'pending_review']);
    $operators = $people();
    User::whereKey($operators)->update(['is_platform_operator' => true]);
    $said = six('approve', ['people' => $operators, 'shop' => $new]);
    $found = DB::table('operator_audit_log')->where('action', 'store.approve')->where('subject_id', $new)->count();
    $say('one shop approved by six', $round, $found === 1, $said, "written down {$found} time", ['fine' => 1, 'refused' => 5]);

    $email = Str::lower(Str::random(10)).'@example.test';
    $said = six('person', ['person' => $buyer, 'email' => $email, 'uuid' => (string) Str::uuid()]);
    $found = DB::table('users')->where('email', $email)->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account");

    $uuid = (string) Str::uuid();
    $said = six('company', ['people' => $people(), 'uuid' => $uuid]);
    $team = DB::table('teams')->where('infodot_team_uuid', $uuid)->pluck('id');
    $found = DB::table('team_user')->whereIn('team_id', $team)->count();
    $say('six people of a new company sign in', $round, $team->count() === 1 && $found >= 5, $said, $team->count()." company, {$found} members");
}
exit($bad === 0 ? 0 : 1);
