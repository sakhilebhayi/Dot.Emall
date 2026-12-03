<?php

namespace Tests\Feature\Seller;

use App\Models\Product;
use App\Models\StoreCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/**
 * EA-1 F-04: listings are moderated, so a material change to an approved listing (what it is called, what it says, where it
 * is filed, what it looks like) goes back to review. Price and stock edits are routine and do not.
 */
class ListingReReviewTest extends TestCase
{
    use BuildsMarketplace;
    use RefreshDatabase;

    private User $seller;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = $this->makeSeller();
        $this->product = $this->makeListing($this->seller, ['name' => 'Steel kettle', 'description' => 'A 1.7 litre kettle.', 'price' => 200, 'stock' => 10]);
        $this->assertSame('approved', $this->product->status);
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'name' => $this->product->name,
            'description' => $this->product->description,
            'category_id' => $this->product->category_id,
            'price' => '200.00',
            'stock' => 10,
            'stock_was' => 10,
        ], $over);
    }

    public static function materialEdits(): array
    {
        return [
            'name' => [['name' => 'Gold watch']],
            'description' => [['description' => 'Something else entirely.']],
        ];
    }

    #[DataProvider('materialEdits')]
    public function test_a_material_edit_sends_an_approved_listing_back_to_review(array $change): void
    {
        $this->actingAs($this->seller)->patch(route('seller.products.update', $this->product), $this->form($change))
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'back in review'));

        $this->assertSame('pending_approval', $this->product->fresh()->status);
    }

    public function test_a_new_category_sends_it_back_to_review(): void
    {
        $category = StoreCategory::create(['name' => 'Watches', 'slug' => 'watches', 'is_active' => true]);

        $this->actingAs($this->seller)->patch(route('seller.products.update', $this->product), $this->form(['category_id' => $category->id]))->assertSessionHasNoErrors();

        $this->assertSame('pending_approval', $this->product->fresh()->status);
    }

    public function test_price_and_stock_edits_do_not(): void
    {
        $this->actingAs($this->seller)->patch(route('seller.products.update', $this->product), $this->form(['price' => '180.00', 'stock' => 25]))
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Listing updated.');

        $this->assertSame('approved', $this->product->fresh()->status);
    }

    public function test_adding_a_photo_sends_it_back_to_review(): void
    {
        Storage::fake('public');

        $this->actingAs($this->seller)->post(route('seller.products.images.store', $this->product), ['images' => [UploadedFile::fake()->image('new.jpg', 300, 300)]])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'back in review'));

        $this->assertSame('pending_approval', $this->product->fresh()->status);
    }

    public function test_a_listing_already_waiting_or_rejected_keeps_its_state(): void
    {
        $this->product->update(['status' => 'rejected', 'rejected_reason' => 'Blurry photos.']);

        $this->actingAs($this->seller)->patch(route('seller.products.update', $this->product), $this->form(['name' => 'Steel kettle, 1.7 l']))->assertSessionHasNoErrors();

        $this->assertSame('rejected', $this->product->fresh()->status, 'a rejected listing goes back through resubmit, not by editing');
    }

    public function test_the_switch_turns_it_off(): void
    {
        config(['emall.listings.rereview_material_edits' => false]);

        $this->actingAs($this->seller)->patch(route('seller.products.update', $this->product), $this->form(['name' => 'Gold watch']))->assertSessionHasNoErrors();

        $this->assertSame('approved', $this->product->fresh()->status);
    }
}
