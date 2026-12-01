<?php

namespace App\Support;

use App\Models\Product;
use Throwable;

/**
 * Whether the shop has anything a visitor can buy (EA-5, U-01). An empty catalogue changes what the front pages offer: instead of
 * sending a visitor round categories, "all products" and search with nothing at the end, they say Emall is opening and point at
 * selling, help and sign-in. Asked once per request.
 */
final class Catalogue
{
    private const KEY = 'emall.catalogue.open';

    /** True when at least one product is browsable (active, approved, in an active store). A database that cannot be read counts as open, so an outage never shows the opening message. */
    public static function isOpen(): bool
    {
        $attributes = request()->attributes;

        if (! $attributes->has(self::KEY)) {
            try {
                $open = Product::query()->browsable()->exists();
            } catch (Throwable $e) {
                report($e);
                $open = true;
            }
            $attributes->set(self::KEY, $open);
        }

        return (bool) $attributes->get(self::KEY);
    }
}
