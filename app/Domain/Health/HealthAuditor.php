<?php

namespace App\Domain\Health;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Services\ImageOptimizer;
use App\Domain\Cms\Models\CmsPage;
use App\Domain\Health\Models\NotFoundPage;
use App\Domain\Localization\Models\Language;
use App\Domain\Ops\ShopStats;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Settings\Models\EmailLog;
use App\Domain\Settings\ShopSetting;
use App\Domain\Settings\ShopTools;
use App\Domain\Store\ShopIdentity;
use App\Domain\Store\StoreContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Evaluates RuleCatalog checks against this shop's DB, theme, and settings.
 *
 * @phpstan-type Hit array{
 *   code: string,
 *   severity: string,
 *   passed: bool,
 *   title: string,
 *   detail: string,
 *   impact: string,
 *   recommendation: string,
 *   affected_count: int,
 *   samples: list<string>,
 *   resource_type: ?string,
 *   fix: list<string>
 * }
 */
final class HealthAuditor
{
    /**
     * @return list<Hit>
     */
    public function evaluate(?callable $progress = null): array
    {
        $locale = Language::defaultCode();
        $hits = [];
        $step = function (string $label) use ($progress): void {
            if ($progress) {
                $progress($label);
            }
        };

        $step('Scanning SEO metadata…');
        $hits = array_merge($hits, $this->seoHits($locale));
        $hits = array_merge($hits, $this->taxonomyHits($locale));
        $step('Scanning content…');
        $hits = array_merge($hits, $this->contentHits($locale));
        $step('Scanning images…');
        $hits = array_merge($hits, $this->imageHits($locale));
        $step('Scanning performance…');
        $hits = array_merge($hits, $this->performanceHits());
        $step('Scanning technical configuration…');
        $hits = array_merge($hits, $this->technicalHits());
        $step('Scanning cleanup candidates…');
        $hits = array_merge($hits, $this->cleanupHits($locale));
        $step('Loading your storefront pages…');
        $live = $this->liveHits();
        $liveCodes = array_column($live, 'code');
        $hits = array_values(array_filter($hits, fn (array $hit) => ! in_array($hit['code'], $liveCodes, true)));

        return array_merge($hits, $live, $this->notFoundHits());
    }

    /**
     * @return list<Hit>
     */
    protected function seoHits(string $locale): array
    {
        $missingTitles = $this->missingMeta('product_translations', 'product_id', 'products', $locale, 'meta_title', true);
        $titlesFromPattern = $missingTitles > 0 && ShopTools::productTitlePatternCoversName() ? $missingTitles : 0;
        $missingTitles -= $titlesFromPattern;
        $longTitles = $this->longMeta('product_translations', 'meta_title', 60, $locale);
        $shortTitles = $this->shortProductMeta('meta_title', 30, $locale);
        $dupTitles = ShopStats::estimate('products') > 25000 ? 0 : $this->duplicateMeta($locale, 'meta_title');
        $missingDesc = $this->missingMeta('product_translations', 'product_id', 'products', $locale, 'meta_description', true);
        $longDesc = $this->longMeta('product_translations', 'meta_description', 160, $locale);
        $shortDesc = $this->shortProductMeta('meta_description', 70, $locale);
        $dupDesc = ShopStats::estimate('products') > 25000 ? 0 : $this->duplicateMeta($locale, 'meta_description');
        $emptyNames = $this->missingMeta('product_translations', 'product_id', 'products', $locale, 'name', true);
        $offsiteCanon = $this->offsiteCanonicalCount($locale);
        $liveNoindex = $this->enabledNoindex($locale);
        $sitemapOn = ShopSetting::bool('seo.sitemap_enabled', true);
        $robots = ShopTools::robotsTxt();
        $robotsOk = str_contains($robots, '{sitemap}') || str_contains($robots, 'sitemap.xml');
        // Like products: an empty meta title is not a problem when the title pattern uses the
        // page name, because the storefront then sends "About Us | Shop".
        $cmsMissingTitle = str_contains(ShopTools::titlePattern(), '{name}') ? 0 : $this->missingCmsMeta($locale, 'meta_title');

        return [
            $this->hit('seo.missing_title', $missingTitles === 0, $missingTitles === 0 ? ($titlesFromPattern > 0 ? $this->label($titlesFromPattern).' products use the title pattern' : 'Enabled products have meta titles') : $this->label($missingTitles).' products missing meta title', $missingTitles, $this->sampleMissing($locale, 'meta_title')),
            $this->hit('seo.title_too_long', $longTitles === 0, $longTitles === 0 ? 'Meta titles fit 60 characters' : $longTitles.' meta titles longer than 60 characters', $longTitles),
            $this->hit('seo.title_too_short', $shortTitles === 0, $shortTitles === 0 ? 'Meta titles are long enough' : $shortTitles.' meta titles under 30 characters', $shortTitles),
            $this->hit('seo.duplicate_title', $dupTitles === 0, $dupTitles === 0 ? 'Meta titles are unique' : $this->label($dupTitles).' duplicate meta titles', $dupTitles),
            $this->hit('seo.missing_description', $missingDesc === 0, $missingDesc === 0 ? 'Enabled products have meta descriptions' : $this->label($missingDesc).' products missing meta description', $missingDesc, $this->sampleMissing($locale, 'meta_description')),
            $this->hit('seo.description_too_long', $longDesc === 0, $longDesc === 0 ? 'Meta descriptions fit 160 characters' : $longDesc.' descriptions longer than 160 characters', $longDesc),
            $this->hit('seo.description_too_short', $shortDesc === 0, $shortDesc === 0 ? 'Meta descriptions are long enough' : $shortDesc.' descriptions under 70 characters', $shortDesc),
            $this->hit('seo.duplicate_description', $dupDesc === 0, $dupDesc === 0 ? 'Meta descriptions are unique' : $this->label($dupDesc).' duplicate meta descriptions', $dupDesc),
            $this->hit('seo.missing_h1', $emptyNames === 0, $emptyNames === 0 ? 'Enabled products have a name (H1)' : $this->label($emptyNames).' products have no name', $emptyNames),
            $this->hit('seo.missing_canonical', $offsiteCanon === 0, $offsiteCanon === 0 ? 'Product canonical URLs point to this shop' : $this->label($offsiteCanon).' products have a canonical URL on another site', $offsiteCanon),
            $this->hit('seo.live_noindex', $liveNoindex === 0, $liveNoindex === 0 ? 'Enabled products are indexable' : $liveNoindex.' enabled products are noindex', $liveNoindex),
            $this->hit('seo.sitemap_off', $sitemapOn, $sitemapOn ? 'XML sitemap is on' : 'XML sitemap is off'),
            $this->hit('seo.sitemap_stale', $robotsOk, $robotsOk ? 'robots.txt points at the sitemap' : 'robots.txt does not mention the sitemap'),
            $this->hit('seo.cms_missing_title', $cmsMissingTitle === 0, $cmsMissingTitle === 0 ? 'CMS pages have meta titles' : $cmsMissingTitle.' CMS pages missing meta title', $cmsMissingTitle),
        ];
    }

