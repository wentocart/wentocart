<?php

namespace App\Domain\Catalog\Services;

use App\Domain\Catalog\Models\UrlRedirect;
use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Localization\Models\Language;
use App\Domain\Seo\StorefrontSeoPolicy;
use App\Domain\Seo\StorefrontStructuredData;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 301 redirects (url_redirects), with the rules every caller shares: the target is an
 * existing page of this shop, the old address is not a live page, and an old address
 * starting with an active language code (/en/…) is stored the way the storefront looks
 * it up (without the prefix, in that language). Used by Store health → Not found and the
 * web service /redirects endpoint (shop migrations).
 */
final class UrlRedirectService
{
    /** Entity types a redirect may point at by id: url_rewrites.entity_type. */
    public const TARGET_TYPES = ['product', 'category', 'cms', 'brand'];

    /**
     * Old address (path or full URL on any domain) → [path, language].
     *
     * @return array{0: string, 1: string}
     */
    public function source(string $input, ?string $language = null): array
    {
        $input = trim($input);
        if (preg_match('#^https?://#i', $input)) {
            $input = (string) parse_url($input, PHP_URL_PATH);
        }
        if (str_contains($input, '?')) {
            throw ValidationException::withMessages(['from' => 'Redirects match the address without ?query. Send the path only.']);
        }
        $path = trim((string) strtok($input, '#'), '/');
        if ($path === '' || preg_match('/[\s<>"\\\\]/', $path) || str_contains($path, '//')) {
            throw ValidationException::withMessages(['from' => 'Enter the old page address, like /en/12-blue-shirt.html.']);
        }
        $first = strtolower(explode('/', $path)[0]);
        // Only in language-in-path mode does the storefront strip /en/ before the lookup (SetLocale).
        if ($language === null && $this->pathLocaleMode() && str_contains($path, '/') && in_array($first, $this->languageCodes(), true)) {
            $language = $first;
            $path = substr($path, strlen($first) + 1);
        }

        return [$path, $language ?: $this->defaultLanguage()];
    }

    /** New address on this shop (path or full URL on this shop) → path without slashes. */
    public function target(string $input): string
    {
        $input = trim($input);
        $root = rtrim(StorefrontStructuredData::publicUrl(''), '/');
        if (preg_match('#^https?://#i', $input)) {
            if (stripos($input, $root) !== 0) {
                throw ValidationException::withMessages(['to' => 'Redirects can only point to pages on this shop.']);
            }
            $input = substr($input, strlen($root));
        }
        if (str_starts_with($input, '//') || preg_match('/[\s<>"\\\\]/', $input)) {
            throw ValidationException::withMessages(['to' => 'Enter a page address on this shop, like /blue-shirt.']);
        }

        return trim((string) strtok($input, '?#'), '/');
    }

    /** Path of a product, category, CMS page or brand in a language, or null. */
    public function entityPath(string $type, int $id, string $language): ?string
    {
        $path = UrlRewrite::query()->where('entity_type', $type)->where('entity_id', $id)
            ->where('language_code', $language)->orderBy('id')->value('request_path');

        return is_string($path) && trim($path, '/') !== '' ? trim($path, '/') : null;
    }

    public function pageExists(string $path, string $language): bool
    {
        if ($path === '' || StorefrontSeoPolicy::isShellPath($path)) {
            return true;
        }

        return UrlRewrite::locate($path, $language) !== null;
    }

    /** Create or replace the redirect for $from; validates both ends. */
    public function save(string $from, string $to, string $language, ?int $storeId = null): UrlRedirect
    {
        if ($to === $from) {
            throw ValidationException::withMessages(['to' => 'The new address is the same as the old one.']);
        }
        if (UrlRewrite::locate($from, $language) !== null) {
            throw ValidationException::withMessages(['from' => '/'.$from.' is a live page of this shop, so a redirect would never be used.']);
        }
        if (! $this->pageExists($to, $language)) {
            throw ValidationException::withMessages(['to' => 'There is no page at /'.$to.' on your shop. Pick an existing product, category or page.']);
        }

        return UrlRedirect::query()->updateOrCreate(
            ['store_id' => $storeId ?? (app(StoreContext::class)->id() ?: null), 'language_code' => $language, 'from_path' => $from],
            ['to_path' => $to],
        );
    }

    protected function pathLocaleMode(): bool
    {
        try {
            return (string) ShopSetting::get('seo.locale_url_mode', config('wento.locale_url_mode', 'cookie')) === 'path';
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    protected function languageCodes(): array
    {
        try {
            return Language::enabledList()->pluck('code')->map(fn ($c) => strtolower((string) $c))->all();
        } catch (Throwable) {
            return [];
        }
    }

    protected function defaultLanguage(): string
    {
        try {
            return Language::defaultCode();
        } catch (Throwable) {
            return (string) app()->getLocale();
        }
    }
}
