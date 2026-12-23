<?php

namespace App\Domain\Plugin;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only client for the public extension marketplace website.
 *
 * The marketplace is itself a WentoCart shop, so its public storefront API
 * (GET /api/v1/store/products, /api/v1/store/categories) lists every extension.
 * Calls happen only when an admin opens Extensions → Browse marketplace. Only the
 * search text, category id and page number are sent; never shop or personal data.
 *
 * Every remote value is validated and reduced to plain text. Image and link URLs
 * must be http(s). Nothing here returns remote HTML.
 */
final class MarketplaceCatalogClient
{
    public const PER_PAGE = 24;

    /** Upper bound on pages fetched per category when building the sku → category map. */
    private const INDEX_MAX_PAGES = 5;

    /** Failed fetches are remembered briefly so an offline shop does not wait on every click. */
    private const FAILURE_TTL_SECONDS = 120;

    public function enabled(): bool
    {
        return (bool) config('wento.marketplace.browse', true) && $this->baseUrl() !== '';
    }

    /**
     * Marketplace website root, or '' when the configured value is not an http(s) URL.
     */
    public function baseUrl(): string
    {
        $url = rtrim(trim((string) config('wento.marketplace.url', '')), '/');

        return self::safeUrl($url) ?? '';
    }

    /**
     * One page of marketplace listings.
     *
     * @return array{
     *     ok: bool,
     *     items: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     last_page: int,
     *     categories: list<array{id: int, name: string, slug: string}>,
     *     website: string
     * }
     */
    public function browse(string $query = '', ?int $categoryId = null, int $page = 1): array
    {
        $query = self::cleanQuery($query);
        $categoryId = $categoryId !== null && $categoryId > 0 ? $categoryId : null;
        $page = max(1, min(1000, $page));

        $empty = [
            'ok' => false,
            'items' => [],
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => 0,
            'last_page' => 1,
            'categories' => [],
            'website' => $this->baseUrl(),
        ];
        if (! $this->enabled()) {
            return $empty;
        }

        $categories = $this->categories();
        $listing = $this->listing($query, $categoryId, $page);
        if ($listing === null) {
            return array_merge($empty, ['categories' => $categories]);
        }

        $byId = [];
        foreach ($categories as $category) {
            $byId[$category['id']] = $category;
        }
        $index = $categoryId !== null ? [] : $this->categoryIndex($categories);

        $items = [];
        foreach ($listing['items'] as $item) {
            $category = $categoryId !== null
                ? ($byId[$categoryId] ?? null)
                : ($byId[$index[$item['sku']] ?? 0] ?? null);
            $item['category'] = $category['name'] ?? null;
            $item['category_slug'] = ($category['slug'] ?? '') !== '' ? $category['slug'] : null;
            // Themes install from Design → Themes, not from Extensions.
            $item['kind'] = ($category['slug'] ?? '') === 'themes' ? 'theme' : 'extension';
            $items[] = $item;
        }

        return [
            'ok' => true,
            'items' => $items,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $listing['total'],
            'last_page' => max(1, (int) ceil($listing['total'] / self::PER_PAGE)),
            'categories' => $categories,
            'website' => $this->baseUrl(),
        ];
    }

