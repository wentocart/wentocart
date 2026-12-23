<?php

namespace App\Domain\Catalog\Services;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Support\CatalogMediaUrl;
use App\Domain\Catalog\Support\DefaultImage;
use App\Domain\Localization\Models\Language;
use App\Domain\Localization\Money;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feed-ready product rows (Google Merchant, Meta, TikTok, price comparison): what the storefront shows,
 * for the current store and language, in pages keyed by id so a feed of any size is built in steps.
 */
final class ProductFeed
{
    /**
     * @return array{data: list<array<string, mixed>>, next_after_id: ?int}
     */
    public function page(int $afterId = 0, int $limit = 100, ?string $locale = null): array
    {
        $limit = max(1, min(500, $limit));
        $locale = $locale ?: Language::defaultCode();
        $query = Product::query()
            ->enabled()
            ->visibleIn('catalog')
            ->where('id', '>', max(0, $afterId))
            ->with([
                'translations' => fn ($t) => $t->whereIn('language_code', array_unique([$locale, Language::defaultCode()])),
                'images',
                'brand.translations',
                'categories.translations' => fn ($t) => $t->where('language_code', $locale),
            ])
            ->orderBy('id')
            ->limit($limit + 1);
        app(StoreContext::class)->constrainProducts($query);
        $products = $query->get();

        $more = $products->count() > $limit;
        $products = $products->take($limit);
        $urls = $this->productUrls($products->pluck('id')->all(), $locale);
        $currency = Money::defaultCode();

        $rows = $products->map(function (Product $product) use ($urls, $currency, $locale) {
            $t = $product->translations->firstWhere('language_code', $locale) ?? $product->translations->first();
            $price = round((float) $product->price, 2);
            $sale = round($product->saleAdjustedPrice(), 2);
            $images = $product->images->map(fn ($image) => CatalogMediaUrl::url($image->path, DefaultImage::LG))->filter()->values()->all();
            $managed = (bool) $product->manage_stock;
            $available = $managed ? $product->availableStock() : null;
            $availability = ! $managed || $available > 0 ? 'in_stock' : ($product->allow_backorder ? 'backorder' : 'out_of_stock');

            return [
                'id' => (int) $product->id,
                'sku' => (string) $product->sku,
                'type' => (string) $product->type,
                'title' => (string) ($t?->name ?: $product->sku),
                'description' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) ($t?->description ?: $t?->short_description ?: ''))) ?? ''), 0, 5000),
                'url' => $urls[$product->id] ?? null,
                'image_url' => $images[0] ?? null,
                'additional_image_urls' => array_slice($images, 1, 10),
                'price' => $price,
                'sale_price' => $sale > 0 && $sale < $price ? $sale : null,
                'currency' => $currency,
                'availability' => $availability,
                'quantity' => $available !== null ? (int) floor($available) : null,
                'brand' => ($product->brand?->translations->firstWhere('language_code', $locale) ?? $product->brand?->translations->first())?->name ?: null,
                'gtin' => $product->gtin ?: ($product->upc ?: ($product->isbn ?: null)),
                'mpn' => $product->mpn ?: null,
                'condition' => in_array($product->condition, ['new', 'used', 'refurbished'], true) ? $product->condition : 'new',
                'weight' => $product->weight !== null ? (float) $product->weight : null,
                'weight_class' => $product->weight_class,
                'categories' => $product->categories->map(fn ($c) => (string) ($c->translations->first()?->name ?? ''))->filter()->values()->all(),
                'seller_id' => $product->seller_id ? (int) $product->seller_id : null,
                'updated_at' => $product->updated_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'data' => $rows,
            'next_after_id' => $more && $rows !== [] ? (int) end($rows)['id'] : null,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function productUrls(array $ids, string $locale): array
    {
        $root = rtrim((string) (app(StoreContext::class)->store()?->primaryUrl()?->root() ?: config('app.url')), '/');
        $out = [];
        if ($ids !== [] && Schema::hasTable('url_rewrites')) {
            $rows = DB::table('url_rewrites')->where('entity_type', 'product')->whereIn('entity_id', $ids)
                ->whereIn('language_code', array_unique([$locale, Language::defaultCode()]))
                ->orderByRaw('CASE WHEN language_code = ? THEN 0 ELSE 1 END', [$locale])
                ->get(['entity_id', 'request_path', 'language_code']);
            $pathMode = (string) ShopSetting::get('seo.locale_url_mode', config('wento.locale_url_mode', 'cookie')) === 'path';
            foreach ($rows as $row) {
                if (isset($out[$row->entity_id])) {
                    continue;
                }
                $path = ltrim((string) $row->request_path, '/');
                if ($pathMode && ! str_starts_with($path, $row->language_code.'/')) {
                    $path = $row->language_code.'/'.$path;
                }
                $out[(int) $row->entity_id] = $root.'/'.$path;
            }
        }

        return $out;
    }
}
