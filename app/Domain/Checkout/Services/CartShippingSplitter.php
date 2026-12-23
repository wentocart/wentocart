<?php

namespace App\Domain\Checkout\Services;

use App\Domain\Catalog\Models\Product;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Models\CartItem;
use App\Domain\Customer\Models\Customer;
use App\Domain\Localization\Money;
use App\Domain\Plugin\Support\ExtensionRuntime;
use App\Domain\Shipping\Models\ShippingMethod;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CartShippingSplitter
{
    public function __construct(
        protected CartService $carts,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return list<array{method: ?ShippingMethod, items: Collection<int, CartItem>, totals: array<string, mixed>}>
     */
    public function groups(Cart $cart, array $payload, array $context, ?Customer $customer = null): array
    {
        $cart->loadMissing(['items.product.shippingMethods']);
        $selections = $this->selectionsFromPayload($payload);
        $sellerSelections = $this->sellerSelectionsFromPayload($payload);
        $checkoutMethodId = (int) ($payload['shipping_method_id'] ?? 0) ?: null;
        $countryCode = $payload['shipping_address']['country_code']
            ?? $payload['billing_address']['country_code']
            ?? ($context['country_code'] ?? null);
        $regionCode = $payload['shipping_address']['state']
            ?? $payload['shipping_address']['region_code']
            ?? $payload['shipping_address']['state_code']
            ?? $payload['billing_address']['state']
            ?? null;
        $currency = $payload['currency_code'] ?? ($context['currency_code'] ?? null);

        /** @var array<int, array{method: ?ShippingMethod, items: Collection<int, CartItem>}> $buckets */
        $buckets = [];
        foreach ($cart->items as $item) {
            $method = $this->resolveItemMethod($item, $checkoutMethodId, $selections, $context, $sellerSelections);
            $key = $method?->id ?? 0;
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'method' => $method,
                    'items' => collect(),
                ];
            }
            $buckets[$key]['items']->push($item);
        }

        uasort($buckets, function (array $a, array $b): int {
            $aPos = $a['method']?->position ?? 100000;
            $bPos = $b['method']?->position ?? 100000;
            if ($aPos !== $bPos) {
                return $aPos <=> $bPos;
            }

            return ((int) ($a['method']?->id ?? 0)) <=> ((int) ($b['method']?->id ?? 0));
        });

        $single = count($buckets) < 2;
        $groups = [];
        foreach ($buckets as $bucket) {
            $items = $bucket['items']->values();
            $method = $bucket['method'];
            if ($single) {
                $totals = $this->carts->summary(
                    $cart,
                    $this->carts->quoteShippingInDefault($cart, $method, is_string($countryCode) ? $countryCode : null),
                    is_string($countryCode) ? $countryCode : null,
                    is_string($regionCode) ? $regionCode : null,
                    $customer,
                    is_string($currency) ? $currency : null,
                    true,
                    $method,
                );
            } else {
                $totals = $this->carts->summaryForItems(
                    $cart,
                    $items,
                    $this->carts->quoteShippingInDefault($cart, $method, is_string($countryCode) ? $countryCode : null, $items),
                    is_string($countryCode) ? $countryCode : null,
                    is_string($regionCode) ? $regionCode : null,
                    $customer,
                    is_string($currency) ? $currency : null,
                    applyPayableCredits: false,
                    shippingMethod: $method,
                );
            }
            $groups[] = [
                'method' => $method,
                'items' => $items,
                'totals' => $totals,
            ];
        }

        if (! $single) {
            $groups = $this->allocatePayableCredits($cart, $groups, $customer);
        }

        return array_values($groups);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, int>
     */
    public function selectionsFromPayload(array $payload): array
    {
        $out = [];
        foreach ((array) ($payload['shipping_selections'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $itemId = (int) ($row['cart_item_id'] ?? 0);
            $methodId = (int) ($row['shipping_method_id'] ?? 0);
            if ($itemId > 0 && $methodId > 0) {
                $out[$itemId] = $methodId;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, int>
     */
    protected function sellerSelectionsFromPayload(array $payload): array
    {
        $raw = $payload['seller_shipping_selections'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $row) {
            if (is_array($row)) {
                $sellerId = (int) ($row['seller_id'] ?? 0);
                $methodId = (int) ($row['shipping_method_id'] ?? 0);
                if ($sellerId >= 0 && $methodId > 0) {
                    $out[$sellerId] = $methodId;
                }
            } elseif (is_numeric($key) && is_numeric($row) && (int) $row > 0) {
                $out[(int) $key] = (int) $row;
            }
        }

        return $out;
    }

    /**
     * Group cart items by seller (0 = platform) with each package's allowed & quoted shipping methods.
     *
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    public function sellerPackages(Cart $cart, array $context): array
    {
        $cart->loadMissing(['items.product.shippingMethods', 'items.product.seller']);
        $packages = [];

        foreach ($cart->items as $item) {
            $product = $item->product;
            if (! $product) {
                continue;
            }
            $sellerId = (int) ($product->seller_id ?? 0);
            if (! isset($packages[$sellerId])) {
                $packages[$sellerId] = [
                    'seller_id' => $sellerId,
                    'shop_name' => $sellerId > 0
                        ? (string) ($product->seller?->shop_name ?: 'Seller #'.$sellerId)
                        : 'Platform Store',
                    'requires_shipping' => false,
                    'subtotal' => 0.0,
                    'weight' => 0.0,
                    'items' => [],
                    'methods_collect' => collect(),
                ];
            }

            $qty = (int) $item->qty;
            $lineTotal = round((float) $item->unit_price * $qty, 2);
            $lineWeight = round((float) ($product->weight ?? 0) * $qty, 3);
            $packages[$sellerId]['subtotal'] = round($packages[$sellerId]['subtotal'] + $lineTotal, 2);
            $packages[$sellerId]['weight'] = round($packages[$sellerId]['weight'] + $lineWeight, 3);
            if ($product->requiresShipping()) {
                $packages[$sellerId]['requires_shipping'] = true;
            }
            $packages[$sellerId]['items'][] = [
                'cart_item_id' => (int) $item->id,
                'product_id' => (int) $product->id,
                'name' => (string) ($product->name ?? $product->sku ?? 'Item'),
                'qty' => $qty,
                'unit_price' => (float) $item->unit_price,
                'line_total' => $lineTotal,
            ];

            if ($product->requiresShipping()) {
                $allowed = $this->allowedMethods($product, $context);
                if ($packages[$sellerId]['methods_collect']->isEmpty()) {
                    $packages[$sellerId]['methods_collect'] = $allowed;
                } else {
                    $allowedIds = $allowed->pluck('id')->all();
                    $packages[$sellerId]['methods_collect'] = $packages[$sellerId]['methods_collect']
                        ->filter(fn (ShippingMethod $m) => in_array($m->id, $allowedIds, true))
                        ->values();
                }
            }
        }

        $out = [];
        foreach ($packages as $pkg) {
            $sub = (float) $pkg['subtotal'];
            $wt = (float) $pkg['weight'];
            $pkgContext = array_merge($context, ['cart_subtotal' => $sub, 'cart_weight' => $wt]);
            unset($pkgContext['items']);
            // This package's lines only, so a seller's carrier quotes what that seller ships.
            $pkgIds = array_column($pkg['items'], 'cart_item_id');
            $pkgContext = \App\Domain\Shipping\ShippingQuoteContext::enrich($pkgContext, $cart, $cart->items->whereIn('id', $pkgIds));
            $methods = [];
            foreach ($pkg['methods_collect'] as $method) {
                /** @var ShippingMethod $method */
                $row = $method->toArray();
                try {
                    $row['price'] = $method->quoteFor($sub, $wt, $pkgContext);
                } catch (\Throwable) {
                    $row['price'] = (float) $method->price;
                }
                $row['is_pickup'] = $method->type === 'local_pickup';
                $methods[] = $row;
            }

            unset($pkg['methods_collect']);
            $pkg['shipping_methods'] = $methods;
            $out[] = $pkg;
        }

        return array_values($out);
    }

    /**
     * @param  array<int, int>  $selections
     * @param  array<string, mixed>  $context
     * @param  array<int, int>  $sellerSelections
     */
    public function resolveItemMethod(
        CartItem $item,
        ?int $checkoutMethodId,
        array $selections,
        array $context,
        array $sellerSelections = [],
    ): ?ShippingMethod {
        $product = $item->product;
        if (! $product || ! $product->requiresShipping()) {
            return null;
        }

        $allowed = $this->allowedMethods($product, $context);
        $explicitId = (int) ($selections[(int) $item->id] ?? 0);
        if ($explicitId < 1) {
            $sellerId = (int) ($product->seller_id ?? 0);
            $explicitId = (int) ($sellerSelections[$sellerId] ?? 0);
        }
        if ($explicitId < 1) {
            $explicitId = (int) ($item->shipping_method_id ?? 0);
        }

        if ($explicitId > 0) {
            $chosen = $allowed->firstWhere('id', $explicitId);
            if (! $chosen) {
                throw ValidationException::withMessages([
                    'shipping_method_id' => 'Shipping method is not available for '.$this->itemLabel($item).'.',
                ]);
            }

            return $chosen;
        }

        if ($checkoutMethodId && $allowed->contains(fn (ShippingMethod $method) => (int) $method->id === $checkoutMethodId)) {
            return $allowed->firstWhere('id', $checkoutMethodId);
        }

        if ($allowed->count() === 1) {
            return $allowed->first();
        }

        if ($allowed->isEmpty()) {
            throw ValidationException::withMessages([
                'shipping_method_id' => 'No shipping method is available for '.$this->itemLabel($item).'.',
            ]);
        }

        throw ValidationException::withMessages([
            'shipping_method_id' => 'Choose a shipping method for '.$this->itemLabel($item).'.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return Collection<int, ShippingMethod>
     */
    public function allowedMethods(Product $product, array $context): Collection
    {
        $sellerId = (int) ($product->seller_id ?? 0);
        $query = ShippingMethod::query()->where('is_enabled', true);
        $query->where(function ($inner) use ($sellerId) {
            $inner->whereNull('seller_id');
            if ($sellerId > 0) {
                $inner->orWhere('seller_id', $sellerId);
            }
        });

        if (! $product->available_all_carriers) {
            $ids = $product->shippingMethods->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($ids === []) {
                return collect();
            }
            $query->whereIn('id', $ids);
        }

        return $query->orderBy('position')->orderBy('id')->get()
            ->filter(fn (ShippingMethod $method) => $method->matchesContext($context)
                && ExtensionRuntime::isActive(data_get($method->config, 'extension')))
            ->values();
    }

    /**
     * @param  list<array{method: ?ShippingMethod, items: Collection<int, CartItem>, totals: array<string, mixed>}>  $groups
     * @return list<array{method: ?ShippingMethod, items: Collection<int, CartItem>, totals: array<string, mixed>}>
     */
    protected function allocatePayableCredits(Cart $cart, array $groups, ?Customer $customer): array
    {
        $preCredits = [];
        $combined = 0.0;
        foreach ($groups as $index => $group) {
            $pre = round((float) ($group['totals']['grand_total'] ?? 0), 2);
            $preCredits[$index] = $pre;
            $combined = round($combined + $pre, 2);
        }

        // Group totals are in the shopper's currency; balances and the wrap fee are in the
        // default currency. Apply credits in the default currency, then convert for the
        // shopper-facing figures. The *_base keys are what checkout takes from balances.
        $currency = (string) ($groups[0]['totals']['currency'] ?? Money::defaultCode());
        $rate = (float) ($groups[0]['totals']['currency_rate'] ?? 1) ?: 1.0;
        $fx = fn (float $amount): float => Money::fromDefaultAtRate($amount, $rate);
        $credited = $this->carts->applyPayableCredits($cart, Money::toDefaultAtRate($combined, $rate), $customer, $currency);
        $wrapBase = (float) ($credited['gift_wrap_fee'] ?? 0);
        $giftCardBase = (float) ($credited['gift_card_credit'] ?? 0);
        $storeBase = (float) ($credited['store_credit'] ?? 0);
        $loyaltyBase = (float) ($credited['loyalty'] ?? 0);
        $wrap = $fx($wrapBase);
        $giftCard = $fx($giftCardBase);
        $store = $fx($storeBase);
        $loyalty = $fx($loyaltyBase);
        $creditDelta = (float) $credited['grand_total'] <= 0.009
            ? $combined
            : round(min($combined + $wrap, $giftCard + $store + $loyalty) - $wrap, 2);

        $allocated = 0.0;
        $last = count($groups) - 1;
        foreach ($groups as $index => $group) {
            $share = $combined > 0.009
                ? round(($preCredits[$index] / $combined) * $creditDelta, 2)
                : ($index === $last ? $creditDelta : 0.0);
            if ($index === $last) {
                $share = round($creditDelta - $allocated, 2);
            } else {
                $allocated = round($allocated + $share, 2);
            }
            $totals = $group['totals'];
            $totals['grand_total'] = round($preCredits[$index] - $share, 2);
            $totals['gift_wrap'] = $wrap > 0;
            $totals['gift_wrap_fee'] = $index === 0 ? $wrap : 0.0;
            $totals['gift_card_code'] = $credited['gift_card_code'] ?? null;
            $totals['gift_card_credit'] = $index === 0 ? $giftCard : 0.0;
            $totals['store_credit'] = $index === 0 ? $store : 0.0;
            $totals['loyalty'] = $index === 0 ? $loyalty : 0.0;
            $totals['gift_card_credit_base'] = $index === 0 ? $giftCardBase : 0.0;
            $totals['store_credit_base'] = $index === 0 ? $storeBase : 0.0;
            $totals['loyalty_base'] = $index === 0 ? $loyaltyBase : 0.0;
            $totals['loyalty_points_used'] = $index === 0 ? (int) ($credited['loyalty_points_used'] ?? 0) : 0;
            $totals['store_credit_balance'] = $fx((float) ($credited['store_credit_balance'] ?? 0));
            $totals['loyalty_points'] = $credited['loyalty_points'] ?? 0;
            $totals['apply_store_credit'] = $credited['apply_store_credit'] ?? true;
            $totals['apply_loyalty'] = $credited['apply_loyalty'] ?? true;
            if ($index === 0) {
                $totals['fee_total'] = round((float) ($totals['fee_total'] ?? 0) + $wrap, 2);
            }
            $groups[$index]['totals'] = $totals;
        }

        return $groups;
    }

    protected function itemLabel(CartItem $item): string
    {
        $name = $item->product?->translation()?->name ?: $item->product?->sku;

        return $name ? '"'.$name.'"' : 'a cart item';
    }
}
