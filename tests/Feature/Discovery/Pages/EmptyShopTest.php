<?php

namespace Tests\Feature\Discovery\Pages;

use App\Models\User;
use App\Services\Catalogue\CategoryTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCatalogue;
use Tests\TestCase;

/**
 * EA-5 (U-01): an empty shop says Emall is opening and offers selling, help and sign-in; it never sends a visitor round
 * categories, "all products" and search with nothing at the end. A stocked shop is unchanged.
 */
class EmptyShopTest extends TestCase
{
    use BuildsCatalogue;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCatalogue();
    }

    private function stock(): void
    {
        $store = $this->store('Vaal Traders');
        $cat = $this->category('Kitchen');
        $this->listing($store, 'Air Fryer 4L', 1299.00, ['category_id' => $cat->id, 'stock' => 6]);
        $this->reindex();
        CategoryTree::forgetCounts();
    }

    public function test_an_empty_home_says_emall_is_opening_with_sell_help_and_sign_in(): void
    {
        $page = $this->get('/')->assertOk();

        $page->assertSee('<h1 id="hero-h">Emall is opening</h1>', false)
            ->assertSee('there is nothing to buy yet')
            ->assertSee('href="'.route('sell.start').'"', false)
            ->assertSee('href="'.route('help.index').'"', false)
            ->assertSee('Sign in</a> now', false);

        // No path that ends in an empty list: no browse button, no assistant over an empty catalogue.
        $page->assertDontSee('Browse categories')->assertDontSee('id="home-ask"', false);
    }

    public function test_a_signed_in_visitor_is_not_asked_to_sign_in(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create());

        $this->get('/')->assertOk()->assertSee('Emall is opening')->assertDontSee('Sign in</a> now', false);
    }

    public function test_a_stocked_home_is_unchanged(): void
    {
        $this->stock();

        $page = $this->get('/')->assertOk();

        $page->assertSee('<h1 id="hero-h">Shop with the total in sight</h1>', false)->assertSee('Browse categories')->assertSee('id="home-ask"', false);
        $page->assertDontSee('Emall is opening')->assertDontSee('home-next', false);
    }

    public function test_empty_categories_do_not_link_to_an_empty_product_list(): void
    {
        $page = $this->get(route('categories.index'))->assertOk();

        $page->assertSee('No categories with products yet')->assertSee('href="'.route('sell.start').'"', false);
        $page->assertDontSee('See all products');
    }

    public function test_stocked_categories_list_the_tree_without_the_opening_message(): void
    {
        $this->stock();

        $this->get(route('categories.index'))->assertOk()->assertSee('Kitchen')->assertDontSee('No categories with products yet')->assertDontSee('Emall is opening');
    }

    public function test_empty_stores_without_filters_do_not_link_back_to_themselves(): void
    {
        $page = $this->get(route('stores.index'))->assertOk();

        $page->assertSee('No stores are open yet')->assertSee('href="'.route('sell.start').'"', false)->assertDontSee('See all stores');

        // A filtered miss keeps its own advice and the way back to every store.
        $this->get(route('stores.index', ['q' => 'pottery']))->assertOk()->assertSee('No stores match')->assertSee('See all stores')->assertDontSee('No stores are open yet');
    }

    public function test_search_over_an_empty_shop_says_it_is_opening_and_a_stocked_miss_keeps_the_assistant(): void
    {
        $this->get(route('search', ['q' => 'kettle']))->assertOk()
            ->assertSee('Nothing is for sale yet')->assertSee('href="'.route('sell.start').'"', false)->assertDontSee('Describe it to Emall');

        $this->get(route('products.index'))->assertOk()->assertSee('Nothing is for sale yet');

        $this->stock();

        $this->get(route('search', ['q' => 'zzqq-no-such-thing']))->assertOk()
            ->assertSee('Nothing matches that')->assertSee('Describe it to Emall')->assertDontSee('Nothing is for sale yet');
    }
}
