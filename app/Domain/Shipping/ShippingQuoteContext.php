<?php

namespace App\Domain\Shipping;

use App\Domain\Checkout\Models\Cart;

/**
 * Fills in what a shipping carrier needs to quote, wherever the quote comes from (cart page, checkout,
 * express checkout, split seller packages, GraphQL):
 *
 * - `destination`: country_code (also `country`), state (also `province`), city, postal_code (also `zip`), line1
 *   (also `street`), taken from the context, else from the request's shipping address
 * - flat `postal_code`, `state` and `city`
 * - `items`: one plain array per line being shipped (sku, qty, unit weight, dimensions, price, seller)
 * - `cart` and `customer_group_id` when known
 *
 * Only missing keys are filled, so callers that already know better win.
 */
final class ShippingQuoteContext
{
    /**
     * @param  array<string, mixed>  $context
     * @param  iterable<\App\Domain\Checkout\Models\CartItem>|null  $items  the lines of this package; default: all cart lines
     * @return array<string, mixed>
     */
    public static function enrich(array $context, ?Cart $cart = null, ?iterable $items = null): array
    {
        $cart ??= ($context['cart'] ?? null) instanceof Cart ? $context['cart'] : null;
        if ($cart && ! isset($context['cart'])) {
            $context['cart'] = $cart;
        }

        $request = app()->bound('request') ? request() : null;
        $from = function (array $keys) use ($context, $request): ?string {
            foreach ($keys as $key) {
                $value = data_get($context, $key);
                if (($value === null || $value === '') && $request) {
                    $value = $request->input($key);
                }
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }

            return null;
        };

        $given = is_array($context['destination'] ?? null) ? $context['destination'] : [];
        $country = $given['country_code'] ?? $given['country'] ?? $from(['country_code', 'shipping_country', 'shipping_address.country_code', 'shipping_address.country']);
        $state = $given['state'] ?? $given['province'] ?? $from(['state', 'shipping_state', 'shipping_address.state', 'shipping_address.province', 'shipping_address.region']);
        $city = $given['city'] ?? $from(['city', 'shipping_city', 'shipping_address.city']);
        $postal = $given['postal_code'] ?? $given['zip'] ?? $from(['postal_code', 'zip', 'shipping_address.postal_code', 'shipping_address.zip', 'shipping_address.postcode']);
        $line1 = $given['line1'] ?? $given['street'] ?? $from(['shipping_address.line1', 'shipping_address.street', 'shipping_address.address1']);
        $country = is_string($country) && $country !== '' ? strtoupper($country) : null;

        $context['destination'] = array_merge($given, [
            'country_code' => $country,
            'country' => $country,
            'state' => $state,
            'province' => $state,
            'city' => $city,
            'postal_code' => $postal,
            'zip' => $postal,
            'line1' => $line1,
            'street' => $line1,
        ]);
        $context['country_code'] ??= $country;
        $context['postal_code'] ??= $postal;
        $context['state'] ??= $state;
        $context['city'] ??= $city;

        if (! isset($context['items']) || ! is_array($context['items'])) {
            $lines = $items ?? $cart?->items ?? [];
            $context['items'] = [];
            foreach ($lines as $item) {
                $context['items'][] = self::line($item);
            }
        }

        if (! isset($context['customer_group_id'])) {
            $customer = $context['customer'] ?? (function_exists('auth') ? auth('customer')->user() : null);
            $groupId = $customer?->customer_group_id ?? null;
            if ($groupId) {
                $context['customer_group_id'] = (int) $groupId;
            }
        }

        return $context;
    }

    /**
     * A short fingerprint of what is shipped, for quote caches: the same address with other items is another quote.
     *
     * @param  array<string, mixed>  $context
     */
    public static function itemsFingerprint(array $context): string
    {
        $rows = [];
        foreach ((array) ($context['items'] ?? []) as $line) {
            $rows[] = ($line['sku'] ?? $line['product_id'] ?? '').':'.($line['variant_id'] ?? '').':'.($line['qty'] ?? 0);
        }
        sort($rows);

        return md5(implode('|', $rows));
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(object $item): array
    {
        $product = $item->product ?? null;
        $variantWeight = null;
        if (! empty($item->combination_id)) {
            $value = \App\Domain\Catalog\Models\ProductVariant::query()->whereKey($item->combination_id)->value('weight');
            $variantWeight = $value === null || $value === '' ? null : (float) $value;
        }
        $qty = (float) ($item->qty ?? 0);
        $unit = (float) ($item->unit_price ?? 0);

        return [
            'cart_item_id' => (int) ($item->id ?? 0),
            'product_id' => (int) ($item->product_id ?? 0),
            'variant_id' => ! empty($item->combination_id) ? (int) $item->combination_id : null,
            'sku' => (string) ($product->sku ?? ''),
            'name' => (string) ($product?->translation()?->name ?? $product->sku ?? ''),
            'qty' => $qty,
            'unit_price' => $unit,
            'line_total' => round($unit * $qty, 2),
            'weight' => $variantWeight ?? (float) ($product->weight ?? 0),
            'weight_class' => $product->weight_class ?? null,
            'length' => (float) ($product->length ?? 0),
            'width' => (float) ($product->width ?? 0),
            'height' => (float) ($product->height ?? 0),
            'length_class' => $product->length_class ?? null,
            'requires_shipping' => $product ? (bool) $product->requiresShipping() : true,
            'seller_id' => (int) ($product->seller_id ?? 0) ?: null,
        ];
    }
}
