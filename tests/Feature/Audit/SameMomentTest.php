<?php

namespace Tests\Feature\Audit;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\Review;
use App\Models\Store;
use App\Models\User;
use App\Services\Catalogue\ProductVariants;
use App\Services\Community\ReviewVotes;
use App\Services\RefundService;
use App\Services\Stores\StoreOnboarding;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets. The moment itself, with six processes, is tests/fixtures/emall-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_shop_opened_twice_is_one_shop(): void
    {
        $owner = User::factory()->create();
        $first = app(StoreOnboarding::class)->create($owner, ['name' => 'Corner shop']);
        $second = app(StoreOnboarding::class)->create($owner, ['name' => 'Corner shop again']);

        $this->assertTrue($first->is($second));
        $this->assertSame('Corner shop', $second->name);
        $this->assertSame(1, Store::where('owner_id', $owner->id)->count());
    }

    public function test_a_vote_counts_the_votes_in_the_table_and_not_an_old_copy(): void
    {
        $review = Review::factory()->create(['status' => Review::PUBLISHED]);
        $old = Review::findOrFail($review->id);
        [$one, $two] = User::factory()->count(2)->create()->all();

        app(ReviewVotes::class)->toggle($one, $review);
        app(ReviewVotes::class)->toggle($two, $old);
        $this->assertSame(2, $review->fresh()->helpful_count);
    }

    public function test_a_new_person_signing_in_on_two_screens_gets_one_account(): void
    {
        $uuid = (string) Str::uuid();
        $first = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($first->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone else', (string) Str::uuid()), QueryException::class);
    }

    public function test_a_refund_that_was_paid_out_is_not_called_failed_afterwards(): void
    {
        $order = Order::factory()->create();
        $payment = Payment::create(['order_id' => $order->id, 'provider' => 'paystack', 'reference' => 'R1', 'amount_cents' => 5000, 'currency' => 'ZAR', 'status' => 'success']);
        Refund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount_cents' => 5000, 'currency' => 'ZAR', 'status' => RefundStatus::Submitted, 'kind' => 'return', 'reason' => 'Returned', 'provider_refund_id' => '77']);

        app(RefundService::class)->handleRefundEvent('refund.processed', ['id' => '77']);
        app(RefundService::class)->handleRefundEvent('refund.failed', ['id' => '77']);
        $this->assertSame(RefundStatus::Refunded, Refund::firstOrFail()->status);
    }

    public function test_choices_that_differ_by_an_accent_are_two_choices(): void
    {
        $product = Product::factory()->create();
        $variants = app(ProductVariants::class);
        $variants->defineOptions($product, ['Colour' => ['Rose', 'Rosé']]);
        $variants->saveVariant($product, ['Colour' => 'Rose'], ['price' => 10, 'stock' => 1]);
        $variants->saveVariant($product, ['Colour' => 'Rosé'], ['price' => 12, 'stock' => 1]);

        $this->assertSame(2, ProductVariant::where('product_id', $product->id)->whereNotNull('options')->count());
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }

    public function test_the_database_runs_with_the_settings_changes_need(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('The command checks SQLite and MariaDB only.');
        }

        $this->artisan('emall:db-check')->expectsOutputToContain('ok:')->assertSuccessful();
    }
}
