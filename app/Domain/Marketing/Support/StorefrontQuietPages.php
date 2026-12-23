<?php

namespace App\Domain\Marketing\Support;

/**
 * Storefront pages where marketing popups, toasts and banners must never appear
 * (deal of the day, newsletter, promo and exit-intent popups).
 *
 * Shoppers on these pages are paying, signing in or reading their order. A popup there
 * hides the order summary or the pay button and costs sales. The list is sent to the
 * storefront in `window.__WENTO__.marketing_quiet`; core popups read it, extension widget
 * blocks flagged `marketing: true` are not mounted on these pages, and extension scripts can
 * ask `window.WentoStorefront.marketingAllowed()` or read `<html data-marketing-quiet="1">`.
 *
 * Merchants can add paths with `config('wento.storefront.marketing_quiet_paths')`.
 */
class StorefrontQuietPages
{
    /** Path prefixes, matched on whole segments ("/order" matches "/order/1001", not "/orders"). */
    public const DEFAULT_PREFIXES = [
        '/cart',
        '/checkout',
        '/order',
        '/order-status',
        '/order-tracking',
        '/login',
        '/register',
        '/forgot-password',
        '/reset-password',
        '/account',
    ];

    /**
     * @return list<string>
     */
    public static function prefixes(): array
    {
        $extra = [];
        try {
            $extra = (array) config('wento.storefront.marketing_quiet_paths', []);
        } catch (\Throwable) {
            $extra = [];
        }

        $out = [];
        foreach (array_merge(self::DEFAULT_PREFIXES, $extra) as $prefix) {
            $normalized = self::normalize(is_string($prefix) ? $prefix : '');
            if ($normalized !== '' && $normalized !== '/' && ! in_array($normalized, $out, true)) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    public static function isQuiet(string $path): bool
    {
        $path = self::normalize($path);
        foreach (self::prefixes() as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    protected static function normalize(string $path): string
    {
        $path = strtolower(trim(strtok($path, '?#') ?: ''));
        if ($path === '') {
            return '';
        }
        $path = '/'.trim($path, '/');

        return preg_match('#^/[a-z0-9/_-]*$#', $path) === 1 ? $path : '';
    }
}
