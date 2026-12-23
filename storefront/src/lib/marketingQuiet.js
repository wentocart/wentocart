/**
 * Marketing popups (deal of the day, newsletter, promo, exit intent) stay off the pages where a shopper is
 * paying, signing in or reading an order. The server sends the list in window.__WENTO__.marketing_quiet
 * (App\Domain\Marketing\Support\StorefrontQuietPages); this copy is the fallback for older boot payloads.
 *
 * Extension scripts can follow the same rule:
 *   window.WentoStorefront.marketingAllowed()      -> false on quiet pages
 *   <html data-marketing-quiet="1">                 -> set on quiet pages
 *   window 'wento:route' event                      -> detail { path, marketing_allowed }
 */
export const DEFAULT_QUIET_PREFIXES = [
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

export const MOBILE_QUERY = '(max-width: 767px)';

function quietPrefixes() {
    const boot = typeof window !== 'undefined' ? window.__WENTO__?.marketing_quiet : null;
    return Array.isArray(boot) && boot.length ? boot : DEFAULT_QUIET_PREFIXES;
}

export function isMarketingQuietPath(pathname) {
    const path = `/${String(pathname || '').split(/[?#]/)[0].toLowerCase().replace(/^\/+|\/+$/g, '')}`;
    return quietPrefixes().some((prefix) => {
        const p = String(prefix || '').toLowerCase().replace(/\/+$/, '');
        return p !== '' && (path === p || path.startsWith(`${p}/`));
    });
}

export function isMobileViewport() {
    try {
        return typeof window !== 'undefined' && !!window.matchMedia && window.matchMedia(MOBILE_QUERY).matches;
    } catch {
        return false;
    }
}

/** Called by the shell on every page change. */
export function publishMarketingRoute(pathname) {
    if (typeof window === 'undefined') {
        return;
    }
    const quiet = isMarketingQuietPath(pathname);
    window.document.documentElement.dataset.marketingQuiet = quiet ? '1' : '0';
    const api = window.WentoStorefront || {};
    api.marketingAllowed = () => !isMarketingQuietPath(window.__WENTO_ROUTE__ || pathname);
    api.isMobile = isMobileViewport;
    window.WentoStorefront = api;
    window.__WENTO_ROUTE__ = pathname;
    window.dispatchEvent(new CustomEvent('wento:route', { detail: { path: pathname, marketing_allowed: !quiet } }));
}