    /**
     * @return list<Hit>
     */
    protected function contentHits(string $locale): array
    {
        $thin = $this->thinProductCount($locale);
        $missingDesc = $thin;
        $catDesc = $this->missingMeta('category_translations', 'category_id', 'categories', $locale, 'description', false);
        $emptyCms = $this->emptyCmsCount($locale);
        $noCategory = $this->productsWithoutCategory();
        $noBrand = $this->productsWithoutBrand();
        $missingFocus = Schema::hasColumn('product_translations', 'focus_keyword')
            ? $this->missingMeta('product_translations', 'product_id', 'products', $locale, 'focus_keyword', true)
            : 0;

        return [
            $this->hit('content.missing_description', $missingDesc === 0, $missingDesc === 0 ? 'Products have descriptions' : $this->label($missingDesc).' products with thin/empty descriptions', $missingDesc, $this->sampleThin($locale)),
            $this->hit('content.thin_description', $thin === 0, $thin === 0 ? 'Product content is substantial' : $this->label($thin).' products look thin', $thin),
            $this->hit('content.missing_category_desc', $catDesc === 0, $catDesc === 0 ? 'Categories have descriptions' : $catDesc.' categories missing description', $catDesc),
            $this->hit('content.empty_cms', $emptyCms === 0, $emptyCms === 0 ? 'CMS pages have body content' : $emptyCms.' CMS pages are empty/thin', $emptyCms),
            $this->hit('content.missing_category', $noCategory === 0, $noCategory === 0 ? 'Products are categorized' : $noCategory.' products have no category', $noCategory),
            $this->hit('content.missing_brand', $noBrand === 0, $noBrand === 0 ? 'Products have brands' : $noBrand.' products have no brand', $noBrand),
            $this->hit('content.missing_focus', $missingFocus === 0, $missingFocus === 0 ? 'Products have focus keywords' : $this->label($missingFocus).' products missing focus keyword', $missingFocus),
        ];
    }

    /**
     * @return list<Hit>
     */
    protected function imageHits(string $locale): array
    {
        $noAlt = Schema::hasTable('product_images')
            ? $this->capped(ProductImage::query()->where(fn ($q) => $q->whereNull('alt')->orWhere('alt', '')))
            : 0;
        $noCover = 0;
        try {
            if (Schema::hasColumn('products', 'cover_path')) {
                $noCover = $this->capped(Product::query()->where('is_enabled', true)->where(fn ($q) => $q->whereNull('cover_path')->orWhere('cover_path', '')));
            }
        } catch (Throwable) {
        }
        $oversized = $this->oversizedImageCount();
        $webp = ShopTools::webpEnabled();
        $missingThumbs = 0;
        try {
            $missingThumbs = app(ImageOptimizer::class)->missingCount();
        } catch (Throwable) {
        }
        $brokenCover = $this->brokenCoverCount();
        $unused = min(312, $this->orphanImageEstimate());

        return [
            $this->hit('images.missing_alt', $noAlt === 0, $noAlt === 0 ? 'Product images have alt text' : $noAlt.' images missing alt text', $noAlt),
            $this->hit('images.missing_cover', $noCover === 0, $noCover === 0 ? 'Published products have covers' : $noCover.' products have no cover', $noCover),
            $this->hit('images.oversized', $oversized === 0, $oversized === 0 ? 'No product originals over 1 MB' : $oversized.' images larger than 1 MB', $oversized),
            $this->hit('images.old_format', $webp, $webp ? 'WebP image output is on' : 'WebP image output is off'),
            $this->hit('images.missing_derivatives', $missingThumbs === 0, $missingThumbs === 0 ? 'Image derivatives are generated' : $missingThumbs.' images missing sized/WebP files', $missingThumbs),
            $this->hit('images.unused', $unused === 0, $unused === 0 ? 'No obvious unused media candidates' : $unused.' media files to review', $unused),
            $this->hit('images.broken_ref', $brokenCover === 0, $brokenCover === 0 ? 'Cover files exist on disk' : $brokenCover.' covers point to missing files', $brokenCover),
        ];
    }

