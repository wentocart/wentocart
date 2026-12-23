<?php

namespace App\Domain\Plugin;

use App\Domain\Plugin\ActionCatalog;
use App\Domain\Plugin\ExtensionCatalog;

/**
 * Hooks community apps may listen to. Core may fire more internally.
 * Safe apps cannot subscribe to anything outside this list.
 */
final class HookCatalog
{
    public const STOREFRONT_HEADER_NOTICE = 'storefront.header.notice';

    public const STOREFRONT_PRODUCT_TABS = 'storefront.product.tabs';

    public const CATALOG_PRODUCT_SAVED = 'catalog.product.saved';

    public const CHECKOUT_CART_UPDATED = 'checkout.cart.updated';

    public const CHECKOUT_ORDER_PLACED = 'checkout.order.placed';

    public const PAYMENT_DRIVERS = 'payment.drivers';

    public const SHIPPING_CARRIERS = 'shipping.carriers';

    public const ADMIN_DASHBOARD_CARDS = 'admin.dashboard.cards';

    public const ADMIN_LIST_BULK = 'admin.list.bulk';

    public const THEME_ROUTES_REGISTER = 'theme.routes.register';

    public const THEME_ASSETS_ENQUEUE = 'theme.assets.enqueue';

    public const THEME_SETTINGS_REGISTER = 'theme.settings.register';

    public const FILTER_CHECKOUT_TOTALS = 'filter.checkout.totals';

    public const FILTER_TAX_CALCULATE = 'filter.tax.calculate';

    public const STOREFRONT_PRODUCT_PRICE = 'storefront.product.price';

    /** One shipping method's price for this cart and address. Payload: price, method_id, code, driver, currency, destination, items, cart_subtotal, cart_weight. */
    public const FILTER_SHIPPING_RATE = 'filter.shipping.rate';

    /** Whether a discount rule applies. Payload: eligible (true), rule_id, code, name, apply_as, customer_id, customer_group_id, product_id, qty, cart_subtotal, currency, country. Return eligible: false to withdraw it. */
    public const FILTER_DISCOUNT_ELIGIBLE = 'filter.discount.eligible';

    public const ACTION_SCHEDULE_TICK = 'action.schedule.tick';

    public const STOREFRONT_ACCESS_GATE = 'storefront.access.gate';

    public const STOREFRONT_REDIRECT_RESOLVE = 'storefront.redirect.resolve';

    public const STOREFRONT_SITEMAP_URLS = 'storefront.sitemap.urls';

    public const STOREFRONT_STRUCTURED_DATA = 'storefront.structured_data';

    public const STOREFRONT_ASSETS = 'storefront.assets';

    public const FILTER_ORDER_NUMBER = 'filter.order.number';

    public const FILTER_INVOICE_NUMBER = 'filter.invoice.number';

    public const FILTER_ORDER_STATUSES = 'filter.order.statuses';

    public const FILTER_MARKETPLACE_COMMISSION = 'filter.marketplace.commission';

    public const FILTER_MARKETPLACE_ORDER_SPLIT = 'filter.marketplace.order_split';

    /** @return list<string> */
    public static function published(): array
    {
        return array_values(array_unique([
            self::STOREFRONT_HEADER_NOTICE,
            self::STOREFRONT_PRODUCT_TABS,
            self::STOREFRONT_PRODUCT_PRICE,
            self::CATALOG_PRODUCT_SAVED,
            self::CHECKOUT_CART_UPDATED,
            self::CHECKOUT_ORDER_PLACED,
            self::PAYMENT_DRIVERS,
            self::SHIPPING_CARRIERS,
            self::ADMIN_DASHBOARD_CARDS,
            self::ADMIN_LIST_BULK,
            self::THEME_ROUTES_REGISTER,
            self::THEME_ASSETS_ENQUEUE,
            self::THEME_SETTINGS_REGISTER,
            self::FILTER_CHECKOUT_TOTALS,
            self::FILTER_TAX_CALCULATE,
            self::FILTER_SHIPPING_RATE,
            self::FILTER_DISCOUNT_ELIGIBLE,
            self::ACTION_SCHEDULE_TICK,
            self::STOREFRONT_ACCESS_GATE,
            self::STOREFRONT_REDIRECT_RESOLVE,
            self::STOREFRONT_SITEMAP_URLS,
            self::STOREFRONT_STRUCTURED_DATA,
            self::STOREFRONT_ASSETS,
            self::FILTER_ORDER_NUMBER,
            self::FILTER_INVOICE_NUMBER,
            self::FILTER_ORDER_STATUSES,
            self::FILTER_MARKETPLACE_COMMISSION,
            self::FILTER_MARKETPLACE_ORDER_SPLIT,
            'marketplace.seller.application_submitted',
            'marketplace.seller.approved',
            'marketplace.seller.rejected',
            'marketplace.seller.suspended',
            'marketplace.seller.commission_changed',
            'marketplace.seller.product_submitted',
            'marketplace.seller.product_approved',
            'marketplace.seller.product_rejected',
            'marketplace.seller.order_created',
            'marketplace.seller.order_confirmed',
            'marketplace.seller.order_shipped',
            'marketplace.seller.order_delivered',
            'marketplace.seller.return_requested',
            'marketplace.seller.return_approved',
            'marketplace.seller.refund_processed',
            'marketplace.seller.payout_requested',
            'marketplace.seller.payout_approved',
            'marketplace.seller.payout_rejected',
            'marketplace.seller.payout_paid',
            'marketplace.seller.payout_failed',
            'marketplace.seller.earning_adjusted',
            'marketplace.seller.inventory_adjusted',
            'marketplace.seller.kyc_submitted',
            'marketplace.seller.kyc_reviewed',
            'marketplace.seller.message_sent',
            'marketplace.seller.dispute_escalated',
            'action.wishlist.add',
            'action.wishlist.remove',
            'action.inventory.changed',
            'action.payment.authorized',
            'action.payment.captured',
            'action.payment.failed',
            'action.payment.refunded',
            'action.shipping.rates.collect',
            'action.shipment.created',
            'action.shipment.dispatched',
            'action.shipment.delivered',
            'module.install.before',
            'module.install.after',
            'module.enable.before',
            'module.enable.after',
            'module.disable.before',
            'module.disable.after',
            'module.uninstall.before',
            'module.uninstall.after',
            ...array_map(fn (string $view) => 'view.'.$view, ExtensionCatalog::views()),
            ...ExtensionCatalog::views(),
            ...ActionCatalog::hooks(),
        ]));
    }

