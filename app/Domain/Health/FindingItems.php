<?php

namespace App\Domain\Health;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Services\ImageOptimizer;
use App\Domain\Localization\Models\Language;
use App\Domain\Settings\Models\EmailLog;
use App\Domain\Settings\ShopSetting;
use App\Domain\Settings\ShopTools;
use App\Domain\Store\ShopIdentity;
use App\Domain\Store\StoreContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The actual records behind an issue, read live when the issue is opened, with the same
 * conditions HealthAuditor counts. Each row says what it is, what is wrong with it now,
 * and where to edit it. Shop-wide rules (settings, live pages) return where to look.
 */
final class FindingItems
{
    public const LIMIT = 100;

    /**
     * @return array{kind: string, total: int, items: list<array{label: string, detail: string, href: ?string}>, where: ?array{label: string, href: ?string}}
     */
    /** @param  list<string>  $samples  the scan's own sample lines (live checks: "Home: why", "/path: why") */
    public function for(string $code, array $samples = []): array
    {
        $locale = $this->locale();
        if (str_starts_with($code, 'live.') && $code !== 'live.unreachable' && $samples !== []) {
            try {
                return $this->livePages($samples);
            } catch (Throwable) {
            }
        }
        try {
            return match ($code) {
                'seo.missing_title' => $this->productMeta($locale, 'meta_title', 'empty'),
                'seo.missing_description' => $this->productMeta($locale, 'meta_description', 'empty'),
                'content.missing_focus' => $this->productMeta($locale, 'focus_keyword', 'empty'),
                'seo.title_too_long' => $this->productMeta($locale, 'meta_title', 'long', 60),
                'seo.title_too_short' => $this->productMeta($locale, 'meta_title', 'short', 30),
                'seo.description_too_long' => $this->productMeta($locale, 'meta_description', 'long', 160),
                'seo.description_too_short' => $this->productMeta($locale, 'meta_description', 'short', 70),
                'seo.duplicate_title' => $this->duplicates($locale, 'meta_title'),
                'seo.duplicate_description' => $this->duplicates($locale, 'meta_description'),
                'seo.missing_canonical' => $this->offsiteCanonicals($locale),
                'seo.live_noindex' => $this->productRows($this->products($locale)->where('pt.robots', 'like', '%noindex%'), fn ($r) => 'robots: '.$r->robots, ['pt.robots']),
                'content.missing_description', 'content.thin_description' => $this->thinProducts($locale),
                'content.missing_category' => $this->productRows($this->products($locale)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('category_product')->whereColumn('category_product.product_id', 'p.id')), fn () => 'No category'),
                'content.missing_brand' => $this->productRows($this->products($locale)->where(fn ($q) => $q->whereNull('p.brand_id')->orWhere('p.brand_id', 0)), fn () => 'No brand'),
                'images.missing_cover' => $this->productRows($this->products($locale)->where(fn ($q) => $q->whereNull('p.cover_path')->orWhere('p.cover_path', '')), fn () => 'No cover image'),
                'images.broken_ref' => $this->brokenCovers($locale),
                'cleanup.out_of_stock' => $this->productRows($this->products($locale)->where('p.stock_qty', '<=', 0), fn ($r) => 'Stock: '.$r->stock_qty, ['p.stock_qty']),
                'cleanup.old_drafts' => $this->productRows($this->products($locale, false)->where('p.is_enabled', false)->where('p.updated_at', '<', now()->subDays(180)), fn ($r) => 'Disabled, last changed '.substr((string) $r->updated_at, 0, 10), ['p.updated_at']),
                'images.missing_alt' => $this->imagesWithoutAlt($locale),
                'images.oversized', 'perf.page_weight_images' => $this->oversizedImages($locale),
                'images.missing_derivatives' => $this->imagesWithoutSizes(),
                'seo.cms_missing_title' => $this->cmsRows($locale, fn ($q) => $q->where(fn ($w) => $w->whereNull('t.meta_title')->orWhere('t.meta_title', '')), fn ($r) => 'No meta title. Google sees: '.$this->patternTitle((string) $r->title)),
                'content.empty_cms' => $this->cmsRows($locale, fn ($q) => $q->where(fn ($w) => $w->whereNull('t.body')->orWhere('t.body', '')->orWhereRaw($this->len('t.body').' < 40')), fn ($r) => 'Body has '.mb_strlen(strip_tags((string) $r->body)).' characters', ['t.body']),
                'cleanup.empty_cms' => $this->cmsRows($locale, fn ($q) => $q, fn () => 'Disabled page', [], false),
                'content.missing_category_desc' => $this->categoryRows($locale, fn ($q) => $q->where(fn ($w) => $w->whereNull('t.description')->orWhere('t.description', '')), fn () => 'No description', false),
                'seo.category_descriptions' => $this->categoryRows($locale, fn ($q) => $q
                    ->where(fn ($w) => $w->whereNull('t.description')->orWhere('t.description', ''))
                    ->where(fn ($w) => $w->whereNull('t.meta_description')->orWhere('t.meta_description', '')), fn () => 'No description and no meta description', true),
                'cleanup.empty_categories' => $this->categoryRows($locale, fn ($q) => $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('category_product')->whereColumn('category_product.category_id', 'c.id')), fn () => 'No products', false),
                'seo.brand_descriptions' => $this->brandRows($locale),
                'cleanup.failed_mail' => $this->failedMail(),
                default => $this->where($code),
            };
        } catch (Throwable) {
            return $this->where($code);
        }
    }

    private function products(string $locale, bool $enabledOnly = true): Builder
    {
        $q = DB::table('products as p')
            ->join('product_translations as pt', 'pt.product_id', '=', 'p.id')
            ->where('pt.language_code', $locale);

        return $enabledOnly ? $q->where('p.is_enabled', true) : $q;
    }

    /** @param  list<string>  $extra */
    private function productRows(Builder $query, callable $detail, array $extra = []): array
    {
        $total = (clone $query)->count();
        $rows = $query->orderBy('p.id')->limit(self::LIMIT)->get(['p.id', 'p.sku', 'pt.name', ...$extra]);

        return $this->result('products', $total, $rows->map(fn ($r) => [
            'label' => trim((string) $r->name) !== '' ? (string) $r->name : '#'.$r->id,
            'detail' => trim('SKU '.$r->sku.' · '.$detail($r), ' ·'),
            'href' => '/admin/products/'.$r->id.'/edit',
        ])->all());
    }

    private function productMeta(string $locale, string $column, string $test, int $limit = 0): array
    {
        if (! Schema::hasColumn('product_translations', $column)) {
            return $this->where('');
        }
        // Same scope as the check: "too long" counts disabled products too.
        $q = $this->products($locale, $test !== 'long');
        if ($test === 'empty') {
            $q->where(fn ($w) => $w->whereNull('pt.'.$column)->orWhere('pt.'.$column, ''));
        } else {
            $q->whereNotNull('pt.'.$column)->where('pt.'.$column, '!=', '')
                ->whereRaw($this->len('pt.'.$column).($test === 'long' ? ' > ?' : ' < ?'), [$limit]);
        }
        $label = str_replace('_', ' ', $column);
        $usesPattern = $column === 'meta_title' && $test === 'empty' && ShopTools::productTitlePatternCoversName();

        return $this->productRows($q, function ($r) use ($test, $label, $column, $usesPattern) {
            if ($test === 'empty') {
                return 'No '.$label.($usesPattern ? '. Google sees: '.$this->patternTitle((string) $r->name, true) : '');
            }
            $value = (string) $r->{$column};

            return mb_strlen($value).' characters: "'.mb_strimwidth($value, 0, 90, '…').'"';
        }, $test === 'empty' ? [] : ['pt.'.$column]);
    }

    private function duplicates(string $locale, string $column): array
    {
        $values = DB::table('product_translations')->where('language_code', $locale)
            ->whereNotNull($column)->where($column, '!=', '')
            ->groupBy($column)->havingRaw('COUNT(*) > 1')->limit(200)->pluck($column);
        $q = $this->products($locale, false)->whereIn('pt.'.$column, $values)->orderBy('pt.'.$column);

        return $this->productRows($q, fn ($r) => 'Same as others: "'.mb_strimwidth((string) $r->{$column}, 0, 80, '…').'"', ['pt.'.$column]);
    }

    private function offsiteCanonicals(string $locale): array
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $rows = $this->products($locale)->where('pt.canonical_url', 'like', 'http%')->limit(5000)
            ->get(['p.id', 'p.sku', 'pt.name', 'pt.canonical_url'])
            ->filter(fn ($r) => strtolower((string) parse_url((string) $r->canonical_url, PHP_URL_HOST)) !== $host)->values();

        return $this->result('products', $rows->count(), $rows->take(self::LIMIT)->map(fn ($r) => [
            'label' => (string) $r->name, 'detail' => 'SKU '.$r->sku.' · canonical: '.$r->canonical_url, 'href' => '/admin/products/'.$r->id.'/edit',
        ])->all());
    }

    private function thinProducts(string $locale): array
    {
        $q = $this->products($locale)
            ->where(fn ($w) => $w->whereNull('pt.description')->orWhere('pt.description', '')->orWhereRaw($this->len('pt.description').' < 80'))
            ->where(fn ($w) => $w->whereNull('pt.short_description')->orWhere('pt.short_description', '')->orWhereRaw($this->len('pt.short_description').' < 40'));

        return $this->productRows($q, fn ($r) => 'Description '.mb_strlen(strip_tags((string) $r->description)).' characters, short description '.mb_strlen(strip_tags((string) $r->short_description)), ['pt.description', 'pt.short_description']);
    }

    private function brokenCovers(string $locale): array
    {
        $rows = $this->products($locale)->whereNotNull('p.cover_path')->where('p.cover_path', '!=', '')->limit(500)
            ->get(['p.id', 'p.sku', 'pt.name', 'p.cover_path'])
            ->filter(function ($r) {
                $rel = ltrim((string) $r->cover_path, '/');

                return ! is_file(storage_path('app/public/'.$rel)) && ! is_file(public_path($rel));
            })->values();

        return $this->result('products', $rows->count(), $rows->take(self::LIMIT)->map(fn ($r) => [
            'label' => (string) $r->name, 'detail' => 'SKU '.$r->sku.' · missing file: '.$r->cover_path, 'href' => '/admin/products/'.$r->id.'/edit',
        ])->all());
    }

    private function imagesWithoutAlt(string $locale): array
    {
        $q = DB::table('product_images as i')
            ->leftJoin('product_translations as pt', fn ($j) => $j->on('pt.product_id', '=', 'i.product_id')->where('pt.language_code', $locale))
            ->where(fn ($w) => $w->whereNull('i.alt')->orWhere('i.alt', ''));
        $total = (clone $q)->count();
        $rows = $q->orderBy('i.id')->limit(self::LIMIT)->get(['i.id', 'i.product_id', 'i.path', 'pt.name']);

        return $this->result('images', $total, $rows->map(fn ($r) => [
            'label' => (string) ($r->name ?: 'Product #'.$r->product_id),
            'detail' => 'Image '.basename((string) $r->path).' has no alt text',
            'href' => '/admin/products/'.$r->product_id.'/edit',
        ])->all());
    }

    private function oversizedImages(string $locale): array
    {
        $items = [];
        ProductImage::query()->orderBy('id')->limit(500)->get(['id', 'product_id', 'path'])->each(function ($img) use (&$items) {
            $full = storage_path('app/public/'.ltrim((string) $img->path, '/'));
            if (is_file($full) && filesize($full) > 1024 * 1024) {
                $items[] = [
                    'label' => (string) (Product::query()->find($img->product_id)?->translation()?->name ?? 'Product #'.$img->product_id),
                    'detail' => basename((string) $img->path).' is '.round(filesize($full) / 1048576, 1).' MB',
                    'href' => '/admin/products/'.$img->product_id.'/edit',
                ];
            }
        });

        return $this->result('images', count($items), array_slice($items, 0, self::LIMIT));
    }

    private function imagesWithoutSizes(): array
    {
        $optimizer = app(ImageOptimizer::class);
        $items = [];
        $total = 0;
        ProductImage::query()->orderBy('id')->limit(501)->get(['id', 'product_id', 'path'])->each(function ($img) use ($optimizer, &$items, &$total) {
            if (! $optimizer->needsDerivatives((string) $img->path)) {
                return;
            }
            $total++;
            if (count($items) < self::LIMIT) {
                $items[] = [
                    'label' => (string) (Product::query()->find($img->product_id)?->translation()?->name ?? 'Product #'.$img->product_id),
                    'detail' => basename((string) $img->path).' has no resized or WebP copies yet',
                    'href' => '/admin/products/'.$img->product_id.'/edit',
                ];
            }
        });

        return $this->result('images', $total, $items);
    }

    /**
     * The pages a live check measured, each with where its text is edited and a link that
     * opens Page Inspector on it.
     *
     * @param  list<string>  $samples
     */
    private function livePages(array $samples): array
    {
        $items = [];
        foreach ($samples as $line) {
            $line = (string) $line;
            $cut = strpos($line, ': ');
            $page = $cut === false ? $line : substr($line, 0, $cut);
            $why = $cut === false ? '' : substr($line, $cut + 2);
            $path = $page === 'Home' ? '/' : $page;
            if (! str_starts_with($path, '/')) {
                $items[] = ['label' => $line, 'detail' => '', 'href' => null, 'inspect' => null];

                continue;
            }
            [$label, $href, $note] = $this->pageRecord($path);
            $items[] = [
                'label' => $label,
                'detail' => trim($why.($note !== '' ? ' · '.$note : ''), ' ·'),
                'href' => $href,
                'inspect' => '/admin/health/inspector?q='.rawurlencode($path),
            ];
        }

        return ['kind' => 'pages', 'total' => count($items), 'items' => $items, 'where' => null];
    }

    /** @return array{0: string, 1: ?string, 2: string} label, edit link, note */
    private function pageRecord(string $path): array
    {
        if ($path === '/') {
            return ['Home page', '/admin/seo', 'Set it in Configure → SEO → Home page title (empty = just your shop name).'];
        }
        $request = trim($path, '/');
        $candidates = [$request];
        if (str_contains($request, '/')) {
            $candidates[] = substr($request, strpos($request, '/') + 1); // /en/1-about → 1-about
        }
        $row = DB::table('url_rewrites')->whereIn('request_path', $candidates)->orderBy('id')->first(['entity_type', 'entity_id']);
        if (! $row) {
            return [$path, null, ''];
        }
        $id = (int) $row->entity_id;
        $locale = $this->locale();

        return match ((string) $row->entity_type) {
            'product' => [(string) (DB::table('product_translations')->where('product_id', $id)->where('language_code', $locale)->value('name') ?: $path), '/admin/products/'.$id.'/edit', ''],
            'category' => [(string) (DB::table('category_translations')->where('category_id', $id)->where('language_code', $locale)->value('name') ?: $path), '/admin/categories/'.$id.'/edit', ''],
            'brand' => [(string) (DB::table('brand_translations')->where('brand_id', $id)->where('language_code', $locale)->value('name') ?: $path), '/admin/brands/'.$id.'/edit', ''],
            'cms' => [(string) (DB::table('cms_page_translations')->where('cms_page_id', $id)->where('language_code', $locale)->value('title') ?: $path), '/admin/cms/'.$id.'/edit', ''],
            default => [$path, null, ''],
        };
    }

    /** @param  list<string>  $extra */
    private function cmsRows(string $locale, callable $filter, callable $detail, array $extra = [], bool $enabledOnly = true): array
    {
        $q = DB::table('cms_pages as c')
            ->join('cms_page_translations as t', 't.cms_page_id', '=', 'c.id')
            ->where('t.language_code', $locale)
            ->where('c.is_enabled', $enabledOnly);
        $filter($q);
        $total = (clone $q)->count();
        $rows = $q->orderBy('c.id')->limit(self::LIMIT)->get(['c.id', 't.title', ...$extra]);

        return $this->result('pages', $total, $rows->map(fn ($r) => [
            'label' => (string) ($r->title ?: 'Page #'.$r->id),
            'detail' => $detail($r),
            'href' => '/admin/cms/'.$r->id.'/edit',
        ])->all());
    }

    /** $pagesOnly: enabled, not deleted, not the root (the category pages a visitor can open). */
    private function categoryRows(string $locale, callable $filter, callable $detail, bool $pagesOnly): array
    {
        $q = DB::table('categories as c')
            ->join('category_translations as t', 't.category_id', '=', 'c.id')
            ->where('t.language_code', $locale);
        if ($pagesOnly) {
            $q->where('c.is_enabled', true);
            if (Schema::hasColumn('categories', 'deleted_at')) {
                $q->whereNull('c.deleted_at');
            }
            if (Schema::hasColumn('categories', 'parent_id')) {
                $q->whereNotNull('c.parent_id');
            }
        }
        $filter($q);
        $total = (clone $q)->count();
        $rows = $q->orderBy('c.id')->limit(self::LIMIT)->get(['c.id', 't.name']);

        return $this->result('categories', $total, $rows->map(fn ($r) => [
            'label' => (string) $r->name, 'detail' => $detail($r), 'href' => '/admin/categories/'.$r->id.'/edit',
        ])->all());
    }

    private function brandRows(string $locale): array
    {
        $q = DB::table('brands as b')->join('brand_translations as t', 't.brand_id', '=', 'b.id')
            ->where('t.language_code', $locale)->where('b.is_enabled', true)
            ->where(fn ($w) => $w->whereNull('t.meta_description')->orWhere('t.meta_description', ''))
            ->where(fn ($w) => $w->whereNull('t.description')->orWhere('t.description', ''));
        if (Schema::hasColumn('brands', 'deleted_at')) {
            $q->whereNull('b.deleted_at');
        }
        $total = (clone $q)->count();

        return $this->result('brands', $total, $q->orderBy('b.id')->limit(self::LIMIT)->get(['b.id', 't.name'])->map(fn ($r) => [
            'label' => (string) $r->name, 'detail' => 'No description', 'href' => '/admin/brands/'.$r->id.'/edit',
        ])->all());
    }

    private function failedMail(): array
    {
        $q = EmailLog::query()->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->latest('id');
        $total = (clone $q)->count();

        return $this->result('emails', $total, $q->limit(self::LIMIT)->get()->map(fn ($m) => [
            'label' => (string) ($m->subject ?? 'Email #'.$m->id),
            'detail' => trim(($m->to ?? $m->recipient ?? '').' · '.substr((string) $m->created_at, 0, 16).' · '.mb_strimwidth((string) ($m->error ?? ''), 0, 120, '…'), ' ·'),
            'href' => '/admin/email?tab=logs&status=failed',
        ])->all());
    }

    /** Shop-wide rules: no record list, but where to look. */
    private function where(string $code): array
    {
        // Exact codes first, then category prefixes. Addresses checked against routes/web.php.
        $map = [
            'perf.google_fonts' => ['Design → Theme settings (Font: System fonts)', '/admin/themes/settings'],
            'perf.debug_on' => ['the APP_DEBUG line of the shop .env file (set it to false)', null],
            'perf.file_cache' => ['Configure → Performance', '/admin/performance'],
            'perf.maintenance' => ['Configure → Advanced (maintenance mode)', '/admin/advanced'],
            'perf.theme_css' => ['Design → Themes', '/admin/themes'],
            'tech.https' => ['the APP_URL line of the shop .env file (use https:// once the site has a certificate)', null],
            'tech.favicon' => ['Design → Theme settings', '/admin/themes/settings'],
            'tech.og_image' => ['Configure → SEO', '/admin/seo'],
            'tech.default_description' => ['Configure → SEO', '/admin/seo'],
            'tech.title_pattern' => ['Configure → SEO', '/admin/seo'],
            'tech.robots_blocks' => ['Configure → SEO (robots.txt)', '/admin/seo'],
            'tech.analytics' => ['Configure → SEO (analytics IDs)', '/admin/seo'],
            'tech.mailer' => ['Configure → Email', '/admin/email'],
            'tech.payments' => ['Payment → Payment methods', '/admin/payments'],
            'tech.not_found' => ['Store health → Not found (404)', '/admin/health/not-found'],
            'cleanup.broken_apps' => ['Extensions', '/admin/extensions'],
            'seo.' => ['Configure → SEO', '/admin/seo'],
            'perf.' => ['Configure → Performance', '/admin/performance'],
            'images.' => ['Configure → Images', '/admin/images'],
            'live.' => ['Page Inspector (open the page to see what it sends)', '/admin/health/inspector'],
        ];
        $where = null;
        foreach ($map as $prefix => [$label, $href]) {
            if ($code === $prefix || (str_ends_with($prefix, '.') && str_starts_with($code, $prefix))) {
                $where = ['label' => $label, 'href' => $href];
                break;
            }
        }

        return ['kind' => 'setting', 'total' => 0, 'items' => [], 'where' => $where];
    }

    /** @param  list<array{label: string, detail: string, href: ?string}>  $items */
    private function result(string $kind, int $total, array $items): array
    {
        return ['kind' => $kind, 'total' => $total, 'items' => $items, 'where' => null];
    }

    private function patternTitle(string $name, bool $product = false): string
    {
        $pattern = $product ? (trim((string) ShopSetting::get('seo.product_title_pattern', '')) ?: ShopTools::titlePattern()) : ShopTools::titlePattern();
        try {
            $store = app(StoreContext::class)->store();
            $shop = (string) (ShopIdentity::forStorefront($store)['name'] ?? '') ?: (string) ($store?->name ?: config('app.name'));
        } catch (Throwable) {
            $shop = (string) config('app.name');
        }

        return '"'.strtr($pattern, ['{name}' => $name, '{shop}' => $shop]).'"';
    }

    private function len(string $column): string
    {
        // wrap() adds the table prefix to the alias (WENTO_pt), as the builder does for the rest of the query.
        $wrapped = DB::connection()->getQueryGrammar()->wrap($column);

        return DB::connection()->getDriverName() === 'sqlite' ? 'length('.$wrapped.')' : 'CHAR_LENGTH('.$wrapped.')';
    }

    private function locale(): string
    {
        try {
            return Language::defaultCode();
        } catch (Throwable) {
            return (string) config('app.locale', 'en');
        }
    }
}