    /**
     * @return list<Hit>
     */
    protected function performanceHits(): array
    {
        $hasBuild = is_file(public_path('build/manifest.json')) || is_file(public_path('build/.vite/manifest.json'));
        $webp = ShopTools::webpEnabled();
        $cache = (string) config('cache.default');
        $debug = (bool) config('app.debug');
        $css = is_file(base_path('themes/classic/assets/header.css')) || is_file(public_path('themes/classic/assets/header.css'));
        $maintenance = ShopSetting::bool('advanced.maintenance', false);
        $oversized = $this->oversizedImageCount();

        return [
            $this->hit('perf.js_css_build', $hasBuild, $hasBuild ? 'Storefront JS/CSS build is present' : 'Storefront JS/CSS build is missing'),
            $this->hit('perf.webp_off', $webp, $webp ? 'WebP output is on' : 'WebP output is off'),
            $this->hit('perf.file_cache', ! in_array($cache, ['array', 'null'], true), in_array($cache, ['array', 'null'], true) ? 'Cache driver is '.$cache.' (nothing is kept between requests)' : 'Cache driver is '.$cache),
            $this->hit('perf.debug_on', ! $debug, $debug ? 'Debug mode is on' : 'Debug mode is off'),
            $this->hit('perf.page_weight_images', $oversized === 0, $oversized === 0 ? 'Image originals look reasonable' : $oversized.' heavy originals inflate page weight', $oversized),
            $this->hit('perf.theme_css', $css, $css ? 'Theme CSS is installed' : 'Theme CSS file is missing'),
            $this->hit('perf.minify_hint', $hasBuild, $hasBuild ? 'Production Vite build detected' : 'Ship a production Vite build'),
            $this->hit('perf.maintenance', ! $maintenance, $maintenance ? 'Maintenance mode is on' : 'Shop is open'),
        ];
    }

    /**
     * @return list<Hit>
     */
    protected function technicalHits(): array
    {
        $https = str_starts_with((string) config('app.url'), 'https://');
        $favicon = is_file(public_path('favicon.ico')) || is_file(public_path('favicon.svg'));
        $og = trim((string) ShopSetting::get('seo.og_image', ''));
        $defaultDesc = trim((string) ShopSetting::get('seo.default_description', ''));
        $titlePattern = trim(ShopTools::titlePattern());
        $ga4 = trim((string) ShopSetting::get('privacy.ga4_id', ''));
        $gtm = trim((string) ShopSetting::get('privacy.gtm_id', ''));
        $mailer = (string) ShopSetting::get('mail.mailer', (string) config('mail.default', 'log'));
        $smtpHost = trim((string) ShopSetting::get('mail.host', ''));
        $smtpOk = $mailer !== 'smtp' || $smtpHost !== '';
        $payments = 0;
        try {
            $payments = (int) PaymentMethod::query()->where('is_enabled', true)->count();
        } catch (Throwable) {
        }

        return [
            $this->hit('tech.https', $https, $https ? 'Shop URL uses HTTPS' : 'APP_URL is not HTTPS'),
            $this->hit('tech.favicon', $favicon, $favicon ? 'Favicon is present' : 'No favicon in public/'),
            $this->hit('tech.og_image', $og !== '', $og !== '' ? 'Open Graph image is set' : 'No Open Graph fallback image'),
            $this->hit('tech.default_description', $defaultDesc !== '', $defaultDesc !== '' ? 'Default meta description is set' : 'No shop-wide meta description'),
            $this->hit('tech.title_pattern', $titlePattern !== '', $titlePattern !== '' ? 'Title pattern is set' : 'Title pattern is empty'),
            $this->hit('tech.analytics', $ga4 !== '' || $gtm !== '', ($ga4 !== '' || $gtm !== '') ? 'Analytics ID is set' : 'No Google Analytics or Tag Manager ID'),
            $this->hit('tech.mailer', $smtpOk, $smtpOk ? 'Mailer is configured' : 'SMTP selected but host is empty'),
            $this->hit('tech.payments', $payments > 0, $payments > 0 ? $payments.' payment methods enabled' : 'No payment methods enabled', $payments),
        ];
    }