    public static function allows(string $hook): bool
    {
        return in_array($hook, self::published(), true);
    }

    /**
     * Filters whose result is a price or a total the shopper pays. Only certified (reviewed) apps may listen to them;
     * Safe apps add fees, credits and deposits through checkout.adjust, which core validates line by line.
     */
    public static function changesMoney(string $hook): bool
    {
        return in_array($hook, [self::FILTER_CHECKOUT_TOTALS, self::FILTER_TAX_CALCULATE, self::STOREFRONT_PRODUCT_PRICE, self::FILTER_SHIPPING_RATE, self::FILTER_DISCOUNT_ELIGIBLE], true);
    }

    /**
     * The payload an extension listener receives: models and collections become plain arrays without secret fields.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function forExtension(array $payload): array
    {
        return \App\Domain\Plugin\Support\SecretColumns::strip($payload);
    }

    /**
     * Merge an extension's returned payload back for the next listener and for core: keys that held a model or a live
     * object keep the original, so core code reading $payload['order'] still gets the model.
     *
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function restoreModels(array $original, array $result): array
    {
        foreach ($original as $key => $value) {
            if (is_object($value) && ! $value instanceof \DateTimeInterface && ! $value instanceof \BackedEnum) {
                $result[$key] = $value;
            } elseif (is_string($key) && \App\Domain\Plugin\Support\SecretColumns::isSecret($key)) {
                // A field the extension never saw stays as core sent it.
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Strip sensitive credentials/tokens from payloads before dispatching to extensions.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function sanitizePayload(string $hook, array $payload): array
    {
        foreach (ActionCatalog::SENSITIVE_KEYS as $key) {
            unset($payload[$key]);
        }

        return $payload;
    }

    /**
     * Enforce numeric/non-negative bounds on pricing and tax filter outputs.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    public static function clampFilterResult(string $hook, array $before, array $after): array
    {
        if ($hook === self::FILTER_DISCOUNT_ELIGIBLE) {
            // Only a withdrawal counts: eligible stays true unless a listener returns exactly false.
            return ['eligible' => ($before['eligible'] ?? true) !== false && ($after['eligible'] ?? true) !== false] + $before;
        }
        if (! in_array($hook, [self::FILTER_CHECKOUT_TOTALS, self::FILTER_TAX_CALCULATE, self::STOREFRONT_PRODUCT_PRICE, self::FILTER_SHIPPING_RATE], true)) {
            return $after;
        }

        foreach (['subtotal', 'discount', 'tax', 'shipping', 'fee_total', 'credit_total', 'grand_total', 'total', 'price'] as $moneyKey) {
            if (array_key_exists($moneyKey, $after)) {
                if (! is_numeric($after[$moneyKey]) || (float) $after[$moneyKey] < 0) {
                    $after[$moneyKey] = $before[$moneyKey] ?? 0.0;
                }
            }
        }
        foreach (['currency', 'cart_id', 'method_id', 'code', 'driver'] as $fixedKey) {
            if (array_key_exists($fixedKey, $before)) {
                $after[$fixedKey] = $before[$fixedKey];
            }
        }

        if ($hook === self::FILTER_CHECKOUT_TOTALS && array_key_exists('grand_total', $before)) {
            // The grand total always follows its parts. A listener changes subtotal, discount, tax, shipping, fees or
            // credits; a grand_total it returns on its own is ignored, so the amount charged always matches the breakdown.
            $delta = static fn (string $key): float => (float) ($after[$key] ?? $before[$key] ?? 0) - (float) ($before[$key] ?? 0);
            $after['grand_total'] = round(max(0.0, (float) $before['grand_total']
                + $delta('subtotal') - $delta('discount') + $delta('tax') + $delta('shipping')
                + $delta('fee_total') - $delta('credit_total')), 2);
        }

        return $after;
    }
}
