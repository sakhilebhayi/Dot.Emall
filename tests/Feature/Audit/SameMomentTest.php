<?php

namespace Tests\Feature\Audit;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Models\Store;
use App\Models\User;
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

    public function test_a_new_person_signing_in_on_two_screens_gets_one_account(): void
    {
        $uuid = (string) Str::uuid();
        $first = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($first->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone else', (string) Str::uuid()), QueryException::class);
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
}