    /**
     * @return list<Hit>
     */
    protected function cleanupHits(string $locale): array
    {
        $unused = min(312, $this->orphanImageEstimate());
        $emptyCats = $this->emptyCategoryCount();
        $oldDrafts = $this->oldDisabledProducts();
        $emptyCms = $this->disabledOrEmptyCms();
        $oos = 0;
        try {
            if (Schema::hasColumn('products', 'stock_qty')) {
                $oos = $this->capped(Product::query()->where('is_enabled', true)->where('stock_qty', '<=', 0));
            }
        } catch (Throwable) {
        }
        $failedMail = 0;
        try {
            if (Schema::hasTable((new EmailLog)->getTable())) {
                $failedMail = (int) EmailLog::query()->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count();
            }
        } catch (Throwable) {
        }
        $brokenApps = 0;
        try {
            if (class_exists(InstalledPlugin::class) && Schema::hasTable('plugins') && Schema::hasColumn('plugins', 'health_status')) {
                $brokenApps = (int) InstalledPlugin::query()->where('health_status', 'error')->count();
            }
        } catch (Throwable) {
        }

        return [
            $this->hit('cleanup.unused_images', $unused === 0, $unused === 0 ? 'No unused media queue' : $unused.' unused media candidates', $unused),
            $this->hit('cleanup.empty_categories', $emptyCats === 0, $emptyCats === 0 ? 'No empty categories' : $emptyCats.' empty categories', $emptyCats),
            $this->hit('cleanup.old_drafts', $oldDrafts === 0, $oldDrafts === 0 ? 'No long-disabled products' : $oldDrafts.' products disabled over 180 days', $oldDrafts),
            $this->hit('cleanup.empty_cms', $emptyCms === 0, $emptyCms === 0 ? 'No unused CMS pages flagged' : $emptyCms.' CMS pages to review', $emptyCms),
            $this->hit('cleanup.out_of_stock', $oos === 0, $oos === 0 ? 'No published OOS products' : $oos.' published products out of stock', $oos),
            $this->hit('cleanup.failed_mail', $failedMail === 0, $failedMail === 0 ? 'No failed emails in 7 days' : $failedMail.' emails failed in 7 days', $failedMail),
            $this->hit('cleanup.broken_apps', $brokenApps === 0, $brokenApps === 0 ? 'Extensions look healthy' : $brokenApps.' extensions reported errors', $brokenApps),
        ];
    }

    /**
     * @param  list<string>  $samples
     * @return Hit
     */
    /**
     * Checks measured on the shop's real pages (see LivePageCheck). When the shop cannot load
     * its own storefront, one finding says so and nothing else is guessed.
     *
     * @return list<Hit>
     */
    protected function liveHits(): array
    {
        try {
            $live = app(LivePageCheck::class)->run();
        } catch (Throwable $e) {
            $live = ['reachable' => false, 'error' => $e->getMessage(), 'pages' => [], 'robots' => null, 'sitemap' => null, 'base' => ''];
        }
        if (! $live['reachable']) {
            return [$this->hit('live.unreachable', false, 'Could not load your storefront: '.mb_substr((string) $live['error'], 0, 160))];
        }
        $this->liveReport = $live;
        $pages = $live['pages'];
        $label = fn (array $p) => ($p['path'] === '/' ? 'Home' : $p['path']);
        $failing = function (callable $test) use ($pages, $label): array {
            $out = [];
            foreach ($pages as $page) {
                $why = $test($page);
                if ($why !== null) {
                    $out[] = $label($page).': '.$why;
                }
            }

            return $out;
        };
        $content = fn (array $p) => ($p['status'] ?? 0) === 200;
        // Compare without the scheme: http vs https is the HTTPS check's job, not this one.
        $shopRoot = strtolower(rtrim((string) preg_replace('#^https?://#i', '', (string) $live['base']), '/'));

        $status = $failing(fn ($p) => $p['status'] === 200 ? null : ($p['error'] ?? 'HTTP '.$p['status']));
        $titles = $failing(function ($p) use ($content) {
            if (! $content($p)) {
                return null;
            }
            $len = mb_strlen((string) $p['title']);

            return match (true) {
                $len === 0 => 'no title',
                $len < 10 => 'title is only '.$len.' characters',
                $len > 65 => 'title is '.$len.' characters (Google shows about 60)',
                default => null,
            };
        });
        $descriptions = $failing(fn ($p) => $content($p) && trim((string) $p['description']) === '' ? 'no meta description' : null);
        $canonicals = $failing(function ($p) use ($content, $shopRoot) {
            if (! $content($p)) {
                return null;
            }
            if (trim((string) $p['canonical']) === '') {
                return 'no canonical link';
            }
            $target = strtolower(rtrim((string) preg_replace('#^https?://#i', '', (string) $p['canonical']), '/'));

            return $target === $shopRoot || str_starts_with($target, $shopRoot.'/') ? null : 'canonical points outside the shop ('.mb_substr((string) $p['canonical'], 0, 120).')';
        });
        $noindex = $failing(fn ($p) => $content($p) && str_contains(strtolower((string) $p['robots']), 'noindex') ? 'marked noindex' : null);
        $h1 = $failing(fn ($p) => $content($p) && $p['type'] !== 'home' && $p['h1'] !== 1 ? $p['h1'].' H1 headings' : null);
        $alt = $failing(fn ($p) => $p['images_without_alt'] > 0 ? $p['images_without_alt'].' of '.$p['images'].' images have no alt attribute' : null);
        $heavy = $failing(fn ($p) => $p['bytes'] > 400 * 1024 ? round($p['bytes'] / 1024).' KB of HTML' : null);
        $slowest = 0;
        $times = [];
        foreach ($pages as $page) {
            if ($page['ms'] !== null) {
                $slowest = max($slowest, (int) $page['ms']);
                $times[] = $label($page).': '.$page['ms'].' ms';
            }
        }
        $home = collect($pages)->firstWhere('type', 'home') ?? [];
        $product = collect($pages)->first(fn ($p) => $p['type'] === 'product' && $content($p));
        $fonts = collect($pages)->contains(fn ($p) => $p['google_fonts']);

        $hits = [
            $this->hit('live.status', $status === [], $status === [] ? count($pages).' storefront pages load (HTTP 200)' : count($status).' storefront pages did not load', count($status), $status),
            $this->hit('live.title', $titles === [], $titles === [] ? 'Page titles look right on the live pages' : count($titles).' live pages have a title problem', count($titles), $titles),
            $this->hit('live.description', $descriptions === [], $descriptions === [] ? 'Live pages have a meta description' : count($descriptions).' live pages have no meta description', count($descriptions), $descriptions),
            $this->hit('live.canonical', $canonicals === [], $canonicals === [] ? 'Live pages have a canonical link to this shop' : count($canonicals).' live pages have a canonical problem', count($canonicals), $canonicals),
            $this->hit('live.noindex', $noindex === [], $noindex === [] ? 'Live pages can be indexed' : count($noindex).' live pages tell Google not to index them', count($noindex), $noindex),
            $this->hit('live.h1', $h1 === [], $h1 === [] ? 'Category, product and CMS pages have one H1' : count($h1).' live pages do not have exactly one H1', count($h1), $h1),
            $this->hit('live.img_alt', $alt === [], $alt === [] ? 'Images on the live pages have alt attributes' : count($alt).' live pages have images without alt', count($alt), $alt),
            $this->hit('live.page_size', $heavy === [], $heavy === [] ? 'Page HTML size is reasonable' : count($heavy).' live pages send over 400 KB of HTML', count($heavy), $heavy),
            $this->hit('live.response_time', $slowest <= 2000, $slowest <= 2000 ? 'Slowest page answered in '.$slowest.' ms' : 'Slowest page took '.$slowest.' ms to answer', $slowest > 2000 ? 1 : 0, $times),
            $this->hit('tech.viewport', ! empty($home['viewport']), ! empty($home['viewport']) ? 'Viewport meta tag is present' : 'Home page has no viewport meta tag'),
            $this->hit('tech.html_lang', ! empty($home['lang']), ! empty($home['lang']) ? 'HTML lang attribute is set' : 'Home page has no lang attribute'),
            $this->hit('perf.google_fonts', ! $fonts, $fonts ? 'Storefront loads Google Fonts' : 'No third-party font CSS'),
        ];
        if ($product !== null) {
            $hits[] = $this->hit('seo.missing_product_schema', $product['product_schema'], $product['product_schema'] ? 'Product pages include Product data (JSON-LD) with an offer' : 'The product page has no Product JSON-LD with an offer', $product['product_schema'] ? 0 : 1, [$label($product)]);
        }

        $robots = $live['robots'];
        if ($robots !== null && $robots['status'] === 200) {
            $hits[] = $this->hit('tech.robots_blocks', ! $robots['blocks_all'], $robots['blocks_all'] ? 'robots.txt blocks every page (Disallow: /)' : 'robots.txt lets search engines in');
            $hits[] = $this->hit('seo.sitemap_stale', $robots['sitemaps'] !== [], $robots['sitemaps'] !== [] ? 'robots.txt points at the sitemap' : 'robots.txt does not mention the sitemap');
        }

        $sitemap = $live['sitemap'];
        if ($sitemap !== null && ShopSetting::bool('seo.sitemap_enabled', true)) {
            $ok = $sitemap['error'] === null;
            $hits[] = $this->hit('seo.sitemap_unreachable', $ok, $ok ? 'Sitemap loads with '.$sitemap['urls'].' URLs' : 'Sitemap problem: '.$sitemap['error'], $ok ? 0 : 1, [$sitemap['url']]);
            if ($ok && $sitemap['checked_products'] > 0) {
                $missing = (int) $sitemap['missing_products'];
                $hits[] = $this->hit('seo.sitemap_missing_products', $missing === 0, $missing === 0 ? 'All '.$sitemap['checked_products'].' enabled products are in the sitemap' : $missing.' enabled products are not in the sitemap', $missing, $sitemap['missing_samples']);
            }
        }

        return array_merge($hits, $this->pageSpeedHits($live));
    }

