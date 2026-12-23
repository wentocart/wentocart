<?php

namespace App\Domain\Customer;

use App\Support\Hooks\HookManager;

/**
 * Tells extensions about wishlist changes (action.wishlist.add / action.wishlist.remove).
 * Wishlist rows are written from several APIs, so each write calls this after it succeeds.
 */
final class WishlistEvents
{
    public static function added(int $customerId, int $productId): void
    {
        HookManager::fire('action.wishlist.add', ['customer_id' => $customerId, 'product_id' => $productId]);
    }

    /** $productId null means the whole wishlist was cleared. */
    public static function removed(int $customerId, ?int $productId): void
    {
        HookManager::fire('action.wishlist.remove', ['customer_id' => $customerId, 'product_id' => $productId]);
    }
}
