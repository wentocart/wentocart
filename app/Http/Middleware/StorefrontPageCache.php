<?php

namespace App\Http\Middleware;

use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Support\Hooks\HookManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Full-page cache (FPC) + CDN surrogate-key headers for guest HTML storefront pages.
 * Authenticated sessions, carts, checkout, account, and seller portal routes are bypassed.
 */
class StorefrontPageCache
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldAttempt($request)) {
            return $next($request);
        }

        $storeId = $this->storeId();
        $ttl = $this->ttl();
        $key = $this->cacheKey($request, $storeId);
        $surrogateKeys = $this->surrogateKeys($request, $storeId);

        $hit = Cache::get($key);
        if (is_array($hit) && isset($hit['body'], $hit['status'], $hit['content_type'])) {
            $body = (string) $hit['body'];
            $cachedNonce = (string) ($hit['nonce'] ?? '');
            $currentNonce = (string) $request->attributes->get('csp_nonce', '');
            if ($cachedNonce !== '' && $currentNonce !== '' && $cachedNonce !== $currentNonce) {
                $body = str_replace($cachedNonce, $currentNonce, $body);
            }

            return response($body, (int) $hit['status'], [
                'Content-Type' => (string) $hit['content_type'],
                'X-Wento-FPC' => 'HIT',
                'Cache-Control' => 'public, s-maxage='.$ttl.', max-age='.min($ttl, 120),
                'Surrogate-Control' => 'max-age='.$ttl,
                'Surrogate-Key' => $surrogateKeys,
                'Cache-Tag' => str_replace(' ', ',', $surrogateKeys),
                'Vary' => 'Accept-Encoding, Cookie',
            ]);
        }

        /** @var Response $response */
        $response = $next($request);
        $ct = (string) $response->headers->get('Content-Type', '');
        if ($response->getStatusCode() === 200 && str_contains(strtolower($ct), 'text/html')) {
            $body = $response->getContent();
            if (is_string($body) && $body !== '') {
                Cache::put($key, [
                    'body' => $body,
                    'status' => 200,
                    'content_type' => $ct,
                    'nonce' => (string) $request->attributes->get('csp_nonce', ''),
                ], $ttl);
                $response->headers->set('X-Wento-FPC', 'MISS');
                $response->headers->set('Cache-Control', 'public, s-maxage='.$ttl.', max-age='.min($ttl, 120));
                $response->headers->set('Surrogate-Control', 'max-age='.$ttl);
                $response->headers->set('Surrogate-Key', $surrogateKeys);
                $response->headers->set('Cache-Tag', str_replace(' ', ',', $surrogateKeys));
                $response->headers->set('Vary', 'Accept-Encoding, Cookie');
            }
        }

        return $response;
    }

    public static function purgeStore(?int $storeId = null): int
    {
        $storeId ??= app(StoreContext::class)->id() ?: 1;
        $epochKey = self::epochKey($storeId);
        $next = ((int) Cache::get($epochKey, 1)) + 1;
        Cache::forever($epochKey, $next);

        return $next;
    }

    public static function registerInvalidationListeners(): void
    {
        foreach ([
            'action.catalog.product.save.after',
            'action.catalog.product.delete.after',
            'action.catalog.category.save.after',
            'action.catalog.brand.save.after',
            'catalog.product.saved',
            'theme.settings.saved',
        ] as $hook) {
            HookManager::listen($hook, static function (): void {
                self::purgeStore();
            });
        }
    }

    private function shouldAttempt(Request $request): bool
    {
        if (! ShopSetting::bool('performance.page_cache', true)) {
            return false;
        }
        if ($this->ttl() <= 0) {
            return false;
        }
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return false;
        }
        if ($request->hasAny(['nocache', 'preview', 'theme_preview'])) {
            return false;
        }
        if (Auth::guard('customer')->check() || Auth::guard('admin')->check()) {
            return false;
        }
        if ($request->hasSession() && (
            $request->session()->has('customer.mfa_pending_id')
            || $request->session()->has('customer.sms_pending_id')
            || $request->session()->has('cart_id')
        )) {
            return false;
        }

        $path = trim($request->path(), '/');
        foreach ([
            'cart', 'checkout', 'account', 'login', 'register',
            'forgot-password', 'reset-password', 'wishlist', 'compare',
            'seller', 'auth', 'order-success',
        ] as $blocked) {
            if ($path === $blocked || str_starts_with($path, $blocked.'/')) {
                return false;
            }
        }

        return true;
    }

    private function ttl(): int
    {
        return max(0, (int) ShopSetting::get('performance.page_cache_ttl', 300));
    }

    private function storeId(): int
    {
        return (int) (app(StoreContext::class)->id() ?: 1);
    }

    private static function epochKey(int $storeId): string
    {
        return 'wento.fpc.epoch.'.$storeId;
    }

    private function cacheKey(Request $request, int $storeId): string
    {
        $epoch = (int) Cache::get(self::epochKey($storeId), 1);
        $locale = app()->getLocale();
        $currency = (string) ($request->cookie('wento_currency') ?: '');

        return 'wento.fpc.'.$storeId.'.e'.$epoch.'.'.$locale.'.'.$currency.'.'.md5($request->fullUrl());
    }

    private function surrogateKeys(Request $request, int $storeId): string
    {
        $path = trim($request->path(), '/');
        $surface = $path === '' ? 'home' : explode('/', $path)[0];

        return "wento-fpc store-{$storeId} surface-{$surface}";
    }
}