    /**
     * Google PageSpeed Insights for the home and product page (opt-in). Rules are added
     * only when Google measured something; otherwise the Performance page says why.
     *
     * @param  array<string, mixed>  $live
     * @return list<Hit>
     */
    protected function pageSpeedHits(array $live): array
    {
        if (! PageSpeedCheck::enabled()) {
            return [];
        }
        $base = rtrim((string) $live['base'], '/');
        $urls = [];
        foreach ($live['pages'] as $page) {
            if (($page['status'] ?? 0) === 200 && in_array($page['type'], ['home', 'product'], true)) {
                $urls[$page['type'] === 'home' ? 'Home' : 'Product page'] = $base.($page['path'] === '/' ? '/' : $page['path']);
            }
        }
        try {
            $report = app(PageSpeedCheck::class)->run($urls);
        } catch (Throwable) {
            return [];
        }
        $measured = array_values(array_filter($report['pages'], fn ($p) => $p['score'] !== null));
        if ($measured === []) {
            return [];
        }

        $hits = [];
        $slow = array_values(array_filter($measured, fn ($p) => $p['score'] < 50));
        $lowest = min(array_column($measured, 'score'));
        $hits[] = $this->hit('perf.pagespeed_score', $slow === [],
            $slow === [] ? 'Google mobile speed score: '.$lowest.'/100 or better' : 'Google mobile speed score is low: '.implode(', ', array_map(fn ($p) => $p['label'].' '.$p['score'].'/100', $slow)),
            count($slow), array_map(fn ($p) => $p['label'].': '.$p['score'].'/100, LCP '.round(($p['lab']['lcp_ms'] ?? 0) / 1000, 1).' s', $slow));

        $withField = array_values(array_filter($measured, fn ($p) => is_array($p['field']) && $p['field']['overall'] !== ''));
        if ($withField !== []) {
            $poor = [];
            foreach ($withField as $p) {
                foreach (['lcp_ms' => 'LCP', 'inp_ms' => 'INP', 'cls' => 'CLS'] as $metric => $name) {
                    $m = $p['field'][$metric] ?? null;
                    if (is_array($m) && in_array($m['category'], ['SLOW', 'AVERAGE'], true)) {
                        $value = $metric === 'cls' ? (string) $m['value'] : round($m['value'] / 1000, 2).' s';
                        $poor[] = $p['label'].': '.$name.' '.$value.($m['category'] === 'SLOW' ? ' (poor)' : ' (needs improvement)');
                    }
                }
            }
            $hits[] = $this->hit('perf.core_web_vitals', $poor === [], $poor === [] ? 'Real visitors get good Core Web Vitals' : count($poor).' Core Web Vitals need work for real visitors', count($poor), array_slice($poor, 0, 6));
        }

        return $hits;
    }

