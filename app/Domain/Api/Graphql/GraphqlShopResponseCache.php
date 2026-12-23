<?php

namespace App\Domain\Api\Graphql;

use App\Domain\Catalog\Services\StorefrontCatalogCache;
use App\Domain\Store\StoreContext;
use GraphQL\Error\SyntaxError;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Short-TTL cache for anonymous Shop GraphQL catalog reads.
 * Response cache for headless clients. No edge proxy required.
 * Also emits Cache-Control / ETag / Vary so CDNs and clients can short-circuit with 304.
 */
final class GraphqlShopResponseCache
{
    public const TTL_SECONDS = 60;

    public const HEADER = 'X-Wento-GQL-Cache';

    /**
     * Root query fields whose answer is the same for every anonymous visitor (catalog,
     * CMS, store settings). Anything tied to a cart, session or checkout is never cached.
     */
    private const CACHEABLE_ROOT_FIELDS = [
        '__typename',
        'shop', 'product', 'productByUrl', 'productBySku', 'productBySkU', 'products', 'productsConnection',
        'attributes', 'attribute', 'categoryAttributeFilters',
        'categories', 'categoriesConnection', 'treeCategories', 'homeCategories',
        'productReviews', 'reviews', 'bookingProducts',
        'countries', 'countriesList', 'locales', 'localesList', 'currencies', 'currenciesList',
        'stores', 'storesList', 'store', 'defaultStore', 'storeSettings', 'storeConfig', 'configuration',
        'theme', 'homeModules', 'homeModule', 'sections', 'section', 'cmsPages', 'cmsPage',
    ];

    /**
     * Security: only read-only catalog queries are shared between visitors. The old check
     * (substring "mutation", any guest query) cached checkout steps, so one guest's
     * addresses, phone and cart token were served to the next guest for 60 seconds.
     */
    public static function eligible(Request $request, string $query): bool
    {
        if (Auth::guard('customer')->check()) {
            return false;
        }
        try {
            $document = Parser::parse($query);
        } catch (SyntaxError) {
            return false;
        }
        foreach ($document->definitions as $definition) {
            if ($definition instanceof OperationDefinitionNode && $definition->operation !== 'query') {
                return false;
            }
        }
        $fields = AdminGraphqlFieldPermissions::rootFields($document, null);
        if ($fields === []) {
            return false;
        }

        return array_diff($fields, self::CACHEABLE_ROOT_FIELDS) === [];
    }

    public static function key(Request $request, string $query, ?array $variables, ?string $operation): string
    {
        $locale = app()->getLocale();
        // Security: the schema prices with the currency SetLocale resolved (X-Wento-Currency,
        // ?currency=, currency_code or the wento_currency cookie). The old key only looked at
        // the header attribute / session, so cookie and query currencies shared one entry.
        $resolved = app()->bound('wento.currency') ? app('wento.currency') : '';
        $currency = strtoupper(is_string($resolved) ? $resolved : '')
            .'|'.(string) $request->attributes->get('wento.currency', '');
        $storeKey = (string) $request->attributes->get('wento.store', '');
        try {
            $storeId = (int) app(StoreContext::class)->id();
        } catch (\Throwable) {
            $storeId = 0;
        }
        $storefront = (string) $request->header('X-STOREFRONT-KEY', '');

        return 'gql.shop.'.hash('xxh128', json_encode([
            'q' => $query,
            'v' => $variables ?? [],
            'o' => $operation ?? '',
            'l' => $locale,
            'c' => $currency,
            'st' => $storeKey,
            'sid' => $storeId,
            'h' => $request->getSchemeAndHttpHost(),
            'k' => substr(hash('sha256', $storefront), 0, 16),
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     * @return array{0: array<string, mixed>, 1: string}
     */
    public static function remember(Request $request, string $query, ?array $variables, ?string $operation, callable $callback): array
    {
        if (! self::eligible($request, $query)) {
            return [$callback(), 'BYPASS'];
        }

        $suffix = self::key($request, $query, $variables, $operation);
        // The catalog cache keeps entries in its own store (not the default one), so a hit is
        // detected by whether the callback ran rather than by asking the default store.
        $hit = true;
        $payload = StorefrontCatalogCache::remember($suffix, self::TTL_SECONDS, function () use (&$hit, $callback) {
            $hit = false;

            return $callback();
        });

        return [$payload, $hit ? 'HIT' : 'MISS'];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function applyHttpCacheHeaders(JsonResponse $response, Request $request, string $query, array $payload, string $cacheState): JsonResponse
    {
        if ($cacheState === 'BYPASS' || ! self::eligible($request, $query)) {
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        $etag = '"'.hash('xxh128', json_encode($payload, JSON_UNESCAPED_UNICODE)).'"';
        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', 'public, max-age='.self::TTL_SECONDS.', stale-while-revalidate=30');
        $response->headers->set('Vary', 'Accept-Encoding, Cookie, X-STOREFRONT-KEY, X-Wento-Locale, X-Wento-Currency, X-Store');

        $clientEtag = trim((string) $request->header('If-None-Match', ''));
        if ($clientEtag !== '' && hash_equals($etag, $clientEtag)) {
            return response()->json(null, 304)
                ->header(self::HEADER, $cacheState)
                ->header('ETag', $etag)
                ->header('Cache-Control', 'public, max-age='.self::TTL_SECONDS.', stale-while-revalidate=30')
                ->header('Vary', 'Accept-Encoding, Cookie, X-STOREFRONT-KEY, X-Wento-Locale, X-Wento-Currency, X-Store');
        }

        return $response;
    }
}