    /**
     * Leaf categories of the marketplace (for the filter), cached.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function categories(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $cached = $this->remember('categories', function (): ?array {
            $response = $this->get('/api/v1/store/categories', ['per_page' => 100]);
            $data = $response?->json();
            if (! is_array($data) || ! array_is_list($data)) {
                return null;
            }

            $out = [];
            foreach ($data as $row) {
                $category = self::normaliseCategory($row);
                // A parent category (for example "Extensions") only groups the others.
                if ($category === null || (is_array($row['children'] ?? null) && $row['children'] !== [])) {
                    continue;
                }
                $out[$category['id']] = $category;
            }

            return array_values($out);
        });

        return is_array($cached) ? $cached : [];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}|null
     */
    private function listing(string $query, ?int $categoryId, int $page): ?array
    {
        $params = ['per_page' => self::PER_PAGE, 'page' => $page];
        if ($query !== '') {
            $params['q'] = $query;
        }
        if ($categoryId !== null) {
            $params['category_id'] = $categoryId;
        }

        $key = 'list:'.md5(json_encode($params));

        return $this->remember($key, function () use ($params): ?array {
            $response = $this->get('/api/v1/store/products', $params);
            $data = $response?->json();
            if (! is_array($data) || ! array_is_list($data)) {
                return null;
            }

            $items = [];
            foreach ($data as $row) {
                $item = $this->normaliseProduct($row);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $total = self::headerInt($response, 'X-Total-Count');
            if ($total === null || $total < count($items)) {
                $total = ($params['page'] - 1) * self::PER_PAGE + count($items);
            }

            return ['items' => $items, 'total' => min($total, 100000)];
        });
    }

    /**
     * sku → category id for the "all categories" view (the listing API has no category field).
     *
     * @param  list<array{id: int, name: string, slug: string}>  $categories
     * @return array<string, int>
     */
    private function categoryIndex(array $categories): array
    {
        if ($categories === []) {
            return [];
        }

        $index = $this->remember('category-index', function () use ($categories): ?array {
            $map = [];
            $pending = [];
            foreach ($categories as $category) {
                $pending[] = [$category, 1];
            }

            while ($pending !== []) {
                try {
                    $responses = Http::pool(function (Pool $pool) use ($pending) {
                        $out = [];
                        foreach ($pending as [$category, $page]) {
                            $out[] = $this->request($pool->as($category['id'].':'.$page))
                                ->get($this->baseUrl().'/api/v1/store/products', [
                                    'per_page' => 100,
                                    'page' => $page,
                                    'category_id' => $category['id'],
                                ]);
                        }

                        return $out;
                    });
                } catch (Throwable) {
                    break;
                }

                $next = [];
                foreach ($pending as [$category, $page]) {
                    $response = $responses[$category['id'].':'.$page] ?? null;
                    if (! $response instanceof Response || ! $response->successful()) {
                        continue;
                    }
                    $data = $response->json();
                    if (! is_array($data) || ! array_is_list($data)) {
                        continue;
                    }
                    foreach ($data as $row) {
                        $sku = is_array($row) ? self::cleanSku($row['sku'] ?? null) : null;
                        if ($sku !== null && ! isset($map[$sku])) {
                            $map[$sku] = $category['id'];
                        }
                    }
                    $pages = self::headerInt($response, 'X-Total-Pages') ?? 1;
                    if ($page === 1) {
                        for ($p = 2; $p <= min($pages, self::INDEX_MAX_PAGES); $p++) {
                            $next[] = [$category, $p];
                        }
                    }
                }
                $pending = $next;
            }

            return $map;
        });

        return is_array($index) ? $index : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normaliseProduct(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }
        $id = $row['id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            return null;
        }
        $sku = self::cleanSku($row['sku'] ?? null);
        $name = self::plainText($row['name'] ?? null, 120);
        if ($sku === null || $name === '') {
            return null;
        }
        if (array_key_exists('status', $row) && $row['status'] === false) {
            return null;
        }

        $price = $row['price'] ?? 0;
        $price = is_int($price) || is_float($price) ? max(0.0, (float) $price) : 0.0;
        $special = $row['specialPrice'] ?? null;
        if ((is_int($special) || is_float($special)) && $special >= 0 && $special < $price) {
            $price = (float) $special;
        }
        $formatted = self::plainText($row['formattedPrice'] ?? null, 32);

        $slug = is_string($row['slug'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{0,190}$/', $row['slug']) === 1
            ? $row['slug']
            : null;

        return [
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'short_description' => self::plainText($row['shortDescription'] ?? null, 300),
            'price' => $price,
            'free' => $price <= 0.0,
            'price_label' => $price <= 0.0 ? null : ($formatted !== '' ? $formatted : number_format($price, 2)),
            'image' => self::safeUrl($row['baseImageUrl'] ?? null),
            'url' => $slug !== null ? $this->baseUrl().'/'.$id.'-'.$slug : $this->baseUrl().'/',
        ];
    }

    /**
     * @return array{id: int, name: string, slug: string}|null
     */
    private static function normaliseCategory(mixed $row): ?array
    {
        if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] <= 0) {
            return null;
        }
        if (array_key_exists('status', $row) && in_array($row['status'], [0, false], true)) {
            return null;
        }
        $translation = is_array($row['translation'] ?? null) ? $row['translation'] : [];
        $name = self::plainText($translation['name'] ?? ($row['name'] ?? null), 60);
        $slug = $translation['slug'] ?? ($row['slug'] ?? '');
        $slug = is_string($slug) && preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $slug) === 1 ? $slug : '';
        if ($name === '') {
            return null;
        }

        return ['id' => $row['id'], 'name' => $name, 'slug' => $slug];
    }

    private function get(string $path, array $params): ?Response
    {
        try {
            $response = $this->request(Http::getFacadeRoot())->get($this->baseUrl().$path, $params);
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? $response : null;
    }

    /**
     * Same options for single and pooled requests: short timeout, JSON, no cookies or shop identity.
     */
    private function request(mixed $factory): mixed
    {
        return $factory
            ->timeout(max(1, (int) config('wento.marketplace.browse_timeout', 5)))
            ->connectTimeout(3)
            ->acceptJson()
            ->withUserAgent('WentoCart-Admin')
            ->withOptions(['allow_redirects' => ['max' => 2, 'protocols' => ['https', 'http']]]);
    }

    /**
     * Cache a successful result for browse_cache_minutes; remember a failure only briefly.
     */
    private function remember(string $key, callable $fetch): ?array
    {
        $cacheKey = 'wento:marketplace-browse:'.md5($this->baseUrl()).':'.$key;
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit['ok'] ? $hit['data'] : null;
        }

        try {
            $data = $fetch();
        } catch (Throwable) {
            $data = null;
        }

        if (is_array($data)) {
            $minutes = max(1, (int) config('wento.marketplace.browse_cache_minutes', 360));
            Cache::put($cacheKey, ['ok' => true, 'data' => $data], now()->addMinutes($minutes));

            return $data;
        }

        Cache::put($cacheKey, ['ok' => false, 'data' => null], now()->addSeconds(self::FAILURE_TTL_SECONDS));

        return null;
    }

    private static function headerInt(Response $response, string $name): ?int
    {
        $value = trim($response->header($name));

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    public static function cleanQuery(string $query): string
    {
        $query = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query) ?? '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $query) ?? ''), 0, 80);
    }

    public static function cleanSku(mixed $sku): ?string
    {
        if (! is_string($sku)) {
            return null;
        }
        $sku = strtolower(trim($sku));

        return preg_match('/^[a-z0-9][a-z0-9_.\/-]{0,99}$/', $sku) === 1 ? $sku : null;
    }

    /**
     * Remote text → plain text: tags removed, entities decoded, whitespace collapsed.
     */
    public static function plainText(mixed $value, int $max): string
    {
        if (! is_string($value)) {
            return '';
        }
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1)).'…';
        }

        return $text;
    }

    /**
     * Absolute http(s) URL with a host and no credentials, or null.
     */
    public static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2048) {
            return null;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }
}
