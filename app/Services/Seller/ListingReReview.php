<?php

namespace App\Services\Seller;

use App\Models\Product;

/**
 * EA-1 F-04: listings are moderated (every new listing starts pending_approval), so an approved listing whose name,
 * description, category or photos change goes back to review: otherwise a listing could be approved as one thing and
 * then become another. Price and stock edits are routine and never call this. A listing that is already waiting or
 * rejected keeps its state (a rejected one goes back through resubmit).
 */
class ListingReReview
{
    /** Material fields on the products row. */
    public const MATERIAL = ['name', 'description', 'category_id'];

    public static function enabled(): bool
    {
        return (bool) config('emall.listings.rereview_material_edits', true);
    }

    /** Call inside the edit's own transaction, on the locked row. True when the listing was sent back to review. */
    public function afterMaterialEdit(Product $product): bool
    {
        if (! self::enabled() || $product->status !== 'approved') {
            return false;
        }

        $product->forceFill(['status' => 'pending_approval', 'rejected_reason' => null])->save();

        return true;
    }

    public static function message(): string
    {
        return 'Its name, description, category or photos changed, so it is back in review and hidden from the shop until it is approved.';
    }
}
