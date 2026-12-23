<?php

namespace App\Domain\Checkout;

use App\Domain\Checkout\Models\CartItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\ValidationException;

/**
 * Cart line removals for extensions (action.cart.delete.before / .after). Lines are removed by query in many places,
 * which model events never see, so removals go through here. A before listener may return
 * ['abort' => 'message'] to keep the lines, the same as action.cart.add.before.
 */
final class CartEvents
{
    /** Delete the lines a query matches and tell extensions. Returns how many were deleted. */
    public static function deleteItems(int $cartId, Builder|Relation $query): int
    {
        $ids = (clone $query)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if ($ids === []) {
            return 0;
        }
        self::before($cartId, $ids);
        $deleted = (int) $query->delete();
        wento_action('cart.delete', 'after', ['cart_id' => $cartId, 'item_ids' => $ids]);

        return $deleted;
    }

    public static function deleteItem(CartItem $item): void
    {
        self::before((int) $item->cart_id, [(int) $item->id]);
        $item->delete();
        wento_action('cart.delete', 'after', ['cart_id' => (int) $item->cart_id, 'item_ids' => [(int) $item->id]]);
    }

    /** @param  list<int>  $ids */
    private static function before(int $cartId, array $ids): void
    {
        $hook = wento_action('cart.delete', 'before', ['cart_id' => $cartId, 'item_ids' => $ids]);
        if (! empty($hook['abort']) && is_string($hook['abort'])) {
            throw ValidationException::withMessages(['cart' => $hook['abort']]);
        }
    }
}
