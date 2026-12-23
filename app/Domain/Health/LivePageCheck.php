<?php

namespace App\Domain\Health;

use App\Domain\Localization\Models\Language;
use App\Domain\Seo\StorefrontStructuredData;
use App\Domain\Settings\ShopSetting;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Store Health: load the shop's own pages over HTTP, the way a visitor or a search
 * crawler gets them, and read what the active theme really outputs.
 *
 * Nothing is estimated: a value is either measured from a real response or left out.
 * Requests only ever go to the shop's own APP_URL.
 */
class LivePageCheck
{
    public const USER_AGENT = 'WentoCart-StoreHealth/1.1 (+self-check)';

    /** Sitemap index files: follow at most this many child sitemaps. */
    protected const MAX_CHILD_SITEMAPS = 25;

    /** Compare at most this many enabled products against the sitemap. */
    protected const MAX_PRODUCTS = 5000;

    /**
     * @return array{
     *   reachable: bool,
     *   error: ?string,
     *   base: string,
     *   pages: list<array<string, mixed>>,
     *   robots: ?array{status: int, blocks_all: bool, sitemaps: list<string>},
     *   sitemap: ?array{url: string, status: int, urls: int, error: ?string, missing_products: int, missing_samples: list<string>, checked_products: int}
     * }
     */
    public function run(): array
    {
        $base = rtrim((string) config('app.url'), '/');
        $out = ['reachable' => false, 'error' => null, 'base' => $base, 'pages' => [], 'robots' => null, 'sitemap' => null];
        if (! preg_match('#^https?://#i', $base)) {
            $out['error'] = 'APP_URL is not set to the shop address.';

            return $out;
        }

        foreach ($this->targets() as $type => $path) {
            $page = $this->page($base, $type, $path);
            if ($type === 'home' && $page['error'] !== null) {
                $out['error'] = $page['error'];

                return $out;
            }
            $out['pages'][] = $page;
        }
        $out['reachable'] = true;
        $out['robots'] = $this->robots($base);
        $out['sitemap'] = $this->sitemap($base, $out['robots']['sitemaps'] ?? []);

        return $out;
    }

