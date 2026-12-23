<?php

namespace App\Domain\Order\Support;

use App\Domain\Marketplace\Models\SellerOrderItem;
use App\Domain\Marketplace\Models\SellerReturn;
use App\Domain\Marketplace\Models\SellerReturnItem;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\ShopReturn;
use App\Domain\Order\Models\ShopReturnItem;

/**
 * Security: one count of returned units per order line, shared by the core return flow
 * (ShopReturnService, which records OrderItem.returned_qty) and the marketplace return flow
 * (SellerReturnService, which records SellerOrderItem.returned_qty). Each flow writes only
 * its own column, so the units already taken back are the sum of both, plus whatever open
 * (not yet refunded, rejected or cancelled) returns on either flow are holding. Without this
 * the same unit could be returned, and refunded, once on each flow.
 */
final class ReturnedQuantities
{
    /** @var list<string> */
    private const OPEN_SHOP_RETURN = [
        ShopReturn::STATUS_REQUESTED, ShopReturn::STATUS_APPROVED, ShopReturn::STATUS_RECEIVED,
    ];

    /** @var list<string> */
    private const OPEN_SELLER_RETURN = [
        SellerReturn::STATUS_REQUESTED, SellerReturn::STATUS_APPROVED, SellerReturn::STATUS_RECEIVED,
    ];

    /**
     * Units of each order line that are returned or held by an open return, on either flow.
     *
     * @return array<int, float> keyed by order_items.id
     */
    public static function claimedByOrderItem(int $orderId): array
    {
        $claimed = [];
        $add = static function (int $orderItemId, float $qty) use (&$claimed): void {
            if ($orderItemId < 1 || $qty <= 0) {
                return;
            }
            $claimed[$orderItemId] = ($claimed[$orderItemId] ?? 0.0) + $qty;
        };

        foreach (OrderItem::query()->where('order_id', $orderId)->get(['id', 'returned_qty']) as $item) {
            $add((int) $item->id, (float) $item->returned_qty);
        }

        ShopReturnItem::query()
            ->whereHas('shopReturn', fn ($q) => $q->where('order_id', $orderId)->whereIn('status', self::OPEN_SHOP_RETURN))
            ->get(['order_item_id', 'qty'])
            ->each(fn ($row) => $add((int) $row->order_item_id, (float) $row->qty));

        SellerOrderItem::query()
            ->whereHas('sellerOrder', fn ($q) => $q->where('order_id', $orderId))
            ->whereNotNull('order_item_id')
            ->get(['order_item_id', 'returned_qty'])
            ->each(fn ($row) => $add((int) $row->order_item_id, (float) $row->returned_qty));

        SellerReturnItem::query()
            ->whereHas('sellerReturn', fn ($q) => $q->where('order_id', $orderId)->whereIn('status', self::OPEN_SELLER_RETURN))
            ->whereNotNull('order_item_id')
            ->get(['order_item_id', 'qty'])
            ->each(fn ($row) => $add((int) $row->order_item_id, (float) $row->qty));

        return $claimed;
    }
}