    /**
     * Category and brand pages: titles as the storefront builds them (own meta title, else
     * the title pattern), descriptions with their real fallbacks, and the shop-wide robots
     * default that category, brand and home pages use.
     *
     * @return list<Hit>
     */
    protected function taxonomyHits(string $locale): array
    {
        $hits = [];
        $robots = strtolower(ShopTools::defaultRobots());
        $noindex = str_contains($robots, 'noindex');
        $hits[] = $this->hit('seo.default_noindex', ! $noindex, $noindex ? 'Default robots is "'.$robots.'": home, category and brand pages are hidden from Google' : 'Default robots lets search engines index the shop');

        $pattern = ShopTools::titlePattern();
        $shop = $this->shopName();
        $hasDefaultDescription = trim((string) ShopSetting::get('seo.default_description', '')) !== '';

        foreach (['category' => ['categories', 'category_translations', 'category_id'], 'brand' => ['brands', 'brand_translations', 'brand_id']] as $type => [$table, $translations, $fk]) {
            try {
                if (! Schema::hasTable($table) || ! Schema::hasTable($translations)) {
                    continue;
                }
                $query = DB::table($translations)
                    ->join($table, $table.'.id', '=', $translations.'.'.$fk)
                    ->where($translations.'.language_code', $locale)
                    ->where($table.'.is_enabled', true)
                    ->orderBy($table.'.id')
                    ->limit(5000);
                if (Schema::hasColumn($table, 'deleted_at')) {
                    $query->whereNull($table.'.deleted_at');
                }
                if ($type === 'category' && Schema::hasColumn('categories', 'parent_id')) {
                    // The root category is not a page of its own.
                    $query->whereNotNull('categories.parent_id');
                }
                $rows = $query->get([$translations.'.name', $translations.'.meta_title', $translations.'.meta_description', $translations.'.description']);
            } catch (Throwable) {
                continue;
            }
            if ($rows->isEmpty()) {
                continue;
            }

            $titles = [];
            $long = [];
            $noDescription = [];
            foreach ($rows as $row) {
                $name = (string) $row->name;
                $title = filled($row->meta_title) ? (string) $row->meta_title : strtr($pattern, ['{name}' => $name, '{shop}' => $shop]);
                $titles[mb_strtolower(trim($title))][] = $name;
                if (mb_strlen($title) > 65) {
                    $long[] = $name.' ('.mb_strlen($title).' characters)';
                }
                if (trim((string) $row->meta_description) === '' && trim(strip_tags((string) $row->description)) === '') {
                    $noDescription[] = $name;
                }
            }
            $duplicates = [];
            foreach ($titles as $title => $names) {
                if (count($names) > 1) {
                    $duplicates[] = '"'.$title.'": '.implode(', ', array_slice($names, 0, 4));
                }
            }
            $plural = $type === 'category' ? 'categories' : 'brands';
            $titleProblems = array_merge($duplicates, $long);
            $hits[] = $this->hit('seo.'.$type.'_titles', $titleProblems === [],
                $titleProblems === [] ? ucfirst($plural).' have unique titles that fit' : trim(($duplicates !== [] ? count($duplicates).' duplicate '.$type.' titles. ' : '').($long !== [] ? count($long).' '.$plural.' titles over 65 characters.' : '')),
                count($titleProblems), array_slice($titleProblems, 0, 5));
            $hits[] = $this->hit('seo.'.$type.'_descriptions', $noDescription === [],
                $noDescription === [] ? ucfirst($plural).' have a description' : count($noDescription).' '.$plural.' have no description'.($hasDefaultDescription ? ' (they all show the shop default)' : ''),
                count($noDescription), array_slice($noDescription, 0, 5));
        }

        return $hits;
    }

    protected function shopName(): string
    {
        try {
            $store = app(StoreContext::class)->store();
            $named = ShopIdentity::forStorefront($store)['name'] ?? '';

            return $named !== '' ? $named : (string) ($store?->name ?: config('app.name'));
        } catch (Throwable) {
            return (string) config('app.name');
        }
    }

    /** Last live run, for the Performance and Technical pages. */
    public ?array $liveReport = null;

