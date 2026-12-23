<?php

namespace App\Domain\Store;

use App\Domain\Installer\Models\ShopUrl;

/**
 * Absolute root URL of a shop's storefront (its primary shop URL), for links sent by email or redirect.
 */
final class StorefrontRoot
{
    public static function for(?int $storeId): string
    {
        if ($storeId) {
            $shopUrl = ShopUrl::query()->where('store_id', $storeId)->orderByDesc('is_primary')->orderBy('id')->first();
            if ($shopUrl) {
                return rtrim($shopUrl->root(), '/');
            }
        }

        return rtrim(url('/'), '/');
    }
}
