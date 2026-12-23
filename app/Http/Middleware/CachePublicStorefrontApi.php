<?php

namespace App\Http\Middleware;

use App\Domain\Catalog\Services\StorefrontCatalogCache;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guest-only HTTP + body cache for public storefront API GETs.
 * Signed-in shoppers, carts, and account routes never enter the cache.
 */
class CachePublicStorefrontApi
{
    /** Shared caches must split on the same inputs as the server-side key (currency/locale can come from cookies). */
    private const VARY = 'Accept-Encoding, Cookie, X-Wento-Locale, X-Wento-Currency, X-Store, X-Wento-Store';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldAttempt($request)) {
            return $next($request);
        }

        $key = $this->cacheKey($request);
        $hit = Cache::get($key);
        if (is_array($hit) && isset($hit['body'], $hit['status'], $hit['content_type'])) {
            $cached = fn () => response($hit['body'], (int) $hit['status'], [
                'Content-Type' => (string) $hit['content_type'],
                'X-Wento-Cache' => 'HIT',
                'Cache-Control' => 'public, max-age='.$this->ttl(),
                'Vary' => self::VARY,
            ]);

            // Security: this group middleware runs before the route's storefront.key check,
            // so a hit must pass the same key check and quota or a key-less client gets the
            // body a keyed client cached when api.require_storefront_key is on.
            if ($this->routeNeedsStorefrontKey($request)) {
                return app(EnforceStorefrontApiKeyRateLimit::class)->handle($request, $cached);
            }

            return $cached();
        }

        /** @var Response $response */
        $response = $next($request);
        if ($response->getStatusCode() === 200 && $this->isJson($response)) {
            Cache::put($key, [
                'body' => $response->getContent(),
                'status' => $response->getStatusCode(),
                'content_type' => $response->headers->get('Content-Type', 'application/json'),
            ], $this->ttl());
            $response->headers->set('X-Wento-Cache', 'MISS');
            $response->headers->set('Cache-Control', 'public, max-age='.$this->ttl());
            $response->headers->set('Vary', self::VARY);
        }

        return $response;
    }

    private function routeNeedsStorefrontKey(Request $request): bool
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return true; // unknown: check rather than skip
        }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            $name = explode(':', $middleware, 2)[0];
            if ($name === 'storefront.key' || $name === EnforceStorefrontApiKeyRateLimit::class) {
                return true;
            }
        }

        return false;
    }

    private function shouldAttempt(Request $request): bool
    {
        if (! ShopSetting::bool('performance.api_cache', true)) {
            return false;
        }
        if ($this->ttl() <= 0) {
            return false;
        }
        if (! $request->isMethod('GET')) {
            return false;
        }
        if (Auth::guard('customer')->check() || Auth::guard('admin')->check()) {
            return false;
        }
        if ($request->hasSession() && (
            $request->session()->has('customer.mfa_pending_id')
            || $request->session()->has('customer.sms_pending_id')
        )) {
            return false;
        }
        $path = trim($request->path(), '/');
        if (! str_starts_with($path, 'api/v1/')) {
            return false;
        }
        // Never cache anything that can carry personal or cart state.
        foreach ([
            'api/v1/cart', 'api/v1/checkout', 'api/v1/account', 'api/v1/auth',
            'api/v1/wishlist', 'api/v1/compare',
            // Store REST paths that carry cart / checkout / account state.
            'api/v1/store/cart', 'api/v1/store/checkout', 'api/v1/store/payment-methods',
            'api/v1/store/customer',
            'api/v1/store/wishlists', 'api/v1/store/compare', 'api/v1/store/gdpr',
            'api/v1/store/eu-withdrawal', 'api/v1/store/add-product', 'api/v1/store/create-cart',
            // API docs: the answer depends on Accept (reference page or JSON), and the playground
            // HTML carries this request's CSP nonce, so a cached copy would break its scripts.
            'api/v1/store/docs', 'api/v1/store/openapi.json', 'api/v1/store/playground',
        ] as $blocked) {
            if (str_starts_with($path, $blocked)) {
                return false;
            }
        }

        return (bool) preg_match(
            '#^api/v1/(store|catalog|cms|brands|search|deals|blog|feeds)(/|$)#',
            $path
        );
    }

    /**
     * Security: the key must cover every request input that changes the body. The old key
     * used a `store_id` attribute nobody sets and ignored the currency, so a visitor who chose
     * EUR (header, ?currency= or the wento_currency cookie) got the USD body cached by the
     * previous visitor, and shops on different domains shared one entry per path.
     */
    private function cacheKey(Request $request): string
    {
        return 'sf.api.'.sha1(json_encode([
            's' => $this->storeId(),
            'h' => $request->getSchemeAndHttpHost(),
            'l' => app()->getLocale(),
            'lh' => (string) $request->header('X-Wento-Locale', ''),
            'c' => self::currency(),
            'u' => $request->getRequestUri(),
            // Catalog and settings saves bump these, so a longer TTL never serves a stale body.
            'v' => StorefrontCatalogCache::version(),
            'sv' => Setting::version(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function storeId(): int
    {
        try {
            return (int) app(StoreContext::class)->id();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Currency SetLocale resolved for this request (header, query, cookie or default). */
    private static function currency(): string
    {
        $code = app()->bound('wento.currency') ? app('wento.currency') : '';

        return is_string($code) ? strtoupper($code) : '';
    }

    private function ttl(): int
    {
        $choice = (string) ShopSetting::get('performance.catalog_ttl', 'auto');
        if ($choice === '0') {
            return 0;
        }
        if ($choice === '600' || $choice === '3600') {
            return (int) $choice;
        }

        return 120;
    }

    private function isJson(Response $response): bool
    {
        $type = (string) $response->headers->get('Content-Type', '');

        return str_contains($type, 'json') || str_starts_with((string) $response->getContent(), '{') || str_starts_with((string) $response->getContent(), '[');
    }
}