    /**
     * One enabled page of each kind, by its public URL.
     *
     * @return array<string, string> type => path below APP_URL ('' for home)
     */
    protected function targets(): array
    {
        $targets = ['home' => ''];
        $locale = $this->locale();
        foreach (['category' => 'categories', 'product' => 'products', 'cms' => 'cms_pages'] as $type => $table) {
            try {
                if (! Schema::hasTable('url_rewrites') || ! Schema::hasTable($table)) {
                    continue;
                }
                $query = DB::table('url_rewrites')
                    ->join($table, $table.'.id', '=', 'url_rewrites.entity_id')
                    ->where('url_rewrites.entity_type', $type)
                    ->where('url_rewrites.language_code', $locale)
                    ->orderBy('url_rewrites.id');
                if (Schema::hasColumn($table, 'is_enabled')) {
                    $query->where($table.'.is_enabled', true);
                }
                if ($table === 'cms_pages' && Schema::hasColumn('cms_pages', 'status')) {
                    $query->where('cms_pages.status', 'published');
                }
                $path = $query->value('url_rewrites.request_path');
                if (is_string($path) && trim($path, '/') !== '') {
                    $targets[$type] = $this->publicPath(trim($path, '/'), $locale);
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $targets;
    }

    /**
     * @return array<string, mixed>
     */
    protected function page(string $base, string $type, string $path): array
    {
        $page = [
            'type' => $type, 'path' => '/'.$path, 'status' => 0, 'ms' => null, 'bytes' => 0, 'error' => null,
            'title' => null, 'description' => null, 'canonical' => null, 'robots' => null,
            'h1' => 0, 'images' => 0, 'images_without_alt' => 0,
            'product_schema' => false, 'viewport' => false, 'lang' => false, 'google_fonts' => false,
        ];
        $started = microtime(true);
        try {
            $response = $this->client()->get($base.'/'.$path);
        } catch (Throwable $e) {
            $page['error'] = $this->shortError($e);

            return $page;
        }
        $page['ms'] = (int) round((microtime(true) - $started) * 1000);
        $page['status'] = $response->status();
        $html = (string) $response->body();
        $page['bytes'] = strlen($html);
        if ($html === '' || ! str_contains(strtolower((string) $response->header('Content-Type')), 'html')) {
            return $page;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($dom);

        $title = $xpath->query('//head/title')->item(0)?->textContent;
        $page['title'] = $title !== null ? trim(preg_replace('/\s+/u', ' ', $title) ?? '') : null;
        $page['description'] = $this->attr($xpath, '//meta[translate(@name,"DESCRIPTION","description")="description"]', 'content');
        $page['canonical'] = $this->attr($xpath, '//link[translate(@rel,"CANONICAL","canonical")="canonical"]', 'href');
        $page['robots'] = $this->attr($xpath, '//meta[translate(@name,"ROBOTS","robots")="robots"]', 'content');
        $page['viewport'] = $this->attr($xpath, '//meta[translate(@name,"VIEWPORT","viewport")="viewport"]', 'content') !== null;
        $page['lang'] = trim((string) $xpath->query('//html')->item(0)?->getAttribute('lang')) !== '';
        $page['h1'] = $xpath->query('//h1')->length;
        $images = $xpath->query('//img');
        $page['images'] = $images->length;
        foreach ($images as $img) {
            // alt="" is fine for decorative images; a missing alt attribute is not.
            if (! $img->hasAttribute('alt')) {
                $page['images_without_alt']++;
            }
        }
        $page['google_fonts'] = str_contains($html, 'fonts.googleapis.com');
        $meta = fn (string $attr, string $name) => $this->attr($xpath, '//meta[@'.$attr.'="'.$name.'"]', 'content');
        $page['social'] = [
            'og_title' => $meta('property', 'og:title'),
            'og_description' => $meta('property', 'og:description'),
            'og_image' => $meta('property', 'og:image'),
            'og_url' => $meta('property', 'og:url'),
            'og_type' => $meta('property', 'og:type'),
            'site_name' => $meta('property', 'og:site_name'),
            'twitter_card' => $meta('name', 'twitter:card'),
        ];
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode((string) $script->textContent, true);
            if (is_array($data) && $this->hasProductOffer($data)) {
                $page['product_schema'] = true;
                break;
            }
        }

        return $page;
    }

    /**
     * Search and social preview of one storefront page: what the page really sends
     * (title, description, Open Graph tags) and whether its share image loads.
     * Only addresses on this shop are loaded.
     *
     * @return array<string, mixed>
     */
    public function preview(string $input): array
    {
        $base = rtrim((string) config('app.url'), '/');
        $input = trim($input);
        if (preg_match('#^https?://#i', $input)) {
            if (! $this->sameHost($base, $input)) {
                return ['error' => 'Only pages of this shop can be previewed.'];
            }
            $basePath = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
            $path = (string) parse_url($input, PHP_URL_PATH);
            if ($basePath !== '' && str_starts_with($path, $basePath)) {
                $path = substr($path, strlen($basePath));
            }
            $query = parse_url($input, PHP_URL_QUERY);
            $input = $path.(is_string($query) && $query !== '' ? '?'.$query : '');
        }
        if (str_starts_with($input, '//') || str_contains($input, '\\')) {
            return ['error' => 'Enter a page address of this shop, for example /1-electronics.'];
        }
        $path = ltrim($input, '/');
        $page = $this->page($base, 'page', $path);
        $page['url'] = $base.'/'.$path;
        $page['image'] = null;
        $image = $page['social']['og_image'] ?? null;
        if (is_string($image) && $image !== '') {
            $page['image'] = $this->imageCheck($base, $image);
        }

        return $page;
    }

    /** Public path of a product page, or null when it has no URL in the default language. */
    public function productPath(int $productId): ?string
    {
        try {
            $locale = $this->locale();
            $path = DB::table('url_rewrites')->where('entity_type', 'product')->where('entity_id', $productId)
                ->where('language_code', $locale)->orderBy('id')->value('request_path');

            return is_string($path) && trim($path, '/') !== '' ? '/'.$this->publicPath(trim($path, '/'), $locale) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{url: string, status: int, width: ?int, height: ?int, bytes: int, error: ?string}
     */
    protected function imageCheck(string $base, string $url): array
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $url = (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $base).$url;
        }
        $out = ['url' => $url, 'status' => 0, 'width' => null, 'height' => null, 'bytes' => 0, 'error' => null];
        if (! preg_match('#^https?://#i', $url)) {
            $out['error'] = 'The share image address is not a full URL, so Facebook and WhatsApp cannot load it.';

            return $out;
        }
        // Shop images live on the shop or a public CDN; never load private addresses.
        if (! $this->sameHost($base, $url) && ! PageSpeedCheck::isPublicUrl($url)) {
            $out['error'] = 'The share image is on a private address that social sites cannot load.';

            return $out;
        }
        try {
            $response = $this->client()->timeout(15)->get($url);
            $out['status'] = $response->status();
            $body = (string) $response->body();
            $out['bytes'] = strlen($body);
            if (! $response->successful()) {
                $out['error'] = 'The share image answers HTTP '.$response->status().'.';

                return $out;
            }
            $size = $body !== '' && strlen($body) <= 15 * 1024 * 1024 ? @getimagesizefromstring($body) : false;
            if (is_array($size)) {
                [$out['width'], $out['height']] = [(int) $size[0], (int) $size[1]];
            } elseif (! str_contains(strtolower((string) $response->header('Content-Type')), 'svg')) {
                $out['error'] = 'The share image could not be read as an image.';
            }
        } catch (Throwable $e) {
            $out['error'] = 'The share image did not load: '.$this->shortError($e);
        }

        return $out;
    }

    /**
     * @return array{status: int, blocks_all: bool, sitemaps: list<string>}|null
     */
    protected function robots(string $base): ?array
    {
        try {
            $response = $this->client()->get($base.'/robots.txt');
        } catch (Throwable) {
            return null;
        }
        $result = ['status' => $response->status(), 'blocks_all' => false, 'sitemaps' => []];
        if (! $response->successful()) {
            return $result;
        }

        $agents = [];
        $inRules = false;
        foreach (preg_split('/\r\n|\r|\n/', (string) $response->body()) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'sitemap') {
                $result['sitemaps'][] = $value;

                continue;
            }
            if ($field === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);

                continue;
            }
            $inRules = true;
            if ($field === 'disallow' && $value === '/' && in_array('*', $agents, true)) {
                $result['blocks_all'] = true;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $declared  Sitemap: lines from robots.txt
     * @return array{url: string, status: int, urls: int, error: ?string, missing_products: int, missing_samples: list<string>, checked_products: int}
     */
    protected function sitemap(string $base, array $declared): array
    {
        $url = $base.'/sitemap.xml';
        foreach ($declared as $candidate) {
            if ($this->sameHost($base, $candidate)) {
                $url = $candidate;
                break;
            }
        }
        $result = ['url' => $url, 'status' => 0, 'urls' => 0, 'error' => null, 'missing_products' => 0, 'missing_samples' => [], 'checked_products' => 0];

        $locs = [];
        try {
            $response = $this->client()->get($url);
            $result['status'] = $response->status();
            if (! $response->successful()) {
                $result['error'] = 'The sitemap returned HTTP '.$response->status().'.';

                return $result;
            }
            $body = (string) $response->body();
            if (stripos($body, '<sitemapindex') !== false) {
                foreach (array_slice($this->locs($body), 0, self::MAX_CHILD_SITEMAPS) as $child) {
                    if (! $this->sameHost($base, $child)) {
                        continue;
                    }
                    $part = $this->client()->get($child);
                    if ($part->successful()) {
                        array_push($locs, ...$this->locs((string) $part->body()));
                    }
                }
            } else {
                $locs = $this->locs($body);
            }
        } catch (Throwable $e) {
            $result['error'] = $this->shortError($e);

            return $result;
        }

        $result['urls'] = count($locs);
        if ($locs === []) {
            $result['error'] = 'The sitemap has no URLs.';

            return $result;
        }

        if (ShopSetting::bool('seo.sitemap_include_products', true)) {
            $listed = [];
            foreach ($locs as $loc) {
                $listed[$this->normalPath($loc)] = true;
            }
            foreach ($this->productPaths() as $path) {
                $result['checked_products']++;
                if (! isset($listed[$this->normalPath($base.'/'.$path)])) {
                    $result['missing_products']++;
                    if (count($result['missing_samples']) < 5) {
                        $result['missing_samples'][] = '/'.$path;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Public paths of enabled products in the default language.
     *
     * @return list<string>
     */
    protected function productPaths(): array
    {
        try {
            $locale = $this->locale();

            return DB::table('url_rewrites')
                ->join('products', 'products.id', '=', 'url_rewrites.entity_id')
                ->where('url_rewrites.entity_type', 'product')
                ->where('url_rewrites.language_code', $locale)
                ->where('products.is_enabled', true)
                ->orderBy('url_rewrites.id')
                ->limit(self::MAX_PRODUCTS)
                ->pluck('url_rewrites.request_path')
                ->map(fn ($p) => $this->publicPath(trim((string) $p, '/'), $locale))
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    protected function locs(string $xml): array
    {
        preg_match_all('#<loc>\s*(.*?)\s*</loc>#is', $xml, $m);

        return array_map(fn ($loc) => html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1]);
    }

    protected function normalPath(string $url): string
    {
        return rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
    }

    protected function publicPath(string $path, string $locale): string
    {
        $url = StorefrontStructuredData::publicUrl($path, $locale);
        $base = rtrim((string) config('app.url'), '/');

        return ltrim(str_starts_with($url, $base) ? substr($url, strlen($base)) : (string) parse_url($url, PHP_URL_PATH), '/');
    }

    protected function sameHost(string $base, string $url): bool
    {
        return strcasecmp((string) parse_url($base, PHP_URL_HOST), (string) parse_url($url, PHP_URL_HOST)) === 0;
    }

    protected function locale(): string
    {
        try {
            return Language::defaultCode();
        } catch (Throwable) {
            return (string) config('app.locale', 'en');
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    protected function hasProductOffer(array $data): bool
    {
        $type = $data['@type'] ?? null;
        if ((is_string($type) && strcasecmp($type, 'Product') === 0) || (is_array($type) && in_array('Product', $type, true))) {
            return ! empty($data['offers']);
        }
        foreach ($data as $value) {
            if (is_array($value) && $this->hasProductOffer($value)) {
                return true;
            }
        }

        return false;
    }

    protected function attr(DOMXPath $xpath, string $query, string $attribute): ?string
    {
        $node = $xpath->query($query)->item(0);
        if (! $node instanceof \DOMElement || ! $node->hasAttribute($attribute)) {
            return null;
        }

        return trim($node->getAttribute($attribute));
    }

    protected function client(): PendingRequest
    {
        return Http::timeout(20)
            ->connectTimeout(5)
            ->withoutRedirecting()
            ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,application/xml;q=0.9,*/*;q=0.8']);
    }

    protected function shortError(Throwable $e): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '');

        return mb_substr($message !== '' ? $message : class_basename($e), 0, 200);
    }
}