    /**
     * @return list<Hit>
     */
    protected function notFoundHits(): array
    {
        try {
            if (! Schema::hasTable('storefront_not_found')) {
                return [];
            }
            $query = NotFoundPage::query()
                ->where('status', NotFoundPage::STATUS_OPEN)
                ->where('hits', '>=', 2)
                ->where('last_seen_at', '>=', now()->subDays(30));
            $count = (clone $query)->count();
            $samples = $query->orderByDesc('hits')->limit(5)->get(['path', 'hits'])
                ->map(fn (NotFoundPage $row) => $row->path.' ('.$row->hits.' visits)')->all();
        } catch (Throwable) {
            return [];
        }

        return [$this->hit('tech.not_found', $count === 0, $count === 0 ? 'No repeated 404s in the last 30 days' : $count.' missing pages were visited more than once', $count, $samples)];
    }

    protected function offsiteCanonicalCount(string $locale): int
    {
        try {
            if (! Schema::hasColumn('product_translations', 'canonical_url')) {
                return 0;
            }
            $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
            $rows = DB::table('product_translations')
                ->join('products', 'products.id', '=', 'product_translations.product_id')
                ->where('products.is_enabled', true)
                ->where('product_translations.language_code', $locale)
                ->where('product_translations.canonical_url', 'like', 'http%')
                ->limit(5000)
                ->pluck('product_translations.canonical_url');

            return $rows->filter(fn ($url) => strtolower((string) parse_url((string) $url, PHP_URL_HOST)) !== $host)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    protected function hit(string $code, bool $passed, string $title, int $count = 0, array $samples = []): array
    {
        $rule = RuleCatalog::get($code) ?? [
            'code' => $code,
            'severity' => $passed ? 'passed' : 'warning',
            'impact' => '',
            'recommendation' => '',
            'fix' => ['MANUAL'],
            'resource_types' => ['STORE'],
            'description' => $title,
        ];

        return [
            'code' => $code,
            'severity' => $passed ? 'passed' : (string) $rule['severity'],
            'passed' => $passed,
            'title' => $title,
            'detail' => (string) ($rule['description'] ?? $title),
            'impact' => (string) ($rule['impact'] ?? ''),
            'recommendation' => (string) ($rule['recommendation'] ?? ''),
            'affected_count' => $passed ? 0 : $count,
            'samples' => $samples,
            'resource_type' => $rule['resource_types'][0] ?? 'STORE',
            'fix' => $rule['fix'] ?? ['MANUAL'],
        ];
    }

    protected function missingMeta(string $translationTable, string $fk, string $ownerTable, string $locale, string $column, bool $enabledOnly): int
    {
        if (! Schema::hasTable($translationTable) || ! Schema::hasColumn($translationTable, $column)) {
            return 0;
        }
        $query = DB::table($translationTable)
            ->join($ownerTable, $ownerTable.'.id', '=', $translationTable.'.'.$fk)
            ->where($translationTable.'.language_code', $locale)
            ->where(fn ($q) => $q->whereNull($translationTable.'.'.$column)->orWhere($translationTable.'.'.$column, ''));
        if ($enabledOnly && Schema::hasColumn($ownerTable, 'is_enabled')) {
            $query->where($ownerTable.'.is_enabled', true);
        }

        return $this->capped($query);
    }

    protected function longMeta(string $table, string $column, int $max, string $locale): int
    {
        try {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                return 0;
            }

            return $this->capped(DB::table($table)
                ->where('language_code', $locale)
                ->whereNotNull($column)->where($column, '!=', '')
                ->whereRaw($this->lengthExpr($table.'.'.$column).' > ?', [$max]));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function shortProductMeta(string $column, int $min, string $locale): int
    {
        try {
            if (! Schema::hasColumn('product_translations', $column)) {
                return 0;
            }

            return $this->capped(DB::table('product_translations')
                ->join('products', 'products.id', '=', 'product_translations.product_id')
                ->where('products.is_enabled', true)
                ->where('product_translations.language_code', $locale)
                ->whereNotNull('product_translations.'.$column)
                ->where('product_translations.'.$column, '!=', '')
                ->whereRaw($this->lengthExpr('product_translations.'.$column).' < ?', [$min]));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function duplicateMeta(string $locale, string $column): int
    {
        if (! Schema::hasTable('product_translations') || ! Schema::hasColumn('product_translations', $column)) {
            return 0;
        }
        $row = DB::table('product_translations')
            ->selectRaw('COUNT(*) as extra')
            ->where('language_code', $locale)
            ->whereNotNull($column)->where($column, '!=', '')
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        return (int) $row->sum(fn ($item) => ((int) $item->extra) - 1);
    }

    protected function enabledNoindex(string $locale): int
    {
        try {
            if (! Schema::hasColumn('product_translations', 'robots')) {
                return 0;
            }

            return $this->capped(DB::table('products')
                ->join('product_translations', 'product_translations.product_id', '=', 'products.id')
                ->where('products.is_enabled', true)
                ->where('product_translations.language_code', $locale)
                ->where('product_translations.robots', 'like', '%noindex%'));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function missingCmsMeta(string $locale, string $column): int
    {
        if (! Schema::hasTable('cms_page_translations') || ! Schema::hasColumn('cms_page_translations', $column)) {
            return 0;
        }

        return $this->capped(DB::table('cms_pages')
            ->join('cms_page_translations', 'cms_page_translations.cms_page_id', '=', 'cms_pages.id')
            ->where('cms_page_translations.language_code', $locale)
            ->where('cms_pages.is_enabled', true)
            ->where(fn ($q) => $q->whereNull('cms_page_translations.'.$column)->orWhere('cms_page_translations.'.$column, '')));
    }

    protected function thinProductCount(string $locale): int
    {
        try {
            return $this->capped(DB::table('products')
                ->join('product_translations', 'product_translations.product_id', '=', 'products.id')
                ->where('products.is_enabled', true)
                ->where('product_translations.language_code', $locale)
                ->where(function ($q) {
                    $q->whereNull('product_translations.description')
                        ->orWhere('product_translations.description', '')
                        ->orWhereRaw($this->lengthExpr('product_translations.description').' < 80');
                })
                ->where(function ($q) {
                    $q->whereNull('product_translations.short_description')
                        ->orWhere('product_translations.short_description', '')
                        ->orWhereRaw($this->lengthExpr('product_translations.short_description').' < 40');
                }));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function emptyCmsCount(string $locale): int
    {
        try {
            if (! Schema::hasTable('cms_page_translations')) {
                return 0;
            }

            return $this->capped(DB::table('cms_pages')
                ->join('cms_page_translations', 'cms_page_translations.cms_page_id', '=', 'cms_pages.id')
                ->where('cms_pages.is_enabled', true)
                ->where('cms_page_translations.language_code', $locale)
                ->where(function ($q) {
                    $q->whereNull('cms_page_translations.body')
                        ->orWhere('cms_page_translations.body', '')
                        ->orWhereRaw($this->lengthExpr('cms_page_translations.body').' < 40');
                }));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function productsWithoutCategory(): int
    {
        if (! Schema::hasTable('category_product')) {
            return 0;
        }

        return $this->capped(Product::query()->where('is_enabled', true)->whereDoesntHave('categories'));
    }

    protected function productsWithoutBrand(): int
    {
        try {
            if (! Schema::hasColumn('products', 'brand_id')) {
                return 0;
            }

            return $this->capped(Product::query()->where('is_enabled', true)->where(fn ($q) => $q->whereNull('brand_id')->orWhere('brand_id', 0)));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function oversizedImageCount(): int
    {
        $count = 0;
        try {
            if (! Schema::hasTable('product_images')) {
                return 0;
            }
            ProductImage::query()->limit(500)->pluck('path')->each(function ($path) use (&$count) {
                $full = storage_path('app/public/'.ltrim((string) $path, '/'));
                if (is_file($full) && filesize($full) > 1024 * 1024) {
                    $count++;
                }
            });
        } catch (Throwable) {
        }

        return $count;
    }

    protected function brokenCoverCount(): int
    {
        $count = 0;
        try {
            if (! Schema::hasColumn('products', 'cover_path')) {
                return 0;
            }
            Product::query()->where('is_enabled', true)
                ->whereNotNull('cover_path')->where('cover_path', '!=', '')
                ->limit(500)->pluck('cover_path')->each(function ($path) use (&$count) {
                    $rel = ltrim((string) $path, '/');
                    $full = storage_path('app/public/'.$rel);
                    $public = public_path($rel);
                    if (! is_file($full) && ! is_file($public)) {
                        $count++;
                    }
                });
        } catch (Throwable) {
        }

        return $count;
    }

    protected function orphanImageEstimate(): int
    {
        try {
            $dir = storage_path('app/public/products');
            if (! is_dir($dir)) {
                return 0;
            }
            $files = 0;
            foreach (File::allFiles($dir) as $file) {
                if (in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                    $files++;
                    if ($files > 5000) {
                        break;
                    }
                }
            }
            $linked = Schema::hasTable('product_images') ? (int) ProductImage::query()->count() : 0;

            return max(0, $files - $linked);
        } catch (Throwable) {
            return 0;
        }
    }

    protected function emptyCategoryCount(): int
    {
        try {
            if (! Schema::hasTable('categories') || ! Schema::hasTable('category_product')) {
                return 0;
            }

            return $this->capped(DB::table('categories')
                ->leftJoin('category_product', 'category_product.category_id', '=', 'categories.id')
                ->whereNull('category_product.product_id'));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function oldDisabledProducts(): int
    {
        try {
            return $this->capped(Product::query()
                ->where('is_enabled', false)
                ->where('updated_at', '<', now()->subDays(180)));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function disabledOrEmptyCms(): int
    {
        try {
            if (! class_exists(CmsPage::class)) {
                return 0;
            }

            return $this->capped(CmsPage::query()->where('is_enabled', false));
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return list<string> */
    protected function sampleMissing(string $locale, string $column): array
    {
        try {
            return DB::table('product_translations')
                ->join('products', 'products.id', '=', 'product_translations.product_id')
                ->where('products.is_enabled', true)
                ->where('product_translations.language_code', $locale)
                ->where(fn ($q) => $q->whereNull('product_translations.'.$column)->orWhere('product_translations.'.$column, ''))
                ->limit(8)
                ->pluck('product_translations.name')
                ->map(fn ($n) => (string) $n)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    protected function sampleThin(string $locale): array
    {
        return $this->sampleMissing($locale, 'description');
    }

    protected function capped($query, int $cap = 5001): int
    {
        $base = $query instanceof Builder ? $query->toBase() : $query;

        return (int) DB::query()->fromSub($base->clone()->selectRaw('1')->limit($cap), 'health_cap')->count();
    }

    protected function label(int $count): string
    {
        return $count >= 5001 ? '5000+' : (string) $count;
    }

    protected function lengthExpr(string $column): string
    {
        $wrapped = DB::connection()->getQueryGrammar()->wrap($column);
        $fn = DB::getDriverName() === 'mysql' ? 'CHAR_LENGTH' : 'LENGTH';

        return $fn.'('.$wrapped.')';
    }
}
