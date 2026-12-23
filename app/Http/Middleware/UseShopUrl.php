<?php

namespace App\Http\Middleware;

use App\Domain\Installer\Models\ShopUrl;
use App\Domain\Store\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class UseShopUrl
{
    /**
     * @param  string|null  $mode  "root" only fixes the root URL (API group); the web group also syncs the shop URL row.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        self::forceRootUrl($request);

        if ($mode !== 'root' && config('wento.installed') && ! $request->is('install') && ! $request->is('install/*')) {
            try {
                $context = app(StoreContext::class);
                if (! $context->enabled()) {
                    ShopUrl::syncFromRequest($request);
                }
            } catch (Throwable) {
                // shop_urls / stores may not exist yet on an older database.
            }
        }

        return $next($request);
    }

    /**
     * Security: links in emails (password reset, support notifications) are built with url().
     * Use the matched shop URL or a trusted Host; never an unknown request Host.
     */
    public static function forceRootUrl(Request $request): void
    {
        $root = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');
        $matched = $request->attributes->get('wento.shop_url');
        if ($matched instanceof ShopUrl) {
            URL::forceRootUrl($matched->root());
        } elseif ($root !== '' && (! config('wento.installed') || ShopUrl::requestHostTrusted($request))) {
            // Before install there is no configured URL yet; the wizard runs on whatever host serves it.
            URL::forceRootUrl($root);
        } else {
            // Security: unknown Host header; build links from the configured URL, never the request.
            $configured = rtrim((string) config('app.url'), '/');
            if ($configured !== '') {
                URL::forceRootUrl($configured);
            }
        }
    }
}
