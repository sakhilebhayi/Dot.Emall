<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\PaymentStatus;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\Address;
use App\Models\Order;
use App\Models\Team;
use App\Models\User;
use App\Services\Cart\CartManager;
use App\Services\Community\StoreMembers;
use App\Sso\EmallProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSellerDesk;
use Tests\Concerns\BuildsShopFlows;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Emall follow InfoDot at sign-in and while they work
 * on the seller desk, and InfoDot's changes arrive as events that make this app ask InfoDot again. Joining and leaving
 * both go through the sync the older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its
 * owner never is. The shop, the cart, checkout, paying, Paystack's callback and webhook and a buyer's own pages never
 * follow, whoever is signed in, and nothing about an order, a payment, a refund, stock or the ledger changes when
 * someone leaves a company. With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use BuildsPayments;
    use BuildsSellerDesk;
    use BuildsShopFlows;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** Everything that holds money, stock, an order or a listing, and what a shopper owns. */
    private const BOOKS = [
        'stores', 'products', 'product_variants', 'stock_movements', 'promo_codes', 'shipping_methods',
        'orders', 'order_groups', 'order_items', 'order_status_histories', 'payments', 'payment_events', 'refunds',
        'ledger_entries', 'shipments', 'shipment_items', 'return_requests', 'seller_order_notes', 'review_responses',
        'cart_items', 'addresses', 'wishlists', 'wishlist_items', 'reviews',
    ];

    private FakeHub $hub;

    /** A seller (their own store) whose account is linked to InfoDot. */
    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check and the shell's platform switcher are not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'emall',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'emall',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot (the shell's platform switcher) gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = $this->makeSeller(['name' => 'Connect Test Trading Post']);
        $this->user->forceFill(['infodot_user_uuid' => self::PERSON])->save();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'emall',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** The Paystack fixtures swap the HTTP client for their own; InfoDot's stand-in is put back on the new one. */
    private function paystackAnswers(array $routes): void
    {
        $this->fakeHttp($routes);
        $this->hub->install();
    }

    /** The person opens the seller desk. */
    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('seller.dashboard'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor', ?User $owner = null, ?User $member = null): Team
    {
        $team = Team::forceCreate(['user_id' => ($owner ?? User::factory()->withPersonalTeam()->create())->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach(($member ?? $this->user)->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team, ?User $user = null): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', ($user ?? $this->user)->id)->value('role');
    }

    /**
     * The books as they stand, one hash per table. Rows are put in order here, by their own content: not every table
     * has an id column, and nothing here depends on the database's own order.
     *
     * @return array<string, string>
     */
    private function books(): array
    {
        $state = [];

        foreach (self::BOOKS as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$table] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'emall']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        // MariaDB writes names between backticks.
        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from ["`]team_user["`]/i', $sql) === 1));
    }

    /** The notification bell's snapshot on a page, as the browser holds it. */
    private function bell(TestResponse $page): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === 'notification-bell') {
                return $decoded;
            }
        }

        $this->fail('the notification bell is not on the page');
    }

    /** A real Livewire update request (the test harness skips persistent middleware): the bell is opened. */
    private function openBell(string $snapshot): TestResponse
    {
        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'load', 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_emall_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('emall', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
        // The package's own default stands: the one route that reports the business chosen here is Jetstream's company switch.
        $this->assertSame(['current-team.update'], (array) config('dotconnect.business_choice.routes', []));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);

        app(EmallProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // What the sign-in always did is still done.
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = $this->makeSeller();

        $this->actingAs($local)->get(route('seller.dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('seller.dashboard'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- where it sits -----------------------------------------------------------------------------

    public function test_the_follow_sits_on_the_seller_desk_only_and_ahead_of_the_company_check(): void
    {
        $router = app('router');

        // Not in the web group, and not global: the shop, the cart, checkout and Livewire's endpoints are in that group.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddleware());

        $desk = 0;

        foreach ($router->getRoutes() as $route) {
            $stack = $router->gatherRouteMiddleware($route);
            $name = (string) $route->getName();
            $isDesk = Str::is(FollowBusinessContext::DESK, $name);

            // Every seller desk route carries the follow, and no other route in the application does.
            $this->assertSame($isDesk, in_array(FollowBusinessContext::class, $stack, true), $route->uri().' ('.$name.')');

            if ($isDesk) {
                $desk++;
                $this->assertContains(EnsureCompanyEntitled::class, $stack, $name);
                $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $name);
                $this->assertTrue(str_starts_with($route->uri(), 'sell'), $route->uri());
            }
        }

        $this->assertGreaterThan(50, $desk);

        // Livewire runs only the persistent middleware the page's own route carries, in that route's order.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(FollowBusinessContext::class, $persistent);
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
    }

    public function test_the_shop_the_cart_checkout_payment_and_a_buyers_own_pages_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);

        $names = [
            'home', 'search', 'products.index', 'products.show', 'products.cart', 'categories.show', 'stores.show', 'stores.message', 'sell.start',
            'cart.index', 'cart.store', 'cart.update', 'cart.destroy', 'cart.promo', 'cart.checkout', 'cart.wishlist',
            'checkout.show', 'checkout.delivery', 'checkout.place',
            'orders.index', 'orders.show', 'orders.pay', 'orders.payment.callback', 'orders.payment.check', 'orders.returns.store', 'order-items.cancel',
            'webhooks.paystack', 'guest.orders.access', 'guest.orders.show', 'guest.orders.pay', 'guest.orders.payment.callback',
            'dashboard', 'account.home', 'account.addresses', 'account.returns', 'account.privacy', 'wishlist.index', 'reviews.store', 'reviews.reply',
            'profile.show', 'teams.show', 'current-team.update', 'terms.show', 'policy.show',
            'operator.home', 'operator.payments.index', 'operator.refunds.retry',
            'login', 'logout', 'sign-in', 'ecosystem.auth', 'health', 'csp.report', 'cookies', 'dotconnect.events', ...$livewire,
        ];

        foreach ($names as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }
    }

    public function test_even_if_it_were_put_on_a_buyers_route_it_would_do_nothing_there(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $this->actingAs($this->user->fresh());

        $keys = $this->connectCacheKeys(function (): void {
            foreach (['cart.checkout' => 'POST', 'orders.payment.callback' => 'GET', 'checkout.place' => 'POST', 'dashboard' => 'GET'] as $name => $method) {
                $route = app('router')->getRoutes()->getByName($name);
                $request = Request::create('/'.str_replace(['{order}'], ['1'], $route->uri()), $method);
                $request->setLaravelSession(app('session.store'));
                $request->setRouteResolver(fn () => $route);

                $response = app(FollowBusinessContext::class)->handle($request, fn () => response('carried on'));

                $this->assertSame('carried on', $response->getContent(), $name);
            }
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
    }

    // ---- following InfoDot on the seller desk ----------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_emall_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'admin', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        // The desk still opens: the person's store is their own, whatever company they were in.
        $this->open()->assertOk()->assertSee('Connect Test Trading Post');

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertAuthenticated('web');
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        // The sync is the only thing asked to change a membership, and it is asked once for one answer.
        $calls = 0;
        $sync = app(SyncTeamsFromInfoDot::class);
        $this->app->bind(SyncTeamsFromInfoDot::class, function () use (&$calls, $sync) {
            return new class($calls, $sync) extends SyncTeamsFromInfoDot
            {
                public function __construct(private int &$calls, private SyncTeamsFromInfoDot $real) {}

                public function __invoke(User $user, array $identity, bool $followActive = true): void
                {
                    $this->calls++;
                    ($this->real)($user, $identity, $followActive);
                }
            };
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertSame(1, $calls);
        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame([['team_id' => $team->id, 'user_id' => $this->user->id]], $refusals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_gets_the_least_this_app_has(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('editor', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Two reads and no write: the person's "unreachable" mark, the package's copy of the answer, the fingerprint applied last.
        $this->assertCount(3, $keys);
        $this->assertContains(FollowBusinessContext::unreachableKey($this->user), $keys);
        $this->assertContains('dotconnect:applied:'.$this->user->id, $keys);
    }

    public function test_the_follow_never_touches_what_the_older_sign_in_remembered_about_the_personal_workspace(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: false, personal: true)]);

        // A refused personal workspace is the company check's word at the older sign-in. Following InfoDot on the desk
        // must never set it: it would close a shopper's own pages, checkout included.
        $this->open()->assertOk()->assertSessionMissing(EnsureCompanyEntitled::PERSONAL);
        $this->withSession([EnsureCompanyEntitled::PERSONAL => true])->actingAs($this->user->fresh())->get(route('seller.orders.index'))->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
        $this->assertAuthenticated('web');
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out_of_the_seller_desk_and_nothing_is_changed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $listing = $this->makeListing($this->user, ['name' => 'Suspension Test Enamel Mug', 'price' => 90, 'stock' => 4]);
        $this->infodotSays([], null, 'suspended');
        $books = $this->books();

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');

        // An action is stopped before it runs: the listing is as it was. (A new browser session: the guard this test
        // process holds still remembers the sign-out above.)
        Auth::forgetGuards();
        $this->actingAs($this->user->fresh(), 'web')->patch(route('seller.products.toggle-active', $listing))->assertRedirect(route('login'));
        $this->assertSame($books, $this->books());
    }

    public function test_a_suspended_person_working_through_livewire_on_the_desk_is_told_they_are_signed_out(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')]);
        $bell = $this->bell($this->open()->assertOk());

        $this->infodotSays([], null, 'unverified');
        $this->travel(61)->seconds();
        $response = $this->actingAs($this->user->fresh())->openBell($bell);

        $response->assertUnauthorized();
        $this->assertArrayNotHasKey('components', (array) $response->json());
        $this->assertGuest('web');
    }

    public function test_a_livewire_update_from_a_desk_page_follows_and_one_from_a_shop_or_account_page_does_not(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        config(['dotconnect.enabled' => false]);
        $desk = $this->bell($this->open()->assertOk());
        $shop = $this->bell($this->actingAs($this->user->fresh())->get(route('home'))->assertOk());
        $account = $this->bell($this->actingAs($this->user->fresh())->get(route('account.home'))->assertOk());
        config(['dotconnect.enabled' => true]);
        $this->infodotSays([]); // a followed request would remove the person

        $keys = $this->connectCacheKeys(function () use ($shop, $account): void {
            $this->actingAs($this->user->fresh())->openBell($shop)->assertOk();
            $this->actingAs($this->user->fresh())->openBell($account)->assertOk();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        $this->actingAs($this->user->fresh())->openBell($desk)->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $token = $this->user->createToken('reader', ['read'])->plainTextToken;

        $this->withToken($token)->get(route('seller.dashboard'));

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_return_photo_is_served_without_following(): void
    {
        $this->assertSame(['seller.returns.photo'], FollowBusinessContext::PICTURES);

        $team = $this->memberOf(self::ACME, 'Acme');
        $this->withDelivery($this->user, ['price' => 60]);
        $listing = $this->makeListing($this->user, ['name' => 'Return Photo Test Kettle', 'price' => 100, 'stock' => 10]);
        [$order, , $line, $buyer] = $this->paidParcel($listing);
        $this->hub->install();
        $this->shipAndDeliver($order);
        $return = $this->returnFor($line, $buyer);
        $this->infodotSays([]); // a followed request would remove the person

        $keys = $this->connectCacheKeys(function () use ($return): void {
            // No photo was attached: the controller answers from the database (its own 404), and another seller's return is not found either.
            $this->actingAs($this->user->fresh())->get(route('seller.returns.photo', [$return, 0]))->assertNotFound();
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // The page the pictures are on does follow.
        $this->actingAs($this->user->fresh())->get(route('seller.returns.show', $return))->assertOk();
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    // ---- the shop, the cart, checkout and payment ------------------------------------------------

    public function test_the_shop_the_cart_checkout_and_payment_do_no_connect_work_even_for_a_signed_in_person_linked_to_infodot(): void
    {
        // The shopper is a member of a company InfoDot no longer lists AND is suspended there: a followed request would
        // remove them or sign them out. InfoDot is also asked nothing, so it could be down for all the shop cares.
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $shopper = $this->user;
        $shopper->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $shopper->id.'|'.$shopper->remember_token.'|'.$shopper->password;

        [$seller, $product] = $this->shippingSeller(['name' => 'Shop Sweep Homeware'], ['name' => 'Shop Sweep Test Kettle', 'price' => 200, 'stock' => 10]);
        $saved = Address::create(['user_id' => $shopper->id, 'is_default_shipping' => true] + $this->address());
        $this->enablePaystack();
        $this->paystackAnswers(['api.paystack.co/transaction/initialize' => $this->initializeResponse()]);

        $keys = $this->connectCacheKeys(function () use ($shopper, $product, $seller, $saved, $recaller): void {
            // A browser that only carries a "remember me" cookie from this site, on the public shop.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('home'))->assertOk();
            $this->flushSession();

            $this->actingAs($shopper->fresh());
            $this->get(route('home'))->assertOk();
            $this->get(route('products.index'))->assertOk();
            $this->get(route('products.show', $product))->assertOk();
            $this->get(route('stores.show', $seller->store))->assertOk();
            $this->get(route('search', ['q' => 'kettle']))->assertOk();
            $this->get(route('search.suggest', ['q' => 'ke']))->assertOk();

            // The cart and checkout.
            $this->post(route('products.cart', $product), ['quantity' => 1])->assertRedirect();
            $this->assertSame(1, app(CartManager::class)->count($shopper->fresh()));
            $this->get(route('cart.index'))->assertOk();
            $this->get(route('checkout.show'))->assertOk();
            $this->post(route('checkout.delivery'), ['address_id' => $saved->id])->assertRedirect();
            $this->post(route('checkout.place'), ['checkout_token' => (string) Str::uuid(), 'expected_total_cents' => $this->quoteCents($shopper->fresh()), 'address_id' => $saved->id, 'terms' => '1'])
                ->assertRedirect('https://checkout.paystack.com/test-access-code');
        });

        $order = Order::where('user_id', $shopper->id)->firstOrFail();
        $payment = $order->payments()->latest('id')->firstOrFail();

        $keys = array_merge($keys, $this->connectCacheKeys(function () use ($shopper, $order, $payment): void {
            $this->actingAs($shopper->fresh());
            // The buyer's own pages.
            $this->get(route('dashboard'))->assertOk();
            $this->get(route('account.home'))->assertOk();
            $this->get(route('orders.index'))->assertOk();
            $this->get(route('orders.show', $order))->assertOk();
            $this->get(route('account.addresses'))->assertOk();
            $this->get(route('profile.show'))->assertOk();

            // Paystack sends the buyer back, and the charge is confirmed.
            $this->paystackAnswers(['api.paystack.co/transaction/verify/*' => $this->verifyResponse($payment->reference, $payment->amount_cents)]);
            $this->get(route('orders.payment.callback', $order).'?reference='.$payment->reference)->assertRedirect(route('orders.show', $order));
            $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);

            // Paystack's own server says the same thing (no session at all), and again.
            $this->postWebhook($this->chargeSuccessPayload($payment->fresh()))->assertOk();
            $this->postWebhook($this->chargeSuccessPayload($payment->fresh()))->assertOk();
            $this->get(route('orders.receipt', $order))->assertOk();
        }));

        $this->assertSame([], $keys, 'no Dot Connect cache read or write');
        $this->assertSame([], $this->hub->requests, 'InfoDot was never asked');
        $this->assertAuthenticated('web');
        $this->assertTrue($shopper->fresh()->belongsToTeam($team));
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_a_guest_checkout_and_the_guest_order_pages_do_no_connect_work(): void
    {
        [, $product] = $this->shippingSeller([], ['name' => 'Guest Sweep Test Kettle', 'price' => 200, 'stock' => 10]);
        $this->enablePaystack();
        $this->paystackAnswers(['api.paystack.co/transaction/initialize' => $this->initializeResponse()]);

        $keys = $this->connectCacheKeys(function () use ($product): void {
            $this->addToCart(null, $product, 1);
            $this->get(route('cart.index'))->assertOk();
            $this->post(route('checkout.delivery'), ['email' => 'guest.shopper@example.test', 'address_id' => 'new', 'address' => $this->address()])->assertRedirect();
            $this->get(route('checkout.show'))->assertOk();
            $this->post(route('checkout.place'), $this->payForm($this->quoteCents(null)))->assertRedirect('https://checkout.paystack.com/test-access-code');
            $this->get(route('help.order-link'))->assertOk();
        });

        $this->assertSame(1, Order::whereNull('user_id')->count());
        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
    }

    // ---- what leaving a seller company does, and does not, change ---------------------------------

    public function test_a_colleague_removed_in_infodot_no_longer_speaks_for_the_store_and_the_books_are_untouched(): void
    {
        // The seller's company, with a colleague in it who can speak for the store, and a paid parcel waiting to be sent.
        $this->withDelivery($this->user, ['price' => 60]);
        $listing = $this->makeListing($this->user, ['name' => 'Colleague Test Kettle', 'price' => 100, 'stock' => 10]);
        $colleague = $this->makeBuyer();
        $colleague->forceFill(['infodot_user_uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'])->save();
        $company = $this->memberOf(self::ACME, 'Acme', 'editor', owner: $this->user, member: $colleague);
        $this->user->store->update(['team_id' => $company->id]);
        [$order, $group] = $this->paidParcel($listing);
        $this->hub->install();
        $members = app(StoreMembers::class);
        $this->assertTrue($members->canSpeakFor($colleague, $this->user->store));
        $this->assertCount(2, $members->people($this->user->store));

        // The colleague is also a shopper with a cart, an address and an order of their own, from another store.
        [, $other] = $this->shippingSeller([], ['name' => 'Colleague Own Shopping Lamp', 'price' => 150, 'stock' => 5]);
        Address::create(['user_id' => $colleague->id, 'is_default_shipping' => true] + $this->address());
        $own = $this->placeOrder($colleague, [[$other, 1]]);
        $this->addToCart($colleague, $other, 2);
        $books = $this->books();

        $this->infodotSays([], person: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc');
        $removals = $this->membershipRemovals(function (): void {
            $this->deliverEvent('member.removed', self::ACME, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc')->assertOk()->assertExactJson(['status' => 'accepted']);
        });
        $this->flushHeaders();

        // Exactly the membership went, and with it the right to speak for the store and its notices.
        $this->assertCount(1, $removals);
        $this->assertFalse($colleague->fresh()->belongsToTeam($company));
        $this->assertFalse($members->canSpeakFor($colleague->fresh(), $this->user->store));
        $this->assertSame([$this->user->id], $members->people($this->user->store)->pluck('id')->all());

        // Orders, parcels, payments, refunds, stock, the ledger, listings, the store and its link to the company, and
        // everything the colleague owns as a shopper are exactly as they were.
        $this->assertSame($books, $this->books());
        $this->assertSame($company->id, $this->user->store->fresh()->team_id);
        $this->assertSame($colleague->id, $own->fresh()->user_id);
        $this->assertSame(2, app(CartManager::class)->count($colleague->fresh()));
        $this->actingAs($colleague->fresh())->get(route('orders.show', $own))->assertOk();
        $this->actingAs($colleague->fresh())->get(route('cart.index'))->assertOk()->assertSee('Colleague Own Shopping Lamp');

        // The seller carries on with the parcel as before.
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')]);
        $this->actingAs($this->user->fresh())->get(route('seller.orders.show', $group))->assertOk()->assertSee($order->reference());
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_a_seller_who_leaves_a_company_keeps_the_store_its_orders_and_their_own_shopping(): void
    {
        // The seller belongs to someone else's company and has linked the store to it.
        $company = $this->memberOf(self::ACME, 'Acme');
        $this->user->store->update(['team_id' => $company->id]);
        $this->withDelivery($this->user, ['price' => 60]);
        $listing = $this->makeListing($this->user, ['name' => 'Leaver Test Kettle', 'price' => 100, 'stock' => 10]);
        [$order, $group] = $this->paidParcel($listing);
        // ...and shops too.
        [, $other] = $this->shippingSeller([], ['name' => 'Leaver Own Shopping Lamp', 'price' => 150, 'stock' => 5]);
        $own = $this->placeOrder($this->user->fresh(), [[$other, 1]]);
        $this->addToCart($this->user->fresh(), $other, 1);
        $this->hub->install();
        $books = $this->books();

        $this->infodotSays([]);
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($company));
        $this->assertSame($books, $this->books());
        // Nothing here unlinks a store from a company when its owner leaves it; that is as it was before this change.
        $this->assertSame($company->id, $this->user->store->fresh()->team_id);
        $this->actingAs($this->user->fresh())->get(route('seller.orders.show', $group))->assertOk()->assertSee($order->reference());
        $this->actingAs($this->user->fresh())->get(route('seller.ledger'))->assertOk();
        $this->actingAs($this->user->fresh())->get(route('orders.show', $own))->assertOk();
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(EmallProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(EmallProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(EmallProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    public function test_a_shopper_in_no_company_signs_in_and_nothing_of_theirs_is_changed(): void
    {
        $shopper = $this->makeBuyer();
        $shopper->forceFill(['infodot_user_uuid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'])->save();
        [, $product] = $this->shippingSeller([], ['name' => 'Sign In Sweep Kettle', 'price' => 200, 'stock' => 10]);
        Address::create(['user_id' => $shopper->id, 'is_default_shipping' => true] + $this->address());
        $this->placeOrder($shopper->fresh(), [[$product, 1]]);
        $this->addToCart($shopper, $product, 2);
        $this->hub->install();
        $this->infodotSays([], person: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
        $books = $this->books();
        $workspace = $shopper->fresh()->current_team_id;

        app(EmallProvisioner::class)->afterSignIn($shopper->fresh(), ['sub' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']);

        $this->assertSame($books, $this->books());
        $this->assertSame($workspace, $shopper->fresh()->current_team_id);
        $this->assertSame(0, $shopper->fresh()->teams()->count());
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_event_about_a_suspended_person_changes_nothing_and_ends_no_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliverEvent('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'emall']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->store->update(['team_id' => $team->id]);
        $this->makeListing($this->user, ['name' => 'Closed Company Test Kettle', 'price' => 100, 'stock' => 10]);
        $books = $this->books();

        $this->deliverEvent('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliverEvent('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliverEvent('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($books, $this->books());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'emall', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
